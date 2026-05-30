<?php
/*
 *  Jirafeau Custom extension — self-test of the back-end socle.
 *
 *  Standalone test of the custom data layer (DB, settings, crypto, users,
 *  quotas, file ownership, rate limiting, audit). It uses a throwaway SQLite
 *  database in the system temp dir and does NOT touch a real installation.
 *
 *  Run:  docker run --rm -v "$PWD":/app -w /app php:8.3-cli-alpine php tests/selftest.php
 *  (or)  php tests/selftest.php   if PHP with pdo_sqlite + sodium is available.
 *
 *  Exit code 0 = all passed, 1 = at least one failure.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

define('JIRAFEAU_ROOT', dirname(__DIR__) . '/');
$GLOBALS['cfg'] = array(
    'var_root' => sys_get_temp_dir() . '/jrf_selftest_' . getmypid() . '/',
    'installation_done' => true,
    'maximal_upload_size' => 0,
    'availabilities' => array('month' => true),
    'availability_default' => 'month',
    'one_time_download' => true,
    'title' => '',
);
@mkdir($GLOBALS['cfg']['var_root'], 0770, true);

require(JIRAFEAU_ROOT . 'lib/custom/JirafeauDB.php');
require(JIRAFEAU_ROOT . 'lib/custom/JirafeauCrypt.php');
require(JIRAFEAU_ROOT . 'lib/custom/JirafeauSettings.php');
require(JIRAFEAU_ROOT . 'lib/custom/JirafeauAudit.php');
require(JIRAFEAU_ROOT . 'lib/custom/JirafeauRateLimit.php');
require(JIRAFEAU_ROOT . 'lib/custom/JirafeauUser.php');
require(JIRAFEAU_ROOT . 'lib/custom/JirafeauUserFiles.php');

function check($label, $cond)
{
    echo ($cond ? 'OK  ' : 'FAIL') . ' - ' . $label . "\n";
    if (!$cond) {
        $GLOBALS['failed'] = true;
    }
}

JirafeauDB::get();
check('DB file created', JirafeauDB::exists());

check('default password_min_length = 12', JirafeauSettings::get('password_min_length') === 12);
JirafeauSettings::set('session_lifetime_minutes', 45);
check('set/get int', JirafeauSettings::get('session_lifetime_minutes') === 45);
JirafeauSettings::set('remember_me_enabled', '0');
check('set/get bool false', JirafeauSettings::get('remember_me_enabled') === false);

check('crypt available', JirafeauCrypt::available());
JirafeauSettings::set('smtp_password', 'S3cr3t!pass');
$stored = JirafeauDB::value('SELECT value FROM app_settings WHERE key = ?', array('smtp_password'));
check('smtp_password stored encrypted', $stored !== '' && strpos($stored, 'S3cr3t!pass') === false);
check('smtp_password decrypts back', JirafeauSettings::get('smtp_password') === 'S3cr3t!pass');
check('hasSecret true', JirafeauSettings::hasSecret('smtp_password'));

check('noUsersYet true initially', JirafeauUser::noUsersYet());
check('weak password rejected', count(JirafeauUser::passwordPolicyErrors('weak')) > 0);
check('strong password accepted', count(JirafeauUser::passwordPolicyErrors('Str0ng!Passw0rd')) === 0);

$adminId = JirafeauUser::create('Admin@Example.com', 'Str0ng!Passw0rd', JirafeauUser::ROLE_ADMIN, 0, null, true);
check('admin created', $adminId > 0);
check('email normalized', JirafeauUser::findByEmail('admin@example.com') !== null);
check('adminCount = 1', JirafeauUser::adminCount() === 1);

$dup = false;
try { JirafeauUser::create('admin@example.com', 'Str0ng!Passw0rd'); } catch (Exception $e) { $dup = true; }
check('duplicate email rejected', $dup);

check('verify correct password', JirafeauUser::verify('admin@example.com', 'Str0ng!Passw0rd') !== null);
check('verify wrong password fails', JirafeauUser::verify('admin@example.com', 'nope') === null);
check('verify unknown email fails', JirafeauUser::verify('ghost@example.com', 'x') === null);

$uid = JirafeauUser::create('user@example.com', 'Str0ng!Passw0rd', JirafeauUser::ROLE_USER, 500, $adminId, true);
JirafeauUser::setActive($uid, false);
check('inactive user cannot verify', JirafeauUser::verify('user@example.com', 'Str0ng!Passw0rd') === null);
JirafeauUser::setActive($uid, true);
check('reactivated user can verify', JirafeauUser::verify('user@example.com', 'Str0ng!Passw0rd') !== null);

check('effective quota uses own quota', JirafeauUser::effectiveQuota(JirafeauUser::find($uid)) === 500);
JirafeauUser::setQuota($uid, 0);
check('effective quota falls back to default', JirafeauUser::effectiveQuota(JirafeauUser::find($uid)) === (int) JirafeauSettings::get('default_quota_bytes'));

JirafeauUserFiles::register($uid, array('link_name' => 'abc123', 'size_bytes' => 1000, 'original_name' => 'a.txt'));
JirafeauUserFiles::register($uid, array('link_name' => 'def456', 'size_bytes' => 2000, 'original_name' => 'b.txt'));
check('usedBytes = 3000', JirafeauUserFiles::usedBytes($uid) === 3000);
check('countForUser = 2', JirafeauUserFiles::countForUser($uid) === 2);
$owned = JirafeauUserFiles::findByLink('abc123');
check('findOwned by owner works', JirafeauUserFiles::findOwned($owned['id'], $uid) !== null);
check('findOwned by other user blocked', JirafeauUserFiles::findOwned($owned['id'], $adminId) === null);
JirafeauUserFiles::markDeleted($owned['id']);
check('usedBytes after delete = 2000', JirafeauUserFiles::usedBytes($uid) === 2000);

for ($i = 0; $i < 5; $i++) { JirafeauRateLimit::hit('login_ip:1.2.3.4'); }
check('rate limit exceeded at 5/5', JirafeauRateLimit::exceeded('login_ip:1.2.3.4', 5, 900));
check('rate limit isolated per bucket', !JirafeauRateLimit::exceeded('login_ip:9.9.9.9', 5, 900));
JirafeauRateLimit::clear('login_ip:1.2.3.4');
check('rate limit cleared', !JirafeauRateLimit::exceeded('login_ip:1.2.3.4', 5, 900));

JirafeauAudit::log('login', 'success', 'self-test', JirafeauUser::find($adminId));
check('audit recorded', count(JirafeauAudit::recent(10)) >= 1);
check('audit countSince', JirafeauAudit::countSince('login', time() - 60) >= 1);

JirafeauSettings::set('global_max_upload_size_mb', 50);
JirafeauSettings::applyToConfig($GLOBALS['cfg']);
check('applyToConfig sets maximal_upload_size', $GLOBALS['cfg']['maximal_upload_size'] === 50);

array_map('unlink', glob($GLOBALS['cfg']['var_root'] . '*'));
@rmdir($GLOBALS['cfg']['var_root']);

echo "\n" . (empty($GLOBALS['failed']) ? "ALL TESTS PASSED\n" : "SOME TESTS FAILED\n");
exit(empty($GLOBALS['failed']) ? 0 : 1);
