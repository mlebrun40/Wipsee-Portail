<?php
// ============================================================
//  Sécurité — Journal des connexions + blocage d'IP
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/dsm_api.php';

// ── Auth admin ────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL);
    exit;
}
$me = $_SESSION['user'];
$adminGroups = defined('ADMIN_GROUPS') ? ADMIN_GROUPS : ['administrators', 'admin'];
$isAdmin = false;
foreach ($adminGroups as $g) {
    if (in_array($g, $me['groups'] ?? [], true)) { $isAdmin = true; break; }
}
if (!$isAdmin) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>403</title></head>
    <body style="font-family:sans-serif;text-align:center;padding:4rem">
    <h1 style="color:#dc2626">403 — Accès refusé</h1><p><a href="/">Retour au portail</a></p></body></html>';
    exit;
}

$dsmEnabled = defined('DSM_PASS') && DSM_PASS !== '';

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['sec_csrf'])) $_SESSION['sec_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['sec_csrf'];
$flash = ''; $flashType = 'success';

// ── POST : bloquer / débloquer une IP ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $flash = 'Token de sécurité invalide.'; $flashType = 'error';
    } elseif (!$dsmEnabled) {
        $flash = 'DSM_PASS non configuré.'; $flashType = 'error';
    } else {
        $action = $_POST['action'] ?? '';
        $ip     = trim($_POST['ip'] ?? '');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $flash = 'Adresse IP invalide.'; $flashType = 'error';
        } else {
            try {
                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                if ($action === 'block') {
                    $ok = $dsm->blockIp($ip);
                    $flash = $ok ? "IP $ip bloquée." : "Échec du blocage de $ip (API DSM).";
                    $flashType = $ok ? 'success' : 'error';
                } elseif ($action === 'unblock') {
                    $ok = $dsm->unblockIp($ip);
                    $flash = $ok ? "IP $ip débloquée." : "Échec du déblocage de $ip (API DSM).";
                    $flashType = $ok ? 'success' : 'error';
                }
                $dsm->logout();
            } catch (RuntimeException $e) {
                $flash = $e->getMessage(); $flashType = 'error';
            }
        }
    }
    $_SESSION['sec_flash'] = [$flash, $flashType];
    header('Location: security.php'); exit;
}
if (!empty($_SESSION['sec_flash'])) {
    [$flash, $flashType] = $_SESSION['sec_flash'];
    unset($_SESSION['sec_flash']);
}

// ── Journal des connexions portail ────────────────────────────
$logFile = dirname(__DIR__) . '/data/login_log.json';
$log = is_file($logFile) ? (json_decode(file_get_contents($logFile), true) ?: []) : [];
$log = array_reverse($log); // plus récent en premier
$logShown = array_slice($log, 0, 100);

// ── IP bloquées (DSM AutoBlock) ───────────────────────────────
$blocked = []; $dsmError = '';
if ($dsmEnabled) {
    try {
        $dsm = new SynologyDsmApi(DSM_URL);
        $dsm->login(DSM_USER, DSM_PASS);
        $blocked = $dsm->getBlockedIps();
        $dsm->logout();
    } catch (RuntimeException $e) { $dsmError = $e->getMessage(); }
} else {
    $dsmError = 'DSM_PASS non configuré dans config.php.';
}

