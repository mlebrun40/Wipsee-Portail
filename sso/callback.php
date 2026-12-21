<?php
// ============================================================
//  OIDC Callback — Keycloak (auth.sourirenumerique.fr / wipsee-interne)
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';
require_once __DIR__ . '/oidc.php';
require_once dirname(__DIR__) . '/lib/recherche.php';

portal_start_session();

function render_oidc_error(string $title, string $detail = ''): void
{
    portal_render_head('Erreur de connexion');
    echo '<body class="wp-page-center">';
    echo '<div class="wip-card wip-card--pole" style="--pole-color:var(--danger);max-width:460px;width:100%;">';
    echo '  <p class="wip-card__eyebrow" style="color:var(--danger);">Authentification SSO</p>';
    echo '  <h1 class="wip-card__title">' . htmlspecialchars($title) . '</h1>';
    if ($detail !== '') {
        echo '  <p class="wip-card__excerpt">' . htmlspecialchars($detail) . '</p>';
    }
    echo '  <div style="margin-top:16px;display:flex;gap:10px;">';
    echo '    <a class="wip-btn wip-btn--primary" href="/sso/login.php">Réessayer</a>';
    echo '    <a class="wip-btn wip-btn--secondary" href="/equipe/">Accueil</a>';
    echo '  </div>';
    echo '</div></body></html>';
    exit;
}

// Retour d'une action applicative (liaison Google Drive) : statut transmis à l'accueil.
$kcActionStatus = (string) ($_GET['kc_action_status'] ?? '');
if ($kcActionStatus !== '' && in_array($kcActionStatus, ['success', 'cancelled', 'error'], true)) {
    $_SESSION['flash_drive'] = $kcActionStatus;
    if (empty($_GET['code']) && portal_user() !== null) {
        header('Location: /equipe/');
        exit;
    }
}

if (!empty($_GET['error'])) {
    $err  = (string) $_GET['error'];
    $desc = (string) ($_GET['error_description'] ?? '');
    error_log("[OIDC] Erreur Keycloak : $err — $desc");
    render_oidc_error('Connexion refusée', $desc ?: $err);
}

if (empty($_GET['code']) || empty($_GET['state'])) {
    render_oidc_error('Paramètres OIDC manquants', 'La réponse du serveur d’authentification est incomplète.');
}

if (!hash_equals((string) ($_SESSION['oidc_state'] ?? ''), (string) $_GET['state'])) {
    unset($_SESSION['oidc_state'], $_SESSION['oidc_nonce']);
    render_oidc_error('Erreur de sécurité', 'Jeton state invalide ou expiré. Veuillez recommencer.');
}

$savedNonce = (string) ($_SESSION['oidc_nonce'] ?? '');
unset($_SESSION['oidc_state'], $_SESSION['oidc_nonce']);

try {
    $tokens   = oidc_exchange_code((string) $_GET['code']);
    $idClaims = oidc_decode_and_verify_jwt($tokens['id_token'], true);
} catch (Throwable $e) {
    error_log('[OIDC callback] ' . $e->getMessage());
    render_oidc_error('Impossible de valider votre connexion', $e->getMessage());
}

if ($savedNonce !== '' && (!isset($idClaims['nonce']) || !hash_equals($savedNonce, (string) $idClaims['nonce']))) {
    render_oidc_error('Erreur de sécurité', 'Nonce invalide.');
}

$accessClaims = [];
try {
    $accessClaims = oidc_decode_and_verify_jwt($tokens['access_token'], false);
} catch (Throwable $e) {
    // Certains jetons d'accès peuvent avoir une audience différente : on tente une lecture du payload pour les rôles
    $p = explode('.', $tokens['access_token']);
    if (count($p) === 3) {
        $accessClaims = json_decode(oidc_b64u_decode($p[1]), true) ?: [];
    }
}

$userinfo = oidc_userinfo($tokens['access_token']);
$profile  = array_merge($idClaims, $userinfo);

