<?php
/**
 * IDDMask v1.2.0 — ficheiros originais, sempre cifrados em disco
 * Estrutura: <storage>/u<user_id>/p<project_id>/<document_id>.bin
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Storage
{
    public static function relPath(int $userId, int $projectId, int $documentId): string
    {
        return "u{$userId}/p{$projectId}/{$documentId}.bin";
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Não foi possível criar {$dir}");
        }
    }

    public static function tempFile(string $prefix = 'iddm_'): string
    {
        $f = tempnam(sys_get_temp_dir(), $prefix);
        if ($f === false) {
            throw new \RuntimeException('Não foi possível criar ficheiro temporário.');
        }
        chmod($f, 0600);
        return $f;
    }

    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
