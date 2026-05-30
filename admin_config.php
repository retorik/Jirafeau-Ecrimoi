<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — admin: general configuration.
 *
 *  All these options are stored in the SQLite app_settings table, NEVER in .env.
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

/* Sections rendered on this page (SMTP has its own dedicated page). */
$sections = array(
    'general'     => 'Général',
    'upload'      => 'Upload',
    'quotas'      => 'Quotas',
    'sessions'    => 'Sessions et cookies',
    'security'    => 'Sécurité',
    'maintenance' => 'Maintenance',
    'cleanup'     => 'Nettoyage / journaux',
);

/* Human-readable labels + optional help per setting key. */
$labels = array(
    'service_name'                 => 'Nom du service',
    'public_url'                   => 'URL publique',
    'source_code_url'              => 'URL du code source (AGPL — lien affiché en pied de page)',
    'anonymous_upload_enabled'     => 'Autoriser l\'upload anonyme (sans compte)',
    'global_max_upload_size_mb'    => 'Taille max d\'upload (Mo, 0 = illimité)',
    'allow_password_protection'    => 'Autoriser la protection par mot de passe des fichiers',
    'allow_one_time'               => 'Autoriser la suppression après 1er téléchargement',
    'default_availability'         => 'Durée de conservation par défaut',
    'require_login_for_download'   => 'Restreindre le téléchargement aux utilisateurs connectés',
    'default_quota_bytes'          => 'Quota par défaut (octets)',
    'session_lifetime_minutes'     => 'Durée de session (minutes)',
    'remember_me_enabled'          => 'Activer « Se souvenir de moi »',
    'remember_me_lifetime_days'    => 'Durée « Se souvenir de moi » (jours)',
    'cookie_secure'                => 'Cookie Secure',
    'cookie_samesite'              => 'Cookie SameSite',
    'password_min_length'          => 'Longueur minimale du mot de passe',
    'password_require_upper'       => 'Exiger une majuscule',
    'password_require_lower'       => 'Exiger une minuscule',
    'password_require_digit'       => 'Exiger un chiffre',
    'password_require_special'     => 'Exiger un caractère spécial',
    'login_max_attempts'           => 'Tentatives de connexion max',
    'login_block_minutes'          => 'Durée de blocage (minutes)',
    'login_attempt_window_minutes' => 'Fenêtre de comptage des tentatives (minutes)',
    'uploads_per_hour'             => 'Uploads max par utilisateur / heure (0 = illimité)',
    'emails_per_hour'              => 'Emails max par utilisateur / heure (0 = illimité)',
    'security_headers_enabled'     => 'Activer les en-têtes de sécurité HTTP',
    'csp_enabled'                  => 'Activer une Content-Security-Policy simple',
    'maintenance_mode'             => 'Mode maintenance',
    'maintenance_message'          => 'Message de maintenance',
    'maintenance_allow_downloads'  => 'Autoriser les téléchargements pendant la maintenance',
    'log_retention_days'           => 'Rétention des journaux (jours)',
);

$notices = array();
$errors = array();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!jirafeau_csrf_check()) {
        $errors[] = 'Session expirée, veuillez réessayer.';
    } else {
        $registry = JirafeauSettings::registry();
        $changed = 0;
        foreach ($registry as $key => $def) {
            if ($def['type'] === 'secret') {
                continue; // handled on the SMTP page
            }
            if (!isset($sections[$def['section']])) {
                continue; // not on this page (e.g. smtp)
            }
            try {
                if ($def['type'] === 'bool') {
                    JirafeauSettings::set($key, isset($_POST[$key]) ? '1' : '0', (int) $me['id']);
                    $changed++;
                } elseif (isset($_POST[$key])) {
                    JirafeauSettings::set($key, $_POST[$key], (int) $me['id']);
                    $changed++;
                }
            } catch (Exception $e) {
                $errors[] = $labels[$key] . ' : ' . $e->getMessage();
            }
        }
        JirafeauAudit::log('config_update', 'success', $changed . ' paramètre(s) modifié(s)', $me);
        $notices[] = 'Configuration enregistrée.';
    }
}

/* Available expiry choices come from vanilla config. */
$availChoices = array();
foreach ($cfg['availabilities'] as $k => $enabled) {
    if ($enabled) {
        $availChoices[] = $k;
    }
}

jirafeau_admin_header('config');
?>
<div id="admin">
<?php
foreach ($errors as $e) {
    jirafeau_admin_msg($e, 'error');
}
foreach ($notices as $n) {
    jirafeau_admin_msg($n);
}
?>
<form method="post" action="admin_config.php">
    <?php echo jirafeau_csrf_field(); ?>
    <?php
    $registry = JirafeauSettings::registry();
    foreach ($sections as $secKey => $secLabel) {
        echo '<fieldset><legend>' . jirafeau_escape($secLabel) . '</legend><table style="width:100%;">';
        foreach ($registry as $key => $def) {
            if ($def['section'] !== $secKey || $def['type'] === 'secret') {
                continue;
            }
            $label = isset($labels[$key]) ? $labels[$key] : $key;
            $val = JirafeauSettings::get($key);
            echo '<tr><td style="width:55%;padding:.3em 0;"><label for="' . $key . '">' . jirafeau_escape($label) . '</label></td><td>';
            if ($def['type'] === 'bool') {
                echo '<input type="checkbox" id="' . $key . '" name="' . $key . '" value="1" ' . ($val ? 'checked' : '') . '/>';
            } elseif ($def['type'] === 'int') {
                echo '<input type="number" id="' . $key . '" name="' . $key . '" value="' . (int) $val . '" step="1" min="0"/>';
            } elseif ($def['type'] === 'enum') {
                $choices = $def['choices'];
                // Expiry default uses the live availabilities list.
                if ($key === 'default_availability') {
                    $choices = $availChoices;
                }
                echo '<select id="' . $key . '" name="' . $key . '">';
                foreach ($choices as $c) {
                    echo '<option value="' . jirafeau_escape($c) . '" ' . ($val === $c ? 'selected' : '') . '>' . jirafeau_escape($c) . '</option>';
                }
                echo '</select>';
            } elseif ($def['type'] === 'text') {
                echo '<textarea id="' . $key . '" name="' . $key . '" rows="3" cols="40">' . jirafeau_escape($val) . '</textarea>';
            } else { // string + default_availability handled above
                if ($key === 'default_availability') {
                    echo '<select id="' . $key . '" name="' . $key . '">';
                    foreach ($availChoices as $c) {
                        echo '<option value="' . jirafeau_escape($c) . '" ' . ($val === $c ? 'selected' : '') . '>' . jirafeau_escape($c) . '</option>';
                    }
                    echo '</select>';
                } else {
                    echo '<input type="text" id="' . $key . '" name="' . $key . '" size="40" value="' . jirafeau_escape($val) . '"/>';
                }
            }
            echo '</td></tr>';
        }
        echo '</table></fieldset>';
    }
    ?>
    <p><input type="submit" value="Enregistrer la configuration"/></p>
</form>
<p class="config"><em>Toutes ces options sont stockées en base (SQLite), jamais dans un fichier <code>.env</code>.</em></p>
</div>
<?php
jirafeau_admin_footer();
