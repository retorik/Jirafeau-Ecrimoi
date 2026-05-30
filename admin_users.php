<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — admin: user management.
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

/* Convert GB form input to bytes (0 = use global default). */
function jirafeau_gb_to_bytes($gb)
{
    $gb = (float) $gb;
    return $gb > 0 ? (int) round($gb * 1024 * 1024 * 1024) : 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!jirafeau_csrf_check()) {
        $errors[] = 'Session expirée, veuillez réessayer.';
    } else {
        $action = isset($_POST['action']) ? $_POST['action'] : '';
        try {
            if ($action === 'create') {
                $id = JirafeauUser::create(
                    $_POST['email'],
                    $_POST['password'],
                    ($_POST['role'] === 'admin') ? JirafeauUser::ROLE_ADMIN : JirafeauUser::ROLE_USER,
                    jirafeau_gb_to_bytes(isset($_POST['quota_gb']) ? $_POST['quota_gb'] : 0),
                    (int) $me['id'],
                    true
                );
                JirafeauAudit::log('user_create', 'success', 'Création utilisateur ' . JirafeauUser::normalizeEmail($_POST['email']), $me);
                $notices[] = 'Utilisateur créé.';
            } elseif ($action === 'update') {
                $uid = (int) $_POST['user_id'];
                $target = JirafeauUser::find($uid);
                if (!$target) {
                    throw new RuntimeException('Utilisateur introuvable.');
                }
                // Quota
                JirafeauUser::setQuota($uid, jirafeau_gb_to_bytes(isset($_POST['quota_gb']) ? $_POST['quota_gb'] : 0));
                // Role (never lock out the last admin)
                $newRole = ($_POST['role'] === 'admin') ? JirafeauUser::ROLE_ADMIN : JirafeauUser::ROLE_USER;
                if ($target['role'] === 'admin' && $newRole !== 'admin' && JirafeauUser::adminCount() <= 1) {
                    throw new RuntimeException('Impossible de retirer le rôle admin au dernier administrateur.');
                }
                JirafeauUser::setRole($uid, $newRole);
                // Active state (never disable the last admin / yourself out)
                $active = !empty($_POST['is_active']);
                if (!$active && $uid === (int) $me['id']) {
                    throw new RuntimeException('Vous ne pouvez pas désactiver votre propre compte.');
                }
                if (!$active && $target['role'] === 'admin' && JirafeauUser::adminCount() <= 1) {
                    throw new RuntimeException('Impossible de désactiver le dernier administrateur.');
                }
                JirafeauUser::setActive($uid, $active);
                JirafeauAudit::log('user_update', 'success', 'Modification utilisateur ' . $target['email'], $me);
                $notices[] = 'Utilisateur mis à jour.';
            } elseif ($action === 'reset_password') {
                $uid = (int) $_POST['user_id'];
                $target = JirafeauUser::find($uid);
                JirafeauUser::setPassword($uid, $_POST['new_password']);
                JirafeauAudit::log('user_reset_password', 'success', 'Réinitialisation mot de passe ' . ($target ? $target['email'] : $uid), $me);
                $notices[] = 'Mot de passe réinitialisé.';
            } elseif ($action === 'delete') {
                $uid = (int) $_POST['user_id'];
                $target = JirafeauUser::find($uid);
                if ($uid === (int) $me['id']) {
                    throw new RuntimeException('Vous ne pouvez pas supprimer votre propre compte.');
                }
                if ($target && $target['role'] === 'admin' && JirafeauUser::adminCount() <= 1) {
                    throw new RuntimeException('Impossible de supprimer le dernier administrateur.');
                }
                JirafeauUser::delete($uid);
                JirafeauAudit::log('user_delete', 'info', 'Suppression utilisateur ' . ($target ? $target['email'] : $uid), $me);
                $notices[] = 'Utilisateur supprimé (ses fichiers restent accessibles par lien).';
            }
        } catch (Exception $e) {
            $errors[] = $e->getMessage();
        }
    }
}

jirafeau_admin_header('users');
?>
<div id="admin">
<?php
foreach ($errors as $e) {
    jirafeau_admin_msg($e, 'error');
}
foreach ($notices as $n) {
    jirafeau_admin_msg($n);
}

