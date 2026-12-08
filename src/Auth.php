<?php
declare(strict_types=1);

final class Auth
{
    private const MAX_ATTEMPTS = 10;
    private const WINDOW = 900; // 15 Minuten

    public static function user(): ?array
    {
        static $u = false;
        if ($u === false) {
            $id = (int)($_SESSION['uid'] ?? 0);
            $u = $id ? Db::one('SELECT id, email, name FROM {users} WHERE id = ?', [$id]) : null;
        }
        return $u;
    }

    public static function require(): array
    {
        $u = self::user();
        if (!$u) {
            if (str_starts_with((string)($_GET['r'] ?? ''), 'api/')) {
                json_out(['error' => 'Nicht angemeldet'], 401);
            }
            redirect('login');
        }
        return $u;
    }

    public static function throttled(): bool
    {
        Db::q('DELETE FROM {login_attempts} WHERE ts < ?', [time() - self::WINDOW]);
        return (int)Db::val('SELECT COUNT(*) FROM {login_attempts} WHERE ip = ?', [client_ip()]) >= self::MAX_ATTEMPTS;
    }

    public static function attempt(string $email, string $password): bool
    {
        $u = Db::one('SELECT * FROM {users} WHERE email = ?', [mb_strtolower(trim($email))]);
        if (!$u || !password_verify($password, $u['password_hash'])) {
            Db::insert('login_attempts', ['ip' => client_ip(), 'ts' => time()]);
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        Db::update('users', ['last_login' => time()], 'id = ?', [$u['id']]);
        Db::q('DELETE FROM {login_attempts} WHERE ip = ?', [client_ip()]);
        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_destroy();
    }

    public static function createUser(string $email, string $name, string $password): int
    {
        return Db::insert('users', [
            'email' => mb_strtolower(trim($email)),
            'name' => trim($name),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => time(),
        ]);
    }
}
