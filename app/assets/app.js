/* IDDMask v2.1.0 — comportamento da interface (sem dependências) */
(function () {
  'use strict';
  var csrf = document.body.getAttribute('data-csrf') || '';

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

  // ---------------------------------------------------------------- confirmações
  $$('form.js-confirm').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (!window.confirm(f.getAttribute('data-confirm') || 'Confirmar?')) { e.preventDefault(); }
    });
  });

  // ---------------------------------------------------------------- mudar de projeto
  $$('.js-goto').forEach(function (s) {
    s.addEventListener('change', function () { window.location.href = s.value; });
  });

  // ---------------------------------------------------------------- mostrar/esconder
  $$('.js-toggle').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = document.getElementById(b.getAttribute('data-target'));
      if (t) { t.classList.toggle('hidden'); }
    });
  });

  // ---------------------------------------------------------------- selecionar documentos para perguntar
  var selAsk = $('.js-selask');
  if (selAsk) {
    var selCount = $('.js-selcount');
    var selAll = $('.js-selall');
    var selHint = selCount.textContent;
    var selUpdate = function () {
      var boxes = $$('.js-sel');
      var n = boxes.filter(function (b) { return b.checked; }).length;
      selAsk.disabled = n === 0;
      selCount.textContent = n ? n + ' documento(s) selecionado(s).' : selHint;
      if (selAll) { selAll.checked = n > 0 && n === boxes.length; selAll.indeterminate = n > 0 && n < boxes.length; }
    };
    $$('.js-sel').forEach(function (b) { b.addEventListener('change', selUpdate); });
    if (selAll) {
      selAll.addEventListener('change', function () {
        $$('.js-sel').forEach(function (b) { b.checked = selAll.checked; });
        selUpdate();
      });
    }
    selUpdate();
  }

  // ---------------------------------------------------------------- envio de ficheiros e pastas
  var drop = $('.js-drop');
  if (drop) {
    var pid = drop.getAttribute('data-pid');
    var base = drop.getAttribute('data-base') || '';
    var maxBytes = parseInt(drop.getAttribute('data-max'), 10) * 1048576;
    var queue = $('.js-upq');
    var pending = [];
    var running = 0;
    var uploaded = 0;
    var PARALLEL = 3;

    function addItem(file, path) {
      var row = document.createElement('div');
      row.className = 'item';
      row.innerHTML = '<span>' + esc(path) + '</span><span class="muted">na fila</span>';
      queue.appendChild(row);
      pending.push({ file: file, path: path, row: row });
    }

    function next() {
      while (running < PARALLEL && pending.length) { send(pending.shift()); }
      if (!running && !pending.length && uploaded) { setTimeout(function () { window.location.reload(); }, 800); }
    }

    function send(it) {
      var st = it.row.lastChild;
      if (it.file.size > maxBytes) { st.textContent = 'demasiado grande'; st.className = 'pill err'; return next(); }
      running++;
      var fd = new FormData();
      fd.append('_csrf', csrf);
      fd.append('file', it.file, it.file.name);
      fd.append('path', it.path);
      fd.append('base', base);
      var xhr = new XMLHttpRequest();
      xhr.open('POST', '/p/' + pid + '/upload');
      xhr.setRequestHeader('X-Requested-With', 'fetch');
      xhr.upload.onprogress = function (e) {
        if (e.lengthComputable) { st.textContent = Math.round(100 * e.loaded / e.total) + '%'; }
      };
      xhr.onload = function () {
        running--;
        var r = {};
        try { r = JSON.parse(xhr.responseText); } catch (e) { r = { error: 'Resposta inválida (' + xhr.status + ')' }; }
        if (r.error) { st.textContent = r.error; st.className = 'pill err'; }
        else { uploaded++; st.textContent = r.duplicate ? 'já existia' : 'enviado'; st.className = r.duplicate ? 'pill grey' : 'pill ok'; }
        next();
      };
      xhr.onerror = function () { running--; st.textContent = 'falha de rede'; st.className = 'pill err'; next(); };
      xhr.send(fd);
    }

    function addFiles(list) {
      Array.prototype.forEach.call(list, function (f) { addItem(f, f.webkitRelativePath || f.name); });
      next();
    }

    // pastas arrastadas: percorre a árvore mantendo os caminhos
    function walk(entry, prefix, done) {
      if (entry.isFile) {
        entry.file(function (f) { addItem(f, prefix + f.name); done(); }, done);
      } else if (entry.isDirectory) {
        var reader = entry.createReader();
        var all = [];
        (function readBatch() {
          reader.readEntries(function (ents) {
            if (!ents.length) {
              var left = all.length;
              if (!left) { return done(); }
              all.forEach(function (e) { walk(e, prefix + entry.name + '/', function () { if (--left === 0) { done(); } }); });
              return;
            }
            all = all.concat(Array.prototype.slice.call(ents));
            readBatch();
          }, done);
        })();
      } else { done(); }
    }

    ['dragenter', 'dragover'].forEach(function (ev) {
      drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
      drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('over'); });
    });
    drop.addEventListener('drop', function (e) {
      var items = e.dataTransfer.items;
      if (items && items.length && items[0].webkitGetAsEntry) {
        var entries = [];
        for (var i = 0; i < items.length; i++) { var en = items[i].webkitGetAsEntry(); if (en) { entries.push(en); } }
        var left = entries.length;
        entries.forEach(function (en) { walk(en, '', function () { if (--left === 0) { next(); } }); });
      } else {
        addFiles(e.dataTransfer.files);
      }
    });
    $$('.js-files, .js-folder').forEach(function (inp) {
      inp.addEventListener('change', function () { addFiles(inp.files); inp.value = ''; });
    });

    // atualizar estados enquanto há documentos em processamento
    var busy = ['pending', 'extracting', 'detecting', 'masking', 'embedding'];
    function anyBusy() { return $$('.js-status').some(function (s) { return busy.indexOf(s.getAttribute('data-status')) >= 0; }); }
    if (anyBusy()) {
      var timer = setInterval(function () {
        fetch('/p/' + pid + '/status', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            var changed = false;
            (j.documents || []).forEach(function (d) {
              var tr = $('tr[data-doc="' + d.id + '"] .js-status');
              if (tr && tr.getAttribute('data-status') !== d.status) { changed = true; }
            });
            if (changed) { clearInterval(timer); window.location.reload(); }
          }).catch(function () {});
      }, 4000);
    }
  }

  // ---------------------------------------------------------------- revisão
  var review = $('.js-review');
  if (review) {
    function sync(id, on) {
      $$('mark[data-ent="' + id + '"]').forEach(function (m) { m.classList.toggle('hl-off', !on); });
    }
    $$('.ent input', review).forEach(function (cb) {
      cb.addEventListener('change', function () { sync(cb.value, cb.checked); });
    });
    $$('mark[data-ent]', review).forEach(function (m) {
      m.addEventListener('click', function () {
        var id = m.getAttribute('data-ent');
        var cb = $('.ent input[value="' + id + '"]', review);
        if (!cb) { return; }
        cb.checked = !cb.checked;
        sync(id, cb.checked);
        var row = cb.closest('.ent');
        row.scrollIntoView({ block: 'nearest' });
        row.classList.add('flash-on');
        setTimeout(function () { row.classList.remove('flash-on'); }, 900);
      });
    });
    $$('.js-all', review).forEach(function (b) {
      b.addEventListener('click', function () {
        var on = b.getAttribute('data-on') === '1';
        $$('.ent input', review).forEach(function (cb) { cb.checked = on; sync(cb.value, on); });
      });
    });
    var addBtn = $('.js-addterm', review);
    if (addBtn) {
      addBtn.addEventListener('click', function () {
        var box = $('.js-terms', review);
        var row = box.firstElementChild.cloneNode(true);
        row.querySelector('input').value = '';
        row.querySelector('select').value = 'TERMO';
        box.appendChild(row);
        row.querySelector('input').focus();
      });
    }
  }

  // ---------------------------------------------------------------- código QR do 2FA (gerado localmente)
  var qrBox = $('.js-qr');
  if (qrBox && window.qrcode) {
    var qr = window.qrcode(0, 'M');
    qr.addData(qrBox.getAttribute('data-uri'));
    qr.make();
    qrBox.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 3, scalable: true });
  }

  // ---------------------------------------------------------------- atualizações
  var upd = $('.js-upd');
  if (upd && upd.getAttribute('data-busy') === '1') {
    setInterval(function () {
      fetch('/admin/updates/status', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          var busyNow = j.pending || (j.status && (j.status.state === 'running' || j.status.state === 'rolling_back'));
          if (!busyNow) { window.location.reload(); }
        }).catch(function () { /* a plataforma pode estar a reiniciar */ });
    }, 5000);
  }

  // ---------------------------------------------------------------- cópias de segurança
  var bk = $('.js-bk');
  if (bk && bk.getAttribute('data-busy') === '1') {
    setInterval(function () {
      fetch('/admin/backups/status', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.pending && !(j.status && j.status.state === 'running')) { window.location.reload(); }
        }).catch(function () {});
    }, 5000);
  }

  // ---------------------------------------------------------------- conversa
  var ask = $('.js-ask');
  if (ask) {
    var msgs = $('.js-msgs');
    var err = $('.js-ask-err');
    var ta = ask.querySelector('textarea');
    if (msgs) { msgs.lastElementChild && msgs.lastElementChild.scrollIntoView({ block: 'end' }); }
    ta.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); ask.requestSubmit(); }
    });
    ask.addEventListener('submit', function (e) {
      e.preventDefault();
      var q = ta.value.trim();
      if (!q) { return; }
      var btn = ask.querySelector('button[type=submit]');
      btn.disabled = true;
      err.textContent = '';
      var empty = msgs.querySelector('.empty');
      if (empty) { empty.remove(); }
      var u = document.createElement('div');
      u.className = 'msg-u';
      u.textContent = q;
      msgs.appendChild(u);
      var w = document.createElement('div');
      w.className = 'msg-a';
      w.innerHTML = '<div class="body"><span class="typing"><i></i><i></i><i></i></span> <span class="muted small">a mascarar e a perguntar à IA…</span></div>';
      msgs.appendChild(w);
      w.scrollIntoView({ block: 'end' });
      var fail = function (msg) {
        w.remove();
        err.textContent = msg;
        btn.disabled = false;
      };
      var flag = ask.querySelector('.js-confirm-flag');
      var done = function (j) {
        if (j.warn) {
          // v2.5.0: política "avisar": confirmar antes de enviar
          w.remove(); u.remove();
          btn.disabled = false;
          err.textContent = '';
          var box = document.createElement('span');
          box.className = 'askwarn';
          var t = document.createElement('span');
          t.textContent = j.warn;
          var yes = document.createElement('button');
          yes.type = 'button'; yes.className = 'btn sm primary'; yes.textContent = 'Enviar mesmo assim';
          var no = document.createElement('button');
          no.type = 'button'; no.className = 'btn sm'; no.textContent = 'Cancelar';
          yes.addEventListener('click', function () { if (flag) { flag.value = '1'; } err.textContent = ''; ask.requestSubmit(); });
          no.addEventListener('click', function () { err.textContent = ''; ta.focus(); });
          box.appendChild(t); box.appendChild(yes); box.appendChild(no);
          err.appendChild(box);
          return;
        }
        if (flag) { flag.value = '0'; }
        if (j.error) { fail(j.error); return; }
        window.location.href = '/p/' + ask.getAttribute('data-pid') + '/chat?c=' + j.conversation_id;
      };
      // a resposta chega em streaming (SSE): o texto aparece enquanto a IA escreve, já com os valores reais
      var live = null;
      var onEvent = function (name, data) {
        var j;
        try { j = JSON.parse(data); } catch (x) { return; }
        if (name === 'delta') {
          if (!live) {
            w.innerHTML = '';
            live = document.createElement('div');
            live.className = 'body streaming';
            w.appendChild(live);
          }
          live.textContent += j.text;
          if (window.innerHeight + window.scrollY >= document.body.scrollHeight - 120) { w.scrollIntoView({ block: 'end' }); }
        } else if (name === 'done' || name === 'error') {
          finished = true;
          done(j);
        }
      };
      var finished = false;
      fetch(ask.getAttribute('action'), {
        method: 'POST', body: new FormData(ask), credentials: 'same-origin',
        headers: { 'Accept': 'text/event-stream', 'X-Requested-With': 'fetch' }
      }).then(function (r) {
        var ct = r.headers.get('Content-Type') || '';
        if (ct.indexOf('text/event-stream') !== 0 || !r.body || !r.body.getReader) {
          return r.text().then(function (t) {
            var j;
            try { j = JSON.parse(t); } catch (x) { j = { error: 'Resposta inválida do servidor (' + r.status + ').' }; }
            done(j);
          });
        }
        var reader = r.body.getReader();
        var dec = new TextDecoder();
        var buf = '';
        var pump = function () {
          return reader.read().then(function (res) {
            if (res.value) { buf += dec.decode(res.value, { stream: true }); }
            var p;
            while ((p = buf.indexOf('\n\n')) !== -1) {
              var block = buf.slice(0, p);
              buf = buf.slice(p + 2);
              var name = 'message';
              var data = '';
              block.split('\n').forEach(function (line) {
                if (line.indexOf('event:') === 0) { name = line.slice(6).trim(); }
                else if (line.indexOf('data:') === 0) { data += line.slice(5).replace(/^ /, ''); }
              });
              if (data) { onEvent(name, data); }
            }
            if (res.done) {
              if (!finished) { fail(live ? 'A ligação caiu antes do fim da resposta. Recarregue a conversa.' : 'Falha de ligação. Tente novamente.'); }
              return;
            }
            return pump();
          });
        };
        return pump();
      }).catch(function () {
        if (!finished) { fail('Falha de ligação. Tente novamente.'); }
      });
    });
  }

  // v2.1.0 — menus de exportação: fechar ao clicar fora, ao escolher uma opção ou com Esc
  document.addEventListener('click', function (e) {
    document.querySelectorAll('details.dd[open]').forEach(function (d) {
      if (!d.contains(e.target) || (e.target.closest && e.target.closest('.dd-menu a'))) { d.removeAttribute('open'); }
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { document.querySelectorAll('details.dd[open]').forEach(function (d) { d.removeAttribute('open'); }); }
  });
})();
