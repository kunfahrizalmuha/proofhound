<section class="page-head wrap">
  <h1>Receipt check</h1>
  <p class="mono break"><?= e($sig) ?></p>
</section>
<section class="wrap">
  <?php if (!$res['ok']): ?>
    <div class="panel result result-warn" role="status">
      <h2 class="panel-title"><?= icon('triangle-alert') ?> <?= !empty($res['pending']) ? 'Not confirmed yet' : 'Could not verify' ?></h2>
      <p><?= e($res['error']) ?></p>
      <?php if (!empty($res['pending'])): ?><a class="btn btn-secondary" href="/receipt/<?= e($sig) ?>"><?= icon('refresh-cw') ?><span>Check again</span></a><?php endif; ?>
    </div>
  <?php else: ?>
    <div class="panel result <?= $res['match'] ? 'result-ok' : 'result-bad' ?>" role="status">
      <h2 class="panel-title"><?= icon($res['match'] ? 'shield-check' : 'circle-x') ?> <?= $res['match'] ? 'Intact: the report matches its receipt' : 'No match' ?></h2>
      <p><?= e($res['reason']) ?></p>
      <dl class="kv wide">
        <dt>Network</dt><dd>Solana <?= e($res['cluster'] === 'mainnet-beta' ? 'mainnet' : $res['cluster']) ?><?= $res['slot'] ? ', slot ' . number_format((int) $res['slot']) : '' ?><?= $res['block_time'] ? ', ' . e(gmdate('M j, Y H:i', (int) $res['block_time'])) . ' UTC' : '' ?></dd>
        <dt>Signed by</dt><dd><code class="mono"><?= e((string) $res['signer']) ?></code><?= !empty($res['agent_signer']) ? ' <span class="st st-pass">' . icon('circle-check') . '<span>' . (!empty($res['agent_signer_current']) ? 'Proofhound agent key' : 'An earlier Proofhound agent key') . '</span></span>' : '' ?></dd>
        <dt>Memo on chain</dt><dd><code class="mono break"><?= e((string) $res['memo']) ?></code></dd>
        <?php if (!empty($res['computed_hash'])): ?><dt>Hash of stored report</dt><dd><code class="mono break"><?= e($res['computed_hash']) ?></code></dd><?php endif; ?>
      </dl>
      <?php if (!empty($res['canonical'])): ?>
      <p class="small check-yourself">No need to trust this page: <a href="<?= e($res['canonical']) ?>">download the exact content that was hashed</a> and compute its SHA-256 yourself. It must equal the hash in the memo above, for example <code class="mono break">curl -s <?= e(base_url() . $res['canonical']) ?> | sha256sum</code>.</p>
      <?php endif; ?>
      <div class="btn-row">
        <?php if (!empty($res['report_id'])): ?><a class="btn btn-secondary" href="/r/<?= e($res['report_id']) ?>"><?= icon('file-text') ?><span>Open the report</span></a><?php endif; ?>
        <a class="btn btn-ghost" href="<?= e($res['explorer']) ?>" target="_blank" rel="noopener"><?= icon('external-link') ?><span>View on Solana Explorer</span></a>
      </div>
    </div>
  <?php endif; ?>
</section>
