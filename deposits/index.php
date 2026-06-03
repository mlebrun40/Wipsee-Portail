<?php
// ============================================================
//  Dépôt sécurisé de documents — Wipsee 40
//  Déposer un fichier pour une personne + notification email
//  Accès SSO requis
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/mailer.php';
require_once dirname(__DIR__) . '/admin/dsm_api.php';

// ── Auth SSO ──────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/deposits/'));
    exit;
}
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy();
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/deposits/'));
    exit;
}

$user     = $_SESSION['user'];
$username = $user['username'] ?? '';
$domain   = defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu';
$baseDir  = defined('DEPOSIT_DIR') ? DEPOSIT_DIR : dirname(__DIR__) . '/data/deposits';
$maxMb    = defined('DEPOSIT_MAX_MB') ? DEPOSIT_MAX_MB : 25;

// ── Helpers ───────────────────────────────────────────────────
function safe_user(string $u): string {
    return preg_replace('/[^a-z0-9._-]/', '', mb_strtolower($u));
}
function user_dir(string $base, string $u): string {
    return $base . '/' . safe_user($u);
}
function dep_initials(array $u): string {
    return strtoupper(($u['firstname'][0] ?? '') . ($u['lastname'][0] ?? ''));
}
function fmt_size($b): string {
    $b = (float)$b;
    if ($b < 1024) return $b . ' o';
    if ($b < 1048576) return round($b / 1024, 1) . ' Ko';
    return round($b / 1048576, 1) . ' Mo';
}

// Annuaire des destinataires possibles.
// Sources combinées (dédupliquées par identifiant) :
//   1) API DSM  → tous les comptes (source principale, comme la gestion des users)
//   2) LDAP     → complément (souvent uniquement admin)
//   3) Journal des connexions → toute personne déjà venue sur le portail
//      (filet de sécurité si l'API DSM est momentanément injoignable)
function get_directory(string $domain): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $out = [];

    // 1) API DSM
    if (defined('DSM_PASS') && DSM_PASS !== '') {
        try {
            $dsm = new SynologyDsmApi(DSM_URL);
            $dsm->login(DSM_USER, DSM_PASS);
            $list = $dsm->listUsers();
            $dsm->logout();
            foreach ($list as $u) {
                $uid = $u['name'] ?? '';
                if (!$uid || $uid === 'root') continue;
                $desc  = trim($u['description'] ?? '');
                $parts = $desc ? explode(' ', $desc, 2) : [];
                $fn    = ucfirst(mb_strtolower($parts[0] ?? ''));
                $ln    = mb_strtoupper($parts[1] ?? '');
                $out[$uid] = [
                    'uid'   => $uid,
                    'name'  => trim("$fn $ln") ?: $uid,
                    'email' => ($u['email'] ?? '') ?: $uid . '@' . $domain,
                ];
            }
        } catch (Exception $e) {
            error_log('[Deposit] annuaire DSM indisponible : ' . $e->getMessage());
        }
    }

    // 2) LDAP (complément)
    if (defined('LDAP_BIND_PW') && LDAP_BIND_PW !== '') {
        $c = @ldap_connect(LDAP_HOST, LDAP_PORT);
        if ($c) {
            ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
            if (@ldap_bind($c, LDAP_BIND_DN, LDAP_BIND_PW)) {
                $res = @ldap_search($c, LDAP_USERS_DN, '(uid=*)', ['uid','givenname','sn','displayname'], 0, 300);
                if ($res) {
                    $e = ldap_get_entries($c, $res);
                    for ($i = 0; $i < ($e['count'] ?? 0); $i++) {
                        $uid = $e[$i]['uid'][0] ?? '';
                        if (!$uid || $uid === 'root' || isset($out[$uid])) continue;
                        $fn = ucfirst(mb_strtolower($e[$i]['givenname'][0] ?? ''));
                        $ln = mb_strtoupper($e[$i]['sn'][0] ?? '');
                        $name = trim($e[$i]['displayname'][0] ?? '') ?: trim("$fn $ln") ?: $uid;
                        $out[$uid] = ['uid' => $uid, 'name' => $name, 'email' => $uid . '@' . $domain];
                    }
                }
            }
            ldap_close($c);
        }
    }

    // 3) Journal des connexions au portail
    $logFile = dirname(__DIR__) . '/data/login_log.json';
    if (is_file($logFile)) {
        $logData = json_decode(file_get_contents($logFile), true) ?: [];
        foreach ($logData as $entry) {
            $uid = $entry['user'] ?? '';
            if (!$uid || $uid === 'root' || isset($out[$uid])) continue;
            $out[$uid] = [
                'uid'   => $uid,
                'name'  => trim($entry['name'] ?? '') ?: $uid,
                'email' => $uid . '@' . $domain,
            ];
        }
    }

    usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
    $cache = array_values($out);
    return $cache;
}

