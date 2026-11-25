# Portail interne Wipsee — v2.0.0

Portail PHP 8.3 hébergé sur `coeur-01` via le système `site` (`/srv/sites/portail-wipsee/src/`, domaine `https://portail.maison-europe-wipsee.fr`).

## Architecture

- Authentification : OpenID Connect sur Keycloak `https://auth.sourirenumerique.fr/realms/wipsee-interne`, client `portail-wipsee`, rôle client `admin` (ou `ADMIN_EMAILS` dans `config.php`).
- Design system : `MDE40-Wipsee/Wipsee-Design-System@v1.0.0` (CDN jsDelivr) + `assets/portail.css`.
- Grille d'applications : `PORTAL_LINKS` par défaut dans `config.php`, surchargé dynamiquement par `data/links.json` via `/admin/links.php`.
- Zéro dépendance Synology / DSM / LDAP.
