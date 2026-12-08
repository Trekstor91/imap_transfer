<?php
declare(strict_types=1);

function page_header(string $title, string $active = ''): void
{
    $user = Auth::user();
    $app = app_config() ? Settings::get('app_name', 'Mail-Transfer') : 'Mail-Transfer';
    $nav = ['transfer' => 'Neuer Transfer', 'jobs' => 'Jobs', 'users' => 'Benutzer', 'providers' => 'Anbieter', 'settings' => 'Einstellungen'];
    ?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<title><?= h($title) ?> – <?= h($app) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= APP_VERSION ?>">
</head>
<body>
<header class="top">
  <div class="wrap">
    <a class="brand" href="<?= url('transfer') ?>"><?= h($app) ?></a>
    <?php if ($user): ?>
    <nav>
      <?php foreach ($nav as $r => $label): ?>
        <a href="<?= url($r) ?>" class="<?= $active === $r ? 'active' : '' ?>"><?= h($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <div class="who"><?= h($user['name'] ?: $user['email']) ?> · <a href="<?= url('logout') ?>">Abmelden</a></div>
    <?php endif; ?>
  </div>
</header>
<main class="wrap">
<?php if ($f = flash()): ?>
  <div class="alert <?= h($f['type']) ?>"><?= h($f['msg']) ?></div>
<?php endif;
}

function page_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="wrap foot">Mail-Transfer v<?= APP_VERSION ?></footer>
<?php foreach ($scripts as $s): ?>
<script src="assets/<?= h($s) ?>?v=<?= APP_VERSION ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
