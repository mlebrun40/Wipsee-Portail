# Wipsee-Portail (v2.14.0)

Portail associatif interne de la **Maison de l'Europe des Landes — Wipsee** (`https://portail.maison-europe-wipsee.fr`).

## Fonctionnalités

- **Authentification SSO OpenID Connect** via Keycloak (`https://auth.sourirenumerique.fr/realms/wipsee-interne`, fédéré avec Google Workspace).
- **Charte graphique officielle** basée sur [`MDE40-Wipsee/Wipsee-Design-System@v1.0.0`](https://github.com/MDE40-Wipsee/Wipsee-Design-System) (`tokens.css`, `wipsee.css`, `wipsee.js`, police Dosis).
- **Accès Google Workspace** : Google Drive, Drives partagés, Gmail, Agenda, Meet, Docs & Sheets.
- **Grille d'applications extensible** : ajout, édition, suppression, réorganisation, icônes, couleurs Wipsee et badges depuis `/admin/links.php` (stockage `data/links.json`).
- **Recherche unifiée** (`/api/search`) : applications, base documentaire interne et Google Drive (Drives partagés compris) avec les droits réels de chaque utilisateur, via le jeton Google stocké par Keycloak.
- **Base documentaire interne** (`/docs/`) : fiches en Markdown rédigées avec un éditeur visuel, réservées en écriture au groupe Administration.
- **Badges numériques** (`/badges/`) : catalogue, attribution par mail, image téléchargeable avec QR code, ajout à LinkedIn, page de vérification publique et révocation (équipes Administration et Coordination).
- **Newsletters** (`/newsletters/`) : une édition par mois, organisée en projets ; chacun y dépose textes, photos et liens, l'équipe Administration assemble (aperçu à copier, impression/PDF, photos en ZIP). Mails à l'équipe (annonce, rappel automatique avant la date limite, relances individuelles) et génération de la WIPS'NEWS par l'IA via n8n (automatisations.maison-europe-wipsee.fr) : une photo obligatoire par article, mise en page compacte qui s'adapte (photos en ligne, en colonne ou en grille), texte entièrement modifiable à la main avant l'envoi.
- **API JSON** (`/api/v1/`, description `GET /api/v1/openapi.json`) : toutes les actions des newsletters avec les droits de l'interface, jeton Keycloak en `Authorization: Bearer` — base du futur serveur MCP.
- **Droits d'accès** (`/admin/acces.php`) : qui voit quoi — permissions des modules par groupe Google, unité ou personne, visibilité de chaque tuile et de chaque entrée de la barre de navigation (réglable dans « Gérer la grille »), et « Voir le portail comme » une personne.
- **Projets de mobilité avec info pack, question « offre publiée », notifications à la personne référente (v2.12.0)**
- **Page d'accueil publique** (`/`, portail de l'équipe sous `/equipe/`) : candidature, rendez-vous, e-learning (sur wipseeconnect.eu) et projets de mobilité ouverts.
- **Demandes du public** (repris de wipseeconnect.eu) : pages publiques sans connexion `/rdv/` (demande de rendez-vous ou d'information) et `/candidature/` (mobilité, stage, service civique, bénévolat), avec un lien privé de suivi envoyé par mail pour déposer les pièces justificatives ; traitement par l'équipe dans `/demandes/` (statuts, suivi par, notes, messages par mail, validation, pièces demandées, acceptation ou refus, export CSV, projets de mobilité).
- **Profil utilisateur** (`/profile/`) et **journal des connexions** (`/admin/security.php`).

## Installation

1. Copiez `config.example.php` en `config.php` et renseignez `OIDC_CLIENT_SECRET` (jamais commité).
2. Configurez le client OIDC `portail-wipsee` dans Keycloak (`wipsee-interne`) avec Redirect URI `https://portail.maison-europe-wipsee.fr/sso/callback.php`.
3. Assurez les droits d'écriture web (`www-data`) sur `data/` pour `links.json` et `login_log.json`.