// Liste des dépôts reçus par un utilisateur
function deposits_for(string $base, string $u): array {
    $dir = user_dir($base, $u);
    if (!is_dir($dir)) return [];
    $out = [];
    foreach (glob($dir . '/*.meta.json') as $meta) {
        $d = json_decode(file_get_contents($meta), true);
        if (is_array($d)) $out[] = $d;
    }
    usort($out, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
    return $out;
}

// Liste des dépôts envoyés par un utilisateur (scan global)
function deposits_by(string $base, string $sender): array {
    $out = [];
    foreach (glob($base . '/*/*.meta.json') as $meta) {
        $d = json_decode(file_get_contents($meta), true);
        if (is_array($d) && ($d['sender'] ?? '') === $sender) $out[] = $d;
    }
    usort($out, fn($a, $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
    return $out;
}

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['dep_csrf'])) $_SESSION['dep_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['dep_csrf'];
$flash = ''; $flashType = 'success';

// ── POST : déposer un document ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $flash = 'Token de sécurité invalide.'; $flashType = 'error';
    } else {
        $recipient = safe_user($_POST['recipient'] ?? '');
        $note      = trim($_POST['note'] ?? '');
        $file      = $_FILES['document'] ?? null;

        try {
            if (!$recipient) throw new RuntimeException('Choisissez un destinataire.');
            if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException('Aucun fichier sélectionné.');
            }
            if ($file['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Erreur lors de l\'envoi du fichier (code ' . $file['error'] . ').');
            }
            if ($file['size'] > $maxMb * 1048576) {
                throw new RuntimeException("Fichier trop volumineux (max {$maxMb} Mo).");
            }

            // Vérifie que le destinataire existe dans l'annuaire
            $dir = get_directory($domain);
            $rec = null;
            foreach ($dir as $p) if ($p['uid'] === $recipient) { $rec = $p; break; }
            if (!$rec) throw new RuntimeException('Destinataire inconnu.');

            // Stockage
            $destDir = user_dir($baseDir, $recipient);
            if (!is_dir($destDir) && !@mkdir($destDir, 0700, true)) {
                throw new RuntimeException('Impossible de créer le dossier de dépôt (permissions).');
            }
            $id       = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
            $origName = preg_replace('/[\/\\\\]/', '_', $file['name']);
            if (!@move_uploaded_file($file['tmp_name'], $destDir . '/' . $id . '.bin')) {
                throw new RuntimeException('Échec de l\'enregistrement du fichier.');
            }
            $meta = [
                'id'          => $id,
                'recipient'   => $recipient,
                'sender'      => $username,
                'sender_name' => trim($user['firstname'] . ' ' . $user['lastname']) ?: $username,
                'orig_name'   => $origName,
                'size'        => (int)$file['size'],
                'note'        => mb_substr($note, 0, 500),
                'ts'          => time(),
                'downloaded'  => false,
            ];
            file_put_contents($destDir . '/' . $id . '.meta.json',
                json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            // Notification email (non bloquante)
            $mailNote = '';
            if (defined('DEPOSIT_SMTP_HOST') && DEPOSIT_SMTP_HOST !== '' && $rec['email']) {
                try {
                    $mailer = new Mailer(
                        DEPOSIT_SMTP_HOST, DEPOSIT_SMTP_PORT, DEPOSIT_SMTP_SECURE,
                        DEPOSIT_SMTP_USER, DEPOSIT_SMTP_PASS,
                        DEPOSIT_SMTP_FROM, DEPOSIT_SMTP_FROM_NAME
                    );
                    $mailer->send($rec['email'], 'Nouveau dépôt sécurisé sur votre espace',
                        build_deposit_email($rec['name'], $meta['sender_name'], $origName, $note));
                } catch (RuntimeException $e) {
                    $mailNote = ' (email non envoyé : ' . $e->getMessage() . ')';
                    error_log('[Deposit] mail: ' . $e->getMessage());
                }
            }

            $_SESSION['dep_flash'] = [
                'Document déposé pour ' . $rec['name'] . '.' . $mailNote,
                $mailNote ? 'warning' : 'success'
            ];
            header('Location: index.php'); exit;

        } catch (RuntimeException $e) {
            $flash = $e->getMessage(); $flashType = 'error';
        }
    }
}
if (!$flash && !empty($_SESSION['dep_flash'])) {
    [$flash, $flashType] = $_SESSION['dep_flash'];
    unset($_SESSION['dep_flash']);
}

