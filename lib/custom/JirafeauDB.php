<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension (comptes utilisateurs, quotas, administration UI, SMTP).
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as
 *  published by the Free Software Foundation, either version 3 of the
 *  License, or (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Lightweight SQLite (PDO) access layer for the Jirafeau Custom extension.
 *
 * Stores everything that is NOT part of vanilla Jirafeau: users, quotas,
 * administrable settings, SMTP configuration, audit logs, sessions and rate
 * limits. The database is a single file living inside the (secret) var_root
 * directory, alongside the file storage. No external database server.
 *
 * The schema is created lazily and idempotently (CREATE TABLE IF NOT EXISTS)
 * so the very first request after deployment bootstraps everything.
 */
class JirafeauDB
{
    /** @var PDO|null */
    private static $pdo = null;
    /** @var string|null */
    private static $path = null;

    /**
     * Returns the shared PDO instance, creating + migrating the database on
     * first use. Throws a clear exception if SQLite/PDO is unavailable.
     */
    public static function get()
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException(
                'The PHP extension "pdo_sqlite" is required by the Jirafeau Custom extension '
                . 'but is not loaded. Install/enable it (docker-php-ext-install pdo_sqlite).'
            );
        }

        $path = self::path();
        if ($path === null) {
            throw new RuntimeException('var_root is not configured yet; cannot open the database.');
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }

        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Better concurrency + integrity for a file-based DB behind a web server.
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        self::$pdo = $pdo;
        self::migrate($pdo);

        // The DB may be created by either the web user (php-fpm) or a root cron
        // job (cleanup). Align its group with the data directory and make it
        // group-writable so both can access it; keep it private otherwise.
        self::shareWithDataGroup($path);
        // WAL companion files inherit the same need.
        self::shareWithDataGroup($path . '-wal');
        self::shareWithDataGroup($path . '-shm');

        return self::$pdo;
    }

    /**
     * Absolute path of the SQLite file (inside var_root). Null if var_root
     * is not configured (e.g. before installation).
     */
    public static function path()
    {
        if (self::$path !== null) {
            return self::$path;
        }
        global $cfg;
        if (empty($cfg['var_root'])) {
            return null;
        }
        self::$path = rtrim($cfg['var_root'], '/') . '/jirafeau.sqlite';
        return self::$path;
    }

    /**
     * True if the database file already exists on disk.
     */
    public static function exists()
    {
        $p = self::path();
        return $p !== null && file_exists($p);
    }

    /**
     * Ensures a file created in var_root is usable by both the web user and a
     * root cron process: group = data directory's group, mode 0660.
     */
    public static function shareWithDataGroup($file)
    {
        if (!file_exists($file)) {
            return;
        }
        $gid = @filegroup(dirname($file));
        if ($gid !== false && $gid !== filegroup($file)) {
            @chgrp($file, $gid);
        }
        @chmod($file, 0660);
    }

    /**
     * Idempotent schema creation. Safe to call on every boot.
     */
    private static function migrate(PDO $pdo)
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT "user",
                is_active INTEGER NOT NULL DEFAULT 1,
                quota_bytes INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                last_login_at INTEGER,
                created_by INTEGER
            );'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS user_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                link_name TEXT NOT NULL,
                delete_code TEXT,
                file_hash TEXT,
                crypt_key TEXT,
                original_name TEXT,
                mime_type TEXT,
                size_bytes INTEGER NOT NULL DEFAULT 0,
                has_password INTEGER NOT NULL DEFAULT 0,
                one_time INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL,
                expires_at INTEGER,
                is_deleted INTEGER NOT NULL DEFAULT 0
            );'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_files_user ON user_files(user_id);');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_files_link ON user_files(link_name);');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS app_settings (
                key TEXT PRIMARY KEY,
                value TEXT,
                type TEXT NOT NULL DEFAULT "string",
                updated_at INTEGER,
                updated_by INTEGER
            );'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                email TEXT,
                ip TEXT,
                action TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT "info",
                details TEXT,
                created_at INTEGER NOT NULL
            );'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_logs(created_at);');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_action ON audit_logs(action);');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS remember_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                selector TEXT NOT NULL UNIQUE,
                validator_hash TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                created_at INTEGER NOT NULL
            );'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_remember_selector ON remember_tokens(selector);');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_remember_user ON remember_tokens(user_id);');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS rate_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bucket TEXT NOT NULL,
                event_at INTEGER NOT NULL
            );'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rate_bucket ON rate_events(bucket, event_at);');
    }

    /* ---- Small query helpers ---- */

    public static function run($sql, $params = array())
    {
        $stmt = self::get()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function one($sql, $params = array())
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all($sql, $params = array())
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function value($sql, $params = array())
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function lastId()
    {
        return (int) self::get()->lastInsertId();
    }
}
