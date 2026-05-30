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
 * Account session management: secure cookies, idle timeout, session rotation
 * and a "remember me" persistent login implemented with the
 * selector/validator pattern (the validator is never stored in clear).
 */
class JirafeauSession
{
    const REMEMBER_COOKIE = 'jirafeau_remember';

    /** True if HTTPS is in use (direct or via a trusted proxy). */
    public static function isHttps()
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        if (!empty($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        return false;
    }

    /**
     * Configures session cookie parameters from the administrable settings,
     * then starts the session. Must run before any output.
     */
    public static function boot()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Already started elsewhere; just enforce app-level rules.
            self::enforceIdleTimeout();
            self::maybeRememberLogin();
            return;
        }

        $secureSetting = 'auto';
        $sameSite = 'Lax';
        $lifetimeMin = 120;
        try {
            $secureSetting = JirafeauSettings::get('cookie_secure');
            $sameSite = JirafeauSettings::get('cookie_samesite');
            $lifetimeMin = (int) JirafeauSettings::get('session_lifetime_minutes');
        } catch (Exception $e) {
            // DB not ready (e.g. before installation): use safe defaults.
        }

        $secure = ($secureSetting === 'on') || ($secureSetting === 'auto' && self::isHttps());
        $lifetime = max(0, $lifetimeMin) * 60;

