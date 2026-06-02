<?php
// ============================================================
//  Configuration du Portail — Maison de l'Europe Wipsee 40
//  COPIEZ CE FICHIER en config.php et remplissez les valeurs
// ============================================================

// ── OpenID Connect (Synology SSO Server) ────────────────────
define('OIDC_ISSUER',        'https://sso.VOTRE_DOMAINE/webman/sso');
define('OIDC_DISCOVERY_URL', 'https://sso.VOTRE_DOMAINE/webman/sso/.well-known/openid-configuration');
define('OIDC_CLIENT_ID',     'VOTRE_CLIENT_ID');
define('OIDC_CLIENT_SECRET', 'VOTRE_CLIENT_SECRET');
define('OIDC_REDIRECT_URI',  'https://portail.VOTRE_DOMAINE/sso/callback.php');
define('OIDC_SCOPES', 'openid email groups');

// ── LDAP ─────────────────────────────────────────────────────
define('LDAP_HOST',     '192.168.1.X');
define('LDAP_PORT',     389);
define('LDAP_BASE_DN',  'dc=accounts,dc=VOTRE_DOMAINE,dc=eu');
define('LDAP_USERS_DN', 'cn=users,dc=accounts,dc=VOTRE_DOMAINE,dc=eu');
define('LDAP_GROUPS_DN','cn=groups,dc=accounts,dc=VOTRE_DOMAINE,dc=eu');
define('LDAP_BIND_DN',  'uid=root,cn=users,dc=accounts,dc=VOTRE_DOMAINE,dc=eu');
define('LDAP_BIND_PW',  '');  // ← remplir

// ── Application ──────────────────────────────────────────────
define('APP_NAME',    "Maison de l'Europe Wipsee 40");
define('APP_VERSION', '1.7.0');
define('MAIL_DOMAIN', 'VOTRE_DOMAINE');
define('APP_URL',     'https://portail.VOTRE_DOMAINE');
define('APP_LOGO',    'URL_DU_LOGO');
define('SSO_LOGIN_URL', '/sso/login.php');
define('OIDC_JWKS_URI', 'https://sso.VOTRE_DOMAINE/webman/sso/openid-jwks.json');

// ── Synology DSM API ─────────────────────────────────────────
define('DSM_URL',  'http://192.168.1.X:5000');
define('DSM_USER', 'admin');
define('DSM_PASS', '');  // ← remplir

// ── SMTP ─────────────────────────────────────────────────────
define('SMTP_HOST',      '192.168.1.X');
define('SMTP_PORT',      25);
define('SMTP_USER',      '');
define('SMTP_PASS',      '');
define('SMTP_FROM',      'portail@VOTRE_DOMAINE');
define('SMTP_FROM_NAME', 'Portail Wipsee');

// ── IMAP ─────────────────────────────────────────────────────
define('IMAP_HOST', '192.168.1.X');
define('IMAP_PORT', 143);
define('IMAP_USER', '');
define('IMAP_PASS', '');

// ── Scans ────────────────────────────────────────────────────
// Public : dossier partagé visible par tous
define('SCAN_PUBLIC_DIR', '/volume1/SCAN/SCAN');
define('SCAN_DIR', SCAN_PUBLIC_DIR); // compat
// Confidentiel : {SCAN_HOME_BASE}/{username}/{SCAN_HOME_SUBDIR}
define('SCAN_HOME_BASE',   '/volume1/homes');
define('SCAN_HOME_SUBDIR', 'SCAN');

// ── Groupes administrateurs ──────────────────────────────────
define('ADMIN_GROUPS', ['administrators', 'admin']);

// ── Liens du portail ─────────────────────────────────────────
define('PORTAL_LINKS', [
    // Ajoutez vos liens ici ou utilisez l'interface admin /admin/links.php
]);