$usage = array();
foreach (JirafeauUserFiles::perUserUsage() as $row) {
    $usage[(int) $row['id']] = $row;
}
$min = (int) JirafeauSettings::get('password_min_length');
$defaultQuota = (int) JirafeauSettings::get('default_quota_bytes');
?>
    <fieldset>
        <legend>Créer un utilisateur</legend>
        <form method="post" action="admin_users.php">
            <?php echo jirafeau_csrf_field(); ?>
            <input type="hidden" name="action" value="create"/>
            <table>
                <tr><td>Email :</td><td><input type="email" name="email" size="32" required/></td></tr>
                <tr><td>Mot de passe :</td><td><input type="password" name="password" size="32" required autocomplete="new-password"/></td></tr>
                <tr><td>Rôle :</td><td>
                    <select name="role"><option value="user">Utilisateur</option><option value="admin">Administrateur</option></select>
                </td></tr>
                <tr><td>Quota (Go, 0 = défaut <?php echo jirafeau_human_size($defaultQuota); ?>) :</td>
                    <td><input type="number" step="0.1" min="0" name="quota_gb" value="0"/></td></tr>
            </table>
            <p class="config">Politique mot de passe : ≥ <?php echo $min; ?> car., majuscule, minuscule, chiffre, spécial.</p>
            <input type="submit" value="Créer"/>
        </form>
    </fieldset>

    <fieldset>
        <legend>Utilisateurs</legend>
        <table style="width:100%;border-collapse:collapse;">
            <tr style="text-align:left;border-bottom:1px solid #ccc;">
                <th>Email</th><th>Rôle</th><th>Actif</th><th>Quota</th><th>Utilisé</th><th>Fichiers</th><th>Dernière connexion</th><th>Actions</th>
            </tr>
            <?php foreach (JirafeauUser::all() as $u) {
                $uid = (int) $u['id'];
                $eff = JirafeauUser::effectiveQuota($u);
                $used = isset($usage[$uid]) ? (int) $usage[$uid]['used_bytes'] : 0;
                $count = isset($usage[$uid]) ? (int) $usage[$uid]['file_count'] : 0;
                $quotaGb = $u['quota_bytes'] > 0 ? round($u['quota_bytes'] / 1073741824, 2) : 0;
                ?>
                <tr style="border-bottom:1px solid #eee;vertical-align:top;">
                    <td><?php echo jirafeau_escape($u['email']); ?></td>
                    <td><?php echo jirafeau_escape($u['role']); ?></td>
                    <td><?php echo ((int) $u['is_active'] === 1) ? 'oui' : 'non'; ?></td>
                    <td><?php echo jirafeau_human_size($eff); echo $u['quota_bytes'] > 0 ? '' : ' (défaut)'; ?></td>
                    <td><?php echo jirafeau_human_size($used); ?></td>
                    <td><?php echo $count; ?></td>
                    <td><?php echo $u['last_login_at'] ? date('Y-m-d H:i', (int) $u['last_login_at']) : '—'; ?></td>
                    <td>
                        <details><summary>Modifier</summary>
                        <form method="post" action="admin_users.php" style="margin:.4em 0;">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="update"/>
                            <input type="hidden" name="user_id" value="<?php echo $uid; ?>"/>
                            Rôle : <select name="role">
                                <option value="user" <?php echo $u['role'] === 'user' ? 'selected' : ''; ?>>Utilisateur</option>
                                <option value="admin" <?php echo $u['role'] === 'admin' ? 'selected' : ''; ?>>Administrateur</option>
                            </select>
                            <label><input type="checkbox" name="is_active" value="1" <?php echo ((int) $u['is_active'] === 1) ? 'checked' : ''; ?>/> actif</label>
                            Quota Go : <input type="number" step="0.1" min="0" name="quota_gb" value="<?php echo $quotaGb; ?>" style="width:6em;"/>
                            <input type="submit" value="Enregistrer"/>
                        </form>
                        <form method="post" action="admin_users.php" style="margin:.4em 0;">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="reset_password"/>
                            <input type="hidden" name="user_id" value="<?php echo $uid; ?>"/>
                            Nouveau mot de passe : <input type="password" name="new_password" autocomplete="new-password"/>
                            <input type="submit" value="Réinitialiser"/>
                        </form>
                        <form method="post" action="admin_users.php" style="margin:.4em 0;"
                              onsubmit="return confirm('Supprimer cet utilisateur ?');">
                            <?php echo jirafeau_csrf_field(); ?>
                            <input type="hidden" name="action" value="delete"/>
                            <input type="hidden" name="user_id" value="<?php echo $uid; ?>"/>
                            <input type="submit" value="Supprimer"/>
                        </form>
                        </details>
                    </td>
                </tr>
            <?php } ?>
        </table>
    </fieldset>
</div>
<?php
jirafeau_admin_footer();
