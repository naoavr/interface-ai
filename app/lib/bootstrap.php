<?php
/**
 * IDDMask v1.5.0 — arranque comum (web e CLI)
 * Requer PHP 8.1+ com pdo_mysql, sodium, curl, mbstring.
 */
declare(strict_types=1);

const IDDMASK = true;
const IDDMASK_VERSION = '2.8.0';
const IDDMASK_SCHEMA = '2.6.0';
define('IDDMASK_ROOT', dirname(__DIR__));

foreach (['pdo_mysql', 'sodium', 'curl', 'mbstring'] as $ext) {
    if (!extension_loaded($ext)) {
        throw new RuntimeException("Extensão PHP em falta: {$ext}");
    }
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'IDDMask\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $rel . '.php';
    if (is_file($file)) {
        require $file;
    }
});

mb_internal_encoding('UTF-8');
date_default_timezone_set('UTC');
