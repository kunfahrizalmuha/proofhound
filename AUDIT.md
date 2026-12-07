# Proofhound audit

**Version 1.3.0 · December 7, 2026 · live site https://proofhound.up.railway.app**

This page lists every claim that matters, the evidence for it, and the command that lets anyone check it again. The scripts are in [`tests/`](tests/). Nothing here asks you to take our word for it.

## Verdict

| Area | Result |
| --- | --- |
| It works as described | The live site runs on PHP 8.3 in a Railway container. All 203 pages in its sitemap and app menu answered without an error on December 7, 2026, and eleven agents were run on it end to end, each tracing every figure. 101 offline tests pass. |
| The numbers are real | Every figure in a report is tied to a stored API response and a JSON path, or to a formula over other figures, and a verifier refuses any figure it cannot trace before a report is saved. An independent script that shares no code with the app reads CoinGecko directly and gets the same SOL price (0.10% apart). |
| The Solana side is safe | The server never holds a user's key and never signs for a user: swaps come back unsigned, and `/api/tx/send` only relays what the user's wallet signed. The agent's own key signs only receipts and saved verdicts, on devnet. Receipts of the newest live reports match their reports on Solana (3 of 3). |
| Secrets stay secret | No key, token or private key is in the code or in any commit. On Railway the secrets are service variables sent through stdin, never typed on a command line or printed. Private files sit outside the web root and are never served (13 paths checked on the live site). |
| It is safe to use | Our own review and an independent second review found 13 issues: 2 high (each only when a setting is left empty), 1 medium-high, 4 medium, 2 low-medium, 3 low and 1 informational. All are fixed and live; 12 of the 13 fixes are proved by a test. Details in [Security review](#security-review), and what is still open in [Known limits](#known-limits). |

## Check it yourself

```bash
# 1. Read-only checks against the live site. Add a CoinGecko key for the independent price cross-check.
COINGECKO_API_KEY=CG-... python tests/verify_live.py

# 2. The offline suite: verifier, risk engine, transactions, PDAs, payments, registry, bot, routing (no network)
php tests/run.php

# 3. Security: the app code with a throwaway database, then HTTP checks against a local copy it starts itself
php tests/security_unit.php
python tests/security_http.py

# 4. Every feature that moves funds, simulated on mainnet with nothing sent (needs the site running locally)
php bin/proofhound.php dryrun
```

What each script checks, and its last result, is in [tests/README.md](tests/README.md).

## Proof that it works

| Claim | Evidence (December 7, 2026) | Check it |
| --- | --- | --- |
| The site works on PHP 8.3, not only on the PHP 7.2 it was built on | 203 pages (every sitemap entry plus the app pages) fetched from the live container: no error status, no PHP notice, no dash in the visible text. A scan of 113 PHP files finds no construct PHP 8 refuses (unparenthesized nested ternaries, reserved words, removed functions). | page sweep, `tests/verify_live.py` |
| The agents work, not just the pages | Eleven agents started through the live job API, the same one the browser uses: Token check (BONK, 109 of 109 figures traced), Chart check (43 of 43), Price swings (28 of 28), Supply check (27 of 27), Top traders (33 of 33), Rug pull watch (13 of 13), Network check (37 of 37), Busiest DEXes (70 of 70), About to graduate (87 of 87), Wallet trades (73 of 73) and Money trail (57 of 57). | the reports on the live site |
| Every figure is traced | The newest reports on the live site that carry figures trace all of them (11 of 11). The verifier is attacked daily on `/eval` with altered, miscited, unit-swapped and invented figures. | `tests/verify_live.py`, `/eval` |
| The numbers come from CoinGecko | SOL on the live site against CoinGecko read directly by a script that shares no code with the app: 0.10% apart (the site caches for seconds to minutes). Every report links each figure to the stored response of the call it came from. | `tests/verify_live.py` |
| Reports cannot be changed silently | Each report's SHA-256 is written to Solana devnet in a Memo transaction signed by the agent. The receipts of the three newest anchored reports on the live site match. | `tests/verify_live.py`, `/receipts` |
| The bot works on the server | Telegram's `getWebhookInfo` points at `https://proofhound.up.railway.app/api/telegram` with no pending update and no error; the webhook refuses any request without its secret header. | `tests/verify_live.py` |
| The MCP server is real | It lists 37 tools on the live site and refuses a batch over 20 messages. | `tests/verify_live.py` |
| Payments work end to end | A paid report over x402 was bought on devnet: the payer sent 1,000,000 lamports with the Solana Pay reference, Proofhound found and checked the transfer and returned the report. | transaction below |

### On Solana devnet

| What | Transaction |
| --- | --- |
| Receipt of the live BONK Token check | [2b6n1jVr...](https://explorer.solana.com/tx/2b6n1jVr786chjY2trJuSrQ4dPQBEZuJpmMivEK6Ws7kH66N47RDQiSBbe9dYc4XZaLou4F4nvzdKQbT74LRt94V?cluster=devnet) |
| Receipt of the live JUP Chart check | [EBpV27Ft...](https://explorer.solana.com/tx/EBpV27Ftzads3qUUwDKrPayZ71uwJYEUh3GJLhx1LBhcMLR51ojELw29JU3kmt5DghbKQ3TyzQjTu2zx1HRm3kc?cluster=devnet) |
| Receipt of the live About to graduate report | [4RuPDa87...](https://explorer.solana.com/tx/4RuPDa87foD7qAEQKiw5ZPotqozcPq12Em5FpUWcecwY9dsVxvTKq3hBUe5xnR9D5FtGpQg6YPQnLrg5wzSLeSaj?cluster=devnet) |
| A Token check verdict saved with the Solana Attestation Service | [3r6jq9UM...](https://explorer.solana.com/tx/3r6jq9UMH8cLAyScQ5mMEGe1PjQTjoPaRsAiZ9kbuaivQMjyYaMVJbbTm21k5tjjt95uETiSJVUjdMchYx3wjgYP?cluster=devnet) |
| A report bought over x402 (the payer's transfer) | [3pVi1Ls3...](https://explorer.solana.com/tx/3pVi1Ls3rKpZUoNWiiziwfT7u2JMKdiAEpNukxcMUFXmiTQBCHWtTfFj8QmAegKf4XFcAk7nrQj4HEaMQYPu36yG?cluster=devnet) |

Nothing has been sent on mainnet with real funds. The mainnet paths (swaps built for a user's wallet, Blinks, limit and DCA orders, Squads proposals, the Rule robot's live mode) are proven by simulation with `php bin/proofhound.php dryrun`, which builds each transaction for a wallet that already holds the assets and simulates it on mainnet with nothing signed for that wallet and nothing sent.

## Security review

How it was done, on December 7, 2026:

1. **Our own checks**: every secret, every outgoing request, every place a visitor or a third-party API can put text on a page, the Solana signing paths, and what changes when the app moves behind Railway's proxy.
2. **A second, independent review**: a separate AI code reviewer was given only the code and asked to find what an attacker could do. It was not told our own conclusions.
3. **Every finding was fixed**, and every fix but one is proved by a test that anyone can run (right column). The fixes are live.

This is a code review plus tests, not a paid penetration test. What is still open is listed under [Known limits](#known-limits).

### Findings and fixes

| # | Severity | What could go wrong | Fix | Proof |
| --- | --- | --- | --- | --- |
| 1 | Medium-high | A Telegram chat's account ID on the website was a plain hash of the Telegram user ID, which is public. Anyone could open that user's practice account and alerts, and a link from the bot could redirect someone else's website alerts to another chat. | Chat account IDs are keyed with a random server secret that never leaves the database, and old IDs move over with all their rows. A website's alerts link to the first chat only; another chat is refused. | `tests/security_unit.php` (5 checks) |
| 2 | High, only without `APP_URL` | Links in bot messages took their host from `X-Forwarded-Host`, which the sender sets: a forged header could plant another site's address in buttons. | Links use `APP_URL`, or the `Host` header when it is empty; `X-Forwarded-Host` is ignored. The live site sets `APP_URL`. | `tests/security_unit.php`, `tests/security_http.py` |
| 3 | High, only without a webhook secret | With both `TELEGRAM_WEBHOOK_SECRET` and `CRON_SECRET` empty, the webhook secret fell back to a value anyone could compute, so anyone could post fake updates. | The secret is `TELEGRAM_WEBHOOK_SECRET` or a value derived from the random server secret, and an empty header is refused. | `tests/security_unit.php`, `tests/security_http.py` (2 checks), `tests/verify_live.py` |
| 4 | Medium | Typing "ai trader" (or asking for it over MCP, a paid report or the bot) reached the AI robot without its hourly limit, so the language model's budget could be spent in a loop. | One guard inside the agent itself: however a person reaches the AI robot or the Autopilot, the same shared hourly budget applies. Scheduled runs are not counted. | `tests/security_unit.php` (2 checks) |
| 5 | Medium | Behind Railway's proxy every visitor shared one address, so one person could use up the rate limits for everyone. | Behind a private proxy (including Railway's 100.64.0.0/10 range) the visitor is the right-most public `X-Forwarded-For` entry, the one the proxy added. Entries a client can forge are ignored. | `tests/security_unit.php` (5 checks), `tests/security_http.py` |
| 6 | Medium | Some pages made a fresh CoinGecko or Solana call for any address typed, with no limit: the sell page, the Blink cards, receipts, verification, saved verdicts, payment proofs, and approving a chat swap again while it waited for a signature. | One budget of fresh lookups per visitor (60 per 10 minutes) on those pages, payment proofs limited per visitor, chat swap approvals limited per chat and per visitor, suggestions halved to 60 a minute, and a hard stop of 240 agent runs an hour for all visitors together. | `tests/security_http.py`: the 4th lookup past a limit of 3 is refused while the forged part of the header changes each time |
| 7 | Medium | The public agent log listed chat questions, and through them reports that can hold a shared wallet. | The agent log on the website and in the bot leaves chat runs out. Reports about one wallet (Wallet scan, Portfolio coach, Money trail, Wallet trades) stay out of public lists and are not indexed. | `tests/security_http.py`, `tests/security_unit.php` |
| 8 | Low-medium | Two requests with the same payment proof could both get a report before either marked the payment spent. | A paid payment is claimed in one statement before the report runs; a failed report gives it back for one retry, and a claim left by a run that died is released after 15 minutes. | `tests/security_unit.php` (2 checks) |
| 9 | Low-medium | A language-model answer could carry a link written `//other.site` that looked internal. | Markdown links must start with one slash followed by a path; `//host` and `/\host` stay plain text. | `tests/security_unit.php` |
| 10 | Low | One request to the MCP server could carry thousands of `tools/list` calls. | At most 20 messages per batch. | `tests/security_http.py` (2 checks), `tests/verify_live.py` |
| 11 | Low | A token named "@everyone" would ping a whole Discord server in an alert. | Discord messages are sent with mentions turned off. | Code review (the live site posts nowhere on Discord, so there is no test) |
| 12 | Low | Some limits could be stepped around: three account actions opened a practice account without the opening limit, parallel requests could slip past a limit, and limit counters were never deleted. | Every path that opens an account uses the same limit; each limit step is one atomic statement; old counters are pruned. | `tests/security_unit.php` (2 checks) |
| 13 | Info | `CRON_SECRET` travelled in URLs, where access logs keep it, and the real-time worker received the CoinGecko key from the server. | The secret travels in the `X-Cron-Secret` header and must be 16 characters or more; the worker reads its own key. | `tests/security_http.py` (2 checks) |

Found in our own checks and fixed the same day:

- **Broken symbols in scheduled reports.** On Windows, PHP 7.2 starts in a code-page locale where upper-casing rewrites bytes above 127, so a token named "大A" turned into invalid text and its report was stored without a title. The app now sets a neutral locale at start, the broken report was rebuilt, and a test guards it.
- **A disk that fills before judging.** Scheduled reports write about 25 MB a day. Automatic reports now give up their raw API responses after five days (their figures, formulas and call URLs stay), sooner when the volume passes 400 MB, and the agent loop pauses at 470 MB of the 500 MB volume.
- **A language-model budget spent by schedules.** The optional analyst note is now written only for reports people ask for, so the free daily budget stays for the chat, Ask a question and the AI robot.

The review also checked these, and they were already fine:

- **SQL**: every query that takes outside input uses bound parameters.
- **Pages**: text is escaped on output (`e()`), Markdown is escaped before it is formatted, JSON inside pages escapes `<`, the scripts set `textContent`, and a strict Content Security Policy (`script-src 'self'`) backs this up.
- **Outgoing requests**: every host is fixed, and addresses are validated before any call, so a visitor cannot make the server fetch an address of their choice.
- **Files**: the web root is `public/`; `.env`, `src/`, `data/` and the agent's key are outside it.
- **Secrets**: comparisons use `hash_equals`, errors are generic, and the RPC URL with its key is reduced to its host in the evidence ledger.
- **Solana**: the agent's key signs only memos and attestations it builds itself; swaps for users come back unsigned; the Rule robot's live mode needs three separate settings and has never been switched on.
- **Chat**: chats are scoped to the visitor; trades wait for an Approve tap, and their cards are written by the server from structured fields, not by the model.
- **Cross-site requests**: actions need a custom header, so a form on another site cannot trigger them.

### Security tests

```bash
php tests/security_unit.php     # 22 checks on the app code, with a throwaway database and no network
python tests/security_http.py   # 13 checks over HTTP against a local copy it starts on 127.0.0.1:8239
python tests/verify_live.py     # 20 read-only checks against the live site
```

Last results (December 7, 2026): 22 of 22, 13 of 13 and 20 of 20 passed.

## Secrets

- `.env`, the private note files and `data/` (the database and the agent's signing key) are git-ignored and were never committed: a scan of every committed file for the real secret values and for key patterns (CoinGecko, Groq, Telegram, Helius, GitHub, private keys, 64-byte key arrays) finds nothing.
- On Railway the keys are service variables, each sent through stdin. The container writes them to `.env` at start, readable by the web server only.
- The container image is built from a clean export of the committed files plus the seed database; `.dockerignore` and `.railwayignore` keep secrets, local data and logs out.
- The server never holds a user's Solana key. A wallet created in the browser is encrypted with the user's passcode and never leaves that browser.

## Data integrity

- Every CoinGecko request goes to `https://pro-api.coingecko.com/api/v3` with the key in the `x-cg-pro-api-key` header (`src/CoinGecko.php`). Every block that shows CoinGecko data says so.
- When CoinGecko's flags and the chain disagree (mint or freeze authority), the chain wins and the report says so.
- Busiest DEXes sets aside pools whose volume cannot be real (an unlisted token with an empty pool, or a fortune priced from an unlisted token) and shows them in their own table instead of counting them.
- Estimates and readings are labeled as such: chart readings are not signals, price swings describe the past, and a clean report is research, not advice.

## Known limits

- The site runs on Railway's trial: about 5 dollars of usage shared with two other services, a 0.5 GB volume and 30 trial days. At the current rate the credit lasts past judging, into early January.
- The language model runs on a free tier with a daily token budget per model. When both models have spent it, the chat and Ask a question say they could not answer and the AI robot skips its run until the budget frees up; the checks, scores, receipts and the other agents do not use the model.
- Unsigned limit and DCA order records can be created for any account address and are listed on `/orders?account=`. They move nothing: an order exists on Jupiter only after the account's owner signs it.
- Receipts and saved verdicts are sent on devnet. With `ANCHOR_CLUSTER=mainnet-beta`, every report a visitor starts would cost the agent wallet a fee; that setting is not used.
- CoinGecko records liquidity events only on some DEXes (PumpSwap and Meteora DAMM v2), and its top trader data is in Beta; the reports say so when a token is not covered.
- Rate limits are per visitor address, with a hard hourly stop for everyone. They stop one visitor from spending the API keys; a large flood from many addresses still meets only Railway's edge.
- The security review was done by us and by an AI reviewer. No outside firm has tested the site.
