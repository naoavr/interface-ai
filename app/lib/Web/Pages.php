<?php
/**
 * IDDMask v1.3.0 — controladores das páginas
 * Todas as ações sobre dados passam pela Workspace do utilizador autenticado.
 */
declare(strict_types=1);

namespace IDDMask\Web;

defined('IDDMASK') || exit;

use IDDMask\App;
use IDDMask\NotFound;
use IDDMask\Storage;
use IDDMask\Text;
use IDDMask\UserError;
use IDDMask\Workspace;

final class Pages
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function ws(): Workspace
    {
        $u = Http::requireUser($this->app);
        return $this->app->workspace($u['id']);
    }

    /** Executa uma ação de formulário: CSRF, erros amigáveis e redirecionamento. */
    private function action(callable $fn, string $back): void
    {
        Http::checkCsrf();
        try {
            $msg = $fn();
            if (is_string($msg) && $msg !== '') {
                Http::flash('ok', $msg);
            }
        } catch (UserError $e) {
            Http::flash('error', $e->getMessage());
        }
        Http::redirect($back);
    }

    // ==================================================================
    // Autenticação
    // ==================================================================
    public function loginForm(): void
    {
        if (Http::user($this->app)) {
            Http::redirect('/');
        }
        Http::render($this->app, 'login', ['layout' => 'layout_bare', 'title' => 'Entrar',
            'canReset' => $this->resetAvailable(), 'sso' => (new \IDDMask\Sso($this->app))->providers()]);
    }

    // ------------------------------------------------------------------
    // Entrada única (v2.6.0)
    // ------------------------------------------------------------------
    public function ssoStart(string $name): void
    {
        try {
            Http::redirectExternal((new \IDDMask\Sso($this->app))->start($name));
        } catch (UserError $e) {
            Http::flash('error', $e->getMessage());
            Http::redirect('/login');
        }
    }

    public function ssoCallback(string $name): void
    {
        try {
            $r = (new \IDDMask\Sso($this->app))->callback($name, $_GET);
        } catch (UserError $e) {
            Http::flash('error', $e->getMessage());
            Http::redirect('/login');
        }
        if (!$r['skip_2fa'] && $this->app->users()->totpEnabled($r['user_id'])) {
            session_regenerate_id(true);
            $_SESSION['pending_uid'] = $r['user_id'];
            $_SESSION['pending_at'] = time();
            Http::redirect('/login/2fa');
        }
        Http::login($r['user_id']);
        Http::redirect('/');
    }

    // ------------------------------------------------------------------
    // Recuperação da palavra-passe
    // ------------------------------------------------------------------
    private function resetAvailable(): bool
    {
        return $this->app->mailer()->configured() && Http::baseUrl($this->app) !== '';
    }

    public function forgotForm(): void
    {
        if (!$this->resetAvailable()) {
            throw new NotFound('Página');
        }
        Http::render($this->app, 'forgot', ['layout' => 'layout_bare', 'title' => 'Recuperar a palavra-passe']);
    }

    public function forgotPost(): void
    {
        if (!$this->resetAvailable()) {
            throw new NotFound('Página');
        }
        Http::checkCsrf();
        $t0 = microtime(true);
        $this->app->users()->requestPasswordReset(Http::str('email'), Http::baseUrl($this->app), Http::ipBin());
        // a resposta demora o mesmo quer o email exista quer não
        $wait = 1.5 - (microtime(true) - $t0);
        if ($wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        Http::flash('ok', 'Se o email corresponder a uma conta ativa, vai receber uma ligação para definir a palavra-passe nova (válida durante 1 hora).');
        Http::redirect('/login');
    }

    public function resetForm(): void
    {
        $token = Http::str('t');
        $valid = $this->app->users()->resetTokenUser($token) !== null;
        Http::render($this->app, 'reset', ['layout' => 'layout_bare', 'title' => 'Palavra-passe nova',
            'token' => $token, 'valid' => $valid]);
    }

    public function resetPost(): void
    {
        Http::checkCsrf();
        $token = Http::str('t');
        try {
            if (($_POST['new'] ?? '') !== ($_POST['confirm'] ?? '')) {
                throw new UserError('As palavras-passe não coincidem.');
            }
            $this->app->users()->resetPassword($token, (string) $_POST['new']);
        } catch (UserError $e) {
            Http::flash('error', $e->getMessage());
            Http::redirect('/reset?t=' . rawurlencode($token));
        }
        Http::logout();
        session_start();
        Http::flash('ok', 'Palavra-passe definida. Já pode entrar.');
        Http::redirect('/login');
    }

    public function loginPost(): void
    {
        Http::checkCsrf();
        $email = Http::str('email');
        if (Http::loginBlocked($this->app, $email)) {
            Http::flash('error', 'Demasiadas tentativas. Aguarde 15 minutos.');
            Http::redirect('/login');
        }
        $uid = $this->app->users()->authenticate($email, (string) ($_POST['password'] ?? ''));
        if ($uid === null) {
            usleep(random_int(200000, 500000));
            Http::flash('error', 'Email ou palavra-passe incorretos.');
            Http::redirect('/login');
        }
        if ($this->app->users()->totpEnabled($uid)) {
            session_regenerate_id(true);
            $_SESSION['pending_uid'] = $uid;
            $_SESSION['pending_at'] = time();
            Http::redirect('/login/2fa');
        }
        Http::login($uid);
        Http::redirect('/');
    }

    private function pendingUid(): ?int
    {
        $uid = (int) ($_SESSION['pending_uid'] ?? 0);
        if (!$uid || time() - (int) ($_SESSION['pending_at'] ?? 0) > 300) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
            return null;
        }
        return $uid;
    }

    public function login2faForm(): void
    {
        if ($this->pendingUid() === null) {
            Http::redirect('/login');
        }
        Http::render($this->app, 'login_2fa', ['layout' => 'layout_bare', 'title' => 'Verificação em dois passos']);
    }

    public function login2faPost(): void
    {
        Http::checkCsrf();
        $uid = $this->pendingUid();
        if ($uid === null) {
            Http::flash('error', 'O tempo para introduzir o código expirou. Entre novamente.');
            Http::redirect('/login');
        }
        $fails = (int) $this->app->db->value(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'totp_failed' AND user_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 15 MINUTE", [$uid]
        );
        if ($fails >= 5) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
            Http::flash('error', 'Demasiadas tentativas. Aguarde 15 minutos.');
            Http::redirect('/login');
        }
        if (!$this->app->users()->verifySecondFactor($uid, Http::str('code'))) {
            usleep(random_int(200000, 500000));
            Http::flash('error', 'Código inválido.');
            Http::redirect('/login/2fa');
        }
        unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
        Http::login($uid);
        Http::redirect('/');
    }

    public function logout(): void
    {
        Http::checkCsrf();
        Http::logout();
        Http::redirect('/login');
    }

    // ==================================================================
    // Projetos
    // ==================================================================
    public function home(): void
    {
        $ws = $this->ws();
        Http::render($this->app, 'projects', ['title' => 'Projetos', 'projects' => $ws->projects()]);
    }

    /** v2.2.0: o formulário de novo projeto tem página própria (a lista ocupa a largura toda). */
    public function projectNew(): void
    {
        $ws = $this->ws();
        Http::render($this->app, 'project_new', [
            'title' => 'Novo projeto', 'teams' => $ws->teams()->creatable(), 'teamId' => Http::int('team'),
        ]);
    }

    public function projectCreate(): void
    {
        $ws = $this->ws();
        Http::checkCsrf();
        try {
            $id = $ws->createProject(Http::str('name'), [
                'description' => Http::str('description') ?: null,
                'instructions' => Http::str('instructions') ?: null,
                'review_required' => isset($_POST['review_required']),
                'team_id' => Http::int('team_id') ?: null,
            ]);
            Http::redirect("/p/{$id}");
        } catch (UserError | NotFound $e) {
            Http::flash('error', $e->getMessage());
            Http::redirect('/projects/new');
        }
    }

    // ==================================================================
    // Acesso ao projeto (v2.2.0)
    // ==================================================================
    public function projectMembers(int $pid): void
    {
        $ws = $this->ws();
        $project = $ws->project($pid);
        Http::render($this->app, 'project_members', [
            'title' => 'Acesso · ' . $project['name'], 'project' => $project, 'members' => $ws->projectMembers($pid),
            'myTeams' => $project['role'] === 'dono'
                ? array_values(array_filter($ws->teams()->list(), static fn($t) => $t['role'] === 'dono')) : [],
        ]);
    }

    public function projectMembersPost(int $pid): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $pid) {
            $a = Http::str('a');
            if ($a === 'remove') {
                $uid = Http::int('user_id');
                $ws->unshareProject($pid, $uid);
                if ($uid === $ws->userId) {
                    Http::flash('ok', 'Deixou de ter acesso direto ao projeto.');
                    Http::redirect('/');
                }
                return 'Acesso retirado.';
            }
            if ($a === 'team') {
                $t = Http::int('team_id');
                $ws->setProjectTeam($pid, $t ?: null);
                return $t ? 'O projeto passou para a equipa.' : 'O projeto deixou de pertencer à equipa.';
            }
            $ws->shareProject($pid, Http::str('email'), Http::str('role'));
            return 'Acesso guardado.';
        }, "/p/{$pid}/members");
    }

    // ==================================================================
    // Equipas (v2.2.0)
    // ==================================================================
    public function teams(): void
    {
        $ws = $this->ws();
        Http::render($this->app, 'teams', ['title' => 'Equipas', 'teams' => $ws->teams()->list()]);
    }

    public function teamCreate(): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws) {
            $id = $ws->teams()->create(Http::str('name'));
            Http::flash('ok', 'Equipa criada. Acrescente os membros.');
            Http::redirect("/t/{$id}");
        }, '/teams');
    }

    public function team(int $tid): void
    {
        $ws = $this->ws();
        $teams = $ws->teams();
        $team = $teams->team($tid);
        Http::render($this->app, 'team', [
            'title' => 'Equipa · ' . $team['name'], 'team' => $team, 'members' => $teams->members($tid),
            'projects' => $teams->projects($tid),
        ]);
    }

    public function teamPost(int $tid): void
    {
        $ws = $this->ws();
        $teams = $ws->teams();
        $this->action(function () use ($ws, $teams, $tid) {
            switch (Http::str('a')) {
                case 'rename':
                    $teams->rename($tid, Http::str('name'));
                    return 'Nome guardado.';
                case 'remove':
                    $uid = Http::int('user_id');
                    $teams->removeMember($tid, $uid);
                    if ($uid === $ws->userId) {
                        Http::flash('ok', 'Saiu da equipa.');
                        Http::redirect('/teams');
                    }
                    return 'Membro retirado.';
                case 'delete':
                    $t = $teams->team($tid, 'dono');
                    if (Http::str('confirm') !== $t['name']) {
                        throw new UserError('Para apagar, escreva o nome exato da equipa.');
                    }
                    $teams->delete($tid);
                    Http::flash('ok', 'Equipa apagada. Os projetos dela passaram a ser projetos pessoais do dono.');
                    Http::redirect('/teams');
                    // no break (redirect termina)
                default:
                    $teams->setMember($tid, Http::str('email'), Http::str('role'));
                    return 'Membro guardado.';
            }
        }, "/t/{$tid}");
    }

    public function project(int $pid): void
    {
        $ws = $this->ws();
        $project = $ws->project($pid);
        $folderId = isset($_GET['f']) && is_numeric($_GET['f']) ? (int) $_GET['f'] : null;
        $folder = $folderId ? $ws->folder($pid, $folderId) : null;
        Http::render($this->app, 'project', [
            'title' => $project['name'],
            'project' => $project,
            'projects' => $ws->projects(),
            'folders' => $ws->folders($pid),
            'folder' => $folder,
            'folderId' => $folderId,
            'documents' => $ws->documents($pid, $folderId, $folderId !== 0),
            'stats' => $ws->projectStats($pid),
            'maxMb' => $this->app->config->int('app', 'max_upload_mb', 100),
        ]);
    }

    public function projectStatus(int $pid): void
    {
        $ws = $this->ws();
        $docs = [];
        foreach ($ws->documents($pid) as $d) {
            $docs[] = ['id' => (int) $d['id'], 'status' => $d['status'], 'error' => $d['error_msg'], 'entities' => (int) $d['entities'],
                       'pages' => (int) $d['page_count']];
        }
        Http::json(['documents' => $docs]);
    }

    public function upload(int $pid): void
    {
        $ws = $this->ws();
        Http::checkCsrf();
        session_write_close();
        $f = $_FILES['file'] ?? null;
        if (!$f || !is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = is_array($f) ? (int) $f['error'] : UPLOAD_ERR_NO_FILE;
            $msg = in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'Ficheiro demasiado grande.' : 'Falha no envio do ficheiro.';
            Http::json(['error' => $msg], 400);
        }
        try {
            $rel = Text::cleanPath(Http::str('path'));            // ex.: "Contratos/2026/contrato.pdf"
            $base = Text::cleanPath(Http::str('base'));           // pasta onde o utilizador está
            $dir = $rel !== '' && str_contains($rel, '/') ? dirname($rel) : '';
            $folderPath = trim($base . '/' . $dir, '/');
            $name = $rel !== '' ? basename($rel) : (string) $f['name'];
            $r = $ws->addDocument($pid, (string) $f['tmp_name'], $name, $folderPath);
            Http::json(['id' => $r['id'], 'duplicate' => $r['duplicate'], 'name' => $name, 'folder' => $folderPath]);
        } catch (UserError | NotFound $e) {
            Http::json(['error' => $e->getMessage()], 400);
        }
    }

    public function folderCreate(int $pid): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $pid) {
            $parent = Http::int('parent');
            $base = $parent ? $ws->folder($pid, $parent)['path'] : '';
            $name = Text::cleanPath(Http::str('name'));
            if ($name === '') {
                throw new UserError('Indique o nome da pasta.');
            }
            $id = $ws->ensureFolder($pid, trim($base . '/' . $name, '/'));
            Http::redirect("/p/{$pid}?f={$id}");
        }, "/p/{$pid}");
    }

    public function projectSettings(int $pid): void
    {
        $ws = $this->ws();
        $project = $ws->project($pid, 'gestor');
        Http::render($this->app, 'project_settings', [
            'title' => 'Definições · ' . $project['name'], 'project' => $project, 'projects' => $ws->projects(),
            'types' => $project['mask_types'] ? json_decode((string) $project['mask_types'], true) : null,
            'llm' => $this->app->nlp()->health()['llm'] ?? ['model' => null, 'present' => false],
            'models' => array_values(array_filter(
                $this->app->db->all("SELECT model, provider FROM model_prices WHERE active = 1 ORDER BY FIELD(provider, 'anthropic', 'openai', 'gemini', 'mistral', 'local'), input_per_mtok, model"),
                fn($m) => \IDDMask\Providers::configured($this->app->config, (string) $m['provider'])
            )),
        ]);
    }

    public function projectSettingsPost(int $pid): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $pid) {
            $types = array_values(array_intersect(Text::TYPES, (array) ($_POST['types'] ?? [])));
            $ws->updateProject($pid, [
                'name' => Http::str('name') ?: $ws->project($pid)['name'],
                'description' => Http::str('description') ?: null,
                'instructions' => Http::str('instructions') ?: null,
                'default_model' => Http::str('default_model') ?: 'claude-sonnet-5-5',
                'batch_model' => Http::str('batch_model') ?: 'claude-haiku-5-5',
                'review_required' => isset($_POST['review_required']),
                'llm_check' => isset($_POST['llm_check']),
                'cache_ttl' => Http::str('cache_ttl'),
                'full_doc_words' => Http::int('full_doc_words', 30000),
                'mask_types' => $types ?: null,
                'policies' => (array) ($_POST['pol'] ?? []),
            ]);
            return 'Definições guardadas.';
        }, "/p/{$pid}/settings");
    }

    public function projectReprocess(int $pid): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $pid) {
            $r = $ws->reprocessProject($pid, Http::str('skip_review') === '1');
            if (!$r['queued']) {
                throw new UserError($r['busy'] ? 'Os documentos ainda estão a ser processados. Tente quando terminarem.' : 'O projeto não tem documentos.');
            }
            return "{$r['queued']} documento(s) na fila para reprocessar." . ($r['busy'] ? " {$r['busy']} ainda em processamento ficaram de fora." : '');
        }, "/p/{$pid}");
    }

    public function projectDelete(int $pid): void
    {
        $ws = $this->ws();
        $p = $ws->project($pid);
        $this->action(function () use ($ws, $pid, $p) {
            if (Http::str('confirm') !== $p['name']) {
                throw new UserError('Para apagar, escreva o nome exato do projeto.');
            }
            $ws->deleteProject($pid);
            Http::flash('ok', 'Projeto apagado.');
            Http::redirect('/');
        }, "/p/{$pid}/settings");
    }

    // ==================================================================
    // Documentos
    // ==================================================================
    public function review(int $did): void
    {
        $ws = $this->ws();
        $doc = $ws->document($did);
        if ($doc['status'] !== 'review') {
            Http::flash('info', 'Este documento não está em revisão.');
            Http::redirect('/p/' . $doc['project_id']);
        }
        $data = $ws->reviewData($did);
        $project = $ws->project((int) $doc['project_id']);
        $folder = (int) $doc['folder_id'] ? $ws->folder((int) $doc['project_id'], (int) $doc['folder_id']) : null;
        Http::render($this->app, 'review', [
            'title' => 'Revisão · ' . $doc['original_name'], 'doc' => $doc, 'data' => $data,
            'project' => $project, 'folder' => $folder,
        ]);
    }

    public function reviewPost(int $did): void
    {
        $ws = $this->ws();
        $doc = $ws->document($did);
        $this->action(function () use ($ws, $did, $doc) {
            $data = $ws->reviewData($did);
            $keep = array_flip(array_map('intval', (array) ($_POST['keep'] ?? [])));
            $exclude = [];
            foreach ($data['entities'] as $e) {
                if (!isset($keep[$e['id']])) {
                    $exclude[] = (int) $e['id'];
                }
            }
            $add = [];
            $terms = (array) ($_POST['add_term'] ?? []);
            $tps = (array) ($_POST['add_type'] ?? []);
            foreach ($terms as $i => $t) {
                if (is_string($t) && trim($t) !== '') {
                    $add[] = ['term' => trim($t), 'type' => is_string($tps[$i] ?? null) ? $tps[$i] : 'TERMO'];
                }
            }
            $ws->confirmReview($did, $exclude, $add, isset($_POST['save_rules']));
            Http::flash('ok', 'Revisão confirmada. O documento vai ser mascarado e indexado.');
            Http::redirect('/p/' . $doc['project_id']);
        }, "/d/{$did}/review");
    }

    public function documentDelete(int $did): void
    {
        $ws = $this->ws();
        $doc = $ws->document($did);
        $this->action(function () use ($ws, $did) {
            $ws->deleteDocument($did);
            return 'Documento apagado.';
        }, '/p/' . $doc['project_id'] . ($doc['folder_id'] ? '?f=' . $doc['folder_id'] : ''));
    }

    public function documentRetry(int $did): void
    {
        $ws = $this->ws();
        $doc = $ws->document($did);
        $this->action(function () use ($ws, $did) {
            $ws->reprocessDocument($did);
            return 'O documento voltou à fila.';
        }, '/p/' . $doc['project_id']);
    }

    public function download(int $did): void
    {
        $ws = $this->ws();
        $doc = $ws->document($did);
        $tmp = $ws->decryptOriginal($did);
        session_write_close();
        $name = $doc['original_name'];
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'documento';
        header('Content-Type: ' . ($doc['mime'] ?: 'application/octet-stream'));
        header('Content-Length: ' . filesize($tmp));
        header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name));
        header('Cache-Control: no-store');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /**
     * Exporta o texto MASCARADO do documento (nunca os valores reais).
     * f = pdf|docx|txt ; m = tokens (marcadores visíveis) | redact (barras pretas).
     */
    public function docExport(int $did): void
    {
        $me = Http::requireUser($this->app);
        $ws = $this->ws();
        $doc = $ws->document($did);
        if ($doc['status'] !== 'ready') {
            throw new NotFound('Documento');
        }
        $f = Http::str('f', 'pdf');
        $m = Http::str('m', 'tokens');
        if (!in_array($f, ['pdf', 'docx', 'txt', 'orig'], true) || !in_array($m, ['tokens', 'redact'], true)) {
            throw new NotFound('Formato');
        }
        if ($f === 'orig') {
            $this->exportOriginalRedacted($me, $ws, $doc, $m);
            return;
        }
        $pages = [];
        foreach ($this->app->db->all('SELECT page_no, text_masked FROM document_pages WHERE document_id = ? ORDER BY page_no', [$did]) as $p) {
            $pages[] = ['page' => (int) $p['page_no'], 'text' => (string) $p['text_masked']];
        }
        session_write_close();
        $bytes = $this->app->nlp()->render($doc['original_name'], $pages, $f, $m);
        $this->app->audit($me['id'], (int) $doc['project_id'], 'export_masked', ['document_id' => $did, 'format' => $f, 'mode' => $m]);
        $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $doc['original_name']) ?: 'documento';
        $name = $base . ($m === 'redact' ? '-rasurado.' : '-mascarado.') . $f;
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'documento.' . $f;
        $mime = ['pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                 'txt' => 'text/plain; charset=utf-8'][$f];
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . strlen($bytes));
        header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name));
        header('Cache-Control: no-store');
        echo $bytes;
        exit;
    }

    /**
     * v2.9.0: o documento ORIGINAL (convertido em PDF se preciso) com barras pretas por cima dos dados
     * mascarados; m=tokens escreve o marcador na barra. Tipos com política "remover"/"bloquear" ficam [REMOVIDO].
     */
    private function exportOriginalRedacted(array $me, \IDDMask\Workspace $ws, array $doc, string $m): void
    {
        $did = (int) $doc['id'];
        $project = $ws->project((int) $doc['project_id']);
        $pol = \IDDMask\Policies::of($project);
        $items = [];
        foreach ($ws->documentSecrets($did) as $s) {
            $gone = in_array($pol[$s['type']] ?? 'mask', ['remove', 'block'], true);
            $items[] = ['value' => $s['value'], 'label' => $gone ? \IDDMask\Policies::REMOVED : $s['label']];
        }
        $tmp = $ws->decryptOriginal($did, false);
        session_write_close();
        try {
            $r = $this->app->nlp()->redactOriginal($tmp, (string) $doc['original_name'], $items, $m);
        } finally {
            @unlink($tmp);
            foreach ($items as &$it) {
                sodium_memzero($it['value']);
            }
        }
        $this->app->audit($me['id'], (int) $doc['project_id'], 'export_masked',
            ['document_id' => $did, 'format' => 'original', 'mode' => $m, 'found' => $r['found'], 'missing' => $r['missing']]);
        $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $doc['original_name']) ?: 'documento';
        $name = $base . ($m === 'redact' ? '-rasurado' : '-marcadores') . '-original.pdf';
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'documento.pdf';
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($r['pdf']));
        header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($name));
        header('Cache-Control: no-store');
        header('X-Redact-Missing: ' . $r['missing']);
        echo $r['pdf'];
        exit;
    }

    // ==================================================================
    // Análise em massa (Batch API) e metadados
    // ==================================================================
    public function analysis(int $pid): void
    {
        $ws = $this->ws();
        $project = $ws->project($pid);
        $batch = $ws->batch();
        $f = [
            'folder_id' => isset($_GET['f']) && is_numeric($_GET['f']) ? (int) $_GET['f'] : null,
            'tipo' => Http::str('tipo'), 'data_de' => Http::str('de'), 'data_ate' => Http::str('ate'),
            'valor_min' => Http::str('vmin'), 'texto' => Http::str('q'),
        ];
        Http::render($this->app, 'analysis', [
            'title' => 'Análise · ' . $project['name'], 'project' => $project, 'folders' => $ws->folders($pid),
            'batches' => $batch->list($pid), 'rows' => $batch->metadata($pid, $f), 'types' => $batch->types($pid), 'f' => $f,
            'ready' => (int) $this->app->db->value("SELECT COUNT(*) FROM documents WHERE project_id = ? AND status = 'ready'", [$pid]),
            'prices' => $this->app->db->all("SELECT model FROM model_prices WHERE provider = 'anthropic' ORDER BY input_per_mtok"),
        ]);
    }

    public function analysisStart(int $pid): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $pid) {
            $folder = Http::str('folder_id');
            $n = $ws->batch()->start($pid, $folder !== '' && is_numeric($folder) ? (int) $folder : null, true,
                Http::str('model') ?: null, isset($_POST['only_missing']));
            return "Análise enviada (lote #{$n}). A maioria dos lotes termina em menos de 1 hora; os resultados aparecem aqui.";
        }, "/p/{$pid}/analysis");
    }

    public function batchCancel(int $bid): void
    {
        $ws = $this->ws();
        $pid = (int) $this->app->db->value('SELECT project_id FROM batches WHERE id = ?', [$bid]);
        if (!$pid) {
            throw new NotFound('Lote');
        }
        try {
            $ws->project($pid);
        } catch (NotFound $e) {
            throw new NotFound('Lote');
        }
        $this->action(function () use ($ws, $bid) {
            $ws->batch()->cancel($bid);
            return 'Cancelamento pedido. Os documentos já processados são importados na mesma.';
        }, "/p/{$pid}/analysis");
    }

    // ==================================================================
    // Conversa
    // ==================================================================
    public function chat(int $pid): void
    {
        $ws = $this->ws();
        $project = $ws->project($pid);
        $conversations = $ws->conversations($pid);
        $cid = Http::int('c');
        $conv = null;
        $messages = [];
        if ($cid) {
            $conv = $ws->conversation($cid);
            if ((int) $conv['project_id'] !== $pid) {
                throw new NotFound('Conversa');
            }
            $messages = $ws->messages($cid);
            $chat = $ws->chat();
            foreach ($messages as &$m) {
                $m['sources'] = $m['role'] === 'assistant' && $m['source_chunks']
                    ? $chat->sources($pid, (array) json_decode((string) $m['source_chunks'], true)) : [];
            }
            unset($m);
        }
        $masker = $ws->masker($pid);
        foreach ($conversations as &$c) {
            $c['title_real'] = $masker->unmask((string) $c['title'], false);
        }
        unset($c);
        $last = null;
        foreach (array_reverse($messages) as $m) {
            if ($m['role'] === 'assistant') {
                $last = $m;
                break;
            }
        }
        $lastUsage = $last ? $this->app->db->one(
            'SELECT model, key_source, input_tokens, output_tokens, cache_creation_tokens, cache_read_tokens, from_local_cache, cost_usd
             FROM api_usage WHERE conversation_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1', [$cid, $ws->userId]
        ) : null;
        $scope = $conv && $conv['scope'] ? json_decode((string) $conv['scope'], true) : null;
        // documentos escolhidos na lista do projeto (nova conversa) ou do âmbito da conversa
        $pick = $conv ? (array) ($scope['document_ids'] ?? []) : self::idList($_GET['docs'] ?? []);
        $selDocs = $pick ? $this->app->db->all(
            'SELECT id, original_name, status FROM documents WHERE project_id = ? AND id IN (' . \IDDMask\Db::in($pick) . ') ORDER BY original_name',
            array_merge([$pid], $pick)
        ) : [];
        if (!$conv) {
            $selDocs = array_values(array_filter($selDocs, static fn($d) => $d['status'] === 'ready'));
        }
        Http::render($this->app, 'chat', [
            'limitNote' => $this->limitNote($ws->userId),
            'selDocs' => $selDocs,
            'title' => 'Conversa · ' . $project['name'], 'project' => $project, 'projects' => $ws->projects(),
            'conversations' => $conversations, 'conv' => $conv, 'messages' => $messages,
            'folders' => $ws->folders($pid), 'scope' => $scope, 'lastUsage' => $lastUsage,
            'readyDocs' => (int) $this->app->db->value("SELECT COUNT(*) FROM documents WHERE project_id = ? AND status = 'ready'", [$pid]),
        ]);
    }

    /**
     * Aviso de limite de gasto para a conversa: ['error'|'warn', texto] ou null.
     * A chave da plataforma só conta para quem a usa (sem chave própria).
     */
    private function limitNote(int $uid): ?array
    {
        $s = $this->app->limits()->status($uid);
        $u = $this->app->users()->get($uid);
        $fmt = static fn(float $v) => number_format($v, 2, ',', ' ');
        if ($s['blocked']) {
            return ['error', "Atingiu o limite de gasto deste mês (US$ {$fmt($s['limit'])}). Só as respostas já em cache funcionam até ao início do próximo mês ou até o administrador aumentar o limite."];
        }
        $usesPlatform = !$u['has_own_key'] && (int) $u['allow_platform_key'];
        if ($usesPlatform && $s['platform_blocked']) {
            return ['error', 'A chave da plataforma atingiu o limite de gasto deste mês. Pode adicionar a sua própria chave em Acesso e segurança.'];
        }
        if ($s['pct'] !== null && $s['pct'] >= $s['warn_pct']) {
            return ['warn', "Já usou {$s['pct']}% do limite de gasto deste mês (US$ {$fmt($s['spent'])} de {$fmt($s['limit'])})."];
        }
        if ($usesPlatform && $s['platform_pct'] !== null && $s['platform_pct'] >= $s['warn_pct']) {
            return ['warn', "A chave da plataforma já usou {$s['platform_pct']}% do limite deste mês."];
        }
        return null;
    }

    /** Lista de ids a partir de um array (docs[]=1&docs[]=2) ou de texto "1,2,3". Máximo 500. */
    private static function idList(mixed $v): array
    {
        $parts = is_array($v) ? $v : explode(',', (string) $v);
        $ids = [];
        foreach ($parts as $p) {
            if (is_scalar($p) && ctype_digit(trim((string) $p)) && (int) $p > 0) {
                $ids[(int) $p] = (int) $p;
            }
        }
        return array_slice(array_values($ids), 0, 500);
    }

    /**
     * Pergunta à IA. A resposta só chega quando a API termina, o que pode
     * passar dos 100 s em que a Cloudflare corta ligações sem resposta.
     * Por isso envia-se logo um espaço e depois um a cada 10 s (keepalive);
     * o JSON final vem no fim (JSON.parse ignora os espaços iniciais).
     */
    public function ask(int $pid): void
    {
        $ws = $this->ws();
        Http::checkCsrf();
        $ws->project($pid);
        session_write_close();
        set_time_limit(900);
        ignore_user_abort(true);

        // v1.7.0: o browser pede text/event-stream e recebe a resposta à medida que é escrita.
        // Sem isso (scripts, testes antigos), mantém-se a resposta JSON única.
        $sse = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/event-stream');
        header($sse ? 'Content-Type: text/event-stream; charset=utf-8' : 'Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (string $event, array $data): void {
            echo "event: {$event}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };
        echo $sse ? ": iddmask\n\n" : ' ';
        flush();
        $last = time();
        // a cada 10 s sem nada enviado: um comentário SSE (ou um espaço no JSON), para o túnel não cortar aos 100 s
        $tick = static function () use (&$last, $sse) {
            if (time() - $last >= 10) {
                echo $sse ? ": ka\n\n" : ' ';
                flush();
                $last = time();
            }
        };

        $opt = ['tick' => $tick, 'confirm' => Http::str('confirm') === '1'];
        if ($sse) {
            $opt['on_text'] = static function (string $t) use ($send, &$last) {
                $send('delta', ['text' => $t]);
                $last = time();
            };
        }
        if (Http::int('conversation_id')) {
            $opt['conversation_id'] = Http::int('conversation_id');
        } else {
            $f = Http::str('folder_id');
            if ($f !== '' && is_numeric($f)) {
                $opt['folder_id'] = (int) $f;
            }
            $ids = self::idList($_POST['document_ids'] ?? []);
            if ($ids) {
                $opt['document_ids'] = $ids;   // o Chat confirma que cada um é deste utilizador
            }
        }
        try {
            $r = $ws->chat()->ask($pid, Http::str('question'), $opt);
            $out = [
                'conversation_id' => $r['conversation_id'],
                'answer_html' => View::answer($r['answer']),
                'answer_masked' => $r['answer_masked'],
                'question_masked' => $r['question_masked'],
                'mode' => $r['mode'],
                'sources' => $r['sources'],
                'from_local_cache' => $r['from_local_cache'],
                'key_source' => $r['key_source'],
                'usage' => $r['usage'],
                'cost_usd' => $r['cost_usd'],
            ];
        } catch (\IDDMask\PolicyWarning $e) {
            $out = ['warn' => $e->getMessage()];
        } catch (UserError | NotFound $e) {
            $out = ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            error_log('IDDMask ask: ' . $e->getMessage());
            $out = ['error' => 'Erro interno ao contactar a IA. Tente novamente.'];
        }
        if ($sse) {
            $send(isset($out['error']) || isset($out['warn']) ? 'error' : 'done', $out);
        } else {
            echo json_encode($out, JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /** v2.2.0: o autor partilha (só leitura) ou deixa de partilhar a conversa com o projeto. */
    public function conversationShare(int $cid): void
    {
        $ws = $this->ws();
        $c = $ws->conversation($cid, true);
        $this->action(function () use ($ws, $cid) {
            $on = Http::str('shared') === '1';
            $ws->shareConversation($cid, $on);
            return $on ? 'Conversa partilhada com quem tem acesso ao projeto (só leitura).' : 'A conversa voltou a ser só sua.';
        }, '/p/' . $c['project_id'] . '/chat?c=' . $cid);
    }

    public function conversationDelete(int $cid): void
    {
        $ws = $this->ws();
        $c = $ws->conversation($cid, true);
        $this->action(function () use ($ws, $cid) {
            $ws->deleteConversation($cid);
            return 'Conversa apagada.';
        }, '/p/' . $c['project_id'] . '/chat');
    }

    // ==================================================================
    // Conta
    // ==================================================================
    public function account(): void
    {
        $ws = $this->ws();
        $user = $this->app->users()->get($ws->userId);
        Http::render($this->app, 'account', [
            'title' => 'Conta e consumo', 'user' => $user, 'usage' => $ws->usage(),
            'limits' => $this->app->limits()->status($ws->userId),
            'projectNames' => array_column($ws->projects(true), 'name', 'id'),
        ]);
    }

    /** v2.2.0: chave da API, verificação em dois passos e palavra-passe numa página própria. */
    public function accountSecurity(): void
    {
        $ws = $this->ws();
        $platform = [];
        foreach (\IDDMask\Providers::KEYED as $p) {
            $platform[$p] = \IDDMask\Providers::platformKey($this->app->config, $p) !== '';
        }
        Http::render($this->app, 'account_security', [
            'title' => 'Acesso e segurança', 'user' => $this->app->users()->get($ws->userId),
            'keys' => $this->app->users()->keys($ws->userId), 'platformKeys' => $platform,
            'apiTokens' => (new \IDDMask\ApiTokens($this->app))->list($ws->userId),
            'apiProjects' => $ws->projects(),
            'newToken' => self::takeNewToken(),
            'apiBase' => rtrim(Http::baseUrl($this->app), '/') . '/v1',
            'codesLeft' => $this->app->users()->recoveryCodesLeft($ws->userId),
            'platformAvailable' => $this->app->config->str('anthropic', 'platform_key') !== '',
        ]);
    }

    // ------------------------------------------------------------------
    // 2FA na conta
    // ------------------------------------------------------------------
    public function account2fa(): void
    {
        $ws = $this->ws();
        $users = $this->app->users();
        if ($users->totpEnabled($ws->userId)) {
            Http::redirect('/account/security');
        }
        $_SESSION['totp_setup'] ??= \IDDMask\Totp::newSecret();
        $u = $users->get($ws->userId);
        Http::render($this->app, 'totp_setup', [
            'title' => 'Ativar verificação em dois passos', 'secret' => $_SESSION['totp_setup'],
            'uri' => \IDDMask\Totp::uri($_SESSION['totp_setup'], $u['email']),
        ]);
    }

    public function account2faEnable(): void
    {
        $ws = $this->ws();
        Http::checkCsrf();
        $secret = (string) ($_SESSION['totp_setup'] ?? '');
        try {
            if ($secret === '') {
                throw new UserError('A configuração expirou. Comece de novo.');
            }
            $codes = $this->app->users()->enableTotp($ws->userId, $secret, Http::str('code'));
        } catch (UserError $e) {
            Http::flash('error', $e->getMessage());
            Http::redirect('/account/2fa');
        }
        unset($_SESSION['totp_setup']);
        Http::render($this->app, 'totp_codes', ['title' => 'Códigos de recuperação', 'codes' => $codes, 'first' => true]);
    }

    public function account2faCodes(): void
    {
        $ws = $this->ws();
        Http::checkCsrf();
        if (!$this->app->users()->verifySecondFactor($ws->userId, Http::str('code'))) {
            Http::flash('error', 'Código inválido.');
            Http::redirect('/account/security');
        }
        $codes = $this->app->users()->newRecoveryCodes($ws->userId);
        Http::render($this->app, 'totp_codes', ['title' => 'Códigos de recuperação', 'codes' => $codes, 'first' => false]);
    }

    public function account2faDisable(): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws) {
            $users = $this->app->users();
            $u = $users->get($ws->userId);
            if ($users->authenticate($u['email'], (string) ($_POST['password'] ?? '')) === null) {
                throw new UserError('A palavra-passe está incorreta.');
            }
            if (!$users->verifySecondFactor($ws->userId, Http::str('code'))) {
                throw new UserError('Código inválido.');
            }
            $users->disableTotp($ws->userId);
            return 'Verificação em dois passos desativada.';
        }, '/account/security');
    }

    /** A chave de acesso nova só é mostrada uma vez (na página a seguir à criação). */
    private static function takeNewToken(): ?string
    {
        $t = $_SESSION['new_api_token'] ?? null;
        unset($_SESSION['new_api_token']);
        return is_string($t) ? $t : null;
    }

    public function apiTokenCreate(): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws) {
            $_SESSION['new_api_token'] = (new \IDDMask\ApiTokens($this->app))->create($ws, Http::int('project_id'), Http::str('name'));
            return 'Chave de acesso criada. Copie-a agora: não volta a ser mostrada.';
        }, '/account/security#api');
    }

    public function apiTokenDelete(int $id): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $id) {
            (new \IDDMask\ApiTokens($this->app))->revoke($ws->userId, $id);
            return 'Chave de acesso revogada.';
        }, '/account/security#api');
    }

    public function accountKey(): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws) {
            $prov = Http::str('provider') ?: 'anthropic';
            if (!in_array($prov, \IDDMask\Providers::KEYED, true)) {
                throw new UserError('Fornecedor inválido.');
            }
            $label = \IDDMask\Providers::label($prov);
            if (isset($_POST['remove'])) {
                $this->app->users()->removeApiKey($ws->userId, $prov);
                return "Chave da {$label} removida.";
            }
            $this->app->users()->setApiKey($ws->userId, (string) ($_POST['api_key'] ?? ''), true, $prov);
            return "Chave da {$label} validada e guardada (cifrada).";
        }, '/account/security');
    }

    public function accountPassword(): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws) {
            $u = $this->app->users()->get($ws->userId);
            if ($this->app->users()->authenticate($u['email'], (string) ($_POST['current'] ?? '')) === null) {
                throw new UserError('A palavra-passe atual está incorreta.');
            }
            if (($_POST['new'] ?? '') !== ($_POST['confirm'] ?? '')) {
                throw new UserError('As palavras-passe novas não coincidem.');
            }
            $this->app->users()->setPassword($ws->userId, (string) $_POST['new']);
            Http::login($ws->userId);   // esta sessão continua; as outras terminam
            return 'Palavra-passe alterada. As outras sessões abertas foram terminadas.';
        }, '/account/security');
    }

    // ==================================================================
    // Regras
    // ==================================================================
    public function rules(): void
    {
        $ws = $this->ws();
        // as minhas regras + as regras dos projetos partilhados comigo onde sou editor ou acima
        $projects = $ws->projects(true);
        $editable = array_values(array_filter($projects, static fn($p) => \IDDMask\Workspace::can($p['role'], 'editor')));
        $rules = $ws->rules();
        foreach ($editable as $p) {
            if ($p['role'] !== 'dono') {
                $rules = array_merge($rules, $ws->rules((int) $p['id']));
            }
        }
        Http::render($this->app, 'rules', [
            'title' => 'Regras de mascaramento', 'rules' => $rules,
            'projectNames' => array_column($projects, 'name', 'id'),
            'editableNames' => array_column($editable, 'name', 'id'),
        ]);
    }

    public function ruleAdd(): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws) {
            $ws->addRule(Http::str('rule_type'), Http::str('term'), Http::str('entity_type') ?: null, Http::int('project_id'));
            return 'Regra guardada.';
        }, '/rules');
    }

    public function ruleDelete(int $rid): void
    {
        $ws = $this->ws();
        $this->action(function () use ($ws, $rid) {
            $ws->deleteRule($rid);
            return 'Regra apagada.';
        }, '/rules');
    }

    // ==================================================================
    // Auditoria e alertas (v2.6.0)
    // ==================================================================
    /** @return array{0:string, 1:array, 2:array} WHERE, parâmetros e filtros normalizados */
    private function auditFilter(): array
    {
        $f = ['u' => Http::int('u'), 'p' => Http::int('p'), 'a' => Http::str('a'), 'de' => Http::str('de'), 'ate' => Http::str('ate')];
        $w = ['1 = 1'];
        $args = [];
        if ($f['u']) { $w[] = 'l.user_id = ?'; $args[] = $f['u']; }
        if ($f['p']) { $w[] = 'l.project_id = ?'; $args[] = $f['p']; }
        if ($f['a'] !== '' && preg_match('/^[a-z_]{2,40}$/', $f['a'])) { $w[] = 'l.action = ?'; $args[] = $f['a']; } else { $f['a'] = ''; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['de'])) { $w[] = 'l.created_at >= ?'; $args[] = $f['de']; } else { $f['de'] = ''; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['ate'])) { $w[] = 'l.created_at < ? + INTERVAL 1 DAY'; $args[] = $f['ate']; } else { $f['ate'] = ''; }
        return [implode(' AND ', $w), $args, $f];
    }

    public function audit(): void
    {
        Http::requireAdmin($this->app);
        [$where, $args, $f] = $this->auditFilter();
        $db = $this->app->db;
        $page = max(1, Http::int('pg', 1));
        $total = (int) $db->value("SELECT COUNT(*) FROM audit_log l WHERE {$where}", $args);
        $rows = $db->all(
            "SELECT l.id, l.created_at, l.action, l.detail, l.ip, l.user_id, l.project_id, u.email, p.name AS project_name
             FROM audit_log l LEFT JOIN users u ON u.id = l.user_id LEFT JOIN projects p ON p.id = l.project_id
             WHERE {$where} ORDER BY l.id DESC LIMIT 100 OFFSET " . (($page - 1) * 100), $args
        );
        $alerts = new \IDDMask\Alerts($this->app);
        $th = [];
        foreach (\IDDMask\Alerts::RULES as $r => $x) {
            $th[$r] = $alerts->threshold($r);
        }
        Http::render($this->app, 'audit', [
            'title' => 'Auditoria e alertas', 'rows' => $rows, 'total' => $total, 'page' => $page, 'f' => $f,
            'users' => $db->all('SELECT id, email FROM users ORDER BY email'),
            'projects' => $db->all('SELECT id, name FROM projects ORDER BY name'),
            'actions' => array_column($db->all('SELECT DISTINCT action FROM audit_log ORDER BY action'), 'action'),
            'alertsList' => $db->all(
                'SELECT a.*, u.email, p.name AS project_name FROM alerts a LEFT JOIN users u ON u.id = a.user_id
                 LEFT JOIN projects p ON p.id = a.project_id WHERE a.created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY ORDER BY a.id DESC LIMIT 50'),
            'thresholds' => $th, 'alertEmails' => $this->app->setting('alert_emails', ''),
            'recipients' => $alerts->recipients(), 'mailOk' => $this->app->mailer()->configured(),
        ]);
    }

    /** CSV com os mesmos filtros (máx. 100 000 linhas). Células que começam por = + - @ levam ' à frente. */
    public function auditCsv(): void
    {
        $me = Http::requireAdmin($this->app);
        [$where, $args] = $this->auditFilter();
        session_write_close();
        $this->app->audit($me['id'], null, 'audit_exported');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="iddmask-auditoria-' . gmdate('Ymd-His') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['id', 'data_utc', 'acao', 'utilizador', 'projeto_id', 'projeto', 'ip', 'detalhe'], ';', '"', '');
        $safe = static fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
        $stmt = $this->app->db->pdo()->prepare(
            "SELECT l.id, l.created_at, l.action, u.email, l.project_id, p.name AS project_name, l.ip, l.detail
             FROM audit_log l LEFT JOIN users u ON u.id = l.user_id LEFT JOIN projects p ON p.id = l.project_id
             WHERE {$where} ORDER BY l.id DESC LIMIT 100000"
        );
        $stmt->execute($args);
        while ($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $r['ip'] = $r['ip'] !== null ? (string) @inet_ntop($r['ip']) : '';
            fputcsv($out, array_map($safe, array_values($r)), ';', '"', '');
        }
        fclose($out);
        exit;
    }

    public function alertsSave(): void
    {
        $me = Http::requireAdmin($this->app);
        $this->action(function () use ($me) {
            foreach (array_keys(\IDDMask\Alerts::RULES) as $r) {
                $this->app->db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
                    ['alert_' . $r, (string) max(0, min(100000, Http::int('t_' . $r)))]);
            }
            $emails = implode(', ', array_filter(array_map('trim', explode(',', Http::str('emails'))),
                static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
            $this->app->db->run("INSERT INTO settings (k, v) VALUES ('alert_emails', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [$emails]);
            $this->app->audit($me['id'], null, 'alerts_updated');
            return 'Alertas guardados.';
        }, '/admin/audit#alertas');
    }

    // ==================================================================
    // Administração (só contas — sem acesso ao conteúdo de ninguém)
    // ==================================================================
    public function admin(): void
    {
        Http::requireAdmin($this->app);
        $lim = $this->app->limits();
        Http::render($this->app, 'admin', [
            'title' => 'Administração', 'users' => $this->app->users()->list(),
            'platformLimit' => $lim->platformLimit(), 'platformSpent' => $lim->platformSpent(), 'warnPct' => $lim->warnPct(),
            'platformAvailable' => $this->app->config->str('anthropic', 'platform_key') !== '',
        ]);
    }

    // ==================================================================
    // Atualizações (só administradores)
    // ==================================================================
    public function updates(): void
    {
        Http::requireAdmin($this->app);
        Http::render($this->app, 'updates', ['title' => 'Atualizações', 'u' => (new \IDDMask\Updates($this->app))->state()]);
    }

    public function updatesStatus(): void
    {
        Http::requireAdmin($this->app);
        $s = (new \IDDMask\Updates($this->app))->state();
        Http::json(['installed' => $s['installed'], 'status' => $s['status'], 'pending' => $s['pending'],
                    'checked_at' => $s['available']['at'] ?? null]);
    }

    public function updatesAction(string $what): void
    {
        $me = Http::requireAdmin($this->app);
        $this->action(function () use ($me, $what) {
            $up = new \IDDMask\Updates($this->app);
            switch ($what) {
                case 'check':
                    $up->requestCheck($me['id']);
                    return 'A verificar o GitHub…';
                case 'apply':
                    $up->requestApply($me['id'], Http::str('tag'));
                    return 'Atualização pedida. A plataforma pode ficar indisponível durante alguns minutos.';
                case 'auto':
                    $up->setAuto($me['id'], isset($_POST['auto']));
                    return isset($_POST['auto']) ? 'Atualização automática ligada.' : 'Atualização automática desligada.';
            }
            throw new NotFound('Ação');
        }, '/admin/updates');
    }

    // ==================================================================
    // Cópias de segurança (só administradores)
    // ==================================================================
    public function backups(): void
    {
        Http::requireAdmin($this->app);
        Http::render($this->app, 'backups', ['title' => 'Cópias de segurança', 'b' => (new \IDDMask\Backups($this->app))->state()]);
    }

    public function backupsRun(): void
    {
        $me = Http::requireAdmin($this->app);
        $this->action(function () use ($me) {
            (new \IDDMask\Backups($this->app))->requestRun($me['id']);
            return 'Cópia pedida. Pode demorar alguns minutos, conforme o volume de documentos.';
        }, '/admin/backups');
    }

    public function backupsStatus(): void
    {
        Http::requireAdmin($this->app);
        $s = (new \IDDMask\Backups($this->app))->state();
        Http::json(['status' => $s['status'], 'pending' => $s['pending']]);
    }

    // ==================================================================
    // Preços dos modelos (só administradores)
    // ==================================================================
    public function prices(): void
    {
        Http::requireAdmin($this->app);
        $prices = $this->app->db->all("SELECT * FROM model_prices ORDER BY FIELD(provider, 'anthropic', 'openai', 'gemini', 'mistral', 'local'), input_per_mtok DESC, model");
        $providers = [];
        foreach (\IDDMask\Providers::ALL as $id => $x) {
            $providers[$id] = [
                'url' => \IDDMask\Providers::configured($this->app->config, $id) ? \IDDMask\Providers::url($this->app->config, $id) : '',
                'platform' => \IDDMask\Providers::platformKey($this->app->config, $id) !== '',
                'models' => count(array_filter($prices, static fn($p) => $p['provider'] === $id)),
            ];
        }
        Http::render($this->app, 'prices', ['title' => 'Modelos e preços', 'prices' => $prices, 'providers' => $providers]);
    }

    public function pricesSave(): void
    {
        $me = Http::requireAdmin($this->app);
        $this->action(function () use ($me) {
            $db = $this->app->db;
            $num = static fn($v) => max(0.0, (float) str_replace(',', '.', (string) $v));
            $okId = static fn(string $m) => (bool) preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/\-]{1,63}$#', $m);
            foreach ((array) ($_POST['p'] ?? []) as $model => $r) {
                if (!is_array($r) || !$okId((string) $model)) {
                    continue;
                }
                if (!empty($r['delete'])) {
                    $db->run('DELETE FROM model_prices WHERE model = ?', [$model]);
                    continue;
                }
                $prov = \IDDMask\Providers::valid((string) ($r['provider'] ?? '')) ? (string) $r['provider'] : 'anthropic';
                $db->run(
                    'UPDATE model_prices SET provider = ?, input_per_mtok = ?, output_per_mtok = ?, cache_write_mult = ?, cache_write_1h_mult = ?,
                            cache_read_mult = ?, batch_mult = ? WHERE model = ?',
                    [$prov, $num($r['in'] ?? 0), $num($r['out'] ?? 0), $num($r['cw'] ?? 1.25), $num($r['cw1h'] ?? 2), $num($r['cr'] ?? 0.1), $num($r['batch'] ?? 0.5), $model]
                );
            }
            $new = Http::str('new_model');
            if ($new !== '') {
                if (!$okId($new)) {
                    throw new UserError('Identificador de modelo inválido (ex.: claude-sonnet-5-5, gpt-…, qwen2.5:14b).');
                }
                $prov = \IDDMask\Providers::valid(Http::str('new_provider')) ? Http::str('new_provider') : 'anthropic';
                $mult = $prov === 'anthropic' ? [1.25, 2, 0.1, 0.5] : [1, 1, 1, 1];
                $local = $prov === 'local';
                $db->run(
                    'INSERT IGNORE INTO model_prices (model, provider, input_per_mtok, output_per_mtok, cache_write_mult, cache_write_1h_mult, cache_read_mult, batch_mult)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    array_merge([$new, $prov, $local ? 0 : $num($_POST['new_in'] ?? 0), $local ? 0 : $num($_POST['new_out'] ?? 0)], $mult)
                );
            }
            $this->app->audit($me['id'], null, 'prices_updated');
            return 'Preços guardados.';
        }, '/admin/prices');
    }

    public function adminUserCreate(): void
    {
        Http::requireAdmin($this->app);
        $this->action(function () {
            $this->app->users()->create(Http::str('email'), Http::str('name'), (string) ($_POST['password'] ?? ''),
                Http::str('role') === 'admin' ? 'admin' : 'user', isset($_POST['allow_platform_key']));
            return 'Conta criada. Envie a palavra-passe ao utilizador por um canal seguro.';
        }, '/admin');
    }

    /** Limite da chave da plataforma e percentagem do aviso. */
    public function adminLimits(): void
    {
        Http::requireAdmin($this->app);
        $this->action(function () {
            $p = trim(str_replace(',', '.', Http::str('platform_limit')));
            $w = Http::int('warn_pct');
            if ($p !== '' && (!is_numeric($p) || (float) $p < 0)) {
                throw new UserError('Limite da chave da plataforma inválido.');
            }
            if ($w < 1 || $w > 99) {
                throw new UserError('O aviso tem de ser entre 1% e 99%.');
            }
            $db = $this->app->db;
            $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)',
                ['platform_monthly_limit_usd', $p === '' ? '' : (string) round((float) $p, 2)]);
            $db->run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', ['limit_warn_pct', (string) $w]);
            $db->run("DELETE FROM limit_notices WHERE scope = 'platform' AND period = ?", [gmdate('Y-m')]);
            $this->app->audit(null, null, 'platform_limit_set', ['usd' => $p, 'warn_pct' => $w]);
            return 'Limites guardados.';
        }, '/admin');
    }

    public function adminUserAction(int $uid, string $what): void
    {
        $me = Http::requireAdmin($this->app);
        $this->action(function () use ($uid, $what, $me) {
            $users = $this->app->users();
            $u = $users->get($uid);
            if ($uid === $me['id'] && in_array($what, ['toggle', 'delete'], true)) {
                throw new UserError('Não pode desativar nem apagar a sua própria conta.');
            }
            switch ($what) {
                case 'toggle':
                    $users->setActive($uid, !(int) $u['active']);
                    return (int) $u['active'] ? 'Conta desativada.' : 'Conta ativada.';
                case 'platform':
                    $users->setAllowPlatformKey($uid, !(int) $u['allow_platform_key']);
                    return 'Autorização da chave da plataforma alterada.';
                case 'password':
                    $users->setPassword($uid, (string) ($_POST['password'] ?? ''));
                    if ($uid === $me['id']) {
                        Http::login($uid);
                    }
                    return 'Palavra-passe redefinida. As sessões abertas dessa conta foram terminadas.';
                case 'limit':
                    $v = trim(str_replace(',', '.', Http::str('limit')));
                    if ($v !== '' && !is_numeric($v)) {
                        throw new UserError('Indique o limite em dólares (ex.: 25 ou 12.50), ou deixe vazio para sem limite.');
                    }
                    $users->setMonthlyLimit($uid, $v === '' ? null : (float) $v);
                    return $v === '' ? 'Limite de gasto removido.' : 'Limite de gasto mensal definido.';
                case 'totp':
                    $users->disableTotp($uid, $me['id']);
                    return 'Verificação em dois passos desligada para esta conta. O utilizador pode voltar a ativá-la.';
                case 'delete':
                    if (Http::str('confirm') !== $u['email']) {
                        throw new UserError('Para apagar, escreva o email exato da conta.');
                    }
                    $users->delete($uid);
                    return 'Conta e todos os dados dela apagados.';
            }
            throw new NotFound('Ação');
        }, '/admin');
    }
}
