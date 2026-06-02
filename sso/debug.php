<?php
// ============================================================
//  Diagnostic OIDC — SUPPRIMER APRÈS MISE EN SERVICE
//  https://portail.wipseeconnect.eu/sso/debug.php
// ============================================================
require_once dirname(__DIR__) . '/config.php';
header('Content-Type: text/html; charset=utf-8');

function probe(string $url, ?string $bearer = null, bool $post = false, array $postData = []): string
{
    $headers = ['Accept: application/json'];
    if ($bearer) $headers[] = 'Authorization: Bearer ' . $bearer;
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_FOLLOWLOCATION => true,
    ];
    if ($post) {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($postData);
    }
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $info = curl_getinfo($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) throw new RuntimeException("cURL : $err");
    return "HTTP {$info['http_code']} — " . mb_substr($raw, 0, 400);
}

function test(string $label, callable $fn): void
{
    echo "<tr><td><b>" . htmlspecialchars($label) . "</b></td><td>";
    try {
        $r = $fn();
        echo '<span style="color:#16a34a">✔ OK</span>';
        if ($r !== true) echo '<pre style="margin:.4rem 0 0;font-size:.78rem;background:#f0fdf4;padding:.5rem;border-radius:6px;white-space:pre-wrap">'
            . htmlspecialchars(is_string($r) ? $r : json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre>';
    } catch (Throwable $e) {
        echo '<span style="color:#dc2626">✘ ERREUR</span>';
        echo '<pre style="margin:.4rem 0 0;font-size:.78rem;background:#fef2f2;padding:.5rem;border-radius:6px">'
            . htmlspecialchars($e->getMessage()) . '</pre>';
    }
    echo "</td></tr>\n";
}
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Diagnostic OIDC Wipsee</title>
<style>
body{font-family:sans-serif;max-width:960px;margin:2rem auto;padding:0 1rem;background:#f8fafc;color:#1a1a2e}
h1{font-size:1.3rem;border-bottom:2px solid #0042ad;padding-bottom:.5rem;color:#0d1b3e}
h2{font-size:.95rem;margin:1.8rem 0 .5rem;color:#3a4d72;text-transform:uppercase;letter-spacing:.05em}
table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.06)}
td{padding:.7rem 1rem;border-bottom:1px solid #e5e7eb;vertical-align:top}
td:first-child{width:260px;color:#374151;font-size:.9rem}
.warn{background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:.75rem 1rem;margin-top:1.5rem;font-size:.875rem}
code{background:#f1f5f9;padding:.1rem .3rem;border-radius:4px;font-size:.85em}
</style>
</head>
<body>
<h1>Diagnostic OIDC — Maison de l'Europe Wipsee 40</h1>
<p style="color:#6b7280;font-size:.85rem">Généré le <?= date('d/m/Y H:i:s') ?> · PHP <?= PHP_VERSION ?> · Serveur : <?= $_SERVER['SERVER_ADDR'] ?? 'inconnu' ?></p>

<h2>Configuration</h2>
<table>
<?php
test('OIDC Issuer',       fn() => OIDC_ISSUER);
test('Discovery URL',     fn() => OIDC_DISCOVERY_URL);
test('Client ID',         fn() => OIDC_CLIENT_ID);
test('Client Secret',     fn() => OIDC_CLIENT_SECRET ? substr(OIDC_CLIENT_SECRET,0,8).'…' : throw new RuntimeException('Vide'));
test('Redirect URI',      fn() => OIDC_REDIRECT_URI);
test('Scopes',            fn() => OIDC_SCOPES);
test('JWKS URI',          fn() => OIDC_JWKS_URI);
test('LDAP Bind DN',      fn() => LDAP_BIND_DN);
test('LDAP Bind PW',      fn() => LDAP_BIND_PW !== '' ? '****' : '⚠ vide (LDAP désactivé, username affiché)');
?>
</table>

<h2>Extensions PHP</h2>
<table>
<?php
test('curl',    fn() => extension_loaded('curl')    ?: throw new RuntimeException('Manquante'));
test('openssl', fn() => extension_loaded('openssl') ?: throw new RuntimeException('Manquante — vérification JWT RS256 désactivée'));
test('ldap',    fn() => extension_loaded('ldap')    ?: throw new RuntimeException('Manquante — activer dans DSM > Web Station > PHP'));
test('json',    fn() => extension_loaded('json')    ?: throw new RuntimeException('Manquante'));
test('session', fn() => function_exists('session_start') ?: throw new RuntimeException('Indisponible'));
?>
</table>

<h2>Connectivité OIDC (depuis le NAS)</h2>
<table>
<?php
test('Discovery document', fn() => probe(OIDC_DISCOVERY_URL));
test('JWKS (clés publiques)', fn() => probe(OIDC_JWKS_URI));
test('Authorization endpoint (GET)', fn() => probe('https://sso.wipseeconnect.eu/webman/sso/SSOOauth.cgi'));
test('Token endpoint (GET)', fn() => probe('https://sso.wipseeconnect.eu/webman/sso/SSOAccessToken.cgi'));
test('UserInfo endpoint (GET)', fn() => probe('https://sso.wipseeconnect.eu/webman/sso/SSOUserInfo.cgi'));
?>
</table>

<h2>Test LDAP <span style="font-weight:400;color:#9ca3af">(facultatif — prénom/nom)</span></h2>
<table>
<?php
test('Connexion + Bind', function() {
    if (LDAP_BIND_PW === '') return '⚠ LDAP_BIND_PW vide — LDAP ignoré (le username sera affiché à la place du prénom)';
    $c = @ldap_connect(LDAP_HOST, LDAP_PORT);
    if (!$c) throw new RuntimeException('ldap_connect() échoué');
    ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
    if (!@ldap_bind($c, LDAP_BIND_DN, LDAP_BIND_PW)) throw new RuntimeException(ldap_error($c));
    ldap_close($c);
    return 'Bind OK sur ' . LDAP_HOST . ':' . LDAP_PORT;
});
?>
</table>

<h2>Flux OIDC — prochaine étape</h2>
<table>
<tr><td><b>URL de login</b></td><td>
<a href="/sso/login.php" style="color:#0042ad;font-weight:600"><?= htmlspecialchars(APP_URL) ?>/sso/login.php</a><br>
<small style="color:#6b7280">Devrait vous rediriger vers la page de connexion Synology</small>
</td></tr>
<tr><td><b>Redirect URI déclarée</b></td><td><code><?= htmlspecialchars(OIDC_REDIRECT_URI) ?></code><br>
<small style="color:#6b7280">Doit être identique dans DSM → SSO Server → Application</small>
</td></tr>
</table>

<div class="warn">
    ⚠️ <strong>Supprimez ce fichier après diagnostic</strong> —
    <code>rm /volume1/web/sso/debug.php</code>
</div>
</body>
</html>
