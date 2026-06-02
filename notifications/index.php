<?php
// ============================================================
//  Centre de notifications — Maison de l'Europe Wipsee 40
//  De : l'utilisateur connecté (SSO)
//  À  : membres suggérés depuis l'annuaire LDAP/SSO
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/smtp.php';

// ── Auth SSO ──────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/notifications/'));
    exit;
}
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy();
    header('Location: ' . SSO_LOGIN_URL . '?redirect=' . urlencode('/notifications/'));
    exit;
}

$user      = $_SESSION['user'];
$userName  = trim($user['firstname'] . ' ' . $user['lastname']);
$mailDomain = defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu';
// Email = celui du SSO, sinon construit depuis le username
$userEmail = $user['email'] ?: ($user['username'] . '@' . $mailDomain);

// ── Annuaire SSO/LDAP pour autocomplétion ────────────────────
function get_sso_directory(): array {
    $people    = [];
    $mailDomain = defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu';

    if (defined('LDAP_BIND_PW') && LDAP_BIND_PW !== '') {
        $conn = @ldap_connect(LDAP_HOST, LDAP_PORT);
        if ($conn) {
            ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
            if (@ldap_bind($conn, LDAP_BIND_DN, LDAP_BIND_PW)) {
                $res = @ldap_search($conn, LDAP_USERS_DN, '(uid=*)',
                    ['uid', 'givenname', 'sn', 'displayname'], 0, 200);
                if ($res) {
                    $entries = ldap_get_entries($conn, $res);
                    for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
                        $e   = $entries[$i];
                        $uid = $e['uid'][0] ?? '';
                        if (!$uid) continue;

                        // Email construit depuis uid@domaine
                        $mail  = $uid . '@' . $mailDomain;
                        $fname = ucfirst(mb_strtolower($e['givenname'][0] ?? ''));
                        $lname = mb_strtoupper($e['sn'][0] ?? '');
                        $display = trim($e['displayname'][0] ?? '') ?: trim("$fname $lname") ?: $uid;

                        $people[$mail] = [
                            'name'  => $display,
                            'email' => $mail,
                            'uid'   => $uid,
                        ];
                    }
                }
            }
            ldap_close($conn);
        }
    }

    usort($people, fn($a, $b) => strcmp($a['name'], $b['name']));
    return array_values($people);
}

// ── Log ───────────────────────────────────────────────────────
$logFile = dirname(__DIR__) . '/data/notif_log.json';

function load_log(string $f): array {
    if (!file_exists($f)) return [];
    $d = json_decode(file_get_contents($f), true);
    return is_array($d) ? array_reverse($d) : [];
}

