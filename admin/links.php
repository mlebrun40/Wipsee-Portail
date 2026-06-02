<?php
// ============================================================
//  Administration — Gestion des liens du portail
//  Accès réservé aux membres de ADMIN_GROUPS
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';

// ── Auth ──────────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL);
    exit;
}

$user = $_SESSION['user'];

// ── Vérification admin ────────────────────────────────────────
$adminGroups = defined('ADMIN_GROUPS') ? ADMIN_GROUPS : ['administrators', 'admin'];
$isAdmin = false;
foreach ($adminGroups as $g) {
    if (in_array($g, $user['groups'] ?? [], true)) { $isAdmin = true; break; }
}

if (!$isAdmin) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Accès refusé</title>
    <style>body{font-family:sans-serif;text-align:center;padding:4rem;background:#f4f6fb}
    h1{color:#dc2626}a{color:#0042ad}</style></head>
    <body><h1>403 — Accès refusé</h1><p>Cette page est réservée aux administrateurs.</p>
    <p><a href="/">← Retour au portail</a></p></body></html>';
    exit;
}

// ── Données ───────────────────────────────────────────────────
$linksFile = dirname(__DIR__) . '/data/links.json';

function load_admin_links(string $file): array
{
    if (file_exists($file)) {
        $d = json_decode(file_get_contents($file), true);
        if (is_array($d) && !empty($d)) return array_values($d);
    }
    return PORTAL_LINKS;
}

function save_admin_links(string $file, array $links): bool
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    return file_put_contents(
        $file,
        json_encode(array_values($links), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    ) !== false;
}

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['admin_csrf'];

$flash     = '';
$flashType = 'success';
$editLink  = null;
$editIdx   = -1;

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $flash     = 'Token CSRF invalide — veuillez réessayer.';
        $flashType = 'error';

    } else {
        $links  = load_admin_links($linksFile);
        $action = $_POST['action'] ?? '';
        $idx    = (int)($_POST['idx'] ?? -1);

        if ($action === 'add' || $action === 'edit') {

            $newLink = [
                'categorie'   => trim($_POST['categorie']   ?? ''),
                'label'       => trim($_POST['label']       ?? ''),
                'url'         => trim($_POST['url']         ?? ''),
                'icon'        => trim($_POST['icon']        ?? 'web'),
                'description' => trim($_POST['description'] ?? ''),
                'sso'         => !empty($_POST['sso']),
            ];

            if (empty($newLink['categorie']) || empty($newLink['label']) || empty($newLink['url'])) {
                $flash     = 'La catégorie, le label et l\'URL sont obligatoires.';
                $flashType = 'error';
                // Repopuler le formulaire
                $editLink = $newLink;
                $editIdx  = ($action === 'edit') ? $idx : -1;

            } else {
                if ($action === 'add') {
                    $links[] = $newLink;
                    $_SESSION['admin_flash'] = ['Lien « ' . $newLink['label'] . ' » ajouté.', 'success'];
                } else {
                    if (isset($links[$idx])) {
                        $links[$idx] = $newLink;
                        $_SESSION['admin_flash'] = ['Lien « ' . $newLink['label'] . ' » modifié.', 'success'];
                    }
                }
                save_admin_links($linksFile, $links);
                header('Location: links.php');
                exit;
            }

        } elseif ($action === 'delete') {
            if (isset($links[$idx])) {
                $label = $links[$idx]['label'];
                array_splice($links, $idx, 1);
                save_admin_links($linksFile, $links);
                $_SESSION['admin_flash'] = ['Lien « ' . $label . ' » supprimé.', 'success'];
            }
            header('Location: links.php');
            exit;

        } elseif ($action === 'move_up' || $action === 'move_down') {
            $newIdx = ($action === 'move_up') ? $idx - 1 : $idx + 1;
            if (isset($links[$idx]) && isset($links[$newIdx])) {
                [$links[$idx], $links[$newIdx]] = [$links[$newIdx], $links[$idx]];
                save_admin_links($linksFile, $links);
                $_SESSION['admin_flash'] = ['Ordre mis à jour.', 'success'];
            }
            header('Location: links.php');
            exit;

        } elseif ($action === 'reset') {
            save_admin_links($linksFile, PORTAL_LINKS);
            $_SESSION['admin_flash'] = ['Liens réinitialisés depuis config.php.', 'success'];
            header('Location: links.php');
            exit;
        }
    }
}

