<?php
// ============================================================
//  Mon profil — Maison de l'Europe Wipsee 40
//  Accès SSO requis · modification verrouillée sur sa session
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/admin/dsm_api.php';

// ── Auth SSO ──────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/profile/'));
    exit;
}
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy();
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/profile/'));
    exit;
}

$user     = $_SESSION['user'];
$username = $user['username'] ?? '';
$domain   = defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu';
$email    = $user['email'] ?: ($username . '@' . $domain);

$ldapEnabled = defined('LDAP_BIND_PW') && LDAP_BIND_PW !== '';
$dsmEnabled  = defined('DSM_PASS')    && DSM_PASS    !== '';

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['profile_csrf'])) {
    $_SESSION['profile_csrf'] = bin2hex(random_bytes(16));
}
$csrf      = $_SESSION['profile_csrf'];
$flash     = '';
$flashType = 'success';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $flash = 'Token de sécurité invalide.'; $flashType = 'error';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            // ── Changer le mot de passe ───────────────────────
            if ($action === 'password') {
                $new  = $_POST['new_password']     ?? '';
                $conf = $_POST['confirm_password'] ?? '';

                if (strlen($new) < 6)   throw new RuntimeException('Le mot de passe doit faire au moins 6 caractères.');
                if ($new !== $conf)     throw new RuntimeException('Les deux mots de passe ne correspondent pas.');
                if (!$dsmEnabled)       throw new RuntimeException('Modification indisponible (DSM non configuré).');

                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                $dsm->modifyUser($username, ['password' => $new]); // verrouillé sur SA session
                $dsm->logout();

                $flash = 'Votre mot de passe a été modifié avec succès.';
            }

            // ── Modifier prénom / nom ─────────────────────────
            elseif ($action === 'identity') {
                $fname = trim($_POST['firstname'] ?? '');
                $lname = trim($_POST['lastname']  ?? '');
                if (!$fname) throw new RuntimeException('Le prénom est obligatoire.');
                if (!$lname) throw new RuntimeException('Le nom est obligatoire.');

                if ($ldapEnabled) {
                    $c = @ldap_connect(LDAP_HOST, LDAP_PORT);
                    ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
                    ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
                    if (@ldap_bind($c, LDAP_BIND_DN, LDAP_BIND_PW)) {
                        $dn = 'uid=' . ldap_escape($username, '', LDAP_ESCAPE_DN) . ',' . LDAP_USERS_DN;
                        @ldap_modify($c, $dn, [
                            'givenName' => $fname,
                            'sn'        => $lname,
                            'cn'        => trim("$fname $lname"),
                        ]);
                        ldap_close($c);
                    }
                }

                // Mettre à jour la session
                $_SESSION['user']['firstname'] = ucfirst(mb_strtolower($fname));
                $_SESSION['user']['lastname']  = mb_strtoupper($lname);
                $user = $_SESSION['user'];

                $flash = 'Vos informations ont été mises à jour.';
            }

        } catch (RuntimeException $e) {
            $flash = $e->getMessage(); $flashType = 'error';
        }
    }
}

// ── Helpers ───────────────────────────────────────────────────
function pf_initials(array $u): string {
    return strtoupper(($u['firstname'][0] ?? '') . ($u['lastname'][0] ?? ''));
}
function pf_is_admin(array $u): bool {
    $g = defined('ADMIN_GROUPS') ? ADMIN_GROUPS : ['administrators', 'admin'];
    foreach ($g as $grp) if (in_array($grp, $u['groups'] ?? [], true)) return true;
    return false;
}

$isAdmin   = pf_is_admin($user);
$groups    = $user['groups'] ?? [];
$loggedAt  = $user['logged_at'] ?? time();
$fullName  = trim($user['firstname'] . ' ' . $user['lastname']) ?: $username;

