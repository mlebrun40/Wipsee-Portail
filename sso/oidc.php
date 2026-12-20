<?php
// ============================================================
//  Client OpenID Connect — Keycloak (auth.sourirenumerique.fr)
//  Royaume : wipsee-interne
// ============================================================

require_once dirname(__DIR__) . '/config.php';

function oidc_backchannel_url(string $publicUrl): string
{
    if (defined('OIDC_BACKCHANNEL_BASE') && OIDC_BACKCHANNEL_BASE !== '') {
        return str_replace(rtrim(OIDC_ISSUER, '/'), rtrim(OIDC_BACKCHANNEL_BASE, '/'), $publicUrl);
    }
    return $publicUrl;
}

function oidc_authorization_url(string $state, string $nonce, string $kcAction = ''): string
{
    $params = [
        'response_type' => 'code',
        'client_id'     => OIDC_CLIENT_ID,
        'redirect_uri'  => OIDC_REDIRECT_URI,
        'scope'         => OIDC_SCOPES,
        'state'         => $state,
        'nonce'         => $nonce,
    ];
    if (defined('OIDC_IDP_HINT') && OIDC_IDP_HINT !== '') {
        $params['kc_idp_hint'] = OIDC_IDP_HINT;
    }
    if ($kcAction !== '') {
        // Action applicative Keycloak (ex. « idp_link:google-drive »)
        $params['kc_action'] = $kcAction;
    }
    return OIDC_AUTH_URL . '?' . http_build_query($params);
}

function oidc_logout_url(?string $idToken = null): string
{
    $params = [
        'client_id'                => OIDC_CLIENT_ID,
        'post_logout_redirect_uri' => rtrim(APP_URL, '/') . '/',
    ];
    if ($idToken) {
        $params['id_token_hint'] = $idToken;
    }
    return OIDC_LOGOUT_URL . '?' . http_build_query($params);
}

function oidc_exchange_code(string $code): array
{
    $response = oidc_http_post(oidc_backchannel_url(OIDC_TOKEN_URL), [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'redirect_uri'  => OIDC_REDIRECT_URI,
        'client_id'     => OIDC_CLIENT_ID,
        'client_secret' => OIDC_CLIENT_SECRET,
    ]);

    if (empty($response['id_token']) || empty($response['access_token'])) {
        $msg  = $response['error'] ?? 'réponse inattendue';
        $desc = $response['error_description'] ?? '';
        throw new RuntimeException("Échange de code refusé ($msg) : $desc");
    }
    return $response;
}

function oidc_decode_and_verify_jwt(string $jwt, bool $checkAudience = true): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        throw new RuntimeException('Jeton JWT malformé');
    }

    $header  = json_decode(oidc_b64u_decode($parts[0]), true);
    $payload = json_decode(oidc_b64u_decode($parts[1]), true);
    if (!is_array($header) || !is_array($payload)) {
        throw new RuntimeException('Contenu JWT illisible');
    }

    // 1. Issuer strict
    $iss = rtrim((string) ($payload['iss'] ?? ''), '/');
    if ($iss !== rtrim(OIDC_ISSUER, '/')) {
        throw new RuntimeException("Issuer invalide : {$iss}");
    }

    // 2. Expiration (tolérance 30 s)
    if (!isset($payload['exp']) || ((int) $payload['exp'] + 30) < time()) {
        throw new RuntimeException('Jeton expiré');
    }

    // 3. Audience / Authorized party
    if ($checkAudience) {
        $aud = $payload['aud'] ?? [];
        $aud = is_array($aud) ? $aud : [$aud];
        $azp = (string) ($payload['azp'] ?? '');
        if (!in_array(OIDC_CLIENT_ID, $aud, true) && $azp !== OIDC_CLIENT_ID) {
            throw new RuntimeException('Audience JWT invalide');
        }
    }

    // 4. Vérification cryptographique RS256 via JWKS Keycloak
    if (($header['alg'] ?? '') !== 'RS256') {
        throw new RuntimeException('Algorithme JWT non pris en charge : ' . ($header['alg'] ?? 'inconnu'));
    }
    oidc_verify_rs256($parts, $header['kid'] ?? null);

    return $payload;
}

