<?php
use Proofhound\Markdown;
?>
<section class="hero wrap">
  <div class="hero-main">
    <h1 class="display">Solana research agents with a receipt for every number</h1>
    <p class="lead">Ask about any token or wallet, or let the agents keep watch on their own: new tokens, rug pull signs and the wallets you follow. Every figure in an answer shows where it came from, and every report is signed onto Solana.</p>
    <form class="ask" action="/" method="get" data-run-form>
      <label class="ask-label" for="ask-q">What do you want to check?</label>
      <div class="ask-row">
        <input id="ask-q" name="q" type="text" data-suggest="token" data-suggest-pick="run" data-suggest-single inputmode="search" enterkeyhint="go" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="300" placeholder="BONK, a token address, or a question" value="<?= e($q) ?>" required>
        <button type="submit" class="btn btn-primary" data-run-btn><?= icon('search') ?><span>Check</span></button>
      </div>
      <p class="tour-link"><a class="link-arrow" href="/tour">New here? Take the 3-minute tour <?= icon('arrow-up-right') ?></a> <a class="link-arrow" href="<?= e(\Proofhound\Telegram::link()) ?>" target="_blank" rel="noopener">Every feature is also in Telegram <?= icon('send') ?></a></p>
      <p class="ask-hint" id="ask-hint">Pick a token from the list as you type. You can also ask a question such as why did WIF move today, compare two tokens with BONK vs WIF, or paste a wallet address to scan it.</p>
      <div class="examples" aria-label="Examples">
        <button type="button" class="chip" data-example="BONK">BONK</button>
        <button type="button" class="chip" data-example="Why did WIF move today?">Why did WIF move today?</button>
        <button type="button" class="chip" data-example="BONK vs WIF">BONK vs WIF</button>
        <button type="button" class="chip" data-example="Check a 1 SOL buy of PENGU">Check a 1 SOL buy of PENGU</button>
        <button type="button" class="chip" data-example="Rug pull watch on BONK">Rug pull watch on BONK</button>
        <button type="button" class="chip" data-example="Chart check WIF">Chart check WIF</button>
        <a class="chip chip-more" href="/menu">All features</a>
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
            <p class="excerpt-kicker"><?= e(kind_label($latest['kind'])) ?>, <time datetime="<?= e(iso_time($latest['created_at'])) ?>"><?= e(ago($latest['created_at'])) ?></time></p>
            <h2 class="excerpt-title"><a href="/r/<?= e($latest['id']) ?>"><?= e(title_plain($latest['title'])) ?></a></h2>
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
  </aside>
</section>

<?php \Proofhound\View::inc('partials/run', []); ?>

<section class="wrap doors" aria-labelledby="doors-h">
  <div class="section-head">
    <h2 id="doors-h">Where do you want to go?</h2>
    <a class="link-arrow" href="/menu">Every feature <?= icon('arrow-up-right') ?></a>
  </div>
  <ul class="door-list">
    <?php foreach ([
        ['/chat', 'sparkles', 'Chat', 'Ask in your own words. Several agents answer at once, with charts.'],
        ['/market', 'activity', 'Market now', 'Solana prices, trending pools you can tap, and the latest insights.'],
        ['/guard', 'shield-check', 'Check a buy', 'Price a buy on Jupiter first: looks OK, be careful, or do not buy.'],
        ['/wallet', 'wallet', 'Scan a wallet', 'What a wallet holds and what looks risky.'],
        ['/watch', 'eye', 'Alerts', 'Get told when a token or a wallet you follow changes.'],
        ['/account', 'coins', 'Practice account', 'Trade with pretend money at real prices, or connect a wallet.'],
        ['/trader', 'trending-up', 'Robots', 'Two robots trade practice money on their own. Watch every decision.'],
        ['/auto', 'radar', 'Running on its own', 'What the agent does with nobody watching, and when it last ran.'],
        ['/reports', 'file-text', 'Reports', 'Every report the agent wrote, newest first.'],
        ['/skills', 'book-open', 'All agents, A to Z', 'Each agent on its own page: what it does and a button to run it.'],
        ['/track', 'trending-up', 'Track record', 'How the agent\'s past calls turned out.'],
        ['/method', 'receipt', 'Method and receipts', 'How every number is traced and signed on Solana.'],
    ] as $dr): ?>
    <li><a class="door" href="<?= e($dr[0]) ?>"><?= icon($dr[1]) ?><span class="door-text"><span class="door-name"><?= e($dr[2]) ?></span><span class="door-does"><?= e($dr[3]) ?></span></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>



<?php if ($recent): ?>
<section class="recent wrap" aria-labelledby="recent-h">
  <div class="section-head">
    <h2 id="recent-h">Recent reports</h2>
    <a class="link-arrow" href="/reports">All reports <?= icon('arrow-up-right') ?></a>
  </div>
  <ul class="rlist">
    <?php foreach ($recent as $r): ?>
    <li>
      <a class="rrow" href="/r/<?= e($r['id']) ?>">
        <?= report_icon($r, 28) ?>
        <span class="rrow-main">
          <span class="rrow-title"><?= e(title_plain($r['title'])) ?></span>
          <span class="rrow-meta"><?= e(kind_label($r['kind'])) ?><?= in_array($r['source'], ['cron', 'watch'], true) ? ', ' . e(lcfirst(source_label($r['source']))) : '' ?>, <?= (int) $r['grounded'] ?> of <?= (int) $r['figures'] ?> figures traced, <time datetime="<?= e(iso_time($r['created_at'])) ?>"><?= e(ago($r['created_at'])) ?></time></span>
        </span>
        <?= $r['risk_level'] ? level_badge($r['risk_level']) : '' ?>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