// ── Quota disque de l'utilisateur ─────────────────────────────
$quota = null;
if ($dsmEnabled) {
    try {
        $dsmQ = new SynologyDsmApi(DSM_URL);
        $dsmQ->login(DSM_USER, DSM_PASS);
        $all  = $dsmQ->getQuotas();
        $dsmQ->logout();
        if (isset($all[$username])) $quota = $all[$username];
    } catch (Exception) {}
}
function pf_bytes($b): string {
    $b = (float)$b;
    if ($b <= 0) return '0 o';
    $u = ['o','Ko','Mo','Go','To']; $i = min((int)floor(log($b,1024)), 4);
    return round($b / (1024 ** $i), 1) . ' ' . $u[$i];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mon profil — <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:#0042AD; --blue-deep:#00297A; --gold:#F0C130;
            --gold-bg:rgba(240,193,48,.08); --gold-border:rgba(240,193,48,.4);
            --white:#fff; --bg:#F4F6FB; --text:#0D1B3E; --text-mid:#3A4D72;
            --text-light:#7A90BB; --border:rgba(0,66,173,.12);
            --shadow-sm:0 2px 8px rgba(0,41,122,.08); --shadow-md:0 8px 32px rgba(0,41,122,.14);
            --radius:14px; --radius-sm:10px; --tr:.2s cubic-bezier(.4,0,.2,1);
            --green:#16a34a; --red:#dc2626; --orange:#d97706;
        }
        *,*::before,*::after { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:'Figtree',sans-serif; background:var(--bg); color:var(--text); min-height:100vh; }
        body::before { content:''; position:fixed; inset:0; background:radial-gradient(ellipse 80% 60% at 50% -10%,rgba(0,66,173,.07) 0%,transparent 70%); pointer-events:none; z-index:0; }

        /* Header */
        .header { position:sticky; top:0; z-index:100; background:rgba(255,255,255,.9); backdrop-filter:blur(20px) saturate(180%); border-bottom:1px solid var(--border); padding:0 clamp(1.5rem,5vw,3rem); }
        .header-inner { max-width:900px; margin:0 auto; height:64px; display:flex; align-items:center; justify-content:space-between; gap:1rem; }
        .header-left { display:flex; align-items:center; gap:1rem; }
        .header-logo img { height:38px; width:auto; display:block; }
        .breadcrumb { display:flex; align-items:center; gap:.5rem; font-size:.8125rem; color:var(--text-light); }
        .breadcrumb a { color:var(--blue); text-decoration:none; font-weight:500; }
        .breadcrumb a:hover { text-decoration:underline; }
        .breadcrumb-current { color:var(--text-mid); font-weight:600; }
        .btn-logout { display:flex; align-items:center; gap:.35rem; padding:.45rem .875rem; background:transparent; border:1px solid var(--border); border-radius:999px; font-family:'Figtree',sans-serif; font-size:.8rem; font-weight:500; color:var(--text-mid); text-decoration:none; transition:all var(--tr); }
        .btn-logout:hover { background:#FEF2F2; border-color:#FCA5A5; color:var(--red); }

        /* Page */
        .main { position:relative; z-index:1; max-width:900px; margin:0 auto; padding:2.5rem clamp(1.5rem,5vw,3rem) 4rem; }

        /* Carte profil héro */
        .profile-hero {
            background:linear-gradient(135deg,var(--blue-deep) 0%,var(--blue) 70%,#1a5fc8 100%);
            border-radius:var(--radius); padding:2rem; margin-bottom:2rem;
            display:flex; align-items:center; gap:1.5rem; box-shadow:var(--shadow-md);
            position:relative; overflow:hidden;
        }
        .profile-hero::after {
            content:''; position:absolute; right:-30px; top:-30px; width:160px; height:160px;
            background:radial-gradient(circle,rgba(240,193,48,.18),transparent 70%); border-radius:50%;
        }
        .profile-avatar {
            width:84px; height:84px; border-radius:50%;
            background:rgba(255,255,255,.15); border:2px solid rgba(240,193,48,.5);
            color:#fff; font-family:'Playfair Display',serif; font-size:2rem; font-weight:700;
            display:flex; align-items:center; justify-content:center; flex-shrink:0; z-index:1;
        }
        .profile-hero-info { z-index:1; }
        .profile-name { font-family:'Playfair Display',serif; font-size:1.75rem; font-weight:700; color:#fff; line-height:1.1; }
        .profile-uid { font-size:.875rem; color:rgba(255,255,255,.75); margin-top:.35rem; font-family:monospace; }
        .profile-badges { display:flex; gap:.4rem; margin-top:.75rem; flex-wrap:wrap; }
        .profile-badge { font-size:.7rem; font-weight:700; letter-spacing:.05em; padding:.2rem .6rem; border-radius:999px; background:rgba(255,255,255,.15); color:#fff; border:1px solid rgba(255,255,255,.2); }
        .profile-badge.admin { background:rgba(240,193,48,.25); border-color:rgba(240,193,48,.5); color:#F0C130; }

        /* Flash */
        .flash { display:flex; align-items:center; gap:.75rem; padding:.875rem 1.25rem; border-radius:10px; margin-bottom:1.5rem; font-size:.875rem; font-weight:500; }
        .flash.success { background:#f0fdf4; color:var(--green); border:1px solid #bbf7d0; }
        .flash.error   { background:#fef2f2; color:var(--red);   border:1px solid #fecaca; }

        /* Cards grid */
        .cards { display:grid; grid-template-columns:1fr 1fr; gap:1.5rem; align-items:start; }
        @media (max-width:720px) { .cards { grid-template-columns:1fr; } }

        .card { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow-sm); overflow:hidden; }
        .card-header { padding:1rem 1.5rem; border-bottom:1px solid var(--border); display:flex; align-items:center; gap:.625rem; font-weight:700; font-size:.9375rem; }
        .card-header svg { color:var(--blue); }
        .card-body { padding:1.5rem; }

        /* Lignes info */
        .info-row { display:flex; justify-content:space-between; align-items:center; padding:.625rem 0; border-bottom:1px solid var(--border); font-size:.875rem; }
        .info-row:last-child { border-bottom:none; }
        .info-label { color:var(--text-light); font-weight:500; }
        .info-value { color:var(--text); font-weight:600; text-align:right; word-break:break-word; }
        .info-value.mono { font-family:monospace; font-size:.8125rem; }

        /* Form */
        .form-group { display:flex; flex-direction:column; gap:.4rem; margin-bottom:1.1rem; }
        .form-group:last-of-type { margin-bottom:0; }
        .form-label { font-size:.75rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--text-mid); }
        .form-input { padding:.65rem .875rem; border:1px solid var(--border); border-radius:8px; font-family:'Figtree',sans-serif; font-size:.875rem; color:var(--text); background:var(--white); outline:none; width:100%; transition:border-color var(--tr),box-shadow var(--tr); }
        .form-input:focus { border-color:var(--blue); box-shadow:0 0 0 3px rgba(0,66,173,.1); }
        .pw-strength { height:3px; border-radius:2px; margin-top:.35rem; background:var(--border); }
        .pw-strength div { height:100%; border-radius:2px; width:0; background:#e5e7eb; transition:all .3s; }
        .form-hint { font-size:.75rem; color:var(--text-light); margin-top:.3rem; }

        .btn { display:inline-flex; align-items:center; gap:.45rem; padding:.65rem 1.25rem; border-radius:8px; font-family:'Figtree',sans-serif; font-size:.8125rem; font-weight:700; cursor:pointer; border:none; text-decoration:none; transition:all var(--tr); margin-top:1.25rem; }
        .btn-primary { background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; box-shadow:0 3px 10px rgba(0,66,173,.3); }
        .btn-primary:hover { transform:translateY(-1px); box-shadow:0 5px 16px rgba(0,66,173,.4); }

        /* Footer */
        .footer { position:relative; z-index:1; border-top:1px solid var(--border); padding:1.25rem clamp(1.5rem,5vw,3rem); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; }
        .footer-copy { font-size:.75rem; color:var(--text-light); }
        .footer-version { font-size:.6875rem; color:var(--text-light); background:var(--bg); border:1px solid var(--border); border-radius:999px; padding:.2rem .6rem; }

        @media (max-width:600px) { .breadcrumb { display:none; } .profile-hero { flex-direction:column; text-align:center; } }
    </style>
</head>
<body>

<header class="header">
    <div class="header-inner">
        <div class="header-left">
            <a href="/"><img src="<?= htmlspecialchars(APP_LOGO) ?>" alt="" style="height:38px" onerror="this.style.display='none'"></a>
            <nav class="breadcrumb">
                <a href="/">Portail</a>
                <span style="color:var(--border)">›</span>
                <span class="breadcrumb-current">Mon profil</span>
            </nav>
        </div>
        <a href="/?logout=1" class="btn-logout">
            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            Déconnexion
        </a>
    </div>
</header>

<main class="main">

    <!-- Carte héro -->
    <div class="profile-hero">
        <div class="profile-avatar"><?= htmlspecialchars(pf_initials($user)) ?></div>
        <div class="profile-hero-info">
            <h1 class="profile-name"><?= htmlspecialchars($fullName) ?></h1>
            <p class="profile-uid"><?= htmlspecialchars($email) ?></p>
            <div class="profile-badges">
                <?php if ($isAdmin): ?>
                <span class="profile-badge admin">Administrateur</span>
                <?php endif; ?>
                <?php foreach ($groups as $g): ?>
                    <?php if (!in_array($g, ['administrators','admin'], true)): ?>
                    <span class="profile-badge"><?= htmlspecialchars($g) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if ($flash): ?>
    <div class="flash <?= $flashType ?>">
        <?php if ($flashType === 'success'): ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <?php else: ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?php endif; ?>
        <?= htmlspecialchars($flash) ?>
    </div>
    <?php endif; ?>

    <div class="cards">

        <!-- Informations + édition identité -->
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                Mes informations
            </div>
            <div class="card-body">
                <div class="info-row">
                    <span class="info-label">Identifiant</span>
                    <span class="info-value mono"><?= htmlspecialchars($username) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Email</span>
                    <span class="info-value mono"><?= htmlspecialchars($email) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Groupes</span>
                    <span class="info-value"><?= htmlspecialchars(implode(', ', $groups) ?: '—') ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Session ouverte</span>
                    <span class="info-value"><?= date('d/m/Y à H\hi', $loggedAt) ?></span>
                </div>

                <form method="POST" action="index.php" style="margin-top:1.25rem;padding-top:1.25rem;border-top:1px solid var(--border)">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="identity">
                    <div class="form-group">
                        <label class="form-label">Prénom</label>
                        <input class="form-input" type="text" name="firstname" required
                               value="<?= htmlspecialchars($user['firstname']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label">Nom</label>
                        <input class="form-input" type="text" name="lastname" required
                               value="<?= htmlspecialchars($user['lastname']) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        Enregistrer
                    </button>
                </form>
            </div>
        </div>

        <!-- Changement de mot de passe -->
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                Mot de passe
            </div>
            <div class="card-body">
                <?php if (!$dsmEnabled): ?>
                <p style="font-size:.875rem;color:var(--text-light)">
                    La modification du mot de passe est temporairement indisponible.
                </p>
                <?php else: ?>
                <form method="POST" action="index.php">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="password">
                    <div class="form-group">
                        <label class="form-label">Nouveau mot de passe</label>
                        <input class="form-input" type="password" name="new_password" id="pw" required
                               minlength="6" autocomplete="new-password" placeholder="Min. 6 caractères">
                        <div class="pw-strength"><div id="pw-bar"></div></div>
                        <p class="form-hint" id="pw-hint">Choisissez un mot de passe solide.</p>
                    </div>
                    <div class="form-group">
                        <label class="form-label">Confirmer le mot de passe</label>
                        <input class="form-input" type="password" name="confirm_password" id="pw2" required
                               minlength="6" autocomplete="new-password" placeholder="Retapez le mot de passe">
                        <p class="form-hint" id="pw-match"></p>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                        Changer le mot de passe
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($quota !== null): ?>
        <!-- Stockage / quota -->
        <div class="card">
            <div class="card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                Mon espace de stockage
            </div>
            <div class="card-body">
                <?php
                $qUsed  = $quota['used']  ?? 0;
                $qLimit = $quota['limit'] ?? 0;
                $qPct   = $qLimit > 0 ? min(100, round($qUsed / $qLimit * 100)) : 0;
                $qCol   = $qPct >= 90 ? 'var(--red)' : ($qPct >= 70 ? 'var(--orange)' : 'var(--green)');
                ?>
                <div class="info-row">
                    <span class="info-label">Espace utilisé</span>
                    <span class="info-value"><?= pf_bytes($qUsed) ?></span>
                </div>
                <div class="info-row">
                    <span class="info-label">Quota</span>
                    <span class="info-value"><?= $qLimit > 0 ? pf_bytes($qLimit) : 'Illimité' ?></span>
                </div>
                <?php if ($qLimit > 0): ?>
                <div style="margin-top:1rem">
                    <div style="height:10px;background:#eef2f8;border-radius:999px;overflow:hidden">
                        <div style="height:100%;width:<?= $qPct ?>%;background:<?= $qCol ?>;border-radius:999px;transition:width .4s"></div>
                    </div>
                    <p style="font-size:.78rem;color:var(--text-light);margin-top:.4rem"><?= $qPct ?>% de votre quota utilisé</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

    </div>

    <?php if ($isAdmin): ?>
    <div style="margin-top:1.5rem;display:flex;gap:.75rem;flex-wrap:wrap">
        <a href="/admin/users.php" class="btn btn-primary" style="margin:0">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/></svg>
            Gérer les utilisateurs
        </a>
        <a href="/admin/links.php" class="btn btn-primary" style="margin:0;background:var(--white);color:var(--blue);border:1px solid var(--border);box-shadow:none">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 010 14.14M4.93 4.93a10 10 0 000 14.14"/></svg>
            Gérer les liens
        </a>
    </div>
    <?php endif; ?>

</main>

<footer class="footer">
    <span class="footer-copy">&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> &mdash; Tous droits réservés</span>
    <span class="footer-version">v<?= APP_VERSION ?></span>
</footer>

<script>
const pw   = document.getElementById('pw');
const pw2  = document.getElementById('pw2');
const bar  = document.getElementById('pw-bar');
const hint = document.getElementById('pw-hint');
const match= document.getElementById('pw-match');

if (pw) {
    pw.addEventListener('input', () => {
        const v = pw.value;
        let s = 0;
        if (v.length >= 6) s++;
        if (v.length >= 10) s++;
        if (/[A-Z]/.test(v)) s++;
        if (/[0-9]/.test(v)) s++;
        if (/[^A-Za-z0-9]/.test(v)) s++;
        const pct = Math.min(s*20,100);
        const col = s<=1?'#dc2626':s<=3?'#f59e0b':'#16a34a';
        const lbl = s<=1?'Faible':s<=3?'Moyen':'Fort';
        bar.style.width = pct+'%'; bar.style.background = col;
        if (hint && v) hint.textContent = 'Force : ' + lbl + (s>=4?' ✓':'');
    });
}
if (pw2) {
    pw2.addEventListener('input', () => {
        if (!pw2.value) { match.textContent=''; return; }
        if (pw.value === pw2.value) { match.textContent='✓ Les mots de passe correspondent'; match.style.color='#16a34a'; }
        else { match.textContent='Les mots de passe diffèrent'; match.style.color='#dc2626'; }
    });
}
</script>
</body>
</html>
