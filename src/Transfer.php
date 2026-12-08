<?php
declare(strict_types=1);

/**
 * Transfer-Engine. Ein Job wird in "Schritten" mit Zeitbudget abgearbeitet –
 * live vom Browser angestoßen oder im Hintergrund vom Cronjob. Der Fortschritt
 * wird nach jeder Nachricht gespeichert, ein Abbruch ist jederzeit fortsetzbar.
 */
final class Transfer
{
    private const KEEP_FLAGS = ['\\Seen', '\\Answered', '\\Flagged', '\\Draft'];
    private const MAX_FAILS = 5;
    private const LOCK_TTL = 120;

    private array $job;
    private ?ImapClient $src = null;
    private ?ImapClient $dst = null;
    private array $srcCred;
    private array $dstCred;
    private int $lastLockRefresh = 0;
    private bool $cancelled = false;

    // ================================================================== Verbindungen

    /** Baut eine Verbindung inkl. Anmeldung auf. Bei OAuth wird $cred ggf. aktualisiert. */
    public static function connect(array &$cred): ImapClient
    {
        $c = new ImapClient($cred['host'], (int)$cred['port'], $cred['security']);
        $c->connect();
        if (($cred['auth'] ?? 'password') === 'oauth') {
            $c->loginXoauth2($cred['user'], OAuth::accessToken($cred['oauth']));
        } else {
            $c->login($cred['user'], $cred['pass']);
        }
        return $c;
    }

    // ================================================================== Job anlegen

