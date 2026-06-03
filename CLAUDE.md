# Portail Wipsee — Maison de l'Europe Wipsee 40

Portail d'accès associatif en PHP, hébergé sur un NAS Synology (Web Station),
authentification SSO via Synology OIDC.

## Déploiement

- **Upload manuel** : l'utilisateur dépose les fichiers lui-même dans `/volume1/web/` via DSM (pas de SFTP/SSH automatique — refusé, voir mémoire).
- **GitHub** : https://github.com/mlebrun40/Wipsee-Portail (compte `mlebrun40`, branche `main`).
- **`config.php` n'est JAMAIS commité** (contient les mots de passe — protégé par `.gitignore`). Template dans `config.example.php`.
- **À chaque modification** : incrémenter `APP_VERSION` dans `config.php`.

## URLs & infrastructure

- Portail public : `https://portail.wipseeconnect.eu` (IP interne `192.168.1.253`)
- SSO externe : `https://sso.wipseeconnect.eu` (reverse proxy retire le préfixe `/wipsso` → endpoints en `/webman/sso/...`)
- Redirect URI OIDC : `https://portail.wipseeconnect.eu/sso/callback.php`
- LDAP/SMTP/IMAP/DSM : tous sur `192.168.1.253` (réseau interne)
- Email d'un utilisateur = `{username}@wipseeconnect.eu` (constante `MAIL_DOMAIN`)

## Architecture des fichiers

| Chemin | Rôle |
|---|---|
| `config.php` | Config centrale (secrets, liens, chemins) — **non commité** |
| `index.php` | Portail : login SSO + dashboard de liens groupés par catégorie |
| `sso/oidc.php` | Librairie OIDC (endpoints hardcodés, JWT RS256 via JWKS) |
| `sso/login.php` | Redirige vers Synology SSO (gère `?redirect=` même si déjà connecté) |
| `sso/callback.php` | Traite le callback OIDC, crée `$_SESSION['user']` |
| `sso/debug.php` | Diagnostic (à supprimer en prod) |
| `admin/links.php` | CRUD des liens du portail (→ `data/links.json`) |
| `admin/users.php` | Gestion utilisateurs : liste via API DSM, groupes via LDAP, désactivation/expiration/reset mdp/quota |
| `admin/user_sheet.php` | Fiche d'accès imprimable (PDF navigateur) après création/reset de compte |
| `admin/system.php` | Supervision NAS : CPU, RAM, stockage, connexions, Hyper Backup |
| `admin/security.php` | Journal des connexions au portail + blocage d'IP (AutoBlock) |
| `admin/dsm_api.php` | Client API Synology DSM (`SynologyDsmApi`) |
| `profile/index.php` | Profil self-service : voir infos + changer mot de passe + éditer nom |
| `scans/index.php` | Visionneuse de scans — public OU confidentiel via `?type=` |
| `scans/download.php` | Téléchargement sécurisé (anti-traversée de chemin) |
| `deposits/index.php` | Dépôt sécurisé : déposer un fichier pour une personne + email |
| `deposits/download.php` | Téléchargement réservé au destinataire/déposant |
| `deposits/mailer.php` | Mailer SMTP (none/SSL/STARTTLS + AUTH LOGIN) |
| `notifications/` | **DÉSACTIVÉ** — système mail retiré du portail (lien supprimé) |

## Concepts clés

### Authentification
- OIDC Synology : scopes `openid email groups` (pas `profile`).
- Claims JWT Synology : `sub`, `username` (pas `preferred_username`), `email`, `groups[]`.
- `$_SESSION['user']` = `{username, firstname, lastname, email, groups[], sub, id_token, access_token, logged_at}`.
- Expiration session : 4 h (`logged_at`).
- Pas d'`end_session_endpoint` → logout = destruction session locale + redirect `/`.
- Le mot de passe utilisateur n'est PAS en session (OIDC).

