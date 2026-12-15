<?php
$base = base_url();
$blinkApi = $base . '/api/actions/exit' . ($mint ? '?mint=' . $mint : '');
$sym = $tok ? (string) $tok['symbol'] : '';
?>
<section class="page-head wrap">
  <h1>Sell a token</h1>
  <p class="lead">Sell some or all of a token you hold, back to SOL, with one approval in your wallet. Proofhound checks your balance and shows what you will get before you approve. It never holds your money.</p>
</section>

<section class="wrap guard-grid">
  <div class="panel" data-buy-box>
    <?php if (!$mint): ?>
      <h2 class="panel-title">Pick a token</h2>
      <form class="inline-form" action="/exit" method="get">
        <label class="sr" for="x-mint">Token mint address</label>
        <input id="x-mint" name="mint" type="text" data-suggest="token" data-suggest-pick="submit" maxlength="44" required autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Token name or address">
        <button type="submit" class="btn btn-secondary">Continue</button>
      </form>
    <?php else: ?>
      <h2 class="panel-title"><span class="cell-tok"><?= token_img($tok && strpos((string) $tok['image_url'], 'missing') === false ? $tok['image_url'] : null, '', 28) ?><span>Sell <?= e($sym ?: short_addr($mint)) ?></span></span></h2>
      <?php if ($tok): ?><p class="small">Price <?= usd($tok['price_usd']) ?>, DEX liquidity <?= usd($tok['total_reserve_in_usd'], true) ?> (CoinGecko).</p><?php endif; ?>
      <?php if ($verdict): ?>
        <p class="small">Latest Proofhound report, <?= e(ago($verdict['created_at'])) ?>: <a href="/r/<?= e($verdict['id']) ?>"><?= e(title_plain($verdict['title'])) ?></a><?= $verdict['risk_level'] ? ' ' . level_badge($verdict['risk_level'], $verdict['risk_score']) : '' ?></p>
      <?php else: ?>
        <p class="small">No Proofhound report on this token yet. <a href="/?q=<?= e(rawurlencode($mint)) ?>">Check it first</a>.</p>
      <?php endif; ?>
      <div class="btn-row">
        <?php foreach ([100, 50, 25] as $p): ?>
        <button type="button" class="btn <?= $p === 100 ? 'btn-primary' : 'btn-secondary' ?>" data-guard-buy data-endpoint="/api/actions/exit?mint=<?= e($mint) ?>&amp;pct=<?= $p ?>" data-wait="Reading the balance and quoting the sale for "><?= icon('log-out') ?><span>Sell <?= $p ?>%</span></button>
        <?php endforeach; ?>
      </div>
      <p class="form-msg" data-buy-msg role="status" aria-live="polite"></p>
    <?php endif; ?>
  </div>
  <details class="panel dev-fold">
    <summary class="panel-title">For developers: the same sale as a Blink</summary>
    <p class="small">Paste the action URL in any Blink client, or attach it to an alert. Wallets show Sell 100%, 50% and 25% buttons.</p>
    <code class="mono snippet break"><?= e($blinkApi) ?></code>
    <div class="btn-row">
      <button type="button" class="btn btn-secondary sm" data-copy="<?= e($blinkApi) ?>" data-copy-label="Action URL copied"><?= icon('copy') ?><span>Copy action URL</span></button>
      <?php if ($mint): ?><a class="btn btn-ghost sm" href="https://dial.to/?action=solana-action:<?= e(rawurlencode($blinkApi)) ?>" target="_blank" rel="noopener"><?= icon('external-link') ?><span>Open on dial.to</span></a><?php endif; ?>
    </div>
  </details>
</section>
<div class="wrap"><?= cg_credit('and <a href="https://dev.jup.ag" rel="noopener" target="_blank">Jupiter</a>') ?></div>
