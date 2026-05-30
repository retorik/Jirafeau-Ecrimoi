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
 * Lightweight activity log.
 *
 * Records the important actions required by the cahier des charges (logins,
 * uploads, deletions, settings changes, SMTP events, anti-bruteforce blocks...).
 * Never stores passwords or other secrets.
 */
class JirafeauAudit
{
    /**
     * Records an event.
     *
     * @param string      $action  e.g. 'login', 'login_failed', 'upload', 'user_create'
     * @param string      $status  'success' | 'failure' | 'info'
     * @param string      $details short human-readable context (no secrets!)
     * @param array|null  $user    optional user row (id/email) acting
     */
    public static function log($action, $status = 'info', $details = '', $user = null)
    {
        try {
            $userId = null;
            $email = null;
            if (is_array($user)) {
                $userId = isset($user['id']) ? (int) $user['id'] : null;
                $email = isset($user['email']) ? $user['email'] : null;
            } elseif (function_exists('jirafeau_current_user')) {
                $cu = jirafeau_current_user();
                if ($cu) {
                    $userId = (int) $cu['id'];
                    $email = $cu['email'];
                }
            }
            JirafeauDB::run(
                'INSERT INTO audit_logs (user_id, email, ip, action, status, details, created_at)
                 VALUES (:uid, :email, :ip, :action, :status, :details, :ts)',
                array(
                    ':uid' => $userId,
                    ':email' => $email,
                    ':ip' => self::ip(),
                    ':action' => $action,
                    ':status' => $status,
                    ':details' => mb_substr((string) $details, 0, 1000),
                    ':ts' => time(),
                )
            );
        } catch (Exception $e) {
            // Never let logging break the request.
        }
    }

    private static function ip()
    {
        global $cfg;
        if (function_exists('get_ip_address') && is_array($cfg)) {
            return get_ip_address($cfg);
        }
        return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }

    /**
     * Returns recent log entries (most recent first).
     */
    public static function recent($limit = 200, $action = null)
    {
        $limit = max(1, min(2000, (int) $limit));
        if ($action) {
            return JirafeauDB::all(
                'SELECT * FROM audit_logs WHERE action = :a ORDER BY created_at DESC, id DESC LIMIT ' . $limit,
                array(':a' => $action)
            );
        }
        return JirafeauDB::all('SELECT * FROM audit_logs ORDER BY created_at DESC, id DESC LIMIT ' . $limit);
    }

    /**
     * Counts events for a given action since a timestamp.
     */
    public static function countSince($action, $since)
    {
        return (int) JirafeauDB::value(
            'SELECT COUNT(*) FROM audit_logs WHERE action = :a AND created_at >= :s',
            array(':a' => $action, ':s' => (int) $since)
        );
    }

    /**
     * Deletes log entries older than $days. Returns the number deleted.
     */
    public static function purge($days)
    {
        $days = (int) $days;
        if ($days <= 0) {
            return 0;
        }
        $cutoff = time() - $days * 86400;
        $stmt = JirafeauDB::run('DELETE FROM audit_logs WHERE created_at < :c', array(':c' => $cutoff));
        return $stmt->rowCount();
    }
}
