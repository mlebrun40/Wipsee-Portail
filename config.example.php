<?php
// ============================================================
//  Configuration du Portail interne — MDE40 Wipsee
//  Copiez ce fichier en config.php et renseignez OIDC_CLIENT_SECRET.
// ============================================================

// ── Identité & Design System Wipsee ──────────────────────────
define('APP_NAME',    "Maison de l'Europe des Landes — Wipsee");
define('APP_SHORT',   'Portail Wipsee');
define('APP_VERSION', '2.10.0');
define('APP_URL',     'https://portail.maison-europe-wipsee.fr');
define('MAIL_DOMAIN', 'maison-europe-wipsee.fr');

define('WIPSEE_DS_CDN',        'https://cdn.jsdelivr.net/gh/MDE40-Wipsee/Wipsee-Design-System@v1.0.0');
define('APP_LOGO_HORIZONTAL',  WIPSEE_DS_CDN . '/assets/logos/wipsee-logo-horizontal.png');
define('APP_LOGO_BLANC',       WIPSEE_DS_CDN . '/assets/logos/wipsee-logo-blanc.png');
define('APP_LOGO_COULEUR',     WIPSEE_DS_CDN . '/assets/logos/wipsee-logo-couleur.png');
define('APP_FRISE',            WIPSEE_DS_CDN . '/assets/graphismes/frise-couleur.png');

// ── OpenID Connect — Keycloak (auth.sourirenumerique.fr / wipsee-interne) ──
define('OIDC_ISSUER',        'https://auth.sourirenumerique.fr/realms/wipsee-interne');
define('OIDC_AUTH_URL',      OIDC_ISSUER . '/protocol/openid-connect/auth');
define('OIDC_TOKEN_URL',     OIDC_ISSUER . '/protocol/openid-connect/token');
define('OIDC_USERINFO_URL',  OIDC_ISSUER . '/protocol/openid-connect/userinfo');
define('OIDC_JWKS_URI',      OIDC_ISSUER . '/protocol/openid-connect/certs');
define('OIDC_LOGOUT_URL',    OIDC_ISSUER . '/protocol/openid-connect/logout');
define('OIDC_ACCOUNT_URL',   OIDC_ISSUER . '/account');

// URL interne optionnelle pour les appels serveur->serveur (ex: http://host.docker.internal:8107/realms/wipsee-interne)
// Laissez vide si auth.sourirenumerique.fr est directement joignable depuis le conteneur.
define('OIDC_BACKCHANNEL_BASE', '');

define('OIDC_CLIENT_ID',     'portail-wipsee');
define('OIDC_CLIENT_SECRET', 'REMPLACER_PAR_LE_SECRET_KEYCLOAK');
define('OIDC_REDIRECT_URI',  APP_URL . '/sso/callback.php');
define('OIDC_SCOPES',        'openid profile email');
// Laisser 'google' pour rediriger directement vers Google Workspace, ou '' pour l'écran Keycloak
define('OIDC_IDP_HINT',      '');
define('SSO_LOGIN_URL',      '/sso/login.php');

// Durée de session locale (secondes) : 8 heures
define('SESSION_TTL', 28800);

// ── Recherche unifiée : Google Drive (via le jeton Google stocké par Keycloak) ──
// Passer GDRIVE_ENABLED à true une fois l'IdP « google-drive » activé dans Keycloak
// (client OAuth Google renseigné). Aucun compte de service n'est utilisé.
define('GDRIVE_ENABLED',   false);
define('GDRIVE_IDP_ALIAS', 'google-drive');
// Facultatif : mêmes identifiants que le client OAuth Google de l'IdP. Ils servent
// uniquement à rafraîchir un jeton Google expiré avec le refresh token stocké par Keycloak.
// Laisser vide = l'utilisateur relie son compte quand l'autorisation expire.
define('GDRIVE_OAUTH_CLIENT_ID',     '');
define('GDRIVE_OAUTH_CLIENT_SECRET', '');

// ── Recherche unifiée : base documentaire interne ──
// 'local' (base documentaire du portail, /docs/, fichiers Markdown dans data/docs),
// 'off' (désactivée), 'mock' (5 documents d'exemple), 'http' (API JSON externe :
// GET DOCS_INTERNES_URL?q=...&user=email → {"results":[{title,url,type,modified_at,location}]})
define('DOCS_INTERNES_MODE',  'local');
// Rôles Keycloak autorisés à créer / modifier / supprimer des ressources (+ admins du portail)
define('DOCS_EDITEURS_ROLES', ['groupe:administration']);
define('DOCS_INTERNES_URL',   '');
define('DOCS_INTERNES_TOKEN', '');

