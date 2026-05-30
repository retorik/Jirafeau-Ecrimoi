<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — admin: activity log viewer.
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

/* Manual cleanup trigger. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do_cleanup'])) {
    if (jirafeau_csrf_check()) {
        $report = jirafeau_custom_housekeeping();
        JirafeauAudit::log('cleanup', 'info', 'Nettoyage manuel (journaux/tokens/rate/fichiers)', $me);
        $notices[] = 'Nettoyage effectué : ' . $report['logs'] . ' journaux, ' . $report['tokens']
            . ' tokens, ' . $report['rate'] . ' événements, ' . $report['files'] . ' liaisons orphelines.';
    }
}

$filter = isset($_GET['action']) ? preg_replace('/[^a-z_]/', '', $_GET['action']) : '';
$logs = JirafeauAudit::recent(300, $filter !== '' ? $filter : null);

$actions = array(
    '' => 'Toutes les actions',
    'login' => 'Connexions réussies',
    'login_failed' => 'Connexions échouées',
    'login_blocked' => 'Blocages anti-bruteforce',
    'logout' => 'Déconnexions',
    'upload' => 'Uploads',
    'file_download' => 'Téléchargements',
    'file_delete' => 'Suppressions de fichiers',
    'user_create' => 'Créations utilisateur',
    'user_update' => 'Modifications utilisateur',
    'user_delete' => 'Suppressions utilisateur',
    'user_reset_password' => 'Réinit. mot de passe',
    'config_update' => 'Modifications configuration',
    'smtp_update' => 'Modifications SMTP',
    'smtp_test' => 'Tests SMTP',
    'smtp_error' => 'Erreurs SMTP',
    'email_sent' => 'Emails envoyés',
);

jirafeau_admin_header('logs');
?>
<div id="admin">
<?php foreach ($notices as $n) {
    jirafeau_admin_msg($n);
} ?>
    <fieldset>
        <legend>Filtrer</legend>
        <form method="get" action="admin_logs.php">
            <select name="action" onchange="this.form.submit()">
                <?php foreach ($actions as $k => $label) {
                    echo '<option value="' . $k . '" ' . ($filter === $k ? 'selected' : '') . '>' . jirafeau_escape($label) . '</option>';
                } ?>
            </select>
            <noscript><input type="submit" value="Filtrer"/></noscript>
        </form>
        <p class="config">Rétention : <?php echo (int) JirafeauSettings::get('log_retention_days'); ?> jours (configurable dans Configuration).</p>
        <form method="post" action="admin_logs.php" style="display:inline;">
            <?php echo jirafeau_csrf_field(); ?>
            <input type="hidden" name="do_cleanup" value="1"/>
            <input type="submit" value="Lancer le nettoyage maintenant"/>
        </form>
    </fieldset>

    <fieldset>
        <legend>Journal d'activité (300 dernières entrées)</legend>
        <table style="width:100%;border-collapse:collapse;font-size:.9em;">
            <tr style="text-align:left;border-bottom:1px solid #ccc;">
                <th>Date (UTC)</th><th>Action</th><th>Statut</th><th>Utilisateur</th><th>IP</th><th>Détails</th>
            </tr>
            <?php foreach ($logs as $row) {
                $color = $row['status'] === 'failure' ? '#b00' : ($row['status'] === 'success' ? '#070' : '#555');
                ?>
                <tr style="border-bottom:1px solid #eee;vertical-align:top;">
                    <td><?php echo date('Y-m-d H:i:s', (int) $row['created_at']); ?></td>
                    <td><?php echo jirafeau_escape($row['action']); ?></td>
                    <td style="color:<?php echo $color; ?>;"><?php echo jirafeau_escape($row['status']); ?></td>
                    <td><?php echo jirafeau_escape($row['email'] ? $row['email'] : '—'); ?></td>
                    <td><?php echo jirafeau_escape($row['ip']); ?></td>
                    <td><?php echo jirafeau_escape($row['details']); ?></td>
                </tr>
            <?php } ?>
        </table>
    </fieldset>
</div>
<?php
jirafeau_admin_footer();
