'use strict';
const $ = (id) => document.getElementById(id);
const msg = (t, ok) => { $('msg').textContent = t; $('msg').className = ok ? 'ok' : 'err'; };

chrome.storage.local.get(['server', 'token', 'pasteMask']).then((s) => {
  $('server').value = s.server || '';
  $('token').value = s.token || '';
  $('pasteMask').checked = s.pasteMask !== false;
});

function origin(u) { try { const x = new URL(u); return x.protocol === 'https:' || x.protocol === 'http:' ? x.origin : null; } catch (e) { return null; } }

$('f').addEventListener('submit', async (e) => {
  e.preventDefault();
  const o = origin($('server').value.trim());
  const token = $('token').value.trim();
  if (!o) { msg('Endereço inválido.', false); return; }
  if (!/^idm_/.test(token)) { msg('A chave de acesso começa por idm_.', false); return; }
  // a extensão só pode falar com o servidor que indicar (permissão pedida para esse endereço)
  const granted = await chrome.permissions.request({ origins: [o + '/*'] }).catch(() => false);
  if (!granted) { msg('Sem permissão para contactar ' + o + '.', false); return; }
  await chrome.storage.local.set({ server: o, token, pasteMask: $('pasteMask').checked });
  msg('Guardado. Recarregue as páginas das IAs que já estavam abertas.', true);
});

$('test').addEventListener('click', async () => {
  // só verifica a ligação e a chave (não cria marcadores no projeto)
  const r = await chrome.runtime.sendMessage({ type: 'test' });
  if (r && r.error) { msg(r.error, false); return; }
  msg('Ligação certa: o servidor aceitou a chave de acesso.', true);
});
