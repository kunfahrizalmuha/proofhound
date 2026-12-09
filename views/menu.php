<section class="wrap page-head">
  <h1 class="page-title">Everything Proofhound can do</h1>
  <p class="lead">Every feature, grouped by what you want to do. Each one has its own page that says what it does and lets you run it.</p>
  <label class="mega-search page-search"><?= icon('search') ?><span class="sr">Search the features</span><input type="search" data-feat-search placeholder="Search: chart, wallet, alert, robot" autocomplete="off" spellcheck="false"></label>
</section>
<section class="wrap menu-page" data-feat-scope>
  <?php $featId = 'menu'; include PH_ROOT . '/views/partials/features.php'; ?>
</section>
