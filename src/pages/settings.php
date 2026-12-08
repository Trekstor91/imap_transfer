<?php
declare(strict_types=1);

$fields = [
    'app_name', 'app_url',
    'smtp_host', 'smtp_port', 'smtp_security', 'smtp_user', 'smtp_pass', 'smtp_from', 'smtp_from_name',
    'google_client_id', 'google_client_secret',
    'ms_client_id', 'ms_client_secret', 'ms_tenant', 'ms_scope',
    'live_step_seconds', 'cron_step_seconds', 'max_message_mb',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? 'save';
    if ($action === 'save') {
        foreach ($fields as $f) {
            if (!array_key_exists($f, $_POST)) continue;
            $val = trim((string)$_POST[$f]);
            // Leere Secret-Felder = unverändert lassen
            if (in_array($f, Settings::SECRET_KEYS, true) && $val === '') {
                if (!empty($_POST[$f . '_clear'])) Settings::set($f, '');
                continue;
            }
            if (in_array($f, ['smtp_port', 'live_step_seconds', 'cron_step_seconds', 'max_message_mb'], true)) {
                $val = (string)max(0, (int)$val);
            }
            if ($f === 'app_url' && $val !== '') $val = rtrim($val, '/') . '/';
            Settings::set($f, $val);
        }
        flash('Einstellungen gespeichert.');
    } elseif ($action === 'testmail') {
        try {
            Mailer::send($user['email'], 'Testnachricht von ' . Settings::get('app_name', 'Mail-Transfer'), "Die SMTP-Einstellungen funktionieren.\n\n" . app_url());
            flash('Testmail an ' . $user['email'] . ' gesendet.');
        } catch (Throwable $e) {
            flash($e->getMessage(), 'err');
        }
    } elseif ($action === 'crontoken') {
        Settings::set('cron_token', bin2hex(random_bytes(20)));
        flash('Neues Cron-Token erzeugt. Bitte den Cronjob anpassen.');
    }
    redirect('settings');
}

$s = fn(string $k) => h(Settings::get($k));
$secretSet = fn(string $k) => Settings::get($k) !== '';
$sel = fn(string $k, string $v) => Settings::get($k) === $v ? ' selected' : '';
$cronUrl = app_url() . 'cron.php?token=' . Settings::get('cron_token');

page_header('Einstellungen', 'settings');
?>
<h1>Einstellungen</h1>

<form method="post">
<?= csrf_field() ?><input type="hidden" name="action" value="save">

<div class="card">
  <h2>Allgemein</h2>
  <div class="grid2">
    <label>Name der Anwendung <input name="app_name" value="<?= $s('app_name') ?>"></label>
    <label>Öffentliche URL (für Links in Mails und OAuth) <input name="app_url" value="<?= $s('app_url') ?>" placeholder="<?= h(detect_base_url()) ?>"></label>
  </div>
</div>

<div class="card">
  <h2>SMTP für Benachrichtigungen</h2>
  <div class="grid3">
    <label>SMTP-Server <input name="smtp_host" value="<?= $s('smtp_host') ?>" placeholder="smtp.example.com"></label>
    <label>Port <input type="number" name="smtp_port" value="<?= $s('smtp_port') ?>"></label>
    <label>Verschlüsselung
      <select name="smtp_security">
        <option value="starttls"<?= $sel('smtp_security', 'starttls') ?>>STARTTLS</option>
        <option value="ssl"<?= $sel('smtp_security', 'ssl') ?>>SSL/TLS</option>
        <option value="none"<?= $sel('smtp_security', 'none') ?>>Keine</option>
      </select>
    </label>
    <label>Benutzername <input name="smtp_user" value="<?= $s('smtp_user') ?>" autocomplete="off"></label>
    <label>Passwort <input type="password" name="smtp_pass" placeholder="<?= $secretSet('smtp_pass') ? '•••••• (gespeichert)' : '' ?>" autocomplete="new-password"></label>
    <span></span>
    <label>Absender-Adresse <input type="email" name="smtp_from" value="<?= $s('smtp_from') ?>" placeholder="noreply@example.com"></label>
    <label>Absender-Name <input name="smtp_from_name" value="<?= $s('smtp_from_name') ?>"></label>
  </div>