// ── Badges numériques (/badges/) ──
// Rôles Keycloak autorisés à gérer le catalogue et attribuer des badges (+ admins du portail)
define('BADGES_GESTION_ROLES', ['groupe:administration', 'groupe:coordinateurs']);
// Envoi des badges par mail (compte Google Workspace + mot de passe d'application, jamais dans git)
define('BADGES_SMTP_HOST', 'smtp.gmail.com');
define('BADGES_SMTP_PORT', 587);
define('BADGES_SMTP_USER', 'notifications@maison-europe-wipsee.fr');
define('BADGES_SMTP_PASS', '');
define('BADGES_SMTP_FROM', 'notifications@maison-europe-wipsee.fr');
define('BADGES_REPLY_TO',  'contact@maison-europe-wipsee.fr');

// ── Préparation des newsletters (/newsletters/) ──
// Ouvrir / clôturer une édition, réorganiser, modifier toute contribution (+ admins du portail)
define('NEWSLETTERS_GESTION_ROLES', ['groupe:administration']);
// Qui peut contribuer ([] = toute personne connectée au portail)
define('NEWSLETTERS_CONTRIBUTEURS_ROLES', []);
// Destinataires des mails (ouverture, rappel, relances) : membres de ces groupes Keycloak (wipsee-interne)
define('NEWSLETTERS_EQUIPE_GROUPES', ['Personnes travaillant chez Wipsee']);
// Lecture de l'annuaire : client Keycloak confidentiel à compte de service (rôles view-users + query-groups)
define('NEWSLETTERS_ANNUAIRE_CLIENT_ID', 'portail-wipsee-annuaire');
define('NEWSLETTERS_ANNUAIRE_SECRET', '');            // secret : config.php de prod uniquement
// Rappel automatique (outils/newsletters-rappels.php, planifié chaque jour) : N jours avant la date limite,
// aux personnes qui n'ont encore rien déposé
define('NEWSLETTERS_RAPPEL_JOURS', 3);
// Génération WIPS'NEWS par l'IA (n8n) : webhook appelé, clé partagée (en-tête X-Wipsee-Cle dans les deux sens)
define('NEWSLETTERS_GENERATION_WEBHOOK', 'https://automatisations.maison-europe-wipsee.fr/webhook/newsletter-wipsnews');
define('NEWSLETTERS_GENERATION_CLE', '');             // clé : config.php de prod + identifiant n8n seulement

// ── Demandes du public (v2.9.0) : /rdv/, /candidature/ (pages publiques) et /demandes/ (équipe) ──
// Droit par défaut « Traiter les demandes » (modifiable dans /admin/acces.php)
define('DEMANDES_GESTION_ROLES', ['groupe:administration', 'groupe:coordinateurs']);
// Adresses prévenues à chaque nouvelle demande / dossier complet ; adresse de contact affichée au public
define('DEMANDES_NOTIF_EMAILS', ['contact@maison-europe-wipsee.fr']);
define('DEMANDES_CONTACT', 'contact@maison-europe-wipsee.fr');
// Lien « E-learning » de la page d'accueil publique /accueil/ (cours restés sur wipseeconnect.eu)
define('DEMANDES_ELEARNING_URL', 'https://wipseeconnect.eu/elearning/index.php');

// API JSON /api/v1/ (v2.7.0, base d'un futur serveur MCP) : clients Keycloak (azp) dont les jetons Bearer sont acceptés.
// Le client MCP « portail-wipsee-mcp » est à créer dans le royaume wipsee-interne (scopes email + google-workspace-roles).
define('API_CLIENTS_AUTORISES', ['portail-wipsee', 'portail-wipsee-mcp']);

// ── Droits administrateurs du portail (gérer la grille d'applications & le journal) ──
define('ADMIN_ROLES',  ['admin', 'google-admin', 'portail-admin']);
define('ADMIN_EMAILS', [
    'maxence.lebrun@maison-europe-wipsee.fr',
]);

