<?php
// ============================================================
//  Badges — créer / modifier un badge du catalogue
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

portal_start_session();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$user = badges_require_gestion('/equipe/badges/badge.php' . ($id ? '?id=' . $id : ''));
$csrf = portal_csrf_token('badges_csrf');
$badge = $id ? badges_lire($id) : null;
if ($id && !$badge) {
    header('Location: /equipe/badges/catalogue.php');
    exit;
}
$erreur = '';
$v = [
    'nom'         => (string) ($_POST['nom'] ?? $badge['nom'] ?? ''),
    'description' => (string) ($_POST['description'] ?? $badge['description'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $erreur = 'Votre session a expiré : rechargez la page et recommencez.';
    } else {
        try {
            badges_enregistrer($badge ? (int) $badge['id'] : null, $v['nom'], $v['description'], $_FILES['image'] ?? [], $user);
            badges_flash($badge ? 'Badge modifié.' : 'Badge ajouté au catalogue.');
            header('Location: /equipe/badges/catalogue.php');
            exit;
        } catch (RuntimeException $e) {
            $erreur = $e->getMessage();
        }
    }
}

portal_render_head($badge ? 'Modifier « ' . $badge['nom'] . ' »' : 'Nouveau badge');
?>
<body>
<?php portal_render_header($user, 'badges'); ?>
<main class="wp-main wp-docs">
  <nav class="wp-docs-fil" aria-label="Fil d’Ariane">
    <a href="/equipe/badges/">Badges</a> <span aria-hidden="true">›</span>
    <a href="/equipe/badges/catalogue.php">Catalogue</a> <span aria-hidden="true">›</span>
    <span><?= $badge ? 'Modifier' : 'Nouveau badge' ?></span>
  </nav>

  <?php if ($erreur !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert" style="margin-bottom:16px;">
    <div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($erreur) ?></p></div>
  </div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" class="wip-card wp-badges-edition">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
    <?php if ($badge): ?><input type="hidden" name="id" value="<?= (int) $badge['id'] ?>"><?php endif; ?>

    <div class="wp-badges-edition__image">
      <img id="apercu" src="<?= $badge ? htmlspecialchars(badges_url_image($badge['image'])) : '' ?>" alt="" <?= $badge ? '' : 'hidden' ?>>
      <label class="wip-field__label" for="image"><?= $badge ? 'Remplacer l’image' : 'Image du badge' ?></label>
      <input class="wip-input" id="image" name="image" type="file" accept="image/png,image/jpeg,image/webp,image/gif" <?= $badge ? '' : 'required' ?>>
      <p class="wip-field__hint">PNG à fond transparent conseillé, carré, 5 Mo au plus.<?= $badge && (int) $badge['nb_total'] > 0 ? ' Les images déjà téléchargées par les titulaires ne changent pas.' : '' ?></p>
    </div>

    <div class="wp-badges-edition__champs">
      <div class="wip-field">
        <label class="wip-field__label" for="nom">Nom du badge</label>
        <input class="wip-input" id="nom" name="nom" required maxlength="120" value="<?= htmlspecialchars($v['nom']) ?>" placeholder="Ex. : Volontaire Service Civique">
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="description">Ce que valide le badge</label>
        <textarea class="wip-textarea" id="description" name="description" rows="12" maxlength="4000"><?= htmlspecialchars($v['description']) ?></textarea>
        <p class="wip-field__hint">Affiché dans le mail et sur la page de vérification publique (compétences, engagement…).</p>
      </div>
      <div class="wp-doc-form__boutons">
        <button class="wip-btn wip-btn--primary" type="submit"><?= $badge ? 'Enregistrer' : 'Ajouter au catalogue' ?></button>
        <a class="wip-btn wip-btn--secondary" href="/equipe/badges/catalogue.php">Annuler</a>
      </div>
    </div>
  </form>
</main>
<?php portal_render_footer(); ?>
<script>
document.getElementById('image').addEventListener('change', function () {
  var f = this.files[0], img = document.getElementById('apercu');
  if (!f) return;
  img.src = URL.createObjectURL(f); img.hidden = false;
});
</script>
</body>
</html>
