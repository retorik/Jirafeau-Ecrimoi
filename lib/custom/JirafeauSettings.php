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
 * Administrable settings store.
 *
 * All options that the cahier des charges requires to be editable from the web
 * UI live here, persisted in the SQLite `app_settings` table. NOTHING is stored
 * in `.env`. config.local.php keeps only infrastructure values (web_root,
 * var_root, style, ...).
 *
 * The registry below is the single source of truth: it defines every key, its
 * type and its default value, and it also drives the admin "Configuration"
 * page rendering and server-side validation.
 *
 * Types:
 *   - 'bool'   : stored as "0"/"1"
 *   - 'int'    : stored as integer string
 *   - 'string' : free text
 *   - 'enum'   : string constrained to a set of choices (see 'choices')
 *   - 'text'   : multi-line string
 *   - 'secret' : encrypted at rest via JirafeauCrypt, never echoed back
 */
class JirafeauSettings
{
    /** @var array|null in-memory cache of resolved values */
    private static $cache = null;

    /**
     * Registry of all administrable settings.
     * 1 GB default quota = 1073741824 bytes.
     */
    public static function registry()
    {
        return array(
            // --- General ---
            'service_name'                 => array('type' => 'string', 'default' => '',        'section' => 'general'),
            'public_url'                   => array('type' => 'string', 'default' => '',        'section' => 'general'),
            'source_code_url'              => array('type' => 'string', 'default' => '',        'section' => 'general'),
            'maintenance_mode'             => array('type' => 'bool',   'default' => false,     'section' => 'maintenance'),
            'maintenance_message'          => array('type' => 'text',   'default' => '',        'section' => 'maintenance'),
            'maintenance_allow_downloads'  => array('type' => 'bool',   'default' => true,      'section' => 'maintenance'),

            // --- Upload ---
            'anonymous_upload_enabled'     => array('type' => 'bool',   'default' => false,     'section' => 'upload'),
            'global_max_upload_size_mb'    => array('type' => 'int',    'default' => 0,         'section' => 'upload'),
            'allow_password_protection'    => array('type' => 'bool',   'default' => true,      'section' => 'upload'),
            'allow_one_time'               => array('type' => 'bool',   'default' => true,      'section' => 'upload'),
            'default_availability'         => array('type' => 'string', 'default' => 'month',   'section' => 'upload'),
            'require_login_for_download'   => array('type' => 'bool',   'default' => false,     'section' => 'security'),

            // --- Quotas ---
            'default_quota_bytes'          => array('type' => 'int',    'default' => 1073741824, 'section' => 'quotas'),

            // --- Sessions & cookies ---
            'session_lifetime_minutes'     => array('type' => 'int',    'default' => 120,       'section' => 'sessions'),
            'remember_me_enabled'          => array('type' => 'bool',   'default' => true,      'section' => 'sessions'),
            'remember_me_lifetime_days'    => array('type' => 'int',    'default' => 30,        'section' => 'sessions'),
            'cookie_secure'                => array('type' => 'enum',   'default' => 'auto',    'section' => 'sessions', 'choices' => array('auto', 'on', 'off')),
            'cookie_samesite'              => array('type' => 'enum',   'default' => 'Lax',     'section' => 'sessions', 'choices' => array('Lax', 'Strict')),

            // --- Security / password policy / anti-bruteforce ---
            'password_min_length'          => array('type' => 'int',    'default' => 12,        'section' => 'security'),
            'password_require_upper'       => array('type' => 'bool',   'default' => true,      'section' => 'security'),
            'password_require_lower'       => array('type' => 'bool',   'default' => true,      'section' => 'security'),
            'password_require_digit'       => array('type' => 'bool',   'default' => true,      'section' => 'security'),
            'password_require_special'     => array('type' => 'bool',   'default' => true,      'section' => 'security'),
            'login_max_attempts'           => array('type' => 'int',    'default' => 5,         'section' => 'security'),
            'login_block_minutes'          => array('type' => 'int',    'default' => 15,        'section' => 'security'),
            'login_attempt_window_minutes' => array('type' => 'int',    'default' => 15,        'section' => 'security'),
            'uploads_per_hour'             => array('type' => 'int',    'default' => 0,         'section' => 'security'),
            'emails_per_hour'              => array('type' => 'int',    'default' => 20,        'section' => 'security'),
            'security_headers_enabled'     => array('type' => 'bool',   'default' => true,      'section' => 'security'),
            'csp_enabled'                  => array('type' => 'bool',   'default' => false,     'section' => 'security'),

            // --- SMTP ---
            'smtp_enabled'                 => array('type' => 'bool',   'default' => false,     'section' => 'smtp'),
            'smtp_host'                    => array('type' => 'string', 'default' => '',        'section' => 'smtp'),
            'smtp_port'                    => array('type' => 'int',    'default' => 587,       'section' => 'smtp'),
            'smtp_security'                => array('type' => 'enum',   'default' => 'starttls','section' => 'smtp', 'choices' => array('none', 'tls', 'starttls', 'ssl')),
            'smtp_username'                => array('type' => 'string', 'default' => '',        'section' => 'smtp'),
            'smtp_password'                => array('type' => 'secret', 'default' => '',        'section' => 'smtp'),
            'smtp_from_email'              => array('type' => 'string', 'default' => '',        'section' => 'smtp'),
            'smtp_from_name'               => array('type' => 'string', 'default' => 'Jirafeau','section' => 'smtp'),
            'smtp_subject'                 => array('type' => 'string', 'default' => '{{file_name}} - fichier partagé', 'section' => 'smtp'),
            'smtp_template_html'           => array('type' => 'text',   'default' => '', 'section' => 'smtp'),
            'smtp_template_text'           => array('type' => 'text',   'default' => '', 'section' => 'smtp'),

            // --- Cleanup / logs ---
            'log_retention_days'           => array('type' => 'int',    'default' => 90,        'section' => 'cleanup'),
        );
    }