function build_deposit_email(string $to, string $from, string $file, string $note): string {
    $logo = defined('APP_LOGO') ? APP_LOGO : '';
    $url  = (defined('APP_URL') ? APP_URL : '') . '/deposits/';
    $app  = defined('APP_NAME') ? APP_NAME : 'Portail';
    $toH  = htmlspecialchars($to); $fromH = htmlspecialchars($from);
    $fileH = htmlspecialchars($file);
    $noteH = $note ? '<p style="margin:16px 0 0;padding:14px 16px;background:#f4f6fb;border-radius:8px;color:#3A4D72;font-size:14px">«&nbsp;' . nl2br(htmlspecialchars($note)) . '&nbsp;»</p>' : '';
    return <<<HTML
<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f4f6fb;font-family:Arial,sans-serif">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fb;padding:32px 16px"><tr><td align="center">
<table cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.1)">
<tr><td style="background:linear-gradient(135deg,#00297A,#0042AD);padding:26px 32px;text-align:center">
<img src="$logo" alt="$app" style="height:42px"></td></tr>
<tr><td style="padding:36px 34px">
<h1 style="color:#0D1B3E;font-size:20px;margin:0 0 18px">Nouveau dépôt sécurisé</h1>
<p style="color:#3A4D72;font-size:15px;line-height:1.6;margin:0">Bonjour $toH,<br><br>
<strong>$fromH</strong> a déposé un document confidentiel à votre attention :</p>
<p style="margin:16px 0;padding:14px 16px;background:#eef3ff;border:1px solid rgba(0,66,173,.15);border-radius:8px;font-weight:600;color:#0042AD">📄 $fileH</p>
$noteH
<div style="text-align:center;margin:28px 0 8px">
<a href="$url" style="display:inline-block;background:#0042AD;color:#fff;text-decoration:none;padding:13px 28px;border-radius:8px;font-weight:700;font-size:15px">Accéder à mon espace</a>
</div></td></tr>
<tr><td style="background:#F4F6FB;padding:16px 32px;text-align:center;border-top:1px solid #e5e7eb">
<p style="margin:0;font-size:12px;color:#9CA3AF">$app — Connexion sécurisée requise pour télécharger le document.</p>
</td></tr></table></td></tr></table></body></html>
HTML;
}

