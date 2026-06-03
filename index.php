<?php
session_start();
require_once __DIR__ . '/config.php';

// ── Actions ──────────────────────────────────────────────────────────────────

// Déconnexion : session locale uniquement
// (Synology SSO n'expose pas d'end_session_endpoint dans son discovery)
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: /');
    exit;
}

// Expiration automatique de session (4 heures)
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy();
    header('Location: ' . SSO_LOGIN_URL);
    exit;
}

// ── État de session ───────────────────────────────────────────────────────────

$isLoggedIn = isset($_SESSION['user']) && is_array($_SESSION['user']);
$user       = $isLoggedIn ? $_SESSION['user'] : null;

// Heure de la journée pour le message d'accueil
$hour = (int) date('G');
if ($hour >= 5  && $hour < 12) { $greeting = 'Bonjour'; }
elseif ($hour >= 12 && $hour < 18) { $greeting = 'Bon après-midi'; }
else { $greeting = 'Bonsoir'; }

// Charger les liens (JSON dynamique si modifié via admin, sinon config)
function load_links(): array {
    $f = __DIR__ . '/data/links.json';
    if (file_exists($f)) {
        $d = json_decode(file_get_contents($f), true);
        if (is_array($d) && !empty($d)) return $d;
    }
    return PORTAL_LINKS;
}

// Vérifier si l'utilisateur est administrateur
function is_admin(?array $u): bool {
    if (!$u) return false;
    $groups = defined('ADMIN_GROUPS') ? ADMIN_GROUPS : ['administrators', 'admin'];
    foreach ($groups as $g) {
        if (in_array($g, $u['groups'] ?? [], true)) return true;
    }
    return false;
}

// Grouper les liens par catégorie
$linksByCategory = [];
foreach (load_links() as $link) {
    $linksByCategory[$link['categorie']][] = $link;
}

// ── Helpers ───────────────────────────────────────────────────────────────────

function icon(string $name): string {
    $icons = [
        'mail'      => '<path d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>',
        'cloud'     => '<path d="M3 15a4 4 0 004 4h9a5 5 0 10-.1-9.999 5.002 5.002 0 10-9.78 2.096A4.001 4.001 0 003 15z"/>',
        'calendar'  => '<path d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>',
        'home'      => '<path d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>',
        'globe'     => '<path d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>',
        'heart'     => '<path d="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z"/>',
        'key'       => '<path d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/>',
        'web'       => '<path d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/>',
        'scan'      => '<polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/>',
        'bell'      => '<path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/>',
        'send'      => '<line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>',
        'instagram' => '<rect x="2" y="2" width="20" height="20" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1112.63 8 4 4 0 0116 11.37z"/><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"/>',
        'users'     => '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/>',
        'shield'    => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'external'  => '<path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
        'lock'      => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/>',
        'user'      => '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'inbox'     => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11L2 12v6a2 2 0 002 2h16a2 2 0 002-2v-6l-3.45-6.89A2 2 0 0016.76 4H7.24a2 2 0 00-1.79 1.11z"/>',
        'upload'    => '<path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
    ];
    $d = $icons[$name] ?? $icons['web'];
    return '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $d . '</svg>';
}

