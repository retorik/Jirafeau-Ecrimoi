# CHANGELOG_JIRAFEAU_CUSTOM.md

Journal des modifications de la personnalisation Jirafeau (comptes, quotas, admin UI, SMTP).
Base : Jirafeau 4.7.1. Toutes les nouvelles options sont stockées en **SQLite**, jamais dans `.env`.

---

## [Custom 1.2] — 2026-06-02

### Authentification de l'upload
- **Suppression définitive du mot de passe d'upload « legacy ».** L'accès à l'envoi de
  fichiers est désormais gouverné **uniquement par le compte utilisateur** (email + mot de passe).
  - `index.php` : retrait du bloc de challenge (mot de passe d'upload + IP) et du formulaire
    « Mot de passe : ». Un visiteur non connecté est déjà redirigé vers `login.php`.
  - `script.php` autorisait déjà l'upload par compte (le challenge mot de passe/IP ne
    s'appliquait qu'à l'upload anonyme) — inchangé.
  - Prod : retrait des variables d'environnement `UPLOAD_PASSWORD` et `UPLOAD_IP_NO_PASSWORD`
    du `docker-compose.yml` pour que `config.local.php` reste propre après chaque rebuild.

---

## [Custom 1.1] — 2026-05-30

### Interface (refonte « moderne neutre »)
- Nouvelle feuille `media/custom.css` (chargée après le thème) : palette claire neutre,
  typographie sans-serif, cartes, boutons, focus, **mode sombre** automatique.
- **Barre de navigation supérieure** pleine largeur avec la marque (issue de `ORGANISATION`),
  liens à gauche, e-mail + déconnexion à droite ; menus refactorés en classes `jrf-*`.
- **Responsive** : menu empilé, tableaux défilables, champs pleine largeur sur mobile ;
  zone d'upload (dropzone) corrigée (ne déborde plus).
- En-têtes HTTP **no-cache** sur les pages HTML + cache-buster sur `custom.css`.
- Page d'administration `admin.php` modernisée (lisibilité, suppression du n° de version).

### Comportement
- `admin.php` : dès qu'un compte existe, l'accès non authentifié **redirige vers la page
  de connexion par compte** (au lieu de l'ancien prompt « mot de passe administrateur »).
- Connexion → atterrissage par défaut sur la page **Envoyer**.
- **Envoi du lien par email directement depuis l'écran de résultat d'upload** (bouton visible
  si le SMTP est activé), en plus de « Mes fichiers ».
- SMTP : « SSL/TLS » = TLS implicite (port 465), « STARTTLS » (port 587) ; messages d'erreur
  explicites.

### Marque / licence
- Retrait des mentions « Jirafeau » et du bandeau de copyright visibles (titre, pied de page,
  page d'API, script Bash, interface admin) ; marque = `ORGANISATION`/`TITLE`.
- Réglage **« URL du code source »** + lien discret « Code source » en pied de page
  (conformité AGPL-3.0 : offrir les sources réellement exécutées). Les en-têtes de licence
  restent dans les fichiers source.

### Déploiement
- Production servie par une **image construite depuis les sources** (`build: ./app`) au lieu de
  l'image officielle ; données (SQLite, secret, fichiers) montées en volume hors image.
- Documentation : voir `README_CUSTOM.md` (section 15). Détails d'infrastructure prod dans un
  fichier local non versionné.

---

## [Custom 1.0] — 2026-05-29

### Ajouté — Socle technique (`lib/custom/`)
- `JirafeauDB.php` : couche d'accès **SQLite (PDO)**, base unique `var_root/jirafeau.sqlite`, migrations idempotentes (tables `users`, `user_files`, `app_settings`, `audit_logs`, `remember_tokens`, `rate_events`). Alignement automatique du groupe de fichier sur le dossier de données (compatibilité web/cron root).
- `JirafeauCrypt.php` : chiffrement des secrets (mot de passe SMTP) via **libsodium**, clé hors base dans `var_root/secret.key` (0600).
- `JirafeauSettings.php` : registre typé de tous les paramètres administrables + application sur `$cfg`.
- `JirafeauUser.php` : comptes (CRUD), `password_hash(PASSWORD_DEFAULT)`, politique de mot de passe, authentification, quotas effectifs.
- `JirafeauUserFiles.php` : liaison **fichier → propriétaire** (sans modifier le format de lien Jirafeau) + agrégats.
- `JirafeauSession.php` : sessions sécurisées (HttpOnly/Secure/SameSite), expiration, rotation d'ID, « Se souvenir de moi » (selector/validator).
- `JirafeauAudit.php` : journal d'activité.
- `JirafeauRateLimit.php` : limitation glissante (anti-bruteforce, uploads/h, emails/h).
- `JirafeauMailer.php` : client **SMTP léger** (none/TLS/STARTTLS/SSL, AUTH LOGIN), sans dépendance.
- `bootstrap.php` : helpers globaux (`jirafeau_current_user`, `jirafeau_is_admin`, CSRF, en-têtes, maintenance, quota, enregistrement de lien, nettoyage).
- `admin_common.php` : garde + en-tête/onglets communs aux pages admin.

### Ajouté — Pages
- `setup.php` : **assistant de première initialisation** (création du 1ᵉʳ admin), verrouillé dès qu'un compte existe.
- `login.php` / `logout.php` : connexion par **email + mot de passe**, « Se souvenir de moi », anti-bruteforce, déconnexion CSRF.
- `profile.php` : profil utilisateur + **changement de mot de passe**.
- `files.php` : **« Mes fichiers »** (liste + CRUD limité au propriétaire : mot de passe, expiration, suppression, lien, envoi email).
- `sendmail.php` : **envoi du lien par email** (propriétaire uniquement, mot de passe jamais inclus par défaut, rate-limit).
- `admin_users.php` : gestion des utilisateurs (créer, modifier rôle/quota/état, réinitialiser mot de passe, supprimer).
- `admin_config.php` : page **Configuration** (Général, Upload, Quotas, Sessions, Sécurité, Maintenance, Nettoyage).
- `admin_smtp.php` : configuration **SMTP** + test d'envoi (mot de passe masqué/chiffré).
- `admin_stats.php` : **statistiques** agrégées (utilisateurs, fichiers, volume, par période, top téléchargements).
- `admin_logs.php` : **journal d'activité** consultable + filtre + nettoyage manuel.

### Modifié — Fichiers cœur (additif, non destructif)
- `lib/settings.php` : chargement du bootstrap custom en fin de fichier.
- `lib/template/header.php` : **barre de navigation** selon l'état de connexion (Envoyer / Mes fichiers / Profil / Administration / Déconnexion).
- `index.php` : session sécurisée, redirection wizard si aucun compte, **upload interdit sans compte** (sauf upload anonyme activé), mode maintenance, **drag & drop** + retour visuel du fichier sélectionné.
- `script.php` (API d'upload) : gate compte/anonyme, **vérification de quota**, limite d'uploads/h, **enregistrement de la propriété** (sync + async), blocage en maintenance.
- `f.php` (téléchargement) : maintenance, **restriction optionnelle aux connectés**, en-têtes de sécurité, **journalisation des téléchargements**, synchro propriété à la suppression/one-time.
- `admin.php` : **accès admin par compte** (en plus de l'auth legacy par mot de passe conservée), onglets vers les nouvelles pages, CSRF renforcé sur les actions, nouvelle commande CLI `clean_custom`, synchro propriété sur suppression.
- `lib/functions.js.php` : envoi de la taille du fichier à l'init asynchrone (pré-check quota).

### Sécurité
- Mots de passe comptes hachés (`password_hash`), politique configurable (≥ 12 car., maj/min/chiffre/spécial).
- Protection **CSRF** (jeton de session) sur toutes les actions sensibles des nouvelles pages.
- En-têtes HTTP (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, CSP optionnelle).
- Message de connexion **générique** (pas d'énumération d'utilisateurs).
- Anti-bruteforce par IP et par email, blocage temporaire.
- Mot de passe SMTP **chiffré**, jamais réaffiché.

### Infrastructure
- `docker-compose.dev.yml` : environnement de dev local, conteneur **`jirafeau-dev`** (port 8080), données dans le volume `jirafeau_dev_data`.
- `.gitignore` : ajout `*.sqlite*`, `secret.key`, `jirafeau_data/`.
- `tests/selftest.php` : test automatisé du socle (34 assertions).

### Notes de compatibilité
- Les **liens existants** (créés avant la mise à jour) restent téléchargeables ; ils ne sont simplement pas rattachés à un compte (orphelins/publics).
- L'authentification admin legacy (`admin_password` sha256) reste fonctionnelle.
- Prérequis : extensions PHP **`pdo_sqlite`** et **`sodium`** (présentes par défaut dans l'image `php:8.3-fpm-alpine` du projet).
