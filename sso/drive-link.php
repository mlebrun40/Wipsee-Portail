<?php
// ============================================================
//  Liaison du compte Google Drive (une seule fois par personne)
//
//  Utilise l'action applicative Keycloak « idp_link » (Keycloak ≥ 26.3) :
//  Keycloak envoie l'utilisateur chez Google (scope drive.readonly, access_type=offline,
//  prompt=consent, hd=maison-europe-wipsee.fr), stocke le jeton Google (Store Tokens)
//  puis revient sur /sso/callback.php avec kc_action_status=success|cancelled|error.
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';
require_once __DIR__ . '/oidc.php';

portal_start_session();
portal_require_auth('/sso/drive-link.php');

if (!GDRIVE_ENABLED) {
    header('Location: /equipe/?drive=indisponible');
    exit;
}

$state = bin2hex(random_bytes(16));
$nonce = bin2hex(random_bytes(16));
$_SESSION['oidc_state']    = $state;
$_SESSION['oidc_nonce']    = $nonce;
$_SESSION['oidc_redirect'] = '/equipe/';
unset($_SESSION['gdrive']);

header('Location: ' . oidc_authorization_url($state, $nonce, 'idp_link:' . GDRIVE_IDP_ALIAS));
exit;
