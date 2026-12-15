<?php
use Proofhound\View;

$base = base_url();
$llm = \Proofhound\Llm::available();
?>
<section class="page-head wrap">
  <h1>A 3-minute tour</h1>
  <p class="lead">Eight steps that show what Proofhound does and why its answers can be trusted. Each step runs live on real CoinGecko and Solana data; the result appears right below the steps.</p>
</section>

<section class="wrap">
  <ol class="tour">
    <li class="tour-step">
      <h2>Check a real token</h2>
      <p>A token check on Jupiter: 21 checks, the mint read on Solana, a 1 SOL buy and sell-back priced on Jupiter.</p>
      <button type="button" class="btn btn-primary" data-run-params='{"kind":"token","q":"JUP"}'><?= icon('search') ?><span>Run it on JUP</span></button>
    </li>
    <li class="tour-step">
      <h2>Tap any evidence tag</h2>
      <p>In the report, tap a tag such as <span class="cite cite-demo">E4</span>. The slip shows the endpoint, the JSON path, the fetch time and a link to the raw response. No number appears without one.</p>
    </li>
    <li class="tour-step">
      <h2>See a risky buy get the answer "Do not buy"</h2>
      <?php if ($risky): ?>
        <p>The scout dropped <strong><?= e($risky['symbol']) ?></strong> <?= e(ago($risky['first_seen'])) ?>. Check a 1 SOL buy of it before you make it, and see why the answer is no.</p>
        <button type="button" class="btn btn-primary" data-run-params='<?= e(json_enc(['kind' => 'guard', 'mint' => $risky['mint'], 'amount' => 1])) ?>'><?= icon('shield-check') ?><span>Check a buy of <?= e($risky['symbol']) ?></span></button>
      <?php else: ?>
        <p>The scout has not dropped a token yet. Open Check before you buy and try a token you are unsure about.</p>
        <a class="btn btn-secondary" href="/guard">Open Check before you buy</a>
      <?php endif; ?>
    </li>
    <li class="tour-step">
      <h2>Compare two tokens</h2>
      <p>BONK against WIF on ten metrics, the safer value marked in every row.</p>
      <button type="button" class="btn btn-secondary" data-run-params='{"kind":"compare","q":"BONK vs WIF"}'><?= icon('activity') ?><span>Compare BONK and WIF</span></button>
    </li>
    <li class="tour-step">
      <h2><?= $llm ? 'Ask an open question' : 'Ask about a report' ?></h2>
      <?php if ($llm): ?>
        <p>The language model picks which tools to call and answers from their tagged facts. The verifier rejects any figure it cannot trace.</p>
        <button type="button" class="btn btn-secondary" data-run-params='{"kind":"ask","q":"Should I buy JUP or BONK with 1 SOL today?"}'><?= icon('search') ?><span>Ask "JUP or BONK with 1 SOL?"</span></button>
      <?php else: ?>
        <p>Every report has an "Ask about this report" box. Answers come only from that report's ledger, with tags.</p>
      <?php endif; ?>
    </li>
    <li class="tour-step">
      <h2>Watch the robots trade</h2>
      <p>The rule robot buys only when the token check, an exact Jupiter quote and every buy rule pass, and sells on fixed sell rules. Each decision, including the tokens it passed on, is a report. Test its rules on any token.</p>
      <div class="btn-row"><a class="btn btn-secondary" href="/trader"><?= icon('trending-up') ?><span>The robots' trades</span></a><button type="button" class="btn btn-ghost" data-run-params='{"kind":"backtest","q":"WIF"}'><?= icon('activity') ?><span>Test the rules on WIF</span></button></div>
    </li>
    <li class="tour-step">
      <h2>See it work on its own</h2>
      <p>New tokens, smart money, hot themes, the stablecoin check, today's summary, token alerts and wallet alerts run on schedules. Every decision is re-priced later, and rule weights calibrate on the results.</p>
      <div class="btn-row"><a class="btn btn-secondary" href="/agent"><?= icon('activity') ?><span>Agent log</span></a><a class="btn btn-secondary" href="/track"><?= icon('trending-up') ?><span>Track record</span></a><a class="btn btn-ghost" href="/scout">Latest new tokens</a></div>
    </li>
    <li class="tour-step">
      <h2>Use it from a wallet or another agent</h2>
      <p>Check before you buy is a Solana Action (Blink) that builds the swap only when the answer is not "Do not buy", selling is a Blink too, other agents get thirty-nine MCP tools or can pay per report over HTTP 402 on Solana, and there is a Telegram bot.</p>
      <code class="mono snippet break">claude mcp add <span class="nowrap">--transport</span> http proofhound <?= preg_replace('#(?<=//)|(?=\.)|(?<=[^/])(?=/[^/])#', '<wbr>', e($base . '/mcp')) ?></code>
      <div class="btn-row"><button type="button" class="btn btn-secondary sm" data-copy="claude mcp add --transport http proofhound <?= e($base) ?>/mcp" data-copy-label="Command copied"><?= icon('copy') ?><span>Copy MCP command</span></button><a class="btn btn-ghost sm" href="/guard"><?= icon('link') ?><span>Blink and API</span></a><a class="btn btn-ghost sm" href="/pay"><?= icon('coins') ?><span>Pay per report</span></a><a class="btn btn-ghost sm" href="<?= e(\Proofhound\Telegram::link()) ?>" target="_blank" rel="noopener"><?= icon('send') ?><span>Telegram bot</span></a></div>
    </li>
  </ol>
</section>

<?php View::inc('partials/run', []); ?>
