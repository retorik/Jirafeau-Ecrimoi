# README_CUSTOM.md — Jirafeau personnalisé

Extension de **Jirafeau 4.7.1** ajoutant une vraie gestion de comptes, des quotas, une
administration complète depuis l'interface web, l'envoi de liens par email (SMTP) et une
sécurité renforcée — **sans casser l'existant** et **sans rien stocker dans `.env`**.

> Toute la configuration applicative nouvelle est administrable depuis l'UI et stockée dans
> une base **SQLite** (`var_root/jirafeau.sqlite`). `config.local.php` ne sert plus qu'à
> l'infrastructure (chemins, thème…).

---

## 1. Architecture de la solution

```
Jirafeau-master/
├── index.php / f.php / script.php / admin.php   # cœur Jirafeau (adapté, non réécrit)
├── setup.php            # assistant 1er admin (verrouillé ensuite)
├── login.php / logout.php
├── profile.php          # profil + changement de mot de passe
├── files.php            # « Mes fichiers » (CRUD propriétaire)
├── sendmail.php         # envoi d'un lien par email
├── admin_users.php / admin_config.php / admin_smtp.php / admin_stats.php / admin_logs.php
├── lib/custom/          # modules de l'extension (voir CHANGELOG)
│   ├── JirafeauDB.php JirafeauSettings.php JirafeauUser.php JirafeauUserFiles.php
│   ├── JirafeauSession.php JirafeauCrypt.php JirafeauMailer.php JirafeauAudit.php
│   ├── JirafeauRateLimit.php bootstrap.php admin_common.php
├── tests/selftest.php   # test automatisé du socle
└── docker-compose.dev.yml
```

**Stockage des données (dans `var_root`, hors webroot) :**
- `files/`, `links/`, `async/` : stockage Jirafeau d'origine (inchangé).
- `jirafeau.sqlite` : utilisateurs, fichiers suivis, paramètres, journaux, sessions persistantes.
- `secret.key` : clé de chiffrement des secrets (mot de passe SMTP), mode `0600`.

---

## 2. Prérequis

- PHP ≥ 7.4 (testé sur **8.3**) avec extensions **`pdo_sqlite`** et **`sodium`** (incluses par défaut dans `php:8.3-fpm-alpine`).
- Un dossier `var_root` accessible en écriture par le serveur web.

---

## 3. Démarrage local (Docker — conteneur `jirafeau-dev`)

```bash
# Construire et lancer
docker compose -f docker-compose.dev.yml up -d --build
# → http://localhost:8080

# Logs
docker compose -f docker-compose.dev.yml logs -f

# Arrêt
docker compose -f docker-compose.dev.yml down
```

Le code source est monté en direct dans le conteneur (édition sans rebuild). Les données
vivent dans le volume `jirafeau_dev_data` (`/data` = `var_root`).

---

## 4. Création du premier administrateur

1. À la première visite, `index.php` redirige automatiquement vers **`setup.php`**.
2. Renseignez l'**email** et le **mot de passe** du 1ᵉʳ admin (politique : ≥ 12 caractères,
   majuscule, minuscule, chiffre, caractère spécial), ainsi que le **quota par défaut** et la
   **taille max d'upload**.
3. À la validation, le compte est créé, l'écran se **verrouille** définitivement et vous êtes
   connecté puis redirigé vers l'administration.

---

## 5. Accéder à l'administration

- Connectez-vous via **`login.php`** avec un compte de rôle `admin`, puis cliquez sur
  **Administration** dans le menu (ou allez sur `admin.php`).
- Onglets : **Fichiers** (outils Jirafeau d'origine) · **Utilisateurs** · **Configuration** ·
  **SMTP** · **Statistiques** · **Journaux**.
- L'authentification admin « legacy » par `admin_password` reste possible (rétro-compatibilité).

---

## 6. Configurer le SMTP depuis l'UI (envoi de liens par email)

1. **Administration → SMTP**.
2. Renseignez serveur, port, sécurité (none/TLS/STARTTLS/SSL), utilisateur, mot de passe,
   adresse et nom d'expéditeur, sujet et (optionnel) templates.
3. Cochez **Activer l'envoi d'emails** et **Enregistrer**.
4. Cliquez **Envoyer un test** pour valider.
5. Le **mot de passe SMTP** est chiffré et n'est jamais réaffiché (« mot de passe configuré » +
   possibilité de le modifier/supprimer).

