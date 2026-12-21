<?php
// ============================================================
//  Recherche unifiée — base documentaire interne + Google Drive
//
//  Chaîne de confiance (aucun compte de service) :
//    session PHP ──(jeton d'accès Keycloak du portail)──▶
//    Keycloak /realms/wipsee-interne/broker/google-drive/token ──▶
//    jeton OAuth Google de L'UTILISATEUR ──▶ Drive files.list
//  Google applique donc lui-même les droits : chacun ne voit que ses fichiers.
//
//  Les jetons ne quittent jamais le serveur (session PHP côté serveur).
// ============================================================

require_once __DIR__ . '/portal.php';
require_once dirname(__DIR__) . '/sso/oidc.php';
require_once __DIR__ . '/docs.php';

const RECHERCHE_DRIVE_MAX = 10;
const RECHERCHE_TIMEOUT_S = 6;

final class RechercheSessionExpiree extends RuntimeException {}

// ── 1. Jeton d'accès Keycloak de l'utilisateur (avec rafraîchissement) ──

/** Enregistre les jetons Keycloak renvoyés par /token (callback ou refresh). */
function recherche_kc_store(array $tokens): void
{
    $now = time();
    $_SESSION['kc'] = [
        'access_token'  => (string) ($tokens['access_token'] ?? ''),
        'refresh_token' => (string) ($tokens['refresh_token'] ?? ($_SESSION['kc']['refresh_token'] ?? '')),
        'exp'           => $now + (int) ($tokens['expires_in'] ?? 60),
        'refresh_exp'   => !empty($tokens['refresh_expires_in']) ? $now + (int) $tokens['refresh_expires_in'] : 0,
    ];
}

/** Jeton d'accès Keycloak valide, ou exception si la session SSO est terminée. */
function recherche_kc_access_token(): string
{
    $kc = $_SESSION['kc'] ?? null;
    if (!is_array($kc) || empty($kc['access_token'])) {
        // Session ouverte avant la mise à jour du portail : aucun jeton conservé.
        throw new RechercheSessionExpiree('Aucun jeton Keycloak en session');
    }
    if ((int) $kc['exp'] - 30 > time()) {
        return $kc['access_token'];
    }
    if (empty($kc['refresh_token']) || (!empty($kc['refresh_exp']) && $kc['refresh_exp'] <= time())) {
        throw new RechercheSessionExpiree('Session Keycloak expirée');
    }
    try {
        $tokens = oidc_http_post(oidc_backchannel_url(OIDC_TOKEN_URL), [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $kc['refresh_token'],
            'client_id'     => OIDC_CLIENT_ID,
            'client_secret' => OIDC_CLIENT_SECRET,
        ]);
    } catch (Throwable $e) {
        unset($_SESSION['kc']);
        throw new RechercheSessionExpiree('Rafraîchissement Keycloak refusé : ' . $e->getMessage());
    }
    if (empty($tokens['access_token'])) {
        unset($_SESSION['kc']);
        throw new RechercheSessionExpiree('Réponse de rafraîchissement Keycloak invalide');
    }
    recherche_kc_store($tokens);
    return $_SESSION['kc']['access_token'];
}

// ── 2. Jeton Google de l'utilisateur, lu chez Keycloak (Store Tokens) ──

/**
 * Renvoie ['status' => 'ok', 'token' => '...'] ou ['status' => 'link_required'|'error', 'detail' => '...'].
 * Le jeton Google est gardé en session (côté serveur) jusqu'à son expiration.
 */
