<?php
use Proofhound\Format;
use Proofhound\View;

$S = $stats;
$R = $S['rules'];
$isAi = isset($book) && $book === 'ai';
$O = isset($other) ? $other : null;
$via = function ($c) {
    return $c === 'ai' ? 'the AI robot' : (string) $c;
};
$ret = $S['bankroll'] && $S['equity'] !== null ? ($S['equity'] / $S['bankroll'] - 1) * 100 : null;
$solRet = $S['sol_then'] && $S['sol_now'] ? ($S['sol_now'] / $S['sol_then'] - 1) * 100 : null;
$usdRet = $S['usd_then'] && $S['equity_usd'] ? ($S['equity_usd'] / $S['usd_then'] - 1) * 100 : null;
$closedN = count($S['closed']);
$sol = function ($v, int $dp = 4) {
    if ($v === null) {
        return 'n/a';
    }
    $s = number_format((float) $v, $dp, '.', ',');
    return ($dp > 0 ? rtrim(rtrim($s, '0'), '.') : $s) . ' SOL';
};
$signedSol = function ($v) {
    return ($v > 0 ? '+' : ($v < 0 ? "-" : '')) . rtrim(rtrim(number_format(abs((float) $v), 4, '.', ','), '0'), '.') . ' SOL';
};
$held = function ($from, $to = null) {
    return Format::hours((($to ?: time()) - (int) $from) / 3600);
};
$marks = [];
foreach (array_merge($S['open'], $S['closed']) as $p) {
    $marks[] = [(int) $p['entry_at'], 'buy'];
    if (!empty($p['exit_at'])) {
        $marks[] = [(int) $p['exit_at'], 'sell'];
    }
}
$actionBadge = ['buy' => ['pass', 'Bought'], 'sell' => ['warn', 'Sold'], 'skip' => ['unknown', 'Skipped'], 'hold' => ['unknown', 'Held'], 'error' => ['fail', 'Error']];
?>
<section class="page-head wrap">
  <h1><?= $isAi ? 'AI robot' : 'Rule robot' ?></h1>
  <nav class="seg" aria-label="The two robots">
    <a href="/trader"<?= $isAi ? '' : ' aria-current="page"' ?>><?= icon('list-ordered') ?><span>Rule robot</span></a>
    <a href="/trader?book=ai"<?= $isAi ? ' aria-current="page"' : '' ?>><?= icon('sparkles') ?><span>AI robot</span></a>
  </nav>
  <?php if ($isAi): ?>
  <p class="lead">An AI model trades its own practice book with pretend money. Every <?= (int) $S['every'] ?> minutes it reads the book, the candidates, the market and the news through CoinGecko tools, checks the tokens it likes, then writes a market view and a reason (thesis) for each decision. Proofhound checks every figure against the evidence and throws out any thesis it cannot trace. A buy still has to pass the full token check and every buy rule, so the model proposes and the rules decide.</p>
  <?php else: ?>
  <p class="lead">The rule robot trades on Proofhound's own research. Every <?= (int) $S['every'] ?> minutes it re-prices what it holds and applies its sell rules, then screens trending pools, new tokens the scout kept, smart-money buys and hot themes, runs a token check on the best and buys only when every buy rule passes. Each buy, skip and sell is a report with every figure traced to its source.</p>
  <?php endif; ?>
  <div class="status-row">
    <span class="status-item"><?= $S['mode'] === 'live' ? '<span class="pill pill-warn">' . icon('zap') . '<span>Live on Solana mainnet</span></span>' : '<span class="pill pill-ok">' . icon('file-text') . '<span>Practice trading at real Jupiter quotes</span></span>' ?></span>
    <span class="status-item"><?= icon('refresh-cw') ?><span><?= $S['enabled'] ? 'Runs every ' . (int) $S['every'] . ' minutes' . ($S['last'] ? ', last ' . ($isAi ? 'decision' : 'cycle') . ' ' . e(ago($S['last'])) : ', first ' . ($isAi ? 'decision' : 'cycle') . ' pending') : 'Stopped by the person running it' ?></span></span>
    <?php if ($S['start']): ?><span class="status-item"><?= icon('clock') ?><span>Started <?= e(gmdate('M j, H:i', $S['start'])) ?> UTC</span></span><?php endif; ?>
  </div>
