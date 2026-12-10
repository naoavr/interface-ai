<?php
/**
 * IDDMask v1.2.0 — contentor de serviços partilhados
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class App
{
    public Config $config;
    public Db $db;
    public Crypto $crypto;
    private ?NlpClient $nlp = null;
    private ?AnthropicClient $anthropic = null;
    /** @var array<string, OpenAiClient> */
    private array $llm = [];
    public string $storageDir;

    public function __construct(Config $config, ?Db $db = null)
    {
        $this->config = $config;
        $this->db = $db ?? Db::fromConfig($config);
        $this->crypto = new Crypto($config);
        $this->storageDir = rtrim($config->str('storage', 'dir', '/var/lib/iddmask/storage'), '/');
    }

    public static function boot(?string $configFile = null): App
    {
        $c = Config::load($configFile);
        return new App($c);
    }

    public function nlp(): NlpClient
    {
        return $this->nlp ??= new NlpClient($this->config);
    }

    public function anthropic(): AnthropicClient
    {
        return $this->anthropic ??= new AnthropicClient($this->config);
    }

    /** v2.3.0: cliente do fornecedor (Anthropic nativo; os outros pela API compatível com OpenAI). */
    public function llm(string $provider): AnthropicClient|OpenAiClient
    {
        if ($provider === 'anthropic') {
            return $this->anthropic();
        }
        return $this->llm[$provider] ??= new OpenAiClient($this->config, $provider);
    }

    public function setNlp(NlpClient $n): void
    {
        $this->nlp = $n;
    }

    public function limits(): Limits
    {
        return new Limits($this);
    }

    public function mailer(): Mailer
    {
        return new Mailer($this->config);
    }

    public function users(): Users
    {
        return new Users($this);
    }

    /** Área de trabalho de UM utilizador. Tudo o que é dado de utilizador passa por aqui. */
    public function workspace(int $userId): Workspace
    {
        return new Workspace($this, $userId);
    }

    public function jobs(): Jobs
    {
        return new Jobs($this);
    }

    public function audit(?int $userId, ?int $projectId, string $action, array $detail = []): void
    {
        $ip = null;
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = @inet_pton($_SERVER['REMOTE_ADDR']) ?: null;
        }
        $this->db->run(
            'INSERT INTO audit_log (user_id, project_id, action, detail, ip) VALUES (?, ?, ?, ?, ?)',
            [$userId, $projectId, $action, $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null, $ip]
        );
        // v2.6.0: alertas (nunca impedem a ação)
        if (Alerts::ruleFor($action) !== null) {
            try {
                (new Alerts($this))->onAudit($userId, $projectId, $action, $ip);
            } catch (\Throwable $e) {
                error_log('IDDMask alertas: ' . $e->getMessage());
            }
        }
    }

    public function setting(string $k, string $default = ''): string
    {
        $v = $this->db->value('SELECT v FROM settings WHERE k = ?', [$k]);
        return $v === null ? $default : (string) $v;
    }
}
