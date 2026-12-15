<?php
$kindLabel = ['limit' => 'Limit buy', 'dca' => 'DCA'];
?>
<section class="page-head wrap">
  <h1>Your orders</h1>
  <p class="lead">A wallet's open orders: limit orders that buy when the price reaches a target, and DCA orders that buy a fixed amount on a schedule, each with Proofhound's latest view of the token. Cancelling returns the unspent money; your wallet approves it.</p>
  <form class="inline-form" action="/orders" method="get">
    <label class="sr" for="or-acct">Wallet address</label>
    <input id="or-acct" name="account" type="text" maxlength="44" required autocomplete="off" autocapitalize="off" spellcheck="false" value="<?= e($account) ?>" placeholder="Wallet address">
    <button type="submit" class="btn btn-secondary">Show orders</button>
  </form>
</section>

<?php if ($account): ?>
<section class="wrap rep-sec" aria-labelledby="or-open" data-buy-box>
  <h2 id="or-open">Open on Jupiter</h2>
  <?php if (!$list['ok']): ?>
    <p class="muted">Jupiter did not answer. Try again in a minute.</p>
  <?php elseif (!$list['orders']): ?>
    <p class="muted">No open limit or DCA orders for this wallet.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Order</th><th scope="col">Token</th><th scope="col">Proofhound's latest view</th><th scope="col"><span class="sr">Cancel</span></th></tr></thead>
      <tbody>
        <?php foreach ($list['orders'] as $o): $v = $o['verdict']; $bad = $v && (in_array($v['risk_level'], ['High', 'Critical'], true) || $v['kind'] === 'postmortem' || strpos((string) $v['title'], 'Swap guard: BLOCK') === 0 || strpos((string) $v['title'], 'Check before you buy: do not buy') === 0); ?>
        <tr>
          <td><span class="cell-main"><?= e($kindLabel[$o['kind']]) ?></span><span class="cell-sub"><?= $o['created'] ? e(gmdate('M j, H:i', $o['created'])) . ' UTC' : '' ?></span></td>
          <td><?= cell(['addr' => $o['out']]) ?></td>
          <td><?= $v ? ($bad ? '<span class="st st-fail">' . icon('circle-x') . '<span>Flagged</span></span> ' : '') . '<a href="/r/' . e($v['id']) . '">' . e(title_plain($v['title'])) . '</a> <span class="muted small">' . e(ago($v['created_at'])) . '</span>' : '<span class="muted">No report yet</span>' ?></td>
          <td class="cell-actions"><button type="button" class="btn btn-ghost sm" data-guard-buy data-endpoint="/api/orders/cancel?kind=<?= e($o['kind']) ?>&amp;order=<?= e($o['order']) ?>" data-wait="Building the cancellation for ">Cancel</button></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="form-msg" data-buy-msg role="status" aria-live="polite"></p>
  <?php endif; ?>
</section>
<?php if ($mine): ?>
<section class="wrap rep-sec" aria-labelledby="or-made">
  <h2 id="or-made">Built through Proofhound</h2>
  <ul class="rlist">
    <?php foreach ($mine as $m): ?>
    <li><a class="rrow" href="/r/<?= e($m['flagged_run'] ?: $m['guard_run']) ?>"><?= icon($m['flagged_run'] ? 'triangle-alert' : 'clock') ?><span class="rrow-main"><span class="rrow-title"><?= e($kindLabel[$m['kind']] ?? $m['kind']) ?> in <?= e(strtoupper((string) $m['symbol'])) ?><?= $m['flagged_run'] ? ', flagged by a newer report' : '' ?></span><span class="rrow-meta"><?= e(ago($m['created_at'])) ?>. <?= $m['flagged_run'] ? 'Open the report that flagged it' : 'Open the buy check' ?></span></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<?php endif; ?>