</section>

<section class="wrap" aria-label="Results">
  <div class="kpis kpis-4">
    <div class="kpi"><p class="kpi-label">Equity</p><p class="kpi-value"><?= e($sol($S['equity'], 3)) ?></p><p><?= $ret !== null ? chg($ret) . ' <span class="muted small">on ' . e($sol($S['bankroll'], 0)) . '</span>' : '<span class="muted small">Live wallet</span>' ?></p></div>
    <div class="kpi"><p class="kpi-label">In US dollars</p><p class="kpi-value"><?= $S['equity_usd'] ? usd($S['equity_usd'], true) : 'n/a' ?></p><p><?= $usdRet !== null ? chg($usdRet) . ' <span class="muted small">vs SOL ' . e(Format::pct($solRet)) . '</span>' : '<span class="muted small">After the first cycle</span>' ?></p></div>
    <div class="kpi"><p class="kpi-label">Closed trades</p><p class="kpi-value"><?= $closedN ?></p><p class="muted small"><?= $closedN ? $S['wins'] . ' won, ' . ($closedN - $S['wins']) . ' lost' : 'None yet' ?></p></div>
    <div class="kpi"><p class="kpi-label">Realized result</p><p class="kpi-value"><?= $closedN ? e($signedSol($S['realized'])) : '0 SOL' ?></p><p class="muted small"><?= count($S['open']) ?> open position<?= count($S['open']) === 1 ? '' : 's' ?><?= $S['cash'] !== null ? ', ' . e($sol($S['cash'], 3)) . ' cash' : '' ?></p></div>
  </div>
  <?php if ($O): $oRet = $O['bankroll'] && $O['equity'] !== null ? ($O['equity'] / $O['bankroll'] - 1) * 100 : null; ?>
  <div class="books" role="group" aria-label="The two robots side by side">
    <a class="book" href="/trader"<?= $isAi ? '' : ' aria-current="page"' ?>>
      <p class="book-name">Rule robot</p>
      <p class="book-val"><?= e($sol($isAi ? $O['equity'] : $S['equity'], 3)) ?> <?= chg($isAi ? $oRet : $ret) ?></p>
      <p class="muted small"><?= $isAi ? (int) $O['open'] . ' open, ' . (int) $O['closed'] . ' closed' : count($S['open']) . ' open, ' . $closedN . ' closed' ?></p>
    </a>
    <a class="book" href="/trader?book=ai"<?= $isAi ? ' aria-current="page"' : '' ?>>
      <p class="book-name">AI robot</p>
      <p class="book-val"><?= e($sol($isAi ? $S['equity'] : $O['equity'], 3)) ?> <?= chg($isAi ? $ret : $oRet) ?></p>
      <p class="muted small"><?= $isAi ? count($S['open']) . ' open, ' . $closedN . ' closed' : (int) $O['open'] . ' open, ' . (int) $O['closed'] . ' closed' ?></p>
    </a>
  </div>
  <?php endif; ?>
</section>

<?php if ($isAi): $V = isset($ai['view']) ? $ai['view'] : null; ?>
<section class="wrap rep-sec" aria-labelledby="ai-view">
  <h2 id="ai-view">Latest market view</h2>
  <?php if ($V && !empty($V['view'])): ?>
    <blockquote class="ai-view"><p><?= e($V['view']) ?></p></blockquote>
    <p class="sec-sub">Written by the language model <?= e(ago($V['at'])) ?>, with every figure checked against the evidence. <a href="/r/<?= e($V['run']) ?>">Open the decision report</a> to trace each number to its CoinGecko call.</p>
  <?php elseif ($V): ?>
    <p class="muted">The last view was thrown out because a figure could not be traced. <a href="/r/<?= e($V['run']) ?>">See the decision report</a>.</p>
  <?php else: ?>
    <p class="muted">The AI robot has not made a decision yet.</p>
  <?php endif; ?>
  <div class="btn-row">
    <?php if (!empty($ai['llm'])): ?><a class="btn btn-secondary" href="/?kind=aitrade"><?= icon('sparkles') ?><span>Run the AI robot now</span></a><?php else: ?><span class="muted small">No AI model is set up on this server, so the AI robot is paused.</span><?php endif; ?>
  </div>
</section>

