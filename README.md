<p align="center">
  <img src="docs/readme-banner.png" alt="Proofhound: Solana research agents with a receipt for every number. A BONK token check rates Low risk, score 7 of 100, with 115 of 115 figures traced to a source." width="100%">
</p>

<h1 align="center">Proofhound</h1>

<p align="center">
  <b>Solana research agents that work on their own, with a receipt for every number.</b><br>
  They check any token or wallet you ask about, keep watch on new launches, rug pull signs and the wallets you follow, and trade on paper to be judged, all on live CoinGecko and Solana data: on the website, in Telegram, in a chat and over MCP.
</p>

<p align="center">
  <a href="https://proofhound.up.railway.app"><img src="https://img.shields.io/badge/Live_site-Open_Proofhound-ecd9ac?style=for-the-badge&labelColor=0a100d" alt="Live site"></a>
  <a href="https://t.me/proofhoundbot"><img src="https://img.shields.io/badge/Telegram-%40proofhoundbot-229ED9?style=for-the-badge&logo=telegram&logoColor=white" alt="Telegram bot @proofhoundbot"></a>
  <a href="https://proofhound.up.railway.app/chat"><img src="https://img.shields.io/badge/Chat-ask_in_plain_words-5ecd97?style=for-the-badge&labelColor=0a100d" alt="Chat"></a>
  <a href="#use-it-from-another-agent-mcp"><img src="https://img.shields.io/badge/MCP-39_tools-171D26?style=for-the-badge" alt="MCP server with 39 tools"></a>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/Data-CoinGecko_Pro_API-8DC63F?style=flat-square" alt="Data: CoinGecko Pro API">
  <img src="https://img.shields.io/badge/Track-AI_Agents_with_CoinGecko_Data-2F6FDE?style=flat-square" alt="Track: AI Agents with CoinGecko Data">
  <img src="https://img.shields.io/badge/Superteam_Earn-Long_Tail_hackathon-D9622B?style=flat-square" alt="Superteam Earn Long Tail hackathon">
  <img src="https://img.shields.io/badge/version-1.5.15-535861?style=flat-square" alt="Version 1.5.15">
  <a href="AUDIT.md"><img src="https://img.shields.io/badge/Audit-every_claim_tested-5ecd97?style=flat-square" alt="Audit: every claim tested"></a>
  <a href="AUDIT.md#security-review"><img src="https://img.shields.io/badge/Security_review-22_findings_fixed-5ecd97?style=flat-square" alt="Security review: 22 findings fixed"></a>
</p>

## At a glance

