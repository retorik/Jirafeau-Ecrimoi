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
 * Symmetric encryption for sensitive settings (e.g. the SMTP password).
 *
 * The secret key is stored in a dedicated file inside var_root (mode 0600),
 * NOT inside the database. This way, a database dump alone (e.g. through a SQL
 * injection) does not expose the SMTP password: the attacker would also need
 * filesystem read access to var_root.
 *
 * Uses libsodium (sodium_crypto_secretbox) when available, which ships with
 * PHP >= 7.2. A clear exception is thrown otherwise so the admin knows the
 * SMTP password cannot be stored encrypted.
 */
class JirafeauCrypt
{
    /** @var string|null raw 32-byte key */
    private static $key = null;

    /** Whether encryption is available in this environment. */
    public static function available()
    {
        return function_exists('sodium_crypto_secretbox');
    }

    /**
     * Path of the key file inside var_root.
     */
    private static function keyPath()
    {
        global $cfg;
        if (empty($cfg['var_root'])) {
            return null;
        }
        return rtrim($cfg['var_root'], '/') . '/secret.key';
    }

    /**
     * Loads (or generates once) the 32-byte secret key.
     */
    private static function key()
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $path = self::keyPath();
        if ($path === null) {
            throw new RuntimeException('var_root not configured; cannot access encryption key.');
        }
        if (file_exists($path)) {
            $raw = file_get_contents($path);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                throw new RuntimeException('Invalid encryption key file: ' . $path);
            }
            self::$key = $raw;
            return self::$key;
        }
        // Generate on first use.
        $raw = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        if (file_put_contents($path, $raw) === false) {
            throw new RuntimeException('Cannot write encryption key file: ' . $path);
        }
        // Readable by both the web user and a root cron (same data group),
        // private to others. See JirafeauDB::shareWithDataGroup().
        if (class_exists('JirafeauDB')) {
            JirafeauDB::shareWithDataGroup($path);
        } else {
            @chmod($path, 0600);
        }
        self::$key = $raw;
        return self::$key;
    }

    /**
     * Encrypts a plaintext string. Returns a base64 token (nonce + ciphertext).
     */
    public static function encrypt($plaintext)
    {
        if (!self::available()) {
            throw new RuntimeException('libsodium is not available; cannot encrypt.');
        }
        if ($plaintext === '' || $plaintext === null) {
            return '';
        }
        $key = self::key();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
        sodium_memzero($key);
        return base64_encode($nonce . $cipher);
    }

    /**
     * Decrypts a token produced by encrypt(). Returns '' on empty input,
     * false on failure.
     */
    public static function decrypt($token)
    {
        if (!self::available()) {
            throw new RuntimeException('libsodium is not available; cannot decrypt.');
        }
        if ($token === '' || $token === null) {
            return '';
        }
        $raw = base64_decode($token, true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return false;
        }
        $key = self::key();
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        sodium_memzero($key);
        return $plain;
    }
}
