<?php
/**
 * IDDMask v2.8.0 — servidor MCP (Model Context Protocol), transporte HTTP ("Streamable HTTP")
 *
 *   POST /mcp    JSON-RPC 2.0: initialize, ping, tools/list, tools/call (respostas em JSON)
 *
 * Autenticação: "Authorization: Bearer idm_…" (chave de acesso de Acesso e segurança, ligada a
 * um projeto). As ferramentas servem para um agente de IA (Claude Desktop, Claude Code, …)
 * consultar os documentos desse projeto: TUDO o que devolvem está mascarado, com as políticas do
 * projeto aplicadas ("remover" e "bloquear" saem como [REMOVIDO]). Não há ferramenta para repor
 * valores reais: o resultado vai para a IA. O acesso ao projeto volta a ser verificado em cada pedido.
 */
declare(strict_types=1);

namespace IDDMask\Web;

use IDDMask\ApiTokens;
use IDDMask\App;
use IDDMask\Masker;
use IDDMask\NotFound;
use IDDMask\Policies;
use IDDMask\UserError;
use IDDMask\Workspace;

defined('IDDMASK') || exit;

final class Mcp
{
    private const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    private const MAX_READ = 60000;

    private Workspace $ws;
    private int $pid;
    private array $project;
    private array $policies;
    private ?Masker $masker = null;

    public function __construct(private App $app)
    {
    }