$directory = get_directory($domain);
$received  = deposits_for($baseDir, $username);
$sent      = deposits_by($baseDir, $username);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dépôt sécurisé — <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:#0042AD; --blue-deep:#00297A; --gold:#F0C130;
            --white:#fff; --bg:#F4F6FB; --text:#0D1B3E; --text-mid:#3A4D72;
            --text-light:#7A90BB; --border:rgba(0,66,173,.12);
            --shadow-sm:0 2px 8px rgba(0,41,122,.08); --shadow-md:0 8px 32px rgba(0,41,122,.14);
            --radius:14px; --tr:.2s ease; --green:#16a34a; --red:#dc2626; --orange:#d97706;
        }
        *,*::before,*::after { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:'Figtree',sans-serif; background:var(--bg); color:var(--text); min-height:100vh; }
        body::before { content:''; position:fixed; inset:0; background:radial-gradient(ellipse 80% 60% at 50% -10%,rgba(0,66,173,.07) 0%,transparent 70%); pointer-events:none; z-index:0; }

        .header { position:sticky; top:0; z-index:100; background:rgba(255,255,255,.9); backdrop-filter:blur(20px) saturate(180%); border-bottom:1px solid var(--border); padding:0 clamp(1.5rem,5vw,3rem); }
        .header-inner { max-width:1000px; margin:0 auto; height:64px; display:flex; align-items:center; justify-content:space-between; gap:1rem; }
        .header-left { display:flex; align-items:center; gap:1rem; }
        .breadcrumb { display:flex; align-items:center; gap:.5rem; font-size:.8125rem; color:var(--text-light); }
        .breadcrumb a { color:var(--blue); text-decoration:none; font-weight:500; }
        .breadcrumb-current { color:var(--text-mid); font-weight:600; }
        .user-chip { display:flex; align-items:center; gap:.5rem; background:var(--white); border:1px solid var(--border); border-radius:999px; padding:.3rem .875rem .3rem .3rem; box-shadow:var(--shadow-sm); text-decoration:none; color:inherit; }
        .user-avatar { width:30px; height:30px; border-radius:50%; background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; font-weight:700; font-size:.7rem; display:flex; align-items:center; justify-content:center; }
        .user-name { font-size:.8125rem; font-weight:500; }

        .main { position:relative; z-index:1; max-width:1000px; margin:0 auto; padding:2.5rem clamp(1.5rem,5vw,3rem) 4rem; }
        .hero-eyebrow { font-size:.75rem; font-weight:700; letter-spacing:.12em; text-transform:uppercase; color:var(--blue); margin-bottom:.5rem; }
        .hero-title { font-family:'Playfair Display',serif; font-size:clamp(1.75rem,3.5vw,2.5rem); font-weight:700; margin-bottom:.4rem; }
        .hero-sub { font-size:.9rem; color:var(--text-mid); margin-bottom:1.75rem; }

        .flash { display:flex; align-items:center; gap:.6rem; padding:.875rem 1.25rem; border-radius:10px; margin-bottom:1.5rem; font-size:.875rem; font-weight:500; }
        .flash.success { background:#f0fdf4; color:var(--green); border:1px solid #bbf7d0; }
        .flash.error   { background:#fef2f2; color:var(--red);   border:1px solid #fecaca; }
        .flash.warning { background:#fffbeb; color:var(--orange); border:1px solid #fde68a; }

        .grid { display:grid; grid-template-columns:1fr 380px; gap:1.5rem; align-items:start; }
        @media (max-width:820px){ .grid { grid-template-columns:1fr; } }

        .card { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow-sm); overflow:hidden; margin-bottom:1.5rem; }
        .card-header { padding:1rem 1.25rem; border-bottom:1px solid var(--border); display:flex; align-items:center; gap:.5rem; font-weight:700; font-size:.9rem; }
        .card-header svg { color:var(--blue); }
        .card-header .count { margin-left:auto; background:rgba(0,66,173,.1); color:var(--blue); font-size:.7rem; font-weight:700; padding:.1rem .5rem; border-radius:999px; }
        .card-body { padding:1.25rem; }

        .doc { display:flex; align-items:center; gap:.875rem; padding:.8rem 0; border-bottom:1px solid var(--border); }
        .doc:last-child { border-bottom:none; }
        .doc-ic { width:40px; height:40px; border-radius:10px; background:#eef3ff; display:flex; align-items:center; justify-content:center; color:var(--blue); flex-shrink:0; }
        .doc-info { flex:1; min-width:0; }
        .doc-name { font-weight:600; font-size:.9rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .doc-meta { font-size:.76rem; color:var(--text-light); margin-top:.15rem; }
        .doc-note { font-size:.78rem; color:var(--text-mid); margin-top:.25rem; font-style:italic; }
        .btn-dl { display:inline-flex; align-items:center; gap:.4rem; padding:.5rem .9rem; background:var(--bg); border:1px solid var(--border); border-radius:8px; color:var(--text-mid); text-decoration:none; font-size:.78rem; font-weight:600; transition:all var(--tr); flex-shrink:0; }
        .btn-dl:hover { background:var(--blue); border-color:var(--blue); color:#fff; }
        .new-dot { width:7px; height:7px; border-radius:50%; background:var(--blue); flex-shrink:0; }

        .empty { padding:2rem; text-align:center; color:var(--text-light); font-size:.875rem; }

        .form-group { margin-bottom:1.1rem; }
        .form-label { display:block; font-size:.75rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--text-mid); margin-bottom:.4rem; }
        .form-input, .form-select, .form-textarea { width:100%; padding:.65rem .85rem; border:1px solid var(--border); border-radius:8px; font-family:'Figtree',sans-serif; font-size:.875rem; color:var(--text); background:var(--white); outline:none; transition:all var(--tr); }
        .form-input:focus, .form-select:focus, .form-textarea:focus { border-color:var(--blue); box-shadow:0 0 0 3px rgba(0,66,173,.1); }
        .form-textarea { resize:vertical; min-height:80px; }
        .file-drop { border:2px dashed var(--border); border-radius:10px; padding:1.5rem; text-align:center; cursor:pointer; transition:all var(--tr); }
        .file-drop:hover { border-color:var(--blue); background:#fafbff; }
        .file-drop svg { color:var(--text-light); }
        .file-name { font-size:.82rem; color:var(--blue); font-weight:600; margin-top:.5rem; word-break:break-all; }
        .btn-submit { display:flex; align-items:center; justify-content:center; gap:.5rem; width:100%; padding:.875rem; background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; border:none; border-radius:10px; font-family:'Figtree',sans-serif; font-size:.9rem; font-weight:700; cursor:pointer; box-shadow:0 4px 14px rgba(0,66,173,.3); transition:all var(--tr); }
        .btn-submit:hover { transform:translateY(-1px); box-shadow:0 6px 20px rgba(0,66,173,.4); }

        .footer { position:relative; z-index:1; border-top:1px solid var(--border); padding:1.25rem clamp(1.5rem,5vw,3rem); display:flex; justify-content:space-between; flex-wrap:wrap; gap:1rem; }
        .footer-copy { font-size:.75rem; color:var(--text-light); }
        .footer-version { font-size:.6875rem; color:var(--text-light); background:var(--bg); border:1px solid var(--border); border-radius:999px; padding:.2rem .6rem; }
        @media (max-width:600px){ .breadcrumb { display:none; } }
    </style>
</head>
<body>

<header class="header">
    <div class="header-inner">
        <div class="header-left">
            <a href="/"><img src="<?= htmlspecialchars(APP_LOGO) ?>" alt="" style="height:38px" onerror="this.style.display='none'"></a>
            <nav class="breadcrumb"><a href="/">Portail</a><span style="color:var(--border)">›</span><span class="breadcrumb-current">Dépôt sécurisé</span></nav>
        </div>
        <a href="/profile/" class="user-chip">
            <div class="user-avatar"><?= htmlspecialchars(dep_initials($user)) ?></div>
            <span class="user-name"><?= htmlspecialchars($user['firstname'] . ' ' . $user['lastname']) ?></span>
        </a>
    </div>
</header>

<main class="main">
    <p class="hero-eyebrow">Documents confidentiels</p>
    <h1 class="hero-title">Dépôt sécurisé</h1>
    <p class="hero-sub">Recevez et déposez des documents de façon confidentielle entre membres.</p>

    <?php if ($flash): ?>
    <div class="flash <?= $flashType ?>"><?= htmlspecialchars($flash) ?></div>
    <?php endif; ?>

    <div class="grid">
        <!-- Colonne gauche : documents reçus + envoyés -->
        <div>
            <div class="card">
                <div class="card-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11L2 12v6a2 2 0 002 2h16a2 2 0 002-2v-6l-3.45-6.89A2 2 0 0016.76 4H7.24a2 2 0 00-1.79 1.11z"/></svg>
                    Mes documents reçus
                    <span class="count"><?= count($received) ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($received)): ?>
                    <div class="empty">Aucun document déposé pour vous pour l'instant.</div>
                    <?php else: foreach ($received as $d): ?>
                    <div class="doc">
                        <?php if (empty($d['downloaded'])): ?><span class="new-dot" title="Nouveau"></span><?php endif; ?>
                        <div class="doc-ic">
                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        </div>
                        <div class="doc-info">
                            <div class="doc-name"><?= htmlspecialchars($d['orig_name']) ?></div>
                            <div class="doc-meta">De <strong><?= htmlspecialchars($d['sender_name']) ?></strong> · <?= fmt_size($d['size']) ?> · <?= date('d/m/Y à H\hi', $d['ts']) ?></div>
                            <?php if (!empty($d['note'])): ?><div class="doc-note">« <?= htmlspecialchars($d['note']) ?> »</div><?php endif; ?>
                        </div>
                        <a class="btn-dl" href="download.php?id=<?= urlencode($d['id']) ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            Télécharger
                        </a>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <?php if (!empty($sent)): ?>
            <div class="card">
                <div class="card-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                    Documents que j'ai déposés
                    <span class="count"><?= count($sent) ?></span>
                </div>
                <div class="card-body">
                    <?php foreach ($sent as $d): ?>
                    <div class="doc">
                        <div class="doc-ic" style="background:#f0fdf4;color:var(--green)">
                            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        </div>
                        <div class="doc-info">
                            <div class="doc-name"><?= htmlspecialchars($d['orig_name']) ?></div>
                            <div class="doc-meta">Pour <strong><?= htmlspecialchars($d['recipient']) ?></strong> · <?= date('d/m/Y à H\hi', $d['ts']) ?>
                                · <?= !empty($d['downloaded']) ? '<span style="color:var(--green)">✓ téléchargé</span>' : 'en attente' ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Colonne droite : déposer -->
        <div>
            <div class="card">
                <div class="card-header">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                    Déposer un document
                </div>
                <div class="card-body">
                    <?php if (empty($directory)): ?>
                    <div class="empty">Annuaire indisponible — impossible de lister les destinataires.</div>
                    <?php else: ?>
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                        <div class="form-group">
                            <label class="form-label">Destinataire</label>
                            <select class="form-select" name="recipient" required>
                                <option value="">— Choisir une personne —</option>
                                <?php foreach ($directory as $p): ?>
                                <?php if ($p['uid'] === $username) continue; ?>
                                <option value="<?= htmlspecialchars($p['uid']) ?>"><?= htmlspecialchars($p['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Fichier (max <?= $maxMb ?> Mo)</label>
                            <label class="file-drop" for="file-input">
                                <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                                <div style="font-size:.82rem;color:var(--text-mid);margin-top:.5rem">Cliquez pour choisir un fichier</div>
                                <div class="file-name" id="file-name"></div>
                            </label>
                            <input type="file" name="document" id="file-input" required style="display:none">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Message (facultatif)</label>
                            <textarea class="form-textarea" name="note" placeholder="Un mot pour accompagner le document…"></textarea>
                        </div>
                        <button type="submit" class="btn-submit">
                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                            Déposer en toute sécurité
                        </button>
                        <p style="font-size:.75rem;color:var(--text-light);margin-top:.75rem;text-align:center">
                            Le destinataire reçoit un email s'il a une adresse renseignée.
                        </p>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</main>

<footer class="footer">
    <span class="footer-copy">&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> &mdash; Tous droits réservés</span>
    <span class="footer-version">v<?= APP_VERSION ?></span>
</footer>

<script>
const fi = document.getElementById('file-input');
const fn = document.getElementById('file-name');
if (fi) fi.addEventListener('change', () => { fn.textContent = fi.files[0] ? fi.files[0].name : ''; });
</script>
</body>
</html>
