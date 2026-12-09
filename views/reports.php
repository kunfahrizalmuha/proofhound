<section class="wrap page-head">
  <h1 class="page-title">Reports</h1>
  <p class="lead">Every report the agent wrote, newest first. Reports about one wallet and chat answers are private and never listed.</p>
  <p class="page-links">
    <?php foreach (['' => 'All', 'token' => 'Token checks', 'move' => 'Why it moved', 'scout' => 'New tokens', 'trade' => 'Robot decisions', 'brief' => 'Summaries'] as $k => $lab): ?>
    <a class="chip<?= $filter === $k ? ' is-on' : '' ?>" href="/reports<?= $k !== '' ? '?kind=' . e($k) : '' ?>"<?= $filter === $k ? ' aria-current="page"' : '' ?>><?= e($lab) ?></a>
    <?php endforeach; ?>
  </p>
</section>
<section class="recent wrap">
  <?php if (!$rows): ?><p class="muted">No reports of this kind yet.</p><?php endif; ?>
  <ul class="rlist">
    <?php foreach ($rows as $r): ?>
    <li>
      <a class="rrow" href="/r/<?= e($r['id']) ?>">
        <?= report_icon($r, 28) ?>
        <span class="rrow-main">
          <span class="rrow-title"><?= e($r['title']) ?></span>
          <span class="rrow-meta"><?= e(kind_label($r['kind'])) ?><?= in_array($r['source'], ['cron', 'watch'], true) ? ' &middot; ' . e(source_label($r['source'])) : '' ?> &middot; <?= (int) $r['grounded'] ?> of <?= (int) $r['figures'] ?> figures traced &middot; <?= e(ago($r['created_at'])) ?></span>
        </span>
        <?= $r['risk_level'] ? level_badge($r['risk_level']) : '' ?>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
</section>
