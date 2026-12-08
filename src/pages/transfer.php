<?php
declare(strict_types=1);

$providers = array_map(fn($p) => [
    'id' => (int)$p['id'],
    'name' => $p['name'],
    'host' => $p['host'],
    'port' => (int)$p['port'],
    'security' => $p['security'],
    'oauth' => $p['oauth'] !== '' && OAuth::configured($p['oauth']) ? $p['oauth'] : '',
    'oauth_name' => $p['oauth'] === 'google' ? 'Google' : ($p['oauth'] === 'microsoft' ? 'Microsoft' : ''),
    'domains' => array_values(array_filter(array_map('trim', explode(',', $p['domains'])))),
    'hint' => $p['hint'],
], Providers::all());

page_header('Neuer Transfer', 'transfer');

function side_form(string $side, string $title): void
{
    ?>
  <section class="card mside" data-side="<?= $side ?>">
    <h2><?= h($title) ?></h2>
    <label>Anbieter
      <select class="f-provider">
        <option value="">Eigener Server …</option>
      </select>
    </label>
    <p class="hint f-hint"></p>
    <label>E-Mail-Adresse / Benutzername <input class="f-user" type="text" autocomplete="off" spellcheck="false"></label>
    <div class="f-authchoice hidden">
      <label class="inline"><input type="radio" name="auth-<?= $side ?>" value="oauth" checked> <span class="f-oauthlabel">OAuth-Login</span></label>
      <label class="inline"><input type="radio" name="auth-<?= $side ?>" value="password"> Passwort / App-Passwort</label>
    </div>
    <div class="f-pwbox">
      <label>Passwort <input class="f-pass" type="password" autocomplete="new-password"></label>
    </div>
    <div class="f-oauthbox hidden">
      <button type="button" class="btn f-oauthbtn">Anmelden</button>
      <span class="f-oauthstatus muted"></span>
    </div>
    <details class="f-server">
      <summary>Serverdaten</summary>
      <div class="grid3">
        <label>IMAP-Server <input class="f-host" type="text" spellcheck="false"></label>
        <label>Port <input class="f-port" type="number" value="993" min="1" max="65535"></label>
        <label>Verschlüsselung
          <select class="f-security">
            <option value="ssl">SSL/TLS</option>
            <option value="starttls">STARTTLS</option>
            <option value="none">Keine (unsicher)</option>
          </select>
        </label>
      </div>
    </details>
    <p><button type="button" class="btn f-check">Prüfen</button> <span class="f-result"></span></p>
  </section>
<?php
}
?>
<h1>Neuer Transfer</h1>

<div class="sides">
  <?php side_form('src', 'Von (Quelle)'); ?>
  <div class="arrow">→</div>
  <?php side_form('dst', 'Nach (Ziel)'); ?>
</div>

<section class="card" id="step-folders">
  <div class="row-between">
    <h2>Ordner auswählen</h2>
    <button type="button" class="btn" id="load-folders">Ordner laden</button>
  </div>
  <p class="muted" id="folders-hint">Beide Verbindungen prüfen und dann „Ordner laden“ klicken.</p>
  <div id="folders" class="hidden">
    <p class="small">
      <a href="#" id="sel-all">Alle auswählen</a> · <a href="#" id="sel-none">Keine</a>
      · Zielnamen können angepasst werden (Unterordner mit „/“ trennen).
    </p>
    <table class="tbl folders">
      <thead><tr><th class="w1"></th><th>Quellordner</th><th class="num">Mails</th><th>Zielordner</th></tr></thead>
      <tbody id="folder-rows"></tbody>
    </table>
    <p class="small muted" id="folder-sum"></p>
  </div>
</section>

<section class="card" id="step-start">
  <h2>Start</h2>
  <label>Benachrichtigung bei Abschluss an
    <input type="email" id="notify" value="<?= h($user['email']) ?>" placeholder="leer = keine Benachrichtigung">
  </label>
  <?php if (!Mailer::configured()): ?>
    <p class="hint">Hinweis: SMTP ist noch nicht eingerichtet – Benachrichtigungen werden erst nach Konfiguration unter „Einstellungen“ versendet.</p>
  <?php endif; ?>
  <p>
    <button type="button" class="btn primary" id="start-live" disabled>Live starten</button>
    <button type="button" class="btn" id="start-bg" disabled>Im Hintergrund starten</button>
    <span id="start-result"></span>
  </p>
  <p class="small muted">Live: Fortschritt in diesem Fenster, kann jederzeit in den Hintergrund verschoben werden.
    Hintergrund: läuft über den Cronjob (alle 5 Minuten) weiter, auch wenn das Fenster geschlossen ist.</p>
</section>

<script>
window.MT = {
  providers: <?= json_encode($providers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>,
  oauth: <?= json_encode(['src' => $_SESSION['oauth']['src']['email'] ?? null, 'dst' => $_SESSION['oauth']['dst']['email'] ?? null], JSON_HEX_TAG) ?>
};
</script>
<?php page_footer(['app.js', 'transfer.js']);
