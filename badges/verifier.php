<?php
// ============================================================
//  Vérification publique d'un badge : /badges/v/<lien>
//  (cible du QR code et de l'URL de certification LinkedIn)
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

$a = badges_attribution((string) ($_GET['l'] ?? ''));
$valide = $a && $a['revoque_le'] === null;
if (!$a) {
    http_response_code(404);
}

badges_public_debut('Vérification de badge', $valide ? 'Badge « ' . $a['badge_nom'] . ' » délivré par ' . BADGES_EMETTEUR . '.' : '');
?>
<section class="wip-card wp-badge-carte">
  <?php if ($valide): ?>
    <div class="wp-badge-statut wp-badge-statut--ok" role="status">
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>
      Badge authentique
    </div>
    <img class="wp-badge-carte__image" src="<?= htmlspecialchars(badges_url_image($a['image'])) ?>" alt="">
    <h1 class="wp-badge-carte__nom"><?= htmlspecialchars($a['badge_nom']) ?></h1>
    <dl class="wp-badge-infos">
      <div><dt>Attribué à</dt><dd><?= htmlspecialchars($a['prenom'] . ' ' . $a['nom']) ?></dd></div>
      <div><dt>Date</dt><dd><?= htmlspecialchars(badges_date_fr($a['date_attribution'])) ?></dd></div>
      <div><dt>Émetteur</dt><dd><?= htmlspecialchars(BADGES_EMETTEUR) ?></dd></div>
      <div><dt>Identifiant</dt><dd><code><?= htmlspecialchars($a['lien']) ?></code></dd></div>
    </dl>
    <?php if (trim($a['badge_description']) !== ''): ?>
    <div class="wp-badge-carte__desc">
      <h2>Ce que valide ce badge</h2>
      <p><?= nl2br(htmlspecialchars($a['badge_description'])) ?></p>
    </div>
    <?php endif; ?>
  <?php elseif ($a): ?>
    <div class="wp-badge-statut wp-badge-statut--ko" role="status">Badge révoqué</div>
    <h1 class="wp-badge-carte__nom"><?= htmlspecialchars($a['badge_nom']) ?></h1>
    <p class="wp-badge-carte__texte">Ce badge a été retiré par l’émetteur le <?= htmlspecialchars(badges_date_fr($a['revoque_le'])) ?> et n’est plus valable.</p>
  <?php else: ?>
    <div class="wp-badge-statut wp-badge-statut--ko" role="status">Badge non reconnu</div>
    <p class="wp-badge-carte__texte">Ce lien ne correspond à aucun badge délivré par la <?= htmlspecialchars(BADGES_EMETTEUR) ?>. Vérifiez que l’adresse est complète.</p>
  <?php endif; ?>
</section>
<?php badges_public_fin();
