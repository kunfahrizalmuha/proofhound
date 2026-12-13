<?php
$base = base_url();
$sol = rtrim(rtrim(number_format($price / 1e9, 9, '.', ''), '0'), '.');
?>
<section class="page-head wrap">
  <p class="audience"><?= icon('book-open') ?><span>For developers and other AI agents</span></p>
  <h1>Pay per report</h1>
  <p class="lead">Other AI agents can buy a Proofhound report one request at a time, paid on Solana. The protocol follows x402: an unpaid request gets HTTP 402 with the price and where to pay; the agent pays, repeats the request with proof, and gets the report with its evidence ledger.</p>
  <div class="status-row">
    <span class="status-item"><?= icon('coins') ?><span><?= e($sol) ?> SOL per report on <?= e($network) ?></span></span>
    <span class="status-item"><?= icon('wallet') ?><span>Paid to <?= $payTo ? '<a class="mono" href="https://explorer.solana.com/address/' . e($payTo) . ($network === 'solana' ? '' : '?cluster=' . e(str_replace('solana-', '', $network))) . '" target="_blank" rel="noopener">' . e(short_addr($payTo, 5, 5)) . '</a>' : 'not configured' ?></span></span>
  </div>
</section>

<section class="wrap rep-sec" aria-labelledby="pay-how">
  <h2 id="pay-how">How it works</h2>
  <ol class="steps-list">
    <li><strong>Ask.</strong> <code class="mono">GET <?= e($base) ?>/api/paid/report?q=BONK</code> answers <code class="mono">402</code> with x402 payment requirements and a fresh Solana Pay reference key.</li>
    <li><strong>Pay.</strong> Send a system transfer of the required lamports to <code class="mono">payTo</code>, with the reference as an extra read-only account. Wallets that speak Solana Pay can pay the <code class="mono">solana:</code> link in the response directly.</li>
    <li><strong>Prove.</strong> Repeat the request with <code class="mono">X-PAYMENT: base64({"reference": "..."})</code>. Proofhound finds the transfer on Solana by its reference, checks the amount and the recipient, and marks it spent so it cannot pay twice.</li>
    <li><strong>Receive.</strong> The report comes back as JSON with every figure tagged, a link to the full ledger, and <code class="mono">X-PAYMENT-RESPONSE</code> naming the payment transaction.</li>
  </ol>
  <h3 class="h-sub">An agent paying, end to end</h3>
  <p class="small">A Node script with no dependencies builds, signs and sends the transfer, then collects the report. It ships in the repository.</p>
  <code class="mono snippet break">node integrations/x402-client/pay.mjs "<?= e($base) ?>/api/paid/report?q=BONK" ./payer.json</code>
  <div class="btn-row"><button type="button" class="btn btn-secondary sm" data-copy="curl -i '<?= e($base) ?>/api/paid/report?q=BONK'" data-copy-label="Command copied"><?= icon('copy') ?><span>Copy a curl to see the 402</span></button></div>
</section>

<section class="wrap rep-sec" aria-labelledby="pay-recent">
  <h2 id="pay-recent">Paid reports</h2>
  <?php if (!$rows): ?>
    <p class="muted">No paid reports yet.</p>
  <?php else: ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">When</th><th scope="col">Asked for</th><th scope="col">Payer</th><th scope="col">Payment</th><th scope="col"><span class="sr">Report</span></th></tr></thead>
      <tbody>
        <?php foreach ($rows as $p): ?>
        <tr>
          <td class="nowrap"><?= e(ago($p['paid_at'])) ?></td>
          <td><?= e($p['q']) ?></td>
          <td><?= cell(['addr' => $p['payer']]) ?></td>
          <td><a class="mono" href="https://explorer.solana.com/tx/<?= e($p['signature']) ?><?= $network === 'solana' ? '' : '?cluster=' . e(str_replace('solana-', '', $network)) ?>" target="_blank" rel="noopener"><?= e(short_addr($p['signature'], 6, 6)) ?></a></td>
          <td><a class="btn btn-ghost sm" href="/r/<?= e($p['run_id']) ?>">Report</a></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
