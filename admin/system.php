<?php
// ============================================================
//  Supervision NAS — Tableau de bord admin
//  CPU / RAM / stockage / connexions / sauvegardes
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

// ── Récupération des données DSM ──────────────────────────────
$sysInfo = $util = $storage = $backups = [];
$conns   = [];
$dsmError = '';

if ($dsmEnabled) {
    try {
        $dsm = new SynologyDsmApi(DSM_URL);
        $dsm->login(DSM_USER, DSM_PASS);
        $sysInfo = $dsm->getSystemInfo();
        $util    = $dsm->getUtilization();
        $storage = $dsm->getStorage();
        $conns   = $dsm->getConnections();
        $backups = $dsm->getBackupTasks();
        $dsm->logout();
    } catch (RuntimeException $e) {
        $dsmError = $e->getMessage();
    }
} else {
    $dsmError = 'DSM_PASS non configuré dans config.php.';
}

// ── Helpers de parsing (champs variables selon version DSM) ───
function pick(array $a, array $keys, $default = null) {
    foreach ($keys as $k) {
        if (isset($a[$k]) && $a[$k] !== '') return $a[$k];
    }
    return $default;
}
function fmt_bytes($b): string {
    $b = (float)$b;
    if ($b <= 0) return '0 o';
    $u = ['o','Ko','Mo','Go','To','Po'];
    $i = (int)floor(log($b, 1024));
    $i = min($i, count($u) - 1);
    return round($b / (1024 ** $i), 1) . ' ' . $u[$i];
}
function fmt_uptime($s): string {
    $s = (int)$s;
    if ($s <= 0) return '—';
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
    $out = [];
    if ($d) $out[] = "$d j";
    if ($h) $out[] = "$h h";
    if (!$d) $out[] = "$m min";
    return implode(' ', $out) ?: '< 1 min';
}

// CPU
$cpuUser   = (float) pick($util['cpu'] ?? [], ['user_load'], 0);
$cpuSys    = (float) pick($util['cpu'] ?? [], ['system_load'], 0);
$cpuTotal  = min(100, round($cpuUser + $cpuSys));

// RAM
$mem        = $util['memory'] ?? [];
$memUsage   = (float) pick($mem, ['real_usage'], 0); // pourcentage
if ($memUsage <= 0) {
    $totalKb = (float) pick($mem, ['memory_size','total'], 0);
    $availKb = (float) pick($mem, ['avail_real'], 0) + (float) pick($mem, ['buffer'], 0) + (float) pick($mem, ['cached'], 0);
    if ($totalKb > 0 && $availKb > 0) $memUsage = round(($totalKb - $availKb) / $totalKb * 100);
}
$memUsage = min(100, max(0, round($memUsage)));

// Système
$model    = pick($sysInfo, ['model','ram_model'], '—');
$fwVer    = pick($sysInfo, ['firmware_ver','firmware','version_string'], '');
$uptime   = fmt_uptime(pick($sysInfo, ['up_time','uptime'], 0));
$temp     = pick($sysInfo, ['sys_temp','temperature'], null);
$tempWarn = (bool) pick($sysInfo, ['temperature_warn'], false);

// Volumes
$volumes = $storage['volumes'] ?? ($storage['data']['volumes'] ?? []);
$disks   = $storage['disks']   ?? [];

// Connexions
if (!is_array($conns)) $conns = [];

