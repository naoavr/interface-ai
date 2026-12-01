<?php
/**
 * IDDMask v1.2.0 — configuração lida de /etc/iddmask/app.ini
 * (ou do ficheiro indicado em IDDMASK_CONFIG). Fica fora da raiz web.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Config
{
    private static ?Config $instance = null;

    /** @var array<string, array<string, string>> */
    private array $data;

    private function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function load(?string $file = null): Config
    {
        $file = $file ?? (getenv('IDDMASK_CONFIG') ?: '/etc/iddmask/app.ini');
        if (!is_readable($file)) {
            throw new \RuntimeException("Configuração não encontrada ou sem permissão de leitura: {$file}");
        }
        $data = parse_ini_file($file, true, INI_SCANNER_RAW);
        if ($data === false) {
            throw new \RuntimeException("Configuração inválida: {$file}");
        }
        foreach ($data as $section => $values) {
            if (is_array($values)) {
                foreach ($values as $k => $v) {
                    $data[$section][$k] = trim((string) $v, " \t\"'");
                }
            }
        }
        return self::$instance = new Config($data);
    }

    public static function get(): Config
    {
        return self::$instance ?? self::load();
    }

    public static function set(Config $config): void
    {
        self::$instance = $config;
    }

    public static function fromArray(array $data): Config
    {
        return new Config($data);
    }

    public function str(string $section, string $key, string $default = ''): string
    {
        $v = $this->data[$section][$key] ?? '';
        return $v === '' ? $default : $v;
    }

    public function int(string $section, string $key, int $default = 0): int
    {
        $v = $this->data[$section][$key] ?? '';
        return is_numeric($v) ? (int) $v : $default;
    }

    public function bool(string $section, string $key, bool $default = false): bool
    {
        $v = strtolower($this->data[$section][$key] ?? '');
        if ($v === '') {
            return $default;
        }
        return in_array($v, ['1', 'true', 'yes', 'on', 'sim'], true);
    }

    /** @return array<string, string> */
    public function section(string $section): array
    {
        return $this->data[$section] ?? [];
    }
}
