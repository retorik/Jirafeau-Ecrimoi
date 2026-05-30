<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — first-run wizard (create the first admin).
 *
 *  Accessible ONLY while no account exists yet. Once the first admin is
 *  created, this page locks itself.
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

// Jirafeau itself must be installed first (paths configured).
if (file_exists(JIRAFEAU_ROOT . 'install.php')
    && !file_exists(JIRAFEAU_ROOT . 'lib/config.local.php')) {
    header('Location: install.php');
    exit;
}

jirafeau_session_boot();
jirafeau_send_security_headers();

if (!jirafeau_db_ready()) {
    require(JIRAFEAU_ROOT . 'lib/template/header.php');
    echo '<div class="error"><p>La base de données ne peut pas être initialisée. '
       . 'Vérifiez que l\'extension PHP <code>pdo_sqlite</code> est active et que '
       . 'le dossier de données est accessible en écriture.</p></div>';
    require(JIRAFEAU_ROOT . 'lib/template/footer.php');
    exit;
}

// Lock the wizard once an account exists.
if (!JirafeauUser::noUsersYet()) {
    require(JIRAFEAU_ROOT . 'lib/template/header.php');
    echo '<div class="info"><p>La configuration initiale est déjà terminée. '
       . '<a href="login.php">Se connecter</a>.</p></div>';
    require(JIRAFEAU_ROOT . 'lib/template/footer.php');
    exit;
}

$errors = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!jirafeau_csrf_check()) {
        $errors[] = 'Session expirée, veuillez réessayer.';
    } else {
        $email = isset($_POST['email']) ? $_POST['email'] : '';
        $password = isset($_POST['password']) ? $_POST['password'] : '';
        $password2 = isset($_POST['password2']) ? $_POST['password2'] : '';
        $quotaGb = isset($_POST['default_quota_gb']) ? (float) $_POST['default_quota_gb'] : 1;
        $maxUploadMb = isset($_POST['global_max_upload_size_mb']) ? (int) $_POST['global_max_upload_size_mb'] : 0;

        if (!JirafeauUser::isValidEmail($email)) {
            $errors[] = 'Adresse email invalide.';
        }
        if ($password !== $password2) {
            $errors[] = 'Les deux mots de passe ne correspondent pas.';
        }
        $policy = JirafeauUser::passwordPolicyErrors($password);
        $errors = array_merge($errors, $policy);

        if (empty($errors)) {
            try {
                $adminId = JirafeauUser::create($email, $password, JirafeauUser::ROLE_ADMIN, 0, null, true);
                // Persist the initial global options chosen in the wizard.
                JirafeauSettings::set('default_quota_bytes', (int) round($quotaGb * 1024 * 1024 * 1024), $adminId);
                JirafeauSettings::set('global_max_upload_size_mb', $maxUploadMb, $adminId);
                JirafeauAudit::log('setup', 'success', 'Création du premier compte administrateur', JirafeauUser::find($adminId));

                // Log the new admin straight in.
                JirafeauSession::login(JirafeauUser::find($adminId), false);
                header('Location: admin.php');
                exit;
            } catch (Exception $e) {
                $errors[] = $e->getMessage();
            }
        }
    }
}

require(JIRAFEAU_ROOT . 'lib/template/header.php');
?>
<div id="install">
    <h2>Configuration initiale</h2>
    <p>Aucun compte n'existe encore. Créez le premier compte <strong>administrateur</strong>.
       Cet écran se verrouille automatiquement une fois le compte créé.</p>

    <?php
    if (!empty($errors)) {
        echo '<div class="error"><ul>';
        foreach ($errors as $e) {
            echo '<li>' . jirafeau_escape($e) . '</li>';
        }
        echo '</ul></div>';
    }
    $min = (int) JirafeauSettings::get('password_min_length');
    ?>

    <form method="post" action="setup.php">
        <?php echo jirafeau_csrf_field(); ?>
        <fieldset>
            <legend>Compte administrateur</legend>
            <table>
                <tr><td class="label"><label for="email">Email :</label></td>
                    <td><input type="email" name="email" id="email" size="40" required
                        value="<?php echo isset($_POST['email']) ? jirafeau_escape($_POST['email']) : ''; ?>"/></td></tr>
                <tr><td class="label"><label for="password">Mot de passe :</label></td>
                    <td><input type="password" name="password" id="password" size="40" required
                        autocomplete="new-password"/></td></tr>
                <tr><td class="label"><label for="password2">Confirmer :</label></td>
                    <td><input type="password" name="password2" id="password2" size="40" required
                        autocomplete="new-password"/></td></tr>
            </table>
            <p class="config">Politique : au moins <?php echo $min; ?> caractères, une majuscule,
               une minuscule, un chiffre et un caractère spécial.</p>
        </fieldset>
        <fieldset>
            <legend>Réglages par défaut</legend>
            <table>
                <tr><td class="label"><label for="default_quota_gb">Quota par défaut (Go) :</label></td>
                    <td><input type="number" step="0.1" min="0" name="default_quota_gb" id="default_quota_gb"
                        value="<?php echo isset($_POST['default_quota_gb']) ? jirafeau_escape($_POST['default_quota_gb']) : '1'; ?>"/></td></tr>
                <tr><td class="label"><label for="global_max_upload_size_mb">Taille max d'envoi (Mo, 0 = illimité) :</label></td>
                    <td><input type="number" step="1" min="0" name="global_max_upload_size_mb" id="global_max_upload_size_mb"
                        value="<?php echo isset($_POST['global_max_upload_size_mb']) ? (int) $_POST['global_max_upload_size_mb'] : '0'; ?>"/></td></tr>
            </table>
            <p class="config">La configuration SMTP et les autres options se règlent ensuite dans
               <em>Administration → Configuration</em>.</p>
        </fieldset>
        <p><input type="submit" value="Créer le compte administrateur"/></p>
    </form>
</div>
<?php
require(JIRAFEAU_ROOT . 'lib/template/footer.php');
