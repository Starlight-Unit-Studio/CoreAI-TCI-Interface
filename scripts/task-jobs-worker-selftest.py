#!/usr/bin/env python3
"""Offline typed worker evidence, restart and notification contract."""
import ast
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import sys
import sqlite3
import types

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'tools'))
import coreai_task_jobs as jobs

def check(ok, why):
    if not ok:
        raise AssertionError(why)

reads = jobs.ReadEvidence()
for url, text in [('about:blank', 'looks done'), ('searxng://local/search', 'snippet'),
                  ('https://example.test/empty', ''), ('invalid', 'text')]:
    reads.observe(url, text)
check(reads.receipt('DONE')['read_count'] == 0, 'model DONE/snippets/empty page are not document reads')
reads.observe('https://example.test/private', 'private page body')
reads.observe('https://example.test/private', 'private page body')
receipt = reads.receipt('private report')
check(receipt['read_count'] == 1 and receipt['artifact_sha256'] == hashlib.sha256(b'private report').hexdigest(),
      'real document deduplicated and exact saved artifact hashed')
check('private' not in json.dumps(receipt) and 'example.test' not in json.dumps(receipt), 'receipt copies no raw private content')
restored = jobs.ReadEvidence(receipt)
check(restored.receipt('private report') == receipt, 'restart preserves read identity without replay')
restored.observe('https://other.example.test/', 'second read')
check(restored.receipt(None)['read_count'] == 2, 'restart accumulates new observations')
for seed in [None, [], {'read_count': True, 'read_sha256': 'x'*64}, {'read_count': 2, 'read_sha256': 'z'*64}]:
    check(jobs.ReadEvidence(seed).receipt(None)['read_count'] == 0, 'invalid persisted count/digest never becomes proof')

calls = []
def fake_run(argv, **kwargs):
    calls.append((argv, kwargs))
    return types.SimpleNamespace(returncode=0, stdout='{"ok":true}')
original = jobs.subprocess.run
jobs.subprocess.run = fake_run
try:
    check(jobs.notify('research', 42), 'fixed CLI notification accepts server acknowledgement')
    argv, kwargs = calls[0]
    check(argv == ['php', str(ROOT/'tools/coreai_task_jobs.php')] and not kwargs.get('shell')
          and json.loads(kwargs['input']) == {'kind':'research', 'id':42}, 'no model content, credentials, shell or user-controlled command')
    for kind, job_id in [('fake',42), ('browse',True), ('browse',-1), ('browse','42')]:
        check(not jobs.notify(kind, job_id), 'invalid notification arguments refused')
    check(len(calls) == 1, 'invalid inputs never spawn a process')
    jobs.subprocess.run = lambda *a, **k: types.SimpleNamespace(returncode=0, stdout='{"ok":false}')
    check(not jobs.notify('browse',42), 'failed notification remains unacknowledged, never reruns a tool')
finally:
    jobs.subprocess.run = original

class Cursor:
    def __init__(self, rows): self.rows = iter(rows); self.sql = []
    def __enter__(self): return self
    def __exit__(self, *a): pass
    def execute(self, sql, args): self.sql.append((sql,args))
    def fetchone(self): return next(self.rows)
class Connection:
    def __init__(self, rows): self.cur = Cursor(rows)
    def cursor(self): return self.cur
for state in ['running','waiting_tool']:
    check(jobs.active(Connection([{'status':state,'source_id':9,'cancel_requested_at':None}]),'browse',42), 'live owner task continues')
for row in [{'status':'completed','source_id':9}, {'status':'waiting_tool','source_id':None},
            {'status':'waiting_tool','source_id':9,'cancel_requested_at':'now'}]:
    check(not jobs.active(Connection([row]),'browse',42), 'finished/deleted/cancelled task cannot continue')
check(jobs.active(Connection([None, {'source_id':9}]),'browse',42), 'owned pre-upgrade job retains source contract')
check(not jobs.active(Connection([None, None]),'browse',42), 'deleted source cannot masquerade as legacy permission')

