<?php
use Proofhound\Markdown;
?>
<section class="hero wrap">
  <div class="hero-main">
    <h1 class="display">Check any Solana token before you buy, with a receipt for every number</h1>
    <p class="lead">Paste a ticker, mint address or wallet. Proofhound pulls live CoinGecko market and onchain data, reads the mint on Solana, prices a real trade on Jupiter, then writes a report where each figure links to the response it came from.</p>
    <form class="ask" action="/" method="get" data-run-form>
      <label class="ask-label" for="ask-q">What should the agent check?</label>
      <div class="ask-row">
        <input id="ask-q" name="q" type="text" data-suggest="token" data-suggest-pick="run" data-suggest-single inputmode="search" enterkeyhint="go" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="300" placeholder="BONK, a mint address, or “why did WIF move?”" value="<?= e($q) ?>" required>
        <button type="submit" class="btn btn-primary" data-run-btn><?= icon('search') ?><span>Check</span></button>
      </div>
      <p class="tour-link"><a class="link-arrow" href="/tour">New here? Take the 3-minute tour <?= icon('arrow-up-right') ?></a> <a class="link-arrow" href="<?= e(\Proofhound\Telegram::link()) ?>" target="_blank" rel="noopener">Every feature is also in Telegram <?= icon('send') ?></a></p>
      <p class="ask-hint" id="ask-hint">Start typing a token and pick it from the list. Takes a few seconds. Ask “why did X move?”, compare with “A vs B”, check a buy with “check a 1 SOL buy of X”, or paste a wallet to scan it.</p>
      <div class="examples" aria-label="Examples">
        <button type="button" class="chip" data-example="BONK">BONK</button>
        <button type="button" class="chip" data-example="Why did WIF move today?">Why did WIF move today?</button>
        <button type="button" class="chip" data-example="BONK vs WIF">BONK vs WIF</button>
        <button type="button" class="chip" data-example="Check a 1 SOL buy of PENGU">Check a 1 SOL buy of PENGU</button>
        <button type="button" class="chip" data-example="Test the robot's rules on WIF">Test the robot's rules on WIF</button>
        <button type="button" class="chip" data-example="Which themes are heating up?">Which themes are heating up?</button>
        <button type="button" class="chip" data-example="Stablecoin check">Stablecoin check</button>
        <button type="button" class="chip" data-example="brief" data-kind="brief">Today's summary</button>
        <button type="button" class="chip" data-example="scout" data-kind="scout">New tokens, checked</button>
        <button type="button" class="chip" data-example="news" data-kind="news">News that moves coins</button>
        <button type="button" class="chip" data-example="regime" data-kind="regime" data-bare>What is the market mood?</button>
        <button type="button" class="chip" data-example="Futures bets on SOL">Futures bets on SOL</button>
        <button type="button" class="chip" data-example="Where to sell JUP?">Where to sell JUP?</button>
        <button type="button" class="chip" data-example="Whale watch on BONK">Whale watch on BONK</button>
        <button type="button" class="chip" data-example="What if I bought $100 of JUP a year ago?">What if I bought $100 of JUP a year ago?</button>
        <button type="button" class="chip" data-example="New coins">New coins</button>
        <button type="button" class="chip" data-example="Rug pull watch on BONK">Rug pull watch on BONK</button>
        <button type="button" class="chip" data-example="Top traders of JUP">Top traders of JUP</button>
        <button type="button" class="chip" data-example="Chart check WIF">Chart check WIF</button>
        <button type="button" class="chip" data-example="launchpad" data-kind="launchpad" data-bare>About to graduate</button>
        <button type="button" class="chip" data-example="network" data-kind="network" data-bare>Is Solana busy?</button>
        <a class="chip" href="/skills">Every agent</a>
        <?php if (!empty($auto['ai'])): ?><button type="button" class="chip" data-example="ai robot decision" data-kind="aitrade">Run the AI robot</button><?php endif; ?>
      </div>
    </form>
    <?php if ($stats['reports'] > 0): ?>
    <p class="stats-line">
      <span><strong><?= number_format($stats['reports']) ?></strong> reports written</span>
      <span><strong><?= number_format($stats['grounded']) ?></strong> of <strong><?= number_format($stats['figures']) ?></strong> figures traced to a source</span>
      <span><strong><?= number_format($stats['pools']) ?></strong> new pools screened</span>
    </p>
    <?php endif; ?>
  </div>

  <aside class="hero-side" aria-label="Latest report">
    <?php if ($latest): ?>
      <article class="excerpt">
        <div class="excerpt-head">
          <?= token_img(isset($latest['subject']['image']) ? $latest['subject']['image'] : null, '', 36) ?>
          <div>
            <p class="excerpt-kicker"><?= e(kind_label($latest['kind'])) ?> &middot; <time datetime="<?= e(iso_time($latest['created_at'])) ?>"><?= e(ago($latest['created_at'])) ?></time></p>
            <h2 class="excerpt-title"><a href="/r/<?= e($latest['id']) ?>"><?= e($latest['title']) ?></a></h2>
          </div>
          <?php if (!empty($latest['risk']['level'])): ?><?= level_badge($latest['risk']['level'], $latest['risk']['score']) ?><?php endif; ?>
        </div>
        <div class="excerpt-body prose" data-ledger-scope>
          <?= md($latest['summary']) ?>
          <script type="application/json" class="ledger-data"><?= json_script(['report' => $latest['id'], 'evidence' => $latest['evidence'], 'calls' => $latest['calls']]) ?></script>
        </div>
        <div class="excerpt-foot">
          <p class="grounding"><?= icon('shield-check') ?><span><?= (int) $latest['grounding']['grounded'] ?> of <?= (int) $latest['grounding']['total'] ?> figures traced</span></p>
          <a class="link-arrow" href="/r/<?= e($latest['id']) ?>">Open the full report <?= icon('arrow-up-right') ?></a>
        </div>
        <p class="excerpt-tip ledger-only">Tap any tag like <span class="cite cite-demo" aria-hidden="true">E1</span> to see the exact API response behind the number.</p>
      </article>
    <?php else: ?>
      <div class="excerpt excerpt-empty">
        <p class="excerpt-title">No reports yet</p>
        <p class="muted">Run the first check with the form. The newest report shows here, with every figure tagged to its source.</p>
      </div>
    <?php endif; ?>
    <section class="auto" aria-labelledby="auto-h">
      <h2 class="auto-title" id="auto-h">Running on its own</h2>
      <ul class="auto-list">
        <li>
          <?= icon('trending-up') ?>
          <span><strong>Rule robot</strong>, <?= $auto['trader']['mode'] === 'live' ? 'live on Solana' : 'practice trading at real Jupiter quotes' ?>, every <?= (int) env('TRADER_INTERVAL_MIN', 15) ?> minutes: <?= $auto['trader']['equity'] !== null ? e(rtrim(rtrim(number_format($auto['trader']['equity'], 3, '.', ','), '0'), '.')) . ' SOL equity, ' : '' ?><?= (int) $auto['trader']['open'] ?> open, <?= (int) $auto['trader']['closed'] ?> closed. <a href="/trader">See its trades</a>.</span>
        </li>
        <?php if ($auto['ai']): ?>
        <li>
          <?= icon('sparkles') ?>
          <span><strong>AI robot</strong>, an AI model with CoinGecko tools, every <?= (int) env('AI_TRADER_INTERVAL_MIN', 60) ?> minutes on its own practice book: <?= $auto['ai']['equity'] !== null ? e(rtrim(rtrim(number_format($auto['ai']['equity'], 3, '.', ','), '0'), '.')) . ' SOL equity, ' : '' ?><?= (int) $auto['ai']['open'] ?> open. Every reason it gives is checked figure by figure and every buy must pass the buy rules. <a href="/trader?book=ai">See its decisions</a>.</span>
        </li>
        <?php endif; ?>
        <li>
          <?= icon('users') ?>
          <span><strong>Smart money</strong>: <?= (int) $auto['smart'] ?> wallet<?= $auto['smart'] === 1 ? '' : 's' ?> vetted with CoinGecko PnL and followed hourly. <a href="/smart">Signals</a>.</span>
        </li>
        <li>
          <?= icon('flame') ?>
          <span><strong>Hot themes</strong> every <?= (int) round(env('NARRATIVE_INTERVAL_MIN', 180) / 60) ?> hours and a <strong>stablecoin check</strong> of stablecoins and staking tokens every <?= (int) round(env('DEPEG_INTERVAL_MIN', 120) / 60) ?> hours<?= $auto['peg'] ? ': <a href="/r/' . e($auto['peg']['id']) . '">' . e($auto['peg']['summary']) . '</a>' : '' ?>.</span>
        </li>
        <li>
          <?= icon('radar') ?>
          <span><strong>New tokens, checked</strong> every <?= (int) $auto['scout_every'] ?> minutes.
          <?php if ($auto['scout']): ?>Last run <a href="/r/<?= e($auto['scout']['id']) ?>"><?= e(ago($auto['scout']['created_at'])) ?></a>, <?= (int) $auto['scout']['grounded'] ?> of <?= (int) $auto['scout']['figures'] ?> figures traced.<?php else: ?>First run pending.<?php endif; ?></span>
        </li>
        <li>
          <?= icon('eye') ?>
          <span><strong>Alerts</strong> every <?= (int) $auto['watch_every'] ?> minutes: <?= (int) $auto['watching'] ?> token<?= $auto['watching'] === 1 ? '' : 's' ?> watched, <?= (int) $auto['alerts24'] ?> alert<?= $auto['alerts24'] === 1 ? '' : 's' ?> in 24h<?= $auto['last_watch'] ? ', last check ' . e(ago($auto['last_watch'])) : '' ?>.</span>
        </li>
        <li>
          <?= icon('trending-up') ?>
          <span><strong>Track record</strong>: <?= number_format($auto['tracked']['n']) ?> decisions logged, each re-priced 1h, 24h and 7d later; <?= number_format($auto['tracked']['h1']) ?> have their 1h result. <a href="/track">See how they held up</a>.</span>
        </li>
        <li>
          <?= icon('activity') ?>
          <span><strong>Real-time stream</strong>: <?= $auto['stream'] ? 'live on the CoinGecko WebSocket for ' . (int) $auto['stream']['mints'] . ' watched tokens' : 'off; alerts fall back to checks every ' . (int) $auto['watch_every'] . ' minutes' ?>.</span>
        </li>
        <li>
          <?= icon('file-text') ?>
          <span><strong>Today's summary</strong> every <?= (int) round($auto['brief_every'] / 60) ?> hours.<?php if ($auto['brief']): ?> Latest <a href="/r/<?= e($auto['brief']['id']) ?>"><?= e(ago($auto['brief']['created_at'])) ?></a>.<?php endif; ?></span>
        </li>
        <li>
          <?= icon('wallet') ?>
          <span><strong>Wallet alerts</strong> every <?= (int) $auto['wallet_every'] ?> minutes: <?= (int) $auto['wallets'] ?> wallet<?= $auto['wallets'] === 1 ? '' : 's' ?> checked against their safety rules.</span>
        </li>
        <li>
          <?= icon('receipt') ?>
          <span><strong>Receipts</strong>: <?= (int) $stats['anchored'] ?> report<?= $stats['anchored'] === 1 ? '' : 's' ?> signed on Solana by the agent's own key. <a href="/receipts">Check one</a>.</span>
        </li>
      </ul>
      <a class="link-arrow auto-link" href="/agent">See everything the agent did <?= icon('arrow-up-right') ?></a>
    </section>
  </aside>
