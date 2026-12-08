<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'delete') {
        Db::q('DELETE FROM {providers} WHERE id = ?', [(int)$_POST['id']]);
        flash('Anbieter gelöscht.');
    } elseif ($action === 'save') {
        $row = [
            'name' => trim((string)$_POST['name']),
            'host' => trim((string)$_POST['host']),
            'port' => max(1, min(65535, (int)$_POST['port'])),
            'security' => in_array($_POST['security'] ?? '', ['ssl', 'starttls', 'none'], true) ? $_POST['security'] : 'ssl',
            'oauth' => in_array($_POST['oauth'] ?? '', ['google', 'microsoft'], true) ? $_POST['oauth'] : '',
            'domains' => preg_replace('/\s+/', '', strtolower((string)$_POST['domains'])),
            'hint' => trim((string)$_POST['hint']),
            'sort' => (int)$_POST['sort'],
        ];
        if ($row['name'] === '' || !preg_match('/^[a-z0-9.\-]+$/i', $row['host'])) {
            flash('Name und gültiger Server sind erforderlich.', 'err');
        } elseif (!empty($_POST['id'])) {
            Db::update('providers', $row, 'id = ?', [(int)$_POST['id']]);
            flash('Anbieter gespeichert.');
        } else {
            Db::insert('providers', $row);
            flash('Anbieter angelegt.');
        }
    } elseif ($action === 'reset') {
        Db::q('DELETE FROM {providers}');
        foreach (Providers::defaults() as $i => $p) {
            Db::insert('providers', $p + ['sort' => ($i + 1) * 10]);
        }
        flash('Standard-Anbieterliste wiederhergestellt.');
    }
    redirect('providers');
}

$edit = isset($_GET['edit']) ? Providers::find((int)$_GET['edit']) : null;
$e = $edit ?? ['id' => '', 'name' => '', 'host' => '', 'port' => 993, 'security' => 'ssl', 'oauth' => '', 'domains' => '', 'hint' => '', 'sort' => 100];

page_header('Anbieter', 'providers');
?>
<h1>Anbieter</h1>
<div class="card">
  <table class="tbl">
    <thead><tr><th>Name</th><th>IMAP-Server</th><th>Port</th><th>Sicherheit</th><th>OAuth</th><th>Domains</th><th></th></tr></thead>
    <tbody>
    <?php foreach (Providers::all() as $p): ?>
      <tr>
        <td><?= h($p['name']) ?></td>
        <td><code><?= h($p['host']) ?></code></td>
        <td><?= (int)$p['port'] ?></td>
        <td><?= h(strtoupper($p['security'])) ?></td>
        <td><?= h($p['oauth'] ? ucfirst($p['oauth']) . (OAuth::configured($p['oauth']) ? '' : ' (nicht eingerichtet)') : '–') ?></td>
        <td class="small"><?= h(str_replace(',', ', ', $p['domains'])) ?></td>
        <td class="nowrap">
          <a class="btn small" href="<?= url('providers', ['edit' => $p['id']]) ?>">Bearbeiten</a>
          <form method="post" class="inline-form" onsubmit="return confirm('Anbieter löschen?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
            <button class="btn small danger">Löschen</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" onsubmit="return confirm('Alle Anbieter durch die Standardliste ersetzen?')">
    <?= csrf_field() ?><input type="hidden" name="action" value="reset">
    <button class="btn small">Standardliste wiederherstellen</button>
  </form>
</div>

<form method="post" class="card">
  <h2><?= $edit ? 'Anbieter bearbeiten' : 'Anbieter hinzufügen' ?></h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h((string)$e['id']) ?>">
  <div class="grid3">
    <label>Name <input name="name" value="<?= h($e['name']) ?>" required></label>
    <label>IMAP-Server <input name="host" value="<?= h($e['host']) ?>" required></label>
    <label>Port <input type="number" name="port" value="<?= (int)$e['port'] ?>"></label>
    <label>Verschlüsselung
      <select name="security">
        <?php foreach (['ssl' => 'SSL/TLS', 'starttls' => 'STARTTLS', 'none' => 'Keine'] as $k => $l): ?>
          <option value="<?= $k ?>"<?= $e['security'] === $k ? ' selected' : '' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>OAuth
      <select name="oauth">
        <?php foreach (['' => 'Keins', 'google' => 'Google', 'microsoft' => 'Microsoft'] as $k => $l): ?>
          <option value="<?= $k ?>"<?= $e['oauth'] === $k ? ' selected' : '' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Sortierung <input type="number" name="sort" value="<?= (int)$e['sort'] ?>"></label>
  </div>
  <label>E-Mail-Domains (kommagetrennt, zur automatischen Erkennung) <input name="domains" value="<?= h($e['domains']) ?>"></label>
  <label>Hinweis für Benutzer <textarea name="hint" rows="2"><?= h($e['hint']) ?></textarea></label>
  <p><button class="btn primary">Speichern</button> <?php if ($edit): ?><a href="<?= url('providers') ?>">Abbrechen</a><?php endif; ?></p>
</form>
<?php page_footer();