    public static function create(int $userId, array $srcCred, array $dstCred, array $folders, string $notify, string $mode): int
    {
        $id = Db::insert('jobs', [
            'user_id' => $userId,
            'status' => 'pending',
            'mode' => $mode === 'background' ? 'background' : 'live',
            'src_label' => $srcCred['user'] . ' @ ' . $srcCred['host'],
            'dst_label' => $dstCred['user'] . ' @ ' . $dstCred['host'],
            'src_cred' => Crypto::encryptJson($srcCred),
            'dst_cred' => Crypto::encryptJson($dstCred),
            'notify_email' => $notify,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        foreach (array_values($folders) as $i => $f) {
            Db::insert('job_folders', [
                'job_id' => $id,
                'pos' => $i,
                'src_name' => $f['name'],
                'dst_name' => $f['target'],
                'display_name' => $f['path'] . ' → ' . $f['target'],
            ]);
        }
        self::log($id, 'info', 'Job angelegt mit ' . count($folders) . ' Ordner(n), Modus: ' . ($mode === 'background' ? 'Hintergrund' : 'Live'));
        return $id;
    }

    // ================================================================== Schritt

    /**
     * Arbeitet einen Job für maximal $budget Sekunden ab (0 = unbegrenzt).
     * Gibt den aktuellen Fortschritt zurück.
     */
    public static function step(int $jobId, int $budget, string $owner): array
    {
        if (!self::acquireLock($jobId, $owner)) {
            return self::progress($jobId) + ['busy' => true];
        }
        try {
            $job = Db::one('SELECT * FROM {jobs} WHERE id = ?', [$jobId]);
            // Nach einem Fehler mit wachsender Pause erneut versuchen (30 s, 60 s, …)
            $retryAt = $job ? (int)$job['updated_at'] + 30 * (int)$job['fail_count'] : 0;
            if ($job && (int)$job['fail_count'] > 0 && time() < $retryAt) {
                return self::progress($jobId) + ['busy' => true, 'retry_in' => $retryAt - time()];
            }
            if ($job && in_array($job['status'], ['pending', 'running'], true)) {
                $t = new self();
                $t->job = $job;
                $t->run($budget > 0 ? time() + $budget : PHP_INT_MAX);
            }
        } finally {
            Db::q('UPDATE {jobs} SET lock_until = 0, lock_owner = \'\' WHERE id = ? AND lock_owner = ?', [$jobId, $owner]);
        }
        return self::progress($jobId);
    }

    private static function acquireLock(int $jobId, string $owner): bool
    {
        $n = Db::q(
            'UPDATE {jobs} SET lock_until = ?, lock_owner = ? WHERE id = ? AND lock_until < ? AND status IN (\'pending\',\'running\')',
            [time() + self::LOCK_TTL, $owner, $jobId, time()]
        )->rowCount();
        return $n === 1;
    }

    private function refreshLock(): void
    {
        if (time() - $this->lastLockRefresh < 15) return;
        $this->lastLockRefresh = time();
        Db::q('UPDATE {jobs} SET lock_until = ?, updated_at = ? WHERE id = ?', [time() + self::LOCK_TTL, time(), $this->job['id']]);
        $status = Db::val('SELECT status FROM {jobs} WHERE id = ?', [$this->job['id']]);
        if ($status === 'cancelled') {
            $this->cancelled = true;
        }
    }

    private function run(int $deadline): void
    {
        $id = (int)$this->job['id'];
        $src = Crypto::decryptJson($this->job['src_cred']);
        $dst = Crypto::decryptJson($this->job['dst_cred']);
        if (!$src || !$dst) {
            self::finish($id, 'failed', 'Zugangsdaten fehlen oder können nicht entschlüsselt werden.');
            return;
        }
        $this->srcCred = $src;
        $this->dstCred = $dst;
        $srcBefore = $this->job['src_cred'];

        try {
            $this->src = self::connect($this->srcCred);
            $this->dst = self::connect($this->dstCred);
            $this->saveCredsIfChanged();

            if ($this->job['status'] === 'pending') {
                $this->prepare();
            }

            $dstDelim = $this->dst->delimiter();
            [$dstPrefix] = $this->dst->personalNamespace();

            $folders = Db::all('SELECT * FROM {job_folders} WHERE job_id = ? AND status <> \'done\' ORDER BY pos', [$id]);
            foreach ($folders as $f) {
                if ($this->cancelled) break;
                if (!$this->processFolder($f, $deadline, $dstDelim, $dstPrefix)) {
                    break; // Zeitbudget erschöpft
                }
            }
            Db::q('UPDATE {jobs} SET fail_count = 0 WHERE id = ?', [$id]);

            if ($this->cancelled) {
                self::log($id, 'warn', 'Job wurde abgebrochen.');
            } elseif ((int)Db::val('SELECT COUNT(*) FROM {job_folders} WHERE job_id = ? AND status <> \'done\'', [$id]) === 0) {
                self::finish($id, 'done', 'Transfer abgeschlossen.');
            }
        } catch (Throwable $e) {
            $fails = (int)$this->job['fail_count'] + 1;
            Db::q('UPDATE {jobs} SET fail_count = ?, message = ?, updated_at = ? WHERE id = ?', [$fails, $e->getMessage(), time(), $id]);
            self::log($id, 'error', $e->getMessage() . ($fails < self::MAX_FAILS ? " (Versuch $fails/" . self::MAX_FAILS . ', wird wiederholt)' : ''));
            if ($fails >= self::MAX_FAILS || $this->job['status'] === 'pending') {
                self::finish($id, 'failed', $e->getMessage());
            }
        } finally {
            $this->src?->logout();
            $this->dst?->logout();
        }
    }

    private function saveCredsIfChanged(): void
    {
        $upd = [];
        if (($this->srcCred['auth'] ?? '') === 'oauth') $upd['src_cred'] = Crypto::encryptJson($this->srcCred);
        if (($this->dstCred['auth'] ?? '') === 'oauth') $upd['dst_cred'] = Crypto::encryptJson($this->dstCred);
        if ($upd) Db::update('jobs', $upd, 'id = ?', [$this->job['id']]);
    }

    /** Erster Schritt: Nachrichtenanzahl je Ordner ermitteln. */
    private function prepare(): void
    {
        $id = (int)$this->job['id'];
        $total = 0;
        foreach (Db::all('SELECT * FROM {job_folders} WHERE job_id = ? ORDER BY pos', [$id]) as $f) {
            try {
                $st = $this->src->status($f['src_name'], 'MESSAGES');
                $n = (int)($st['MESSAGES'] ?? 0);
            } catch (ImapCommandException $e) {
                $n = 0;
                self::log($id, 'warn', $e->getMessage());
            }
            Db::update('job_folders', ['total' => $n], 'id = ?', [$f['id']]);
            $total += $n;
        }
        Db::update('jobs', ['status' => 'running', 'total_msgs' => $total, 'started_at' => time(), 'updated_at' => time()], 'id = ?', [$id]);
        $this->job['status'] = 'running';
        self::log($id, 'info', "Verbunden. $total Nachricht(en) in den gewählten Ordnern.");
    }

    /** @return bool true = Ordner fertig, false = Zeitbudget erschöpft/abgebrochen */
    private function processFolder(array $f, int $deadline, string $dstDelim, string $dstPrefix): bool
    {
        $jobId = (int)$this->job['id'];
        $fid = (int)$f['id'];
        $srcName = $f['src_name'];
        $dstName = FolderMap::rawName($f['dst_name'], $dstDelim, $dstPrefix);
        Db::update('jobs', ['current_folder' => $f['display_name'], 'updated_at' => time()], 'id = ?', [$jobId]);

        try {
            $info = $this->src->select($srcName, true);
        } catch (ImapCommandException $e) {
            self::log($jobId, 'error', $e->getMessage() . ' – Ordner übersprungen.');
            Db::update('job_folders', ['status' => 'done'], 'id = ?', [$fid]);
            return true;
        }

        $lastUid = (int)$f['last_uid'];
        if ((int)$f['uidvalidity'] !== 0 && (int)$f['uidvalidity'] !== $info['uidvalidity']) {
            self::log($jobId, 'warn', 'UIDVALIDITY im Quellordner hat sich geändert – Ordner wird erneut abgeglichen (Duplikate werden übersprungen).');
            $lastUid = 0;
        }
        Db::update('job_folders', ['uidvalidity' => $info['uidvalidity'], 'status' => 'running', 'last_uid' => $lastUid], 'id = ?', [$fid]);

        // Zielordner anlegen und vorhandene Nachrichten für die Duplikatprüfung einlesen
        if (!(int)$f['dst_scanned']) {
            $this->ensureDstFolder($dstName, $dstDelim);
            $this->scanDst($fid, $dstName);
            Db::update('job_folders', ['dst_scanned' => 1], 'id = ?', [$fid]);
        }
        $seen = [];
        foreach (Db::q('SELECT hash FROM {job_seen} WHERE folder_id = ?', [$fid]) as $r) {
            $seen[$r['hash']] = true;
        }

        $uids = $this->src->uidsAfter($lastUid);
        // Gesamtzahl an tatsächlichen Stand anpassen (Ordner kann sich geändert haben)
        $newTotal = (int)$f['done'] + (int)$f['skipped'] + (int)$f['errors'] + count($uids);
        if ($newTotal !== (int)$f['total']) {
            Db::q('UPDATE {jobs} SET total_msgs = GREATEST(0, CAST(total_msgs AS SIGNED) + ?) WHERE id = ?', [$newTotal - (int)$f['total'], $jobId]);
            Db::update('job_folders', ['total' => $newTotal], 'id = ?', [$fid]);
        }

        $maxBytes = (int)Settings::get('max_message_mb', '100') * 1048576;
        foreach (array_chunk($uids, 100) as $chunk) {
            $metas = [];
            $this->src->fetchMeta(implode(',', $chunk), function (array $m) use (&$metas) {
                $metas[$m['uid']] = $m;
            });
            foreach ($chunk as $uid) {
                if ($this->cancelled) return false;
                if (time() >= $deadline) {
                    return false;
                }
                $this->refreshLock();
                $m = $metas[$uid] ?? null;
                $res = 'skipped';
                if ($m !== null) {
                    $hash = self::hashKey($m);
                    if (isset($seen[$hash])) {
                        $res = 'skipped';
                    } elseif ($maxBytes > 0 && $m['size'] > $maxBytes) {
                        $res = 'error';
                        self::log($jobId, 'warn', sprintf('Nachricht UID %d übersprungen: %s überschreitet das Limit.', $uid, fmt_bytes($m['size'])));
                    } else {
                        try {
                            $body = $this->src->fetchBody($uid);
                            if ($body === null) {
                                $res = 'skipped';
                            } else {
                                $norm = array_map(fn($x) => '\\' . ucfirst(strtolower(ltrim($x, '\\'))), $m['flags']);
                                $flags = array_values(array_intersect($norm, self::KEEP_FLAGS));
                                try {
                                    $this->dst->append($dstName, $body, $flags, $m['date']);
                                } finally {
                                    fclose($body);
                                }
                                $seen[$hash] = true;
                                Db::q('INSERT IGNORE INTO {job_seen} (folder_id, hash) VALUES (?, ?)', [$fid, $hash]);
                                $res = 'done';
                            }
                        } catch (ImapCommandException $e) {
                            $res = 'error';
                            self::log($jobId, 'warn', "UID $uid: " . $e->getMessage());
                        }
                    }
                }
                $this->count($fid, $uid, $res, $res === 'done' ? (int)$m['size'] : 0);
            }
        }
        Db::update('job_folders', ['status' => 'done'], 'id = ?', [$fid]);
        $fr = Db::one('SELECT * FROM {job_folders} WHERE id = ?', [$fid]);
        self::log($jobId, 'info', sprintf('Ordner fertig: %s (%d kopiert, %d übersprungen, %d Fehler)', $f['display_name'], $fr['done'], $fr['skipped'], $fr['errors']));
        return true;
    }

    private function count(int $fid, int $uid, string $res, int $bytes): void
    {
        $col = ['done' => 'done', 'skipped' => 'skipped', 'error' => 'errors'][$res];
        $jcol = ['done' => 'done_msgs', 'skipped' => 'skipped_msgs', 'error' => 'error_msgs'][$res];
        Db::q("UPDATE {job_folders} SET `$col` = `$col` + 1, last_uid = GREATEST(last_uid, ?) WHERE id = ?", [$uid, $fid]);
        Db::q("UPDATE {jobs} SET `$jcol` = `$jcol` + 1, done_bytes = done_bytes + ?, updated_at = ? WHERE id = ?", [$bytes, time(), $this->job['id']]);
    }

    private static function hashKey(array $m): string
    {
        $key = $m['msgid'] !== '' ? 'm:' . $m['msgid'] : 'd:' . $m['date'] . '|' . $m['size'] . '|' . $m['fp'];
        return sha1($key, true);
    }

    private function ensureDstFolder(string $name, string $delim): void
    {
        if (strtoupper($name) === 'INBOX') return;
        $existing = array_column($this->dst->listFolders(), 'name');
        if (in_array($name, $existing, true)) return;
        // Übergeordnete Ordner zuerst anlegen
        $parts = $delim !== '' ? explode($delim, $name) : [$name];
        $path = '';
        foreach ($parts as $i => $p) {
            $path = $i === 0 ? $p : $path . $delim . $p;
            if (in_array($path, $existing, true) || strtoupper($path) === 'INBOX') continue;
            $ok = $this->dst->create($path);
            if (!$ok && $path === $name) {
                throw new ImapCommandException('Zielordner konnte nicht angelegt werden: ' . ImapClient::decodeName($name));
            }
            $existing[] = $path;
        }
        self::log((int)$this->job['id'], 'info', 'Zielordner angelegt: ' . ImapClient::decodeName($name));
    }

    private function scanDst(int $fid, string $dstName): void
    {
        $info = $this->dst->select($dstName, true);
        if ($info['exists'] === 0) return;
        $batch = [];
        $flush = function () use (&$batch, $fid) {
            if (!$batch) return;
            $sql = 'INSERT IGNORE INTO {job_seen} (folder_id, hash) VALUES ' . implode(',', array_fill(0, count($batch), '(?,?)'));
            $params = [];
            foreach ($batch as $h) {
                $params[] = $fid;
                $params[] = $h;
            }
            Db::q($sql, $params);
            $batch = [];
        };
        $this->dst->fetchMeta('1:*', function (array $m) use (&$batch, $flush) {
            $batch[] = self::hashKey($m);
            if (count($batch) >= 500) $flush();
            $this->refreshLock();
        });
        $flush();
        self::log((int)$this->job['id'], 'info', 'Zielordner enthält bereits ' . $info['exists'] . ' Nachricht(en) – Duplikate werden übersprungen.');
    }

    // ================================================================== Abschluss

    public static function finish(int $id, string $status, string $message): void
    {
        Db::q(
            'UPDATE {jobs} SET status = ?, message = ?, finished_at = ?, updated_at = ?, src_cred = NULL, dst_cred = NULL, current_folder = \'\' WHERE id = ?',
            [$status, $message, time(), time(), $id]
        );
        Db::q('DELETE s FROM {job_seen} s JOIN {job_folders} f ON f.id = s.folder_id WHERE f.job_id = ?', [$id]);
        self::log($id, $status === 'done' ? 'info' : 'error', $message . ' Zugangsdaten wurden gelöscht.');
        self::notify($id);
    }

    public static function cancel(int $id): void
    {
        $job = Db::one('SELECT status FROM {jobs} WHERE id = ?', [$id]);
        if ($job && in_array($job['status'], ['pending', 'running'], true)) {
            self::finish($id, 'cancelled', 'Job wurde vom Benutzer abgebrochen.');
        }
    }

    private static function notify(int $id): void
    {
        $j = Db::one('SELECT * FROM {jobs} WHERE id = ?', [$id]);
        if (!$j || $j['notify_email'] === '' || !Mailer::configured()) return;
        $label = ['done' => 'abgeschlossen', 'failed' => 'fehlgeschlagen', 'cancelled' => 'abgebrochen'][$j['status']] ?? $j['status'];
        $lines = [
            "Der E-Mail-Transfer #{$j['id']} ist $label.",
            '',
            'Von:  ' . $j['src_label'],
            'Nach: ' . $j['dst_label'],
            '',
            'Kopiert:       ' . $j['done_msgs'] . ' Nachricht(en), ' . fmt_bytes((int)$j['done_bytes']),
            'Übersprungen:  ' . $j['skipped_msgs'] . ' (bereits vorhanden)',
            'Fehler:        ' . $j['error_msgs'],
            'Dauer:         ' . fmt_duration(max(0, (int)$j['finished_at'] - (int)($j['started_at'] ?: $j['created_at']))),
            '',
            'Meldung: ' . $j['message'],
            '',
            'Ordner:',
        ];
        foreach (Db::all('SELECT * FROM {job_folders} WHERE job_id = ? ORDER BY pos', [$id]) as $f) {
            $lines[] = sprintf('  %s: %d kopiert, %d übersprungen, %d Fehler', $f['display_name'], $f['done'], $f['skipped'], $f['errors']);
        }
        $lines[] = '';
        $lines[] = 'Details: ' . app_url() . 'index.php?r=job&id=' . $j['id'];
        try {
            Mailer::send($j['notify_email'], Settings::get('app_name', 'Mail-Transfer') . ": Transfer #{$j['id']} $label", implode("\n", $lines));
            self::log($id, 'info', 'Benachrichtigung gesendet an ' . $j['notify_email']);
        } catch (Throwable $e) {
            self::log($id, 'warn', 'Benachrichtigung konnte nicht gesendet werden: ' . $e->getMessage());
        }
    }

    // ================================================================== Status

    public static function log(int $jobId, string $level, string $msg): void
    {
        Db::insert('job_log', ['job_id' => $jobId, 'ts' => time(), 'level' => $level, 'msg' => mb_substr($msg, 0, 2000)]);
    }

    public static function progress(int $id): array
    {
        $j = Db::one('SELECT * FROM {jobs} WHERE id = ?', [$id]);
        if (!$j) return ['error' => 'Job nicht gefunden'];
        $processed = (int)$j['done_msgs'] + (int)$j['skipped_msgs'] + (int)$j['error_msgs'];
        $total = (int)$j['total_msgs'];
        $pct = $j['status'] === 'done' ? 100 : ($total > 0 ? min(100, floor($processed / $total * 1000) / 10) : 0);
        $elapsed = $j['started_at'] ? (($j['finished_at'] ?: time()) - (int)$j['started_at']) : 0;
        $eta = ($processed > 0 && $total > $processed && in_array($j['status'], ['running'], true))
            ? (int)round($elapsed / $processed * ($total - $processed)) : null;
        $folders = array_map(fn($f) => [
            'name' => $f['display_name'],
            'status' => $f['status'],
            'total' => (int)$f['total'],
            'done' => (int)$f['done'],
            'skipped' => (int)$f['skipped'],
            'errors' => (int)$f['errors'],
        ], Db::all('SELECT * FROM {job_folders} WHERE job_id = ? ORDER BY pos', [$id]));
        $log = array_reverse(Db::all('SELECT ts, level, msg FROM {job_log} WHERE job_id = ? ORDER BY id DESC LIMIT 30', [$id]));
        foreach ($log as &$l) $l['time'] = date('H:i:s', (int)$l['ts']);
        return [
            'id' => (int)$j['id'],
            'status' => $j['status'],
            'mode' => $j['mode'],
            'total' => $total,
            'processed' => $processed,
            'done' => (int)$j['done_msgs'],
            'skipped' => (int)$j['skipped_msgs'],
            'errors' => (int)$j['error_msgs'],
            'bytes' => fmt_bytes((int)$j['done_bytes']),
            'percent' => $pct,
            'current' => $j['current_folder'],
            'message' => (string)$j['message'],
            'elapsed' => fmt_duration($elapsed),
            'eta' => $eta !== null ? fmt_duration($eta) : null,
            'folders' => $folders,
            'log' => $log,
        ];
    }
}