</section>

<?php \Proofhound\View::inc('partials/run', []); ?>

<section class="pulse wrap" id="pulse" aria-labelledby="pulse-h">
  <div class="section-head">
    <h2 id="pulse-h">Solana prices now</h2>
    <p class="muted" data-pulse-time>Loading live data…</p>
  </div>
  <div class="kpis" data-pulse-kpis>
    <?php for ($i = 0; $i < 4; $i++): ?><div class="kpi sk"><span class="sk-line w40"></span><span class="sk-line w70 tall"></span></div><?php endfor; ?>
  </div>
  <div class="pulse-grid">
    <div class="panel">
      <h3 class="panel-title">Trending Solana pools, 24h</h3>
      <div class="table-scroll">
        <table class="t t-pools" data-pulse-trending>
          <thead><tr><th scope="col">Token</th><th scope="col" class="num">Price</th><th scope="col" class="num">24h</th><th scope="col" class="num hide-sm">Liquidity</th><th scope="col" class="num hide-sm">Volume</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
          <tbody>
            <?php for ($i = 0; $i < 6; $i++): ?><tr class="sk-row"><td><span class="sk-line w70"></span></td><td><span class="sk-line"></span></td><td><span class="sk-line"></span></td><td class="hide-sm"><span class="sk-line"></span></td><td class="hide-sm"><span class="sk-line"></span></td><td></td></tr><?php endfor; ?>
          </tbody>
        </table>
      </div>
      <?= cg_credit() ?>
    </div>
    <div class="panel">
      <h3 class="panel-title">CoinGecko insights</h3>
      <ul class="insights" data-pulse-insights>
        <?php for ($i = 0; $i < 4; $i++): ?><li class="sk-row"><span class="sk-line w90"></span><span class="sk-line w60"></span></li><?php endfor; ?>
      </ul>
      <?= cg_credit() ?>
    </div>
  </div>
  <p class="pulse-error" data-pulse-error hidden role="alert"></p>
