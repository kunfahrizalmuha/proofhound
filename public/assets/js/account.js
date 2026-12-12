/* Proofhound account: practice account (dry run) and mainnet wallet. Vanilla JS, no build step.
   A wallet created here is an Ed25519 key made by WebCrypto, encrypted with the user's passcode
   (PBKDF2 + AES-GCM) and kept only in this browser. The server never receives a private key.
   Other pages (the chat) load this file only for window.PH.wallet; without [data-account] the
   account page code below finds none of its elements and does nothing. */
(function () {
  'use strict';
  var PH = window.PH;
  if (!PH) return;
  var box = PH.$('[data-account]');
  var $ = PH.$, $$ = PH.$$, h = PH.h, clear = PH.clear;
  var LS = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } },
    del: function (k) { try { localStorage.removeItem(k); } catch (e) { /* private mode */ } },
  };
  var MINUS = '−';

  function say(el, t, kind) {
    if (!el) return;
    el.className = 'form-msg' + (kind === 'err' ? ' err' : kind === 'ok' ? ' ok' : '');
    clear(el);
    if (typeof t === 'string') el.textContent = t; else if (t) el.appendChild(t);
  }
  function api(path, body) {
    PH.loadStart();
    return fetch(path, {
      method: body ? 'POST' : 'GET',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Client-Id': PH.clientId() },
      body: body ? JSON.stringify(body) : undefined,
    }).then(function (r) {
      return PH.readJson(r).then(function (j) {
        PH.loadEnd();
        if (!r.ok) j.ok = false;
        return j;
      });
    }, function () { PH.loadEnd(); return { ok: false, error: 'Network error. Check your connection and try again.' }; });
  }
  function num(s) { var v = parseFloat(String(s == null ? '' : s).replace(/,/g, '')); return isFinite(v) ? v : NaN; }
  function amt(v) {
    if (v == null || !isFinite(v)) return 'n/a';
    var a = Math.abs(v);
    return Number(v).toLocaleString('en-US', { maximumFractionDigits: a >= 1000 ? 0 : a >= 1 ? 4 : 6 });
  }
  function money(v) { return v == null ? 'n/a' : (v < 0 ? MINUS : '') + PH.usd(Math.abs(v)); }
  function signed(v) { if (v == null) return 'n/a'; if (Math.abs(v) < 0.005) return PH.usd(0); return (v > 0 ? '+' : MINUS) + PH.usd(Math.abs(v)); }
  function busy(btn, on) { if (!btn) return; if (on) { btn.setAttribute('aria-busy', 'true'); btn.disabled = true; } else { btn.removeAttribute('aria-busy'); btn.disabled = false; } }
  function reportLink(url, text) { return h('a', { href: url, text: text || 'Open the report' }); }
  function tokCell(sym, img, sub) {
    var im = img ? h('img', { cls: 'tok', src: img, alt: '', width: '22', height: '22', loading: 'lazy', decoding: 'async' }) : h('span', { cls: 'tok tok-ph', 'aria-hidden': 'true' });
    return h('span', { cls: 'cell-tok' }, im, h('span', null, h('span', { cls: 'cell-main', text: sym || '?' }), sub ? h('span', { cls: 'cell-sub', text: sub }) : null));
  }

  // ---------- mode ----------
  function mode() { return LS.get('ph_mode') === 'mainnet' ? 'mainnet' : 'demo'; }
  function setMode(m) {
    LS.set('ph_mode', m === 'mainnet' ? 'mainnet' : 'demo');
    $$('[data-mode-switch] a').forEach(function (a) { if (a.getAttribute('data-mode') === mode()) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
    $$('[data-lead]').forEach(function (p) { p.hidden = p.getAttribute('data-lead') !== mode(); });
    $$('[data-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== mode(); });
    if (window.PH.acctPill) window.PH.acctPill();
    if (mode() === 'demo') loadDemo(); else renderMainnet();
  }
  $$('[data-mode-switch] a').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      setMode(a.getAttribute('data-mode'));
      try { history.replaceState(null, '', '#' + mode()); } catch (err) { /* ignore */ }
    });
  });

  // ---------- demo account ----------
  var state = null;
  var loading = $('[data-acct-loading]');
  function loadDemo() {
    if (loading) loading.hidden = false;
    return api('/api/account').then(function (j) {
      if (loading) loading.hidden = true;
      if (j.ok === false && !j.exists) { say($('[data-demo-msg]'), j.error || 'Could not load the account.', 'err'); }
      state = j;
      renderDemo();
    });
  }
  function cachePill() {
    var c = { mode: mode() };
    if (state && state.exists) { c.total_sol = state.portfolio.total_sol; c.total = state.portfolio.total; }
    var w = wallet();
    if (w) c.addr = w.address;
    LS.set('ph_acct_cache', JSON.stringify(c));
    if (window.PH.acctPill) window.PH.acctPill();
  }
  function renderDemo() {
    var empty = !state || !state.exists;
    $('[data-demo-empty]').hidden = !empty;
    $('[data-demo-main]').hidden = empty;
    cachePill();
    if (empty) {
      if (state && state.start) {
        $('[data-start-sol]').textContent = amt(state.start.sol) + ' SOL';
        $('[data-start-usdc]').textContent = amt(state.start.usdc) + ' USDC';
      }
      return;
    }
    var p = state.portfolio, a = state.account;
    var k = function (n) { return $('[data-k="' + n + '"]'); };
    k('total').textContent = PH.usd(p.total);
    k('total-sol').textContent = p.total_sol ? amt(p.total_sol) + ' SOL at the current price' : '';
    var pnl = k('pnl');
    pnl.textContent = signed(p.pnl);
    pnl.className = 'kpi-value ' + (p.pnl > 0.005 ? 'up' : p.pnl < -0.005 ? 'down' : '');
    var held = p.items.filter(function (i) { return i.amount > 0; });
    k('n').textContent = String(held.length);
    var big = held.slice().sort(function (x, y) { return (y.value || 0) - (x.value || 0); })[0];
    k('largest').textContent = big && big.share != null ? 'Largest: ' + big.symbol + ', ' + big.share.toFixed(1) + '%' : '';
    k('funded').textContent = amt(a.funded_sol) + ' SOL';
    k('funded-usdc').textContent = amt(a.funded_usdc) + ' USDC';

    var tb = $('[data-holdings]');
    clear(tb);
    var sel = $('[data-from-select]');
    var keep = sel.value;
    clear(sel);
    held.forEach(function (i) {
      var res = i.pnl == null ? h('span', { cls: 'muted', text: 'n/a' }) : h('span', { cls: 'chg ' + (i.pnl > 0.005 ? 'up' : i.pnl < -0.005 ? 'down' : 'flat'), text: signed(i.pnl) });
      var actions = h('td', { cls: 'cell-actions' });
      if (i.symbol !== 'USDC') {
        var sell = h('button', { type: 'button', cls: 'btn btn-ghost sm', text: 'Sell' });
        sell.addEventListener('click', function () { prefill(i.mint, i.amount, i.symbol === 'SOL' ? 'USDC' : 'SOL'); });
        actions.appendChild(sell);
      }
      if (i.symbol !== 'SOL' && i.symbol !== 'USDC') actions.appendChild(h('a', { cls: 'btn btn-ghost sm', href: '/?q=' + encodeURIComponent(i.mint), text: 'Check' }));
      tb.appendChild(h('tr', null,
        h('td', null, tokCell(i.symbol, i.image, i.share != null ? i.share.toFixed(1) + '% of the account' : '')),
        h('td', { cls: 'num', text: amt(i.amount) }),
        h('td', { cls: 'num', text: money(i.value) }),
        h('td', { cls: 'num hide-sm' }, i.chg24 == null ? h('span', { cls: 'muted', text: 'n/a' }) : PH.chgEl(i.chg24)),
        h('td', { cls: 'num' }, res),
        actions));
      sel.appendChild(h('option', { value: i.mint, text: i.symbol + ' (' + amt(i.amount) + ')' }));
    });
    if (keep && held.some(function (i) { return i.mint === keep; })) sel.value = keep;

    var hb = $('[data-history]');
    clear(hb);
    (state.history || []).forEach(function (t) {
      var what = t.kind === 'fund' ? 'Added ' + amt(t.out_amount) + ' ' + t.out + (t.source === 'start' ? ' (starting funds)' : '') : 'Swapped ' + amt(t.in_amount) + ' ' + t.in + ' for ' + amt(t.out_amount) + ' ' + t.out;
      var by = { you: 'You', agent: 'Your agent', autopilot: 'Autopilot', start: 'Start' }[t.source] || t.source;
      hb.appendChild(h('tr', null,
        h('td', { cls: 'nowrap', text: PH.ago(t.at) }),
        h('td', null, h('span', { cls: 'cell-main', text: what }), t.usd != null ? h('span', { cls: 'cell-sub', text: PH.usd(t.usd) }) : null),
        h('td', { cls: 'hide-sm', text: by }),
        h('td', null, t.run ? h('a', { cls: 'btn btn-ghost sm', href: '/r/' + t.run, text: 'Report' }) : '')));
    });

    var m = state.mandate || {};
    var f = $('[data-auto-form]');
    if (f && !f.__touched) {
      f.elements.on.checked = !!m.on;
      ['max_trade_sol', 'max_positions', 'stop_loss', 'take_profit'].forEach(function (n) { if (m[n] != null) f.elements[n].value = m[n]; });
      if (m.risk) f.elements.risk.value = m.risk;
      if (m.every) f.elements.every.value = String(m.every);
    }
    var ul = $('[data-auto-runs]');
    clear(ul);
    (state.autopilot_runs || []).forEach(function (r) {
      ul.appendChild(h('li', null, h('a', { href: '/r/' + r.id, text: r.title }), h('span', { cls: 'muted small', text: ' ' + PH.ago(r.created_at) })));
    });
  }
  function prefill(mint, amount, out) {
    var f = $('[data-swap-form="demo"]');
    f.elements['in'].value = mint;
    f.elements.amount.value = String(+amount.toFixed(9));
    f.elements.out.value = out;
    f.scrollIntoView({ behavior: 'smooth', block: 'center' });
    f.elements.out.focus();
  }

  var openBtn = $('[data-demo-open]');
  if (openBtn) openBtn.addEventListener('click', function () {
    busy(openBtn, true);
    api('/api/account/open', {}).then(function (j) {
      busy(openBtn, false);
      if (!j.ok) { say($('[data-demo-msg]'), j.error || 'Could not open the account.', 'err'); return; }
      state = j;
      renderDemo();
    });
  });
  $$('[data-fund]').forEach(function (b) {
    b.addEventListener('click', function () {
      var msg = $('[data-fund-msg]');
      busy(b, true);
      api('/api/account/fund', { asset: b.getAttribute('data-fund'), amount: num(b.getAttribute('data-amount')) }).then(function (j) {
        busy(b, false);
        if (!j.ok && !j.exists) { say(msg, j.error || 'Could not add funds.', 'err'); return; }
        state = j;
        renderDemo();
        say(msg, j.funded && j.funded.ok ? 'Added ' + amt(j.funded.amount) + ' pretend ' + j.funded.asset + '.' : (j.funded && j.funded.error) || j.error || 'Nothing added.', j.funded && j.funded.ok ? 'ok' : 'err');
      });
    });
  });
  var resetBtn = $('[data-demo-reset]');
  if (resetBtn) resetBtn.addEventListener('click', function () {
    if (!window.confirm('Reset the practice account? Balances and history are deleted; you can start again.')) return;
    api('/api/account/reset', {}).then(function (j) { state = j; renderDemo(); });
  });
  var coachBtn = $('[data-coach]');
  if (coachBtn) coachBtn.addEventListener('click', function () { location.href = '/?kind=coach&acct=1'; });
  var maxBtn = $('[data-max]');
  if (maxBtn) maxBtn.addEventListener('click', function () {
    var f = $('[data-swap-form="demo"]');
    var i = state && state.portfolio.items.filter(function (x) { return x.mint === f.elements['in'].value; })[0];
    if (i) f.elements.amount.value = String(+i.amount.toFixed(9));
  });
  $$('[data-pick]').forEach(function (b) {
    b.addEventListener('click', function () { var f = b.closest('form'); f.elements.out.value = b.getAttribute('data-pick'); f.elements.out.focus(); });
  });

  function swapSubmit(f, m) {
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = $('[data-swap-msg]', f), btn = $('button[type="submit"]', f);
      var a = num(f.elements.amount.value), inv = String(f.elements['in'].value || '').trim(), out = String(f.elements.out.value || '').trim();
      if (!(a > 0)) { say(msg, 'Enter an amount greater than zero.', 'err'); f.elements.amount.focus(); return; }
      if (!out) { say(msg, 'Choose the token you want.', 'err'); f.elements.out.focus(); return; }
      var w = wallet();
      if (m === 'mainnet' && !w) { say(msg, 'Connect or create a wallet first.', 'err'); return; }
      var signRow = $('[data-sign-row]', f);
      if (signRow) signRow.hidden = true;
      busy(btn, true);
      say(msg, 'Pricing on CoinGecko, quoting on Jupiter and checking the token' + '…');
      var order = { mode: m, in: inv, out: out, amount: a, account: w ? w.address : '' };
      api('/api/account/swap', order).then(function (j) {
        busy(btn, false);
        if (!j.ok) { say(msg, j.error || 'The swap could not be checked.', 'err'); return; }
        var ok = j.decision === 'EXECUTE' || j.decision === 'BUILD';
        say(msg, h('span', null, (ok ? '' : 'Not done. ') + j.summary + ' ', reportLink(j.url)), ok ? 'ok' : 'err');
        if (m === 'demo' && j.state) { state = j.state; renderDemo(); }
        if (m === 'mainnet' && j.transaction) {
          signRow.hidden = false;
          var sb = $('[data-sign]', f);
          var builtAt = Date.now(), current = j;
          // A Jupiter transaction carries a recent blockhash that lapses after about a minute. Signed later, the
          // wallet cannot send it (Phantom says only "Unexpected error"), so an older one is built again first.
          var fresh = function () {
            if (Date.now() - builtAt < 25000) return Promise.resolve(current);
            say(msg, 'Getting a fresh price and transaction from Jupiter...');
            return api('/api/account/swap', order).then(function (k) {
              if (!k.ok || !k.transaction) throw new Error((k.ok ? k.summary : k.error) || 'The swap could not be built again.');
              builtAt = Date.now();
              current = k;
              return k;
            });
          };
          sb.onclick = function () {
            busy(sb, true);
            fresh().then(function (k) { return signAndSend(k.transaction); }).then(function (sig) {
              busy(sb, false);
              signRow.hidden = true;
              say(msg, h('span', null, 'Sent. ', h('a', { href: 'https://solscan.io/tx/' + sig, target: '_blank', rel: 'noopener', text: 'View the transaction' }), ' ', reportLink(j.url, 'The check')), 'ok');
              setTimeout(loadMainnet, 4000);
            }, function (err) { busy(sb, false); say(msg, PH.walletError(err), 'err'); });
          };
        }
      });
    });
  }
  var fd = $('[data-swap-form="demo"]'), fm = $('[data-swap-form="mainnet"]');
  if (fd) swapSubmit(fd, 'demo');
  if (fm) swapSubmit(fm, 'mainnet');

  var af = $('[data-auto-form]');
  if (af) {
    af.addEventListener('input', function () { af.__touched = true; });
    af.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = $('[data-auto-msg]'), btn = $('button[type="submit"]', af), el = af.elements;
      var mandate = { on: el.on.checked, max_trade_sol: num(el.max_trade_sol.value), max_positions: num(el.max_positions.value), risk: el.risk.value, stop_loss: num(el.stop_loss.value), take_profit: num(el.take_profit.value), every: num(el.every.value) };
      busy(btn, true);
      api('/api/account/autopilot', { mandate: mandate }).then(function (j) {
        busy(btn, false);
        if (!j.ok) { say(msg, j.error || 'Could not save.', 'err'); return; }
        af.__touched = false;
        say(msg, j.mandate.on ? 'Saved. The autopilot runs every ' + (j.mandate.every >= 60 ? (j.mandate.every / 60) + ' hour' + (j.mandate.every > 60 ? 's' : '') : j.mandate.every + ' minutes') + ' within these limits.' : 'Saved. The autopilot is off.', 'ok');
        if (state) state.mandate = j.mandate;
      });
    });
    var runBtn = $('[data-auto-run]');
    runBtn.addEventListener('click', function () {
      var msg = $('[data-auto-msg]');
      busy(runBtn, true);
      say(msg, 'The agent is reading your account, the market and the news through CoinGecko. This can take a minute' + '…');
      api('/api/account/autopilot-run', {}).then(function (j) {
        busy(runBtn, false);
        if (!j.ok) { say(msg, j.error || 'The autopilot could not run.', 'err'); return; }
        say(msg, h('span', null, j.title + '. ', reportLink(j.url, 'Read its decisions')), 'ok');
        if (j.state) { state = j.state; renderDemo(); }
      });
    });
  }

  // ---------- base58 and bytes ----------
  var B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
  function b58dec(s) {
    var bytes = [0];
    for (var i = 0; i < s.length; i++) {
      var v = B58.indexOf(s[i]);
      if (v < 0) throw new Error('Not base58.');
      var carry = v;
      for (var j = 0; j < bytes.length; j++) { carry += bytes[j] * 58; bytes[j] = carry & 255; carry >>= 8; }
      while (carry) { bytes.push(carry & 255); carry >>= 8; }
    }
    for (var k = 0; k < s.length && s[k] === '1'; k++) bytes.push(0);
    return new Uint8Array(bytes.reverse());
  }
  function b64u(bytes) { var s = ''; for (var i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]); return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
  function fromB64u(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) s += '='; return PH.fromB64(s); }
  function toB64(bytes) { var s = ''; for (var i = 0; i < bytes.length; i++) s += String.fromCharCode(bytes[i]); return btoa(s); }
  function eq(a, b) { if (a.length !== b.length) return false; for (var i = 0; i < a.length; i++) if (a[i] !== b[i]) return false; return true; }
  var PKCS8 = [0x30, 0x2e, 0x02, 0x01, 0x00, 0x30, 0x05, 0x06, 0x03, 0x2b, 0x65, 0x70, 0x04, 0x22, 0x04, 0x20];
  function pkcs8(seed) { var out = new Uint8Array(48); out.set(PKCS8, 0); out.set(seed, 16); return out; }

  // ---------- keys ----------
  var Keys = {
    supported: function () { return !!(window.crypto && crypto.subtle && window.isSecureContext); },
    stored: function () { try { return JSON.parse(LS.get('ph_wallet_key') || 'null'); } catch (e) { return null; } },
    aes: function (pass, salt) {
      return crypto.subtle.importKey('raw', new TextEncoder().encode(pass), 'PBKDF2', false, ['deriveKey']).then(function (base) {
        return crypto.subtle.deriveKey({ name: 'PBKDF2', salt: salt, iterations: 210000, hash: 'SHA-256' }, base, { name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
      });
    },
    // seed (32) -> {seed, pub}, checking the public key through the JWK export.
    fromSeed: function (seed) {
      return crypto.subtle.importKey('pkcs8', pkcs8(seed), { name: 'Ed25519' }, true, ['sign']).then(function (k) { return crypto.subtle.exportKey('jwk', k); }).then(function (jwk) { return { seed: seed, pub: fromB64u(jwk.x) }; });
    },
    save: function (seed, pub, pass) {
      var salt = crypto.getRandomValues(new Uint8Array(16)), iv = crypto.getRandomValues(new Uint8Array(12));
      var secret = new Uint8Array(64); secret.set(seed, 0); secret.set(pub, 32);
      return Keys.aes(pass, salt).then(function (k) { return crypto.subtle.encrypt({ name: 'AES-GCM', iv: iv }, k, secret); }).then(function (ct) {
        var address = PH.b58(pub);
        LS.set('ph_wallet_key', JSON.stringify({ v: 1, address: address, salt: toB64(salt), iv: toB64(iv), ct: toB64(new Uint8Array(ct)) }));
        LS.set('ph_wallet', JSON.stringify({ type: 'local', name: 'This browser', address: address }));
        return address;
      });
    },
    create: function (pass) {
      return crypto.subtle.generateKey({ name: 'Ed25519' }, true, ['sign', 'verify']).then(function (kp) { return crypto.subtle.exportKey('jwk', kp.privateKey); }).then(function (jwk) {
        return Keys.save(fromB64u(jwk.d), fromB64u(jwk.x), pass);
      });
    },
    importSecret: function (text, pass) {
      var t = String(text || '').trim(), bytes;
      if (t.charAt(0) === '[') bytes = new Uint8Array(JSON.parse(t)); else bytes = b58dec(t);
      if (bytes.length !== 64 && bytes.length !== 32) return Promise.reject(new Error('A Solana secret key is 64 bytes (or a 32-byte seed).'));
      var seed = bytes.slice(0, 32);
      return Keys.fromSeed(seed).then(function (k) {
        if (bytes.length === 64 && !eq(k.pub, bytes.slice(32))) throw new Error('That key does not match its own public key.');
        return Keys.save(k.seed, k.pub, pass);
      });
    },
    open: function (pass) {
      var s = Keys.stored();
      if (!s) return Promise.reject(new Error('No wallet key in this browser.'));
      return Keys.aes(pass, PH.fromB64(s.salt)).then(function (k) { return crypto.subtle.decrypt({ name: 'AES-GCM', iv: PH.fromB64(s.iv) }, k, PH.fromB64(s.ct)); })
        .then(function (pt) { return new Uint8Array(pt); }, function () { throw new Error('Wrong passcode.'); });
    },
    signer: function (pass) {
      return Keys.open(pass).then(function (secret) {
        return crypto.subtle.importKey('pkcs8', pkcs8(secret.slice(0, 32)), { name: 'Ed25519' }, false, ['sign']).then(function (key) { return { key: key, pub: secret.slice(32) }; });
      });
    },
  };

  // Signs a serialized versioned (or legacy) transaction in the slot of this wallet's key.
  function signTx(bytes, signer) {
    var n = bytes[0], off = 1;
    var msg = bytes.slice(off + 64 * n);
    var p = (msg[0] & 0x80) ? 1 : 0;
    var req = msg[p];
    p += 3;
    var nk = msg[p];
    p += 1;
    var idx = -1;
    for (var i = 0; i < Math.min(nk, req); i++) { if (eq(msg.slice(p + 32 * i, p + 32 * i + 32), signer.pub)) { idx = i; break; } }
    if (idx < 0) return Promise.reject(new Error('This transaction is not for this wallet.'));
    return crypto.subtle.sign({ name: 'Ed25519' }, signer.key, msg).then(function (sig) { bytes.set(new Uint8Array(sig), off + 64 * idx); return bytes; });
  }

  // ---------- wallet ----------
  function wallet() { try { return JSON.parse(LS.get('ph_wallet') || 'null'); } catch (e) { return null; } }
  function extWallet(name) { return PH.WS.list().filter(function (w) { return w.name === name; })[0]; }

  var pendingSign = null;
  function askPass(title, withSecret) {
    var panel = $('[data-key-panel]'), form = $('[data-key-form]');
    if (!panel || !form) return Promise.reject(new Error('Open the Account page to use this wallet.'));
    panel.hidden = false;
    $('[data-key-title]').textContent = title;
    var secretWrap = $('[data-key-secret-wrap]'), reveal = $('[data-key-reveal]');
    if (secretWrap) secretWrap.hidden = !withSecret;
    if (reveal) reveal.hidden = true;
    form.reset();
    say($('[data-key-msg]'), '');
    (withSecret ? form.elements.secret : form.elements.pass).focus();
    return new Promise(function (resolve, reject) { pendingSign = { resolve: resolve, reject: reject }; });
  }
  var kf = $('[data-key-form]');
  if (kf) {
    kf.addEventListener('submit', function (e) {
      e.preventDefault();
      var pass = kf.elements.pass.value;
      if (pass.length < 8) { say($('[data-key-msg]'), 'Use a passcode of at least 8 characters.', 'err'); return; }
      if (pendingSign) pendingSign.resolve({ pass: pass, secret: kf.elements.secret.value });
    });
    var kcancel = $('[data-key-cancel]'), kcopy = $('[data-key-copy]');
    if (kcancel) kcancel.addEventListener('click', function () {
      $('[data-key-panel]').hidden = true;
      if (pendingSign) { pendingSign.reject(new Error('Cancelled.')); pendingSign = null; }
    });
    if (kcopy) kcopy.addEventListener('click', function () {
      var t = $('[data-key-secret]').textContent;
      if (navigator.clipboard) navigator.clipboard.writeText(t).then(function () { PH.toast('Secret key copied. Store it somewhere safe.'); });
    });
  }
  function keyFlow(title, withSecret, work) {
    return askPass(title, withSecret).then(function loop(input) {
      var btn = $('[data-key-go]');
      busy(btn, true);
      return work(input).then(function (out) { busy(btn, false); pendingSign = null; return out; }, function (err) {
        busy(btn, false);
        say($('[data-key-msg]'), (err && err.message) || 'That did not work.', 'err');
        return new Promise(function (resolve, reject) { pendingSign = { resolve: resolve, reject: reject }; }).then(loop);
      });
    });
  }

  function signAndSend(txB64) {
    var w = wallet();
    if (!w) return Promise.reject(new Error('Connect or create a wallet first.'));
    if (w.type === 'extension') {
      var ext = extWallet(w.name);
      if (!ext) return Promise.reject(new Error(w.name + ' is not available in this browser.'));
      return Promise.resolve(ext.features['standard:connect'].connect()).then(function (res) {
        var acc = (res && res.accounts || []).filter(function (a) { return a.address === w.address; })[0] || (res && res.accounts && res.accounts[0]);
        return ext.features['solana:signAndSendTransaction'].signAndSendTransaction({ account: acc, chain: 'solana:mainnet', transaction: PH.fromB64(txB64) });
      }).then(function (out) { return out && out[0] && out[0].signature ? PH.b58(out[0].signature) : ''; });
    }
    return keyFlow('Enter your passcode to sign this transaction.', false, function (input) {
      return Keys.signer(input.pass).then(function (sg) { return signTx(PH.fromB64(txB64), sg); }).then(function (signedTx) {
        return api('/api/tx/send', { tx: toB64(signedTx) }).then(function (j) {
          if (!j.ok) throw new Error(j.error || 'Solana rejected the transaction.');
          return j.signature;
        });
      });
    }).then(function (sig) { $('[data-key-panel]').hidden = true; return sig; });
  }

  function renderMainnet() {
    if (loading) loading.hidden = true;
    var w = wallet();
    $('[data-wallet-none]').hidden = !!w;
    $('[data-wallet-some]').hidden = !w;
    $('[data-mainnet-main]').hidden = !w;
    cachePill();
    if (!w) {
      var list = $('[data-wallet-list]');
      clear(list);
      var ws = PH.WS.list();
      ws.forEach(function (x) {
        var b = h('button', { type: 'button', cls: 'btn btn-secondary' }, x.icon ? h('img', { src: x.icon, alt: '', width: '18', height: '18' }) : null, h('span', { text: 'Connect ' + x.name }));
        b.addEventListener('click', function () {
          busy(b, true);
          Promise.resolve(x.features['standard:connect'].connect()).then(function (res) {
            var acc = (res && res.accounts && res.accounts[0]) || (x.accounts && x.accounts[0]);
            if (!acc) throw new Error('The wallet did not share an account.');
            LS.set('ph_wallet', JSON.stringify({ type: 'extension', name: x.name, address: acc.address }));
            busy(b, false);
            renderMainnet();
          }).catch(function (err) { busy(b, false); say($('[data-wallet-msg]'), PH.walletError(err), 'err'); });
        });
        list.appendChild(b);
      });
      if (!ws.length) {
        var here = encodeURIComponent(location.href), ref = encodeURIComponent(location.origin);
        list.appendChild(h('p', { cls: 'muted small' }, 'No wallet extension found. Open this page in ', h('a', { href: 'https://phantom.app/ul/browse/' + here + '?ref=' + ref, text: 'Phantom' }), ' or ', h('a', { href: 'https://solflare.com/ul/v1/browse/' + here + '?ref=' + ref, text: 'Solflare' }), ', or create a wallet below.'));
      }
      return;
    }
    $('[data-wallet-kind]').textContent = w.type === 'local' ? 'Created in this browser' : w.name;
    $('[data-wallet-addr]').textContent = PH.shortAddr(w.address, 6, 6);
    $('[data-wallet-addr]').title = w.address;
    $('[data-wallet-explorer]').href = 'https://solscan.io/account/' + w.address;
    $('[data-wallet-export]').hidden = w.type !== 'local';
    $('[data-wallet-localnote]').hidden = w.type !== 'local';
    loadMainnet();
  }
  function loadMainnet() {
    var w = wallet();
    if (!w) return;
    var tb = $('[data-m-holdings]');
    clear(tb);
    tb.appendChild(h('tr', null, h('td', { colspan: '4', cls: 'muted', text: 'Reading the wallet on Solana and CoinGecko' + '…' })));
    api('/api/wallet/portfolio?address=' + encodeURIComponent(w.address)).then(function (j) {
      clear(tb);
      if (!j.ok) { tb.appendChild(h('tr', null, h('td', { colspan: '4', cls: 'muted', text: j.error || 'Could not read the wallet.' }))); return; }
      $('[data-m-total]').textContent = 'Total ' + PH.usd(j.total) + (j.sol != null ? ', ' + amt(j.sol) + ' SOL for fees and swaps' : '') + '.';
      if (!j.items.length) tb.appendChild(h('tr', null, h('td', { colspan: '4', cls: 'muted', text: j.sol ? 'Only SOL so far.' : 'Empty. Send a little SOL to this address to start.' })));
      j.items.forEach(function (i) {
        tb.appendChild(h('tr', null, h('td', null, tokCell(i.symbol, i.image)), h('td', { cls: 'num', text: amt(i.amount) }), h('td', { cls: 'num', text: money(i.value) }), h('td', { cls: 'num hide-sm' }, i.chg24 == null ? h('span', { cls: 'muted', text: 'n/a' }) : PH.chgEl(i.chg24))));
      });
    });
  }
  var wc = $('[data-wallet-create]');
  if (wc) wc.addEventListener('click', function () {
    if (!Keys.supported()) { say($('[data-wallet-msg]'), 'This browser cannot create keys here (it needs HTTPS and Ed25519 support). Use Phantom or Solflare instead.', 'err'); return; }
    keyFlow('Choose a passcode. It encrypts the new key in this browser; there is no way to recover it.', false, function (input) { return Keys.create(input.pass); }).then(function () {
      $('[data-key-panel]').hidden = true;
      PH.toast('Wallet created. Back up its key before you fund it.');
      renderMainnet();
    }, function () { /* cancelled */ });
  });
  var wi = $('[data-wallet-import]');
  if (wi) wi.addEventListener('click', function () {
    if (!Keys.supported()) { say($('[data-wallet-msg]'), 'This browser cannot import keys here. Use a wallet extension instead.', 'err'); return; }
    keyFlow('Paste the secret key and choose a passcode to encrypt it in this browser.', true, function (input) { return Keys.importSecret(input.secret, input.pass); }).then(function () {
      $('[data-key-panel]').hidden = true;
      renderMainnet();
    }, function () { /* cancelled */ });
  });
  var we = $('[data-wallet-export]');
  if (we) we.addEventListener('click', function () {
    keyFlow('Enter your passcode to show the secret key.', false, function (input) { return Keys.open(input.pass); }).then(function (secret) {
      $('[data-key-secret]').textContent = PH.b58(secret);
      $('[data-key-reveal]').hidden = false;
    }, function () { /* cancelled */ });
  });
  var wf = $('[data-wallet-forget]');
  if (wf) wf.addEventListener('click', function () {
    var w = wallet();
    if (w && w.type === 'local' && !window.confirm('Remove this wallet from the browser? Without a backup of its key, its funds are lost.')) return;
    LS.del('ph_wallet');
    if (w && w.type === 'local') LS.del('ph_wallet_key');
    renderMainnet();
  });
  var wcopy = $('[data-wallet-copy]');
  if (wcopy) wcopy.addEventListener('click', function () { var w = wallet(); if (w && navigator.clipboard) navigator.clipboard.writeText(w.address).then(function () { PH.toast('Address copied'); }); });
  var wr = $('[data-wallet-refresh]');
  if (wr) wr.addEventListener('click', loadMainnet);

  if (box) {
    var hash = (location.hash || '').replace('#', '');
    if (hash === 'demo' || hash === 'mainnet') LS.set('ph_mode', hash);
    setMode(mode());
  }

  // For other pages: the wallet connected on this site, and signing a server-built transaction with it.
  window.PH.wallet = { current: wallet, signAndSend: signAndSend };
})();
