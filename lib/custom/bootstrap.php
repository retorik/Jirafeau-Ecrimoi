<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — bootstrap.
 *
 *  Loaded at the end of lib/settings.php (after $cfg is built but before
 *  lib/functions.php). It wires up the custom modules and exposes a small set
 *  of global helper functions used across the app. It must NOT call functions
 *  defined in lib/functions.php at load time (that file is required later).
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

if (!defined('JIRAFEAU_ROOT')) {
    exit;
}

$customDir = JIRAFEAU_ROOT . 'lib/custom/';
require_once($customDir . 'JirafeauDB.php');
require_once($customDir . 'JirafeauCrypt.php');
require_once($customDir . 'JirafeauSettings.php');
require_once($customDir . 'JirafeauAudit.php');
require_once($customDir . 'JirafeauRateLimit.php');
require_once($customDir . 'JirafeauUser.php');
require_once($customDir . 'JirafeauUserFiles.php');
require_once($customDir . 'JirafeauSession.php');
require_once($customDir . 'JirafeauMailer.php');

/**
 * True when the database backend is usable (var_root configured + pdo_sqlite).
 */
function jirafeau_db_ready()
{
    global $cfg;
    if (empty($cfg['var_root']) || empty($cfg['installation_done'])) {
        return false;
    }
    if (!extension_loaded('pdo_sqlite')) {
        return false;
    }
    try {
        JirafeauDB::get();
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Apply administrable settings on top of $cfg so vanilla Jirafeau honours them.
 * Safe no-op when the DB is not ready yet.
 */
function jirafeau_apply_custom_settings()
{
    global $cfg;
    if (!jirafeau_db_ready()) {
        return;
    }
    try {
        JirafeauSettings::applyToConfig($cfg);
    } catch (Exception $e) {
        // ignore
    }
}

/* ---- Account helpers ---- */

/**
 * Returns the currently logged-in account (user row) or null.
 * Result is cached per request.
 */
function jirafeau_current_user()
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }
    $cached = null;
    if (empty($_SESSION['account_user_id'])) {
        return null;
    }
    if (!jirafeau_db_ready()) {
        return null;
    }
    $u = JirafeauUser::find($_SESSION['account_user_id']);
    if (!$u || (int) $u['is_active'] !== 1) {
        // Account disabled/removed mid-session: drop it.
        JirafeauSession::clearAccount();
        return null;
    }
    $cached = $u;
    return $cached;
}

function jirafeau_is_logged()
{
    return jirafeau_current_user() !== null;
}

function jirafeau_is_admin()
{
    $u = jirafeau_current_user();
    return $u !== null && $u['role'] === JirafeauUser::ROLE_ADMIN;
}

/** True if accounts have been set up (at least one user exists). */
function jirafeau_accounts_ready()
{
    if (!jirafeau_db_ready()) {
        return false;
    }
    return JirafeauUser::count() > 0;
}

/* ---- Access control ---- */

/**
 * Sends standard security headers (configurable). Call before output.
 */
function jirafeau_send_security_headers()
{
    if (headers_sent()) {
        return;
    }
    if (!jirafeau_db_ready()) {
        return;
    }
    try {
        if (!JirafeauSettings::get('security_headers_enabled')) {
            return;
        }
    } catch (Exception $e) {
        return;
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer-when-downgrade');
    if (JirafeauSettings::get('csp_enabled')) {
        // Deliberately permissive (inline scripts/styles are used by Jirafeau).
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; "
             . "style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; "
             . "object-src 'none'; base-uri 'self'; frame-ancestors 'none'");
    }
}

/* ---- CSRF (synchronizer token) ---- */

function jirafeau_csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function jirafeau_csrf_field()
{
    return '<input type="hidden" name="csrf" value="' . jirafeau_csrf_token() . '"/>';
}

/**
 * Validates the CSRF token from a POST request. Returns bool.
 */
