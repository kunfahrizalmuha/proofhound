<?php
use Proofhound\Oracle;

$signer = isset($signer) ? $signer : null;
?>
<section class="page-head wrap">
  <p class="audience"><?= icon('book-open') ?><span>For developers and other AI agents</span></p>
  <h1>Signed prices for agents</h1>
  <p class="lead">Ask Proofhound for a CoinGecko price and get it back signed by the agent's key. Another agent, a bot or a Solana program can then check that the price came from Proofhound, from which CoinGecko endpoint, and when, without trusting the connection it arrived on.</p>
</section>

<div class="wrap method">
  <nav class="toc" aria-label="On this page">
    <a href="#get">Get a signed price</a>
    <a href="#check">Check it</a>
    <a href="#onchain">Check it on Solana</a>
    <a href="#limits">What it is not</a>
  </nav>

  <div class="method-body prose">
    <h2 id="get">Get a signed price</h2>
    <p>For a Solana token, pass its address. For any coin CoinGecko lists, pass its CoinGecko ID or its ticker.</p>
    <pre><code>GET /api/oracle?mint=JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN
GET /api/oracle?coin=solana</code></pre>
    <p>Try it: <a href="/api/oracle?coin=solana">/api/oracle?coin=solana</a>. The answer holds the <code>statement</code>, the exact <code>message</code> that was signed, the base58 <code>signature</code>, the <code>signer</code> and a ready Solana instruction. A statement looks like this:</p>
    <pre><code>{
  "v": 1,
  "domain": "<?= e(Oracle::DOMAIN) ?>",
  "asset_type": "coingecko_coin",
  "asset": "solana",
  "price_usd": "60.93",
  "liquidity_usd": "",
  "source": "coingecko",
  "endpoint": "/simple/price?ids=solana&amp;vs_currencies=usd",
  "fetched_at": 1796651935,
  "expires_at": 1796652235
}</code></pre>
    <p>A token address is priced with CoinGecko's onchain token price; a coin with CoinGecko's simple price. The price is a decimal string, so every reader sees the same digits. For a token address, <code>liquidity_usd</code> is the money in its trading pools at that moment (empty for a coin), and a token whose pools hold less than <?= number_format(Oracle::MIN_LIQ) ?> USD is not signed, because its price is too easy to move. A statement is meant for <?= (int) (Oracle::TTL / 60) ?> minutes; after <code>expires_at</code>, ask again. Other AI agents get the same through the MCP tool <code>signed_price</code>.</p>

    <h2 id="check">Check it</h2>
    <p>The signed message is the domain on its own line, then the <?= count(Oracle::FIELDS) ?> fields as JSON in this order, with the same types (whole numbers for <code>v</code> and the two times, strings for the rest): <code><?= e(implode(', ', Oracle::FIELDS)) ?></code>. The signature is ed25519 over those bytes.</p>
    <ul>
      <li><strong>Signer:</strong> <?= $signer ? '<code>' . e($signer) . '</code>, the same agent key that signs every report receipt on <a href="/receipts">/receipts</a>.' : 'the agent key is not set on this server.' ?></li>
      <li><strong>Here:</strong> <code>POST /api/oracle/verify</code> with <code>{"statement": {...}, "signature": "..."}</code> answers whether it is valid and still fresh.</li>
      <li><strong>Anywhere:</strong> any ed25519 library verifies the <code>message</code> with the signer's public key. The <code>message</code> field is the exact bytes; rebuild it from the statement if you do not trust the transport.</li>
    </ul>

    <h2 id="onchain">Check it on Solana</h2>
    <p>Each answer carries <code>solana_ed25519_instruction</code>: an instruction for Solana's native Ed25519 signature program (<code>Ed25519SigVerify111111111111111111111111111</code>), with no accounts. Put it in a transaction before your own instruction. If the signature is wrong, the whole transaction fails before your program runs. Your program then reads the instructions sysvar, finds that instruction, and checks that its public key is the signer above and its message is the statement it wants.</p>
    <p>The data layout: one byte for the number of signatures (1), one padding byte, then seven little-endian 16-bit offsets (signature offset 48, public key offset 16, message offset 112, the message size, and three instruction indexes set to 65535, meaning this same instruction), then the public key, the signature and the message. A transaction carrying a real statement was accepted by the program on devnet; one with a single changed bit was refused.</p>

    <h2 id="limits">What it is not</h2>
    <ul>
      <li>It proves where a price came from and when. It does not make CoinGecko's price more accurate, and a thin pool can still be moved.</li>
      <li>It signs only what it builds itself from CoinGecko's answer. Nothing a caller sends is signed. Its messages start with <code><?= e(Oracle::DOMAIN) ?></code>, so they can never be mistaken for receipt memos.</li>
      <li>Requests share the per-visitor lookup limit with receipts and verification.</li>
    </ul>
    <?= cg_credit() ?>
  </div>
</div>
