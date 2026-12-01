<?php
/**
 * IDDMask v1.2.0 — erro com mensagem segura para mostrar ao utilizador
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class UserError extends \RuntimeException
{
}
