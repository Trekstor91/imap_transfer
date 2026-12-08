<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('mtsess');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
session_start();

$route = (string)($_GET['r'] ?? '');

// ------------------------------------------------------------ Installation
if (!app_config()) {
    require APP_ROOT . '/src/pages/install.php';
    exit;
}

// ------------------------------------------------------------ Öffentliche Routen
if ($route === 'login') {
    require APP_ROOT . '/src/pages/login.php';
    exit;
}
if ($route === 'logout') {
    Auth::logout();
    redirect('login');
}

$user = Auth::require();

// ------------------------------------------------------------ OAuth
if ($route === 'oauth/start') {
    $p = (string)($_GET['p'] ?? '');
    $side = ($_GET['side'] ?? '') === 'dst' ? 'dst' : 'src';
    if (!OAuth::configured($p)) {
        exit('OAuth für diesen Anbieter ist nicht eingerichtet (Einstellungen).');
    }
    header('Location: ' . OAuth::authUrl($p, $side));
    exit;
}
if ($route === 'oauth/callback') {
    try {
        $res = OAuth::handleCallback($_GET);
        $payload = json_encode(['type' => 'oauth', 'ok' => true] + $res);
    } catch (Throwable $e) {
        $payload = json_encode(['type' => 'oauth', 'ok' => false, 'error' => $e->getMessage()]);
    }
    echo '<!doctype html><meta charset="utf-8"><p>Anmeldung abgeschlossen. Dieses Fenster kann geschlossen werden.</p><script>'
        . 'if(window.opener){window.opener.postMessage(' . $payload . ', location.origin);window.close();}</script>';
    exit;
}

// ------------------------------------------------------------ API
if (str_starts_with($route, 'api/')) {
    require APP_ROOT . '/src/api.php';
    exit;
}

// ------------------------------------------------------------ Seiten
$pages = [
    '' => 'transfer',
    'transfer' => 'transfer',
    'jobs' => 'jobs',
    'job' => 'job',
    'users' => 'users',
    'settings' => 'settings',
    'providers' => 'providers',
];
if (!isset($pages[$route])) {
    http_response_code(404);
    $route = 'transfer';
}
require APP_ROOT . '/src/pages/' . $pages[$route] . '.php';
