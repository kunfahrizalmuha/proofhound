<?php
use Proofhound\Risk;
use Proofhound\Skills\Scout;

$rules = [
    ['mint_authority', 'Printing new tokens (mint authority)', 'Read from the mint account on Solana (CoinGecko flag as cross-check).', 'Active authority fails.'],
    ['freeze_authority', 'Freezing your tokens (freeze authority)', 'Read from the mint account on Solana (CoinGecko flag as cross-check).', 'Active authority fails.'],
    ['token_program', 'Hidden token rules (Token-2022 extensions)', 'Token-2022 extensions on the mint account.', 'Permanent delegate, frozen default state, non-transferable, paused, or a transfer fee of 500 bps or more fail. Transfer hooks, pausable and smaller fees need caution.'],
    ['honeypot', 'Honeypot test', 'CoinGecko token info is_honeypot.', 'Flagged fails; not assessed is reported as no data.'],
    ['sell_route', 'Selling it back', 'Jupiter quote for a 1 SOL buy, then for selling the same amount back.', 'No sell route fails; round-trip cost of 25% or more fails, 8% or more needs caution.'],
    ['sell_sim', 'Selling works from a real wallet', 'Jupiter builds a sale of about $20 for a top holder that is an ordinary wallet (no CoinGecko label, a system account with SOL for the fee); Solana simulates it with no signature. Nothing is sent.', 'Stopped by the token itself (a frozen account, transfers turned off or paused, a transfer hook) fails; any other error needs caution; a fee or slippage stop, no route or no suitable wallet is no data.'],
    ['liquidity', 'Money in trading pools (DEX liquidity)', 'CoinGecko total_reserve_in_usd across all pools.', 'Under $10K fails, under $100K needs caution.'],
    ['lp_lock', 'Money in the pool locked', 'CoinGecko pool detail locked_liquidity_percentage for the two deepest pools.', 'For a token younger than 30 days and not listed on CoinGecko: under 10% locked or burned fails, under 90% needs caution. Older or listed tokens are reported for information, and a token on its launchpad bonding curve passes.'],
    ['depth', 'Price impact of a buy', 'Jupiter priceImpactPct.', '5% or more fails, 1% or more needs caution.'],
    ['price_gap', 'Price versus CoinGecko', 'Jupiter implied price against the CoinGecko onchain price.', 'A gap of 10% or more fails, 3% or more needs caution.'],
    ['concentration', 'Big holders', 'CoinGecko holder distribution (top 10 share).', 'Over 60% fails, over 35% needs caution.'],
    ['dev_holding', "Creator's share", 'CoinGecko developer_holding_percentage.', 'Over 20% fails, over 5% needs caution.'],
    ['gt_score', 'GeckoTerminal trust score', 'CoinGecko gt_score.', 'Under 30 fails, under 55 needs caution.'],
    ['pool_age', 'Token age', 'Oldest pool_created_at among pools with liquidity.', 'Under 6 hours fails, under 3 days needs caution.'],
    ['activity', 'Trading activity', '24h volume and volume to liquidity.', 'Under $5K or over 25x liquidity needs caution.'],
    ['flow', 'Buyers versus sellers', 'Buys and sells in the deepest pool over 24h.', 'Buys under 35% of trades need caution.'],
    ['listing', 'Listed on CoinGecko', 'Whether the token has a CoinGecko coin ID.', 'Unlisted needs caution.'],
    ['socials', 'Website and socials', 'Website and social links in CoinGecko token info.', 'None listed needs caution.'],
    ['authenticity', 'Real token or copycat', 'CoinGecko pool search for other Solana tokens with the same symbol.', 'Not the CoinGecko-listed token while a listed one exists, or another copy with 10x the liquidity, fails. Unlisted copies need caution.'],
    ['holder_trend', 'Holders joining or leaving', 'CoinGecko holder count history (30 days).', 'Holders falling more than 3% in 7d needs caution.'],
    ['wash', 'Real or fake trading', 'The last 300 trades across all pools.', 'Over 50% of volume from 3 wallets, or over 60% from wallets that both buy and sell, needs caution when liquidity is under $1M.'],
    ['bundle', 'Bought up at launch (bundles and snipers)', 'Tokens younger than 14 days: the launch block and the next two, read on Solana; buyer wallet histories.', 'Four or more wallets taking 20% of supply in the first three slots fails; 10%, or three fresh wallets among the first buyers, needs caution.'],
    ['deployer', "The creator's record", 'The fee payer of the launch transaction: its balance of the token now, its age, and its other tokens on CoinGecko.', 'Holding 30% or more of supply, or ten dead earlier tokens, fails; 10%, three dead tokens, or a wallet made for the launch needs caution.'],
];
$sr = Scout::rules();
?>
<section class="page-head wrap">
  <h1>How Proofhound works</h1>
  <p class="lead">Proofhound is an agent with one rule it cannot break: it may only write a number that sits in its evidence ledger. Everything below explains where the evidence comes from, how it is scored, and how you can check it.</p>
