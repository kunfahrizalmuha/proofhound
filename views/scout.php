<?php
use Proofhound\View;

$interval = (int) env('SCOUT_INTERVAL_MIN', 20);
?>
<section class="page-head wrap">
  <h1>New tokens, checked</h1>
  <p class="lead">Every <?= $interval ?> minutes the agent pulls the newest Solana pools from the CoinGecko megafilter, reads each token's mint on Solana, and keeps or drops it with a written reason for every decision. Nobody presses a button.</p>
  <div class="status-row">
    <span class="status-item"><?= icon('clock') ?><span>Last run <?= $last ? '<time datetime="' . e(iso_time($last)) . '">' . e(ago($last)) . '</time>' : 'not yet' ?></span></span>
    <span class="status-item"><?= icon('refresh-cw') ?><span>Runs every <?= $interval ?> minutes</span></span>
    <span class="status-item"><?= icon('activity') ?><span>Alerts: <?= $notify['telegram'] ? 'Telegram on' : 'Telegram off' ?>, <?= $notify['discord'] ? 'Discord on' : 'Discord off' ?></span></span>
  </div>
  <div class="btn-row">
    <button type="button" class="btn btn-primary" data-run-scout><?= icon('radar') ?><span>Check new tokens now</span></button>
    <a class="btn btn-ghost" href="/method#scout">How the rules work</a>
  </div>
</section>

<?php View::inc('partials/run', []); ?>

<?php if ($latest): ?>
<div class="wrap section-head tight"><h2>Latest brief</h2></div>
<?php View::inc('report', ['rep' => $latest]); ?>
<?php else: ?>
<section class="wrap empty-state">
  <?= icon('radar', 'empty-icon') ?>
  <h2>No new-token report yet</h2>
  <p class="muted">The first run starts on the next page view after the schedule is due, or press “Check new tokens now”.</p>
</section>
<?php endif; ?>

<?php if (count($runs) > 1): ?>
<section class="wrap recent" aria-labelledby="hist-h">
  <div class="section-head"><h2 id="hist-h">Earlier runs</h2></div>
  <ul class="rlist">
    <?php foreach (array_slice($runs, 1) as $r): ?>
    <li><a class="rrow" href="/r/<?= e($r['id']) ?>"><?= icon('radar') ?><span class="rrow-main"><span class="rrow-title"><?= e($r['title']) ?></span><span class="rrow-meta"><?= (int) $r['grounded'] ?> of <?= (int) $r['figures'] ?> figures traced &middot; <?= e(ago($r['created_at'])) ?></span></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
