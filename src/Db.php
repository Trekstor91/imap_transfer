<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;

    public static function connectWith(array $c): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $c['host'],
            (int)($c['port'] ?? 3306),
            $c['name']
        );
        return new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $cfg = app_config();
            if (!$cfg) {
                throw new RuntimeException('Nicht installiert.');
            }
            self::$pdo = self::connectWith($cfg['db']);
        }
        return self::$pdo;
    }

    /** Neu verbinden (z.B. nach "MySQL server has gone away" in langen Cron-Läufen). */
    public static function reconnect(): void
    {
        self::$pdo = null;
    }

    public static function t(string $name): string
    {
        $cfg = app_config();
        return ($cfg['db']['prefix'] ?? 'mt_') . $name;
    }

    public static function q(string $sql, array $params = []): PDOStatement
    {
        $sql = preg_replace_callback('/\{(\w+)\}/', fn($m) => self::t($m[1]), $sql);
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($params);
        } catch (PDOException $e) {
            // Verbindung in langen Läufen verloren -> einmal neu verbinden
            if (str_contains($e->getMessage(), 'gone away') || str_contains($e->getMessage(), 'Lost connection')) {
                self::reconnect();
                $st = self::pdo()->prepare($sql);
                $st->execute($params);
            } else {
                throw $e;
            }
        }
        return $st;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $r = self::q($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::q($sql, $params)->fetchAll();
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $r = self::q($sql, $params)->fetchColumn();
        return $r === false ? null : $r;
    }

    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = 'INSERT INTO {' . $table . '} (`' . implode('`,`', $cols) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')';
        self::q($sql, array_values($row));
        return (int)self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $row, string $where, array $params = []): int
    {
        $set = implode(',', array_map(fn($c) => "`$c`=?", array_keys($row)));
        return self::q('UPDATE {' . $table . '} SET ' . $set . ' WHERE ' . $where, [...array_values($row), ...$params])->rowCount();
    }
}
