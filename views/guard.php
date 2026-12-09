<?php
use Proofhound\View;

$base = base_url();
$blinkApi = $base . '/api/actions/guarded-swap' . ($mint ? '?mint=' . $mint : '');
$dial = 'https://dial.to/?action=solana-action:' . rawurlencode($blinkApi);
?>
<section class="page-head wrap">
  <h1>Check before you buy</h1>
  <p class="lead">Check a Solana trade before you sign it. The agent quotes the exact trade on Jupiter, compares the fill with CoinGecko's onchain prices, reads the token's mint on Solana, tests that you can sell it back, and gives one of three answers: Looks OK to buy, Be careful, or Do not buy. On Do not buy, no transaction is ever built.</p>
</section>

<section class="wrap guard-grid">
  <form class="panel guard-form" data-guard-form novalidate>
    <h2 class="panel-title">Check a buy</h2>
    <div class="field">
      <label for="g-q">Token to buy</label>
      <input id="g-q" name="q" type="text" data-suggest="token" data-suggest-pick="submit" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="120" placeholder="JUP, BONK or a mint address" value="<?= e($mint) ?>" required aria-describedby="g-msg">
    </div>
    <div class="field">
      <label for="g-amount">SOL to spend</label>
      <div class="suffix"><input id="g-amount" name="amount" type="number" inputmode="decimal" min="0.01" max="100" step="0.01" value="<?= e(rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.')) ?>"><span>SOL</span></div>
      <div class="examples tight" aria-label="Quick amounts">
        <button type="button" class="chip" data-amount="0.1">0.1 SOL</button>
        <button type="button" class="chip" data-amount="0.5">0.5 SOL</button>
        <button type="button" class="chip" data-amount="1">1 SOL</button>
        <button type="button" class="chip" data-amount="5">5 SOL</button>
      </div>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><?= icon('shield-check') ?><span>Check this trade</span></button>
    <p class="form-msg" id="g-msg" role="status" aria-live="polite"></p>
  </form>

  <section class="panel" aria-labelledby="g-how">
    <h2 class="panel-title" id="g-how">What makes it say Do not buy</h2>
    <ul class="ticks">
      <li><strong>Creator still in control.</strong> A mint authority (printing new tokens) or freeze authority (freezing your tokens) still active on Solana. Only noted for tokens above a $1B market cap such as USDC.</li>
      <li><strong>Bad price.</strong> Jupiter delivering 5% or more below the CoinGecko price.</li>
      <li><strong>Too little money in its pools.</strong> The buy moving the price 10% or more, or under $10K in its trading pools (liquidity).</li>
      <li><strong>No way out.</strong> No way to sell it back, or 25% or more lost by buying and selling straight back.</li>
      <li><strong>Known traps.</strong> A honeypot flag (you can buy but not sell), a permanent delegate, frozen-by-default accounts.</li>
    </ul>
  </section>
</section>

<?php View::inc('partials/run', []); ?>

<section class="wrap rep-sec" aria-labelledby="g-orders">
  <h2 id="g-orders">Orders that wait for your price</h2>
  <p class="sec-sub">Buy later at a price (limit order) or buy in parts on a schedule (DCA). Both run on Jupiter's order programs and are signed by your wallet. Proofhound checks the token first and builds nothing when the answer is Do not buy, then keeps checking the token while the order is open.</p>
  <div class="use-grid use-grid-3">
    <form class="panel" data-order-form="/api/orders/limit" novalidate>
      <h3 class="panel-title"><?= icon('clock') ?> Limit buy</h3>
      <div class="field"><label for="o-l-mint">Token mint address</label><input id="o-l-mint" name="mint" type="text" data-suggest="token" data-suggest-pick="fill" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="44" value="<?= e($mint) ?>" placeholder="Mint address" required></div>
      <div class="field"><label for="o-l-amt">SOL to spend</label><div class="suffix"><input id="o-l-amt" name="amount" type="number" inputmode="decimal" min="0.05" max="100" step="0.01" value="0.5" required><span>SOL</span></div></div>
      <div class="field"><label for="o-l-px">Buy when the price reaches</label><div class="suffix"><input id="o-l-px" name="price" type="number" inputmode="decimal" min="0" step="any" placeholder="0.0123" required><span>USD</span></div></div>
      <button type="submit" class="btn btn-secondary btn-block"><?= icon('wallet') ?><span>Connect wallet and place</span></button>
      <p class="form-msg" data-buy-msg role="status" aria-live="polite"></p>
    </form>
    <form class="panel" data-order-form="/api/orders/dca" novalidate>
      <h3 class="panel-title"><?= icon('refresh-cw') ?> DCA from USDC</h3>
      <div class="field"><label for="o-d-mint">Token mint address</label><input id="o-d-mint" name="mint" type="text" data-suggest="token" data-suggest-pick="fill" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="44" value="<?= e($mint) ?>" placeholder="Mint address" required></div>
      <div class="field"><label for="o-d-total">USDC in total</label><div class="suffix"><input id="o-d-total" name="total" type="number" inputmode="decimal" min="100" step="1" value="200" required><span>USDC</span></div></div>
      <div class="field-row">
        <div class="field"><label for="o-d-n">Orders</label><input id="o-d-n" name="n" type="number" inputmode="numeric" min="2" max="30" step="1" value="4" required></div>
        <div class="field"><label for="o-d-every">Every</label><select id="o-d-every" name="every"><option value="hour">Hour</option><option value="day" selected>Day</option><option value="week">Week</option></select></div>
      </div>
      <button type="submit" class="btn btn-secondary btn-block"><?= icon('wallet') ?><span>Connect wallet and start</span></button>
      <p class="form-msg" data-buy-msg role="status" aria-live="polite"></p>
    </form>
    <div class="panel">
      <h3 class="panel-title"><?= icon('log-out') ?> Sell or review</h3>
      <p class="small">Sell all or part of a token in one signature, or see your open orders with Proofhound's latest view of each token and a one-tap cancel.</p>
      <div class="btn-row"><a class="btn btn-secondary sm" href="/exit<?= $mint ? '?mint=' . e($mint) : '' ?>"><?= icon('log-out') ?><span>Sell a token</span></a></div>
      <form class="inline-form" action="/orders" method="get">
        <label class="sr" for="o-acct">Your wallet address</label>
        <input id="o-acct" name="account" type="text" maxlength="44" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Your wallet address" required>
        <button type="submit" class="btn btn-ghost sm">My orders</button>
      </form>
    </div>
  </div>
