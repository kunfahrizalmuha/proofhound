// Dry run of the in-browser wallet. Runs the key and signing code of public/assets/js/account.js
// as it ships (create, encrypt with a passcode, reopen, export, import, sign) under Node's WebCrypto,
// against a mainnet swap Proofhound builds for the new address. Prints one JSON line; the PHP side
// checks the signature and has Solana verify it. Usage: node tests/wallet_dryrun.mjs <base url> <client id>
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const out = { ok: false };
try {
  const root = join(dirname(fileURLToPath(import.meta.url)), '..');
  const src = readFileSync(join(root, 'public/assets/js/account.js'), 'utf8');
  const start = src.indexOf('// ---------- base58 and bytes ----------');
  const end = src.indexOf('// ---------- wallet ----------');
  if (start < 0 || end < 0) throw new Error('The key code markers are missing from account.js.');

  const B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
  const b58 = (bytes) => {
    let n = 0n;
    for (const x of bytes) n = n * 256n + BigInt(x);
    let s = '';
    while (n > 0n) { s = B58[Number(n % 58n)] + s; n /= 58n; }
    for (const x of bytes) { if (x !== 0) break; s = '1' + s; }
    return s;
  };
  const store = {};
  const LS = { get: (k) => (k in store ? store[k] : null), set: (k, v) => { store[k] = String(v); } };
  const PH = { fromB64: (s) => new Uint8Array(Buffer.from(s, 'base64')), b58 };
  const load = new Function('PH', 'LS', 'window', 'crypto', src.slice(start, end) + '\nreturn { Keys: Keys, signTx: signTx };');
  const { Keys, signTx } = load(PH, LS, globalThis, globalThis.crypto);

  const [base, client] = process.argv.slice(2);
  const pass = 'dry-run-' + Math.random().toString(36).slice(2);
  const address = await Keys.create(pass);
  out.address = address;
  try { await Keys.open('not-the-passcode'); out.wrong_pass_rejected = false; } catch (e) { out.wrong_pass_rejected = e.message === 'Wrong passcode.'; }
  const secret = await Keys.open(pass);
  for (const k of Object.keys(store)) delete store[k];
  out.import_same_address = (await Keys.importSecret(b58(secret), pass + '-again')) === address;
  const signer = await Keys.signer(pass + '-again');

  const r = await fetch(base + '/api/account/swap', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Client-Id': client },
    body: JSON.stringify({ mode: 'mainnet', account: address, in: 'SOL', out: 'USDC', amount: 0.01 }),
  });
  const j = await r.json();
  if (!j.transaction) throw new Error('No transaction from the app: ' + (j.error || 'HTTP ' + r.status));
  const signed = await signTx(new Uint8Array(Buffer.from(j.transaction, 'base64')), signer);
  out.signed = Buffer.from(signed).toString('base64');
  out.ok = true;
} catch (e) {
  out.error = e.message;
}
console.log(JSON.stringify(out));
