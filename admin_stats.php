<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — admin: statistics.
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

$now = time();
$day = 86400;

$totalUsers = JirafeauUser::count();
$activeUsers = (int) JirafeauDB::value('SELECT COUNT(*) FROM users WHERE is_active = 1');
$disabledUsers = $totalUsers - $activeUsers;
$adminUsers = JirafeauUser::adminCount();
$totalFiles = JirafeauUserFiles::totalActiveFiles();
$totalBytes = JirafeauUserFiles::totalStoredBytes();
$avgPerUser = $totalUsers > 0 ? (int) round($totalBytes / $totalUsers) : 0;

$uploads24 = JirafeauUserFiles::uploadsSince($now - $day);
$uploads7 = JirafeauUserFiles::uploadsSince($now - 7 * $day);
$uploads30 = JirafeauUserFiles::uploadsSince($now - 30 * $day);

$dl24 = JirafeauAudit::countSince('file_download', $now - $day);
$dl7 = JirafeauAudit::countSince('file_download', $now - 7 * $day);
$dl30 = JirafeauAudit::countSince('file_download', $now - 30 * $day);

$failed24 = JirafeauAudit::countSince('login_failed', $now - $day);
$failed7 = JirafeauAudit::countSince('login_failed', $now - 7 * $day);
$smtpErr7 = JirafeauAudit::countSince('smtp_error', $now - 7 * $day);

$expiredTracked = (int) JirafeauDB::value('SELECT COUNT(*) FROM user_files WHERE is_deleted = 1');

$perUser = JirafeauUserFiles::perUserUsage();

/* Top downloaded tracked files (reads per-link stats from disk). */
$top = array();
if (function_exists('jirafeau_get_download_stats')) {
    $rows = JirafeauDB::all('SELECT link_name, original_name, user_id, size_bytes FROM user_files WHERE is_deleted = 0 ORDER BY created_at DESC LIMIT 300');
    foreach ($rows as $r) {
        $stats = jirafeau_get_download_stats($r['link_name']);
        $count = (is_array($stats) && isset($stats['count'])) ? (int) $stats['count'] : 0;
        $r['downloads'] = $count;
        $top[] = $r;
    }
    usort($top, function ($a, $b) {
        return $b['downloads'] - $a['downloads'];
    });
    $top = array_slice($top, 0, 10);
}

$emailByUser = array();
foreach (JirafeauUser::all() as $u) {
    $emailByUser[(int) $u['id']] = $u['email'];
}

jirafeau_admin_header('stats');
?>
<div id="admin">
    <fieldset>
        <legend>Vue d'ensemble</legend>
        <table style="width:100%;">
            <tr><td>Utilisateurs (total / actifs / désactivés / admins)</td>
                <td><strong><?php echo "$totalUsers / $activeUsers / $disabledUsers / $adminUsers"; ?></strong></td></tr>
            <tr><td>Fichiers actifs (suivis)</td><td><strong><?php echo $totalFiles; ?></strong></td></tr>
            <tr><td>Volume total stocké (suivi)</td><td><strong><?php echo jirafeau_human_size($totalBytes); ?></strong></td></tr>
            <tr><td>Volume moyen par utilisateur</td><td><?php echo jirafeau_human_size($avgPerUser); ?></td></tr>
            <tr><td>Fichiers expirés / supprimés (suivis)</td><td><?php echo $expiredTracked; ?></td></tr>
            <tr><td>Taille totale du dépôt (disque)</td><td><?php echo jirafeau_human_size(jirafeau_dir_size($cfg['var_root'])); ?></td></tr>
        </table>
    </fieldset>

    <fieldset>
        <legend>Activité par période</legend>
        <table style="width:100%;">
            <tr style="text-align:left;"><th></th><th>24 h</th><th>7 j</th><th>30 j</th></tr>
            <tr><td>Uploads</td><td><?php echo $uploads24; ?></td><td><?php echo $uploads7; ?></td><td><?php echo $uploads30; ?></td></tr>
            <tr><td>Téléchargements</td><td><?php echo $dl24; ?></td><td><?php echo $dl7; ?></td><td><?php echo $dl30; ?></td></tr>
        </table>
        <p class="config">Connexions échouées : <?php echo $failed24; ?> (24 h) / <?php echo $failed7; ?> (7 j) ·
           Erreurs SMTP : <?php echo $smtpErr7; ?> (7 j)</p>
    </fieldset>

    <fieldset>
        <legend>Stockage par utilisateur</legend>
        <table style="width:100%;border-collapse:collapse;">
            <tr style="text-align:left;border-bottom:1px solid #ccc;"><th>Email</th><th>Fichiers</th><th>Utilisé</th><th>Quota</th></tr>
            <?php foreach ($perUser as $row) {
                $eff = ((int) $row['quota_bytes'] > 0) ? (int) $row['quota_bytes'] : (int) JirafeauSettings::get('default_quota_bytes');
                ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td><?php echo jirafeau_escape($row['email']); ?></td>
                    <td><?php echo (int) $row['file_count']; ?></td>
                    <td><?php echo jirafeau_human_size((int) $row['used_bytes']); ?></td>
                    <td><?php echo jirafeau_human_size($eff); ?></td>
                </tr>
            <?php } ?>
        </table>
    </fieldset>

    <?php if (!empty($top)) { ?>
    <fieldset>
        <legend>Top fichiers téléchargés (suivis)</legend>
        <table style="width:100%;border-collapse:collapse;">
            <tr style="text-align:left;border-bottom:1px solid #ccc;"><th>Fichier</th><th>Propriétaire</th><th>Taille</th><th>Téléch.</th></tr>
            <?php foreach ($top as $r) {
                if ($r['downloads'] <= 0) {
                    continue;
                } ?>
                <tr style="border-bottom:1px solid #eee;">
                    <td><?php echo jirafeau_escape($r['original_name']); ?></td>
                    <td><?php echo jirafeau_escape(isset($emailByUser[(int) $r['user_id']]) ? $emailByUser[(int) $r['user_id']] : '—'); ?></td>
                    <td><?php echo jirafeau_human_size((int) $r['size_bytes']); ?></td>
                    <td><?php echo (int) $r['downloads']; ?></td>
                </tr>
            <?php } ?>
        </table>
    </fieldset>
    <?php } ?>
</div>
<?php
jirafeau_admin_footer();
