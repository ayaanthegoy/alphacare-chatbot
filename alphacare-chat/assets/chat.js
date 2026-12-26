// Alpha Care — AI chat assistant window. Talks to the plugin's REST endpoint (ACCHAT_CONFIG.endpoint).
(function () {
  'use strict';

  if (document.getElementById('acchat')) return;
  var cfg = window.ACCHAT_CONFIG || {};
  if (!cfg.endpoint) return;

  var ENDPOINT = cfg.endpoint;
  var STORE_KEY = 'acchat_v1';
  var MAX_CHARS = 1000;
  var MAX_TURNS = 12;
  var GREETING = "Hi, I'm the Alpha Care assistant. Ask me about printers and photocopiers (new, refurbished or rental), IT support and repairs, or websites and digital marketing.";
  var FALLBACK = "Sorry, I can't answer right now. Please message us on WhatsApp or use the Contact us page, and the team will help you.";
  var CHIPS = [
    ['Buy or rent a copier', 'I need a photocopier for my office. Should I buy new, buy refurbished or rent?'],
    ['Refurbished printers', 'What refurbished printers and photocopiers do you have?'],
    ['Repairs & IT support', 'What IT support and repair services do you offer?'],
    ['Websites & marketing', 'Tell me about your website design and digital marketing services.']
  ];
  var ICON_CHAT = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/></svg>';
  var ICON_CLOSE = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
  var ICON_SEND = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12l16-8-6 16-3-7z"/></svg>';

  /* ---------- State (kept for the browser tab's session) ---------- */
  // history: [{ role: 'user' | 'assistant', content: string, local?: true }]
  // "local" entries are notices shown to the visitor but never sent to the server.
  var state = { open: false, history: [] };
  try {
    var saved = JSON.parse(sessionStorage.getItem(STORE_KEY) || 'null');
    if (saved && Array.isArray(saved.history)) {
      state.open = !!saved.open;
      state.history = saved.history.filter(function (m) {
        return m && (m.role === 'user' || m.role === 'assistant') && typeof m.content === 'string';
      });
    }
  } catch (e) { /* storage unavailable: start fresh */ }
  function save() {
    try { sessionStorage.setItem(STORE_KEY, JSON.stringify(state)); } catch (e) { /* ignore */ }
  }

  /* ---------- DOM helpers ---------- */
  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = text;
    return node;
  }

  // Turn URLs and email addresses in plain text into links. Text is never parsed as HTML.
  var LINK_RE = /(https?:\/\/[^\s<>"')\]]+|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,})/gi;
  function appendLinked(parent, text) {
    var last = 0;
    String(text).replace(LINK_RE, function (match, _g, offset) {
      var clean = match.replace(/[.,;:!?]+$/, '');
      if (offset > last) parent.appendChild(document.createTextNode(text.slice(last, offset)));
      var a = el('a', null, clean);
      a.href = /^https?:\/\//i.test(clean) ? clean : 'mailto:' + clean;
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
      parent.appendChild(a);
      last = offset + clean.length;
      return match;
    });
    if (last < text.length) parent.appendChild(document.createTextNode(text.slice(last)));
  }

  /* ---------- Build the widget ---------- */
  var root = el('div', cfg.position === 'left' ? 'acchat-left' : 'acchat-right');
  root.id = 'acchat';

  var launcher = el('button', 'acchat-launcher');
  launcher.type = 'button';
  launcher.setAttribute('aria-label', 'Chat with the Alpha Care assistant');
  launcher.setAttribute('aria-expanded', 'false');
  launcher.setAttribute('aria-controls', 'acchat-panel');
  launcher.innerHTML = ICON_CHAT;

  var panel = el('div', 'acchat-panel');
  panel.id = 'acchat-panel';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Chat with the Alpha Care assistant');
  panel.hidden = true;

  var header = el('div', 'acchat-header');
  var titles = el('div', 'acchat-titles');
  var title = el('p', 'acchat-title');
  title.appendChild(el('span', 'acchat-dot'));
  title.appendChild(document.createTextNode('Alpha Care'));
  titles.appendChild(title);
  titles.appendChild(el('p', 'acchat-subtitle', 'Online assistant'));
  var closeBtn = el('button', 'acchat-close');
  closeBtn.type = 'button';
  closeBtn.setAttribute('aria-label', 'Close chat');
  closeBtn.innerHTML = ICON_CLOSE;
  header.appendChild(titles);
  header.appendChild(closeBtn);

  var log = el('div', 'acchat-log');
  log.setAttribute('role', 'log');
  log.setAttribute('aria-live', 'polite');
  log.tabIndex = 0;

  var chips = el('div', 'acchat-chips');
  CHIPS.forEach(function (c) {
    var b = el('button', 'acchat-chip', c[0]);
    b.type = 'button';
    b.addEventListener('click', function () { send(c[1]); });
    chips.appendChild(b);
  });

  var form = el('form', 'acchat-form');
  var input = el('textarea', 'acchat-input');
  input.rows = 1;
  input.maxLength = MAX_CHARS;
  input.placeholder = 'Type your question…';
  input.setAttribute('aria-label', 'Your message');
  var sendBtn = el('button', 'acchat-send');
  sendBtn.type = 'submit';
  sendBtn.setAttribute('aria-label', 'Send');
  sendBtn.innerHTML = ICON_SEND;
  form.appendChild(input);
  form.appendChild(sendBtn);

  var footer = el('div', 'acchat-footer');
  var actions = el('div', 'acchat-actions');
  if (cfg.whatsapp) {
    var wa = el('a', 'acchat-action acchat-action-primary', 'WhatsApp us');
    wa.href = 'https://wa.me/' + cfg.whatsapp;
    wa.target = '_blank';
    wa.rel = 'noopener noreferrer';
    actions.appendChild(wa);
  }
  if (cfg.contact) {
    var contact = el('a', 'acchat-action', 'Get a quote');
    contact.href = cfg.contact;
    actions.appendChild(contact);
  }
  if (actions.childNodes.length) footer.appendChild(actions);
  footer.appendChild(el('p', 'acchat-note', 'AI assistant. Prices and availability are confirmed by our team.'));

  panel.appendChild(header);
  panel.appendChild(log);
  panel.appendChild(chips);
  panel.appendChild(form);
  panel.appendChild(footer);
  root.appendChild(panel);
  root.appendChild(launcher);

  /* ---------- Rendering ---------- */
  function addBubble(role, text) {
    var row = el('div', 'acchat-row acchat-row-' + (role === 'user' ? 'user' : 'bot'));
    var bubble = el('div', 'acchat-bubble');
    bubble.dir = 'auto'; // Arabic replies read right to left
    appendLinked(bubble, text);
    row.appendChild(bubble);
    log.appendChild(row);
    log.scrollTop = log.scrollHeight;
    return row;
  }
  var typingRow = null;
  function setTyping(on) {
    if (on && !typingRow) {
      typingRow = el('div', 'acchat-row acchat-row-bot');
      var bubble = el('div', 'acchat-bubble acchat-typing');
      bubble.setAttribute('aria-label', 'Assistant is typing');
      bubble.appendChild(el('span'));
      bubble.appendChild(el('span'));
      bubble.appendChild(el('span'));
      typingRow.appendChild(bubble);
      log.appendChild(typingRow);
      log.scrollTop = log.scrollHeight;
    } else if (!on && typingRow) {
      typingRow.parentNode.removeChild(typingRow);
      typingRow = null;
    }
  }
  function renderAll() {
    log.textContent = '';
    addBubble('assistant', GREETING);
    state.history.forEach(function (m) { addBubble(m.role, m.content); });
    chips.hidden = state.history.length > 0;
  }

  /* ---------- Sending ---------- */
  var pending = false;
  function setPending(on) {
    pending = on;
    sendBtn.disabled = on;
    setTyping(on);
  }
  function pushAssistant(text, local) {
    var entry = { role: 'assistant', content: text };
    if (local) entry.local = true;
    state.history.push(entry);
    addBubble('assistant', text);
    save();
  }

  function send(text) {
    text = String(text || '').trim().slice(0, MAX_CHARS);
    if (!text || pending) return;

    state.history.push({ role: 'user', content: text });
    addBubble('user', text);
    chips.hidden = true;
    input.value = '';
    autoGrow();
    save();
    setPending(true);

    var payload = state.history
      .filter(function (m) { return !m.local; })
      .slice(-MAX_TURNS)
      .map(function (m) { return { role: m.role, content: m.content }; });

    fetch(ENDPOINT, {
      method: 'POST',
      credentials: 'omit', // no login cookies, so cached pages never send a stale WordPress nonce
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ messages: payload })
    })
      .then(function (res) {
        return res.json().then(
          function (data) { return { ok: res.ok, data: data }; },
          function () { return { ok: false, data: null }; }
        );
      })
      .then(function (r) {
        var reply = r.data && typeof r.data.reply === 'string' ? r.data.reply.trim() : '';
        setPending(false);
        if (r.ok && reply) pushAssistant(reply, false);
        else pushAssistant(reply || FALLBACK, true);
      })
      .catch(function () {
        setPending(false);
        pushAssistant(FALLBACK, true);
      })
      .then(function () {
        if (state.open) input.focus();
      });
  }

  function autoGrow() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 120) + 'px';
  }

  /* ---------- Open / close ---------- */
  function setOpen(open, moveFocus) {
    state.open = open;
    panel.hidden = !open;
    root.classList.toggle('acchat-open', open);
    launcher.setAttribute('aria-expanded', open ? 'true' : 'false');
    launcher.innerHTML = open ? ICON_CLOSE : ICON_CHAT;
    save();
    if (open) {
      log.scrollTop = log.scrollHeight;
      if (moveFocus) input.focus();
    } else if (moveFocus) {
      launcher.focus();
    }
  }

  launcher.addEventListener('click', function () { setOpen(!state.open, true); });
  closeBtn.addEventListener('click', function () { setOpen(false, true); });
  root.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && state.open) { e.stopPropagation(); setOpen(false, true); }
  });
  form.addEventListener('submit', function (e) { e.preventDefault(); send(input.value); });
  input.addEventListener('input', autoGrow);
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(input.value); }
  });

  document.body.appendChild(root);
  renderAll();
  setOpen(state.open, false);
})();
