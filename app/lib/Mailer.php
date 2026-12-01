<?php
/**
 * IDDMask v1.6.0 — envio de email por SMTP (sem dependências)
 *
 * Configuração em app.ini:
 *   [mail]
 *   host = smtp.exemplo.pt
 *   port = 587
 *   encryption = starttls      ; starttls | ssl | none
 *   user = plataforma@exemplo.pt
 *   pass = "…"
 *   from = plataforma@exemplo.pt
 *   from_name = IDDMask
 *
 * Só é usado para a recuperação da palavra-passe. Nada do conteúdo dos
 * projetos passa por email.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Mailer
{
    private const TIMEOUT = 20;

    /** @var resource|null */
    private $sock = null;

    public function __construct(private Config $config)
    {
    }

    public function configured(): bool
    {
        return $this->config->str('mail', 'host') !== '' && $this->config->str('mail', 'from') !== '';
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (!$this->configured()) {
            throw new \RuntimeException('Email não configurado ([mail] host e from).');
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to . $subject)) {
            throw new \RuntimeException('Destinatário ou assunto inválido.');
        }
        $host = $this->config->str('mail', 'host');
        $enc = strtolower($this->config->str('mail', 'encryption', 'starttls'));
        $port = $this->config->int('mail', 'port', $enc === 'ssl' ? 465 : 587);
        $from = $this->config->str('mail', 'from');
        $fromName = $this->config->str('mail', 'from_name', 'IDDMask');
        $user = $this->config->str('mail', 'user');
        $pass = $this->config->str('mail', 'pass');

        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host,
            'allow_self_signed' => $this->config->bool('mail', 'allow_self_signed', false),
        ]]);
        $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $sock = @stream_socket_client($remote, $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw new \RuntimeException("SMTP: sem ligação a {$host}:{$port} ({$errstr}).");
        }
        $this->sock = $sock;
        stream_set_timeout($sock, self::TIMEOUT);
        try {
            $this->expect(220);
            $ehlo = $this->config->str('mail', 'helo', gethostname() ?: 'localhost');
            $caps = $this->cmd("EHLO {$ehlo}", 250);
            if ($enc === 'starttls') {
                if (!preg_match('/^250[ -]STARTTLS/mi', $caps)) {
                    throw new \RuntimeException('SMTP: o servidor não suporta STARTTLS.');
                }
                $this->cmd('STARTTLS', 220);
                $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
                if (!@stream_socket_enable_crypto($sock, true, $method)) {
                    throw new \RuntimeException('SMTP: falha ao negociar TLS.');
                }
                $caps = $this->cmd("EHLO {$ehlo}", 250);
            }
            if ($user !== '') {
                if (preg_match('/^250[ -]AUTH[ =].*\bPLAIN\b/mi', $caps)) {
                    $this->cmd('AUTH PLAIN ' . base64_encode("\0{$user}\0{$pass}"), 235);
                } else {
                    $this->cmd('AUTH LOGIN', 334);
                    $this->cmd(base64_encode($user), 334);
                    $this->cmd(base64_encode($pass), 235);
                }
            }
            $this->cmd("MAIL FROM:<{$from}>", 250);
            $this->cmd("RCPT TO:<{$to}>", [250, 251]);
            $this->cmd('DATA', 354);
            $this->write($this->message($from, $fromName, $to, $subject, $body) . "\r\n.\r\n");
            $this->expect(250);
            $this->cmd('QUIT', [221, 250]);
        } finally {
            fclose($sock);
            $this->sock = null;
        }
    }

    private function message(string $from, string $fromName, string $to, string $subject, string $body): string
    {
        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . mb_encode_mimeheader($fromName, 'UTF-8', 'B') . " <{$from}>",
            "To: <{$to}>",
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B'),
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@{$domain}>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        $text = str_replace(["\r\n", "\r"], "\n", $body);
        $text = str_replace("\n", "\r\n", $text);
        return implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($text), 76, "\r\n"));
    }

    /** @param int|int[] $ok */
    private function cmd(string $line, int|array $ok): string
    {
        $this->write($line . "\r\n");
        return $this->expect($ok);
    }

    private function write(string $data): void
    {
        if (@fwrite($this->sock, $data) === false) {
            throw new \RuntimeException('SMTP: ligação interrompida.');
        }
    }

    /** @param int|int[] $ok */
    private function expect(int|array $ok): string
    {
        $resp = '';
        while (($line = fgets($this->sock, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, (array) $ok, true)) {
            $msg = trim(preg_replace('/\s+/', ' ', $resp) ?? '');
            throw new \RuntimeException('SMTP: resposta inesperada: ' . ($msg !== '' ? mb_substr($msg, 0, 200) : 'sem resposta'));
        }
        return $resp;
    }
}
