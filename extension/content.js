/* IDDMask v2.7.0 — extensão: mascara o que se cola ou escreve na caixa de pergunta das IAs
 *  - colar texto numa caixa de pergunta: o texto é mascarado antes de entrar (pode desligar nas opções);
 *  - Ctrl+Shift+M ou o botão «Mascarar»: mascara o texto que já está na caixa;
 *  - «Ver valores reais»: troca, só no seu ecrã, os marcadores das respostas pelos valores reais.
 * O texto vai só para o seu servidor IDDMask; a chave de acesso fica na extensão. */
(function () {
  'use strict';
  if (window.__iddmask) { return; }
  window.__iddmask = true;
  var TOKEN = /\[[A-Z]+(?:_[A-Z]+)*_\d+\]/g;

  function send(msg) {
    return new Promise(function (resolve) {
      try { chrome.runtime.sendMessage(msg, function (r) { resolve(r || { error: 'Extensão indisponível.' }); }); }
      catch (e) { resolve({ error: 'Extensão indisponível (recarregue a página).' }); }
    });
  }

  function editable(el) {
    if (!el || el.nodeType !== 1) { return null; }
    if (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && /^(text|search)?$/i.test(el.type || ''))) { return el; }
    var ce = el.closest && el.closest('[contenteditable=""],[contenteditable="true"],[contenteditable="plaintext-only"]');
    return ce || null;
  }

  function promptBox() {
    var a = editable(document.activeElement);
    if (a) { return a; }
    var c = document.querySelectorAll('textarea, [contenteditable="true"], [contenteditable=""]');
    for (var i = 0; i < c.length; i++) { if (c[i].offsetParent !== null) { return c[i]; } }
    return null;
  }

  function textOf(el) { return el.tagName === 'TEXTAREA' || el.tagName === 'INPUT' ? el.value : el.innerText; }

  function insert(el, text, replaceAll) {
    el.focus();
    if (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') {
      var start = replaceAll ? 0 : el.selectionStart, end = replaceAll ? el.value.length : el.selectionEnd;
      var setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value').set;
      setter.call(el, el.value.slice(0, start) + text + el.value.slice(end));
      el.selectionStart = el.selectionEnd = start + text.length;
      el.dispatchEvent(new Event('input', { bubbles: true }));
      return;
    }
    if (replaceAll) {
      var r = document.createRange();
      r.selectNodeContents(el);
      var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r);
    }
    // execCommand mantém o editor da página (ProseMirror, Quill…) a par da alteração
    if (!document.execCommand('insertText', false, text)) {
      el.textContent = text;
      el.dispatchEvent(new InputEvent('input', { bubbles: true, data: text, inputType: 'insertText' }));
    }
  }

  var toastEl = null;
  function toast(msg, kind) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'iddmask-toast'; document.documentElement.appendChild(toastEl); }
    toastEl.textContent = msg;
    toastEl.setAttribute('data-kind', kind || 'ok');
    toastEl.classList.add('on');
    clearTimeout(toastEl._t);
    toastEl._t = setTimeout(function () { toastEl.classList.remove('on'); }, kind === 'error' ? 7000 : 3500);
  }

  async function maskInto(el, text, replaceAll) {
    toast('IDDMask: a mascarar…', 'info');
    var r = await send({ type: 'mask', text: text });
    if (r.error) { toast('IDDMask: ' + r.error, 'error'); return false; }
    if (r.warn && r.warn.length && !window.confirm('IDDMask: ' + r.warn_message + '\n\nInserir mesmo assim?')) { toast('IDDMask: cancelado.', 'info'); return false; }
    insert(el, r.masked, replaceAll);
    var n = (r.masked.match(TOKEN) || []).length;
    toast(n ? 'IDDMask: ' + n + ' dado(s) substituído(s) por marcadores.' : 'IDDMask: nada para mascarar.', 'ok');
    return true;
  }

  // ---------------- colar
  var pasteOn = true;
  send({ type: 'settings' }).then(function (s) { pasteOn = s.pasteMask !== false; });
  document.addEventListener('paste', function (e) {
    if (!pasteOn || e.__iddmask) { return; }
    var el = editable(e.target);
    var text = e.clipboardData && e.clipboardData.getData('text/plain');
    if (!el || !text || text.length < 3) { return; }
    e.preventDefault();
    e.stopImmediatePropagation();
    maskInto(el, text, false);
  }, true);

  // ---------------- mascarar a caixa inteira (atalho ou botão)
  async function maskPrompt() {
    var el = promptBox();
    if (!el) { toast('IDDMask: clique primeiro na caixa de pergunta.', 'error'); return; }
    var t = textOf(el);
    if (!t.trim()) { toast('IDDMask: a caixa está vazia.', 'info'); return; }
    await maskInto(el, t, true);
  }
  chrome.runtime.onMessage.addListener(function (m) { if (m && m.type === 'mask-prompt') { maskPrompt(); } });
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'M' || e.key === 'm')) { e.preventDefault(); maskPrompt(); }
  }, true);

  // ---------------- ver valores reais nas respostas (só no ecrã)
  async function reveal() {
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
      acceptNode: function (n) {
        if (!n.nodeValue || n.nodeValue.search(TOKEN) === -1) { return NodeFilter.FILTER_REJECT; }
        if (editable(n.parentElement) || n.parentElement.closest('.iddmask-bar, .iddmask-toast')) { return NodeFilter.FILTER_REJECT; }
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    var nodes = [], tokens = {};
    while (walker.nextNode()) { nodes.push(walker.currentNode); (walker.currentNode.nodeValue.match(TOKEN) || []).forEach(function (t) { tokens[t] = 1; }); }
    var list = Object.keys(tokens);
    if (!list.length) { toast('IDDMask: não há marcadores nesta página.', 'info'); return; }
    var r = await send({ type: 'unmask', text: list.join('\n') });
    if (r.error) { toast('IDDMask: ' + r.error, 'error'); return; }
    var vals = r.text.split('\n'), map = {};
    list.forEach(function (t, i) { if (vals[i] !== undefined && vals[i] !== t) { map[t] = vals[i]; } });
    var n = 0;
    nodes.forEach(function (node) {
      var v = node.nodeValue.replace(TOKEN, function (t) { if (map[t]) { n++; return map[t]; } return t; });
      if (v !== node.nodeValue) { node.nodeValue = v; if (node.parentElement) { node.parentElement.classList.add('iddmask-real'); } }
    });
    toast(n ? 'IDDMask: ' + n + ' marcador(es) trocados pelos valores reais (só no seu ecrã).' : 'IDDMask: estes marcadores não são do seu projeto.', n ? 'ok' : 'info');
  }

  // ---------------- barra flutuante
  var bar = document.createElement('div');
  bar.className = 'iddmask-bar';
  var b1 = document.createElement('button'); b1.type = 'button'; b1.textContent = 'Mascarar'; b1.title = 'Mascarar o texto da caixa de pergunta (Ctrl+Shift+M)';
  var b2 = document.createElement('button'); b2.type = 'button'; b2.textContent = 'Ver valores reais'; b2.title = 'Trocar os marcadores das respostas pelos valores reais, só no seu ecrã';
  b1.addEventListener('mousedown', function (e) { e.preventDefault(); });   // não tira o foco da caixa
  b1.addEventListener('click', maskPrompt);
  b2.addEventListener('click', reveal);
  var logo = document.createElement('span'); logo.className = 'iddmask-logo'; logo.textContent = 'IDDMask';
  bar.appendChild(logo); bar.appendChild(b1); bar.appendChild(b2);
  document.documentElement.appendChild(bar);
})();
