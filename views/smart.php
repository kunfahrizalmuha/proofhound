<?php
use Proofhound\Format;

$R = \Proofhound\Smart::rules();
?>
<section class="page-head wrap">
  <h1>Smart money</h1>
  <p class="lead">Proofhound finds the largest recent buyers of trending Solana tokens, checks each wallet's record with CoinGecko's wallet PnL, and follows the ones that have made money across many tokens. When a followed wallet opens a new position, it becomes a signal for the rule robot, which still runs a full token check before buying.</p>
  <div class="status-row">
    <span class="status-item"><?= icon('users') ?><span><?= count($wallets) ?> wallets followed</span></span>
    <span class="status-item"><?= icon('refresh-cw') ?><span>Balances re-read every hour<?= $last ? ', last ' . e(ago($last)) : '' ?></span></span>
    <?php if ($run): ?><span class="status-item"><?= icon('file-text') ?><span><a href="/r/<?= e($run) ?>">Latest discovery report</a></span></span><?php endif; ?>
  </div>
</section>

<section class="wrap rep-sec" aria-labelledby="sm-sig">
  <h2 id="sm-sig">New positions</h2>
  <p class="sec-sub">Positions worth at least <?= usd($R['min_signal'], true) ?> that a followed wallet did not hold an hour earlier.</p>
  <?php if (!$signals): ?>
    <p class="muted">No new positions yet. Signals appear after the second balance check of each wallet.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">When</th><th scope="col">Token</th><th scope="col">Wallet</th><th scope="col" class="num">Position</th><th scope="col"><span class="sr">Actions</span></th></tr></thead>
      <tbody>
        <?php foreach ($signals as $s): ?>
        <tr>
          <td class="nowrap"><?= e(ago($s['at'])) ?></td>
          <td><?= cell(['tok' => ['symbol' => strtoupper((string) $s['symbol']), 'name' => $s['name'], 'image' => $s['image']]]) ?></td>
          <td><?= cell(['addr' => $s['wallet']]) ?></td>
          <td class="num"><?= usd($s['value_usd'], true) ?></td>
          <td class="cell-actions"><a class="btn btn-ghost sm" href="/?q=<?= e(rawurlencode($s['mint'])) ?>" data-run-link data-kind="token" data-mint="<?= e($s['mint']) ?>">Check</a><a class="btn btn-ghost sm" href="/guard?mint=<?= e($s['mint']) ?>&amp;amount=0.1">Check a buy</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?= cg_credit() ?>
</section>

<section class="wrap rep-sec" aria-labelledby="sm-w">
  <h2 id="sm-w">Wallets followed</h2>
  <p class="sec-sub">A wallet qualifies with <span class="rule"><?= usd($R['min_realized'], true) ?></span> to <span class="rule"><?= usd($R['max_realized'], true) ?></span> of realized profit, <span class="rule"><?= e($R['min_win']) ?>%</span> of closed tokens in profit and <span class="rule"><?= (int) $R['min_tokens'] ?></span> to <span class="rule"><?= number_format($R['max_tokens']) ?></span> tokens traded, which leaves out bots, exchanges and market makers.</p>
  <?php if (!$wallets): ?>
    <p class="muted">The first discovery has not run yet. It runs on the agent's schedule.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Wallet</th><th scope="col" class="num">Realized PnL</th><th scope="col" class="num">Closed in profit</th><th scope="col" class="num hide-sm">Tokens</th><th scope="col" class="hide-sm">Found buying</th><th scope="col" class="num hide-sm">Checked</th></tr></thead>
      <tbody>
        <?php foreach ($wallets as $w): ?>
        <tr>
          <td><?= cell(['addr' => $w['address']]) ?></td>
          <td class="num"><?= usd($w['realized'], true) ?></td>
          <td class="num"><?= e(Format::pct($w['win_rate'], false)) ?></td>
          <td class="num hide-sm"><?= (int) $w['tokens'] ?></td>
          <td class="hide-sm"><?= e((string) $w['found_via']) ?><?= $w['found_run'] ? ' <a href="/r/' . e($w['found_run']) . '">report</a>' : '' ?></td>
          <td class="num hide-sm"><?= $w['last_checked'] ? e(ago($w['last_checked'])) : 'pending' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?= cg_credit() ?>
</section>
