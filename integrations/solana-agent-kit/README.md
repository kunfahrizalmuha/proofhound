# Proofhound plugin for Solana Agent Kit

Gives a Solana Agent Kit agent Proofhound's **Check before you buy** (the Swap Guard) and the **Token check**, where every number comes with its source.

```js
import { SolanaAgentKit } from 'solana-agent-kit';
import TokenPlugin from '@solana-agent-kit/plugin-token';
import ProofhoundPlugin, { guardedTrade } from 'solana-agent-kit-plugin-proofhound';

const agent = new SolanaAgentKit(wallet, rpcUrl, { PROOFHOUND_URL: 'https://your-proofhound-host' })
  .use(TokenPlugin)
  .use(ProofhoundPlugin);

// Refuses to swap when the answer is BLOCK (do not buy).
await guardedTrade(agent, 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 0.5);
```

Actions for LLM agents:

- `PROOFHOUND_GUARD_SWAP`: Check before you buy. Answers `ALLOW` (looks OK to buy), `WARN` (be careful) or `BLOCK` (do not buy), with the reasons.
- `PROOFHOUND_INVESTIGATE_TOKEN`: Token check. A risk level from Low to Critical and a memo where every figure has an evidence tag.

Methods: `proofhoundGuard`, `proofhoundInvestigate`, `guardedTrade`.

Test against a running server: `npm install && PROOFHOUND_URL=http://127.0.0.1:8118 npm test`. The test uses a stand-in agent whose trade method returns a fake signature, so no keys or funds are involved.