### Gestion des utilisateurs (admin/users.php)
- **Écriture (create/modify/delete) = API DSM** (`SYNO.Core.User`) — `ldap_add/modify/delete` NE FONCTIONNE PAS sur Synology.
- **Liste = API DSM** (`SYNO.Core.User/list`) — pas LDAP (sinon seul `admin` apparaît).
- **Groupes (lecture + cases à cocher) = LDAP** (`LDAP_GROUPS_DN`).
- Mots de passe suggérés mémorisables : `AdjectifNom##!` (ex : `CalmePrairie37!`), généré côté JS (création) et PHP `gen_memorable_password()` (reset).
- `is_admin()` = membre d'un groupe dans `ADMIN_GROUPS` (`administrators`/`admin`).
- **Désactivation/expiration** : champ DSM `expire` = `now` (désactivé) / `normal` (actif) / date `YYYY-MM-DD`. Statut lu depuis le champ `expired` de la liste.
- **Reset mot de passe** : action `reset_password` → nouveau mdp + fiche régénérée (flag `reset` dans la session sheet).

### Supervision & sécurité (admin)
- `admin/system.php` : `getSystemInfo`/`getUtilization`/`getStorage`/`getConnections`/`getBackupTasks` — toutes via `tryCall()` qui renvoie `[]` si l'API varie/échoue (dégradation propre). Les noms de champs DSM diffèrent selon versions → parsing défensif via `pick()`.
- `admin/security.php` : journal des connexions stocké dans `data/login_log.json` (écrit par `sso/callback.php` à chaque login SSO, 1000 dernières), + AutoBlock (`getBlockedIps`/`blockIp`/`unblockIp`).
- Quotas : `getQuotas()` → map `uid => {used, limit}` (nécessite quotas activés sur le volume).
- Navigation admin partagée (topbar) : Liens · Utilisateurs · Supervision · Sécurité.
- **Étape non faite : import CSV de comptes** (volontairement reportée).

### Scans (deux modes)
- **Public** (`?type=public`) : `SCAN_PUBLIC_DIR` = `/volume1/SCAN/SCAN`, partagé entre tous.
- **Confidentiel** (`?type=confidentiel`) : `{SCAN_HOME_BASE}/{username}/{SCAN_HOME_SUBDIR}`
  = `/volume1/homes/{username}/SCAN`. Chemin verrouillé sur la session SSO → chacun ne voit QUE son dossier.
- Tri récent→ancien, groupé par jour, limite 10/25/50/100/tous (avertissement si "tous").
- ⚠️ Le process web `http` doit avoir accès en lecture aux dossiers (permissions DSM).

### Dépôt sécurisé (deposits/)
- Tout membre connecté peut déposer un fichier (max `DEPOSIT_MAX_MB`) pour un autre membre (destinataire choisi dans l'annuaire LDAP).
- Stockage : `DEPOSIT_DIR` = `data/deposits/{recipient}/{id}.bin` + `{id}.meta.json` (sous `data/` protégé par `.htaccess`).
- Téléchargement via `download.php` (PHP) : autorisé uniquement au destinataire OU au déposant ; marque `downloaded` au passage.
- Notification email au destinataire via `DEPOSIT_SMTP_*` (compte `contact@wipseeconnect.eu`, STARTTLS 587). Non bloquant : si l'email échoue, le dépôt réussit quand même (flash `warning`).
- ⚠️ Si SMTP injoignable (même souci réseau que DSM sur le NAS), ajuster `DEPOSIT_SMTP_HOST`/`PORT`/`SECURE`.

### Profil (profile/index.php)
- Accessible à tous les connectés (clic sur le user-chip en haut).
- Change le mot de passe via API DSM (verrouillé sur `$_SESSION['user']['username']`).
- Édite prénom/nom via LDAP (`givenName`/`sn`/`cn`) + met à jour la session.

## Charte graphique
- Bleu EU `#0042AD` / `#00297A`, or `#F0C130`.
- Polices : **Playfair Display** (titres serif) + **Figtree** (UI).
- Tous les liens du dashboard s'ouvrent dans un nouvel onglet (`target="_blank"`).

## Sécurité
- CSRF (token en session) sur tous les formulaires admin/profil.
- `.htaccess` par dossier : autorise `*.php`, bloque le reste (`data/`, configs).
- `download.php` : `realpath()` + vérification que le fichier est bien sous le dossier autorisé.
- Tous les appels cURL internes : `CURLOPT_SSL_VERIFYPEER => false` (certs auto-signés réseau local).

## Reste à configurer côté DSM (selon besoin)
- Application SSO : redirect URI = `https://portail.wipseeconnect.eu/sso/callback.php`.
- DNS split-horizon : le NAS doit résoudre `sso.wipseeconnect.eu` vers lui-même.
- Permissions `http` en lecture sur `/volume1/SCAN/SCAN` et les `/volume1/homes/*/SCAN`.
