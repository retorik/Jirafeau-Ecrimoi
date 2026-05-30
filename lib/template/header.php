<?php
header('Content-Type: text/html; charset=utf-8');
header('x-ua-compatible: ie=edge');
/* Custom: pages dynamiques — empêcher la mise en cache du HTML par le
 * navigateur, pour que les évolutions de l'interface soient vues immédiatement. */
header('Cache-Control: no-cache, must-revalidate');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <title><?php echo jirafeau_escape(!empty($cfg['title']) ? $cfg['title'] : (!empty($cfg['organisation']) ? $cfg['organisation'] : 'Partage de fichiers')); ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link id="shortcut_icon" rel="shortcut icon" href="<?php echo 'media/' . $cfg['style'] . '/favicon.ico'; ?>">
  <link id="stylesheet" rel="stylesheet" href="<?php echo 'media/' . $cfg['style'] . '/style.css.php'; ?>" type="text/css" />
  <link rel="stylesheet" href="media/custom.css?v=<?php echo @filemtime(JIRAFEAU_ROOT . 'media/custom.css'); ?>" type="text/css" />
</head>
<body>
<script type="text/javascript" src="<?php echo 'lib/functions.js.php'; ?>"></script>
<script type="text/javascript" lang="Javascript">color_scheme_preferences();</script>
<?php
/* Custom: modern full-width top navigation bar (brand + account menu). */
$jrf_brand = !empty($cfg['organisation']) ? $cfg['organisation']
           : (!empty($cfg['title']) ? $cfg['title'] : 'Jirafeau');
$jrf_ready = function_exists('jirafeau_accounts_ready') && jirafeau_accounts_ready();
$jrf_logged = function_exists('jirafeau_is_logged') && jirafeau_is_logged();
?>
<header class="jrf-topbar">
  <div class="jrf-topbar-inner">
    <a class="jrf-brand" href="./"><span class="jrf-brand-dot"></span><?php echo jirafeau_escape($jrf_brand); ?></a>
    <nav class="jrf-nav">
      <?php
        if ($jrf_ready && $jrf_logged) {
            $jrf_user = jirafeau_current_user();
            echo '<a class="jrf-link" href="./">Envoyer</a>';
            echo '<a class="jrf-link" href="files.php">Mes fichiers</a>';
            echo '<a class="jrf-link" href="profile.php">Mon profil</a>';
            if (jirafeau_is_admin()) {
                echo '<a class="jrf-link" href="admin.php">Administration</a>';
            }
            echo '<span class="jrf-spacer"></span>';
            echo '<span class="jrf-user">' . jirafeau_escape($jrf_user['email']) . '</span>';
            echo '<form method="post" action="logout.php">'
               . jirafeau_csrf_field()
               . '<button type="submit" class="jrf-btn-link">Déconnexion</button>'
               . '</form>';
        } elseif ($jrf_ready) {
            echo '<span class="jrf-spacer"></span><a class="jrf-link" href="login.php">Connexion</a>';
        }
      ?>
    </nav>
  </div>
</header>
<div id="content">
  <h1 class="jrf-logo">
    <a href="./">
      <?php echo jirafeau_escape(!empty($cfg['title']) ? $cfg['title'] : (!empty($cfg['organisation']) ? $cfg['organisation'] : 'Partage de fichiers')); ?>
    </a>
  </h1>
