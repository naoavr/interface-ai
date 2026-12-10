<?php
/** IDDMask v2.2.0 — conversa com a IA sobre os documentos do projeto (privada; o autor pode partilhá-la, só leitura) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$pid = (int) $project['id'];
$cid = $conv ? (int) $conv['id'] : 0;
$folderNames = array_column($folders, 'path', 'id');
$scopeLabel = 'Projeto todo';
if ($scope && ($scope['folder_id'] ?? null) !== null) {
    $fid = (int) $scope['folder_id'];
    $scopeLabel = $fid === 0 ? 'Raiz do projeto' : 'Pasta ' . ($folderNames[$fid] ?? '?') . (($scope['recursive'] ?? true) ? ' (e subpastas)' : '');
}
if ($scope && !empty($scope['document_ids'])) {
    $n = count($scope['document_ids']);
    $scopeLabel = $n === 1 && $selDocs ? $selDocs[0]['original_name'] : $n . ' documentos escolhidos';
}
$selNames = implode(', ', array_column($selDocs, 'original_name'));
$lastUser = null;
$lastAsst = null;
foreach ($messages as $m) {
    if ($m['role'] === 'user') { $lastUser = $m; } else { $lastAsst = $m; }
}
$mineConv = !$conv || !empty($conv['mine']);
$myConvs = array_values(array_filter($conversations, static fn($c) => $c['mine']));
$sharedConvs = array_values(array_filter($conversations, static fn($c) => !$c['mine']));
$modeLabel = ['full' => 'documentos inteiros (em cache)', 'search' => 'excertos pesquisados', 'none' => 'sem documentos'];
?>
<div class="chatwrap">
  <aside class="convs">
    <a class="btn primary mb6" href="/p/<?= $pid ?>/chat">+ Nova conversa</a>
    <div class="convs-l">As suas conversas em <a href="/p/<?= $pid ?>"><?= V::e($project['name']) ?></a></div>
    <?php if (!$myConvs): ?><p class="muted small">Ainda sem conversas.</p><?php endif; ?>
    <?php foreach ($myConvs as $c): ?>
      <a class="c <?= (int) $c['id'] === $cid ? 'on' : '' ?>" href="/p/<?= $pid ?>/chat?c=<?= (int) $c['id'] ?>">
        <b><?= V::e($c['title_real'] ?: 'Conversa') ?></b><small><?= V::date($c['updated_at']) ?><?= (int) $c['shared'] ? ' · partilhada' : '' ?></small>
      </a>
    <?php endforeach; ?>
    <?php if ($sharedConvs): ?>
      <div class="convs-l">Partilhadas por outros membros</div>
      <?php foreach ($sharedConvs as $c): ?>
        <a class="c <?= (int) $c['id'] === $cid ? 'on' : '' ?>" href="/p/<?= $pid ?>/chat?c=<?= (int) $c['id'] ?>">
          <b><?= V::e($c['title_real'] ?: 'Conversa') ?></b><small><?= V::e($c['author']) ?> · <?= V::date($c['updated_at']) ?></small>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </aside>

  <main class="chat">
    <div class="chat-head">
      <h1 class="h18"><?= $conv ? V::e(mb_strimwidth($conversations[array_search($cid, array_map('intval', array_column($conversations, 'id')), true)]['title_real'] ?? 'Conversa', 0, 90, '…')) : 'Nova conversa' ?></h1>
      <div class="actions small">
        <?php if ($conv): ?>
          <span class="pill grey" title="<?= V::e($selNames) ?>">Âmbito: <?= V::e($scopeLabel) ?></span>
          <?php if ($mineConv): ?>
          <form class="inline" method="post" action="/c/<?= $cid ?>/share">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="shared" value="<?= (int) $conv['shared'] ? '0' : '1' ?>">
            <button class="btn sm" type="submit" title="<?= (int) $conv['shared'] ? 'Volta a ser visível só para si' : 'Quem tem acesso ao projeto passa a poder lê-la (sem a continuar)' ?>"><?= (int) $conv['shared'] ? 'Deixar de partilhar' : 'Partilhar com o projeto' ?></button>
          </form>
          <form class="inline js-confirm" data-confirm="Apagar esta conversa?" method="post" action="/c/<?= $cid ?>/delete">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm danger" type="submit">Apagar</button>
          </form>
          <?php else: ?>
          <span class="pill info">Conversa de <?= V::e($conv['author']) ?> · só leitura</span>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <?php if (!empty($limitNote)): ?>
      <div class="flash <?= $limitNote[0] === 'error' ? 'error' : 'warn' ?> js-limit"><?= V::e($limitNote[1]) ?></div>
    <?php endif; ?>
    <div class="msgs js-msgs">
      <?php if (!$messages): ?>
        <div class="empty">
          <?php if ($selDocs): ?>
            Faça uma pergunta sobre <?= count($selDocs) === 1 ? 'o documento' : 'os ' . V::num(count($selDocs)) . ' documentos' ?> escolhido(s): <b><?= V::e($selNames) ?></b>. Os dados pessoais são substituídos por marcadores antes do envio.
          <?php elseif ($readyDocs): ?>
            Faça uma pergunta sobre os <?= V::num($readyDocs) ?> documento(s) prontos deste projeto. Os dados pessoais são substituídos por marcadores antes do envio.
          <?php else: ?>
            Ainda não há documentos prontos neste projeto. <a href="/p/<?= $pid ?>">Envie e reveja documentos</a> primeiro.
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php foreach ($messages as $m): ?>
        <?php if ($m['role'] === 'user'): ?>
          <div class="msg-u"><?= V::e($m['content']) ?></div>
        <?php else: ?>
          <div class="msg-a">
            <div class="body"><?= V::answer($m['content']) ?></div>
            <?php if ($m['sources']): ?>
              <div class="srcs"><?php foreach ($m['sources'] as $s): ?><span><?= V::e($s['name']) ?><?= $s['pages'] ? ' · p. ' . V::e($s['pages']) : '' ?></span><?php endforeach; ?></div>
            <?php endif; ?>
            <div class="msg-meta">
              <span><?= V::e($m['model'] ?? '') ?></span>
              <?php if ((int) $m['from_cache']): ?><span class="pill ok">cache local · 0 tokens</span><?php endif; ?>
              <button type="button" class="js-toggle" data-target="mk<?= (int) $m['id'] ?>">ver o que a IA escreveu</button>
            </div>
            <div class="masked hidden" id="mk<?= (int) $m['id'] ?>"><?= V::tokens($m['content_masked']) ?></div>
          </div>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>

    <?php if ($mineConv): ?>
    <div class="composer">
      <form class="js-ask" method="post" action="/p/<?= $pid ?>/ask" data-pid="<?= $pid ?>">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <input type="hidden" name="conversation_id" value="<?= $cid ?>">
        <input type="hidden" name="confirm" value="0" class="js-confirm-flag">
        <label class="sr" for="q">Pergunta</label>
        <textarea id="q" name="question" rows="2" required placeholder="Pergunte algo sobre os documentos…"></textarea>
        <?php if (!$conv && $selDocs): ?>
          <?php foreach ($selDocs as $sd): ?><input type="hidden" name="document_ids[]" value="<?= (int) $sd['id'] ?>"><?php endforeach; ?>
          <a class="btn sm" href="/p/<?= $pid ?>/chat" title="<?= V::e($selNames) ?>"><?= V::num(count($selDocs)) ?> doc. · limpar</a>
        <?php elseif (!$conv): ?>
          <select name="folder_id" aria-label="Âmbito da pergunta">
            <option value="">Projeto todo</option>
            <option value="0">Raiz do projeto</option>
            <?php foreach ($folders as $f): ?><option value="<?= (int) $f['id'] ?>">Pasta <?= V::e($f['path']) ?></option><?php endforeach; ?>
          </select>
        <?php endif; ?>
        <button class="btn primary" type="submit">Enviar</button>
      </form>
      <p class="muted small js-ask-err" role="alert"></p>
    </div>
    <?php else: ?>
    <div class="composer"><p class="muted small">Esta conversa foi partilhada por <?= V::e($conv['author']) ?> e só pode ser lida. <a href="/p/<?= $pid ?>/chat">Comece uma conversa sua</a> para fazer perguntas.</p></div>
    <?php endif; ?>
  </main>

  <aside class="sent">
    <h2>O que foi enviado à IA</h2>
    <?php if ($lastUser): ?>
      <div class="sec">
        <div class="label">Última pergunta (mascarada)</div>
        <div class="masked"><?= V::tokens($lastUser['content_masked']) ?></div>
      </div>
      <?php if ($lastAsst && $lastAsst['source_chunks']): $sc = json_decode((string) $lastAsst['source_chunks'], true) ?: []; ?>
      <div class="sec">
        <div class="label">Contexto</div>
        <div class="small"><?= isset($sc['documents']) ? V::num(count($sc['documents'])) . ' documento(s) inteiros, mascarados' : (isset($sc['chunks']) ? V::num(count($sc['chunks'])) . ' excertos mascarados (pesquisa local)' : 'nenhum') ?></div>
      </div>
      <?php endif; ?>
      <?php if ($lastUsage): ?>
      <div class="sec">
        <div class="label">Último pedido</div>
        <div class="kv"><span>Modelo</span><b><?= V::e($lastUsage['model']) ?></b></div>
        <div class="kv"><span>Fornecedor</span><b><?= V::e(\IDDMask\Providers::label(\IDDMask\Providers::of($app->db, (string) $lastUsage['model']))) ?></b></div>
        <div class="kv"><span>Chave</span><b><?= ['platform' => 'da plataforma', 'own' => 'própria', 'local' => 'servidor local (sem custo)'][$lastUsage['key_source']] ?? '—' ?></b></div>
        <?php if ((int) $lastUsage['from_local_cache']): ?>
          <div class="kv"><span>Cache local</span><b class="acc">resposta reutilizada · 0 tokens</b></div>
        <?php else: ?>
          <div class="kv"><span>Tokens de entrada</span><b><?= V::num($lastUsage['input_tokens']) ?></b></div>
          <div class="kv"><span>Lidos da cache</span><b class="acc"><?= V::num($lastUsage['cache_read_tokens']) ?></b></div>
          <div class="kv"><span>Escritos na cache</span><b><?= V::num($lastUsage['cache_creation_tokens']) ?></b></div>
          <div class="kv"><span>Tokens de saída</span><b><?= V::num($lastUsage['output_tokens']) ?></b></div>
          <?php if ((float) $lastUsage['cost_usd'] > 0): ?><div class="kv"><span>Custo</span><b>US$ <?= V::num($lastUsage['cost_usd'], 4) ?></b></div><?php endif; ?>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted small">Depois de perguntar, aqui vê exatamente o texto que saiu do servidor: os dados pessoais aparecem como marcadores, como <span class="tok">[PESSOA_1]</span>.</p>
    <?php endif; ?>
    <div class="flash ok small">Os dados detetados e confirmados na revisão saem sempre como marcadores. A reposição dos valores reais é feita localmente, só para si.</div>
  </aside>
</div>