function gauge_color($pct) {
    return $pct >= 90 ? '#dc2626' : ($pct >= 70 ? '#d97706' : '#16a34a');
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Supervision NAS — <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:#0042AD; --blue-deep:#00297A; --gold:#F0C130;
            --white:#fff; --bg:#F4F6FB; --text:#0D1B3E; --text-mid:#3A4D72;
            --text-light:#7A90BB; --border:rgba(0,66,173,.12);
            --shadow:0 4px 16px rgba(0,41,122,.1); --radius:14px;
            --green:#16a34a; --red:#dc2626; --orange:#d97706; --tr:.2s ease;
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
        .page-head { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; margin-bottom:1.75rem; }
        .page-title { font-family:'Playfair Display',serif; font-size:1.75rem; font-weight:700; }
        .page-sub { font-size:.875rem; color:var(--text-light); margin-top:.25rem; }
        .btn-refresh { display:inline-flex; align-items:center; gap:.4rem; padding:.55rem 1.1rem; border-radius:8px; background:var(--white); border:1px solid var(--border); color:var(--text-mid); font-family:'Figtree',sans-serif; font-size:.8125rem; font-weight:600; text-decoration:none; transition:all var(--tr); }
        .btn-refresh:hover { border-color:var(--blue); color:var(--blue); }

        .warn { background:#fffbeb; border:1px solid #fde68a; border-radius:10px; padding:1rem 1.25rem; margin-bottom:1.5rem; font-size:.875rem; color:#92400E; }
        .warn code { background:#fef3c7; padding:.1rem .35rem; border-radius:4px; }

        .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(240px,1fr)); gap:1.25rem; margin-bottom:1.25rem; }

        .card { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow); overflow:hidden; }
        .card-header { padding:.875rem 1.25rem; border-bottom:1px solid var(--border); display:flex; align-items:center; gap:.5rem; font-weight:700; font-size:.85rem; color:var(--text); }
        .card-header svg { color:var(--blue); }
        .card-body { padding:1.25rem; }

        /* Jauge circulaire */
        .gauge { display:flex; flex-direction:column; align-items:center; gap:.5rem; }
        .gauge-ring { --pct:0; --col:#16a34a; width:120px; height:120px; border-radius:50%;
            background:conic-gradient(var(--col) calc(var(--pct)*1%), #eef2f8 0);
            display:flex; align-items:center; justify-content:center; }
        .gauge-hole { width:90px; height:90px; border-radius:50%; background:#fff; display:flex; flex-direction:column; align-items:center; justify-content:center; }
        .gauge-val { font-size:1.5rem; font-weight:700; line-height:1; }
        .gauge-lbl { font-size:.7rem; color:var(--text-light); margin-top:.2rem; }

        /* Stat simple */
        .stat-line { display:flex; justify-content:space-between; padding:.55rem 0; border-bottom:1px solid var(--border); font-size:.875rem; }
        .stat-line:last-child { border-bottom:none; }
        .stat-line .lbl { color:var(--text-light); }
        .stat-line .val { font-weight:600; }

        /* Barre de volume */
        .vol { margin-bottom:1.1rem; }
        .vol:last-child { margin-bottom:0; }
        .vol-head { display:flex; justify-content:space-between; font-size:.8125rem; margin-bottom:.4rem; }
        .vol-name { font-weight:600; }
        .vol-bar { height:10px; background:#eef2f8; border-radius:999px; overflow:hidden; }
        .vol-fill { height:100%; border-radius:999px; transition:width .4s; }

        table { width:100%; border-collapse:collapse; }
        thead th { background:var(--bg); padding:.6rem 1rem; text-align:left; font-size:.7rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--text-light); border-bottom:1px solid var(--border); }
        tbody td { padding:.65rem 1rem; font-size:.8375rem; border-bottom:1px solid var(--border); }
        tbody tr:last-child td { border-bottom:none; }
        .empty { padding:2rem; text-align:center; color:var(--text-light); font-size:.875rem; }

        .pill { display:inline-block; font-size:.7rem; font-weight:700; padding:.15rem .55rem; border-radius:999px; }
        .pill-ok { background:#dcfce7; color:#15803d; }
        .pill-err { background:#fee2e2; color:#b91c1c; }
        .pill-warn { background:#fef9c3; color:#854d0e; }

        .section-title { font-size:1rem; font-weight:700; margin:1.75rem 0 1rem; }
    </style>
</head>
<body>

<div class="topbar">
    <div class="topbar-left">
        <div class="topbar-brand"><h1>Portail Admin</h1><span class="topbar-badge">Wipsee</span></div>
        <nav class="topbar-nav">
            <a href="links.php">Liens</a>
            <a href="users.php">Utilisateurs</a>
            <a href="system.php" class="active">Supervision</a>
            <a href="security.php">Sécurité</a>
        </nav>
    </div>
    <a href="/" class="btn-back">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
        Retour au portail
    </a>
</div>

<div class="page">

    <div class="page-head">
        <div>
            <h2 class="page-title">Supervision du NAS</h2>
            <p class="page-sub"><?= htmlspecialchars($model) ?><?= $fwVer ? ' · DSM ' . htmlspecialchars($fwVer) : '' ?> · actualisé à <?= date('H\hi\m\i\ns') ?></p>
        </div>
        <a href="system.php" class="btn-refresh">
            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 11-2.12-9.36L23 10"/></svg>
            Actualiser
        </a>
    </div>

    <?php if ($dsmError): ?>
    <div class="warn"><strong>Données indisponibles.</strong> <?= htmlspecialchars($dsmError) ?></div>
    <?php endif; ?>

    <!-- CPU / RAM / Système -->
    <div class="grid">
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><line x1="9" y1="1" x2="9" y2="4"/><line x1="15" y1="1" x2="15" y2="4"/><line x1="9" y1="20" x2="9" y2="23"/><line x1="15" y1="20" x2="15" y2="23"/><line x1="20" y1="9" x2="23" y2="9"/><line x1="20" y1="14" x2="23" y2="14"/><line x1="1" y1="9" x2="4" y2="9"/><line x1="1" y1="14" x2="4" y2="14"/></svg>
                Processeur
            </div>
            <div class="card-body">
                <div class="gauge">
                    <div class="gauge-ring" style="--pct:<?= $cpuTotal ?>;--col:<?= gauge_color($cpuTotal) ?>">
                        <div class="gauge-hole">
                            <span class="gauge-val"><?= $cpuTotal ?>%</span>
                            <span class="gauge-lbl">charge</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="2" y="7" width="20" height="12" rx="2"/><line x1="6" y1="11" x2="6" y2="15"/><line x1="10" y1="11" x2="10" y2="15"/><line x1="14" y1="11" x2="14" y2="15"/><line x1="18" y1="11" x2="18" y2="15"/></svg>
                Mémoire vive
            </div>
            <div class="card-body">
                <div class="gauge">
                    <div class="gauge-ring" style="--pct:<?= $memUsage ?>;--col:<?= gauge_color($memUsage) ?>">
                        <div class="gauge-hole">
                            <span class="gauge-val"><?= $memUsage ?>%</span>
                            <span class="gauge-lbl">utilisée</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                État du système
            </div>
            <div class="card-body">
                <div class="stat-line"><span class="lbl">Modèle</span><span class="val"><?= htmlspecialchars($model) ?></span></div>
                <div class="stat-line"><span class="lbl">Disponibilité</span><span class="val"><?= $uptime ?></span></div>
                <div class="stat-line">
                    <span class="lbl">Température</span>
                    <span class="val">
                        <?php if ($temp !== null): ?>
                            <?= htmlspecialchars($temp) ?> °C
                            <?php if ($tempWarn): ?><span class="pill pill-err">élevée</span><?php else: ?><span class="pill pill-ok">OK</span><?php endif; ?>
                        <?php else: ?>—<?php endif; ?>
                    </span>
                </div>
            </div>
        </div>
    </div>

    <!-- Stockage -->
    <h3 class="section-title">Stockage</h3>
    <div class="card">
        <div class="card-body">
            <?php if (empty($volumes)): ?>
            <div class="empty">Informations de volume non disponibles via l'API.</div>
            <?php else: foreach ($volumes as $v):
                $vid   = pick($v, ['id','display_name','volume_path','dev_name'], 'Volume');
                $size  = $v['size'] ?? [];
                $total = (float) pick($size, ['total'], pick($v, ['total_size','size_total'], 0));
                $used  = (float) pick($size, ['used'],  pick($v, ['used_size','size_used'], 0));
                $pct   = $total > 0 ? round($used / $total * 100) : 0;
            ?>
            <div class="vol">
                <div class="vol-head">
                    <span class="vol-name"><?= htmlspecialchars($vid) ?></span>
                    <span style="color:var(--text-light)"><?= fmt_bytes($used) ?> / <?= fmt_bytes($total) ?> (<?= $pct ?>%)</span>
                </div>
                <div class="vol-bar"><div class="vol-fill" style="width:<?= $pct ?>%;background:<?= gauge_color($pct) ?>"></div></div>
            </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <!-- Connexions + Sauvegardes -->
    <div class="grid" style="grid-template-columns:1fr 1fr;margin-top:1.75rem">
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/></svg>
                Connexions en cours
            </div>
            <?php if (empty($conns)): ?>
            <div class="empty">Aucune connexion active détectée.</div>
            <?php else: ?>
            <table>
                <thead><tr><th>Utilisateur</th><th>Service</th><th>Depuis</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($conns, 0, 15) as $c): ?>
                <tr>
                    <td style="font-weight:600"><?= htmlspecialchars(pick((array)$c, ['who','user','username'], '—')) ?></td>
                    <td><?= htmlspecialchars(pick((array)$c, ['type','service','descr'], '—')) ?></td>
                    <td style="color:var(--text-light)"><?= htmlspecialchars(pick((array)$c, ['from','ip','ip_addr'], '—')) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 12a9 9 0 11-6.219-8.56"/><polyline points="21 3 21 9 15 9"/></svg>
                Sauvegardes Hyper Backup
            </div>
            <?php if (empty($backups)): ?>
            <div class="empty">Aucune tâche de sauvegarde détectée<br><span style="font-size:.78rem">(Hyper Backup absent ou API non exposée)</span></div>
            <?php else: ?>
            <table>
                <thead><tr><th>Tâche</th><th>Dernier résultat</th></tr></thead>
                <tbody>
                <?php foreach ($backups as $b):
                    $name = pick((array)$b, ['name','task_name'], 'Tâche');
                    $res  = strtolower((string) pick((array)$b, ['last_bkp_result','status','state'], ''));
                    $ok   = in_array($res, ['success','done','finish','normal','backup_done'], true);
                    $cls  = $ok ? 'pill-ok' : ($res === '' ? 'pill-warn' : 'pill-err');
                    $lbl  = $ok ? 'OK' : ($res === '' ? 'inconnu' : 'échec');
                ?>
                <tr>
                    <td style="font-weight:600"><?= htmlspecialchars($name) ?></td>
                    <td><span class="pill <?= $cls ?>"><?= $lbl ?></span></td>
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
