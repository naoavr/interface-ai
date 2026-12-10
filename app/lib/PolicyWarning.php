<?php
/**
 * IDDMask v2.5.0 — a pergunta tem tipos com a política "avisar": é preciso confirmar o envio.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class PolicyWarning extends \RuntimeException
{
}
