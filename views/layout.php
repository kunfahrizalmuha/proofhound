<?php
use Proofhound\Agent;
use Proofhound\View;

$theme = View::theme();
$research = View::research();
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
<html lang="en" data-theme="<?= e($theme) ?>" data-research="<?= e($research === 'off' ? 'off' : 'on') ?>"<?= $research === null ? ' data-research-new' : '' ?>>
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
<script type="application/json" id="ph-words"><?= json_script(\Proofhound\Glossary::forPage()) ?></script>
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
      <a href="/market"<?= nav_current($page, 'market') ?>>Market</a>
      <a href="/trader"<?= nav_current($page, 'trader') ?>>Robots</a>
      <a href="/guard"<?= nav_current($page, 'guard') . nav_current($page, 'exit') ?>>Check a buy</a>
      <a href="/watch"<?= nav_current($page, 'watch') ?>>Alerts</a>
      <a href="/wallet"<?= nav_current($page, 'wallet') ?>>Wallet scan</a>
    </nav>
    <div class="top-tools">
      <button type="button" class="menu-btn" data-mega-open aria-haspopup="dialog" aria-controls="mega"><?= icon('list-ordered') ?><span>Menu</span></button>
      <button type="button" class="rm-toggle" data-research-toggle role="switch" aria-checked="<?= $research === 'off' ? 'false' : 'true' ?>" title="Research mode shows the source of every number. Turn it off for a simple view."><span class="rm-word">Research</span><span class="rm-switch" aria-hidden="true"><span class="rm-knob"></span></span></button>
      <a class="acct-pill" href="/account" data-acct-pill data-mode="demo"<?= nav_current($page, 'account') ?> aria-label="Your account: practice with pretend money, or your own wallet"><?= icon('wallet', 'acct-ico') ?><span class="acct-dot" aria-hidden="true"></span><span class="acct-mode" data-acct-mode>Practice account</span><span class="acct-bal" data-acct-bal></span></a>
      <button type="button" class="icon-btn theme-toggle" data-theme-toggle aria-label="<?= $theme === 'light' ? 'Switch to dark theme' : 'Switch to light theme' ?>">
        <?= icon($theme === 'light' ? 'moon' : 'sun') ?>
      </button>
    </div>
  </div>
</header>
<main id="main" tabindex="-1">
<?php $gslug = isset($meta['guide']) ? $meta['guide'] : \Proofhound\Catalog::slugForPage($page); $gentry = $gslug && empty($meta['guide_self']) ? \Proofhound\Catalog::get($gslug) : null; ?>
<?php if ($gentry): ?><div class="wrap guide-bar"><a href="/skills/<?= e($gentry['slug']) ?>"><?= icon('book-open') ?><span>How to use <?= e($gentry['label']) ?></span></a><a href="/menu">All features</a></div><?php endif; ?>
<?= $content ?>
</main>
<footer class="foot">
  <div class="wrap foot-in">
    <div class="foot-brand">
      <p class="foot-name"><svg class="mark" aria-hidden="true" focusable="false"><use href="#i-tag"/></svg> Proofhound</p>
      <p class="muted">An agent that checks Solana tokens and wallets and cites the source of every figure it writes. Research, not financial advice.</p>
    </div>
    <nav class="foot-links" aria-label="Site">
      <div class="foot-col">
        <p class="foot-h">Start here</p>
        <a href="/tour">Take the 3-minute tour</a>
        <a href="/menu">All features</a>
        <a href="/words">Words explained</a>
        <a href="<?= e(\Proofhound\Telegram::link()) ?>" target="_blank" rel="noopener">Telegram bot</a>
      </div>
      <div class="foot-col">
        <p class="foot-h">Use it</p>
        <a href="/">Check a token</a>
        <a href="/guard">Check a buy</a>
        <a href="/account">Practice account and wallet</a>
        <a href="/watch">Alerts</a>
        <a href="/market">Market now</a>
      </div>
      <div class="foot-col">
        <p class="foot-h">Trust it</p>
        <a href="/method">How it works</a>
        <a href="/receipts">Check a receipt</a>
        <a href="/track">Track record</a>
        <a href="/eval">Honesty test</a>
        <a href="/reports">Every report</a>
      </div>
      <div class="foot-col">
        <p class="foot-h">For developers</p>
        <a href="/skills">Agents A to Z</a>
        <a href="/agent">Agent log</a>
        <a href="/pay">Pay per report (x402)</a>
        <a href="/oracle">Signed prices</a>
        <a href="/api/health">Status</a>
      </div>
    </nav>
    <div class="foot-credit">
      <p>Market and onchain data by <a href="https://www.coingecko.com/en/api" rel="noopener" target="_blank">CoinGecko API</a>. Mint checks on <a href="https://solana.com" rel="noopener" target="_blank">Solana</a>. Trade quotes by <a href="https://jup.ag" rel="noopener" target="_blank">Jupiter</a>.</p>
    </div>
  </div>
