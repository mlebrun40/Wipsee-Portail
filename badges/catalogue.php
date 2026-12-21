<?php
// ============================================================
//  Badges — catalogue (liste, archivage, suppression)
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

portal_start_session();
$user = badges_require_gestion('/equipe/badges/catalogue.php');
$csrf = portal_csrf_token('badges_csrf');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $b = badges_lire((int) ($_POST['id'] ?? 0));
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        badges_flash('Session expirée : rechargez la page et recommencez.');
    } elseif ($b) {
        if (($_POST['action'] ?? '') === 'retirer') {
            $r = badges_supprimer_ou_archiver((int) $b['id']);
            badges_flash($r === 'archive'
                ? '« ' . $b['nom'] . ' » est archivé : il n’est plus proposé, mais les badges déjà délivrés restent valables.'
                : '« ' . $b['nom'] . ' » a été supprimé.');
        } elseif (($_POST['action'] ?? '') === 'restaurer') {
            badges_restaurer((int) $b['id']);
            badges_flash('« ' . $b['nom'] . ' » est de nouveau proposé.');
        }
    }
    header('Location: /equipe/badges/catalogue.php');
    exit;
}

$flash = badges_flash();
$badges = badges_lister();
portal_render_head('Catalogue des badges');
?>
<body>
<?php portal_render_header($user, 'badges'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Badges numériques</p>
      <h1 class="wp-docs-head__titre">Catalogue</h1>
    </div>
    <a class="wip-btn wip-btn--primary" href="/equipe/badges/badge.php">+ Nouveau badge</a>
  </section>
  <?php badges_onglets('catalogue'); ?>

  <div class="wp-badges-catalogue">
    <?php foreach ($badges as $b): ?>
    <article class="wip-card wp-badges-fiche<?= $b['archive'] ? ' wp-badges-fiche--archive' : '' ?>">
      <img src="<?= htmlspecialchars(badges_url_image($b['image'])) ?>" alt="" loading="lazy">
      <div class="wp-badges-fiche__corps">
        <h2 class="wp-badges-fiche__nom"><?= htmlspecialchars($b['nom']) ?>
          <?php if ($b['archive']): ?><span class="wip-badge wip-badge--neutre"><span class="wip-badge__dot"></span>Archivé</span><?php endif; ?>
        </h2>
        <p class="wp-badges-fiche__desc"><?= htmlspecialchars(mb_strimwidth(preg_replace('/\s+/', ' ', $b['description']), 0, 220, '…')) ?></p>
        <p class="wp-badges-sous"><a href="/equipe/badges/historique.php?badge=<?= (int) $b['id'] ?>"><?= (int) $b['nb'] ?> attribution<?= $b['nb'] > 1 ? 's' : '' ?></a></p>
        <div class="wp-actions-inline">
          <?php if (!$b['archive']): ?>
          <a class="wip-btn wip-btn--primary wip-btn--sm" href="/equipe/badges/attribuer.php?badge=<?= (int) $b['id'] ?>">Attribuer</a>
          <?php endif; ?>
          <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/equipe/badges/badge.php?id=<?= (int) $b['id'] ?>">Modifier</a>
          <form method="post" <?= $b['archive'] ? '' : 'data-confirmer="' . htmlspecialchars('Retirer « ' . $b['nom'] . ' » du catalogue ?' . ((int) $b['nb'] > 0 || badges_lire((int) $b['id'])['nb_total'] > 0 ? ' Il sera archivé : les badges déjà délivrés restent valables.' : ' Il n’a jamais été attribué et sera supprimé.')) . '"' ?>>
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
            <?php if ($b['archive']): ?>
            <button class="wip-btn wip-btn--tertiary wip-btn--sm" name="action" value="restaurer">Remettre au catalogue</button>
            <?php else: ?>
            <button class="wip-btn wip-btn--tertiary wip-btn--sm" name="action" value="retirer">Retirer</button>
            <?php endif; ?>
          </form>
        </div>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
</main>
<?php badges_toast($flash); portal_render_footer(); ?>
<script>
document.querySelectorAll('form[data-confirmer]').forEach(function (f) {
  f.addEventListener('submit', function (ev) { if (!confirm(f.dataset.confirmer)) ev.preventDefault(); });
});
</script>
</body>
</html>