</section>

<section class="wrap rep-sec" aria-labelledby="g-any">
  <h2 id="g-any">Use the check from anywhere</h2>
  <p class="sec-sub">The same decision, three ways. Every call files a report with its evidence ledger.</p>
  <div class="use-grid">
    <div class="panel">
      <h3 class="panel-title"><?= icon('link') ?> As a Blink</h3>
      <p class="small">A Solana Action: wallets and Blink clients show buy buttons, and the server builds the swap only when the answer is not Do not buy.</p>
      <code class="mono snippet break"><?= e($blinkApi) ?></code>
      <div class="btn-row">
        <button type="button" class="btn btn-secondary sm" data-copy="<?= e($blinkApi) ?>" data-copy-label="Action URL copied"><?= icon('copy') ?><span>Copy action URL</span></button>
        <a class="btn btn-ghost sm" href="<?= e($dial) ?>" target="_blank" rel="noopener"><?= icon('external-link') ?><span>Open on dial.to</span></a>
      </div>
    </div>
    <div class="panel">
      <h3 class="panel-title"><?= icon('file-text') ?> As a JSON API</h3>
      <p class="small">For trading bots: call it before every swap and refuse anything but ALLOW (Looks OK to buy).</p>
      <code class="mono snippet break">GET <?= e($base) ?>/api/guard?mint=&lt;mint&gt;&amp;amount=1</code>
      <div class="btn-row"><button type="button" class="btn btn-secondary sm" data-copy="<?= e($base . '/api/guard?mint=JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN&amount=1') ?>" data-copy-label="Example copied"><?= icon('copy') ?><span>Copy an example</span></button></div>
    </div>
    <div class="panel">
      <h3 class="panel-title"><?= icon('activity') ?> As an MCP tool</h3>
      <p class="small">Other AI agents (Claude, Cursor and others) get guard_swap and the rest of Proofhound's tools.</p>
      <code class="mono snippet break">claude mcp add --transport http proofhound <?= e($base) ?>/mcp</code>
      <div class="btn-row"><button type="button" class="btn btn-secondary sm" data-copy="claude mcp add --transport http proofhound <?= e($base) ?>/mcp" data-copy-label="Command copied"><?= icon('copy') ?><span>Copy command</span></button></div>
    </div>
  </div>
</section>

<?php if ($recent): ?>
<section class="wrap recent" aria-labelledby="g-recent">
  <div class="section-head"><h2 id="g-recent">Recent checks</h2></div>
  <ul class="rlist">
    <?php foreach ($recent as $r): ?>
    <li><a class="rrow" href="/r/<?= e($r['id']) ?>"><?= report_icon($r + ['kind' => 'guard'], 28) ?><span class="rrow-main"><span class="rrow-title"><?= e(preg_replace(['/^Swap guard: /', '/^ALLOW buying /', '/^WARN buying /', '/^BLOCK buying /'], ['', 'Looks OK to buy ', 'Be careful buying ', 'Do not buy '], $r['title'])) ?></span><span class="rrow-meta"><?= e(source_label($r['source'])) ?> &middot; <?= (int) $r['grounded'] ?> of <?= (int) $r['figures'] ?> figures traced &middot; <?= e(ago($r['created_at'])) ?></span></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
