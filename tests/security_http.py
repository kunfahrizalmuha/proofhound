"""Security checks over HTTP against a local copy with a throwaway database (standard library Python 3):

    python tests/security_http.py

It starts `php -S` on 127.0.0.1:8239 with DB_PATH pointing at a temporary file, a lookup limit of 3 and the
scheduler flag on, runs the checks, then stops the server. The secret it needs (CRON_SECRET) is read from .env
and never printed. Each check matches a finding in AUDIT.md (the number in brackets)."""
import json
import os
import re
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PORT = 8239
BASE = 'http://127.0.0.1:%d' % PORT
passed = failed = 0


def check(name, ok, detail=''):
    global passed, failed
    if ok:
        passed += 1
    else:
        failed += 1
    print(('  ok    ' if ok else '  FAIL  ') + name + ('' if ok or not detail else '  (' + str(detail)[:200] + ')'))


def req(path, method='GET', body=None, headers=None):
    data = body.encode() if isinstance(body, str) else body
    r = urllib.request.Request(BASE + path, data=data, method=method, headers=headers or {})
    try:
        with urllib.request.urlopen(r, timeout=90) as resp:
            return resp.status, resp.read().decode('utf-8', 'replace'), dict(resp.headers)
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace'), dict(e.headers)


secret = ''
for line in open(os.path.join(ROOT, '.env'), encoding='utf-8'):
    m = re.match(r'^CRON_SECRET=(.*)$', line.strip())
    if m:
        secret = m.group(1).strip().strip('"')

db = os.path.join(tempfile.gettempdir(), 'proofhound-http-%d.sqlite' % os.getpid())
env = dict(os.environ, DB_PATH=db, RATE_LOOKUP_PER_10MIN='3', PH_SCHEDULER='1')
srv = subprocess.Popen(['php', '-S', '127.0.0.1:%d' % PORT, '-t', 'public', 'public/index.php'], cwd=ROOT, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(50):
        try:
            if req('/robots.txt')[0] == 200:
                break
        except Exception:
            time.sleep(0.2)

    # [3] The Telegram webhook needs the secret header.
    upd = json.dumps({'update_id': 1, 'message': {'chat': {'id': 1}, 'text': '/start'}})
    check('[3] webhook without the secret header is refused', req('/api/telegram', 'POST', upd, {'Content-Type': 'application/json'})[0] == 403)
    check('[3] webhook with a wrong secret is refused', req('/api/telegram', 'POST', upd, {'Content-Type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': 'x' * 40})[0] == 403)

    # [6] and [5] Fresh lookups share a budget per visitor, and a forged X-Forwarded-For does not reset it.
    sig = '5' * 88
    codes = [req('/api/verify/' + sig, headers={'X-Forwarded-For': '%d.%d.7.7, 1.1.1.1' % (20 + i, 30 + i)})[0] for i in range(4)]
    check('[6] the 4th lookup past a limit of 3 is refused, while the left part of X-Forwarded-For is forged each time', codes[:3] == [200, 200, 200] and codes[3] == 429, codes)
    check('[5] another visitor (another right-most address) is still answered', req('/api/verify/' + sig, headers={'X-Forwarded-For': '1.0.0.1'})[0] == 200)

    # [10] MCP batches are capped.
    batch = lambda n: json.dumps([{'jsonrpc': '2.0', 'id': i, 'method': 'tools/list'} for i in range(n)])
    s21 = req('/mcp', 'POST', batch(21), {'Content-Type': 'application/json'})
    s2 = req('/mcp', 'POST', batch(2), {'Content-Type': 'application/json'})
    check('[10] an MCP batch of 21 is refused', s21[0] == 400)
    check('[10] an MCP batch of 2 works', s2[0] == 200 and len(json.loads(s2[1])) == 2)

    # [13] The cron secret travels in a header, and the stream worker never gets a key from the server.
    check('[13] /api/cron ignores a secret in the URL', req('/api/cron?key=' + secret)[0] == 403)
    t = req('/api/stream/targets', 'POST', '{}', {'X-Cron-Secret': secret, 'Content-Type': 'application/json'})
    check('[13] the stream worker endpoint answers with the header and hands out no API key', t[0] == 200 and 'cg_key' not in t[1] and 'CG-' not in t[1], t[0])

    # Page visits never start agent work where a scheduler runs the loop.
    check('scheduler: /api/tick does nothing when PH_SCHEDULER=1', json.loads(req('/api/tick', 'POST', '')[1]).get('scheduler') is True)

    # [2] A forged X-Forwarded-Host never reaches links.
    home = req('/', headers={'X-Forwarded-Host': 'evil.example'})
    check('[2] X-Forwarded-Host does not appear in the page', 'evil.example' not in home[1])

    # [7] The public agent log never shows chat questions (a chat can hold a shared wallet).
    import sqlite3
    con = sqlite3.connect(db)
    now = int(time.time())
    for rid, src, title in [('chattest01', 'chat', 'PRIVATE CHAT QUESTION 7731'), ('webtest001', 'web', 'PUBLIC QUESTION 7731')]:
        con.execute("INSERT INTO runs (id, kind, query, title, status, source, created_at, report) VALUES (?, 'ask', 'q', ?, 'done', ?, ?, '{}')", (rid, title, src, now))
        con.execute("INSERT INTO activity (kind, message, run_id, data, created_at) VALUES ('ask', ?, ?, '{}', ?)", (title, rid, now))
    con.commit()
    con.close()
    log = req('/agent')[1]
    check('[7] the agent log leaves out chat questions and keeps public ones', 'PRIVATE CHAT QUESTION 7731' not in log and 'PUBLIC QUESTION 7731' in log)

    # Private files are outside the web root.
    paths = ['/.env', '/data/proofhound.sqlite', '/src/Web.php', '/deploy/railway/start.sh', '/Dockerfile', '/.git/config', '/tests/security_unit.php', '/.ENV']
    bad = [p for p in paths if req(p)[0] == 200 and ('CG_API_KEY' in req(p)[1] or '<?php' in req(p)[1] or 'SQLite' in req(p)[1])]
    check('private files are never served (%d paths)' % len(paths), not bad, bad)

    # Security headers.
    h = {k.lower(): v for k, v in home[2].items()}
    check('security headers: CSP, nosniff, frame denial, referrer policy', "script-src 'self'" in h.get('content-security-policy', '') and h.get('x-content-type-options') == 'nosniff' and h.get('x-frame-options') == 'DENY' and 'referrer-policy' in h)
finally:
    srv.terminate()
    srv.wait(timeout=10)
    for f in (db, db + '-wal', db + '-shm'):
        try:
            os.remove(f)
        except OSError:
            pass

print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
