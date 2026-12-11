#!/usr/bin/env python3
"""Real filesystem and transactional consumer regressions; no production files."""
import copy
import json
import os
from pathlib import Path
import random
import sqlite3
import sys
import tempfile
import unittest
from unittest.mock import patch
import uuid

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import coreai_file_erasure as erasure


class Cursor:
    def __init__(self, db):
        self.cursor = db.cursor()

    def __enter__(self):
        return self

    def __exit__(self, *args):
        self.cursor.close()

    def execute(self, sql, args=()):
        return self.cursor.execute(sql.replace(' FOR UPDATE SKIP LOCKED', '').replace(' FOR UPDATE', '').replace('%s', '?'), args)

    def fetchone(self):
        row = self.cursor.fetchone()
        return dict(row) if row is not None else None


class Database:
    def __init__(self, path):
        self.db = sqlite3.connect(path, isolation_level=None)
        self.db.row_factory = sqlite3.Row
        self.fail_commit = False

    def cursor(self):
        return Cursor(self.db)

    def begin(self):
        self.db.execute('BEGIN')

    def commit(self):
        if self.fail_commit:
            self.fail_commit = False
            raise RuntimeError('fixture commit interrupted')
        self.db.commit()

    def rollback(self):
        self.db.rollback()


class WorkerTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='coreai-file-erasure-')
        self.project = Path(self.tmp.name) / 'app'
        self.work = self.project / 'var/ember_py'
        self.roots = erasure.roots_for(str(self.project), str(self.work))
        for root in self.roots.values():
            Path(root).mkdir(parents=True, exist_ok=True)
        self.db_path = str(Path(self.tmp.name) / 'fixture.sqlite')
        self.conn = Database(self.db_path)
        self.conn.db.executescript('CREATE TABLE stu_users (id INTEGER PRIMARY KEY); '
            'CREATE TABLE stu_account_file_erasures (id TEXT PRIMARY KEY,subject_id INTEGER,manifest_json TEXT,attempts INTEGER DEFAULT 0,next_attempt_ts INTEGER DEFAULT 0,last_error TEXT);')

    def tearDown(self):
        self.conn.db.close()
        self.tmp.cleanup()

    def file(self, space, path, text='owned fixture'):
        file = Path(self.roots[space]) / path
        file.parent.mkdir(parents=True, exist_ok=True)
        file.write_text(text)
        return file

    def queue(self, entries, subject=42, id='a'):
        raw = json.dumps({'version': 1, 'entries': entries})
        self.conn.db.execute('INSERT INTO stu_account_file_erasures (id,subject_id,manifest_json) VALUES (?,?,?)', (id, subject, raw))

    def run_round(self, now=100):
        return erasure.process(self.conn, str(self.project), str(self.work), now=now)

    def row(self):
        row = self.conn.db.execute('SELECT * FROM stu_account_file_erasures ORDER BY id').fetchone()
        return dict(row) if row else None

    def test_all_storage_classes_and_sidecars(self):
        fixture = json.loads((ROOT / 'scripts/fixtures/account-file-erasure-v1.json').read_text())
        files = []
        for entry in fixture['entries']:
            space, path = entry['space'], entry['path']
            if space in ('archives', 'voice'):
                path += '/owned.md' if space == 'archives' else '/owned.wav'
            files.append(self.file(space, path))
        foreign = self.file('media', 'unrelated.pdf', 'keep')
        self.queue(fixture['entries'])
        self.assertEqual(self.run_round()['completed'], 1)
        self.assertIsNone(self.row())
        self.assertTrue(all(not p.exists() for p in files))
        self.assertEqual(foreign.read_text(), 'keep')

    def test_permission_failure_survives_worker_restart(self):
        file = self.file('media', 'owned.pdf')
        self.queue([{'space': 'media', 'path': file.name}])
        with patch.object(erasure.os, 'unlink', side_effect=PermissionError('private filename must never reach error metadata')):
            self.assertEqual(self.run_round()['pending'], 1)
        self.assertEqual(self.row()['last_error'], 'permission_denied')
        self.assertEqual(self.row()['attempts'], 1)
        self.assertEqual(self.row()['next_attempt_ts'], 160)
        self.conn.db.close()
        self.conn = Database(self.db_path)
        self.assertEqual(self.run_round(now=159)['completed'], 0)
        self.assertTrue(file.exists())
        self.assertEqual(self.run_round(now=160)['completed'], 1)
        self.assertFalse(file.exists())

    def test_database_failure_after_unlink_is_idempotent(self):
        file = self.file('media', 'owned.pdf')
        self.queue([{'space': 'media', 'path': file.name}])
        self.conn.fail_commit = True
        with self.assertRaises(RuntimeError):
            self.run_round()
        self.assertFalse(file.exists())
        self.assertIsNotNone(self.row())
        self.assertEqual(self.run_round()['completed'], 1)

    def test_restored_account_blocks_erasure(self):
        file = self.file('media', 'owned.pdf')
        self.queue([{'space': 'media', 'path': file.name}])
        self.conn.db.execute('INSERT INTO stu_users VALUES (42)')
        self.run_round()
        self.assertEqual(self.row()['last_error'], 'subject_present')
        self.assertTrue(file.exists())

    def test_other_subject_directory_is_refused_before_any_deletion(self):
        file = self.file('media', 'owned.pdf')
        other = self.file('voice', '43/keep.wav')
        self.queue([{'space': 'media', 'path': file.name}, {'space': 'voice', 'path': '43'}])
        self.run_round()
        self.assertTrue(file.exists())
        self.assertTrue(other.exists())
        self.assertEqual(self.row()['last_error'], 'unsafe_path')

    def test_symlink_leaf_ancestor_and_storage_root(self):
        outside = Path(self.tmp.name) / 'keep.pdf'
        outside.write_text('keep')
        for kind in ('leaf', 'ancestor', 'root'):
            with self.subTest(kind=kind):
                self.conn.db.execute('DELETE FROM stu_account_file_erasures')
                if kind == 'leaf':
                    link = Path(self.roots['knowledge']) / 'link.pdf'
                    link.symlink_to(outside)
                    entry = {'space': 'knowledge', 'path': link.name}
                elif kind == 'ancestor':
                    link = Path(self.roots['artifacts']) / '7'
                    link.symlink_to(outside.parent, target_is_directory=True)
                    entry = {'space': 'artifacts', 'path': '7/'+'a'*32}
                else:
                    link = Path(self.roots['profile'])
                    link.rmdir()
                    link.symlink_to(outside.parent, target_is_directory=True)
                    entry = {'space': 'profile', 'path': outside.name}
                self.queue([entry])
                self.run_round()
                self.assertEqual(self.row()['last_error'], 'unsafe_path')
                self.assertEqual(outside.read_text(), 'keep')
                link.unlink()

    def test_hardlink_and_fifo_are_not_followed(self):
        outside = Path(self.tmp.name) / 'keep'
        outside.write_text('keep')
        for kind in ('hardlink', 'fifo'):
            with self.subTest(kind=kind):
                self.conn.db.execute('DELETE FROM stu_account_file_erasures')
                leaf = Path(self.roots['media']) / kind
                if kind == 'hardlink':
                    os.link(outside, leaf)
                else:
                    os.mkfifo(leaf)
                self.queue([{'space': 'media', 'path': leaf.name}])
                self.run_round()
                self.assertEqual(self.row()['last_error'], 'unsafe_path')
                self.assertEqual(outside.read_text(), 'keep')
                leaf.unlink()

    def test_reported_unlink_success_is_checked(self):
        file = self.file('media', 'owned.pdf')
        self.queue([{'space': 'media', 'path': file.name}])
        with patch.object(erasure.os, 'unlink', return_value=None):
            self.run_round()
        self.assertEqual(self.row()['last_error'], 'file_left')
        self.assertTrue(file.exists())

    def test_bounded_directory_round_continues_without_product_limit(self):
        files = [self.file('archives', '42/%03d.md' % i) for i in range(150)]
        self.queue([{'space': 'archives', 'path': '42'}])
        self.assertEqual(self.run_round()['pending'], 1)
        self.assertEqual(sum(p.exists() for p in files), 22)
        self.assertEqual(self.row()['attempts'], 0)
        self.assertEqual(self.run_round(now=101)['completed'], 1)
        self.assertFalse((Path(self.roots['archives']) / '42').exists())

    def test_unknown_directory_entry_preserves_intent(self):
        unknown = self.file('voice', '42/keep.unexpected')
        self.queue([{'space': 'voice', 'path': '42'}])
        self.run_round()
        self.assertEqual(self.row()['last_error'], 'unexpected_entry')
        self.assertTrue(unknown.exists())

    def test_invalid_manifests_and_paths_are_rejected(self):
        for manifest in ({'version': True, 'entries': []}, {'version': 2, 'entries': []}, [],
                         {'version': 1, 'entries': [{'space': 'media', 'path': '../keep'}]},
                         {'version': 1, 'entries': [{'space': 'media', 'path': 'a/b'}]},
                         {'version': 1, 'entries': [{'space': 'media', 'path': '/tmp/keep'}]},
                         {'version': 1, 'entries': [{'space': 'media', 'path': 'a\\b'}]},
                         {'version': 1, 'entries': [{'space': 'arbitrary', 'path': 'keep'}]}):
            with self.subTest(manifest=manifest), self.assertRaises(erasure.ErasureError):
                erasure.erase_manifest(json.dumps(manifest), 42, self.roots)


