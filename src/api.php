<?php
declare(strict_types=1);

/** JSON-API für die Oberfläche. Alle Aufrufe erfordern Login + CSRF-Header. */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['error' => 'POST erwartet'], 405);
}
csrf_check();
$in = json_input();

/** Zugangsdaten aus dem Formular (+ OAuth-Session) zusammenbauen und prüfen. */
function cred_from_input(array $c, string $side): array
{
    $host = trim((string)($c['host'] ?? ''));
    $port = (int)($c['port'] ?? 993);
    $sec = in_array($c['security'] ?? '', ['ssl', 'starttls', 'none'], true) ? $c['security'] : 'ssl';
    if ($host === '' || !preg_match('/^[a-z0-9.\-]+$/i', $host)) {
        throw new InvalidArgumentException('Bitte einen gültigen IMAP-Server angeben.');
    }
    if ($port < 1 || $port > 65535) {
        throw new InvalidArgumentException('Ungültiger Port.');
    }
    $cred = ['host' => $host, 'port' => $port, 'security' => $sec, 'user' => trim((string)($c['user'] ?? ''))];
    if (($c['auth'] ?? 'password') === 'oauth') {
        $o = $_SESSION['oauth'][$side] ?? null;
        if (!$o) {
            throw new InvalidArgumentException('Bitte zuerst mit dem Anbieter anmelden (' . ($side === 'src' ? 'Von' : 'Nach') . ').');
        }
        $cred['auth'] = 'oauth';
        $cred['oauth'] = $o;
        if ($cred['user'] === '') $cred['user'] = $o['email'];
    } else {
        $cred['auth'] = 'password';
        $cred['pass'] = (string)($c['pass'] ?? '');
        if ($cred['pass'] === '') {
            throw new InvalidArgumentException('Bitte ein Passwort angeben (' . ($side === 'src' ? 'Von' : 'Nach') . ').');
        }
    }
    if ($cred['user'] === '') {
        throw new InvalidArgumentException('Bitte E-Mail-Adresse / Benutzername angeben (' . ($side === 'src' ? 'Von' : 'Nach') . ').');
    }
    return $cred;
}

/** Nach Token-Erneuerung die OAuth-Daten in der Session aktualisieren. */
function store_oauth(array $cred, string $side): void
{
    if (($cred['auth'] ?? '') === 'oauth') {
        $_SESSION['oauth'][$side] = $cred['oauth'];
    }
}

function job_or_404(int $id): array
{
    $j = Db::one('SELECT id, status, mode FROM {jobs} WHERE id = ?', [$id]);
    if (!$j) json_out(['error' => 'Job nicht gefunden'], 404);
    return $j;
}

// Sitzung nicht während langer Aufrufe blockieren
$action = substr($route, 4);

try {
    switch ($action) {
        case 'check':
            $side = ($in['side'] ?? '') === 'dst' ? 'dst' : 'src';
            $cred = cred_from_input((array)($in['cred'] ?? []), $side);
            $t0 = microtime(true);
            $c = Transfer::connect($cred);
            store_oauth($cred, $side);
            session_write_close();
            $folders = $c->listFolders();
            $caps = $c->caps();
            $c->logout();
            json_out([
                'ok' => true,
                'message' => sprintf('Verbindung erfolgreich (%d Ordner, %.1f s)', count($folders), microtime(true) - $t0),
                'user' => $cred['user'],
                'caps' => $caps,
            ]);

        case 'folders':
            $src = cred_from_input((array)($in['src'] ?? []), 'src');
            $dst = cred_from_input((array)($in['dst'] ?? []), 'dst');
            $s = Transfer::connect($src);
            $d = Transfer::connect($dst);
            store_oauth($src, 'src');
            store_oauth($dst, 'dst');
            session_write_close();
            [$sp] = $s->personalNamespace();
            [$dp] = $d->personalNamespace();
            $res = FolderMap::build($s->listFolders(), $sp, $d->listFolders(), $dp);
            // Nachrichtenanzahl je Quellordner
            foreach ($res['folders'] as &$f) {
                $f['count'] = null;
                if ($f['selectable']) {
                    try {
                        $f['count'] = (int)($s->status($f['name'], 'MESSAGES')['MESSAGES'] ?? 0);
                    } catch (ImapCommandException) {
                    }
                }
            }
            unset($f);
            $s->logout();
            $d->logout();
            json_out(['ok' => true] + $res);

        case 'create':
            $src = cred_from_input((array)($in['src'] ?? []), 'src');
            $dst = cred_from_input((array)($in['dst'] ?? []), 'dst');
            $folders = [];
            foreach ((array)($in['folders'] ?? []) as $f) {
                $name = (string)($f['name'] ?? '');
                $target = trim((string)($f['target'] ?? ''), " /");
                if ($name === '' || $target === '') continue;
                $folders[] = ['name' => $name, 'path' => (string)($f['path'] ?? $name), 'target' => $target];
            }
            if (!$folders) {
                throw new InvalidArgumentException('Bitte mindestens einen Ordner auswählen.');
            }
            $notify = trim((string)($in['notify'] ?? ''));
            if ($notify !== '' && !valid_email($notify)) {
                throw new InvalidArgumentException('Ungültige E-Mail-Adresse für die Benachrichtigung.');
            }
            if ($src['host'] === $dst['host'] && mb_strtolower($src['user']) === mb_strtolower($dst['user'])) {
                throw new InvalidArgumentException('Quelle und Ziel sind dasselbe Postfach.');
            }
            $mode = ($in['mode'] ?? '') === 'background' ? 'background' : 'live';
            $id = Transfer::create((int)$user['id'], $src, $dst, $folders, $notify, $mode);
            unset($_SESSION['oauth']);
            json_out(['ok' => true, 'id' => $id]);

        case 'step':
            $id = (int)($in['id'] ?? 0);
            job_or_404($id);
            session_write_close();
            $budget = max(5, (int)Settings::get('live_step_seconds', '20'));
            @set_time_limit($budget + 60);
            ignore_user_abort(true);
            json_out(Transfer::step($id, $budget, 'live-' . bin2hex(random_bytes(4))));

        case 'status':
            $id = (int)($in['id'] ?? 0);
            job_or_404($id);
            session_write_close();
            json_out(Transfer::progress($id));

        case 'mode':
            $id = (int)($in['id'] ?? 0);
            job_or_404($id);
            $mode = ($in['mode'] ?? '') === 'live' ? 'live' : 'background';
            Db::update('jobs', ['mode' => $mode, 'updated_at' => time()], 'id = ?', [$id]);
            Transfer::log($id, 'info', $mode === 'live' ? 'Wechsel zur Live-Ausführung.' : 'Job in den Hintergrund verschoben.');
            json_out(['ok' => true]);

        case 'cancel':
            $id = (int)($in['id'] ?? 0);
            job_or_404($id);
            Transfer::cancel($id);
            json_out(['ok' => true]);

        case 'oauth-clear':
            $side = ($in['side'] ?? '') === 'dst' ? 'dst' : 'src';
            unset($_SESSION['oauth'][$side]);
            json_out(['ok' => true]);

        default:
            json_out(['error' => 'Unbekannte Aktion'], 404);
    }
} catch (InvalidArgumentException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 422);
} catch (ImapException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 200);
} catch (Throwable $e) {
    json_out(['ok' => false, 'error' => 'Fehler: ' . $e->getMessage()], 500);
}
