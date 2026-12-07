<?php
$labels = ['web' => 'Asked by people', 'cron' => 'Scheduled by the agent', 'watch' => 'Token and wallet alerts', 'mcp' => 'Called by other AI agents', 'blink' => 'Blink requests', 'api' => 'API calls', 'cli' => 'Command line', 'trader' => 'The robots', 'paid' => 'Paid by other agents (x402)', 'telegram' => 'Telegram'];
$kindIcon = ['token' => 'shield-check', 'move' => 'activity', 'wallet' => 'wallet', 'scout' => 'radar', 'compare' => 'search', 'guard' => 'shield-check', 'brief' => 'file-text', 'trade' => 'trending-up', 'backtest' => 'activity', 'postmortem' => 'skull', 'narrative' => 'flame', 'depeg' => 'scale', 'smart' => 'users', 'exit' => 'log-out', 'alert' => 'triangle-alert'];
$every = [
    'scout' => (int) env('SCOUT_INTERVAL_MIN', 20),
    'watch' => (int) env('WATCH_INTERVAL_MIN', 10),
    'brief' => (int) env('BRIEF_INTERVAL_MIN', 360),
    'wallets' => (int) env('WALLET_WATCH_INTERVAL_MIN', 60),
    'trader' => (int) env('TRADER_INTERVAL_MIN', 15),
    'smart' => (int) env('SMART_INTERVAL_MIN', 60),
    'narrative' => (int) env('NARRATIVE_INTERVAL_MIN', 180),
    'depeg' => (int) env('DEPEG_INTERVAL_MIN', 120),
    'eval' => 1440,
];
$names = ['trader' => 'Rule robot', 'scout' => 'New tokens, checked', 'watch' => 'Token alerts and orders', 'smart' => 'Smart money', 'narrative' => 'Hot themes', 'depeg' => 'Stablecoin check', 'brief' => "Today's summary", 'wallets' => 'Wallet alerts', 'eval' => 'Honesty test'];
?>
<section class="page-head wrap">
  <h1>What the agent did</h1>
  <p class="lead">Everything Proofhound did, newest first, and who started it. Most of it runs on a schedule with no one pressing a button.</p>
</section>

<section class="wrap agent-grid">
  <section class="panel" aria-labelledby="loops-h">
    <h2 class="panel-title" id="loops-h">Loops</h2>
    <ul class="loops">
      <?php foreach ($names as $k => $n): ?>
      <li><span class="loop-name"><?= e($n) ?></span><span class="loop-meta">every <?= $every[$k] >= 60 ? (int) round($every[$k] / 60) . ' h' : $every[$k] . ' min' ?> &middot; last <?= $kv[$k] ? e(ago($kv[$k])) : 'not yet' ?></span></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <section class="panel" aria-labelledby="src-h">
    <h2 class="panel-title" id="src-h">Runs by who started them</h2>
    <table class="t">
      <thead><tr><th scope="col">Started by</th><th scope="col" class="num">Runs</th><th scope="col" class="num">Figures traced</th></tr></thead>
      <tbody>
        <?php foreach ($by as $b): ?>
        <tr><td><?= e(isset($labels[$b['source']]) ? $labels[$b['source']] : $b['source']) ?></td><td class="num"><?= number_format((int) $b['n']) ?></td><td class="num"><?= number_format((int) $b['grounded']) ?> of <?= number_format((int) $b['figures']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </section>
</section>

<?php if ($alerts): ?>
<section class="wrap rep-sec" aria-labelledby="al-h">
  <h2 id="al-h">Latest alerts</h2>
  <div class="panel">
    <?php foreach ($alerts as $a): ?>
    <div class="alert-row"><?= icon('triangle-alert') ?><div><span><?= e($a['message']) ?></span><span class="alert-time"><?= e(ago($a['created_at'])) ?><?php if ($a['run_id']): ?> &middot; <a href="/r/<?= e($a['run_id']) ?>">the agent's report</a><?php endif; ?></span></div></div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<section class="wrap rep-sec" aria-labelledby="tl-h">
  <h2 id="tl-h">Timeline</h2>
  <?php if (!$rows): ?>
    <p class="muted">Nothing yet. The first scheduled run starts on the next page view.</p>
  <?php else: ?>
  <ol class="timeline">
    <?php foreach ($rows as $r): $unlisted = in_array($r['kind'], ['wallet', 'coach', 'trail', 'trades'], true); ?>
    <li class="tl-item">
      <?= icon(isset($kindIcon[$r['kind']]) ? $kindIcon[$r['kind']] : 'activity') ?>
      <div class="tl-body">
        <p class="tl-title"><?php if ($r['run_id'] && !$unlisted): ?><a href="/r/<?= e($r['run_id']) ?>"><?= e($r['message']) ?></a><?php else: ?><?= e($unlisted ? 'Wallet scan (unlisted for privacy)' : $r['message']) ?><?php endif; ?></p>
        <p class="tl-meta"><?= e(source_label($r['source'])) ?><?= $r['figures'] !== null ? ' &middot; ' . (int) $r['grounded'] . ' of ' . (int) $r['figures'] . ' figures traced' : '' ?><?= $r['anchor_status'] === 'sent' ? ' &middot; signed on Solana' : '' ?> &middot; <time datetime="<?= e(iso_time($r['created_at'])) ?>"><?= e(ago($r['created_at'])) ?></time></p>
      </div>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>
</section>
