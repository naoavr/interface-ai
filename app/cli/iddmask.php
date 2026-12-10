<?php
/**
 * IDDMask v1.7.0 — linha de comandos
 *
 *   php iddmask.php migrate                          cria/atualiza o esquema
 *   php iddmask.php worker [--once]                  processa a fila (systemd)
 *
 *   php iddmask.php user:add <email> <nome> [--admin] [--platform-key]   (pede a palavra-passe)
 *   php iddmask.php user:list
 *   php iddmask.php user:key <email> [--provider=openai|gemini|mistral]   define a chave API própria (pede a chave; Anthropic por omissão)
 *   php iddmask.php user:key <email> --remove
 *   php iddmask.php user:platform <email> on|off     autoriza/retira a chave da plataforma
 *   php iddmask.php user:limit <email> <usd>|off     limite de gasto mensal (ex.: 25)
 *   php iddmask.php user:password <email>
 *   php iddmask.php user:disable <email> | user:enable <email>
 *   php iddmask.php user:delete <email> --yes        apaga a conta e TODOS os dados dela
 *
 * Comandos de teste, sempre dentro da área do utilizador indicado:
 *   php iddmask.php project:add <email> <nome> [--team=<id>]
 *   php iddmask.php project:list <email>
 *   php iddmask.php project:share <email> <projeto> <email-membro> leitor|editor|gestor   (--remove para retirar)
 *   php iddmask.php team:add <email> <nome>
 *   php iddmask.php team:member <email> <equipa> <email-membro> leitor|editor|gestor     (--remove para retirar)
 *   php iddmask.php project:reprocess <email> <projeto> [--no-review]   reaplica tipos/regras aos documentos existentes
 *   php iddmask.php doc:add <email> <projeto> <ficheiro|pasta> [--folder=A/B]
 *   php iddmask.php doc:list <email> <projeto>
 *   php iddmask.php doc:review <email> <documento>
 *   php iddmask.php doc:confirm <email> <documento> [--exclude=1,2]
 *   php iddmask.php ask <email> <projeto> "pergunta" [--folder=<id>] [--conv=<id>]
 *   php iddmask.php analysis <email> <projeto> [--folder=<id>] [--model=…] [--all]   análise em massa (Batch API)
 *   php iddmask.php meta <email> <projeto> [--de=…] [--ate=…] [--vmin=N] [--q=texto]   metadados (0 tokens)
 *   php iddmask.php usage <email>
 *
 * Chave-mestra (normalmente via /opt/iddmask/rotate-key.sh, que faz tudo):
 *   php iddmask.php key:check                        verifica que tudo decifra e mostra as versões em uso
 *   php iddmask.php key:rotate --to=N                recifra para master_key_N (já no app.ini)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/lib/bootstrap.php';

use IDDMask\App;
use IDDMask\Db;
use IDDMask\NotFound;
use IDDMask\UserError;

$args = array_slice($argv, 1);
$flags = [];
$pos = [];
foreach ($args as $a) {
    if (strncmp($a, '--', 2) === 0) {
        $kv = explode('=', substr($a, 2), 2);
        $flags[$kv[0]] = $kv[1] ?? true;
    } else {
        $pos[] = $a;
    }
}
$cmd = array_shift($pos) ?? 'help';

function out(string $s = ''): void
{
    fwrite(STDOUT, $s . PHP_EOL);
}

function fail(string $s, int $code = 1): void
{
    fwrite(STDERR, 'Erro: ' . $s . PHP_EOL);
    exit($code);
}

function need(array $pos, int $n, string $usage): void
{
    if (count($pos) < $n) {
        fail("utilização: php iddmask.php {$usage}");
    }
}

function secret(string $prompt): string
{
    if (($env = getenv('IDDMASK_SECRET')) !== false) {
        return $env; // automação / testes
    }
    fwrite(STDOUT, $prompt);
    $tty = stream_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $v = trim((string) fgets(STDIN));
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDOUT, PHP_EOL);
    }
    return $v;
}

function userId(App $app, string $email): int
{
    $id = $app->db->value('SELECT id FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
    if (!$id) {
        fail("utilizador {$email} não existe");
    }
    return (int) $id;
}

/** Divide um ficheiro .sql em instruções (ignora comentários "-- "). */
function sqlStatements(string $sql): array
{
    $lines = array_filter(explode("\n", $sql), static fn($l) => !preg_match('/^\s*--/', $l));
    $parts = preg_split('/;\s*(\n|$)/', implode("\n", $lines)) ?: [];
    return array_values(array_filter(array_map('trim', $parts), static fn($s) => $s !== ''));
}