</footer>
<nav class="tabbar" aria-label="Main">
  <a href="/"<?= nav_current($page, 'home') . nav_current($page, 'report') ?>><?= icon('search') ?><span>Is it safe?</span></a>
  <button type="button" data-mega-open aria-haspopup="dialog" aria-controls="mega"><?= icon('list-ordered') ?><span>Menu</span></button>
  <a href="/guard"<?= nav_current($page, 'guard') . nav_current($page, 'exit') ?>><?= icon('shield-check') ?><span>Check a buy</span></a>
  <a href="/chat"<?= nav_current($page, 'chat') ?>><?= icon('sparkles') ?><span>Chat</span></a>
  <a href="/watch"<?= nav_current($page, 'watch') ?>><?= icon('eye') ?><span>Alerts</span></a>
</nav>
<div class="mega" id="mega" data-mega role="dialog" aria-modal="true" aria-labelledby="mega-title" hidden>
  <div class="mega-in">
    <div class="mega-head">
      <h2 id="mega-title">Everything Proofhound can do</h2>
      <button type="button" class="icon-btn" data-mega-close aria-label="Close the menu"><?= icon('x') ?></button>
    </div>
    <div class="mega-tools">
      <label class="mega-search"><?= icon('search') ?><span class="sr">Search the features</span><input type="search" data-mega-search placeholder="Search: chart, wallet, alert, robot" autocomplete="off" spellcheck="false"></label>
      <button type="button" class="rm-toggle rm-toggle-wide" data-research-toggle role="switch" aria-checked="<?= $research === 'off' ? 'false' : 'true' ?>"><span class="rm-word">Research mode</span><span class="rm-switch" aria-hidden="true"><span class="rm-knob"></span></span></button>
      <button type="button" class="link-btn small" data-research-info>What is Research mode?</button>
    </div>
    <div class="mega-quick">
      <a class="chip" href="/words">Words explained</a><a class="chip" href="/">Check a token</a><a class="chip" href="/chat">Chat</a><a class="chip" href="/guard">Check a buy</a><a class="chip" href="/wallet">Scan a wallet</a><a class="chip" href="/watch">Alerts</a><a class="chip" href="/trader">Robots</a><a class="chip" href="/account">Practice account</a><a class="chip" href="/market">Market now</a><a class="chip" href="/reports">Reports</a><a class="chip" href="/auto">Running on its own</a><a class="chip" href="/track">Track record</a><a class="chip" href="/agent">Agent log</a><a class="chip" href="/method">Method</a><a class="chip" href="/tour">Take the tour</a>
    </div>
    <?php $featId = 'mega'; include PH_ROOT . '/views/partials/features.php'; ?>
    <p class="mega-foot"><a class="link-arrow" href="/menu">Open this list as a page <?= icon('arrow-up-right') ?></a><button type="button" class="btn btn-ghost sm mega-theme" data-theme-toggle><?= icon('sun') ?><span>Light or dark theme</span></button></p>
  </div>
</div>
<dialog class="rm-dialog" data-research-dialog aria-labelledby="rm-title">
  <form method="dialog" class="rm-in">
    <div class="rm-head">
      <h2 id="rm-title" tabindex="-1" autofocus>How do you want to read Proofhound?</h2>
      <button type="submit" class="icon-btn rm-close" value="close" aria-label="Close and use the simple view"><?= icon('x') ?></button>
    </div>
    <p class="rm-lead">Same checks, same data. Pick how much you want to see. You can switch any time with the Research switch at the top.</p>
    <div class="rm-choices">
      <button type="submit" class="rm-card" value="off" data-research-pick="off">
        <img src="<?= e(asset('img/research-off.gif')) ?>" alt="Simple view of a token check: the verdict and the warning signs in plain words, with no source tags" width="480" height="300" decoding="async">
        <span class="rm-name">Simple<span class="rm-tag">Research off</span></span>
        <span class="rm-desc">The answer in plain words: is it safe, what failed, what to watch. No tags, no tables of sources.</span>
        <span class="btn btn-secondary rm-go">Use Simple</span>
      </button>
      <button type="submit" class="rm-card" value="on" data-research-pick="on">
        <img src="<?= e(asset('img/research-on.gif')) ?>" alt="Research view of a token check: every number carries a tag that opens the API call it came from" width="480" height="300" decoding="async">
        <span class="rm-name">Research<span class="rm-tag">Research on</span></span>
        <span class="rm-desc">Everything in Simple, plus a tag on every number that opens its source, the evidence ledger and the raw data.</span>
        <span class="btn btn-primary rm-go">Use Research</span>
      </button>
    </div>
  </form>
</dialog>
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
