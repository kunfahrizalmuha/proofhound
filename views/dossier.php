<?php
use Proofhound\Format;
use Proofhound\View;

$sym = strtoupper((string) $head['symbol']);
$lat = $latest;
$labels = ['token' => 'Token check', 'move' => 'Why it moved', 'guard' => 'Check before you buy', 'trade' => 'Robot decision', 'compare' => 'Comparison', 'postmortem' => 'Why it crashed', 'backtest' => 'Test of the rules', 'ask' => 'Answer'];
?>
<section class="page-head wrap">
  <div class="rep-id">
    <?= token_img($head['image'], '', 48) ?>
    <div class="rep-id-text">
      <p class="rep-kind">Token history &middot; <?= count($runs) ?> report<?= count($runs) === 1 ? '' : 's' ?></p>
      <h1 class="rep-title">Is <?= e($sym) ?> safe?</h1>
      <p class="rep-addr"><?php if (!empty($head['name'])): ?><span><?= e($head['name']) ?></span><?php endif; ?> <code class="mono" title="<?= e($mint) ?>"><?= e(short_addr($mint, 6, 6)) ?></code> <button type="button" class="icon-btn sm" data-copy="<?= e($mint) ?>" aria-label="Copy mint address"><?= icon('copy') ?></button></p>
    </div>
  </div>
  <p class="lead">Everything Proofhound has found about <?= e($sym) ?>: the risk score over time, every report with its sources, what happened after each decision, and the verdict written on Solana.</p>
  <div class="btn-row">
    <a class="btn btn-primary" href="/?q=<?= e(rawurlencode($mint)) ?>" data-run-link data-kind="token" data-mint="<?= e($mint) ?>"><?= icon('search') ?><span>Check it now</span></a>
    <a class="btn btn-secondary" href="/guard?mint=<?= e($mint) ?>"><?= icon('shield-check') ?><span>Check a buy</span></a>
    <a class="btn btn-secondary" href="/exit?mint=<?= e($mint) ?>"><?= icon('log-out') ?><span>Sell</span></a>
    <button type="button" class="btn btn-ghost" data-watch="<?= e($mint) ?>" data-symbol="<?= e($sym) ?>"><?= icon('eye') ?><span>Alert me</span></button>
    <a class="btn btn-ghost" href="<?= e(\Proofhound\Telegram::link('k_' . $mint)) ?>" target="_blank" rel="noopener"><?= icon('send') ?><span>Check in Telegram</span></a>
  </div>
</section>

<section class="wrap" aria-label="Summary">
  <div class="kpis">
    <div class="kpi"><p class="kpi-label">Latest verdict</p><p class="kpi-value"><?= $lat && !empty($lat['risk']['level']) ? e($lat['risk']['level']) : 'n/a' ?></p><p class="muted small"><?= $lat ? 'Score ' . (int) $lat['risk']['score'] . '/100, ' . e(ago($lat['created_at'])) : 'No token check yet' ?></p></div>
    <div class="kpi"><p class="kpi-label">Figures traced</p><p class="kpi-value"><?= number_format($traced[0]) ?></p><p class="muted small">of <?= number_format($traced[1]) ?> across every report</p></div>
    <div class="kpi"><p class="kpi-label">Decisions re-priced</p><p class="kpi-value"><?= count($outcomes) ?></p><p class="muted small">Scout, buy check, robot and token check calls</p></div>
    <div class="kpi"><p class="kpi-label">On Solana</p><p class="kpi-value"><?= !empty($att['found']) ? 'Verdict saved' : 'Not yet' ?></p><p class="muted small"><?= !empty($att['found']) ? e($att['date']) . ', ' . e($att['verdict']['level']) . ' risk' : 'Written after the next funded report' ?></p></div>
  </div>
</section>

<?php if ($lat): ?>
<section class="wrap rep-sec" aria-labelledby="ds-latest">
  <h2 id="ds-latest">Latest token check</h2>
  <div class="verdict-badges"><?= level_badge($lat['risk']['level'], $lat['risk']['score']) ?><span class="pill pill-ok"><?= icon('shield-check') ?><span><?= (int) $lat['grounding']['grounded'] ?> of <?= (int) $lat['grounding']['total'] ?> figures traced</span></span></div>
  <div class="prose prose-lead"><?= md(preg_replace('/\s*\[E\d+(?:\s*,\s*E\d+)*\]/', '', $lat['summary'])) ?></div>
  <p><a class="link-arrow" href="/r/<?= e($lat['id']) ?>">Open the report with every source <?= icon('arrow-up-right') ?></a></p>
