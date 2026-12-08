<?php
declare(strict_types=1);

/** Browser-Installer: läuft nur, solange config/config.php nicht existiert. */

$errors = [];
$configText = null;
$v = [
    'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => '', 'db_user' => '', 'db_pass' => '', 'db_prefix' => 'mt_',
    'admin_name' => '', 'admin_email' => '', 'admin_pass' => '', 'admin_pass2' => '',
];

$checks = [
    'PHP 8.1 oder neuer' => version_compare(PHP_VERSION, '8.1.0', '>='),
    'PDO MySQL' => extension_loaded('pdo_mysql'),
    'OpenSSL' => extension_loaded('openssl'),
    'mbstring' => extension_loaded('mbstring'),
    'Ordner config/ beschreibbar' => is_writable(APP_ROOT . '/config'),
    'Ordner storage/ beschreibbar' => is_writable(APP_ROOT . '/storage'),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($v as $k => $_) {
        $v[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $v['db_pass'] = (string)($_POST['db_pass'] ?? '');
    $v['admin_pass'] = (string)($_POST['admin_pass'] ?? '');
    $v['admin_pass2'] = (string)($_POST['admin_pass2'] ?? '');

    if (!preg_match('/^[a-z0-9_]{0,20}$/i', $v['db_prefix'])) $errors[] = 'Tabellen-Präfix: nur Buchstaben, Ziffern und _.';
    if ($v['db_name'] === '' || $v['db_user'] === '') $errors[] = 'Datenbankname und -benutzer sind erforderlich.';
    if (!valid_email($v['admin_email'])) $errors[] = 'Bitte eine gültige Admin-E-Mail-Adresse angeben.';
    if (strlen($v['admin_pass']) < 10) $errors[] = 'Das Admin-Passwort muss mindestens 10 Zeichen haben.';
    if ($v['admin_pass'] !== $v['admin_pass2']) $errors[] = 'Die Passwörter stimmen nicht überein.';
    if (in_array(false, [$checks['PHP 8.1 oder neuer'], $checks['PDO MySQL'], $checks['OpenSSL'], $checks['mbstring']], true)) {
        $errors[] = 'Systemvoraussetzungen nicht erfüllt (siehe oben).';
    }

    if (!$errors) {
        $db = ['host' => $v['db_host'], 'port' => (int)$v['db_port'], 'name' => $v['db_name'], 'user' => $v['db_user'], 'pass' => $v['db_pass'], 'prefix' => $v['db_prefix']];
        try {
            $pdo = Db::connectWith($db);
            Schema::install($pdo, $db['prefix']);
            $p = $db['prefix'];
            $exists = (int)$pdo->query("SELECT COUNT(*) FROM {$p}users")->fetchColumn();
            if ($exists === 0) {
                $st = $pdo->prepare("INSERT INTO {$p}users (email, name, password_hash, created_at) VALUES (?,?,?,?)");
                $st->execute([mb_strtolower($v['admin_email']), $v['admin_name'], password_hash($v['admin_pass'], PASSWORD_DEFAULT), time()]);
            }
            $st = $pdo->prepare("INSERT INTO {$p}settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)");
            $st->execute(['app_url', detect_base_url()]);
            $st->execute(['cron_token', bin2hex(random_bytes(20))]);

            $config = [
                'db' => $db,
                'app_key' => base64_encode(random_bytes(32)),
                'timezone' => 'Europe/Berlin',
            ];
            $configText = "<?php\n// Automatisch erzeugt vom Installer am " . date('d.m.Y H:i') . "\n// app_key NICHT ändern – sonst sind gespeicherte Secrets nicht mehr lesbar.\nreturn " . var_export($config, true) . ";\n";
            if (@file_put_contents(CONFIG_FILE, $configText) !== false) {
                @chmod(CONFIG_FILE, 0640);
                flash('Installation abgeschlossen. Bitte anmelden.');
                redirect('login');
            }
            // Konfiguration konnte nicht geschrieben werden -> zum manuellen Hochladen anzeigen
        } catch (Throwable $e) {
            $errors[] = 'Datenbankfehler: ' . $e->getMessage();
        }
    }
}

page_header('Installation');
?>
<h1>Installation</h1>
<div class="card">
  <h2>Systemprüfung</h2>
  <ul class="checks">
    <?php foreach ($checks as $label => $ok): ?>
      <li class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? '✔' : '✖' ?> <?= h($label) ?></li>
    <?php endforeach; ?>
  </ul>
</div>

<?php if ($configText !== null): ?>
  <div class="alert warn">
    Die Datenbank wurde eingerichtet, aber <code>config/config.php</code> konnte nicht geschrieben werden.
    Bitte den folgenden Inhalt als <code>config/config.php</code> hochladen und danach die Seite neu laden.
  </div>
  <textarea class="code" rows="18" readonly><?= h($configText) ?></textarea>
<?php else: ?>
  <?php foreach ($errors as $e): ?><div class="alert err"><?= h($e) ?></div><?php endforeach; ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <h2>Datenbank (MySQL / MariaDB)</h2>
    <div class="grid2">
      <label>Server <input name="db_host" value="<?= h($v['db_host']) ?>" required></label>
      <label>Port <input name="db_port" value="<?= h($v['db_port']) ?>" required></label>
      <label>Datenbankname <input name="db_name" value="<?= h($v['db_name']) ?>" required></label>
      <label>Tabellen-Präfix <input name="db_prefix" value="<?= h($v['db_prefix']) ?>"></label>
      <label>Benutzer <input name="db_user" value="<?= h($v['db_user']) ?>" required autocomplete="off"></label>
      <label>Passwort <input type="password" name="db_pass" autocomplete="new-password"></label>
    </div>
    <h2>Erster Administrator</h2>
    <div class="grid2">
      <label>Name <input name="admin_name" value="<?= h($v['admin_name']) ?>"></label>
      <label>E-Mail <input type="email" name="admin_email" value="<?= h($v['admin_email']) ?>" required></label>
      <label>Passwort (min. 10 Zeichen) <input type="password" name="admin_pass" required minlength="10" autocomplete="new-password"></label>
      <label>Passwort wiederholen <input type="password" name="admin_pass2" required minlength="10" autocomplete="new-password"></label>
    </div>
    <p><button class="btn primary">Installieren</button></p>
  </form>
<?php endif; ?>
<?php page_footer();
