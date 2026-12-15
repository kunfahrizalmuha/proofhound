<?php // Live Solana prices, trending pools and CoinGecko insights, filled by app.js from /api/pulse. ?>
<section class="pulse wrap" id="pulse" aria-labelledby="pulse-h">
  <div class="section-head">
    <h2 id="pulse-h">Solana prices now</h2>
    <p class="muted" data-pulse-time>Loading live data...</p>
  </div>
  <div class="kpis" data-pulse-kpis>
    <?php for ($i = 0; $i < 4; $i++): ?><div class="kpi sk"><span class="sk-line w40"></span><span class="sk-line w70 tall"></span></div><?php endfor; ?>
  </div>
  <div class="pulse-grid">
    <div class="panel">
      <h3 class="panel-title">Trending Solana pools, 24h</h3>
      <div class="table-scroll">
        <table class="t t-pools" data-pulse-trending>
          <thead><tr><th scope="col">Token</th><th scope="col" class="num">Price</th><th scope="col" class="num">24h</th><th scope="col" class="num hide-sm">Liquidity</th><th scope="col" class="num hide-sm">Volume</th><th scope="col"><span class="sr">Action</span></th></tr></thead>
          <tbody>
            <?php for ($i = 0; $i < 6; $i++): ?><tr class="sk-row"><td><span class="sk-line w70"></span></td><td><span class="sk-line"></span></td><td><span class="sk-line"></span></td><td class="hide-sm"><span class="sk-line"></span></td><td class="hide-sm"><span class="sk-line"></span></td><td></td></tr><?php endfor; ?>
          </tbody>
        </table>
      </div>
      <?= cg_credit() ?>
    </div>
    <div class="panel">
      <h3 class="panel-title">CoinGecko insights</h3>
      <ul class="insights" data-pulse-insights>
        <?php for ($i = 0; $i < 4; $i++): ?><li class="sk-row"><span class="sk-line w90"></span><span class="sk-line w60"></span></li><?php endfor; ?>
      </ul>
      <?= cg_credit() ?>
    </div>
  </div>
  <p class="pulse-error" data-pulse-error hidden role="alert"></p>
</section>
