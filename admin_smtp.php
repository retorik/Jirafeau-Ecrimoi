<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — admin: SMTP configuration + test.
 *
 *  The SMTP password is stored ENCRYPTED (JirafeauCrypt) and is never echoed
 *  back to the interface; only "configuré" is shown, with a button to change it.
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
require(JIRAFEAU_ROOT . 'lib/custom/admin_common.php');

jirafeau_admin_boot();
$me = jirafeau_current_user();

$notices = array();
$errors = array();

$stringKeys = array('smtp_host', 'smtp_username', 'smtp_from_email', 'smtp_from_name', 'smtp_subject');
$intKeys = array('smtp_port');
$enumKeys = array('smtp_security');
$boolKeys = array('smtp_enabled');
$textKeys = array('smtp_template_html', 'smtp_template_text');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!jirafeau_csrf_check()) {
        $errors[] = 'Session expirée, veuillez réessayer.';
    } elseif (isset($_POST['do_test'])) {
        /* Send a test email. */
        $rcpt = trim($_POST['test_to']);
        if (!filter_var($rcpt, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Adresse de test invalide.';
        } else {
            $ok = JirafeauMailer::send(
                array($rcpt),
                'Test SMTP Jirafeau',
                "Ceci est un email de test envoyé depuis l'administration Jirafeau.",
                '<p>Ceci est un <strong>email de test</strong> envoyé depuis l\'administration Jirafeau.</p>'
            );
            if ($ok) {
                JirafeauAudit::log('smtp_test', 'success', 'Test SMTP envoyé à ' . $rcpt, $me);
                $notices[] = 'Email de test envoyé à ' . $rcpt . '.';
            } else {
                JirafeauAudit::log('smtp_error', 'failure', 'Test SMTP échoué : ' . JirafeauMailer::$lastError, $me);
                $errors[] = 'Échec de l\'envoi : ' . JirafeauMailer::$lastError;
            }
        }
    } else {
        /* Save settings. */
        try {
            foreach ($boolKeys as $k) {
                JirafeauSettings::set($k, isset($_POST[$k]) ? '1' : '0', (int) $me['id']);
            }
            foreach ($stringKeys as $k) {
                if (isset($_POST[$k])) {
                    JirafeauSettings::set($k, $_POST[$k], (int) $me['id']);
                }
            }
            foreach ($intKeys as $k) {
                if (isset($_POST[$k])) {
                    JirafeauSettings::set($k, $_POST[$k], (int) $me['id']);
                }
            }
            foreach ($enumKeys as $k) {
                if (isset($_POST[$k])) {
                    JirafeauSettings::set($k, $_POST[$k], (int) $me['id']);
                }
            }
            foreach ($textKeys as $k) {
                if (isset($_POST[$k])) {
                    JirafeauSettings::set($k, $_POST[$k], (int) $me['id']);
                }
            }
            // Password: only change when requested.
            if (!empty($_POST['clear_password'])) {
                JirafeauSettings::clearSecret('smtp_password', (int) $me['id']);
            } elseif (isset($_POST['smtp_password']) && $_POST['smtp_password'] !== '') {
                JirafeauSettings::set('smtp_password', $_POST['smtp_password'], (int) $me['id']);
            }
            JirafeauAudit::log('smtp_update', 'success', 'Configuration SMTP modifiée', $me);
            $notices[] = 'Configuration SMTP enregistrée.';
        } catch (Exception $e) {
            $errors[] = $e->getMessage();
        }
    }
}

$hasPassword = JirafeauSettings::hasSecret('smtp_password');
$cryptOk = JirafeauCrypt::available();

