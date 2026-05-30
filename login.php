<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — account login page.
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

define('JIRAFEAU_ROOT', dirname(__FILE__) . '/');

require(JIRAFEAU_ROOT . 'lib/settings.php');
require(JIRAFEAU_ROOT . 'lib/functions.php');
require(JIRAFEAU_ROOT . 'lib/lang.php');

if (file_exists(JIRAFEAU_ROOT . 'install.php')
    && !file_exists(JIRAFEAU_ROOT . 'lib/config.local.php')) {
    header('Location: install.php');
    exit;
}

jirafeau_session_boot();
jirafeau_send_security_headers();

// No account yet → go to the first-run wizard.
if (jirafeau_db_ready() && JirafeauUser::noUsersYet()) {
    header('Location: setup.php');
    exit;
}

// Already logged in → go home (or to the requested page).
if (jirafeau_is_logged()) {
    header('Location: ' . jirafeau_safe_next());
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['email'])) {
    if (!jirafeau_csrf_check()) {
        $error = 'Session expirée, veuillez réessayer.';
    } else {
        $email = JirafeauUser::normalizeEmail($_POST['email']);
        $password = isset($_POST['password']) ? $_POST['password'] : '';
        $remember = !empty($_POST['remember']);

        $ip = get_ip_address($cfg);
        $maxAttempts = (int) JirafeauSettings::get('login_max_attempts');
        $blockMin = (int) JirafeauSettings::get('login_block_minutes');
        $windowSec = max(1, (int) JirafeauSettings::get('login_attempt_window_minutes')) * 60;
        $blockSec = max(1, $blockMin) * 60;

        $ipBucket = 'login_ip:' . $ip;
        $emailBucket = 'login_email:' . $email;

        if (JirafeauRateLimit::exceeded($ipBucket, $maxAttempts, $blockSec)
            || JirafeauRateLimit::exceeded($emailBucket, $maxAttempts, $blockSec)) {
            $error = 'Trop de tentatives. Réessayez dans quelques minutes.';
            JirafeauAudit::log('login_blocked', 'failure', 'Blocage anti-bruteforce pour ' . $email);
        } else {
            $user = JirafeauUser::verify($email, $password);
            if ($user) {
                JirafeauRateLimit::clear($ipBucket);
                JirafeauRateLimit::clear($emailBucket);
                JirafeauSession::login($user, $remember);
                JirafeauAudit::log('login', 'success', 'Connexion réussie', $user);
                header('Location: ' . jirafeau_safe_next('index.php'));
                exit;
            }
            // Generic message (no user enumeration).
            JirafeauRateLimit::hit($ipBucket);
            JirafeauRateLimit::hit($emailBucket);
            JirafeauAudit::log('login_failed', 'failure', 'Identifiants incorrects pour ' . $email);
            $error = 'Identifiants incorrects.';
        }
    }
}

require(JIRAFEAU_ROOT . 'lib/template/header.php');
?>
<div id="login" class="form login">
    <h2>Connexion</h2>
    <?php if ($error !== '') {
        echo '<div class="error"><p>' . jirafeau_escape($error) . '</p></div>';
    } ?>
    <form method="post" action="login.php<?php echo isset($_GET['next']) ? '?next=' . urlencode($_GET['next']) : ''; ?>">
        <?php echo jirafeau_csrf_field(); ?>
        <fieldset>
            <table>
                <tr>
                    <td class="label"><label for="email">Adresse email :</label></td>
                </tr>
                <tr>
                    <td class="field">
                        <input type="email" name="email" id="email" size="40" required
                               autocomplete="username"
                               value="<?php echo isset($_POST['email']) ? jirafeau_escape($_POST['email']) : ''; ?>"/>
                    </td>
                </tr>
                <tr>
                    <td class="label"><label for="password">Mot de passe :</label></td>
                </tr>
                <tr>
                    <td class="field">
                        <input type="password" name="password" id="password" size="40" required
                               autocomplete="current-password"/>
                    </td>
                </tr>
                <?php if (JirafeauSettings::get('remember_me_enabled')) { ?>
                <tr>
                    <td class="field">
                        <label><input type="checkbox" name="remember" value="1"/> Se souvenir de moi</label>
                    </td>
                </tr>
                <?php } ?>
                <tr class="nav">
                    <td class="nav next">
                        <input type="submit" value="Se connecter"/>
                    </td>
                </tr>
            </table>
        </fieldset>
    </form>
</div>
<?php
require(JIRAFEAU_ROOT . 'lib/template/footer.php');
