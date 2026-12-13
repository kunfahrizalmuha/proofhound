/* Proofhound chat: one brain per chat, past chats on the left, approvals in the thread.
   API: docs/CHAT_API.md. Uses window.PH from app.js and PH.wallet from account.js. */
(function () {
  'use strict';
  var PH = window.PH;
  var root = PH && PH.$('[data-chat]');
  if (!root) return;
  var $ = PH.$, h = PH.h, icon = PH.icon, clear = PH.clear;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var el = {
    list: $('[data-chat-list]'), thread: $('[data-chat-thread]'), empty: $('[data-chat-empty]'), scroll: $('[data-chat-scroll]'),
    form: $('[data-chat-form]'), input: $('[data-chat-input]'), send: $('[data-chat-send]'), title: $('[data-chat-title]'),
    wallet: $('[data-chat-wallet]'), side: $('[data-chat-side]'), scrim: $('[data-chat-scrim]'), open: $('[data-chat-open]'),
  };
  var state = { chats: [], chat: null, busy: false };
  var LS = {
    get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } },
    del: function (k) { try { localStorage.removeItem(k); } catch (e) { /* private mode */ } },
  };

  function api(method, path, body) {
    return fetch(path, {
      method: method,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Client-Id': PH.clientId() },
      body: body ? JSON.stringify(body) : undefined,
      cache: 'no-store',
    }).then(function (r) {
      return PH.readJson(r).then(function (j) {
        if (!r.ok || !j.ok) { var e = new Error((j && j.error) || 'Something went wrong (HTTP ' + r.status + '). Try again.'); e.status = r.status; throw e; }
        return j;
      });
    }, function () {
      var e = new Error('Could not reach Proofhound. Check your connection and try again.'); e.status = 0; throw e;
    });
  }
  function connected() {
    var w = PH.wallet && PH.wallet.current ? PH.wallet.current() : null;
    if (!w) { try { w = JSON.parse(LS.get('ph_wallet') || 'null'); } catch (e) { w = null; } }
    return w && w.address ? w : null;
  }

  // ---------- layout ----------
  function fit() {
    var top = $('.top');
    document.documentElement.style.setProperty('--chat-top', (top ? top.offsetHeight : 57) + 'px');
  }
  fit();
  window.addEventListener('resize', fit);

  // Auto-scroll: kept in this browser, on by default.
  var autoScroll = LS.get('ph_chat_autoscroll') !== 'off';
  var autoBtn = $('[data-chat-auto]');
  var jump = $('[data-chat-jump]');
  var jumpTo = null;
  if (autoBtn) {
    autoBtn.setAttribute('aria-checked', autoScroll ? 'true' : 'false');
    autoBtn.addEventListener('click', function () {
      autoScroll = !autoScroll;
      LS.set('ph_chat_autoscroll', autoScroll ? 'on' : 'off');
      autoBtn.setAttribute('aria-checked', autoScroll ? 'true' : 'false');
      PH.toast(autoScroll ? 'Auto-scroll on: the chat jumps to the end when an answer is ready' : 'Auto-scroll off: the chat stays where you are');
      if (autoScroll) { scrollEnd(true); if (jump) jump.hidden = true; }
    });
  }
  if (jump) {
    jump.addEventListener('click', function () {
      if (jumpTo && el.scroll.scrollTo) el.scroll.scrollTo({ top: Math.max(0, jumpTo.offsetTop - 12), behavior: reduce ? 'auto' : 'smooth' });
      jump.hidden = true;
    });
    el.scroll.addEventListener('scroll', function () {
      if (!jump.hidden && el.scroll.scrollHeight - el.scroll.scrollTop - el.scroll.clientHeight < 60) jump.hidden = true;
    });
  }

  // A finished answer: with Auto-scroll on the chat jumps to the end, off it stays and a button offers the answer.
  function arrived(node) {
    if (autoScroll) { scrollEnd(true); if (jump) jump.hidden = true; return; }
    if (jump && node.offsetTop + node.offsetHeight > el.scroll.scrollTop + el.scroll.clientHeight + 40) { jumpTo = node; jump.hidden = false; }
  }

  function scrollEnd(smooth) {
    var s = el.scroll;
    if (!s) return;
    if (s.scrollTo) s.scrollTo({ top: s.scrollHeight, behavior: smooth && !reduce ? 'smooth' : 'auto' });
    else s.scrollTop = s.scrollHeight;
  }
  function setEmpty(on) { el.empty.hidden = !on; root.classList.toggle('is-empty', on); }
  function setTitle() { el.title.textContent = state.chat ? state.chat.title : 'New chat'; document.title = (state.chat ? state.chat.title + ' | ' : '') + 'Chat | Proofhound'; }
  function setBusy(on) {
    state.busy = on;
    el.send.disabled = on;
    el.send.classList.toggle('is-busy', on);
    el.send.setAttribute('aria-label', on ? 'Waiting for the answer' : 'Send');
  }

  // ---------- the list of chats ----------
  function renderList() {
    clear(el.list);
    if (!state.chats.length) {
      el.list.appendChild(h('li', { cls: 'chat-list-empty', text: 'No chats yet. Ask something to start one.' }));
      return;
    }
    state.chats.forEach(function (c) {
      var active = !!(state.chat && state.chat.id === c.id);
      var link = h('a', { href: '/chat?c=' + c.id, cls: 'chat-item-link', 'aria-current': active ? 'page' : null },
        h('span', { cls: 'chat-item-title', text: c.title || 'New chat' }),
        h('span', { cls: 'chat-item-time', text: PH.ago(c.updated_at) }));
      var del = h('button', { type: 'button', cls: 'chat-item-del', 'aria-label': 'Delete the chat ' + (c.title || 'New chat') }, icon('x'));
      link.addEventListener('click', function (e) {
        if (e.metaKey || e.ctrlKey) return;
        e.preventDefault();
        closeDrawer();
        if (!active) open(c.id);
      });
      del.addEventListener('click', function () {
        if (!window.confirm('Delete this chat? It cannot be brought back.')) return;
        api('DELETE', '/api/chat/' + c.id).then(function () {
          state.chats = state.chats.filter(function (x) { return x.id !== c.id; });
          if (state.chat && state.chat.id === c.id) fresh(); else renderList();
          PH.toast('Chat deleted');
        }).catch(function (e) { PH.toast(e.message); });
      });
      el.list.appendChild(h('li', { cls: 'chat-item' + (active ? ' is-active' : '') }, link, del));
    });
  }
  function loadList() {
    return api('GET', '/api/chat').then(function (j) { state.chats = j.chats || []; renderList(); });
  }
  function touch(title) {
    if (!state.chat) return;
    var c = state.chats.filter(function (x) { return x.id === state.chat.id; })[0];
    if (!c) { c = state.chat; state.chats.unshift(c); }
    c.updated_at = Math.floor(Date.now() / 1000);
    if (title && (!c.title || c.title === 'New chat')) { c.title = title.length > 60 ? title.slice(0, 59) + '...' : title; state.chat.title = c.title; setTitle(); }
    state.chats = [c].concat(state.chats.filter(function (x) { return x !== c; }));
    renderList();
  }

  // ---------- the drawer on phones ----------
  function openDrawer() {
    el.side.classList.add('is-open');
    el.scrim.hidden = false;
    el.open.setAttribute('aria-expanded', 'true');
    var first = el.side.querySelector('.chat-new');
    if (first) first.focus();
  }
  function closeDrawer() {
    if (!el.side.classList.contains('is-open')) return;
    el.side.classList.remove('is-open');
    el.scrim.hidden = true;
    el.open.setAttribute('aria-expanded', 'false');
  }
  el.open.addEventListener('click', openDrawer);
  el.scrim.addEventListener('click', closeDrawer);
  $('[data-chat-close]').addEventListener('click', function () { closeDrawer(); el.open.focus(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDrawer(); });

  // ---------- opening and starting chats ----------
  function open(id) {
    clear(el.thread);
    setEmpty(false);
    el.thread.appendChild(h('li', { cls: 'msg msg-event msg-loading' }, h('p', null, icon('loader-circle', 'chat-spin'), h('span', { text: 'Opening the chat...' }))));
    return api('GET', '/api/chat/' + id).then(function (j) {
      state.chat = j.chat;
      LS.set('ph_chat_active', id);
      if (history.replaceState) history.replaceState(null, '', '/chat?c=' + id);
      clear(el.thread);
      (j.messages || []).forEach(function (m) { el.thread.appendChild(renderMessage(m, false)); });
      setEmpty(!(j.messages || []).length);
      setTitle();
      renderWallet();
      renderList();
      scrollEnd(false);
      el.input.focus();
    }).catch(function (e) {
      LS.del('ph_chat_active');
      fresh();
      if (e.status !== 404) note(e.message);
    });
  }
  function fresh() {
    state.chat = null;
    LS.del('ph_chat_active');
    clear(el.thread);
    setEmpty(true);
    setTitle();
    renderWallet();
    renderList();
    if (history.replaceState) history.replaceState(null, '', '/chat');
  }
  function ensureChat() {
    if (state.chat) return Promise.resolve(state.chat);
    return api('POST', '/api/chat', {}).then(function (j) {
      state.chat = j.chat;
      state.chats.unshift(j.chat);
      LS.set('ph_chat_active', j.chat.id);
      if (history.replaceState) history.replaceState(null, '', '/chat?c=' + j.chat.id);
      renderList();
      return j.chat;
    });
  }
  $('[data-chat-new]').addEventListener('click', function () {
    closeDrawer();
    fresh();
    el.input.focus();
  });

  // ---------- messages ----------
  function linkify(text) {
    var p = h('p');
    String(text).split(/(https:\/\/[^\s]+)/).forEach(function (part, i) {
      if (i % 2) p.appendChild(h('a', { href: part, target: '_blank', rel: 'noopener', text: part.replace(/^https:\/\//, '').slice(0, 42) + (part.length > 50 ? '...' : '') }));
      else if (part) p.appendChild(document.createTextNode(part));
    });
    return p;
  }
  function avatar() { return h('span', { cls: 'msg-avatar', 'aria-hidden': 'true' }, icon('tag')); }
  function renderMessage(m, animate) {
    var li;
    if (m.role === 'user') {
      li = h('li', { cls: 'msg msg-user' }, h('div', { cls: 'msg-bubble', text: m.text }));
    } else if (m.role === 'event') {
      li = h('li', { cls: 'msg msg-event' }, linkify(m.text));
    } else {
      var body = h('div', { cls: 'msg-body' });
      body.innerHTML = m.html || ''; // our own server-rendered, escaped HTML with evidence tags
      if (PH.initCharts) PH.initCharts(body);
      if (PH.glossary) PH.glossary(body);
      var col = h('div', { cls: 'msg-col' }, body);
      var foot = h('div', { cls: 'msg-foot' });
      if (m.grounding && m.grounding.total) foot.appendChild(h('span', { cls: 'msg-traced' }, icon('shield-check'), h('span', { text: m.grounding.grounded + ' of ' + m.grounding.total + ' numbers traced' })));
      if (m.run && m.grounding && m.grounding.total) foot.appendChild(h('a', { cls: 'msg-report', href: '/r/' + m.run }, h('span', { text: 'Open the full report' }), icon('arrow-up-right')));
      if (foot.childNodes.length) col.appendChild(foot);
      (m.actions || []).forEach(function (a) { col.appendChild(actionCard(m, a)); });
      li = h('li', { cls: 'msg msg-ai' }, avatar(), col);
    }
    li.setAttribute('data-id', m.id);
    if (animate && !reduce) {
      li.classList.add('is-new');
      // The evidence tags of a fresh answer appear in reading order, 40ms apart, as on report pages.
      Array.prototype.forEach.call(li.querySelectorAll('.cite'), function (c, i) {
        c.classList.add('cite-in');
        setTimeout(function () { c.classList.add('cite-on'); }, 120 + Math.min(i * 40, 320));
      });
    }
    return li;
  }
  function append(m) {
    if (!m) return;
    setEmpty(false);
    var node = renderMessage(m, true);
    el.thread.appendChild(node);
    // Your own message always comes into view. A finished answer follows the Auto-scroll switch: on, the chat
    // jumps to the end; off, it stays where you are and a button offers the new answer.
    if (m.role === 'user') { scrollEnd(true); if (jump) jump.hidden = true; } else arrived(node);
  }
  function note(text) { append({ id: 0, role: 'event', text: text }); }

  // ---------- actions that wait for the user ----------
  var ACT_ICON = { wallet_access: 'wallet', demo_swap: 'repeat', wallet_swap: 'zap' };
  var ACT_STATUS = { done: 'Done', denied: 'Not now', failed: 'Did not go through' };
  function actionCard(m, a) {
    var card = h('div', { cls: 'act-card is-' + a.status, role: 'group', 'aria-label': a.title },
      h('div', { cls: 'act-head' }, h('span', { cls: 'act-icon', 'aria-hidden': 'true' }, icon(ACT_ICON[a.type] || 'circle-help')), h('p', { cls: 'act-title', text: a.title })),
      h('p', { cls: 'act-detail', text: a.detail }));
    var row = h('div', { cls: 'act-row' });
    if (a.status === 'waiting') {
      var yes = h('button', { type: 'button', cls: 'btn btn-primary sm' }, icon('check'), h('span', { text: a.type === 'wallet_swap' ? 'Approve and sign' : 'Approve' }));
      var no = h('button', { type: 'button', cls: 'btn btn-ghost sm', text: 'Not now' });
      yes.addEventListener('click', function () { decide(m, a, 'approve', card, yes, no); });
      no.addEventListener('click', function () { decide(m, a, 'deny', card, yes, no); });
      row.appendChild(yes);
      row.appendChild(no);
    } else {
      row.appendChild(statusTag(a.status));
    }
    card.appendChild(row);
    return card;
  }
  function statusTag(status) {
    return h('span', { cls: 'act-status is-' + status }, icon(status === 'done' ? 'circle-check' : (status === 'failed' ? 'circle-x' : 'circle-minus')), h('span', { text: ACT_STATUS[status] || status }));
  }
  function settle(card, status) {
    card.className = 'act-card is-' + status;
    var row = card.querySelector('.act-row');
    clear(row);
    row.appendChild(statusTag(status));
  }
  function hold(yes, no, on) {
    yes.disabled = on;
    no.disabled = on;
    yes.classList.toggle('is-busy', on);
    // The approve icon turns into a spinner while the request runs.
    var u = yes.querySelector('use');
    if (u) {
      if (on) { yes.__icon = yes.__icon || u.getAttribute('href'); u.setAttribute('href', '#i-loader-circle'); }
      else if (yes.__icon) u.setAttribute('href', yes.__icon);
    }
  }
  function decide(m, a, decision, card, yes, no) {
    var path = '/api/chat/' + state.chat.id + '/action';
    var body = { message_id: m.id, index: a.index, decision: decision };
    var w = connected();
    if (a.type === 'wallet_access' && decision === 'approve') {
      if (!w) { note('Connect a wallet on the Account page first, then approve.'); return; }
      body.wallet = w.address;
    }
    hold(yes, no, true);
    api('POST', path, body).then(function (j) {
      if (decision === 'deny') { settle(card, 'denied'); append(j.message); return; }
      if (a.type === 'wallet_access') {
        state.chat = j.chat;
        renderWallet();
        settle(card, 'done');
        append(j.message);
        if (j.resend) send(j.resend, true);
        return;
      }
      if (a.type === 'demo_swap') {
        settle(card, j.message && j.message.role === 'assistant' ? 'done' : 'failed');
        append(j.message);
        return;
      }
      if (!j.transaction) { settle(card, 'failed'); append(j.message); return; }
      append(j.message);
      if (!PH.wallet || !PH.wallet.signAndSend) throw new Error('Signing is not available on this page.');
      return PH.wallet.signAndSend(j.transaction).then(function (sig) {
        return api('POST', path, { message_id: m.id, index: a.index, decision: 'signed', signature: sig }).then(function (k) { settle(card, 'done'); append(k.message); });
      }, function (err) {
        return api('POST', path, { message_id: m.id, index: a.index, decision: 'deny' }).then(function (k) {
          settle(card, 'denied');
          append(k.message);
          note('Not signed. ' + PH.walletError(err));
        });
      });
    }).catch(function (e) {
      hold(yes, no, false);
      if (e.status === 409) { settle(card, 'done'); return; }
      note(e.message);
    });
  }

  // ---------- the wallet chip ----------
  function renderWallet() {
    clear(el.wallet);
    var w = connected();
    var shared = state.chat && state.chat.wallet;
    // On a phone the chip itself is the button (the separate link is hidden there to save room).
    if (shared) {
      var on = h('button', { type: 'button', cls: 'wchip is-shared', title: 'The assistant can read this wallet. Trades still need your approval and signature.' }, icon('wallet'),
        h('span', { cls: 'wchip-full', text: PH.shortAddr(shared) + ' shared' }), h('span', { cls: 'wchip-short', text: 'Shared' }));
      on.addEventListener('click', function () { if (window.confirm('Stop sharing your wallet with this chat?')) share(null, on); });
      el.wallet.appendChild(on);
      var stop = h('button', { type: 'button', cls: 'link-btn small', text: 'Stop sharing' });
      stop.addEventListener('click', function () { share(null, stop); });
      el.wallet.appendChild(stop);
    } else if (w) {
      var off = h('button', { type: 'button', cls: 'wchip', title: 'Connected on this site, not shared with this chat. Tap to share it.' }, icon('wallet'),
        h('span', { cls: 'wchip-full', text: PH.shortAddr(w.address) + ' not shared' }), h('span', { cls: 'wchip-short', text: 'Share wallet' }));
      off.addEventListener('click', function () { share(w.address, off); });
      el.wallet.appendChild(off);
      var go = h('button', { type: 'button', cls: 'link-btn small', text: 'Share' });
      go.addEventListener('click', function () { share(w.address, go); });
      el.wallet.appendChild(go);
    } else {
      el.wallet.appendChild(h('a', { cls: 'wchip is-none', href: '/account' }, icon('wallet'), h('span', { text: 'Connect a wallet' })));
    }
  }
  function share(address, btn) {
    btn.disabled = true;
    ensureChat().then(function (chat) {
      return api('POST', '/api/chat/' + chat.id + '/wallet', { wallet: address });
    }).then(function (j) {
      state.chat = j.chat;
      renderWallet();
      append(j.message);
    }).catch(function (e) { btn.disabled = false; note(e.message); });
  }

  // ---------- sending a question ----------
  function thinking() {
    var label = h('span', { cls: 'think-label', text: 'Thinking' });
    var li = h('li', { cls: 'msg msg-ai msg-thinking' + (reduce ? '' : ' is-new') }, avatar(),
      h('div', { cls: 'msg-col' }, h('div', { cls: 'think', role: 'status' }, h('span', { cls: 'think-dots', 'aria-hidden': 'true' }, h('i'), h('i'), h('i')), label)));
    li.__label = label;
    el.thread.appendChild(li);
    scrollEnd(true);
    return li;
  }
  function setThink(li, text) {
    var t = String(text).replace(/\s*\([^)]*\)\s*$/, '');
    if (li.__label.textContent === t) return;
    li.__label.classList.remove('is-swap');
    void li.__label.offsetWidth;
    li.__label.textContent = t;
    if (!reduce) li.__label.classList.add('is-swap');
  }
  function poll(token, think) {
    return new Promise(function (resolve) {
      var since = 0, tries = 0;
      function again(ms) {
        if (++tries > 360) { think.remove(); note('The answer is taking too long. Try again in a moment.'); resolve(); return; }
        setTimeout(tick, ms);
      }
      function tick() {
        fetch('/api/run/' + token + '?since=' + since, { headers: { Accept: 'application/json' }, cache: 'no-store' }).then(function (r) { if (r.status === 0 || r.status === 429 || r.status >= 500) throw new Error('busy'); return PH.readJson(r); }).then(function (j) {
          var done = false;
          (j.events || []).forEach(function (ev) {
            since = Math.max(since, ev.seq);
            var d = ev.data || {};
            if (ev.type === 'step' && d.status === 'running' && d.label) setThink(think, d.label);
            else if (ev.type === 'chat' && d.message) {
              done = true;
              var ans = renderMessage(d.message, true);
              think.parentNode.replaceChild(ans, think);
              arrived(ans);
            } else if (ev.type === 'error') {
              done = true;
              think.remove();
              if (d.event) append(d.event); else note(d.message || 'Something went wrong.');
            }
          });
          if (done) { touch(); resolve(); } else again(700);
        }).catch(function () { again(1500); });
      }
      tick();
    });
  }
  function send(text, auto) {
    text = String(text || '').trim();
    if (!text || state.busy) return;
    setBusy(true);
    if (!auto) { el.input.value = ''; grow(); }
    var w = connected();
    ensureChat().then(function (chat) {
      return api('POST', '/api/chat/' + chat.id + '/message', { text: text, wallet: w ? w.address : null });
    }).then(function (j) {
      append(j.user);
      touch(text);
      return poll(j.token, thinking());
    }).catch(function (e) {
      if (!auto && !el.input.value) { el.input.value = text; grow(); }
      note(e.message);
    }).then(function () {
      setBusy(false);
      el.input.focus();
    });
  }

  // ---------- the composer ----------
  function grow() {
    el.input.style.height = 'auto';
    el.input.style.height = Math.min(el.input.scrollHeight, 168) + 'px';
  }
  el.input.addEventListener('input', grow);
  el.input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(el.input.value); }
  });
  el.form.addEventListener('submit', function (e) { e.preventDefault(); send(el.input.value); });
  Array.prototype.forEach.call(root.querySelectorAll('[data-chat-example]'), function (b) {
    b.addEventListener('click', function () { send(b.textContent); });
  });
  // Buttons under an answer that ask the next question.
  el.thread.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-chat-ask]');
    if (b) send(b.getAttribute('data-chat-ask'), true);
  });
  window.addEventListener('storage', function (e) { if (e.key === 'ph_wallet') renderWallet(); });

  // ---------- start ----------
  setEmpty(true);
  renderWallet();
  loadList().then(function () {
    var want = new URLSearchParams(location.search).get('c') || LS.get('ph_chat_active');
    if (want && state.chats.some(function (c) { return c.id === want; })) open(want); else fresh();
  }).catch(function (e) { fresh(); note('Your chats could not be loaded: ' + e.message); });
  el.input.focus();
})();
