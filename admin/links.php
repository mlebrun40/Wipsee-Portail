<?php
// ============================================================
//  Administration — Gestion de la grille d'applications
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';

$user = portal_require_admin('/equipe/admin/links.php');
portal_modules_dans_grille();   // tuiles des applications du portail ajoutées une fois
$csrf = portal_csrf_token('admin_links_csrf');

$flash     = '';
$flashType = 'succes';
$editLink  = null;
$editIdx   = -1;
$navEdit   = null;
$navIdx    = -1;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $flash     = 'Jeton de sécurité CSRF invalide. Veuillez réessayer.';
        $flashType = 'danger';
    } else {
        $links  = portal_load_links();
        $action = (string) ($_POST['action'] ?? '');
        $idx    = (int) ($_POST['idx'] ?? -1);

        if ($action === 'add' || $action === 'edit') {
            $newLink = [
                'categorie'   => trim((string) ($_POST['categorie'] ?? '')),
                'label'       => trim((string) ($_POST['label'] ?? '')),
                'url'         => trim((string) ($_POST['url'] ?? '')),
                'icon'        => trim((string) ($_POST['icon'] ?? 'globe')),
                'color'       => trim((string) ($_POST['color'] ?? 'bleu')),
                'badge'       => trim((string) ($_POST['badge'] ?? '')),
                'description' => trim((string) ($_POST['description'] ?? '')),
                'new_tab'     => !empty($_POST['new_tab']),
                'visible_pour' => (string) ($_POST['visible_pour'] ?? 'tous'),
                'roles'       => preg_split('/[\s,;]+/', (string) ($_POST['roles'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                'emails'      => preg_split('/[\s,;]+/', (string) ($_POST['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
            ];

            if ($newLink['categorie'] === '' || $newLink['label'] === '' || $newLink['url'] === '') {
                $flash     = 'La catégorie, le nom et l’URL sont obligatoires.';
                $flashType = 'danger';
                $editLink  = $newLink;
                $editIdx   = ($action === 'edit') ? $idx : -1;
            } elseif (!preg_match('#^https?://#i', $newLink['url']) && !str_starts_with($newLink['url'], '/')) {
                $flash     = 'L’URL doit commencer par https://, http:// ou /.';
                $flashType = 'danger';
                $editLink  = $newLink;
                $editIdx   = ($action === 'edit') ? $idx : -1;
            } else {
                if ($action === 'add') {
                    $links[] = $newLink;
                    $_SESSION['admin_flash'] = ['Application « ' . $newLink['label'] . ' » ajoutée à la grille.', 'succes'];
                } elseif (isset($links[$idx])) {
                    $links[$idx] = $newLink;
                    $_SESSION['admin_flash'] = ['Application « ' . $newLink['label'] . ' » mise à jour.', 'succes'];
                }
                portal_save_links($links);
                header('Location: /equipe/admin/links.php');
                exit;
            }
        } elseif ($action === 'delete' && isset($links[$idx])) {
            $label = $links[$idx]['label'];
            array_splice($links, $idx, 1);
            portal_save_links($links);
            $_SESSION['admin_flash'] = ['Application « ' . $label . ' » retirée de la grille.', 'succes'];
            header('Location: /equipe/admin/links.php');
            exit;
        } elseif (($action === 'move_up' || $action === 'move_down') && isset($links[$idx])) {
            $target = $action === 'move_up' ? $idx - 1 : $idx + 1;
            if (isset($links[$target])) {
                [$links[$idx], $links[$target]] = [$links[$target], $links[$idx]];
                portal_save_links($links);
                $_SESSION['admin_flash'] = ['Ordre de la grille mis à jour.', 'succes'];
            }
            header('Location: /equipe/admin/links.php');
            exit;
        } elseif (str_starts_with($action, 'nav_')) {
            // ── Barre de navigation ──
            $nav = portal_load_nav();
            $integ = portal_nav_integrees();
            $msg = null;
            if ($action === 'nav_enregistrer') {
                $it = [
                    'cle'          => isset($nav[$idx]) ? $nav[$idx]['cle'] : '',
                    'label'        => trim((string) ($_POST['nav_label'] ?? '')),
                    'url'          => trim((string) ($_POST['nav_url'] ?? '')),
                    'new_tab'      => !empty($_POST['nav_new_tab']),
                    'affiche'      => !empty($_POST['nav_affiche']),
                    'visible_pour' => (string) ($_POST['nav_visible_pour'] ?? 'tous'),
                    'roles'        => preg_split('/[\s,;]+/', (string) ($_POST['nav_roles'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                    'emails'       => preg_split('/[\s,;]+/', (string) ($_POST['nav_emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                ];
                if ($it['label'] === '') {
                    $flash = 'Donnez un nom à l’entrée de la barre.';
                } elseif ($it['cle'] === '' && !preg_match('#^(https?://|/)#i', $it['url'])) {
                    $flash = 'L’adresse doit commencer par https://, http:// ou /.';
                } elseif ($it['visible_pour'] === 'roles' && !$it['roles'] && !array_filter($it['emails'], fn ($m) => filter_var($m, FILTER_VALIDATE_EMAIL))) {
                    $flash = 'Indiquez au moins un groupe (ex. groupe:coordinateurs) ou une adresse.';
                } else {
                    if (isset($nav[$idx])) {
                        $nav[$idx] = $it;
                        $msg = 'Barre de navigation : « ' . $it['label'] . ' » mis à jour.';
                    } else {
                        $nav[] = $it;
                        $msg = 'Barre de navigation : « ' . $it['label'] . ' » ajouté.';
                    }
                }
                if ($flash !== '') {
                    $flashType = 'danger';
                    $navEdit = $it;
                    $navIdx = isset($nav[$idx]) ? $idx : -1;
                }
            } elseif ($action === 'nav_basculer' && isset($nav[$idx]) && empty($integ[$nav[$idx]['cle']]['verrou'])) {
                $nav[$idx]['affiche'] = !$nav[$idx]['affiche'];
                $msg = '« ' . $nav[$idx]['label'] . ' » ' . ($nav[$idx]['affiche'] ? 'affiché' : 'masqué') . ' dans la barre.';
            } elseif ($action === 'nav_supprimer' && isset($nav[$idx]) && $nav[$idx]['cle'] === '') {
                $msg = 'Lien « ' . $nav[$idx]['label'] . ' » retiré de la barre.';
                array_splice($nav, $idx, 1);
            } elseif (($action === 'nav_monter' || $action === 'nav_descendre') && isset($nav[$idx])) {
                $t = $action === 'nav_monter' ? $idx - 1 : $idx + 1;
                if (isset($nav[$t])) {
                    [$nav[$idx], $nav[$t]] = [$nav[$t], $nav[$idx]];
                    $msg = 'Ordre de la barre mis à jour.';
                }
            } elseif ($action === 'nav_reinitialiser') {
                @unlink(portal_nav_file());
                $_SESSION['admin_flash'] = ['Barre de navigation remise par défaut.', 'info'];
                header('Location: /equipe/admin/links.php#navbar');
                exit;
            }
            if ($msg !== null) {
                portal_save_nav($nav);
                $_SESSION['admin_flash'] = [$msg, 'succes'];
                header('Location: /equipe/admin/links.php#navbar');
                exit;
            }
        } elseif ($action === 'reset') {
            portal_save_links(PORTAL_LINKS);
            $_SESSION['admin_flash'] = ['Grille réinitialisée avec les applications par défaut.', 'info'];
            header('Location: /equipe/admin/links.php');
            exit;
        }
    }
}

$links = portal_load_links();

if (!$editLink && isset($_GET['edit'])) {
    $editIdx  = (int) $_GET['edit'];
    $editLink = $links[$editIdx] ?? null;
}

if ($flash === '' && !empty($_SESSION['admin_flash'])) {
    [$flash, $flashType] = $_SESSION['admin_flash'];
    unset($_SESSION['admin_flash']);
}

$nav = portal_load_nav();
$navInteg = portal_nav_integrees();
if (!$navEdit && isset($_GET['nav'])) {
    $navIdx = (int) $_GET['nav'];
    $navEdit = $nav[$navIdx] ?? null;
    if (!$navEdit) {
        $navIdx = -1;
    }
}
$rolesConnus = [];
foreach (array_merge((array) ($user['roles'] ?? []), array_merge(...array_map(fn ($x) => $x['roles'], $nav ?: [['roles' => []]]))) as $r) {
    if (str_starts_with((string) $r, 'groupe:')) {
        $rolesConnus[$r] = true;
    }
}
$rolesConnus = array_keys($rolesConnus + ['groupe:administration' => true, 'groupe:coordinateurs' => true]);
sort($rolesConnus);
$visLib = ['tous' => 'Toute l’équipe connectée', 'admins' => 'Admins du portail seulement', 'roles' => 'Certains groupes ou personnes'];

$categories     = array_values(array_unique(array_column($links, 'categorie')));
$availableIcons = portal_available_icons();
$colorChoices   = [
    'bleu'  => 'Bleu pétrole (Google / Principal)',
    'jaune' => 'Jaune ocre (Outils internes)',
    'vert'  => 'Vert olive (Sites / Ressources)',
    'rose'  => 'Rose corail (IA / Mise en avant)',
];

portal_render_head('Gérer la grille d’applications');
?>
<body>
<?php portal_render_header($user, 'links'); ?>

<main class="wp-main">
  <nav aria-label="Fil d'Ariane" style="margin-bottom:16px;">
    <ol class="wip-breadcrumb">
      <li class="wip-breadcrumb__item">
        <a class="wip-breadcrumb__link" href="/equipe/">Portail</a>
        <svg class="wip-breadcrumb__sep" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3l5 5-5 5"/></svg>
      </li>
      <li class="wip-breadcrumb__item"><span class="wip-breadcrumb__current" aria-current="page">Gérer la grille</span></li>
    </ol>
  </nav>

  <div style="display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:16px;margin-bottom:24px;">
    <div>
      <h1 class="h1" style="margin:0 0 4px;">Grille d’applications</h1>
      <p class="corps" style="color:var(--ink-muted);margin:0;">
        Ajoutez, modifiez ou réordonnez les applications affichées sur le portail (Google Workspace, signature électronique, coffre-fort, outils internes…).
      </p>
      <p class="corps" style="margin:6px 0 0;"><a href="#navbar" style="color:var(--bleu-petrole-texte);font-weight:600;">Gérer la barre de navigation ↓</a>
        · <a href="/equipe/admin/acces.php" style="color:var(--bleu-petrole-texte);font-weight:600;">Droits d’accès des modules →</a></p>
    </div>
    <form method="post" onsubmit="return confirm('Réinitialiser la grille avec les applications par défaut ?');">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="action" value="reset">
      <button type="submit" class="wip-btn wip-btn--secondary wip-btn--sm">Réinitialiser par défaut</button>
    </form>
  </div>

  <?php if ($flash !== ''): ?>
  <div class="wip-alert wip-alert--<?= htmlspecialchars($flashType) ?>" style="margin-bottom:24px;" role="status">
    <div class="wip-alert__body">
      <p class="wip-alert__text" style="font-weight:600;"><?= htmlspecialchars($flash) ?></p>
    </div>
    <button type="button" class="wip-alert__close" data-dismiss aria-label="Fermer">✕</button>
  </div>
  <?php endif; ?>

  <div class="wp-admin-grid">
    <!-- Formulaire ajout / édition -->
    <section id="ajouter" class="wip-card wip-card--pole" style="--pole-color:var(--bleu-petrole);">
      <p class="wip-card__eyebrow"><?= $editLink ? 'Modification' : 'Nouvelle application' ?></p>
      <h2 class="wip-card__title"><?= $editLink ? 'Modifier « ' . htmlspecialchars($editLink['label']) . ' »' : 'Ajouter à la grille' ?></h2>

      <form method="post" class="wp-form-stack" style="margin-top:8px;">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="action" value="<?= $editLink ? 'edit' : 'add' ?>">
        <?php if ($editLink): ?>
        <input type="hidden" name="idx" value="<?= (int) $editIdx ?>">
        <?php endif; ?>

        <div class="wip-field">
          <label class="wip-field__label" for="f-label">Nom de l’application *</label>
          <input class="wip-input" id="f-label" name="label" type="text" required placeholder="Ex. Signature électronique" value="<?= htmlspecialchars($editLink['label'] ?? '') ?>">
        </div>

        <div class="wip-field">
          <label class="wip-field__label" for="f-url">URL *</label>
          <input class="wip-input" id="f-url" name="url" type="url" required placeholder="https://signature.maison-europe-wipsee.fr/" value="<?= htmlspecialchars($editLink['url'] ?? '') ?>">
        </div>

        <div class="wip-field">
          <label class="wip-field__label" for="f-cat">Catégorie *</label>
          <input class="wip-input" id="f-cat" name="categorie" type="text" list="cat-list" required placeholder="Ex. Outils internes Wipsee" value="<?= htmlspecialchars($editLink['categorie'] ?? 'Outils internes Wipsee') ?>">
          <datalist id="cat-list">
            <?php foreach ($categories as $c): ?>
            <option value="<?= htmlspecialchars($c) ?>">
            <?php endforeach; ?>
          </datalist>
        </div>

        <div class="wp-form-row">
          <div class="wip-field">
            <label class="wip-field__label" for="f-icon">Icône</label>
            <select class="wip-select" id="f-icon" name="icon">
              <?php $curIcon = $editLink['icon'] ?? 'globe'; foreach ($availableIcons as $k => $v): ?>
              <option value="<?= htmlspecialchars($k) ?>" <?= $curIcon === $k ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="wip-field">
            <label class="wip-field__label" for="f-color">Couleur Wipsee</label>
            <select class="wip-select" id="f-color" name="color">
              <?php $curColor = $editLink['color'] ?? 'jaune'; foreach ($colorChoices as $k => $v): ?>
              <option value="<?= htmlspecialchars($k) ?>" <?= $curColor === $k ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="wip-field">
          <label class="wip-field__label" for="f-badge">Badge (optionnel)</label>
          <input class="wip-input" id="f-badge" name="badge" type="text" list="badge-list" placeholder="SSO, Google, Interne, Nouveau…" value="<?= htmlspecialchars($editLink['badge'] ?? '') ?>">
          <datalist id="badge-list">
            <option value="SSO">
            <option value="Google">
            <option value="Interne">
            <option value="Nouveau">
          </datalist>
        </div>

        <div class="wip-field">
          <label class="wip-field__label" for="f-desc">Description</label>
          <textarea class="wip-textarea" id="f-desc" name="description" rows="2" placeholder="Courte phrase expliquant à quoi sert cet outil"><?= htmlspecialchars($editLink['description'] ?? '') ?></textarea>
        </div>

        <?php $tv = $editLink ? acl_regle_visibilite($editLink) : ['mode' => 'tous']; ?>
        <div class="wip-field">
          <label class="wip-field__label" for="f-vis">Visible pour</label>
          <select class="wip-select" id="f-vis" name="visible_pour" data-vis="f-vis-liste">
            <?php foreach ($visLib as $k => $v): ?>
            <option value="<?= $k ?>" <?= ($tv['mode'] === 'liste' ? 'roles' : $tv['mode']) === $k ? 'selected' : '' ?>><?= $v ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div id="f-vis-liste" class="wp-form-stack">
          <div class="wip-field">
            <label class="wip-field__label" for="f-roles">Groupes autorisés</label>
            <input class="wip-input" id="f-roles" name="roles" type="text" list="n-roles-liste" placeholder="groupe:coordinateurs, ou:volontaires" value="<?= htmlspecialchars(implode(', ', $tv['roles'] ?? [])) ?>">
          </div>
          <div class="wip-field">
            <label class="wip-field__label" for="f-emails">Personnes autorisées (adresses)</label>
            <input class="wip-input" id="f-emails" name="emails" type="text" placeholder="prenom.nom@maison-europe-wipsee.fr" value="<?= htmlspecialchars(implode(', ', $tv['emails'] ?? [])) ?>">
          </div>
        </div>

        <label class="wip-checkbox">
          <input type="checkbox" name="new_tab" value="1" <?= (!isset($editLink['new_tab']) || $editLink['new_tab']) ? 'checked' : '' ?>>
          Ouvrir dans un nouvel onglet
        </label>

        <div class="wp-actions-inline" style="margin-top:4px;">
          <button type="submit" class="wip-btn wip-btn--primary"><?= $editLink ? 'Enregistrer les modifications' : 'Ajouter l’application' ?></button>
          <?php if ($editLink): ?>
          <a href="/equipe/admin/links.php" class="wip-btn wip-btn--tertiary">Annuler</a>
          <?php endif; ?>
        </div>
      </form>
    </section>

    <!-- Liste des applications existantes -->
    <section>
      <div class="wip-table-wrap">
        <table class="wip-table wip-table--zebra">
          <thead>
            <tr>
              <th scope="col">Application</th>
              <th scope="col">Catégorie</th>
              <th scope="col">Badge</th>
              <th scope="col">Visible pour</th>
              <th scope="col">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($links as $i => $l): ?>
            <tr>
              <td>
                <div style="display:flex;align-items:center;gap:10px;">
                  <span style="color:<?= portal_color_var($l['color'] ?? 'bleu') ?>;display:inline-flex;"><?= portal_icon($l['icon'] ?? 'globe', 18) ?></span>
                  <div>
                    <div style="font-weight:700;color:var(--ink);"><?= htmlspecialchars($l['label']) ?></div>
                    <div style="font-size:12px;color:var(--ink-subtle);word-break:break-all;">
                      <a href="<?= htmlspecialchars($l['url']) ?>" target="_blank" rel="noopener noreferrer" style="color:var(--bleu-petrole-texte);text-decoration:none;"><?= htmlspecialchars($l['url']) ?></a>
                    </div>
                  </div>
                </div>
              </td>
              <td>
                <span class="wp-color-dot" style="background:<?= portal_color_var($l['color'] ?? 'bleu') ?>;"></span>
                <?= htmlspecialchars($l['categorie']) ?>
              </td>
              <td>
                <?php if (!empty($l['badge'])): ?>
                <span class="wip-badge <?= portal_badge_class($l['badge']) ?>"><span class="wip-badge__dot"></span><?= htmlspecialchars($l['badge']) ?></span>
                <?php else: ?>
                <span style="color:var(--ink-subtle);">—</span>
                <?php endif; ?>
              </td>
              <td style="font-size:13px;"><?= htmlspecialchars(acl_resume(acl_regle_visibilite($l))) ?><?php if (($mod = portal_module_de_url((string) ($l['url'] ?? ''))) !== null): ?><br><span style="color:var(--ink-muted);">+ droit « <?= htmlspecialchars(acl_permissions()[portal_modules()[$mod]['droit']]['libelle']) ?> »</span><?php endif; ?></td>
              <td>
                <div class="wp-actions-inline">
                  <?php if ($i > 0): ?>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="move_up">
                    <input type="hidden" name="idx" value="<?= $i ?>">
                    <button type="submit" class="wip-btn wip-btn--secondary wip-btn--sm" title="Monter">↑</button>
                  </form>
                  <?php endif; ?>
                  <?php if ($i < count($links) - 1): ?>
                  <form method="post" style="display:inline;">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="move_down">
                    <input type="hidden" name="idx" value="<?= $i ?>">
                    <button type="submit" class="wip-btn wip-btn--secondary wip-btn--sm" title="Descendre">↓</button>
                  </form>
                  <?php endif; ?>
                  <a href="/equipe/admin/links.php?edit=<?= $i ?>#ajouter" class="wip-btn wip-btn--secondary wip-btn--sm">Éditer</a>
                  <form method="post" style="display:inline;" onsubmit="return confirm('Retirer « <?= htmlspecialchars(addslashes($l['label'])) ?> » de la grille ?');">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="idx" value="<?= $i ?>">
                    <button type="submit" class="wip-btn wip-btn--tertiary wip-btn--sm" style="color:var(--danger);">Supprimer</button>
                  </form>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>

  <!-- ── Barre de navigation ── -->
  <div id="navbar" style="display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:16px;margin:48px 0 24px;scroll-margin-top:90px;">
    <div>
      <h2 class="h1" style="margin:0 0 4px;">Barre de navigation</h2>
      <p class="corps" style="color:var(--ink-muted);margin:0;">
        Choisissez les liens du menu en haut de page, leur ordre, leur nom et qui les voit. Les pages du portail gardent leurs droits
        (Badges : équipes habilitées ; Gérer la grille et Connexions : admins).
      </p>
    </div>
    <form method="post" onsubmit="return confirm('Remettre la barre de navigation par défaut ?');">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="action" value="nav_reinitialiser">
      <button type="submit" class="wip-btn wip-btn--secondary wip-btn--sm">Barre par défaut</button>
    </form>
  </div>

  <div class="wp-admin-grid">
    <section id="nav-form" class="wip-card wip-card--pole" style="--pole-color:var(--jaune-ocre);scroll-margin-top:90px;">
      <?php $navInt = $navEdit && $navEdit['cle'] !== ''; ?>
      <p class="wip-card__eyebrow"><?= $navEdit ? ($navInt ? 'Page du portail' : 'Lien libre') : 'Nouveau lien' ?></p>
      <h2 class="wip-card__title"><?= $navEdit ? 'Modifier « ' . htmlspecialchars($navEdit['label']) . ' »' : 'Ajouter à la barre' ?></h2>
      <form method="post" class="wp-form-stack" style="margin-top:8px;">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="action" value="nav_enregistrer">
        <input type="hidden" name="idx" value="<?= (int) $navIdx ?>">
        <div class="wip-field">
          <label class="wip-field__label" for="n-label">Nom affiché *</label>
          <input class="wip-input" id="n-label" name="nav_label" type="text" maxlength="40" required placeholder="Ex. Agenda" value="<?= htmlspecialchars($navEdit['label'] ?? '') ?>">
        </div>
        <div class="wip-field">
          <label class="wip-field__label" for="n-url">Adresse <?= $navInt ? '' : '*' ?></label>
          <?php if ($navInt): ?>
          <input class="wip-input" id="n-url" type="text" value="<?= htmlspecialchars($navEdit['url']) ?>" disabled>
          <span class="wip-field__hint">Page du portail : adresse fixe.</span>
          <?php else: ?>
          <input class="wip-input" id="n-url" name="nav_url" type="text" required placeholder="https://… ou /docs/…" value="<?= htmlspecialchars($navEdit['url'] ?? '') ?>">
          <?php endif; ?>
        </div>
        <div class="wip-field">
          <label class="wip-field__label" for="n-vis">Visible pour</label>
          <select class="wip-select" id="n-vis" name="nav_visible_pour">
            <?php foreach ($visLib as $k => $v): ?>
            <option value="<?= $k ?>" <?= ($navEdit['visible_pour'] ?? 'tous') === $k ? 'selected' : '' ?>><?= $v ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div id="n-roles-champ" class="wp-form-stack">
        <div class="wip-field">
          <label class="wip-field__label" for="n-roles">Groupes autorisés</label>
          <input class="wip-input" id="n-roles" name="nav_roles" type="text" list="n-roles-liste" placeholder="groupe:coordinateurs, groupe:administration" value="<?= htmlspecialchars(implode(', ', $navEdit['roles'] ?? [])) ?>">
          <datalist id="n-roles-liste"><?php foreach ($rolesConnus as $r): ?><option value="<?= htmlspecialchars($r) ?>"><?php endforeach; ?></datalist>
          <span class="wip-field__hint">Séparés par des virgules. Les admins voient toujours le lien.</span>
        </div>
        <div class="wip-field">
          <label class="wip-field__label" for="n-emails">Personnes autorisées (adresses)</label>
          <input class="wip-input" id="n-emails" name="nav_emails" type="text" placeholder="prenom.nom@maison-europe-wipsee.fr" value="<?= htmlspecialchars(implode(', ', $navEdit['emails'] ?? [])) ?>">
        </div>
        </div>
        <?php if (!$navInt): ?>
        <label class="wip-checkbox"><input type="checkbox" name="nav_new_tab" value="1" <?= ($navEdit['new_tab'] ?? true) ? 'checked' : '' ?>> Ouvrir dans un nouvel onglet</label>
        <?php endif; ?>
        <?php if (!empty($navInteg[$navEdit['cle'] ?? '']['verrou'])): ?>
        <input type="hidden" name="nav_affiche" value="1">
        <?php else: ?>
        <label class="wip-checkbox"><input type="checkbox" name="nav_affiche" value="1" <?= ($navEdit['affiche'] ?? true) ? 'checked' : '' ?>> Afficher dans la barre</label>
        <?php endif; ?>
        <div class="wp-actions-inline" style="margin-top:4px;">
          <button type="submit" class="wip-btn wip-btn--primary"><?= $navEdit ? 'Enregistrer' : 'Ajouter le lien' ?></button>
          <?php if ($navEdit): ?><a href="/equipe/admin/links.php#navbar" class="wip-btn wip-btn--tertiary">Annuler</a><?php endif; ?>
        </div>
      </form>
    </section>

    <section>
      <div class="wip-table-wrap">
        <table class="wip-table wip-table--zebra">
          <thead><tr><th scope="col">Entrée</th><th scope="col">Visible pour</th><th scope="col">Actions</th></tr></thead>
          <tbody>
            <?php foreach ($nav as $i => $it): $d = $navInteg[$it['cle']] ?? null; $verrou = !empty($d['verrou']); ?>
            <tr<?= $it['affiche'] ? '' : ' style="opacity:.55;"' ?>>
              <td>
                <div style="font-weight:700;color:var(--ink);"><?= htmlspecialchars($it['label']) ?>
                  <?php if (!$it['affiche']): ?><span class="wip-badge" style="margin-left:6px;">Masqué</span><?php endif; ?>
                </div>
                <div style="font-size:12px;color:var(--ink-subtle);word-break:break-all;">
                  <?= $d ? 'Page du portail · ' : 'Lien · ' ?><?= htmlspecialchars($it['url']) ?><?= $it['new_tab'] ? ' ↗' : '' ?>
                </div>
              </td>
              <td style="font-size:14px;">
                <?= htmlspecialchars(acl_resume(acl_regle_visibilite($it))) ?>
                <?php if ($d && $d['droit'] === 'admin'): ?><div style="font-size:12px;color:var(--ink-subtle);">Toujours réservé aux admins</div><?php endif; ?>
                <?php if ($d && $d['droit'] && $d['droit'] !== 'admin'): ?><div style="font-size:12px;color:var(--ink-subtle);">et droit « <?= htmlspecialchars(acl_permissions()[$d['droit']]['libelle']) ?> » (<a href="/equipe/admin/acces.php">droits d’accès</a>)</div><?php endif; ?>
              </td>
              <td>
                <div class="wp-actions-inline">
                  <?php foreach ([['nav_monter', '↑', 'Monter', $i > 0], ['nav_descendre', '↓', 'Descendre', $i < count($nav) - 1]] as [$a, $sym, $tit, $ok]): if ($ok): ?>
                  <form method="post" style="display:inline;"><input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="action" value="<?= $a ?>"><input type="hidden" name="idx" value="<?= $i ?>"><button type="submit" class="wip-btn wip-btn--secondary wip-btn--sm" title="<?= $tit ?>"><?= $sym ?></button></form>
                  <?php endif; endforeach; ?>
                  <a href="/equipe/admin/links.php?nav=<?= $i ?>#nav-form" class="wip-btn wip-btn--secondary wip-btn--sm">Éditer</a>
                  <?php if (!$verrou): ?>
                  <form method="post" style="display:inline;"><input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="action" value="nav_basculer"><input type="hidden" name="idx" value="<?= $i ?>"><button type="submit" class="wip-btn wip-btn--tertiary wip-btn--sm"><?= $it['affiche'] ? 'Masquer' : 'Afficher' ?></button></form>
                  <?php endif; ?>
                  <?php if (!$d): ?>
                  <form method="post" style="display:inline;" onsubmit="return confirm('Retirer ce lien de la barre ?');"><input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="action" value="nav_supprimer"><input type="hidden" name="idx" value="<?= $i ?>"><button type="submit" class="wip-btn wip-btn--tertiary wip-btn--sm" style="color:var(--danger);">Supprimer</button></form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</main>
<script>
(function () {
  [['n-vis', 'n-roles-champ'], ['f-vis', 'f-vis-liste']].forEach(function (x) {
    var s = document.getElementById(x[0]), c = document.getElementById(x[1]);
    if (!s || !c) return;
    function maj() { c.hidden = s.value !== 'roles'; }
    s.addEventListener('change', maj); maj();
  });
})();
</script>

<?php portal_render_footer(); ?>
</body>
</html>
