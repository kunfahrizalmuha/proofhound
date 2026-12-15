<?php
$every = function ($m) {
    $n = (int) $m;
    return $n >= 1440 ? 'once a day' : ($n >= 60 ? 'every ' . ($n % 60 === 0 ? ($n / 60 === 1 ? 'hour' : ($n / 60) . ' hours') : $n . ' minutes') : 'every ' . $n . ' minutes');
};
$argName = ['token' => 'token', 'coin' => 'coin', 'wallet' => 'wallet', 'query' => 'query'];
$exArg = !empty($e['example']) ? $e['example'] : (!empty($e['ex'][0]) ? $e['ex'][0] : 'BONK');
$mcpArgs = $e['registry'] && isset($argName[$e['needs']]) ? [$argName[$e['needs']] => $exArg] : new stdClass();
?>
<section class="page-head wrap">
  <p class="crumbs"><a href="/skills">Agents A to Z</a> <span aria-hidden="true">/</span> <?= e($e['cat']) ?></p>
  <h1 class="guide-h1"><span class="guide-ico" aria-hidden="true"><?= icon(feature_icon($e['slug'])) ?></span><?= e($e['label']) ?></h1>
  <p class="lead"><?= e($e['does']) ?></p>
  <div class="btn-row guide-run"><?= catalog_run($e, 'md') ?></div>
</section>

<div class="wrap guide">
  <div class="guide-main">
    <section class="rep-sec" aria-labelledby="g-use">
      <h2 id="g-use">How to use it</h2>
      <ol class="guide-steps">
        <?php foreach ($e['use'] as $s): ?><li><?= e($s) ?></li><?php endforeach; ?>
      </ol>
      <?php if ($e['ex']): ?>
      <p class="h-sub">Try an example</p>
      <div class="chips"><?php foreach ($e['ex'] as $x): ?><a class="chip" href="/?<?= $e['kind'] && $e['registry'] ? 'kind=' . e($e['kind']) . '&amp;' : '' ?>q=<?= e(rawurlencode($x)) ?>"><?= e($x) ?></a><?php endforeach; ?></div>
      <?php endif; ?>
    </section>

    <section class="rep-sec" aria-labelledby="g-read">
      <h2 id="g-read">How to read the result</h2>
      <ul class="ticks">
        <?php foreach ($e['read'] as $s): ?><li><?= e($s) ?></li><?php endforeach; ?>
        <li>Every figure carries a tag; click it to see the API call and the field it came from. A figure that cannot be traced is flagged, never shown as fact.</li>
      </ul>
      <?php if (!empty($e['note'])): ?><p class="note-warn small"><?= e($e['note']) ?></p><?php endif; ?>
    </section>

    <section class="rep-sec" aria-labelledby="g-where">
      <h2 id="g-where">Where you can use it</h2>
      <div class="table-scroll"><table class="t">
        <tbody>
          <tr><th scope="row">Website</th><td><?= $e['kind'] ? 'The form at the top of this page' . ($e['url'] ? ', or <a href="' . e($e['url']) . '">its own page</a>' : '') : ($e['url'] ? '<a href="' . e($e['url']) . '">Open it</a>' : 'Inside other reports') ?></td></tr>
          <tr><th scope="row">Telegram</th><td><?= $e['cmd'] ? '<code>/' . e($e['cmd']) . '</code> in <a href="/telegram">the bot</a>, or the Guide and Run buttons under All agents' : 'Not a bot command; it shows up inside other screens' ?></td></tr>
          <tr><th scope="row">AI agents (MCP)</th><td><?= $e['mcp'] ? 'Tool <code>' . e($e['mcp']) . '</code>. Example call: <code>' . e(json_encode(['name' => $e['mcp'], 'arguments' => $mcpArgs], JSON_UNESCAPED_SLASHES)) . '</code>' : 'Not an MCP tool' ?></td></tr>
          <tr><th scope="row">Ask a question</th><td><?= $e['kind'] ? 'Ask it in plain English on <a href="/account#demo">your account page</a>; it calls this agent when your request needs it.' : 'Not used by Ask a question' ?></td></tr>
          <tr><th scope="row">On its own</th><td><?= !empty($e['every']) ? 'Runs ' . e($every($e['every'])) . ' without anyone asking' . ($e['registry'] ? ', and posts to the alert channel when its finding changes.' : '.') : 'Only when someone runs it' ?></td></tr>
        </tbody>
      </table></div>
    </section>

    <section class="rep-sec" aria-labelledby="g-src">
      <h2 id="g-src">Data it uses</h2>
      <p class="sec-sub">Read from the code that runs it, so this list stays true when the code changes.</p>
      <?php if ($src['coingecko']): ?>
      <p class="h-sub">CoinGecko API endpoints</p>
      <ul class="src-list"><?php foreach ($src['coingecko'] as $p): ?><li><code><?= e($p) ?></code></li><?php endforeach; ?></ul>
      <?php endif; ?>
      <?php if ($src['other']): ?>
      <p class="h-sub">Also</p>
      <ul class="ticks"><?php foreach ($src['other'] as $o): ?><li><?= e($o) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
      <?php if (!$src['coingecko'] && !$src['other']): ?><p class="muted">It works on reports and data the other agents already collected.</p><?php endif; ?>
    </section>
  </div>

  <aside class="guide-side">
    <?php if ($runs): ?>
    <section class="panel" aria-labelledby="g-latest">
      <h2 class="panel-title" id="g-latest">Latest reports</h2>
      <ul class="guide-runs"><?php foreach ($runs as $r): ?><li><a href="/r/<?= e($r['id']) ?>"><?= e(title_plain($r['title'])) ?></a><span class="muted small"><?= e(ago($r['created_at'])) ?></span></li><?php endforeach; ?></ul>
    </section>
    <?php endif; ?>
    <section class="panel" aria-labelledby="g-rel">
      <h2 class="panel-title" id="g-rel">Also in <?= e($e['cat']) ?></h2>
      <ul class="guide-runs"><?php foreach ($related as $x): ?><li><a class="guide-rel" href="/skills/<?= e($x['slug']) ?>"><?= icon(feature_icon($x['slug'])) ?><span><?= e($x['label']) ?></span></a></li><?php endforeach; ?></ul>
      <p class="small"><a href="/skills">Agents A to Z</a> or <a href="/menu">all features by what you want to do</a></p>
    </section>
  </aside>
</div>
<div class="wrap"><?= cg_credit() ?></div>