function sec_ua_short(string $ua): string {
    if (stripos($ua, 'edg') !== false)     return 'Edge';
    if (stripos($ua, 'chrome') !== false)  return 'Chrome';
    if (stripos($ua, 'firefox') !== false) return 'Firefox';
    if (stripos($ua, 'safari') !== false)  return 'Safari';
    return $ua ? mb_substr($ua, 0, 24) : '—';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sécurité — <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:#0042AD; --blue-deep:#00297A; --gold:#F0C130;
            --white:#fff; --bg:#F4F6FB; --text:#0D1B3E; --text-mid:#3A4D72;
            --text-light:#7A90BB; --border:rgba(0,66,173,.12);
            --shadow:0 4px 16px rgba(0,41,122,.1); --radius:14px;
            --green:#16a34a; --red:#dc2626; --tr:.2s ease;
        }
        *,*::before,*::after { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:'Figtree',sans-serif; background:var(--bg); color:var(--text); min-height:100vh; }

        .topbar { background:var(--blue-deep); padding:0 clamp(1.5rem,4vw,2.5rem); display:flex; align-items:center; justify-content:space-between; height:60px; gap:1rem; }
        .topbar-left { display:flex; align-items:center; gap:1.5rem; }
        .topbar-brand { display:flex; align-items:center; gap:.75rem; }
        .topbar-brand h1 { font-family:'Playfair Display',serif; font-size:1.125rem; font-weight:700; color:#fff; }
        .topbar-badge { background:rgba(240,193,48,.25); border:1px solid rgba(240,193,48,.5); color:#F0C130; font-size:.7rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; padding:.2rem .55rem; border-radius:999px; }
        .topbar-nav { display:flex; gap:.25rem; }
        .topbar-nav a { padding:.45rem 1rem; font-size:.8125rem; font-weight:600; color:rgba(255,255,255,.6); text-decoration:none; border-radius:8px; transition:all var(--tr); }
        .topbar-nav a:hover { color:#fff; background:rgba(255,255,255,.1); }
        .topbar-nav a.active { color:#fff; background:rgba(255,255,255,.15); }
        .btn-back { display:flex; align-items:center; gap:.4rem; color:rgba(255,255,255,.6); text-decoration:none; font-size:.8125rem; font-weight:500; }
        .btn-back:hover { color:#fff; }

        .page { max-width:1100px; margin:0 auto; padding:2rem clamp(1rem,3vw,2rem) 4rem; }
        .page-title { font-family:'Playfair Display',serif; font-size:1.75rem; font-weight:700; margin-bottom:.25rem; }
        .page-sub { font-size:.875rem; color:var(--text-light); margin-bottom:1.75rem; }

        .flash { display:flex; align-items:center; gap:.6rem; padding:.875rem 1.25rem; border-radius:10px; margin-bottom:1.5rem; font-size:.875rem; font-weight:500; }
        .flash.success { background:#f0fdf4; color:var(--green); border:1px solid #bbf7d0; }
        .flash.error   { background:#fef2f2; color:var(--red);   border:1px solid #fecaca; }

        .grid2 { display:grid; grid-template-columns:1.4fr 1fr; gap:1.5rem; align-items:start; }
        @media (max-width:880px){ .grid2 { grid-template-columns:1fr; } }

        .card { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow); overflow:hidden; }
        .card-header { padding:.875rem 1.25rem; border-bottom:1px solid var(--border); display:flex; align-items:center; gap:.5rem; font-weight:700; font-size:.85rem; }
        .card-header svg { color:var(--blue); }
        .card-header .count { margin-left:auto; background:rgba(0,66,173,.1); color:var(--blue); font-size:.7rem; font-weight:700; padding:.1rem .5rem; border-radius:999px; }

        table { width:100%; border-collapse:collapse; }
        thead th { background:var(--bg); padding:.55rem 1rem; text-align:left; font-size:.68rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--text-light); border-bottom:1px solid var(--border); }
        tbody td { padding:.6rem 1rem; font-size:.82rem; border-bottom:1px solid var(--border); }
        tbody tr:last-child td { border-bottom:none; }
        tbody tr:hover { background:#fafbff; }
        .mono { font-family:monospace; }
        .empty { padding:2.5rem; text-align:center; color:var(--text-light); font-size:.875rem; }

        .btn { display:inline-flex; align-items:center; gap:.4rem; padding:.5rem 1rem; border-radius:8px; font-family:'Figtree',sans-serif; font-size:.8rem; font-weight:600; cursor:pointer; border:none; text-decoration:none; transition:all var(--tr); }
        .btn-primary { background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; }
        .btn-danger { background:#fef2f2; color:var(--red); border:1px solid #fecaca; }
        .btn-danger:hover { background:#fee2e2; }
        .btn-ghost { background:var(--white); color:var(--text-mid); border:1px solid var(--border); }
        .btn-ghost:hover { background:var(--bg); }
        .btn-sm { padding:.3rem .65rem; font-size:.72rem; }

        .form-input { padding:.55rem .8rem; border:1px solid var(--border); border-radius:8px; font-family:'Figtree',sans-serif; font-size:.85rem; outline:none; width:100%; }
        .form-input:focus { border-color:var(--blue); box-shadow:0 0 0 3px rgba(0,66,173,.1); }
        .warn { background:#fffbeb; border:1px solid #fde68a; border-radius:10px; padding:1rem 1.25rem; margin-bottom:1.25rem; font-size:.85rem; color:#92400E; }
    </style>
</head>
<body>

<div class="topbar">
    <div class="topbar-left">
        <div class="topbar-brand"><h1>Portail Admin</h1><span class="topbar-badge">Wipsee</span></div>
        <nav class="topbar-nav">
            <a href="links.php">Liens</a>
            <a href="users.php">Utilisateurs</a>
            <a href="system.php">Supervision</a>
            <a href="security.php" class="active">Sécurité</a>
        </nav>
    </div>
    <a href="/" class="btn-back">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
        Retour au portail
    </a>
</div>

<div class="page">
    <h2 class="page-title">Sécurité</h2>
    <p class="page-sub">Journal des connexions au portail et gestion des adresses IP bloquées.</p>

    <?php if ($flash): ?>
    <div class="flash <?= $flashType ?>"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>

    <div class="grid2">

        <!-- Journal des connexions -->
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                Connexions au portail
                <span class="count"><?= count($log) ?></span>
            </div>
            <?php if (empty($logShown)): ?>
            <div class="empty">Aucune connexion enregistrée pour l'instant.</div>
            <?php else: ?>
            <table>
                <thead><tr><th>Date</th><th>Utilisateur</th><th>IP</th><th>Navigateur</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($logShown as $e): ?>
                <tr>
                    <td style="white-space:nowrap;color:var(--text-light)"><?= date('d/m H\hi', $e['ts'] ?? 0) ?></td>
                    <td style="font-weight:600"><?= htmlspecialchars($e['name'] ?: ($e['user'] ?? '—')) ?></td>
                    <td class="mono"><?= htmlspecialchars($e['ip'] ?? '—') ?></td>
                    <td style="color:var(--text-light)"><?= htmlspecialchars(sec_ua_short($e['ua'] ?? '')) ?></td>
                    <td>
                        <?php if (!empty($e['ip']) && filter_var($e['ip'], FILTER_VALIDATE_IP)): ?>
                        <form method="POST" style="display:inline" onsubmit="return confirm('Bloquer l\'IP <?= htmlspecialchars($e['ip']) ?> ?')">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                            <input type="hidden" name="action" value="block">
                            <input type="hidden" name="ip" value="<?= htmlspecialchars($e['ip']) ?>">
                            <button type="submit" class="btn btn-danger btn-sm" title="Bloquer cette IP">Bloquer</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <!-- IP bloquées -->
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
                IP bloquées
                <span class="count"><?= count($blocked) ?></span>
            </div>
            <div style="padding:1rem 1.25rem;border-bottom:1px solid var(--border)">
                <form method="POST" style="display:flex;gap:.5rem">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="block">
                    <input class="form-input" type="text" name="ip" placeholder="Bloquer une IP (ex : 203.0.113.5)" required>
                    <button type="submit" class="btn btn-primary btn-sm" style="white-space:nowrap">Bloquer</button>
                </form>
            </div>
            <?php if ($dsmError): ?>
            <div class="empty"><?= htmlspecialchars($dsmError) ?></div>
            <?php elseif (empty($blocked)): ?>
            <div class="empty">Aucune IP bloquée.</div>
            <?php else: ?>
            <table>
                <thead><tr><th>IP</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($blocked as $b):
                    $bip = is_array($b) ? ($b['ip'] ?? '') : (string)$b;
                    if (!$bip) continue;
                ?>
                <tr>
                    <td class="mono"><?= htmlspecialchars($bip) ?></td>
                    <td style="text-align:right">
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                            <input type="hidden" name="action" value="unblock">
                            <input type="hidden" name="ip" value="<?= htmlspecialchars($bip) ?>">
                            <button type="submit" class="btn btn-ghost btn-sm">Débloquer</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

    </div>
</div>
</body>
</html>
