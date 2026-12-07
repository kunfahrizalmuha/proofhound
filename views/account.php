<?php
$picks = ['BONK', 'JUP', 'WIF', 'PENGU', 'USDC', 'SOL'];
?>
<section class="page-head wrap">
  <h1>Your account</h1>
  <nav class="seg" aria-label="Account mode" data-mode-switch>
    <a href="#demo" data-mode="demo"><?= icon('flask-conical') ?><span>Practice account</span></a>
    <a href="#mainnet" data-mode="mainnet"><?= icon('zap') ?><span>Your own wallet</span></a>
  </nav>
  <p class="lead" data-lead="demo">Practice with pretend SOL and USDC. Prices, Jupiter quotes and every check are real; swaps settle here as a dry run, so nothing is signed or sent and no devnet is involved.</p>
  <p class="lead" data-lead="mainnet" hidden>Use your own wallet on Solana mainnet. Connect Phantom, Solflare or Backpack, or create a wallet in this browser. Proofhound builds and checks each transaction; your wallet signs it, and your key never reaches the server.</p>
</section>

<section class="wrap acct" data-account aria-live="polite">
  <div class="acct-loading" data-acct-loading><span class="spinner" aria-hidden="true"></span><span>Loading your account&hellip;</span></div>

  <!-- Practice account -->
  <div data-pane="demo" hidden>
    <div class="acct-card acct-start" data-demo-empty hidden>
      <h2>Start a practice account</h2>
      <p>You get <strong data-start-sol>10 SOL</strong> and <strong data-start-usdc>1,000 USDC</strong> of pretend money, and can add more any time. Every swap uses a real Jupiter quote and the same token check as a real trade.</p>
      <button type="button" class="btn btn-primary" data-demo-open><?= icon('play') ?><span>Start practice account</span></button>
      <p class="form-msg" data-demo-msg></p>
    </div>

    <div data-demo-main hidden>
      <div class="kpis kpis-4">
        <div class="kpi"><p class="kpi-label">Total value</p><p class="kpi-value" data-k="total">n/a</p><p class="muted small" data-k="total-sol"></p></div>
        <div class="kpi"><p class="kpi-label">Unrealized result</p><p class="kpi-value" data-k="pnl">n/a</p><p class="muted small">Against what you put in</p></div>
        <div class="kpi"><p class="kpi-label">Positions</p><p class="kpi-value" data-k="n">0</p><p class="muted small" data-k="largest"></p></div>
        <div class="kpi"><p class="kpi-label">Pretend money added</p><p class="kpi-value" data-k="funded">0 SOL</p><p class="muted small" data-k="funded-usdc"></p></div>
      </div>
      <div class="btn-row acct-fund">
        <button type="button" class="btn btn-secondary sm" data-fund="SOL" data-amount="5"><?= icon('plus') ?><span>5 pretend SOL</span></button>
        <button type="button" class="btn btn-secondary sm" data-fund="USDC" data-amount="500"><?= icon('plus') ?><span>500 pretend USDC</span></button>
        <button type="button" class="btn btn-ghost sm" data-coach><?= icon('sparkles') ?><span>Coach my portfolio</span></button>
        <button type="button" class="btn btn-ghost sm" data-demo-reset><?= icon('refresh-cw') ?><span>Reset</span></button>
      </div>
      <p class="form-msg" data-fund-msg></p>

      <div class="acct-grid">
        <section class="acct-card" aria-labelledby="h-hold">
          <h2 id="h-hold">Holdings</h2>
          <div class="table-scroll"><table class="t"><thead><tr><th scope="col">Token</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Value</th><th scope="col" class="num hide-sm">24h</th><th scope="col" class="num">Result</th><th scope="col"><span class="sr">Actions</span></th></tr></thead><tbody data-holdings></tbody></table></div>
        </section>

        <section class="acct-card" aria-labelledby="h-swap-demo">
          <h2 id="h-swap-demo">Swap</h2>
          <form class="swap-form" data-swap-form="demo" novalidate>
            <div class="swap-row">
              <label for="sd-in">You pay</label>
              <div class="swap-in"><input id="sd-amt" name="amount" type="text" inputmode="decimal" autocomplete="off" placeholder="1" required aria-label="Amount"><select id="sd-in" name="in" data-from-select aria-label="Token you pay"></select></div>
              <button type="button" class="link-btn small" data-max>Use max</button>
            </div>
            <div class="swap-row">
              <label for="sd-out">You get</label>
              <input id="sd-out" name="out" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" placeholder="BONK or a mint address" required list="sd-picks">
              <datalist id="sd-picks"><?php foreach ($picks as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?></datalist>
              <div class="chips chips-sm"><?php foreach ($picks as $p): ?><button type="button" class="chip" data-pick="<?= e($p) ?>"><?= e($p) ?></button><?php endforeach; ?></div>
            </div>
            <button type="submit" class="btn btn-primary"><?= icon('repeat') ?><span>Check and swap</span></button>
            <p class="form-msg" data-swap-msg></p>
          </form>
          <p class="muted small">Each swap is a report: CoinGecko prices, the Jupiter quote, a token check on the token you buy, and the decision.</p>
        </section>
      </div>

      <section class="acct-card" aria-labelledby="h-auto">
        <h2 id="h-auto">Autopilot</h2>
        <p class="muted">A robot that trades this practice account for you, inside the limits you set. It reads CoinGecko through tools, writes a reason for every trade, and every figure is checked against the evidence. Every buy goes through the same checked swap, and a token rated High or Critical is never bought.</p>
        <form class="auto-form" data-auto-form>
          <label class="switch"><input type="checkbox" name="on" data-auto-on><span>Autopilot on</span></label>
          <div class="auto-grid">
            <label>Max per trade (SOL)<input name="max_trade_sol" type="number" min="0.05" max="5" step="0.05" value="1"></label>
            <label>Max positions<input name="max_positions" type="number" min="1" max="8" step="1" value="4"></label>
            <label>Risk allowed<select name="risk"><option value="Low">Low only</option><option value="Moderate" selected>Low and Moderate</option></select></label>
            <label>Loss limit (%)<input name="stop_loss" type="number" min="3" max="50" step="1" value="15"></label>
            <label>Profit target (%)<input name="take_profit" type="number" min="5" max="300" step="5" value="40"></label>
            <label>Runs every<select name="every"><option value="30">30 minutes</option><option value="60" selected>hour</option><option value="120">2 hours</option><option value="240">4 hours</option><option value="1440">day</option></select></label>
          </div>
          <div class="btn-row">
            <button type="submit" class="btn btn-secondary"><?= icon('check') ?><span>Save limits</span></button>
            <button type="button" class="btn btn-ghost" data-auto-run><?= icon('sparkles') ?><span>Run it now</span></button>
          </div>
          <p class="form-msg" data-auto-msg></p>
        </form>
        <ul class="auto-runs" data-auto-runs></ul>
      </section>

      <section class="acct-card" aria-labelledby="h-ask">
        <h2 id="h-ask">Ask a question</h2>
        <p class="muted">Tell it what to do in plain English. It can research, compare, check the market mood and futures bets, read the news, and act on this practice account: "swap 0.5 SOL to JUP if it passes the token check", "what is my riskiest holding?", "set an alert if BONK drops 10%".</p>
        <form class="inline-form" action="/" method="get" data-agent-ask>
          <label class="sr" for="acct-q">Your instruction</label>
          <input id="acct-q" name="q" type="text" maxlength="300" required autocomplete="off" placeholder="Swap 0.5 SOL to JUP if it is Low risk">
          <input type="hidden" name="acct" value="1">
          <button type="submit" class="btn btn-secondary"><?= icon('send') ?><span>Ask</span></button>
        </form>
      </section>

      <section class="acct-card" aria-labelledby="h-hist">
        <h2 id="h-hist">History</h2>
        <div class="table-scroll"><table class="t"><thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col" class="hide-sm">By</th><th scope="col"><span class="sr">Report</span></th></tr></thead><tbody data-history></tbody></table></div>
      </section>
    </div>
  </div>

  <!-- Mainnet -->
  <div data-pane="mainnet" hidden>
    <section class="acct-card" aria-labelledby="h-wallet">
      <h2 id="h-wallet">Wallet</h2>
      <div data-wallet-none>
        <p class="muted">Connect a wallet you already use, or create one in this browser.</p>
        <div class="btn-row" data-wallet-list></div>
        <div class="btn-row">
          <button type="button" class="btn btn-secondary" data-wallet-create><?= icon('plus') ?><span>Create a new wallet</span></button>
          <button type="button" class="btn btn-ghost" data-wallet-import><?= icon('download') ?><span>Import a key</span></button>
        </div>
      </div>
      <div data-wallet-some hidden>
        <p class="wallet-line"><span class="pill" data-wallet-kind></span> <code data-wallet-addr></code> <button type="button" class="link-btn small" data-wallet-copy>Copy</button> <a class="small" data-wallet-explorer target="_blank" rel="noopener">Explorer</a></p>
        <div class="btn-row">
          <button type="button" class="btn btn-ghost sm" data-wallet-refresh><?= icon('refresh-cw') ?><span>Refresh</span></button>
          <button type="button" class="btn btn-ghost sm" data-wallet-export hidden><?= icon('key') ?><span>Back up the key</span></button>
          <button type="button" class="btn btn-ghost sm" data-wallet-forget><?= icon('log-out') ?><span>Disconnect</span></button>
        </div>
        <p class="note-warn small" data-wallet-localnote hidden>This wallet's key is encrypted with your passcode and stored only in this browser. Back it up now; if you clear the browser or forget the passcode, it is gone. Keep only small amounts here.</p>
      </div>
      <div class="key-panel" data-key-panel hidden>
        <form data-key-form>
          <p class="key-title" data-key-title></p>
          <label data-key-secret-wrap hidden>Secret key (base58, or the JSON array from the Solana CLI)<textarea name="secret" rows="3" spellcheck="false" autocomplete="off"></textarea></label>
          <label>Passcode, at least 8 characters<input name="pass" type="password" minlength="8" autocomplete="new-password" required></label>
          <div class="btn-row"><button type="submit" class="btn btn-primary" data-key-go>Continue</button><button type="button" class="btn btn-ghost" data-key-cancel>Cancel</button></div>
          <p class="form-msg" data-key-msg></p>
          <div class="key-reveal" data-key-reveal hidden><p class="small">Your secret key. Anyone who sees it controls the wallet.</p><code data-key-secret></code><button type="button" class="link-btn small" data-key-copy>Copy</button></div>
        </form>
      </div>
      <p class="form-msg" data-wallet-msg></p>
    </section>

    <div class="acct-grid" data-mainnet-main hidden>
      <section class="acct-card" aria-labelledby="h-mhold">
        <h2 id="h-mhold">Holdings</h2>
        <p class="muted small" data-m-total></p>
        <div class="table-scroll"><table class="t"><thead><tr><th scope="col">Token</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Value</th><th scope="col" class="num hide-sm">24h</th></tr></thead><tbody data-m-holdings></tbody></table></div>
        <?= cg_credit() ?>
      </section>
      <section class="acct-card" aria-labelledby="h-swap-main">
        <h2 id="h-swap-main">Swap on mainnet</h2>
        <form class="swap-form" data-swap-form="mainnet" novalidate>
          <div class="swap-row">
            <label for="sm-amt">You pay</label>
            <div class="swap-in"><input id="sm-amt" name="amount" type="text" inputmode="decimal" autocomplete="off" placeholder="0.1" required aria-label="Amount"><input id="sm-in" name="in" type="text" value="SOL" autocomplete="off" aria-label="Token you pay"></div>
          </div>
          <div class="swap-row">
            <label for="sm-out">You get</label>
            <input id="sm-out" name="out" type="text" autocomplete="off" spellcheck="false" placeholder="BONK or a mint address" required list="sd-picks">
          </div>
          <button type="submit" class="btn btn-primary"><?= icon('shield-check') ?><span>Check and build</span></button>
          <p class="form-msg" data-swap-msg></p>
          <div class="btn-row" data-sign-row hidden><button type="button" class="btn btn-primary" data-sign><?= icon('zap') ?><span>Sign and send</span></button></div>
        </form>
        <p class="muted small">The same checks as a practice swap. Nothing is sent until you sign; a swap that fails its checks is never built.</p>
      </section>
    </div>
  </div>
</section>
