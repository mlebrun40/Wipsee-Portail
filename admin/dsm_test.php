<?php
// ============================================================
//  Diagnostic connectivité DSM API
//  Teste plusieurs URL candidates pour trouver DSM_URL
//  → SUPPRIMER après diagnostic
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';

// Auth admin
if (!isset($_SESSION['user'])) { header('Location: ' . SSO_LOGIN_URL); exit; }
$me = $_SESSION['user'];
$adminGroups = defined('ADMIN_GROUPS') ? ADMIN_GROUPS : ['administrators', 'admin'];
$isAdmin = false;
foreach ($adminGroups as $g) if (in_array($g, $me['groups'] ?? [], true)) { $isAdmin = true; break; }
if (!$isAdmin) { http_response_code(403); die('403 — Accès refusé'); }

header('Content-Type: text/html; charset=utf-8');

// URL candidates à tester
$candidates = [
    'http://127.0.0.1:5000',
    'http://localhost:5000',
    'http://192.168.1.253:5000',
    'https://127.0.0.1:5001',
    'https://localhost:5001',
    'https://192.168.1.253:5001',
];
// URL personnalisée saisie par l'utilisateur (celle de son navigateur)
$customUrl = trim($_GET['url'] ?? '');
if ($customUrl !== '') array_unshift($candidates, $customUrl);
// Inclure l'URL actuellement configurée en tête
if (defined('DSM_URL') && !in_array(DSM_URL, $candidates, true)) {
    array_unshift($candidates, DSM_URL);
}

function test_dsm(string $base): array
{
    $t0  = microtime(true);
    $url = rtrim($base, '/') . '/webapi/auth.cgi';
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'api' => 'SYNO.API.Auth', 'version' => '7', 'method' => 'login',
            'account' => DSM_USER, 'passwd' => DSM_PASS,
            'session' => 'PortailTest', 'format' => 'sid',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ms = round((microtime(true) - $t0) * 1000);

    if ($err) return ['ok' => false, 'msg' => "cURL : $err", 'ms' => $ms, 'http' => $code];
    $j = json_decode($raw, true);
    if (is_array($j) && ($j['success'] ?? false)) {
        return ['ok' => true, 'msg' => 'Login OK ✓ (sid reçu)', 'ms' => $ms, 'http' => $code];
    }
    if (is_array($j)) {
        return ['ok' => false, 'msg' => 'Réponse DSM, erreur code ' . ($j['error']['code'] ?? '?') . ' (auth ?)', 'ms' => $ms, 'http' => $code];
    }
    return ['ok' => false, 'msg' => 'Réponse non-JSON (HTTP ' . $code . ')', 'ms' => $ms, 'http' => $code];
}
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="UTF-8"><title>Diagnostic DSM</title>
<style>
body{font-family:system-ui,sans-serif;max-width:760px;margin:2rem auto;padding:0 1rem;background:#f4f6fb;color:#0D1B3E}
h1{font-size:1.3rem;border-bottom:2px solid #0042AD;padding-bottom:.5rem}
.row{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:1rem 1.25rem;margin:.6rem 0;display:flex;align-items:center;justify-content:space-between;gap:1rem;box-shadow:0 2px 8px rgba(0,0,0,.05)}
.url{font-family:monospace;font-size:.9rem;font-weight:600}
.ok{color:#16a34a;font-weight:700}.ko{color:#dc2626}
.meta{font-size:.78rem;color:#7A90BB;margin-top:.2rem}
.tag{font-size:.7rem;background:#dcfce7;color:#15803d;padding:.15rem .5rem;border-radius:999px;font-weight:700}
.note{background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:1rem 1.25rem;margin-top:1.5rem;font-size:.875rem;color:#92400E}
code{background:#fef3c7;padding:.1rem .35rem;border-radius:4px}
a{color:#0042AD}
</style></head><body>
<h1>Diagnostic connectivité DSM API</h1>
<p style="color:#7A90BB;font-size:.875rem">URL actuellement configurée : <code><?= htmlspecialchars(DSM_URL) ?></code> · compte <code><?= htmlspecialchars(DSM_USER) ?></code></p>

<form method="GET" style="display:flex;gap:.5rem;margin:1rem 0">
    <input type="text" name="url" value="<?= htmlspecialchars($customUrl) ?>"
           placeholder="Colle ici l'adresse EXACTE de DSM dans ton navigateur (ex : https://192.168.1.253:5001)"
           style="flex:1;padding:.6rem .8rem;border:1px solid #cbd5e1;border-radius:8px;font-family:monospace;font-size:.85rem">
    <button type="submit" style="padding:.6rem 1.2rem;background:#0042AD;color:#fff;border:none;border-radius:8px;font-weight:600;cursor:pointer">Tester</button>
</form>

<?php
$winner = null;
foreach ($candidates as $base):
    $r = test_dsm($base);
    if ($r['ok'] && !$winner) $winner = $base;
?>
<div class="row">
    <div>
        <div class="url"><?= htmlspecialchars($base) ?></div>
        <div class="meta"><?= htmlspecialchars($r['msg']) ?> · <?= $r['ms'] ?> ms</div>
    </div>
    <div>
        <?php if ($r['ok']): ?><span class="tag">FONCTIONNE</span>
        <?php else: ?><span class="ko">✗</span><?php endif; ?>
    </div>
</div>
<?php endforeach; ?>

<?php if ($winner): ?>
<div class="note" style="background:#f0fdf4;border-color:#bbf7d0;color:#15803d">
    ✓ <strong>URL recommandée :</strong> <code><?= htmlspecialchars($winner) ?></code><br>
    Mettez à jour dans <code>config.php</code> :<br>
    <code>define('DSM_URL', '<?= htmlspecialchars($winner) ?>');</code>
</div>
<?php else: ?>
<div class="note">
    ⚠️ Aucune URL n'a répondu avec succès.<br>
    • Vérifiez que DSM est accessible et que le compte <code><?= htmlspecialchars(DSM_USER) ?></code> n'a pas la double authentification (2FA) activée.<br>
    • Vérifiez le port de DSM (Panneau de configuration → Réseau → DSM).<br>
    • Si une ligne indique « erreur code 403 », c'est la 2FA — utilisez un compte admin sans 2FA.
</div>
<?php endif; ?>

<p style="margin-top:1.5rem;font-size:.8rem;color:#9ca3af">⚠️ Supprimez ce fichier après diagnostic : <code>admin/dsm_test.php</code></p>
</body></html>
