<section class="wrap page-head">
  <h1 class="page-title">Words explained</h1>
  <p class="lead">Crypto has a lot of its own words. Here is each one Proofhound uses, in one plain sentence. On any page, a word with a dotted line under it opens the same explanation when you tap it.</p>
  <label class="mega-search page-search"><?= icon('search') ?><span class="sr">Search the words</span><input type="search" data-words-search placeholder="Search: liquidity, honeypot, whale" autocomplete="off" spellcheck="false"></label>
</section>
<section class="wrap words-page">
  <?php foreach (\Proofhound\Glossary::grouped() as $group => $items): ?>
  <section class="words-group" data-words-group>
    <h2 class="words-h"><?= e($group) ?></h2>
    <dl class="words-list">
      <?php foreach ($items as $w): ?>
      <div class="words-item" id="w-<?= e($w[0]) ?>" data-words-item data-text="<?= e(strtolower($w[1] . ' ' . $w[2])) ?>">
        <dt><?= e($w[1]) ?></dt>
        <dd><?= e($w[2]) ?></dd>
      </div>
      <?php endforeach; ?>
    </dl>
  </section>
  <?php endforeach; ?>
  <p class="muted" data-words-none hidden>No word matches. Try a shorter search.</p>
  <p class="words-foot">Still unsure about something? <a href="/chat">Ask in the chat</a> in your own words.</p>
</section>