    /**
     * Default value for a key (from registry).
     */
    public static function getDefault($key)
    {
        $reg = self::registry();
        return isset($reg[$key]) ? $reg[$key]['default'] : null;
    }

    /**
     * Loads all stored settings into the cache.
     */
    private static function load()
    {
        if (self::$cache !== null) {
            return;
        }
        self::$cache = array();
        try {
            $rows = JirafeauDB::all('SELECT key, value, type FROM app_settings');
        } catch (Exception $e) {
            $rows = array();
        }
        foreach ($rows as $row) {
            self::$cache[$row['key']] = $row;
        }
    }

    /**
     * Casts a stored string value to its PHP type.
     */
    private static function cast($type, $raw)
    {
        switch ($type) {
            case 'bool':
                return $raw === '1' || $raw === 1 || $raw === true;
            case 'int':
                return (int) $raw;
            case 'secret':
                if ($raw === '' || $raw === null) {
                    return '';
                }
                $d = JirafeauCrypt::decrypt($raw);
                return $d === false ? '' : $d;
            default:
                return (string) $raw;
        }
    }

    /**
     * Returns a setting's resolved value (stored value or registry default).
     */
    public static function get($key)
    {
        $reg = self::registry();
        if (!isset($reg[$key])) {
            return null;
        }
        self::load();
        if (isset(self::$cache[$key]) && self::$cache[$key]['value'] !== null) {
            return self::cast($reg[$key]['type'], self::$cache[$key]['value']);
        }
        return $reg[$key]['default'];
    }

    /**
     * True if a secret (e.g. SMTP password) has been configured.
     */
    public static function hasSecret($key)
    {
        self::load();
        return isset(self::$cache[$key]) && self::$cache[$key]['value'] !== null && self::$cache[$key]['value'] !== '';
    }

    /**
     * Persists a setting. Validates against the registry type.
     * For 'secret', the value is encrypted at rest.
     */
    public static function set($key, $value, $updatedBy = null)
    {
        $reg = self::registry();
        if (!isset($reg[$key])) {
            throw new InvalidArgumentException('Unknown setting: ' . $key);
        }
        $type = $reg[$key]['type'];

        switch ($type) {
            case 'bool':
                $stored = ($value === true || $value === '1' || $value === 1 || $value === 'on') ? '1' : '0';
                break;
            case 'int':
                $stored = (string) max(0, (int) $value);
                break;
            case 'enum':
                $choices = isset($reg[$key]['choices']) ? $reg[$key]['choices'] : array();
                if (!in_array($value, $choices, true)) {
                    throw new InvalidArgumentException('Invalid value for ' . $key);
                }
                $stored = (string) $value;
                break;
            case 'secret':
                // Empty value means "keep current"; caller must handle explicit clearing.
                $stored = ($value === '' || $value === null) ? '' : JirafeauCrypt::encrypt((string) $value);
                break;
            default:
                $stored = (string) $value;
        }

        JirafeauDB::run(
            'INSERT INTO app_settings (key, value, type, updated_at, updated_by)
             VALUES (:k, :v, :t, :u, :b)
             ON CONFLICT(key) DO UPDATE SET value = :v, type = :t, updated_at = :u, updated_by = :b',
            array(':k' => $key, ':v' => $stored, ':t' => $type, ':u' => time(), ':b' => $updatedBy)
        );
        self::$cache = null; // invalidate
    }

    /**
     * Clears a secret value (e.g. remove SMTP password).
     */
    public static function clearSecret($key, $updatedBy = null)
    {
        JirafeauDB::run(
            'INSERT INTO app_settings (key, value, type, updated_at, updated_by)
             VALUES (:k, "", "secret", :u, :b)
             ON CONFLICT(key) DO UPDATE SET value = "", updated_at = :u, updated_by = :b',
            array(':k' => $key, ':u' => time(), ':b' => $updatedBy)
        );
        self::$cache = null;
    }

    /**
     * Overrides relevant vanilla-Jirafeau $cfg values with the administrable
     * settings so the existing code transparently honours them.
     */
    public static function applyToConfig(&$cfg)
    {
        // Upload size: a UI value > 0 overrides config.local.php.
        $maxMb = (int) self::get('global_max_upload_size_mb');
        if ($maxMb > 0) {
            $cfg['maximal_upload_size'] = $maxMb;
        }
        // Default expiration.
        $avail = self::get('default_availability');
        if (!empty($avail) && isset($cfg['availabilities'][$avail]) && $cfg['availabilities'][$avail]) {
            $cfg['availability_default'] = $avail;
        }
        // One-time download availability.
        $cfg['one_time_download'] = (bool) self::get('allow_one_time') && $cfg['one_time_download'];
        // Service title fallback.
        $name = self::get('service_name');
        if (!empty($name) && empty($cfg['title'])) {
            $cfg['title'] = $name;
        }
    }
}
