<?php
declare(strict_types=1);

/**
 * Seitenrahmen im Layout des Brand-ITC Cockpit: Seitenleiste links (ab 761 px),
 * auf dem Handy Kopfleiste mit Menüknopf und Schublade von links.
 */

/** Symbole der Menüpunkte (Strichstärke wie im Cockpit). */
function nav_icon(string $name): string
{
    $p = [
        'transfer' => '<path d="M4 7h13m-4-4 4 4-4 4M20 17H7m4-4-4 4 4 4"/>',
        'jobs' => '<path d="M8 6h12M8 12h12M8 18h12"/><path d="M4 6h.01M4 12h.01M4 18h.01"/>',
        'users' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.4 3.4-5.5 6.5-5.5s5.7 2.1 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.8c1.8.7 3.1 2.6 3.5 5.2"/>',
        'providers' => '<rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="M3.5 7l8.5 6 8.5-6"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'logout' => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 17l5-5-5-5M15 12H3"/>',
    ][$name] ?? '';
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function page_header(string $title, string $active = ''): void
{
    $user = Auth::user();
    $app = app_config() ? Settings::get('app_name', 'Mail-Transfer') : 'Mail-Transfer';
    $groups = [
        '' => ['transfer' => 'Neuer Transfer', 'jobs' => 'Jobs'],
        'Verwaltung' => ['users' => 'Benutzer', 'providers' => 'Anbieter', 'settings' => 'Einstellungen'],
    ];
    $v = '?v=' . APP_VERSION;
    ?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf" content="<?= h(csrf_token()) ?>">
<meta name="theme-color" content="#faf7f6">
<title><?= h($title) ?> – <?= h($app) ?></title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/app.css<?= $v ?>">
</head>
<body class="<?= $user ? 'side-on' : '' ?>">
<header class="top"><div class="in">
  <?php if ($user): ?>
  <button type="button" class="iconbtn" id="sideOpen" title="Menü öffnen" aria-label="Menü öffnen" aria-expanded="false" aria-controls="side"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
  <?php endif; ?>
  <a class="brandmark" href="<?= url('transfer') ?>"><img src="assets/favicon.svg" alt="" width="32" height="32"><span><?= h($app) ?></span></a>
</div></header>
<?php if ($user): ?>
<aside class="side" id="side" aria-label="Seitenleiste">
  <a class="slogo" href="<?= url('transfer') ?>"><img src="assets/favicon.svg" alt="" width="36" height="36"><span><?= h($app) ?><small>Brand IT-Consulting</small></span></a>
  <nav class="tabs" aria-label="Hauptmenü">
    <?php foreach ($groups as $g => $items): ?>
      <div class="sgrp">
        <?php if ($g !== ''): ?><div class="sh"><?= h($g) ?></div><?php endif; ?>
        <?php foreach ($items as $r => $label): ?>
          <a href="<?= url($r) ?>" class="<?= $active === $r ? 'on' : '' ?>"<?= $active === $r ? ' aria-current="page"' : '' ?>><?= nav_icon($r) ?><span class="s"><?= h($label) ?></span></a>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </nav>
  <div class="sfoot">
    <div class="whoami"><span class="ava"><?= h(mb_strtoupper(mb_substr($user['name'] ?: $user['email'], 0, 1))) ?></span><span class="s"><?= h($user['name'] ?: $user['email']) ?></span></div>
    <a href="<?= url('logout') ?>"><?= nav_icon('logout') ?><span class="s">Abmelden</span></a>
  </div>
</aside>
<div class="sshade" id="sideShade"></div>
<?php endif; ?>
<main>
<?php if ($f = flash()): ?>
  <div class="alert <?= h($f['type']) ?>"><?= h($f['msg']) ?></div>
<?php endif;
}

function page_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="foot">Mail-Transfer v<?= APP_VERSION ?> · Brand IT-Consulting</footer>
<script src="assets/layout.js?v=<?= APP_VERSION ?>"></script>
<?php foreach ($scripts as $s): ?>
<script src="assets/<?= h($s) ?>?v=<?= APP_VERSION ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}
