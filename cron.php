<?php
/**
 * Hintergrundverarbeitung. Aufruf alle 5 Minuten per Cronjob:
 *   CLI:  php /pfad/zu/cron.php
 *   URL:  https://ihre-domain/pfad/cron.php?token=<Cron-Token aus den Einstellungen>
 * Ein Dateisperre verhindert, dass sich Läufe überschneiden. Die Laufzeit ist unbegrenzt;
 * bricht der Hoster einen Lauf ab, setzt der nächste Lauf an derselben Stelle fort.
 */
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

$cli = PHP_SAPI === 'cli';
if (!app_config()) {
    exit("Nicht installiert.\n");
}
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    $token = Settings::get('cron_token');
    if ($token === '' || !hash_equals($token, (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit("Zugriff verweigert.\n");
    }
    ignore_user_abort(true);
}

@set_time_limit(0);

$lockFile = APP_ROOT . '/storage/cron.lock';
$fh = fopen($lockFile, 'c');
if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
    exit("Ein anderer Cron-Lauf ist noch aktiv.\n");
}

$owner = 'cron-' . getmypid() . '-' . bin2hex(random_bytes(3));
$budget = max(30, (int)Settings::get('cron_step_seconds', '300'));

// Live-Jobs, deren Browser-Tab seit 15 Minuten nicht mehr aktiv ist, in den Hintergrund übernehmen
$stale = Db::all("SELECT id FROM {jobs} WHERE mode = 'live' AND status IN ('pending','running') AND updated_at < ?", [time() - 900]);
foreach ($stale as $s) {
    Db::update('jobs', ['mode' => 'background'], 'id = ?', [$s['id']]);
    Transfer::log((int)$s['id'], 'info', 'Live-Ansicht war 15 Minuten inaktiv – Job läuft im Hintergrund weiter.');
}

// Aufräumen
Db::q('DELETE FROM {login_attempts} WHERE ts < ?', [time() - 86400]);

$processed = 0;
while (true) {
    $jobs = Db::all(
        "SELECT id FROM {jobs} WHERE mode = 'background' AND status IN ('pending','running') AND lock_until < ? ORDER BY id",
        [time()]
    );
    if (!$jobs) break;
    $progress = false;
    foreach ($jobs as $j) {
        $before = Db::one('SELECT done_msgs + skipped_msgs + error_msgs AS n, status, fail_count FROM {jobs} WHERE id = ?', [$j['id']]);
        $p = Transfer::step((int)$j['id'], $budget, $owner);
        $processed++;
        echo date('H:i:s') . " Job #{$j['id']}: {$p['status']} {$p['percent']}%\n";
        $after = Db::one('SELECT done_msgs + skipped_msgs + error_msgs AS n, status, fail_count FROM {jobs} WHERE id = ?', [$j['id']]);
        if ($after && ($after['n'] != $before['n'] || $after['status'] !== $before['status'])) {
            $progress = true;
        }
    }
    // Kein Fortschritt (z.B. Server nicht erreichbar) -> bis zum nächsten Cron-Lauf warten
    if (!$progress) break;
}

flock($fh, LOCK_UN);
fclose($fh);
echo "Fertig ($processed Schritte).\n";
