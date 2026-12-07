<?php
$groups = [
    'scout' => ['New tokens, checked', ['keep' => 'Kept', 'drop' => 'Dropped'], 'Did the pools the scout dropped fare worse than the ones it kept?'],
    'guard' => ['Check before you buy', ['ALLOW' => 'Looks OK to buy', 'WARN' => 'Be careful', 'BLOCK' => 'Do not buy'], 'What happened to tokens after the check said Looks OK to buy or Do not buy?'],
    'trade' => ['Rule robot', ['BUY' => 'Bought', 'SKIP' => 'Skipped'], 'Did the tokens the rule robot passed on do worse than the ones it bought?'],
    'trade_ai' => ['AI robot', ['BUY' => 'Bought', 'SKIP' => 'Vetoed by the rules'], 'When the AI model proposed a buy, did the ones the buy rules vetoed do worse than the ones that went through?'],
    'token' => ['Token check', ['Low' => 'Low risk', 'Moderate' => 'Moderate risk', 'High' => 'High risk', 'Critical' => 'Critical risk'], 'Did higher risk levels lose more?'],
];
$fmtPct = function ($v) { return $v === null ? 'n/a' : \Proofhound\Format::pct($v); };
?>
<section class="page-head wrap">
  <h1>How the calls turned out</h1>
  <p class="lead">Every decision is stored with the token's price and liquidity at that moment, then re-priced from CoinGecko after 1 hour, 24 hours and 7 days. This page shows what happened next, so you can judge the agent by results rather than claims.</p>
  <div class="status-row">
    <span class="status-item"><?= icon('activity') ?><span><?= number_format($pending['n']) ?> decisions tracked<?= $pending['first'] ? ' since ' . e(gmdate('M j, H:i', $pending['first'])) . ' UTC' : '' ?></span></span>
    <span class="status-item"><?= icon('refresh-cw') ?><span>Re-priced every 15 minutes<?= $last ? ', last ' . e(ago($last)) : '' ?></span></span>
  </div>
</section>

<?php foreach ($groups as $kind => $g): $rows = isset($stats[$kind]) ? $stats[$kind] : []; ?>
<section class="wrap rep-sec" aria-labelledby="tr-<?= e($kind) ?>">
  <h2 id="tr-<?= e($kind) ?>"><?= e($g[0]) ?></h2>
  <p class="sec-sub"><?= e($g[2]) ?> A crash is a fall of 50% or more; gone means no price or under $1,000 of liquidity.</p>
  <?php if (!$rows): ?>
    <p class="muted">No decisions of this kind yet.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t t-track">
      <thead><tr><th scope="col">Decision</th><th scope="col" class="num">Tracked</th>
        <?php foreach (['1h', '24h', '7d'] as $h): ?><th scope="col" class="num">Median after <?= $h ?></th><th scope="col" class="num">Crashed or gone</th><?php endforeach; ?>
      </tr></thead>
      <tbody>
        <?php foreach ($g[1] as $label => $name): if (!isset($rows[$label])) { continue; } $r = $rows[$label]; ?>
        <tr>
          <td><?= e($name) ?></td>
          <td class="num"><?= (int) $r['n'] ?></td>
          <?php foreach (['1h', '24h', '7d'] as $h): $x = isset($r[$h]) ? $r[$h] : null; ?>
            <td class="num"><?= $x ? chg($x['median']) . ' <span class="muted small">(' . (int) $x['n'] . ')</span>' : '<span class="muted">pending</span>' ?></td>
            <td class="num"><?= $x ? e(\Proofhound\Format::pct(max($x['crash'], $x['dead']), false)) : '<span class="muted">pending</span>' ?></td>
          <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?= cg_credit() ?>
</section>
<?php endforeach; ?>

<section class="wrap rep-sec" aria-labelledby="tr-cal">
  <h2 id="tr-cal">Calibration: the agent learns from its record</h2>
  <p class="sec-sub">For each token check rule, tokens it flagged are compared with tokens it passed: how many crashed or vanished within 24 hours? A rule whose flags do not predict trouble loses weight; one that predicts it well gains weight. Steps of 0.1, bounded between 0.6 and 1.5, and only after <?= \Proofhound\Calibrate::MIN_N ?> flagged and <?= \Proofhound\Calibrate::MIN_N ?> passed tokens.</p>
  <?php if (!$cal): ?>
    <p class="muted">Waiting for the first token checks to reach the 24h mark.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Rule</th><th scope="col" class="num">Flagged, then crashed</th><th scope="col" class="num">Passed, then crashed</th><th scope="col" class="num">Weight multiplier</th><th scope="col" class="hide-sm">Status</th></tr></thead>
      <tbody>
        <?php foreach ($cal as $k => $c): $need = max(0, \Proofhound\Calibrate::MIN_N - min($c['n_flag'], $c['n_pass'])); ?>
        <tr>
          <td><?= e($c['label']) ?></td>
          <td class="num"><?= $c['bad_flag'] !== null ? e(\Proofhound\Format::pct($c['bad_flag'], false)) . ' <span class="muted small">(' . (int) $c['n_flag'] . ')</span>' : '<span class="muted">none</span>' ?></td>
          <td class="num"><?= $c['bad_pass'] !== null ? e(\Proofhound\Format::pct($c['bad_pass'], false)) . ' <span class="muted small">(' . (int) $c['n_pass'] . ')</span>' : '<span class="muted">none</span>' ?></td>
          <td class="num"><?= e(number_format(isset($mult[$k]) ? (float) $mult[$k] : 1.0, 1)) ?>&times;</td>
          <td class="hide-sm"><?= $need ? '<span class="muted">' . $need . ' more samples needed</span>' : 'Calibrating' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?php if ($callog): ?>
  <h3 class="h-sub">Changes</h3>
  <ul class="ticks">
    <?php foreach ($callog as $l): ?><li><strong><?= e($l['rule']) ?></strong>: <?= e(number_format($l['old'], 1)) ?>&times; to <?= e(number_format($l['new'], 1)) ?>&times;, <?= e(ago($l['at'])) ?>. Flagged tokens crashed <?= e(\Proofhound\Format::pct($l['bad_flag'], false)) ?> of the time (<?= (int) $l['n_flag'] ?>), passed tokens <?= e(\Proofhound\Format::pct($l['bad_pass'], false)) ?> (<?= (int) $l['n_pass'] ?>).</li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section class="wrap rep-sec">
  <h2>How to read this</h2>
  <ul class="ticks">
    <li><strong>Prices come from CoinGecko</strong> (onchain token price by address) at decision time and at each horizon. Numbers in brackets are how many decisions have reached that horizon.</li>
    <li><strong>Small samples move a lot.</strong> Early on, a single token can swing a median. The page fills in as the scout runs every 20 minutes.</li>
    <li><strong>This measures the warnings, not profit.</strong> Kept or Looks OK to buy does not mean bought. The robots' own results are on <a href="/trader">the robots page</a>.</li>
  </ul>
</section>
