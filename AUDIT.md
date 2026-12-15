# Proofhound audit

**Version 1.5.15, December 15, 2026, live site https://proofhound.up.railway.app**

This page lists every claim that matters, the evidence for it, and the command that lets anyone check it again. The scripts are in [`tests/`](tests/). Nothing here asks you to take our word for it.

## Verdict

| Area | Result |
| --- | --- |
| It works as described | The live site runs on PHP 8.3 in a Railway container. All 231 pages in its sitemap and app menu answered without an error on December 7, 2026, and eleven agents were run on it end to end, each tracing every figure. 185 offline tests pass. |
| The numbers are real | Every figure in a report is tied to a stored API response and a JSON path, or to a formula over other figures, and a verifier refuses any figure it cannot trace before a report is saved. An independent script that shares no code with the app reads CoinGecko directly and gets the same SOL price (0.10% apart). |
| The Solana side is safe | The server never holds a user's key and never signs for a user: swaps come back unsigned, and `/api/tx/send` only relays what the user's wallet signed. The agent's own key signs only receipts and saved verdicts (on mainnet since December 15, 2026), and price statements it builds itself under their own prefix (see [Signed prices](#signed-prices)). Receipts of the newest live reports match their reports on Solana (3 of 3). |
| Secrets stay secret | No key, token or private key is in the code or in any commit. On Railway the secrets are service variables sent through stdin, never typed on a command line or printed. Private files sit outside the web root and are never served (13 paths checked on the live site). |
| It is safe to use | Our own checks and two independent reviews found 22 issues. The first review of the whole app found 13 (2 high, each only when a setting is left empty, 1 medium-high, 4 medium, 2 low-medium, 3 low, 1 informational); the second review of the ten 1.4 features found 9 (1 high, 2 medium, 1 medium-low, 3 low, 2 informational). All are fixed and live, and 20 of the 22 fixes are proved by a test. Details in [Security review](#security-review), and what is still open in [Known limits](#known-limits). |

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
| The site works on PHP 8.3, not only on the PHP 7.2 it was built on | 231 pages (every sitemap entry plus the app pages) fetched from the live container: no error status, no PHP notice, no dash in the visible text. A scan of 113 PHP files finds no construct PHP 8 refuses (unparenthesized nested ternaries, reserved words, removed functions). | page sweep, `tests/verify_live.py` |
| The agents work, not just the pages | Eleven agents started through the live job API, the same one the browser uses: Token check (BONK, 109 of 109 figures traced), Chart check (43 of 43), Price swings (28 of 28), Supply check (27 of 27), Top traders (33 of 33), Rug pull watch (13 of 13), Network check (37 of 37), Busiest DEXes (70 of 70), About to graduate (87 of 87), Wallet trades (73 of 73) and Money trail (57 of 57). | the reports on the live site |
| Every figure is traced | The newest reports on the live site that carry figures trace all of them (11 of 11). The verifier is attacked daily on `/eval` with altered, miscited, unit-swapped and invented figures. | `tests/verify_live.py`, `/eval` |
| The numbers come from CoinGecko | SOL on the live site against CoinGecko read directly by a script that shares no code with the app: 0.10% apart (the site caches for seconds to minutes). Every report links each figure to the stored response of the call it came from. | `tests/verify_live.py` |
| Reports cannot be changed silently | Each report's SHA-256 is written to Solana mainnet in a Memo transaction signed by the agent (devnet before December 15, 2026). The receipts of the three newest anchored reports on the live site match. | `tests/verify_live.py`, `/receipts` |
| The bot works on the server | Telegram's `getWebhookInfo` points at `https://proofhound.up.railway.app/api/telegram` with no pending update and no error; the webhook refuses any request without its secret header. | `tests/verify_live.py` |
| The MCP server is real | It lists 37 tools on the live site and refuses a batch over 20 messages. | `tests/verify_live.py` |
| The 1.4 features work | The Telegram group guard answered `$BONK`, a pasted mint and `/check@proofhoundbot JUP` against a mock Telegram server, stayed silent for wallets, `$100`, bots and other bots' commands, and only admins could turn it off. A copy-trade follow on a real active trader caught two new buys and ran Check before you buy on each; a rug alarm fired once on a token whose pool money was pulled out. Just graduated checked four real graduations (38 of 38 figures traced each run). Two new Token check rules ran on eight tokens (every figure traced). | `tests/run.php`, the reports |
| Signed prices can be checked on Solana | A price statement signed by the agent key, with the instruction for Solana's Ed25519 signature program, was accepted by that program in a devnet simulation, and a copy with one bit changed was refused. The live oracle's statement verifies and a doubled price does not. | `tests/verify_live.py`, `tests/run.php` |
| Payments work end to end | A paid report over x402 was bought on mainnet on December 15, 2026 (see below) and earlier on devnet: the payer sent 1,000,000 lamports with the Solana Pay reference, Proofhound found and checked the transfer and returned the report. | transaction below |

### On Solana mainnet (since December 15, 2026)

Checked from outside Proofhound: the transaction was read from the public mainnet RPC (`api.mainnet-beta.solana.com`), and the SHA-256 of `/r/48wr2s3qve/canonical`, computed with an ordinary hashing tool, equals the hash in its memo.

| What | Proof |
|---|---|
| Receipt of a live JUP Token check (report `48wr2s3qve`), signed by the agent's mainnet key `54SQLiCogfV2NAD6s7H72HtfJHjvxGTdxQkLJsYc9GAP`, fee 5,000 lamports | [4JKMr1TR...](https://explorer.solana.com/tx/4JKMr1TRkFnr11R8DScJqgQhMEHxbacJqveGs8UHfYUYYfoBqoZF59AGnd49BLStL4tqWjfgMJmdjozGhAQUcj6u) |
| The same Token check's verdict saved with the Solana Attestation Service | [HtxMuWr9...](https://explorer.solana.com/address/HtxMuWr9WrSoYyDcwVnCLjVBXzfwrxvupzmTCLxU6APQ) |
| A report bought over x402 on mainnet: a throwaway payer sent 1,000,000 lamports with the Solana Pay reference, Proofhound found and checked the transfer and returned report `gyt8rfzcyn`; the same payment used again was refused | [4WqD6o3G...](https://explorer.solana.com/tx/4WqD6o3GFfCCX6czQTFDTpDgDWpoDC7Sdo58GqxJzt9J7SKXgwE6LvgpmfHBKJamrauJWaL3WGg23UkvH2oZNbgd) |
| Command to check any receipt yourself | `curl -s https://proofhound.up.railway.app/r/<report id>/canonical \| sha256sum` must print the hash in the receipt's memo |

### On Solana devnet (before December 15, 2026)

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

### Second review: the ten 1.4 features

The same way, on the same day: a separate AI reviewer read only the new code (the group guard, the rug alarm, the copy-trade guard, CoinGecko's MCP server in the chat, the signed price oracle, Just graduated, posts with sources, the two new Token check rules and the weekly card).

| # | Severity | What could go wrong | Fix | Proof |
| --- | --- | --- | --- | --- |
| 1 | High | A 300 KB "signature" sent to `/api/oracle/verify` made the base58 decoder run for minutes; eight such requests would hold every web worker. | The oracle refuses any signature that is not 80 to 90 base58 characters before decoding, and the decoder refuses input over 128 characters. | `tests/security_http.py` (refused in under two seconds), `tests/run.php` (2 checks) |
| 2 | Medium | The public agent page listed the newest alerts, which now include rug alarms and followed buys that point to someone's wallet. | The agent page shows token alerts only; wallet alerts, rug alarms and followed buys are never listed. | `tests/security_http.py` |
| 3 | Medium | The language model's code ran on CoinGecko's MCP server, and any number it returned became evidence, so code that returned a constant could plant a "sourced" figure. | Only one SDK call with literal arguments is accepted, and its result is used as CoinGecko returned it; the model picks numbers by JSON path, never by computing them. | `tests/run.php` (3 checks: accepted, refused, fields) |
| 4 | Medium-low | One address could fill the copy-trade list with many client IDs, and the loop read few wallets per tick. | At most 15 follows per visitor address, 300 in all, wallets read per tick grow with the list (up to 20), at most 4 fresh buy checks per tick, and a limit on the bot's follow button. | `tests/security_http.py` (copy-trade checks) |
| 5 | Low | One group could use the whole hourly budget of new checks, lookups were not budgeted, and help or refusal replies were not limited. | 30 checks per group per hour (the shared budget is 120), a global lookup budget, and at most three help or status replies per person per five minutes. | Code review (Telegram limits need a live bot) |
| 6 | Low | The sell test used a top holder, often an insider that a honeypot lets sell. | Recent buyers from the trade sample are tried first; when a top holder is used, the check says so and that a buyer's sale would be stronger. | The Token check reports (BONK and WIF sold from a recent buyer's wallet) |
| 7 | Info | The oracle accepted loosely typed fields, could sign a price of zero, and signed prices from thin pools. | Exact field types, no zero or unwritable price, and a token whose pools hold under 10,000 USD is not signed; the pools' money is now part of the signed statement. | `tests/run.php` (oracle checks) |
| 8 | Low | A post could be built from the news about a wallet's holdings or from an answer that read a wallet. | Posts are refused for any report about a wallet address and any answer that used a wallet tool. | `tests/run.php` |
| 9 | Info | Trade fields from CoinGecko reached links unchecked, the MCP server's full URL was stored, and its replies had no size limit. | Addresses and hashes are validated, only the host is stored, and replies over 2 MB are cut off. | `tests/run.php` |

### Signed prices

The oracle signs with the agent's key, the same one that signs receipt memos and attestations. The three never mix: an oracle message starts with `proofhound:oracle:v1` on its own line, a receipt memo with `proofhound:v1:`, and an attestation is a Solana transaction; the oracle signs only statements it builds itself from CoinGecko's answer, never input from a caller.

Found in our own checks and fixed the same day:

- **A receipt that did not match its own report.** The live check caught one scheduled report (a Just graduated run on December 9) whose receipt no longer matched: a token's text came from the API with broken characters, which change shape when the report is written as JSON, so the stored report hashed differently from the one that was signed. The hash is now taken from the report exactly as it is stored, and a test guards it. That one earlier report still shows "does not match" on its receipt page, as it should.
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

### Claims that were not true on the live site

A second pass over every claim on December 13, 2026, compared each one with the code and the live site. One was not true there: the README and the submission say the CoinGecko WebSocket streams followed tokens for alerts within seconds, but the worker (`bin/stream.mjs`) had only run on the development laptop. The container had no Node and its start script did not run it, so the live home page said "Real-time stream: off" and alerts fell back to checks every 10 minutes. Since 1.5.7 the image carries Node 22 and `deploy/railway/start.sh` runs the worker and restarts it when it stops; after the deploy the container log showed "real-time stream worker on, Node v22.24.0" and the live home page "live on the CoinGecko WebSocket for 6 watched tokens". The same pass found four stale counts in the README (bot commands, catalog entries, risk checks, HTTP security checks), now corrected. Everything else checked out: 64 catalog entries, 21 registry agents, 39 MCP tools on the live server, 53 CoinGecko endpoints (48 seen in the calls of the last 6,000 reports, 5 more used rarely), 23 Token check rules (21 for every token, 2 more for tokens under two weeks old), and both robots, the scans and the summaries running on their schedules.

### Site check (1.5.13)

On December 15, 2026 every page in the live sitemap and the Menu was opened in a real browser (Chromium through Playwright) at 390 by 844 and 1440 by 900 pixels, in the simple view and in Research mode: 116 pages in all four ways (464 visits), the 200 reports in the sitemap on a phone in the simple view and on a desktop in Research mode (400 visits), and one report of each kind, including kinds the sitemap leaves out, in all four ways (68 visits). Each visit recorded the HTTP status, console errors, failed requests, sideways scrolling, broken images, spinners still turning after 20 seconds, the words n/a, NaN, undefined, null, Infinity and [object Object] in the visible text, and any dash, ellipsis character, curly quote, arrow or emoji. All 932 visits answered 200 with no console error, no failed request, no broken image and no stuck spinner, except /telegram, which forwards to t.me as it should. NaN, undefined, null, Infinity and [object Object] never appeared; n/a appears only as the no data mark in a few table cells. What it found, all fixed in 1.5.13:

| Found | Where | Fix |
|---|---|---|
| A space before punctuation, "a score of 7/100 . 20 of 21 checks", "liquidity $33.3K , mint and freeze revoked ." | The simple view of reports, the home page and /scout. The simple view hides the source tags, but the space before each tag stayed | The space before a tag is rendered inside the tag's own hidden span (`Markdown::inline`, class `cite-gap`). Tested in `tests/run.php` |
| No room between the buttons and "Check it yourself" in the Receipt on Solana box, and its `curl` line wider than the box | Every report, every width; at 390 pixels the line made /scout scroll sideways | Spacing and wrapping in `app.css`; the Verdict saved on Solana box got the same room above its buttons |
| A chat answer called PAXG's chart "modestly bullish", while the Chart check promises readings, not signals | The chat | The chat, the analyst note and Ask about this report are told to give readings; `Verifier::directional` catches bullish, bearish and buy or sell signals (negations such as "not a signal to sell" pass), the draft is sent back once, and a second miss falls back to the agents' own memos. Tested in `tests/run.php` |
| Ellipsis characters and curly quotes | Report titles written before 1.5.8 (wallet scans, coach, news, compare), older report text, the menu, /watch, /method, /tour, the trader's thesis rows, loading lines, model text, the Telegram bot | Old titles and older report text read with plain characters at display time (`title_plain`, `Markdown::inline`; the stored report and its receipt hash are unchanged); copy, the bot and model text use keyboard characters (`Llm::tidy`) |
| An example chip holding a whole wallet address pushed the page to 406 pixels | /skills/trail, /skills/coach, /skills/trades at 390 pixels | The chip wraps inside the page |
| The example tag in "tap a tag such as E4" was hidden in the simple view, leaving "such as ." | /method, /tour | Demo tags stay visible |
| Middle dots, bullet characters, arrows and emoji | Report headers, the lists on /, /reports, /scout, /guard, /orders, /agent and token pages, the run status line, every message and button of the Telegram bot | Plain commas, a thin divider or spacing in CSS for the run status line; in the bot, hyphens for lists, words for risk levels, checks and moves ([Pass], [Caution], [Fail], up 4.1%), and buttons that say what they do (Check BONK, Next: #2) |
| Chart axis labels in full digits ("$2,955,783,489,915") were cut off at the left edge | The total market cap chart in Market mood reports at 390 pixels | Axis labels use the short form ($2.96T); the end label and the screen reader text keep the full figure |

Left as they are: the up and down triangles next to price changes (a text glyph, not an SVG icon) on /market, /trader and in report tables, and the n/a mark in table cells with no data; changing either is a design choice. A few logos of brand-new coins never finish loading because CoinGecko lists them at an address that does not answer; that is CoinGecko's data.

### Phone review (1.5.15)

On December 15, 2026 the live site was opened on three phones in Playwright (iPhone 13 and iPhone SE, 3rd generation, on WebKit, and Pixel 7 on Chromium, all with touch) and at 320 pixels. The fixes were checked on a local copy at 320, 375 and 1440 pixels before release.

| Found | Where | Fix |
|---|---|---|
| A touch-only tap-area rule for links in lists also hit styled links: icons stacked above titles, doors of different widths, Contents numbers glued to their titles ("1At a glance") | Home doors, /reports, /menu, report Contents, guide pages, every phone | The rule now has no weight (`:where()` in `app.css`), so a styled link keeps its layout and a plain link in a list still gets the taller area |
| The simple view's Contents listed all 22 sections instead of 6, and a hidden one did nothing when tapped | Reports on a first visit in Safari, while the stylesheet was still loading | Sections are chosen from the fold classes, not only from the layout; a jump to a folded section opens the details first (`app.js` `buildToc`) |
| The evidence ledger's Source column was squeezed to 53 pixels and the Value column was off screen | Reports in Research mode on phones | Under 640 pixels each item stacks: tag, what it is, the value, the source; on wider screens a long value wraps and the source keeps room for its path |
| Back with the Menu or an evidence slip open left the page | Every page on a phone | Opening one adds a history entry; Back closes it, and closing it another way removes the entry again |
| The page behind an evidence slip and the first-visit choice scrolled while dimmed | Phones | Both lock the page the way the Menu does |
| Menu search results landed under 15 shortcut chips, near the keyboard | The Menu | The chips hide while the search box has text |
| Tables cut at the right edge with no sign that they scroll ("Loss lir", "Signed, check i") | /trader, /receipts, chat cards, reports | The side that hides more columns fades out; tighter column spacing on phones; a status badge in a table keeps its full width in Safari; a time in the first column no longer reserves room for a token name |
| Hide the details dropped iPhone users about 3,000 pixels down, into the footer | Long reports in the simple view | The button stays where it was after folding |
| A full stop after an explained word or a source tag started the next line (". It trades at") | Reports, chat | The word, its tags and the punctuation after them stay together |
| Feature descriptions cut twice (by the server and by a two-line clamp, ending mid-word); chat checks cut after three lines, hiding the key number | The Menu, /menu, chat | No clamp; a long description is shortened at a clause or a whole word, never with a bracket left open (tested) |
| An empty "Today's summary" card in a chat answer | /chat | A card with no chart, check, table or verdict is left out (tested) |
| The logo squashed to 9 pixels, two focus rings on the Menu search, the header 30 pixels too wide at 320 pixels, no side padding for a phone held sideways | Header, Menu, every page | Fixed size for the logo, one ring, an icon-only account pill under 360 pixels, safe-area padding |
| Tap targets of 15 to 40 pixels | The word explanation's close button and link, What is Research mode?, Signed, check it, the robot tabs, Open the full report in the chat | 44 pixels |
| "1 other tokens copy the ticker", "See a risky buy get Do not buy", "A file named trader.stop in the data folder", the MCP command broken inside a word, a multiplication sign on /track | Reports (also older stored ones, fixed on screen only), /tour, /trader, /track | Plain wording, break points at the dots of the address, and "1.5x" |
| The first-visit choice had no close button, and tapping outside turned on the denser Research view | First visit | A labelled close button; closing without a choice picks the simple view; its two previews load at once |
| The Simple preview in the first-visit choice still showed the older "7/100 . 20" spacing | First visit | Both previews retaken from the 1.5.15 pages, one BONK check for the pair |

Not changed: the README's own animation of the simple view (`docs/screenshots/research-off.gif`, taken from the live site on 1.5.12) still shows the older "7/100 . 20" spacing; it should be retaken from the live site after this release.

### Live volume full (1.5.9)

On December 13, 2026, from about 03:00 UTC, the live volume (0.5 GB) was full: the log showed "database or disk is full", and every write failed, so rate-limited lookups, token search, signed prices, receipts and new reports answered with errors until the fix was deployed. Cause: the hourly cleanup deleted old raw responses, but SQLite keeps freed pages inside its file, so the file only grew. Fix: reports older than two days are stored compressed (`Store::compressOld`, read back by `Store::decode`), freed pages return to the disk at every cleanup (`PRAGMA auto_vacuum = INCREMENTAL` with `incremental_vacuum`), and `deploy/railway/start.sh` compacts the database on the container's own disk when the volume is past `VOLUME_WARN_MB` (`php bin/proofhound.php compact /tmp`: the copy must pass `quick_check` and hold the same number of reports before it replaces the file). No report is deleted. On a copy of the development database: 113 MB down to 43 MB, 773 reports stored compressed, and every receipt hash that matched before still matches (10 reports from December 6 and 7, written before the 1.5.2 hash fix, did not match before and still do not).

### Mainnet trades (1.5.5)

A report from use on mainnet ("Unexpected error" in the wallet) was traced to five causes, each fixed where it starts:

| What went wrong | Cause | Fix |
|---|---|---|
| Phantom said only "Unexpected error" | A transaction that would fail (a wallet with no SOL or too little, a quote that expired, a price that moved) was handed to the wallet as it was, and Phantom names every such failure the same way | Every transaction built for a person's wallet (buy, sell, limit, DCA, cancel, Account page swap) is run through Solana's `simulateTransaction` first (`Solana::preflight`). A failure comes back as a sentence that says what to do, and the wallet never sees that transaction. Checked on mainnet: a wallet with no account, a 50 SOL buy from a wallet holding about 4, and a 0.01 SOL buy that simulates cleanly |
| A transaction expired before it was signed | On the Account page the trade is built when it is checked, and signed when the person presses Sign; a Jupiter blockhash lapses after about a minute | A transaction older than 25 seconds is built again, with a fresh quote, right before it is signed |
| "Jupiter could not build it: HTTP 429" and "no route to sell" | Jupiter's free API answers 429 when busy; quotes were not retried and building retried only on server errors | Quotes and builds retry on 429 with a growing pause, and a busy answer is worded as busy |
| A safe token could be marked hard to sell | A busy answer to the sell-back quote counted as "no way to sell the same amount back", a failed check | A busy Jupiter is now "unknown" in the Token check and a warning in Check a buy, never a failure. Tested in `tests/run.php` |
| "Unexpected token" or "Unexpected end of JSON input" in the page | A fatal PHP error (time limit, memory) left an empty answer, an unknown `/api/` address answered with an HTML page, and six places in the scripts parsed JSON without a guard | A shutdown handler answers a fatal error in JSON (or a short error page); unknown `/api/` addresses answer 404 in JSON; all scripts read answers through one reader that turns HTML or an empty body into a plain sentence; wallet errors are translated (`walletError`) |

The same pass found three smaller faults, also fixed: a sentence typed for a chosen agent ("Futures bets on SOL", "Where to sell JUP?") was searched as a coin name, and the home example "Whale watch on BONK" asked about a token called "watch"; a model's quota error showed the provider's account id inside the report steps; code blocks on `/oracle` and the steps on `/tour` were wider than a 375 pixel screen.

### Security tests

```bash
php tests/security_unit.php     # 22 checks on the app code, with a throwaway database and no network
python tests/security_http.py   # 21 checks over HTTP against a local copy it starts on 127.0.0.1:8239
python tests/verify_live.py     # 22 read-only checks against the live site
```

Last results (December 13, 2026): 22 of 22 and 21 of 21 passed; the live checks are listed in [tests/README.md](tests/README.md).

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
- Receipts and saved verdicts are sent on mainnet since December 15, 2026, so every report costs the agent wallet one signature fee (0.000005 SOL) and each saved verdict some account rent. Saved verdicts are capped at 3 a day and stop before a reserve of 0.03 SOL kept for receipts; when the wallet runs dry, reports are still saved with their hash and get no receipt until it is funded again.
- CoinGecko records liquidity events only on some DEXes (PumpSwap and Meteora DAMM v2), and its top trader data is in Beta; the reports say so when a token is not covered.
- Rate limits are per visitor address, with a hard hourly stop for everyone. They stop one visitor from spending the API keys; a large flood from many addresses still meets only Railway's edge.
- The group guard sees pasted addresses only when the bot is a group admin (or its privacy mode is off); its limits are proved by code review, since testing them needs a live bot in a live group.
- The keyless CoinGecko MCP server has shared limits, and its data can lag the Pro API a little; the chat uses it only for questions Proofhound's own agents do not cover.
- The security reviews were done by us and by AI reviewers. No outside firm has tested the site.
