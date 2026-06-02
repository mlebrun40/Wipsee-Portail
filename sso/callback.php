<?php
// ============================================================
//  OIDC Callback — Synology SSO Server (wipsso)
//  URL déclarée dans DSM → SSO Server → Application :
//  https://portail.wipseeconnect.eu/sso/callback.php
//
//  Claims Synology dans le JWT :
//  sub, username, email, groups[], aud, iss, iat, exp
// ============================================================
session_start();
require_once __DIR__ . '/oidc.php';

// ── 1. Erreur du fournisseur OIDC ─────────────────────────────

if (!empty($_GET['error'])) {
    $err  = htmlspecialchars($_GET['error']);
    $desc = htmlspecialchars($_GET['error_description'] ?? '');
    error_log("[OIDC] Erreur fournisseur : $err — $desc");
    die(render_error("Connexion refusée : $err", $desc));
}

// ── 2. Code obligatoire ───────────────────────────────────────

if (empty($_GET['code'])) {
    die(render_error('Code d\'autorisation manquant'));
}

// ── 3. Vérification CSRF (state) ─────────────────────────────

if (empty($_GET['state']) || !hash_equals($_SESSION['oidc_state'] ?? '', $_GET['state'])) {
    session_destroy();
    die(render_error('Erreur de sécurité', 'State invalide.'));
}
$savedNonce = $_SESSION['oidc_nonce'] ?? '';
unset($_SESSION['oidc_state'], $_SESSION['oidc_nonce']);

// ── 4. Échange code → tokens ──────────────────────────────────

try {
    $tokens = oidc_exchange_code($_GET['code']);
} catch (RuntimeException $e) {
    error_log('[OIDC callback] ' . $e->getMessage());
    die(render_error('Erreur lors de l\'échange du token', $e->getMessage()));
}

// ── 5. Décodage + validation du JWT ──────────────────────────

try {
    $claims = oidc_decode_id_token($tokens['id_token']);
} catch (RuntimeException $e) {
    error_log('[OIDC callback] JWT: ' . $e->getMessage());
    die(render_error('ID token invalide', $e->getMessage()));
}

// Vérification nonce
if ($savedNonce && isset($claims['nonce']) && !hash_equals($savedNonce, $claims['nonce'])) {
    die(render_error('Nonce invalide', 'Possible attaque replay.'));
}

// ── 6. Extraction des claims Synology ────────────────────────
// Synology fournit : sub, username, email, groups (tableau)

$accessToken = $tokens['access_token'] ?? '';

// Complément userinfo si des claims manquent dans le JWT
$userinfo = !empty($accessToken) ? oidc_userinfo($accessToken) : [];
$profile  = array_merge($claims, $userinfo); // userinfo prioritaire

$username = $profile['username'] ?? $profile['sub'] ?? '';
$email    = $profile['email']    ?? '';
// Fallback : construire l'email depuis le username si SSO ne le fournit pas
if (!$email && $username) {
    $email = $username . '@' . (defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu');
}

// groups est un tableau de noms de groupes dans le JWT Synology
$groups = $profile['groups'] ?? [];
if (is_string($groups)) {
    $groups = array_filter(array_map('trim', explode(',', $groups)));
}

// ── 7. Enrichissement LDAP — prénom / nom (optionnel) ─────────
// Synology ne fournit pas given_name/family_name via OIDC.
// On tente LDAP si LDAP_BIND_PW est renseigné, sinon on affiche le username.

$firstname = $username;
$lastname  = '';

if (LDAP_BIND_PW !== '') {
    $ldap      = ldap_get_fullname($username);
    $firstname = $ldap['givenname'][0]  ?? $ldap['displayname'][0] ?? $username;
    $lastname  = $ldap['sn'][0]         ?? '';
}

// ── 8. Création de la session ─────────────────────────────────

$_SESSION['user'] = [
    'username'     => $username,
    'firstname'    => ucfirst(mb_strtolower($firstname)),
    'lastname'     => mb_strtoupper($lastname),
    'email'        => $email,
    'groups'       => array_values((array) $groups),
    'sub'          => $profile['sub'] ?? '',
    'id_token'     => $tokens['id_token'],
    'access_token' => $accessToken,
    'logged_at'    => time(),
];

// ── Journal des connexions au portail ─────────────────────────
$logFile = dirname(__DIR__) . '/data/login_log.json';
$ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
if (str_contains($ip, ',')) $ip = trim(explode(',', $ip)[0]); // 1ère IP si reverse proxy
$entry = [
    'ts'   => time(),
    'user' => $username,
    'name' => trim(ucfirst(mb_strtolower($firstname)) . ' ' . mb_strtoupper($lastname)),
    'ip'   => $ip,
    'ua'   => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200),
];
$all = is_file($logFile) ? (json_decode(file_get_contents($logFile), true) ?: []) : [];
$all[] = $entry;
$all = array_slice($all, -1000); // conserver les 1000 dernières connexions
@file_put_contents($logFile, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

// ── 9. Redirection finale ─────────────────────────────────────

$destination = APP_URL;
if (!empty($_SESSION['oidc_redirect'])) {
    $destination = $_SESSION['oidc_redirect'];
    unset($_SESSION['oidc_redirect']);
}

header('Location: ' . $destination);
exit;


// ── Helper erreur ─────────────────────────────────────────────

function render_error(string $title, string $detail = ''): string
{
    $appName = defined('APP_NAME') ? htmlspecialchars(APP_NAME) : 'Portail';
    $url     = defined('APP_URL')  ? htmlspecialchars(APP_URL)  : '/';
    $det     = $detail
        ? '<p style="color:#6b7280;font-size:.9rem;margin-top:.5rem">' . htmlspecialchars($detail) . '</p>'
        : '';
    return <<<HTML
    <!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8">
    <title>Erreur — $appName</title>
    <style>
    body{font-family:sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f4f6fb}
    .box{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:2.5rem;max-width:440px;text-align:center;box-shadow:0 8px 32px rgba(0,0,0,.08)}
    h1{font-size:1.25rem;color:#0d1b3e;margin-bottom:.5rem}
    a{color:#0042ad;font-weight:600;text-decoration:none}
    </style></head>
    <body><div class="box">
    <h1>$title</h1>$det
    <p style="margin-top:1.5rem"><a href="$url">← Retour au portail</a></p>
    </div></body></html>
    HTML;
}
