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
 * Very small sliding-window rate limiter backed by SQLite.
 *
 * A "bucket" is an arbitrary key such as "login_ip:1.2.3.4",
 * "login_email:a@b.c", "upload_user:5" or "email_user:5". Each attempt is one
 * row; counting rows within a time window gives the current rate.
 */
class JirafeauRateLimit
{
    /**
     * Records one event in a bucket.
     */
    public static function hit($bucket)
    {
        try {
            JirafeauDB::run(
                'INSERT INTO rate_events (bucket, event_at) VALUES (:b, :t)',
                array(':b' => $bucket, ':t' => time())
            );
        } catch (Exception $e) {
            // ignore
        }
    }

    /**
     * Number of events in a bucket within the last $windowSeconds.
     */
    public static function count($bucket, $windowSeconds)
    {
        try {
            return (int) JirafeauDB::value(
                'SELECT COUNT(*) FROM rate_events WHERE bucket = :b AND event_at >= :s',
                array(':b' => $bucket, ':s' => time() - (int) $windowSeconds)
            );
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * True if the bucket has reached $max events within the window.
     */
    public static function exceeded($bucket, $max, $windowSeconds)
    {
        if ((int) $max <= 0) {
            return false; // 0 = unlimited
        }
        return self::count($bucket, $windowSeconds) >= (int) $max;
    }

    /**
     * Clears a bucket (e.g. after a successful login).
     */
    public static function clear($bucket)
    {
        try {
            JirafeauDB::run('DELETE FROM rate_events WHERE bucket = :b', array(':b' => $bucket));
        } catch (Exception $e) {
            // ignore
        }
    }

    /**
     * Removes events older than $maxAgeSeconds across all buckets.
     */
    public static function purge($maxAgeSeconds = 86400)
    {
        try {
            $stmt = JirafeauDB::run(
                'DELETE FROM rate_events WHERE event_at < :c',
                array(':c' => time() - (int) $maxAgeSeconds)
            );
            return $stmt->rowCount();
        } catch (Exception $e) {
            return 0;
        }
    }
}
