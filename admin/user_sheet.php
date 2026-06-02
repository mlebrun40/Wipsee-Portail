<?php
// ============================================================
//  Fiche d'accès utilisateur — Impression / PDF
//  Usage unique : les données sont en session et expirent
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';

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
    http_response_code(403); die('Accès refusé');
}

// ── Récupérer les données de session ─────────────────────────
$token = trim($_GET['token'] ?? '');
$key   = 'sheet_' . $token;

if (!$token || !isset($_SESSION[$key])) {
    ?><!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Fiche expirée</title></head>
    <body style="font-family:sans-serif;text-align:center;padding:4rem;background:#f4f6fb">
    <h2 style="color:#dc2626">Fiche expirée ou introuvable</h2>
    <p style="margin-top:1rem">La fiche n'est disponible qu'immédiatement après la création du compte.</p>
    <p style="margin-top:.75rem"><a href="users.php" style="color:#0042AD">← Retour à la gestion des utilisateurs</a></p>
    </body></html>
    <?php
    exit;
}

$d = $_SESSION[$key];
$fullName = trim(htmlspecialchars($d['fname']) . ' ' . mb_strtoupper(htmlspecialchars($d['lname'])));
$uid      = htmlspecialchars($d['uid']);
$email    = htmlspecialchars($d['email']);
$password = htmlspecialchars($d['password']);
$groups   = implode(', ', array_map('htmlspecialchars', $d['groups'] ?? []));
$createdAt= date('d/m/Y à H\hi', $d['created'] ?? time());
$portalUrl= defined('APP_URL') ? APP_URL : 'https://portail.wipseeconnect.eu';
$logo     = defined('APP_LOGO') ? APP_LOGO : '';
$appName  = defined('APP_NAME') ? APP_NAME : 'Maison de l\'Europe Wipsee 40';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fiche d'accès — <?= $fullName ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        /* ── Écran ──────────────────────────────────────────── */
        * { box-sizing:border-box; margin:0; padding:0; }

        body {
            font-family:'Figtree',sans-serif;
            background:#e5e7eb;
            min-height:100vh;
            display:flex;
            flex-direction:column;
            align-items:center;
            padding:2rem 1rem 3rem;
            gap:1.5rem;
        }

        /* Barre d'actions (écran seulement) */
        .screen-bar {
            display:flex;
            align-items:center;
            justify-content:space-between;
            flex-wrap:wrap;
            gap:1rem;
            width:100%;
            max-width:800px;
            background:#fff;
            border-radius:12px;
            padding:1rem 1.5rem;
            box-shadow:0 2px 8px rgba(0,0,0,.08);
        }
        .screen-bar-left  { font-size:.875rem; color:#6b7280; }
        .screen-bar-left strong { color:#111827; }
        .screen-bar-actions { display:flex; gap:.625rem; }

        .btn-print {
            display:inline-flex; align-items:center; gap:.45rem;
            padding:.65rem 1.375rem;
            background:linear-gradient(135deg,#0042AD,#00297A);
            color:#fff; border:none; border-radius:8px;
            font-family:'Figtree',sans-serif; font-size:.875rem; font-weight:700;
            cursor:pointer; text-decoration:none; transition:all .2s;
            box-shadow:0 3px 10px rgba(0,66,173,.3);
        }
        .btn-print:hover { transform:translateY(-1px); box-shadow:0 5px 16px rgba(0,66,173,.4); }

        .btn-back {
            display:inline-flex; align-items:center; gap:.4rem;
            padding:.65rem 1rem; background:#f3f4f6; border:1px solid #e5e7eb;
            border-radius:8px; font-family:'Figtree',sans-serif; font-size:.875rem;
            font-weight:600; color:#374151; text-decoration:none; transition:all .2s;
        }
        .btn-back:hover { background:#e5e7eb; }

        /* ── Fiche (A4 simulé) ──────────────────────────────── */
        .sheet {
            width:100%;
            max-width:800px;
            background:#fff;
            border-radius:16px;
            overflow:hidden;
            box-shadow:0 8px 40px rgba(0,0,0,.18);
        }

        /* En-tête bleu EU */
        .sheet-header {
            background:linear-gradient(135deg, #00297A 0%, #0042AD 60%, #1a5fc8 100%);
            padding:2rem 2.5rem;
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:1rem;
        }
        .sheet-header-left {}
        .sheet-logo { height:48px; width:auto; display:block; }
        .sheet-logo-fallback {
            font-family:'Playfair Display',serif;
            font-size:1.25rem; font-weight:700; color:#fff;
        }
        .sheet-header-right { text-align:right; }
        .sheet-type {
            font-size:.65rem; font-weight:700; letter-spacing:.15em;
            text-transform:uppercase; color:rgba(255,255,255,.6); margin-bottom:.375rem;
        }
        .sheet-title {
            font-family:'Playfair Display',serif;
            font-size:1.5rem; font-weight:700; color:#fff; line-height:1.2;
        }
        .sheet-subtitle { font-size:.8125rem; color:rgba(255,255,255,.7); margin-top:.25rem; }

        /* Bande dorée */
        .sheet-gold-bar {
            height:4px;
            background:linear-gradient(90deg, #F0C130 0%, #FFD95C 50%, #F0C130 100%);
        }

        /* Nom en grand */
        .sheet-name-block {
            padding:1.75rem 2.5rem 1.25rem;
            border-bottom:1px solid #f3f4f6;
        }
        .sheet-name-label {
            font-size:.7rem; font-weight:700; letter-spacing:.12em;
            text-transform:uppercase; color:#9ca3af; margin-bottom:.375rem;
        }
        .sheet-name {
            font-family:'Playfair Display',serif;
            font-size:2rem; font-weight:700; color:#0D1B3E;
            line-height:1.1;
        }

        /* Grille identifiants */
        .sheet-body { padding:1.5rem 2.5rem; }

        .credentials-grid {
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:1rem;
            margin-bottom:1.5rem;
        }

        .cred-item {
            background:#F8FAFF;
            border:1px solid rgba(0,66,173,.1);
            border-radius:10px;
            padding:1rem 1.25rem;
        }
        .cred-item.full { grid-column:1 / -1; }
        .cred-item.password-item {
            background:linear-gradient(135deg, rgba(240,193,48,.08), rgba(240,193,48,.03));
            border-color:rgba(240,193,48,.35);
        }

        .cred-label {
            font-size:.68rem; font-weight:700; letter-spacing:.1em;
            text-transform:uppercase; color:#9ca3af; margin-bottom:.375rem;
            display:flex; align-items:center; gap:.375rem;
        }
        .cred-label svg { flex-shrink:0; }
        .cred-value {
            font-size:1rem; font-weight:700; color:#0D1B3E;
            word-break:break-all; line-height:1.3;
        }
        .cred-value.password-val {
            font-size:1.25rem; letter-spacing:.08em;
            color:#7A5A00; font-family:'Figtree',monospace;
        }
        .cred-value.mono { font-family:'Courier New',monospace; font-size:.9375rem; }

        /* Séparateur */
        .sheet-divider {
            height:1px; background:#f3f4f6;
            margin:1.25rem 0;
        }

        /* Instructions */
        .instructions {
            background:#f0fdf4;
            border:1px solid #bbf7d0;
            border-radius:10px;
            padding:1rem 1.25rem;
            margin-bottom:1.5rem;
        }
        .instructions-title {
            font-size:.75rem; font-weight:700; letter-spacing:.08em;
            text-transform:uppercase; color:#15803d; margin-bottom:.625rem;
            display:flex; align-items:center; gap:.375rem;
        }
        .instructions ol {
            padding-left:1.25rem;
            display:flex; flex-direction:column; gap:.375rem;
        }
        .instructions li { font-size:.8125rem; color:#166534; line-height:1.5; }
        .instructions li strong { color:#14532d; }

        /* Footer */
        .sheet-footer {
            background:#F4F6FB;
            border-top:1px solid #e5e7eb;
            padding:1rem 2.5rem;
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:1rem;
            flex-wrap:wrap;
        }
        .sheet-footer-left  { font-size:.75rem; color:#9ca3af; }
        .sheet-footer-right {
            display:flex; align-items:center; gap:.5rem;
            font-size:.75rem; font-weight:700; color:#dc2626;
            background:#fef2f2; border:1px solid #fecaca;
            border-radius:999px; padding:.25rem .75rem;
        }

        /* Stars EU décoratives */
        .eu-stars {
            display:flex; gap:.375rem; align-items:center;
            opacity:.4;
        }
        .eu-stars span { color:#F0C130; font-size:.875rem; }

        /* ── Print ──────────────────────────────────────────── */
        @media print {
            body {
                background:#fff !important;
                padding:0 !important;
                display:block !important;
            }
            .screen-bar, .no-print { display:none !important; }
            .sheet {
                box-shadow:none !important;
                border-radius:0 !important;
                max-width:100% !important;
                width:100% !important;
                break-inside:avoid;
            }
            .sheet-header { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
            .sheet-gold-bar { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
            .cred-item { break-inside:avoid; }
        }

        @page {
            size: A4;
            margin: 15mm;
        }
    </style>
</head>
<body>

<!-- Barre d'actions (écran uniquement) -->
<div class="screen-bar no-print">
    <div class="screen-bar-left">
        Fiche de <strong><?= $fullName ?></strong> &mdash;
        Générée le <?= $createdAt ?>
    </div>
    <div class="screen-bar-actions">
        <a href="users.php" class="btn-back">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
            Retour
        </a>
        <button class="btn-print" onclick="window.print()">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            Imprimer / Enregistrer en PDF
        </button>
    </div>
</div>

<!-- FICHE -->
<div class="sheet">

    <!-- En-tête -->
    <div class="sheet-header">
        <div class="sheet-header-left">
            <?php if ($logo): ?>
            <img src="<?= htmlspecialchars($logo) ?>" alt="<?= htmlspecialchars($appName) ?>"
                 class="sheet-logo" onerror="this.style.display='none';this.nextElementSibling.style.display='block'">
            <span class="sheet-logo-fallback" style="display:none"><?= htmlspecialchars($appName) ?></span>
            <?php else: ?>
            <span class="sheet-logo-fallback"><?= htmlspecialchars($appName) ?></span>
            <?php endif; ?>
        </div>
        <div class="sheet-header-right">
            <p class="sheet-type">Document officiel</p>
            <p class="sheet-title">Fiche d'accès</p>
            <p class="sheet-subtitle">Portail numérique associatif</p>
        </div>
    </div>

    <!-- Bande dorée -->
    <div class="sheet-gold-bar"></div>

    <!-- Nom -->
    <div class="sheet-name-block">
        <p class="sheet-name-label">Titulaire du compte</p>
        <p class="sheet-name"><?= $fullName ?></p>
    </div>

    <!-- Corps -->
    <div class="sheet-body">

        <div class="credentials-grid">

            <!-- Identifiant -->
            <div class="cred-item">
                <div class="cred-label">
                    <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2.5"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    Identifiant
                </div>
                <div class="cred-value mono"><?= $uid ?></div>
            </div>

            <!-- Email -->
            <div class="cred-item">
                <div class="cred-label">
                    <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2.5"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    Adresse email
                </div>
                <div class="cred-value mono" style="font-size:.875rem"><?= $email ?></div>
            </div>

            <!-- Mot de passe -->
            <div class="cred-item password-item full">
                <div class="cred-label" style="color:#92400E">
                    <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#92400E" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                    Mot de passe
                </div>
                <div class="cred-value password-val"><?= $password ?></div>
            </div>

            <!-- Accès portail -->
            <div class="cred-item full">
                <div class="cred-label">
                    <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 014 10 15.3 15.3 0 01-4 10 15.3 15.3 0 01-4-10 15.3 15.3 0 014-10z"/></svg>
                    Adresse du portail
                </div>
                <div class="cred-value mono" style="font-size:.9rem;color:#0042AD"><?= htmlspecialchars($portalUrl) ?></div>
            </div>

            <?php if ($groups): ?>
            <!-- Groupes -->
            <div class="cred-item full">
                <div class="cred-label">
                    <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="2.5"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
                    Groupes assignés
                </div>
                <div class="cred-value" style="font-size:.875rem"><?= $groups ?></div>
            </div>
            <?php endif; ?>

        </div>

        <!-- Instructions -->
        <div class="instructions">
            <div class="instructions-title">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                Première connexion
            </div>
            <ol>
                <li>Ouvrez votre navigateur et rendez-vous sur <strong><?= htmlspecialchars($portalUrl) ?></strong></li>
                <li>Cliquez sur <strong>Se connecter avec le SSO</strong></li>
                <li>Saisissez votre identifiant <strong><?= $uid ?></strong> et le mot de passe ci-dessus</li>
                <li>Conservez ce document en lieu sûr et changez votre mot de passe lors de la première connexion</li>
            </ol>
        </div>

        <div class="sheet-divider"></div>

        <p style="font-size:.75rem;color:#9ca3af;text-align:center">
            Compte créé le <?= $createdAt ?> &mdash; <?= htmlspecialchars($appName) ?>
        </p>

    </div>

    <!-- Footer -->
    <div class="sheet-footer">
        <div class="sheet-footer-left">
            <?= htmlspecialchars($appName) ?> &mdash; Portail v<?= APP_VERSION ?>
        </div>
        <div class="eu-stars" aria-hidden="true">
            <span>★</span><span>★</span><span>★</span><span>★</span><span>★</span>
            <span>★</span><span>★</span><span>★</span><span>★</span><span>★</span>
            <span>★</span><span>★</span>
        </div>
        <div class="sheet-footer-right">
            <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
            CONFIDENTIEL
        </div>
    </div>

</div><!-- /sheet -->

<script>
// Déclencher l'impression automatiquement si paramètre ?autoprint
if (new URLSearchParams(location.search).get('autoprint') === '1') {
    setTimeout(() => window.print(), 600);
}
</script>
</body>
</html>
