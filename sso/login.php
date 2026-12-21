<?php
// ============================================================
//  OIDC Login — Redirection vers Keycloak (wipsee-interne)
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';
require_once __DIR__ . '/oidc.php';

portal_start_session();

function is_safe_local_redirect(string $url): bool
{
    return $url !== '' && $url[0] === '/' && !str_starts_with($url, '//');
}

$redirect = '';
if (!empty($_GET['redirect']) && is_string($_GET['redirect']) && is_safe_local_redirect($_GET['redirect'])) {
    $redirect = $_GET['redirect'];
}

if (!empty($_GET['reauth'])) {
    unset($_SESSION['user'], $_SESSION['kc'], $_SESSION['gdrive']);
}

if (portal_user() !== null) {
    header('Location: ' . ($redirect && $redirect !== '/' ? $redirect : '/equipe/'));
    exit;
}

if ($redirect !== '') {
    $_SESSION['oidc_redirect'] = $redirect;
}

$state = bin2hex(random_bytes(16));
$nonce = bin2hex(random_bytes(16));
$_SESSION['oidc_state'] = $state;
$_SESSION['oidc_nonce'] = $nonce;

header('Location: ' . oidc_authorization_url($state, $nonce));
exit;
