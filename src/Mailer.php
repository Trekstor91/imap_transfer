<?php
declare(strict_types=1);

/** Minimaler SMTP-Client für Benachrichtigungen (SSL/STARTTLS, AUTH PLAIN/LOGIN). */
final class Mailer
{
    /** @var resource|null */
    private $sock = null;

    public static function configured(): bool
    {
        return Settings::get('smtp_host') !== '' && Settings::get('smtp_from') !== '';
    }

    public static function send(string $to, string $subject, string $body): void
    {
        if (!self::configured()) {
            throw new RuntimeException('SMTP ist nicht konfiguriert (Einstellungen).');
        }
        (new self())->deliver($to, $subject, $body);
    }

    private function deliver(string $to, string $subject, string $body): void
    {
        $host = Settings::get('smtp_host');
        $port = (int)Settings::get('smtp_port', '587');
        $sec = Settings::get('smtp_security', 'starttls');
        $user = Settings::get('smtp_user');
        $pass = Settings::get('smtp_pass');
        $from = Settings::get('smtp_from');
        $fromName = Settings::get('smtp_from_name', 'Mail-Transfer');

        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
        $errno = 0;
        $errstr = '';
        $this->sock = @stream_socket_client(($sec === 'ssl' ? 'ssl' : 'tcp') . "://$host:$port", $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->sock) {
            throw new RuntimeException("SMTP-Verbindung fehlgeschlagen: $errstr");
        }
        stream_set_timeout($this->sock, 30);
        $this->expect(220);
        $ehloHost = preg_replace('/[^a-z0-9.\-]/i', '', parse_url(app_url(), PHP_URL_HOST) ?: 'localhost');
        $ehlo = $this->cmd("EHLO $ehloHost", 250);
        if ($sec === 'starttls') {
            $this->cmd('STARTTLS', 220);
            if (stream_socket_enable_crypto($this->sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new RuntimeException('SMTP: TLS-Aushandlung fehlgeschlagen.');
            }
            $ehlo = $this->cmd("EHLO $ehloHost", 250);
        }
        if ($user !== '') {
            if (preg_match('/AUTH[ =][^\r\n]*PLAIN/i', $ehlo)) {
                $this->cmd('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), 235);
            } else {
                $this->cmd('AUTH LOGIN', 334);
                $this->cmd(base64_encode($user), 334);
                $this->cmd(base64_encode($pass), 235);
            }
        }
        $this->cmd('MAIL FROM:<' . $from . '>', 250);
        $this->cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $this->cmd('DATA', 354);

        $domain = substr(strrchr($from, '@') ?: '@localhost', 1);
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $this->encodeHeader($fromName) . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $this->encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n.";
        $this->cmd($data, 250);
        $this->cmd('QUIT', 221);
        fclose($this->sock);
    }

    private function encodeHeader(string $s): string
    {
        return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
    }

    private function cmd(string $line, int|array $expect): string
    {
        fwrite($this->sock, $line . "\r\n");
        return $this->expect($expect);
    }

    private function expect(int|array $codes): string
    {
        $codes = (array)$codes;
        $resp = '';
        while (($l = fgets($this->sock, 4096)) !== false) {
            $resp .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') break;
        }
        $code = (int)substr($resp, 0, 3);
        if (!in_array($code, $codes, true)) {
            throw new RuntimeException('SMTP-Fehler: ' . trim($resp ?: 'keine Antwort'));
        }
        return $resp;
    }
}
