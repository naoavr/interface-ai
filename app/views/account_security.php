<?php
/** IDDMask v2.3.0 — acesso e segurança: chaves das APIs (por fornecedor), verificação em dois passos e palavra-passe */
defined('IDDMASK') || exit;
use IDDMask\Web\View as V;
?>
<main class="main">
  <div class="page-head">
    <div><div class="crumbs"><?= V::e($user['email']) ?></div><h1>Acesso e segurança</h1></div>
    <a class="btn" href="/account">Conta e consumo</a>
  </div>

  <section class="card">
    <div class="setrow">
      <div>
        <h2>Chaves das APIs de IA</h2>
        <p class="setrow-d">Cada chave fica cifrada no servidor e só é usada nos seus pedidos, também nos projetos partilhados consigo. Os custos são faturados por cada fornecedor na conta da chave. O fornecedor usado depende do modelo escolhido no projeto. Sem chave própria, usa a da plataforma, se o administrador o autorizou.</p>
      </div>
      <div class="keys">
        <?php foreach (\IDDMask\Providers::KEYED as $pv):
            $k = $keys[$pv] ?? null;
            $plat = (int) $user['allow_platform_key'] && ($pv === 'anthropic' ? $platformAvailable : !empty($platformKeys[$pv]));
            $px = \IDDMask\Providers::ALL[$pv];
            $fid = $pv === 'anthropic' ? 'api_key' : 'api_key_' . $pv; ?>
        <div class="keyrow">
          <div class="keyrow-h">
            <b><?= V::e($px['label']) ?></b>
            <?php if ($k): ?><span class="pill ok">Chave própria ativa</span>
            <?php elseif ($plat): ?><span class="pill info">A usar a chave da plataforma</span>
            <?php else: ?><span class="pill grey">Sem chave</span><?php endif; ?>
            <?php if ($k): ?><span class="muted small">terminada em <span class="mono"><?= V::e($k['hint']) ?></span>, guardada em <?= V::date($k['set_at']) ?></span><?php endif; ?>
          </div>
          <form class="inline-fields" method="post" action="/account/key">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="provider" value="<?= $pv ?>">
            <label class="sr" for="<?= $fid ?>">Chave <?= V::e($px['label']) ?></label>
            <input type="password" id="<?= $fid ?>" name="api_key" placeholder="<?= $k ? 'Nova chave ' : '' ?><?= V::e($px['key_hint']) ?> (<?= V::e($px['console']) ?>)" autocomplete="off" required>
            <button class="btn<?= $pv === 'anthropic' ? ' primary' : '' ?>" type="submit">Validar e guardar</button>
          </form>
          <?php if ($k): ?>
            <form class="js-confirm" data-confirm="Remover a chave da <?= V::e($px['label']) ?>? Os pedidos a modelos deste fornecedor deixam de funcionar até adicionar outra." method="post" action="/account/key">
              <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><input type="hidden" name="provider" value="<?= $pv ?>"><input type="hidden" name="remove" value="1">
              <button class="btn danger sm" type="submit">Remover chave</button>
            </form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="setrow" id="api">
      <div>
        <h2>Acesso pela API</h2>
        <p class="setrow-d">Para usar o IDDMask a partir de outros programas (n8n, scripts, aplicações internas) com qualquer biblioteca compatível com OpenAI. Cada mensagem é mascarada com os marcadores e as regras do projeto escolhido antes de sair do servidor, e a resposta volta com os valores reais. Os documentos do projeto não entram nos pedidos. O consumo conta como seu.</p>
      </div>
      <div>
        <?php if ($newToken): ?>
          <div class="flash ok newtoken">
            <b>Chave de acesso nova (copie-a agora, não volta a ser mostrada):</b>
            <code class="mono js-select"><?= V::e($newToken) ?></code>
          </div>
        <?php endif; ?>
        <?php if (is_file(dirname(__DIR__) . '/assets/iddmask-extension.zip')): ?>
          <p class="small extlink"><b>Extensão do browser</b> (Chrome e Edge): mascara o que escreve ou cola no ChatGPT, Claude, Gemini, Copilot e Le Chat, com uma chave de acesso daqui.
            <a href="/assets/iddmask-extension.zip" download>Descarregar a extensão</a> · instalar: abra chrome://extensions (ou edge://extensions), ligue o «Modo de programador», descompacte o ficheiro e use «Carregar descompactada».</p>
        <?php endif; ?>
        <dl class="apiinfo">
          <dt>Endereço base</dt><dd class="mono"><?= $apiBase !== '/v1' ? V::e($apiBase) : 'https://&lt;endereço do IDDMask&gt;/v1' ?></dd>
          <dt>Pedidos</dt><dd class="mono">POST /chat/completions · GET /models</dd>
          <dt>Servidor MCP</dt><dd class="mono"><?= $apiBase !== '/v1' ? V::e(substr($apiBase, 0, -3)) : 'https://&lt;endereço do IDDMask&gt;' ?>/mcp</dd>
        </dl>
        <details class="mcphelp">
          <summary>Ligar o Claude (ou outro agente) aos documentos mascarados por MCP</summary>
          <p class="small">O agente pode listar, pesquisar e ler os documentos do projeto da chave. Recebe sempre o texto mascarado, com as políticas do projeto aplicadas.</p>
          <p class="small"><b>Claude Code</b> (terminal):</p>
          <pre class="mono small">claude mcp add --transport http iddmask <?= $apiBase !== '/v1' ? V::e(substr($apiBase, 0, -3)) : 'https://&lt;endereço&gt;' ?>/mcp --header "Authorization: Bearer idm_…"</pre>
          <p class="small"><b>Claude Desktop</b> (claude_desktop_config.json, precisa de Node.js):</p>
          <pre class="mono small">{"mcpServers": {"iddmask": {"command": "npx", "args": ["-y", "mcp-remote", "<?= $apiBase !== '/v1' ? V::e(substr($apiBase, 0, -3)) : 'https://&lt;endereço&gt;' ?>/mcp", "--header", "Authorization: Bearer idm_…"]}}}</pre>
        </details>
        <form class="formbar c2 apiform" method="post" action="/account/api-tokens">
          <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
          <div class="field"><label for="tok_name">Nome</label><input type="text" id="tok_name" name="name" maxlength="120" placeholder="Ex.: n8n faturas" required></div>
          <div class="field">
            <label for="tok_project">Projeto</label>
            <select id="tok_project" name="project_id" required>
              <?php foreach ($apiProjects as $ap): ?><option value="<?= (int) $ap['id'] ?>"><?= V::e($ap['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="actions"><button class="btn" type="submit"<?= $apiProjects ? '' : ' disabled' ?>>Criar chave de acesso</button></div>
        </form>
        <?php if ($apiTokens): ?>
        <div class="tbl-wrap">
          <table class="tbl">
            <thead><tr><th>Nome</th><th>Chave</th><th>Projeto</th><th>Último uso</th><th class="act"></th></tr></thead>
            <tbody>
            <?php foreach ($apiTokens as $t): ?>
              <tr>
                <td class="name"><?= V::e($t['name']) ?></td>
                <td class="mono small"><?= V::e($t['prefix']) ?>…</td>
                <td><?= V::e($t['project_name']) ?></td>
                <td><?= $t['last_used_at'] ? V::date($t['last_used_at']) : '<span class="muted">nunca</span>' ?></td>
                <td class="act"><form class="inline js-confirm" data-confirm="Revogar a chave «<?= V::e($t['name']) ?>»? Os programas que a usam deixam de funcionar." method="post" action="/account/api-tokens/<?= (int) $t['id'] ?>/delete">
                  <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>"><button class="btn sm danger" type="submit">Revogar</button></form></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="setrow">
      <div>
        <h2>Verificação em dois passos <?= $user['totp_enabled_at'] ? '<span class="pill ok">Ativa</span>' : '<span class="pill warn">Desligada</span>' ?></h2>
        <p class="setrow-d">Além da palavra-passe, pede um código da aplicação de autenticação do telemóvel. Recomendado: os documentos são confidenciais.</p>
      </div>
      <div>
        <?php if (!$user['totp_enabled_at']): ?>
          <a class="btn primary" href="/account/2fa">Ativar</a>
        <?php else: ?>
          <p class="small">Ativa desde <?= V::date($user['totp_enabled_at']) ?> · <?= (int) $codesLeft ?> código(s) de recuperação por usar.</p>
          <form class="inline-fields mt12" method="post" action="/account/2fa/codes">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
            <input type="text" name="code" inputmode="numeric" placeholder="Código atual" aria-label="Código atual" autocomplete="one-time-code" required>
            <button class="btn sm" type="submit">Gerar novos códigos de recuperação</button>
          </form>
          <form class="inline-fields mt12 js-confirm" data-confirm="Desligar a verificação em dois passos?" method="post" action="/account/2fa/disable">
            <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
            <input type="password" name="password" placeholder="Palavra-passe" aria-label="Palavra-passe" autocomplete="current-password" required>
            <input type="text" name="code" inputmode="numeric" placeholder="Código" aria-label="Código" autocomplete="one-time-code" required>
            <button class="btn sm danger" type="submit">Desligar</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="setrow">
      <div>
        <h2>Palavra-passe</h2>
        <p class="setrow-d">Mínimo 10 caracteres. Ao alterar, as outras sessões abertas terminam.</p>
      </div>
      <form method="post" action="/account/password">
        <input type="hidden" name="_csrf" value="<?= V::e($csrf) ?>">
        <div class="fields3">
          <div class="field"><label for="current">Atual</label><input type="password" id="current" name="current" autocomplete="current-password" required></div>
          <div class="field"><label for="new">Nova</label><input type="password" id="new" name="new" minlength="10" autocomplete="new-password" required></div>
          <div class="field"><label for="confirmpw">Repetir</label><input type="password" id="confirmpw" name="confirm" minlength="10" autocomplete="new-password" required></div>
        </div>
        <div class="actions mt12"><button class="btn" type="submit">Alterar palavra-passe</button></div>
      </form>
    </div>
  </section>
</main>
