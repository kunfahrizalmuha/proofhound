<?php
use Proofhound\Solana;
?>
<section class="page-head wrap">
  <h1>Receipts on Solana</h1>
  <p class="lead">Every report is sealed on Solana when it is written, so nobody, not even Proofhound, can change it later without it showing. Paste a receipt below to check one.</p>
  <p class="small muted">How: the agent hashes the report's content (memo, checks, every evidence value and every API call) and writes that fingerprint to Solana in a Memo transaction signed with its own key. Anyone can fetch the transaction and recompute the hash.</p>
</section>

<section class="wrap receipts-grid">
  <form class="panel" action="/receipts" method="get" data-verify-form>
    <h2 class="panel-title">Was a report changed?</h2>
    <div class="field">
      <label for="v-sig">Transaction signature</label>
      <input id="v-sig" name="sig" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="100" placeholder="5Kd3..." required aria-describedby="v-msg">
      <p class="field-msg" id="v-msg" role="status" aria-live="polite"></p>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><?= icon('shield-check') ?><span>Check on Solana</span></button>
  </form>

  <section class="panel" aria-labelledby="aw-h" data-agent-wallet>
    <h2 class="panel-title" id="aw-h">The agent's wallet</h2>
    <dl class="kv" data-aw-body>
      <dt>Address</dt><dd><span class="sk-line w70"></span></dd>
      <dt>Network</dt><dd><span class="sk-line w40"></span></dd>
      <dt>Balance</dt><dd><span class="sk-line w40"></span></dd>
    </dl>
    <p class="muted small" data-aw-note></p>
  </section>
</section>

<section class="wrap rep-sec" aria-labelledby="rc-list-h">
  <div class="section-head"><h2 id="rc-list-h">Recent receipts</h2></div>
  <?php if ($rows): ?>
  <div class="table-scroll">
    <table class="t">
      <thead><tr><th scope="col">Report</th><th scope="col">Status</th><th scope="col" class="hide-sm">Signature</th><th scope="col" class="num hide-sm">When</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
        <tr>
          <td><a href="/r/<?= e($r['id']) ?>"><?= e(title_plain($r['title'])) ?></a></td>
          <td><?= $r['anchor_status'] === 'sent' ? '<a class="st st-pass" href="/receipt/' . e($r['anchor_sig']) . '">' . icon('circle-check') . '<span>Signed, check it</span></a>' : ($r['anchor_status'] === 'unfunded' ? '<span class="st st-warn">' . icon('triangle-alert') . '<span>Waiting for fee SOL</span></span>' : '<span class="st st-fail">' . icon('circle-x') . '<span>Failed</span></span>') ?></td>
          <td class="hide-sm"><?= $r['anchor_sig'] ? '<a class="mono" href="' . e(Solana::explorerTx($r['anchor_sig'], $r['anchor_cluster'] ?: 'devnet')) . '" target="_blank" rel="noopener">' . e(short_addr($r['anchor_sig'], 6, 6)) . '</a>' : '<span class="muted">none</span>' ?></td>
          <td class="num hide-sm"><?= e(ago($r['created_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <p class="muted">No receipts yet. Every new report adds one.</p>
  <?php endif; ?>
</section>

<section class="wrap rep-sec" aria-labelledby="rc-how-h">
  <h2 id="rc-how-h">What exactly is signed</h2>
  <ol class="steps compact">
    <li><h3>Canonical content</h3><p>The report ID, kind, time, subject, memo, analyst note, every check, every evidence item (label, value, unit, call, JSON path, formula) and every API call (URL, status, fetch time) as one JSON document.</p></li>
    <li><h3>SHA-256</h3><p>The document is hashed. Changing a single figure or source changes the hash.</p></li>
    <li><h3>Memo transaction</h3><p>The agent signs a Solana Memo program instruction with the text <code class="mono">proofhound:v1:&lt;report id&gt;:&lt;hash&gt;</code> and sends it.</p></li>
    <li><h3>Anyone can check</h3><p>Verification reads the transaction from Solana, recomputes the hash from the stored report and compares the two.</p></li>
  </ol>
</section>