<?php if (!empty($ai['runs'])): ?>
<section class="wrap rep-sec" aria-labelledby="ai-runs">
  <h2 id="ai-runs">AI decisions</h2>
  <p class="sec-sub">Each run of the model is a report: the tools it chose, its view, every thesis and what the buy rules did with it.</p>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">When</th><th scope="col">Decisions</th><th scope="col" class="hide-sm">Model</th><th scope="col"><span class="sr">Report</span></th></tr></thead>
      <tbody>
        <?php foreach ($ai['runs'] as $ar): $parts = []; foreach (['bought' => 'bought', 'vetoed' => 'vetoed', 'sold' => 'sold', 'held' => 'held', 'rejected' => 'thrown out', 'skipped' => 'not acted on'] as $k => $w) { if (!empty($ar['out'][$k])) { $parts[] = (int) $ar['out'][$k] . ' ' . $w; } } $syms = array_values(array_unique(array_filter(array_column($ar['decisions'], 'symbol')))); ?>
        <tr>
          <td class="nowrap"><?= e(ago($ar['at'])) ?></td>
          <td><span class="cell-main"><?= e($parts ? implode(', ', $parts) : 'No trade') ?></span><?php if ($syms): ?><span class="cell-sub"><?= e(implode(', ', array_slice($syms, 0, 4))) ?></span><?php endif; ?></td>
          <td class="hide-sm"><span class="mono small"><?= e((string) $ar['model']) ?></span></td>
          <td><a class="btn btn-ghost sm" href="/r/<?= e($ar['id']) ?>">Report</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if (count($S['series']) >= 2): ?>
