# TESTS_JIRAFEAU_CUSTOM.md

Checklist de tests pour la personnalisation Jirafeau.
Légende : ✅ vérifié automatiquement (conteneur `jirafeau-dev` le 2026-05-29) · ☐ à rejouer manuellement.

> Test automatisé du socle : `docker run --rm -v "$PWD":/app -w /app php:8.3-cli-alpine php tests/selftest.php`
> → **34 assertions, ALL TESTS PASSED**.

---

## Authentification
- ✅ Login valide → connexion + redirection.
- ✅ Login invalide → message générique « Identifiants incorrects » (pas d'énumération).
- ✅ Compte désactivé → ne peut pas se connecter (`selftest` : inactive cannot verify).
- ✅ Mot de passe trop faible refusé (politique 12+/maj/min/chiffre/spécial).
- ✅ Cookie de session posé (HttpOnly) ; ☐ vérifier `Secure` derrière HTTPS réel.
- ✅ « Se souvenir de moi » → cookie `jirafeau_remember` + token en base.
- ✅ Logout (POST + CSRF) → session détruite, redirection login.
- ☐ Expiration de session après inactivité > durée configurée.

## Utilisateurs (admin)
- ✅ Création par admin (email + mot de passe + rôle + quota).
- ✅ Email invalide refusé ; ✅ email déjà existant refusé.
- ☐ Quota modifié → pris en compte au prochain upload.
- ☐ Utilisateur désactivé → login refusé immédiatement.
- ☐ Réinitialisation de mot de passe par l'admin.
- ✅ Garde-fou : impossible de supprimer/désactiver le dernier admin (logique testée côté code).

## Upload
- ✅ Upload anonyme refusé (`Error 30`) quand l'upload anonyme est désactivé.
- ✅ Upload connecté autorisé → lien généré et **rattaché au compte** (table `user_files`).
- ✅ Quota respecté : upload sous le quota accepté.
- ✅ Quota dépassé : `Error 32` avec détail (utilisé / quota / taille demandée).
- ✅ Fichier visible dans « Mes fichiers ».
- ☐ Upload asynchrone (gros fichier) : pré-check quota via la taille envoyée à l'init.

## CRUD fichiers
- ✅ L'utilisateur voit ses fichiers.
- ✅ Un utilisateur ne voit/n'agit pas sur les fichiers d'un autre (`findOwned` côté serveur).
- ✅ Suppression d'un fichier (lien supprimé + `user_files` marqué supprimé).
- ✅ Modification du mot de passe d'un fichier (réécriture rétrocompatible du lien).
- ✅ Copie du lien (champ en lecture seule, clic = sélection).
- ✅ Modification de la date d'expiration.

## SMTP
- ☐ Configuration SMTP enregistrée depuis l'UI.
- ☐ Test SMTP réussi avec un vrai serveur.
- ✅ Échec SMTP géré proprement (« Connexion SMTP impossible… »), affiché sans planter.
- ☐ Envoi d'un lien par email (depuis « Mes fichiers »).
- ✅ Mot de passe d'accès **non inclus par défaut** (case décochée, ressaisie obligatoire).
- ✅ Mot de passe SMTP non réaffiché après sauvegarde (« mot de passe configuré ») et **chiffré** en base.

## Configuration UI
- ✅ Modification de la durée de session depuis l'UI (persistée en base).
- ✅ Modification du quota par défaut depuis l'UI (wizard + Configuration).
- ✅ Modification de la taille max d'upload depuis l'UI (override de `$cfg`).
- ✅ Activation/désactivation du mode maintenance depuis l'UI (effet immédiat).
- ✅ **Aucune nouvelle variable ajoutée dans `config.local.php` / `.env`** (vérifié : grep négatif).

## Sécurité
- ✅ Accès admin refusé à un utilisateur simple (HTTP 403).
- ✅ CSRF requis sur les actions sensibles (POST sans token → refus).
- ✅ Anti-bruteforce login (compteur par IP/email, blocage) — logique testée (`selftest` + `login_blocked`).
- ☐ Fichiers uploadés non exécutables (servis en `attachment`, hors webroot dans `var_root`).
- ☐ Accès direct au `var_root` interdit par la configuration serveur (déjà recommandé par Jirafeau).
- ✅ Un utilisateur ne peut pas modifier un fichier qui ne lui appartient pas (contrôle serveur).
- ✅ Mode maintenance : utilisateur bloqué, **admin** conserve l'accès.
- ✅ Téléchargement journalisé (`file_download`) ; ☐ restriction téléchargement aux connectés (option).

## Journaux & statistiques
- ✅ Événements enregistrés (login, upload, config_update, user_create, password_change, file_download…).
- ✅ Page Journaux : filtrage par action, nettoyage manuel.
- ✅ Page Statistiques : compteurs utilisateurs/fichiers/volume, activité par période, top téléchargements.

## Maintenance / cron
- ✅ `php admin.php clean_custom` : purge journaux/tokens/événements + synchro liaisons orphelines.
- ☐ `clean_expired` / `clean_async` (Jirafeau d'origine) toujours fonctionnels.

---

## Procédure de test manuel rapide (navigateur)

1. `docker compose -f docker-compose.dev.yml up -d --build` → ouvrir http://localhost:8080
2. Compléter le wizard `setup.php` (créer l'admin).
3. Se déconnecter, vérifier que `/` redirige vers `login.php` et que l'upload est impossible sans compte.
4. Se reconnecter, **glisser-déposer** un fichier, vérifier le nom/taille affichés et l'upload.
5. Aller dans **Mes fichiers** : copier le lien, changer le mot de passe, modifier l'expiration, supprimer.
6. **Administration → Utilisateurs** : créer un utilisateur avec un petit quota ; se connecter avec lui ;
   tenter un upload trop gros (quota dépassé) puis un petit (accepté).
7. **Administration → Configuration** : modifier la durée de session, activer/désactiver la maintenance.
8. **Administration → SMTP** : configurer (si serveur dispo) et tester ; envoyer un lien depuis Mes fichiers.
9. **Administration → Journaux / Statistiques** : vérifier la traçabilité.
