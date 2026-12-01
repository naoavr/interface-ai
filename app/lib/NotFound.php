<?php
/**
 * IDDMask v1.2.0 — recurso inexistente OU de outro utilizador.
 * A mesma exceção nos dois casos, para não revelar que o recurso existe.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class NotFound extends \RuntimeException
{
    public function __construct(string $what = 'Recurso')
    {
        parent::__construct("{$what} não encontrado.");
    }
}
