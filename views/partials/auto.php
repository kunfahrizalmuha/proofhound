<?php // What the agent does with nobody watching. Needs $auto and $stats. ?>
    <section class="auto" aria-labelledby="auto-h">
      <h2 class="auto-title sr" id="auto-h">What runs on its own</h2>
      <ul class="auto-list">
        <li>
          <?= icon('trending-up') ?>
          <span><strong>Rule robot</strong>, <?= $auto['trader']['mode'] === 'live' ? 'live on Solana' : 'practice trading at real Jupiter quotes' ?>, every <?= (int) env('TRADER_INTERVAL_MIN', 15) ?> minutes: <?= $auto['trader']['equity'] !== null ? e(rtrim(rtrim(number_format($auto['trader']['equity'], 3, '.', ','), '0'), '.')) . ' SOL equity, ' : '' ?><?= (int) $auto['trader']['open'] ?> open, <?= (int) $auto['trader']['closed'] ?> closed. <a href="/trader">See its trades</a>.</span>
        </li>
        <?php if ($auto['ai']): ?>
        <li>
          <?= icon('sparkles') ?>
          <span><strong>AI robot</strong>, an AI model with CoinGecko tools, every <?= (int) env('AI_TRADER_INTERVAL_MIN', 60) ?> minutes on its own practice book: <?= $auto['ai']['equity'] !== null ? e(rtrim(rtrim(number_format($auto['ai']['equity'], 3, '.', ','), '0'), '.')) . ' SOL equity, ' : '' ?><?= (int) $auto['ai']['open'] ?> open. Every reason it gives is checked figure by figure and every buy must pass the buy rules. <a href="/trader?book=ai">See its decisions</a>.</span>
        </li>
        <?php endif; ?>
        <li>
          <?= icon('users') ?>
          <span><strong>Smart money</strong>: <?= (int) $auto['smart'] ?> wallet<?= $auto['smart'] === 1 ? '' : 's' ?> vetted with CoinGecko PnL and followed hourly. <a href="/smart">Signals</a>.</span>
        </li>
        <li>
          <?= icon('flame') ?>
          <span><strong>Hot themes</strong> every <?= (int) round(env('NARRATIVE_INTERVAL_MIN', 180) / 60) ?> hours and a <strong>stablecoin check</strong> of stablecoins and staking tokens every <?= (int) round(env('DEPEG_INTERVAL_MIN', 120) / 60) ?> hours<?= $auto['peg'] ? ': <a href="/r/' . e($auto['peg']['id']) . '">' . e($auto['peg']['summary']) . '</a>' : '' ?>.</span>
        </li>
        <li>
          <?= icon('radar') ?>
          <span><strong>New tokens, checked</strong> every <?= (int) $auto['scout_every'] ?> minutes.
          <?php if ($auto['scout']): ?>Last run <a href="/r/<?= e($auto['scout']['id']) ?>"><?= e(ago($auto['scout']['created_at'])) ?></a>, <?= (int) $auto['scout']['grounded'] ?> of <?= (int) $auto['scout']['figures'] ?> figures traced.<?php else: ?>First run pending.<?php endif; ?></span>
        </li>
        <li>
          <?= icon('eye') ?>
          <span><strong>Alerts</strong> every <?= (int) $auto['watch_every'] ?> minutes: <?= (int) $auto['watching'] ?> token<?= $auto['watching'] === 1 ? '' : 's' ?> watched, <?= (int) $auto['alerts24'] ?> alert<?= $auto['alerts24'] === 1 ? '' : 's' ?> in 24h<?= $auto['last_watch'] ? ', last check ' . e(ago($auto['last_watch'])) : '' ?>.</span>
        </li>
        <li>
          <?= icon('trending-up') ?>
          <span><strong>Track record</strong>: <?= number_format($auto['tracked']['n']) ?> decisions logged, each re-priced 1h, 24h and 7d later; <?= number_format($auto['tracked']['h1']) ?> have their 1h result. <a href="/track">See how they held up</a>.</span>
        </li>
        <li>
          <?= icon('activity') ?>
          <span><strong>Real-time stream</strong>: <?= $auto['stream'] ? 'live on the CoinGecko WebSocket for ' . (int) $auto['stream']['mints'] . ' watched tokens' : 'off; alerts fall back to checks every ' . (int) $auto['watch_every'] . ' minutes' ?>.</span>
        </li>
        <li>
          <?= icon('file-text') ?>
          <span><strong>Today's summary</strong> every <?= (int) round($auto['brief_every'] / 60) ?> hours.<?php if ($auto['brief']): ?> Latest <a href="/r/<?= e($auto['brief']['id']) ?>"><?= e(ago($auto['brief']['created_at'])) ?></a>.<?php endif; ?></span>
        </li>
        <li>
          <?= icon('wallet') ?>
          <span><strong>Wallet alerts</strong> every <?= (int) $auto['wallet_every'] ?> minutes: <?= (int) $auto['wallets'] ?> wallet<?= $auto['wallets'] === 1 ? '' : 's' ?> checked against their safety rules.</span>
        </li>
        <li>
          <?= icon('receipt') ?>
          <span><strong>Receipts</strong>: <?= (int) $stats['anchored'] ?> report<?= $stats['anchored'] === 1 ? '' : 's' ?> signed on Solana by the agent's own key. <a href="/receipts">Check one</a>.</span>
        </li>
      </ul>
      <a class="link-arrow auto-link" href="/agent">See everything the agent did <?= icon('arrow-up-right') ?></a>
    </section>