</section>

<section class="how wrap" aria-labelledby="how-h">
  <div class="section-head">
    <h2 id="how-h">What happens when you press Check</h2>
    <a class="link-arrow" href="/method">Read the full method <?= icon('arrow-up-right') ?></a>
  </div>
  <ol class="steps">
    <li><h3>Resolve</h3><p>Ticker, name, mint, pool, wallet or a pasted DEX link becomes one Solana address. Ambiguous tickers get a choice, never a guess.</p></li>
    <li><h3>Gather</h3><p>Up to 13 CoinGecko endpoints, fetched in parallel: onchain market data, pools, top holders, security flags, candles, trades, coin profile, sector peers and insights.</p></li>
    <li><h3>Cross-check on Solana</h3><p>The mint account is read straight from a Solana RPC: mint and freeze authority, Token-2022 extensions such as permanent delegate or transfer fees.</p></li>
    <li><h3>Test a real trade</h3><p>Jupiter quotes a 1 SOL buy and the sell-back. A token you cannot sell, or one with a large round-trip cost, fails here.</p></li>
    <li><h3>Score, write, verify</h3><p>23 fixed rules score the risk, including a sale simulated from a real holder's wallet, money locked in the pool, copycats, holders joining or leaving, and real or fake trading. The memo is written from the evidence ledger, and a verifier rejects any figure it cannot trace.</p></li>
    <li><h3>Sign a receipt</h3><p>The report's SHA-256 is written to Solana in a Memo transaction signed by the agent's own key, so anyone can prove it was not edited.</p></li>
  </ol>
