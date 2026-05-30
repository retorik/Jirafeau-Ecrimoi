<footer id="copyright">
    <p>
        <?php
        // Lien "Code source" — exigé par l'AGPL-3.0 (offre du code source aux
        // utilisateurs du service). L'admin renseigne l'URL de son dépôt public
        // dans Administration → Configuration → « URL du code source ». Tant
        // qu'elle est vide, on pointe vers la base du projet (conformité AGPL).
        $jrf_src = '';
        if (function_exists('jirafeau_db_ready') && jirafeau_db_ready()) {
            $jrf_src = JirafeauSettings::get('source_code_url');
        }
        if (empty($jrf_src)) {
            $jrf_src = 'https://gitlab.com/jirafeau/Jirafeau';
        }
        $jrf_links = array();
        if (false === empty($cfg['installation_done'])) {
            $jrf_links[] = '<a href="tos.php" target="_blank" rel="noopener noreferrer">Conditions d\'utilisation</a>';
        }
        $jrf_links[] = '<a href="' . jirafeau_escape($jrf_src) . '" target="_blank" rel="noopener noreferrer">Code source</a>';
        echo implode(' · ', $jrf_links);
        ?>
    </p>
</footer>
</div>
<div id="jyraphe">
</div>
</body>
</html>
