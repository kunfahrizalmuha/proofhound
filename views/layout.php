<?php
use Proofhound\Agent;
use Proofhound\View;

$theme = View::theme();
$base = base_url();
$canonical = $base . $meta['path'];
$ogImage = $base . '/assets/img/og.png';
$tick = false;
try {
    $tick = Agent::cronDue();
} catch (\Throwable $e) {
    $tick = false;
}
$jsonld = [
    '@context' => 'https://schema.org',
    '@type' => 'WebApplication',
    'name' => 'Proofhound',
    'url' => $base . '/',
    'applicationCategory' => 'FinanceApplication',
    'operatingSystem' => 'Any',
    'description' => 'An agent that checks Solana tokens and wallets before you buy. Every figure links to the CoinGecko or Solana response it came from.',
    'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
];
?><!DOCTYPE html>
<html lang="en" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($meta['title']) ?></title>
<meta name="description" content="<?= e($meta['description']) ?>">
<link rel="canonical" href="<?= e($canonical) ?>">
<?php if ($meta['noindex']): ?><meta name="robots" content="noindex"><?php endif; ?>
<meta name="theme-color" content="<?= $theme === 'light' ? '#f8fbf9' : '#0a100d' ?>">
<meta name="color-scheme" content="dark light">
<meta property="og:type" content="<?= e($meta['type']) ?>">
<meta property="og:site_name" content="Proofhound">
<meta property="og:title" content="<?= e($meta['title']) ?>">
<meta property="og:description" content="<?= e($meta['description']) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($ogImage) ?>">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($meta['title']) ?>">
<meta name="twitter:description" content="<?= e($meta['description']) ?>">
<meta name="twitter:image" content="<?= e($ogImage) ?>">
<link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<link rel="manifest" href="/manifest.webmanifest">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Proofhound">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="preload" href="/assets/fonts/archivo-var-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<script type="application/ld+json"><?= json_script($jsonld) ?></script>
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
<?php if ($page === 'account' || $page === 'chat'): ?><script src="<?= e(asset('js/account.js')) ?>" defer></script><?php endif; ?>
<?php if ($page === 'chat'): ?><link rel="stylesheet" href="<?= e(asset('css/chat.css')) ?>"><script src="<?= e(asset('js/chat.js')) ?>" defer></script><?php endif; ?>
</head>
<body data-page="<?= e($page) ?>"<?= $tick ? ' data-tick="1"' : '' ?>>
<a class="skip" href="#main">Skip to content</a>
<?php include PH_ROOT . '/views/partials/icons.php'; ?>
<div class="progress" aria-hidden="true"><span></span></div>
<header class="top">
  <div class="wrap top-in">
    <a class="brand" href="/" aria-label="Proofhound home">
      <svg class="mark" aria-hidden="true" focusable="false"><use href="#i-tag"/></svg>
      <span class="brand-word">Proofhound</span>
    </a>
    <nav class="nav" aria-label="Main">
      <a href="/"<?= nav_current($page, 'home') . nav_current($page, 'report') ?>>Check a token</a>
      <a href="/chat"<?= nav_current($page, 'chat') ?>>Chat</a>
      <a href="/trader"<?= nav_current($page, 'trader') ?>>Robots</a>
      <a href="/guard"<?= nav_current($page, 'guard') . nav_current($page, 'exit') ?>>Check a buy</a>
      <a href="/scout"<?= nav_current($page, 'scout') ?>>New tokens</a>
      <a href="/watch"<?= nav_current($page, 'watch') ?>>Alerts</a>
      <a href="/wallet"<?= nav_current($page, 'wallet') ?>>Wallet scan</a>
      <a href="/smart"<?= nav_current($page, 'smart') ?>>Smart money</a>
      <a href="/skills"<?= nav_current($page, 'skills') ?>>All agents</a>
    </nav>
    <div class="top-tools">
      <a class="top-link" href="/track"<?= nav_current($page, 'track') ?>>Track record</a>
      <a class="top-link" href="/agent"<?= nav_current($page, 'agent') ?>>Agent log</a>
      <a class="top-link" href="/method"<?= nav_current($page, 'method') ?>>Method</a>
      <a class="acct-pill" href="/account" data-acct-pill data-mode="demo"<?= nav_current($page, 'account') ?> aria-label="Your account"><span class="acct-dot" aria-hidden="true"></span><span class="acct-mode" data-acct-mode>Practice</span><span class="acct-bal" data-acct-bal>Start</span></a>
      <button type="button" class="icon-btn theme-toggle" aria-label="<?= $theme === 'light' ? 'Switch to dark theme' : 'Switch to light theme' ?>">
        <?= icon($theme === 'light' ? 'moon' : 'sun') ?>
      </button>
    </div>
  </div>