| | |
| --- | --- |
| **Try it** | [Live site](https://proofhound.up.railway.app), [Check BONK](https://proofhound.up.railway.app/?q=BONK), [Chat](https://proofhound.up.railway.app/chat), [Every agent, A to Z](https://proofhound.up.railway.app/skills), [Telegram bot](https://t.me/proofhoundbot), [Receipts on Solana](https://proofhound.up.railway.app/receipts) |
| **Answers** | "Is this token safe?" as Low, Moderate, High or Critical risk with the warning signs in plain words; "Should I buy this?" as Looks OK to buy, Be careful or Do not buy, priced on a real Jupiter quote and a sale simulated from a real holder's wallet; what a wallet holds, where its money came from and what it has been buying. Paste a token in a Telegram group and the bot answers there too. |
| **Agents** | 64 entries in the A to Z catalog, each with a guide. Twenty-one of them are extra agents plugged into one registry (Rug pull watch, Top traders, Money trail, Chart check, About to graduate, Just graduated and more), so each one is on the website, in the bot, in the chat and over MCP at once. 232 risk checks across the agents, each written as a sentence. |
| **Agentic** | It works with nobody watching: two paper-trading robots (one on fixed rules, one a language model with tools), the New tokens scan, About to graduate, Just graduated, Busiest DEXes, Market mood, alerts, rug alarms on the wallets you follow, alerts when a followed wallet buys, weekly wallet report cards and more schedules. Every past decision is re-priced so the agent is judged, and calibrates itself, on what happened next. |
| **Proof** | Every figure in a report opens the API response, JSON path and fetch time behind it, and a verifier refuses any figure it cannot trace. Each report's hash is signed onto Solana by the agent. [AUDIT.md](AUDIT.md) lists every claim with its evidence and the command to check it again. |
| **Solana** | Mint accounts read on chain (the chain wins over any flag), Jupiter quotes as a trade test, receipts and saved verdicts (Solana Attestation Service) written to Solana mainnet by the agent's own key, Blinks, Squads proposals, wallets connected or created in the browser and signed by the user, pay per report over x402. |
| **Built with** | PHP, SQLite and plain JavaScript, no framework and no build step. One Docker container on Railway runs the site, the agent loop and the Telegram webhook. |
| **Code** | https://github.com/kunfahrizalmuha/proofhound |

## Contents

1. [Try it as a judge: 2 minutes, nothing to install](#try-it-as-a-judge-2-minutes-nothing-to-install)
1. [What it is](#what-it-is)
2. [In plain words](#in-plain-words)
3. [Screenshots](#screenshots)
4. [Who it is for](#who-it-is-for)
5. [How it fits the track: AI Agents with CoinGecko Data](#how-it-fits-the-track-ai-agents-with-coingecko-data)
   - [The track's five suggested ideas, all built](#the-tracks-five-suggested-ideas-all-built)
6. [Features](#features)
   - [Token checks](#token-checks)
   - [Buy, sell and practise](#buy-sell-and-practise)
   - [Wallets](#wallets)
   - [Agents that watch the market](#agents-that-watch-the-market)
   - [Agents that decide and act](#agents-that-decide-and-act)
   - [Chat, alerts and the Telegram bot](#chat-alerts-and-the-telegram-bot)
   - [Trust: receipts, saved verdicts, track record and the honesty test](#trust-receipts-saved-verdicts-track-record-and-the-honesty-test)
   - [For other agents and developers](#for-other-agents-and-developers)
7. [How CoinGecko API is used](#how-coingecko-api-is-used)
8. [How Solana is used](#how-solana-is-used)
9. [Method in short](#method-in-short)
10. [Architecture](#architecture)
10. [Run it in 5 minutes](#run-it-in-5-minutes)
11. [Verify it yourself](#verify-it-yourself)
12. [Setup](#setup)
    - [Host it on Railway](#host-it-on-railway)
13. [Project layout](#project-layout)
14. [Versions](#versions)
15. [Limits](#limits)
16. [License](#license)

## Try it as a judge: 2 minutes, nothing to install

| Step | Do this | What you should see |
| --- | --- | --- |
| 1 | Open [the live site with BONK](https://proofhound.up.railway.app/?q=BONK) | A Token check in a few seconds: the risk level, each warning sign as a sentence, and a line such as "115 of 115 figures traced". The agent's steps fold away once the report is in. |
| 2 | Tap any small tag such as `E3` in that report | The CoinGecko call behind the number: the endpoint, the JSON path and when it was read. |
| 3 | In [the chat](https://proofhound.up.railway.app/chat), ask "Show the chart of PAXG" | A written answer and a card from each agent it ran (Chart check, Price swings, Token check) with charts, checks and buttons for the next question. |
| 4 | [Check a buy](https://proofhound.up.railway.app/guard) of 1 SOL of any token | Looks OK to buy, Be careful or Do not buy, priced on a real Jupiter quote. Buy from the report and the Practice account settles it with pretend money. |
| 5 | Copy the receipt signature at the end of any report into [Receipts](https://proofhound.up.railway.app/receipts) | The report's hash matches the one the agent wrote to Solana mainnet, so the report was not edited afterwards. You can also check it without trusting the site: each report's exact hashed content is at `/r/<id>/canonical`, so `curl -s https://proofhound.up.railway.app/r/<id>/canonical \| sha256sum` must print the hash in the memo. |
| 6 | Send `BONK` to [@proofhoundbot](https://t.me/proofhoundbot) on Telegram | The same check, in plain words, with buttons for the next question. |
| 7 | Ask the MCP server for its tools from a terminal: `curl -s https://proofhound.up.railway.app/mcp -H "Content-Type: application/json" -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\"}"` | The 39 tools another agent can call. |

Every claim in this README is listed with its evidence and a command to check it again in [AUDIT.md](AUDIT.md). To run Proofhound on your own machine, see [Run it in 5 minutes](#run-it-in-5-minutes); the tests need no keys.

## What it is

Proofhound is a research agent for Solana. Paste a ticker, a mint, a wallet or a DEX link. It pulls live market and onchain data from the CoinGecko API, reads the token's mint account directly on Solana, prices a real trade on Jupiter, scores the risks with fixed rules, and writes a memo where every figure carries a tag (`E7`) that opens the exact API response, JSON path and fetch time behind it. A verifier rejects any figure it cannot trace. Then the agent signs the report's hash onto Solana with its own key.

It also decides and acts. The **Rule robot** buys and sells on its own research every 15 minutes, on paper at real Jupiter quotes. The **AI robot** is a language model with tools that reads CoinGecko and proposes trades with a thesis; Proofhound throws out any thesis with a figure it cannot trace, and every buy must still pass the entry rules. Every visitor gets a **Practice account** with pretend money at real prices, or connects a mainnet wallet and signs their own trades. The **Chat** answers questions in plain words, can read the wallet you connected only after you tap Approve, and prepares trades as cards that run only when you approve them.

## In plain words

You were sent a token and want to know if it is a trap. Type its name. Proofhound answers in a few seconds: the risk level, the warning signs as sentences ("Nobody can create new tokens any more", "Selling it back costs 0.4%"), and a button for each next question: Why did it move? Check a buy. Who pulled money out of its pools? Who made money on it? Each number on the page has a small tag; tap it and you see where the number came from.

Many of the people it is for are new to crypto, so the website and the Telegram bot use plain names, and the bot explains the words it uses (/words).

## Screenshots

All taken from the live site on December 15, 2026. The moving ones are GIFs.

<p align="center"><b>Chat: one question, several agents, a card for each</b><br><img src="docs/screenshots/chat-agentic.gif" alt="Animated: the chat answers Show the chart of PAXG in plain words, then shows a card from each of three agents: Chart check with the price chart and its levels, Price swings with its checks and biggest daily moves, and Token check rating PAXG High risk with the checks it failed" width="100%"></p>

<table>
  <tr>
    <td width="50%"><b>Research mode off: the simple view</b><br><img src="docs/screenshots/research-off.gif" alt="Animated: the BONK token check in the simple view: the answer in plain words, a dotted word opening its explanation, a note that the sources are hidden, and the details folded behind one button"></td>
    <td width="50%"><b>Research mode on: every number shows its source</b><br><img src="docs/screenshots/research-on.gif" alt="Animated: the same token check with a tag on every number, a tag opened to show how the risk score is worked out, the At a glance table and the evidence ledger"></td>
  </tr>
</table>

<p align="center"><b>A report opens with its Contents: tap a line to jump there</b><br><img src="docs/screenshots/report-contents.gif" alt="Animated: the Contents list of a BONK token check and jumps to At a glance, the price chart, Holders, the Evidence ledger and the Receipt on Solana, where the agent wrote the report's hash to Solana mainnet" width="100%"></p>

<p align="center"><b>Home: ask about any token or wallet, or let the agents keep watch</b><br><img src="docs/screenshots/home.png" alt="Proofhound home page with the heading Solana research agents with a receipt for every number, the ask box, example questions and the latest report, a BONK token check" width="100%"></p>

<p align="center"><b>A Token check: the verdict, More checks, the Contents and the scorecard</b><br><img src="docs/screenshots/token-check.png" alt="BONK token check: Low risk with a score of 7 out of 100, 115 of 115 figures traced, signed on Solana, a row of More checks, the Contents list and the scorecard" width="100%"></p>

<table>
  <tr>
    <td width="50%"><b>Every figure opens its source</b><br><img src="docs/screenshots/evidence.png" alt="An evidence slip open on the BONK price, showing the CoinGecko endpoint, the JSON path and when it was read"></td>
    <td width="50%"><b>Menu: every feature in plain words</b><br><img src="docs/screenshots/menu.png" alt="The Menu sheet listing every feature grouped by what you want to do, with a search box and the Research mode switch"></td>
  </tr>
  <tr>
    <td width="50%"><b>The first visit: choose Simple or Research</b><br><img src="docs/screenshots/first-visit.png" alt="The first-visit dialog with two animated previews, Simple and Research"></td>
    <td width="50%"><b>Market now: tap a token to check it</b><br><img src="docs/screenshots/market.png" alt="The Market page with Solana prices, trending pools and CoinGecko insights"></td>
  </tr>
  <tr>
    <td width="50%"><b>Chat: an answer in plain words, then a card from each agent</b><br><img src="docs/screenshots/chat.png" alt="The chat answering Show the chart of PAXG in plain words, with a tag on each number, and the Chart check card with its price chart"></td>
    <td width="50%"><b>The two practice robots</b><br><img src="docs/screenshots/robots.png" alt="The Rule robot page: what it does, its equity, closed trades and result, next to the AI robot"></td>
  </tr>
</table>

<p align="center">
  <img src="docs/screenshots/token-mobile.png" alt="The BONK token check on a phone in the simple view" width="250">
  <img src="docs/screenshots/chat-mobile.png" alt="The PAXG chat on a phone: the end of the answer and the Chart check card with its price chart" width="250">
  <img src="docs/screenshots/menu-mobile.png" alt="The Menu on a phone, with a search box and the Research mode switch" width="250">
  <br><b>On a phone: a token check in the simple view, the chat, and the Menu</b>
</p>

## Who it is for

Someone new to crypto who was sent a token and wants a plain answer before buying. A trader who just saw a ticker in a group chat and has 30 seconds before buying. Someone deciding whether to copy a wallet. A researcher who needs numbers they can cite. A DAO or startup treasurer who wants to know if the wallet is inside policy. Each gets an answer in a few seconds, and each can check where every number came from.

## How it fits the track: AI Agents with CoinGecko Data

| What the track asks for | How Proofhound does it |
| --- | --- |
| An agent built on CoinGecko data | CoinGecko is the core of every report: 53 endpoints across the Pro and onchain (GeckoTerminal) APIs, the CoinGecko WebSocket for live alerts, and CoinGecko's official MCP server inside the chat. See [How CoinGecko API is used](#how-coingecko-api-is-used). |
| It acts, not only answers | Two robots trade practice books on their own; the Autopilot trades a visitor's practice account inside their limits; the Chat and Ask a question call any agent as a tool and prepare trades; scheduled agents post alerts; every decision is re-priced later and the rule weights calibrate on the outcomes. |
| Reliable output | Every figure is traced to a stored API response or a formula over traced figures, and the verifier refuses anything else, including the language model's text. Each report is signed onto Solana. |
| Usable by people and by other agents | A website, a Telegram bot (also in groups) and a chat in plain words; for other agents an MCP server with 39 tools, signed prices they can check on Solana, Solana Actions (Blinks), a Solana Agent Kit plugin and pay per report over x402. |

### The track's five suggested ideas, all built

| Suggested idea | Where it lives in Proofhound |
| --- | --- |
| Token due-diligence agent | **Token check** ([`/?q=BONK`](https://proofhound.up.railway.app/?q=BONK), MCP `investigate_token`, bot `/check`): 21 checks on price, liquidity, holders, the mint and freeze authority read on Solana, and a real buy and sale priced on Jupiter, written as a memo where every figure opens its source. The report's hash is signed onto Solana. |
| "Why did it move?" agent | **Why it moved**, the Why did it move? button on every token report (MCP `explain_move`, bot `/why`): the sharpest hour, the jump in trading, buyers against sellers, new pools, its sector, SOL and the news, ranked as likely causes. |
| Treasury agent for Squads multisigs | **Wallet scan** ([`/wallet`](https://proofhound.up.railway.app/wallet), MCP `xray_wallet`) tests a wallet against a policy (a cash buffer, at most a set share in one token, risky mints) and drafts a rebalance priced on Jupiter; **Team wallet (Squads)** turns that rebalance into a Squads v4 proposal that a member approves in their own wallet (`src/Squads.php`). |
| New-pool scout | **New tokens, checked** ([`/scout`](https://proofhound.up.railway.app/scout), MCP `scout_new_pools`, bot `/scout`): every 20 minutes the newest Solana pools are read on Solana and kept or dropped with a written reason, and the kept ones get a launch check. Each round is posted to Telegram when a chat is set (`TELEGRAM_CHAT_ID`). |
| Price check for agent trades | **Check before you buy** (MCP `guard_swap`) compares the exact Jupiter price with CoinGecko's and tests the sale back before a trade; the Solana Agent Kit plugin's `guardedTrade` runs it first and refuses to trade on Do not buy (`integrations/solana-agent-kit`); **Signed prices** ([`/oracle`](https://proofhound.up.railway.app/oracle), MCP `signed_price`) give another agent a CoinGecko price signed by the agent's key that it can check on Solana. |

## Features

### Token checks

Type a ticker, a name or an address. The answer comes first, in plain words; every figure carries its source.

| Feature | What happens |
| --- | --- |
| **Token suggestions while you type** | Every token box (the home page, the agent cards on `/skills`, Check before you buy, Sell, Alerts and the robot rule test) opens a list as you type: listed coins from CoinGecko search that live on Solana first, then Solana tokens found in CoinGecko's onchain pool search, each with its logo, name, CoinGecko rank or the money in its pools, and its address. Picking one runs the check on that exact token. A pasted address is looked up as a token, or offered as a wallet scan. `GET /api/suggest?q=jup`. |
| **Token check** (due diligence) | "Is this token safe?" Up to 15 CoinGecko endpoints, the mint account on Solana and Jupiter quotes, scored by 23 rules into Low, Moderate, High or Critical risk (a score from 0 to 100, higher is riskier), with a written memo, charts and tables. Each check has a plain name that says what it looks at, not whether it passed: Printing new tokens (mint authority), Freezing your tokens (freeze authority), Hidden token rules, Honeypot test, Selling it back, Selling works from a real wallet (a real holder's sale simulated on Solana, nothing sent), Money in trading pools, Money in the pool locked, Big holders, Creator's share, Real token or copycat, Bought up at launch, The creator's record and the rest. `/method` lists every token rule with its weight, data and thresholds. |
| **Token card (bot) and At a glance (web)** | Send a ticker or a contract address to the bot and it answers with one card. The verdict comes first, in plain words: the risk level, the score and which checks failed. Then price and trading (price in USD and in SOL with compact zeros, market cap, volume, liquidity and SOL in the main pool, five minute, one hour and six hour moves, buys and sells, the high), then the safety checks, each written as a sentence (whether anyone can still create more tokens or freeze yours, whether selling works, what an instant buy and sell costs), the top 10 share, the creator wallet, launch buying and copycats, then the first buyers as a grid of squares (holding, bought more, sold some, sold all), socials and links to GeckoTerminal, CoinGecko, Solscan and others. Tap a top holder's percentage to scan that wallet, with a Back button to the card; tap a first-buyer square to see that buyer: what it bought at launch, how soon, and what it holds now. The web report shows the same figures in an At a glance panel, each with its evidence tag. |
| **Why did it move?** | Finds the sharpest hour, measures the volume surge and buyer versus seller flow from real trades, checks SOL, the token's sector, new pools, trending lists and CoinGecko Insights, and ranks the drivers. |
| **First buyers at launch** (launch forensics) | For tokens under 14 days old (the Bought up at launch and The creator's record checks): the launch found through its metadata account, the launch block and the next two read on Solana, the first buyers and whether they were fresh wallets (bundles and snipers), and the deployer's stake, age and dead earlier tokens. |
| **Real token or copycat** | Finds other Solana tokens using the same ticker and fails a mint that is not the CoinGecko-listed one: the fake TOLY or PEPE your friend sent you. |
| **Holders joining or leaving, and real or fake trading** | 30 day holder count history, and the last 300 trades: how much volume comes from three wallets, or from wallets that buy and sell back (bots, wash trading). |
| **What changed** | Check a token again and the report compares risk, price, liquidity, concentration, trust score and authorities with the previous report, citing the old values from it. |
| **Compare** | "BONK vs WIF" (or three tokens): side by side on ten metrics, the safer or stronger value marked in each row. |
| **Rug pull watch** | Money added to and taken out of a token's trading pools, from CoinGecko's pool liquidity events (`/onchain/networks/solana/pools/{pool}/liquidity_events`) on its largest pools. Fails when half or more of a pool's money left in a day, warns at a fifth, names the wallet behind each withdrawal with a Scan wallet link, and says plainly which pools CoinGecko does not record (it records PumpSwap and Meteora DAMM v2, so the watch is sharpest on young tokens). |
| **Top traders** | The wallets that made the most on a token, from `/onchain/networks/solana/tokens/{mint}/top_traders` (Beta): profit taken and paper profit, what the winners paid against the price now, whether the winners are cashing out, and how the biggest buyers are doing. |
| **Supply check** | How much of a coin is in circulation and what the rest is worth at today's price, from `/coins/{id}/supply_breakdown` and the coin page, checked against the mint on Solana (`getTokenSupply`, mint authority): can more be printed, and does CoinGecko's total supply match the supply on Solana. |
| **Price swings** | How far a token's price moves on a typical day and on a bad one (one day in twenty), in dollars on a 1,000 dollar position, its deepest fall, and how closely it follows SOL and Bitcoin (correlation and beta), from daily onchain candles and `/coins/{id}/market_chart`. |
| **Chart check** | The chart in plain words from daily and hourly onchain candles: price against its twenty and fifty day averages, RSI over fourteen days, the nearest support and resistance, this week's trading against the usual week and the last day. Readings, not signals. |
| **Whale watch** | The top holders of a Solana token compared with the previous snapshot: who added, reduced, entered or left, the top ten's share, and the holder count trend. |
| **NFT check** | A Solana collection's floor trend, volume, holders per item, drawdown from its high and data freshness from `/nfts/{id}` and its market chart, or the Solana NFT board. |
| **Exit test** | Sales worth $1K, $10K and $100K quoted on Jupiter against the CoinGecko price: how big an exit the market can take. |
| **Why it crashed** (post-mortem, autonomous) | When a token the agent decided on crashes, it writes what happened: the timeline, price and liquidity against its earlier report, and the largest sellers, linked to the call it is judging. |
| **Token history** (dossier) | `/t/BONK`: every report on a token, the risk score over time, what happened after each decision and its saved verdict. |

### Buy, sell and practise

Nothing is bought before it is checked, and nothing leaves a wallet without its owner signing.

| Feature | What happens |
| --- | --- |
| **Check before you buy** (Swap Guard) | For a buy of any size: Jupiter fill versus the CoinGecko price, price impact, liquidity, mint and freeze authority on Solana, honeypot flag, Token-2022 traps and the sell-back. Answers Looks OK to buy, Be careful or Do not buy (`ALLOW`, `WARN` or `BLOCK` in the API). |
| **Guarded buy Blink** (Solana Action) | Wallets and Blink clients show buy buttons; on each request the server runs Check before you buy again and asks Jupiter to build the swap for the user's wallet only if the answer is not Do not buy. On reports, the same flow runs in the page through the Wallet Standard. |
| **Your account: practice or mainnet** | `/account`. Practice account (the old demo account): 10 SOL and 1,000 USDC of pretend money to start, more on demand, a checked swap for any token pair (CoinGecko prices, the exact Jupiter quote, a Token check on what you buy, impact and fill checks), cost basis and result per holding, full history; every swap is its own verified report and nothing is signed or sent. Mainnet: connect a Wallet Standard wallet, or create one in the browser (an Ed25519 key from WebCrypto, encrypted with your passcode, never sent to the server); the same checks run, Jupiter builds the transaction for your wallet, and you sign it. On every page the Buy and Sell buttons follow the mode you picked. |
| **Sell a token** (one-tap exit) | `/exit` and a Blink: reads your balance, quotes selling 25, 50 or 100 percent, warns on a large price impact and builds the sale for your wallet. Alerts carry the link. |
| **Buy later at a price, or in parts** (limit order and DCA) | Jupiter Trigger and Recurring orders built only after Check before you buy allows the token; open orders are checked again and flagged when a newer report turns against the token, with a one-signature cancel. |
| **Best place to sell** | One coin across centralized exchanges and Solana DEXes from `/coins/{id}/tickers` with depth: price gap, spreads, cost to move the price, exchange trust, and real Jupiter exit quotes, ranked by what a sale would cost. |
| **Network check** | Is Solana busy right now: transactions per second and block time for the last ten minutes against two hours (`getRecentPerformanceSamples`), priority fees for a Jupiter swap, and what a typical swap costs in dollars at CoinGecko's SOL price. |
| **What if I had bought** | What a past purchase would be worth today, lump sum against weekly or monthly buying, set against Bitcoin and Solana, from `/coins/{id}/market_chart/range` and `/coins/{id}/history`. |

### Wallets

Any Solana wallet, read only.

| Feature | What happens |
| --- | --- |
| **Wallet scan** (Wallet X-ray) | Connect Phantom, Solflare or Backpack, or paste any address. Values every position, tests it against your treasury policy (stablecoin floor, single-token cap, exit size versus DEX liquidity), screens the largest tokens for live mint or freeze authority, and drafts a rebalance priced on Jupiter. In the bot, tapping a token in the scan runs a Token check on it. Read-only: it never asks for a signature. |
| **Money trail** | Where a wallet's money came from and where it went over the last 30 days, from `/onchain/networks/solana/wallets/{address}/transfers` valued with CoinGecko onchain prices: money in against money out, the addresses it deals with most, the largest transfers and the likely funder. A token mint, token account or program is refused with a plain message. |
| **Wallet trades** | What a wallet has been buying and selling, from `/onchain/networks/solana/wallets/{address}/trades`: buys against sells, trades a day (a person or a bot), the DEXes it uses, and a quick token check on the three tokens it bought most, so you see what copying it would mean. |
| **Portfolio coach** | A check-up of a wallet or the practice account: value, results, concentration, stablecoin buffer, recent Proofhound verdicts on what you hold, and the headlines that touch it. |
| **Squads v4 proposals** | A Wallet scan's draft rebalance becomes a real multisig proposal: the vault's Jupiter swap, the proposal and the member's approval in one transaction. |

### Agents that watch the market

Most of these run on their own schedules and post what is new since their last run.

| Feature | What happens |
| --- | --- |
| **Market mood** (market regime, autonomous) | Every hour: total market cap against its twenty and fifty day averages, drawdown, volume, SOL relative strength and Bitcoin dominance from `/global` and `/global/market_cap_chart` decide whether the market is confident (risk-on), mixed (neutral) or nervous (risk-off). Both robots and the Autopilot take no new buys while it is nervous. |
| **Futures bets** (autonomous) | Every two hours: perpetual funding, open interest and basis for Solana-ecosystem assets from `/derivatives`, open-interest weighted per asset, crowded longs and shorts flagged. |
| **New coins** (autonomous) | Every hour: coins newly listed on CoinGecko (`/coins/list/new`) that live on Solana, the newest given a light Token check, and what is new since the last run posted. |
| **About to graduate** (autonomous) | Every hour: tokens on six launchpads (pump.fun, Raydium LaunchLab, Meteora DBC, LetsBonk, Bags, Moonshot) sorted by how full their bonding curve is, from `/onchain/networks/solana/dexes/{dex}/pools` and CoinGecko's launchpad details, with a quick token check on the closest and the tokens that graduated in the last day. |
| **Just graduated** (autonomous) | Every hour: the newest tokens that finished their launchpad bonding curve, each given a full Token check and a Rug pull watch on its new pool in its first hours, with a plain warning that graduating is not a sign of safety. Posts what it found. |
| **Busiest DEXes** (autonomous) | Every six hours: the Solana DEXes ranked by their share of trading in the 200 busiest pools on CoinGecko (`/onchain/networks/solana/pools`, `/onchain/networks/solana/dexes`). Pools whose volume cannot be real (an unlisted token with an empty pool, or a fortune priced from an unlisted token) are set aside and shown in their own table; posts when a different DEX takes the lead. |
| **Stocks on Solana** (autonomous) | Every four hours: xStocks and other tokenized stocks with a Solana mint, aggregate price against the Solana DEX price, onchain liquidity and Jupiter exit cost. |
| **Companies holding SOL** (autonomous) | Daily: public companies holding SOL from `/companies/public_treasury/solana`, who added or sold since the last check, entry values, and the largest holders' treasury details. |
| **New tokens, checked** (pool scout, autonomous) | Every 20 minutes: newest Solana pools from the CoinGecko megafilter, every base mint read on Solana in one call, kept or dropped with a written, cited reason. Posts to Telegram or Discord when configured. |
| **Today's summary** (market brief, autonomous) | Every 6 hours: movers among the 100 largest Solana coins, sector moves, trending pools with their mints read on Solana, and Solana news from CoinGecko Insights. Posted to Telegram or Discord and signed on Solana. |
| **Prices now** | SOL, JUP, BONK, JTO and RAY, the whole crypto market, sector moves and the trending Solana pools from CoinGecko, on the home page and in the bot (/pulse). |
| **Hot themes** (narrative radar, autonomous) | Every 3 hours: themes heating up on Solana DEXs by 24h volume change, CoinGecko sector moves, and the leading Solana tokens of the hottest themes read on Solana. |
| **Stablecoin check** (peg check, autonomous) | Every 2 hours: USDC, USDT, PYUSD, USDS, JitoSOL, bSOL, JupSOL and mSOL priced by CoinGecko, by Pyth read on Solana and by a real Jupiter sale, against one dollar or the stake pool rate read on Solana. |
| **Smart money** (wallets with a good record, autonomous) | The largest buyers of trending tokens vetted with CoinGecko wallet PnL; wallets with a real record are followed hourly and their new positions become signals for the Rule robot. |
| **News** | The latest CoinGecko news matched to the coins that are trending or moving most, or to a wallet's holdings, with each coin's move since the headline from `/coins/{id}/market_chart/range` and a 24h chart of the wallet's largest holdings. |

### Agents that decide and act

Language models choose and explain; fixed rules and the verifier decide what happens.

| Feature | What happens |
| --- | --- |
| **Rule robot** (trading agent, autonomous) | Every 15 minutes: re-prices its positions and sells on fixed exit rules (stop, target, trailing stop, time, liquidity pulled, risk turned), then screens trending pools, new tokens that passed the scan, smart-money buys and Hot themes leaders, and buys only when the Token check, the exact Jupiter quote and every entry rule pass. Paper by default; live mode signs with a separate key, capped per trade and per day, simulated before sending, with a kill switch (never run with real funds so far). `/trader` shows equity, positions and every decision. |
| **AI robot** (AI trader, autonomous, a language model with tools) | Every hour, after the CoinGecko market-agent recipe: a language model calls up to eight tools (its book, the candidates, the market from `/global`, `/coins/top_gainers_losers` and `/search/trending`, the latest `/news`, a full Token check, hourly OHLCV, and the Market mood and Futures bets agents), writes a market view and decides buy, sell or hold with a thesis. Proofhound's guardrails decide what happens: every figure in the view and in each thesis must match the evidence ledger with the right tag or the decision is thrown out, every buy goes through a Token check and all entry rules (which can veto it), at most two buys per run, and the AI book is always paper and separate from the Rule robot's book, so the two can be compared. Each run is a report with the tools the model chose, its view, its theses and what the rules did with them; `/trader?book=ai` shows the two books side by side. |
| **Autopilot** (a robot that trades your practice account) | Trades a practice account inside the user's limits (order size, maximum positions, Low or Moderate risk only, stop loss, take profit, how often). The stop and target run by rule first; then the model reads the account, candidates, market, Market mood and news through tools and decides. Every buy goes through the checked swap, and no new buys happen while the Market mood is nervous (risk-off). |
| **Ask a question** (operator agent) | "Should I buy JUP or BONK with 1 SOL?" or "buy 0.1 SOL of JUP in my practice account". A language model picks from the research tools, every extra agent and, for a practice account, `account_portfolio`, `demo_swap` (with the user's risk limit enforced by the swap itself) and `set_price_alert`. It reads only the tagged facts the tools return; the verifier rejects any figure it cannot trace, and on rejection the tools' own memos are shown instead. |
| **CoinGecko's MCP server in the chat** | For questions outside Proofhound's own agents (Bitcoin, Ethereum, the whole market, exchanges, NFTs), the chat and Ask a question can run a short query through CoinGecko's official MCP server (keyless, code mode). Every call is recorded in the evidence ledger with its code, and every number it returns becomes evidence with a JSON path, so the verifier checks it like any other. At most two calls per answer. |
| **Test the robot's rules** (backtest) | "Backtest the trader on WIF": the Rule robot's rules replayed on 1,000 hourly CoinGecko candles with the round-trip cost measured on Jupiter today, against buy and hold, with the trades on the chart. |

### Chat, alerts and the Telegram bot

The same agents, where people already are.

| Feature | What happens |
| --- | --- |
| **Chat** (`/chat`) | Agentic: ask "show the chart of PAXG" and a planner picks the agents that fit (here Chart check, Price swings and the Token check), runs them, and the answer comes with a card per agent: charts you can hover, the verdict, the checks that failed first, a table, and buttons for the next question (Rug pull watch, Top traders, Check a buy). "Everything about WIF" runs five agents. Large coins that are not Solana tokens (Bitcoin, Ethereum) get a coin overview with a chart. The planner works without the language model, so the chat still answers, from the agents' own summaries, when the model is out of quota. A conversation with Proofhound, laid out like a chat app: past chats on the left (drawer on phones), **New chat** starts with a fresh memory, and each chat keeps its last six turns as context. Answers carry the same evidence tags and "X of Y numbers traced" line as reports. The chat can use the wallet connected on the site only after you tap **Approve** on its request card (or **Share wallet** in the header), and it stays read only: a practice trade or a real wallet swap is only prepared, shown as a card, and runs when you tap Approve; a real swap is then signed by your own wallet. Chat answers are unlisted and not indexed. API in `docs/CHAT_API.md`. |
| **Alerts on tokens** (watchlist, autonomous) | Every 10 minutes: prices every token you follow, reads them on Solana, and when a price move, a liquidity drop or a re-enabled authority trips a rule, writes an alert and runs a "why did it move" check on its own. |
| **Alerts on wallets** (autonomous) | Every hour: scans each wallet you follow again and alerts when its risk level rises, a policy check starts failing, or its value moves 20% or more. |
| **Live alerts** (CoinGecko WebSocket) | A worker streams every followed token over `OnchainSimpleTokenPrice` and hands threshold crossings to the alert logic within seconds. |
| **Alerts in your own words** | "BONK drops 10% or liquidity falls 25%" becomes a rule with a direction. |
| **Telegram group guard** | Add the bot to a group and make it an admin: every token address or $TICKER someone posts gets a reply with the risk level, what failed and the money in its pools, with a link to the full report. At most two tokens per message, a limit per group, a recent report reused instead of checked again, and `/guard off` for admins. |
| **Rug alarm for your wallets** (autonomous) | Every hour, the five largest tokens held by each wallet you follow are checked for money pulled out of their pools. When half or more of a pool's money left in a day, you get an alert with the Rug pull watch report and a one-tap sale. |
| **Follow a wallet's buys** (copy-trade guard, autonomous) | Follow a wallet you might copy. Each new buy gets Check before you buy, and you are told what it bought, for how much, and whether it looks OK to buy, needs care or should not be bought. A Do not buy answer never comes with a buy link. |
| **Weekly wallet report card** | Once a week in Telegram, for each wallet you follow: what it is worth against last week, its largest holdings, what needs attention and the money in and out, from a Portfolio coach and a Money trail report. |
| **Telegram bot** ([@proofhoundbot](https://t.me/proofhoundbot)) | Made for people new to crypto. Send a token name like BONK, or paste an address, and the bot answers with the token card. Everything else is a plain menu of buttons with plain names (Is this token safe?, Check before I buy, Scan a wallet, My alerts, Practice account, the two robots, Ask a question, Words explained and more), and 56 commands, each with a one-line description: 35 built in plus one for each extra agent, and three more in groups (/check, /guard, /help). Taps lead deeper: a top holder's percentage scans that wallet, with a Back button to the card; More checks under a token card opens the agents that take a token (Rug pull watch, Top traders, Chart check, Price swings, Supply check, Whale watch), and a wallet scan offers Money trail, Wallet trades and Portfolio coach; a first-buyer square opens that buyer; a token in a wallet scan gets its own Token check. A tap never adds a message: the bot edits the same message through a loading state and the agent's live steps to the result. When a button needs input (a wallet, a question, a signature) the next message is used. Reports and token histories on the website open in the bot with one tap, and the website's alerts can be linked so they arrive in Telegram. |
| **Words explained** (`/words` and bot /words) | 52 crypto words in one plain sentence each: liquidity, honeypot, mint authority, rug pull, whale, market cap and the rest. On every page, the first use of each word has a dotted line; tap it and the explanation opens where you are. The website, the `/words` page and the bot read the same list (`src/Glossary.php`), so a word never means two things. |
| **Every agent, A to Z, with guides** | `/skills` lists all 64 entries A to Z with search, category filters and a letter index; `/skills/<name>` is each one's guide: what it does, how to use it on the website, in the bot and over MCP (with an example call), how to read the result, and the CoinGecko endpoints it uses, read from its code. Entries are found automatically: a new file in `src/Skills/` with a `meta()` appears everywhere, guide included. In the bot: `/guide` and a How it works button on every agent. Token and wallet reports carry a More checks row under the title: one tap runs another agent on the same token or wallet. |
| **Menu: every feature in one place** | A Menu button on every page (and in the phone tab bar) opens all 64 features grouped by what you want to do (check a token, buy and sell, wallets, the market, alerts, your account, chat and robots, trust, developers), each with one plain sentence and a search box. The same list is on the home page. |
| **Research mode** | A switch at the top of every page. Off is the simple view: the answer, the verdict and the warning signs in plain words. On adds a tag on every number that opens its source, the evidence ledger and the raw data. The first visit asks which one you want and shows both as short animations; the choice is kept in a cookie and can be changed any time. |

### Trust: receipts, saved verdicts, track record and the honesty test

Ways to check the agent instead of trusting it.

| Feature | What happens |
| --- | --- |
| **Evidence ledger** | Every report lists every evidence item and every API call, each linked to the stored raw response and the endpoint's documentation. |
| **Ask about a report** | Follow-up questions on any report, answered only from that report's ledger, with a language model when one is configured and a ledger search when not. |
| **Post with its sources** | Any report becomes a post for X (at most 280 characters, or a short thread) with its key figures and a link where every number shows its source. Every figure in the post is checked against the report's ledger before it is offered. Reports about one wallet and chat answers never get a post. |
| **Receipt on Solana** | Every report's SHA-256 is written to Solana mainnet in a Memo transaction signed by the agent (since December 15, 2026; earlier receipts are on devnet and still check out). Anyone can check whether a report was changed on `/receipts`, or independently: `/r/<id>/canonical` serves the exact bytes that were hashed. |
| **Verdict saved on Solana** (Solana Attestation Service) | Each Token check verdict (level, score, figures traced, report ID, hash) is written as an SAS attestation that any program can read, one per token per day. Written to Solana mainnet; account rent is real SOL there, so the agent writes at most 3 a day and keeps a reserve for receipts. |
| **Track record and calibration** | How the calls turned out: every new-token keep or drop, Check before you buy answer, Rule robot buy or skip and risk level is re-priced from CoinGecko after 1 hour, 24 hours and 7 days. Rules whose flags do not predict crashes lose weight and rules that do gain it, in small logged steps. |
| **Honesty test** (grounding benchmark) | `/eval`: the verifier attacked daily with altered, miscited, unit-swapped and invented figures built from a real report, plus trap questions for the language model. Failures and known gaps are shown. |
| **Agent log** | What the agent did: every run and who started it (a person, the schedule, the alert loops, a Blink, the API, Telegram or another AI agent over MCP). |

### For other agents and developers

| Feature | What happens |
| --- | --- |
| **MCP server** | 37 tools for any MCP client (Claude, Cursor and others): Token checks, Check before you buy, Wallet scans, testing the robot's rules, Why it crashed, Hot themes, the Stablecoin check, news, both robots' books with the AI robot's view and theses, smart money, the twenty extra agents, saved verdicts and receipts, every answer with its evidence list. |
| **Pay per report (x402)** | Other agents buy a report per request: HTTP 402 with x402-style requirements and a Solana Pay reference, the transfer found and checked on Solana, the report returned with `X-PAYMENT-RESPONSE`. Bought end to end on mainnet on December 15, 2026 (0.001 SOL, [the payment](https://explorer.solana.com/tx/4WqD6o3GFfCCX6czQTFDTpDgDWpoDC7Sdo58GqxJzt9J7SKXgwE6LvgpmfHBKJamrauJWaL3WGg23UkvH2oZNbgd)), and earlier on devnet; a second use of the same payment is refused. A dependency-free client is in `integrations/x402-client`. |
| **Signed prices for other agents** (`/oracle`) | A CoinGecko price signed by the agent's Solana key, valid for five minutes, with a ready instruction for Solana's Ed25519 signature program, so another agent or an onchain program can prove where the price came from and when. The oracle signs only statements it builds from CoinGecko data, under its own domain prefix. A tampered statement was refused by the Ed25519 program in a devnet simulation. |
| **Solana Agent Kit plugin** | `integrations/solana-agent-kit`: Check before you buy and Token check actions, and a `guardedTrade` that refuses a Do not buy answer. |
| **Dry run** | `php bin/proofhound.php dryrun`: every feature that moves funds, simulated on mainnet with no funds and nothing sent. See [Dry run](#dry-run-every-feature-that-moves-funds-with-no-funds). |
| **Installable app and tour** | A PWA with offline fallback, and a 3-minute guided tour at `/tour`. |

## How CoinGecko API is used

CoinGecko data is the core of every report: 53 endpoints in all. All calls use the Pro API (`https://pro-api.coingecko.com/api/v3`, header `x-cg-pro-api-key`) with Analyst plan access, run in parallel, and are cached briefly in SQLite.

| Endpoint | Used for |
|---|---|
| `/onchain/networks/solana/tokens/{address}?include=top_pools` | Price, FDV, market cap, total DEX liquidity, 24h volume, supply |
| `/onchain/networks/solana/tokens/{address}/info` | Mint and freeze authority flags, honeypot flag, GeckoTerminal trust score and its parts, holder count and distribution (top 10, 11 to 20, 21 to 40, rest), developer address and holding, launchpad progress, graduation and migration pool, socials |
| `/onchain/networks/solana/tokens/{address}/top_holders` | Top 10 holders with labels and values |
| `/onchain/networks/solana/tokens/{address}/pools` | Pool liquidity, age, price in SOL, buys, sells, buyers and sellers over five minutes to a day, volume and price changes per window, the DEX each pool is on |
| `/onchain/networks/solana/tokens/{address}/ohlcv/{day,hour}` | Charts, 7 day change, drawdown, volatility, sharpest hour, volume surge |
| `/onchain/networks/solana/tokens/{address}/trades` | Buyer versus seller volume, distinct wallets, largest trade, real or fake trading |
| `/onchain/networks/solana/tokens/{address}/holders_chart` | Holders joining or leaving over 30 days |
| `/onchain/simple/networks/solana/token_price/{addresses}` | Check before you buy: the fair price for both sides of a trade |
| `/onchain/pools/megafilter` | New tokens, checked: the feed of the newest Solana pools |
| `/onchain/networks/solana/trending_pools` | Prices now, the "trending" driver, and a token's trending rank on its card |
| `/onchain/networks/solana/tokens/multi/{addresses}` | Alerts: pricing every followed token, 30 per call |
| `/onchain/wallets/{address}/balances` and `/pnl` | Wallet scan holdings with liquidity per holding, realized and unrealized PnL; vetting and following smart-money wallets |
| `/onchain/categories` and `/onchain/categories/{id}/pools` | Hot themes: themes ranked by volume change and their busiest Solana pools |
| `/onchain/networks/solana/tokens/{address}/ohlcv/hour?limit=1000` | Testing the robot's rules over about 40 days, and the Why it crashed timeline |
| `/onchain/search/pools`, `/search` | Resolving a ticker or name to the right Solana mint, and the Real token or copycat check |
| `/coins/{id}` | Market cap rank, 24h, 7d, 30d and 1y change, all-time high, categories |
| `/insights` | CoinGecko Coin Insights for news context |
| `/coins/categories`, `/coins/categories/list`, `/coins/markets` | Sector moves, same-category peers, and the movers among Solana coins in Today's summary |
| `/simple/price`, `/global` | SOL price for trade maths, the Stablecoin check's stablecoin and LST prices, market context |
| `/news` | The news brief and the AI robot's news tool: headlines matched to coins by their related coin IDs |
| `/search/trending`, `/coins/top_gainers_losers` | What the market is watching, for the news brief and the AI robot's market tool |
| `/coins/{id}/market_chart/range`, `/coins/{id}/market_chart` | How far a coin moved since its headline, a wallet's largest holdings over 24h, What if I had bought, and SOL and Bitcoin over ninety days for Market mood |
| `/global/market_cap_chart` | Market mood: total market cap and volume over ninety days |
| `/derivatives` | Futures bets: funding rate, open interest, basis and volume of every perpetual |
| `/coins/list/new`, `/coins/list?include_platform=true` | New coins, and the map between CoinGecko coin IDs and Solana mints |
| `/coins/{id}/tickers` (with depth), `/exchanges` | Best place to sell: venues, spreads, depth and trust |
| `/coins/categories/list`, `/coins/markets?category=` | Stocks on Solana, and the Solana-ecosystem coins behind Futures bets |
| `/companies/public_treasury/solana`, `/entities/list`, `/public_treasury/{id}` and its transaction history | Companies holding SOL |
| `/nfts/{id}`, `/nfts/{id}/market_chart`, `/nfts/markets` | NFT check and the Solana NFT board |
| `/coins/{id}/history` | The price on the start date for What if I had bought |
| `/onchain/networks/solana/pools/{pool}` | Money in the pool locked: the main pool's locked or burned share (`locked_liquidity_percentage`) |
| `/onchain/networks/solana/pools/{pool}/liquidity_events` | Rug pull watch: money added to and taken out of a token's largest pools, and the wallet behind each withdrawal |
| `/onchain/networks/solana/tokens/{address}/top_traders` | Top traders: profit taken and paper profit, what the winners paid, who is cashing out |
| `/onchain/networks/solana/wallets/{address}/transfers` | Money trail: money in and out of a wallet, its counterparties and its likely funder |
| `/onchain/networks/solana/wallets/{address}/trades` | Wallet trades: what a wallet buys and sells, how often and on which DEXes |
| `/coins/{id}/supply_breakdown` | Supply check: circulating, total and outstanding supply, checked against the mint on Solana |
| `/onchain/networks/solana/dexes`, `/onchain/networks/solana/dexes/{dex}/pools`, `/onchain/networks/solana/pools` | Busiest DEXes (the 200 busiest pools by volume) and About to graduate (launchpad pools, with the bonding curve progress from token data) |

**CoinGecko's official MCP server** (`https://mcp.api.coingecko.com/mcp`, keyless, code mode) answers chat questions outside Proofhound's own agents: the model writes a short query against CoinGecko's SDK, the server runs it, and the result's numbers enter the evidence ledger.

The **CoinGecko WebSocket** (`wss://stream.coingecko.com/v1`, channel `OnchainSimpleTokenPrice`) streams followed tokens in real time, and the onchain simple price endpoint re-prices every past decision for the track record and marks the robots' positions every cycle.

Every block that shows CoinGecko data says **Data by CoinGecko API** with a link, following the attribution guide.

## How Solana is used

- **Onchain data as the source of truth.** The agent reads each mint account with `getAccountInfo` / `getMultipleAccounts` (jsonParsed): token program, mint authority, freeze authority, supply and Token-2022 extensions (permanent delegate, transfer fees, transfer hooks, default frozen state, pausable, non-transferable). When CoinGecko's flag and the chain disagree, the chain wins and the report says so.
- **A real trade test.** Jupiter quotes a 1 SOL buy and the sell-back of the same amount, so a token you cannot sell, or one that costs 25% to round-trip, fails.
- **A real sale, simulated.** Jupiter builds a small sale for a real holder of the token (an ordinary wallet from the top holders) and the transaction is simulated on mainnet with `simulateTransaction`: a frozen account, a transfer hook or a paused token shows up as a failure. Nothing is signed or sent.
- **Signed prices you can check on chain.** The oracle signs a CoinGecko price with the agent's ed25519 key and returns a ready instruction for the Ed25519 signature program; in a devnet simulation the program accepted a real statement and refused one changed by a single bit.
- **First buyers at launch, read on chain.** The launch is found through the Metaplex metadata account's first signature, the launch block and the next two are read with `getBlock`, first buyers are profiled with `getSignaturesForAddress`, and the deployer with `getBalance` and `getTokenAccountsByOwner`.
- **Supply and the network, read on chain.** Supply check compares CoinGecko's total supply with `getTokenSupply` and reads the mint authority; Network check reads `getRecentPerformanceSamples`, `getEpochInfo` and priority fees for a Jupiter swap, and prices the fee in dollars with CoinGecko's SOL price.
- **The first buyers, read on chain.** The launch is found with one oldest-first history call where the RPC offers it (Helius `getTransactionsForAddress`), otherwise through the metadata account or the Pump.fun bonding curve. The first wallets to buy come from the mint's first transactions, and each one's associated token account is read in one `getMultipleAccounts` call to tell who still holds, added, sold part or sold everything.
- **The Rule robot can trade.** In live mode it signs Jupiter's versioned swap with its own key, simulates it with signature verification, sends it, waits for confirmation and reads the real fill back with `getTransaction`. Live mode has not been run with real funds; its signer is tested in the dry run with a throwaway key.
- **Pyth and stake pools read on Solana.** The Stablecoin check reads Pyth's push-oracle price accounts and the SPL stake pool accounts of JitoSOL, bSOL and JupSOL, checking the feed ID or pool mint inside each account.
- **Payments.** Paid reports are settled on Solana: a Solana Pay reference key finds the transfer, and the amount and recipient are checked before the report is released.
- **The agent signs transactions.** Each report is anchored with a Memo program instruction (`proofhound:v1:<report id>:<sha256>`) built and signed in PHP with libsodium (ed25519), using the agent's own keypair. Verification fetches the transaction with `getTransaction` and recomputes the hash.
- **Solana Actions and Blinks.** `/actions.json` maps `/guard` to the `guarded-swap` Action. `GET` returns the card with buy buttons; `POST` with the user's account runs Check before you buy and returns a Jupiter-built, unsigned swap transaction for the wallet to sign, or an error with the reasons when the answer is Do not buy. Proofhound never holds funds.
- **Solana Attestation Service.** The agent owns an SAS credential and a `token-risk` schema, and writes one attestation per token per day with the verdict. `/api/attestation/{mint}` reads it back straight from the chain. PDAs are derived in PHP with an exact port of the on-curve check (tested against mainnet addresses).
- **Squads v4.** For a treasury that is a Squads vault, the rebalance becomes `vault_transaction_create` (the Jupiter swap compiled into Squads' message format with address lookup tables), `proposal_create` and `proposal_approve`, signed by a member. Validated by simulation against a real mainnet multisig.
- **Wallets.** Users connect Phantom, Solflare or Backpack through the Wallet Standard (no SDK) to buy after Check before you buy or to scan their own wallet. On a phone, the site opens inside the Phantom or Solflare app. Native SOL balances come from `getBalance`.
- **Wallets created in the browser.** A new wallet is an Ed25519 key made by WebCrypto, encrypted with the user's passcode (PBKDF2 and AES-GCM) and kept only in that browser. Proofhound has Jupiter build the swap for its address, the page signs the versioned transaction in the slot of its own key, and the server only relays the signed bytes to `sendTransaction`. The practice account never touches the chain: it settles real Jupiter quotes in a simulated balance.
- **Receipts on mainnet, trades by simulation.** Since December 15, 2026 the agent's mainnet wallet (`54SQLiCogfV2NAD6s7H72HtfJHjvxGTdxQkLJsYc9GAP`) pays for every receipt (one signature fee, 0.000005 SOL) and for saved verdicts (account rent, capped at 3 a day). Earlier receipts were written on devnet and still verify. The x402 purchase was verified end to end on mainnet (and before that on devnet): the transfer was found on Solana by its reference, checked, marked spent, the report was returned, and a second use of the same payment was refused. No user trade has been sent with real funds: every path that moves a person's money (swaps in your own wallet, Blinks, orders, Squads proposals, the Rule robot's live signer) is proven by simulation in the dry run below, and a transaction for a wallet is tested on Solana before the wallet sees it.

### Dry run: every feature that moves funds, with no funds

`php bin/proofhound.php dryrun` (code in `src/DryRun.php`) calls the running site (`DRYRUN_BASE`, `http://127.0.0.1:8118` by default) in four groups:

1. **Mainnet, simulated.** It asks Proofhound's own endpoints for each transaction, exactly as a wallet would: two account-page swaps in mainnet mode, the guarded buy Blink, the sell Blink, a limit buy, a DCA order, the cancel of a live limit order and of a live DCA order, and a Squads proposal. Each is built for a wallet that already holds the assets, picked from CoinGecko's top holders or from the program's recent users, and simulated on mainnet with a fresh blockhash. It also checks that a limit order under 5 USD is refused before Jupiter is asked. Nothing is signed for those wallets and nothing is sent.
2. **Signing with throwaway keys.** The Rule robot's signer signs a swap built for a new key, and the in-browser wallet does the same with the `account.js` key code as it ships, run under Node's WebCrypto by `tests/wallet_dryrun.mjs` (create, encrypt with a passcode, refuse a wrong passcode, export, import to the same address, sign). Solana checks each signature, and a copy with one flipped bit must be refused as a bad signature. The relay must refuse the unfunded key with a clear message, so nothing is sent.
3. **Devnet, simulated.** A receipt memo signed by the agent key and an attestation (with the credential and schema when they are missing) are simulated on devnet, and the pay-per-report endpoint must answer HTTP 402 with payment terms.
4. **Practice account, end to end.** Open and fund it, three swaps, sell everything back, Ask a question ("buy 0.1 SOL of JUP"), one Autopilot run, and a reset. `dryrun nollm` skips the two language-model steps.

Each step prints pass, fail, skip or a note with its detail; the last result is kept in the database, and the command exits with an error code when a step fails.

## Method in short

1. **Evidence ledger.** Every API call is recorded with URL, status, timing, cache age and the full response. Every figure is recorded as evidence with a label, value, unit, the call it came from and its JSON path, or a formula over other evidence.
2. **Writers can only print ledger values**, each followed by its tag.
3. **Verifier.** Before saving, every sentence of the memo, the checks and the analyst note is scanned. Each figure must match an evidence value of a compatible unit (dollars to USD values, percentages to percentages) cited in the same sentence, within the rounding of how it is displayed. Rule thresholds are marked as rules, not data.
4. **The optional AI note is untrusted.** If a language model key is configured, the model writes a short note from the ledger alone, for reports people ask for (scheduled reports go without it, to keep the model's daily budget for the chat and the robots). One invented figure gets it rejected; it may retry once with the offending figures named. The report shows whether the note was accepted or rejected and why.
5. **Receipts on Solana.** The hash on Solana proves the report was not changed after it was written.

## Architecture

One container on Railway runs the website, the API, the MCP server, the Telegram webhook, the agent loop and the real-time worker. On GitHub the diagram below can be zoomed and moved with its own buttons. [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) has five more: how one report is made and traced, the chat's planner, buying with a check first, what runs on its own, and how storage stays small.

```mermaid
flowchart TB
  subgraph Users["1. People and other agents"]
    direction LR
    WEB["Website<br/>phone or laptop"]
    TG["Telegram bot<br/>@proofhoundbot"]
    AGENTS["Other AI agents<br/>MCP, 39 tools"]
    BLINK["Blink clients<br/>Solana Actions"]
  end

  subgraph App["2. Railway: one container"]
    direction LR
    APACHE["Apache + PHP 8.3<br/>pages, API, MCP, webhook"]
    LOOP["Agent loop<br/>every minute"]
    STREAM["Real-time worker<br/>Node 22"]
    HOUSE["Hourly cleanup<br/>compress and vacuum"]
  end

  subgraph Disk["3. Volume /app/data"]
    direction LR
    DB[("SQLite<br/>reports, raw responses,<br/>alerts, accounts, chats")]
    KEY["Agent signing key"]
  end

  subgraph Sources["4. Data sources"]
    direction LR
    CG["CoinGecko Pro API<br/>53 endpoints"]
    CGWS["CoinGecko WebSocket"]
    CGMCP["CoinGecko MCP server"]
    JUP["Jupiter<br/>quotes, swaps, orders"]
    RPC["Solana RPC<br/>mint accounts, test runs"]
    LLM["Language model<br/>optional"]
  end

  subgraph Chain["5. Solana"]
    direction LR
    MAIN["Mainnet<br/>trades you sign"]
    DEV["Receipts and saved verdicts<br/>signed by the agent key"]
  end

  WALLET["Your wallet<br/>Phantom, Solflare, Backpack"]

  Users -->|"pages, webhook, /mcp, /api/actions"| App
  App -->|"reads and writes"| Disk
  App -->|"prices, pools, holders, quotes, live prices"| Sources
  App -->|"receipts signed with the agent key"| DEV
  App -->|"a transaction that passed its test run"| WALLET
  WALLET -->|"signed by you"| MAIN
```

## Run it in 5 minutes

Requirements: PHP 7.2 or newer with `curl`, `pdo_sqlite`, `sodium`, `mbstring` (all standard), and a CoinGecko API key. Node 22 or newer for the real-time worker; Node 20 or newer for the in-browser wallet step of the dry run.

```bash
git clone https://github.com/kunfahrizalmuha/proofhound && cd proofhound
cp .env.example .env          # then put your key in CG_API_KEY
php -S 127.0.0.1:8000 -t public public/index.php
```

Open http://127.0.0.1:8000, type a token such as BONK and run the check. The SQLite database and the agent's Solana keypair are created in `data/` on first use.

**Which key:** a CoinGecko Pro (Analyst) key runs every agent; it is what the live site uses. With a free Demo key, set `CG_API_PLAN=demo` too: the endpoints CoinGecko keeps for paid plans (for example top holders, wallet PnL and the pool megafilter) do not answer, so the checks that need them say they have no data. With no key the pages still open and a check says which key is missing. The tests below need no key at all.

**Apache (XAMPP or any LAMP):** point a virtual host's DocumentRoot at `public/` with `AllowOverride All`. Only `public/` is web-reachable; `.env`, `src/` and `data/` stay outside it. The built-in PHP server handles one request at a time, so Apache is smoother when several people use it.

**Docker:** `docker build -t proofhound . && docker run -p 8080:8080 --env-file .env -v proofhound-data:/app/data proofhound` (the same image runs the live site; see [Host it on Railway](#host-it-on-railway)).

## Verify it yourself

```bash
php tests/run.php                # 185 offline tests (no network, no keys)
php tests/security_unit.php      # 22 security checks on the app code, throwaway database
python tests/security_http.py    # 21 security checks over HTTP against a local copy it starts itself (no keys needed)
python tests/verify_live.py      # 22 read-only checks against the live site (add COINGECKO_API_KEY for a price cross-check)
php bin/proofhound.php dryrun    # every feature that moves funds, simulated on mainnet, nothing sent
```

[AUDIT.md](AUDIT.md) lists every claim with its evidence, the security review and its fixes (22 in two reviews), and what is still open. [tests/README.md](tests/README.md) says what each script checks and its last result.

## Setup

**Receipts on Solana:** run `php bin/proofhound.php agent` to see the agent's address and fund it with a little SOL on the network you choose (`ANCHOR_CLUSTER`, devnet by default for a local copy; free devnet SOL from https://faucet.solana.com). One receipt costs about 0.000005 SOL. The live site uses mainnet.

**Keep the agent working with no visitors:** `php bin/proofhound.php loop` (or POST to `/api/cron` with the header `X-Cron-Secret: <CRON_SECRET>` from any cron service).

**Live alerts:** `node bin/stream.mjs` (Node 22 or newer) streams followed tokens over the CoinGecko WebSocket.

**Telegram:** set `TELEGRAM_BOT_TOKEN`, then either `php bin/proofhound.php telegram` (long polling, works anywhere; `scripts/start-telegram.bat` on Windows) or `php bin/proofhound.php telegram-webhook https://<your-host>`. On start the bot registers its 56 commands, its description and the menu button.

**Language model (optional):** set `LLM_API_KEY` for any OpenAI-compatible API (Groq with `openai/gpt-oss-120b` by default), and optionally a second model with `LLM_FALLBACK_BASE_URL`, `LLM_FALLBACK_API_KEY` and `LLM_FALLBACK_MODEL`. When the provider answers with a per-minute rate limit that clears within seconds, Proofhound waits and tries the same model again (up to 15 seconds, once, for requests from people; up to 65 seconds, three times, for the AI robot and the Autopilot), then moves to the second model. An empty reply, which reasoning models now and then give, gets one more try. Without a model, the analyst note is left out, Ask about a report searches the report's ledger, Ask a question answers with a Token check of the token you name, and the AI robot does not run; the checks, scores, receipts and the other agents work the same.

**Tests:** see [Verify it yourself](#verify-it-yourself).

**Rule robot:** on by default in paper mode. For live trading set `TRADER_MODE=live`, `TRADER_SECRET` (a separate key you fund with a small amount of SOL) and `TRADER_LIVE_CONFIRM=I_UNDERSTAND`; caps are `TRADER_MAX_SOL_PER_TRADE` (0.05) and `TRADER_DAILY_MAX_SOL` (0.25). Create `data/trader.stop` to halt it.

**AI robot:** runs when a language model is configured (`LLM_API_KEY`), every `AI_TRADER_INTERVAL_MIN` minutes (60) with orders of `AI_TRADER_SIZE_SOL` (1) on its own paper book. Visitors can trigger a decision from `/trader?book=ai` or the bot, at most `AI_TRADER_WEB_PER_HOUR` (4) times an hour across everyone and never within 10 minutes of the last one. Set `AI_TRADER=0` to turn it off.

### Command line

```bash
php bin/proofhound.php run "is BONK safe?"      # Token check, print the memo
php bin/proofhound.php run "why did WIF move"   # why the price moved
php bin/proofhound.php scout                    # check the newest pools now
php bin/proofhound.php trader                   # run one Rule robot cycle now
php bin/proofhound.php smart                    # find and follow smart money
php bin/proofhound.php eval                     # run the honesty test
php bin/proofhound.php verify <signature>       # check a receipt on Solana
php bin/proofhound.php agent                    # the agent wallet that signs receipts
php bin/proofhound.php dryrun [nollm]           # dry run of every feature that moves funds, nothing sent
php bin/proofhound.php prune [days]             # drop raw API responses of automatic reports older than this
```

### Configuration

| Variable | Required | Purpose |
|---|---|---|
| `CG_API_KEY`, `CG_API_PLAN` | yes | CoinGecko key and plan (`pro` or `demo`) |
| `SOLANA_RPC_URL` or `HELIUS_API_KEY` | no | Mainnet RPC for reads (public endpoint by default) |
| `ANCHOR_CLUSTER`, `AGENT_SOLANA_SECRET` | no | Where receipts and saved verdicts go (`devnet` default, `mainnet-beta` on the live site) and an optional fixed agent key |
| `LLM_BASE_URL`, `LLM_API_KEY`, `LLM_MODEL` | no | Any OpenAI-compatible API (Groq, OpenRouter, Gemini) for the analyst note, Ask a question, Ask about a report, the AI robot and the Autopilot |
| `LLM_FALLBACK_BASE_URL`, `LLM_FALLBACK_API_KEY`, `LLM_FALLBACK_MODEL` | no | A second model, tried when the first one fails or stays rate-limited |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID`, `DISCORD_WEBHOOK_URL` | no | Where the New tokens scan, Today's summary and the alerts post |
| `TELEGRAM_WEBHOOK_SECRET` | no | Webhook secret, 16 characters or more (derived from a random secret the server makes once when empty) |
| `CRON_SECRET`, `SCOUT_INTERVAL_MIN`, `WATCH_INTERVAL_MIN`, `BRIEF_INTERVAL_MIN`, `WALLET_WATCH_INTERVAL_MIN` | no | The autonomous loops; `CRON_SECRET` (16 characters or more) goes in the `X-Cron-Secret` header |
| `RATE_AGENT_PER_10MIN`, `RATE_AGENT_GLOBAL_PER_HOUR`, `RATE_LOOKUP_PER_10MIN`, `RATE_MCP_PER_10MIN` | no | Agent runs per visitor (20), for everyone together per hour (240), fresh lookups per visitor (60), MCP calls per visitor |
| `GUARD_BLOCK_GAP`, `GUARD_BLOCK_IMPACT`, `GUARD_MIN_LIQ`, `GUARD_MAJOR_MCAP` | no | Check before you buy thresholds |
| `TRADER_ENABLED`, `TRADER_MODE`, `TRADER_SECRET`, `TRADER_LIVE_CONFIRM`, `TRADER_SIZE_SOL`, `TRADER_BANKROLL_SOL`, `TRADER_INTERVAL_MIN` and the rule settings | no | The Rule robot (paper by default) |
| `SMART_INTERVAL_MIN`, `NARRATIVE_INTERVAL_MIN`, `DEPEG_INTERVAL_MIN` | no | Smart money, Hot themes and Stablecoin check schedules |
| `PAID_REPORT_LAMPORTS`, `PAID_REPORT_PAY_TO` | no | Price and recipient of paid reports (the agent wallet by default) |
| `DEMO_START_SOL`, `DEMO_START_USDC`, `RATE_SWAP_PER_10MIN`, `AUTOPILOT_WEB_PER_HOUR` | no | Practice account starting funds and limits |
| `TRADER_REGIME_GATE` | no | `0` lets the robots buy while the Market mood is nervous (default `1`) |
| `SKILL_<KIND>=0`, `SKILL_<KIND>_MIN` | no | Turn an extra agent's schedule off or change it, for example `SKILL_LISTINGS_MIN=30` |
| `DRYRUN_BASE` | no | The site the dry run calls (`http://127.0.0.1:8118` by default) |
| `STREAM` | no | Container only: `0` turns off the real-time worker on the CoinGecko WebSocket (on by default) |
| `RAW_KEEP_DAYS`, `VOLUME_WARN_MB`, `VOLUME_LIMIT_MB` | no | Container only: days automatic reports keep raw API responses (5), when to prune sooner (400) and when the loop pauses (470) |

### Use it from another agent (MCP)

```bash
claude mcp add --transport http proofhound https://proofhound.up.railway.app/mcp
```

Tools (the names stay technical; their descriptions use the plain names): `investigate_token`, `explain_move`, `compare_tokens`, `guard_swap`, `xray_wallet`, `solana_market_brief`, `scout_new_pools`, `ask_proofhound`, `backtest_token`, `post_mortem`, `narrative_radar`, `peg_check`, `market_news`, `trader_status` (pass `"book": "ai"` for the AI robot), `smart_money`, `read_attestation`, `verify_receipt`, and the extra agents `market_regime`, `funding_radar`, `listing_radar`, `where_to_trade`, `tokenized_stocks`, `sol_treasuries`, `whale_tracker`, `nft_due_diligence`, `portfolio_coach`, `time_machine`, `rug_pull_watch`, `top_traders`, `money_trail`, `wallet_trades`, `supply_check`, `price_swings`, `chart_check`, `solana_network`, `dex_leaderboard`, `launchpad_radar`, `graduation_report` and `signed_price`.

Any MCP client works: the server speaks JSON-RPC 2.0 over HTTP (streamable HTTP transport, JSON responses), stateless. Try it with curl:

```bash
curl -s https://proofhound.up.railway.app/mcp -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"guard_swap","arguments":{"token":"JUP","amount_sol":0.5}}}'
```

### API

| Route | |
|---|---|
| `GET /api/run?q=...` then `GET /api/run/{token}?since=n` | Start a run and poll its steps (works behind any proxy) |
| `GET /api/agent?q=...` | Same run as Server-Sent Events |
| `GET /api/guard?mint=...&amount=1` | Check before you buy as JSON: `ALLOW` (looks OK to buy), `WARN` (be careful) or `BLOCK` (do not buy), with checks and report link |
| `GET, POST /api/actions/guarded-swap?mint=...` and `/actions.json` | The guarded buy Solana Action (Blink) |
| `POST /mcp` | MCP server with 37 tools |
| `GET /api/account`, `POST /api/account/(open,fund,swap,reset,autopilot,autopilot-run)` | The visitor's practice account (header `X-Client-Id`); `swap` with `"mode": "mainnet"` returns an unsigned transaction for the user's wallet |
| `GET /api/wallet/portfolio?address=`, `POST /api/tx/send` | A mainnet wallet's holdings, and a relay for a transaction the user already signed |
| `GET /api/paid/report?q=...` | Pay per report: 402 with requirements, then the report once `X-PAYMENT` proves payment |
| `GET, POST /api/actions/exit?mint=...` | Sell a token (one-tap exit) as a Solana Action (Blink) |
| `POST /api/orders/limit`, `/api/orders/dca`, `/api/orders/cancel` | Checked Jupiter limit and DCA orders, and cancellation, built for the user's wallet |
| `GET /api/trader` | The Rule robot's book as JSON |
| `POST /api/ask/{report}` | Ask about a report |
| `GET /api/attestation/{mint}` | The latest verdict saved on Solana for a token |
| `POST /api/squads/propose` | Build a Squads proposal for a Wallet scan's rebalance |
| `POST /api/telegram` | Telegram webhook (secret header) |
| `GET /r/{id}` and `/r/{id}/raw/{C#}` | A report, and the stored raw response of any call in it |
| `GET /api/verify/{signature}` | Check a receipt |
| `GET /api/pulse`, `/api/recent`, `/api/health` | Prices now, recent reports, status |
| `GET /api/suggest?q=jup` | Token suggestions while you type |
| `GET, POST /api/chat/...` | The chat (see `docs/CHAT_API.md`) |
| `POST /api/cron` (header `X-Cron-Secret`) | Run whatever is due in the autonomous loop |
| `GET /api/oracle?mint=` or `?coin=`, `POST /api/oracle/verify` | A signed CoinGecko price, and its check |
| `GET /api/post/{id}` | A post for X built from a report, with its sources |
| `GET, POST /api/copy-watch`, `DELETE /api/copy-watch/{id}` | Wallets whose buys you follow (header `X-Client-Id`) |

### Host it on Railway

The live site is one Railway service running the root `Dockerfile` (PHP 8.3 and Apache) with one volume at `/app/data`. `deploy/railway/start.sh`:

1. loads the seed database into an empty volume on first boot (`php deploy/railway/make-seed.php`, then `xz -9`, writes `deploy/railway/seed/proofhound.sqlite.xz`; the seed is git-ignored because it holds reports and practice accounts);
2. writes `.env` from the service variables (every name in `.env.example` that is set), with `PH_SCHEDULER=1` so page visits never start agent work;
3. runs the agent loop once a minute as a fresh PHP process, pausing it if the data folder nears `VOLUME_LIMIT_MB`;
4. prunes raw API responses of automatic reports once an hour, and prints new PHP errors to the service log;
5. points the Telegram bot's webhook at `APP_URL`, then runs Apache in the foreground on `$PORT`.

```bash
railway link --project <project> --service proofhound
railway volume add --mount-path /app/data        # in Git Bash, prefix with MSYS_NO_PATHCONV=1
echo -n "<value>" | railway variable set CG_API_KEY --stdin --skip-deploys    # one per secret, never on the command line
railway up --no-gitignore --service proofhound --ci                         # .railwayignore keeps secrets and local data out
```

Deploy from a clean export of the committed files plus the seed (for example `git checkout-index -a --prefix=../deploy/`) so nothing that is not in the repository reaches the builder. `bash deploy/railway/deploy.sh` does exactly that, and refuses to run with uncommitted changes or a logged-out CLI.

## Project layout

```
public/            web root: index.php, .htaccess, assets (CSS, JS, fonts, images)
src/               Agent, Resolver, Ledger, Verifier, Risk, Anchor, clients for CoinGecko, Solana, Jupiter
src/Skills/        Token (Token check), Launch (launch forensics), Move (why it moved), Wallet (Wallet scan),
                   Scout (New tokens, checked), Compare, Guard (Check before you buy), Brief (Today's summary),
                   News, Trade (the Rule robot's decisions), Backtest (Test the robot's rules), PostMortem
                   (Why it crashed), Narrative (Hot themes), Depeg (Stablecoin check), Ask (Ask a question),
                   AiTrade (AI robot and Autopilot), Swap (checked swap for accounts), Registry (the plug-in
                   list) and the extra agents Regime (Market mood), Derivs (Futures bets), Listings (New
                   coins), Venues (Best place to sell), XStocks (Stocks on Solana), Treasuries (Companies
                   holding SOL), Whales (Whale watch), Nft (NFT check), Coach (Portfolio coach),
                   TimeMachine (What if I had bought), Liquidity (Rug pull watch), Traders (Top traders),
                   Trail (Money trail), Trades (Wallet trades), Supply (Supply check), Swings (Price swings),
                   Chart (Chart check), Network (Network check), Dexes (Busiest DEXes), Launchpad
                   (About to graduate) and Graduated (Just graduated)
src/Catalog.php    the A to Z catalog and its guides; src/Llm.php the language model with retries and fallback
src/Demo.php       practice accounts; src/AccountApi.php account and wallet API; src/CoinIndex.php coin ID to mint
public/assets/js/account.js   the account page: practice account, wallet connect, create, import, sign
src/Trader.php     the Rule robot and the AI robot's book; src/Smart.php smart money; src/Orders.php sales, limit and DCA orders
src/Calibrate.php  rule weights learned from the track record; src/Evals.php the honesty test
src/Paywall.php    pay per report (x402); src/Pyth.php Pyth prices read on Solana
src/Api.php        Solana Action (Blink), MCP server, JSON API for Check before you buy, report questions
src/Attest.php     verdicts saved on Solana (SAS); src/Squads.php Squads v4 proposals; src/Pda.php PDAs
src/Telegram.php   Telegram bot;  src/Outcomes.php track record
src/DryRun.php     dry run of every feature that moves funds
bin/stream.mjs     CoinGecko WebSocket worker for live alerts
integrations/      Solana Agent Kit plugin, x402 paying client
src/Chat.php       the chat; src/Suggest.php token suggestions while you type; src/CgMcp.php CoinGecko's MCP server
src/Oracle.php     signed prices; src/Post.php posts with sources; src/CopyWatch.php followed buys; src/RugAlarm.php rug alarms
tests/            run.php (offline suite), security_unit.php, security_http.py, verify_live.py,
                   wallet_dryrun.mjs (the in-browser wallet under Node); README.md says what each checks
deploy/railway/   start.sh (the container's start), make-seed.php (the seed database)
Dockerfile        PHP 8.3 and Apache, the image the live site runs
AUDIT.md          every claim with its evidence, and the security review
views/             server-rendered pages
bin/proofhound.php command line and the autonomous loop
docs/VOCABULARY.md the names and facts used everywhere
docs/screenshots/  images used in this README; docs/readme-banner.png and docs/brand/ the banner sources
DESIGN.md          the design contract (tokens, type, motion, components)
```

No framework and no build step: PHP with SQLite on the server, one CSS file and two vanilla JS files in the browser (`app.js` on every page, `account.js` on the account page). Pages render on the server for SEO and speed; every page has a canonical URL, Open Graph tags, JSON-LD and a sitemap.

## Versions

| Version | Date | What changed |
| --- | --- | --- |
| 1.0 | December 6, 2026 | Token check, Check before you buy, Wallet scan, alerts, receipts and saved verdicts on Solana, Blinks, the MCP server, the Rule robot and the AI robot, the practice account and Autopilot, the first ten extra agents and the A to Z catalog. |
| 1.1 | December 7, 2026 | One set of plain names everywhere (`docs/VOCABULARY.md`), risk checks written as sentences, a Telegram bot made for people new to crypto. |
| 1.2 | December 7, 2026 | The chat with wallet approval and trade cards, token suggestions while you type, token logos that load gracefully, motion. |
| 1.5.15 | December 15, 2026 | Fixes from a review on three phones (iPhone 13, iPhone SE and Pixel 7) and a 320 pixel screen. The home page doors, the report rows and the Menu entries keep their layout on touch screens (a tap-area rule no longer overrides them), and the report Contents numbers sit beside their titles. In the simple view the Contents lists only the sections that show, even while the page is still loading, and a jump to a folded section opens it first. The evidence ledger stacks each item on a phone (tag, what it is, the value, the source), and on wider screens its sources no longer wrap one letter a line. Back closes the Menu or an evidence slip instead of leaving the page, and the page behind a slip or the first-visit choice no longer scrolls. Typing in the Menu search hides the shortcut chips. A table wider than the screen fades at the edge that hides more columns, and tables that were only slightly too wide now fit. Hide the details keeps the button where it was instead of dropping the page into the footer. A full stop after an explained word stays on its line. Feature descriptions are shown whole, and shortened ones end at a clause or a whole word; chat checks are no longer cut after three lines; an empty card no longer shows in a chat answer. The logo keeps its size, the Menu search has one focus ring, the header fits a 320 pixel screen, the sides respect the rounded corners of a phone held sideways, and small controls are finger-sized. The first-visit choice has a close button and closing it picks the simple view, and its two previews are retaken from the current pages. Copy: "1 other token copies the ticker", the tour's "Do not buy" step, the robot's off switch in plain words, and "1.5x" instead of a multiplication sign on /track. |
| 1.5.14 | December 15, 2026 | Keyboard characters only in figures: negative numbers use a plain minus sign, and the triangles beside price changes are gone, since the sign and the colour already show the direction. |
| 1.5.13 | December 15, 2026 | Fixes from a full check of the live site. In the simple view, which hides the source tags, a summary no longer reads "a score of 7/100 . 20 of 21 checks": the space before each tag now hides with the tag, and the example tag on /method and /tour stays so its sentence still reads. The Receipt on Solana box has room between its buttons and the "Check it yourself" line at every width, and its long command wraps inside the box on a phone; the Verdict saved on Solana box got the same room above its buttons. Chat answers, analyst notes and answers about a report give readings, not signals: a draft that calls a chart bullish or bearish, or a buy or sell signal, is sent back once, and if it still does, the agents' own memos answer instead. Text from the language model, older report and chat titles, the menu and a few loading lines now use keyboard characters only (no curly quotes or ellipsis character). An example with a whole wallet address no longer pushes the page sideways on a phone, and chart axes show large dollar values in the short form ($2.96T) so they are not cut off. The pages and the Telegram bot no longer use middle dots, bullet characters or arrows: report and list details read as plain lists ("Token check, asked by a person, 115 of 115 figures traced, 2h ago"), the bot's lists use hyphens, and its loading lines end in three dots. The Telegram bot is now plain text with no emoji: risk levels, checks and price moves are written as words ([Pass], [Caution], [Fail], 24h up 4.1%), and its buttons say what they do (Check BONK, Run BONK, Next: #2). |
| 1.5.12 | December 15, 2026 | Receipts and saved verdicts are written to Solana mainnet, signed by the agent's mainnet wallet. Earlier devnet receipts still verify and show as signed by an earlier agent key (the agent remembers every key it signed with). Each report's exact hashed content is served at `/r/<id>/canonical`, so anyone can check a receipt with `sha256sum` instead of trusting the verify page. On mainnet, saved verdicts are capped at 3 a day and never spend below a reserve kept for receipts. A report was bought over x402 on mainnet; the bundled client (`integrations/x402-client/pay.mjs`) now checks its transaction at the same commitment as its blockhash, which mainnet needs. |
| 1.5.11 | December 14, 2026 | In the simple view, a long report (a Token check has about 20 sections) shows the answer, the first three sections, what would change the verdict, the scorecard and the question box; the market tables, pools, holders, peers and receipts sit behind one Show all the details button, and the contents list follows. Research mode still shows everything, and short reports never fold. Architecture diagrams added: docs/ARCHITECTURE.md. |
| 1.5.10 | December 13, 2026 | The website draws every agent and feature with one SVG icon set instead of emoji: the menu, the A to Z index, the guide pages, the More checks buttons, report marks and the chat cards. 49 icons were added from Lucide (ISC license), each mapped to what the agent does, such as droplets for Rug pull watch and fish for Whale watch. The Telegram bot keeps its emoji, as chat apps do. |
| 1.5.9 | December 13, 2026 | The live volume (0.5 GB) filled up overnight and every write failed: rate limits, caches, receipts and new reports, so several pages answered with an error. The hourly cleanup deleted old raw responses but SQLite never gave the space back to the disk. Now reports older than two days are stored compressed (their content, and so their receipt hash, is unchanged), the database releases freed space at every cleanup (incremental vacuum), and a container that starts on a nearly full volume first writes a compact copy of the database on its own disk, checks it and puts it in place. On a copy of the development database this took 113 MB down to 43 MB with every receipt hash unchanged. The real-time worker writes its log to the container's own disk, so a full volume can no longer stop it. |
| 1.5.8 | December 13, 2026 | Clearer for newcomers, on every screen size. Reports show the answer first: the risk level and the summary, then the next steps, then sharing, then the contents, so on a phone the answer is on the first screen instead of the second. Crypto words are explained where they appear: the first use of each word on a page has a dotted line, and a tap shows one plain sentence; the same 52 explanations are on the new /words page and in the bot's /words. The main pages open with a plain sentence before any detail, developer pages say they are for developers, and the account pill says Practice account. Footer in four groups (Start here, Use it, Trust it, For developers). Nothing under 12px, finger-sized tap areas on touch screens, one heading per page, no ellipsis characters or curly quotes in the interface. |
| 1.5.7 | December 13, 2026 | The container now carries Node 22 and its start script runs the real-time worker on the CoinGecko WebSocket, restarting it when it stops. Until this version the worker had only run on the development laptop: the container had no Node and did not start it, so the live home page said "Real-time stream: off" and alerts fell back to checks every 10 minutes. Deployed and checked the same day: the live home page says "live on the CoinGecko WebSocket for 6 watched tokens". Stale counts in this README are corrected (56 bot commands, 64 catalog entries, 232 risk checks, 21 HTTP security checks). |
| 1.5.6 | December 13, 2026 | The two animations in the first-visit Simple or Research choice are retaken from the live site and match the ones in this README. They now load with a version in their address, so a returning visitor's saved copy is replaced when they change. |
| 1.5.5 | December 13, 2026 | Mainnet trades fixed at the root. A transaction built for a person's wallet is now run through Solana's simulation first, so a trade that would fail (no SOL, too little SOL, an expired quote, a price that moved) is explained in plain words instead of reaching Phantom as "Unexpected error". On the Account page a transaction older than 25 seconds is built again before it is signed. Jupiter's free API being busy (HTTP 429) is retried and no longer read as "no route", so a token is never marked as hard to sell because Jupiter was busy. Every answer under /api/ is JSON, even after a fatal error or at a wrong address, and the browser never shows "Unexpected token". Sentences typed for a chosen agent ("Futures bets on SOL", "Whale watch on BONK") reach it as their ticker. Model errors no longer show the provider account id. Code blocks and tour steps fit a phone screen. |
| 1.5.4 | December 9, 2026 | The header no longer overflows between tablet and desktop widths: the full link row shows from 1,280 pixels up, and the Menu button covers everything below. Fresh screenshots and animations in this README. |
| 1.5.3 | December 9, 2026 | The agent's steps show while it works and fold away when the result is in (a button brings them back), and every report opens with a Contents list of jump links to its sections. Receipts commit to the report exactly as it is stored (1.5.2). |
| 1.5.1 | December 9, 2026 | A page for everything: the home page now holds the ask box, the latest report and twelve doors; Market now (`/market`), Reports (`/reports`), Running on its own (`/auto`) and the full feature list (`/menu`) each have their own page. Tokens in the trending table are links, no list shows an empty circle (a letter or the agent's emoji stands in for a missing logo), and the chat has an Auto-scroll switch. |
| 1.5 | December 9, 2026 | An agentic chat: a planner picks several agents per question, runs them and shows each one's card (charts, verdict, checks, a table) with buttons for the next question, and it still answers when the language model is unavailable. A Menu with every feature on every page, and Research mode: a switch, chosen on the first visit with two animated previews, between a simple view and the full view with sources. |
| 1.4 | December 7, 2026 | Ten more ideas: a Telegram group guard, two new Token check rules (money in the pool locked, a real sale simulated from a holder's wallet), rug alarms for followed wallets, following a wallet's buys with Check before you buy, Just graduated, CoinGecko's MCP server in the chat, signed prices for other agents, posts with their sources, and weekly wallet report cards. |
| 1.3 | December 7, 2026 | Ten more agents (Rug pull watch, Top traders, Money trail, Wallet trades, Supply check, Price swings, Chart check, Network check, Busiest DEXes, About to graduate), More checks on every token and wallet report, the live site on Railway, a security review with 13 fixes, and [AUDIT.md](AUDIT.md). |

## Built during the hackathon

Proofhound is a new project. Everything in this repository was written from 1 December 2026 for this hackathon.

## Limits

- Top holders include exchanges, bridges and liquidity pools, so concentration can look worse than real ownership.
- The honeypot flag and trust score come from CoinGecko's models; the Jupiter sell-back is a quote, not an executed trade.
- Paper trades fill at Jupiter's quote and do not model network fees. Testing the robot's rules replays only the price rules, with today's trading cost. A small track record moves a lot; calibration waits for enough samples.
- The language model runs on a free tier, and its daily token limit is a real limit (scheduled reports no longer use it). Proofhound waits out short per-minute limits and then tries the second model, but once the daily budget is spent on both, the AI robot and the Autopilot cannot finish a run, Ask a question shows the tools' own memos or says it could not answer, and reports go out without the analyst note, until the limit resets. The checks, scores, receipts and the other agents do not use the model.
- Receipts and saved verdicts are real on mainnet since December 15, 2026, paid by the agent's wallet; a paid report was bought end to end on mainnet with real SOL. No user trade has been sent with real funds: swaps built for wallets, Blinks, limit and DCA orders, Squads proposals and the Rule robot's live mode are proven by simulation, not by real trades. The agent wallet holds about 0.07 SOL, enough for weeks of receipts; saved verdicts stop on their own before the reserve kept for receipts.
- The live site runs on Railway's trial: about 5 dollars of usage shared with two other services and a 0.5 GB volume. Automatic reports give up their raw API responses after five days to keep the volume small; their figures, formulas and call URLs stay.
- CoinGecko records liquidity events only on some DEXes (PumpSwap and Meteora DAMM v2), and its top trader data is in Beta; Rug pull watch and Top traders say so when a token is not covered.
- The group guard sees pasted addresses only when the bot is a group admin or its privacy mode is off in BotFather; Telegram has no API to change that.
- CoinGecko's keyless MCP server has shared rate limits and its data can lag the Pro API a little; the chat uses it only for questions the other agents do not cover.
- A clean report is research, not financial advice. It describes the data at the fetch times shown in its ledger.

## License

MIT. Market and onchain data by [CoinGecko API](https://www.coingecko.com/en/api). Icons by [Lucide](https://lucide.dev) (ISC). Fonts: Archivo and Martian Mono (SIL Open Font License).