<section class="wrap rep-sec" aria-labelledby="tr-eq">
  <h2 id="tr-eq">Equity in SOL</h2>
  <p class="sec-sub">Cash plus open positions marked at CoinGecko's onchain price, every cycle. Triangles mark buys and sells.</p>
  <?= View::chart($S['series'], ['label' => 'Equity', 'kind' => 'sol', 'date' => 'M j, H:i', 'marks' => $marks, 'fmt' => function ($v) { return rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.') . ' SOL'; }]) ?>
  <p class="chart-legend"><span class="mk mk-buy" aria-hidden="true"></span>Buy <span class="mk mk-sell" aria-hidden="true"></span>Sell</p>
</section>
<?php endif; ?>

<section class="wrap rep-sec" aria-labelledby="tr-open">
  <h2 id="tr-open">Open positions</h2>
  <?php if (!$S['open']): ?>
    <p class="muted">No open positions. The robot buys only when every buy rule passes, so empty is a normal state.</p>
  <?php else: ?>
  <p class="sec-sub">Copy a trade with Check before you buy and your own wallet, or sell a token you hold with one tap.</p>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Token</th><th scope="col" class="num">Entry</th><th scope="col" class="num">Now</th><th scope="col" class="num">Change</th><th scope="col" class="num hide-sm">Loss limit / target</th><th scope="col" class="num hide-sm">Held</th><th scope="col"><span class="sr">Actions</span></th></tr></thead>
      <tbody>
        <?php foreach ($S['open'] as $p): $chgNow = (float) $p['entry_price'] > 0 ? ((float) $p['last_price'] / (float) $p['entry_price'] - 1) * 100 : null; ?>
        <tr>
          <td><?= cell(['tok' => ['symbol' => $p['symbol'], 'image' => $p['image'], 'name' => 'via ' . $via($p['candidate'])]]) ?></td>
          <td class="num"><?= usd($p['entry_price']) ?></td>
          <td class="num"><?= usd($p['last_price']) ?></td>
          <td class="num"><?= chg($chgNow) ?></td>
          <td class="num hide-sm"><?= usd($p['entry_price'] * (1 - $R['stop_loss'] / 100)) ?> / <?= usd($p['entry_price'] * (1 + $R['take_profit'] / 100)) ?></td>
          <td class="num hide-sm"><?= e($held($p['entry_at'])) ?></td>
          <td class="cell-actions">
            <a class="btn btn-ghost sm" href="/r/<?= e($p['entry_run']) ?>">Why</a>
            <a class="btn btn-ghost sm" href="/guard?mint=<?= e($p['mint']) ?>&amp;amount=0.1">Copy</a>
            <a class="btn btn-ghost sm" href="/exit?mint=<?= e($p['mint']) ?>">Sell</a>
          </td>
        </tr>
        <?php if (!empty($p['thesis'])): ?><tr class="row-thesis"><td colspan="7"><span class="cell-thesis"><strong>Thesis:</strong> "<?= e(mb_strimwidth((string) $p['thesis'], 0, 260, '...')) ?>"<?php if (!empty($p['ai_run'])): ?> <a href="/r/<?= e($p['ai_run']) ?>">See it traced</a><?php endif; ?></span></td></tr><?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section class="wrap rep-sec" aria-labelledby="tr-closed">
  <h2 id="tr-closed">Closed trades</h2>
  <?php if (!$S['closed']): ?>
    <p class="muted">No closed trades yet.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Token</th><th scope="col" class="num">Result</th><th scope="col" class="num">Return</th><th scope="col">Sold because</th><th scope="col" class="num hide-sm">Held</th><th scope="col"><span class="sr">Reports</span></th></tr></thead>
      <tbody>
        <?php foreach (array_slice($S['closed'], 0, 30) as $p): $res = (float) $p['exit_sol'] - (float) $p['sol_in']; ?>
        <tr>
          <td><?= cell(['tok' => ['symbol' => $p['symbol'], 'image' => $p['image'], 'name' => gmdate('M j', (int) $p['exit_at'])]]) ?></td>
          <td class="num"><span class="chg <?= $res > 0 ? 'up' : ($res < 0 ? 'down' : 'flat') ?>"><?= e($signedSol($res)) ?></span></td>
          <td class="num"><?= chg(($p['exit_sol'] / $p['sol_in'] - 1) * 100) ?></td>
          <td><?= e(ucfirst((string) $p['exit_reason'])) ?></td>
          <td class="num hide-sm"><?= e($held($p['entry_at'], $p['exit_at'])) ?></td>
          <td class="cell-actions"><a class="btn btn-ghost sm" href="/r/<?= e($p['entry_run']) ?>">Buy</a><a class="btn btn-ghost sm" href="/r/<?= e($p['exit_run']) ?>">Sell</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section class="wrap rep-sec" aria-labelledby="tr-log">
  <h2 id="tr-log">Decisions</h2>
  <p class="sec-sub">Every candidate that reached a full decision, including the ones the robot passed on and why.</p>
  <?php if (!$S['log']): ?>
    <p class="muted">The first cycle has not run yet.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">When</th><th scope="col">Token</th><th scope="col">Decision</th><th scope="col" class="hide-sm">Why</th><th scope="col"><span class="sr">Report</span></th></tr></thead>
      <tbody>
        <?php foreach ($S['log'] as $l): $b = isset($actionBadge[$l['action']]) ? $actionBadge[$l['action']] : ['unknown', ucfirst($l['action'])]; ?>
        <tr>
          <td class="nowrap"><?= e(ago($l['at'])) ?></td>
          <td><span class="cell-main"><?= e($l['symbol'] ?: short_addr($l['mint'])) ?></span><span class="cell-sub">via <?= e($via($l['candidate'])) ?></span></td>
          <td><?= cell(['badge' => $b[0], 't' => $b[1]]) ?></td>
          <td class="hide-sm cell-why"><?= e((string) $l['note']) ?></td>
          <td><?= $l['run_id'] ? '<a class="btn btn-ghost sm" href="/r/' . e($l['run_id']) . '">Report</a>' : '' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<div class="wrap two-col">
  <section class="rep-sec" aria-labelledby="tr-rules">
    <h2 id="tr-rules">Rules</h2>
    <?php if ($isAi): ?>
    <h3 class="h-sub">What the model may do</h3>
    <ul class="rules-list">
      <li>Call its tools: the book, the candidates, the market, the news, the token check and price history, all from CoinGecko, Solana and Jupiter</li>
      <li>Propose at most <span class="rule">2 buys</span> per run, only from candidates or tokens it checked, and sell only what the book holds</li>
      <li>Every figure in its view and theses must match the evidence ledger, or the decision is thrown out</li>
      <li>Every buy it proposes still has to pass all the rules below</li>
    </ul>
    <?php endif; ?>
    <h3 class="h-sub">Buy only when all pass</h3>
    <ul class="rules-list">
      <li><strong>Safety checks:</strong> rated Low or Moderate risk, with none of the most serious checks failed</li>
      <li><strong>Money in trading pools:</strong> at least <span class="rule"><?= usd($R['min_liq'], true) ?></span>. <strong>Amount traded per day:</strong> at least <span class="rule"><?= usd($R['min_vol'], true) ?></span></li>
      <li><strong>Price trend:</strong> rising in the last hour, up <span class="rule"><?= e($R['min_chg24']) ?>%</span> to <span class="rule"><?= e($R['max_chg24']) ?>%</span> in 24h</li>
      <li><strong>Token age:</strong> oldest pool at least <span class="rule"><?= (int) $R['min_age_h'] ?> hours</span> old</li>
      <li><strong>Price move from this buy:</strong> at most <span class="rule"><?= e($R['max_impact']) ?>%</span>. <strong>Cost of selling it back:</strong> at most <span class="rule"><?= e($R['max_round']) ?>%</span></li>
      <li><strong>Buy price versus market price:</strong> at most <span class="rule"><?= e(-$R['min_gap']) ?>%</span> above the CoinGecko price</li>
      <li><strong>Overall market mood:</strong> no new buys while the latest market mood report says risk-off</li>
      <li><strong>Room for a new trade:</strong> order size <span class="rule"><?= e($sol($S['size'])) ?></span>, at most <span class="rule"><?= (int) $R['max_open'] ?></span> open positions</li>
    </ul>
    <h3 class="h-sub">Sell when any fires</h3>
    <ul class="rules-list">
      <li><strong>Loss limit</strong> at <span class="rule">-<?= e($R['stop_loss']) ?>%</span>, <strong>profit target</strong> at <span class="rule">+<?= e($R['take_profit']) ?>%</span></li>
      <li><strong>Drop from the peak:</strong> after <span class="rule">+<?= e($R['trail_arm']) ?>%</span>, sell <span class="rule"><?= e($R['trail']) ?>%</span> under the peak</li>
      <li><strong>Time limit:</strong> after <span class="rule"><?= (int) $R['max_hold_h'] ?> hours</span>. <strong>Money pulled from trading pools:</strong> if <span class="rule"><?= e($R['liq_exit']) ?>%</span> of it is taken out</li>
      <li><strong>Worse risk rating:</strong> a newer Proofhound report rates the token High or Critical risk</li>
    </ul>
  </section>
  <section class="rep-sec" aria-labelledby="tr-bt">
    <h2 id="tr-bt">Test the rules</h2>
    <p class="sec-sub">Replay the price rules on a token's last 40 days of hourly candles from CoinGecko, with the token's real exit cost from Jupiter.</p>
    <form class="inline-form" action="/" method="get">
      <input type="hidden" name="kind" value="backtest">
      <label class="sr" for="bt-q">Token to test the rules on</label>
      <input id="bt-q" name="q" type="text" data-suggest="token" data-suggest-pick="submit" maxlength="80" required autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="BONK, WIF or a mint address">
      <button type="submit" class="btn btn-secondary"><?= icon('activity') ?><span>Test the rules</span></button>
    </form>
    <h3 class="h-sub">Safety</h3>
    <ul class="ticks">
      <?php if ($isAi): ?><li><strong>Always practice money.</strong> The AI robot never signs a transaction, even when the rule robot trades live.</li><?php endif; ?>
      <li><strong>Practice money by default.</strong> Fills are Jupiter's real quotes for the exact order, including price impact; network fees are not modeled.</li>
      <li><strong>Live needs three settings</strong> and a separate trading key: a cap per trade (<?= e($sol((float) env('TRADER_MAX_SOL_PER_TRADE', 0.05))) ?>), a cap per day (<?= e($sol((float) env('TRADER_DAILY_MAX_SOL', 0.25))) ?>), and every swap is simulated before it is sent.</li>
      <li><strong>Off switch.</strong> The person running the site can switch the robot off on the server at any time. It then stops before its next round.</li>
      <li>Research and a public experiment, not financial advice.</li>
    </ul>
  </section>
</div>
<div class="wrap"><?= cg_credit('and <a href="https://dev.jup.ag" rel="noopener" target="_blank">Jupiter</a>') ?></div>