**Variables de template :** `{{file_name}} {{download_link}} {{expire_date}} {{sender_email}}
{{custom_message}} {{access_password}}`.

**Envoyer un lien :** depuis **Mes fichiers**, bouton « ✉ Envoyer par email ». Le mot de passe
d'accès n'est **jamais** inclus par défaut (case à cocher + ressaisie obligatoire).

---

## 7. Créer un utilisateur / définir un quota

- **Administration → Utilisateurs → Créer un utilisateur** : email, mot de passe, rôle,
  quota (Go ; `0` = quota par défaut global).
- Sur chaque utilisateur : modifier rôle/quota/état, **réinitialiser le mot de passe**, supprimer.
- Le quota par défaut global se règle dans **Configuration → Quotas**.
- Garde-fous : impossible de supprimer/désactiver/rétrograder le **dernier administrateur** ni
  son propre compte.

---

## 8. Utiliser « Mes fichiers »

Tout utilisateur connecté voit **uniquement ses fichiers** : nom, taille, dates, expiration,
nombre de téléchargements, protection par mot de passe, état, lien copiable. Actions possibles :
- changer / retirer le **mot de passe** d'accès,
- changer la **date d'expiration**,
- **supprimer** le fichier (confirmation),
- **envoyer le lien par email** (si SMTP activé).

Les vérifications de propriété sont faites **côté serveur** (un utilisateur ne peut pas agir sur
le fichier d'un autre).

---

## 9. Modifier les paramètres depuis l'UI

**Administration → Configuration**. Sections : Général, Upload, Quotas, Sessions et cookies,
Sécurité, Maintenance, Nettoyage/journaux. Exemples : durée de session, « Se souvenir de moi »,
politique de mot de passe, quota par défaut, taille max d'upload, anti-bruteforce, en-têtes de
sécurité, mode maintenance, rétention des journaux. **Aucune** de ces options n'est dans `.env`.

---

## 10. Nettoyage automatique (cron)

Le conteneur exécute déjà le nettoyage Jirafeau. Commandes disponibles :

```bash
php admin.php clean_expired   # fichiers expirés (Jirafeau d'origine)
php admin.php clean_async     # transferts incomplets (Jirafeau d'origine)
php admin.php clean_custom    # NOUVEAU : journaux (rétention), tokens « remember »,
                              # événements anti-bruteforce, liaisons orphelines
```

Exemple de cron (toutes les nuits) :
```
0 3 * * *  php /www/admin.php clean_expired && php /www/admin.php clean_async && php /www/admin.php clean_custom
```
La **rétention des journaux** est paramétrable dans Configuration.

---

## 11. Options de sécurité disponibles

- Connexion par email + `password_hash`, politique de complexité configurable.
- Sessions sécurisées (HttpOnly, Secure auto/forcé, SameSite), expiration et rotation d'ID.
- « Se souvenir de moi » (jeton selector/validator, rotation à chaque usage).
- Anti-bruteforce par IP et par email (tentatives max + blocage temporaire), message générique.
- CSRF sur toutes les actions sensibles ; en-têtes HTTP ; CSP simple optionnelle.
- Upload réservé aux comptes (anonyme désactivable), quota par utilisateur, limite uploads/h.
- Restriction optionnelle du **téléchargement** aux utilisateurs connectés.
- Mode maintenance (admins exceptés ; téléchargements autorisables ou non).
- Mot de passe SMTP chiffré (libsodium), clé hors base.

---

## 12. Pourquoi les nouvelles options ne sont pas dans `.env`

Le cahier des charges l'impose et c'est cohérent : ces réglages doivent être **modifiables par
l'admin depuis l'UI**, validés côté serveur et historisés. Ils vivent donc dans la table
`app_settings` (SQLite). `config.local.php` (et, en Docker, les variables `environment:`) ne
servent qu'à l'**infrastructure** (chemins, thème, web_root) — aucune option SMTP/sessions/
quota/maintenance n'y est ajoutée.

---

## 13. Limites connues

- Le **mot de passe d'accès d'un fichier** est stocké en `md5` (format Jirafeau d'origine,
  non réversible) : pour l'inclure dans un email, l'expéditeur doit le ressaisir.
- La **clé de chiffrement** et la base SQLite résident dans `var_root` : si ce dossier fuit,
  les secrets fuient. La séparation clé/DB protège surtout contre une fuite de la **seule** base
  (ex. injection SQL).
- Les **liens créés avant** l'installation de l'extension ne sont pas rattachés à un compte.
- Pas d'auto-inscription : seuls les admins créent des comptes (conforme au cahier des charges).
- SMTP : client minimal (AUTH LOGIN). Pas d'OAuth2.

---

## 14. Tests

- Socle : `docker run --rm -v "$PWD":/app -w /app php:8.3-cli-alpine php tests/selftest.php`
- Checklist fonctionnelle manuelle : voir **`TESTS_JIRAFEAU_CUSTOM.md`**.

---

## 15. Déploiement / mise en service

> ⚠️ À faire **après** une sauvegarde vérifiée de `var_root` (fichiers + base SQLite)
> et de `config.local.php`.

### Principe
L'application se construit **depuis les sources** via le `Dockerfile` du dépôt
(`php:8.3-fpm-alpine` + lighttpd, qui embarquent `pdo_sqlite` et `sodium`).
La configuration d'infrastructure (chemins, mot de passe admin de secours, web_root,
organisation, titre…) est injectée par les **variables d'environnement** du
`docker-compose` (voir `docker/README.md` et `docker/docker_config.php`). Toutes les
**autres options** (sessions, SMTP, quotas, sécurité, maintenance…) sont administrables
depuis l'UID et stockées en **SQLite**, jamais dans `.env`.

