<?php
declare(strict_types=1);

/**
 * OAuth2 (Authorization Code Flow) für Google und Microsoft, um IMAP per XOAUTH2 zu nutzen.
 * Google:    Scope https://mail.google.com/        (developers.google.com/gmail/imap)
 * Microsoft: Scope https://outlook.office.com/IMAP.AccessAsUser.All (in den Einstellungen änderbar)
 */
final class OAuth
{
    public static function redirectUri(): string
    {
        return app_url() . 'index.php?r=oauth/callback';
    }

    public static function configured(string $p): bool
    {
        return match ($p) {
            'google' => Settings::get('google_client_id') !== '' && Settings::get('google_client_secret') !== '',
            'microsoft' => Settings::get('ms_client_id') !== '',
            default => false,
        };
    }

    private static function conf(string $p): array
    {
        if ($p === 'google') {
            return [
                'auth' => 'https://accounts.google.com/o/oauth2/v2/auth',
                'token' => 'https://oauth2.googleapis.com/token',
                'scope' => 'openid email https://mail.google.com/',
                'id' => Settings::get('google_client_id'),
                'secret' => Settings::get('google_client_secret'),
                'extra' => ['access_type' => 'offline', 'prompt' => 'consent'],
            ];
        }
        if ($p === 'microsoft') {
            $tenant = rawurlencode(Settings::get('ms_tenant', 'common'));
            return [
                'auth' => "https://login.microsoftonline.com/$tenant/oauth2/v2.0/authorize",
                'token' => "https://login.microsoftonline.com/$tenant/oauth2/v2.0/token",
                'scope' => 'openid email offline_access ' . Settings::get('ms_scope', 'https://outlook.office.com/IMAP.AccessAsUser.All'),
                'id' => Settings::get('ms_client_id'),
                'secret' => Settings::get('ms_client_secret'),
                'extra' => ['prompt' => 'select_account'],
            ];
        }
        throw new InvalidArgumentException('Unbekannter OAuth-Anbieter');
    }

    public static function authUrl(string $provider, string $side): string
    {
        $c = self::conf($provider);
        $state = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $_SESSION['oauth_state'][$state] = ['provider' => $provider, 'side' => $side, 'verifier' => $verifier, 'ts' => time()];
        return $c['auth'] . '?' . http_build_query([
            'client_id' => $c['id'],
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => $c['scope'],
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ] + $c['extra']);
    }

    /** Verarbeitet den Callback und legt das Ergebnis in $_SESSION['oauth'][side] ab. */
    public static function handleCallback(array $q): array
    {
        $state = (string)($q['state'] ?? '');
        $st = $_SESSION['oauth_state'][$state] ?? null;
        unset($_SESSION['oauth_state'][$state]);
        if (!$st || time() - $st['ts'] > 900) {
            throw new RuntimeException('Ungültige oder abgelaufene Anmeldung. Bitte erneut versuchen.');
        }
        if (!empty($q['error'])) {
            throw new RuntimeException('Anmeldung abgelehnt: ' . ($q['error_description'] ?? $q['error']));
        }
        $c = self::conf($st['provider']);
        $tok = self::tokenRequest($c, [
            'grant_type' => 'authorization_code',
            'code' => (string)($q['code'] ?? ''),
            'redirect_uri' => self::redirectUri(),
            'code_verifier' => $st['verifier'],
        ]);
        $email = '';
        if (!empty($tok['id_token'])) {
            $parts = explode('.', $tok['id_token']);
            $claims = json_decode(base64_decode(strtr($parts[1] ?? '', '-_', '+/')) ?: '', true) ?: [];
            $email = (string)($claims['email'] ?? $claims['preferred_username'] ?? '');
        }
        if (empty($tok['refresh_token'])) {
            throw new RuntimeException('Kein Refresh-Token erhalten – Hintergrundjobs wären nicht möglich.');
        }
        $res = [
            'provider' => $st['provider'],
            'email' => $email,
            'access_token' => $tok['access_token'],
            'refresh_token' => $tok['refresh_token'],
            'expires' => time() + (int)($tok['expires_in'] ?? 3600),
        ];
        $_SESSION['oauth'][$st['side']] = $res;
        return ['side' => $st['side'], 'email' => $email, 'provider' => $st['provider']];
    }

    /** Liefert ein gültiges Access-Token; erneuert es bei Bedarf (aktualisiert $cred per Referenz). */
    public static function accessToken(array &$cred): string
    {
        if (($cred['expires'] ?? 0) > time() + 120) {
            return $cred['access_token'];
        }
        $c = self::conf($cred['provider']);
        $tok = self::tokenRequest($c, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $cred['refresh_token'],
        ]);
        $cred['access_token'] = $tok['access_token'];
        $cred['expires'] = time() + (int)($tok['expires_in'] ?? 3600);
        if (!empty($tok['refresh_token'])) {
            $cred['refresh_token'] = $tok['refresh_token'];
        }
        return $cred['access_token'];
    }

    private static function tokenRequest(array $c, array $params): array
    {
        $params['client_id'] = $c['id'];
        if ($c['secret'] !== '') {
            $params['client_secret'] = $c['secret'];
        }
        $body = http_build_query($params);
        if (function_exists('curl_init')) {
            $ch = curl_init($c['token']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => ['Accept: application/json'],
            ]);
            $resp = curl_exec($ch);
        } else {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
                'content' => $body,
                'timeout' => 20,
                'ignore_errors' => true,
            ]]);
            $resp = @file_get_contents($c['token'], false, $ctx);
        }
        $data = json_decode($resp ?: '', true);
        if (!is_array($data) || empty($data['access_token'])) {
            $err = is_array($data) ? ($data['error_description'] ?? $data['error'] ?? 'unbekannt') : 'keine Antwort';
            throw new RuntimeException('Token-Anfrage fehlgeschlagen: ' . $err);
        }
        return $data;
    }
}
