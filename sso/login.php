<?php
// ============================================================
//  OIDC Login — Redirige vers Synology SSO Server
// ============================================================
session_start();
require_once __DIR__ . '/oidc.php';

// Valide une URL de redirection (chemin relatif ou host autorisé)
function is_allowed_redirect(string $url): bool {
    if (strpos($url, '/') === 0) return true; // chemin relatif → toujours OK
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return false;
    $allowed = [
        parse_url(APP_URL, PHP_URL_HOST), // portail.wipseeconnect.eu
        '192.168.1.253',                  // NAS en accès direct interne
    ];
    return in_array($host, $allowed, true);
}

// Déjà connecté → aller directement à la destination (ou au portail)
if (isset($_SESSION['user'])) {
    $dest = APP_URL;
    if (!empty($_GET['redirect'])) {
        $r = filter_var($_GET['redirect'], FILTER_SANITIZE_URL);
        if ($r && is_allowed_redirect($r)) $dest = $r;
    }
    header('Location: ' . $dest);
    exit;
}

// Conserver la destination post-login (pour les utilisateurs non encore connectés)
if (!empty($_GET['redirect'])) {
    $dest = filter_var($_GET['redirect'], FILTER_SANITIZE_URL);
    if ($dest && is_allowed_redirect($dest)) {
        $_SESSION['oidc_redirect'] = $dest;
    }
}

// Générer state (CSRF) et nonce (protection replay)
$state = bin2hex(random_bytes(16));
$nonce = bin2hex(random_bytes(16));
$_SESSION['oidc_state'] = $state;
$_SESSION['oidc_nonce'] = $nonce;

try {
    $url = oidc_authorization_url($state, $nonce);
    header('Location: ' . $url);
} catch (RuntimeException $e) {
    http_response_code(503);
    error_log('[OIDC login] ' . $e->getMessage());
    die('Le serveur SSO est temporairement inaccessible. <a href="' . APP_URL . '">Réessayer</a>');
}
exit;