### Variables d'environnement utiles (compose de production)
| Variable | Rôle |
|---|---|
| `WEB_ROOT` | URL publique avec slash final (ex. `https://mon.domaine/`) |
| `VAR_ROOT` | Dossier de données (ex. `/data/`) — contient `jirafeau.sqlite` + `secret.key` |
| `ORGANISATION` | Marque affichée dans la barre du haut |
| `TITLE` | Titre de l'onglet navigateur |
| `ADMIN_PASSWORD` | Mot de passe admin **de secours** (legacy) — non requis si un compte admin existe |
| `UPLOAD_PASSWORD` / `UPLOAD_IP_NO_PASSWORD` | Hérité de Jirafeau, sans effet tant que l'upload anonyme reste désactivé |

### Étapes
1. **Sauvegarde** du `var_root` et de la config existante.
2. **Déployer le code** sur le serveur (l'extension est additive, non destructive).
3. **Construire et lancer** l'image depuis les sources (`docker compose build && docker compose up -d`).
4. **Première visite** → redirection vers `setup.php` : création du 1ᵉʳ admin ; la base
   SQLite et la clé `secret.key` sont créées automatiquement dans `var_root`.
5. Vérifier les **permissions** du `var_root` (accès lecture/écriture par l'utilisateur web).
6. Programmer le **cron de nettoyage** (voir section 10).
7. Renseigner **Administration → Configuration → « URL du code source »** avec l'URL du
   dépôt public (obligation AGPL : offrir le code source réellement exécuté).

### Mises à jour
Re-déployer les sources puis reconstruire l'image :
`docker compose build && docker compose up -d`. Les données (`var_root`, base SQLite,
réglages, secret) sont conservées car montées en volume hors de l'image. Pensez à
**pousser les modifications sur le dépôt public** pour garder les sources AGPL à jour.

### Rollback
Conserver une copie de l'ancien `docker-compose.yml` (ou de l'ancienne image). En cas de
souci, restaurer ce fichier et relancer `docker compose up -d`.

> Les chemins, noms de conteneur et commandes exactes de **l'instance de production**
> sont consignés dans `DEPLOIEMENT_PROD.md` (non versionné, local au serveur d'admin).
