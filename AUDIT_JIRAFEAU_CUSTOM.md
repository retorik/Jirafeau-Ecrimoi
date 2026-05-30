# AUDIT_JIRAFEAU_CUSTOM.md

> Audit initial obligatoire avant toute modification.
> Projet : **Jirafeau 4.7.1** (dépôt web de fichiers, PHP, sans base de données).
> Date : 2026-05-29.

---

## 1. Structure du projet

```
Jirafeau-master/
├── index.php              # Page d'upload (formulaire + auth upload)
├── f.php                  # Page de téléchargement (sert les fichiers)
├── script.php             # API d'upload (sync + async par chunks)
├── admin.php              # Interface d'administration
├── install.php            # Assistant d'installation initial
├── tos.php                # Conditions d'utilisation
├── composer.json          # Métadonnées (aucune dépendance PHP réelle)
├── docker-compose.yaml    # Stack Docker (port 8080 -> 80)
├── Dockerfile             # Image PHP/Apache
├── docker/                # Entrypoint + scripts Docker
├── lib/
│   ├── config.original.php   # Configuration par défaut ($cfg[...])
│   ├── config.local.php      # (généré) Surcharge locale de la config
│   ├── settings.php          # Chargeur de config + constantes globales
│   ├── functions.php         # Cœur logique (~2027 lignes)
│   ├── functions.js.php      # JS d'upload (async chunked, progression)
│   ├── lang.php              # Système de traduction (fonction t())
│   ├── locales/*.json        # ~50 langues (fr.json, en.json, ...)
│   └── template/
│       ├── header.php        # <head>, CSS, logo (PAS de menu de navigation)
│       └── footer.php        # Copyright, liens TOS/organisation
├── media/                 # Thèmes CSS (.css.php) : courgette, dark-courgette, modern, ...
└── screenshots/, LICENSES/, ...
```

**Type d'installation** : code source officiel (branche `master`), version `4.7.1` (définie dans `lib/settings.php`).

---

## 2. Fichiers importants identifiés

| Domaine | Fichier(s) | Fonctions clés |
|---|---|---|
| Config | `lib/settings.php`, `lib/config.original.php`, `lib/config.local.php` | chargement par `array_merge`, `jirafeau_export_cfg()` |
| Auth admin | `admin.php`, `lib/functions.php` | `jirafeau_admin_session_start/logged/end()`, `jirafeau_admin_csrf_field()` |
| Auth upload | `index.php`, `lib/functions.php` | `jirafeau_challenge_upload()`, `jirafeau_challenge_upload_password()` |
| Upload | `script.php`, `lib/functions.php` | `jirafeau_upload()`, `jirafeau_add_file()`, `jirafeau_async_init/push/end()` |
| Liens | `lib/functions.php` | `jirafeau_get_link()`, `jirafeau_delete_link()`, `base_16_to_64()`, `s2p()` |
| Téléchargement | `f.php` | vérif password/expiration/one-time, X-Sendfile |
| Nettoyage | `lib/functions.php` | `jirafeau_admin_clean()`, `jirafeau_admin_clean_async()` |
| Stats | `lib/functions.php`, `f.php` | `jirafeau_get_download_stats()`, `jirafeau_write_download_stats()` |
| UI | `index.php`, `lib/template/`, `media/*/style.css.php` | thèmes clair/sombre |
| i18n | `lib/lang.php`, `lib/locales/*.json` | `t()`, `translate()` (JS) |

---

## 3. Système actuel d'authentification

**Deux périmètres distincts, aucun compte utilisateur :**

### Admin
- 3 mécanismes hiérarchiques dans `admin.php` :
  1. Restriction par IP (`$cfg['admin_ip']`, CIDR IPv4).
  2. HTTP Auth (`$cfg['admin_http_auth_user']`).
  3. Mot de passe web : `$cfg['admin_password']` = **SHA256** du mot de passe, vérifié avec `hash_equals()`.
- Session PHP : `jirafeau_admin_session_start()` pose `$_SESSION['admin_auth']=true` + `$_SESSION['admin_csrf']` (token `md5(uniqid(mt_rand(),true))`).
- CSRF : vérifié sur **toutes** les actions POST admin via `jirafeau_admin_session_logged()`.

