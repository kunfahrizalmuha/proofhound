// Proofhound plugin for Solana Agent Kit (v2 plugin shape: methods + actions).
// Gives an agent Proofhound's Check before you buy (the Swap Guard), which answers
// ALLOW (looks OK to buy), WARN (be careful) or BLOCK (do not buy) with reasons,
// a guarded trade that refuses BLOCK, and the Token check, where every number comes with its source.
import { z } from 'zod';

const SOL = 'So11111111111111111111111111111111111111112';

function baseUrl(agent) {
  const cfg = (agent && agent.config) || {};
  return String(cfg.PROOFHOUND_URL || process.env.PROOFHOUND_URL || 'http://127.0.0.1:8118').replace(/\/$/, '');
}

async function getJson(url, init) {
  const res = await fetch(url, init);
  const body = await res.json().catch(() => ({}));
  if (!res.ok && !body.decision) throw new Error(body.error || `Proofhound answered HTTP ${res.status}`);
  return body;
}

// Check before you buy: `amountSol` SOL of `tokenMint`.
export async function proofhoundGuard(agent, tokenMint, amountSol = 1) {
  const url = `${baseUrl(agent)}/api/guard?mint=${encodeURIComponent(tokenMint)}&amount=${encodeURIComponent(amountSol)}`;
  return getJson(url);
}

// Token check through the Proofhound MCP endpoint; returns text with evidence tags plus structured fields.
export async function proofhoundInvestigate(agent, query) {
  const body = await getJson(`${baseUrl(agent)}/mcp`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'investigate_token', arguments: { query } } }),
  });
  if (body.error) throw new Error(body.error.message);
  const r = body.result;
  if (r.isError) throw new Error(r.content[0].text);
  return { ...r.structuredContent, text: r.content[0].text };
}

// Buy only if the guard does not block. Uses the agent's own trade method.
export async function guardedTrade(agent, outputMint, amountSol, slippageBps = 100) {
  const g = await proofhoundGuard(agent, outputMint, amountSol);
  if (!g.ok) throw new Error(g.error || 'Proofhound could not check this trade');
  if (g.decision === 'BLOCK') {
    const why = g.checks.filter(c => c.status === 'fail').map(c => c.check).join(', ');
    const err = new Error(`Blocked by Proofhound: ${why}. Report: ${g.report}`);
    err.guard = g;
    throw err;
  }
  const trade = agent.methods && (agent.methods.trade || agent.methods.tradeToken);
  if (typeof trade !== 'function') throw new Error('No trade method on this agent. Install the token plugin.');
  const signature = await trade(agent, outputMint, amountSol, SOL, slippageBps);
  return { signature, guard: g };
}

const guardAction = {
  name: 'PROOFHOUND_GUARD_SWAP',
  similes: ['check before you buy', 'check a buy', 'check a token before buying', 'is this swap safe', 'guard this trade', 'pre-trade check', 'should I buy this token'],
  description: 'Check before you buy: before buying a Solana token with SOL, ask Proofhound for ALLOW (looks OK to buy), WARN (be careful) or BLOCK (do not buy). It quotes the exact trade on Jupiter, compares the fill with the CoinGecko onchain price, reads mint and freeze authority on Solana and tests that the token can be sold back. Never trade on BLOCK.',
  examples: [[{
    input: { tokenMint: 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', amountSol: 1 },
    output: { status: 'success', decision: 'ALLOW', report: 'https://example.com/r/abc123' },
    explanation: 'Every guard check passed for a 1 SOL buy of JUP.',
  }]],
  schema: z.object({ tokenMint: z.string().min(32).max(44), amountSol: z.number().positive().max(100).default(1) }),
  handler: async (agent, input) => {
    try {
      const g = await proofhoundGuard(agent, input.tokenMint, input.amountSol ?? 1);
      return { status: 'success', decision: g.decision, checks: g.checks, report: g.report, blink: g.blink, figuresTraced: `${g.grounding.traced}/${g.grounding.figures}` };
    } catch (e) {
      return { status: 'error', message: e.message };
    }
  },
};

const investigateAction = {
  name: 'PROOFHOUND_INVESTIGATE_TOKEN',
  similes: ['token check', 'is this token safe', 'research a token', 'due diligence', 'is this token a rug', 'check token risk'],
  description: 'Token check on a Solana token with live CoinGecko and Solana data. Returns a risk level (Low, Moderate, High or Critical, from a score of 0 to 100 where higher is riskier) and a memo in which every figure has an evidence tag pointing to the API response it came from.',
  examples: [[{
    input: { query: 'BONK' },
    output: { status: 'success', risk_level: 'Low', risk_score: 5 },
    explanation: 'BONK passed the mint, freeze, liquidity and sell-back checks.',
  }]],
  schema: z.object({ query: z.string().min(2) }),
  handler: async (agent, input) => {
    try {
      const r = await proofhoundInvestigate(agent, input.query);
      return { status: 'success', ...r };
    } catch (e) {
      return { status: 'error', message: e.message };
    }
  },
};

const ProofhoundPlugin = {
  name: 'proofhound',
  methods: { proofhoundGuard, proofhoundInvestigate, guardedTrade },
  actions: [guardAction, investigateAction],
  initialize(agent) {
    this.agent = agent;
  },
};

export default ProofhoundPlugin;