function jirafeau_csrf_check()
{
    if (empty($_SESSION['csrf_token']) || empty($_POST['csrf'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $_POST['csrf']);
}

/** Aborts the request with a 403 if CSRF validation fails (for POST). */
function jirafeau_csrf_guard()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    if (!jirafeau_csrf_check()) {
        http_response_code(403);
        die('Invalid CSRF token.');
    }
}

/**
 * Returns a safe, local-only redirect target taken from ?next=, defaulting to
 * the home page. Prevents open-redirects (no scheme, no host, no backslashes).
 */
function jirafeau_safe_next($default = './')
{
    if (empty($_GET['next'])) {
        return $default;
    }
    $next = (string) $_GET['next'];
    if ($next === '' || $next[0] !== '/' && strpos($next, '://') !== false) {
        return $default;
    }
    // Disallow protocol-relative ("//host") and any host/scheme.
    if (strpos($next, '//') !== false || strpos($next, '\\') !== false || strpos($next, ':') !== false) {
        return $default;
    }
    // Keep it to known local pages only.
    $allowed = array('index.php', 'files.php', 'profile.php', 'admin.php', './');
    $base = strtok($next, '?');
    if ($base !== './' && !in_array(basename($base), $allowed, true)) {
        return $default;
    }
    return $next;
}

/* ---- Maintenance mode ---- */

function jirafeau_maintenance_active()
{
    if (!jirafeau_db_ready()) {
        return false;
    }
    try {
        return (bool) JirafeauSettings::get('maintenance_mode');
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Boots the secure account session. Call from entry pages instead of the bare
 * session_start(). Falls back to a plain session if the custom layer fails.
 */
function jirafeau_session_boot()
{
    try {
        JirafeauSession::boot();
    } catch (Exception $e) {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
    }
}

/* ---- Upload gating, quota & ownership helpers ---- */

/** Account id of the logged-in uploader, or null. */
function jirafeau_account_id()
{
    $u = jirafeau_current_user();
    return $u ? (int) $u['id'] : null;
}

/** True if the admin allows uploads without an account. */
function jirafeau_anonymous_upload_enabled()
{
    if (!jirafeau_db_ready()) {
        return true; // pre-setup: behave like vanilla Jirafeau
    }
    try {
        return (bool) JirafeauSettings::get('anonymous_upload_enabled');
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Quota check for an upload of $additionalBytes by $userId.
 * Returns array(ok, used, quota, requested). Unlimited when quota <= 0.
 */
function jirafeau_quota_status($userId, $additionalBytes)
{
    $quota = JirafeauUser::effectiveQuota(JirafeauUser::find($userId));
    $used = JirafeauUserFiles::usedBytes($userId);
    $ok = ($quota <= 0) || (($used + (int) $additionalBytes) <= $quota);
    return array(
        'ok' => $ok,
        'used' => $used,
        'quota' => $quota,
        'requested' => (int) $additionalBytes,
    );
}

/** True if the user exceeded the configured uploads-per-hour limit. */
function jirafeau_uploads_rate_exceeded($userId)
{
    if (!jirafeau_db_ready() || $userId === null) {
        return false;
    }
    $max = (int) JirafeauSettings::get('uploads_per_hour');
    return JirafeauRateLimit::exceeded('upload_user:' . $userId, $max, 3600);
}

/**
 * Registers a freshly uploaded link as owned by $userId, reading its metadata
 * from the on-disk link file (jirafeau_get_link, from functions.php).
 */
function jirafeau_register_link($userId, $linkName, $cryptKey = '')
{
    if ($userId === null || empty($linkName) || !jirafeau_db_ready()) {
        return false;
    }
    if (!function_exists('jirafeau_get_link')) {
        return false;
    }
    $l = jirafeau_get_link($linkName);
    if (!is_array($l) || count($l) === 0) {
        return false;
    }
    JirafeauUserFiles::register($userId, array(
        'link_name'     => $linkName,
        'delete_code'   => isset($l['link_code']) ? $l['link_code'] : '',
        'file_hash'     => isset($l['hash']) ? $l['hash'] : '',
        'crypt_key'     => $cryptKey,
        'original_name' => isset($l['file_name']) ? $l['file_name'] : '',
        'mime_type'     => isset($l['mime_type']) ? $l['mime_type'] : '',
        'size_bytes'    => isset($l['file_size']) ? (int) $l['file_size'] : 0,
        'has_password'  => !empty($l['key']),
        'one_time'      => (isset($l['onetime']) && $l['onetime'] === 'O'),
        'expires_at'    => isset($l['time']) ? (int) $l['time'] : 0,
    ));
    JirafeauRateLimit::hit('upload_user:' . $userId);
    JirafeauAudit::log('upload', 'success',
        'Fichier "' . (isset($l['file_name']) ? $l['file_name'] : '?') . '" (' . (isset($l['file_size']) ? $l['file_size'] : 0) . ' o), lien ' . $linkName,
        JirafeauUser::find($userId));
    return true;
}

/**
 * Reads the raw on-disk "link" file lines for a Jirafeau link, or null.
 * Format is the vanilla 11-line newline-separated structure.
 */
function jirafeau_link_raw_lines($linkName)
{
    if (!preg_match('/^[0-9a-zA-Z_-]+$/', (string) $linkName)) {
        return null;
    }
    $path = VAR_LINKS . s2p($linkName) . $linkName;
    if (!file_exists($path)) {
        return null;
    }
    $content = file_get_contents($path);
    if ($content === false) {
        return null;
    }
    return array($path, explode(NL, $content));
}

/**
 * Rewrites a single field (by line index) of a link file, preserving the rest.
 * Used to let owners change a file's password (index 3) or expiration (index 4)
 * WITHOUT touching the on-disk format. Returns true on success.
 */
function jirafeau_link_set_line($linkName, $index, $value)
{
    $raw = jirafeau_link_raw_lines($linkName);
    if ($raw === null) {
        return false;
    }
    list($path, $lines) = $raw;
    if (!isset($lines[$index])) {
        return false;
    }
    $lines[$index] = $value;
    return file_put_contents($path, implode(NL, $lines)) !== false;
}

/** Sets (md5) or clears a link's access password (line index 3). */
function jirafeau_link_set_password($linkName, $plainOrEmpty)
{
    $value = ($plainOrEmpty === '' || $plainOrEmpty === null) ? '' : md5($plainOrEmpty);
    return jirafeau_link_set_line($linkName, 3, $value);
}

/** Sets a link's expiration timestamp (line index 4; -1 = never). */
function jirafeau_link_set_expiration($linkName, $timestamp)
{
    return jirafeau_link_set_line($linkName, 4, (string) (int) $timestamp);
}

/**
 * Periodic housekeeping for the custom layer (run via `php admin.php clean_custom`).
 * Returns a small report array.
 */
function jirafeau_custom_housekeeping()
{
    $report = array('logs' => 0, 'tokens' => 0, 'rate' => 0, 'files' => 0);
    if (!jirafeau_db_ready()) {
        return $report;
    }
    try {
        $report['logs'] = JirafeauAudit::purge((int) JirafeauSettings::get('log_retention_days'));
    } catch (Exception $e) {
    }
    $report['tokens'] = JirafeauSession::purgeExpiredTokens();
    $report['rate'] = JirafeauRateLimit::purge(86400);

    // Mark ownership rows as deleted when the underlying link is gone.
    if (function_exists('jirafeau_get_link')) {
        try {
            $rows = JirafeauDB::all('SELECT id, link_name FROM user_files WHERE is_deleted = 0');
            foreach ($rows as $row) {
                $l = jirafeau_get_link($row['link_name']);
                if (!is_array($l) || count($l) === 0) {
                    JirafeauUserFiles::markDeleted($row['id']);
                    $report['files']++;
                }
            }
        } catch (Exception $e) {
        }
    }
    return $report;
}

// Apply settings overrides now (so the rest of the page sees the right $cfg).
jirafeau_apply_custom_settings();
