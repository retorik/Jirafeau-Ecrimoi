<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — send a download link by email.
 *
 *  Only the owner of a (tracked) link may email it. The file access password
 *  is NEVER included unless the sender explicitly checks the box AND types it.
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
    header('Location: login.php');
    exit;
}
$me = jirafeau_current_user();

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!jirafeau_csrf_check()) {
        $error = 'Session expirée, veuillez réessayer.';
    } elseif (!JirafeauMailer::isEnabled()) {
        $error = "L'envoi d'emails n'est pas activé. Contactez un administrateur.";
    } else {
        $link = isset($_POST['link']) ? trim($_POST['link']) : '';
        $cryptKey = isset($_POST['crypt_key']) ? trim($_POST['crypt_key']) : '';
        $recipientsRaw = isset($_POST['recipients']) ? $_POST['recipients'] : '';
        $message = isset($_POST['message']) ? trim($_POST['message']) : '';
        $includePassword = !empty($_POST['include_password']);
        $accessPassword = isset($_POST['access_password']) ? $_POST['access_password'] : '';

        // Ownership: the link must be tracked and belong to the current user.
        $owned = JirafeauUserFiles::findByLink($link);
        if (!$owned || (int) $owned['user_id'] !== (int) $me['id']) {
            $error = "Lien introuvable ou non autorisé.";
        } else {
            // Rate limit emails per hour.
            $maxEmails = (int) JirafeauSettings::get('emails_per_hour');
            if (JirafeauRateLimit::exceeded('email_user:' . $me['id'], $maxEmails, 3600)) {
                $error = "Limite d'envois d'emails par heure atteinte.";
            } else {
                $recipients = preg_split('/[\s,;]+/', $recipientsRaw, -1, PREG_SPLIT_NO_EMPTY);
                $valid = array();
                foreach ($recipients as $r) {
                    if (filter_var($r, FILTER_VALIDATE_EMAIL)) {
                        $valid[] = $r;
                    }
                }
                if (empty($valid)) {
                    $error = 'Aucun destinataire valide.';
                } else {
                    $webBase = !empty($cfg['web_root']) ? rtrim($cfg['web_root'], '/') . '/' : '';
                    $url = $webBase . 'f.php?h=' . $link;
                    if ($cryptKey !== '') {
                        $url .= '&k=' . urlencode($cryptKey);
                    }
                    $exp = (int) $owned['expires_at'];
                    $expDate = ($exp === JIRAFEAU_INFINITY || $exp <= 0) ? 'sans limite' : date('Y-m-d H:i', $exp) . ' UTC';

                    $vars = array(
                        'file_name'       => $owned['original_name'],
                        'download_link'   => $url,
                        'expire_date'     => $expDate,
                        'sender_email'    => JirafeauSettings::get('smtp_from_email'),
                        'custom_message'  => $message,
                        'access_password' => ($includePassword && $accessPassword !== '')
                            ? ('Mot de passe d\'accès : ' . $accessPassword)
                            : '',
                    );

                    $subjectTpl = JirafeauSettings::get('smtp_subject');
                    $textTpl = JirafeauSettings::get('smtp_template_text');
                    $htmlTpl = JirafeauSettings::get('smtp_template_html');
                    if ($textTpl === '') {
                        $textTpl = JirafeauMailer::defaultTextTemplate();
                    }
                    if ($htmlTpl === '') {
                        $htmlTpl = JirafeauMailer::defaultHtmlTemplate();
                    }

                    $subject = JirafeauMailer::render($subjectTpl, $vars);
                    $text = JirafeauMailer::render($textTpl, $vars);
                    $html = JirafeauMailer::render($htmlTpl, $vars);

                    if (JirafeauMailer::send($valid, $subject, $text, $html)) {
                        JirafeauRateLimit::hit('email_user:' . $me['id']);
                        JirafeauAudit::log('email_sent', 'success',
                            'Lien "' . $owned['original_name'] . '" envoyé à ' . count($valid) . ' destinataire(s)'
                            . ($includePassword ? ' (mot de passe inclus)' : ''), $me);
                        $success = 'Email envoyé à ' . implode(', ', $valid) . '.';
                    } else {
                        JirafeauAudit::log('smtp_error', 'failure', 'Envoi lien échoué : ' . JirafeauMailer::$lastError, $me);
                        $error = "Échec de l'envoi : " . JirafeauMailer::$lastError;
                    }
                }
            }
        }
    }
}

require(JIRAFEAU_ROOT . 'lib/template/header.php');
?>
<div id="sendmail">
    <h2>Envoyer le lien par email</h2>
    <?php
    if ($error !== '') {
        echo '<div class="error"><p>' . jirafeau_escape($error) . '</p></div>';
    }
    if ($success !== '') {
        echo '<div class="message"><p>' . jirafeau_escape($success) . '</p></div>';
        echo '<p><a href="files.php">Retour à mes fichiers</a></p>';
    }
    if ($success === '') {
        $link = isset($_POST['link']) ? $_POST['link'] : (isset($_GET['link']) ? $_GET['link'] : '');
        $cryptKey = isset($_POST['crypt_key']) ? $_POST['crypt_key'] : (isset($_GET['crypt_key']) ? $_GET['crypt_key'] : '');
        if (!JirafeauMailer::isEnabled()) {
            echo '<div class="info"><p>L\'envoi d\'emails (SMTP) n\'est pas configuré.</p></div>';
        }
        ?>
        <form method="post" action="sendmail.php" class="form">
            <?php echo jirafeau_csrf_field(); ?>
            <input type="hidden" name="link" value="<?php echo jirafeau_escape($link); ?>"/>
            <input type="hidden" name="crypt_key" value="<?php echo jirafeau_escape($cryptKey); ?>"/>
            <fieldset>
                <table>
                    <tr><td>Destinataires (séparés par des virgules) :</td></tr>
                    <tr><td><input type="text" name="recipients" size="50" required
                        value="<?php echo isset($_POST['recipients']) ? jirafeau_escape($_POST['recipients']) : ''; ?>"/></td></tr>
                    <tr><td>Message (optionnel) :</td></tr>
                    <tr><td><textarea name="message" rows="4" cols="50"><?php echo isset($_POST['message']) ? jirafeau_escape($_POST['message']) : ''; ?></textarea></td></tr>
                    <tr><td>
                        <label><input type="checkbox" name="include_password" value="1"/> Inclure le mot de passe d'accès dans l'email</label>
                    </td></tr>
                    <tr><td>Mot de passe d'accès à inclure (si coché) :
                        <input type="text" name="access_password" autocomplete="off"/></td></tr>
                    <tr><td><input type="submit" value="Envoyer"/></td></tr>
                </table>
            </fieldset>
        </form>
        <p class="config">Par défaut, le mot de passe n'est jamais inclus. Le serveur ne stocke pas le mot de passe en clair : vous devez le ressaisir pour l'inclure.</p>
        <p><a href="files.php">Retour à mes fichiers</a></p>
    <?php } ?>
</div>
<?php
require(JIRAFEAU_ROOT . 'lib/template/footer.php');
