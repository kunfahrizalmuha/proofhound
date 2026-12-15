<?php
use Proofhound\Format;
use Proofhound\Skills\Token;
use Proofhound\Solana;
use Proofhound\View;

$r = $rep;
$S = $r['subject'];
$kind = $r['kind'];
$d = $r['data'];
$g = $r['grounding'];
$anchor = isset($r['anchor']) ? $r['anchor'] : ['signature' => null, 'status' => null, 'cluster' => null];
$addr = !empty($S['mint']) ? $S['mint'] : (!empty($S['address']) ? $S['address'] : null);
$sym = isset($S['symbol']) ? strtoupper((string) $S['symbol']) : '';
$evidenceById = [];
foreach ($r['evidence'] as $ev) {
    $evidenceById[$ev['id']] = $ev;
}
$callLink = function ($cid) use ($r) {
    return $cid ? '<a class="src-link" href="/r/' . e($r['id']) . '/raw/' . e($cid) . '" target="_blank" rel="noopener" title="Open the stored API response">' . e($cid) . '</a>' : '';
};
?>
<article class="report wrap" data-ledger-scope data-report="<?= e($r['id']) ?>" data-kind="<?= e($kind) ?>"<?= !empty($S['mint']) ? ' data-mint="' . e($S['mint']) . '"' : '' ?><?= !empty($S['address']) ? ' data-address="' . e($S['address']) . '"' : '' ?>>
  <header class="rep-head">
    <div class="rep-id">
      <?php if ($kind === 'scout' || $kind === 'wallet'): ?><span class="rep-icon" aria-hidden="true"><?= icon($kind === 'scout' ? 'radar' : 'wallet') ?></span><?php elseif (empty($S['image']) && ($rgIcon = \Proofhound\Skills\Registry::get($kind))): ?><span class="rep-icon" aria-hidden="true"><?= icon(feature_icon($kind)) ?></span><?php else: ?><?= token_img(isset($S['image']) ? $S['image'] : null, '', 48) ?><?php endif; ?>
      <div class="rep-id-text">
        <p class="rep-kind"><?= e(kind_label($kind)) ?>, <?= e(lcfirst(source_label(isset($r['source']) ? $r['source'] : 'web'))) ?> on <time datetime="<?= e(iso_time($r['created_at'])) ?>"><?= e(gmdate('M j, Y H:i', $r['created_at'])) ?> UTC</time>, took <?= number_format($r['ms'] / 1000, 1) ?> s</p>
        <?php // One h1 per page: a report shown inside another page (the latest New tokens run) uses h2. ?>
        <?= empty($embedded) ? '<h1 class="rep-title">' : '<h2 class="rep-title">' ?><?= e(title_plain($r['title'])) ?><?= empty($embedded) ? '</h1>' : '</h2>' ?>
        <?php if ($addr): ?>
        <p class="rep-addr">
          <?php if (!empty($S['name']) && $kind !== 'wallet'): ?><span><?= e($S['name']) ?></span><?php endif; ?>
          <code class="mono" title="<?= e($addr) ?>"><?= e(short_addr($addr, 6, 6)) ?></code>
          <button type="button" class="icon-btn sm" data-copy="<?= e($addr) ?>" aria-label="Copy address"><?= icon('copy') ?></button>
          <a class="icon-btn sm" href="<?= e(Solana::explorerAddr($addr)) ?>" target="_blank" rel="noopener" aria-label="Open in Solana Explorer"><?= icon('external-link') ?></a>
        </p>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <div class="rep-grid">
    <div class="rep-main">
      <section class="verdict" aria-labelledby="verdict-h-<?= e($r['id']) ?>">
        <h2 class="sr" id="verdict-h-<?= e($r['id']) ?>">Verdict</h2>
        <div class="verdict-badges">
          <?php if ($kind === 'guard'): $dec = $d['decision']; ?><span class="decision decision-<?= e(strtolower($dec)) ?>"><?= icon($dec === 'ALLOW' ? 'circle-check' : ($dec === 'WARN' ? 'triangle-alert' : 'circle-x')) ?><span><?= e($dec === 'ALLOW' ? 'Looks OK to buy' : ($dec === 'WARN' ? 'Be careful' : 'Do not buy')) ?></span></span><?php endif; ?>
          <?php if (!empty($r['risk']['level'])): ?><?= level_badge($r['risk']['level'], $r['risk']['score']) ?><?php endif; ?>
          <span class="pill <?= $g['ok'] ? 'pill-ok' : 'pill-warn' ?>"><?= icon($g['ok'] ? 'shield-check' : 'triangle-alert') ?><span><?= (int) $g['grounded'] ?> of <?= (int) $g['total'] ?> figures traced</span></span>
          <?php if ($anchor['status'] === 'sent'): ?>
            <a class="pill pill-ok" href="/receipt/<?= e($anchor['signature']) ?>"><?= icon('receipt') ?><span>Signed on Solana</span></a>
          <?php endif; ?>
        </div>
        <div class="prose prose-lead"><?= md($r['summary']) ?></div>
    <?php ob_start(); ?>
      <?php if ($kind === 'token' && $addr): ?>
        <a class="btn btn-secondary" href="/?q=<?= e(rawurlencode('why did ' . $addr . ' move')) ?>" data-run-link data-kind="move" data-mint="<?= e($addr) ?>"><?= icon('activity') ?><span>Why did it move?</span></a>
      <?php elseif ($kind === 'move' && $addr): ?>
        <a class="btn btn-secondary" href="/?q=<?= e(rawurlencode($addr)) ?>" data-run-link data-kind="token" data-mint="<?= e($addr) ?>"><?= icon('shield-check') ?><span>Full token check</span></a>
      <?php endif; ?>
      <?php if (($kind === 'token' || $kind === 'move') && $addr): ?>
        <button type="button" class="btn btn-secondary" data-watch="<?= e($addr) ?>" data-symbol="<?= e($sym) ?>"><?= icon('eye') ?><span>Alert me</span></button>
      <?php endif; ?>
      <?php if ($kind === 'token' && $addr): ?>
        <a class="btn btn-secondary" href="/guard?mint=<?= e($addr) ?>"><?= icon('shield-check') ?><span>Check a buy</span></a>
      <?php endif; ?>
      <?php if (!empty($S['mint']) && in_array($kind, ['token', 'move', 'guard', 'trade', 'postmortem', 'backtest'], true)): ?>
        <a class="btn btn-ghost" href="/t/<?= e($S['mint']) ?>"><?= icon('folder-open') ?><span>History</span></a>
      <?php endif; ?>
      <?php if ($kind === 'wallet' && $addr): ?>
        <button type="button" class="btn btn-secondary" data-watch-wallet="<?= e($addr) ?>"><?= icon('eye') ?><span>Alert me</span></button>
      <?php endif; ?>
    <?php $nextBtns = trim(ob_get_clean()); ?>
    <?php if ($nextBtns !== ''): ?><div class="rep-actions" aria-label="Next steps"><?= $nextBtns ?></div><?php endif; ?>
    <?php
    // More checks on the same token or wallet: the other agents that take this subject, one tap each.
    $more = [];
    $tokenKinds = ['token', 'move', 'guard', 'whales', 'liquidity', 'traders', 'chart', 'swings', 'supply', 'postmortem', 'backtest'];
    $walletKinds = ['wallet', 'coach', 'trail', 'trades'];
    if (!empty($S['mint']) && in_array($kind, $tokenKinds, true)) {
        $more = ['liquidity', 'traders', 'chart', 'swings', 'supply', 'whales'];
        $moreArg = $S['mint'];
        $moreHead = 'More checks on ' . ($sym !== '' ? $sym : 'this token');
    } elseif ($addr && in_array($kind, $walletKinds, true)) {
        $more = ['trail', 'trades', 'coach'];
        $moreArg = $addr;
        $moreHead = 'More on this wallet';
    }
    $moreBtns = [];
    foreach ($more as $mk) {
        $mm = $mk !== $kind ? \Proofhound\Skills\Registry::get($mk) : null;
        if ($mm) {
            $moreBtns[] = '<a class="chip" href="/?kind=' . e($mk) . '&amp;mint=' . e(rawurlencode($moreArg)) . '" data-run-link data-kind="' . e($mk) . '" data-mint="' . e($moreArg) . '">' . icon(feature_icon($mk)) . '<span>' . e($mm['label']) . '</span></a>';
        }
    }
    // Copy-trade guard: an alert each time this wallet buys a token, with that buy checked first.
    if ($moreBtns && in_array($kind, ['wallet', 'trail', 'trades'], true)) {
        $moreBtns[] = '<button type="button" class="chip" data-copy-watch="' . e($moreArg) . '" title="Get an alert each time this wallet buys a token, with Check before you buy run on that token first">' . icon('bell-plus') . '<span>Follow its buys</span></button>';
    }
    ?>
    <?php if ($moreBtns): ?>
    <nav class="rep-more" aria-label="<?= e($moreHead) ?>">
      <span class="rep-more-h"><?= e($moreHead) ?></span>
      <?= implode('', $moreBtns) ?>
    </nav>
    <?php endif; ?>
    <div class="rep-share" aria-label="Share this report">
      <span class="rep-share-h">Share</span>
      <a class="btn btn-ghost" href="<?= e(\Proofhound\Telegram::link('r_' . $r['id'])) ?>" target="_blank" rel="noopener"><?= icon('send') ?><span>Telegram</span></a>
      <button type="button" class="btn btn-ghost" data-copy="<?= e(base_url() . '/r/' . $r['id']) ?>" data-copy-label="Link copied"><?= icon('link') ?><span>Copy link</span></button>
      <?php if (\Proofhound\Post::offered($r)): ?>
      <button type="button" class="btn btn-ghost" data-post="<?= e($r['id']) ?>" aria-controls="post-panel-<?= e($r['id']) ?>" aria-expanded="false"><?= icon('file-text') ?><span>Write a post</span></button>
      <?php endif; ?>
    </div>
    <?php if (\Proofhound\Post::offered($r)): ?>
    <section class="post-panel" id="post-panel-<?= e($r['id']) ?>" data-post-panel hidden aria-label="A post with its sources">
      <div class="post-head">
        <h2 class="post-title">A post with its sources</h2>
        <button type="button" class="icon-btn sm" data-post-close aria-label="Close the post"><?= icon('x') ?></button>
      </div>
      <div class="post-body" data-post-body aria-live="polite"></div>
    </section>
    <?php endif; ?>
    <p class="rm-hint"><span>Simple view: the source tags and the evidence ledger are hidden.</span><button type="button" class="link-btn small" data-research-toggle>Turn Research mode on</button></p>
    <div data-toc-slot></div>
        <?php if ($kind === 'ask'): ?>
          <p class="note-meta"><?php if ($d['answer_mode'] === 'llm'): ?>Answered by <?= e($d['model']) ?>, which chose <?= count($d['tools']) ?> tool call<?= count($d['tools']) === 1 ? '' : 's' ?> (<?= e(implode(', ', array_map(function ($t) { return $t['name']; }, $d['tools']))) ?>). Every figure was checked against the ledger before it was shown.<?php else: ?>The language model's answer was rejected by the verifier (<?= e($d['reject_reason'] ?: 'no usable answer') ?>), so this is the tools' own verified memo.<?php endif; ?></p>
        <?php endif; ?>
        <?php if ($kind === 'trade' && !empty($d['thesis'])): ?>
          <div class="note">
            <h3 class="note-title"><?= e(isset($d['action']) && $d['action'] === 'sell' ? 'Why the AI robot sold' : 'Why the AI robot proposed this buy') ?></h3>
            <p class="prose">"<?= e($d['thesis']) ?>"</p>
            <p class="note-meta">The language model's thesis, checked figure by figure against the evidence<?php if (!empty($d['ai_run'])): ?> in the <a href="/r/<?= e($d['ai_run']) ?>">AI decision report</a><?php endif; ?>. <?= isset($d['action']) && $d['action'] === 'sell' ? 'The sell was priced on Jupiter here.' : 'The buy rules below made the final call.' ?></p>
          </div>
        <?php endif; ?>
        <?php if (!empty($r['note'])): ?>
          <div class="note">
            <h3 class="note-title">Analyst note</h3>
            <div class="prose"><?= md($r['note']) ?></div>
            <p class="note-meta">Drafted by <?= e($r['note_model']) ?> from the evidence ledger only, then checked figure by figure before it was accepted.</p>
          </div>
        <?php elseif (!empty($r['note_log']) && empty($r['note_log']['accepted'])): ?>
          <p class="note-rejected"><?= icon('circle-minus') ?><span>A language-model note was drafted and rejected by the verifier: <?= e($r['note_log']['reason']) ?> The memo below was written directly from the ledger.</span></p>
        <?php endif; ?>
        <?php if ($g['flagged']): ?>
          <div class="flagged" role="note">
            <p><strong>Figures the verifier could not trace:</strong></p>
            <ul><?php foreach (array_slice($g['flagged'], 0, 5) as $fl): ?><li><code><?= e($fl['figure']) ?></code> in "<?= e($fl['sentence']) ?>"</li><?php endforeach; ?></ul>
          </div>
        <?php endif; ?>
      </section>

      <?php if ($kind === 'token') { echo token_glance($r); } ?>

      <?php if ($kind === 'token' && !empty($d['series']) && count($d['series']) > 2): ?>
      <section class="rep-sec">
        <h2>Price, last <?= count($d['series']) ?> days</h2>
        <p class="sec-sub">Daily close in USD from onchain trades. <?= $callLink(isset($d['series_call']) ? $d['series_call'] : null) ?></p>
        <?= View::chart(array_map(function ($p) { return [$p[0], $p[1]]; }, $d['series']), ['label' => 'Daily close']) ?>
        <?= cg_credit() ?>
      </section>
      <?php elseif ($kind === 'move' && !empty($d['hourly']) && count($d['hourly']) > 2): ?>
      <section class="rep-sec">
        <h2>Price, last <?= count($d['hourly']) ?> hours</h2>
        <p class="sec-sub">Hourly close in USD. <?= $callLink(isset($d['hourly_call']) ? $d['hourly_call'] : null) ?></p>
        <?= View::chart(array_map(function ($p) { return [$p[0], $p[4]]; }, $d['hourly']), ['label' => 'Hourly close', 'date' => 'M j, H:i']) ?>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if (in_array($kind, ['guard', 'aitrade'], true) && !empty($r['checks'])): ?>
      <section class="rep-sec">
        <h2><?= $kind === 'aitrade' ? 'Decisions and reasons' : 'Checks before you buy' ?></h2>
        <ul class="checks checks-main">
          <?php foreach ($r['checks'] as $c): ?>
          <li class="check check-<?= e($c['status']) ?>">
            <div class="check-head"><?= $kind === 'aitrade' ? cell(['badge' => $c['status'], 't' => ['pass' => 'Done', 'warn' => 'Not done', 'fail' => 'Thrown out', 'unknown' => 'Held'][$c['status']] ?? 'Held']) : status_badge($c['status']) ?><span class="check-label"><?= e($c['label']) ?></span></div>
            <p class="check-detail"><?= inline_md($c['detail']) ?></p>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($kind === 'aitrade'): ?>
        <p class="score-note">Each thesis was written by the language model and checked figure by figure before anything traded. <a href="/method#aitrader">How the AI robot is held to the evidence</a>.</p>
        <?php else: ?>
        <p class="score-note">Highlighted values like <span class="rule">5%</span> are the limits the check uses, not data. <a href="/method#guard">How the check decides</a>.</p>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'compare' && !empty($d['rows'])): $tk = $d['tokens']; ?>
      <section class="rep-sec">
        <h2>Side by side</h2>
        <p class="sec-sub">The marked value is the safer or stronger one in each row.</p>
        <div class="table-scroll">
          <table class="t t-compare">
            <thead><tr><th scope="col">Metric</th><?php foreach ($tk as $t): ?><th scope="col" class="num"><span class="cell-tok"><?= token_img($t['image'], '', 20) ?><span><?= e($t['label']) ?></span></span></th><?php endforeach; ?></tr></thead>
            <tbody>
              <tr><td>Risk level</td><?php foreach ($tk as $t): ?><td class="num"><?= level_badge($t['level']) ?></td><?php endforeach; ?></tr>
              <?php foreach ($d['rows'] as $row): ?>
              <tr>
                <td><?= e($row['label']) ?><span class="cell-sub"><?= $row['better'] === 'low' ? 'Lower is better' : 'Higher is better' ?></span></td>
                <?php foreach ($row['cells'] as $i => $c): $ev = $c['e'] && isset($evidenceById[$c['e']]) ? $evidenceById[$c['e']] : null; ?>
                <td class="num<?= $row['winner'] === $i ? ' win' : '' ?>"><?= $ev ? e($ev['display']) . ' ' . cite_list([$c['e']]) : '<span class="muted">n/a</span>' ?><?= $row['winner'] === $i ? '<span class="sr"> (better)</span>' : '' ?></td>
                <?php endforeach; ?>
              </tr>
              <?php endforeach; ?>
              <tr><td>Full report</td><?php foreach ($tk as $t): ?><td class="num"><a class="btn btn-ghost sm" href="/?q=<?= e(rawurlencode($t['mint'])) ?>" data-run-link data-kind="token" data-mint="<?= e($t['mint']) ?>">Check</a></td><?php endforeach; ?></tr>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'brief' && !empty($d['trending'])): ?>
      <section class="rep-sec">
        <h2>Trending tokens, screened on Solana</h2>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Token</th><th scope="col" class="num">24h</th><th scope="col" class="num">Liquidity</th><th scope="col">Authorities</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
            <tbody>
              <?php foreach ($d['trending'] as $t): $chgE = isset($evidenceById[$t['e_chg']]) ? $evidenceById[$t['e_chg']] : null; $liqE = isset($evidenceById[$t['e_liq']]) ? $evidenceById[$t['e_liq']] : null; ?>
              <tr>
                <td><span class="cell-tok"><?= token_img($t['image'], '', 22) ?><span><span class="cell-main"><?= e($t['symbol']) ?></span><span class="cell-sub"><?= e($t['name']) ?></span></span></span></td>
                <td class="num"><?= $chgE ? chg($chgE['value']) : 'n/a' ?></td>
                <td class="num"><?= $liqE ? e($liqE['display']) : 'n/a' ?></td>
                <td><?= isset($t['live']) ? ($t['live'] ? '<span class="st st-fail">' . icon('circle-x') . '<span>' . e(ucfirst(implode(' and ', $t['live']))) . ' live</span></span>' : '<span class="st st-pass">' . icon('circle-check') . '<span>Revoked</span></span>') : '<span class="muted">Not read</span>' ?></td>
                <td><a class="btn btn-ghost sm act" href="/?q=<?= e(rawurlencode($t['mint'])) ?>" data-run-link data-kind="token" data-mint="<?= e($t['mint']) ?>" aria-label="Check <?= e($t['symbol']) ?>"><?= icon('search') ?><span class="act-label">Check</span></a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php foreach ((isset($d['charts']) ? $d['charts'] : []) as $ch): if (count($ch['points']) < 2) { continue; } ?>
      <section class="rep-sec">
        <h2><?= e($ch['title']) ?></h2>
        <?php if (!empty($ch['sub']) || !empty($ch['call'])): ?><p class="sec-sub"><?= e(isset($ch['sub']) ? $ch['sub'] : '') ?> <?= $callLink(isset($ch['call']) ? $ch['call'] : null) ?></p><?php endif; ?>
        <?= View::chart($ch['points'], ['label' => $ch['label'], 'kind' => isset($ch['kind']) ? $ch['kind'] : 'usd', 'date' => isset($ch['date']) ? $ch['date'] : 'M j', 'marks' => isset($ch['marks']) ? $ch['marks'] : [], 'fmt' => isset($ch['kind']) && $ch['kind'] === 'sol' ? function ($v) { return rtrim(rtrim(number_format($v, 4, '.', ','), '0'), '.') . ' SOL'; } : (isset($ch['kind']) && $ch['kind'] === 'pct' ? function ($v) { return Format::pct($v); } : (isset($ch['kind']) && $ch['kind'] === 'count' ? function ($v) { return number_format($v); } : null))]) ?>
        <?php if (!empty($ch['marks'])): ?><p class="chart-legend"><span class="mk mk-buy" aria-hidden="true"></span>Buy <span class="mk mk-sell" aria-hidden="true"></span>Sell</p><?php endif; ?>
        <?= empty($ch['no_credit']) ? cg_credit() : '' ?>
      </section>
      <?php endforeach; ?>

      <?php foreach ((isset($d['tables']) ? $d['tables'] : []) as $tb): if (empty($tb['rows'])) { continue; } ?>
      <section class="rep-sec">
        <h2><?= e($tb['title']) ?></h2>
        <?php if (!empty($tb['sub']) || !empty($tb['call'])): ?><p class="sec-sub"><?= e(isset($tb['sub']) ? $tb['sub'] : '') ?> <?= !empty($tb['call']) ? 'Source ' . $callLink($tb['call']) : '' ?></p><?php endif; ?>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><?php foreach ($tb['cols'] as $col): $col = is_array($col) ? $col : ['t' => $col]; ?><th scope="col"<?= !empty($col['num']) || !empty($col['hide']) ? ' class="' . trim((!empty($col['num']) ? 'num ' : '') . (!empty($col['hide']) ? 'hide-sm' : '')) . '"' : '' ?>><?= e($col['t']) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
              <?php foreach ($tb['rows'] as $row): ?>
              <tr><?php foreach ($row as $i => $c): $col = isset($tb['cols'][$i]) && is_array($tb['cols'][$i]) ? $tb['cols'][$i] : []; ?><td<?= !empty($col['num']) || !empty($col['hide']) ? ' class="' . trim((!empty($col['num']) ? 'num ' : '') . (!empty($col['hide']) ? 'hide-sm' : '')) . '"' : '' ?>><?= cell($c, $evidenceById) ?></td><?php endforeach; ?></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= empty($tb['no_credit']) ? cg_credit() : '' ?>
      </section>
      <?php endforeach; ?>

      <?php if ($kind === 'token' && !empty($d['exit_curve'])): ?>
      <section class="rep-sec">
        <h2>Exit test</h2>
        <p class="sec-sub">What selling would actually return on Jupiter, against the CoinGecko price. A loss of a few percent is normal; a steep curve means you cannot get out at size.</p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Sale size</th><th scope="col" class="num">SOL back</th><th scope="col" class="num">Versus CoinGecko</th><th scope="col" class="hide-sm">Route</th></tr></thead>
            <tbody>
              <?php foreach ($d['exit_curve'] as $x): ?>
              <tr><td><?= cell(['e' => $x['e_size']], $evidenceById) ?></td><td class="num"><?= $x['ok'] ? cell(['e' => $x['e_out']], $evidenceById) : '<span class="muted">No route</span>' ?></td><td class="num"><?= $x['ok'] ? chg($x['loss']) . ' ' . cite_list([$x['e_loss']]) : '' ?></td><td class="hide-sm"><?= $x['ok'] ? e($x['route']) : e((string) $x['error']) ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($d['launch']['early'])): ?>
      <section class="rep-sec">
        <h2>First buyers after launch</h2>
        <p class="sec-sub">Wallets whose balance rose in the launch slot or the next two, read from the launch transactions on Solana. <a href="<?= e(Solana::explorerTx($d['launch']['launch_sig'], 'mainnet-beta')) ?>" target="_blank" rel="noopener">Launch transaction</a></p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Wallet</th><th scope="col" class="num">Slot</th><th scope="col" class="num">Share of supply</th><th scope="col">Wallet age</th></tr></thead>
            <tbody>
              <?php foreach ($d['launch']['early'] as $b): ?>
              <tr><td><?= cell(['addr' => $b['wallet']]) ?><?= $b['creator'] ? ' <span class="tag-label">Deployer</span>' : '' ?></td><td class="num">+<?= (int) $b['slot'] ?></td><td class="num"><?= isset($b['pct']) ? e(Format::pct($b['pct'], false)) : 'n/a' ?></td><td><?= $b['fresh'] === null ? '<span class="muted">Not checked</span>' : ($b['fresh'] ? '<span class="st st-warn">' . icon('triangle-alert') . '<span>Fresh wallet</span></span>' : '<span class="st st-pass">' . icon('circle-check') . '<span>Has history</span></span>') ?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
      <?php endif; ?>

      <?php foreach ($r['sections'] as $sec): if ($kind === 'compare' && $sec['title'] === 'Metric by metric') { continue; } ?>
      <section class="rep-sec">
        <h2><?= e($sec['title']) ?></h2>
        <div class="prose"><?= md($sec['md']) ?></div>
      </section>
      <?php endforeach; ?>

      <?php if ($kind === 'token' && !empty($d['diff_id'])): ?>
      <p class="sec-sub"><a class="link-arrow" href="/r/<?= e($d['diff_id']) ?>">Open the previous report on this token <?= icon('arrow-up-right') ?></a></p>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($d['holder_series']) && count($d['holder_series']) > 2): ?>
      <section class="rep-sec">
        <h2>Holders over time</h2>
        <p class="sec-sub">Holder count from CoinGecko's daily snapshots. <?= $callLink(isset($d['holder_call']) ? $d['holder_call'] : null) ?></p>
        <?= View::chart($d['holder_series'], ['label' => 'Holders', 'kind' => 'count', 'fmt' => function ($v) { return number_format($v); }]) ?>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($d['copycats'])): ?>
      <section class="rep-sec">
        <h2>Tokens copying this ticker</h2>
        <p class="sec-sub">Other Solana tokens with the same symbol in CoinGecko's pool search. Check the mint before you buy. Source <?= $callLink(isset($d['copycat_call']) ? $d['copycat_call'] : null) ?></p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Token</th><th scope="col">Mint</th><th scope="col" class="num">Liquidity</th><th scope="col">CoinGecko</th></tr></thead>
            <tbody>
              <?php foreach ($d['copycats'] as $o): ?>
              <tr>
                <td><span class="cell-tok"><?= token_img($o['image'], '', 22) ?><span><span class="cell-main"><?= e($o['symbol']) ?></span><span class="cell-sub"><?= e($o['name']) ?></span></span></span></td>
                <td><a class="mono" href="<?= e(Solana::explorerAddr($o['mint'])) ?>" target="_blank" rel="noopener"><?= e(short_addr($o['mint'], 5, 5)) ?></a></td>
                <td class="num"><?= usd($o['liq'], true) ?> <?= isset($o['e']) ? cite_list([$o['e']]) : '' ?></td>
                <td><?= $o['coin_id'] ? '<span class="st st-pass">' . icon('circle-check') . '<span>Listed</span></span>' : '<span class="muted">Not listed</span>' ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($d['pools'])): ?>
      <section class="rep-sec">
        <h2>Pools</h2>
        <p class="sec-sub">Deepest pools first. Source <?= $callLink(isset($d['pools_call']) ? $d['pools_call'] : null) ?></p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Pool</th><th scope="col" class="num">Liquidity</th><th scope="col" class="num">24h volume</th><th scope="col" class="num">24h</th><th scope="col" class="num hide-sm">Buys / sells</th><th scope="col" class="num hide-sm">Age</th></tr></thead>
            <tbody>
              <?php foreach ($d['pools'] as $p): ?>
              <tr>
                <td><span class="cell-main"><?= e($p['name']) ?></span><span class="cell-sub"><?= e(Token::dexName((string) $p['dex'])) ?></span></td>
                <td class="num"><?= usd($p['liq'], true) ?></td>
                <td class="num"><?= usd($p['vol24'], true) ?></td>
                <td class="num"><?= chg($p['chg24']) ?></td>
                <td class="num hide-sm"><?= number_format($p['buys24']) ?> / <?= number_format($p['sells24']) ?></td>
                <td class="num hide-sm"><?= $p['created'] ? e(Format::hours((time() - $p['created']) / 3600)) : 'n/a' ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($d['holders'])): ?>
      <section class="rep-sec">
        <h2>Top holders</h2>
        <p class="sec-sub">Exchange wallets and liquidity pools appear here too; labels come from CoinGecko where known. Scan any holder to see what else that wallet owns.</p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col" class="num">#</th><th scope="col">Wallet</th><th scope="col" class="num">Share</th><th scope="col" class="num hide-sm">Value</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
            <tbody>
              <?php foreach ($d['holders'] as $h): ?>
              <tr>
                <td class="num"><?= (int) $h['rank'] ?></td>
                <td><a class="mono" href="<?= e(Solana::explorerAddr($h['address'])) ?>" target="_blank" rel="noopener"><?= e(short_addr($h['address'], 5, 5)) ?></a><?= $h['label'] ? ' <span class="tag-label">' . e($h['label']) . '</span>' : '' ?></td>
                <td class="num"><?= e(Format::pct($h['pct'], false)) ?> <?= cite_list([$h['e']]) ?></td>
                <td class="num hide-sm"><?= usd($h['value'], true) ?></td>
                <td><a class="btn btn-ghost sm act" href="/?kind=wallet&amp;address=<?= e($h['address']) ?>" aria-label="Scan the wallet of holder <?= (int) $h['rank'] ?>, <?= e(short_addr($h['address'])) ?>"><?= icon('wallet') ?><span class="act-label">Scan wallet</span></a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($d['peers'])): ?>
      <section class="rep-sec">
        <h2>Peers in <?= e($d['peer_category']) ?></h2>
        <p class="sec-sub">Largest coins in the same CoinGecko category. Source <?= $callLink(isset($d['peers_call']) ? $d['peers_call'] : null) ?></p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Coin</th><th scope="col" class="num">Market cap</th><th scope="col" class="num">24h</th><th scope="col" class="num">7d</th></tr></thead>
            <tbody>
              <?php foreach ($d['peers'] as $p): ?>
              <tr<?= $p['self'] ? ' class="row-self"' : '' ?>>
                <td><span class="cell-tok"><?= token_img($p['image'], '', 20) ?><span><?= e($p['name']) ?> <span class="muted"><?= e($p['symbol']) ?></span><?= $p['self'] ? '<span class="self-tag">This token</span>' : '' ?></span></span></td>
                <td class="num"><?= usd($p['mcap'], true) ?></td>
                <td class="num"><?= chg($p['chg24']) ?></td>
                <td class="num"><?= chg($p['chg7d']) ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'wallet' && !empty($d['holdings'])): ?>
      <section class="rep-sec">
        <h2>Holdings</h2>
        <p class="sec-sub">Positions worth at least $1. Exit size compares the position with the token's total DEX liquidity. Source <?= $callLink(isset($d['balances_call']) ? $d['balances_call'] : null) ?></p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Token</th><th scope="col" class="num">Value</th><th scope="col">Share</th><th scope="col" class="num hide-sm">24h</th><th scope="col" class="num hide-sm">Exit size</th><th scope="col" class="hide-sm">Flags</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($d['holdings'], 0, 20) as $h): ?>
              <tr>
                <td><?php if (!empty($h['mint']) && is_sol_address((string) $h['mint']) && !in_array($h['mint'], [Solana::WSOL, Solana::SYSTEM], true)): ?><a class="cell-main cell-link" href="/?q=<?= e(rawurlencode($h['mint'])) ?>" data-run-link data-kind="token" data-mint="<?= e($h['mint']) ?>" title="Check <?= e($h['symbol']) ?>"><?= e($h['symbol']) ?></a><?php else: ?><span class="cell-main"><?= e($h['symbol']) ?></span><?php endif; ?><span class="cell-sub"><?= e($h['name']) ?><?= $h['stable'] ? ', stablecoin' : '' ?></span></td>
                <td class="num"><?= usd($h['value'], true) ?> <?= cite_list([$h['e_value']]) ?></td>
                <td><span class="sharebar"><span class="sharebar-fill" style="width:<?= max(1, min(100, round($h['share'], 1))) ?>%"></span></span><span class="sharebar-val"><?= e(Format::pct($h['share'], false)) ?></span></td>
                <td class="num hide-sm"><?= chg($h['chg24']) ?></td>
                <td class="num hide-sm"><?= isset($h['exit']) ? e(Format::pct($h['exit'], false)) : '<span class="muted">n/a</span>' ?></td>
                <td class="hide-sm"><?= !empty($h['reasons']) ? '<span class="st st-fail">' . icon('circle-x') . '<span>' . e(implode(', ', $h['reasons'])) . '</span></span>' : (!empty($h['screened']) ? '<span class="st st-pass">' . icon('circle-check') . '<span>Clean</span></span>' : '<span class="muted">Not screened</span>') ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'scout' && !empty($d['pools'])): ?>
      <section class="rep-sec">
        <h2>Every pool screened</h2>
        <p class="sec-sub">Newest Solana pools from the CoinGecko megafilter. Source <?= $callLink(isset($d['mega_call']) ? $d['mega_call'] : null) ?></p>
        <div class="table-scroll">
          <table class="t">
            <thead><tr><th scope="col">Token</th><th scope="col">Verdict</th><th scope="col" class="num">Liquidity</th><th scope="col" class="num hide-sm">Age</th><th scope="col" class="hide-sm">Why</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
            <tbody>
              <?php foreach ($d['pools'] as $p): ?>
              <tr>
                <td><span class="cell-tok"><?= token_img($p['image'], '', 22) ?><span><span class="cell-main"><?= e($p['symbol']) ?></span><span class="cell-sub"><?= e(Token::dexName((string) $p['dex'])) ?></span></span></span></td>
                <td><?= $p['verdict'] === 'keep' ? status_badge('pass') : status_badge('fail') ?></td>
                <td class="num"><?= usd($p['liq'], true) ?></td>
                <td class="num hide-sm"><?= e(Format::hours((time() - $p['created']) / 3600)) ?></td>
                <td class="hide-sm cell-why"><?= inline_md($p['verdict'] === 'keep' ? implode(', ', $p['good']) : implode('; ', $p['reasons'])) ?></td>
                <td><a class="btn btn-ghost sm act" href="/?q=<?= e(rawurlencode($p['mint'])) ?>" data-run-link data-kind="token" data-mint="<?= e($p['mint']) ?>" aria-label="Check <?= e($p['symbol']) ?>"><?= icon('search') ?><span class="act-label">Check</span></a></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <?php if (!empty($d['insights']) && $kind === 'token'): ?>
      <section class="rep-sec">
        <h2>CoinGecko insights</h2>
        <ul class="insights">
          <?php foreach ($d['insights'] as $in): ?>
          <li><p class="ins-title"><?= e($in['title']) ?> <?= cite_list([$in['e']]) ?></p><p class="ins-desc"><?= e($in['description']) ?></p><p class="ins-meta"><?= $in['posted_at'] ? e(gmdate('M j, Y', $in['posted_at'])) : '' ?></p></li>
          <?php endforeach; ?>
        </ul>
        <?= cg_credit() ?>
      </section>
      <?php endif; ?>

      <section class="rep-sec ask-box" aria-labelledby="ask-h-<?= e($r['id']) ?>">
        <h2 id="ask-h-<?= e($r['id']) ?>">Ask about this report</h2>
        <p class="sec-sub">Answers come only from this report's evidence ledger, with tags you can open.</p>
        <form class="ask-report" data-ask-report="<?= e($r['id']) ?>" novalidate>
          <label class="sr" for="aq-<?= e($r['id']) ?>">Question about this report</label>
          <div class="ask-row">
            <input id="aq-<?= e($r['id']) ?>" type="text" maxlength="300" autocomplete="off" placeholder="Is the liquidity deep enough to sell 5 SOL?">
            <button type="submit" class="btn btn-secondary"><?= icon('search') ?><span>Ask</span></button>
          </div>
          <div class="examples tight">
            <button type="button" class="chip" data-ask-ex="Can I sell it back easily?">Can I sell it back easily?</button>
            <button type="button" class="chip" data-ask-ex="Who holds most of the supply?">Who holds most of the supply?</button>
            <button type="button" class="chip" data-ask-ex="Could the team mint more or freeze me?">Could the team mint more or freeze me?</button>
          </div>
        </form>
        <div class="ask-thread" data-ask-thread aria-live="polite"></div>
      </section>

      <section class="rep-sec ledger">
        <h2>Evidence ledger</h2>
        <p class="sec-sub">Every figure in this report, where it came from and when. <?= count($r['evidence']) ?> items from <?= count($r['calls']) ?> API calls.</p>
        <details class="fold">
          <summary>Show all <?= count($r['evidence']) ?> evidence items</summary>
          <div class="table-scroll">
            <table class="t t-ledger">
              <thead><tr><th scope="col">Tag</th><th scope="col">What</th><th scope="col" class="num">Value</th><th scope="col">Source</th></tr></thead>
              <tbody>
                <?php foreach ($r['evidence'] as $ev): ?>
                <tr id="<?= e($r['id'] . '-' . $ev['id']) ?>">
                  <td><?= cite_list([$ev['id']]) ?></td>
                  <td><?= e($ev['label']) ?><?php if ($ev['formula']): ?><span class="cell-sub">Derived: <?= e($ev['formula']) ?></span><?php endif; ?></td>
                  <td class="num"><?= e($ev['display']) ?></td>
                  <td><?= $ev['call'] ? $callLink($ev['call']) : '' ?><?php if ($ev['path']): ?> <code class="mono path"><?= e($ev['path']) ?></code><?php endif; ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </details>
        <details class="fold">
          <summary>Show the <?= count($r['calls']) ?> API calls</summary>
          <div class="table-scroll">
            <table class="t t-calls">
              <thead><tr><th scope="col">Call</th><th scope="col">Source and endpoint</th><th scope="col" class="num">Status</th><th scope="col" class="num hide-sm">Time</th></tr></thead>
              <tbody>
                <?php foreach ($r['calls'] as $c): ?>
                <tr>
                  <td><?= $callLink($c['id']) ?></td>
                  <td><span class="cell-main"><?= e($c['label']) ?></span><span class="cell-sub"><?= e(['coingecko' => 'CoinGecko', 'solana-rpc' => 'Solana RPC', 'jupiter' => 'Jupiter'][$c['source']] ?? $c['source']) ?> <code class="mono path"><?= e($c['endpoint']) ?></code><?php if (!empty($c['docs'])): ?> <a href="<?= e($c['docs']) ?>" target="_blank" rel="noopener">docs</a><?php endif; ?></span></td>
                  <td class="num"><?= $c['ok'] ? '<span class="st st-pass">' . icon('circle-check') . '<span>' . (int) $c['status'] . '</span></span>' : '<span class="st st-fail">' . icon('circle-x') . '<span>' . e($c['error'] ?: (string) $c['status']) . '</span></span>' ?></td>
                  <td class="num hide-sm"><?= $c['cached'] ? 'cached ' . (int) $c['age'] . ' s' : (int) $c['ms'] . ' ms' ?></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </details>
        <details class="fold">
          <summary>Show the agent trace</summary>
          <ol class="trace trace-static">
            <?php foreach ($r['steps'] as $st): ?>
            <li class="step step-<?= e($st['status']) ?>"><?= icon($st['status'] === 'ok' ? 'circle-check' : ($st['status'] === 'error' ? 'circle-x' : 'triangle-alert')) ?><span class="step-text"><span class="step-label"><?= e(str_replace("\u{2026}", '...', $st['label'])) ?></span><?php if ($st['detail']): ?><span class="step-detail"><?= e(str_replace("\u{2026}", '...', $st['detail'])) ?></span><?php endif; ?></span><span class="step-ms"><?= (int) $st['ms'] ?> ms</span></li>
            <?php endforeach; ?>
          </ol>
        </details>
      </section>
    </div>

    <aside class="rep-side">
      <?php if ($kind === 'guard'): $blinkApi = base_url() . '/api/actions/guarded-swap?mint=' . $S['mint']; ?>
      <section class="panel buy-panel" aria-labelledby="buy-h-<?= e($r['id']) ?>">
        <h2 class="panel-title" id="buy-h-<?= e($r['id']) ?>">Buy after the check</h2>
        <?php if ($d['decision'] === 'BLOCK'): ?>
          <p class="small">Do not buy. Proofhound will not build this transaction. Read the failed checks in this report.</p>
        <?php else: ?>
          <p class="small">Connect a Solana wallet and Proofhound runs the check again, then hands your wallet a Jupiter swap for <?= e(rtrim(rtrim(number_format($d['amount_sol'], 4, '.', ''), '0'), '.')) ?> SOL to sign. It never holds your funds.</p>
          <button type="button" class="btn btn-primary btn-block" data-guard-buy data-mint="<?= e($S['mint']) ?>" data-amount="<?= e($d['amount_sol']) ?>"><?= icon('wallet') ?><span>Connect wallet and buy</span></button>
          <p class="form-msg" data-buy-msg role="status" aria-live="polite"></p>
        <?php endif; ?>
        <div class="btn-row">
          <a class="btn btn-ghost sm" href="https://dial.to/?action=solana-action:<?= e(rawurlencode($blinkApi)) ?>" target="_blank" rel="noopener"><?= icon('external-link') ?><span>Open as Blink</span></a>
          <button type="button" class="btn btn-ghost sm" data-copy="<?= e($blinkApi) ?>" data-copy-label="Action URL copied"><?= icon('copy') ?><span>Copy action URL</span></button>
        </div>
      </section>
      <?php endif; ?>
      <?php if (!empty($r['checks']) && !in_array($kind, ['guard', 'aitrade'], true)): ?>
      <section class="panel score" aria-labelledby="score-h-<?= e($r['id']) ?>">
        <h2 class="panel-title" id="score-h-<?= e($r['id']) ?>"><?= $kind === 'wallet' ? 'Wallet checks' : ($kind === 'guard' ? 'Checks before you buy' : 'Scorecard') ?></h2>
        <?php if (!empty($r['risk'])): ?>
        <p class="score-line"><?= (int) $r['risk']['passes'] ?> pass, <?= (int) $r['risk']['warns'] ?> caution, <?= (int) $r['risk']['fails'] ?> fail<?= $r['risk']['unknown'] ? ', ' . (int) $r['risk']['unknown'] . ' no data' : '' ?></p>
        <?php endif; ?>
        <ul class="checks">
          <?php foreach ($r['checks'] as $c): ?>
          <li class="check check-<?= e($c['status']) ?>">
            <div class="check-head"><?= status_badge($c['status']) ?><span class="check-label"><?= e($c['label']) ?></span></div>
            <p class="check-detail"><?= inline_md($c['detail']) ?></p>
          </li>
          <?php endforeach; ?>
        </ul>
        <p class="score-note">Highlighted values like <span class="rule">35%</span> are Proofhound rule thresholds, not data. <a href="/method#rules">See all rules</a>.</p>
      </section>
      <?php elseif ($kind === 'scout'): ?>
      <section class="panel">
        <h2 class="panel-title">Rules for new tokens</h2>
        <ul class="rules-list">
          <li>Pool younger than <span class="rule"><?= (int) $d['rules']['max_age_h'] ?> hours</span></li>
          <li>Liquidity of at least <span class="rule"><?= usd($d['rules']['min_liq'], true) ?></span></li>
          <li>At least <span class="rule"><?= (int) $d['rules']['min_tx'] ?></span> trades in 24h</li>
          <li>Mint and freeze authority revoked on Solana</li>
          <li>No honeypot flag, no risky Token-2022 extension</li>
          <li>Top 10 holders at most <span class="rule"><?= (int) $d['rules']['max_top10'] ?>%</span></li>
          <li>Deployer holds at most <span class="rule"><?= (int) $d['rules']['max_dev'] ?>%</span></li>
          <li>Trust score at least <span class="rule"><?= (int) $d['rules']['min_gt'] ?></span></li>
          <li>Not down more than <span class="rule"><?= (int) $d['rules']['max_drop_1h'] ?>%</span> in 1h</li>
        </ul>
      </section>
      <?php endif; ?>

      <section class="panel receipt-panel" aria-labelledby="rc-h-<?= e($r['id']) ?>">
        <h2 class="panel-title" id="rc-h-<?= e($r['id']) ?>">Receipt on Solana</h2>
        <?php if ($anchor['status'] === 'sent'): ?>
          <p>The agent wrote this report's SHA-256 to Solana <?= e($anchor['cluster'] === 'mainnet-beta' ? 'mainnet' : $anchor['cluster']) ?> in a Memo transaction.</p>
          <dl class="kv">
            <dt>Signature</dt><dd><code class="mono"><?= e(short_addr($anchor['signature'], 8, 8)) ?></code> <button type="button" class="icon-btn sm" data-copy="<?= e($anchor['signature']) ?>" aria-label="Copy signature"><?= icon('copy') ?></button></dd>
            <dt>Report hash</dt><dd><code class="mono"><?= e(short_addr($r['hash'], 10, 8)) ?></code> <button type="button" class="icon-btn sm" data-copy="<?= e($r['hash']) ?>" aria-label="Copy hash"><?= icon('copy') ?></button></dd>
          </dl>
          <div class="btn-row">
            <a class="btn btn-secondary sm" href="/receipt/<?= e($anchor['signature']) ?>"><?= icon('shield-check') ?><span>Check the receipt</span></a>
            <a class="btn btn-ghost sm" href="<?= e(Solana::explorerTx($anchor['signature'], $anchor['cluster'] ?: 'devnet')) ?>" target="_blank" rel="noopener"><?= icon('external-link') ?><span>Explorer</span></a>
          </div>
          <p class="small check-yourself">Check it yourself: <a href="/r/<?= e($r['id']) ?>/canonical">download the exact content that was hashed</a>, then compare its SHA-256 with the hash in the memo, for example <code class="mono">curl -s <?= e(base_url()) ?>/r/<?= e($r['id']) ?>/canonical | sha256sum</code>.</p>
        <?php else: ?>
          <p><?= $anchor['status'] === 'unfunded' ? 'Not signed yet: the agent wallet has no SOL to pay the network fee on ' . e(Solana::anchorCluster()) . '.' : ($anchor['status'] ? 'Not signed: the Solana transaction failed.' : 'This report was saved without a receipt.') ?></p>
          <dl class="kv"><dt>Report hash</dt><dd><code class="mono"><?= e(short_addr($r['hash'], 10, 8)) ?></code> <button type="button" class="icon-btn sm" data-copy="<?= e($r['hash']) ?>" aria-label="Copy hash"><?= icon('copy') ?></button></dd></dl>
          <a class="link-arrow" href="/receipts">How receipts work <?= icon('arrow-up-right') ?></a>
        <?php endif; ?>
      </section>

      <?php if ($kind === 'wallet' && !empty($d['proposal']['amount_raw']) && !empty($d['proposal']['ok'])): ?>
      <section class="panel" aria-labelledby="sq-h-<?= e($r['id']) ?>">
        <h2 class="panel-title" id="sq-h-<?= e($r['id']) ?>">Send the rebalance to Squads</h2>
        <p class="small">If this wallet is a Squads vault, a member can turn the draft into a real multisig proposal: the swap is created, proposed and approved by you, and the other members approve it in Squads before anyone can execute it.</p>
        <form data-squads-form data-report="<?= e($r['id']) ?>" novalidate>
          <div class="field">
            <label for="sq-<?= e($r['id']) ?>">Squads multisig address</label>
            <input id="sq-<?= e($r['id']) ?>" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="60" placeholder="The multisig, not the vault">
          </div>
          <button type="submit" class="btn btn-primary btn-block"><?= icon('wallet') ?><span>Connect member wallet and propose</span></button>
          <p class="form-msg" data-squads-msg role="status" aria-live="polite"></p>
        </form>
      </section>
      <?php endif; ?>

      <?php if ($kind === 'token' && !empty($r['attestation'])): $at = $r['attestation']; ?>
      <section class="panel">
        <h2 class="panel-title">Verdict saved on Solana</h2>
        <?php if (!empty($at['ok'])): ?>
          <p class="small">The verdict (level, score, figures traced, report ID and hash) is saved on Solana <?= e($at['cluster']) ?> as an attestation (Solana Attestation Service) that any program can read.</p>
          <div class="btn-row"><a class="btn btn-secondary sm" href="<?= e(Solana::explorerAddr($at['attestation'], $at['cluster'])) ?>" target="_blank" rel="noopener"><?= icon('external-link') ?><span>Open the saved verdict</span></a><a class="btn btn-ghost sm" href="/api/attestation/<?= e($S['mint']) ?>" target="_blank" rel="noopener">Read it as JSON</a></div>
        <?php else: ?>
          <p class="small">Not written: <?= e(isset($at['error']) ? $at['error'] : $at['status']) ?></p>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <p class="side-note">Research, not financial advice. Figures are as of the fetch times in the ledger.</p>
    </aside>
  </div>
  <script type="application/json" class="ledger-data"><?= json_script(['report' => $r['id'], 'evidence' => $r['evidence'], 'calls' => $r['calls']]) ?></script>
</article>
