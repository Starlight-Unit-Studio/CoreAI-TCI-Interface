"""Bounded account-file erasure. Operates only on committed, server-owned intents."""
import errno
import json
import os
import re
import stat
import time


class ErasureError(Exception):
    pass


DIR_FLAGS = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW


def open_directory(path):
    """Walk from / using directory descriptors; never follow an ancestor symlink."""
    path = os.path.abspath(path)
    fd = os.open('/', DIR_FLAGS)
    try:
        for part in path.split('/')[1:]:
            if not part:
                continue
            child = os.open(part, DIR_FLAGS, dir_fd=fd)
            os.close(fd)
            fd = child
        return fd
    except BaseException:
        os.close(fd)
        raise


def entry_parts(entry, subject):
    if not isinstance(entry, dict) or set(entry) != {'space', 'path'}:
        raise ErasureError('invalid_manifest')
    space, path = entry['space'], entry['path']
    if not isinstance(space, str) or not isinstance(path, str) or not path or '\\' in path:
        raise ErasureError('invalid_manifest')
    parts = path.split('/')
    if any(p in ('', '.', '..') for p in parts) or any(ord(c) < 32 or ord(c) == 127 for c in path):
        raise ErasureError('unsafe_path')
    if space == 'artifacts':
        if not re.fullmatch(r'[1-9][0-9]{0,9}/[a-f0-9]{32}', path):
            raise ErasureError('unsafe_path')
    elif space in ('archives', 'voice'):
        if path != str(subject):
            raise ErasureError('unsafe_path')
    elif space not in ('media', 'images', 'chat', 'browse', 'knowledge', 'profile', 'photo_pending', 'photo_approved') or len(parts) != 1:
        raise ErasureError('unsafe_path')
    return space, parts


def absent(parent, name):
    try:
        os.stat(name, dir_fd=parent, follow_symlinks=False)
        return False
    except FileNotFoundError:
        return True


def unlink_file(parent, name):
    try:
        info = os.stat(name, dir_fd=parent, follow_symlinks=False)
    except FileNotFoundError:
        return 0
    if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
        raise ErasureError('unsafe_path')
    os.unlink(name, dir_fd=parent)
    if not absent(parent, name):
        raise ErasureError('file_left')
    return 1


def erase_entry(entry, subject, roots, budget):
    space, parts = entry_parts(entry, subject)
    parent = None
    try:
        parent = open_directory(roots[space])
        for component in parts[:-1]:
            child = os.open(component, DIR_FLAGS, dir_fd=parent)
            os.close(parent)
            parent = child
        name = parts[-1]
        if space not in ('archives', 'voice'):
            return True, unlink_file(parent, name), 1
        try:
            directory = os.open(name, DIR_FLAGS, dir_fd=parent)
        except FileNotFoundError:
            return True, 0, 1
        removed = used = 0
        try:
            with os.scandir(directory) as children:
                for child in children:
                    if used >= budget:
                        return False, removed, max(1, used)
                    suffixes = ('.md',) if space == 'archives' else ('.json', '.wav')
                    if not child.name.endswith(suffixes):
                        raise ErasureError('unexpected_entry')
                    removed += unlink_file(directory, child.name)
                    used += 1
        finally:
            os.close(directory)
        try:
            os.rmdir(name, dir_fd=parent)
        except OSError as exc:
            if exc.errno == errno.ENOTEMPTY:
                return False, removed, max(1, used)
            raise
        if not absent(parent, name):
            raise ErasureError('directory_left')
        return True, removed, max(1, used)
    except FileNotFoundError:
        return True, 0, 1
    except OSError as exc:
        if exc.errno in (errno.ELOOP, errno.ENOTDIR):
            raise ErasureError('unsafe_path') from None
        raise
    finally:
        if parent is not None:
            os.close(parent)


