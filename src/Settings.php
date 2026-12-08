<?php
declare(strict_types=1);

/** Key/Value-Konfiguration in der Datenbank. Secrets werden verschlüsselt gespeichert. */
final class Settings
{
    public const SECRET_KEYS = ['smtp_pass', 'google_client_secret', 'ms_client_secret'];

    private static ?array $cache = null;

    public static function defaults(): array
    {
        return [
            'app_name' => 'Mail-Transfer',
            'app_url' => '',
            'smtp_host' => '',
            'smtp_port' => '587',
            'smtp_security' => 'starttls',
            'smtp_user' => '',
            'smtp_pass' => '',
            'smtp_from' => '',
            'smtp_from_name' => 'Mail-Transfer',
            'google_client_id' => '',
            'google_client_secret' => '',
            'ms_client_id' => '',
            'ms_client_secret' => '',
            'ms_tenant' => 'common',
            'ms_scope' => 'https://outlook.office.com/IMAP.AccessAsUser.All',
            'cron_token' => '',
            'live_step_seconds' => '20',
            'cron_step_seconds' => '300',
            'max_message_mb' => '100',
        ];
    }

    private static function load(): void
    {
        if (self::$cache !== null) return;
        self::$cache = self::defaults();
        foreach (Db::all('SELECT k, v FROM {settings}') as $r) {
            self::$cache[$r['k']] = in_array($r['k'], self::SECRET_KEYS, true)
                ? (Crypto::decrypt($r['v']) ?? '')
                : (string)$r['v'];
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        self::load();
        $v = self::$cache[$key] ?? $default;
        return $v === '' && $default !== '' ? $default : $v;
    }

    public static function set(string $key, string $value): void
    {
        self::load();
        $store = in_array($key, self::SECRET_KEYS, true) && $value !== '' ? Crypto::encrypt($value) : $value;
        Db::q('INSERT INTO {settings} (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, $store]);
        self::$cache[$key] = $value;
    }
}