</div>

<div class="card">
  <h2>OAuth – Google (Gmail)</h2>
  <p class="small muted">In der Google Cloud Console einen OAuth-Client vom Typ „Webanwendung“ anlegen, die Gmail-API-Berechtigung
    <code>https://mail.google.com/</code> eintragen und diese Weiterleitungs-URI hinterlegen:<br><code><?= h(OAuth::redirectUri()) ?></code></p>
  <div class="grid2">
    <label>Client-ID <input name="google_client_id" value="<?= $s('google_client_id') ?>"></label>
    <label>Client-Secret <input type="password" name="google_client_secret" placeholder="<?= $secretSet('google_client_secret') ? '•••••• (gespeichert)' : '' ?>" autocomplete="new-password"></label>
  </div>
</div>

<div class="card">
  <h2>OAuth – Microsoft (Outlook.com / Hotmail / Microsoft 365)</h2>
  <p class="small muted">In Microsoft Entra eine App-Registrierung (Plattform „Web“) mit dieser Umleitungs-URI anlegen:<br>
    <code><?= h(OAuth::redirectUri()) ?></code><br>
    Für private Konten (Outlook.com) muss die App „Konten in allen Organisationsverzeichnissen und persönliche Microsoft-Konten“ zulassen.
    Delegierte Berechtigung: <code>IMAP.AccessAsUser.All</code>.</p>
  <div class="grid2">
    <label>Anwendungs-(Client-)ID <input name="ms_client_id" value="<?= $s('ms_client_id') ?>"></label>
    <label>Client-Secret <input type="password" name="ms_client_secret" placeholder="<?= $secretSet('ms_client_secret') ? '•••••• (gespeichert)' : '' ?>" autocomplete="new-password"></label>
    <label>Tenant <input name="ms_tenant" value="<?= $s('ms_tenant') ?>" placeholder="common"></label>
    <label>IMAP-Scope <input name="ms_scope" value="<?= $s('ms_scope') ?>"></label>
  </div>
</div>

<div class="card">
  <h2>Ausführung</h2>
  <div class="grid3">
    <label>Live: Sekunden pro Schritt <input type="number" name="live_step_seconds" value="<?= $s('live_step_seconds') ?>" min="5"></label>
    <label>Cron: Sekunden pro Job-Schritt <input type="number" name="cron_step_seconds" value="<?= $s('cron_step_seconds') ?>" min="30"></label>
    <label>Max. Nachrichtengröße (MB, 0 = unbegrenzt) <input type="number" name="max_message_mb" value="<?= $s('max_message_mb') ?>" min="0"></label>
  </div>
  <p class="small muted">Live-Schritte sollten unter dem PHP-Zeitlimit des Hosters bleiben (oft 30 s). Cron-Schritte legen fest, wie lange ein Job bearbeitet wird, bevor der nächste dran ist.</p>
</div>

<p><button class="btn primary">Speichern</button></p>
</form>

<div class="card">
  <h2>Cronjob</h2>
  <p>Beim Hoster einen Cronjob alle 5 Minuten einrichten – entweder als PHP-Aufruf:</p>
  <pre class="code">php <?= h(APP_ROOT) ?>/cron.php</pre>
  <p>oder (falls nur URL-Aufrufe möglich sind):</p>
  <pre class="code"><?= h($cronUrl) ?></pre>
  <form method="post" class="inline-form">
    <?= csrf_field() ?>
    <button class="btn small" name="action" value="crontoken" onclick="return confirm('Neues Token erzeugen? Die alte URL funktioniert dann nicht mehr.')">Neues Cron-Token</button>
  </form>
</div>

<div class="card">
  <h2>SMTP testen</h2>
  <form method="post">
    <?= csrf_field() ?>
    <button class="btn" name="action" value="testmail">Testmail an <?= h($user['email']) ?> senden</button>
  </form>
</div>
<?php page_footer();