function migrate(App $app): void
{
    $db = $app->db;
    $sqlDir = null;
    foreach ([getenv('IDDMASK_SQL_DIR') ?: '', dirname(__DIR__, 2) . '/sql', '/opt/iddmask/sql'] as $cand) {
        if ($cand !== '' && is_file($cand . '/schema.sql')) {
            $sqlDir = $cand;
            break;
        }
    }
    if ($sqlDir === null) {
        fail('pasta sql/ não encontrada (defina IDDMASK_SQL_DIR)');
    }
    $hasSettings = (bool) $db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'settings'");
    if (!$hasSettings) {
        foreach (sqlStatements((string) file_get_contents($sqlDir . '/schema.sql')) as $st) {
            $db->pdo()->exec($st);
        }
        out('Esquema base criado (versão ' . $db->value("SELECT v FROM settings WHERE k = 'schema_version'") . ').');
    }
    $current = (string) $db->value("SELECT v FROM settings WHERE k = 'schema_version'");
    $files = glob($sqlDir . '/migrations/*.sql') ?: [];
    usort($files, static fn($a, $b) => version_compare(basename($a, '.sql'), basename($b, '.sql')));
    $applied = 0;
    foreach ($files as $f) {
        $v = basename($f, '.sql');
        if (version_compare($v, $current, '>')) {
            foreach (sqlStatements((string) file_get_contents($f)) as $st) {
                $db->pdo()->exec($st);
            }
            out("Migração {$v} aplicada.");
            $current = $v;
            $applied++;
        }
    }
    // tabelas novas que o esquema completo traga (CREATE TABLE IF NOT EXISTS)
    foreach (sqlStatements((string) file_get_contents($sqlDir . '/schema.sql')) as $st) {
        if (stripos($st, 'CREATE TABLE IF NOT EXISTS') === 0) {
            $db->pdo()->exec($st);
        }
    }
    out($applied ? "Esquema na versão {$current}." : "Esquema já atualizado ({$current}).");
}

function worker(App $app, bool $once): void
{
    $jobs = $app->jobs();
    $id = gethostname() . ':' . getmypid();
    $stop = false;
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () use (&$stop) { $stop = true; });
        pcntl_signal(SIGINT, static function () use (&$stop) { $stop = true; });
    }
    $lastMaintenance = 0;
    out("Worker {$id} a arrancar.");
    while (!$stop) {
        if (time() - $lastMaintenance > 3600) {
            $jobs->requeueStale();
            $jobs->cleanup();
            $lastMaintenance = time();
        }
        $job = $jobs->claim($id);
        if (!$job) {
            if ($once) {
                break;
            }
            sleep(2);
            continue;
        }
        $t = microtime(true);
        try {
            $jobs->run($job);
            out(sprintf('[%s] trabalho #%d %s ok (%.1fs)', gmdate('H:i:s'), $job['id'], $job['type'], microtime(true) - $t));
        } catch (\Throwable $e) {
            out(sprintf('[%s] trabalho #%d %s falhou: %s', gmdate('H:i:s'), $job['id'], $job['type'], $e->getMessage()));
        }
    }
    out('Worker terminado.');
}

