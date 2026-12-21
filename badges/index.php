<?php
// ============================================================
//  Badges — tableau de bord (gestion)
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

portal_start_session();
$user = badges_require_gestion('/equipe/badges/');
$flash = badges_flash();
$stats = badges_stats();
$recents = array_slice(badges_attributions(), 0, 6);
$catalogue = badges_lister(false);

portal_render_head('Badges');
?>
<body>
<?php portal_render_header($user, 'badges'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Badges numériques</p>
      <h1 class="wp-docs-head__titre">Badges</h1>
      <p class="wp-docs-head__texte">Valorisez l’engagement des volontaires, stagiaires et bénévoles : chaque badge est envoyé par mail, se télécharge, s’ajoute à LinkedIn et se vérifie par QR code.</p>
    </div>
    <a class="wip-btn wip-btn--primary" href="/equipe/badges/attribuer.php">+ Attribuer un badge</a>
  </section>

  <?php badges_onglets('accueil'); ?>

  <div class="wp-badges-stats">
    <div class="wip-card wp-badges-stat"><span class="wp-badges-stat__n"><?= $stats['attributions'] ?></span><span class="wp-badges-stat__l">badges attribués</span></div>
    <div class="wip-card wp-badges-stat"><span class="wp-badges-stat__n"><?= $stats['annee'] ?></span><span class="wp-badges-stat__l">en <?= date('Y') ?></span></div>
    <div class="wip-card wp-badges-stat"><span class="wp-badges-stat__n"><?= $stats['destinataires'] ?></span><span class="wp-badges-stat__l">titulaires</span></div>
    <div class="wip-card wp-badges-stat"><span class="wp-badges-stat__n"><?= $stats['badges'] ?></span><span class="wp-badges-stat__l">badges au catalogue</span></div>
  </div>

  <div class="wp-cat-header"><h2 class="wp-cat-title">Dernières attributions</h2><a class="wip-card__link" href="/equipe/badges/historique.php">Tout l’historique</a></div>
  <?php if (!$recents): ?>
    <div class="wp-empty-search"><p style="margin:0;">Aucun badge attribué pour l’instant.</p></div>
  <?php else: ?>
  <div class="wip-table-wrap">
    <table class="wip-table wip-table--zebra wp-badges-table">
      <thead><tr><th>Titulaire</th><th>Badge</th><th>Date</th><th>Statut</th></tr></thead>
      <tbody>
      <?php foreach ($recents as $a): ?>
        <tr>
          <td><strong><?= htmlspecialchars($a['prenom'] . ' ' . $a['nom']) ?></strong><br><span class="wp-badges-sous"><?= htmlspecialchars($a['email']) ?></span></td>
          <td><?= htmlspecialchars($a['badge_nom']) ?></td>
          <td><?= htmlspecialchars(date('d/m/Y', strtotime($a['date_attribution']))) ?></td>
          <td><?php include __DIR__ . '/_statut.php'; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <div class="wp-cat-header" style="margin-top:32px;"><h2 class="wp-cat-title">Catalogue</h2><a class="wip-card__link" href="/equipe/badges/catalogue.php">Gérer le catalogue</a></div>
  <div class="wp-badges-grille">
    <?php foreach ($catalogue as $b): ?>
    <a class="wip-card wp-badges-tuile" href="/equipe/badges/attribuer.php?badge=<?= (int) $b['id'] ?>" title="Attribuer « <?= htmlspecialchars($b['nom']) ?> »">
      <img src="<?= htmlspecialchars(badges_url_image($b['image'])) ?>" alt="" loading="lazy">
      <span class="wp-badges-tuile__nom"><?= htmlspecialchars($b['nom']) ?></span>
      <span class="wp-badges-sous"><?= (int) $b['nb'] ?> attribué<?= $b['nb'] > 1 ? 's' : '' ?></span>
    </a>
    <?php endforeach; ?>
  </div>
</main>
<?php badges_toast($flash); portal_render_footer(); ?>
</body>
</html>
