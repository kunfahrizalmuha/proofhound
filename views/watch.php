<?php $interval = (int) env('WATCH_INTERVAL_MIN', 10); ?>
<section class="page-head wrap">
  <h1>Alerts</h1>
  <p class="lead">Add a Solana token and the agent checks it every <?= $interval ?> minutes for sharp price moves, money pulled from its trading pools (liquidity), and the power to print or freeze tokens (mint or freeze authority) switched back on. When a rule trips, it works out why the token moved by itself and files a report.</p>
  <p class="muted small">Your alerts live with this browser. No account, no email.</p>
  <p class="tg-cta"><a class="btn btn-secondary sm" href="<?= e(\Proofhound\Telegram::link()) ?>" data-tg-link="<?= e(\Proofhound\Telegram::link()) ?>" target="_blank" rel="noopener"><?= icon('send') ?><span>Get these alerts in Telegram</span></a> <span class="muted small">Links this browser's alerts to a Telegram chat, with a one-tap Sell button on every alert.</span></p>
</section>

<section class="wrap watch-grid">
  <form class="panel watch-form" data-watch-form novalidate>
    <h2 class="panel-title">Add a token</h2>
    <div class="field">
      <label for="w-q">Ticker or mint address</label>
      <input id="w-q" name="q" type="text" data-suggest="token" data-suggest-pick="fill" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="120" placeholder="BONK or DezX...B263" required aria-describedby="w-msg">
    </div>
    <div class="field-row">
      <div class="field">
        <label for="w-move">Price moves by</label>
        <div class="suffix"><input id="w-move" name="move_pct" type="number" inputmode="decimal" min="3" max="90" step="1" value="12"><span>%</span></div>
      </div>
      <div class="field">
        <label for="w-liq">Pool money drops by</label>
        <div class="suffix"><input id="w-liq" name="liq_drop_pct" type="number" inputmode="decimal" min="5" max="95" step="1" value="30"><span>%</span></div>
      </div>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><?= icon('plus') ?><span>Alert me</span></button>
    <p class="form-msg" id="w-msg" role="status" aria-live="polite"></p>
  </form>

  <section class="panel" aria-labelledby="w-list-h">
    <div class="panel-head">
      <h2 class="panel-title" id="w-list-h">Your token alerts</h2>
      <p class="muted small" data-watch-next></p>
    </div>
    <div data-watch-list>
      <div class="sk-row"><span class="sk-line w70"></span><span class="sk-line w40"></span></div>
      <div class="sk-row"><span class="sk-line w60"></span><span class="sk-line w40"></span></div>
    </div>
    <?= cg_credit() ?>
  </section>

  <section class="panel" aria-labelledby="w-wallets-h">
    <div class="panel-head">
      <h2 class="panel-title" id="w-wallets-h">Your wallet alerts</h2>
      <p class="muted small" data-wallet-next></p>
    </div>
    <div data-watch-wallets>
      <div class="sk-row"><span class="sk-line w70"></span></div>
    </div>
    <p class="muted small">Add one from any <a href="/wallet">wallet scan</a> with "Alert me". The agent scans the wallet again on schedule and alerts you when it drifts outside its safety rules, or when money is pulled out of the trading pools of something it holds (a rug alarm).</p>
  </section>

  <section class="panel" aria-labelledby="w-copy-h">
    <div class="panel-head">
      <h2 class="panel-title" id="w-copy-h">Wallets whose buys you follow</h2>
      <p class="muted small" data-copy-next></p>
    </div>
    <div data-copy-wallets>
      <div class="sk-row"><span class="sk-line w70"></span></div>
    </div>
    <p class="muted small">Tap "Follow its buys" on a wallet scan, Wallet trades or Money trail report. When that wallet buys a token, the agent runs Check before you buy on it first and tells you the answer, so you never copy a trade blind. Nothing is bought for you.</p>
  </section>

  <section class="panel" aria-labelledby="w-alerts-h">
    <h2 class="panel-title" id="w-alerts-h">Alerts sent</h2>
    <div data-watch-alerts>
      <div class="sk-row"><span class="sk-line w90"></span></div>
    </div>
  </section>
</section>