function recherche_google_token(): array
{
    $cache = $_SESSION['gdrive'] ?? null;
    if (is_array($cache) && !empty($cache['token']) && (int) $cache['exp'] - 60 > time()) {
        return ['status' => 'ok', 'token' => $cache['token']];
    }

    $kcToken = recherche_kc_access_token();
    $url = rtrim(OIDC_ISSUER, '/') . '/broker/' . rawurlencode(GDRIVE_IDP_ALIAS) . '/token';
    [$code, $body] = recherche_http('GET', oidc_backchannel_url($url), ['Authorization: Bearer ' . $kcToken]);

    // Keycloak répond 401, ou 400 « Invalid token. », quand le jeton du portail n'est plus valable
    // (session SSO fermée, déconnexion ailleurs, révocation).
    if ($code === 401 || ($code === 400 && stripos($body, 'invalid token') !== false)) {
        unset($_SESSION['kc'], $_SESSION['gdrive']);
        throw new RechercheSessionExpiree('Keycloak a refusé le jeton du portail');
    }
    if ($code !== 200) {
        // 400 « User [...] is not associated with identity provider [...] » = jamais lié, ou lien supprimé
        if (stripos($body, 'not associated') !== false || stripos($body, 'not linked') !== false) {
            return ['status' => 'link_required', 'detail' => 'Compte Google Drive non lié'];
        }
        error_log("[recherche] broker token HTTP $code : " . mb_substr($body, 0, 200));
        return ['status' => 'error', 'detail' => $code === 403
            ? 'Le portail n’a pas le rôle broker/read-token (configuration Keycloak)'
            : 'Keycloak n’a pas fourni de jeton Google'];
    }

    $g = json_decode($body, true);
    if (!is_array($g) || empty($g['access_token'])) {
        return ['status' => 'link_required', 'detail' => 'Aucun jeton Google stocké'];
    }

    // Keycloak ajoute « accessTokenExpiration » (epoch) au jeton qu'il stocke.
    $exp = (int) ($g['accessTokenExpiration'] ?? 0);

    if ($exp !== 0 && $exp - 60 <= time()) {
        // Jeton Google expiré : on utilise le refresh token obtenu grâce à access_type=offline.
        $refreshed = recherche_google_refresh((string) ($g['refresh_token'] ?? ''));
        if ($refreshed === null) {
            return ['status' => 'link_required', 'detail' => 'Autorisation Google expirée ou révoquée'];
        }
        [$token, $exp] = $refreshed;
    } else {
        $token = (string) $g['access_token'];
        if ($exp === 0) {
            $exp = time() + 300;   // durée inconnue : on revalidera vite
        }
    }

    $_SESSION['gdrive'] = ['token' => $token, 'exp' => $exp, 'email_ok' => $cache['email_ok'] ?? null];
    return ['status' => 'ok', 'token' => $token];
}

/** Rafraîchit le jeton Google à partir du refresh token stocké par Keycloak. */
function recherche_google_refresh(string $refreshToken): ?array
{
    if ($refreshToken === '' || GDRIVE_OAUTH_CLIENT_ID === '' || GDRIVE_OAUTH_CLIENT_SECRET === '') {
        return null;
    }
    [$code, $body] = recherche_http('POST', 'https://oauth2.googleapis.com/token', [
        'Content-Type: application/x-www-form-urlencoded',
    ], http_build_query([
        'grant_type'    => 'refresh_token',
        'refresh_token' => $refreshToken,
        'client_id'     => GDRIVE_OAUTH_CLIENT_ID,
        'client_secret' => GDRIVE_OAUTH_CLIENT_SECRET,
    ]));
    $j = json_decode($body, true);
    if ($code !== 200 || empty($j['access_token'])) {
        // invalid_grant = accès révoqué par l'utilisateur ou par l'administrateur Workspace
        error_log("[recherche] refresh Google HTTP $code : " . ($j['error'] ?? '?'));
        return null;
    }
    return [(string) $j['access_token'], time() + (int) ($j['expires_in'] ?? 3000)];
}

/**
 * Vérifie une fois par session que le compte Google lié est bien celui de l'utilisateur
 * connecté (défense en profondeur, en plus de hostedDomain côté Keycloak).
 * null = jeton refusé par Google (401).
 */
function recherche_google_compte_ok(string $token, string $email): ?bool
{
    if (isset($_SESSION['gdrive']['email_ok'])) {
        return (bool) $_SESSION['gdrive']['email_ok'];
    }
    [$code, $body] = recherche_http('GET',
        'https://www.googleapis.com/drive/v3/about?fields=user(emailAddress)',
        ['Authorization: Bearer ' . $token]);
    if ($code === 401) {
        return null;
    }
    if ($code !== 200) {
        return false;
    }
    $j  = json_decode($body, true);
    $ok = $email !== '' && strcasecmp((string) ($j['user']['emailAddress'] ?? ''), $email) === 0;
    $_SESSION['gdrive']['email_ok'] = $ok;
    return $ok;
}

// ── 3. Requêtes (parallélisées avec curl_multi) ──

/** Échappe une valeur pour la syntaxe q= de l'API Drive (chaîne entre apostrophes). */
function recherche_drive_echapper(string $s): string
{
    return str_replace(["\\", "'"], ["\\\\", "\\'"], $s);
}

function recherche_drive_handle(string $token, string $q)
{
    $params = [
        'q'                         => "fullText contains '" . recherche_drive_echapper($q) . "' and trashed = false",
        'corpora'                   => 'allDrives',
        'includeItemsFromAllDrives' => 'true',
        'supportsAllDrives'         => 'true',
        'pageSize'                  => (string) RECHERCHE_DRIVE_MAX,
        // orderBy est refusé avec fullText : Google trie par pertinence.
        'fields'                    => 'files(id,name,mimeType,webViewLink,modifiedTime,driveId)',
    ];
    return recherche_curl('GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query($params),
        ['Authorization: Bearer ' . $token]);
}

