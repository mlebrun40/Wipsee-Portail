<?php
// ============================================================
//  Visionneuse de scans — Maison de l'Europe Wipsee 40
//  Accès SSO requis
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';

// ── Auth SSO ──────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/scans/'));
    exit;
}
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy();
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/scans/'));
    exit;
}

$user     = $_SESSION['user'];
$username = $user['username'] ?? '';

// ── Type de scan : public (partagé) ou confidentiel (perso) ───
$type = ($_GET['type'] ?? 'public') === 'confidentiel' ? 'confidentiel' : 'public';

if ($type === 'confidentiel') {
    // Dossier SCAN personnel dans le home de l'utilisateur — verrouillé sur sa session
    $base    = defined('SCAN_HOME_BASE')   ? SCAN_HOME_BASE   : '/volume1/homes';
    $sub     = defined('SCAN_HOME_SUBDIR') ? SCAN_HOME_SUBDIR : 'SCAN';
    $scanDir = $base . '/' . $username . '/' . $sub;
} else {
    $scanDir = defined('SCAN_PUBLIC_DIR') ? SCAN_PUBLIC_DIR
             : (defined('SCAN_DIR') ? SCAN_DIR : '/volume1/SCAN/SCAN');
}

// ── Limite d'affichage ────────────────────────────────────────
$validLimits = [10, 25, 50, 100, 0]; // 0 = tous
$limit = (int)($_GET['limit'] ?? 10);
if (!in_array($limit, $validLimits, true)) $limit = 10;
$showAll = ($limit === 0);

// ── Extensions autorisées ─────────────────────────────────────
$allowedExt = ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff'];

// ── Création auto du dossier SCAN confidentiel si absent ──────
// Si le home de l'utilisateur existe mais pas son sous-dossier SCAN,
// on le crée automatiquement (le process web doit avoir le droit d'écrire).
$dirCreated = false;
if ($type === 'confidentiel' && !is_dir($scanDir)) {
    $homeDir = dirname($scanDir); // /volume1/homes/{username}
    if (is_dir($homeDir) && is_writable($homeDir)) {
        if (@mkdir($scanDir, 0700, true)) {
            $dirCreated = true;
        }
    }
}

// ── Lecture du dossier ────────────────────────────────────────
$files     = [];
$dirOk     = is_dir($scanDir) && is_readable($scanDir);

if ($dirOk) {
    foreach (scandir($scanDir) as $item) {
        if ($item[0] === '.') continue;
        $path = $scanDir . '/' . $item;
        if (!is_file($path)) continue;
        $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) continue;
        $files[] = [
            'name'  => $item,
            'size'  => filesize($path),
            'mtime' => filemtime($path),
            'ext'   => $ext,
        ];
    }
}

// ── Tri : plus récent en premier ─────────────────────────────
usort($files, fn($a, $b) => $b['mtime'] - $a['mtime']);
$totalFiles   = count($files);
$displayed    = $showAll ? $files : array_slice($files, 0, $limit);
$displayCount = count($displayed);

// ── Groupement par jour ───────────────────────────────────────
$grouped = [];
foreach ($displayed as $f) {
    $grouped[date('Y-m-d', $f['mtime'])][] = $f;
}

// ── Helpers ───────────────────────────────────────────────────
function fmt_size(int $b): string {
    if ($b < 1024)       return $b . ' o';
    if ($b < 1_048_576)  return round($b / 1024, 1) . ' Ko';
    return round($b / 1_048_576, 1) . ' Mo';
}

