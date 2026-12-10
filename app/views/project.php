<?php
/** IDDMask v2.2.0 — projeto: pastas, números, envio de ficheiros e documentos (ações conforme o papel) */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
$pid = (int) $project['id'];
$canEdit = \IDDMask\Workspace::can($project['role'], 'editor');
$canManage = \IDDMask\Workspace::can($project['role'], 'gestor');
$d = $stats['documents'];
$u = $stats['usage'];
$totalEnt = array_sum(array_column($stats['entity_types'], 'n'));
$topTypes = array_slice($stats['entity_types'], 0, 3);
$inputAll = (int) $u['input_tokens'] + (int) $u['cache_read'] + (int) $u['cache_write'];
$cachePct = $inputAll > 0 ? round(100 * (int) $u['cache_read'] / $inputAll) : 0;
?>
<main class="main">
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="/">Projetos</a> / <a href="/p/<?= $pid ?>"><?= V::e($project['name']) ?></a><?= $folder ? ' / ' . V::e($folder['path']) : '' ?></div>
      <h1><?= $folder ? V::e($folder['name']) : ($folderId === 0 ? 'Raiz do projeto' : 'Todos os documentos') ?></h1>
    </div>
    <div class="actions">
      <?php if ($project['role'] !== 'dono'): ?><span class="role <?= V::e($project['role']) ?>" title="O seu papel neste projeto"><?= V::e(\IDDMask\Workspace::ROLE_LABELS[$project['role']]) ?></span><?php endif; ?>
      <a class="btn" href="/p/<?= $pid ?>/members">Acesso</a>
      <a class="btn primary" href="/p/<?= $pid ?>/chat">Perguntar ao projeto</a>
    </div>
  </div>

    <div class="stats">
      <div class="stat"><span>Documentos</span><b><?= V::num($d['total']) ?></b>
        <span><?= V::num($d['review']) ?> em revisão · <?= V::num($d['processing']) ?> a processar<?= (int) $d['errors'] ? ' · ' . V::num($d['errors']) . ' com erro' : '' ?></span></div>
      <div class="stat"><span>Entidades mascaradas</span><b><?= V::num($totalEnt) ?></b>
        <span><?php foreach ($topTypes as $i => $t): ?><?= $i ? ' · ' : '' ?><?= V::num($t['n']) ?> <?= V::e(mb_strtolower(V::TYPES[$t['type']] ?? $t['type'])) ?><?php endforeach; ?><?= $topTypes ? '' : '—' ?></span></div>
      <div class="stat"><span>Blocos indexados</span><b><?= V::num($stats['chunks']) ?></b><span>pesquisa local</span></div>
      <div class="stat"><span>Pedidos à IA este mês</span><b><?= V::num($u['requests']) ?></b>
        <span><?= $cachePct ?>% lido da cache · <?= V::num($u['local_hits']) ?> da cache local<?= (float) $u['cost'] > 0 ? ' · US$ ' . V::num($u['cost'], 2) : '' ?></span></div>
    </div>

    <div class="workspace">
    <aside class="card folders" aria-label="Pastas">
      <div class="card-h"><h2>Pastas</h2></div>
      <div class="card-b">
      <nav class="tree" aria-label="Pastas">
        <a href="/p/<?= $pid ?>" class="<?= $folderId === null ? 'on' : '' ?>"><span>Todos os documentos</span><span><?= V::num($d['total']) ?></span></a>
        <a href="/p/<?= $pid ?>?f=0" class="<?= $folderId === 0 ? 'on' : '' ?>"><span>Raiz (sem pasta)</span><span></span></a>
        <?php if ($folders): ?><div class="tree-sep"></div><?php endif; ?>
        <?php foreach ($folders as $f): $depth = substr_count($f['path'], '/'); ?>
          <a href="/p/<?= $pid ?>?f=<?= (int) $f['id'] ?>" class="depth<?= min($depth, 4) ?> <?= $folderId === (int) $f['id'] ? 'on' : '' ?>">
            <span><?= V::e($f['name']) ?></span><span><?= V::num($f['documents']) ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
      </div>
      <?php if ($canEdit): ?>
      <form class="newfolder" method="post" action="/p/<?= $pid ?>/folder">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <input type="hidden" name="parent" value="<?= (int) ($folderId ?? 0) ?>">
        <input type="text" name="name" placeholder="<?= $folder ? 'Subpasta de ' . V::e($folder['name']) : 'Nova pasta' ?>" aria-label="Nome da nova pasta" required>
        <button class="btn sm" type="submit">Criar</button>
      </form>
      <?php endif; ?>
      <div class="side-box">
        <b>Instruções para a IA</b>
        <span class="muted"><?= $project['instructions'] ? V::e(mb_strimwidth($project['instructions'], 0, 220, '…')) : 'Sem instruções específicas.' ?></span>
        <?php if ($canManage): ?><a href="/p/<?= $pid ?>/settings">Alterar nas definições</a><?php endif; ?>
      </div>
    </aside>

    <div class="docs-col">
    <?php if ($canEdit): ?>
    <div class="drop js-drop" data-pid="<?= $pid ?>" data-base="<?= V::e($folder['path'] ?? '') ?>" data-max="<?= (int) $maxMb ?>">
      <span class="drop-ico"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4"/><path d="M7 9l5-5 5 5"/><path d="M4 16v3a1 1 0 001 1h14a1 1 0 001-1v-3"/></svg></span>
      <span class="drop-t"><strong>Arraste ficheiros ou pastas para aqui<?= $folder ? ' (entram em «' . V::e($folder['name']) . '»)' : '' ?></strong>
        <span>PDF, Word, Excel, PowerPoint (incl. .doc, .xls, .ppt), OpenDocument, RTF, HTML, TXT, CSV e imagens, até <?= (int) $maxMb ?> MB cada. Ficam cifrados; nada sai do servidor antes de mascarado.</span></span>
      <label class="btn sm">Escolher ficheiros<input class="hidden js-files" type="file" multiple></label>
      <label class="btn sm">Escolher pasta<input class="hidden js-folder" type="file" webkitdirectory multiple></label>
    </div>
    <div class="upq js-upq"></div>
    <?php endif; ?>

    <?php $readyHere = count(array_filter($documents, static fn($x) => $x['status'] === 'ready')); ?>
    <div class="card docs-card">
    <?php if ($readyHere): ?>
    <form class="selbar" id="selform" method="get" action="/p/<?= $pid ?>/chat">
      <span class="muted small js-selcount">Selecione documentos prontos para perguntar só sobre eles.</span>
      <button class="btn sm primary js-selask" type="submit" disabled>Perguntar sobre os selecionados</button>
    </form>
    <?php endif; ?>
    <div class="tbl-wrap">
      <?php if (!$documents): ?>
        <div class="empty">Ainda não há documentos aqui.</div>
      <?php else: ?>
      <table class="tbl">
        <thead><tr>
          <th class="sel"><?php if ($readyHere): ?><input type="checkbox" class="js-selall" aria-label="Selecionar todos os documentos prontos"><?php endif; ?></th>
          <th>Documento</th><th class="num">Páginas</th><th class="num">Entidades</th><th>Estado</th><th class="act">Ações</th>
        </tr></thead>
        <tbody>
        <?php foreach ($documents as $doc): [$label, $cls] = V::STATUS[$doc['status']] ?? [$doc['status'], 'grey']; ?>
          <tr data-doc="<?= (int) $doc['id'] ?>">
            <td class="sel"><?php if ($doc['status'] === 'ready'): ?><input type="checkbox" class="js-sel" form="selform" name="docs[]" value="<?= (int) $doc['id'] ?>" aria-label="Selecionar <?= V::e($doc['original_name']) ?>"><?php endif; ?></td>
            <td class="name"><?= V::e($doc['original_name']) ?><div class="doc-sub"><?= $doc['folder_path'] ? V::e($doc['folder_path']) . ' · ' : '' ?><?= V::bytes((int) $doc['size_bytes']) ?><?= $doc['ocr_used'] ? ' · OCR' : '' ?></div></td>
            <td class="num"><?= (int) $doc['page_count'] ?: '—' ?></td>
            <td class="num"><?= (int) $doc['entities'] ?: '—' ?></td>
            <td><span class="pill <?= $cls ?> js-status" data-status="<?= V::e($doc['status']) ?>"><?= V::e($label) ?></span>
              <?php if ($doc['status'] === 'error' && $doc['error_msg']): ?><div class="muted small"><?= V::e($doc['error_msg']) ?></div><?php endif; ?></td>
            <td class="act">
              <?php if ($doc['status'] === 'review' && $canEdit): ?><a class="btn sm primary" href="/d/<?= (int) $doc['id'] ?>/review">Rever</a><?php endif; ?>
              <?php if ($doc['status'] === 'error' && $canEdit): ?>
                <form class="inline" method="post" action="/d/<?= (int) $doc['id'] ?>/retry"><input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm" type="submit">Repetir</button></form>
              <?php endif; ?>
              <?php if ($doc['status'] === 'ready'): $eu = '/d/' . (int) $doc['id'] . '/export'; ?>
              <details class="dd">
                <summary class="btn sm">Exportar</summary>
                <div class="dd-menu" role="menu">
                  <?php if (preg_match('/\.(pdf|docx?|odt|rtf|xlsx?|ods|pptx?|odp|png|jpe?g|tiff?|webp|bmp)$/i', (string) $doc['original_name'])): ?>
                  <a role="menuitem" href="<?= $eu ?>?f=orig&amp;m=redact" title="O próprio documento, com o aspeto original e barras pretas por cima dos dados">Original rasurado (PDF)</a>
                  <a role="menuitem" href="<?= $eu ?>?f=orig&amp;m=tokens" title="O próprio documento, com o marcador escrito em cada barra">Original com marcadores (PDF)</a>
                  <span class="dd-sep2" role="separator"></span>
                  <?php endif; ?>
                  <a role="menuitem" href="<?= $eu ?>?f=pdf&amp;m=tokens">PDF com marcadores</a>
                  <a role="menuitem" href="<?= $eu ?>?f=pdf&amp;m=redact">PDF rasurado</a>
                  <a role="menuitem" href="<?= $eu ?>?f=docx&amp;m=tokens">Word com marcadores</a>
                  <a role="menuitem" href="<?= $eu ?>?f=docx&amp;m=redact">Word rasurado</a>
                  <a role="menuitem" href="<?= $eu ?>?f=txt&amp;m=tokens">Texto (.txt)</a>
                  <p class="dd-note">Os valores reais nunca entram no ficheiro. «Original» mantém o aspeto do documento, com barras pretas por cima dos dados (verifique antes de partilhar).</p>
                </div>
              </details>
              <?php endif; ?>
              <a class="btn sm" href="/d/<?= (int) $doc['id'] ?>/download">Original</a>
              <?php if ($canEdit): ?>
              <form class="inline js-confirm" data-confirm="Apagar «<?= V::e($doc['original_name']) ?>» e tudo o que foi extraído dele?" method="post" action="/d/<?= (int) $doc['id'] ?>/delete">
                <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm danger" type="submit">Apagar</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    </div>
    </div>
    </div>
</main>
