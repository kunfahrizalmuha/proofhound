# Proofhound vocabulary

One set of names for the website, the Telegram bot, the guides, the MCP tool descriptions and the README. The audience is people new to crypto, so the plain name comes first. URLs, slugs, bot commands, callback data, MCP tool names, API fields and CSS or data attributes never change; only the words people read do.

## Features

| Old name | Name to use | Short form (buttons, nav) |
|---|---|---|
| Due diligence, Investigate | Token check | Check a token, Is this token safe? |
| Swap Guard | Check before you buy | Check a buy |
| Guard decisions Allow, Warn, Block | Looks OK to buy, Be careful, Do not buy | same |
| Wallet X-ray | Wallet scan | Scan a wallet |
| Watchlist, Watch | Alerts | Alerts, Alert me |
| Demo account | Practice account (pretend money, real prices) | Practice account |
| Trading agent (rule-based) | Rule robot | Robots (the page with both) |
| AI trader | AI robot | AI robot |
| Both traders together | the practice robots | Robots |
| Autopilot | Autopilot (a robot that trades your practice account) | Autopilot |
| Operator agent, Ask anything | Ask a question | Ask |
| AI chat, assistant | Chat (a conversation with Proofhound; each new chat starts with a fresh memory) | Chat |
| Sharing a wallet with a chat | Share your wallet with this chat (read only; trades still need Approve and your signature) | Share wallet, Stop sharing |
| Pending action in chat | Waiting for your approval | Approve, Not now |
| Market regime | Market mood (confident, mixed or nervous; risk-on, neutral or risk-off) | Market mood |
| Pool scout, Scout | New tokens, checked | New tokens |
| Smart money | Smart money (wallets with a good record) | Smart money |
| Narrative radar | Hot themes | Hot themes |
| Peg check | Stablecoin check | Stablecoin check |
| Market brief | Today's summary | Today's summary |
| Market pulse | Prices now | Prices now |
| Post-mortem | Why it crashed | Why it crashed |
| Dossier | Token history | History |
| Backtest | Test the robot's rules | Test the rules |
| Onchain verdict, attestation | Verdict saved on Solana | Saved verdict |
| Receipt, verify a receipt | Receipt on Solana, Was a report changed? | Check a receipt |
| Grounding benchmark | Honesty test | Honesty test |
| Track record | How the calls turned out | Track record |
| Agent log | What the agent did | Agent log |
| One-tap exit | Sell a token (one-tap exit) | Sell |
| Limit order, DCA | Buy later at a price (limit order), buy in parts on a schedule (DCA) | Limit or DCA |
| Words explained (bot /words) | Words explained | Words explained |
| Mega menu, feature list | Menu (every feature, grouped by what you want to do) | Menu |
| Evidence view, expert mode | Research mode (on: every number shows its source; off: the simple view) | Research, Simple |
| Chat cards, panels | What each agent found (a card per agent in a chat answer) | Ask next about |
| Group guard, scam shield | Telegram group guard (the bot answers every token posted in a group) | Group guard |
| Copy-trade guard, copy watch | Follow a wallet's buys (each new buy gets a Check before you buy) | Follow its buys, Alert me when it buys |
| Rug alarm | Rug alarm for your wallets (money pulled from the pools of tokens a followed wallet holds) | Rug alarm |
| Weekly card | Weekly wallet report card | Report card |
| Oracle, signed price | Signed prices for other agents | Signed price |
| Share post, X post | Post with its sources | Write a post, Share as a post |

## The extra agents

Twenty-one agents plug into one registry, so each is on the website (/skills and /s/{kind}), in the bot, in the chat and on the MCP server at once.

| Kind | Name to use |
|---|---|
| regime | Market mood |
| derivs | Futures bets |
| listings | New coins |
| venues | Best place to sell |
| xstocks | Stocks on Solana |
| treasuries | Companies holding SOL |
| whales | Whale watch |
| nft | NFT check |
| coach | Portfolio coach |
| timemachine | What if I had bought |
| liquidity | Rug pull watch (money added to or taken out of a token's trading pools) |
| traders | Top traders (the wallets that made or lost the most on a token) |
| trail | Money trail (where a wallet's money came from and where it went) |
| trades | Wallet trades (what a wallet has been buying and selling) |
| supply | Supply check (how many tokens exist, how many are in circulation, and whether more can be printed) |
| swings | Price swings (how far the price moves on a typical day and on a bad one) |
| chart | Chart check (trend, averages, RSI, support and resistance in plain words) |
| network | Network check (how busy Solana is and what a swap costs in fees) |
| dexes | Busiest DEXes (the Solana trading apps with the most trading) |
| launchpad | About to graduate (launchpad tokens close to leaving their bonding curve) |
| graduated | Just graduated (the newest graduations, each checked in its first hours) |

## Words

- Every number "comes with its source"; a report is "100% grounded" when every figure is traced.
- Risk levels: Low, Moderate, High, Critical; the score runs 0 to 100 and higher is riskier.
- DEX: a trading app on Solana where people swap tokens (Raydium, Orca, Meteora, PumpSwap). Bonding curve: the starting price formula of a launchpad such as pump.fun; a token "graduates" when the curve fills and it moves to a normal trading pool.
- Token check rules added in 1.4: Money in the pool locked (money that cannot be pulled out of the main pool), Selling works from a real wallet (a real holder's sale, simulated on Solana).
- Liquidity: the money in trading pools. Market cap, holders, mint authority (printing new tokens), freeze authority (freezing your tokens), honeypot (you can buy but not sell): explain once, then use the plain phrase.
- No en or em dashes anywhere.

## Facts (December 2026)

- 64 entries in the A to Z catalog (/skills), each with a guide; 21 of them are the extra agents above.
- 39 MCP tools, 56 bot commands plus 3 for groups, 232 risk checks across the agents, 23 Token check rules, 53 CoinGecko REST endpoints plus CoinGecko's MCP server in the chat, 161 offline tests plus 22 security unit checks, 18 security HTTP checks and the live checks.
- Live at https://proofhound.up.railway.app (one Railway service, PHP 8.3); the code is at https://github.com/kunfahrizalmuha/proofhound.
- `php bin/proofhound.php dryrun` simulates every feature that moves funds on mainnet without funds, signs with throwaway keys, simulates receipts and attestations on devnet, and runs the practice account end to end.
- Receipts and attestations are sent on Solana mainnet since December 15, 2026 (earlier ones on devnet still verify); a paid report over x402 was bought end to end on mainnet (and earlier on devnet).
- Nothing has been sent on mainnet with real funds; mainnet paths are proven by simulation.
