// Runs the plugin against a live Proofhound server with a fake agent (no keys, no funds).
import plugin, { guardedTrade } from './index.js';

const agent = { config: { PROOFHOUND_URL: process.env.PROOFHOUND_URL || 'http://127.0.0.1:8118' }, methods: { trade: async () => 'SIMULATED_SIGNATURE' } };
plugin.initialize(agent);
const guard = plugin.actions.find(a => a.name === 'PROOFHOUND_GUARD_SWAP');
const input = guard.schema.parse({ tokenMint: 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', amountSol: 0.5 });
const g = await guard.handler(agent, input);
console.log('guard action:', g.status, g.decision, g.figuresTraced, g.report);
const inv = await plugin.actions.find(a => a.name === 'PROOFHOUND_INVESTIGATE_TOKEN').handler(agent, { query: 'BONK' });
console.log('investigate action:', inv.status, inv.risk_level, inv.risk_score, `${inv.traced}/${inv.figures}`);
const t = await guardedTrade(agent, 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 0.5);
console.log('guardedTrade on JUP:', t.signature, t.guard.decision);
const risky = process.argv[2];
if (risky) {
  try { await guardedTrade(agent, risky, 1); console.log('guardedTrade on risky token: traded'); }
  catch (e) { console.log('guardedTrade on risky token refused:', e.message.slice(0, 140)); }
}
