<?php
use Proofhound\Catalog;

$every = function ($m) {
    $n = (int) $m;
    return $n >= 1440 ? 'daily' : ($n >= 60 ? 'every ' . ($n % 60 === 0 ? ($n / 60 === 1 ? 'hour' : ($n / 60) . ' hours') : $n . ' minutes') : 'every ' . $n . ' minutes');
};
$groups = [];
$cats = [];
foreach ($entries as $e) {
    $l = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $e['label']), 0, 1));
    $groups[$l][] = $e;
    $cats[$e['cat']] = isset($cats[$e['cat']]) ? $cats[$e['cat']] + 1 : 1;
}
ksort($groups);
$order = array_flip(Catalog::CATS);
uksort($cats, function ($a, $b) use ($order) {
    return (isset($order[$a]) ? $order[$a] : 99) <=> (isset($order[$b]) ? $order[$b] : 99);
});
?>
<section class="page-head wrap">
  <h1>Agents and features, A to Z</h1>
  <p class="lead">Looking for something to do? <a href="/menu">All features</a> groups the same list by what you want to do. This page is the A to Z index: <?= count($entries) ?> agents and features, each with a guide. Every one reads CoinGecko, and Solana and Jupiter where it matters, and answers with a report in which every figure is traced to its source. Run them here, in the <a href="/telegram">Telegram bot</a>, from another AI agent over MCP, or just <a href="/skills/operator-agent">ask a question</a> in your own words. This list builds itself: a new agent appears here the moment it is added.</p>
</section>

<section class="wrap sk" data-sk aria-label="All agents and features">
  <div class="sk-tools">
    <label class="sr" for="sk-q">Search agents and features</label>
    <div class="sk-search"><?= icon('search') ?><input id="sk-q" type="search" placeholder="Search: funding, wallet, risk, /whales, MCP" autocomplete="off" spellcheck="false" data-sk-search></div>
    <div class="chips" role="group" aria-label="Filter by category">
      <button type="button" class="chip" data-sk-cat="" aria-pressed="true">All <span class="muted"><?= count($entries) ?></span></button>
      <?php foreach ($cats as $c => $n): ?><button type="button" class="chip" data-sk-cat="<?= e($c) ?>" aria-pressed="false"><?= e($c) ?> <span class="muted"><?= (int) $n ?></span></button><?php endforeach; ?>
    </div>
    <nav class="sk-az" aria-label="Jump to a letter">
      <?php foreach (range('A', 'Z') as $L): ?><?php if (isset($groups[$L])): ?><a href="#sk-<?= $L ?>" data-sk-jump="<?= $L ?>"><?= $L ?></a><?php else: ?><span aria-hidden="true"><?= $L ?></span><?php endif; ?><?php endforeach; ?>
    </nav>
  </div>
  <p class="muted" data-sk-empty hidden>Nothing matches. Try another word, or clear the search.</p>

  <?php foreach ($groups as $L => $list): ?>
  <section class="sk-letter" id="sk-<?= $L ?>" data-sk-letter="<?= $L ?>" aria-labelledby="skh-<?= $L ?>">
    <h2 class="sk-letter-h" id="skh-<?= $L ?>"><?= $L ?></h2>
    <div class="skill-grid">
      <?php foreach ($list as $e): $last = $e['kind'] && isset($last_runs[$e['kind']]) ? $last_runs[$e['kind']] : null; ?>
      <article class="skill-card" data-sk-card data-cat="<?= e($e['cat']) ?>" data-text="<?= e(strtolower($e['label'] . ' ' . $e['does'] . ' ' . $e['cat'] . ' /' . $e['cmd'] . ' ' . $e['mcp'] . ' ' . $e['slug'])) ?>">
        <h3><span class="skill-emoji" aria-hidden="true"><?= icon(feature_icon($e['slug'])) ?></span><a href="/skills/<?= e($e['slug']) ?>"><?= e($e['label']) ?></a></h3>
        <p><?= e($e['does']) ?></p>
        <div class="sk-actions"><?= catalog_run($e) ?><a class="btn btn-ghost sm" href="/skills/<?= e($e['slug']) ?>"><?= icon('book-open') ?><span>Guide</span></a></div>
        <div class="skill-meta">
          <span class="tag"><?= e($e['cat']) ?></span>
          <?php if (!empty($e['every'])): ?><span class="tag tag-on">On its own, <?= e($every($e['every'])) ?></span><?php endif; ?>
          <?php if ($e['cmd']): ?><span class="tag">Bot /<?= e($e['cmd']) ?></span><?php endif; ?>
          <?php if ($e['mcp']): ?><span class="tag">MCP <?= e($e['mcp']) ?></span><?php endif; ?>
        </div>
        <?php if ($last): ?><p class="skill-last">Latest: <a href="/r/<?= e($last['id']) ?>"><?= e(title_plain($last['title'])) ?></a>, <?= e(ago($last['created_at'])) ?></p><?php endif; ?>
      </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
</section>
<div class="wrap"><?= cg_credit() ?></div>
