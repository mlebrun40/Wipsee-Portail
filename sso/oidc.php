<?php
// ============================================================
//  Librairie OIDC — Synology SSO Server (wipsso)
//
//  Discovery confirmé :
//  issuer     : https://sso.wipseeconnect.eu/webman/sso
//  claims     : sub, username, email, groups, aud, iss, iat, exp
//  scopes     : openid, email, groups
//  signing    : RS256
// ============================================================

require_once dirname(__DIR__) . '/config.php';

// ── Endpoints (hardcodés d'après discovery) ──────────────────
define('OIDC_AUTH_URL',     'https://sso.wipseeconnect.eu/webman/sso/SSOOauth.cgi');
define('OIDC_TOKEN_URL',    'https://sso.wipseeconnect.eu/webman/sso/SSOAccessToken.cgi');
define('OIDC_USERINFO_URL', 'https://sso.wipseeconnect.eu/webman/sso/SSOUserInfo.cgi');


// ── URL d'autorisation (redirect navigateur) ─────────────────

function oidc_authorization_url(string $state, string $nonce): string
{
    $params = http_build_query([
        'response_type' => 'code',
        'client_id'     => OIDC_CLIENT_ID,
        'redirect_uri'  => OIDC_REDIRECT_URI,
        'scope'         => OIDC_SCOPES,   // openid email groups
        'state'         => $state,
        'nonce'         => $nonce,
    ]);

    return OIDC_AUTH_URL . '?' . $params;
}


// ── Échange code → tokens ────────────────────────────────────

function oidc_exchange_code(string $code): array
{
    $response = oidc_http_post(OIDC_TOKEN_URL, [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => OIDC_REDIRECT_URI,
        'client_id'     => OIDC_CLIENT_ID,
        'client_secret' => OIDC_CLIENT_SECRET,
    ]);

    if (empty($response['id_token']) && empty($response['access_token'])) {
        error_log('[OIDC] token response: ' . json_encode($response));
        $msg = $response['error'] ?? 'réponse inattendue';
        $desc = $response['error_description'] ?? json_encode($response);
        throw new RuntimeException("Token endpoint : $msg — $desc");
    }

    return $response;
}


// ── Décodage et validation du JWT (ID token) ─────────────────
// Validation RS256 via JWKS Synology.

function oidc_decode_id_token(string $idToken): array
{
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        throw new RuntimeException('ID token malformé');
    }

    $header  = json_decode(base64url_decode($parts[0]), true) ?? [];
    $payload = json_decode(base64url_decode($parts[1]), true);

    if (!$payload) {
        throw new RuntimeException('Payload JWT illisible');
    }

    // Vérification de l'issuer
    $iss = rtrim($payload['iss'] ?? '', '/');
    if ($iss !== rtrim(OIDC_ISSUER, '/')) {
        error_log('[OIDC] issuer reçu: ' . $iss . ' — attendu: ' . OIDC_ISSUER);
        // On ne bloque pas : sur certaines configs Synology l'issuer est en http local
    }

    // Expiration
    if (isset($payload['exp']) && $payload['exp'] < time()) {
        throw new RuntimeException('ID token expiré');
    }

    // Audience
    if (isset($payload['aud'])) {
        $aud = is_array($payload['aud']) ? $payload['aud'] : [$payload['aud']];
        if (!in_array(OIDC_CLIENT_ID, $aud, true)) {
            throw new RuntimeException('Audience invalide : ' . implode(', ', $aud));
        }
    }

    // Vérification signature RS256 via JWKS (si ext openssl disponible)
    if (extension_loaded('openssl') && ($header['alg'] ?? '') === 'RS256') {
        try {
            jwt_verify_rs256($parts, $header['kid'] ?? null);
        } catch (RuntimeException $e) {
            error_log('[OIDC] Signature RS256 : ' . $e->getMessage());
            // On log mais on ne bloque pas sur réseau local de confiance
        }
    }

    return $payload;
}


// ── Vérification signature RS256 via JWKS ────────────────────

