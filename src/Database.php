<?php
namespace UpdateHub;

class Database
{
    private static ?\PDO $pdo = null;

    public static function init(): void
    {
        $cfg = $GLOBALS['config']['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'], $cfg['port'], $cfg['dbname'], $cfg['charset']);

        self::$pdo = new \PDO($dsn, $cfg['username'], $cfg['password'], [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES   => false,
            \PDO::ATTR_PERSISTENT         => true,
        ]);

        self::createTables();
    }

    public static function pdo(): \PDO
    {
        return self::$pdo;
    }

    private static function createTables(): void
    {
        self::$pdo->exec("
            CREATE TABLE IF NOT EXISTS `admins` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `username` VARCHAR(64) NOT NULL UNIQUE,
                `password_hash` VARCHAR(255) NOT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `sessions` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `admin_id` INT UNSIGNED NOT NULL,
                `token_hash` VARCHAR(64) NOT NULL UNIQUE,
                `ip` VARCHAR(45) DEFAULT NULL,
                `user_agent` TEXT DEFAULT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_token` (`token_hash`),
                INDEX `idx_expires` (`expires_at`),
                FOREIGN KEY (`admin_id`) REFERENCES `admins`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `settings` (
                `key` VARCHAR(64) PRIMARY KEY,
                `value` TEXT NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `projects` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(128) NOT NULL,
                `slug` VARCHAR(64) DEFAULT NULL,
                `description` TEXT DEFAULT NULL,
                `parent_id` INT UNSIGNED DEFAULT NULL,
                `is_folder` TINYINT(1) DEFAULT 0,
                `is_enabled` TINYINT(1) DEFAULT 1,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_parent` (`parent_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `versions` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `project_id` INT UNSIGNED NOT NULL,
                `version` VARCHAR(64) NOT NULL,
                `filename` VARCHAR(255) NOT NULL,
                `filepath` VARCHAR(512) NOT NULL,
                `filesize` BIGINT UNSIGNED DEFAULT 0,
                `is_live` TINYINT(1) DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_project` (`project_id`),
                FOREIGN KEY (`project_id`) REFERENCES `projects`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `downloads` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `project_id` INT UNSIGNED DEFAULT NULL,
                `version_id` INT UNSIGNED DEFAULT NULL,
                `ip` VARCHAR(45) DEFAULT NULL,
                `user_agent` TEXT DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `rate_limits` (
                `key` VARCHAR(128) PRIMARY KEY,
                `attempts` INT DEFAULT 0,
                `window_start` INT DEFAULT 0,
                `blocked_until` INT DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // Migration for existing databases
        $alters = [
            "ALTER TABLE `projects` ADD COLUMN `parent_id` INT UNSIGNED DEFAULT NULL",
            "ALTER TABLE `projects` ADD COLUMN `is_folder` TINYINT(1) DEFAULT 0",
            "ALTER TABLE `projects` ADD COLUMN `is_enabled` TINYINT(1) DEFAULT 1",
            "ALTER TABLE `versions` ADD COLUMN `changelog` TEXT DEFAULT NULL",
            "ALTER TABLE `downloads` ADD COLUMN `version_text` VARCHAR(64) DEFAULT NULL AFTER `version_id`",
            "ALTER TABLE `downloads` ADD COLUMN `referer` TEXT DEFAULT NULL AFTER `user_agent`",
            "ALTER TABLE `downloads` ADD COLUMN `country` VARCHAR(64) DEFAULT NULL AFTER `referer`",
            "ALTER TABLE `downloads` ADD COLUMN `is_crawler` TINYINT(1) DEFAULT 0 AFTER `country`",
            "ALTER TABLE `downloads` ADD COLUMN `device_model` VARCHAR(128) DEFAULT NULL AFTER `is_crawler`",
            "ALTER TABLE `downloads` ADD COLUMN `mac_address` VARCHAR(32) DEFAULT NULL AFTER `device_model`",
            "CREATE TABLE IF NOT EXISTS `security_events` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `event_type` VARCHAR(32) NOT NULL,
                `ip` VARCHAR(45) NOT NULL,
                `details` TEXT DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_type` (`event_type`),
                INDEX `idx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `banned_ips` (
                `ip` VARCHAR(45) PRIMARY KEY,
                `reason` VARCHAR(255) DEFAULT NULL,
                `banned_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `expires_at` DATETIME DEFAULT NULL,
                INDEX `idx_expires` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `devices` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `ip` VARCHAR(45) NOT NULL,
                `client_id` VARCHAR(64) DEFAULT NULL,
                `ua` TEXT DEFAULT NULL,
                `os` VARCHAR(64) DEFAULT NULL,
                `browser` VARCHAR(64) DEFAULT NULL,
                `label` VARCHAR(128) DEFAULT NULL,
                `first_seen` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `last_seen` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `count` INT UNSIGNED DEFAULT 1,
                INDEX `idx_ip` (`ip`),
                INDEX `idx_client` (`client_id`),
                INDEX `idx_last` (`last_seen`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `whitelist` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `device_id` INT UNSIGNED DEFAULT NULL,
                `ip` VARCHAR(45) DEFAULT NULL,
                `client_id` VARCHAR(64) DEFAULT NULL,
                `label` VARCHAR(128) DEFAULT NULL,
                `reason` VARCHAR(255) DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_ip` (`ip`),
                INDEX `idx_device` (`device_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            // ── 2026-12 upgrade ───────────────────────────────────────
            // Whitelist levels: full = bypass everything, rate = bypass rate
            // limits only, login = bypass login throttle only.
            "ALTER TABLE `whitelist` ADD COLUMN `level` VARCHAR(16) NOT NULL DEFAULT 'full'",
            "ALTER TABLE `whitelist` ADD COLUMN `expires_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `whitelist` ADD COLUMN `created_by` VARCHAR(64) DEFAULT NULL",
            "ALTER TABLE `whitelist` ADD COLUMN `hits` BIGINT UNSIGNED NOT NULL DEFAULT 0",
            "ALTER TABLE `whitelist` ADD COLUMN `last_hit_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `whitelist` DROP INDEX `uniq_ip`",
            "ALTER TABLE `whitelist` ADD UNIQUE KEY `uniq_ip` (`ip`)",
            // Banned entries may also be CIDR blocks; widen the column.
            "ALTER TABLE `banned_ips` MODIFY `ip` VARCHAR(64) NOT NULL",
            // External API keys — only the hash is persisted.
            "CREATE TABLE IF NOT EXISTS `api_keys` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(64) NOT NULL,
                `key_hash` CHAR(64) NOT NULL,
                `key_hint` VARCHAR(32) NOT NULL DEFAULT '',
                `scopes` VARCHAR(255) NOT NULL DEFAULT '',
                `note` VARCHAR(255) NOT NULL DEFAULT '',
                `is_test` TINYINT(1) NOT NULL DEFAULT 0,
                `is_revoked` TINYINT(1) NOT NULL DEFAULT 0,
                `expires_at` DATETIME DEFAULT NULL,
                `last_used_at` DATETIME DEFAULT NULL,
                `last_used_ip` VARCHAR(45) DEFAULT NULL,
                `use_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uniq_hash` (`key_hash`),
                INDEX `idx_revoked` (`is_revoked`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            // 密钥级 IP 白名单：留空表示不限制来源
            "ALTER TABLE `api_keys` ADD COLUMN `allowed_ips` VARCHAR(255) NOT NULL DEFAULT ''",
            "CREATE TABLE IF NOT EXISTS `api_logs` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `key_id` INT UNSIGNED DEFAULT NULL,
                `method` VARCHAR(8) NOT NULL,
                `path` VARCHAR(255) NOT NULL,
                `status` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `ms` INT UNSIGNED NOT NULL DEFAULT 0,
                `ip` VARCHAR(45) DEFAULT NULL,
                `ua` VARCHAR(255) DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_created` (`created_at`),
                INDEX `idx_key` (`key_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            // Admin audit trail — who changed what.
            "CREATE TABLE IF NOT EXISTS `audit_log` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `admin_id` INT UNSIGNED DEFAULT NULL,
                `admin_name` VARCHAR(64) DEFAULT NULL,
                `action` VARCHAR(64) NOT NULL,
                `target` VARCHAR(128) NOT NULL DEFAULT '',
                `detail` TEXT DEFAULT NULL,
                `ip` VARCHAR(45) DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_created` (`created_at`),
                INDEX `idx_action` (`action`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($alters as $sql) {
            try { self::$pdo->exec($sql); } catch (\PDOException $e) {}
        }

        self::$pdo->exec("
            CREATE TABLE IF NOT EXISTS `geo_cache` (
                `ip` VARCHAR(45) PRIMARY KEY,
                `country` VARCHAR(64) NOT NULL,
                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Default settings
        self::$pdo->exec(
            "INSERT IGNORE INTO `settings` (`key`,`value`) VALUES ('maintenance_mode','0')"
        );
    }

    /** Append an admin action to the audit trail (never throws). */
    public static function audit(string $action, string $target = '', $detail = null): void
    {
        try {
            $admin = null;
            $name  = null;
            try {
                $admin = \UpdateHub\Auth::adminId();
                $name  = \UpdateHub\Auth::username();
            } catch (\Throwable $e) {}
            self::$pdo->prepare(
                'INSERT INTO audit_log(admin_id,admin_name,action,target,detail,ip) VALUES(?,?,?,?,?,?)'
            )->execute([
                $admin, $name, mb_substr($action, 0, 64), mb_substr($target, 0, 128),
                is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE),
                $_SERVER['REMOTE_ADDR'] ?? '',
            ]);
        } catch (\Throwable $e) {}
    }

    public static function getSetting(string $key, string $default = ''): string
    {
        $stmt = self::$pdo->prepare("SELECT `value` FROM `settings` WHERE `key`=?");
        $stmt->execute([$key]);
        $r = $stmt->fetch();
        return $r ? $r['value'] : $default;
    }

    public static function setSetting(string $key, string $value): void
    {
        self::$pdo->prepare(
            "INSERT INTO `settings`(`key`,`value`) VALUES(?,?) ON DUPLICATE KEY UPDATE `value`=?"
        )->execute([$key, $value, $value]);
    }
}
