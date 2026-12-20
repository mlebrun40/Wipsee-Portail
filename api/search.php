<?php
// ============================================================
//  GET /api/search?q=...  — Recherche unifiée (base interne + Google Drive)
//
//  Réponse 200 :
//  {
//    "query": "...",
//    "results": [ { "title", "source": "drive|interne", "url", "mime_type",
//                   "type", "type_label", "modified_at", "location" } ],
//    "sources": { "drive":   { "status": "ok|link_required|token_expired|disabled|error", ... },
//                 "interne": { "status": "ok|error|disabled", ... } },
//    "drive_link_url": "/sso/drive-link.php"   (si une (re)liaison Google est nécessaire)
//  }
//  401 { "error": "session_expired", "login_url": ... } : la session portail / Keycloak est finie.
//  Une panne ou une expiration côté Drive ne fait PAS échouer la recherche interne :
//  elle est signalée dans sources.drive.status.
// ============================================================

require_once dirname(__DIR__) . '/lib/recherche.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function api_json(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    api_json(405, ['error' => 'method_not_allowed']);
}

// Appel attendu uniquement depuis le portail lui-même (fetch same-origin).
$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
if ($site !== '' && $site !== 'same-origin') {
    api_json(403, ['error' => 'forbidden']);
}

$user = portal_user();
$loginUrl = '/sso/login.php?reauth=1&redirect=' . rawurlencode('/');
if ($user === null) {
    api_json(401, ['error' => 'session_expired', 'login_url' => $loginUrl]);
}

$q = (string) ($_GET['q'] ?? '');
$q = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $q) ?? '');
if (mb_strlen($q) < 2) {
    api_json(200, ['query' => $q, 'results' => [], 'sources' => new stdClass()]);
}
if (mb_strlen($q) > 100) {
    api_json(400, ['error' => 'query_too_long']);
}

// Limitation de débit simple par session (le debounce côté client fait l'essentiel).
$now  = time();
$hits = array_filter($_SESSION['recherche_hits'] ?? [], fn ($t) => $t > $now - 10);
if (count($hits) >= 20) {
    api_json(429, ['error' => 'too_many_requests']);
}
$hits[] = $now;
$_SESSION['recherche_hits'] = array_values($hits);

$sources     = [];
$googleToken = null;

if (!GDRIVE_ENABLED) {
    $sources['drive'] = ['status' => 'disabled'];
} else {
    try {
        $g = recherche_google_token();
        if ($g['status'] === 'ok') {
            $verif = recherche_google_compte_ok($g['token'], (string) ($user['email'] ?? ''));
            if ($verif === true) {
                $googleToken = $g['token'];
            } elseif ($verif === null) {
                unset($_SESSION['gdrive']);
                $sources['drive'] = ['status' => 'token_expired', 'detail' => 'Jeton Google refusé'];
            } else {
                unset($_SESSION['gdrive']);
                $sources['drive'] = ['status' => 'link_required',
                    'detail' => 'Le compte Google lié n’est pas ' . ($user['email'] ?? 'le vôtre')];
            }
        } else {
            $sources['drive'] = ['status' => $g['status'], 'detail' => $g['detail'] ?? ''];
        }
    } catch (RechercheSessionExpiree $e) {
        error_log('[recherche] ' . $e->getMessage());
        // Sans jeton Keycloak valide on ne peut plus rien demander pour l'utilisateur :
        // le portail doit le faire repasser par Keycloak.
        if (DOCS_INTERNES_MODE === 'off') {
            api_json(401, ['error' => 'session_expired', 'login_url' => $loginUrl]);
        }
        $sources['drive'] = ['status' => 'session_expired', 'detail' => 'Session expirée'];
    }
}

if (DOCS_INTERNES_MODE === 'off') {
    $sources['interne'] = ['status' => 'disabled'];
}

$email = (string) ($user['email'] ?? '');
session_write_close();   // libère le verrou de session pendant les appels réseau

$r = recherche_executer($q, $googleToken, $email);
$sources = array_merge($sources, $r['sources']);

if (($sources['drive']['status'] ?? '') === 'token_expired') {
    // Jeton refusé par Google : on vide le cache pour relire Keycloak au prochain appel.
    portal_start_session();
    unset($_SESSION['gdrive']);
    session_write_close();
}

$out = ['query' => $q, 'results' => $r['results'], 'sources' => $sources];
$st  = $sources['drive']['status'] ?? '';
if (in_array($st, ['link_required', 'token_expired'], true)) {
    $out['drive_link_url'] = '/sso/drive-link.php';
}
if ($st === 'session_expired') {
    $out['login_url'] = $loginUrl;
}
api_json(200, $out);
