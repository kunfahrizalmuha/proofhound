<?php
// The AI chat: one brain per chat, past chats on the left, the wallet shared only after the user
// approves. Behaviour in assets/js/chat.js; the API is documented in docs/CHAT_API.md.
$examples = ['Show the chart of PAXG', 'Is BONK safe?', 'Everything about WIF', 'Who made money on JUP?', 'What is the market mood today?', 'What is in my wallet?', 'Buy 0.1 SOL of JUP in my practice account'];
?>
<div class="chat" data-chat>
  <aside class="chat-side" id="chat-side" data-chat-side aria-label="Your chats">
    <div class="chat-side-head">
      <button type="button" class="btn btn-primary chat-new" data-chat-new><?= icon('plus') ?><span>New chat</span></button>
      <button type="button" class="btn btn-ghost chat-side-close" data-chat-close aria-label="Close the chat list"><?= icon('x') ?></button>
    </div>
    <p class="chat-side-label">Your chats</p>
    <ul class="chat-list" data-chat-list aria-label="Past chats"></ul>
    <p class="chat-side-note">Saved in this browser. Every new chat starts with a fresh memory.</p>
  </aside>
  <div class="chat-scrim" data-chat-scrim hidden></div>

  <section class="chat-main" aria-labelledby="chat-title">
    <header class="chat-head">
      <button type="button" class="btn btn-ghost sm chat-menu" data-chat-open aria-controls="chat-side" aria-expanded="false" aria-label="Your chats"><?= icon('list-ordered') ?><span class="chat-menu-word">Chats</span></button>
      <h1 class="chat-title" id="chat-title" data-chat-title>New chat</h1>
      <button type="button" class="rm-toggle chat-auto" data-chat-auto role="switch" aria-checked="true" title="On: the chat jumps to the end when an answer is ready. Off: it stays where you are."><span class="rm-word">Auto-scroll</span><span class="rm-switch" aria-hidden="true"><span class="rm-knob"></span></span></button>
      <div class="chat-wallet" data-chat-wallet></div>
    </header>

    <div class="chat-scroll" data-chat-scroll>
      <div class="chat-empty" data-chat-empty>
        <span class="chat-mark" aria-hidden="true"><?= icon('sparkles') ?></span>
        <h2>Ask Proofhound</h2>
        <p>Ask in your own words. Proofhound picks the agents that fit, runs several at once and shows what each one found: the chart, the safety verdict, who is selling, and more. Every number links to its source, and nothing is traded until you approve it.</p>
        <div class="chat-examples">
          <?php foreach ($examples as $x): ?><button type="button" class="chip" data-chat-example><?= e($x) ?></button><?php endforeach; ?>
        </div>
      </div>
      <ol class="chat-thread" data-chat-thread aria-live="polite" aria-relevant="additions"></ol>
    </div>
    <button type="button" class="chat-jump" data-chat-jump hidden><?= icon('chevron-down') ?><span>New answer</span></button>

    <form class="chat-composer" data-chat-form>
      <label class="sr" for="chat-input">Your message</label>
      <textarea id="chat-input" data-chat-input rows="1" maxlength="1000" placeholder="Ask about any token or wallet" autocomplete="off" spellcheck="true" enterkeyhint="send"></textarea>
      <button type="submit" class="btn btn-primary chat-send" data-chat-send aria-label="Send"><?= icon('send') ?></button>
    </form>
    <p class="chat-foot">Research, not financial advice.<span class="chat-keys"> Enter sends, Shift and Enter adds a line.</span></p>
  </section>

  <div class="chat-keybox">
    <div class="key-panel" data-key-panel hidden>
      <form data-key-form>
        <p class="key-title" data-key-title></p>
        <label data-key-secret-wrap hidden>Secret key (base58, or the JSON array from the Solana CLI)<textarea name="secret" rows="3" spellcheck="false" autocomplete="off"></textarea></label>
        <label>Passcode of the wallet you created in this browser<input name="pass" type="password" minlength="8" autocomplete="current-password" required></label>
        <div class="btn-row"><button type="submit" class="btn btn-primary" data-key-go>Sign</button><button type="button" class="btn btn-ghost" data-key-cancel>Cancel</button></div>
        <p class="form-msg" data-key-msg></p>
        <div class="key-reveal" data-key-reveal hidden><code data-key-secret></code><button type="button" class="link-btn small" data-key-copy>Copy</button></div>
      </form>
    </div>
  </div>
</div>
