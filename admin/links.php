<?php
// ============================================================
//  Administration — Gestion de la grille d'applications
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';

$user = portal_require_admin('/admin/links.php');
$csrf = portal_csrf_token('admin_links_csrf');

$flash     = '';
$flashType = 'succes';
$editLink  = null;
$editIdx   = -1;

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
                header('Location: /admin/links.php');
                exit;
            }
        } elseif ($action === 'delete' && isset($links[$idx])) {
            $label = $links[$idx]['label'];
            array_splice($links, $idx, 1);
            portal_save_links($links);
            $_SESSION['admin_flash'] = ['Application « ' . $label . ' » retirée de la grille.', 'succes'];
            header('Location: /admin/links.php');
            exit;
        } elseif (($action === 'move_up' || $action === 'move_down') && isset($links[$idx])) {
            $target = $action === 'move_up' ? $idx - 1 : $idx + 1;
            if (isset($links[$target])) {
                [$links[$idx], $links[$target]] = [$links[$target], $links[$idx]];
                portal_save_links($links);
                $_SESSION['admin_flash'] = ['Ordre de la grille mis à jour.', 'succes'];
            }
            header('Location: /admin/links.php');
            exit;
        } elseif ($action === 'reset') {
            portal_save_links(PORTAL_LINKS);
            $_SESSION['admin_flash'] = ['Grille réinitialisée avec les applications par défaut.', 'info'];
            header('Location: /admin/links.php');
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
        <a class="wip-breadcrumb__link" href="/">Portail</a>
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

        <label class="wip-checkbox">
          <input type="checkbox" name="new_tab" value="1" <?= (!isset($editLink['new_tab']) || $editLink['new_tab']) ? 'checked' : '' ?>>
          Ouvrir dans un nouvel onglet
        </label>

        <div class="wp-actions-inline" style="margin-top:4px;">
          <button type="submit" class="wip-btn wip-btn--primary"><?= $editLink ? 'Enregistrer les modifications' : 'Ajouter l’application' ?></button>
          <?php if ($editLink): ?>
          <a href="/admin/links.php" class="wip-btn wip-btn--tertiary">Annuler</a>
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
                  <a href="/admin/links.php?edit=<?= $i ?>#ajouter" class="wip-btn wip-btn--secondary wip-btn--sm">Éditer</a>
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
</main>

<?php portal_render_footer(); ?>
</body>
</html>
