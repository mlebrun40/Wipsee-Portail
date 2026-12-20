# Portail interne Wipsee — v2.2.0

Portail PHP 8.3 hébergé sur `wipsee-pologne` (100.116.32.2:8121, publié par le nginx de `coeur-01`, depuis le 17/12/2026) via le système `site` (`/srv/sites/portail-wipsee/src/`, domaine `https://portail.maison-europe-wipsee.fr`).

## Architecture

- Authentification : OpenID Connect sur Keycloak `https://auth.sourirenumerique.fr/realms/wipsee-interne`, client `portail-wipsee`, rôle client `admin` (ou `ADMIN_EMAILS` dans `config.php`).
- Design system : `MDE40-Wipsee/Wipsee-Design-System@v1.0.0` (CDN jsDelivr) + `assets/portail.css`.
- Grille d'applications : `PORTAL_LINKS` par défaut dans `config.php`, surchargé dynamiquement par `data/links.json` via `/admin/links.php`.
- Zéro dépendance Synology / DSM / LDAP.

## Recherche unifiée (v2.2.0, 20/12/2026)

- `GET /api/search?q=` (`api/search.php`, réécriture dans `api/.htaccess`) : base documentaire interne + Google Drive, en parallèle (`curl_multi`), réponse JSON unifiée.
- Drive **sans compte de service** : jeton d'accès Keycloak du portail (gardé en session PHP, `$_SESSION['kc']`, rafraîchi) → `GET /realms/wipsee-interne/broker/google-drive/token` → jeton Google de l'utilisateur → `files.list` (`corpora=allDrives`, `supportsAllDrives`, `includeItemsFromAllDrives`, `trashed = false`).
- Keycloak : la connexion reste l'IdP **SAML** `google` (pas de jeton OAuth). L'IdP OIDC `google-drive` est en **liaison seule** + masqué + Store Tokens ; liaison par l'action applicative `kc_action=idp_link:google-drive` (`sso/drive-link.php`).
- Rôle `broker/read-token` donné **uniquement au client portail** par un mappeur « Hardcoded Role » (`broker-read-token-portail`) — ne pas l'ajouter aux rôles par défaut (13 autres clients en fullScopeAllowed).
- Interrupteurs dans `config.php` : `GDRIVE_ENABLED`, `GDRIVE_OAUTH_CLIENT_ID/SECRET` (refresh facultatif), `DOCS_INTERNES_MODE` (`off|mock|http`).