function append_log(string $f, array $entry): void {
    $all = file_exists($f) ? (json_decode(file_get_contents($f), true) ?: []) : [];
    $all[] = $entry;
    $all   = array_slice($all, -200);
    $dir   = dirname($f);
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    file_put_contents($f, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

// ── Template email HTML ───────────────────────────────────────
function build_email_html(string $subject, string $body, string $senderName, string $senderEmail): string {
    $logo    = defined('APP_LOGO') ? APP_LOGO : '';
    $appName = defined('APP_NAME') ? APP_NAME : 'Portail';
    $bodyHtml     = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
    $senderHtml   = htmlspecialchars($senderName,  ENT_QUOTES, 'UTF-8');
    $senderMailHtml = htmlspecialchars($senderEmail, ENT_QUOTES, 'UTF-8');
    $subjectHtml  = htmlspecialchars($subject,   ENT_QUOTES, 'UTF-8');
    $appHtml      = htmlspecialchars($appName,   ENT_QUOTES, 'UTF-8');
    return <<<HTML
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f4f6fb;font-family:Arial,Helvetica,sans-serif">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6fb;padding:32px 16px">
<tr><td align="center">
<table cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.1)">
  <tr><td style="background:linear-gradient(135deg,#00297A 0%,#0042AD 100%);padding:28px 32px;text-align:center">
    <img src="{$logo}" alt="{$appHtml}" style="height:44px;width:auto;display:block;margin:0 auto">
  </td></tr>
  <tr><td style="padding:40px 36px">
    <h1 style="color:#0D1B3E;font-size:22px;font-weight:700;margin:0 0 24px;line-height:1.3">{$subjectHtml}</h1>
    <div style="color:#3A4D72;font-size:15px;line-height:1.8">{$bodyHtml}</div>
    <div style="margin-top:36px;padding-top:24px;border-top:1px solid #e5e7eb;font-size:13px;color:#7A90BB">
      Message envoyé par <strong style="color:#3A4D72">{$senderHtml}</strong>
      (<a href="mailto:{$senderMailHtml}" style="color:#0042AD">{$senderMailHtml}</a>)
      via le portail {$appHtml}.
    </div>
  </td></tr>
  <tr><td style="background:#F4F6FB;padding:18px 32px;text-align:center;border-top:1px solid #e5e7eb">
    <p style="margin:0;font-size:12px;color:#9CA3AF">{$appHtml} — Vous pouvez répondre directement à cet email.</p>
  </td></tr>
</table>
</td></tr>
</table>
</body></html>
HTML;
}

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['notif_csrf'])) {
    $_SESSION['notif_csrf'] = bin2hex(random_bytes(16));
}
$csrf      = $_SESSION['notif_csrf'];
$flash     = '';
$flashType = 'success';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $flash = 'Token CSRF invalide.'; $flashType = 'error';
    } else {
        $subject = trim($_POST['subject'] ?? '');
        $body    = trim($_POST['body']    ?? '');

        // Destinataires depuis le champ caché du tag-input
        $recipients = [];
        foreach (preg_split('/[\s,;]+/', $_POST['recipients'] ?? '') as $e) {
            $e = trim($e);
            if (filter_var($e, FILTER_VALIDATE_EMAIL)) $recipients[] = $e;
        }
        $recipients = array_values(array_unique($recipients));

        if (!$subject) {
            $flash = 'L\'objet est obligatoire.'; $flashType = 'error';
        } elseif (!$body) {
            $flash = 'Le message est obligatoire.'; $flashType = 'error';
        } elseif (empty($recipients)) {
            $flash = 'Ajoutez au moins un destinataire.'; $flashType = 'error';
        } elseif (!$userEmail) {
            $flash = 'Votre email SSO est introuvable — impossible d\'envoyer.'; $flashType = 'error';
        } elseif (!defined('SMTP_HOST') || SMTP_HOST === '') {
            $flash = 'Serveur SMTP non configuré dans config.php.'; $flashType = 'error';
        } else {
            try {
                // De : l'utilisateur connecté (SSO)
                $mailer = new SmtpMailer(
                    SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS,
                    $userEmail,
                    $userName
                );
                $html   = build_email_html($subject, $body, $userName, $userEmail);
                $errors = $mailer->send($recipients, $subject, $html);

                $sentOk   = count($recipients) - count($errors);
                $sentFail = count($errors);

                append_log($logFile, [
                    'id'           => bin2hex(random_bytes(6)),
                    'date'         => time(),
                    'sender'       => $userName,
                    'sender_email' => $userEmail,
                    'subject'      => $subject,
                    'preview'      => mb_substr($body, 0, 100),
                    'recipients'   => $recipients,
                    'sent'         => $sentOk,
                    'errors'       => $errors,
                ]);

                if ($sentFail === 0) {
                    $n = $sentOk;
                    $flash = "$n notification" . ($n > 1 ? 's' : '') . " envoyée" . ($n > 1 ? 's' : '') . " avec succès.";
                } elseif ($sentOk === 0) {
                    $flash = 'Aucun envoi réussi. Vérifiez la configuration SMTP.';
                    $flashType = 'error';
                } else {
                    $flash = "$sentOk réussi" . ($sentOk > 1 ? 's' : '') . ", $sentFail échec" . ($sentFail > 1 ? 's' : '') . ".";
                    $flashType = 'warning';
                }

                $_SESSION['notif_flash'] = [$flash, $flashType];
                header('Location: index.php?tab=log');
                exit;

            } catch (RuntimeException $e) {
                $flash = 'Erreur SMTP : ' . $e->getMessage();
                $flashType = 'error';
            }
        }
    }
}

if (!$flash && !empty($_SESSION['notif_flash'])) {
    [$flash, $flashType] = $_SESSION['notif_flash'];
    unset($_SESSION['notif_flash']);
}

$directory = get_sso_directory();
$log       = load_log($logFile);
$activeTab = $_GET['tab'] ?? 'compose';
$smtpOk    = defined('SMTP_HOST') && SMTP_HOST !== '';

