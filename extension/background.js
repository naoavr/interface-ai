/* IDDMask v2.7.0 — extensão: fala com o servidor IDDMask (a página nunca vê a chave de acesso) */
'use strict';

async function settings() {
  const s = await chrome.storage.local.get(['server', 'token', 'pasteMask']);
  return { server: (s.server || '').replace(/\/+$/, ''), token: s.token || '', pasteMask: s.pasteMask !== false };
}

async function call(path, body, method) {
  const s = await settings();
  if (!s.server || !s.token) {
    return { error: 'Configure o endereço do IDDMask e a chave de acesso nas opções da extensão.' };
  }
  try {
    const r = await fetch(s.server + path, {
      method: method || 'POST',
      headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + s.token },
      body: method === 'GET' ? undefined : JSON.stringify(body)
    });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) { return { error: (j.error && j.error.message) || ('Erro ' + r.status + ' do servidor IDDMask.'), code: j.error && j.error.code }; }
    return j;
  } catch (e) {
    return { error: 'Sem ligação ao servidor IDDMask (' + s.server + ').' };
  }
}

chrome.runtime.onMessage.addListener((msg, sender, reply) => {
  if (msg && msg.type === 'mask') { call('/v1/iddmask/mask', { text: String(msg.text || '') }).then(reply); return true; }
  if (msg && msg.type === 'unmask') { call('/v1/iddmask/unmask', { text: String(msg.text || '') }).then(reply); return true; }
  if (msg && msg.type === 'test') { call('/v1/models', null, 'GET').then(reply); return true; }
  if (msg && msg.type === 'settings') { settings().then(s => reply({ configured: !!(s.server && s.token), pasteMask: s.pasteMask })); return true; }
  return false;
});

chrome.commands.onCommand.addListener(async (cmd, tab) => {
  if (cmd === 'mask-prompt' && tab && tab.id) { chrome.tabs.sendMessage(tab.id, { type: 'mask-prompt' }).catch(() => {}); }
});