// ── Grille d'applications par défaut (modifiable depuis /admin/links.php → data/links.json) ──
define('PORTAL_LINKS', [
    // ── Google Workspace ─────────────────────────────────────
    [
        'categorie'   => 'Google Workspace',
        'label'       => 'Google Drive',
        'url'         => 'https://drive.google.com/drive/my-drive',
        'icon'        => 'drive',
        'color'       => 'bleu',
        'badge'       => 'Google',
        'description' => 'Vos documents personnels et fichiers synchronisés',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Google Workspace',
        'label'       => 'Drives partagés',
        'url'         => 'https://drive.google.com/drive/shared-drives',
        'icon'        => 'folder',
        'color'       => 'bleu',
        'badge'       => 'Google',
        'description' => 'Dossiers communs des pôles et projets MDE40 Wipsee',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Google Workspace',
        'label'       => 'Gmail',
        'url'         => 'https://mail.google.com/',
        'icon'        => 'mail',
        'color'       => 'bleu',
        'badge'       => 'Google',
        'description' => 'Messagerie professionnelle @maison-europe-wipsee.fr',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Google Workspace',
        'label'       => 'Google Agenda',
        'url'         => 'https://calendar.google.com/',
        'icon'        => 'calendar',
        'color'       => 'bleu',
        'badge'       => 'Google',
        'description' => 'Plannings d’équipe, permanences et rendez-vous',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Google Workspace',
        'label'       => 'Google Meet',
        'url'         => 'https://meet.google.com/',
        'icon'        => 'video',
        'color'       => 'bleu',
        'badge'       => 'Google',
        'description' => 'Visioconférences et réunions en ligne',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Google Workspace',
        'label'       => 'Google Docs & Sheets',
        'url'         => 'https://docs.google.com/',
        'icon'        => 'doc',
        'color'       => 'bleu',
        'badge'       => 'Google',
        'description' => 'Création et édition collaborative de documents',
        'new_tab'     => true,
    ],

    // ── Outils internes Wipsee ───────────────────────────────
    [
        'categorie'   => 'Outils internes Wipsee',
        'label'       => 'Signature électronique',
        'url'         => 'https://signature.maison-europe-wipsee.fr/',
        'icon'        => 'pen',
        'color'       => 'jaune',
        'badge'       => 'SSO',
        'description' => 'Envoyer, signer et archiver vos conventions et documents PDF',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Outils internes Wipsee',
        'label'       => 'Coffre-fort mots de passe',
        'url'         => 'https://coffre.maison-europe-wipsee.fr/',
        'icon'        => 'key',
        'color'       => 'jaune',
        'badge'       => 'SSO',
        'description' => 'Accès partagés et identifiants sécurisés (Vaultwarden)',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Outils internes Wipsee',
        'label'       => 'WipsIA',
        'url'         => 'https://ia.maison-europe-wipsee.fr/',
        'icon'        => 'sparkles',
        'color'       => 'rose',
        'badge'       => 'SSO',
        'description' => 'Assistant IA interne de la Maison de l’Europe des Landes',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Outils internes Wipsee',
        'label'       => 'Automatisations',
        'url'         => 'https://automatisations.maison-europe-wipsee.fr/',
        'icon'        => 'workflow',
        'color'       => 'jaune',
        'badge'       => 'Interne',
        'description' => 'Scénarios et automatisations n8n de l’association',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Outils internes Wipsee',
        'label'       => 'Administration Wipsee',
        'url'         => 'https://admin.maison-europe-wipsee.fr/',
        'icon'        => 'shield',
        'color'       => 'jaune',
        'badge'       => 'Interne',
        'description' => 'Interface d’administration interne MDE40',
        'new_tab'     => true,
    ],

    // ── Sites & Plateformes ──────────────────────────────────
    [
        'categorie'   => 'Sites & Plateformes',
        'label'       => 'Site web wipsee.fr',
        'url'         => 'https://wipsee.fr/',
        'icon'        => 'globe',
        'color'       => 'vert',
        'badge'       => '',
        'description' => 'Site vitrine public de la Maison de l’Europe des Landes',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Sites & Plateformes',
        'label'       => 'Wipsee Connect',
        'url'         => 'https://wipseeconnect.eu/',
        'icon'        => 'users',
        'color'       => 'vert',
        'badge'       => '',
        'description' => 'Plateforme Wipsee Connect',
        'new_tab'     => true,
    ],
    [
        'categorie'   => 'Sites & Plateformes',
        'label'       => 'Wipsee Academy',
        'url'         => 'https://wipsee.academy/',
        'icon'        => 'book',
        'color'       => 'vert',
        'badge'       => '',
        'description' => 'Plateforme de ressources et formations en ligne',
        'new_tab'     => true,
    ],
]);
