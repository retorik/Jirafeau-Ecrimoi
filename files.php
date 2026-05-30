<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — "My files" (per-user file management).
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
    header('Location: login.php?next=files.php');
    exit;
}
$me = jirafeau_current_user();

$notices = array();
$errors = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!jirafeau_csrf_check()) {
        $errors[] = 'Session expirée, veuillez réessayer.';
    } else {
        $action = isset($_POST['action']) ? $_POST['action'] : '';
        $fileId = isset($_POST['file_id']) ? (int) $_POST['file_id'] : 0;
        // Ownership check: only act on files that belong to the current user.
        $f = JirafeauUserFiles::findOwned($fileId, $me['id']);
        if (!$f) {
            $errors[] = 'Fichier introuvable ou non autorisé.';
        } else {
            try {
                if ($action === 'delete') {
                    jirafeau_delete_link($f['link_name']);
                    JirafeauUserFiles::markDeleted($f['id']);
                    JirafeauAudit::log('file_delete', 'info', 'Suppression de "' . $f['original_name'] . '"', $me);
                    $notices[] = 'Fichier supprimé.';
                } elseif ($action === 'set_password') {
                    $pwd = isset($_POST['new_file_password']) ? $_POST['new_file_password'] : '';
                    if (jirafeau_link_set_password($f['link_name'], $pwd)) {
                        JirafeauUserFiles::updateHasPassword($f['id'], $pwd !== '');
                        JirafeauAudit::log('file_password_change', 'info', 'Mot de passe du fichier "' . $f['original_name'] . '" modifié', $me);
                        $notices[] = $pwd === '' ? 'Mot de passe retiré.' : 'Mot de passe mis à jour.';
                    } else {
                        $errors[] = 'Impossible de modifier le mot de passe (lien introuvable).';
                    }
                } elseif ($action === 'set_expiration') {
                    $time = isset($_POST['expiration']) ? $_POST['expiration'] : '';
                    if ($time === 'none') {
                        $ts = JIRAFEAU_INFINITY;
                    } elseif (isset($cfg['availabilities'][$time]) && $cfg['availabilities'][$time]) {
                        $ts = jirafeau_datestr_to_int($time);
                    } else {
                        $ts = null;
                    }
                    if ($ts === null) {
                        $errors[] = 'Durée invalide.';
                    } elseif (jirafeau_link_set_expiration($f['link_name'], $ts)) {
                        JirafeauUserFiles::updateExpiration($f['id'], $ts);
                        JirafeauAudit::log('file_update', 'info', 'Expiration de "' . $f['original_name'] . '" modifiée', $me);
                        $notices[] = 'Date d\'expiration mise à jour.';
                    } else {
                        $errors[] = 'Impossible de modifier l\'expiration.';
                    }
                }
            } catch (Exception $e) {
                $errors[] = $e->getMessage();
            }
        }
    }
}

$used = JirafeauUserFiles::usedBytes($me['id']);
$quota = JirafeauUser::effectiveQuota($me);
$files = JirafeauUserFiles::listForUser($me['id']);

$webBase = !empty($cfg['web_root']) ? rtrim($cfg['web_root'], '/') . '/' : '';

/* Expiry choices for the change form. */
$availChoices = array();
foreach ($cfg['availabilities'] as $k => $enabled) {
    if ($enabled) {
        $availChoices[] = $k;
    }
}

