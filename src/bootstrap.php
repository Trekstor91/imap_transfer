<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '1.0.0');
define('CONFIG_FILE', APP_ROOT . '/config/config.php');

spl_autoload_register(function (string $class): void {
    $file = APP_ROOT . '/src/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require APP_ROOT . '/src/helpers.php';
require APP_ROOT . '/src/layout.php';

date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');

/** Lädt die Konfiguration (oder null, wenn noch nicht installiert). */
function app_config(): ?array
{
    static $cfg = false;
    if ($cfg === false) {
        $cfg = is_file(CONFIG_FILE) ? require CONFIG_FILE : null;
        if (is_array($cfg) && !empty($cfg['timezone'])) {
            date_default_timezone_set($cfg['timezone']);
        }
    }
    return $cfg;
}
