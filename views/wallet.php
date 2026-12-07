<?php use Proofhound\View; ?>
<section class="page-head wrap">
  <h1>Wallet scan</h1>
  <p class="lead">A safety check for any Solana wallet. The agent values every position, tests the wallet against your safety rules, checks whether the creators of its largest tokens can still print or freeze them (mint and freeze authority), and drafts a rebalance priced on Jupiter.</p>
</section>

<section class="wrap wallet-grid">
  <form class="panel wallet-form" data-wallet-form novalidate>
    <h2 class="panel-title">Choose a wallet</h2>
    <div class="connect" data-connect-area>
      <p class="muted small" data-connect-none>Looking for a Solana wallet in this browser…</p>
    </div>
    <p class="or"><span>or paste any address</span></p>
    <div class="field">
      <label for="w-addr">Wallet address</label>
      <input id="w-addr" name="address" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="60" placeholder="A Solana address, 32 to 44 characters" required aria-describedby="w-addr-msg">
      <p class="field-msg" id="w-addr-msg" role="status" aria-live="polite"></p>
    </div>
    <fieldset class="policy">
      <legend>Your safety rules</legend>
      <div class="field-row three">
        <div class="field">
          <label for="p-stable">Cash buffer, at least</label>
          <div class="suffix"><input id="p-stable" name="stable_min" type="number" inputmode="decimal" min="0" max="100" step="1" value="20"><span>%</span></div>
        </div>
        <div class="field">
          <label for="p-single">One token, at most</label>
          <div class="suffix"><input id="p-single" name="single_max" type="number" inputmode="decimal" min="5" max="100" step="1" value="40"><span>%</span></div>
        </div>
        <div class="field">
          <label for="p-exit">Easy to sell, at most</label>
          <div class="suffix"><input id="p-exit" name="exit_max" type="number" inputmode="decimal" min="0.1" max="50" step="0.1" value="2"><span>%</span></div>
        </div>
      </div>
      <p class="muted small">Cash buffer: the share of the wallet in stablecoins. Easy to sell: the largest position allowed, as a share of the money in that token's trading pools.</p>
    </fieldset>
    <button type="submit" class="btn btn-primary btn-block"><?= icon('wallet') ?><span>Scan this wallet</span></button>
    <p class="muted small">Read-only. Connecting shares your public address and nothing else; Proofhound never asks for a signature or moves funds.</p>
  </form>

  <section class="panel explain" aria-labelledby="wx-h">
    <h2 class="panel-title" id="wx-h">What the scan checks</h2>
    <ul class="ticks">
      <li><strong>What it holds.</strong> Every SPL position from CoinGecko's wallet balances plus native SOL read on Solana.</li>
      <li><strong>Cash buffer (stablecoins).</strong> Share of value in USDC, USDT, PYUSD and other dollar tokens against your minimum.</li>
      <li><strong>Too much in one token.</strong> The largest position that is not a stablecoin, against your maximum.</li>
      <li><strong>Easy to sell.</strong> Positions too large to sell without moving their own price.</li>
      <li><strong>Risky tokens in the wallet.</strong> Mint and freeze authority read on Solana, honeypot flags and trust scores for the largest holdings.</li>
      <li><strong>Draft rebalance.</strong> The sale that would bring the wallet back inside your safety rules, quoted on Jupiter with its price impact.</li>
    </ul>
  </section>
</section>

<?php View::inc('partials/run', []); ?>