function fmt_day(string $ymd): string {
    $today     = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    if ($ymd === $today)     return 'Aujourd\'hui';
    if ($ymd === $yesterday) return 'Hier';
    $ts = strtotime($ymd);
    $jours = ['Dimanche','Lundi','Mardi','Mercredi','Jeudi','Vendredi','Samedi'];
    $mois  = ['','janvier','février','mars','avril','mai','juin',
               'juillet','août','septembre','octobre','novembre','décembre'];
    return $jours[date('w', $ts)] . ' ' . date('j', $ts) . ' ' . $mois[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function ext_icon(string $ext): string {
    if ($ext === 'pdf') {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" style="color:#DC2626">
            <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/>
            <polyline points="14 2 14 8 20 8"/>
            <line x1="9" y1="15" x2="15" y2="15"/>
        </svg>';
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" style="color:#0042AD">
        <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
        <circle cx="8.5" cy="8.5" r="1.5"/>
        <polyline points="21 15 16 10 5 21"/>
    </svg>';
}

function initials_scan(array $u): string {
    return strtoupper(($u['firstname'][0] ?? '') . ($u['lastname'][0] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scans — <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,700;1,400&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:       #0042AD;
            --blue-deep:  #00297A;
            --blue-light: #1a5fc8;
            --gold:       #F0C130;
            --gold-bg:    rgba(240,193,48,.08);
            --gold-border:rgba(240,193,48,.35);
            --white:      #FFFFFF;
            --bg:         #F4F6FB;
            --text:       #0D1B3E;
            --text-mid:   #3A4D72;
            --text-light: #7A90BB;
            --border:     rgba(0,66,173,.12);
            --shadow-sm:  0 2px 8px rgba(0,41,122,.08);
            --shadow-md:  0 8px 32px rgba(0,41,122,.14);
            --radius:     14px;
            --radius-sm:  10px;
            --tr:         0.22s cubic-bezier(0.4,0,0.2,1);
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; }
        body {
            font-family: 'Figtree', sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
        }
        body::before {
            content: '';
            position: fixed;
            inset: 0;
            background: radial-gradient(ellipse 80% 60% at 50% -10%, rgba(0,66,173,.07) 0%, transparent 70%);
            pointer-events: none;
            z-index: 0;
        }

        /* ── Header ─────────────────────────────────────────── */
        .header {
            position: sticky; top: 0; z-index: 100;
            background: rgba(255,255,255,.9);
            backdrop-filter: blur(20px) saturate(180%);
            border-bottom: 1px solid var(--border);
            padding: 0 clamp(1.5rem,5vw,3rem);
        }
        .header-inner {
            max-width: 1100px; margin: 0 auto; height: 64px;
            display: flex; align-items: center; justify-content: space-between; gap: 1rem;
        }
        .header-left { display: flex; align-items: center; gap: 1rem; }
        .header-logo img { height: 38px; width: auto; display: block; }
        .breadcrumb {
            display: flex; align-items: center; gap: .5rem;
            font-size: .8125rem; color: var(--text-light);
        }
        .breadcrumb a { color: var(--blue); text-decoration: none; font-weight: 500; }
        .breadcrumb a:hover { text-decoration: underline; }
        .breadcrumb-sep { color: var(--border); }
        .breadcrumb-current { color: var(--text-mid); font-weight: 600; }

        .header-right { display: flex; align-items: center; gap: .875rem; }
        .user-chip {
            display: flex; align-items: center; gap: .5rem;
            background: var(--white); border: 1px solid var(--border);
            border-radius: 999px; padding: .3rem .875rem .3rem .3rem;
            box-shadow: var(--shadow-sm);
        }
        .user-avatar {
            width: 30px; height: 30px; border-radius: 50%;
            background: linear-gradient(135deg, var(--blue), var(--blue-deep));
            color: #fff; font-weight: 700; font-size: .7rem;
            display: flex; align-items: center; justify-content: center; flex-shrink: 0;
        }
        .user-name { font-size: .8125rem; font-weight: 500; white-space: nowrap; }
        .btn-logout {
            display: flex; align-items: center; gap: .35rem;
            padding: .45rem .875rem; background: transparent;
            border: 1px solid var(--border); border-radius: 999px;
            font-family: 'Figtree', sans-serif; font-size: .8rem; font-weight: 500;
            color: var(--text-mid); cursor: pointer; text-decoration: none;
            transition: all var(--tr);
        }
        .btn-logout:hover { background:#FEF2F2; border-color:#FCA5A5; color:#DC2626; }

        /* ── Page ───────────────────────────────────────────── */
        .main {
            position: relative; z-index: 1;
            max-width: 1100px; margin: 0 auto;
            padding: 2.5rem clamp(1.5rem,5vw,3rem) 4rem;
        }

        /* ── Hero ───────────────────────────────────────────── */
        .hero {
            display: flex; align-items: flex-end; justify-content: space-between;
            flex-wrap: wrap; gap: 1.5rem; margin-bottom: 2rem;
        }
        .hero-eyebrow {
            font-size: .75rem; font-weight: 700; letter-spacing: .12em;
            text-transform: uppercase; color: var(--blue); margin-bottom: .5rem;
        }
        .hero-title {
            font-family: 'Playfair Display', serif;
            font-size: clamp(1.75rem,3.5vw,2.5rem);
            font-weight: 700; line-height: 1.1; color: var(--text);
        }
        .hero-sub { font-size: .9rem; color: var(--text-mid); margin-top: .5rem; }

        /* ── Stats strip ─────────────────────────────────────── */
        .stats-strip {
            display: flex; flex-wrap: wrap; gap: .75rem; margin-bottom: 1.75rem;
        }
        .stat-pill {
            display: flex; align-items: center; gap: .5rem;
            background: var(--white); border: 1px solid var(--border);
            border-radius: 999px; padding: .45rem 1rem;
            font-size: .8125rem; color: var(--text-mid); box-shadow: var(--shadow-sm);
        }
        .stat-pill .dot {
            width: 7px; height: 7px; border-radius: 50%;
            background: var(--blue); flex-shrink: 0;
        }
        .stat-pill .dot.green { background: #22C55E; }

        /* ── Limit bar ───────────────────────────────────────── */
        .limit-bar {
            display: flex; align-items: center; flex-wrap: wrap; gap: 1rem;
            margin-bottom: 1.5rem;
            background: var(--white); border: 1px solid var(--border);
            border-radius: var(--radius-sm); padding: .875rem 1.25rem;
            box-shadow: var(--shadow-sm);
        }
        .limit-label {
            font-size: .8125rem; font-weight: 600; color: var(--text-mid);
            white-space: nowrap;
        }
        .limit-btns { display: flex; gap: .375rem; flex-wrap: wrap; }
        .limit-btn {
            padding: .35rem .875rem; border-radius: 8px; cursor: pointer;
            font-family: 'Figtree', sans-serif; font-size: .8125rem; font-weight: 600;
            text-decoration: none; transition: all var(--tr);
            background: var(--bg); border: 1px solid var(--border); color: var(--text-mid);
        }
        .limit-btn:hover { background: #EEF2FF; border-color: var(--blue); color: var(--blue); }
        .limit-btn.active {
            background: var(--blue); border-color: var(--blue); color: #fff;
            box-shadow: 0 2px 8px rgba(0,66,173,.3);
        }
        .limit-btn.danger { border-color: #FCA5A5; color: #DC2626; background: #FEF2F2; }
        .limit-btn.danger:hover,
        .limit-btn.danger.active { background: #DC2626; border-color: #DC2626; color: #fff; }

        /* ── Warning ─────────────────────────────────────────── */
        .warning-bar {
            display: flex; align-items: flex-start; gap: .875rem;
            background: #FFFBEB; border: 1px solid #FDE68A;
            border-radius: var(--radius-sm); padding: 1rem 1.25rem;
            margin-bottom: 1.5rem; font-size: .875rem; color: #92400E;
            animation: fadeIn .3s ease both;
        }
        .warning-bar svg { flex-shrink: 0; margin-top: .1rem; }
        @keyframes fadeIn { from { opacity:0; transform:translateY(-6px); } to { opacity:1; transform:none; } }

        /* ── Error / empty ───────────────────────────────────── */
        .state-card {
            background: var(--white); border: 1px solid var(--border);
            border-radius: var(--radius); padding: 3.5rem 2rem;
            text-align: center; box-shadow: var(--shadow-sm);
        }
        .state-card h2 { font-size: 1.1rem; font-weight: 600; margin: 1rem 0 .5rem; color: var(--text); }
        .state-card p  { font-size: .875rem; color: var(--text-light); }

        /* ── Groupe de jours ─────────────────────────────────── */
        .day-group { margin-bottom: 2.5rem; animation: fadeUp .35s ease both; }
        @keyframes fadeUp { from { opacity:0; transform:translateY(14px); } to { opacity:1; transform:none; } }

        .day-header {
            display: flex; align-items: center; gap: .875rem; margin-bottom: 1rem;
        }
        .day-label {
            font-size: .9375rem; font-weight: 700; color: var(--text);
        }
        .day-count {
            font-size: .75rem; font-weight: 700; letter-spacing: .05em;
            background: var(--gold-bg); border: 1px solid var(--gold-border);
            color: #7A5A00; padding: .15rem .6rem; border-radius: 999px;
        }
        .day-line { flex: 1; height: 1px; background: var(--border); }

        /* ── Scan list ───────────────────────────────────────── */
        .scan-list { display: flex; flex-direction: column; gap: .625rem; }

        .scan-item {
            display: flex; align-items: center; gap: 1rem;
            background: var(--white); border: 1px solid var(--border);
            border-radius: var(--radius-sm); padding: .875rem 1.25rem;
            box-shadow: var(--shadow-sm); transition: all var(--tr);
        }
        .scan-item:hover {
            border-color: rgba(0,66,173,.25);
            box-shadow: var(--shadow-md); transform: translateY(-1px);
        }

        .scan-icon { flex-shrink: 0; width: 44px; text-align: center; }

        .scan-info { flex: 1; min-width: 0; }
        .scan-name {
            font-size: .9375rem; font-weight: 600; color: var(--text);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .scan-meta {
            display: flex; flex-wrap: wrap; gap: .5rem .875rem;
            margin-top: .2rem; font-size: .78rem; color: var(--text-light);
        }
        .scan-meta span { display: flex; align-items: center; gap: .3rem; }

        .btn-download {
            display: flex; align-items: center; gap: .45rem; flex-shrink: 0;
            padding: .55rem 1.1rem; background: var(--bg);
            border: 1px solid var(--border); border-radius: 8px;
            font-family: 'Figtree', sans-serif; font-size: .8125rem; font-weight: 600;
            color: var(--text-mid); text-decoration: none; cursor: pointer;
            transition: all var(--tr);
        }
        .btn-download:hover {
            background: var(--blue); border-color: var(--blue); color: #fff;
            box-shadow: 0 3px 10px rgba(0,66,173,.3);
        }

        /* ── Footer ─────────────────────────────────────────── */
        .footer {
            position: relative; z-index: 1;
            border-top: 1px solid var(--border);
            padding: 1.25rem clamp(1.5rem,5vw,3rem);
            display: flex; align-items: center; justify-content: space-between;
            flex-wrap: wrap; gap: 1rem;
        }
        .footer-copy { font-size: .75rem; color: var(--text-light); }
        .footer-version {
            font-size: .6875rem; color: var(--text-light);
            background: var(--bg); border: 1px solid var(--border);
            border-radius: 999px; padding: .2rem .6rem;
        }

        /* ── Responsive ──────────────────────────────────────── */
        @media (max-width: 600px) {
            .scan-item { flex-wrap: wrap; }
            .btn-download { width: 100%; justify-content: center; }
            .breadcrumb { display: none; }
        }
    </style>
</head>
<body>

<!-- ── HEADER ─────────────────────────────────────────────── -->
<header class="header">
    <div class="header-inner">
        <div class="header-left">
            <a href="/" style="display:block">
                <img src="<?= htmlspecialchars(APP_LOGO) ?>" alt="<?= htmlspecialchars(APP_NAME) ?>"
                     style="height:38px;width:auto" onerror="this.style.display='none'">
            </a>
            <nav class="breadcrumb" aria-label="Fil d'Ariane">
                <a href="/">Portail</a>
                <span class="breadcrumb-sep">›</span>
                <span class="breadcrumb-current">Scans <?= $type === 'confidentiel' ? 'confidentiels' : 'publics' ?></span>
            </nav>
        </div>

        <div class="header-right">
            <a href="/profile/" class="user-chip" style="text-decoration:none;color:inherit" title="Mon profil">
                <div class="user-avatar"><?= htmlspecialchars(initials_scan($user)) ?></div>
                <span class="user-name"><?= htmlspecialchars($user['firstname'] . ' ' . $user['lastname']) ?></span>
            </a>
            <a href="/?logout=1" class="btn-logout">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/>
                    <polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
                </svg>
                Déconnexion
            </a>
        </div>
    </div>
</header>

<!-- ── CONTENU ───────────────────────────────────────────── -->
<main class="main">

    <!-- Hero -->
    <div class="hero">
        <div>
            <p class="hero-eyebrow"><?= $type === 'confidentiel' ? 'Espace personnel' : 'Documents partagés' ?></p>
            <h1 class="hero-title">
                <?= $type === 'confidentiel' ? 'Scans confidentiels' : 'Scans publics' ?>
            </h1>
            <p class="hero-sub">
                <?php if ($type === 'confidentiel'): ?>
                    Vos documents scannés personnels — visibles uniquement par vous.
                <?php elseif ($dirOk): ?>
                    <?= $totalFiles ?> fichier<?= $totalFiles > 1 ? 's' : '' ?> partagé<?= $totalFiles > 1 ? 's' : '' ?> avec l'équipe
                <?php else: ?>
                    Dossier de numérisation partagé
                <?php endif; ?>
            </p>
        </div>
    </div>

    <!-- Bascule public / confidentiel -->
    <div style="display:inline-flex;gap:.25rem;background:var(--white);border:1px solid var(--border);border-radius:999px;padding:.3rem;margin-bottom:1.75rem;box-shadow:var(--shadow-sm)">
        <a href="?type=public" style="display:flex;align-items:center;gap:.4rem;padding:.5rem 1.1rem;border-radius:999px;font-size:.8125rem;font-weight:600;text-decoration:none;transition:all var(--tr);<?= $type === 'public' ? 'background:var(--blue);color:#fff;box-shadow:0 2px 8px rgba(0,66,173,.3)' : 'color:var(--text-mid)' ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg>
            Publics
        </a>
        <a href="?type=confidentiel" style="display:flex;align-items:center;gap:.4rem;padding:.5rem 1.1rem;border-radius:999px;font-size:.8125rem;font-weight:600;text-decoration:none;transition:all var(--tr);<?= $type === 'confidentiel' ? 'background:var(--blue);color:#fff;box-shadow:0 2px 8px rgba(0,66,173,.3)' : 'color:var(--text-mid)' ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
            Confidentiels
        </a>
    </div>

    <?php if (!$dirOk): ?>
    <!-- Dossier inaccessible -->
    <div class="state-card">
        <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" style="color:var(--text-light)">
            <path d="M22 19a2 2 0 01-2 2H4a2 2 0 01-2-2V5a2 2 0 012-2h5l2 3h9a2 2 0 012 2z"/>
            <line x1="12" y1="11" x2="12" y2="17"/>
            <line x1="12" y1="8" x2="12.01" y2="8"/>
        </svg>
        <h2>Dossier inaccessible</h2>
        <?php if ($type === 'confidentiel'): ?>
        <p>Votre dossier personnel <code>SCAN</code> n'existe pas encore ou n'est pas lisible.<br>
           Créez un dossier <strong>SCAN</strong> à la racine de votre répertoire personnel sur le NAS.</p>
        <?php else: ?>
        <p>Le dossier <code><?= htmlspecialchars($scanDir) ?></code> est introuvable ou non lisible.<br>
           Vérifiez les permissions du dossier SCAN sur le NAS.</p>
        <?php endif; ?>
    </div>

    <?php elseif ($totalFiles === 0): ?>
    <!-- Vide -->
    <div class="state-card">
        <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" style="color:var(--text-light)">
            <polyline points="6 9 6 2 18 2 18 9"/>
            <path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/>
            <rect x="6" y="14" width="12" height="8"/>
        </svg>
        <h2>Aucun scan trouvé</h2>
        <?php if ($type === 'confidentiel' && $dirCreated): ?>
        <p>Votre dossier personnel <strong>SCAN</strong> vient d'être créé.<br>
           Numérisez un document vers ce dossier et il apparaîtra ici.</p>
        <?php elseif ($type === 'confidentiel'): ?>
        <p>Votre dossier personnel <strong>SCAN</strong> est vide.<br>
           Les documents que vous y déposez restent strictement privés.</p>
        <?php else: ?>
        <p>Le dossier est vide. Les fichiers apparaîtront ici après numérisation.</p>
        <?php endif; ?>
    </div>

    <?php else: ?>

    <!-- Stats -->
    <div class="stats-strip">
        <div class="stat-pill">
            <span class="dot green"></span>
            <strong><?= $totalFiles ?></strong>&nbsp;scan<?= $totalFiles > 1 ? 's' : '' ?> au total
        </div>
        <?php if (!$showAll && $totalFiles > $limit): ?>
        <div class="stat-pill">
            <span class="dot"></span>
            <?= $displayCount ?> affichés sur <?= $totalFiles ?>
        </div>
        <?php endif; ?>
        <div class="stat-pill">
            <span class="dot" style="background:var(--gold)"></span>
            <?= count($grouped) ?> jour<?= count($grouped) > 1 ? 's' : '' ?> de numérisation
        </div>
    </div>

    <!-- Sélecteur de limite -->
    <div class="limit-bar">
        <span class="limit-label">Afficher :</span>
        <div class="limit-btns">
            <?php
            $limitOptions = [
                10  => '10',
                25  => '25',
                50  => '50',
                100 => '100',
            ];
            foreach ($limitOptions as $val => $lbl):
                $cls = ($limit === $val && !$showAll) ? 'limit-btn active' : 'limit-btn';
            ?>
            <a href="?type=<?= $type ?>&limit=<?= $val ?>" class="<?= $cls ?>"><?= $lbl ?> scans</a>
            <?php endforeach; ?>
            <a href="?type=<?= $type ?>&limit=0" class="limit-btn danger<?= $showAll ? ' active' : '' ?>">
                Tous (<?= $totalFiles ?>)
            </a>
        </div>
    </div>

    <!-- Avertissement "Tous" -->
    <?php if ($showAll): ?>
    <div class="warning-bar">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
            <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
        </svg>
        <div>
            <strong>Affichage de tous les scans — non conseillé.</strong><br>
            Charger <?= $totalFiles ?> fichier<?= $totalFiles > 1 ? 's' : '' ?> peut ralentir le chargement de la page.
            <a href="?type=<?= $type ?>&limit=10" style="color:#92400E;font-weight:600;margin-left:.4rem">Revenir à 10 →</a>
        </div>
    </div>
    <?php endif; ?>

    <!-- Liste groupée par jour -->
    <?php foreach ($grouped as $ymd => $dayFiles): ?>
    <div class="day-group">
        <div class="day-header">
            <h2 class="day-label"><?= htmlspecialchars(fmt_day($ymd)) ?></h2>
            <span class="day-count"><?= count($dayFiles) ?> scan<?= count($dayFiles) > 1 ? 's' : '' ?></span>
            <div class="day-line"></div>
        </div>

        <div class="scan-list">
            <?php foreach ($dayFiles as $f): ?>
            <div class="scan-item">
                <div class="scan-icon">
                    <?= ext_icon($f['ext']) ?>
                </div>

                <div class="scan-info">
                    <div class="scan-name" title="<?= htmlspecialchars($f['name']) ?>">
                        <?= htmlspecialchars($f['name']) ?>
                    </div>
                    <div class="scan-meta">
                        <span>
                            <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                            <?= date('H\hi', $f['mtime']) ?>
                        </span>
                        <span>
                            <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>
                            <?= fmt_size($f['size']) ?>
                        </span>
                        <span style="text-transform:uppercase;font-weight:600;color:var(--blue);font-size:.7rem">
                            <?= htmlspecialchars($f['ext']) ?>
                        </span>
                    </div>
                </div>

                <a href="download.php?type=<?= $type ?>&file=<?= urlencode($f['name']) ?>"
                   class="btn-download" download>
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/>
                        <polyline points="7 10 12 15 17 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Télécharger
                </a>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>

    <!-- Message si limite atteinte -->
    <?php if (!$showAll && $totalFiles > $limit): ?>
    <div style="text-align:center;padding:1.5rem 0;color:var(--text-light);font-size:.875rem">
        <?= ($totalFiles - $displayCount) ?> scan<?= ($totalFiles - $displayCount) > 1 ? 's' : '' ?> non affichés —
        <a href="?type=<?= $type ?>&limit=<?= min($limit * 2, 100) ?>" style="color:var(--blue);font-weight:600">
            afficher <?= min($limit * 2, 100) ?> →
        </a>
        ou
        <a href="?type=<?= $type ?>&limit=0" style="color:#DC2626;font-weight:600">tous</a>
    </div>
    <?php endif; ?>

    <?php endif; ?>

</main>

<!-- ── FOOTER ─────────────────────────────────────────────── -->
<footer class="footer">
    <span class="footer-copy">
        &copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> &mdash; Tous droits réservés
    </span>
    <span class="footer-version">v<?= APP_VERSION ?></span>
</footer>

</body>
</html>