function recherche_interne_handle(string $q, string $email)
{
    // Mode « http » : la base documentaire reçoit l'identité de l'utilisateur et applique
    // SES propres droits (même principe que Drive : pas de filtrage côté navigateur).
    return recherche_curl('GET', DOCS_INTERNES_URL . '?' . http_build_query(['q' => $q, 'user' => $email]), [
        'Authorization: Bearer ' . DOCS_INTERNES_TOKEN,
    ]);
}

/** Base documentaire interne fictive (DOCS_INTERNES_MODE = 'mock'). */
function recherche_interne_mock(string $q): array
{
    $docs = [
        ['Procédure d’accueil des volontaires',   '/equipe/docs/procedure-accueil',      'pdf',  '2026-11-04T09:12:00Z', 'Ressources humaines'],
        ['Charte informatique Wipsee',            '/equipe/docs/charte-informatique',    'pdf',  '2026-10-18T14:30:00Z', 'Informatique'],
        ['Modèle de convention de partenariat',   '/equipe/docs/convention-partenariat', 'docx', '2026-09-02T08:00:00Z', 'Projets européens'],
        ['Guide Erasmus+ : dépôt de candidature', '/equipe/docs/guide-erasmus',          'pdf',  '2026-12-01T10:45:00Z', 'Projets européens'],
        ['Notes de frais : mode d’emploi',        '/equipe/docs/notes-de-frais',         'html', '2026-08-21T16:20:00Z', 'Administration'],
    ];
    $needle = recherche_normaliser($q);
    $out = [];
    foreach ($docs as [$titre, $url, $type, $date, $rubrique]) {
        if (str_contains(recherche_normaliser($titre . ' ' . $rubrique), $needle)) {
            $out[] = recherche_resultat($titre, 'interne', $url, $type, $date, $rubrique);
        }
    }
    return $out;
}

/**
 * Interroge Drive (et la base interne si HTTP) en parallèle et renvoie la réponse unifiée.
 * À appeler APRÈS session_write_close() : plus aucun accès à $_SESSION ici.
 */
function recherche_executer(string $q, ?string $googleToken, array $user): array
{
    $email   = (string) ($user['email'] ?? '');
    $mh      = curl_multi_init();
    $handles = [];
    if ($googleToken !== null) {
        $handles['drive'] = recherche_drive_handle($googleToken, $q);
    }
    if (DOCS_INTERNES_MODE === 'http' && DOCS_INTERNES_URL !== '') {
        $handles['interne'] = recherche_interne_handle($q, $email);
    }
    foreach ($handles as $h) {
        curl_multi_add_handle($mh, $h);
    }
    $running = 0;
    curl_multi_exec($mh, $running);   // les requêtes partent tout de suite

    $sources = [];
    $results = [];

    // Pendant que Drive répond, on traite la source locale.
    if (DOCS_INTERNES_MODE === 'local') {
        // Base documentaire du portail (data/docs) : droits de lecture appliqués ici.
        $r = docs_pour_recherche($q, $user);
        $sources['interne'] = ['status' => 'ok', 'count' => count($r)];
        $results = array_merge($results, $r);
    } elseif (DOCS_INTERNES_MODE === 'mock') {
        $r = recherche_interne_mock($q);
        $sources['interne'] = ['status' => 'ok', 'count' => count($r)];
        $results = array_merge($results, $r);
    }

    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 0.2);
        }
    } while ($running && $st === CURLM_OK);

    if (isset($handles['drive'])) {
        $h    = $handles['drive'];
        $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
        $body = (string) curl_multi_getcontent($h);
        if ($code === 200) {
            $files = json_decode($body, true)['files'] ?? [];
            foreach ($files as $f) {
                $results[] = recherche_resultat(
                    (string) ($f['name'] ?? 'Sans titre'),
                    'drive',
                    (string) ($f['webViewLink'] ?? ('https://drive.google.com/open?id=' . rawurlencode((string) ($f['id'] ?? '')))),
                    (string) ($f['mimeType'] ?? ''),
                    (string) ($f['modifiedTime'] ?? ''),
                    !empty($f['driveId']) ? 'Drive partagé' : 'Mon Drive ou partagé avec moi'
                );
            }
            $sources['drive'] = ['status' => 'ok', 'count' => count($files)];
        } elseif ($code === 401) {
            $sources['drive'] = ['status' => 'token_expired', 'detail' => 'Jeton Google expiré'];
        } elseif ($code === 403) {
            $reason = json_decode($body, true)['error']['errors'][0]['reason'] ?? '';
            error_log("[recherche] Drive HTTP 403 : $reason");
            $sources['drive'] = match ($reason) {
                'insufficientPermissions' => ['status' => 'link_required', 'detail' => 'Autorisation Drive insuffisante : reliez à nouveau votre compte'],
                'accessNotConfigured'     => ['status' => 'error', 'detail' => 'L’API Google Drive n’est pas activée dans le projet Google Cloud'],
                default                   => ['status' => 'error', 'detail' => 'Google Drive a refusé la requête'],
            };
        } else {
            error_log("[recherche] Drive HTTP $code " . curl_error($h));
            $sources['drive'] = ['status' => 'error', 'detail' => 'Google Drive est injoignable'];
        }
    }

    if (isset($handles['interne'])) {
        $h    = $handles['interne'];
        $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
        $j    = json_decode((string) curl_multi_getcontent($h), true);
        if ($code === 200 && is_array($j['results'] ?? null)) {
            foreach (array_slice($j['results'], 0, 10) as $d) {
                $results[] = recherche_resultat((string) ($d['title'] ?? ''), 'interne', (string) ($d['url'] ?? ''),
                    (string) ($d['type'] ?? ''), (string) ($d['modified_at'] ?? ''), (string) ($d['location'] ?? ''));
            }
            $sources['interne'] = ['status' => 'ok', 'count' => count($j['results'])];
        } else {
            $sources['interne'] = ['status' => 'error', 'detail' => 'Base documentaire injoignable'];
        }
    }

    foreach ($handles as $h) {
        curl_multi_remove_handle($mh, $h);
        curl_close($h);
    }
    curl_multi_close($mh);

    // Uniquement des liens http(s) ou relatifs : jamais de « javascript: » rendu côté client.
    $results = array_values(array_filter($results, fn ($r) => preg_match('#^(https?://|/(?!/))#i', $r['url'])));

    return ['sources' => $sources, 'results' => $results];
}