        $params = array(
            'lifetime' => $lifetime,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => in_array($sameSite, array('Lax', 'Strict'), true) ? $sameSite : 'Lax',
        );
        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params($params);
        } else {
            session_set_cookie_params($lifetime, '/; samesite=' . $params['samesite'], '', $secure, true);
        }

        session_start();

        self::enforceIdleTimeout();
        self::maybeRememberLogin();
    }

    /**
     * Drops account authentication if the session has been idle longer than
     * the configured lifetime (the vanilla admin/upload session flags are left
     * untouched to preserve existing behaviour).
     */
    private static function enforceIdleTimeout()
    {
        if (empty($_SESSION['account_user_id'])) {
            return;
        }
        $lifetimeMin = 120;
        try {
            $lifetimeMin = (int) JirafeauSettings::get('session_lifetime_minutes');
        } catch (Exception $e) {
        }
        $lifetime = max(1, $lifetimeMin) * 60;
        $last = isset($_SESSION['account_last_activity']) ? (int) $_SESSION['account_last_activity'] : 0;
        if ($last > 0 && (time() - $last) > $lifetime) {
            self::clearAccount();
            return;
        }
        $_SESSION['account_last_activity'] = time();
    }

    /**
     * Logs a user in: rotates the session id, stores identity, updates
     * last_login_at and (optionally) issues a remember-me cookie.
     */
    public static function login($user, $remember = false)
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            self::boot();
        }
        session_regenerate_id(true); // prevent session fixation
        $_SESSION['account_user_id'] = (int) $user['id'];
        $_SESSION['account_email'] = $user['email'];
        $_SESSION['account_role'] = $user['role'];
        $_SESSION['account_login_time'] = time();
        $_SESSION['account_last_activity'] = time();
        // Bridge to vanilla Jirafeau: a logged account is also an authorized
        // uploader, so the existing upload flow recognises it. user_auth_type
        // is set to a neutral value (not the password/IP constants) so the
        // vanilla upload-password logout form is not shown to account users.
        $_SESSION['user_auth'] = true;
        $_SESSION['user_auth_type'] = 0;

        JirafeauUser::touchLogin($user['id']);

        if ($remember && JirafeauSettings::get('remember_me_enabled')) {
            self::issueRememberToken((int) $user['id']);
        }
    }

    /**
     * Clears only the account-related session keys.
     */
    public static function clearAccount()
    {
        unset(
            $_SESSION['account_user_id'],
            $_SESSION['account_email'],
            $_SESSION['account_role'],
            $_SESSION['account_login_time'],
            $_SESSION['account_last_activity'],
            $_SESSION['user_auth'],
            $_SESSION['user_auth_type']
        );
    }

    /**
     * Full logout: clears account session and revokes the remember-me token.
     */
    public static function logout()
    {
        self::revokeRememberCookie();
        self::clearAccount();
    }

    /* ---- Remember-me (selector/validator) ---- */

    private static function issueRememberToken($userId)
    {
        $days = (int) JirafeauSettings::get('remember_me_lifetime_days');
        if ($days <= 0) {
            $days = 30;
        }
        $selector = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(32));
        $expires = time() + $days * 86400;

        JirafeauDB::run(
            'INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at, created_at)
             VALUES (:uid, :sel, :val, :exp, :now)',
            array(
                ':uid' => $userId,
                ':sel' => $selector,
                ':val' => hash('sha256', $validator),
                ':exp' => $expires,
                ':now' => time(),
            )
        );
        self::setRememberCookie($selector . ':' . $validator, $expires);
    }

    private static function setRememberCookie($value, $expires)
    {
        $params = array(
            'expires' => $expires,
            'path' => '/',
            'domain' => '',
            'secure' => self::isHttps() || JirafeauSettings::get('cookie_secure') === 'on',
            'httponly' => true,
            'samesite' => JirafeauSettings::get('cookie_samesite') === 'Strict' ? 'Strict' : 'Lax',
        );
        if (PHP_VERSION_ID >= 70300) {
            setcookie(self::REMEMBER_COOKIE, $value, $params);
        } else {
            setcookie(self::REMEMBER_COOKIE, $value, $expires, '/', '', $params['secure'], true);
        }
    }

    private static function revokeRememberCookie()
    {
        if (empty($_COOKIE[self::REMEMBER_COOKIE])) {
            return;
        }
        $parts = explode(':', $_COOKIE[self::REMEMBER_COOKIE], 2);
        if (count($parts) === 2) {
            try {
                JirafeauDB::run('DELETE FROM remember_tokens WHERE selector = :s', array(':s' => $parts[0]));
            } catch (Exception $e) {
            }
        }
        // Expire the cookie.
        if (PHP_VERSION_ID >= 70300) {
            setcookie(self::REMEMBER_COOKIE, '', array('expires' => time() - 3600, 'path' => '/'));
        } else {
            setcookie(self::REMEMBER_COOKIE, '', time() - 3600, '/');
        }
        unset($_COOKIE[self::REMEMBER_COOKIE]);
    }

    /**
     * If no account session is active but a valid remember-me cookie exists,
     * logs the user back in (and rotates the validator).
     */
    private static function maybeRememberLogin()
    {
        if (!empty($_SESSION['account_user_id'])) {
            return;
        }
        if (empty($_COOKIE[self::REMEMBER_COOKIE])) {
            return;
        }
        try {
            if (!JirafeauSettings::get('remember_me_enabled')) {
                self::revokeRememberCookie();
                return;
            }
        } catch (Exception $e) {
            return; // DB not ready
        }

        $parts = explode(':', $_COOKIE[self::REMEMBER_COOKIE], 2);
        if (count($parts) !== 2) {
            self::revokeRememberCookie();
            return;
        }
        list($selector, $validator) = $parts;
        $row = JirafeauDB::one(
            'SELECT * FROM remember_tokens WHERE selector = :s',
            array(':s' => $selector)
        );
        if (!$row || (int) $row['expires_at'] < time()) {
            self::revokeRememberCookie();
            return;
        }
        if (!hash_equals($row['validator_hash'], hash('sha256', $validator))) {
            // Possible theft: revoke this token.
            JirafeauDB::run('DELETE FROM remember_tokens WHERE selector = :s', array(':s' => $selector));
            self::revokeRememberCookie();
            return;
        }
        $user = JirafeauUser::find($row['user_id']);
        if (!$user || (int) $user['is_active'] !== 1) {
            JirafeauDB::run('DELETE FROM remember_tokens WHERE selector = :s', array(':s' => $selector));
            self::revokeRememberCookie();
            return;
        }
        // Rotate the validator and re-establish the session.
        $newValidator = bin2hex(random_bytes(32));
        JirafeauDB::run(
            'UPDATE remember_tokens SET validator_hash = :v WHERE selector = :s',
            array(':v' => hash('sha256', $newValidator), ':s' => $selector)
        );
        self::setRememberCookie($selector . ':' . $newValidator, (int) $row['expires_at']);

        session_regenerate_id(true);
        $_SESSION['account_user_id'] = (int) $user['id'];
        $_SESSION['account_email'] = $user['email'];
        $_SESSION['account_role'] = $user['role'];
        $_SESSION['account_login_time'] = time();
        $_SESSION['account_last_activity'] = time();
        JirafeauUser::touchLogin($user['id']);

        if (class_exists('JirafeauAudit')) {
            JirafeauAudit::log('login_remember', 'success', 'Reconnexion via "Se souvenir de moi"', $user);
        }
    }

    /** Purges expired remember-me tokens. */
    public static function purgeExpiredTokens()
    {
        try {
            $stmt = JirafeauDB::run('DELETE FROM remember_tokens WHERE expires_at < :t', array(':t' => time()));
            return $stmt->rowCount();
        } catch (Exception $e) {
            return 0;
        }
    }
}
