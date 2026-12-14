// Pay for a Proofhound report like an agent would: no SDK, no dependencies.
//   node pay.mjs "https://<host>/api/paid/report?q=BONK" ./payer.json [rpc]
// payer.json is a solana-keygen file (a JSON array of 64 bytes) holding SOL on the network the 402 names.
// The flow has been run end to end on devnet and on mainnet: 402 with the terms, a transfer carrying the
// reference, then the report with X-PAYMENT-RESPONSE.
import { readFileSync } from 'node:fs';
import { createPrivateKey, sign } from 'node:crypto';

const [url, keyFile, rpcArg] = process.argv.slice(2);
if (!url || !keyFile) {
  console.error('Usage: node pay.mjs "<report url>" <keypair.json> [rpc url]');
  process.exit(1);
}
const A = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
function b58e(bytes) {
  const d = [0];
  for (const b of bytes) { let c = b; for (let j = 0; j < d.length; j++) { c += d[j] << 8; d[j] = c % 58; c = (c / 58) | 0; } while (c) { d.push(c % 58); c = (c / 58) | 0; } }
  let out = ''; for (let k = 0; k < bytes.length && bytes[k] === 0; k++) out += '1';
  for (let q = d.length - 1; q >= 0; q--) out += A[d[q]];
  return out;
}
function b58d(s) {
  const b = [0];
  for (const ch of s) { let c = A.indexOf(ch); if (c < 0) throw new Error('bad base58'); for (let j = 0; j < b.length; j++) { c += b[j] * 58; b[j] = c & 255; c >>= 8; } while (c) { b.push(c & 255); c >>= 8; } }
  for (let k = 0; k < s.length && s[k] === '1'; k++) b.push(0);
  return Uint8Array.from(b.reverse());
}
const u32 = (n) => { const b = Buffer.alloc(4); b.writeUInt32LE(n); return b; };
const u64 = (n) => { const b = Buffer.alloc(8); b.writeBigUInt64LE(BigInt(n)); return b; };
async function rpc(endpoint, method, params) {
  const r = await fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }) });
  const j = await r.json();
  if (j.error) throw new Error(method + ': ' + j.error.message);
  return j.result;
}

const secret = Uint8Array.from(JSON.parse(readFileSync(keyFile, 'utf8')));
const payer = secret.slice(32, 64);
const key = createPrivateKey({ key: Buffer.concat([Buffer.from('302e020100300506032b657004220420', 'hex'), Buffer.from(secret.slice(0, 32))]), format: 'der', type: 'pkcs8' });

// 1. Ask for the report: expect 402 with payment requirements.
let res = await fetch(url, { headers: { Accept: 'application/json' } });
if (res.status !== 402) { console.log(res.status, await res.text()); process.exit(0); }
const req = (await res.json()).accepts[0];
const rpcUrl = rpcArg || (req.network === 'solana' ? 'https://api.mainnet-beta.solana.com' : 'https://api.' + req.network.replace('solana-', '') + '.solana.com');
console.log('402: pay', Number(req.maxAmountRequired) / 1e9, 'SOL to', req.payTo, 'on', req.network, 'reference', req.extra.reference);

// 2. Build and sign a legacy transfer with the reference as a read-only account.
const bh = (await rpc(rpcUrl, 'getLatestBlockhash', [{ commitment: 'confirmed' }])).value.blockhash;
const keys = [payer, b58d(req.payTo), b58d(req.extra.reference), new Uint8Array(32)];
const msg = Buffer.concat([
  Buffer.from([1, 0, 2, keys.length]), ...keys.map((k) => Buffer.from(k)), Buffer.from(b58d(bh)),
  Buffer.from([1, 3, 3, 0, 1, 2, 12]), u32(2), u64(req.maxAmountRequired),
]);
const sig = sign(null, msg, key);
const tx = Buffer.concat([Buffer.from([1]), sig, msg]).toString('base64');
// The blockhash is at 'confirmed', so the preflight check must be too (the default, 'finalized', can reject
// a fresh blockhash as not found on mainnet).
const signature = await rpc(rpcUrl, 'sendTransaction', [tx, { encoding: 'base64', preflightCommitment: 'confirmed', maxRetries: 5 }]);
console.log('sent', signature);
for (let i = 0; i < 30; i++) {
  await new Promise((r) => setTimeout(r, 1500));
  const st = (await rpc(rpcUrl, 'getSignatureStatuses', [[signature]])).value[0];
  if (st && (st.confirmationStatus === 'confirmed' || st.confirmationStatus === 'finalized')) { if (st.err) throw new Error('transfer failed'); break; }
}

// 3. Repeat the request with the payment header.
res = await fetch(url, { headers: { Accept: 'application/json', 'X-PAYMENT': Buffer.from(JSON.stringify({ reference: req.extra.reference })).toString('base64') } });
const body = await res.json();
console.log(res.status, res.headers.get('x-payment-response') ? JSON.parse(Buffer.from(res.headers.get('x-payment-response'), 'base64').toString()) : '');
console.log(body.content ? body.content[0].text.slice(0, 600) : body);
console.log('payer', b58e(payer));
