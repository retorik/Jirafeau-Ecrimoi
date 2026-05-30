<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension.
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
 * Association between Jirafeau links and the user who created them.
 *
 * Vanilla Jirafeau has no notion of file ownership; this table provides it
 * WITHOUT modifying the on-disk "link" file format, so existing/legacy links
 * remain fully compatible (they are simply not tracked here).
 */
class JirafeauUserFiles
{
    /**
     * Records an uploaded link for a user.
     */
    public static function register($userId, array $meta)
    {
        JirafeauDB::run(
            'INSERT INTO user_files
                (user_id, link_name, delete_code, file_hash, crypt_key, original_name, mime_type,
                 size_bytes, has_password, one_time, created_at, expires_at, is_deleted)
             VALUES
                (:uid, :link, :dc, :hash, :ck, :name, :mime, :size, :pwd, :ot, :created, :exp, 0)',
            array(
                ':uid'     => (int) $userId,
                ':link'    => $meta['link_name'],
                ':dc'      => isset($meta['delete_code']) ? $meta['delete_code'] : null,
                ':hash'    => isset($meta['file_hash']) ? $meta['file_hash'] : null,
                ':ck'      => isset($meta['crypt_key']) ? $meta['crypt_key'] : null,
                ':name'    => isset($meta['original_name']) ? $meta['original_name'] : '',
                ':mime'    => isset($meta['mime_type']) ? $meta['mime_type'] : '',
                ':size'    => (int) (isset($meta['size_bytes']) ? $meta['size_bytes'] : 0),
                ':pwd'     => !empty($meta['has_password']) ? 1 : 0,
                ':ot'      => !empty($meta['one_time']) ? 1 : 0,
                ':created' => time(),
                ':exp'     => isset($meta['expires_at']) ? (int) $meta['expires_at'] : null,
            )
        );
        return JirafeauDB::lastId();
    }

    /** All non-deleted files owned by a user (most recent first). */
    public static function listForUser($userId)
    {
        return JirafeauDB::all(
            'SELECT * FROM user_files WHERE user_id = :uid AND is_deleted = 0 ORDER BY created_at DESC, id DESC',
            array(':uid' => (int) $userId)
        );
    }

    /** A single tracked file, by its internal id. */
    public static function find($id)
    {
        return JirafeauDB::one('SELECT * FROM user_files WHERE id = :id', array(':id' => (int) $id));
    }

    /** A tracked file by its Jirafeau link name. */
    public static function findByLink($link)
    {
        return JirafeauDB::one(
            'SELECT * FROM user_files WHERE link_name = :l AND is_deleted = 0',
            array(':l' => $link)
        );
    }

    /**
     * Returns the file row only if it belongs to $userId, else null.
     * Central ownership check (server-side authorization).
     */
    public static function findOwned($id, $userId)
    {
        return JirafeauDB::one(
            'SELECT * FROM user_files WHERE id = :id AND user_id = :uid AND is_deleted = 0',
            array(':id' => (int) $id, ':uid' => (int) $userId)
        );
    }

    /** Used storage in bytes for a user (non-deleted tracked files). */
    public static function usedBytes($userId)
    {
        return (int) JirafeauDB::value(
            'SELECT COALESCE(SUM(size_bytes), 0) FROM user_files WHERE user_id = :uid AND is_deleted = 0',
            array(':uid' => (int) $userId)
        );
    }

    /** Number of active files for a user. */
    public static function countForUser($userId)
    {
        return (int) JirafeauDB::value(
            'SELECT COUNT(*) FROM user_files WHERE user_id = :uid AND is_deleted = 0',
            array(':uid' => (int) $userId)
        );
    }

    /** Marks a tracked file as deleted (after the link itself is removed). */
    public static function markDeleted($id)
    {
        JirafeauDB::run(
            'UPDATE user_files SET is_deleted = 1 WHERE id = :id',
            array(':id' => (int) $id)
        );
    }

    /** Marks a tracked file deleted by link name (used by cleanup/expiry). */
    public static function markDeletedByLink($link)
    {
        JirafeauDB::run(
            'UPDATE user_files SET is_deleted = 1 WHERE link_name = :l',
            array(':l' => $link)
        );
    }

    public static function updateExpiration($id, $expiresAt)
    {
        JirafeauDB::run(
            'UPDATE user_files SET expires_at = :e WHERE id = :id',
            array(':e' => (int) $expiresAt, ':id' => (int) $id)
        );
    }

    public static function updateHasPassword($id, $hasPassword)
    {
        JirafeauDB::run(
            'UPDATE user_files SET has_password = :p WHERE id = :id',
            array(':p' => $hasPassword ? 1 : 0, ':id' => (int) $id)
        );
    }

    /* ---- Aggregate statistics (admin) ---- */

    public static function totalActiveFiles()
    {
        return (int) JirafeauDB::value('SELECT COUNT(*) FROM user_files WHERE is_deleted = 0');
    }

    public static function totalStoredBytes()
    {
        return (int) JirafeauDB::value('SELECT COALESCE(SUM(size_bytes),0) FROM user_files WHERE is_deleted = 0');
    }

    public static function uploadsSince($since)
    {
        return (int) JirafeauDB::value(
            'SELECT COUNT(*) FROM user_files WHERE created_at >= :s',
            array(':s' => (int) $since)
        );
    }

    /** Per-user usage breakdown for the admin stats page. */
    public static function perUserUsage()
    {
        return JirafeauDB::all(
            'SELECT u.id, u.email, u.quota_bytes,
                    COALESCE(SUM(CASE WHEN f.is_deleted = 0 THEN f.size_bytes ELSE 0 END), 0) AS used_bytes,
                    COALESCE(SUM(CASE WHEN f.is_deleted = 0 THEN 1 ELSE 0 END), 0) AS file_count
             FROM users u
             LEFT JOIN user_files f ON f.user_id = u.id
             GROUP BY u.id, u.email, u.quota_bytes
             ORDER BY used_bytes DESC'
        );
    }
}