# Execute the production IO methods without importing optional browser/DB
# packages. The complete worker also runs in its existing regression suite.
source = ast.parse((ROOT/'tools/ember_browse_worker.py').read_text())
cls = next(n for n in source.body if isinstance(n, ast.ClassDef) and n.name == 'DbResearchIO')
cls.body = [n for n in cls.body if isinstance(n, ast.FunctionDef)
            and n.name in {'fetch','observed_reads','checkpoint','finish','cancelled'}]
namespace = {'task_jobs':jobs, 'json':json, 'os':os, 'fetch_page':lambda cfg,url:None}
exec(compile(ast.Module(body=[cls], type_ignores=[]), '<production-research-io>', 'exec'), namespace)
w = types.SimpleNamespace(DbResearchIO=namespace['DbResearchIO'])
io = object.__new__(w.DbResearchIO); io.id = 42; io.cfg = {}
old_fetch = namespace["fetch_page"]
namespace["fetch_page"] = lambda cfg,url: ('Title','actual text')
try:
    check(io.fetch('https://example.test/') == ('Title','actual text') and io.observed_reads().receipt(None)['read_count'] == 1,
          'production research fetch observes actual returned document')
finally:
    namespace["fetch_page"] = old_fetch
queries = []
io._exec = lambda sql,args=(): queries.append((sql,args)) or types.SimpleNamespace(rowcount=1)
io.beat = lambda: None
io.checkpoint({'schema':1})
check('task_evidence_json' in queries[0][0] and json.loads(queries[0][1][0])['read_count'] == 1,
      'read proof is durable before research checkpoint advances')
# Execute the actual producer finish SQL against SQLite, including the
# cancellation race after inference but before publishing the stored result.
db = sqlite3.connect(':memory:'); db.row_factory = sqlite3.Row
db.execute('CREATE TABLE stu_deep_research_runs (id INTEGER PRIMARY KEY,status TEXT,report_md TEXT,citations INTEGER,error TEXT,cancel_requested INTEGER,task_evidence_json TEXT,finished_at TEXT,heartbeat_at TEXT,worker_pid INTEGER)')
db.execute("INSERT INTO stu_deep_research_runs (id,status,cancel_requested,worker_pid) VALUES (42,'running',1,?)",(os.getpid(),))
class Result:
    def __init__(self, cur): self.cur=cur; self.rowcount=cur.rowcount
    def fetchone(self):
        row=self.cur.fetchone(); return dict(row) if row is not None else None
def execute(sql, args=()):
    return Result(db.execute(sql.replace('%s','?').replace('NOW()','CURRENT_TIMESTAMP'), args))
io._exec=execute; io.run={}; io.log=lambda *_:None; io.conn=None
notified=[]; original_notify=jobs.notify; jobs.notify=lambda kind, job_id:notified.append((kind,job_id))
try:
    io.finish('done','actual private report',[],None)
finally:
    jobs.notify=original_notify
row=dict(db.execute('SELECT * FROM stu_deep_research_runs WHERE id=42').fetchone())
check(row['status']=='cancelled' and row['cancel_requested']==1 and notified==[('research',42)],
      'real finish SQL preserves a concurrent cancel and still notifies the journal')
proof=json.loads(row['task_evidence_json'])
check(proof['read_count']==1 and proof['artifact_sha256']==hashlib.sha256(b'actual private report').hexdigest(),
      'real producer finish persists only observed read and exact artifact digests')
check(io.cancelled(), 'production cancellation check observes the producer flag')
db.execute("UPDATE stu_deep_research_runs SET status='running',cancel_requested=0,worker_pid=?",(os.getpid()+1,))
check(io.cancelled(), 'a worker whose producer was taken over cannot continue')
jobs.notify=lambda *a:True
try:
    io.finish('done','late report from old worker',[],None)
finally:
    jobs.notify=original_notify
row=dict(db.execute('SELECT * FROM stu_deep_research_runs WHERE id=42').fetchone())
check(row['status']=='running' and row['report_md']=='actual private report', 'late finish cannot overwrite another worker PID')
db.execute('UPDATE stu_deep_research_runs SET worker_pid=?',(os.getpid(),))
io.conn=Connection([{'status':'waiting_tool','source_id':9,'cancel_requested_at':None}])
check(not io.cancelled(), 'owned live producer and parent can continue')
db.close()
print('CoreAI async worker journal: observed reads, private digests, restart, source fencing and fixed CLI notifications OK')