    public function handle(string $method): void
    {
        header('Cache-Control: no-store');
        if ($method === 'GET' || $method === 'DELETE') {
            http_response_code(405);
            header('Allow: POST');
            return;
        }
        if ($method !== 'POST') {
            http_response_code(405);
            return;
        }
        $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $token = preg_match('/^Bearer\s+(\S+)$/i', $h, $m) ? $m[1] : '';
        $auth = $token !== '' ? (new ApiTokens($this->app))->resolve($token) : null;
        if ($auth === null) {
            http_response_code(401);
            header('WWW-Authenticate: Bearer realm="iddmask"');
            $this->send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Chave de acesso inválida (idm_…).']]);
            return;
        }
        try {
            $this->ws = $this->app->workspace($auth['user_id']);
            $this->pid = $auth['project_id'];
            $this->project = $this->ws->project($this->pid);
            $this->policies = Policies::of($this->project);
        } catch (NotFound $e) {
            http_response_code(403);
            $this->send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32003, 'message' => 'A chave de acesso já não tem acesso a este projeto.']]);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input', false, null, 0, 1048576), true);
        if (!is_array($in)) {
            $this->send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'JSON inválido.']]);
            return;
        }
        $batch = array_is_list($in);
        $out = [];
        foreach ($batch ? $in : [$in] as $msg) {
            $r = is_array($msg) ? $this->dispatch($msg, $auth) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Pedido inválido.']];
            if ($r !== null) {
                $out[] = $r;
            }
        }
        if (!$out) {
            http_response_code(202);      // só notificações
            return;
        }
        $this->send($batch ? $out : $out[0]);
    }

    private function dispatch(array $msg, array $auth): ?array
    {
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if (!array_key_exists('id', $msg)) {
            return null;                  // notificação (ex.: notifications/initialized)
        }
        try {
            $result = match ($method) {
                'initialize' => [
                    'protocolVersion' => in_array($params['protocolVersion'] ?? '', self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'iddmask', 'title' => 'IDDMask', 'version' => IDDMASK_VERSION],
                    'instructions' => 'Documentos do projeto «' . $this->maskedName((string) $this->project['name']) . '» no IDDMask. '
                        . 'Os dados pessoais aparecem como marcadores ([PESSOA_1], [NIF_1]…): use-os tal como estão, nunca tente adivinhar o valor real. '
                        . 'Comece por list_documents ou search_documents; leia com read_document. Cite como (DOC_<n>, p. <página>).',
                ],
                'ping' => (object) [],
                'tools/list' => ['tools' => self::tools()],
                'tools/call' => $this->call((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : [], $auth),
                default => throw new \DomainException($method),
            };
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        } catch (\DomainException $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Método desconhecido: ' . $e->getMessage()]];
        } catch (UserError | NotFound $e) {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]];
        } catch (\Throwable $e) {
            error_log('IDDMask MCP: ' . get_class($e) . ': ' . $e->getMessage());
            return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => 'Erro interno.']];
        }
    }

    public static function tools(): array
    {
        $ro = ['readOnlyHint' => true, 'openWorldHint' => false];
        return [
            ['name' => 'project_info', 'title' => 'Projeto', 'annotations' => $ro,
             'description' => 'Nome, descrição e instruções do projeto IDDMask, número de documentos e tipos de dados mascarados.',
             'inputSchema' => ['type' => 'object', 'properties' => (object) []]],
            ['name' => 'list_documents', 'title' => 'Listar documentos', 'annotations' => $ro,
             'description' => 'Lista os documentos prontos do projeto (identificador DOC_<n>, nome mascarado, pasta, páginas). Opcional: filtrar por pasta.',
             'inputSchema' => ['type' => 'object', 'properties' => ['folder' => ['type' => 'string', 'description' => 'Caminho da pasta (ex.: Contratos/2026); vazio = todas']]]],
            ['name' => 'search_documents', 'title' => 'Pesquisar', 'annotations' => $ro,
             'description' => 'Pesquisa semântica local nos documentos do projeto. Devolve os excertos mais relevantes, mascarados, com DOC_<n> e páginas. A pergunta é mascarada antes de pesquisar.',
             'inputSchema' => ['type' => 'object', 'required' => ['query'], 'properties' => [
                 'query' => ['type' => 'string', 'description' => 'O que procurar'],
                 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'Número de excertos (por omissão 8)']]]],
            ['name' => 'read_document', 'title' => 'Ler documento', 'annotations' => $ro,
             'description' => 'Texto mascarado de um documento (ou de um intervalo de páginas). Documentos muito longos são cortados: use from_page e to_page.',
             'inputSchema' => ['type' => 'object', 'required' => ['document'], 'properties' => [
                 'document' => ['type' => 'string', 'description' => 'DOC_<n> ou só o número'],
                 'from_page' => ['type' => 'integer', 'minimum' => 1], 'to_page' => ['type' => 'integer', 'minimum' => 1]]]],
        ];
    }

    private function call(string $tool, array $a, array $auth): array
    {
        $text = match ($tool) {
            'project_info' => $this->projectInfo(),
            'list_documents' => $this->listDocuments((string) ($a['folder'] ?? '')),
            'search_documents' => $this->searchDocuments((string) ($a['query'] ?? ''), (int) ($a['limit'] ?? 8)),
            'read_document' => $this->readDocument((string) ($a['document'] ?? ''), (int) ($a['from_page'] ?? 0), (int) ($a['to_page'] ?? 0)),
            default => throw new UserError('Ferramenta desconhecida: ' . $tool),
        };
        $this->app->audit($auth['user_id'], $this->pid, 'mcp_call', ['tool' => $tool]);
        return ['content' => [['type' => 'text', 'text' => Policies::apply($text, $this->policies)]], 'isError' => false];
    }

    private function masker(): Masker
    {
        return $this->masker ??= $this->ws->masker($this->pid);
    }

    /** Nomes de ficheiros e pastas também podem ter dados pessoais: saem mascarados. */
    private function maskedName(string $s): string
    {
        return $s === '' ? '' : $this->masker()->maskText($s);
    }

    private function projectInfo(): string
    {
        $p = $this->project;
        $ready = (int) $this->app->db->value("SELECT COUNT(*) FROM documents WHERE project_id = ? AND status = 'ready'", [$this->pid]);
        $types = $p['mask_types'] ? implode(', ', (array) json_decode((string) $p['mask_types'], true)) : 'predefinição do servidor';
        return "Projeto: " . $this->maskedName((string) $p['name']) . "\n"
            . ($p['description'] ? 'Descrição: ' . $this->maskedName((string) $p['description']) . "\n" : '')
            . ($p['instructions'] ? "Instruções:\n" . $this->maskedName((string) $p['instructions']) . "\n" : '')
            . "Documentos prontos: {$ready}\nTipos mascarados: {$types}\n"
            . 'Os dados pessoais aparecem como marcadores [TIPO_N]; o mesmo valor tem sempre o mesmo marcador neste projeto.';
    }

    private function listDocuments(string $folder): string
    {
        $folder = trim($folder, '/ ');
        $rows = $this->app->db->all(
            "SELECT d.id, d.original_name, d.page_count, f.path FROM documents d LEFT JOIN folders f ON f.id = d.folder_id
             WHERE d.project_id = ? AND d.status = 'ready'" . ($folder !== '' ? ' AND (f.path = ? OR f.path LIKE ?)' : '') . ' ORDER BY f.path, d.original_name LIMIT 1000',
            array_merge([$this->pid], $folder !== '' ? [$folder, addcslashes($folder, '%_\\') . '/%'] : [])
        );
        if (!$rows) {
            return $folder !== '' ? "Não há documentos prontos na pasta {$folder}." : 'O projeto ainda não tem documentos prontos.';
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = "DOC_{$r['id']} · " . $this->maskedName((string) $r['original_name'])
                . ($r['path'] ? ' · pasta ' . $this->maskedName((string) $r['path']) : '') . ' · ' . (int) $r['page_count'] . ' página(s)';
        }
        return count($rows) . " documento(s):\n" . implode("\n", $out);
    }

    private function searchDocuments(string $query, int $limit): string
    {
        if (trim($query) === '') {
            throw new UserError('Indique o que procurar (query).');
        }
        $docIds = array_map('intval', array_column(
            $this->app->db->all("SELECT id FROM documents WHERE project_id = ? AND status = 'ready'", [$this->pid]), 'id'));
        $q = $this->masker()->maskText($query);
        $hits = $this->ws->chat()->search($this->pid, $docIds, $q, max(1, min(20, $limit)));
        if (!$hits) {
            return 'Sem resultados.';
        }
        $out = [];
        foreach ($hits as $h) {
            $pg = $h['page_from'] === $h['page_to'] ? $h['page_from'] : "{$h['page_from']}-{$h['page_to']}";
            $out[] = "[DOC_{$h['document_id']}, p. {$pg}]\n" . trim((string) $h['text_masked']);
        }
        return implode("\n\n---\n\n", $out);
    }

    private function readDocument(string $ref, int $from, int $to): string
    {
        if (!preg_match('/^(?:DOC_)?(\d+)$/i', trim($ref), $m)) {
            throw new UserError('Indique o documento como DOC_<n>.');
        }
        $did = (int) $m[1];
        $d = $this->app->db->one("SELECT id, original_name, status FROM documents WHERE id = ? AND project_id = ?", [$did, $this->pid]);
        if (!$d || $d['status'] !== 'ready') {
            throw new UserError("DOC_{$did} não existe neste projeto ou ainda não está pronto.");
        }
        $sql = 'SELECT page_no, text_masked FROM document_pages WHERE document_id = ?';
        $args = [$did];
        if ($from > 0) { $sql .= ' AND page_no >= ?'; $args[] = $from; }
        if ($to > 0) { $sql .= ' AND page_no <= ?'; $args[] = $to; }
        $out = "DOC_{$did} · " . $this->maskedName((string) $d['original_name']) . "\n";
        $len = 0;
        foreach ($this->app->db->all($sql . ' ORDER BY page_no', $args) as $p) {
            $chunk = "\n[p. {$p['page_no']}]\n{$p['text_masked']}\n";
            if ($len + mb_strlen($chunk) > self::MAX_READ) {
                return $out . "\n[… cortado a partir da página {$p['page_no']}: peça as páginas seguintes com from_page = {$p['page_no']}]";
            }
            $out .= $chunk;
            $len += mb_strlen($chunk);
        }
        return $out;
    }

    private function send(array $data): void
    {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}