require(JIRAFEAU_ROOT . 'lib/template/header.php');
?>
<div id="files">
    <h2>Mes fichiers</h2>
    <?php
    foreach ($errors as $e) {
        echo '<div class="error"><p>' . jirafeau_escape($e) . '</p></div>';
    }
    foreach ($notices as $n) {
        echo '<div class="message"><p>' . jirafeau_escape($n) . '</p></div>';
    }
    ?>
    <p class="config">
        Espace utilisé : <strong><?php echo jirafeau_human_size($used); ?></strong>
        / <?php echo $quota > 0 ? jirafeau_human_size($quota) : 'illimité'; ?>
        <?php echo $quota > 0 ? '(' . round($used / max(1, $quota) * 100) . ' %)' : ''; ?>
        — <a href="./">Envoyer un nouveau fichier</a>
    </p>

    <?php if (empty($files)) { ?>
        <p>Aucun fichier pour le moment.</p>
    <?php } else { ?>
    <table style="width:100%;border-collapse:collapse;">
        <tr style="text-align:left;border-bottom:1px solid #ccc;">
            <th>Nom</th><th>Taille</th><th>Envoyé</th><th>Expire</th><th>Téléch.</th><th>Mdp</th><th>État</th><th>Lien</th><th>Actions</th>
        </tr>
        <?php foreach ($files as $f) {
            $link = $f['link_name'];
            $url = $webBase . 'f.php?h=' . $link;
            if (!empty($f['crypt_key'])) {
                $url .= '&k=' . urlencode($f['crypt_key']);
            }
            $stats = function_exists('jirafeau_get_download_stats') ? jirafeau_get_download_stats($link) : array('count' => 0);
            $downloads = isset($stats['count']) ? (int) $stats['count'] : 0;
            $exp = (int) $f['expires_at'];
            $expLabel = ($exp === JIRAFEAU_INFINITY || $exp <= 0) ? 'jamais' : date('Y-m-d', $exp);
            $expired = ($exp !== JIRAFEAU_INFINITY && $exp > 0 && time() > $exp);
            $exists = (jirafeau_link_raw_lines($link) !== null);
            $state = !$exists ? 'supprimé/expiré' : ($expired ? 'expiré' : 'actif');
            ?>
            <tr style="border-bottom:1px solid #eee;vertical-align:top;">
                <td><?php echo jirafeau_escape($f['original_name']); ?></td>
                <td><?php echo jirafeau_human_size((int) $f['size_bytes']); ?></td>
                <td><?php echo date('Y-m-d', (int) $f['created_at']); ?></td>
                <td><?php echo $expLabel; ?></td>
                <td><?php echo $downloads; ?></td>
                <td><?php echo ((int) $f['has_password'] === 1) ? 'oui' : 'non'; ?></td>
                <td><?php echo $state; ?></td>
                <td>
                    <input type="text" readonly value="<?php echo jirafeau_escape($url); ?>" style="width:14em;"
                        onclick="this.select();"/>
                </td>
                <td>
                    <?php if ($exists) { ?>
                    <details><summary>Gérer</summary>
                        <?php if (JirafeauMailer::isEnabled()) {
                            $mailUrl = 'sendmail.php?link=' . urlencode($link);
                            if (!empty($f['crypt_key'])) {
                                $mailUrl .= '&crypt_key=' . urlencode($f['crypt_key']);
                            }
                            echo '<p style="margin:.3em 0;"><a href="' . jirafeau_escape($mailUrl) . '">✉ Envoyer par email</a></p>';
                        } ?>
                        <form method="post" action="files.php" style="margin:.3em 0;">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="set_password"/>
                            <input type="hidden" name="file_id" value="<?php echo (int) $f['id']; ?>"/>
                            Mot de passe : <input type="password" name="new_file_password" autocomplete="new-password" placeholder="(vide = retirer)"/>
                            <input type="submit" value="Appliquer"/>
                        </form>
                        <form method="post" action="files.php" style="margin:.3em 0;">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="set_expiration"/>
                            <input type="hidden" name="file_id" value="<?php echo (int) $f['id']; ?>"/>
                            Expiration : <select name="expiration">
                                <?php foreach ($availChoices as $c) {
                                    echo '<option value="' . jirafeau_escape($c) . '">' . jirafeau_escape($c) . '</option>';
                                }
                                if (!empty($cfg['availabilities']['none'])) {
                                    echo '<option value="none">none</option>';
                                } ?>
                            </select>
                            <input type="submit" value="Modifier"/>
                        </form>
                        <form method="post" action="files.php" style="margin:.3em 0;"
                              onsubmit="return confirm('Supprimer ce fichier ?');">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="delete"/>
                            <input type="hidden" name="file_id" value="<?php echo (int) $f['id']; ?>"/>
                            <input type="submit" value="Supprimer"/>
                        </form>
                    </details>
                    <?php } else { ?>
                        <form method="post" action="files.php" style="margin:.3em 0;">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="delete"/>
                            <input type="hidden" name="file_id" value="<?php echo (int) $f['id']; ?>"/>
                            <input type="submit" value="Retirer de la liste"/>
                        </form>
                    <?php } ?>
                </td>
            </tr>
        <?php } ?>
    </table>
    <?php } ?>
</div>
<?php
require(JIRAFEAU_ROOT . 'lib/template/footer.php');