function oidc_verify_rs256(array $parts, ?string $kid): void
{
    if (!extension_loaded('openssl')) {
        throw new RuntimeException('Extension OpenSSL requise pour vérifier la signature JWT');
    }

    $raw  = oidc_http_get(oidc_backchannel_url(OIDC_JWKS_URI));
    $jwks = json_decode($raw, true);
    $keys = $jwks['keys'] ?? [];

    $matched = null;
    foreach ($keys as $k) {
        if (($k['kty'] ?? '') !== 'RSA') {
            continue;
        }
        if ($kid === null || ($k['kid'] ?? '') === $kid) {
            $matched = $k;
            break;
        }
    }
    if (!$matched) {
        throw new RuntimeException('Clé publique JWKS introuvable');
    }

    $pem = oidc_jwk_to_pem($matched);
    $pub = openssl_pkey_get_public($pem);
    if (!$pub) {
        throw new RuntimeException('Impossible de charger la clé publique JWKS');
    }

    $ok = openssl_verify($parts[0] . '.' . $parts[1], oidc_b64u_decode($parts[2]), $pub, OPENSSL_ALGO_SHA256);
    if ($ok !== 1) {
        throw new RuntimeException('Signature JWT invalide');
    }
}

function oidc_jwk_to_pem(array $jwk): string
{
    $n = oidc_b64u_decode($jwk['n']);
    $e = oidc_b64u_decode($jwk['e']);
    if (ord($n[0]) > 0x7f) {
        $n = "\x00" . $n;
    }
    if (ord($e[0]) > 0x7f) {
        $e = "\x00" . $e;
    }

    $modulus  = "\x02" . oidc_asn1_len(strlen($n)) . $n;
    $exponent = "\x02" . oidc_asn1_len(strlen($e)) . $e;
    $seq      = "\x30" . oidc_asn1_len(strlen($modulus . $exponent)) . $modulus . $exponent;
    $bitstr   = "\x03" . oidc_asn1_len(strlen($seq) + 1) . "\x00" . $seq;
    $algoid   = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $der      = "\x30" . oidc_asn1_len(strlen($algoid . $bitstr)) . $algoid . $bitstr;

    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function oidc_asn1_len(int $len): string
{
    if ($len < 128) {
        return chr($len);
    }
    $bytes = '';
    while ($len > 0) {
        $bytes = chr($len & 0xff) . $bytes;
        $len >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function oidc_userinfo(string $accessToken): array
{
    try {
        $raw = oidc_http_get(oidc_backchannel_url(OIDC_USERINFO_URL), $accessToken);
        return json_decode($raw, true) ?: [];
    } catch (Throwable $e) {
        error_log('[OIDC userinfo] ' . $e->getMessage());
        return [];
    }
}

function oidc_extract_roles(array $accessPayload, array $idPayload): array
{
    $roles = [];
    foreach ([$accessPayload, $idPayload] as $src) {
        if (!empty($src['realm_access']['roles']) && is_array($src['realm_access']['roles'])) {
            $roles = array_merge($roles, $src['realm_access']['roles']);
        }
        if (!empty($src['resource_access'][OIDC_CLIENT_ID]['roles']) && is_array($src['resource_access'][OIDC_CLIENT_ID]['roles'])) {
            $roles = array_merge($roles, $src['resource_access'][OIDC_CLIENT_ID]['roles']);
        }
        if (!empty($src['roles']) && is_array($src['roles'])) {
            $roles = array_merge($roles, $src['roles']);
        }
    }
    return array_values(array_unique(array_filter(array_map('strval', $roles))));
}

function oidc_http_get(string $url, ?string $bearer = null): string
{
    $headers = ['Accept: application/json'];
    if ($bearer) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) {
        throw new RuntimeException("Erreur réseau OIDC : $err");
    }
    if ($code >= 400) {
        throw new RuntimeException("Erreur HTTP $code sur l’endpoint OIDC");
    }
    return (string) $raw;
}

function oidc_http_post(string $url, array $fields): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ],
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) {
        throw new RuntimeException("Erreur réseau POST OIDC : $err");
    }
    $json = json_decode((string) $raw, true) ?: [];
    if ($code >= 400) {
        $msg = $json['error_description'] ?? $json['error'] ?? "HTTP $code";
        throw new RuntimeException("Keycloak a refusé l’échange : $msg");
    }
    return $json;
}

function oidc_b64u_decode(string $data): string
{
    $pad = strlen($data) % 4;
    if ($pad) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return (string) base64_decode(strtr($data, '-_', '+/'));
}