try {
    $app = App::boot();

    switch ($cmd) {
        case 'key:check':
            $r = (new \IDDMask\KeyRotation($app))->check();
            out('Chave-mestra atual: versão ' . $app->crypto->currentVersion() . ' (configuradas: ' . implode(', ', $app->crypto->versions()) . ')');
            foreach ($r['versions'] as $what => $byV) {
                $parts = [];
                foreach ($byV as $v => $c) {
                    $parts[] = ($v === 0 ? 'outra versão' : "v{$v}") . ": {$c}";
                }
                out(str_pad($what, 12) . ($parts ? implode(', ', $parts) : '—'));
            }
            if ($r['errors']) {
                foreach ($r['errors'] as $e) {
                    out('  ERRO ' . $e);
                }
                fail(count($r['errors']) . ' valor(es) não decifram.');
            }
            out('Tudo decifra corretamente.');
            break;

        case 'key:rotate':
            $to = (int) ($flags['to'] ?? 0);
            if ($to < 1 || !in_array($to, $app->crypto->versions(), true)) {
                fail('indique --to=N com master_key_N já presente em [crypto] no app.ini');
            }
            $n = (new \IDDMask\KeyRotation($app))->rotate($to);
            out("Recifrado para a versão {$to}: {$n['projects']} projeto(s), {$n['api_keys']} chave(s) API, {$n['totp']} segredo(s) 2FA, {$n['rules']} regra(s).");
            out("Falta: current_version = {$to} em [crypto] (o rotate-key.sh faz isto).");
            break;

        case 'migrate':
            migrate($app);
            break;

        case 'worker':
            worker($app, isset($flags['once']));
            break;

        // ------------------------------------------------ utilizadores
        case 'user:add':
            need($pos, 2, 'user:add <email> <nome> [--admin] [--platform-key]');
            $pw = secret('Palavra-passe: ');
            $id = $app->users()->create($pos[0], $pos[1], $pw, isset($flags['admin']) ? 'admin' : 'user', isset($flags['platform-key']));
            out("Utilizador criado (id {$id}).");
            break;

        case 'user:list':
            foreach ($app->users()->list() as $u) {
                out(sprintf('%-4d %-32s %-6s %s  chave própria: %s  chave plataforma: %s',
                    $u['id'], $u['email'], $u['role'], $u['active'] ? 'ativo  ' : 'inativo',
                    $u['has_own_key'] ? 'sim' : 'não', $u['allow_platform_key'] ? 'autorizada' : 'não'));
            }
            break;

        case 'user:key':
            need($pos, 1, 'user:key <email> [--provider=anthropic|openai|gemini|mistral] [--remove] [--no-verify]');
            $uid = userId($app, $pos[0]);
            $prov = is_string($flags['provider'] ?? null) ? $flags['provider'] : 'anthropic';
            if (!in_array($prov, \IDDMask\Providers::KEYED, true)) {
                fail('fornecedor inválido (anthropic, openai, gemini, mistral)');
            }
            if (isset($flags['remove'])) {
                $app->users()->removeApiKey($uid, $prov);
                out('Chave removida.');
            } else {
                $app->users()->setApiKey($uid, secret('Chave API ' . \IDDMask\Providers::label($prov) . ': '), !isset($flags['no-verify']), $prov);
                out('Chave guardada (cifrada).');
            }
            break;

        case 'user:platform':
            need($pos, 2, 'user:platform <email> on|off');
            $app->users()->setAllowPlatformKey(userId($app, $pos[0]), $pos[1] === 'on');
            out('Feito.');
            break;

        case 'user:limit':
            need($pos, 2, 'user:limit <email> <usd>|off');
            $uidL = userId($app, $pos[0]);
            $app->users()->setMonthlyLimit($uidL, $pos[1] === 'off' ? null : (float) str_replace(',', '.', $pos[1]));
            $st = $app->limits()->status($uidL);
            out($st['limit'] === null ? 'Sem limite mensal.' : sprintf('Limite mensal: %.2f USD (gasto este mês: %.2f USD).', $st['limit'], $st['spent']));
            break;

        case 'user:password':
            need($pos, 1, 'user:password <email>');
            $app->users()->setPassword(userId($app, $pos[0]), secret('Nova palavra-passe: '));
            out('Palavra-passe alterada.');
            break;

        case 'user:disable':
        case 'user:enable':
            need($pos, 1, "{$cmd} <email>");
            $app->users()->setActive(userId($app, $pos[0]), $cmd === 'user:enable');
            out('Feito.');
            break;

        case 'user:delete':
            need($pos, 1, 'user:delete <email> --yes');
            if (!isset($flags['yes'])) {
                fail('apaga a conta e TODOS os projetos e documentos dela. Confirme com --yes');
            }
            $app->users()->delete(userId($app, $pos[0]));
            out('Conta apagada.');
            break;

        // ------------------------------------------------ área do utilizador
        case 'project:add':
            need($pos, 2, 'project:add <email> <nome>');
            $ws = $app->workspace(userId($app, $pos[0]));
            $id = $ws->createProject($pos[1], [
                'review_required' => !isset($flags['no-review']),
                'instructions' => is_string($flags['instructions'] ?? null) ? $flags['instructions'] : null,
                'default_model' => is_string($flags['model'] ?? null) ? $flags['model'] : null,
                'team_id' => is_string($flags['team'] ?? null) ? (int) $flags['team'] : null,
            ]);
            out("Projeto criado (id {$id}).");
            break;

        case 'project:share':
            need($pos, 3, 'project:share <email> <projeto> <email-membro> [leitor|editor|gestor] [--remove]');
            $ws = $app->workspace(userId($app, $pos[0]));
            if (isset($flags['remove'])) {
                $ws->unshareProject((int) $pos[1], userId($app, $pos[2]));
                out('Partilha retirada.');
            } else {
                $ws->shareProject((int) $pos[1], $pos[2], $pos[3] ?? 'leitor');
                out('Projeto partilhado.');
            }
            break;

        case 'team:add':
            need($pos, 2, 'team:add <email> <nome>');
            out('Equipa criada (id ' . $app->workspace(userId($app, $pos[0]))->teams()->create($pos[1]) . ').');
            break;

        case 'team:member':
            need($pos, 3, 'team:member <email> <equipa> <email-membro> [leitor|editor|gestor] [--remove]');
            $teams = $app->workspace(userId($app, $pos[0]))->teams();
            if (isset($flags['remove'])) {
                $teams->removeMember((int) $pos[1], userId($app, $pos[2]));
                out('Membro retirado.');
            } else {
                $teams->setMember((int) $pos[1], $pos[2], $pos[3] ?? 'editor');
                out('Membro guardado.');
            }
            break;

        case 'project:list':
            need($pos, 1, 'project:list <email>');
            foreach ($app->workspace(userId($app, $pos[0]))->projects() as $p) {
                out(sprintf('%-4d %-40s %-7s %d documentos', $p['id'], $p['name'], $p['role'], $p['documents']));
            }
            break;

        case 'project:reprocess':
            need($pos, 2, 'project:reprocess <email> <projeto> [--no-review]');
            $r = $app->workspace(userId($app, $pos[0]))->reprocessProject((int) $pos[1], isset($flags['no-review']));
            out("{$r['queued']} documento(s) na fila para reprocessar" . ($r['busy'] ? "; {$r['busy']} em processamento ignorado(s)" : '') . '.');
            break;

        case 'doc:add':
            need($pos, 3, 'doc:add <email> <projeto> <ficheiro|pasta> [--folder=A/B]');
            $ws = $app->workspace(userId($app, $pos[0]));
            $base = is_string($flags['folder'] ?? null) ? $flags['folder'] : '';
            $path = $pos[2];
            $files = [];
            if (is_dir($path)) {
                $root = rtrim(realpath($path), '/');
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->isFile()) {
                        $rel = trim(substr(dirname($f->getPathname()), strlen($root)), '/');
                        $files[] = [$f->getPathname(), trim($base . '/' . basename($root) . ($rel !== '' ? '/' . $rel : ''), '/')];
                    }
                }
            } else {
                $files[] = [$path, $base];
            }
            foreach ($files as [$file, $folder]) {
                $r = $ws->addDocument((int) $pos[1], $file, basename($file), $folder);
                out(sprintf('%s -> documento %d%s', $folder !== '' ? $folder . '/' . basename($file) : basename($file),
                    $r['id'], $r['duplicate'] ? ' (já existia)' : ''));
            }
            break;

        case 'doc:list':
            need($pos, 2, 'doc:list <email> <projeto>');
            foreach ($app->workspace(userId($app, $pos[0]))->documents((int) $pos[1]) as $d) {
                out(sprintf('%-4d %-10s %-24s %s %s', $d['id'], $d['status'], $d['folder_path'] ?? '/', $d['original_name'],
                    $d['error_msg'] ? '— ' . $d['error_msg'] : ''));
            }
            break;

        case 'doc:review':
            need($pos, 2, 'doc:review <email> <documento>');
            $data = $app->workspace(userId($app, $pos[0]))->reviewData((int) $pos[1]);
            foreach ($data['entities'] as $e) {
                out(sprintf('%-4d p.%-3d %-16s %-8s %.2f  %s', $e['id'], $e['page'], $e['type'], $e['source'], $e['score'], $e['text']));
            }
            break;

        case 'doc:confirm':
            need($pos, 2, 'doc:confirm <email> <documento> [--exclude=1,2]');
            $ex = is_string($flags['exclude'] ?? null) ? array_map('intval', explode(',', $flags['exclude'])) : [];
            $app->workspace(userId($app, $pos[0]))->confirmReview((int) $pos[1], $ex);
            out('Confirmado. O documento vai ser mascarado e indexado.');
            break;

        case 'ask':
            need($pos, 3, 'ask <email> <projeto> "pergunta" [--folder=<id>] [--conv=<id>] [--confirm]');
            $opt = ['confirm' => isset($flags['confirm'])];
            if (isset($flags['folder'])) {
                $opt['folder_id'] = (int) $flags['folder'];
            }
            if (isset($flags['conv'])) {
                $opt['conversation_id'] = (int) $flags['conv'];
            }
            $r = $app->workspace(userId($app, $pos[0]))->chat()->ask((int) $pos[1], $pos[2], $opt);
            out("Enviado à IA:  {$r['question_masked']}");
            out("Resposta (IA): {$r['answer_masked']}");
            out('');
            out($r['answer']);
            out('');
            out(sprintf('conversa %d · modo %s · %s · entrada %d · cache lida %d · cache escrita %d · saída %d',
                $r['conversation_id'], $r['mode'], $r['from_local_cache'] ? 'CACHE LOCAL (0 tokens)' : 'chave ' . $r['key_source'],
                $r['usage']['input_tokens'], $r['usage']['cache_read_input_tokens'], $r['usage']['cache_creation_input_tokens'],
                $r['usage']['output_tokens']));
            break;

        case 'analysis':
            need($pos, 2, 'analysis <email> <projeto> [--folder=<id>] [--model=…] [--all]');
            $ws = $app->workspace(userId($app, $pos[0]));
            $id = $ws->batch()->start((int) $pos[1], isset($flags['folder']) ? (int) $flags['folder'] : null, true,
                is_string($flags['model'] ?? null) ? $flags['model'] : null, !isset($flags['all']));
            out("Lote {$id} enviado.");
            break;

        case 'meta':
            need($pos, 2, 'meta <email> <projeto> [--de=AAAA-MM-DD] [--ate=AAAA-MM-DD] [--vmin=N] [--q=texto]');
            $rows = $app->workspace(userId($app, $pos[0]))->batch()->metadata((int) $pos[1], [
                'data_de' => $flags['de'] ?? '', 'data_ate' => $flags['ate'] ?? '', 'valor_min' => $flags['vmin'] ?? null, 'texto' => $flags['q'] ?? '',
            ]);
            foreach ($rows as $r) {
                out(sprintf('%-4d %-28s %-12s %s | partes: %s | prazos: %s | valores: %s', $r['id'], $r['name'], $r['tipo'], $r['resumo'],
                    implode(', ', $r['partes']), implode(', ', array_map(static fn($x) => $x[0] . ' ' . $x[1], $r['prazos'])),
                    implode(', ', array_map(static fn($x) => $x[0] . ' ' . $x[1], $r['valores']))));
            }
            out(count($rows) . ' documento(s).');
            break;

        case 'usage':
            need($pos, 1, 'usage <email>');
            foreach ($app->workspace(userId($app, $pos[0]))->usage() as $u) {
                out(sprintf('%s  projeto %-4d %-22s %-8s pedidos %-4d entrada %-8d cache lida %-8d saída %-8d  USD %.4f',
                    $u['day'], $u['project_id'], $u['model'], $u['key_source'], $u['requests'], $u['input_tokens'],
                    $u['cache_read_tokens'], $u['output_tokens'], $u['cost_usd']));
            }
            break;

        default:
            $doc = (string) file_get_contents(__FILE__);
            preg_match('#/\*\*(.*?)\*/#s', $doc, $m);
            out(preg_replace('/^\s*\* ?/m', '', trim($m[1] ?? '')));
    }
} catch (UserError | NotFound | \IDDMask\PolicyWarning $e) {
    fail($e->getMessage());
} catch (\Throwable $e) {
    fail(get_class($e) . ': ' . $e->getMessage(), 2);
}
