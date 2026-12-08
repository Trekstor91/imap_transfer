<?php
declare(strict_types=1);

final class Schema
{
    /** @return string[] SQL-Statements mit {tabelle}-Platzhaltern */
    public static function statements(): array
    {
        $e = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            "CREATE TABLE IF NOT EXISTS {users} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE,
                name VARCHAR(190) NOT NULL DEFAULT '',
                password_hash VARCHAR(255) NOT NULL,
                created_at INT UNSIGNED NOT NULL,
                last_login INT UNSIGNED NULL
            ) $e",
            "CREATE TABLE IF NOT EXISTS {settings} (
                k VARCHAR(64) NOT NULL PRIMARY KEY,
                v TEXT NOT NULL
            ) $e",
            "CREATE TABLE IF NOT EXISTS {login_attempts} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                ip VARCHAR(64) NOT NULL,
                ts INT UNSIGNED NOT NULL,
                KEY ip_ts (ip, ts)
            ) $e",
            "CREATE TABLE IF NOT EXISTS {providers} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                host VARCHAR(190) NOT NULL,
                port SMALLINT UNSIGNED NOT NULL DEFAULT 993,
                security VARCHAR(10) NOT NULL DEFAULT 'ssl',
                oauth VARCHAR(20) NOT NULL DEFAULT '',
                domains VARCHAR(255) NOT NULL DEFAULT '',
                hint TEXT NOT NULL,
                sort INT NOT NULL DEFAULT 0
            ) $e",
            "CREATE TABLE IF NOT EXISTS {jobs} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                mode VARCHAR(16) NOT NULL DEFAULT 'live',
                src_label VARCHAR(255) NOT NULL DEFAULT '',
                dst_label VARCHAR(255) NOT NULL DEFAULT '',
                src_cred MEDIUMTEXT NULL,
                dst_cred MEDIUMTEXT NULL,
                notify_email VARCHAR(190) NOT NULL DEFAULT '',
                total_msgs INT UNSIGNED NOT NULL DEFAULT 0,
                done_msgs INT UNSIGNED NOT NULL DEFAULT 0,
                skipped_msgs INT UNSIGNED NOT NULL DEFAULT 0,
                error_msgs INT UNSIGNED NOT NULL DEFAULT 0,
                done_bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
                current_folder VARCHAR(255) NOT NULL DEFAULT '',
                message TEXT NULL,
                fail_count INT UNSIGNED NOT NULL DEFAULT 0,
                lock_until INT UNSIGNED NOT NULL DEFAULT 0,
                lock_owner VARCHAR(40) NOT NULL DEFAULT '',
                created_at INT UNSIGNED NOT NULL,
                started_at INT UNSIGNED NULL,
                finished_at INT UNSIGNED NULL,
                updated_at INT UNSIGNED NULL,
                KEY status_mode (status, mode)
            ) $e",
            "CREATE TABLE IF NOT EXISTS {job_folders} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                job_id INT UNSIGNED NOT NULL,
                pos INT UNSIGNED NOT NULL DEFAULT 0,
                src_name VARCHAR(500) NOT NULL,
                dst_name VARCHAR(500) NOT NULL,
                display_name VARCHAR(500) NOT NULL DEFAULT '',
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                total INT UNSIGNED NOT NULL DEFAULT 0,
                done INT UNSIGNED NOT NULL DEFAULT 0,
                skipped INT UNSIGNED NOT NULL DEFAULT 0,
                errors INT UNSIGNED NOT NULL DEFAULT 0,
                uidvalidity BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
                dst_scanned TINYINT NOT NULL DEFAULT 0,
                KEY job (job_id, pos)
            ) $e",
            "CREATE TABLE IF NOT EXISTS {job_seen} (
                folder_id INT UNSIGNED NOT NULL,
                hash BINARY(20) NOT NULL,
                PRIMARY KEY (folder_id, hash)
            ) $e",
            "CREATE TABLE IF NOT EXISTS {job_log} (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                job_id INT UNSIGNED NOT NULL,
                ts INT UNSIGNED NOT NULL,
                level VARCHAR(10) NOT NULL,
                msg TEXT NOT NULL,
                KEY job (job_id, id)
            ) $e",
        ];
    }

    public static function install(PDO $pdo, string $prefix): void
    {
        foreach (self::statements() as $sql) {
            $pdo->exec(preg_replace_callback('/\{(\w+)\}/', fn($m) => $prefix . $m[1], $sql));
        }
        $count = (int)$pdo->query("SELECT COUNT(*) FROM {$prefix}providers")->fetchColumn();
        if ($count === 0) {
            $st = $pdo->prepare("INSERT INTO {$prefix}providers (name, host, port, security, oauth, domains, hint, sort) VALUES (?,?,?,?,?,?,?,?)");
            foreach (Providers::defaults() as $i => $p) {
                $st->execute([$p['name'], $p['host'], $p['port'], $p['security'], $p['oauth'], $p['domains'], $p['hint'], ($i + 1) * 10]);
            }
        }
    }
}
