<?php
/**
 * IDDMask v2.4.0 — ponto de entrada web (raiz do projeto)
 * O nginx encaminha para aqui tudo o que não é ficheiro de /assets.
 */
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

use IDDMask\App;
use IDDMask\NotFound;
use IDDMask\UserError;
use IDDMask\Web\Http;
use IDDMask\Web\Pages;

Http::securityHeaders();

try {
    $app = App::boot();
} catch (\Throwable $e) {
    error_log('IDDMask arranque: ' . $e->getMessage());
    http_response_code(503);
    echo 'Serviço indisponível.';
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// v2.4.0: modo API compatível com OpenAI (chave de acesso, sem sessão nem cookies)
$apiPath = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
if (str_starts_with($apiPath, '/v1/')) {
    (new \IDDMask\Web\Api($app))->handle($method, $apiPath);
    exit;
}
// v2.8.0: servidor MCP (mesmas chaves de acesso)
if ($apiPath === '/mcp') {
    (new \IDDMask\Web\Mcp($app))->handle($method);
    exit;
}

Http::startSession($app);
$pages = new Pages($app);
$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';

$routes = [
    ['GET',  '#^/login$#',                    fn() => $pages->loginForm()],
    ['POST', '#^/login$#',                    fn() => $pages->loginPost()],
    ['POST', '#^/logout$#',                   fn() => $pages->logout()],
    ['GET',  '#^/forgot$#',                   fn() => $pages->forgotForm()],
    ['POST', '#^/forgot$#',                   fn() => $pages->forgotPost()],
    ['GET',  '#^/reset$#',                    fn() => $pages->resetForm()],
    ['POST', '#^/reset$#',                    fn() => $pages->resetPost()],
    ['GET',  '#^/login/2fa$#',                fn() => $pages->login2faForm()],
    ['GET',  '#^/login/sso/(microsoft|google|oidc)$#',          fn($n) => $pages->ssoStart($n)],
    ['GET',  '#^/login/sso/(microsoft|google|oidc)/callback$#', fn($n) => $pages->ssoCallback($n)],
    ['POST', '#^/login/2fa$#',                fn() => $pages->login2faPost()],
    ['GET',  '#^/account/2fa$#',              fn() => $pages->account2fa()],
    ['POST', '#^/account/2fa$#',              fn() => $pages->account2faEnable()],
    ['POST', '#^/account/2fa/codes$#',        fn() => $pages->account2faCodes()],
    ['POST', '#^/account/2fa/disable$#',      fn() => $pages->account2faDisable()],
    ['GET',  '#^/$#',                         fn() => $pages->home()],
    ['POST', '#^/projects$#',                 fn() => $pages->projectCreate()],
    ['GET',  '#^/projects/new$#',             fn() => $pages->projectNew()],
    ['GET',  '#^/p/(\d+)/members$#',          fn($id) => $pages->projectMembers((int) $id)],
    ['POST', '#^/p/(\d+)/members$#',          fn($id) => $pages->projectMembersPost((int) $id)],
    ['GET',  '#^/teams$#',                    fn() => $pages->teams()],
    ['POST', '#^/teams$#',                    fn() => $pages->teamCreate()],
    ['GET',  '#^/t/(\d+)$#',                  fn($id) => $pages->team((int) $id)],
    ['POST', '#^/t/(\d+)$#',                  fn($id) => $pages->teamPost((int) $id)],
    ['POST', '#^/c/(\d+)/share$#',            fn($id) => $pages->conversationShare((int) $id)],
    ['GET',  '#^/p/(\d+)$#',                  fn($id) => $pages->project((int) $id)],
    ['GET',  '#^/p/(\d+)/status$#',           fn($id) => $pages->projectStatus((int) $id)],
    ['POST', '#^/p/(\d+)/upload$#',           fn($id) => $pages->upload((int) $id)],
    ['POST', '#^/p/(\d+)/folder$#',           fn($id) => $pages->folderCreate((int) $id)],
    ['GET',  '#^/p/(\d+)/settings$#',         fn($id) => $pages->projectSettings((int) $id)],
    ['POST', '#^/p/(\d+)/settings$#',         fn($id) => $pages->projectSettingsPost((int) $id)],
    ['POST', '#^/p/(\d+)/reprocess$#',        fn($id) => $pages->projectReprocess((int) $id)],
    ['POST', '#^/p/(\d+)/delete$#',           fn($id) => $pages->projectDelete((int) $id)],
    ['GET',  '#^/p/(\d+)/chat$#',             fn($id) => $pages->chat((int) $id)],
    ['GET',  '#^/p/(\d+)/analysis$#',         fn($id) => $pages->analysis((int) $id)],
    ['POST', '#^/p/(\d+)/analysis$#',         fn($id) => $pages->analysisStart((int) $id)],
    ['POST', '#^/b/(\d+)/cancel$#',           fn($id) => $pages->batchCancel((int) $id)],
    ['POST', '#^/p/(\d+)/ask$#',              fn($id) => $pages->ask((int) $id)],
    ['POST', '#^/c/(\d+)/delete$#',           fn($id) => $pages->conversationDelete((int) $id)],
    ['GET',  '#^/d/(\d+)/review$#',           fn($id) => $pages->review((int) $id)],
    ['POST', '#^/d/(\d+)/review$#',           fn($id) => $pages->reviewPost((int) $id)],
    ['POST', '#^/d/(\d+)/delete$#',           fn($id) => $pages->documentDelete((int) $id)],
    ['POST', '#^/d/(\d+)/retry$#',            fn($id) => $pages->documentRetry((int) $id)],
    ['GET',  '#^/d/(\d+)/download$#',         fn($id) => $pages->download((int) $id)],
    ['GET',  '#^/d/(\d+)/export$#',           fn($id) => $pages->docExport((int) $id)],
    ['GET',  '#^/account$#',                  fn() => $pages->account()],
    ['GET',  '#^/account/security$#',         fn() => $pages->accountSecurity()],
    ['POST', '#^/account/api-tokens$#',       fn() => $pages->apiTokenCreate()],
    ['POST', '#^/account/api-tokens/(\d+)/delete$#', fn($id) => $pages->apiTokenDelete((int) $id)],
    ['POST', '#^/account/key$#',              fn() => $pages->accountKey()],
    ['POST', '#^/account/password$#',         fn() => $pages->accountPassword()],
    ['GET',  '#^/rules$#',                    fn() => $pages->rules()],
    ['POST', '#^/rules$#',                    fn() => $pages->ruleAdd()],
    ['POST', '#^/rules/(\d+)/delete$#',       fn($id) => $pages->ruleDelete((int) $id)],
    ['GET',  '#^/admin$#',                    fn() => $pages->admin()],
    ['GET',  '#^/admin/updates$#',            fn() => $pages->updates()],
    ['GET',  '#^/admin/prices$#',             fn() => $pages->prices()],
    ['GET',  '#^/admin/audit$#',              fn() => $pages->audit()],
    ['GET',  '#^/admin/audit\.csv$#',         fn() => $pages->auditCsv()],
    ['POST', '#^/admin/alerts$#',             fn() => $pages->alertsSave()],
    ['GET',  '#^/admin/backups$#',            fn() => $pages->backups()],
    ['GET',  '#^/admin/backups/status$#',     fn() => $pages->backupsStatus()],
    ['POST', '#^/admin/backups$#',            fn() => $pages->backupsRun()],
    ['POST', '#^/admin/prices$#',             fn() => $pages->pricesSave()],
    ['GET',  '#^/admin/updates/status$#',     fn() => $pages->updatesStatus()],
    ['POST', '#^/admin/updates/(check|apply|auto)$#', fn($a) => $pages->updatesAction($a)],
    ['POST', '#^/admin/limits$#',             fn() => $pages->adminLimits()],
    ['POST', '#^/admin/users$#',              fn() => $pages->adminUserCreate()],
    ['POST', '#^/admin/users/(\d+)/(toggle|platform|password|delete|totp|limit)$#', fn($id, $a) => $pages->adminUserAction((int) $id, $a)],
];

try {
    foreach ($routes as [$m, $re, $handler]) {
        if (preg_match($re, $path, $mm)) {
            if ($m !== $method) {
                continue;
            }
            $handler(...array_slice($mm, 1));
            exit;
        }
    }
    throw new NotFound('Página');
} catch (UserError $e) {
    // v2.2.0: ação que o papel não permite (ex.: leitor a abrir a revisão)
    if (Http::wantsJson()) {
        Http::json(['error' => $e->getMessage()], 403);
    }
    Http::render($app, 'error', ['title' => 'Sem permissão', 'message' => $e->getMessage(),
        'layout' => Http::user($app) ? 'layout' : 'layout_bare'], 403);
} catch (NotFound $e) {
    if (Http::wantsJson()) {
        Http::json(['error' => $e->getMessage()], 404);
    }
    Http::render($app, 'error', ['title' => 'Não encontrado', 'message' => $e->getMessage(),
        'layout' => Http::user($app) ? 'layout' : 'layout_bare'], 404);
} catch (\Throwable $e) {
    error_log('IDDMask: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (Http::wantsJson()) {
        Http::json(['error' => 'Erro interno.'], 500);
    }
    Http::render($app, 'error', ['title' => 'Erro', 'message' => 'Ocorreu um erro interno. Tente novamente.',
        'layout' => Http::user($app) ? 'layout' : 'layout_bare'], 500);
}