// ── 4. Format unifié ──

function recherche_resultat(string $titre, string $source, string $url, string $type, string $date, string $emplacement): array
{
    [$label, $famille] = recherche_type($type);
    $ts = $date !== '' ? strtotime($date) : false;
    return [
        'title'       => $titre,
        'source'      => $source,          // 'drive' | 'interne'
        'url'         => $url,
        'mime_type'   => $type,
        'type'        => $famille,         // doc | sheet | slides | pdf | folder | image | ...
        'type_label'  => $label,
        'modified_at' => $ts ? gmdate('c', $ts) : null,
        'location'    => $emplacement,
    ];
}

function recherche_type(string $t): array
{
    static $map = [
        'application/vnd.google-apps.document'     => ['Document Google', 'doc'],
        'application/vnd.google-apps.spreadsheet'  => ['Feuille Google', 'sheet'],
        'application/vnd.google-apps.presentation' => ['Présentation Google', 'slides'],
        'application/vnd.google-apps.form'         => ['Formulaire Google', 'form'],
        'application/vnd.google-apps.folder'       => ['Dossier', 'folder'],
        'application/vnd.google-apps.shortcut'     => ['Raccourci', 'folder'],
        'application/pdf'                          => ['PDF', 'pdf'],
        'pdf'                                      => ['PDF', 'pdf'],
        'docx'                                     => ['Word', 'doc'],
        'html'                                     => ['Page', 'doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => ['Word', 'doc'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => ['Excel', 'sheet'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['PowerPoint', 'slides'],
    ];
    if (isset($map[$t])) {
        return $map[$t];
    }
    if (str_starts_with($t, 'image/')) return ['Image', 'image'];
    if (str_starts_with($t, 'video/')) return ['Vidéo', 'video'];
    if (str_starts_with($t, 'audio/')) return ['Audio', 'audio'];
    return ['Fichier', 'file'];
}

function recherche_normaliser(string $s): string
{
    return docs_normaliser($s);
}

// ── 5. HTTP ──

function recherche_curl(string $method, string $url, array $headers, ?string $body = null)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => RECHERCHE_TIMEOUT_S,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    return $ch;
}

function recherche_http(string $method, string $url, array $headers, ?string $body = null): array
{
    $ch   = recherche_curl($method, $url, $headers, $body);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        error_log("[recherche] $method " . parse_url($url, PHP_URL_HOST) . " : $err");
        return [0, ''];
    }
    return [$code, (string) $resp];
}