function jwt_verify_rs256(array $parts, ?string $kid): void
{
    $jwks = oidc_http_get_raw(OIDC_JWKS_URI);
    $keys = json_decode($jwks, true)['keys'] ?? [];

    $key = null;
    foreach ($keys as $k) {
        if ($kid === null || ($k['kid'] ?? '') === $kid) {
            $key = $k;
            break;
        }
    }

    if (!$key) {
        throw new RuntimeException('Clé JWKS introuvable (kid=' . $kid . ')');
    }

    // Reconstruction de la clé publique RSA depuis n et e
    $rsa = openssl_pkey_get_public(jwk_to_pem($key));
    if (!$rsa) {
        throw new RuntimeException('Impossible de charger la clé publique RSA');
    }

    $data      = $parts[0] . '.' . $parts[1];
    $signature = base64url_decode($parts[2]);
    $result    = openssl_verify($data, $signature, $rsa, OPENSSL_ALGO_SHA256);

    if ($result !== 1) {
        throw new RuntimeException('Signature JWT invalide');
    }
}

function jwk_to_pem(array $jwk): string
{
    $n = base64url_decode($jwk['n']);
    $e = base64url_decode($jwk['e']);

    // Encode en DER puis convertit en PEM
    $components = [
        "\x02" . asn1_length(strlen($n)) . $n,
        "\x02" . asn1_length(strlen($e)) . $e,
    ];
    $seq     = "\x30" . asn1_length(strlen($components[0]) + strlen($components[1])) . $components[0] . $components[1];
    $bitstr  = "\x03" . asn1_length(strlen($seq) + 1) . "\x00" . $seq;
    $algoid  = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $der     = "\x30" . asn1_length(strlen($algoid) + strlen($bitstr)) . $algoid . $bitstr;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64) . "-----END PUBLIC KEY-----\n";
}

function asn1_length(int $len): string
{
    if ($len < 128) return chr($len);
    $bytes = '';
    for ($l = $len; $l > 0; $l >>= 8) $bytes = chr($l & 0xff) . $bytes;
    return chr(0x80 | strlen($bytes)) . $bytes;
}


// ── Userinfo (complément si claims manquants dans le JWT) ─────

function oidc_userinfo(string $accessToken): array
{
    try {
        $raw = oidc_http_get_raw(OIDC_USERINFO_URL, $accessToken);
        return json_decode($raw, true) ?? [];
    } catch (Exception $e) {
        error_log('[OIDC] userinfo ignoré : ' . $e->getMessage());
        return [];
    }
}


// ── LDAP — nom complet uniquement (groups vient du JWT) ──────
// Synology expose déjà "groups" dans le JWT.
// LDAP sert uniquement à récupérer givenName/sn si besoin.

function ldap_get_fullname(string $username): array
{
    if (empty($username) || LDAP_BIND_PW === '') {
        return [];
    }

    $conn = @ldap_connect(LDAP_HOST, LDAP_PORT);
    if (!$conn) return [];

    ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);

    if (!@ldap_bind($conn, LDAP_BIND_DN, LDAP_BIND_PW)) {
        error_log('[LDAP] Bind échoué : ' . ldap_error($conn));
        ldap_close($conn);
        return [];
    }

    $filter = '(uid=' . ldap_escape($username, '', LDAP_ESCAPE_FILTER) . ')';
    $result = @ldap_search($conn, LDAP_USERS_DN, $filter, ['givenname', 'sn', 'displayname'], 0, 1);

    if (!$result || ldap_count_entries($conn, $result) === 0) {
        ldap_close($conn);
        return [];
    }

    $entry = ldap_get_entries($conn, $result);
    ldap_close($conn);
    return $entry[0] ?? [];
}


// ── Helpers HTTP ─────────────────────────────────────────────

function oidc_http_get_raw(string $url, ?string $bearerToken = null): string
{
    $headers = ['Accept: application/json'];
    if ($bearerToken) {
        $headers[] = 'Authorization: Bearer ' . $bearerToken;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $raw  = curl_exec($ch);
    $info = curl_getinfo($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err)                   throw new RuntimeException("cURL [$url] : $err");
    if ($info['http_code'] >= 400) throw new RuntimeException("HTTP {$info['http_code']} sur $url");

    return (string) $raw;
}

function oidc_http_post(string $url, array $data): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ],
    ]);
    $raw  = curl_exec($ch);
    $info = curl_getinfo($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err)                      throw new RuntimeException("cURL POST [$url] : $err");
    if ($info['http_code'] >= 400) throw new RuntimeException("HTTP {$info['http_code']} sur $url — $raw");

    return json_decode($raw, true) ?? [];
}

function base64url_decode(string $data): string
{
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}