$email    = (string) ($profile['email'] ?? '');
$username = (string) ($profile['preferred_username'] ?? $email ?: ($profile['sub'] ?? ''));

$first = trim((string) ($profile['given_name'] ?? ''));
$last  = trim((string) ($profile['family_name'] ?? ''));
if ($first === '' && !empty($profile['name'])) {
    $parts = preg_split('/\s+/', trim((string) $profile['name']), 2);
    $first = $parts[0] ?? '';
    $last  = $parts[1] ?? '';
}
if ($first === '' && $email !== '') {
    $local = explode('@', $email)[0];
    $parts = preg_split('/[._-]+/', $local, 2);
    $first = $parts[0] ?? $local;
    $last  = $parts[1] ?? '';
}

$roles    = oidc_extract_roles($accessClaims, $idClaims);
$groups   = $profile['groups'] ?? ($accessClaims['groups'] ?? []);
if (!is_array($groups)) {
    $groups = [];
}
$orgUnit  = (string) ($profile['google_org_unit'] ?? ($accessClaims['google_org_unit'] ?? ''));
$isGAdmin = (bool) ($profile['google_is_admin'] ?? ($accessClaims['google_is_admin'] ?? false));

session_regenerate_id(true);
$_SESSION['user'] = [
    'sub'             => (string) ($profile['sub'] ?? ''),
    'username'        => $username,
    'firstname'       => $first !== '' ? mb_convert_case($first, MB_CASE_TITLE, 'UTF-8') : $username,
    'lastname'        => $last !== '' ? mb_strtoupper($last, 'UTF-8') : '',
    'email'           => $email,
    'roles'           => $roles,
    'groups'          => array_values(array_map('strval', $groups)),
    'google_org_unit' => $orgUnit,
    'google_is_admin' => $isGAdmin,
    'id_token'        => $tokens['id_token'],
    'logged_at'       => time(),
];

// Jetons Keycloak gardés côté serveur (jamais envoyés au navigateur) : ils servent à
// demander à Keycloak le jeton Google de l'utilisateur pour la recherche Drive.
recherche_kc_store($tokens);
unset($_SESSION['gdrive'], $_SESSION['drive_invite']);

// Invitation « Synchronisez votre portail avec Google Drive » : une fois par connexion,
// seulement si le compte n'est pas encore lié et que la personne ne l'a pas refusée.
// (Pas au retour d'une liaison : le résultat est déjà annoncé par un message.)
if (GDRIVE_ENABLED && $kcActionStatus === '' && empty(portal_get_user_prefs($email)['drive_invite_off'])) {
    try {
        if (recherche_google_token()['status'] === 'link_required') {
            $_SESSION['drive_invite'] = true;
        }
    } catch (Throwable $e) {
        error_log('[callback] vérification Drive : ' . $e->getMessage());
    }
}

// Journalisation des connexions (1000 dernières)
$logDir  = dirname(__DIR__) . '/data';
$logFile = $logDir . '/login_log.json';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}
$ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
if (str_contains($ip, ',')) {
    $ip = trim(explode(',', $ip)[0]);
}
$all = is_file($logFile) ? (json_decode((string) file_get_contents($logFile), true) ?: []) : [];
$all[] = [
    'ts'    => time(),
    'email' => $email ?: $username,
    'name'  => trim($_SESSION['user']['firstname'] . ' ' . $_SESSION['user']['lastname']),
    'ip'    => $ip,
    'ua'    => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
];
$all = array_slice($all, -1000);
@file_put_contents($logFile, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);

$dest = '/equipe/';
if (!empty($_SESSION['oidc_redirect']) && is_string($_SESSION['oidc_redirect']) && $_SESSION['oidc_redirect'][0] === '/' && $_SESSION['oidc_redirect'] !== '/') {
    $dest = $_SESSION['oidc_redirect'];   // « / » = page d'accueil publique : l'équipe va sur /equipe/
}
unset($_SESSION['oidc_redirect']);

header('Location: ' . $dest);
exit;
