<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — user profile + password change.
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

jirafeau_session_boot();
jirafeau_send_security_headers();

if (!jirafeau_is_logged()) {
    header('Location: login.php?next=profile.php');
    exit;
}
$me = jirafeau_current_user();

$notices = array();
$errors = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_password') {
    if (!jirafeau_csrf_check()) {
        $errors[] = 'Session expirée, veuillez réessayer.';
    } else {
        $current = isset($_POST['current_password']) ? $_POST['current_password'] : '';
        $new = isset($_POST['new_password']) ? $_POST['new_password'] : '';
        $confirm = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';

        if (JirafeauUser::verify($me['email'], $current) === null) {
            $errors[] = 'Mot de passe actuel incorrect.';
            JirafeauAudit::log('password_change', 'failure', 'Ancien mot de passe incorrect', $me);
        } elseif ($new !== $confirm) {
            $errors[] = 'Les deux nouveaux mots de passe ne correspondent pas.';
        } else {
            $policy = JirafeauUser::passwordPolicyErrors($new);
            if (!empty($policy)) {
                $errors = array_merge($errors, $policy);
            } else {
                try {
                    JirafeauUser::setPassword($me['id'], $new);
                    JirafeauAudit::log('password_change', 'success', 'Mot de passe modifié', $me);
                    $notices[] = 'Mot de passe modifié.';
                } catch (Exception $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }
    }
}

$used = JirafeauUserFiles::usedBytes($me['id']);
$quota = JirafeauUser::effectiveQuota($me);
$count = JirafeauUserFiles::countForUser($me['id']);
$min = (int) JirafeauSettings::get('password_min_length');

require(JIRAFEAU_ROOT . 'lib/template/header.php');
?>
<div id="profile">
    <h2>Mon profil</h2>
    <?php
    foreach ($errors as $e) {
        echo '<div class="error"><p>' . jirafeau_escape($e) . '</p></div>';
    }
    foreach ($notices as $n) {
        echo '<div class="message"><p>' . jirafeau_escape($n) . '</p></div>';
    }
    ?>
    <fieldset>
        <legend>Informations</legend>
        <table>
            <tr><td>Email :</td><td><strong><?php echo jirafeau_escape($me['email']); ?></strong></td></tr>
            <tr><td>Rôle :</td><td><?php echo jirafeau_escape($me['role']); ?></td></tr>
            <tr><td>Quota :</td><td><?php echo jirafeau_human_size($quota); ?></td></tr>
            <tr><td>Espace utilisé :</td><td><?php echo jirafeau_human_size($used); ?>
                <?php echo $quota > 0 ? '(' . round($used / max(1, $quota) * 100) . ' %)' : ''; ?></td></tr>
            <tr><td>Fichiers actifs :</td><td><?php echo $count; ?></td></tr>
            <tr><td>Dernière connexion :</td><td><?php echo $me['last_login_at'] ? date('Y-m-d H:i', (int) $me['last_login_at']) . ' UTC' : '—'; ?></td></tr>
        </table>
    </fieldset>

    <fieldset>
        <legend>Changer mon mot de passe</legend>
        <form method="post" action="profile.php">
            <?php echo jirafeau_csrf_field(); ?>
            <input type="hidden" name="action" value="change_password"/>
            <table>
                <tr><td>Mot de passe actuel :</td>
                    <td><input type="password" name="current_password" required autocomplete="current-password"/></td></tr>
                <tr><td>Nouveau mot de passe :</td>
                    <td><input type="password" name="new_password" required autocomplete="new-password"/></td></tr>
                <tr><td>Confirmer :</td>
                    <td><input type="password" name="confirm_password" required autocomplete="new-password"/></td></tr>
            </table>
            <p class="config">≥ <?php echo $min; ?> caractères, une majuscule, une minuscule, un chiffre, un caractère spécial.</p>
            <input type="submit" value="Modifier le mot de passe"/>
        </form>
    </fieldset>
</div>
<?php
require(JIRAFEAU_ROOT . 'lib/template/footer.php');
