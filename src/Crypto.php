<?php
declare(strict_types=1);

/**
 * AES-256-GCM-Verschlüsselung für Zugangsdaten und Secrets.
 * Der Schlüssel liegt in config/config.php (nicht in der Datenbank).
 */
final class Crypto
{
    private static function key(): string
    {
        $cfg = app_config();
        $k = base64_decode($cfg['app_key'] ?? '', true);
        if ($k === false || strlen($k) !== 32) {
            throw new RuntimeException('Ungültiger app_key in config.php');
        }
        return $k;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $enc): ?string
    {
        if ($enc === null || $enc === '' || !str_starts_with($enc, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($enc, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            return null;
        }
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $pt === false ? null : $pt;
    }

    public static function encryptJson(array $data): string
    {
        return self::encrypt(json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public static function decryptJson(?string $enc): ?array
    {
        $p = self::decrypt($enc);
        if ($p === null) return null;
        $d = json_decode($p, true);
        return is_array($d) ? $d : null;
    }
}
