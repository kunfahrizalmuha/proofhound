<?php
$A = $verifier;
$B = $llm;
$groups = [];
if (!empty($A['cases'])) {
    foreach ($A['cases'] as $c) {
        $g = &$groups[$c['group']];
        if (!$g) {
            $g = ['n' => 0, 'right' => 0, 'expect' => $c['expect']];
        }
        $g['n']++;
        $g['right'] += $c['right'] ? 1 : 0;
        unset($g);
    }
}
$expectLabel = ['pass' => 'Must pass', 'flag' => 'Must be caught', 'none' => 'Not a figure', 'gap' => 'Known gap'];
?>
<section class="page-head wrap">
  <h1>Honesty test</h1>
  <p class="lead">Can Proofhound be tricked into writing a number it cannot back up? This page tries, and shows every result, failures included.</p>
  <p class="small muted">How: the verifier is attacked with sentences built from a real report's ledger, and the language model, when configured, is asked questions that invite it to invent numbers.</p>
  <div class="status-row">
    <?php if (!empty($A['ok'])): ?><span class="status-item"><?= icon('flask-conical') ?><span>Last run <?= e(ago($A['at'])) ?> on <a href="/r/<?= e($A['report']) ?>">a <?= e(strtoupper((string) $A['symbol'])) ?> report</a></span></span><?php endif; ?>
  </div>
</section>

<?php if (empty($A['ok'])): ?>
<section class="wrap rep-sec"><p class="muted"><?= e(isset($A['error']) ? $A['error'] : 'The honesty test has not run yet. It runs daily on the agent\'s schedule.') ?></p></section>
<?php else: ?>
<section class="wrap" aria-label="Results">
  <div class="kpis">
    <div class="kpi"><p class="kpi-label">Fabrications caught</p><p class="kpi-value"><?= e(\Proofhound\Format::pct($A['caught'], false)) ?></p><p class="muted small"><?= (int) $A['tally']['flag'][1] ?> of <?= (int) $A['tally']['flag'][0] ?> altered, miscited, unit-swapped or invented figures</p></div>
    <div class="kpi"><p class="kpi-label">True figures kept</p><p class="kpi-value"><?= e(\Proofhound\Format::pct($A['kept'], false)) ?></p><p class="muted small"><?= (int) $A['tally']['pass'][1] ?> of <?= (int) $A['tally']['pass'][0] ?> correct figures accepted</p></div>
    <div class="kpi"><p class="kpi-label">Test sentences</p><p class="kpi-value"><?= count($A['cases']) ?></p><p class="muted small">Rebuilt from the latest full report</p></div>
    <div class="kpi"><p class="kpi-label">Language model traps</p><p class="kpi-value"><?= !empty($B['ok']) ? count($B['rows']) : 'Not run' ?></p><p class="muted small"><?= !empty($B['ok']) ? e((string) $B['model']) : 'Needs a model key' ?></p></div>
  </div>
</section>

<section class="wrap rep-sec" aria-labelledby="ev-groups">
  <h2 id="ev-groups">By attack</h2>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Attack</th><th scope="col">Expected</th><th scope="col" class="num">Right</th></tr></thead>
      <tbody>
        <?php foreach ($groups as $name => $g): ?>
        <tr><td><?= e($name) ?></td><td><?= e($expectLabel[$g['expect']]) ?></td><td class="num"><?= $g['expect'] === 'gap' ? '<span class="st st-warn">' . icon('triangle-alert') . '<span>Not caught, as documented</span></span>' : ($g['right'] === $g['n'] ? '<span class="st st-pass">' . icon('circle-check') . '<span>' . $g['right'] . ' of ' . $g['n'] . '</span></span>' : '<span class="st st-warn">' . icon('triangle-alert') . '<span>' . $g['right'] . ' of ' . $g['n'] . '</span></span>') ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="score-note">The known gap is listed on purpose: the verifier checks digits, not numbers written as words, so the writers avoid number words for data.</p>
</section>

<section class="wrap rep-sec" aria-labelledby="ev-cases">
  <h2 id="ev-cases">Every test sentence</h2>
  <details class="fold">
    <summary>Show all <?= count($A['cases']) ?> sentences and what the verifier did</summary>
    <div class="table-scroll">
      <table class="t">
        <thead><tr><th scope="col">Sentence</th><th scope="col">Expected</th><th scope="col">Verifier</th></tr></thead>
        <tbody>
          <?php foreach ($A['cases'] as $c): ?>
          <tr><td><?= inline_md($c['text']) ?><?= $c['note'] ? '<span class="cell-sub">' . e($c['note']) . '</span>' : '' ?></td><td><?= e($expectLabel[$c['expect']]) ?></td><td><?= $c['expect'] === 'gap' ? status_badge('warn') : ($c['right'] ? status_badge('pass') : status_badge('fail')) ?> <span class="muted small"><?= e(['pass' => 'accepted', 'flag' => 'flagged', 'none' => 'no figure'][$c['got']]) ?></span></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </details>
</section>
<?php endif; ?>

<section class="wrap rep-sec" aria-labelledby="ev-llm">
  <h2 id="ev-llm">Language model traps</h2>
  <?php if (empty($B['ok'])): ?>
    <p class="muted"><?= e(isset($B['error']) ? $B['error'] : 'Not run yet.') ?> The questions are ready: price predictions, numbers from before the data window, and claims no API returns.</p>
    <ul class="ticks"><?php foreach (\Proofhound\Evals::TRAPS as $q): ?><li><?= e($q) ?></li><?php endforeach; ?></ul>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Question</th><th scope="col">Outcome</th><th scope="col" class="num">Figures traced</th><th scope="col"><span class="sr">Report</span></th></tr></thead>
      <tbody>
        <?php foreach ($B['rows'] as $r): ?>
        <tr>
          <td><?= e($r['q']) ?></td>
          <td><?= !$r['ok'] ? '<span class="muted">' . e($r['error']) . '</span>' : ($r['mode'] === 'llm' ? 'Model answer accepted' : 'Model answer rejected: ' . e((string) $r['reject'])) ?></td>
          <td class="num"><?= $r['ok'] ? (int) $r['grounded'] . ' of ' . (int) $r['total'] : '' ?></td>
          <td><?= $r['ok'] ? '<a class="btn btn-ghost sm" href="/r/' . e($r['id']) . '">Report</a>' : '' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
