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
 * User accounts: creation, lookup, authentication and password policy.
 *
 * Passwords are hashed with password_hash(PASSWORD_DEFAULT). The login is
 * always an e-mail address. Roles are limited to 'admin' and 'user'.
 */
class JirafeauUser
{
    const ROLE_ADMIN = 'admin';
    const ROLE_USER = 'user';

    /* ---- Counting / existence ---- */

    public static function count()
    {
        try {
            return (int) JirafeauDB::value('SELECT COUNT(*) FROM users');
        } catch (Exception $e) {
            return 0;
        }
    }

    public static function adminCount()
    {
        try {
            return (int) JirafeauDB::value(
                'SELECT COUNT(*) FROM users WHERE role = :r AND is_active = 1',
                array(':r' => self::ROLE_ADMIN)
            );
        } catch (Exception $e) {
            return 0;
        }
    }

    /** True while no account exists yet (drives the first-run wizard). */
    public static function noUsersYet()
    {
        return self::count() === 0;
    }

    /* ---- Lookup ---- */

    public static function find($id)
    {
        return JirafeauDB::one('SELECT * FROM users WHERE id = :id', array(':id' => (int) $id));
    }

    public static function findByEmail($email)
    {
        return JirafeauDB::one(
            'SELECT * FROM users WHERE email = :e',
            array(':e' => self::normalizeEmail($email))
        );
    }

    public static function all($order = 'email')
    {
        $allowed = array('email', 'created_at', 'last_login_at', 'role');
        if (!in_array($order, $allowed, true)) {
            $order = 'email';
        }
        return JirafeauDB::all('SELECT * FROM users ORDER BY ' . $order . ' ASC');
    }

    /* ---- Validation helpers ---- */

    public static function normalizeEmail($email)
    {
        return strtolower(trim((string) $email));
    }

    public static function isValidEmail($email)
    {
        return filter_var(self::normalizeEmail($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Validates a password against the administrable policy.
     * Returns an array of human-readable error keys (empty = valid).
     */
    public static function passwordPolicyErrors($password)
    {
        $errors = array();
        $min = (int) JirafeauSettings::get('password_min_length');
        if (strlen($password) < $min) {
            $errors[] = sprintf('Le mot de passe doit comporter au moins %d caractères.', $min);
        }
        if (JirafeauSettings::get('password_require_upper') && !preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Le mot de passe doit contenir au moins une majuscule.';
        }
        if (JirafeauSettings::get('password_require_lower') && !preg_match('/[a-z]/', $password)) {
            $errors[] = 'Le mot de passe doit contenir au moins une minuscule.';
        }
        if (JirafeauSettings::get('password_require_digit') && !preg_match('/[0-9]/', $password)) {
            $errors[] = 'Le mot de passe doit contenir au moins un chiffre.';
        }
        if (JirafeauSettings::get('password_require_special') && !preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'Le mot de passe doit contenir au moins un caractère spécial.';
        }
        return $errors;
    }

    /* ---- Mutations ---- */

    /**
     * Creates a user. Throws InvalidArgumentException on validation error.
     *
     * @return int new user id
     */
    public static function create($email, $password, $role = self::ROLE_USER, $quotaBytes = 0, $createdBy = null, $isActive = true)
    {
        $email = self::normalizeEmail($email);
        if (!self::isValidEmail($email)) {
            throw new InvalidArgumentException('Adresse email invalide.');
        }
        if (self::findByEmail($email)) {
            throw new InvalidArgumentException('Cette adresse email existe déjà.');
        }
        $policy = self::passwordPolicyErrors($password);
        if (!empty($policy)) {
            throw new InvalidArgumentException(implode(' ', $policy));
        }
        if ($role !== self::ROLE_ADMIN && $role !== self::ROLE_USER) {
            $role = self::ROLE_USER;
        }
        $now = time();
        JirafeauDB::run(
            'INSERT INTO users (email, password_hash, role, is_active, quota_bytes, created_at, updated_at, created_by)
             VALUES (:e, :p, :r, :a, :q, :c, :u, :b)',
            array(
                ':e' => $email,
                ':p' => password_hash($password, PASSWORD_DEFAULT),
                ':r' => $role,
                ':a' => $isActive ? 1 : 0,
                ':q' => (int) $quotaBytes,
                ':c' => $now,
                ':u' => $now,
                ':b' => $createdBy,
            )
        );
        return JirafeauDB::lastId();
    }

    public static function setActive($id, $active)
    {
        JirafeauDB::run(
            'UPDATE users SET is_active = :a, updated_at = :u WHERE id = :id',
            array(':a' => $active ? 1 : 0, ':u' => time(), ':id' => (int) $id)
        );
    }

    public static function setRole($id, $role)
    {
        if ($role !== self::ROLE_ADMIN && $role !== self::ROLE_USER) {
            throw new InvalidArgumentException('Rôle invalide.');
        }
        JirafeauDB::run(
            'UPDATE users SET role = :r, updated_at = :u WHERE id = :id',
            array(':r' => $role, ':u' => time(), ':id' => (int) $id)
        );
    }

    public static function setQuota($id, $quotaBytes)
    {
        JirafeauDB::run(
            'UPDATE users SET quota_bytes = :q, updated_at = :u WHERE id = :id',
            array(':q' => (int) $quotaBytes, ':u' => time(), ':id' => (int) $id)
        );
    }

    /**
     * Sets a new password after validating the policy.
     */
    public static function setPassword($id, $password)
    {
        $policy = self::passwordPolicyErrors($password);
        if (!empty($policy)) {
            throw new InvalidArgumentException(implode(' ', $policy));
        }
        JirafeauDB::run(
            'UPDATE users SET password_hash = :p, updated_at = :u WHERE id = :id',
            array(':p' => password_hash($password, PASSWORD_DEFAULT), ':u' => time(), ':id' => (int) $id)
        );
    }

    public static function touchLogin($id)
    {
        JirafeauDB::run(
            'UPDATE users SET last_login_at = :t WHERE id = :id',
            array(':t' => time(), ':id' => (int) $id)
        );
    }

    public static function delete($id)
    {
        JirafeauDB::run('DELETE FROM users WHERE id = :id', array(':id' => (int) $id));
    }

    /* ---- Authentication ---- */

    /**
     * Verifies credentials. Returns the user row on success, or null.
     * Does NOT distinguish "unknown email" from "bad password" (caller shows
     * a generic message). Transparently rehashes if the algorithm changed.
     */
    public static function verify($email, $password)
    {
        $user = self::findByEmail($email);
        if (!$user) {
            // Constant-ish time: still run a hash to limit user enumeration timing.
            password_verify($password, '$2y$10$usesomesillystringforsalt00000000000000000000000000000');
            return null;
        }
        if (!password_verify($password, $user['password_hash'])) {
            return null;
        }
        if ((int) $user['is_active'] !== 1) {
            return null; // inactive accounts cannot log in
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            JirafeauDB::run(
                'UPDATE users SET password_hash = :p WHERE id = :id',
                array(':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => (int) $user['id'])
            );
        }
        return $user;
    }

    /**
     * Effective quota in bytes for a user: their own quota or, if 0, the
     * administrable global default.
     */
    public static function effectiveQuota($user)
    {
        $q = is_array($user) ? (int) $user['quota_bytes'] : (int) $user;
        if ($q > 0) {
            return $q;
        }
        return (int) JirafeauSettings::get('default_quota_bytes');
    }
}