</section>

<?php if ($recent): ?>
<section class="recent wrap" aria-labelledby="recent-h">
  <div class="section-head">
    <h2 id="recent-h">Recent reports</h2>
  </div>
  <ul class="rlist">
    <?php foreach ($recent as $r): ?>
    <li>
      <a class="rrow" href="/r/<?= e($r['id']) ?>">
        <?= token_img($r['image'], '', 28) ?>
        <span class="rrow-main">
          <span class="rrow-title"><?= e($r['title']) ?></span>
          <span class="rrow-meta"><?= e(kind_label($r['kind'])) ?><?= in_array($r['source'], ['cron', 'watch'], true) ? ' &middot; ' . e(source_label($r['source'])) : '' ?> &middot; <?= (int) $r['grounded'] ?> of <?= (int) $r['figures'] ?> figures traced &middot; <time datetime="<?= e(iso_time($r['created_at'])) ?>"><?= e(ago($r['created_at'])) ?></time></span>
        </span>
        <?= $r['risk_level'] ? level_badge($r['risk_level']) : '' ?>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="wrap home-feat" aria-labelledby="hf-h">
  <h2 id="hf-h">Everything Proofhound can do</h2>
  <p class="sec-sub">Every feature, grouped by what you want to do. Tap one to see what it does and to run it. The same list is under Menu on every page.</p>
  <?php $featId = 'home'; include PH_ROOT . '/views/partials/features.php'; ?>
</section>