### Upload
- Mot de passe d'upload **partagé** (`$cfg['upload_password']`, tableau).
- ⚠️ **Comparé en clair** (`$password == $p`), aucun hash (`functions.php:~1423`).
- Restrictions IP possibles (`upload_ip`, `upload_ip_nopassword`).
- `$_SESSION['user_auth']` posé après login upload réussi.

### Politique de mot de passe
- **Aucune** politique de complexité pour l'accès admin/upload.
- Politique existante uniquement pour les **mots de passe de fichiers** (`download_password_policy`, regex optionnelle).

---

## 4. Système actuel de stockage des fichiers

- **Pas de base de données.** Tout sur le système de fichiers, sous `var_root` (dossier au nom aléatoire, hors index).
- Arborescence :
  ```
  var_root/
  ├── files/   (VAR_FILES)  -> contenu physique + <hash>_count (déduplication)
  ├── links/   (VAR_LINKS)  -> métadonnées des liens + <link>_download (stats)
  └── async/   (VAR_ASYNC)  -> uploads en cours (chunked)
  ```
- Sharding des chemins via `s2p()` (blocs de 8 caractères).
- **Format d'un fichier « link »** (11 lignes, séparées par `\n`) :
  1. `file_name` · 2. `mime_type` · 3. `file_size` · 4. `key` (md5 du mot de passe ou vide) · 5. `time` (timestamp d'expiration, `-1` = jamais) · 6. `hash` (fichier physique) · 7. `onetime` (`O`/`R`) · 8. `upload_date` · 9. `ip` uploader · 10. `link_code` (code de suppression, 5 hex) · 11. `crypted` (`C2`/`C`/`O`).
- Déduplication via compteur `<hash>_count`.
- Chiffrement optionnel : **Sodium** (XChaCha20-Poly1305, moderne) ou mcrypt (legacy, lecture seule).

**Conséquence majeure pour le projet** : il n'existe **aucune notion de propriétaire** sur un fichier. Associer un fichier à un utilisateur nécessitera une table de liaison (voir stratégie).

---

## 5. Système actuel de génération des liens

- `link_name` = `substr(base_16_to_64(md5_file(fichier_link)), 0, $cfg['link_name_length'])` (8 par défaut).
- Code de suppression = `jirafeau_gen_random(5)`.
- URLs : `f.php?h=<link>` (page), `&d=1` (download direct), `&p=1` (preview), `&d=<code>` (suppression), `&k=<clé>` (déchiffrement).
- Shortlinks optionnels via `.htaccess` (mod_rewrite).

---

## 6. Système actuel de protection par mot de passe (fichiers)

- Mot de passe d'un fichier stocké en **md5** (ligne 4 du link). Vérifié avec `hash_equals($link['key'], md5($_POST['key']))` + `sleep(2)` en cas d'échec (anti-bruteforce léger).
- Politique de complexité configurable pour ces mots de passe (`download_password_policy`).
- ⚠️ MD5 est faible pour du stockage de secret, mais ici c'est un mot de passe d'accès à usage court — acceptable, à ne pas dégrader.

---

## 7. Système actuel de statistiques

- **Par lien uniquement** : nombre de téléchargements, date + IP du dernier téléchargement (`<link>_download`).
- Métadonnées par lien : date d'upload, IP uploader, taille, MIME, one-time, chiffrement, expiration.
- **Aucune statistique globale**, aucun agrégat, aucune notion par utilisateur (puisqu'il n'y a pas d'utilisateur).
- Affichage admin via `jirafeau_admin_list()` (recherche par nom/hash/lien).

---

## 8. Système actuel de configuration

- **Fichiers PHP**, pas de base.
- `lib/config.original.php` = valeurs par défaut ; `lib/config.local.php` (généré par `install.php`) surcharge via `array_merge`.
- Écriture par `jirafeau_export_cfg()` (`var_export` → fichier PHP). **Modifiable par l'installeur uniquement**, pas via une UI de réglages.
- En Docker : les variables `environment:` du `docker-compose.yaml` (ex. `ADMIN_PASSWORD`) sont injectées dans `config.local.php` par l'entrypoint au démarrage.

---

## 9. Présence d'une base de données

- ❌ **Aucune.** Stockage 100 % fichiers.
- PDO/SQLite : extension `pdo_sqlite` quasi toujours disponible dans les images PHP standard (à confirmer dans l'image Docker du projet) → **candidat idéal** pour les nouvelles données structurées.

---

## 10. Présence d'un système de session

- ✅ Sessions PHP natives (`session_start()` dans `admin.php` et `index.php`).
- Clés : `$_SESSION['admin_auth']`, `$_SESSION['admin_csrf']`, `$_SESSION['user_auth']`.
- ⚠️ **Aucune** configuration de durée de vie, de cookie (`HttpOnly`/`Secure`/`SameSite`), ni de rotation d'ID hors login admin. Aucune notion de « Se souvenir de moi ».

---

## 11. Présence de fichiers `.env`

- ❌ **Aucun fichier `.env`** dans le projet.
- La configuration applicative passe par `config.local.php` (et, en Docker, par les variables `environment:` du compose).
- ✅ La contrainte critique « ne rien écrire dans `.env` » est donc naturellement respectée : aucun `.env` n'existe et il ne faut pas en introduire. Les nouveaux réglages iront en base (voir §13).

---

## 12. Points de vigilance

1. **Pas de propriétaire de fichier** : le modèle actuel ne lie pas un upload à une identité. C'est le changement structurel le plus important à introduire (table de liaison `user_files`).
2. **PHP absent en local (Mac)** : les tests d'exécution devront passer par **Docker** (`docker-compose`). Prévoir un conteneur dédié et le documenter (règle interne §11 du CLAUDE.md global → demander le nom du conteneur).
3. **Compatibilité des liens existants** : le format « link » à 11 lignes ne doit pas être cassé. Toute métadonnée supplémentaire (ex. `owner`) devra être stockée **à part** (en base), pas en modifiant le format link, ou ajoutée en fin de fichier de façon rétrocompatible.
4. **Upload password en clair** : à ne pas réutiliser tel quel ; le nouveau système d'auth utilisateur devra utiliser `password_hash()`.
5. **Mélange CLI/web dans `admin.php`** : le nettoyage cron passe par `php admin.php clean_expired`. À préserver et étendre proprement.
6. **i18n** : toute nouvelle chaîne UI devrait passer par `t()` / `translate()` et `fr.json` pour rester cohérente (au minimum FR + EN).
7. **AGPL-3.0** : licence à respecter ; conserver les en-têtes de licence dans les fichiers modifiés/créés.
8. **`functions.php` monolithique** (~2000 lignes) : pour rester maintenable, isoler le nouveau code dans des modules dédiés (`lib/jirafeau_user.php`, `lib/jirafeau_db.php`, `lib/jirafeau_settings_store.php`, etc.) plutôt que de tout entasser.

---

## 13. Stratégie proposée (avant modification)

### Principe directeur
Adapter l'existant **par couches additives**, sans réécriture. Jirafeau continue de fonctionner ; on ajoute une couche « comptes + réglages + administration » par-dessus.

### Choix de stockage : **SQLite** (priorité 2 du cahier des charges)
- Le système de config par fichier PHP n'est pas adapté à des données dynamiques (users, quotas, logs, settings modifiables en UI).
- SQLite = 1 fichier, zéro serveur, PDO disponible, parfaitement aligné avec « léger et maintenable ».
- Emplacement : **dans `var_root`** (dossier secret hors webroot), ex. `var_root/jirafeau.sqlite`. Protégé comme le reste des données.
- `config.local.php` reste pour l'**infrastructure** (web_root, var_root, style…). Les **nouveaux réglages administrables** vont dans la table `app_settings`. **Aucun `.env`.**

### Tables prévues (SQLite)
- `users` (id, email, password_hash, role, is_active, quota_bytes, created_at, updated_at, last_login_at, created_by).
- `user_files` (id, user_id, link_name, file_hash, original_name, size_bytes, created_at, expires_at, is_deleted) — **liaison** vers les liens Jirafeau existants, sans modifier leur format.
- `app_settings` (key, value, type, updated_at, updated_by) — tous les réglages UI.
- `smtp_settings` (ou rangé dans `app_settings`, mot de passe chiffré).
- `audit_logs` (id, user_id, ip, action, status, details, created_at).
- `sessions` (optionnel : remember-me tokens) ou jetons « remember me » dédiés.
- `rate_limits` (anti-bruteforce simple : clé IP/email, compteur, fenêtre).

### Couche d'accès
- Nouveau module `lib/JirafeauDB.php` (singleton PDO SQLite + migrations idempotentes au boot).
- Modules métier : `lib/JirafeauUser.php`, `lib/JirafeauSettings.php`, `lib/JirafeauAudit.php`, `lib/JirafeauMailer.php`.
- Helpers d'accès centralisés : `require_login()`, `require_admin()`, `require_owner($link)`, `check_quota()`, `csrf_field()/csrf_check()`.

### Découpage en phases (implémentation progressive, vérifiée à chaque étape)
- **Phase 0 — Socle** : module DB SQLite + migrations + store de settings + journal d'audit + helpers CSRF/session. Wizard de première init (création du 1ᵉʳ admin) tant qu'aucun admin n'existe.
- **Phase 1 — Auth & sessions** : login email/mot de passe (`password_hash`), politique 12+ caractères, sessions sécurisées (HttpOnly/Secure/SameSite), « Se souvenir de moi », anti-bruteforce, logout/rotation.
- **Phase 2 — Restriction upload** : aucun upload sans compte connecté ; câblage dans `index.php`/`script.php`. Liaison upload→propriétaire (`user_files`).
- **Phase 3 — Espace utilisateur** : page « Mes fichiers » (CRUD limité au propriétaire), profil, changement de mot de passe.
- **Phase 4 — Quotas** : quota par utilisateur + défaut global, vérification avant upload.
- **Phase 5 — Administration** : gestion utilisateurs + page « Configuration » (Général / Upload / Sessions / Sécurité / SMTP / Quotas / Maintenance / Nettoyage-logs).
- **Phase 6 — SMTP** : config + test + envoi du lien par email après upload (avec case « inclure le mot de passe » décochée par défaut, mot de passe SMTP jamais affiché).
- **Phase 7 — UI upload modernisée** : drag & drop, retours visuels, copie en 1 clic, bouton email (JS léger, sans framework lourd).
- **Phase 8 — Sécurité renforcée** : CSRF généralisé, en-têtes HTTP, durcissement upload, message de login générique.
- **Phase 9 — Stats & logs** : page statistiques agrégées + journal d'activité consultable.
- **Phase 10 — Maintenance & nettoyage** : mode maintenance, rétention logs, commande cron étendue (sessions/logs/quotas).
- **Phase 11 — Docs & tests** : `README_CUSTOM.md`, `TESTS_JIRAFEAU_CUSTOM.md`, `CHANGELOG_JIRAFEAU_CUSTOM.md` tenus à jour en continu.

### Garde-fous
- Vérification fonctionnelle après chaque phase (via Docker, PHP n'étant pas installé en local).
- Aucune suppression de fonctionnalité existante ; compatibilité des liens préservée.
- Mot de passe SMTP chiffré (clé dérivée d'un secret applicatif) ; jamais affiché en clair.
- Toute action sensible : protection CSRF + journalisation.
- Code nouveau isolé dans des modules dédiés pour ne pas alourdir `functions.php`.

---

## Annexe — Décisions à valider avec le commanditaire

1. **SQLite** comme stockage des nouvelles données (recommandé) — OK ?
2. **Conteneur Docker** : nom à utiliser pour le dev local (tests d'exécution) ? (règle interne : documenter le nom).
3. **Migration des liens existants** : faut-il rattacher les liens déjà créés à un utilisateur (ex. un compte « legacy/import »), ou les laisser orphelins/publics ?
4. **Ordre de priorité** des phases si livraison incrémentale souhaitée.