function notif_initials(array $u): string {
    return strtoupper(($u['firstname'][0] ?? '') . ($u['lastname'][0] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications — <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:       #0042AD;
            --blue-deep:  #00297A;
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
            --tr:         0.2s cubic-bezier(0.4,0,0.2,1);
            --green:      #16a34a;
            --red:        #dc2626;
            --orange:     #d97706;
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family:'Figtree',sans-serif; background:var(--bg); color:var(--text); min-height:100vh; }
        body::before {
            content:''; position:fixed; inset:0;
            background:radial-gradient(ellipse 80% 60% at 50% -10%,rgba(0,66,173,.07) 0%,transparent 70%);
            pointer-events:none; z-index:0;
        }

        /* Header */
        .header {
            position:sticky; top:0; z-index:100;
            background:rgba(255,255,255,.9);
            backdrop-filter:blur(20px) saturate(180%);
            border-bottom:1px solid var(--border);
            padding:0 clamp(1.5rem,5vw,3rem);
        }
        .header-inner { max-width:1000px; margin:0 auto; height:64px; display:flex; align-items:center; justify-content:space-between; gap:1rem; }
        .header-left  { display:flex; align-items:center; gap:1rem; }
        .header-logo img { height:38px; width:auto; }
        .breadcrumb { display:flex; align-items:center; gap:.5rem; font-size:.8125rem; color:var(--text-light); }
        .breadcrumb a { color:var(--blue); text-decoration:none; font-weight:500; }
        .breadcrumb a:hover { text-decoration:underline; }
        .header-right { display:flex; align-items:center; gap:.875rem; }
        .user-chip { display:flex; align-items:center; gap:.5rem; background:var(--white); border:1px solid var(--border); border-radius:999px; padding:.3rem .875rem .3rem .3rem; box-shadow:var(--shadow-sm); }
        .user-avatar { width:30px; height:30px; border-radius:50%; background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; font-weight:700; font-size:.7rem; display:flex; align-items:center; justify-content:center; }
        .user-name { font-size:.8125rem; font-weight:500; }
        .btn-logout { display:flex; align-items:center; gap:.35rem; padding:.45rem .875rem; background:transparent; border:1px solid var(--border); border-radius:999px; font-family:'Figtree',sans-serif; font-size:.8rem; font-weight:500; color:var(--text-mid); text-decoration:none; transition:all var(--tr); }
        .btn-logout:hover { background:#FEF2F2; border-color:#FCA5A5; color:var(--red); }

        /* Page */
        .main { position:relative; z-index:1; max-width:1000px; margin:0 auto; padding:2.5rem clamp(1.5rem,5vw,3rem) 4rem; }
        .hero-eyebrow { font-size:.75rem; font-weight:700; letter-spacing:.12em; text-transform:uppercase; color:var(--blue); margin-bottom:.5rem; }
        .hero-title { font-family:'Playfair Display',serif; font-size:clamp(1.75rem,3.5vw,2.5rem); font-weight:700; color:var(--text); margin-bottom:1.75rem; }

        /* Flash */
        .flash { display:flex; align-items:flex-start; gap:.75rem; padding:.875rem 1.25rem; border-radius:10px; margin-bottom:1.5rem; font-size:.875rem; font-weight:500; animation:fadeD .3s ease both; }
        @keyframes fadeD { from{opacity:0;transform:translateY(-6px)} to{opacity:1;transform:none} }
        .flash svg { flex-shrink:0; margin-top:.1rem; }
        .flash.success { background:#f0fdf4; color:var(--green); border:1px solid #bbf7d0; }
        .flash.error   { background:#fef2f2; color:var(--red);   border:1px solid #fecaca; }
        .flash.warning { background:#fffbeb; color:var(--orange); border:1px solid #fde68a; }

        /* Tabs */
        .tabs { display:flex; border-bottom:2px solid var(--border); margin-bottom:2rem; }
        .tab-btn { display:flex; align-items:center; gap:.45rem; padding:.75rem 1.5rem; font-size:.875rem; font-weight:600; color:var(--text-light); cursor:pointer; background:none; border:none; border-bottom:2px solid transparent; margin-bottom:-2px; transition:all var(--tr); font-family:'Figtree',sans-serif; }
        .tab-btn:hover { color:var(--blue); }
        .tab-btn.active { color:var(--blue); border-bottom-color:var(--blue); }
        .tab-badge { background:rgba(0,66,173,.1); color:var(--blue); font-size:.65rem; font-weight:700; padding:.1rem .4rem; border-radius:999px; }
        .tab-content { display:none; }
        .tab-content.active { display:block; }

        /* Compose card — style email client */
        .compose-card {
            background:var(--white); border:1px solid var(--border);
            border-radius:var(--radius); box-shadow:var(--shadow-md); overflow:hidden;
        }
        .compose-card-header {
            background:linear-gradient(135deg,var(--blue-deep) 0%,var(--blue) 100%);
            padding:1.25rem 1.75rem; display:flex; align-items:center; gap:.75rem;
        }
        .compose-card-header h2 { color:#fff; font-size:1rem; font-weight:600; }

        /* Champs du formulaire style email */
        .email-field {
            display:flex; align-items:flex-start; gap:0;
            border-bottom:1px solid var(--border);
        }
        .email-field:last-of-type { border-bottom:none; }
        .email-field-label {
            width:80px; padding:1rem 1rem 1rem 1.75rem;
            font-size:.8125rem; font-weight:700; color:var(--text-light);
            text-transform:uppercase; letter-spacing:.06em; flex-shrink:0;
            line-height:1.5rem;
        }
        .email-field-value {
            flex:1; padding:.875rem 1rem;
        }

        /* Expéditeur (lecture seule) */
        .sender-pill {
            display:inline-flex; align-items:center; gap:.5rem;
            background:var(--bg); border:1px solid var(--border);
            border-radius:999px; padding:.3rem .875rem .3rem .3rem;
        }
        .sender-avatar {
            width:26px; height:26px; border-radius:50%;
            background:linear-gradient(135deg,var(--blue),var(--blue-deep));
            color:#fff; font-size:.65rem; font-weight:700;
            display:flex; align-items:center; justify-content:center; flex-shrink:0;
        }
        .sender-info { font-size:.8125rem; line-height:1.35; }
        .sender-name  { font-weight:600; color:var(--text); }
        .sender-email { color:var(--text-light); font-size:.75rem; }

        /* Tag input destinataires */
        .tag-input-wrap {
            display:flex; flex-wrap:wrap; gap:.375rem; align-items:center;
            min-height:2.5rem; position:relative;
        }
        .tag {
            display:inline-flex; align-items:center; gap:.35rem;
            background:rgba(0,66,173,.1); border:1px solid rgba(0,66,173,.2);
            border-radius:999px; padding:.25rem .75rem .25rem .6rem;
            font-size:.8125rem; font-weight:500; color:var(--blue); white-space:nowrap;
            animation:tagIn .15s ease both;
        }
        @keyframes tagIn { from{opacity:0;transform:scale(.85)} to{opacity:1;transform:none} }
        .tag-remove {
            cursor:pointer; width:16px; height:16px; border-radius:50%;
            background:rgba(0,66,173,.15); color:var(--blue);
            display:flex; align-items:center; justify-content:center;
            font-size:.65rem; flex-shrink:0; transition:all var(--tr);
        }
        .tag-remove:hover { background:var(--red); color:#fff; }
        .tag-input-field {
            border:none; outline:none; font-family:'Figtree',sans-serif;
            font-size:.875rem; color:var(--text); background:transparent;
            min-width:200px; flex:1; padding:.25rem 0;
        }
        .tag-input-field::placeholder { color:var(--text-light); }

        /* Dropdown suggestions */
        .suggestions-wrap { position:relative; flex:1; min-width:200px; }
        .suggestions-dropdown {
            position:absolute; top:100%; left:0; right:0; z-index:200;
            background:var(--white); border:1px solid var(--border);
            border-radius:var(--radius-sm); box-shadow:var(--shadow-md);
            max-height:260px; overflow-y:auto; margin-top:.25rem;
            display:none;
        }
        .suggestions-dropdown.open { display:block; }
        .suggestion-item {
            display:flex; align-items:center; gap:.75rem;
            padding:.65rem 1rem; cursor:pointer; transition:background var(--tr);
        }
        .suggestion-item:not(:last-child) { border-bottom:1px solid var(--border); }
        .suggestion-item:hover,
        .suggestion-item.focused { background:#EEF3FF; }
        .suggestion-avatar {
            width:30px; height:30px; border-radius:50%; flex-shrink:0;
            background:linear-gradient(135deg,var(--blue),var(--blue-deep));
            color:#fff; font-size:.7rem; font-weight:700;
            display:flex; align-items:center; justify-content:center;
        }
        .suggestion-name  { font-weight:600; font-size:.875rem; color:var(--text); }
        .suggestion-email { font-size:.75rem; color:var(--text-light); }
        .suggestion-sep { padding:.4rem 1rem; font-size:.7rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--text-light); background:var(--bg); border-bottom:1px solid var(--border); }

        /* Champ texte */
        .email-subject-input {
            width:100%; border:none; outline:none; font-family:'Figtree',sans-serif;
            font-size:.9375rem; font-weight:500; color:var(--text); background:transparent;
            padding:0;
        }
        .email-subject-input::placeholder { color:var(--text-light); }
        .email-body-textarea {
            width:100%; border:none; outline:none; resize:none;
            font-family:'Figtree',sans-serif; font-size:.9375rem; color:var(--text);
            background:transparent; line-height:1.75; min-height:220px; padding:0;
        }
        .email-body-textarea::placeholder { color:var(--text-light); }

        /* Footer carte */
        .compose-card-footer {
            padding:1rem 1.75rem; border-top:1px solid var(--border);
            display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem;
        }
        .btn-send {
            display:inline-flex; align-items:center; gap:.625rem;
            padding:.75rem 2rem; background:linear-gradient(135deg,var(--blue) 0%,var(--blue-deep) 100%);
            color:#fff; border:none; border-radius:10px;
            font-family:'Figtree',sans-serif; font-size:.9375rem; font-weight:700;
            cursor:pointer; transition:all var(--tr); box-shadow:0 4px 14px rgba(0,66,173,.35);
        }
        .btn-send:hover:not(:disabled) { transform:translateY(-1px); box-shadow:0 6px 20px rgba(0,66,173,.45); }
        .btn-send:disabled { opacity:.45; cursor:not-allowed; }
        .compose-hint { font-size:.8rem; color:var(--text-light); }

        /* Pas de config */
        .config-warn {
            display:flex; align-items:flex-start; gap:.875rem;
            background:#fffbeb; border:1px solid #fde68a; border-radius:var(--radius-sm);
            padding:1rem 1.25rem; margin-bottom:1.5rem; font-size:.875rem; color:#92400E;
        }
        .config-warn code { background:#fef3c7; padding:.1rem .35rem; border-radius:4px; font-size:.8rem; }

        /* Journal */
        .log-table { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); overflow:hidden; box-shadow:var(--shadow-sm); }
        .log-table table { width:100%; border-collapse:collapse; }
        .log-table thead th { background:var(--bg); padding:.65rem 1rem; text-align:left; font-size:.7rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--text-light); border-bottom:1px solid var(--border); }
        .log-table tbody tr:not(:last-child) td { border-bottom:1px solid var(--border); }
        .log-table tbody tr:hover { background:#fafbff; }
        .log-table td { padding:.8rem 1rem; font-size:.875rem; vertical-align:middle; }
        .log-subject { font-weight:600; }
        .log-preview { font-size:.78rem; color:var(--text-light); margin-top:.1rem; }
        .log-date { font-size:.8rem; color:var(--text-light); white-space:nowrap; }
        .badge-ok  { background:#dcfce7; color:#15803d; font-size:.7rem; font-weight:700; padding:.15rem .55rem; border-radius:999px; white-space:nowrap; }
        .badge-err { background:#fee2e2; color:#b91c1c; font-size:.7rem; font-weight:700; padding:.15rem .55rem; border-radius:999px; white-space:nowrap; }
        .badge-partial { background:#fef9c3; color:#854d0e; font-size:.7rem; font-weight:700; padding:.15rem .55rem; border-radius:999px; white-space:nowrap; }
        .log-recipients { font-size:.78rem; color:var(--text-light); }
        .log-empty { padding:3rem; text-align:center; color:var(--text-light); font-size:.875rem; }

        /* Footer */
        .footer { position:relative; z-index:1; border-top:1px solid var(--border); padding:1.25rem clamp(1.5rem,5vw,3rem); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; }
        .footer-copy { font-size:.75rem; color:var(--text-light); }
        .footer-version { font-size:.6875rem; color:var(--text-light); background:var(--bg); border:1px solid var(--border); border-radius:999px; padding:.2rem .6rem; }

        @media (max-width:600px) {
            .breadcrumb { display:none; }
            .email-field-label { width:60px; padding-left:1rem; }
        }
    </style>
</head>
<body>

<!-- Header -->
<header class="header">
    <div class="header-inner">
        <div class="header-left">
            <a href="/"><img src="<?= htmlspecialchars(APP_LOGO) ?>" alt="" style="height:38px" onerror="this.style.display='none'"></a>
            <nav class="breadcrumb">
                <a href="/">Portail</a>
                <span style="color:var(--border)">›</span>
                <span style="color:var(--text-mid);font-weight:600">Notifications</span>
            </nav>
        </div>
        <div class="header-right">
            <div class="user-chip">
                <div class="user-avatar"><?= htmlspecialchars(notif_initials($user)) ?></div>
                <span class="user-name"><?= htmlspecialchars($userName) ?></span>
            </div>
            <a href="/?logout=1" class="btn-logout">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                Déconnexion
            </a>
        </div>
    </div>
</header>

<main class="main">
    <p class="hero-eyebrow">Communication</p>
    <h1 class="hero-title">Notifications</h1>

    <?php if ($flash): ?>
    <div class="flash <?= $flashType ?>">
        <?php if ($flashType === 'success'): ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <?php elseif ($flashType === 'warning'): ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <?php else: ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?php endif; ?>
        <?= htmlspecialchars($flash) ?>
    </div>
    <?php endif; ?>

    <?php if (!$smtpOk): ?>
    <div class="config-warn">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <div>
            <strong>SMTP non configuré.</strong>
            Renseignez <code>SMTP_HOST</code> dans <code>config.php</code> pour activer l'envoi.
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$userEmail): ?>
    <div class="config-warn">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <div>
            <strong>Email SSO introuvable.</strong>
            Votre compte SSO ne renvoie pas d'adresse email. Vérifiez le scope <code>email</code> dans la config SSO Synology.
        </div>
    </div>
    <?php endif; ?>

    <!-- Onglets -->
    <div class="tabs">
        <button class="tab-btn <?= $activeTab==='compose'?'active':'' ?>" data-tab="compose">
            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
            Nouveau message
        </button>
        <button class="tab-btn <?= $activeTab==='log'?'active':'' ?>" data-tab="log">
            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            Journal
            <?php if ($log): ?><span class="tab-badge"><?= count($log) ?></span><?php endif; ?>
        </button>
    </div>

    <!-- ═══════════ COMPOSER ═══════════ -->
    <div class="tab-content <?= $activeTab==='compose'?'active':'' ?>" data-tab="compose">

        <!-- Données annuaire pour JS -->
        <script>
        const DIRECTORY = <?= json_encode($directory, JSON_UNESCAPED_UNICODE) ?>;
        </script>

        <div class="compose-card">
            <div class="compose-card-header">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="rgba(255,255,255,.7)" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                <h2>Nouveau message</h2>
            </div>

            <form method="POST" action="index.php" id="compose-form">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                <!-- Champ caché rempli par le JS -->
                <input type="hidden" name="recipients" id="recipients-hidden">

                <!-- De -->
                <div class="email-field">
                    <div class="email-field-label">De</div>
                    <div class="email-field-value">
                        <div class="sender-pill">
                            <div class="sender-avatar"><?= htmlspecialchars(notif_initials($user)) ?></div>
                            <div class="sender-info">
                                <div class="sender-name"><?= htmlspecialchars($userName) ?></div>
                                <div class="sender-email"><?= htmlspecialchars($userEmail ?: 'Email non disponible via SSO') ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- À -->
                <div class="email-field" style="align-items:flex-start">
                    <div class="email-field-label" style="padding-top:1.1rem">À</div>
                    <div class="email-field-value" style="padding-top:.75rem;padding-bottom:.75rem">
                        <div class="tag-input-wrap" id="tag-wrap">
                            <div class="suggestions-wrap">
                                <input type="text" class="tag-input-field" id="tag-field"
                                       placeholder="Nom ou email — suggestions depuis l'annuaire SSO…"
                                       autocomplete="off">
                                <div class="suggestions-dropdown" id="suggestions-dropdown"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Objet -->
                <div class="email-field">
                    <div class="email-field-label">Objet</div>
                    <div class="email-field-value">
                        <input type="text" class="email-subject-input" name="subject" required
                               placeholder="Objet du message…"
                               value="<?= htmlspecialchars($_POST['subject'] ?? '') ?>">
                    </div>
                </div>

                <!-- Message -->
                <div class="email-field" style="border-bottom:none">
                    <div class="email-field-label" style="padding-top:1.25rem">Message</div>
                    <div class="email-field-value" style="padding-top:1.25rem">
                        <textarea class="email-body-textarea" name="body" required
                                  placeholder="Rédigez votre message ici…"><?= htmlspecialchars($_POST['body'] ?? '') ?></textarea>
                    </div>
                </div>

                <!-- Footer -->
                <div class="compose-card-footer">
                    <button type="submit" class="btn-send" id="btn-send" <?= (!$smtpOk || !$userEmail) ? 'disabled' : '' ?>>
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                        Envoyer
                    </button>
                    <span class="compose-hint" id="compose-hint">
                        <?php if (empty($directory)): ?>
                            Annuaire SSO non disponible — saisissez les emails manuellement.
                        <?php else: ?>
                            <?= count($directory) ?> membre<?= count($directory)>1?'s':'' ?> dans l'annuaire SSO
                        <?php endif; ?>
                    </span>
                </div>
            </form>
        </div>
    </div>

    <!-- ═══════════ JOURNAL ═══════════ -->
    <div class="tab-content <?= $activeTab==='log'?'active':'' ?>" data-tab="log">
        <?php if (empty($log)): ?>
        <div class="log-empty">
            <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" style="color:var(--text-light)"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            <p style="margin-top:.75rem">Aucune notification envoyée pour l'instant.</p>
        </div>
        <?php else: ?>
        <div class="log-table">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>De</th>
                        <th>Message</th>
                        <th>Destinataires</th>
                        <th>Statut</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($log as $e): ?>
                <tr>
                    <td class="log-date">
                        <?= date('d/m/Y', $e['date']) ?><br>
                        <span style="font-size:.7rem"><?= date('H\hi', $e['date']) ?></span>
                    </td>
                    <td style="font-size:.8125rem">
                        <strong><?= htmlspecialchars($e['sender']) ?></strong><br>
                        <small style="color:var(--text-light)"><?= htmlspecialchars($e['sender_email'] ?? '') ?></small>
                    </td>
                    <td>
                        <div class="log-subject"><?= htmlspecialchars($e['subject']) ?></div>
                        <?php if (!empty($e['preview'])): ?>
                        <div class="log-preview"><?= htmlspecialchars(mb_substr($e['preview'],0,80)) ?>…</div>
                        <?php endif; ?>
                    </td>
                    <td class="log-recipients">
                        <?php
                        $recips = $e['recipients'] ?? [];
                        echo htmlspecialchars(implode(', ', array_slice($recips, 0, 2)));
                        if (count($recips) > 2) echo ' <em>+' . (count($recips)-2) . '</em>';
                        ?>
                    </td>
                    <td>
                        <?php
                        $ok  = $e['sent'] ?? 0;
                        $err = count($e['errors'] ?? []);
                        $tot = count($e['recipients'] ?? []);
                        if ($err === 0): ?>
                        <span class="badge-ok"><?= $ok ?> envoyé<?= $ok>1?'s':'' ?></span>
                        <?php elseif ($ok === 0): ?>
                        <span class="badge-err"><?= $err ?> échec<?= $err>1?'s':'' ?></span>
                        <?php else: ?>
                        <span class="badge-partial"><?= $ok ?>/<?= $tot ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

</main>

<footer class="footer">
    <span class="footer-copy">&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> &mdash; Tous droits réservés</span>
    <span class="footer-version">v<?= APP_VERSION ?></span>
</footer>

<script>
// ── Tabs ────────────────────────────────────────────────────
document.querySelectorAll('.tab-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        const t = btn.dataset.tab;
        document.querySelectorAll('.tab-btn,.tab-content').forEach(el => el.classList.remove('active'));
        btn.classList.add('active');
        document.querySelector(`.tab-content[data-tab="${t}"]`)?.classList.add('active');
        history.replaceState(null,'','?tab='+t);
    });
});

// ── Tag input avec autocomplétion LDAP/SSO ──────────────────
(function() {
    const wrap       = document.getElementById('tag-wrap');
    const field      = document.getElementById('tag-field');
    const dropdown   = document.getElementById('suggestions-dropdown');
    const hidden     = document.getElementById('recipients-hidden');
    const btnSend    = document.getElementById('btn-send');
    const hintEl     = document.getElementById('compose-hint');

    let tags  = [];   // [{name, email}]
    let focus = -1;

    function initials(name) {
        return name.trim().split(/\s+/).slice(0,2).map(w => w[0]?.toUpperCase()||'').join('');
    }

    function renderTags() {
        // Supprimer les anciens tags
        wrap.querySelectorAll('.tag').forEach(el => el.remove());

        // Réinsérer avant le champ
        const suggWrap = wrap.querySelector('.suggestions-wrap');
        tags.forEach(t => {
            const tag = document.createElement('div');
            tag.className = 'tag';
            tag.innerHTML = `<span>${t.name || t.email}</span>
                <span class="tag-remove" data-email="${t.email}">✕</span>`;
            tag.querySelector('.tag-remove').addEventListener('click', () => removeTag(t.email));
            wrap.insertBefore(tag, suggWrap);
        });

        hidden.value = tags.map(t => t.email).join(',');
        updateHint();
    }

    function addTag(email, name) {
        email = email.trim().toLowerCase();
        if (!email || tags.find(t => t.email === email)) return;
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return;
        tags.push({ email, name: name || email });
        field.value = '';
        renderTags();
        closeDropdown();
    }

    function removeTag(email) {
        tags = tags.filter(t => t.email !== email);
        renderTags();
    }

    function updateHint() {
        if (tags.length > 0) {
            hintEl.textContent = tags.length + ' destinataire' + (tags.length > 1 ? 's' : '');
        } else {
            const n = DIRECTORY.length;
            hintEl.textContent = n > 0
                ? n + ' membre' + (n > 1 ? 's' : '') + ' dans l\'annuaire SSO'
                : 'Annuaire SSO non disponible — saisissez les emails manuellement.';
        }
    }

    function closeDropdown() {
        dropdown.classList.remove('open');
        dropdown.innerHTML = '';
        focus = -1;
    }

    function showSuggestions(query) {
        query = query.trim().toLowerCase();
        if (query.length < 1) { closeDropdown(); return; }

        const already = new Set(tags.map(t => t.email));

        // Filtrer l'annuaire
        const matches = DIRECTORY.filter(p => {
            if (already.has(p.email)) return false;
            return p.name.toLowerCase().includes(query) || p.email.toLowerCase().includes(query);
        }).slice(0, 8);

        // Si email tapé complet, proposer ajout direct
        const isEmail = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(query);

        if (matches.length === 0 && !isEmail) { closeDropdown(); return; }

        dropdown.innerHTML = '';

        if (matches.length > 0) {
            const sep = document.createElement('div');
            sep.className = 'suggestion-sep';
            sep.textContent = 'Membres SSO';
            dropdown.appendChild(sep);

            matches.forEach((p, i) => {
                const item = document.createElement('div');
                item.className = 'suggestion-item';
                item.dataset.index = i;
                item.innerHTML = `
                    <div class="suggestion-avatar">${initials(p.name)}</div>
                    <div>
                        <div class="suggestion-name">${escHtml(p.name)}</div>
                        <div class="suggestion-email">${escHtml(p.email)}</div>
                    </div>`;
                item.addEventListener('mousedown', e => { e.preventDefault(); addTag(p.email, p.name); });
                dropdown.appendChild(item);
            });
        }

        if (isEmail && !already.has(query)) {
            if (matches.length > 0) {
                const sep2 = document.createElement('div');
                sep2.className = 'suggestion-sep';
                sep2.textContent = 'Email manuel';
                dropdown.appendChild(sep2);
            }
            const item = document.createElement('div');
            item.className = 'suggestion-item';
            item.innerHTML = `
                <div class="suggestion-avatar" style="background:#6b7280">✉</div>
                <div>
                    <div class="suggestion-name">Ajouter « ${escHtml(query)} »</div>
                    <div class="suggestion-email">Email non présent dans l'annuaire</div>
                </div>`;
            item.addEventListener('mousedown', e => { e.preventDefault(); addTag(query, query); });
            dropdown.appendChild(item);
        }

        dropdown.classList.add('open');
        focus = -1;
    }

    function escHtml(s) {
        return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    // Événements clavier
    field.addEventListener('input', () => showSuggestions(field.value));
    field.addEventListener('blur', () => setTimeout(closeDropdown, 150));

    field.addEventListener('keydown', e => {
        const items = dropdown.querySelectorAll('.suggestion-item');

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            focus = Math.min(focus + 1, items.length - 1);
            items.forEach((el, i) => el.classList.toggle('focused', i === focus));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            focus = Math.max(focus - 1, -1);
            items.forEach((el, i) => el.classList.toggle('focused', i === focus));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (focus >= 0 && items[focus]) {
                items[focus].dispatchEvent(new MouseEvent('mousedown'));
            } else {
                const v = field.value.trim();
                if (v) addTag(v, v);
            }
        } else if (e.key === 'Backspace' && !field.value && tags.length) {
            removeTag(tags[tags.length - 1].email);
        } else if ((e.key === ',' || e.key === ';') && field.value) {
            e.preventDefault();
            addTag(field.value.trim(), field.value.trim());
        }
    });

    // Valider avant soumission
    document.getElementById('compose-form').addEventListener('submit', e => {
        // Si champ encore rempli → l'ajouter
        if (field.value.trim()) addTag(field.value.trim(), field.value.trim());
        if (tags.length === 0) {
            e.preventDefault();
            field.focus();
            field.style.outline = '2px solid var(--red)';
            setTimeout(() => field.style.outline = '', 2000);
        }
    });

    renderTags();
})();
</script>
</body>
</html>