def native_consumer():
    """Committed fixtures only in this workflow's disposable MariaDB, never a deployment DB."""
    if os.environ.get('GITHUB_ACTIONS') != 'true' or os.environ.get('COREUI_DB_NAME') != 'coreai_context_test':
        raise RuntimeError('Native committed consumer fixtures require the isolated CI database')
    import pymysql
    options = dict(host=os.environ['COREUI_DB_HOST'], port=int(os.environ['COREUI_DB_PORT']),
        database=os.environ['COREUI_DB_NAME'], user=os.environ['COREUI_DB_USER'], password=os.environ['COREUI_DB_PASS'],
        autocommit=True, cursorclass=pymysql.cursors.DictCursor)
    conn, locker = pymysql.connect(**options), pymysql.connect(**options)
    uid = random.randint(1500000000, 1900000000)
    token = uuid.uuid4().hex
    try:
        with tempfile.TemporaryDirectory(prefix='coreai-native-erasure-') as tmp:
            project = Path(tmp) / 'app'
            work = project / 'var/ember_py'
            roots = erasure.roots_for(str(project), str(work))
            file = Path(roots['media']) / 'owned.pdf'
            file.parent.mkdir(parents=True)
            file.write_text('owned')
            foreign = file.with_name('foreign.pdf')
            foreign.write_text('keep')
            manifest = {'version': 1, 'entries': [{'space': 'media', 'path': file.name}]}
            with conn.cursor() as cur:
                cur.execute('INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level) VALUES (%s,%s,NULL,0,4)', (uid, token+'@coreui.invalid'))
                cur.execute('INSERT INTO stu_account_file_erasures (id,subject_id,manifest_json) VALUES (%s,%s,%s)', (token, uid, json.dumps(manifest)))
            erasure.process(conn, str(project), str(work), now=100)
            assert file.exists(), 'restored subject must block native consumer'
            with conn.cursor() as cur:
                cur.execute('SELECT last_error FROM stu_account_file_erasures WHERE id=%s', (token,))
                assert cur.fetchone()['last_error'] == 'subject_present'
                cur.execute('DELETE FROM stu_users WHERE id=%s', (uid,))
                cur.execute('UPDATE stu_account_file_erasures SET next_attempt_ts=0 WHERE id=%s', (token,))
            locker.begin()
            with locker.cursor() as cur:
                cur.execute('SELECT id FROM stu_account_file_erasures WHERE id=%s FOR UPDATE', (token,))
            assert erasure.process(conn, str(project), str(work), now=100)['completed'] == 0
            assert file.exists(), 'another worker must skip a locked intent'
            locker.rollback()
            assert erasure.process(conn, str(project), str(work), now=100)['completed'] == 1
            assert not file.exists() and foreign.read_text() == 'keep'
        print('Native account file erasure: real SQL, committed intent, subject fence, SKIP LOCKED and isolated filesystem verified')
    finally:
        locker.rollback()
        with conn.cursor() as cur:
            cur.execute('DELETE FROM stu_account_file_erasures WHERE id=%s', (token,))
            cur.execute('DELETE FROM stu_users WHERE id=%s AND username=%s', (uid, token+'@coreui.invalid'))
        conn.close()
        locker.close()


if __name__ == '__main__':
    if os.environ.get('COREUI_ERASURE_NATIVE') == '1':
        native_consumer()
    unittest.main(verbosity=2)
