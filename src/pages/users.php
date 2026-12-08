<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'create') {
            $email = trim((string)$_POST['email']);
            $pass = (string)$_POST['password'];
            if (!valid_email($email)) throw new InvalidArgumentException('Ungültige E-Mail-Adresse.');
            if (strlen($pass) < 10) throw new InvalidArgumentException('Das Passwort muss mindestens 10 Zeichen haben.');
            if (Db::val('SELECT id FROM {users} WHERE email = ?', [mb_strtolower($email)])) {
                throw new InvalidArgumentException('Diese E-Mail-Adresse ist bereits vergeben.');
            }
            Auth::createUser($email, (string)$_POST['name'], $pass);
            flash('Benutzer angelegt.');
        } elseif ($action === 'password') {
            $id = (int)$_POST['id'];
            $pass = (string)$_POST['password'];
            if (strlen($pass) < 10) throw new InvalidArgumentException('Das Passwort muss mindestens 10 Zeichen haben.');
            Db::update('users', ['password_hash' => password_hash($pass, PASSWORD_DEFAULT)], 'id = ?', [$id]);
            flash('Passwort geändert.');
        } elseif ($action === 'delete') {
            $id = (int)$_POST['id'];
            if ($id === (int)$user['id']) throw new InvalidArgumentException('Sie können sich nicht selbst löschen.');
            Db::q('DELETE FROM {users} WHERE id = ?', [$id]);
            flash('Benutzer gelöscht.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'err');
    }
    redirect('users');
}

$users = Db::all('SELECT * FROM {users} ORDER BY email');
page_header('Benutzer', 'users');
?>
<h1>Benutzer</h1>
<p class="muted">Alle Benutzer haben Administratorrechte. Eine öffentliche Registrierung gibt es nicht.</p>
<div class="card">
  <table class="tbl">
    <thead><tr><th>E-Mail</th><th>Name</th><th>Letzte Anmeldung</th><th>Neues Passwort</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><?= h($u['email']) ?><?= (int)$u['id'] === (int)$user['id'] ? ' <span class="badge">Sie</span>' : '' ?></td>
        <td><?= h($u['name']) ?></td>
        <td class="small"><?= fmt_time($u['last_login'] ? (int)$u['last_login'] : null) ?></td>
        <td>
          <form method="post" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <input type="password" name="password" minlength="10" required placeholder="min. 10 Zeichen" autocomplete="new-password">
            <button class="btn small">Setzen</button>
          </form>
        </td>
        <td>
          <?php if ((int)$u['id'] !== (int)$user['id']): ?>
          <form method="post" onsubmit="return confirm('Benutzer <?= h($u['email']) ?> löschen?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="btn small danger">Löschen</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<form method="post" class="card">
  <h2>Benutzer anlegen</h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="create">
  <div class="grid3">
    <label>E-Mail <input type="email" name="email" required></label>
    <label>Name <input name="name"></label>
    <label>Passwort <input type="password" name="password" minlength="10" required autocomplete="new-password"></label>
  </div>
  <p><button class="btn primary">Anlegen</button></p>
</form>
<?php page_footer();