jirafeau_admin_header('smtp');
?>
<div id="admin">
<?php
foreach ($errors as $e) {
    jirafeau_admin_msg($e, 'error');
}
foreach ($notices as $n) {
    jirafeau_admin_msg($n);
}
if (!$cryptOk) {
    jirafeau_admin_msg('libsodium indisponible : le mot de passe SMTP ne peut pas être chiffré.', 'error');
}
?>
    <form method="post" action="admin_smtp.php">
        <?php echo jirafeau_csrf_field(); ?>
        <fieldset>
            <legend>Configuration SMTP</legend>
            <table style="width:100%;">
                <tr><td style="width:45%;"><label>Activer l'envoi d'emails (SMTP)</label></td>
                    <td><input type="checkbox" name="smtp_enabled" value="1" <?php echo JirafeauSettings::get('smtp_enabled') ? 'checked' : ''; ?>/></td></tr>
                <tr><td>Serveur SMTP</td><td><input type="text" name="smtp_host" size="40" value="<?php echo jirafeau_escape(JirafeauSettings::get('smtp_host')); ?>"/></td></tr>
                <tr><td>Port</td><td><input type="number" name="smtp_port" value="<?php echo (int) JirafeauSettings::get('smtp_port'); ?>"/></td></tr>
                <tr><td>Sécurité</td><td>
                    <select name="smtp_security">
                        <?php foreach (array('none', 'tls', 'starttls', 'ssl') as $s) {
                            echo '<option value="' . $s . '" ' . (JirafeauSettings::get('smtp_security') === $s ? 'selected' : '') . '>' . $s . '</option>';
                        } ?>
                    </select>
                </td></tr>
                <tr><td>Utilisateur SMTP</td><td><input type="text" name="smtp_username" size="40" autocomplete="off" value="<?php echo jirafeau_escape(JirafeauSettings::get('smtp_username')); ?>"/></td></tr>
                <tr><td>Mot de passe SMTP</td><td>
                    <?php if ($hasPassword) { ?>
                        <em>mot de passe configuré</em><br/>
                        <label><input type="checkbox" name="clear_password" value="1"/> Supprimer le mot de passe</label><br/>
                        <input type="password" name="smtp_password" size="40" autocomplete="new-password" placeholder="Laisser vide pour conserver, saisir pour modifier"/>
                    <?php } else { ?>
                        <input type="password" name="smtp_password" size="40" autocomplete="new-password" placeholder="(aucun mot de passe configuré)"/>
                    <?php } ?>
                </td></tr>
                <tr><td>Adresse expéditeur</td><td><input type="email" name="smtp_from_email" size="40" value="<?php echo jirafeau_escape(JirafeauSettings::get('smtp_from_email')); ?>"/></td></tr>
                <tr><td>Nom expéditeur</td><td><input type="text" name="smtp_from_name" size="40" value="<?php echo jirafeau_escape(JirafeauSettings::get('smtp_from_name')); ?>"/></td></tr>
                <tr><td>Sujet par défaut</td><td><input type="text" name="smtp_subject" size="40" value="<?php echo jirafeau_escape(JirafeauSettings::get('smtp_subject')); ?>"/></td></tr>
            </table>
        </fieldset>
        <fieldset>
            <legend>Templates email</legend>
            <p class="config">Variables : <code>{{file_name}} {{download_link}} {{expire_date}} {{sender_email}} {{custom_message}} {{access_password}}</code>.
               Laisser vide pour utiliser les modèles par défaut.</p>
            <p><label>Corps texte :</label><br/>
                <textarea name="smtp_template_text" rows="6" cols="70"><?php echo jirafeau_escape(JirafeauSettings::get('smtp_template_text')); ?></textarea></p>
            <p><label>Corps HTML :</label><br/>
                <textarea name="smtp_template_html" rows="6" cols="70"><?php echo jirafeau_escape(JirafeauSettings::get('smtp_template_html')); ?></textarea></p>
        </fieldset>
        <p><input type="submit" value="Enregistrer la configuration SMTP"/></p>
    </form>

    <form method="post" action="admin_smtp.php">
        <?php echo jirafeau_csrf_field(); ?>
        <fieldset>
            <legend>Tester l'envoi</legend>
            <p>Envoyer un email de test à :
                <input type="email" name="test_to" size="32" value="<?php echo jirafeau_escape($me['email']); ?>"/>
                <input type="hidden" name="do_test" value="1"/>
                <input type="submit" value="Envoyer un test"/></p>
            <p class="config">Enregistrez d'abord la configuration avant de tester.</p>
        </fieldset>
    </form>
</div>
<?php
jirafeau_admin_footer();