</section>

<div class="wrap method">
  <nav class="toc" aria-label="On this page">
    <a href="#sources">Data sources</a>
    <a href="#ledger">Evidence ledger</a>
    <a href="#rules">Risk rules</a>
    <a href="#trader">Rule robot</a>
    <a href="#launch">First buyers at launch</a>
    <a href="#guard">Check before you buy</a>
    <a href="#orders">Selling and orders</a>
    <a href="#research">Research tools</a>
    <a href="#signals">Smart money, themes, stablecoins</a>
    <a href="#scout">What runs on its own</a>
    <a href="#track">Track record</a>
    <a href="#agent">Ask a question</a>
    <a href="#aitrader">AI robot</a>
    <a href="#account">Practice account and agents</a>
    <a href="#realtime">Real time and onchain</a>
    <a href="#x402">Pay per report</a>
    <a href="#eval">Honesty test</a>
    <a href="#verify">Verification</a>
    <a href="#limits">Limits</a>
  </nav>
  <div class="method-body prose">
    <h2 id="sources">Data sources</h2>
    <p><strong>CoinGecko API</strong> (Analyst plan, Pro endpoints) is the core. A token report calls, in parallel:</p>
    <ul>
      <li>Onchain token data with top pools, token info (security flags, holder distribution, trust score), top holders, pools for the token, daily and hourly OHLCV, and recent trades.</li>
      <li>For listed coins: the coin profile (market data, categories, all-time high), Coin Insights, the category map and the category's largest coins as peers.</li>
      <li>Simple price for SOL, the pools megafilter and new pools for the scout, trending pools and categories for market context, and wallet balances and profit and loss (PnL) for the wallet scan.</li>
    </ul>
    <p><strong>Solana RPC</strong> is the source of truth for the mint: <code>getAccountInfo</code> and <code>getMultipleAccounts</code> with parsed data give the token program, mint authority, freeze authority, supply and Token-2022 extensions. It also reads native SOL balances and sends the receipts.</p>
    <p><strong>Jupiter</strong> quotes a real 1 SOL buy and the sell-back, exit sizes of $1K, $10K and $100K, every trading decision, and the rebalance in the wallet scan. For users Proofhound only builds transactions that their own wallet signs. Its rule robot trades practice money (on paper) at these quotes by default; live mode signs with a separate, capped trading key.</p>
    <p><strong>Pyth and stake pools on Solana</strong>: the stablecoin check reads Pyth's price accounts and the SPL stake pool accounts of liquid staking tokens directly from Solana, checking the feed ID or pool mint stored in each account before using it.</p>

    <h2 id="ledger">The evidence ledger</h2>
    <p>Every API call is recorded with its URL, status, timing, cache age and full response. Every figure the agent may use is recorded as an evidence item with a tag such as <span class="cite cite-demo">E7</span>: a label, the value, the call it came from and the JSON path inside that response. Computed figures (a 7 day change from daily closes, a buy share, a risk score) are recorded with their formula and inputs.</p>
    <p>The writer builds the memo only from the ledger, and every number it prints carries its tag. Tap any tag in a report to see the slip with the endpoint, path, fetch time and a link to the stored raw response.</p>

    <h2 id="rules">Risk rules</h2>
    <p>Twenty-three fixed rules score a token; the last two run only on tokens younger than 14 days, and the real-wallet sale runs on full checks only (not on the quick checks inside other agents). A failed rule adds its weight to the risk score; a caution adds a third of it; a rule with no data adds nothing and is counted as missing coverage. A failed mint, freeze, extension, honeypot, sell-back, real-wallet sale or ticker-authenticity rule makes the verdict at least High whatever the score. Scores of 0 to 19 are Low, 20 to 44 Moderate, 45 to 69 High and 70 or more Critical. Each weight is multiplied by a calibration factor learned from the <a href="/track#tr-cal">track record</a>, between 0.6 and 1.5 and 1.0 until enough decisions have played out.</p>
    <div class="table-scroll">
      <table class="t">
        <thead><tr><th scope="col">Rule</th><th scope="col" class="num">Weight</th><th scope="col">Data</th><th scope="col">Thresholds</th></tr></thead>
        <tbody>
          <?php foreach ($rules as $x): ?>
          <tr><td><strong><?= e($x[1]) ?></strong></td><td class="num"><?= (int) Risk::WEIGHTS[$x[0]] ?></td><td><?= e($x[2]) ?></td><td><?= e($x[3]) ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p>The wallet scan uses four checks instead: <strong>Cash buffer (stablecoins)</strong> (weight <?= (int) Risk::WEIGHTS['stable_share'] ?>), <strong>Too much in one token</strong> (<?= (int) Risk::WEIGHTS['wallet_concentration'] ?>), <strong>Easy to sell</strong>, measured against the money in each token's trading pools (<?= (int) Risk::WEIGHTS['exit_liquidity'] ?>), and <strong>Risky tokens in the wallet</strong> (<?= (int) Risk::WEIGHTS['risky_holdings'] ?>). You set the limits on the form.</p>

    <h2 id="trader">The rule robot</h2>
    <p>Every <?= (int) env('TRADER_INTERVAL_MIN', 15) ?> minutes the rule robot re-prices its open positions and sells when any sell rule fires: <strong>Loss limit</strong> (down 12%), <strong>Profit target</strong> (up 30%), <strong>Drop from the peak</strong> (15% under the peak once up 10%), <strong>Time limit</strong> (72 hours held), <strong>Money pulled from trading pools</strong> (half of it gone) or <strong>Worse risk rating</strong> (a newer Proofhound report rating the token High or Critical). Then it gathers candidates from trending pools, new tokens the scout kept, smart-money buys and hot theme leaders, pre-screens them in one CoinGecko call, and runs a full decision on the best two: a light token check, the exact order priced on Jupiter with its sell-back, and the buy rules: <strong>Safety checks</strong> (Low or Moderate risk), <strong>Money in trading pools</strong> ($150K), <strong>Amount traded per day</strong> ($100K), <strong>Price trend</strong> (rising, without shooting straight up in 24h), <strong>Token age</strong> (a pool at least a day old), <strong>Price move from this buy</strong> (at most 2%), <strong>Cost of selling it back</strong> (at most 5%), <strong>Buy price versus market price</strong> (at most 3% above CoinGecko), <strong>Overall market mood</strong> (no new buys while it is risk-off) and <strong>Room for a new trade</strong> (a free slot and enough cash). Every buy, skip and sell is a verified report; skipped tokens are tracked too, so the <a href="/track">track record</a> shows whether its passes were right.</p>
    <p>Practice mode (paper trading) fills at Jupiter's quote for the exact order. Live mode needs a separate key and an explicit confirmation setting; it caps each trade and each day, simulates every swap before sending it, reads the real fill back from the chain, and stops when a file named trader.stop appears. The <a href="/trader">robots page</a> shows equity, positions, every decision and a test of the rules on any token.</p>

    <h2 id="launch">First buyers at launch</h2>
    <p>For tokens younger than 14 days the report goes back to the launch on Solana. The Metaplex metadata account is created with the mint and rarely touched again, so its oldest signature is the launch transaction even for a token with tens of thousands of trades. The launch block and the next two are read whole; every wallet whose balance of the token rose is an early buyer. Their histories show whether they were fresh wallets, and the deployer's balance, age and other tokens (checked on CoinGecko) show whether it still controls the supply or has a trail of dead launches.</p>

    <h2 id="guard">Check before you buy, Blink and MCP</h2>
    <p>Check before you buy gives a decision, not a score: Looks OK to buy, Be careful or Do not buy. For a buy of a token with SOL it quotes the exact size on Jupiter, compares the tokens delivered with what the CoinGecko onchain price implies, reads the mint on Solana, and quotes the sell-back. It says Do not buy on a live mint or freeze authority (only noted above a $1B market cap, where issuers such as Circle keep them), a fill 5% or more below market, 10% price impact, under $10K of liquidity, no sell route or a 25% round-trip cost, a honeypot flag or a dangerous Token-2022 extension.</p>
    <p>The same check runs behind a <strong>Solana Action</strong> at <code>/api/actions/guarded-swap</code> (listed in <code>/actions.json</code>). A Blink client asks for a buy; the server runs the check again and only if the answer is not Do not buy does it ask Jupiter to build the swap for the user's wallet to sign. Proofhound never holds funds. On a report the same flow runs in the page through the Wallet Standard, with no SDK.</p>
    <p>Other AI agents can use Proofhound through its <strong>MCP server</strong> at <code>/mcp</code> (streamable HTTP, JSON responses) with <?= count(\Proofhound\Api::tools()) ?> tools: <?php $mcpNames = array_column(\Proofhound\Api::tools(), 'name'); $mcpLast = array_pop($mcpNames); echo implode(', ', array_map(function ($n) { return '<code>' . e($n) . '</code>'; }, $mcpNames)) . ' and <code>' . e($mcpLast) . '</code>'; ?>. Each answer carries the evidence tags and an evidence list mapping every tag to its endpoint and JSON path. Bots without MCP can call <code>/api/guard</code>.</p>

    <h2 id="orders">Exits and orders</h2>
    <ul>
      <li><strong>Sell a token (one-tap exit)</strong> (<code>/exit</code> and the Blink at <code>/api/actions/exit</code>) reads your balance on Solana, quotes selling 25, 50 or 100 percent on Jupiter, warns on a large price impact and builds the sale for your wallet to sign. Alerts carry the link.</li>
      <li><strong>Buy later at a price (limit order) and buy in parts on a schedule (DCA)</strong> use Jupiter's Trigger and Recurring programs. Check before you buy runs first and nothing is built when the answer is Do not buy. While the order is open, a newer report rating the token High, a Do not buy answer or a Why it crashed report flags it on your <a href="/orders">orders page</a>, where a cancel is one signature.</li>
    </ul>

    <h2 id="research">Research tools</h2>
    <ul>
      <li><strong>Compare</strong> (“BONK vs WIF”) runs a token check on two or three tokens into one ledger and marks the safer or stronger value on ten metrics.</li>
      <li><strong>Copycat check</strong> searches CoinGecko's Solana pools for other tokens using the same ticker and flags a mint that is not the CoinGecko-listed one.</li>
      <li><strong>Holder trend</strong> reads CoinGecko's 30 day holder count history.</li>
      <li><strong>Trade forensics</strong> reads the last 300 trades: how much volume came from the three busiest wallets and from wallets that both buy and sell, a sign of bots or wash trading.</li>
      <li><strong>Exit test</strong>: sales worth $1K, $10K and $100K quoted on Jupiter against the CoinGecko price, and the largest size that loses under 3%.</li>
      <li><strong>Test the robot's rules</strong> (a backtest) replays the rule robot's price rules on a token's last 1,000 hourly candles, paying the round-trip cost measured on Jupiter today, against buy and hold. It says plainly which rules cannot be replayed.</li>
      <li><strong>Why it crashed</strong>: when a token the agent decided on crashes, it rebuilds the timeline from hourly candles, compares price and liquidity with its earlier report, names the largest sellers and whether they were top holders, and links the call it is judging.</li>
      <li><strong>Token history</strong> at <code>/t/BONK</code> or <code>/t/&lt;mint&gt;</code>: every report on a token, the risk score over time, what happened after each decision and its verdict saved on Solana.</li>
      <li><strong>What changed</strong>: when a token was checked before, the report compares risk score, price, liquidity, holder concentration, trust score and authorities with the previous report, citing the old values from that report.</li>
    </ul>

    <h2 id="scout">What runs on its own</h2>
    <p>The new-token scout runs every <?= (int) env('SCOUT_INTERVAL_MIN', 20) ?> minutes with no human input. It asks the CoinGecko megafilter for Solana pools created in the last <?= (int) $sr['max_age_h'] ?> hours, newest first, skips pools it has already screened, reads up to <?= (int) $sr['batch'] ?> base-token mints on Solana in one call and fetches their CoinGecko security data. A pool is kept only if it has at least $<?= number_format($sr['min_liq']) ?> of liquidity and <?= (int) $sr['min_tx'] ?> trades in 24h, revoked mint and freeze authority, no risky extension, no honeypot flag, a top 10 holder share of at most <?= (int) $sr['max_top10'] ?>%, a deployer stake of at most <?= (int) $sr['max_dev'] ?>%, a trust score of at least <?= (int) $sr['min_gt'] ?>, sells as well as buys, and no 1h drop of <?= (int) $sr['max_drop_1h'] ?>% or more. Each brief is saved as a report, signed on Solana and posted to Telegram or Discord when configured.</p>
    <p>The alerts loop runs every <?= (int) env('WATCH_INTERVAL_MIN', 10) ?> minutes. It prices every watched mint in batches of 30, reads all of them on Solana in one call, and compares with the last check. A price move or liquidity drop past your thresholds, or a mint or freeze authority that reappears, writes an alert and starts a “why did it move” report automatically (at most once per token every two hours).</p>

    <p>Every <?= (int) round(env('BRIEF_INTERVAL_MIN', 360) / 60) ?> hours the agent writes <strong>today's summary</strong> of the Solana market: movers among the largest Solana coins, sector moves, the trending pools with their mints read on Solana, and Solana news from CoinGecko Insights. Every <?= (int) env('WALLET_WATCH_INTERVAL_MIN', 60) ?> minutes the <strong>wallet alerts</strong> re-run the wallet scan of each watched wallet and alert when its risk level rises, a new wallet check fails or its value moves 20% or more. The <a href="/agent">agent log</a> lists every run and who started it.</p>

    <h2 id="signals">Smart money, hot themes and stablecoins</h2>
    <ul>
      <li><strong>Smart money</strong>: the largest recent buyers of trending tokens are vetted with CoinGecko wallet PnL. Wallets with $25K to $20M of realized profit, half or more of their closed tokens in profit and 5 to 2,000 tokens traded are followed; their balances are re-read every hour and a new position worth $1,000 or more becomes a signal for the rule robot.</li>
      <li><strong>Hot themes</strong>: GeckoTerminal categories through the CoinGecko API, ranked by 24h volume change, with CoinGecko sector moves for the wider market; the busiest Solana pools of the three hottest themes are read on Solana, and clean leaders become candidates for the rule robot.</li>
      <li><strong>Stablecoin check</strong>: USDC, USDT, PYUSD and USDS against one dollar, and JitoSOL, bSOL, JupSOL and mSOL against their stake pool rate, each priced by CoinGecko, by Pyth on Solana and by a real Jupiter sale. Drifting past 0.5% (stablecoins) or 1% (staking tokens) is a caution, past 2% or 3% a failure, and the operator is alerted.</li>
    </ul>

    <h2 id="track">Track record</h2>
    <p>Every scout keep or drop, Check before you buy answer and token check risk level is stored with the token's CoinGecko price and liquidity at that moment, and re-priced after 1 hour, 24 hours and 7 days. The <a href="/track">track record</a> shows median changes and how many crashed (down 50% or more) or lost their liquidity, for each kind of decision, including the rule robot's buys against its skips. The same outcomes drive the calibration of rule weights described under risk rules.</p>

    <h2 id="agent">Ask a question</h2>
    <p>When a language model is configured, open questions go to an agent loop: the model sees Proofhound's skills as tools, decides which to call (up to five calls), and reads only the tagged facts they return. Its answer goes through the verifier; one retry is allowed, and if it still cites a figure that is not in the ledger, the report shows the tools' own memos instead and says why.</p>

    <h2 id="aitrader">The AI robot</h2>
    <p>The <a href="/trader?book=ai">AI robot</a> follows the CoinGecko market-agent recipe and adds guardrails. Every hour a language model gets six tools: its own book, the rule robot's pre-screened candidates, the market (CoinGecko global data, top gainers and losers, trending searches), the latest CoinGecko news, a full token check, and hourly price history. It calls what it needs, then returns a market view and a buy, sell or hold decision per token, each with a thesis. The view and every thesis go through the verifier: a figure that is not in the ledger, or that carries the tag of a different figure, throws the decision out, after one rewrite with the failing figures named. A buy that survives still runs the full trade path, a token check, an exact Jupiter quote and every buy rule, and any failed rule vetoes it. The sell rules (Loss limit, Profit target, Drop from the peak, Time limit, Money pulled from trading pools, Worse risk rating) run on their own every cycle, as for the rule robot. The AI robot trades practice money only, in a separate book, so the two robots can be compared on the same market, and the track record shows whether the buys the rules vetoed did worse than the ones that went through.</p>

    <h2 id="account">Your practice account and the agents</h2>
    <p>Every visitor has a <a href="/account">practice account</a>: pretend SOL and USDC at real prices. A swap there is a real Jupiter quote for the exact order, checked first (CoinGecko prices for both sides, a token check on the token bought, price impact and the fill against the market) and then settled in the simulated balance. Nothing is signed or sent, and no devnet is involved. In mainnet mode the same checks run and Jupiter builds the transaction for the user's own wallet, connected through the Wallet Standard or created in the browser, where the key is encrypted with the user's passcode and never leaves the page.</p>
    <p><strong>Ask a question</strong> (the operator agent) turns an instruction into tool calls: any research tool, any registry agent, and for a practice account the portfolio, a checked swap with the user's risk limit enforced by the swap itself, and price alerts. The autopilot does the same on a schedule inside the limits you set (order size, positions, risk, loss limit and profit target): the loss limit and profit target run by rule first, the model decides the rest, every buy goes through the checked swap, and nothing is bought while the market mood is risk-off. Both write reports whose figures are checked like every other.</p>
    <p>New agents plug into one registry (an interface of five methods), and from there they appear on <a href="/skills">the agents page</a>, in the Telegram bot as commands and buttons, as MCP tools, in the tool list behind Ask a question and, when they have a schedule, in the agent loop with alerts that post only when the finding changes.</p>

    <h2 id="realtime">Real time, Telegram and onchain records</h2>
    <ul>
      <li><strong>CoinGecko WebSocket:</strong> a worker streams every watched mint over <code>OnchainSimpleTokenPrice</code> and passes threshold crossings to the same alert logic as the 10 minute loop.</li>
      <li><strong>Telegram:</strong> the same skills as commands, and per-chat alerts that arrive in the chat.</li>
      <li><strong>Verdict saved on Solana (Solana Attestation Service):</strong> each token check verdict is written as an attestation (mint, level, score, figures, figures traced, report ID, hash) that any program can read without trusting this server.</li>
      <li><strong>Squads:</strong> a wallet scan's rebalance can become a Squads v4 proposal, signed by a member; the other members still approve it before anyone can execute it.</li>
    </ul>

    <h2 id="x402">Pay per report</h2>
    <p>Other agents can buy a report per request at <code>/api/paid/report?q=</code>. Unpaid, it answers HTTP 402 with x402-style payment requirements and a Solana Pay reference key. The agent sends the transfer with the reference in it and repeats the request with an <code>X-PAYMENT</code> header; Proofhound finds the transfer on Solana by the reference, checks the amount and the recipient, marks it spent and returns the report with <code>X-PAYMENT-RESPONSE</code>. A client with no dependencies is in <code>integrations/x402-client</code>.</p>

    <h2 id="eval">Honesty test</h2>
    <p>The <a href="/eval">honesty test</a> attacks the verifier daily with sentences built from a real report: true figures that must pass, and altered, miscited, unit-swapped and invented figures that must be caught. Its known gap, numbers written as words, is listed on purpose. When a language model is configured, it is also asked trap questions that invite invented numbers, and the page records how often its drafts were rejected.</p>

    <h2 id="verify">Verification</h2>
    <p>Before a report is saved, a verifier reads every sentence of the memo, the checks and the analyst note, finds every figure, and requires it to match the value of an evidence tag cited in the same sentence, within the rounding of how it is displayed. Rule thresholds are marked as rules, and time windows such as 24h are not figures. A figure that matches nothing is flagged, and so is a figure cited to the wrong evidence (a miscitation).</p>
    <p>The analyst note is optional and written by a language model from the ledger alone. It is accepted only if the verifier traces every figure; the model gets one retry with the offending figures named, and otherwise the note is dropped and the report says so.</p>
    <p>Finally the agent writes a SHA-256 of the report to Solana in a Memo transaction. <a href="/receipts">Receipts</a> explains how to check one.</p>

    <h2 id="limits">Limits</h2>
    <ul>
      <li>Top holders include exchange wallets, bridges and liquidity pools; concentration can look worse than real ownership.</li>
      <li>A clean report is not a buy signal. It says the checks passed at the fetch times in the ledger.</li>
      <li>The honeypot screen and trust score come from CoinGecko's own models; the Jupiter sell-back is a quote, not an executed trade.</li>
      <li>Practice trades fill at Jupiter's quote and ignore network fees and slippage beyond the quote. Rule tests (backtests) replay only the price rules, with today's trading cost.</li>
      <li>The launch checks stop at tokens older than 14 days, and a deployer's other tokens are those it holds accounts for, which a careful deployer can close.</li>
      <li>Data is cached for up to a minute for prices and up to ten minutes for security data; the ledger shows the age of every response.</li>
    </ul>
  </div>
</div>