function initials(array $user): string {
    $f = $user['firstname'][0] ?? '';
    $l = $user['lastname'][0]  ?? '';
    return strtoupper($f . $l);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(APP_NAME) ?> — Portail</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,700;1,400;1,700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* ── Variables ──────────────────────────────────────────── */
        :root {
            --blue-deep:  #00297A;
            --blue-mid:   #0042AD;
            --blue-light: #1a5fc8;
            --gold:       #F0C130;
            --gold-light: #FFD95C;
            --white:      #FFFFFF;
            --off-white:  #F4F6FB;
            --text-dark:  #0D1B3E;
            --text-mid:   #3A4D72;
            --text-light: #7A90BB;
            --border:     rgba(0, 66, 173, 0.12);
            --shadow-sm:  0 2px 8px rgba(0, 41, 122, 0.08);
            --shadow-md:  0 8px 32px rgba(0, 41, 122, 0.14);
            --shadow-lg:  0 24px 64px rgba(0, 41, 122, 0.18);
            --radius:     16px;
            --radius-sm:  10px;
            --transition: 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }

        /* ── Reset & base ───────────────────────────────────────── */
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        html { scroll-behavior: smooth; }

        body {
            font-family: 'Figtree', sans-serif;
            background: var(--off-white);
            color: var(--text-dark);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* ── Fond étoilé EU ─────────────────────────────────────── */
        body::before {
            content: '';
            position: fixed;
            inset: 0;
            background:
                radial-gradient(ellipse 80% 60% at 50% -10%, rgba(0, 66, 173, 0.09) 0%, transparent 70%),
                radial-gradient(ellipse 40% 40% at 90% 90%, rgba(240, 193, 48, 0.06) 0%, transparent 60%);
            pointer-events: none;
            z-index: 0;
        }

        /* ── Header ─────────────────────────────────────────────── */
        .header {
            position: sticky;
            top: 0;
            z-index: 100;
            background: rgba(255, 255, 255, 0.88);
            backdrop-filter: blur(20px) saturate(180%);
            border-bottom: 1px solid var(--border);
            padding: 0 clamp(1.5rem, 5vw, 3rem);
        }

        .header-inner {
            max-width: 1280px;
            margin: 0 auto;
            height: 68px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
        }

        .header-logo img {
            height: 44px;
            width: auto;
            display: block;
        }

        .header-right {
            display: flex;
            align-items: center;
            gap: 1rem;
        }

        /* ── Avatar / user chip ─────────────────────────────────── */
        .user-chip {
            display: flex;
            align-items: center;
            gap: 0.625rem;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 0.375rem 1rem 0.375rem 0.375rem;
            cursor: pointer;
            text-decoration: none;
            color: var(--text-dark);
            box-shadow: var(--shadow-sm);
            transition: all var(--transition);
        }

        .user-chip:hover {
            border-color: rgba(0, 66, 173, 0.3);
            box-shadow: var(--shadow-md);
            transform: translateY(-1px);
        }

        .user-avatar {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--blue-mid), var(--blue-deep));
            color: var(--white);
            font-family: 'Figtree', sans-serif;
            font-weight: 600;
            font-size: 0.75rem;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .user-name {
            font-size: 0.875rem;
            font-weight: 500;
            color: var(--text-dark);
            white-space: nowrap;
        }

        .btn-logout {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.5rem 1rem;
            background: transparent;
            border: 1px solid var(--border);
            border-radius: 999px;
            font-family: 'Figtree', sans-serif;
            font-size: 0.8125rem;
            font-weight: 500;
            color: var(--text-mid);
            cursor: pointer;
            text-decoration: none;
            transition: all var(--transition);
        }

        .btn-logout:hover {
            background: #FEF2F2;
            border-color: #FCA5A5;
            color: #DC2626;
        }

        .btn-admin {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.5rem 1rem;
            background: rgba(240, 193, 48, 0.12);
            border: 1px solid rgba(240, 193, 48, 0.5);
            border-radius: 999px;
            font-family: 'Figtree', sans-serif;
            font-size: 0.8125rem;
            font-weight: 600;
            color: #7A5A00;
            cursor: pointer;
            text-decoration: none;
            transition: all var(--transition);
        }

        .btn-admin:hover {
            background: rgba(240, 193, 48, 0.25);
            border-color: var(--gold);
            color: #5C4200;
        }

        /* ── Main layout ────────────────────────────────────────── */
        .main {
            position: relative;
            z-index: 1;
            max-width: 1280px;
            margin: 0 auto;
            padding: clamp(2rem, 5vw, 3.5rem) clamp(1.5rem, 5vw, 3rem);
        }

        /* ── Hero / greeting ────────────────────────────────────── */
        .hero {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 2rem;
            margin-bottom: 3rem;
            flex-wrap: wrap;
        }

        .hero-text {
            flex: 1;
            min-width: 240px;
        }

        .hero-eyebrow {
            font-family: 'Figtree', sans-serif;
            font-size: 0.8125rem;
            font-weight: 600;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: var(--blue-mid);
            margin-bottom: 0.6rem;
        }

        .hero-greeting {
            font-family: 'Playfair Display', serif;
            font-size: clamp(2rem, 4vw, 3.25rem);
            font-weight: 600;
            line-height: 1.1;
            color: var(--text-dark);
        }

        .hero-greeting em {
            font-style: italic;
            color: var(--blue-mid);
        }

        .hero-sub {
            margin-top: 0.75rem;
            font-size: 1rem;
            color: var(--text-mid);
            font-weight: 300;
        }

        /* Bandeau EU stars décoratif */
        .eu-stars {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            flex-shrink: 0;
        }

        .eu-stars span {
            font-size: 1.4rem;
            animation: starPulse 3s ease-in-out infinite;
        }

        .eu-stars span:nth-child(2) { animation-delay: 0.3s; }
        .eu-stars span:nth-child(3) { animation-delay: 0.6s; }
        .eu-stars span:nth-child(4) { animation-delay: 0.9s; }
        .eu-stars span:nth-child(5) { animation-delay: 1.2s; }

        @keyframes starPulse {
            0%, 100% { opacity: 0.5; transform: translateY(0); }
            50% { opacity: 1; transform: translateY(-3px); }
        }

        /* ── Stats / info strip ─────────────────────────────────── */
        .info-strip {
            display: flex;
            gap: 1rem;
            margin-bottom: 2.5rem;
            flex-wrap: wrap;
        }

        .info-pill {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 0.5rem 1rem;
            font-size: 0.8125rem;
            color: var(--text-mid);
            box-shadow: var(--shadow-sm);
        }

        .info-pill .dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #22C55E;
            flex-shrink: 0;
        }

        .info-pill.sso .dot { background: var(--blue-mid); }

        /* ── Section title ──────────────────────────────────────── */
        .section-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1.25rem;
        }

        .section-title {
            font-family: 'Figtree', sans-serif;
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: 0.1em;
            text-transform: uppercase;
            color: var(--text-light);
        }

        .section-line {
            flex: 1;
            height: 1px;
            background: var(--border);
        }

        /* ── Links grid ─────────────────────────────────────────── */
        .category-block {
            margin-bottom: 2.5rem;
        }

        .links-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: 1rem;
        }

        .link-card {
            position: relative;
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 1.375rem 1.5rem;
            text-decoration: none;
            color: var(--text-dark);
            display: flex;
            align-items: flex-start;
            gap: 1rem;
            transition: all var(--transition);
            box-shadow: var(--shadow-sm);
            overflow: hidden;
        }

        .link-card::before {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(135deg, rgba(0, 66, 173, 0.04) 0%, transparent 60%);
            opacity: 0;
            transition: opacity var(--transition);
        }

        .link-card:hover {
            border-color: rgba(0, 66, 173, 0.3);
            box-shadow: var(--shadow-md);
            transform: translateY(-2px);
        }

        .link-card:hover::before { opacity: 1; }

        .link-card:hover .link-icon { background: var(--blue-mid); color: var(--white); }
        .link-card:hover .link-arrow { opacity: 1; transform: translate(2px, -2px); }

        .link-icon {
            width: 44px;
            height: 44px;
            border-radius: var(--radius-sm);
            background: var(--off-white);
            border: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--blue-mid);
            flex-shrink: 0;
            transition: all var(--transition);
        }

        .link-content { flex: 1; min-width: 0; }

        .link-label {
            font-weight: 600;
            font-size: 0.9375rem;
            margin-bottom: 0.25rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .sso-badge {
            font-size: 0.625rem;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            background: rgba(0, 66, 173, 0.1);
            color: var(--blue-mid);
            padding: 0.15rem 0.45rem;
            border-radius: 999px;
        }

        .link-desc {
            font-size: 0.8125rem;
            color: var(--text-light);
            line-height: 1.4;
        }

        .link-arrow {
            color: var(--text-light);
            flex-shrink: 0;
            opacity: 0;
            transition: all var(--transition);
            margin-top: 0.125rem;
        }

        /* ══ Page de connexion — split screen ══════════════════════ */
        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(24px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        @keyframes spin    { to { transform: rotate(360deg); } }
        @keyframes spinRev { to { transform: rotate(-360deg); } }
        @keyframes floaty {
            0%,100% { transform: translateY(0); }
            50%     { transform: translateY(-10px); }
        }

        .login-split {
            display: grid;
            grid-template-columns: 1.1fr 0.9fr;
            min-height: 100vh;
        }

        /* ── Panneau gauche (bleu EU) ──────────────────────────── */
        .login-brand {
            position: relative;
            background:
                radial-gradient(circle at 30% 20%, rgba(240,193,48,0.12), transparent 45%),
                linear-gradient(150deg, #001A4D 0%, var(--blue-deep) 45%, var(--blue-mid) 100%);
            color: #fff;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: clamp(2.5rem, 6vw, 5rem);
            overflow: hidden;
        }

        /* Étoiles flottantes en fond */
        .login-brand::before,
        .login-brand::after {
            content: '';
            position: absolute;
            border-radius: 50%;
            pointer-events: none;
        }
        .login-brand::before {
            width: 420px; height: 420px;
            right: -140px; top: -100px;
            background: radial-gradient(circle, rgba(255,255,255,0.06), transparent 70%);
        }
        .login-brand::after {
            width: 300px; height: 300px;
            left: -120px; bottom: -80px;
            background: radial-gradient(circle, rgba(240,193,48,0.10), transparent 70%);
        }

        .brand-inner { position: relative; z-index: 2; max-width: 460px; }

        .brand-logo {
            background: #fff;
            border-radius: 14px;
            padding: 0.6rem 1rem;
            display: inline-flex;
            margin-bottom: 2.5rem;
            box-shadow: 0 8px 24px rgba(0,0,0,0.2);
        }
        .brand-logo img { height: 40px; width: auto; display: block; }

        .brand-title {
            font-family: 'Playfair Display', serif;
            font-size: clamp(2rem, 3.5vw, 3rem);
            font-weight: 700;
            line-height: 1.1;
            margin-bottom: 1.25rem;
        }
        .brand-title em { font-style: italic; color: var(--gold); }

        .brand-text {
            font-size: 1.0625rem;
            line-height: 1.6;
            color: rgba(255,255,255,0.78);
            font-weight: 300;
            margin-bottom: 2.5rem;
        }

        .brand-features { display: flex; flex-direction: column; gap: 1rem; }
        .brand-feature {
            display: flex;
            align-items: center;
            gap: 0.875rem;
            font-size: 0.9375rem;
            color: rgba(255,255,255,0.9);
        }
        .brand-feature-icon {
            width: 38px; height: 38px;
            border-radius: 10px;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.15);
            display: flex; align-items: center; justify-content: center;
            color: var(--gold);
            flex-shrink: 0;
        }

        /* Cercle d'étoiles EU rotatif */
        .eu-ring {
            position: absolute;
            right: clamp(-120px, -6vw, -60px);
            bottom: clamp(-120px, -6vw, -60px);
            width: 340px; height: 340px;
            z-index: 1;
            animation: spin 90s linear infinite;
            opacity: 0.5;
        }
        .eu-ring span {
            position: absolute;
            top: 50%; left: 50%;
            color: var(--gold);
            font-size: 1.5rem;
            animation: spinRev 90s linear infinite;
        }

        /* ── Panneau droit (formulaire) ────────────────────────── */
        .login-panel {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(2rem, 5vw, 4rem);
            background: var(--white);
        }

        .login-box {
            width: 100%;
            max-width: 380px;
            animation: fadeUp 0.6s cubic-bezier(0.4,0,0.2,1) both;
        }

        .login-box-logo {
            display: none; /* visible seulement en mobile */
            justify-content: center;
            margin-bottom: 2rem;
        }
        .login-box-logo img { height: 46px; }

        .login-eyebrow {
            font-size: 0.75rem;
            font-weight: 700;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--blue-mid);
            margin-bottom: 0.6rem;
        }
        .login-title {
            font-family: 'Playfair Display', serif;
            font-size: 2rem;
            font-weight: 700;
            color: var(--text-dark);
            line-height: 1.15;
            margin-bottom: 0.6rem;
        }
        .login-subtitle {
            font-size: 0.9375rem;
            color: var(--text-light);
            line-height: 1.55;
            margin-bottom: 2.25rem;
        }

        .btn-sso {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.75rem;
            width: 100%;
            padding: 1rem 1.5rem;
            background: linear-gradient(135deg, var(--blue-mid) 0%, var(--blue-deep) 100%);
            color: var(--white);
            border: none;
            border-radius: var(--radius-sm);
            font-family: 'Figtree', sans-serif;
            font-size: 0.9375rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: all var(--transition);
            box-shadow: 0 6px 20px rgba(0, 66, 173, 0.35);
        }
        .btn-sso:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 28px rgba(0, 66, 173, 0.45);
            background: linear-gradient(135deg, var(--blue-light) 0%, var(--blue-mid) 100%);
        }
        .btn-sso:active { transform: translateY(0); }
        .btn-sso-icon {
            width: 28px; height: 28px;
            background: rgba(255,255,255,0.2);
            border-radius: 7px;
            display: flex; align-items: center; justify-content: center;
        }

        .login-secure {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            margin-top: 1.25rem;
            font-size: 0.8125rem;
            color: var(--text-light);
        }
        .login-secure svg { color: #22C55E; }

        .login-info {
            margin-top: 2rem;
            background: rgba(240, 193, 48, 0.08);
            border: 1px solid rgba(240, 193, 48, 0.3);
            border-radius: var(--radius-sm);
            padding: 1rem 1.125rem;
            font-size: 0.8125rem;
            color: var(--text-mid);
            line-height: 1.55;
        }
        .login-info strong { color: var(--text-dark); }

        .login-footer {
            margin-top: 2.5rem;
            font-size: 0.75rem;
            color: var(--text-light);
        }

        @media (max-width: 860px) {
            .login-split { grid-template-columns: 1fr; }
            .login-brand { display: none; }
            .login-box-logo { display: flex; }
            .login-panel { min-height: 100vh; }
        }

        /* ── Dashboard animations ───────────────────────────────── */
        .hero   { animation: fadeUp 0.4s 0.05s cubic-bezier(0.4,0,0.2,1) both; }
        .info-strip { animation: fadeUp 0.4s 0.12s cubic-bezier(0.4,0,0.2,1) both; }
        .category-block:nth-child(1) { animation: fadeUp 0.4s 0.18s cubic-bezier(0.4,0,0.2,1) both; }
        .category-block:nth-child(2) { animation: fadeUp 0.4s 0.24s cubic-bezier(0.4,0,0.2,1) both; }
        .category-block:nth-child(3) { animation: fadeUp 0.4s 0.30s cubic-bezier(0.4,0,0.2,1) both; }
        .category-block:nth-child(4) { animation: fadeUp 0.4s 0.36s cubic-bezier(0.4,0,0.2,1) both; }

        /* ── Footer ─────────────────────────────────────────────── */
        .footer {
            position: relative;
            z-index: 1;
            border-top: 1px solid var(--border);
            padding: 1.5rem clamp(1.5rem, 5vw, 3rem);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
        }

        .footer-copy {
            font-size: 0.75rem;
            color: var(--text-light);
        }

        .footer-version {
            font-size: 0.6875rem;
            color: var(--text-light);
            background: var(--off-white);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 0.2rem 0.6rem;
        }

        /* ── Responsive ─────────────────────────────────────────── */
        @media (max-width: 640px) {
            .links-grid { grid-template-columns: 1fr; }
            .hero { margin-bottom: 2rem; }
            .eu-stars { display: none; }
            .login-card { padding: 2rem 1.5rem; }
        }
    </style>
</head>
<body>

<!-- ═══════════════════════════════════════════════════════════
     HEADER (masqué sur la page de connexion)
═══════════════════════════════════════════════════════════════ -->
<?php if ($isLoggedIn): ?>
<header class="header">
    <div class="header-inner">
        <a class="header-logo" href="/">
            <img src="<?= htmlspecialchars(APP_LOGO) ?>"
                 alt="<?= htmlspecialchars(APP_NAME) ?>"
                 onerror="this.style.display='none'">
        </a>

        <div class="header-right">
            <?php if ($isLoggedIn): ?>
            <?php if (is_admin($user)): ?>
            <a href="/admin/links.php" class="btn-admin" title="Gérer les liens du portail">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 010 14.14M4.93 4.93a10 10 0 000 14.14"/>
                    <path d="M12 2v2M12 20v2M2 12h2M20 12h2"/>
                </svg>
                Admin
            </a>
            <?php endif; ?>
            <a href="/profile/" class="user-chip" title="Voir mon profil">
                <div class="user-avatar"><?= htmlspecialchars(initials($user)) ?></div>
                <span class="user-name"><?= htmlspecialchars($user['firstname'] . ' ' . $user['lastname']) ?></span>
            </a>
            <a href="?logout=1" class="btn-logout">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>
                </svg>
                Déconnexion
            </a>
            <?php endif; ?>
        </div>
    </div>
</header>
<?php endif; ?>


<!-- ═══════════════════════════════════════════════════════════
     CONTENU PRINCIPAL
═══════════════════════════════════════════════════════════════ -->
<?php if ($isLoggedIn): ?>

<!-- ─── TABLEAU DE BORD ─────────────────────────────────────── -->
<main class="main">

    <!-- Accueil personnalisé -->
    <section class="hero">
        <div class="hero-text">
            <p class="hero-eyebrow">Portail associatif</p>
            <h1 class="hero-greeting">
                <?= htmlspecialchars($greeting) ?>,<br>
                <em><?= htmlspecialchars($user['firstname']) ?> !</em>
            </h1>
            <p class="hero-sub">
                Bienvenue sur votre espace numérique.<br>
                Tous vos outils en un seul endroit.
            </p>
        </div>
        <div class="eu-stars" aria-hidden="true">
            <span>★</span><span>★</span><span>★</span><span>★</span><span>★</span>
        </div>
    </section>

    <!-- Info strip -->
    <div class="info-strip">
        <div class="info-pill">
            <span class="dot"></span>
            Connecté en tant que <strong style="margin-left:0.25rem"><?= htmlspecialchars($user['email']) ?></strong>
        </div>
        <div class="info-pill sso">
            <span class="dot"></span>
            Session SSO active
        </div>
        <div class="info-pill">
            <span class="dot" style="background:var(--gold)"></span>
            <?= date('l j F Y', time()) ?>
        </div>
    </div>

    <!-- Liens par catégorie -->
    <?php foreach ($linksByCategory as $category => $links): ?>
    <div class="category-block">
        <div class="section-header">
            <span class="section-title"><?= htmlspecialchars($category) ?></span>
            <div class="section-line"></div>
        </div>
        <div class="links-grid">
            <?php foreach ($links as $link): ?>
            <?php
                $href = $link['url'];
                // Si lien SSO → passer par le proxy SSO avec redirect
                if (!empty($link['sso'])) {
                    $href = SSO_LOGIN_URL . '?redirect=' . urlencode($link['url']);
                }
            ?>
            <a href="<?= htmlspecialchars($href) ?>"
               class="link-card"
               target="_blank" rel="noopener noreferrer">
                <div class="link-icon">
                    <?= icon($link['icon']) ?>
                </div>
                <div class="link-content">
                    <div class="link-label">
                        <?= htmlspecialchars($link['label']) ?>
                        <?php if (!empty($link['sso'])): ?>
                        <span class="sso-badge">SSO</span>
                        <?php endif; ?>
                    </div>
                    <div class="link-desc"><?= htmlspecialchars($link['description']) ?></div>
                </div>
                <div class="link-arrow">
                    <?= icon('external') ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>

</main>

<?php else: ?>

<!-- ─── PAGE DE CONNEXION (split screen) ─────────────────────── -->
<div class="login-split">

    <!-- Panneau gauche : identité visuelle -->
    <aside class="login-brand">
        <!-- Cercle d'étoiles EU rotatif -->
        <div class="eu-ring" aria-hidden="true">
            <?php for ($i = 0; $i < 12; $i++): ?>
            <span style="transform: rotate(<?= $i * 30 ?>deg) translateY(-160px);">★</span>
            <?php endfor; ?>
        </div>

        <div class="brand-inner">
            <div class="brand-logo">
                <img src="<?= htmlspecialchars(APP_LOGO) ?>"
                     alt="<?= htmlspecialchars(APP_NAME) ?>"
                     onerror="this.parentElement.style.display='none'">
            </div>

            <h1 class="brand-title">
                Votre espace<br><em>numérique</em> associatif
            </h1>
            <p class="brand-text">
                Tous vos outils, documents et services réunis en un seul endroit,
                accessibles en toute sécurité avec votre compte unique.
            </p>

            <div class="brand-features">
                <div class="brand-feature">
                    <span class="brand-feature-icon"><?= icon('shield') ?></span>
                    Connexion unique sécurisée (SSO)
                </div>
                <div class="brand-feature">
                    <span class="brand-feature-icon"><?= icon('scan') ?></span>
                    Vos documents scannés, publics et privés
                </div>
                <div class="brand-feature">
                    <span class="brand-feature-icon"><?= icon('globe') ?></span>
                    Les ressources européennes à portée de clic
                </div>
            </div>
        </div>
    </aside>

    <!-- Panneau droit : connexion -->
    <main class="login-panel">
        <div class="login-box">

            <div class="login-box-logo">
                <img src="<?= htmlspecialchars(APP_LOGO) ?>"
                     alt="<?= htmlspecialchars(APP_NAME) ?>"
                     onerror="this.style.display='none'">
            </div>

            <p class="login-eyebrow">Portail associatif</p>
            <h2 class="login-title">Bienvenue</h2>
            <p class="login-subtitle">
                Connectez-vous avec votre compte
                <strong style="color:var(--text-mid)"><?= htmlspecialchars(APP_NAME) ?></strong>
                pour accéder à vos outils.
            </p>

            <a href="<?= htmlspecialchars(SSO_LOGIN_URL) ?>" class="btn-sso">
                <span class="btn-sso-icon"><?= icon('shield') ?></span>
                Se connecter
            </a>

            <div class="login-secure">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/>
                </svg>
                Authentification chiffrée via Synology SSO
            </div>

            <div class="login-info">
                <strong>Besoin d'un accès ?</strong>
                Rapprochez-vous de votre référent à la Maison de l'Europe
                pour qu'il crée votre compte et vous remette vos identifiants.
            </div>

            <p class="login-footer">
                <?= htmlspecialchars(APP_NAME) ?> &middot; v<?= APP_VERSION ?>
            </p>
        </div>
    </main>

</div>

<?php endif; ?>


<!-- ═══════════════════════════════════════════════════════════
     FOOTER (masqué sur la page de connexion)
═══════════════════════════════════════════════════════════════ -->
<?php if ($isLoggedIn): ?>
<footer class="footer">
    <span class="footer-copy">
        &copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> &mdash; Tous droits réservés
    </span>
    <span class="footer-version">v<?= APP_VERSION ?></span>
</footer>
<?php endif; ?>

</body>
</html>
