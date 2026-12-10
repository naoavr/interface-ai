'use strict';
chrome.runtime.sendMessage({ type: 'settings' }).then((s) => {
  document.getElementById('state').textContent = s && s.configured ? 'Ligada ao seu servidor IDDMask.' : 'Por configurar: indique o endereço e a chave de acesso.';
});
document.getElementById('opts').addEventListener('click', () => chrome.runtime.openOptionsPage());