// ── GET : édition par URL ─────────────────────────────────────
if (!$editLink && isset($_GET['edit'])) {
    $links   = load_admin_links($linksFile);
    $editIdx = (int)$_GET['edit'];
    $editLink = $links[$editIdx] ?? null;
}

// ── Flash depuis redirect ─────────────────────────────────────
if (!$flash && !empty($_SESSION['admin_flash'])) {
    [$flash, $flashType] = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
}

$links = load_admin_links($linksFile);

// Catégories existantes (pour datalist)
$categories = array_unique(array_column($links, 'categorie'));

$availableIcons = [
    'mail'      => 'Messagerie',
    'cloud'     => 'Cloud / Stockage',
    'calendar'  => 'Calendrier',
    'home'      => 'Accueil / DSM',
    'globe'     => 'Globe / Web',
    'heart'     => 'Solidarité',
    'key'       => 'Authentification',
    'web'       => 'Site web',
    'instagram' => 'Instagram',
    'users'     => 'Utilisateurs',
    'shield'    => 'Sécurité',
    'external'  => 'Lien externe',
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin — Liens du portail | <?= htmlspecialchars(APP_NAME) ?></title>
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
            --shadow:     0 4px 16px rgba(0,41,122,.1);
            --radius:     14px;
            --green:      #16a34a;
            --red:        #dc2626;
            --red-bg:     #fef2f2;
            --green-bg:   #f0fdf4;
            --tr:         0.2s cubic-bezier(0.4,0,0.2,1);
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Figtree', sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
        }

        /* ── Topbar ─────────────────────────────────────────── */
        .topbar {
            background: var(--blue-deep);
            color: #fff;
            padding: 0 clamp(1.5rem, 4vw, 2.5rem);
            display: flex;
            align-items: center;
            justify-content: space-between;
            height: 60px;
            gap: 1rem;
        }
        .topbar-left { display: flex; align-items: center; gap: 1rem; }
        .topbar h1 {
            font-family: 'Playfair Display', serif;
            font-size: 1.125rem;
            font-weight: 700;
            color: #fff;
        }
        .topbar-badge {
            background: rgba(240,193,48,.25);
            border: 1px solid rgba(240,193,48,.5);
            color: #F0C130;
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            padding: .2rem .55rem;
            border-radius: 999px;
        }
        .btn-back {
            display: flex;
            align-items: center;
            gap: .4rem;
            color: rgba(255,255,255,.7);
            text-decoration: none;
            font-size: .8125rem;
            font-weight: 500;
            transition: color var(--tr);
        }
        .btn-back:hover { color: #fff; }

        /* ── Layout ─────────────────────────────────────────── */
        .page {
            max-width: 1100px;
            margin: 0 auto;
            padding: 2rem clamp(1rem, 3vw, 2rem) 4rem;
        }

        /* ── Flash ──────────────────────────────────────────── */
        .flash {
            display: flex;
            align-items: center;
            gap: .75rem;
            padding: .875rem 1.25rem;
            border-radius: 10px;
            margin-bottom: 1.75rem;
            font-size: .875rem;
            font-weight: 500;
        }
        .flash.success { background: var(--green-bg); color: var(--green); border: 1px solid #bbf7d0; }
        .flash.error   { background: var(--red-bg);   color: var(--red);   border: 1px solid #fecaca; }

        /* ── Toolbar ─────────────────────────────────────────── */
        .toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
            margin-bottom: 1.5rem;
        }
        .toolbar-title {
            font-size: 1rem;
            font-weight: 600;
            color: var(--text);
        }
        .toolbar-title span {
            background: rgba(0,66,173,.1);
            color: var(--blue);
            font-size: .75rem;
            font-weight: 600;
            padding: .15rem .5rem;
            border-radius: 999px;
            margin-left: .5rem;
        }
        .toolbar-actions { display: flex; gap: .625rem; }

        /* ── Buttons ─────────────────────────────────────────── */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: .4rem;
            padding: .55rem 1.1rem;
            border-radius: 8px;
            font-family: 'Figtree', sans-serif;
            font-size: .8125rem;
            font-weight: 600;
            cursor: pointer;
            border: none;
            text-decoration: none;
            transition: all var(--tr);
        }
        .btn-primary {
            background: linear-gradient(135deg, var(--blue) 0%, var(--blue-deep) 100%);
            color: #fff;
            box-shadow: 0 3px 10px rgba(0,66,173,.3);
        }
        .btn-primary:hover { transform: translateY(-1px); box-shadow: 0 5px 16px rgba(0,66,173,.4); }
        .btn-danger  { background: var(--red-bg); color: var(--red); border: 1px solid #fecaca; }
        .btn-danger:hover { background: #fee2e2; }
        .btn-ghost   { background: var(--white); color: var(--text-mid); border: 1px solid var(--border); }
        .btn-ghost:hover { background: var(--bg); }
        .btn-gold    { background: rgba(240,193,48,.15); color: #7A5A00; border: 1px solid var(--gold-border); }
        .btn-gold:hover { background: rgba(240,193,48,.28); }
        .btn-sm { padding: .35rem .7rem; font-size: .75rem; }
        .btn-icon { padding: .35rem .45rem; }

        /* ── Links table ─────────────────────────────────────── */
        .links-table {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            overflow: hidden;
            box-shadow: var(--shadow);
        }
        .links-table table {
            width: 100%;
            border-collapse: collapse;
        }
        .links-table thead th {
            background: var(--bg);
            padding: .7rem 1rem;
            text-align: left;
            font-size: .7rem;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: var(--text-light);
            border-bottom: 1px solid var(--border);
        }
        .links-table tbody tr {
            transition: background var(--tr);
        }
        .links-table tbody tr:not(:last-child) td {
            border-bottom: 1px solid var(--border);
        }
        .links-table tbody tr:hover { background: #fafbff; }
        .links-table td {
            padding: .85rem 1rem;
            vertical-align: middle;
            font-size: .875rem;
        }
        .td-cat {
            font-size: .75rem;
            font-weight: 600;
            letter-spacing: .04em;
            color: var(--text-mid);
        }
        .td-label { font-weight: 600; color: var(--text); }
        .td-url   { color: var(--text-light); font-size: .8rem; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .td-url a { color: var(--blue); text-decoration: none; }
        .td-url a:hover { text-decoration: underline; }
        .sso-badge {
            display: inline-flex;
            align-items: center;
            gap: .3rem;
            font-size: .65rem;
            font-weight: 700;
            letter-spacing: .07em;
            text-transform: uppercase;
            background: rgba(0,66,173,.1);
            color: var(--blue);
            padding: .2rem .5rem;
            border-radius: 999px;
        }
        .td-actions { display: flex; gap: .4rem; align-items: center; flex-wrap: nowrap; }
        .cat-separator td {
            background: var(--bg);
            padding: .45rem 1rem;
            font-size: .7rem;
            font-weight: 700;
            letter-spacing: .1em;
            text-transform: uppercase;
            color: var(--text-light);
        }
        .cat-separator td:first-child {
            border-left: 3px solid var(--gold);
        }

        /* ── Empty state ─────────────────────────────────────── */
        .empty {
            padding: 3rem;
            text-align: center;
            color: var(--text-light);
        }
        .empty p { margin-top: .5rem; font-size: .875rem; }

        /* ── Form panel ──────────────────────────────────────── */
        .form-panel {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow: hidden;
            margin-bottom: 2rem;
        }
        .form-panel-header {
            background: linear-gradient(135deg, var(--blue-deep) 0%, var(--blue) 100%);
            padding: 1rem 1.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .form-panel-header h2 {
            font-size: .9375rem;
            font-weight: 600;
            color: #fff;
        }
        .form-panel-body { padding: 1.5rem; }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem 1.5rem;
        }
        .form-grid .full { grid-column: 1 / -1; }
        @media (max-width: 600px) { .form-grid { grid-template-columns: 1fr; } }

        .form-group { display: flex; flex-direction: column; gap: .4rem; }
        .form-label {
            font-size: .75rem;
            font-weight: 600;
            letter-spacing: .04em;
            text-transform: uppercase;
            color: var(--text-mid);
        }
        .form-label .req { color: var(--red); margin-left: .2rem; }
        .form-input, .form-select {
            padding: .65rem .875rem;
            border: 1px solid var(--border);
            border-radius: 8px;
            font-family: 'Figtree', sans-serif;
            font-size: .875rem;
            color: var(--text);
            background: var(--white);
            transition: border-color var(--tr), box-shadow var(--tr);
            outline: none;
            width: 100%;
        }
        .form-input:focus, .form-select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(0,66,173,.12);
        }
        .form-hint { font-size: .75rem; color: var(--text-light); margin-top: .2rem; }

        .form-check {
            display: flex;
            align-items: center;
            gap: .625rem;
            cursor: pointer;
            font-size: .875rem;
            font-weight: 500;
            color: var(--text-mid);
        }
        .form-check input[type=checkbox] {
            width: 16px; height: 16px;
            accent-color: var(--blue);
            cursor: pointer;
        }

        .form-actions {
            display: flex;
            gap: .75rem;
            align-items: center;
            margin-top: 1.5rem;
            padding-top: 1.25rem;
            border-top: 1px solid var(--border);
            flex-wrap: wrap;
        }

        /* ── Danger zone ─────────────────────────────────────── */
        .danger-zone {
            margin-top: 2.5rem;
            background: var(--red-bg);
            border: 1px solid #fecaca;
            border-radius: var(--radius);
            padding: 1.25rem 1.5rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
        }
        .danger-zone-text h3 { font-size: .875rem; font-weight: 600; color: var(--red); }
        .danger-zone-text p  { font-size: .8rem; color: #9B1C1C; margin-top: .25rem; }
    </style>
</head>
<body>

<!-- ── Topbar ──────────────────────────────────────────────── -->
<div class="topbar">
    <div class="topbar-left">
        <div style="display:flex;align-items:center;gap:.75rem">
            <h1>Portail Admin</h1>
            <span class="topbar-badge">Wipsee</span>
        </div>
        <nav style="display:flex;gap:.25rem;margin-left:.5rem">
            <a href="links.php" style="padding:.45rem 1rem;font-size:.8125rem;font-weight:600;color:#fff;text-decoration:none;border-radius:8px;background:rgba(255,255,255,.15)">Liens</a>
            <a href="users.php" style="padding:.45rem 1rem;font-size:.8125rem;font-weight:600;color:rgba(255,255,255,.6);text-decoration:none;border-radius:8px;transition:all .2s">Utilisateurs</a>
            <a href="system.php" style="padding:.45rem 1rem;font-size:.8125rem;font-weight:600;color:rgba(255,255,255,.6);text-decoration:none;border-radius:8px;transition:all .2s">Supervision</a>
            <a href="security.php" style="padding:.45rem 1rem;font-size:.8125rem;font-weight:600;color:rgba(255,255,255,.6);text-decoration:none;border-radius:8px;transition:all .2s">Sécurité</a>
        </nav>
    </div>
    <a href="/" class="btn-back">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="15 18 9 12 15 6"/>
        </svg>
        Retour au portail
    </a>
</div>

<div class="page">

    <?php if ($flash): ?>
    <div class="flash <?= $flashType ?>">
        <?php if ($flashType === 'success'): ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
        <?php else: ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?php endif; ?>
        <?= htmlspecialchars($flash) ?>
    </div>
    <?php endif; ?>


    <!-- ── Formulaire ajout / édition ──────────────────────── -->
    <?php
    $isEditing = $editLink !== null;
    $formTitle = $isEditing ? 'Modifier le lien' : 'Ajouter un lien';
    $formAction = $isEditing ? 'edit' : 'add';
    $f = $editLink ?? ['categorie'=>'','label'=>'','url'=>'','icon'=>'web','description'=>'','sso'=>false];
    ?>
    <div class="form-panel" id="form-panel">
        <div class="form-panel-header">
            <h2><?= $formTitle ?></h2>
            <?php if ($isEditing): ?>
            <a href="links.php" class="btn btn-ghost btn-sm">Annuler</a>
            <?php else: ?>
            <button type="button" class="btn btn-ghost btn-sm" onclick="toggleForm()">
                <span id="form-toggle-label"><?= ($flash && $flashType==='error') ? 'Masquer' : 'Masquer' ?></span>
            </button>
            <?php endif; ?>
        </div>

        <div class="form-panel-body" id="form-body" <?= (!$isEditing && !($flash && $flashType==='error')) ? 'style="display:none"' : '' ?>>
            <form method="POST" action="links.php">
                <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="<?= $formAction ?>">
                <?php if ($isEditing): ?>
                <input type="hidden" name="idx" value="<?= $editIdx ?>">
                <?php endif; ?>

                <div class="form-grid">

                    <div class="form-group">
                        <label class="form-label" for="f-cat">Catégorie <span class="req">*</span></label>
                        <input class="form-input" list="cat-list" id="f-cat" name="categorie"
                               value="<?= htmlspecialchars($f['categorie']) ?>" required placeholder="ex : Outils internes">
                        <datalist id="cat-list">
                            <?php foreach ($categories as $c): ?>
                            <option value="<?= htmlspecialchars($c) ?>">
                            <?php endforeach; ?>
                        </datalist>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="f-label">Label <span class="req">*</span></label>
                        <input class="form-input" type="text" id="f-label" name="label"
                               value="<?= htmlspecialchars($f['label']) ?>" required placeholder="ex : Messagerie">
                    </div>

                    <div class="form-group full">
                        <label class="form-label" for="f-url">URL <span class="req">*</span></label>
                        <input class="form-input" type="url" id="f-url" name="url"
                               value="<?= htmlspecialchars($f['url']) ?>" required placeholder="https://...">
                        <p class="form-hint">URL complète — interne (http://192.168.1.x/...) ou externe (https://...)</p>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="f-icon">Icône</label>
                        <select class="form-select" id="f-icon" name="icon">
                            <?php foreach ($availableIcons as $key => $label): ?>
                            <option value="<?= $key ?>" <?= ($f['icon'] === $key) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="f-desc">Description</label>
                        <input class="form-input" type="text" id="f-desc" name="description"
                               value="<?= htmlspecialchars($f['description']) ?>" placeholder="Courte description affichée sous le lien">
                    </div>

                    <div class="form-group full">
                        <label class="form-check">
                            <input type="checkbox" name="sso" value="1" <?= !empty($f['sso']) ? 'checked' : '' ?>>
                            Connexion SSO — passe par <code>/sso/login.php</code> (pour les outils Synology)
                        </label>
                    </div>

                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                        <?= $isEditing ? 'Enregistrer les modifications' : 'Ajouter le lien' ?>
                    </button>
                    <?php if ($isEditing): ?>
                    <a href="links.php" class="btn btn-ghost">Annuler</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- ── Liste des liens ──────────────────────────────────── -->
    <div class="toolbar">
        <div class="toolbar-title">
            Liens du portail
            <span><?= count($links) ?></span>
        </div>
        <div class="toolbar-actions">
            <?php if (!$isEditing): ?>
            <button type="button" class="btn btn-primary" onclick="openForm()">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Ajouter un lien
            </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="links-table">
        <?php if (empty($links)): ?>
        <div class="empty">
            <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="color:var(--text-light)"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
            <p>Aucun lien configuré.</p>
        </div>
        <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Catégorie</th>
                    <th>Lien</th>
                    <th>URL</th>
                    <th>SSO</th>
                    <th>Ordre</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $lastCat = null;
            foreach ($links as $i => $link):
                if ($link['categorie'] !== $lastCat):
                    $lastCat = $link['categorie'];
            ?>
            <tr class="cat-separator">
                <td colspan="6"><?= htmlspecialchars($link['categorie']) ?></td>
            </tr>
            <?php endif; ?>
            <tr>
                <td class="td-cat"><?= htmlspecialchars($link['categorie']) ?></td>
                <td class="td-label"><?= htmlspecialchars($link['label']) ?>
                    <?php if (!empty($link['description'])): ?>
                    <br><small style="font-weight:400;color:var(--text-light);font-size:.75rem"><?= htmlspecialchars($link['description']) ?></small>
                    <?php endif; ?>
                </td>
                <td class="td-url">
                    <a href="<?= htmlspecialchars($link['url']) ?>" target="_blank" rel="noopener">
                        <?= htmlspecialchars($link['url']) ?>
                    </a>
                </td>
                <td>
                    <?php if (!empty($link['sso'])): ?>
                    <span class="sso-badge">
                        <svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        SSO
                    </span>
                    <?php else: ?>
                    <span style="color:var(--text-light);font-size:.8rem">—</span>
                    <?php endif; ?>
                </td>
                <td>
                    <div style="display:flex;gap:.25rem">
                        <?php if ($i > 0): ?>
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                            <input type="hidden" name="action" value="move_up">
                            <input type="hidden" name="idx"    value="<?= $i ?>">
                            <button type="submit" class="btn btn-ghost btn-sm btn-icon" title="Monter">↑</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($i < count($links) - 1): ?>
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                            <input type="hidden" name="action" value="move_down">
                            <input type="hidden" name="idx"    value="<?= $i ?>">
                            <button type="submit" class="btn btn-ghost btn-sm btn-icon" title="Descendre">↓</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="td-actions">
                    <a href="links.php?edit=<?= $i ?>" class="btn btn-ghost btn-sm">
                        <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        Modifier
                    </a>
                    <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer « <?= addslashes(htmlspecialchars($link['label'])) ?> » ?')">
                        <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="idx"    value="<?= $i ?>">
                        <button type="submit" class="btn btn-danger btn-sm">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                            Supprimer
                        </button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <!-- ── Zone danger ──────────────────────────────────────── -->
    <div class="danger-zone">
        <div class="danger-zone-text">
            <h3>Réinitialiser les liens</h3>
            <p>Recharge les liens depuis <code>config.php</code> — toutes les modifications seront perdues.</p>
        </div>
        <form method="POST" onsubmit="return confirm('Réinitialiser tous les liens depuis config.php ?')">
            <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="reset">
            <button type="submit" class="btn btn-danger">
                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>
                Réinitialiser
            </button>
        </form>
    </div>

</div><!-- /page -->

<script>
function toggleForm() {
    const body = document.getElementById('form-body');
    const label = document.getElementById('form-toggle-label');
    const open = body.style.display === 'none';
    body.style.display = open ? 'block' : 'none';
    if (label) label.textContent = open ? 'Masquer' : 'Afficher';
}
function openForm() {
    const body = document.getElementById('form-body');
    body.style.display = 'block';
    document.getElementById('f-cat')?.focus();
    document.getElementById('form-panel')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
</script>
</body>
</html>