</section>
<?php endif; ?>

<?php if (count($series) >= 2): ?>
<section class="wrap rep-sec" aria-labelledby="ds-risk">
  <h2 id="ds-risk">Risk score over time</h2>
  <p class="sec-sub">0 is the safest, 100 the riskiest. One point per token check or robot decision.</p>
  <?= View::chart($series, ['label' => 'Risk score', 'kind' => 'count', 'date' => 'M j, H:i', 'fmt' => function ($v) { return (string) round($v); }]) ?>
</section>
<?php endif; ?>

<section class="wrap rep-sec" aria-labelledby="ds-runs">
  <h2 id="ds-runs">Every report</h2>
  <ul class="rlist">
    <?php foreach ($runs as $r): ?>
    <li><a class="rrow" href="/r/<?= e($r['id']) ?>"><?= icon(['token' => 'shield-check', 'move' => 'activity', 'guard' => 'shield-check', 'trade' => 'trending-up', 'postmortem' => 'skull', 'backtest' => 'activity', 'compare' => 'search'][$r['kind']] ?? 'file-text') ?><span class="rrow-main"><span class="rrow-title"><?= e($r['title']) ?></span><span class="rrow-meta"><?= e(isset($labels[$r['kind']]) ? $labels[$r['kind']] : ucfirst($r['kind'])) ?> &middot; <?= e(source_label($r['source'])) ?> &middot; <?= (int) $r['grounded'] ?> of <?= (int) $r['figures'] ?> figures traced &middot; <?= e(ago($r['created_at'])) ?></span></span><?= $r['risk_level'] ? level_badge($r['risk_level']) : '' ?></a></li>
    <?php endforeach; ?>
  </ul>
</section>

<?php if ($outcomes): ?>
<section class="wrap rep-sec" aria-labelledby="ds-out">
  <h2 id="ds-out">What happened after each decision</h2>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Decision</th><th scope="col" class="num">Price then</th><th scope="col" class="num">After 1h</th><th scope="col" class="num">After 24h</th><th scope="col" class="num">After 7d</th></tr></thead>
      <tbody>
        <?php foreach ($outcomes as $o): $c = function ($p) use ($o) { return $p === null ? '<span class="muted">pending</span>' : chg(((float) $p / (float) $o['price0'] - 1) * 100); }; ?>
        <tr><td><a href="/r/<?= e($o['run_id']) ?>"><?= e(ucfirst($o['kind'])) ?>: <?= e($o['label']) ?></a><span class="cell-sub"><?= e(gmdate('M j, H:i', (int) $o['t0'])) ?> UTC</span></td><td class="num"><?= usd($o['price0']) ?></td><td class="num"><?= $c($o['p_1h']) ?></td><td class="num"><?= $c($o['p_24h']) ?></td><td class="num"><?= $c($o['p_7d']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= cg_credit() ?>
</section>
<?php endif; ?>

<?php if ($positions): ?>
<section class="wrap rep-sec" aria-labelledby="ds-tr">
  <h2 id="ds-tr">The robots and <?= e($sym) ?></h2>
  <ul class="rlist">
    <?php foreach ($positions as $p): ?>
    <li><a class="rrow" href="/r/<?= e($p['exit_run'] ?: $p['entry_run']) ?>"><?= icon('trending-up') ?><span class="rrow-main"><span class="rrow-title"><?= $p['status'] === 'open' ? 'Open position, bought ' . e(ago($p['entry_at'])) : 'Closed: ' . e((string) $p['exit_reason']) ?></span><span class="rrow-meta">Entry <?= usd($p['entry_price']) ?><?= $p['status'] === 'closed' ? ', result ' . e(Format::pct(($p['exit_sol'] / $p['sol_in'] - 1) * 100)) : '' ?> &middot; <?= e($p['mode']) ?> mode</span></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<p class="wrap side-note">Research, not financial advice.</p>
