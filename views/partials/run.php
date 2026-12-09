<section class="run wrap" id="run" hidden aria-live="polite" aria-busy="false">
  <div class="run-head">
    <div>
      <h2 class="run-title"><span data-run-verb>Checking</span> <span data-run-q></span></h2>
      <p class="run-meta"><span data-run-status>Starting…</span> &middot; <span data-run-clock>0.0 s</span> &middot; <span data-run-calls>0 API calls</span></p>
    </div>
    <div class="run-tools">
      <button type="button" class="btn btn-ghost sm run-fold" data-run-fold aria-expanded="true" aria-controls="run-trace"><span data-run-fold-word>Hide the steps</span><?= icon('chevron-down') ?></button>
      <button type="button" class="btn btn-ghost" data-run-cancel>Stop</button>
    </div>
  </div>
  <ol class="trace" id="run-trace" data-trace></ol>
  <div class="run-choose" data-run-choose hidden></div>
  <div class="run-error" data-run-error hidden role="alert"></div>
</section>
<div class="wrap run-result" id="run-result" hidden></div>
