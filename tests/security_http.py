"""Security checks over HTTP against a local copy with a throwaway database (standard library Python 3):

    python tests/security_http.py

It starts `php -S` on 127.0.0.1:8239 with DB_PATH pointing at a temporary file, a lookup limit of 3 and the
scheduler flag on, runs the checks, then stops the server. It needs no keys: the server gets a random CRON_SECRET
made for this run, and the one check that needs CoinGecko is skipped, with a note, when no key is set.
Each check matches a finding in AUDIT.md (the number in brackets)."""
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


# A secret made for this run only; the server reads it from its environment, which comes before .env.
secret = os.urandom(24).hex()
has_cg = bool(os.environ.get('CG_API_KEY'))
env_file = os.path.join(ROOT, '.env')
if not has_cg and os.path.isfile(env_file):
    for line in open(env_file, encoding='utf-8'):
        if re.match(r'^CG_API_KEY=\S', line.strip()):
            has_cg = True
skipped = 0

db = os.path.join(tempfile.gettempdir(), 'proofhound-http-%d.sqlite' % os.getpid())
env = dict(os.environ, DB_PATH=db, RATE_LOOKUP_PER_10MIN='3', PH_SCHEDULER='1', CRON_SECRET=secret)
# The opcode cache is off for this throwaway server: on Windows it can fail to start when TEMP moves.
srv = subprocess.Popen(['php', '-d', 'opcache.enable=0', '-S', '127.0.0.1:%d' % PORT, '-t', 'public', 'public/index.php'], cwd=ROOT, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(50):
        try:
            if req('/robots.txt')[0] == 200:
                break
        except Exception:
            time.sleep(0.2)

    # Any address under /api/ answers in JSON, even a wrong one, so a page never shows "Unexpected token".
    st, body = req('/api/does-not-exist')[:2]
    try:
        okjson = json.loads(body).get('ok') is False
    except Exception:
        okjson = False
    check('an unknown /api/ address answers 404 in JSON', st == 404 and okjson, body[:80] if isinstance(body, str) else '')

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
    con = sqlite3.connect(db)
    for kind, msg in [('copy', 'PRIVATE COPY ALERT 991'), ('rug', 'PRIVATE RUG ALERT 991'), ('wallet', 'PRIVATE WALLET ALERT 991'), ('move', 'PUBLIC TOKEN ALERT 991')]:
        con.execute("INSERT INTO alerts (client, mint, symbol, kind, message, created_at) VALUES ('c', 'm', 'S', ?, ?, ?)", (kind, msg, now))
    con.commit()
    con.close()
    log = req('/agent')[1]
    check('[7] the agent log leaves out chat questions and keeps public ones', 'PRIVATE CHAT QUESTION 7731' not in log and 'PUBLIC QUESTION 7731' in log)
    check('[7] the agent page shows token alerts only, never wallet alerts, rug alarms or followed buys', 'PRIVATE' not in log.replace('PRIVATE CHAT', '') and 'PUBLIC TOKEN ALERT 991' in log)

    # Signed prices: only what the oracle builds is signed, and a changed field fails verification.
    check('oracle: a request without an asset is refused', req('/api/oracle', headers={'X-Forwarded-For': '2.2.2.2'})[0] == 422)
    oq = req('/api/oracle?coin=solana', headers={'X-Forwarded-For': '2.2.2.2'})
    if oq[0] == 200:
        oj = json.loads(oq[1])
        # Each check comes from another visitor address: the test server allows three lookups per visitor.
        ver = lambda st, sig, ip: json.loads(req('/api/oracle/verify', 'POST', json.dumps({'statement': st, 'signature': sig}), {'Content-Type': 'application/json', 'X-Forwarded-For': ip})[1])
        bad = dict(oj['statement'], price_usd='1')
        check('oracle: a signed price verifies, and the same signature on a changed price does not', ver(oj['statement'], oj['signature'], '3.3.3.3').get('valid') is True and ver(bad, oj['signature'], '4.4.4.4').get('valid') is False)
    elif not has_cg:
        skipped += 1
        print('  skip  oracle: a signed price verifies (needs a CoinGecko key in CG_API_KEY)')
    else:
        check('oracle: a signed price could be read (needs CoinGecko)', False, oq[0])

    # Copy-trade guard: following a wallet's buys needs a client ID and a real address, and only the owner can stop it.
    ca, cb = {'X-Client-Id': 'a' * 32, 'Content-Type': 'application/json'}, {'X-Client-Id': 'b' * 32, 'Content-Type': 'application/json'}
    check('copy-trade: following without a client ID is refused', req('/api/copy-watch', 'POST', '{}', {'Content-Type': 'application/json'})[0] == 400)
    check('copy-trade: an address that is not a wallet is refused', req('/api/copy-watch', 'POST', json.dumps({'wallet': 'not-an-address'}), ca)[0] == 422)
    added = req('/api/copy-watch', 'POST', json.dumps({'wallet': '9xTJhGFxQrcmnHRixJepUP3o2RKXBuRc7yWDqkVEe6MC'}), ca)
    cid = (json.loads(req('/api/copy-watch', headers=ca)[1]).get('wallets') or [{}])[0].get('id')
    other = json.loads(req('/api/copy-watch/%s' % cid, 'DELETE', None, cb)[1]).get('ok')
    own = json.loads(req('/api/copy-watch/%s' % cid, 'DELETE', None, ca)[1]).get('ok')
    check('copy-trade: another visitor cannot stop someone else\'s follow, the owner can', added[0] == 200 and other is False and own is True, (added[0], other, own))

    # The oracle refuses a long signature at once instead of decoding it (a slow decode could hold every worker).
    # A fresh visitor address (the right-most X-Forwarded-For entry), since the checks above used up the lookup budget.
    fresh = {'X-Forwarded-For': '1.0.0.9'}
    st = (json.loads(req('/api/oracle?coin=solana', headers=fresh)[1]) or {}).get('statement') or {'v': 1}
    t0 = time.time()
    c = req('/api/oracle/verify', 'POST', json.dumps({'statement': st, 'signature': '2' * 300000}), dict(fresh, **{'Content-Type': 'application/json'}))
    # php -S prints a startup notice for a large request body before the app runs; the answer is the JSON after it.
    body = c[1][c[1].find('{'):] if '{' in c[1] else c[1]
    check('[review 1] a 300 KB signature is refused in under two seconds', c[0] == 200 and json.loads(body).get('valid') is False and time.time() - t0 < 2.0, (c[0], body[:120], round(time.time() - t0, 2)))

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

print('\n%d passed, %d failed' % (passed, failed) + (', %d skipped (no CoinGecko key)' % skipped if skipped else ''))
sys.exit(1 if failed else 0)
