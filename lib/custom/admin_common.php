<?php
/*
 *  Jirafeau, your web file repository
 *  Copyright (C) 2024  Jirafeau project <https://gitlab.com/jirafeau> (see AUTHORS.md)
 *
 *  Jirafeau Custom extension — shared helpers for the admin sub-pages.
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

/**
 * Guards an admin sub-page: requires a logged-in admin account.
 * Redirects anonymous visitors to the login page; 403 for non-admin accounts.
 */
function jirafeau_admin_require()
{
    if (jirafeau_is_admin()) {
        return;
    }
    if (jirafeau_is_logged()) {
        http_response_code(403);
        require(JIRAFEAU_ROOT . 'lib/template/header.php');
        echo '<div class="error"><p>Accès réservé aux administrateurs.</p></div>';
        require(JIRAFEAU_ROOT . 'lib/template/footer.php');
        exit;
    }
    header('Location: login.php?next=admin.php');
    exit;
}

/**
 * Renders the admin header + tab navigation, highlighting $active.
 */
function jirafeau_admin_header($active = '')
{
    require(JIRAFEAU_ROOT . 'lib/template/header.php');
    $tabs = array(
        'files'  => array('Fichiers', 'admin.php'),
        'users'  => array('Utilisateurs', 'admin_users.php'),
        'config' => array('Configuration', 'admin_config.php'),
        'smtp'   => array('SMTP', 'admin_smtp.php'),
        'stats'  => array('Statistiques', 'admin_stats.php'),
        'logs'   => array('Journaux', 'admin_logs.php'),
    );
    echo '<h2>Administration</h2>';
    echo '<nav class="jrf-tabs">';
    foreach ($tabs as $key => $t) {
        $label = jirafeau_escape($t[0]);
        if ($key === $active) {
            echo '<span class="jrf-tab-active">' . $label . '</span>';
        } else {
            echo '<a href="' . $t[1] . '">' . $label . '</a>';
        }
    }
    echo '</nav>';
}

function jirafeau_admin_footer()
{
    require(JIRAFEAU_ROOT . 'lib/template/footer.php');
}

/**
 * Standard bootstrap for an admin sub-page. Returns nothing; on return the
 * caller can assume a valid admin session and that headers/tabs are rendered
 * only after explicitly calling jirafeau_admin_header().
 */
function jirafeau_admin_boot()
{
    jirafeau_session_boot();
    jirafeau_send_security_headers();
    if (!jirafeau_db_ready()) {
        require(JIRAFEAU_ROOT . 'lib/template/header.php');
        echo '<div class="error"><p>Base de données indisponible.</p></div>';
        require(JIRAFEAU_ROOT . 'lib/template/footer.php');
        exit;
    }
    jirafeau_admin_require();
}

/**
 * Renders a message box.
 */
function jirafeau_admin_msg($text, $type = 'message')
{
    echo '<div class="' . ($type === 'error' ? 'error' : 'message') . '"><p>'
       . jirafeau_escape($text) . '</p></div>';
}
