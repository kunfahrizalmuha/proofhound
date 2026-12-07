"""Read-only checks against the live site (standard library Python 3). Nothing is written and nothing is spent:

    python tests/verify_live.py                                   # https://proofhound.up.railway.app
    python tests/verify_live.py https://your-host
    COINGECKO_API_KEY=CG-... python tests/verify_live.py          # adds an independent price cross-check

It checks that the site runs, that private files are not served, the security headers, the webhook and MCP
protections, that the newest reports trace every figure, and that their receipts on Solana match. With a CoinGecko
key it also reads CoinGecko directly, sharing no code with the app, and compares a price the site shows."""
import json
import os
import re
import sys
import urllib.error
import urllib.request

BASE = (sys.argv[1] if len(sys.argv) > 1 else 'https://proofhound.up.railway.app').rstrip('/')
UA = {'User-Agent': 'proofhound-verify-live'}
passed = failed = 0


def check(name, ok, detail=''):
    global passed, failed
    if ok:
        passed += 1
    else:
        failed += 1
    print(('  ok    ' if ok else '  FAIL  ') + name + ('' if ok or not detail else '  (' + str(detail)[:200] + ')'))


def req(path, method='GET', body=None, headers=None, base=None):
    data = body.encode() if isinstance(body, str) else body
    r = urllib.request.Request((base or BASE) + path, data=data, method=method, headers=dict(UA, **(headers or {})))
    try:
        with urllib.request.urlopen(r, timeout=60) as resp:
            return resp.status, resp.read().decode('utf-8', 'replace'), {k.lower(): v for k, v in resp.headers.items()}
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace'), {k.lower(): v for k, v in e.headers.items()}


print('Live site: ' + BASE)

# It runs.
code, body, _ = req('/api/health')
h = json.loads(body) if code == 200 else {}
check('health: CoinGecko answers, PHP 8 in the container', h.get('ok') is True and h.get('coingecko') is True and str(h.get('php', '')).startswith('8.'), body[:120])
for p in ['/', '/skills', '/chat', '/trader', '/scout', '/receipts', '/method', '/eval', '/sitemap.xml', '/robots.txt']:
    c = req(p)[0]
    check('page %s answers 200' % p, c == 200, c)

# Private files are outside the web root.
paths = ['/.env', '/.ENV', '/data/proofhound.sqlite', '/data/agent-key.json', '/src/Web.php', '/bin/proofhound.php', '/deploy/railway/start.sh', '/Dockerfile', '/.git/config', '/tests/security_unit.php', '/README.md', '/AUDIT.md', '/composer.json']
leaks = []
for p in paths:
    c, b, _ = req(p)
    if c == 200 and re.search(r'CG_API_KEY|<\?php|SQLite format|#!/usr/bin/env|\[core\]|^\s*\[\s*\d', b):
        leaks.append(p)
check('%d private paths are never served' % len(paths), not leaks, leaks)

# Security headers.
_, _, hd = req('/')
check('security headers: CSP, HSTS, nosniff, frame denial, referrer policy',
      "script-src 'self'" in hd.get('content-security-policy', '') and 'max-age' in hd.get('strict-transport-security', '')
      and hd.get('x-content-type-options') == 'nosniff' and hd.get('x-frame-options') == 'DENY' and 'referrer-policy' in hd)

# Webhook, scheduler and MCP protections.
check('the Telegram webhook refuses a request without its secret header', req('/api/telegram', 'POST', '{"update_id":1}', {'Content-Type': 'application/json'})[0] == 403)
check('page visits never start agent work (the container runs the scheduler)', json.loads(req('/api/tick', 'POST', '')[1]).get('scheduler') is True)
batch = json.dumps([{'jsonrpc': '2.0', 'id': i, 'method': 'tools/list'} for i in range(21)])
check('an MCP batch over 20 messages is refused', req('/mcp', 'POST', batch, {'Content-Type': 'application/json'})[0] == 400)
tl = json.loads(req('/mcp', 'POST', json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list'}), {'Content-Type': 'application/json'})[1])
n_tools = len(tl.get('result', {}).get('tools', []))
check('the MCP server lists its tools (%d)' % n_tools, n_tools >= 30, n_tools)

# The newest reports trace every figure, and their receipts on Solana match.
recent = json.loads(req('/api/recent')[1]).get('items', [])
traced = [r for r in recent if r.get('figures')]
full = [r for r in traced if r['figures'] == r['grounded']]
check('newest reports trace every figure (%d of %d with figures)' % (len(full), len(traced)), traced and len(full) == len(traced), [(r['id'], r['grounded'], r['figures']) for r in traced if r['figures'] != r['grounded']])
verified = 0
for r in [x for x in recent if x.get('anchored')][:3]:
    page = req('/r/' + r['id'])[1]
    m = re.search(r'/receipt/([1-9A-HJ-NP-Za-km-z]{64,90})', page)
    if m:
        v = json.loads(req('/api/verify/' + m.group(1))[1])
        verified += 1 if v.get('match') is True else 0
check('receipts on Solana match their reports (%d of 3 checked)' % verified, verified == 3, verified)

# Signed prices: a fresh statement verifies, a changed price does not.
c, b, _ = req('/api/oracle?coin=solana')
o = json.loads(b) if c == 200 else {}
st, sig = o.get('statement'), o.get('signature', '')
ok_sig = False
bad_sig = True
if st and sig:
    v1 = json.loads(req('/api/oracle/verify', 'POST', json.dumps({'statement': st, 'signature': sig}), {'Content-Type': 'application/json'})[1])
    forged = dict(st, price_usd=str(float(st['price_usd']) * 2))
    v2 = json.loads(req('/api/oracle/verify', 'POST', json.dumps({'statement': forged, 'signature': sig}), {'Content-Type': 'application/json'})[1])
    ok_sig, bad_sig = v1.get('valid') is True, v2.get('valid') is True
check('signed price: a fresh statement from the agent key verifies, a doubled price does not', ok_sig and not bad_sig, (c, ok_sig, bad_sig))

# A post built from the newest token check keeps to 280 characters and links its report.
tok = next((r for r in recent if r.get('kind') == 'token'), None)
if tok:
    pc, pb, _ = req('/api/post/' + tok['id'])
    post = json.loads(pb) if pc == 200 else {}
    text = post.get('post', '')
    check('post with sources: at most 280 characters on X and links its report', pc == 200 and 0 < int(post.get('chars', 999)) <= 280 and ('/r/' + tok['id']) in text, (pc, post.get('chars')))
else:
    print('  skip  post check (no token check among the newest reports)')

# Independent cross-check with CoinGecko, sharing no code with the app.
key = os.environ.get('COINGECKO_API_KEY', '')
if key:
    pulse = json.loads(req('/api/pulse')[1])
    site = (pulse.get('sol') or {}).get('price')
    base = 'https://api.coingecko.com/api/v3' if os.environ.get('COINGECKO_PLAN') == 'demo' else 'https://pro-api.coingecko.com/api/v3'
    hdr = {'x-cg-demo-api-key' if base.startswith('https://api.') else 'x-cg-pro-api-key': key}
    cg = json.loads(req('/simple/price?ids=solana&vs_currencies=usd', headers=hdr, base=base)[1])
    real = cg.get('solana', {}).get('usd')
    if site and real:
        gap = abs(site - real) / real * 100
        check('SOL price on the site is within 2%% of CoinGecko read directly (%.2f%% apart)' % gap, gap <= 2.0)
    else:
        check('SOL price cross-check could read both prices', False, (site, real))
else:
    print('  skip  independent price cross-check (set COINGECKO_API_KEY to run it)')

print('\n%d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
