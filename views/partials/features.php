<?php
// Every feature, grouped the way a newcomer would look for it. Used by the Menu sheet and the home page.
// $featId: a prefix for element ids, so the list can appear twice on one page.
use Proofhound\Catalog;

$featGroups = [
    'Research' => ['Check a token', 'Is it safe, why did it move, who holds it, who is selling.'],
    'Trading' => ['Buy and sell with a check first', 'Nothing is bought before it is checked.'],
    'Portfolio' => ['Wallets', 'What a wallet holds, where its money came from, what it buys.'],
    'Market' => ['The market right now', 'Mood, new tokens, launchpads, DEXes and more.'],
    'Alerts' => ['Alerts', 'Get told when something changes.'],
    'Account' => ['Your account', 'Practise with pretend money, or connect a wallet.'],
    'Agents' => ['Chat, bot and robots', 'Ask in your own words, or let the robots work.'],
    'Trust' => ['Check the agent', 'Receipts, track record and the honesty test.'],
    'For developers' => ['For developers and other AI agents', 'MCP, Blinks, signed prices and paid reports.'],
];
$featBy = [];
foreach (Catalog::all() as $fe) {
    $featBy[isset($featGroups[$fe['cat']]) ? $fe['cat'] : 'Agents'][] = $fe;
}
$featHref = function (array $fe) {
    // A page of its own when it has one; otherwise its guide, which explains it and has the Run button.
    return !empty($fe['url']) && strpos((string) $fe['url'], '?') === false ? (string) $fe['url'] : '/skills/' . $fe['slug'];
};
$featFirst = function (string $s) {
    $s = trim($s);
    $p = preg_split('/(?<=[.!?])\s+/', $s);
    $first = (string) $p[0];
    if (mb_strwidth($first) <= 120) {
        return $first;
    }
    // Cut at the end of a clause (a comma, colon, semicolon or an opening bracket) when one ends late enough to
    // keep the point, otherwise after the last whole word, and end with three dots. Never inside a word.
    $room = mb_strimwidth($first, 0, 117, '');
    if (preg_match('/^(.{60,})(?:[,;:]\s|\s\()/u', $room . ' ', $m)) {
        $cut = $m[1];
    } else {
        $cut = preg_replace('/\s+\S*$/u', '', $room);
    }
    // A bracket opened and never closed reads as broken: cut before it.
    if (substr_count($cut, '(') > substr_count($cut, ')')) {
        $cut = mb_substr($cut, 0, (int) mb_strrpos($cut, '('));
    }
    return rtrim((string) $cut, ' ,;:(') . '...';
};
?>
<div class="feat" data-feat>
  <?php foreach ($featGroups as $cat => $g): if (empty($featBy[$cat])) { continue; } ?>
  <section class="feat-group" data-feat-group aria-labelledby="<?= e($featId) ?>-<?= e(preg_replace('/[^a-z]/', '', strtolower($cat))) ?>">
    <h3 class="feat-h" id="<?= e($featId) ?>-<?= e(preg_replace('/[^a-z]/', '', strtolower($cat))) ?>"><?= e($g[0]) ?><span class="feat-sub"><?= e($g[1]) ?></span></h3>
    <ul class="feat-list">
      <?php foreach ($featBy[$cat] as $fe): ?>
      <li data-feat-item data-text="<?= e(strtolower($fe['label'] . ' ' . $fe['does'] . ' ' . (isset($fe['cmd']) ? $fe['cmd'] : ''))) ?>">
        <a class="feat-a" href="<?= e($featHref($fe)) ?>">
          <span class="feat-emoji" aria-hidden="true"><?= icon(feature_icon($fe['slug'])) ?></span>
          <span class="feat-text"><span class="feat-name"><?= e($fe['label']) ?><?php if (!empty($fe['every'])): ?><span class="feat-auto">runs on its own</span><?php endif; ?></span><span class="feat-does"><?= e($featFirst((string) $fe['does'])) ?></span></span>
        </a>
      </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endforeach; ?>
  <p class="feat-none muted" data-feat-none hidden>Nothing matches. Try another word, for example chart, wallet or alert.</p>
</div>
