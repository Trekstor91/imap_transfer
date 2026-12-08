<?php
declare(strict_types=1);

if (Auth::user()) redirect('transfer');

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (Auth::throttled()) {
        $error = 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
    } elseif (Auth::attempt((string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''))) {
        redirect('transfer');
    } else {
        $error = 'E-Mail oder Passwort falsch.';
    }
}

page_header('Anmelden');
?>
<form method="post" class="card narrow">
  <h1>Anmelden</h1>
  <?php if ($error): ?><div class="alert err"><?= h($error) ?></div><?php endif; ?>
  <?= csrf_field() ?>
  <label>E-Mail <input type="email" name="email" required autofocus autocomplete="username"></label>
  <label>Passwort <input type="password" name="password" required autocomplete="current-password"></label>
  <p><button class="btn primary">Anmelden</button></p>
</form>
<?php page_footer();
