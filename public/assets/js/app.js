/* Proofhound client. Vanilla JS, no build step. Untrusted strings always go through textContent. */
(function () {
  'use strict';

  var doc = document;
  var root = doc.documentElement;
  var body = doc.body;
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var SVGNS = 'http://www.w3.org/2000/svg';

  // ---------- token logos: a shimmer until the picture arrives, a plain circle if it never does ----------
  // CSS shows the shimmer only under .js, so without this script logos render as before.
  root.classList.add('js');
  function logoDone(img) { img.classList.add('is-loaded'); }
  function logoFailed(img) {
    if (!img.parentNode || img.hasAttribute('data-own-fallback')) return;
    var w = img.getAttribute('width') || 28, hh = img.getAttribute('height') || w;
    var ph = doc.createElement('span');
    ph.className = 'tok tok-empty';
    ph.setAttribute('aria-hidden', 'true');
    ph.style.width = w + 'px';
    ph.style.height = hh + 'px';
    // The ticker's first letter stands in for a logo that did not load.
    var near = img.parentNode.querySelector('.cell-main, .rrow-title, .cpanel-who');
    var letter = near ? near.textContent.replace(/^[^A-Za-z0-9]+/, '').charAt(0).toUpperCase() : '';
    if (letter) { ph.className += ' tok-letter'; ph.textContent = letter; ph.style.fontSize = Math.round(w * 0.46) + 'px'; }
    img.parentNode.replaceChild(ph, img);
  }
  doc.addEventListener('load', function (e) { var t = e.target; if (t && t.tagName === 'IMG' && t.classList.contains('tok')) logoDone(t); }, true);
  doc.addEventListener('error', function (e) { var t = e.target; if (t && t.tagName === 'IMG' && t.classList.contains('tok')) logoFailed(t); }, true);
  Array.prototype.forEach.call(doc.querySelectorAll('img.tok'), function (img) {
    if (img.complete) { if (img.naturalWidth) logoDone(img); else logoFailed(img); }
  });

  // Rows a script fills in arrive one after another, the first time only (later refreshes stay still).
  function arrive(box) {
    if (!box || reduceMotion || box.hasAttribute('data-arrived')) return;
    box.setAttribute('data-arrived', '');
    Array.prototype.forEach.call(box.children, function (c, i) { c.style.setProperty('--i', i); c.classList.add('rise-in'); });
  }

  // ---------- small helpers ----------
  function $(sel, ctx) { return (ctx || doc).querySelector(sel); }
  function $$(sel, ctx) { return Array.prototype.slice.call((ctx || doc).querySelectorAll(sel)); }
  function h(tag, attrs) {
    var el = doc.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v === null || v === undefined || v === false) return;
        if (k === 'text') el.textContent = v;
        else if (k === 'cls') el.className = v;
        else el.setAttribute(k, v === true ? '' : v);
      });
    }
    for (var i = 2; i < arguments.length; i++) {
      var c = arguments[i];
      if (c === null || c === undefined || c === false) continue;
      el.appendChild(typeof c === 'string' ? doc.createTextNode(c) : c);
    }
    return el;
  }
  function icon(name, cls) {
    var s = doc.createElementNS(SVGNS, 'svg');
    s.setAttribute('class', 'icon' + (cls ? ' ' + cls : ''));
    s.setAttribute('aria-hidden', 'true');
    s.setAttribute('focusable', 'false');
    var u = doc.createElementNS(SVGNS, 'use');
    u.setAttribute('href', '#i-' + name);
    s.appendChild(u);
    return s;
  }
  function clear(el) { while (el && el.firstChild) el.removeChild(el.firstChild); }

  // Number formats mirror src/Format.php.
  var MINUS = '-';
  function sig(a, d) {
    if (a === 0) return '0';
    var dec = Math.min(14, Math.max(0, (d || 4) - 1 - Math.floor(Math.log10(a))));
    var s = a.toFixed(dec);
    if (s.indexOf('.') >= 0) s = s.replace(/0+$/, '').replace(/\.$/, '');
    return s;
  }
  function compactNum(a) {
    var u = [[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']];
    for (var i = 0; i < u.length; i++) {
      if (a >= u[i][0]) {
        var x = a / u[i][0];
        var s = x.toFixed(x >= 100 ? 0 : (x >= 10 ? 1 : 2));
        if (s.indexOf('.') >= 0) s = s.replace(/0+$/, '').replace(/\.$/, '');
        return s + u[i][1];
      }
    }
    return sig(a, 3);
  }
  function usd(v, compact) {
    if (v === null || v === undefined || v === '' || isNaN(+v)) return 'n/a';
    v = +v;
    var a = Math.abs(v), s;
    if (compact && a >= 10000) s = '$' + compactNum(a);
    else if (a >= 1000) s = '$' + Math.round(a).toLocaleString('en-US');
    else if (a >= 1) s = '$' + a.toFixed(2);
    else if (a === 0) s = '$0';
    else s = '$' + sig(a, 4);
    return (v < 0 ? MINUS : '') + s;
  }
  function pct(v) {
    if (v === null || v === undefined || v === '' || isNaN(+v)) return 'n/a';
    v = +v;
    var a = Math.abs(v), dec = a >= 100 ? 0 : (a >= 10 ? 1 : 2);
    if (+a.toFixed(dec) === 0) return (0).toFixed(dec) + '%';
    return (v < 0 ? MINUS : '+') + a.toFixed(dec) + '%';
  }
  function chgEl(v) {
    if (v === null || v === undefined || isNaN(+v)) return h('span', { cls: 'muted', text: 'n/a' });
    v = +v;
    var cls = Math.abs(v) < 0.005 ? 'flat' : (v > 0 ? 'up' : 'down');
    var el = h('span', { cls: 'chg ' + cls });
    el.appendChild(doc.createTextNode(pct(v)));
    return el;
  }
  function ago(ts) {
    var d = Math.max(0, Math.floor(Date.now() / 1000) - ts);
    if (d < 60) return d + 's ago';
    if (d < 3600) return Math.floor(d / 60) + 'm ago';
    if (d < 86400) return Math.floor(d / 3600) + 'h ago';
    return Math.floor(d / 86400) + 'd ago';
  }
  function shortAddr(a, l, r) { a = String(a || ''); l = l || 4; r = r || 4; return a.length <= l + r + 1 ? a : a.slice(0, l) + '...' + a.slice(-r); }
  function isSolAddress(s) { return /^[1-9A-HJ-NP-Za-km-z]{32,44}$/.test(s); }
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function utcDate(ts, withTime) {
    var d = new Date(ts * 1000);
    var s = MONTHS[d.getUTCMonth()] + ' ' + d.getUTCDate();
    if (withTime) s += ', ' + String(d.getUTCHours()).padStart(2, '0') + ':' + String(d.getUTCMinutes()).padStart(2, '0') + ' UTC';
    return s;
  }

  // ---------- progress bar + toast ----------
  var inflight = 0;
  function loadStart() { inflight++; root.removeAttribute('data-loaded'); root.setAttribute('data-loading', ''); }
  function loadEnd() {
    inflight = Math.max(0, inflight - 1);
    if (inflight === 0) { root.removeAttribute('data-loading'); root.setAttribute('data-loaded', ''); }
  }
  // Reads a JSON answer. An empty or HTML answer (a restart, a proxy timeout) becomes a plain error object,
  // so nobody ever sees the browser's own "Unexpected token" or "Unexpected end of JSON input".
  function readJson(r) {
    return r.text().then(function (t) {
      try { var j = JSON.parse(t); if (j && typeof j === 'object') return j; } catch (e) { /* not JSON */ }
      var msg = r.status === 429 ? 'Too many requests from your network. Wait a minute and try again.'
        : (r.status === 0 || r.status === 502 || r.status === 503 || r.status === 504) ? 'The server is busy or restarting. Try again in a minute.'
        : 'The server sent an answer that could not be read (HTTP ' + r.status + '). Try again in a minute.';
      return { ok: false, error: msg, message: msg, status: r.status };
    }, function () {
      return { ok: false, error: 'The answer was cut off. Check your connection and try again.', status: r.status };
    });
  }
  // A wallet's own error in words a person can act on. Phantom reports any transaction it cannot send as
  // "Unexpected error", which says nothing about what to do next.
  function walletError(err) {
    var m = String((err && (err.message || (err.error && err.error.message))) || err || '');
    var code = err && (err.code || (err.error && err.error.code));
    if (code === 4001 || /reject|declin|denied|cancel|closed the|user abort/i.test(m)) return 'You cancelled it in the wallet. Nothing was sent.';
    if (/blockhash|block height|expired/i.test(m)) return 'The quote expired before it was approved. Check the trade again and approve it within a minute. Nothing was sent.';
    if (/insufficient|not enough sol|lamports for|0x1\b/i.test(m)) return 'The wallet has too little SOL for this trade and its network fee. Nothing was sent.';
    if (/slippage|0x1771/i.test(m)) return 'The price moved more than allowed before the trade went through. Check it again for a fresh price. Nothing was sent.';
    if (/locked|not connected|no account/i.test(m)) return 'The wallet is locked or not connected. Open it, unlock it and try again.';
    if (code === -32603 || code === -32000 || /unexpected/i.test(m) || !m) return 'Your wallet could not send this transaction. Most often the quote expired or the wallet is short of SOL for the amount plus fees. Check the trade again and approve it within a minute. Nothing was sent.';
    return m;
  }
  function api(url, opts) {
    opts = opts || {};
    opts.headers = opts.headers || {};
    opts.headers['Accept'] = 'application/json';
    loadStart();
    return fetch(url, opts).then(readJson).catch(function () {
      return { ok: false, error: 'Network error. Check your connection and try again.' };
    }).then(function (j) { loadEnd(); return j; });
  }
  var toastTimer;
  function toast(msg) {
    var t = $('.toast');
    if (!t) return;
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove('show'); }, 4200);
  }
  // Page-to-page navigation shows the progress bar too.
  doc.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href]');
    if (!a || e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.target === '_blank' || a.hasAttribute('download')) return;
    var href = a.getAttribute('href');
    if (!href || href.charAt(0) === '#' || /^https?:/.test(href) && a.host !== location.host) return;
    if (a.hasAttribute('data-run-link') && Run.available()) return;
    loadStart();
  });
  window.addEventListener('pageshow', function () { inflight = 0; root.removeAttribute('data-loading'); });

  // ---------- sheets and the Back button ----------
  // The Menu, and on a phone an evidence slip, open over a page that stays still. Each adds one history entry,
  // so Back (the button or the edge swipe) closes the sheet instead of leaving the page. Closing it any other
  // way removes that entry again. One sheet replacing another keeps the same entry.
  var Sheet = (function () {
    var cur = null, leaving = null, popping = false;
    function opened(key, close) {
      if (leaving) { clearTimeout(leaving); leaving = null; cur = { key: key, close: close }; return; }
      if (cur) { cur = { key: key, close: close }; return; }
      cur = { key: key, close: close };
      try { history.pushState({ phSheet: 1 }, ''); } catch (e) { /* history cannot be written here */ }
    }
    function closed(key) {
      if (!cur || cur.key !== key) return;
      cur = null;
      // A moment later, so a sheet that opens on the same tap can take the entry over.
      leaving = setTimeout(function () {
        leaving = null;
        if (history.state && history.state.phSheet) { popping = true; history.back(); }
      }, 0);
    }
    window.addEventListener('popstate', function (e) {
      if (popping) { popping = false; e.stopImmediatePropagation(); return; }
      if (cur) { var c = cur; cur = null; e.stopImmediatePropagation(); c.close(); }
    });
    // Coming back to this page from the next one: a sheet that was open when the person left is closed.
    window.addEventListener('pageshow', function (e) { if (e.persisted && cur) { var c = cur; cur = null; c.close(); } });
    // A link in an open sheet takes the place of the sheet's entry, so Back from the next page lands here.
    doc.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('.mega a[href], .slip a[href]');
      if (!a || !cur || e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.target === '_blank') return;
      if (!history.state || !history.state.phSheet || a.host !== location.host || a.getAttribute('href').charAt(0) === '#') return;
      e.preventDefault();
      location.replace(a.href);
    });
    return { opened: opened, closed: closed };
  })();

  // ---------- Research mode: a switch, and a first-visit choice ----------
  var rmDialog = $('[data-research-dialog]');
  function setResearch(mode, quiet) {
    root.setAttribute('data-research', mode);
    root.removeAttribute('data-research-new');
    doc.cookie = 'ph_research=' + mode + ';path=/;max-age=31536000;samesite=lax';
    $$('[data-research-toggle]').forEach(function (b) { b.setAttribute('aria-checked', mode === 'on' ? 'true' : 'false'); });
    // Sections hidden in the simple view leave the contents list, and come back with Research on.
    if (typeof foldDetails === 'function') foldDetails(doc);
    if (typeof buildToc === 'function') buildToc(doc);
    if (!quiet) toast(mode === 'on' ? 'Research mode on: every number shows its source' : 'Research mode off: the simple view');
  }
  function openResearch() {
    if (!rmDialog || rmDialog.open) return;
    if (typeof rmDialog.showModal === 'function') rmDialog.showModal(); else rmDialog.setAttribute('open', '');
    root.classList.add('sheet-open');
  }
  // Delegated: a report loaded after a run carries its own switch.
  doc.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-research-toggle]')) setResearch(root.getAttribute('data-research') === 'off' ? 'on' : 'off');
  });
  $$('[data-research-pick]').forEach(function (b) {
    b.addEventListener('click', function () { setResearch(b.getAttribute('data-research-pick')); });
  });
  doc.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-research-info]');
    if (b) { closeMega(); openResearch(); }
  });
  if (rmDialog) {
    // Closing without a choice (the close button, Escape, a tap outside) picks the simple view and does not ask
    // again. The toast says how to switch.
    rmDialog.addEventListener('close', function () {
      root.classList.remove('sheet-open');
      if (root.hasAttribute('data-research-new')) setResearch('off');
    });
    rmDialog.addEventListener('click', function (e) { if (e.target === rmDialog) rmDialog.close(); });
    if (root.hasAttribute('data-research-new') && !/[?&](q|kind|mint)=/.test(location.search) && body.getAttribute('data-page') !== 'error') {
      setTimeout(openResearch, 500);
    }
  }

  // ---------- Menu: every feature in one sheet ----------
  var mega = $('[data-mega]');
  var megaFrom = null;
  function closeMega() {
    if (!mega || mega.hidden) return;
    mega.hidden = true;
    root.classList.remove('mega-open');
    Sheet.closed('mega');
    if (megaFrom) megaFrom.focus();
  }
  function filterFeat(scope, q) {
    q = q.trim().toLowerCase();
    var any = false;
    $$('[data-feat-group]', scope).forEach(function (g) {
      var shown = 0;
      $$('[data-feat-item]', g).forEach(function (li) {
        var ok = !q || li.getAttribute('data-text').indexOf(q) !== -1;
        li.hidden = !ok;
        if (ok) shown++;
      });
      g.hidden = !shown;
      if (shown) any = true;
    });
    var none = $('[data-feat-none]', scope);
    if (none) none.hidden = any;
  }
  if (mega) {
    $$('[data-mega-open]').forEach(function (b) {
      b.addEventListener('click', function () {
        megaFrom = b;
        mega.hidden = false;
        root.classList.add('mega-open');
        Sheet.opened('mega', closeMega);
        var s = $('[data-mega-search]', mega);
        if (s && window.matchMedia('(hover: hover)').matches) s.focus();
      });
    });
    $('[data-mega-close]', mega).addEventListener('click', closeMega);
    mega.addEventListener('click', function (e) { if (e.target === mega) closeMega(); });
    doc.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeMega(); });
    var ms = $('[data-mega-search]', mega), quick = $('.mega-quick', mega);
    // While a search is typed, the shortcut chips step aside so the results sit right under the box.
    if (ms) ms.addEventListener('input', function () {
      filterFeat(mega, ms.value);
      if (quick) quick.hidden = ms.value.trim() !== '';
    });
  }
  // The Menu page has the same list with its own search box.
  var featSearch = $('[data-feat-search]');
  var featScope = $('[data-feat-scope]');
  if (featSearch && featScope) featSearch.addEventListener('input', function () { filterFeat(featScope, featSearch.value); });

  // ---------- theme ----------
  // The header button, and on phones the one in the Menu (the header has no room for it there).
  doc.addEventListener('click', function (e) {
    var tb = e.target.closest && e.target.closest('[data-theme-toggle]');
    if (!tb) return;
    var next = root.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
    root.setAttribute('data-theme', next);
    doc.cookie = 'ph_theme=' + next + ';path=/;max-age=31536000;samesite=lax';
    var meta = $('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', next === 'light' ? '#f8fbf9' : '#0a100d');
    $$('.theme-toggle').forEach(function (b) {
      b.setAttribute('aria-label', next === 'light' ? 'Switch to dark theme' : 'Switch to light theme');
      var use = b.querySelector('use');
      if (use) use.setAttribute('href', next === 'light' ? '#i-moon' : '#i-sun');
    });
  });

  // ---------- copy ----------
  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
    return new Promise(function (resolve, reject) {
      var ta = h('textarea', { readonly: true, style: 'position:fixed;top:-100px;opacity:0' });
      ta.value = text;
      body.appendChild(ta);
      ta.select();
      try { doc.execCommand('copy') ? resolve() : reject(); } catch (err) { reject(err); }
      body.removeChild(ta);
    });
  }
  doc.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b) return;
    copyText(b.getAttribute('data-copy')).then(function () { toast(b.getAttribute('data-copy-label') || 'Copied'); }, function () { toast('Copy failed. Select the text and copy it by hand.'); });
  });

  // ---------- a post with its sources (report pages) ----------
  function closePost(panel) {
    panel.hidden = true;
    var b = doc.querySelector('[aria-controls="' + panel.id + '"]');
    if (b) { b.setAttribute('aria-expanded', 'false'); b.focus(); }
  }
  doc.addEventListener('click', function (e) {
    var x = e.target.closest && e.target.closest('[data-post-close]');
    if (x) { var p = x.closest('[data-post-panel]'); if (p) closePost(p); return; }
    var b = e.target.closest && e.target.closest('[data-post]');
    if (!b) return;
    var panel = doc.getElementById(b.getAttribute('aria-controls'));
    if (!panel) return;
    if (!panel.hidden) { closePost(panel); return; }
    panel.hidden = false;
    b.setAttribute('aria-expanded', 'true');
    if (panel.getAttribute('data-loaded') === '1' || b.getAttribute('aria-busy') === 'true') return;
    var out = $('[data-post-body]', panel);
    clear(out);
    out.appendChild(h('p', { cls: 'post-status' }, icon('loader-circle', 'post-spin'), h('span', { text: 'Writing the post and checking every number against the report...' })));
    b.setAttribute('aria-busy', 'true');
    api('/api/post/' + encodeURIComponent(b.getAttribute('data-post'))).then(function (j) {
      b.removeAttribute('aria-busy');
      clear(out);
      if (!j || !j.ok) {
        out.appendChild(h('p', { cls: 'post-status is-error', text: (j && j.error) || 'The post could not be written. Try again in a moment.' }));
        return;
      }
      panel.setAttribute('data-loaded', '1');
      out.appendChild(h('pre', { cls: 'post-text', text: j.post }));
      out.appendChild(h('p', { cls: 'post-meta', text: j.chars + ' of 280 characters as X counts them. Every number in it is a figure from this report, and the link opens its sources.' }));
      var copyBtn = h('button', { type: 'button', cls: 'btn btn-secondary sm' }, icon('copy'), h('span', { text: 'Copy' }));
      copyBtn.addEventListener('click', function () {
        copyText(j.post).then(function () {
          var l = copyBtn.querySelector('span');
          l.textContent = 'Copied';
          copyBtn.classList.add('is-done');
          setTimeout(function () { l.textContent = 'Copy'; copyBtn.classList.remove('is-done'); }, 2200);
        }, function () { toast('Copy failed. Select the text and copy it by hand.'); });
      });
      out.appendChild(h('div', { cls: 'post-actions' }, copyBtn,
        h('a', { cls: 'btn btn-primary sm', href: j.intent, target: '_blank', rel: 'noopener' }, icon('external-link'), h('span', { text: 'Post on X' }))));
      if (j.thread && j.thread.length > 1) {
        var d = h('details', { cls: 'post-thread' }, h('summary', { text: 'As a thread of ' + j.thread.length + ' posts' }));
        j.thread.forEach(function (t, i) {
          d.appendChild(h('div', { cls: 'post-thread-item' },
            h('pre', { cls: 'post-text', text: t }),
            h('button', { type: 'button', cls: 'link-btn small', 'data-copy': t, 'data-copy-label': 'Post ' + (i + 1) + ' copied', text: 'Copy post ' + (i + 1) })));
        });
        out.appendChild(d);
      }
    });
  });
  doc.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var p = doc.querySelector('[data-post-panel]:not([hidden])');
    if (p) closePost(p);
  });

  // ---------- client id (watchlist ownership, no account) ----------
  function clientId() {
    var id = null;
    try { id = localStorage.getItem('ph_client'); } catch (e) { id = null; }
    if (!id || !/^[a-f0-9]{32}$/.test(id)) {
      var a = new Uint8Array(16);
      (window.crypto || window.msCrypto).getRandomValues(a);
      id = Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
      try { localStorage.setItem('ph_client', id); } catch (e) { /* private mode: id lives for this page */ }
    }
    return id;
  }

  // ---------- autonomous loop tick ----------
  if (body.hasAttribute('data-tick')) {
    setTimeout(function () {
      try {
        if (navigator.sendBeacon) navigator.sendBeacon('/api/tick', '');
        else fetch('/api/tick', { method: 'POST', keepalive: true });
      } catch (e) { /* the server schedule will catch up */ }
    }, 1500);
  }

  // ---------- evidence slip ----------
  var ledgers = typeof WeakMap !== 'undefined' ? new WeakMap() : null;
  var slip = $('.slip');
  var slipBackdrop = $('.slip-backdrop');
  var slipTrigger = null;
  function ledgerFor(el) {
    var scope = el.closest('[data-ledger-scope]');
    if (!scope) return null;
    if (ledgers && ledgers.has(scope)) return ledgers.get(scope);
    var script = scope.querySelector('script.ledger-data');
    if (!script) return null;
    var data;
    try { data = JSON.parse(script.textContent); } catch (e) { return null; }
    var map = { report: data.report, ev: {}, calls: {} };
    (data.evidence || []).forEach(function (x) { map.ev[x.id] = x; });
    (data.calls || []).forEach(function (x) { map.calls[x.id] = x; });
    if (ledgers) ledgers.set(scope, map);
    return map;
  }
  var SOURCE = { coingecko: 'CoinGecko API', 'solana-rpc': 'Solana RPC', jupiter: 'Jupiter', derived: 'Derived by Proofhound' };
  function closeSlip(restore) {
    if (!slip || slip.hidden) return;
    slip.hidden = true;
    if (slipBackdrop) slipBackdrop.hidden = true;
    root.classList.remove('sheet-open');
    Sheet.closed('slip');
    if (slipTrigger) {
      slipTrigger.setAttribute('aria-expanded', 'false');
      if (restore) slipTrigger.focus();
    }
    slipTrigger = null;
  }
  function openSlip(btn, id, L) {
    var ev = L.ev[id];
    if (!ev || !slip) return;
    if (slipTrigger && slipTrigger !== btn) slipTrigger.setAttribute('aria-expanded', 'false');
    slipTrigger = btn;
    btn.setAttribute('aria-expanded', 'true');
    var call = ev.call ? L.calls[ev.call] : null;
    $('.slip-id', slip).textContent = id + ', ' + (SOURCE[ev.source] || ev.source);
    var b = $('.slip-body', slip);
    clear(b);
    b.appendChild(h('p', { cls: 'slip-label', text: ev.label }));
    b.appendChild(h('p', { cls: 'slip-value', text: ev.display }));
    var dl = h('dl');
    function row(k, v) { if (v) { dl.appendChild(h('dt', { text: k })); dl.appendChild(typeof v === 'string' ? h('dd', { text: v }) : h('dd', null, v)); } }
    if (call) {
      row('Endpoint', h('code', { cls: 'mono', text: (call.method || 'GET') + ' ' + call.endpoint }));
      if (call.label) row('Call', call.id + ', ' + call.label);
    }
    if (ev.path) row(ev.formula ? 'Read from' : 'JSON path', h('code', { cls: 'mono', text: ev.path }));
    if (ev.formula) row('Formula', ev.formula);
    if (ev.inputs && ev.inputs.length) {
      var wrap = h('span');
      ev.inputs.forEach(function (x) { wrap.appendChild(h('button', { type: 'button', cls: 'cite', 'data-e': x, 'aria-label': 'Evidence ' + x, text: x })); });
      row('Inputs', wrap);
    }
    if (call) {
      var fetched = call.fetched_at ? call.fetched_at.replace('T', ' ').replace('Z', ' UTC') : '';
      row('Fetched', fetched + (call.cached ? ' (served from a ' + call.age + ' s old cache)' : ' (' + call.ms + ' ms)'));
    }
    if (ev.note) row('Note', ev.note);
    b.appendChild(dl);
    var actions = h('div', { cls: 'btn-row' });
    var raw = ev.call ? ev.call : (ev.inputs && ev.inputs.length && L.ev[ev.inputs[0]] && L.ev[ev.inputs[0]].call);
    if (raw && L.report) {
      var a = h('a', { cls: 'btn btn-secondary sm', href: '/r/' + L.report + '/raw/' + raw, target: '_blank', rel: 'noopener' }, icon('file-text'), h('span', { text: 'Open raw response' }));
      actions.appendChild(a);
    }
    if (call && call.docs) actions.appendChild(h('a', { cls: 'btn btn-ghost sm', href: call.docs, target: '_blank', rel: 'noopener' }, icon('external-link'), h('span', { text: 'Endpoint docs' })));
    b.appendChild(actions);
    slip.hidden = false;
    var mobile = window.innerWidth < 640;
    if (mobile) {
      if (slipBackdrop) slipBackdrop.hidden = false;
      slip.style.left = '';
      slip.style.top = '';
      // A sheet on a phone: the page behind stays still, and Back closes it.
      root.classList.add('sheet-open');
      Sheet.opened('slip', function () { closeSlip(false); });
      $('.slip-close', slip).focus();
    } else {
      var r = btn.getBoundingClientRect();
      var w = slip.offsetWidth, hgt = slip.offsetHeight;
      var left = Math.min(Math.max(12, r.left + window.scrollX - 20), window.scrollX + doc.documentElement.clientWidth - w - 12);
      var top = r.bottom + window.scrollY + 8;
      if (r.bottom + hgt + 16 > window.innerHeight && r.top - hgt - 8 > 0) top = r.top + window.scrollY - hgt - 8;
      slip.style.left = left + 'px';
      slip.style.top = top + 'px';
    }
  }
  doc.addEventListener('click', function (e) {
    var btn = e.target.closest && e.target.closest('.cite[data-e]');
    if (btn && !btn.classList.contains('cite-demo')) {
      e.preventDefault();
      var inSlip = slip && slip.contains(btn);
      var L = ledgerFor(inSlip && slipTrigger ? slipTrigger : btn);
      if (!L) return;
      if (!inSlip && slipTrigger === btn && !slip.hidden) { closeSlip(false); return; }
      openSlip(inSlip ? slipTrigger : btn, btn.getAttribute('data-e'), L);
      return;
    }
    if (slip && !slip.hidden && !slip.contains(e.target)) closeSlip(false);
  });
  if (slip) $('.slip-close', slip).addEventListener('click', function () { closeSlip(true); });
  if (slipBackdrop) slipBackdrop.addEventListener('click', function () { closeSlip(true); });
  doc.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSlip(true); });
  window.addEventListener('resize', function () { closeSlip(false); });

  // ---------- charts: crosshair + tooltip on pointer and keyboard ----------
  function initCharts(ctx) {
    $$('.chart[data-chart]', ctx).forEach(function (c) {
      if (c.__ph) return;
      c.__ph = true;
      var cfg;
      try { cfg = JSON.parse(c.getAttribute('data-chart')); } catch (e) { return; }
      var pts = cfg.points || [];
      if (pts.length < 2) return;
      var plot = $('.chart-plot', c);
      var vals = pts.map(function (p) { return p[1]; });
      var min = Math.min.apply(null, vals), max = Math.max.apply(null, vals);
      if (max === min) max = min * 1.01 + 1e-12;
      var pad = (max - min) * 0.12, lo = Math.max(0, min - pad), hi = max + pad;
      var cross = h('span', { cls: 'chart-cross', hidden: true });
      var dot = h('span', { cls: 'chart-hot', hidden: true });
      var tip = h('span', { cls: 'chart-tip', hidden: true });
      plot.appendChild(cross); plot.appendChild(dot); plot.appendChild(tip);
      var idx = pts.length - 1;
      function show(i) {
        idx = Math.max(0, Math.min(pts.length - 1, i));
        var x = idx / (pts.length - 1) * 100;
        var y = 100 - (pts[idx][1] - lo) / (hi - lo) * 100;
        cross.hidden = dot.hidden = tip.hidden = false;
        cross.style.left = x + '%';
        dot.style.left = x + '%'; dot.style.top = y + '%';
        clear(tip);
        var tv = pts[idx][1];
        tip.appendChild(h('strong', { text: cfg.kind === 'count' ? Math.round(tv).toLocaleString('en-US') : (cfg.kind === 'sol' ? (+tv.toFixed(4)).toLocaleString('en-US') + ' SOL' : (cfg.kind === 'pct' ? (tv > 0 ? '+' : (tv < 0 ? '-' : '')) + Math.abs(tv).toFixed(2) + '%' : usd(tv))) }));
        tip.appendChild(h('span', { text: utcDate(pts[idx][0], cfg.date === 'hour') }));
        var pw = plot.clientWidth, tw = tip.offsetWidth || 120;
        var px = Math.min(Math.max(x / 100 * pw, tw / 2), pw - tw / 2);
        tip.style.left = px + 'px';
      }
      function hide() { cross.hidden = dot.hidden = tip.hidden = true; }
      function fromEvent(e) {
        var r = plot.getBoundingClientRect();
        var x = (e.clientX - r.left) / r.width;
        show(Math.round(x * (pts.length - 1)));
      }
      plot.addEventListener('pointermove', fromEvent);
      plot.addEventListener('pointerdown', fromEvent);
      plot.addEventListener('pointerleave', hide);
      plot.addEventListener('focus', function () { show(idx); });
      plot.addEventListener('blur', hide);
      plot.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowLeft') { show(idx - 1); e.preventDefault(); }
        else if (e.key === 'ArrowRight') { show(idx + 1); e.preventDefault(); }
        else if (e.key === 'Home') { show(0); e.preventDefault(); }
        else if (e.key === 'End') { show(pts.length - 1); e.preventDefault(); }
      });
    });
  }
  initCharts(doc);

  // ---------- wide tables: the side that hides more columns fades out (CSS), a cue to swipe ----------
  function tableEdges(box) {
    var max = box.scrollWidth - box.clientWidth;
    box.classList.toggle('more-right', max > 2 && box.scrollLeft < max - 2);
    box.classList.toggle('more-left', max > 2 && box.scrollLeft > 2);
  }
  var tableSizes = window.ResizeObserver ? new ResizeObserver(function (list) { list.forEach(function (en) { tableEdges(en.target); }); }) : null;
  function watchTables(ctx) {
    var boxes = ctx.matches && ctx.matches('.table-scroll') ? [ctx] : $$('.table-scroll', ctx);
    boxes.forEach(function (box) {
      if (box.__edges) return;
      box.__edges = true;
      box.addEventListener('scroll', function () { tableEdges(box); }, { passive: true });
      if (tableSizes) tableSizes.observe(box);
      tableEdges(box);
    });
  }
  watchTables(doc);
  window.addEventListener('load', function () { $$('.table-scroll').forEach(tableEdges); });
  window.addEventListener('resize', function () { $$('.table-scroll').forEach(tableEdges); });
  // Tables that arrive later (a report after a run, chat answers, live market rows) are watched too.
  if (window.MutationObserver) {
    new MutationObserver(function (muts) {
      muts.forEach(function (m) {
        Array.prototype.forEach.call(m.addedNodes, function (n) { if (n.nodeType === 1 && (n.matches('.table-scroll') || n.querySelector('.table-scroll'))) watchTables(n); });
      });
    }).observe(body, { childList: true, subtree: true });
  }

  // ---------- the agent run (streamed) ----------
  var Run = (function () {
    var panel = $('#run');
    var result = $('#run-result');
    var timer = null, pollTimer = null, cancelled = false, current = null, t0 = 0, calls = 0, running = false;
    function available() { return !!panel; }
    function el(sel) { return panel ? $(sel, panel) : null; }
    function setStatus(s) { var x = el('[data-run-status]'); if (x) x.textContent = s; }
    function setBusy(b) {
      running = b;
      panel.setAttribute('aria-busy', b ? 'true' : 'false');
      $$('[data-run-btn], [data-run-scout], .wallet-form button[type="submit"]').forEach(function (btn) {
        if (b) { btn.setAttribute('aria-busy', 'true'); btn.setAttribute('disabled', ''); } else { btn.removeAttribute('aria-busy'); btn.removeAttribute('disabled'); }
      });
      var cancel = el('[data-run-cancel]');
      if (cancel) cancel.hidden = !b;
    }
    function stopClock() { if (timer) { clearInterval(timer); timer = null; } }
    // The steps show while the agent works and fold away once the result is in; the button brings them back.
    function fold(closed) {
      panel.classList.toggle('is-folded', closed);
      var b = el('[data-run-fold]');
      if (!b) return;
      b.setAttribute('aria-expanded', closed ? 'false' : 'true');
      var n = el('[data-trace]').children.length;
      el('[data-run-fold-word]').textContent = closed ? 'Show the ' + n + ' step' + (n === 1 ? '' : 's') : 'Hide the steps';
    }
    if (panel && el('[data-run-fold]')) el('[data-run-fold]').addEventListener('click', function () { fold(!panel.classList.contains('is-folded')); });
    function stepEl(s) {
      var trace = el('[data-trace]');
      var li = trace.querySelector('[data-step="' + s.id + '"]');
      var iconName = s.status === 'running' ? 'loader-circle' : (s.status === 'ok' ? 'circle-check' : (s.status === 'error' ? 'circle-x' : 'triangle-alert'));
      var fresh = !li, was = li ? li.className : '';
      if (!li) {
        li = h('li', { 'data-step': s.id });
        trace.appendChild(li);
      }
      li.className = 'step step-' + s.status;
      // A new step slides in; a step that just finished gives its icon a small settle.
      if (fresh) li.classList.add('is-new');
      else if (was.indexOf('step-running') !== -1 && s.status !== 'running') li.classList.add('is-settled');
      var chips = li.querySelector('.step-calls');
      clear(li);
      li.appendChild(icon(iconName));
      var text = h('span', { cls: 'step-text' }, h('span', { cls: 'step-label', text: s.label }));
      if (s.detail) text.appendChild(h('span', { cls: 'step-detail', text: s.detail }));
      if (chips) text.appendChild(chips);
      li.appendChild(text);
      li.appendChild(h('span', { cls: 'step-ms', text: s.status === 'running' ? 'working' : (s.ms + ' ms') }));
      if (s.status === 'running') setStatus(s.label + '...');
      return li;
    }
    function addCall(c) {
      calls++;
      var x = el('[data-run-calls]');
      if (x) x.textContent = calls + (calls === 1 ? ' API call' : ' API calls');
      var running = el('.step-running');
      if (!running) return;
      var box = running.querySelector('.step-calls');
      if (!box) { box = h('span', { cls: 'step-calls' }); running.querySelector('.step-text').appendChild(box); }
      var src = c.source === 'coingecko' ? 'CoinGecko' : (c.source === 'solana-rpc' ? 'Solana' : 'Jupiter');
      box.appendChild(h('span', { cls: 'call-chip' + (c.ok ? '' : ' bad'), title: c.label, text: c.id + ' ' + src + (c.cached ? ' cached' : '') }));
    }
    function showError(msg) {
      var box = el('[data-run-error]');
      box.hidden = false;
      box.textContent = msg;
      setStatus('Stopped');
    }
    function choose(d, params) {
      var box = el('[data-run-choose]');
      box.hidden = false;
      clear(box);
      box.appendChild(h('p', { text: d.note }));
      var list = h('div', { cls: 'choose-list' });
      (d.options || []).forEach(function (o) {
        var img = o.image && /^https:/.test(o.image) ? h('img', { cls: 'tok', src: o.image, alt: '', width: 28, height: 28, loading: 'lazy', referrerpolicy: 'no-referrer' }) : h('span', { cls: 'tok tok-empty', style: 'width:28px;height:28px' });
        var btn = h('button', { type: 'button', cls: 'choose-opt' }, img,
          h('span', null, h('span', { cls: 'cell-main', text: o.symbol + (o.listed ? '' : ' (not on CoinGecko index)') }), h('span', { cls: 'cell-sub', text: o.name + ', ' + shortAddr(o.mint, 5, 5) })),
          h('span', { cls: 'num small', text: usd(o.liq, true) + ' liq.' }));
        btn.addEventListener('click', function () { start({ kind: d.intent === 'move' ? 'move' : 'token', mint: o.mint, q: o.symbol }); });
        list.appendChild(btn);
      });
      box.appendChild(list);
      setStatus('Waiting for your choice');
    }
    function revealCites(scope) {
      var cites = $$('.prose .cite, .check-detail .cite', scope);
      if (reduceMotion) return;
      cites.forEach(function (c) { c.classList.add('cite-in'); });
      cites.forEach(function (c, i) { setTimeout(function () { c.classList.add('cite-on'); }, Math.min(i * 40, 320)); });
    }
    function loadReport(id) {
      setStatus('Opening the report...');
      loadStart();
      fetch('/r/' + id + '?fragment=1', { headers: { Accept: 'text/html' } }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.text();
      }).then(function (html) {
        loadEnd();
        result.innerHTML = html; // our own server-rendered, escaped HTML
        result.hidden = false;
        initCharts(result);
        bindRunLinks(result);
        bindWatchButtons(result);
        revealCites(result);
        foldDetails(result);
        buildToc(result);
        glossary(result);
        fold(true);
        var title = $('.rep-title', result);
        if (history.pushState && body.getAttribute('data-page') === 'home') history.pushState({ report: id }, '', '/r/' + id);
        if (title) { title.setAttribute('tabindex', '-1'); }
        var top = result.getBoundingClientRect().top + window.scrollY - 64;
        window.scrollTo({ top: top, behavior: reduceMotion ? 'auto' : 'smooth' });
        if (title) setTimeout(function () { title.focus({ preventScroll: true }); }, reduceMotion ? 0 : 400);
        setStatus('Done');
      }).catch(function () { loadEnd(); location.assign('/r/' + id); });
    }
    function handle(type, data, params) {
      if (type === 'step') stepEl(data);
      else if (type === 'call') addCall(data);
      else if (type === 'choose') { choose(data, params); finish(false); }
      else if (type === 'error') { showError(data.message || 'The agent stopped.'); finish(false); }
      else if (type === 'done') { finish(true); var s = el('[data-run-clock]'); if (s) s.textContent = (data.ms / 1000).toFixed(1) + ' s'; loadReport(data.id); }
    }
    function finish() { stopClock(); setBusy(false); loadEnd(); if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; } }
    function parseBlock(block, params) {
      var type = 'message', data = '';
      block.split(/\r?\n/).forEach(function (line) {
        if (line.indexOf('event:') === 0) type = line.slice(6).trim();
        else if (line.indexOf('data:') === 0) data += line.slice(5).trim();
      });
      if (!data) return;
      var obj;
      try { obj = JSON.parse(data); } catch (e) { return; }
      handle(type, obj, params);
    }
    function start(params) {
      if (!panel) {
        var qs = new URLSearchParams();
        Object.keys(params).forEach(function (k) { if (params[k]) qs.set(k, params[k]); });
        location.assign('/?' + qs.toString());
        return;
      }
      if (running) { cancelled = true; if (pollTimer) clearTimeout(pollTimer); }
      closeSlip(false);
      panel.hidden = false;
      clear(el('[data-trace]'));
      fold(false);
      el('[data-run-choose]').hidden = true;
      el('[data-run-error]').hidden = true;
      result.hidden = true;
      clear(result);
      var verb = el('[data-run-verb]');
      var verbs = { scout: 'Screening', wallet: 'Scanning', move: 'Explaining', guard: 'Checking a buy of', compare: 'Comparing', brief: 'Writing', backtest: 'Testing the rules on', postmortem: 'Looking into the crash of', narrative: 'Scanning', depeg: 'Checking', news: 'Reading', aitrade: 'Running' };
      if (verb) verb.textContent = verbs[params.kind] || 'Checking';
      var fixedQ = { scout: 'new Solana tokens', brief: "today's summary", narrative: 'hot themes on Solana', depeg: 'stablecoins and staking tokens', news: 'the latest crypto news', aitrade: 'the AI robot' };
      el('[data-run-q]').textContent = fixedQ[params.kind] || params.q || shortAddr(params.mint || params.address || '', 6, 6);
      calls = 0;
      el('[data-run-calls]').textContent = '0 API calls';
      setStatus('Starting...');
      setBusy(true);
      loadStart();
      t0 = Date.now();
      stopClock();
      timer = setInterval(function () { var c = el('[data-run-clock]'); if (c) c.textContent = ((Date.now() - t0) / 1000).toFixed(1) + ' s'; }, 100);
      var top = panel.getBoundingClientRect().top + window.scrollY - 72;
      if (Math.abs(window.scrollY - top) > 40) window.scrollTo({ top: top, behavior: reduceMotion ? 'auto' : 'smooth' });
      var qs = new URLSearchParams();
      Object.keys(params).forEach(function (k) { if (params[k] !== undefined && params[k] !== null && params[k] !== '') qs.set(k, params[k]); });
      cancelled = false;
      current = null;
      var mine = {};
      current = mine;
      fetch('/api/run?' + qs.toString(), { headers: { Accept: 'application/json', 'X-Client-Id': clientId() }, cache: 'no-store' }).then(readJson).then(function (j) {
        if (cancelled || current !== mine) return;
        if (!j.ok || !j.token) { showError(j.error || 'The agent could not start.'); finish(); return; }
        mine.token = j.token;
        poll(j.token, 0, params, 0);
      }).catch(function () {
        showError('Could not reach the agent. Check your connection and try again.');
        finish();
      });
    }
    // Poll the job for new steps. Works through proxies that buffer streams.
    function poll(token, since, params, fails) {
      if (cancelled || !current || current.token !== token) return;
      fetch('/api/run/' + token + '?since=' + since, { headers: { Accept: 'application/json' }, cache: 'no-store' }).then(function (r) {
        if (r.status === 0 || r.status === 429 || r.status >= 500) throw new Error('busy');
        return readJson(r);
      }).then(function (j) {
        if (cancelled || !current || current.token !== token) return;
        if (!j.ok) { showError(j.error || 'The run was lost.'); finish(); return; }
        var last = since, terminal = false;
        j.events.forEach(function (ev) {
          last = ev.seq;
          if (ev.type === 'done' || ev.type === 'error' || ev.type === 'choose') terminal = true;
          handle(ev.type, ev.data, params);
        });
        if (!terminal) pollTimer = setTimeout(function () { poll(token, last, params, 0); }, j.events.length ? 220 : 380);
      }).catch(function () {
        if (cancelled) return;
        if (fails < 6) pollTimer = setTimeout(function () { poll(token, since, params, fails + 1); }, 700 + fails * 300);
        else { showError('Lost contact with the agent. The report may still finish: check Recent reports in a minute.'); finish(); }
      });
    }
    if (panel) {
      el('[data-run-cancel]').addEventListener('click', function () { cancelled = true; setStatus('Stopped by you'); finish(); });
    }
    return { start: start, available: available };
  })();

  // ---------- words explained: tap a dotted word for a plain explanation ----------
  // The list comes from src/Glossary.php (the same one the bot's /words and the /words page use). In each part
  // of a page, the first use of each word becomes a button; tapping it opens a short explanation.
  var WORDS = null;
  try { WORDS = JSON.parse(($('#ph-words') || {}).textContent || 'null'); } catch (e) { WORDS = null; }
  var TERM_SKIP = 'a, button, code, pre, kbd, .cite, .mono, input, textarea, select, label, h1, h2, h3, h4, h5, summary, header, nav, .tabbar, .mega, .term, .chip, .pill, .badge, .decision, script, style, svg, time, th, [data-no-terms], .words-page, .ask, .suggest, .term-pop, .foot, .acct-pill, .rep-kind, .cell-main, .cell-sub, .kpi, .page-links, .run, .trace, .msg-user, .page-search, dialog';
  var termEntries = WORDS ? Object.keys(WORDS).map(function (k) {
    var ws = WORDS[k][2].slice().sort(function (a, b) { return b.length - a.length; });
    var re = new RegExp('(^|[^A-Za-z0-9-])(' + ws.map(function (w) { return w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('|') + ')(?![A-Za-z0-9-])', 'i');
    return { key: k, re: re, len: ws[0].length };
  }).sort(function (a, b) { return b.len - a.len; }) : [];
  // A word button or a source tag keeps the punctuation right after it on its line. A button is a box the
  // browser may break after, which started lines with ". It trades at" or "'s onchain price".
  var TRAIL = /^(?:'s\b|[.,;:!?)\]"]+)/;
  function glue(ctx) {
    $$('.term, .prose .cite, .check-detail .cite, .ck-d .cite', ctx).forEach(function (el) {
      if (!el.parentNode || el.parentNode.classList.contains('nb')) return;
      var n = el.nextSibling;
      // A word followed by its tags ("trust score [E5].") keeps the tags and the full stop with it.
      while (n && n.nodeType === 1 && (n.classList.contains('cite') || n.classList.contains('cite-gap'))) n = n.nextSibling;
      if (!n || n.nodeType !== 3) return;
      var m = TRAIL.exec(n.nodeValue);
      if (!m) return;
      n.splitText(m[0].length);
      var box = h('span', { cls: 'nb' });
      el.parentNode.insertBefore(box, el);
      for (var x = el; x;) { var next = x.nextSibling; box.appendChild(x); if (x === n) break; x = next; }
    });
  }
  function glossary(root) {
    if (!root) return;
    if (termEntries.length) markTerms(root);
    glue(root);
  }
  function markTerms(root) {
    var walker = doc.createTreeWalker(root, NodeFilter.SHOW_TEXT, { acceptNode: function (n) {
      if (!n.nodeValue || n.nodeValue.trim().length < 2) return NodeFilter.FILTER_REJECT;
      var p = n.parentElement;
      return p && !p.closest(TERM_SKIP) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT;
    } });
    var nodes = [], marked = 0;
    while (walker.nextNode()) nodes.push(walker.currentNode);
    marked = $$('.term', root).length;
    termEntries.forEach(function (e) {
      if (marked >= 30 || root.querySelector('.term[data-term="' + e.key + '"]')) return;
      for (var i = 0; i < nodes.length; i++) {
        var n = nodes[i];
        if (!n.parentNode) continue;
        var m = e.re.exec(n.nodeValue);
        if (!m) continue;
        var at = m.index + m[1].length;
        var word = n.splitText(at);
        var rest = word.splitText(m[2].length);
        var b = h('button', { type: 'button', cls: 'term', 'data-term': e.key, 'aria-haspopup': 'dialog', 'aria-expanded': 'false', text: m[2] });
        word.parentNode.replaceChild(b, word);
        nodes.splice(i + 1, 0, rest);
        marked++;
        break;
      }
    });
  }
  var termPop = null, termFrom = null;
  function closeTerm(focusBack) {
    if (!termPop || termPop.hidden) return;
    termPop.hidden = true;
    if (termFrom) { termFrom.setAttribute('aria-expanded', 'false'); if (focusBack) termFrom.focus(); }
    termFrom = null;
  }
  function openTerm(btn) {
    var w = WORDS && WORDS[btn.getAttribute('data-term')];
    if (!w) return;
    if (!termPop) {
      termPop = h('div', { cls: 'term-pop', role: 'dialog', 'aria-labelledby': 'term-pop-h', hidden: true },
        h('div', { cls: 'term-pop-top' }, h('p', { cls: 'term-pop-h', id: 'term-pop-h' }), h('button', { type: 'button', cls: 'icon-btn sm', 'aria-label': 'Close the explanation', 'data-term-close': '' }, icon('x'))),
        h('p', { cls: 'term-pop-b' }),
        h('a', { cls: 'term-pop-more', href: '/words' }, 'All words explained'));
      doc.body.appendChild(termPop);
    }
    if (termFrom) termFrom.setAttribute('aria-expanded', 'false');
    termFrom = btn;
    btn.setAttribute('aria-expanded', 'true');
    $('.term-pop-h', termPop).textContent = w[0];
    $('.term-pop-b', termPop).textContent = w[1];
    $('.term-pop-more', termPop).setAttribute('href', '/words#w-' + btn.getAttribute('data-term'));
    termPop.hidden = false;
    // Wide screens: under the word. Phones: a sheet above the tab bar (CSS), so it never covers the word's line.
    if (window.matchMedia('(min-width: 641px)').matches) {
      var r = btn.getBoundingClientRect(), pw = termPop.offsetWidth;
      termPop.style.left = Math.max(12, Math.min(window.innerWidth - pw - 12, r.left + window.scrollX - 16)) + 'px';
      termPop.style.top = (r.bottom + window.scrollY + 8) + 'px';
    } else {
      termPop.style.left = '';
      termPop.style.top = '';
    }
    $('[data-term-close]', termPop).focus({ preventScroll: true });
  }
  doc.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('.term');
    if (t) { e.preventDefault(); if (termFrom === t && !termPop.hidden) closeTerm(false); else openTerm(t); return; }
    if (termPop && !termPop.hidden && (e.target.closest('[data-term-close]') || !e.target.closest('.term-pop'))) closeTerm(!!e.target.closest('[data-term-close]'));
  });
  doc.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeTerm(true); });
  glossary($('main'));
  // The /words page: search the list.
  var wordsSearch = $('[data-words-search]');
  if (wordsSearch) wordsSearch.addEventListener('input', function () {
    var q = wordsSearch.value.trim().toLowerCase(), any = false;
    $$('[data-words-group]').forEach(function (g) {
      var shown = 0;
      $$('[data-words-item]', g).forEach(function (it) { var ok = !q || it.getAttribute('data-text').indexOf(q) !== -1; it.hidden = !ok; if (ok) shown++; });
      g.hidden = !shown;
      if (shown) any = true;
    });
    $('[data-words-none]').hidden = any;
  });

  // ---------- the simple view folds the details of a long report ----------
  // A newcomer gets the answer, the first sections, what would change the verdict, the scorecard and a way to
  // ask; the rest (market tables, pools, holders, peers, receipts) sits behind one button. Research mode shows all.
  var FOLD_KEEP = /^(What would change this verdict|What it means|Ask about this report|Scorecard|Buy after the check|Check before you buy)/;
  var FOLD_SIDE = /^(Receipt on Solana|Verdict saved on Solana|Team wallet)/;
  function foldDetails(ctx) {
    $$('.report', ctx).forEach(function (rep) {
      var simple = root.getAttribute('data-research') === 'off';
      var main = $$('.rep-main > section.rep-sec', rep).filter(function (s) { return !s.classList.contains('ledger'); });
      var heading = function (s) { var h2 = $('h2', s); return h2 ? h2.textContent.trim() : ''; };
      var fold = main.slice(3).filter(function (s) { return !FOLD_KEEP.test(heading(s)); });
      $$('.rep-side > section', rep).forEach(function (s) { if (FOLD_SIDE.test(heading(s))) fold.push(s); });
      var btnWrap = $('.fold-more', rep);
      // Only long reports fold: in a short one every section is part of the answer.
      var content = main.filter(function (s) { return !s.classList.contains('ask-box'); }).length;
      if (!simple || content < 8 || fold.length < 4) {
        rep.classList.remove('details-folded');
        if (btnWrap) btnWrap.hidden = true;
        return;
      }
      fold.forEach(function (s) { s.classList.add('fold-detail'); });
      if (!btnWrap) {
        var b = h('button', { type: 'button', cls: 'btn btn-secondary fold-btn', 'aria-expanded': 'false' }, icon('chevron-down'), h('span', { cls: 'fold-word' }));
        btnWrap = h('div', { cls: 'fold-more' }, b, h('p', { cls: 'fold-note small muted', text: 'Market tables, pools, holders, receipts and the rest. Research mode always shows everything.' }));
        var lastKept = main.filter(function (s) { return !s.classList.contains('fold-detail'); }).filter(function (s) { return !s.classList.contains('ask-box'); }).pop();
        var ask = $('.rep-main > section.ask-box', rep);
        if (ask) ask.parentNode.insertBefore(btnWrap, ask);
        else if (lastKept) lastKept.parentNode.insertBefore(btnWrap, lastKept.nextSibling);
        else $('.rep-main', rep).appendChild(btnWrap);
        b.addEventListener('click', function () {
          var before = b.getBoundingClientRect().top;
          var open = rep.classList.toggle('details-open');
          b.setAttribute('aria-expanded', open ? 'true' : 'false');
          $('.fold-word', b).textContent = open ? 'Hide the details' : 'Show all the details (' + $$('.fold-detail', rep).length + ' more sections)';
          buildToc(rep.parentNode || doc);
          // Folding removes thousands of pixels above the button: keep the button where the finger is, or a phone
          // without scroll anchoring (Safari) is left in the footer.
          if (!open) {
            var moved = b.getBoundingClientRect().top - before;
            if (Math.abs(moved) > 1) window.scrollTo(0, window.scrollY + moved);
          }
        });
      }
      btnWrap.hidden = false;
      rep.classList.add('details-folded');
      var fb = $('.fold-btn', btnWrap);
      if (!rep.classList.contains('details-open')) $('.fold-word', fb).textContent = 'Show all the details (' + fold.length + ' more sections)';
    });
  }
  foldDetails(doc);

  // ---------- report contents: a list of the sections, each a jump link ----------
  // Which sections show is read from the classes first. On a first visit the stylesheet can still be loading
  // when this runs, and then every section looks visible to the layout check.
  function cssReady() { return !!window.getComputedStyle(root).getPropertyValue('--gutter'); }
  function buildToc(ctx) {
    var simple = root.getAttribute('data-research') === 'off';
    $$('.report', ctx).forEach(function (rep) {
      var old = $('.rep-toc', rep);
      if (old) old.parentNode.removeChild(old);
      var folded = simple && rep.classList.contains('details-folded') && !rep.classList.contains('details-open');
      var heads = $$('.rep-main h2, .rep-side .panel-title', rep).filter(function (hd) {
        if (hd.classList.contains('sr') || hd.textContent.trim() === '' || hd.closest('[hidden]')) return false;
        if (folded && hd.closest('.fold-detail')) return false;
        if (simple && hd.closest('.rep-sec.ledger, .chart-table, .ledger-only')) return false;
        return hd.offsetParent !== null;
      });
      if (heads.length < 3) return;
      var rid = rep.getAttribute('data-report') || 'r';
      var list = h('ol', { cls: 'toc-list' });
      heads.forEach(function (hd, i) {
        if (!hd.id) hd.id = 'sec-' + rid + '-' + (i + 1);
        hd.classList.add('toc-target');
        var a = h('a', { href: '#' + hd.id, text: hd.textContent.trim() });
        a.addEventListener('click', function (e) {
          e.preventDefault();
          // A section folded away in the simple view opens the details first, so the jump always lands.
          var r = hd.closest('.report');
          if (hd.closest('.fold-detail') && r && r.classList.contains('details-folded') && !r.classList.contains('details-open')) {
            var fb = $('.fold-btn', r);
            if (fb) fb.click();
          }
          var fd = hd.closest('details');
          if (fd && !fd.open) fd.open = true;
          hd.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' });
          hd.setAttribute('tabindex', '-1');
          hd.focus({ preventScroll: true });
          if (history.replaceState) history.replaceState(null, '', '#' + hd.id);
        });
        list.appendChild(h('li', null, a));
      });
      var nav = h('nav', { cls: 'rep-toc' },
        h('details', { open: window.matchMedia('(min-width: 768px)').matches ? '' : null },
          h('summary', null, icon('list-ordered'), h('span', { text: 'Contents' }), h('span', { cls: 'toc-n', text: heads.length + ' sections' })),
          list));
      nav.setAttribute('aria-label', 'Contents of this report');
      // After the answer and its next steps, never before them.
      var slot = $('[data-toc-slot]', rep), grid = $('.rep-grid', rep);
      if (slot) slot.appendChild(nav);
      else if (grid) grid.parentNode.insertBefore(nav, grid);
    });
  }
  buildToc(doc);
  if (!cssReady()) window.addEventListener('load', function () { buildToc(doc); });

  function bindRunLinks(ctx) {
    $$('[data-run-link]', ctx).forEach(function (a) {
      if (a.__ph) return;
      a.__ph = true;
      a.addEventListener('click', function (e) {
        if (!Run.available() || e.metaKey || e.ctrlKey) return;
        e.preventDefault();
        Run.start({ kind: a.getAttribute('data-kind'), mint: a.getAttribute('data-mint') });
      });
    });
  }
  bindRunLinks(doc);
  window.addEventListener('popstate', function () { if (body.getAttribute('data-page') === 'home') location.reload(); });

  // Home form, examples and deep links (?q=, ?kind=, ?mint=).
  var form = $('[data-run-form]');
  if (form) {
    var input = $('#ask-q', form);
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var q = input.value.trim();
      if (!q) { input.focus(); input.setAttribute('aria-invalid', 'true'); $('#ask-hint').textContent = 'Type a ticker, a token or wallet address, or a question first.'; return; }
      input.removeAttribute('aria-invalid');
      Run.start({ q: q });
    });
    $$('[data-example]', form).forEach(function (b) {
      b.addEventListener('click', function () {
        if (b.hasAttribute('data-bare') || b.getAttribute('data-kind') === 'scout' || b.getAttribute('data-kind') === 'brief') { Run.start({ kind: b.getAttribute('data-kind') }); return; }
        input.value = b.getAttribute('data-example');
        Run.start({ q: input.value });
      });
    });
    var sp = new URLSearchParams(location.search);
    if (sp.get('q') || sp.get('mint') || sp.get('kind')) {
      var params = { q: sp.get('q') || '', kind: sp.get('kind') || '', mint: sp.get('mint') || '', address: sp.get('address') || '' };
      if (params.q) input.value = params.q;
      if (history.replaceState) history.replaceState(null, '', '/');
      Run.start(params);
    }
  }
  doc.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-run-params]');
    if (!b) return;
    var p;
    try { p = JSON.parse(b.getAttribute('data-run-params')); } catch (err) { return; }
    Run.start(p);
  });
  var scoutBtn = $('[data-run-scout]');
  if (scoutBtn) scoutBtn.addEventListener('click', function () { Run.start({ kind: 'scout' }); });

  // ---------- market pulse (home) ----------
  var pulse = $('#pulse');
  function loadPulse() {
    api('/api/pulse').then(function (p) {
      var err = $('[data-pulse-error]', pulse);
      if (!p || !p.fetched_at) { err.hidden = false; clear(err); err.appendChild(doc.createTextNode('Live market data did not load. ')); var rb = h('button', { type: 'button', cls: 'btn btn-ghost sm', text: 'Try again' }); rb.addEventListener('click', loadPulse); err.appendChild(rb); return; }
      err.hidden = true;
      $('[data-pulse-time]', pulse).textContent = 'Updated ' + p.fetched_at.slice(11, 16) + ' UTC, refreshes every minute';
      var k = $('[data-pulse-kpis]', pulse);
      clear(k);
      function kpi(label, value, change) {
        k.appendChild(h('div', { cls: 'kpi' }, h('p', { cls: 'kpi-label', text: label }), h('p', { cls: 'kpi-value', text: value }), change === undefined ? null : h('p', null, chgEl(change), h('span', { cls: 'muted small', text: ' 24h' }))));
      }
      if (p.sol) kpi('SOL price', usd(p.sol.price), p.sol.chg24);
      var shown = 0;
      (p.sectors || []).forEach(function (s) { if (s.id !== 'token-2022' && s.mcap && shown < 2) { shown++; kpi(s.name + ' market cap', usd(s.mcap, true), s.chg24); } });
      if (shown < 2 && p.sol && p.sol.vol) kpi('SOL 24h trading volume', usd(p.sol.vol, true));
      if (p.global) kpi('All crypto market cap', usd(p.global.mcap, true), p.global.chg24);
      arrive(k);
      var tb = $('[data-pulse-trending] tbody', pulse);
      clear(tb);
      (p.trending || []).slice(0, 8).forEach(function (t) {
        var img = t.image && /^https:/.test(t.image) ? h('img', { cls: 'tok', src: t.image, alt: '', width: 24, height: 24, loading: 'lazy', decoding: 'async', referrerpolicy: 'no-referrer' }) : h('span', { cls: 'tok tok-empty tok-letter', style: 'width:24px;height:24px;font-size:11px', text: String(t.symbol || '').replace(/^[^A-Za-z0-9]+/, '').charAt(0).toUpperCase() });
        var btn = h('button', { type: 'button', cls: 'btn btn-ghost sm act' }, icon('search'), h('span', { cls: 'act-label', text: 'Check' }));
        // The token itself is a link too: it runs the token check and lands on its report page.
        var tokCell = h('span', { cls: 'cell-tok' }, img, h('span', null, h('span', { cls: 'cell-main', text: t.symbol }), h('span', { cls: 'cell-sub', text: t.dex + (t.age_h !== null && t.age_h < 72 ? ', ' + Math.round(t.age_h) + 'h old' : '') })));
        if (t.mint) {
          var tokLink = h('a', { cls: 'cell-link', href: '/?kind=token&mint=' + encodeURIComponent(t.mint) }, tokCell);
          tokLink.setAttribute('aria-label', 'Check ' + t.symbol);
          tokLink.addEventListener('click', function (e) { if (e.metaKey || e.ctrlKey || !Run.available()) return; e.preventDefault(); Run.start({ kind: 'token', mint: t.mint, q: t.symbol }); });
          tokCell = tokLink;
        }
        btn.setAttribute('aria-label', 'Check ' + t.symbol);
        btn.addEventListener('click', function () { Run.start({ kind: 'token', mint: t.mint, q: t.symbol }); });
        tb.appendChild(h('tr', null,
          h('td', null, tokCell),
          h('td', { cls: 'num', text: usd(t.price) }),
          h('td', { cls: 'num' }, chgEl(t.chg24)),
          h('td', { cls: 'num hide-sm', text: usd(t.liq, true) }),
          h('td', { cls: 'num hide-sm', text: usd(t.vol24, true) }),
          h('td', { cls: 'num' }, t.mint ? btn : null)));
      });
      arrive(tb);
      var ins = $('[data-pulse-insights]', pulse);
      clear(ins);
      (p.insights || []).slice(0, 5).forEach(function (i) {
        ins.appendChild(h('li', null, h('p', { cls: 'ins-title', text: i.title }), h('p', { cls: 'ins-desc', text: i.description }), h('p', { cls: 'ins-meta', text: (i.posted_at ? utcDate(i.posted_at) : '') + (i.coins && i.coins.length ? ', ' + i.coins.slice(0, 3).join(', ') : '') })));
      });
    });
  }
  if (pulse) {
    loadPulse();
    setInterval(function () { if (!doc.hidden) loadPulse(); }, 60000);
  }

  // ---------- watchlist ----------
  function watchHeaders() { return { 'Content-Type': 'application/json', 'X-Client-Id': clientId() }; }
  $$('[data-tg-link]').forEach(function (a) { a.href = a.getAttribute('data-tg-link') + '?start=l_' + clientId(); });
  function bindWatchButtons(ctx) {
    $$('[data-watch]', ctx).forEach(function (b) {
      if (b.__ph) return;
      b.__ph = true;
      b.addEventListener('click', function () {
        b.setAttribute('aria-busy', 'true');
        api('/api/watch', { method: 'POST', headers: watchHeaders(), body: JSON.stringify({ q: b.getAttribute('data-watch') }) }).then(function (r) {
          b.removeAttribute('aria-busy');
          if (r.ok) { toast((r.symbol || 'Token') + ' added to your alerts. The agent checks it on schedule.'); var s = b.querySelector('span'); if (s) s.textContent = 'Alert set'; }
          else toast(r.error || 'Could not add it to your alerts.');
        });
      });
    });
  }
  bindWatchButtons(doc);

  var wList = $('[data-watch-list]');
  function renderWatch(r) {
    var list = $('[data-watch-list]'), alerts = $('[data-watch-alerts]');
    clear(list); clear(alerts);
    if (!r.ok) { list.appendChild(h('p', { cls: 'empty', text: r.error || 'Your alerts did not load.' })); return; }
    var next = $('[data-watch-next]');
    if (next) next.textContent = r.stream && r.stream.on ? 'Live: streaming ' + r.stream.mints + ' tokens over the CoinGecko WebSocket (' + r.stream.ticks + ' ticks in the last minute), plus a full check every ' + r.interval_min + ' minutes' : 'Checked every ' + r.interval_min + ' minutes';
    if (!r.items.length) list.appendChild(h('p', { cls: 'empty', text: 'No token alerts yet. Add a token with the form, or press Alert me on any report.' }));
    r.items.forEach(function (w) {
      var now = w.last_state || {}, base = w.baseline || {};
      var since = base.price && now.price ? (now.price / base.price - 1) * 100 : null;
      var img = w.image && /^https:/.test(w.image) ? h('img', { cls: 'tok', src: w.image, alt: '', width: 28, height: 28, loading: 'lazy', referrerpolicy: 'no-referrer' }) : h('span', { cls: 'tok tok-empty', style: 'width:28px;height:28px' });
      var del = h('button', { type: 'button', cls: 'icon-btn sm', 'aria-label': 'Remove the alert for ' + w.symbol }, icon('trash-2'));
      del.addEventListener('click', function () {
        api('/api/watch/' + w.id, { method: 'DELETE', headers: watchHeaders() }).then(function (x) { if (x.ok) { toast('Removed ' + w.symbol); loadWatch(); } else toast('Could not remove it. Try again.'); });
      });
      var inv = h('a', { cls: 'icon-btn sm', href: '/?q=' + encodeURIComponent(w.mint), 'aria-label': 'Check ' + w.symbol }, icon('search'));
      list.appendChild(h('div', { cls: 'watch-row' }, img,
        h('div', null, h('span', { cls: 'cell-main', text: w.symbol + ', ' + w.name }),
          h('span', { cls: 'watch-meta', text: 'Alerts at ' + w.rules.move_pct + '% move or ' + w.rules.liq_drop_pct + '% liquidity drop, checked ' + (w.last_check ? ago(w.last_check) : 'soon') }),
          h('span', { cls: 'watch-actions' }, inv, del)),
        h('div', { cls: 'watch-price' }, h('strong', { text: usd(now.price) }), h('span', { cls: 'watch-meta' }, chgEl(since), doc.createTextNode(' since added')), h('span', { cls: 'watch-meta', text: 'Liquidity ' + usd(now.liq, true) }))));
    });
    if (r.items.length) arrive(list);
    var wl = $('[data-watch-wallets]');
    if (wl) {
      clear(wl);
      var wn = $('[data-wallet-next]');
      if (wn) wn.textContent = 'Checked every ' + r.wallet_interval_min + ' minutes';
      if (!r.wallets || !r.wallets.length) wl.appendChild(h('p', { cls: 'empty', text: 'No wallet alerts yet.' }));
      (r.wallets || []).forEach(function (w) {
        var st = w.last_state || {};
        var del = h('button', { type: 'button', cls: 'icon-btn sm', 'aria-label': 'Remove the alert for ' + shortAddr(w.address) }, icon('trash-2'));
        del.addEventListener('click', function () { api('/api/watch-wallet/' + w.id, { method: 'DELETE', headers: watchHeaders() }).then(function (x) { if (x.ok) { toast('Removed the alert for ' + shortAddr(w.address)); loadWatch(); } }); });
        var lvl = st.level ? h('span', { cls: 'lvl lvl-' + String(st.level).toLowerCase() }, h('span', { cls: 'lvl-word', text: st.level + ' risk' })) : null;
        wl.appendChild(h('div', { cls: 'wwatch-row' },
          h('div', null, h('span', { cls: 'cell-main mono', text: shortAddr(w.address, 6, 6) }),
            h('span', { cls: 'watch-meta', text: 'Value ' + usd(st.total, true) + ', cash buffer ' + w.policy.stable_min + '%, at most ' + w.policy.single_max + '% in one token, checked ' + (w.last_check ? ago(w.last_check) : 'soon') }),
            st.run_id ? h('a', { cls: 'link-arrow', href: '/r/' + st.run_id }, doc.createTextNode('Latest scan '), icon('arrow-up-right')) : null),
          h('div', { cls: 'watch-actions' }, lvl, del)));
      });
    }
    var cl = $('[data-copy-wallets]');
    if (cl) {
      clear(cl);
      var cn = $('[data-copy-next]');
      if (cn) cn.textContent = 'Read every ' + r.interval_min + ' minutes';
      if (!r.copy || !r.copy.length) cl.appendChild(h('p', { cls: 'empty', text: 'You do not follow any wallet\'s buys yet.' }));
      (r.copy || []).forEach(function (c) {
        var del = h('button', { type: 'button', cls: 'icon-btn sm', 'aria-label': 'Stop following the buys of ' + shortAddr(c.wallet) }, icon('trash-2'));
        del.addEventListener('click', function () { api('/api/copy-watch/' + c.id, { method: 'DELETE', headers: watchHeaders() }).then(function (x) { if (x.ok) { toast('Stopped following ' + shortAddr(c.wallet)); loadWatch(); } else toast(x.error || 'Could not remove it. Try again.'); }); });
        cl.appendChild(h('div', { cls: 'wwatch-row' },
          h('div', null, h('span', { cls: 'cell-main mono', text: c.label ? c.label + ', ' + shortAddr(c.wallet) : shortAddr(c.wallet, 6, 6) }),
            h('span', { cls: 'watch-meta', text: (c.last_ts ? 'Last trade seen ' + ago(c.last_ts) : 'First read soon') + ', checked ' + (c.last_check ? ago(c.last_check) : 'soon') }),
            h('a', { cls: 'link-arrow', href: '/?kind=trades&mint=' + encodeURIComponent(c.wallet) }, doc.createTextNode('Its trades '), icon('arrow-up-right'))),
          h('div', { cls: 'watch-actions' }, del)));
      });
    }
    if (!r.alerts.length) alerts.appendChild(h('p', { cls: 'empty', text: 'No alerts sent yet. When a rule trips, the alert and the agent\'s report appear here.' }));
    r.alerts.forEach(function (a) {
      alerts.appendChild(h('div', { cls: 'alert-row' }, icon('triangle-alert'),
        h('div', null, h('span', { text: a.message }), h('span', { cls: 'alert-time', text: ago(a.created_at) }),
          a.run_id ? h('a', { cls: 'link-arrow', href: '/r/' + a.run_id }, doc.createTextNode('Open the agent\'s report '), icon('arrow-up-right')) : null)));
    });
  }
  function loadWatch() { api('/api/watch', { headers: watchHeaders() }).then(renderWatch); }
  if (wList) {
    loadWatch();
    setInterval(function () { if (!doc.hidden) loadWatch(); }, 60000);
    var wf = $('[data-watch-form]');
    wf.addEventListener('submit', function (e) {
      e.preventDefault();
      var q = $('#w-q').value.trim(), msg = $('#w-msg');
      msg.className = 'form-msg';
      if (!q) { msg.textContent = 'Enter a ticker or a mint address.'; msg.className = 'form-msg err'; $('#w-q').setAttribute('aria-invalid', 'true'); $('#w-q').focus(); return; }
      $('#w-q').removeAttribute('aria-invalid');
      var btn = $('button[type="submit"]', wf);
      btn.setAttribute('aria-busy', 'true'); btn.setAttribute('disabled', '');
      msg.textContent = 'Looking up ' + q + ' on CoinGecko...';
      api('/api/watch', { method: 'POST', headers: watchHeaders(), body: JSON.stringify({ q: q, move_pct: +$('#w-move').value || 12, liq_drop_pct: +$('#w-liq').value || 30 }) }).then(function (r) {
        btn.removeAttribute('aria-busy'); btn.removeAttribute('disabled');
        if (r.ok) { msg.textContent = r.symbol + ' added. The agent checks it on its next round.'; msg.className = 'form-msg ok'; $('#w-q').value = ''; loadWatch(); }
        else if (r.choose) {
          msg.textContent = r.error + ' Paste the mint of the one you mean: ' + r.choose.slice(0, 3).map(function (o) { return o.symbol + ' ' + shortAddr(o.mint, 5, 5); }).join(', ');
          msg.className = 'form-msg err';
        } else { msg.textContent = r.error || 'Could not add that token.'; msg.className = 'form-msg err'; }
      });
    });
  }

  // ---------- wallet connect + wallet scan ----------
  var wForm = $('[data-wallet-form]');
  if (wForm) {
    var area = $('[data-connect-area]', wForm);
    var addr = $('#w-addr', wForm);
    function providers() {
      var out = [];
      var ph = window.phantom && window.phantom.solana;
      if (ph && ph.isPhantom) out.push({ name: 'Phantom', p: ph });
      if (window.solflare && window.solflare.isSolflare) out.push({ name: 'Solflare', p: window.solflare });
      if (window.backpack && window.backpack.isBackpack) out.push({ name: 'Backpack', p: window.backpack });
      if (!out.length && window.solana && window.solana.connect) out.push({ name: 'Solana wallet', p: window.solana });
      return out;
    }
    function renderConnect() {
      clear(area);
      var list = providers();
      if (!list.length) {
        area.appendChild(h('p', { cls: 'muted small', text: 'No Solana wallet found in this browser. On a phone, open this page inside your wallet app:' }));
        var here = encodeURIComponent(location.href), ref = encodeURIComponent(location.origin);
        var row = h('div', { cls: 'btn-row' },
          h('a', { cls: 'btn btn-secondary sm', href: 'https://phantom.app/ul/browse/' + here + '?ref=' + ref, rel: 'noopener' }, h('span', { text: 'Open in Phantom' })),
          h('a', { cls: 'btn btn-secondary sm', href: 'https://solflare.com/ul/v1/browse/' + here + '?ref=' + ref, rel: 'noopener' }, h('span', { text: 'Open in Solflare' })));
        area.appendChild(row);
        return;
      }
      list.forEach(function (w) {
        var b = h('button', { type: 'button', cls: 'btn btn-secondary btn-block' }, icon('wallet'), h('span', { text: 'Connect ' + w.name }));
        b.addEventListener('click', function () {
          b.setAttribute('aria-busy', 'true');
          Promise.resolve(w.p.connect()).then(function (res) {
            b.removeAttribute('aria-busy');
            var pk = (res && res.publicKey) || w.p.publicKey;
            var key = pk ? pk.toString() : '';
            if (!isSolAddress(key)) { toast('The wallet did not share an address.'); return; }
            addr.value = key;
            clear(area);
            var dis = h('button', { type: 'button', cls: 'btn btn-ghost sm', text: 'Disconnect' });
            dis.addEventListener('click', function () { try { w.p.disconnect(); } catch (e) { /* ignore */ } addr.value = ''; renderConnect(); });
            area.appendChild(h('div', { cls: 'connected' }, icon('circle-check'), h('span', { text: w.name + ' connected: ' + shortAddr(key, 6, 6) }), dis));
          }).catch(function () { b.removeAttribute('aria-busy'); toast('Connection cancelled in the wallet.'); });
        });
        area.appendChild(b);
      });
    }
    if (doc.readyState === 'complete') setTimeout(renderConnect, 300); else window.addEventListener('load', function () { setTimeout(renderConnect, 300); });
    wForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var a = addr.value.trim(), msg = $('#w-addr-msg');
      if (!isSolAddress(a)) { msg.textContent = 'That is not a Solana address. It should be 32 to 44 characters of base58.'; msg.className = 'field-msg err'; addr.setAttribute('aria-invalid', 'true'); addr.focus(); return; }
      msg.textContent = ''; addr.removeAttribute('aria-invalid');
      Run.start({ kind: 'wallet', address: a, stable_min: $('#p-stable').value, single_max: $('#p-single').value, exit_max: $('#p-exit').value });
    });
  }

  // ---------- receipts ----------
  var aw = $('[data-agent-wallet]');
  if (aw) {
    api('/api/agent-wallet').then(function (s) {
      var dl = $('[data-aw-body]', aw), note = $('[data-aw-note]', aw);
      clear(dl);
      if (!s.ok) { note.textContent = s.reason || 'The agent wallet is not available.'; return; }
      dl.appendChild(h('dt', { text: 'Address' }));
      dl.appendChild(h('dd', null, h('a', { cls: 'mono', href: s.explorer, target: '_blank', rel: 'noopener', text: shortAddr(s.address, 6, 6) }), h('button', { type: 'button', cls: 'icon-btn sm', 'data-copy': s.address, 'aria-label': 'Copy address' }, icon('copy'))));
      dl.appendChild(h('dt', { text: 'Network' }));
      dl.appendChild(h('dd', { text: 'Solana ' + s.cluster }));
      dl.appendChild(h('dt', { text: 'Balance' }));
      dl.appendChild(h('dd', { text: s.sol.toFixed(6) + ' SOL' }));
      note.textContent = s.funded ? 'Funded: every new report gets a receipt. Each Memo transaction costs about 0.000005 SOL.' : 'Unfunded: reports are saved with their hash, and receipts start as soon as this address holds a little SOL' + (s.cluster === 'devnet' ? ' (free from faucet.solana.com).' : '.');
    });
    var vf = $('[data-verify-form]');
    vf.addEventListener('submit', function (e) {
      var sigv = $('#v-sig').value.trim(), msg = $('#v-msg');
      if (!/^[1-9A-HJ-NP-Za-km-z]{64,90}$/.test(sigv)) { e.preventDefault(); msg.textContent = 'A Solana signature is 64 to 90 base58 characters.'; msg.className = 'field-msg err'; $('#v-sig').setAttribute('aria-invalid', 'true'); return; }
      e.preventDefault();
      loadStart();
      location.assign('/receipt/' + sigv);
    });
  }

  // ---------- Swap Guard form ----------
  var gForm = $('[data-guard-form]');
  if (gForm) {
    $$('[data-amount]', gForm).forEach(function (c) { c.addEventListener('click', function () { $('#g-amount').value = c.getAttribute('data-amount'); }); });
    gForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var q = $('#g-q').value.trim(), amt = parseFloat($('#g-amount').value), msg = $('#g-msg');
      msg.className = 'form-msg';
      if (!q) { msg.textContent = 'Enter the token you want to buy.'; msg.className = 'form-msg err'; $('#g-q').setAttribute('aria-invalid', 'true'); $('#g-q').focus(); return; }
      if (!(amt > 0) || amt > 100) { msg.textContent = 'Enter an amount between 0.01 and 100 SOL.'; msg.className = 'form-msg err'; $('#g-amount').focus(); return; }
      $('#g-q').removeAttribute('aria-invalid');
      msg.textContent = '';
      var p = { kind: 'guard', amount: amt, q: isSolAddress(q) ? '' : 'guard ' + q, mint: isSolAddress(q) ? q : '' };
      Run.start(p);
    });
    var sp2 = new URLSearchParams(location.search);
    if (sp2.get('mint') && sp2.get('run') === '1') Run.start({ kind: 'guard', mint: sp2.get('mint'), amount: sp2.get('amount') || 1 });
  }

  // ---------- Wallet Standard: connect and sign without any SDK ----------
  var WS = (function () {
    var wallets = [];
    var api = { register: function () { for (var i = 0; i < arguments.length; i++) if (wallets.indexOf(arguments[i]) < 0) wallets.push(arguments[i]); return function () {}; } };
    window.addEventListener('wallet-standard:register-wallet', function (ev) { try { ev.detail(api); } catch (err) { /* ignore */ } });
    try { window.dispatchEvent(new CustomEvent('wallet-standard:app-ready', { detail: api })); } catch (err) { /* old browser */ }
    return {
      list: function () {
        return wallets.filter(function (w) {
          return w.features && w.features['standard:connect'] && w.features['solana:signAndSendTransaction'] && (w.chains || []).some(function (c) { return c.indexOf('solana:') === 0; });
        });
      },
    };
  })();
  var B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
  function b58(bytes) {
    var digits = [0];
    for (var i = 0; i < bytes.length; i++) {
      var carry = bytes[i];
      for (var j = 0; j < digits.length; j++) { carry += digits[j] << 8; digits[j] = carry % 58; carry = (carry / 58) | 0; }
      while (carry) { digits.push(carry % 58); carry = (carry / 58) | 0; }
    }
    var out = '';
    for (var k = 0; k < bytes.length && bytes[k] === 0; k++) out += '1';
    for (var q = digits.length - 1; q >= 0; q--) out += B58[digits[q]];
    return out;
  }
  function fromB64(b64) { var bin = atob(b64), out = new Uint8Array(bin.length); for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i); return out; }

  // Connect a Wallet Standard wallet, ask the server to build a transaction for it, sign and send.
  // btn: the trigger; url: endpoint that answers POST {account} with {transaction, message}; msg: status element.
  function walletAction(btn, url, msg, wait) {
    function say(t, err) { msg.className = 'form-msg' + (err ? ' err' : ''); clear(msg); if (typeof t === 'string') msg.textContent = t; else msg.appendChild(t); }
    var list = WS.list();
    if (!list.length) {
      var here = encodeURIComponent(location.href), ref = encodeURIComponent(location.origin);
      say(h('span', null, doc.createTextNode('No Solana wallet found in this browser. Open this page in '),
        h('a', { href: 'https://phantom.app/ul/browse/' + here + '?ref=' + ref, text: 'Phantom' }), doc.createTextNode(' or '),
        h('a', { href: 'https://solflare.com/ul/v1/browse/' + here + '?ref=' + ref, text: 'Solflare' }), doc.createTextNode(', or use the Blink below.')), true);
      return;
    }
    function go(w) {
      btn.setAttribute('aria-busy', 'true'); btn.setAttribute('disabled', '');
      var done = function () { btn.removeAttribute('aria-busy'); btn.removeAttribute('disabled'); };
      say('Connecting to ' + w.name + '...');
      Promise.resolve(w.features['standard:connect'].connect()).catch(function (e) { throw new Error(walletError(e)); }).then(function (res) {
        var acc = (res && res.accounts && res.accounts[0]) || (w.accounts && w.accounts[0]);
        if (!acc) throw new Error('The wallet did not share an account.');
        say((wait || 'Checking the buy again for ') + shortAddr(acc.address) + '...');
        loadStart();
        return fetch(url, {
          method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ account: acc.address }),
        }).then(function (r) { loadEnd(); return readJson(r).then(function (j) { return { ok: r.ok, j: j, acc: acc }; }); }, function () {
          loadEnd(); throw new Error('Could not reach Proofhound. Check your connection and try again.');
        });
      }).then(function (x) {
        if (!x.ok || !x.j.transaction) throw new Error(x.j.message || x.j.error || 'The check refused to build this trade.');
        say((x.j.decision ? ({ ALLOW: 'Looks OK to buy', WARN: 'Be careful', BLOCK: 'Do not buy' }[x.j.decision] || x.j.decision) + '. ' : (x.j.message ? x.j.message + ' ' : '')) + 'Approve it in ' + w.name + '...');
        return Promise.resolve(w.features['solana:signAndSendTransaction'].signAndSendTransaction({ account: x.acc, chain: 'solana:mainnet', transaction: fromB64(x.j.transaction) }))
          .catch(function (e) { throw new Error(walletError(e)); });
      }).then(function (out) {
        done();
        var sig = out && out[0] && out[0].signature ? b58(out[0].signature) : '';
        say(h('span', null, doc.createTextNode('Sent. '), sig ? h('a', { href: 'https://solscan.io/tx/' + sig, target: '_blank', rel: 'noopener', text: 'View the transaction' }) : doc.createTextNode('Check your wallet for the signature.')));
      }).catch(function (err) {
        done(); loadEnd();
        say((err && err.message) ? err.message : 'Cancelled in the wallet.', true);
      });
    }
    if (list.length === 1) { go(list[0]); return; }
    var pick = h('div', { cls: 'wallet-pick' });
    list.forEach(function (w) { var b = h('button', { type: 'button', cls: 'btn btn-secondary btn-block', text: 'Use ' + w.name }); b.addEventListener('click', function () { pick.remove(); go(w); }); pick.appendChild(b); });
    say(pick);
  }
  function acctMode() { try { return localStorage.getItem('ph_mode') === 'mainnet' ? 'mainnet' : 'demo'; } catch (e) { return 'demo'; } }
  function acctFetch(path, body) {
    return fetch(path, { method: body ? 'POST' : 'GET', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Client-Id': clientId() }, body: body ? JSON.stringify(body) : undefined })
      .then(readJson, function () { return { ok: false, error: 'Network error. Check your connection and try again.' }; });
  }
  // Demo mode: the same buttons settle a dry run in the demo account at a real Jupiter quote.
  function demoTrade(btn, url, msg) {
    function say(t, err) { msg.className = 'form-msg' + (err ? ' err' : ''); clear(msg); if (typeof t === 'string') msg.textContent = t; else msg.appendChild(t); }
    var u = new URL(url, location.origin), mint = u.searchParams.get('mint');
    var done = function () { btn.removeAttribute('aria-busy'); btn.removeAttribute('disabled'); loadEnd(); };
    btn.setAttribute('aria-busy', 'true'); btn.setAttribute('disabled', '');
    loadStart();
    say('Practice account: quoting on Jupiter and checking the token' + '...');
    var order = /actions\/exit/.test(url)
      ? acctFetch('/api/account').then(function (j) {
          var it = j.exists ? j.portfolio.items.filter(function (x) { return x.mint === mint; })[0] : null;
          if (!it) throw new Error('Your practice account holds none of this token.');
          return { mode: 'demo', in: mint, out: 'SOL', amount: it.amount * (+(u.searchParams.get('pct') || 100)) / 100 };
        })
      : Promise.resolve({ mode: 'demo', in: 'SOL', out: mint, amount: +(u.searchParams.get('amount') || 1) });
    order.then(function (body) { return acctFetch('/api/account/swap', body); }).then(function (j) {
      done();
      if (!j.ok) throw new Error(j.error || 'The swap could not be checked.');
      say(h('span', null, (j.decision === 'EXECUTE' ? '' : 'Not done. ') + j.summary + ' ', h('a', { href: j.url, text: 'Report' }), doc.createTextNode(', '), h('a', { href: '/account', text: 'Practice account' }), doc.createTextNode('. Switch to Your own wallet there to sign with a real wallet.')), j.decision !== 'EXECUTE');
      if (window.PH && PH.acctPill) PH.acctPill(true);
    }).catch(function (err) { done(); say(err.message || 'The swap failed.', true); });
  }
  function guardBuy(btn) {
    var url = btn.getAttribute('data-endpoint') || ('/api/actions/guarded-swap?mint=' + encodeURIComponent(btn.getAttribute('data-mint')) + '&amount=' + encodeURIComponent(btn.getAttribute('data-amount')));
    var msg = $('[data-buy-msg]', btn.closest('[data-buy-box]') || btn.parentNode);
    if (acctMode() === 'demo' && /guarded-swap|actions\/exit/.test(url)) { demoTrade(btn, url, msg); return; }
    walletAction(btn, url, msg, btn.getAttribute('data-wait'));
  }
  // Limit and DCA orders: the form's fields become the endpoint's query string.
  doc.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('[data-order-form]');
    if (!f) return;
    e.preventDefault();
    var qs = new URLSearchParams(new FormData(f));
    walletAction($('button[type="submit"]', f), f.getAttribute('data-order-form') + '?' + qs.toString(), $('[data-buy-msg]', f), 'Checking the token and building the order for ');
  });
  doc.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-guard-buy]');
    if (b) guardBuy(b);
    var ww = e.target.closest && e.target.closest('[data-watch-wallet]');
    if (ww && !ww.hasAttribute('disabled')) {
      ww.setAttribute('aria-busy', 'true'); ww.setAttribute('disabled', '');
      toast('Taking a first scan of this wallet...');
      api('/api/watch-wallet', { method: 'POST', headers: watchHeaders(), body: JSON.stringify({ address: ww.getAttribute('data-watch-wallet') }) }).then(function (r) {
        ww.removeAttribute('aria-busy');
        if (r.ok) { var sp = ww.querySelector('span'); if (sp) sp.textContent = 'Alert set'; toast('Alert set for this wallet. Alerts appear on the Alerts page.'); }
        else { ww.removeAttribute('disabled'); toast(r.error || 'Could not set an alert for this wallet.'); }
      });
    }
    // Copy-trade guard: follow a wallet's buys.
    var cw = e.target.closest && e.target.closest('[data-copy-watch]');
    if (cw && !cw.hasAttribute('disabled')) {
      cw.setAttribute('aria-busy', 'true'); cw.setAttribute('disabled', '');
      api('/api/copy-watch', { method: 'POST', headers: watchHeaders(), body: JSON.stringify({ wallet: cw.getAttribute('data-copy-watch') }) }).then(function (r) {
        cw.removeAttribute('aria-busy');
        var spans = cw.querySelectorAll('span'), sp = spans[spans.length - 1];
        if (r.ok) { if (sp) sp.textContent = 'Following its buys'; toast(r.already ? 'You already follow this wallet\'s buys.' : 'Following this wallet\'s buys. Each new buy is checked first; alerts appear on the Alerts page.'); }
        else { cw.removeAttribute('disabled'); toast(r.error || 'Could not follow this wallet.'); }
      });
    }
  });

  // ---------- Squads proposal from a wallet scan ----------
  doc.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('[data-squads-form]');
    if (!f) return;
    e.preventDefault();
    var ms = f.querySelector('input').value.trim(), msg = f.querySelector('[data-squads-msg]'), btn = f.querySelector('button[type="submit"]');
    function say(t, err) { msg.className = 'form-msg' + (err ? ' err' : ''); clear(msg); if (typeof t === 'string') msg.textContent = t; else msg.appendChild(t); }
    if (!isSolAddress(ms)) { say('Enter the Squads multisig address (32 to 44 characters).', true); f.querySelector('input').focus(); return; }
    var list = WS.list();
    if (!list.length) { say('No Solana wallet found in this browser. Open this page in your wallet app.', true); return; }
    var w = list[0];
    btn.setAttribute('aria-busy', 'true'); btn.setAttribute('disabled', '');
    var done = function () { btn.removeAttribute('aria-busy'); btn.removeAttribute('disabled'); loadEnd(); };
    say('Connecting to ' + w.name + '...');
    Promise.resolve(w.features['standard:connect'].connect()).catch(function (e) { throw new Error(walletError(e)); }).then(function (res) {
      var acc = (res && res.accounts && res.accounts[0]) || (w.accounts && w.accounts[0]);
      if (!acc) throw new Error('The wallet did not share an account.');
      say('Building the proposal for the vault...');
      loadStart();
      return fetch('/api/squads/propose', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ multisig: ms, member: acc.address, report: f.getAttribute('data-report') }) })
        .then(readJson).then(function (j) { loadEnd(); return { j: j, acc: acc }; });
    }).then(function (x) {
      if (!x.j.ok) throw new Error(x.j.error || 'Could not build the proposal.');
      say('Proposal #' + x.j.index + (x.j.vault_matches ? '' : ' (note: this multisig\'s vault is not the wallet in this report)') + '. Approve it in ' + w.name + '...');
      return Promise.resolve(w.features['solana:signAndSendTransaction'].signAndSendTransaction({ account: x.acc, chain: 'solana:mainnet', transaction: fromB64(x.j.tx) }))
        .catch(function (e) { throw new Error(walletError(e)); }).then(function (out) { return { out: out, j: x.j }; });
    }).then(function (y) {
      done();
      var sig = y.out && y.out[0] && y.out[0].signature ? b58(y.out[0].signature) : '';
      say(h('span', null, doc.createTextNode('Proposal #' + y.j.index + ' created and approved by you. It needs ' + y.j.threshold + ' approval(s). '),
        h('a', { href: y.j.squads_url, target: '_blank', rel: 'noopener', text: 'Open in Squads' }), doc.createTextNode(' '),
        sig ? h('a', { href: 'https://solscan.io/tx/' + sig, target: '_blank', rel: 'noopener', text: 'View the transaction' }) : null));
    }).catch(function (err) { done(); say(err && err.message ? err.message : 'Cancelled in the wallet.', true); });
  });

  // ---------- Ask this report ----------
  doc.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('[data-ask-report]');
    if (!f) return;
    e.preventDefault();
    var input = f.querySelector('input'), q = input.value.trim();
    var thread = f.parentNode.querySelector('[data-ask-thread]');
    if (q.length < 3) { input.focus(); return; }
    var btn = f.querySelector('button[type="submit"]');
    btn.setAttribute('aria-busy', 'true'); btn.setAttribute('disabled', '');
    var item = h('div', { cls: 'ask-item' }, h('p', { cls: 'ask-q', text: q }), h('div', { cls: 'ask-a' }, h('span', { cls: 'sk-line w90' }), h('span', { cls: 'sk-line w60' })));
    thread.insertBefore(item, thread.firstChild);
    api('/api/ask/' + f.getAttribute('data-ask-report'), { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ question: q }) }).then(function (r) {
      btn.removeAttribute('aria-busy'); btn.removeAttribute('disabled');
      var a = item.querySelector('.ask-a');
      clear(a);
      if (!r.ok) { a.appendChild(h('p', { cls: 'form-msg err', text: r.error || 'No answer.' })); return; }
      var box = h('div', { cls: 'prose' });
      box.innerHTML = r.html; // server-rendered from escaped Markdown
      a.appendChild(box);
      a.appendChild(h('p', { cls: 'ask-meta', text: (r.mode === 'llm' ? 'Answered by ' + r.model + ' from the ledger' : 'Matched from the ledger without a language model') + ', ' + r.grounding.grounded + ' of ' + r.grounding.total + ' figures traced' }));
      input.value = '';
    });
  });
  doc.addEventListener('click', function (e) {
    var c = e.target.closest && e.target.closest('[data-ask-ex]');
    if (!c) return;
    var f = c.closest('[data-ask-report]');
    f.querySelector('input').value = c.getAttribute('data-ask-ex');
    f.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
  });

  // Installable app: register the service worker (HTTPS or localhost only).
  if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === '127.0.0.1' || location.hostname === 'localhost')) {
    window.addEventListener('load', function () { navigator.serviceWorker.register('/sw.js').catch(function () { /* optional */ }); });
  }

  // First paint of server-rendered reports: tags appear in reading order once.
  if (body.getAttribute('data-page') === 'report' && !reduceMotion) {
    var cs = $$('.verdict .prose .cite');
    cs.forEach(function (c) { c.classList.add('cite-in'); });
    cs.forEach(function (c, i) { setTimeout(function () { c.classList.add('cite-on'); }, 80 + Math.min(i * 40, 320)); });
  }
  // ---------- every agent: search, category and letter filters ----------
  (function () {
    var box = $('[data-sk]');
    if (!box) return;
    var q = $('[data-sk-search]', box), cat = '';
    var cards = $$('[data-sk-card]', box), letters = $$('[data-sk-letter]', box), empty = $('[data-sk-empty]', box);
    function apply() {
      var terms = (q.value || '').trim().toLowerCase().split(/\s+/).filter(Boolean), shown = 0;
      cards.forEach(function (c) {
        var text = c.getAttribute('data-text');
        var ok = (!cat || c.getAttribute('data-cat') === cat) && terms.every(function (t) { return text.indexOf(t) >= 0; });
        c.hidden = !ok;
        if (ok) shown++;
      });
      letters.forEach(function (sec) {
        var any = $$('[data-sk-card]', sec).some(function (c) { return !c.hidden; });
        sec.hidden = !any;
        var a = $('[data-sk-jump="' + sec.getAttribute('data-sk-letter') + '"]', box);
        if (a) a.setAttribute('aria-disabled', any ? 'false' : 'true');
      });
      empty.hidden = shown > 0;
    }
    q.addEventListener('input', apply);
    $$('[data-sk-cat]', box).forEach(function (b) {
      b.addEventListener('click', function () {
        cat = b.getAttribute('data-sk-cat');
        $$('[data-sk-cat]', box).forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        apply();
      });
    });
    var hq = new URLSearchParams(location.search).get('find');
    if (hq) { q.value = hq; apply(); }
  })();

  // ---------- account pill and shared helpers ----------
  function acctPill(refresh) {
    var pill = $('[data-acct-pill]');
    if (!pill) return;
    var m = acctMode(), c = null;
    try { c = JSON.parse(localStorage.getItem('ph_acct_cache') || 'null'); } catch (e) { c = null; }
    var w = null;
    try { w = JSON.parse(localStorage.getItem('ph_wallet') || 'null'); } catch (e) { w = null; }
    pill.setAttribute('data-mode', m);
    // Plain words: "Practice account" until one is open, then its balance; "Connect a wallet" until one is.
    var bal = $('[data-acct-bal]', pill), modeEl = $('[data-acct-mode]', pill);
    if (m === 'mainnet') { modeEl.textContent = w ? 'Wallet' : 'Connect a wallet'; bal.textContent = w ? shortAddr(w.address) : ''; }
    else if (c && c.total_sol != null) { modeEl.textContent = 'Practice'; bal.textContent = (+c.total_sol).toLocaleString('en-US', { maximumFractionDigits: 2 }) + ' SOL'; }
    else { modeEl.textContent = 'Practice account'; bal.textContent = ''; }
    if (refresh && m === 'demo') {
      acctFetch('/api/account').then(function (j) {
        if (!j.exists) return;
        try { localStorage.setItem('ph_acct_cache', JSON.stringify({ mode: 'demo', total_sol: j.portfolio.total_sol, total: j.portfolio.total })); } catch (e) { /* private mode */ }
        acctPill(false);
      });
    }
  }
  // ---------- Token suggestions while typing ----------
  // An input with data-suggest="token" (or "coin") lists matching Solana tokens as you type: CoinGecko
  // search first, then Solana pools. data-suggest-pick says what a pick does: "run" starts the check
  // (the form's hidden kind, or a token check), "submit" fills the address and submits the form,
  // "fill" only fills it. Keyboard: arrows, Enter, Escape. A pasted address is looked up too.
  var Suggest = (function () {
    var cache = {};
    var uid = 0;
    function attach(input) {
      if (input.__sg) return;
      input.__sg = true;
      var type = input.getAttribute('data-suggest') === 'coin' ? 'coin' : 'token';
      var mode = input.getAttribute('data-suggest-pick') || 'run';
      var single = input.hasAttribute('data-suggest-single');
      var id = 'sg-' + (++uid);
      var list = h('ul', { cls: 'suggest', id: id, role: 'listbox', 'aria-label': 'Matching Solana tokens', hidden: true });
      doc.body.appendChild(list);
      input.setAttribute('role', 'combobox');
      input.setAttribute('aria-autocomplete', 'list');
      input.setAttribute('aria-expanded', 'false');
      input.setAttribute('aria-controls', id);
      var items = [], active = -1, timer = null, ctrl = null, lastQ = '', picking = false;

      // Room below the input, above the phone tab bar when it shows.
      function room(r) {
        var bar = $('.tabbar');
        var tab = bar && window.getComputedStyle(bar).display !== 'none' ? bar.offsetHeight : 0;
        return window.innerHeight - r.bottom - tab - 14;
      }
      function place() {
        var r = input.getBoundingClientRect();
        var w = Math.min(Math.max(r.width, 300), window.innerWidth - 16);
        var left = Math.max(8, Math.min(r.left, window.innerWidth - w - 8));
        list.style.left = (left + window.scrollX) + 'px';
        list.style.top = (r.bottom + window.scrollY + 6) + 'px';
        list.style.width = w + 'px';
        list.style.maxHeight = Math.max(168, Math.min(380, room(r))) + 'px';
      }
      function open() {
        // On a phone the box often sits low: bring it up so the list has room to show.
        var r = input.getBoundingClientRect();
        if (list.hidden && room(r) < 220 && r.top > 120) window.scrollBy(0, r.top - 96);
        place();
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
      }
      function close() {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
      }
      function status(text, busy) {
        items = [];
        active = -1;
        clear(list);
        list.appendChild(h('li', { cls: 'suggest-status', role: 'presentation' }, busy ? icon('loader-circle', 'suggest-spin') : null, h('span', { text: text })));
        open();
      }
      function meta(it) {
        if (it.kind === 'wallet') return 'Wallet address';
        if (it.listed) return it.rank ? 'CoinGecko #' + it.rank : 'Listed on CoinGecko';
        return it.liq ? usd(it.liq, true) + ' in pools' : 'Not listed';
      }
      function render(q, data, more) {
        if (!data.length) {
          if (more) status('Searching Solana tokens...', true);
          else status('No Solana token matches "' + q + '". Paste its address instead.');
          return;
        }
        items = data;
        active = -1;
        clear(list);
        data.forEach(function (it, i) {
          var letter = function () { return h('span', { cls: 'suggest-noimg', 'aria-hidden': 'true', text: it.kind === 'wallet' ? '' : String(it.symbol || '?').slice(0, 1) }); };
          var pic = it.image ? h('img', { cls: 'tok', src: it.image, alt: '', width: 24, height: 24, referrerpolicy: 'no-referrer', 'data-own-fallback': '' }) : letter();
          if (it.image) pic.addEventListener('error', function () { if (pic.parentNode) pic.parentNode.replaceChild(letter(), pic); });
          if (it.kind === 'wallet') pic.appendChild(icon('wallet'));
          var li = h('li', { cls: 'suggest-item', role: 'option', id: id + '-' + i, 'aria-selected': 'false' },
            pic,
            h('span', { cls: 'suggest-main' }, h('span', { cls: 'suggest-sym', text: it.symbol }), h('span', { cls: 'suggest-name', text: it.name })),
            h('span', { cls: 'suggest-meta' }, h('span', { text: meta(it) }), it.mint ? h('span', { cls: 'suggest-mint', text: shortAddr(it.mint) }) : null));
          li.addEventListener('mousedown', function (e) { e.preventDefault(); });
          li.addEventListener('click', function () { pick(i); });
          list.appendChild(li);
        });
        if (more) list.appendChild(h('li', { cls: 'suggest-status', role: 'presentation' }, icon('loader-circle', 'suggest-spin'), h('span', { text: 'Looking for more Solana tokens...' })));
        open();
      }
      function highlight(i) {
        $$('.suggest-item', list).forEach(function (li, k) {
          var on = k === i;
          li.classList.toggle('is-active', on);
          li.setAttribute('aria-selected', on ? 'true' : 'false');
          if (on) {
            input.setAttribute('aria-activedescendant', li.id);
            if (li.scrollIntoView) li.scrollIntoView({ block: 'nearest' });
          }
        });
        active = i;
      }
      function pick(i) {
        var it = items[i];
        if (!it) return;
        close();
        var form = input.form;
        if (mode === 'run') {
          if (it.kind === 'wallet') { input.value = it.address; Run.start({ kind: 'wallet', address: it.address }); return; }
          var kindEl = form ? form.querySelector('input[name="kind"]') : null;
          var p = { kind: kindEl ? kindEl.value : 'token', q: it.symbol };
          if (it.mint) p.mint = it.mint; else p.q = it.coin_id || it.symbol;
          input.value = it.symbol;
          Run.start(p);
          return;
        }
        picking = true;
        input.value = it.kind === 'wallet' ? it.address : (it.mint || it.coin_id || it.symbol);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        picking = false;
        if (mode === 'submit' && form) {
          if (form.requestSubmit) form.requestSubmit(); else form.submit();
        }
      }
      function search(q) {
        var key = type + '|' + q.toLowerCase();
        if (cache[key + '|full']) { render(q, cache[key + '|full'], false); return; }
        if (cache[key + '|fast']) render(q, cache[key + '|fast'], true);
        else status('Searching Solana tokens...', true);
        if (ctrl) ctrl.abort();
        ctrl = window.AbortController ? new AbortController() : null;
        var opts = ctrl ? { signal: ctrl.signal } : {};
        var base = '/api/suggest?for=' + type + '&q=' + encodeURIComponent(q);
        if (!cache[key + '|fast']) {
          fetch(base + '&fast=1', opts).then(readJson).then(function (j) {
            if (!j || !j.ok) return;
            cache[key + '|fast'] = j.items;
            if (lastQ === q && !cache[key + '|full']) render(q, j.items, true);
          }).catch(function () {});
        }
        fetch(base, opts).then(readJson).then(function (j) {
          if (!j || !j.ok) {
            if (lastQ === q) status((j && j.error) || 'Search is not available right now. Press Enter to check what you typed.');
            return;
          }
          cache[key + '|full'] = j.items;
          if (lastQ === q) render(q, j.items, false);
        }).catch(function (e) {
          if (e && e.name === 'AbortError') return;
          if (lastQ !== q) return;
          if (cache[key + '|fast']) render(q, cache[key + '|fast'], false);
          else status('Search is not available right now. Press Enter to check what you typed.');
        });
      }
      // In the home box a sentence is a question, not a token: suggest only for a single word or an address.
      function eligible(v) { return v.length > 0 && v.length <= 60 && (!single || !/\s/.test(v)); }

      input.addEventListener('input', function () {
        if (picking) return;
        var v = input.value.trim();
        lastQ = v;
        clearTimeout(timer);
        if (!eligible(v)) { close(); if (ctrl) ctrl.abort(); return; }
        timer = setTimeout(function () { search(v); }, 180);
      });
      input.addEventListener('keydown', function (e) {
        if (list.hidden) {
          if (e.key === 'ArrowDown' && items.length && lastQ === input.value.trim()) { e.preventDefault(); open(); highlight(0); }
          return;
        }
        if (e.key === 'ArrowDown') { e.preventDefault(); if (items.length) highlight(Math.min(items.length - 1, active + 1)); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); if (items.length) highlight(Math.max(0, active - 1)); }
        else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); pick(active); }
        else if (e.key === 'Escape') { e.preventDefault(); close(); }
        else if (e.key === 'Tab') close();
      });
      input.addEventListener('blur', function () { setTimeout(close, 150); });
      input.addEventListener('focus', function () { if (items.length && lastQ === input.value.trim() && eligible(lastQ)) open(); });
      if (input.form) input.form.addEventListener('submit', function () { clearTimeout(timer); close(); });
      window.addEventListener('resize', function () { if (!list.hidden) place(); });
      window.addEventListener('scroll', function () { if (!list.hidden) place(); }, true);
    }
    return { attach: attach, scan: function (ctx) { $$('[data-suggest]', ctx || doc).forEach(attach); } };
  })();
  Suggest.scan();

  window.PH = { $: $, $$: $$, h: h, icon: icon, clear: clear, clientId: clientId, shortAddr: shortAddr, usd: usd, pct: pct, chgEl: chgEl, ago: ago, loadStart: loadStart, loadEnd: loadEnd, toast: toast, WS: WS, b58: b58, fromB64: fromB64, acctPill: acctPill, Suggest: Suggest, initCharts: initCharts, readJson: readJson, walletError: walletError, glossary: glossary };
  acctPill(false);
})();