def roots_for(project, work):
    return {'artifacts': os.path.join(work, 'artifacts'), 'media': os.path.join(project, 'var/console_media'),
            'images': os.path.join(project, 'var/console_media/images'), 'chat': os.path.join(project, 'assets/chat_media'),
            'browse': os.path.join(project, 'uploads/ember_browse'), 'knowledge': os.path.join(project, 'var/knowledge_uploads'),
            'profile': os.path.join(project, 'var/profile_media'), 'photo_pending': os.path.join(project, 'assets/profile_photos/pending'),
            'photo_approved': os.path.join(project, 'assets/profile_photos/approved'),
            'archives': os.path.join(project, 'var/console_media/archives'), 'voice': os.path.join(project, 'var/voice_cache')}


def erase_manifest(raw, subject, roots, budget=128):
    manifest = json.loads(raw)
    if not isinstance(manifest, dict) or set(manifest) != {'version', 'entries'} or type(manifest['version']) is not int or manifest['version'] != 1 or not isinstance(manifest['entries'], list):
        raise ErasureError('invalid_manifest')
    entries = manifest['entries']
    # Validate the whole manifest before performing even its first filesystem mutation.
    for entry in entries:
        entry_parts(entry, subject)
    left = []
    removed = used = 0
    for index, entry in enumerate(entries):
        if used >= budget:
            left.extend(entries[index:])
            break
        done, count, cost = erase_entry(entry, subject, roots, budget-used)
        removed += count
        used += cost
        if not done:
            left.append(entry)
    return {'version': 1, 'entries': left}, removed


def ready(conn):
    try:
        with conn.cursor() as cur:
            cur.execute('SELECT id,subject_id,manifest_json,attempts,next_attempt_ts,last_error FROM stu_account_file_erasures LIMIT 0')
        return True
    except Exception:
        return False


def process(conn, project, work, now=None, limit=8):
    """Row locks coordinate workers and fence a restored/re-created account. No path in logs."""
    now = int(time.time()) if now is None else now
    result = {'completed': 0, 'pending': 0, 'errors': {}}
    roots = roots_for(project, work)
    for _ in range(limit):
        conn.begin()
        try:
            with conn.cursor() as cur:
                cur.execute('SELECT id,subject_id,manifest_json,attempts FROM stu_account_file_erasures '
                            'WHERE next_attempt_ts<=%s ORDER BY next_attempt_ts,id LIMIT 1 FOR UPDATE SKIP LOCKED', (now,))
                row = cur.fetchone()
                if not row:
                    conn.rollback()
                    break
                error = None
                try:
                    # A visible account can only refuse cleanup. Do not wait behind
                    # its deleting transaction while holding a cleanup intent lock.
                    cur.execute('SELECT id FROM stu_users WHERE id=%s', (row['subject_id'],))
                    if cur.fetchone():
                        raise ErasureError('subject_present')
                    # Only this current locking read can authorize an absent subject.
                    cur.execute('SELECT id FROM stu_users WHERE id=%s FOR UPDATE', (row['subject_id'],))
                    if cur.fetchone():
                        raise ErasureError('subject_present')
                    remaining, _ = erase_manifest(row['manifest_json'], row['subject_id'], roots)
                except (ErasureError, OSError, ValueError, TypeError, KeyError) as exc:
                    error = str(exc) if isinstance(exc, ErasureError) else ('permission_denied' if isinstance(exc, PermissionError) else 'erasure_failed')
                if error:
                    attempts = min(2147483647, int(row['attempts'])+1)
                    delay = min(3600, 60 * 2**min(attempts-1, 6))
                    cur.execute('UPDATE stu_account_file_erasures SET attempts=%s,next_attempt_ts=%s,last_error=%s WHERE id=%s',
                                (attempts, now+delay, error, row['id']))
                    result['pending'] += 1
                    result['errors'][error] = result['errors'].get(error, 0) + 1
                elif remaining['entries']:
                    cur.execute('UPDATE stu_account_file_erasures SET manifest_json=%s,next_attempt_ts=%s,last_error=NULL WHERE id=%s',
                                (json.dumps(remaining, separators=(',', ':')), now+1, row['id']))
                    result['pending'] += 1
                else:
                    cur.execute('DELETE FROM stu_account_file_erasures WHERE id=%s', (row['id'],))
                    result['completed'] += 1
            conn.commit()
        except BaseException:
            conn.rollback()
            raise
    return result
