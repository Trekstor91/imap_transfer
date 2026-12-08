<?php
declare(strict_types=1);

/** Verbindungs-/Protokollfehler (Verbindung meist unbrauchbar). */
class ImapException extends RuntimeException {}

/** Server hat ein Kommando mit NO abgelehnt – Verbindung bleibt nutzbar. */
class ImapCommandException extends ImapException {}

/**
 * Schlanker IMAP4rev1-Client in reinem PHP (ohne ext-imap).
 * Unterstützt SSL/TLS, STARTTLS, LOGIN, AUTHENTICATE XOAUTH2, Literale
 * (auch große Nachrichten über temporäre Streams) und APPEND.
 */
class ImapClient
{
    /** Ab dieser Größe werden Literale in einen temporären Stream geschrieben statt in den RAM. */
    private const STREAM_THRESHOLD = 1048576;

    /** @var resource|null */
    private $sock = null;
    private int $tagN = 0;
    private array $caps = [];
    public array $log = [];

    public function __construct(
        private string $host,
        private int $port = 993,
        private string $security = 'ssl',
        private int $timeout = 60,
    ) {}

    // ------------------------------------------------------------------ Verbindung

    public function connect(): void
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $this->host,
            'SNI_enabled' => true,
        ]]);
        $scheme = $this->security === 'ssl' ? 'ssl' : 'tcp';
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client("$scheme://{$this->host}:{$this->port}", $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            throw new ImapException("Verbindung zu {$this->host}:{$this->port} fehlgeschlagen: " . ($errstr ?: 'Zeitüberschreitung oder Zertifikatsfehler'));
        }
        $this->sock = $sock;
        stream_set_timeout($sock, $this->timeout);

        [$greet] = $this->readResponse();
        if (!preg_match('/^\* (OK|PREAUTH)/i', $greet)) {
            throw new ImapException('Unerwartete Server-Begrüßung: ' . substr($greet, 0, 200));
        }
        $this->parseCapsFromText($greet);

        if ($this->security === 'starttls') {
            $this->capability();
            if (!$this->hasCap('STARTTLS')) {
                throw new ImapException('Server unterstützt kein STARTTLS.');
            }
            $this->command('STARTTLS');
            $ok = @stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($ok !== true) {
                throw new ImapException('TLS-Aushandlung fehlgeschlagen (Zertifikat ungültig?).');
            }
            $this->caps = [];
        }
        if (!$this->caps) {
            $this->capability();
        }
    }

    public function login(string $user, string $pass): void
    {
        if ($this->hasCap('LOGINDISABLED')) {
            throw new ImapException('Der Server erlaubt LOGIN nicht (ggf. STARTTLS oder OAuth nötig).');
        }
        $r = $this->commandParts(['LOGIN ', $this->astring($user), ' ', $this->astring($pass)], false);
        $this->afterAuth($r);
    }

    public function loginXoauth2(string $user, string $accessToken): void
    {
        $payload = base64_encode("user={$user}\x01auth=Bearer {$accessToken}\x01\x01");
        $r = $this->command('AUTHENTICATE XOAUTH2 ' . $payload, null, false, function (string $cont) {
            // Server liefert bei Fehler eine Base64-JSON-Fehlermeldung -> leere Zeile senden
            $this->write("\r\n");
        });
        $this->afterAuth($r);
    }

    private function afterAuth(array $r): void
    {
        if ($r['status'] !== 'OK') {
            throw new ImapException('Anmeldung fehlgeschlagen: ' . $r['text']);
        }
        $this->caps = [];
        $this->parseCapsFromText($r['text']);
        if (!$this->caps) {
            $this->capability();
        }
    }

    public function logout(): void
    {
        if ($this->sock) {
            try {
                $this->command('LOGOUT', null, false);
            } catch (Throwable) {
            }
            @fclose($this->sock);
            $this->sock = null;
        }
    }

    public function __destruct()
    {
        if ($this->sock) {
            @fclose($this->sock);
        }
    }

    // ------------------------------------------------------------------ Capabilities

    public function capability(): array
    {
        $r = $this->command('CAPABILITY');
        foreach ($r['untagged'] as $u) {
            $this->parseCapsFromText($u['text']);
        }
        return $this->caps;
    }

    private function parseCapsFromText(string $text): void
    {
        if (preg_match('/(?:^\* CAPABILITY|\[CAPABILITY) ([^\]]+)/i', $text, $m)) {
            $this->caps = array_map('strtoupper', preg_split('/\s+/', trim($m[1])));
        }
    }

    public function hasCap(string $c): bool
    {
        return in_array(strtoupper($c), $this->caps, true);
    }

    public function caps(): array
    {
        return $this->caps;
    }

    // ------------------------------------------------------------------ Ordner

    /**
     * @return array<int,array{name:string,delim:string,flags:array,display:string,special:string,selectable:bool}>
     */
    public function listFolders(): array
    {
        $cmd = $this->hasCap('SPECIAL-USE') ? 'LIST "" "*" RETURN (SPECIAL-USE)' : 'LIST "" "*"';
        $r = $this->command($cmd);
        if ($r['status'] !== 'OK' && $cmd !== 'LIST "" "*"') {
            $r = $this->command('LIST "" "*"');
        }
        $out = [];
        foreach ($r['untagged'] as $u) {
            $t = self::parse($u['text'], $u['lits']);
            if (count($t) < 5 || strtoupper((string)$t[1]) !== 'LIST') continue;
            $flags = array_map(fn($f) => ucfirst(strtolower(ltrim((string)$f, '\\'))), (array)$t[2]);
            $delim = (string)($t[3] ?? '');
            $name = self::tokToString($t[4]);
            $special = '';
            foreach (['All', 'Archive', 'Drafts', 'Flagged', 'Junk', 'Sent', 'Trash', 'Important'] as $s) {
                if (in_array($s, $flags, true)) {
                    $special = $s;
                    break;
                }
            }
            $out[] = [
                'name' => $name,
                'delim' => $delim,
                'flags' => $flags,
                'display' => self::decodeName($name),
                'special' => $special,
                'selectable' => !in_array('Noselect', $flags, true) && !in_array('Nonexistent', $flags, true),
            ];
        }
        usort($out, function ($a, $b) {
            if (strtoupper($a['name']) === 'INBOX') return -1;
            if (strtoupper($b['name']) === 'INBOX') return 1;
            return strnatcasecmp($a['display'], $b['display']);
        });
        return $out;
    }

    /** Hierarchie-Trennzeichen des Servers (z.B. "/" oder "."). */
    public function delimiter(): string
    {
        $r = $this->command('LIST "" ""');
        foreach ($r['untagged'] as $u) {
            $t = self::parse($u['text'], $u['lits']);
            if (strtoupper((string)($t[1] ?? '')) === 'LIST') {
                return (string)($t[3] ?? '');
            }
        }
        return '/';
    }

    /** Persönlicher Namespace: [prefix, delimiter] */
    public function personalNamespace(): array
    {
        if (!$this->hasCap('NAMESPACE')) return ['', ''];
        $r = $this->command('NAMESPACE');
        foreach ($r['untagged'] as $u) {
            $t = self::parse($u['text'], $u['lits']);
            if (strtoupper((string)($t[1] ?? '')) === 'NAMESPACE' && is_array($t[2] ?? null) && isset($t[2][0]) && is_array($t[2][0])) {
                return [self::tokToString($t[2][0][0] ?? ''), self::tokToString($t[2][0][1] ?? '')];
            }
        }
        return ['', ''];
    }

    public function status(string $name, string $items = 'MESSAGES UIDNEXT UIDVALIDITY'): array
    {
        $r = $this->commandParts(['STATUS ', $this->astring($name), " ($items)"]);
        $res = [];
        foreach ($r['untagged'] as $u) {
            $t = self::parse($u['text'], $u['lits']);
            if (strtoupper((string)($t[1] ?? '')) === 'STATUS') {
                $list = (array)end($t);
                for ($i = 0; $i + 1 < count($list); $i += 2) {
                    $res[strtoupper((string)$list[$i])] = (int)$list[$i + 1];
                }
            }
        }
        if ($r['status'] !== 'OK') {
            throw new ImapCommandException('STATUS fehlgeschlagen für ' . self::decodeName($name) . ': ' . $r['text']);
        }
        return $res;
    }

    public function select(string $name, bool $readOnly = false): array
    {
        $r = $this->commandParts([($readOnly ? 'EXAMINE ' : 'SELECT '), $this->astring($name)]);
        if ($r['status'] !== 'OK') {
            throw new ImapCommandException('Ordner kann nicht geöffnet werden (' . self::decodeName($name) . '): ' . $r['text']);
        }
        $info = ['exists' => 0, 'uidvalidity' => 0, 'uidnext' => 0];
        foreach ($r['untagged'] as $u) {
            if (preg_match('/^\* (\d+) EXISTS/i', $u['text'], $m)) $info['exists'] = (int)$m[1];
            if (preg_match('/UIDVALIDITY (\d+)/i', $u['text'], $m)) $info['uidvalidity'] = (int)$m[1];
            if (preg_match('/UIDNEXT (\d+)/i', $u['text'], $m)) $info['uidnext'] = (int)$m[1];
        }
        return $info;
    }

    public function create(string $name): bool
    {
        $r = $this->commandParts(['CREATE ', $this->astring($name)]);
        if ($r['status'] === 'OK') {
            $this->commandParts(['SUBSCRIBE ', $this->astring($name)]);
        }
        return $r['status'] === 'OK';
    }

    // ------------------------------------------------------------------ Nachrichten

    /** UIDs > $afterUid im aktuell gewählten Ordner, aufsteigend. */
    public function uidsAfter(int $afterUid): array
    {
        $r = $this->command('UID SEARCH UID ' . ($afterUid + 1) . ':*');
        if ($r['status'] !== 'OK') {
            throw new ImapException('UID SEARCH fehlgeschlagen: ' . $r['text']);
        }
        $uids = [];
        foreach ($r['untagged'] as $u) {
            if (preg_match('/^\* SEARCH\s*(.*)$/i', $u['text'], $m)) {
                foreach (preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $x) {
                    if (ctype_digit($x) && (int)$x > $afterUid) $uids[] = (int)$x;
                }
            }
        }
        sort($uids, SORT_NUMERIC);
        return array_values(array_unique($uids));
    }

    /**
     * Metadaten für eine UID-Menge (z.B. "1:*" oder "5,7,9") – ruft $cb pro Nachricht auf:
     * $cb(['uid'=>int,'flags'=>array,'date'=>string,'size'=>int,'msgid'=>string])
     */
    public function fetchMeta(string $uidSet, callable $cb): void
    {
        $r = $this->command(
            'UID FETCH ' . $uidSet . ' (UID FLAGS INTERNALDATE RFC822.SIZE BODY.PEEK[HEADER.FIELDS (MESSAGE-ID DATE FROM SUBJECT)])',
            function (array $u) use ($cb) {
                $m = $this->parseFetch($u);
                if ($m === null) return false;
                $hdr = '';
                foreach ($m as $k => $v) {
                    if (str_starts_with($k, 'BODY[')) {
                        $hdr = is_resource($v) ? stream_get_contents($v, -1, 0) : (string)$v;
                    }
                }
                $cb([
                    'uid' => (int)($m['UID'] ?? 0),
                    'flags' => array_map('strval', (array)($m['FLAGS'] ?? [])),
                    'date' => (string)($m['INTERNALDATE'] ?? ''),
                    'size' => (int)($m['RFC822.SIZE'] ?? 0),
                    'msgid' => self::extractMessageId($hdr),
                    'fp' => self::headerFingerprint($hdr),
                ]);
                return true;
            }
        );
        if ($r['status'] !== 'OK') {
            throw new ImapCommandException('FETCH fehlgeschlagen: ' . $r['text']);
        }
    }

    /** Komplette Nachricht als Stream (php://temp) oder null, falls nicht (mehr) vorhanden. */
    public function fetchBody(int $uid)
    {
        $body = null;
        $r = $this->command('UID FETCH ' . $uid . ' (UID BODY.PEEK[])', function (array $u) use (&$body, $uid) {
            $m = $this->parseFetch($u);
            if ($m === null) return false;
            if ((int)($m['UID'] ?? 0) !== $uid) return true;
            foreach ($m as $k => $v) {
                if (str_starts_with($k, 'BODY[')) {
                    if (is_resource($v)) {
                        $body = $v;
                    } else {
                        $body = fopen('php://temp/maxmemory:' . self::STREAM_THRESHOLD, 'w+b');
                        fwrite($body, (string)$v);
                    }
                }
            }
            return true;
        });
        if ($r['status'] !== 'OK') {
            throw new ImapCommandException('Nachricht konnte nicht gelesen werden: ' . $r['text']);
        }
        if ($body) rewind($body);
        return $body;
    }

    /** @param resource $stream */
    public function append(string $mailbox, $stream, array $flags, string $internalDate): void
    {
        $size = fstat($stream)['size'] ?? 0;
        rewind($stream);
        $parts = ['APPEND ', $this->astring($mailbox)];
        if ($flags) {
            $parts[] = ' (' . implode(' ', $flags) . ')';
        }
        if ($internalDate !== '') {
            $parts[] = ' "' . $internalDate . '"';
        }
        $parts[] = ' ';
        $parts[] = ['literal' => $stream, 'size' => $size];
        $r = $this->commandParts($parts);
        if ($r['status'] !== 'OK') {
            throw new ImapCommandException('APPEND fehlgeschlagen: ' . $r['text']);
        }
    }

    // ------------------------------------------------------------------ Kommandos

    /**
     * Sendet ein Kommando und liest bis zur getaggten Antwort.
     * $onUntagged: function(array $u): bool – true = verarbeitet, nicht speichern
     */
    public function command(string $cmd, ?callable $onUntagged = null, bool $throwOnBad = true, ?callable $onCont = null): array
    {
        $tag = $this->nextTag();
        $this->write("$tag $cmd\r\n");
        return $this->readUntilTagged($tag, $onUntagged, $throwOnBad, $onCont);
    }

    /**
     * Kommando aus Teilen; Teile können Strings oder ['literal'=>string|resource,'size'=>int] sein.
     */
    public function commandParts(array $parts, bool $throwOnBad = true, ?callable $onUntagged = null): array
    {
        $tag = $this->nextTag();
        $this->write("$tag ");
        $nonSync = $this->hasCap('LITERAL+');
        foreach ($parts as $p) {
            if (is_string($p)) {
                $this->write($p);
                continue;
            }
            $lit = $p['literal'];
            $size = $p['size'] ?? (is_string($lit) ? strlen($lit) : 0);
            $this->write('{' . $size . ($nonSync ? '+' : '') . "}\r\n");
            if (!$nonSync) {
                [$line] = $this->readResponse();
                while (str_starts_with($line, '* ')) {
                    [$line] = $this->readResponse();
                }
                if (!str_starts_with($line, '+')) {
                    // Server lehnt ab (z.B. Nachricht zu groß) – getaggte Antwort steckt in $line
                    $status = preg_match('/^\S+ (OK|NO|BAD)\s*(.*)$/i', $line, $m) ? strtoupper($m[1]) : 'BAD';
                    return ['status' => $status, 'text' => $m[2] ?? $line, 'untagged' => []];
                }
            }
            if (is_string($lit)) {
                $this->write($lit);
            } else {
                rewind($lit);
                while (!feof($lit)) {
                    $chunk = fread($lit, 65536);
                    if ($chunk === false || $chunk === '') break;
                    $this->write($chunk);
                }
            }
        }
        $this->write("\r\n");
        return $this->readUntilTagged($tag, $onUntagged, $throwOnBad, null);
    }

    private function readUntilTagged(string $tag, ?callable $onUntagged, bool $throwOnBad, ?callable $onCont): array
    {
        $untagged = [];
        while (true) {
            [$text, $lits] = $this->readResponse();
            if (str_starts_with($text, '* ')) {
                $u = ['text' => $text, 'lits' => $lits];
                if ($onUntagged && $onUntagged($u) === true) {
                    continue; // Streams gehören jetzt dem Callback
                }
                $untagged[] = $u;
                continue;
            }
            if (str_starts_with($text, '+')) {
                if ($onCont) {
                    $onCont(substr($text, 2));
                    continue;
                }
                throw new ImapException('Unerwartete Fortsetzungsanforderung vom Server.');
            }
            if (str_starts_with($text, $tag . ' ')) {
                $rest = substr($text, strlen($tag) + 1);
                $status = strtoupper(strtok($rest, ' ') ?: '');
                $msg = trim((string)substr($rest, strlen($status)));
                if ($status === 'BAD' && $throwOnBad) {
                    throw new ImapException('Server meldet BAD: ' . $msg);
                }
                return ['status' => $status, 'text' => $msg, 'untagged' => $untagged];
            }
            // Unbekannte Zeile ignorieren
        }
    }

    private function nextTag(): string
    {
        return 'T' . (++$this->tagN);
    }

    private function write(string $data): void
    {
        if (!$this->sock) throw new ImapException('Nicht verbunden.');
        $len = strlen($data);
        $off = 0;
        while ($off < $len) {
            $n = @fwrite($this->sock, $off ? substr($data, $off) : $data);
            if ($n === false || $n === 0) {
                $meta = stream_get_meta_data($this->sock);
                throw new ImapException($meta['timed_out'] ? 'Zeitüberschreitung beim Senden.' : 'Verbindung beim Senden abgebrochen.');
            }
            $off += $n;
        }
    }

    private function readLine(): string
    {
        $line = '';
        while (!str_ends_with($line, "\n")) {
            $chunk = fgets($this->sock, 65536);
            if ($chunk === false) {
                $meta = stream_get_meta_data($this->sock);
                throw new ImapException($meta['timed_out'] ? 'Zeitüberschreitung beim Lesen vom Server.' : 'Verbindung vom Server geschlossen.');
            }
            $line .= $chunk;
        }
        return $line;
    }

    /** @return resource|string */
    private function readLiteral(int $n)
    {
        $big = $n > self::STREAM_THRESHOLD;
        $buf = $big ? fopen('php://temp/maxmemory:' . self::STREAM_THRESHOLD, 'w+b') : '';
        $left = $n;
        while ($left > 0) {
            $chunk = fread($this->sock, min(65536, $left));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                if ($meta['timed_out'] || feof($this->sock)) {
                    throw new ImapException('Verbindung beim Lesen einer Nachricht unterbrochen.');
                }
                continue;
            }
            $left -= strlen($chunk);
            if ($big) fwrite($buf, $chunk);
            else $buf .= $chunk;
        }
        if ($big) rewind($buf);
        return $buf;
    }

    /**
     * Liest eine komplette Antwort (inkl. Literale).
     * Literale werden im Text durch "\0<index>\0" ersetzt.
     * @return array{0:string,1:array}
     */
    private function readResponse(): array
    {
        $text = '';
        $lits = [];
        while (true) {
            $line = $this->readLine();
            if (preg_match('/\{(\d+)\+?\}\r?\n$/', $line, $m)) {
                $text .= substr($line, 0, -strlen($m[0])) . "\0" . count($lits) . "\0";
                $lits[] = $this->readLiteral((int)$m[1]);
                continue;
            }
            $text .= rtrim($line, "\r\n");
            return [$text, $lits];
        }
    }

    // ------------------------------------------------------------------ Parser

    /** Zerlegt eine untagged-Antwort in Tokens (Listen als Arrays, NIL = null). */
    public static function parse(string $text, array $lits = []): array
    {
        $pos = 0;
        $len = strlen($text);
        $stack = [[]];
        while ($pos < $len) {
            $c = $text[$pos];
            if ($c === ' ') {
                $pos++;
            } elseif ($c === '(') {
                $stack[] = [];
                $pos++;
            } elseif ($c === ')') {
                $list = array_pop($stack);
                if (!$stack) $stack = [[]];
                $stack[count($stack) - 1][] = $list;
                $pos++;
            } elseif ($c === '"') {
                $pos++;
                $s = '';
                while ($pos < $len && $text[$pos] !== '"') {
                    if ($text[$pos] === '\\' && $pos + 1 < $len) $pos++;
                    $s .= $text[$pos++];
                }
                $pos++;
                $stack[count($stack) - 1][] = $s;
            } elseif ($c === "\0") {
                $end = strpos($text, "\0", $pos + 1);
                $idx = (int)substr($text, $pos + 1, $end - $pos - 1);
                $stack[count($stack) - 1][] = $lits[$idx] ?? '';
                $pos = $end + 1;
            } else {
                $start = $pos;
                $depth = 0;
                while ($pos < $len) {
                    $ch = $text[$pos];
                    if ($ch === '[') $depth++;
                    elseif ($ch === ']') $depth--;
                    elseif ($depth <= 0 && ($ch === ' ' || $ch === '(' || $ch === ')')) break;
                    elseif ($depth > 0 && $ch === "\0") {
                        // Literal innerhalb von [...] (selten) – überspringen
                        $pos = strpos($text, "\0", $pos + 1);
                    }
                    $pos++;
                }
                $atom = substr($text, $start, $pos - $start);
                $stack[count($stack) - 1][] = strtoupper($atom) === 'NIL' ? null : $atom;
            }
        }
        return $stack[0];
    }

    private function parseFetch(array $u): ?array
    {
        if (!preg_match('/^\* \d+ FETCH /i', $u['text'])) return null;
        $t = self::parse($u['text'], $u['lits']);
        $list = $t[3] ?? null;
        if (!is_array($list)) return null;
        $m = [];
        for ($i = 0; $i + 1 < count($list); $i += 2) {
            $m[strtoupper((string)$list[$i])] = $list[$i + 1];
        }
        return $m;
    }

    private static function tokToString(mixed $t): string
    {
        if (is_resource($t)) return (string)stream_get_contents($t, -1, 0);
        return (string)$t;
    }

    /** Fingerabdruck aus Date/From/Subject für Nachrichten ohne Message-ID. */
    public static function headerFingerprint(string $hdr): string
    {
        $hdr = preg_replace("/\r?\n[ \t]+/", ' ', $hdr);
        $parts = [];
        foreach (['date', 'from', 'subject'] as $k) {
            $parts[] = preg_match('/^' . $k . ':\s*(.*)$/im', $hdr, $m) ? trim($m[1]) : '';
        }
        return sha1(implode("\n", $parts));
    }

    public static function extractMessageId(string $hdr): string
    {
        $hdr = preg_replace("/\r?\n[ \t]+/", ' ', $hdr);
        if (preg_match('/^Message-ID:\s*(.+)$/im', $hdr, $m)) {
            return strtolower(trim($m[1]));
        }
        return '';
    }

    // ------------------------------------------------------------------ Namen / Quoting

    /** IMAP-Ordnername (modified UTF-7) -> UTF-8 */
    public static function decodeName(string $n): string
    {
        if (!str_contains($n, '&')) return $n;
        $d = @mb_convert_encoding($n, 'UTF-8', 'UTF7-IMAP');
        return $d === false || $d === '' ? $n : $d;
    }

    /** UTF-8 -> IMAP-Ordnername (modified UTF-7) */
    public static function encodeName(string $n): string
    {
        if (preg_match('/^[\x20-\x25\x27-\x7e]*$/', $n)) return $n;
        return mb_convert_encoding($n, 'UTF7-IMAP', 'UTF-8');
    }

    /** Quoted String oder Literal-Teil für Kommandos. */
    private function astring(string $s): string|array
    {
        if ($s !== '' && preg_match('/[\x00-\x1f\x7f-\xff]/', $s)) {
            return ['literal' => $s, 'size' => strlen($s)];
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }
}
