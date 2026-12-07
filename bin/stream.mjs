// Real-time watchlist over the CoinGecko WebSocket (OnchainSimpleTokenPrice).
// Run: node bin/stream.mjs   (needs Node 22+; reads CRON_SECRET and CG_API_KEY from .env)
// It asks the PHP app which mints are watched, streams their prices, and when a
// move or liquidity drop crosses the tightest rule for a mint, hands the tick to
// the app, which applies every watcher's rule, writes alerts and investigates.
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const env = {};
try {
  for (const line of readFileSync(join(root, '.env'), 'utf8').split(/\r?\n/)) {
    const m = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/);
    if (m) env[m[1]] = m[2].replace(/^["']|["']$/g, '');
  }
} catch { /* rely on process.env */ }
const get = (k, d) => process.env[k] || env[k] || d;
const APP = get('STREAM_APP_URL', 'http://127.0.0.1:8118').replace(/\/$/, '');
const SECRET = get('CRON_SECRET', '');
if (!SECRET) { console.error('CRON_SECRET is not set'); process.exit(1); }
const CG_KEY = get('CG_API_KEY', '');
const IDENT = JSON.stringify({ channel: 'OnchainSimpleTokenPrice' });

let targets = new Map();
let ws = null;
let ticks = 0;
let backoff = 1000;
const log = (...a) => console.log(new Date().toISOString().slice(11, 19), ...a);
const post = (path, body) => fetch(`${APP}/api/stream/${path}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Cron-Secret': SECRET }, body: JSON.stringify(body || {}) }).then(r => r.json()).catch(e => ({ ok: false, error: String(e) }));

async function loadTargets() {
  const r = await post('targets');
  if (!r.ok) { log('could not load targets', r.error || ''); return null; }
  const next = new Map();
  for (const t of r.targets) {
    const old = targets.get(t.mint);
    next.set(t.mint, { ...t, ref: old && old.ref ? old.ref : t.ref, liqRef: old && old.liqRef ? old.liqRef : t.liq });
  }
  targets = next;
  return r;
}

function setTokens() {
  if (!ws || ws.readyState !== 1) return;
  const list = [...targets.keys()].slice(0, 100).map(m => 'solana:' + m);
  ws.send(JSON.stringify({ command: 'message', identifier: IDENT, data: JSON.stringify({ 'network_id:token_addresses': list, action: 'set_tokens' }) }));
  log('streaming', list.length, 'tokens');
}

async function onTick(d) {
  const t = targets.get(d.ta);
  if (!t || typeof d.p !== 'number') return;
  ticks++;
  if (!t.ref) { t.ref = d.p; t.liqRef = d.tr; return; }
  const move = (d.p / t.ref - 1) * 100;
  const liqDrop = t.liqRef && typeof d.tr === 'number' ? (d.tr / t.liqRef - 1) * 100 : 0;
  if (Math.abs(move) >= t.move || liqDrop <= -t.liq_drop) {
    log('threshold', d.ta.slice(0, 6), 'move', move.toFixed(2) + '%', 'liq', liqDrop.toFixed(2) + '%');
    const r = await post('hit', { mint: d.ta, price: d.p, liq: d.tr });
    log('app:', JSON.stringify(r));
    if (r.ok && r.alerts > 0) { t.ref = d.p; t.liqRef = d.tr; }
  }
}

async function connect() {
  const r = await loadTargets();
  if (!r) { setTimeout(connect, 15000); return; }
  if (!CG_KEY) { log('CG_API_KEY is not set for the worker'); return; }
  const param = r.plan === 'demo' ? 'x_cg_demo_api_key' : 'x_cg_pro_api_key';
  ws = new WebSocket(`wss://stream.coingecko.com/v1?${param}=${encodeURIComponent(CG_KEY)}`);
  ws.onopen = () => { backoff = 1000; ws.send(JSON.stringify({ command: 'subscribe', identifier: IDENT })); };
  ws.onmessage = (m) => {
    let d; try { d = JSON.parse(String(m.data)); } catch { return; }
    if (d.type === 'confirm_subscription') setTokens();
    else if (d.c === 'G1') onTick(d);
  };
  ws.onclose = () => { log('socket closed, reconnecting in', backoff / 1000, 's'); setTimeout(connect, backoff); backoff = Math.min(backoff * 2, 60000); };
  ws.onerror = () => {};
}

setInterval(async () => { await loadTargets(); setTokens(); }, 60000);
setInterval(() => { post('beat', { ticks, mints: targets.size, connected: !!ws && ws.readyState === 1 }); ticks = 0; }, 60000);
setTimeout(() => post('beat', { ticks, mints: targets.size, connected: !!ws && ws.readyState === 1 }), 8000);
connect();
log('Proofhound stream worker started against', APP);