</header>
<main id="main" tabindex="-1">
<?php $gslug = isset($meta['guide']) ? $meta['guide'] : \Proofhound\Catalog::slugForPage($page); $gentry = $gslug && empty($meta['guide_self']) ? \Proofhound\Catalog::get($gslug) : null; ?>
<?php if ($gentry): ?><div class="wrap guide-bar"><a href="/skills/<?= e($gentry['slug']) ?>"><?= icon('book-open') ?><span>How to use <?= e($gentry['label']) ?></span></a><a href="/skills">Every agent</a></div><?php endif; ?>
<?= $content ?>
</main>
<footer class="foot">
  <div class="wrap foot-in">
    <div class="foot-brand">
      <p class="foot-name"><svg class="mark" aria-hidden="true" focusable="false"><use href="#i-tag"/></svg> Proofhound</p>
      <p class="muted">An agent that checks Solana tokens and wallets and cites the source of every figure it writes. Research, not financial advice.</p>
    </div>
    <div class="foot-links">
      <a href="/method">Method</a>
      <a href="/receipts">Check a receipt</a>
      <a href="/trader">Robots</a>
      <a href="/account">Practice account and wallet</a>
      <a href="/skills">All agents</a>
      <a href="<?= e(\Proofhound\Telegram::link()) ?>" target="_blank" rel="noopener">Telegram bot</a>
      <a href="/smart">Smart money</a>
      <a href="/eval">Honesty test</a>
      <a href="/?kind=narrative">Hot themes</a>
      <a href="/?kind=depeg">Stablecoin check</a>
      <a href="/pay">Pay per report (x402)</a>
      <a href="/agent">Agent log</a>
      <a href="/track">Track record</a>
      <a href="/tour">Take the tour</a>
      <a href="/guard">Check a buy: API, Blink and MCP</a>
      <a href="/api/health">Status</a>
    </div>
    <div class="foot-credit">
      <p>Market and onchain data by <a href="https://www.coingecko.com/en/api" rel="noopener" target="_blank">CoinGecko API</a>. Mint checks on <a href="https://solana.com" rel="noopener" target="_blank">Solana</a>. Trade quotes by <a href="https://jup.ag" rel="noopener" target="_blank">Jupiter</a>.</p>
    </div>
  </div>
</footer>
<nav class="tabbar" aria-label="Main">
  <a href="/"<?= nav_current($page, 'home') . nav_current($page, 'report') ?>><?= icon('search') ?><span>Is it safe?</span></a>
  <a href="/trader"<?= nav_current($page, 'trader') ?>><?= icon('trending-up') ?><span>Robots</span></a>
  <a href="/guard"<?= nav_current($page, 'guard') . nav_current($page, 'exit') ?>><?= icon('shield-check') ?><span>Check a buy</span></a>
  <a href="/chat"<?= nav_current($page, 'chat') ?>><?= icon('sparkles') ?><span>Chat</span></a>
  <a href="/watch"<?= nav_current($page, 'watch') ?>><?= icon('eye') ?><span>Alerts</span></a>
</nav>
<div class="toast" role="status" aria-live="polite"></div>
<div class="slip-backdrop" hidden></div>
<div class="slip" role="dialog" aria-modal="false" aria-labelledby="slip-title" hidden>
  <div class="slip-head">
    <p class="slip-id" id="slip-title"></p>
    <button type="button" class="icon-btn slip-close" aria-label="Close evidence"><?= icon('x') ?></button>
  </div>
  <div class="slip-body"></div>
</div>
</body>
</html>
