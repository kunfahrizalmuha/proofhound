<section class="page-head wrap error-page">
  <p class="error-code"><?= (int) $code ?></p>
  <h1><?= $code === 404 ? 'Page not found' : 'Something went wrong' ?></h1>
  <p class="lead"><?= e($message) ?></p>
  <div class="btn-row"><a class="btn btn-primary" href="/"><?= icon('search') ?><span>Check a token</span></a><a class="btn btn-ghost" href="/receipts">Check a receipt</a></div>
</section>
