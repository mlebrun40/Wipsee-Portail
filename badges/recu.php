<?php
// ============================================================
//  Page du ou de la titulaire : /badges/r/<lien>
//  Télécharger son badge, l'ajouter à LinkedIn, partager le lien de vérification.
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

$a = badges_attribution((string) ($_GET['l'] ?? ''));
if (!$a || $a['revoque_le'] !== null) {
    // Même réponse que la vérification (badge inconnu ou révoqué).
    require __DIR__ . '/verifier.php';
    exit;
}
$urlVerif = badges_url_verif($a['lien']);
$final = '/badges/media.php?t=final&l=' . $a['lien'];

badges_public_debut('Mon badge « ' . $a['badge_nom'] . ' »');
?>
<section class="wip-card wp-badge-carte">
  <p class="wp-badge-carte__surtitre">Félicitations <?= htmlspecialchars($a['prenom']) ?> !</p>
  <h1 class="wp-badge-carte__nom"><?= htmlspecialchars($a['badge_nom']) ?></h1>
  <img class="wp-badge-carte__final" src="<?= htmlspecialchars($final) ?>" alt="Votre badge <?= htmlspecialchars($a['badge_nom']) ?> avec son QR code de vérification">

  <div class="wp-badge-actions">
    <a class="wip-btn wip-btn--primary" href="<?= htmlspecialchars($final) ?>&amp;dl=1">Télécharger mon badge</a>
    <a class="wip-btn wp-btn-linkedin" href="<?= htmlspecialchars(badges_lien_linkedin($a)) ?>" target="_blank" rel="noopener">Ajouter à LinkedIn</a>
  </div>

  <dl class="wp-badge-infos">
    <div><dt>Attribué à</dt><dd><?= htmlspecialchars($a['prenom'] . ' ' . $a['nom']) ?></dd></div>
    <div><dt>Date</dt><dd><?= htmlspecialchars(badges_date_fr($a['date_attribution'])) ?></dd></div>
    <div><dt>Émetteur</dt><dd><?= htmlspecialchars(BADGES_EMETTEUR) ?></dd></div>
  </dl>

  <?php if (trim($a['badge_description']) !== ''): ?>
  <div class="wp-badge-carte__desc">
    <h2>Ce que valide ce badge</h2>
    <p><?= nl2br(htmlspecialchars($a['badge_description'])) ?></p>
  </div>
  <?php endif; ?>

  <div class="wp-badge-partage">
    <label class="wip-field__label" for="lien-verif">Lien de vérification à partager (CV, candidature…)</label>
    <div class="wp-badge-partage__ligne">
      <input class="wip-input" id="lien-verif" readonly value="<?= htmlspecialchars($urlVerif) ?>">
      <button type="button" class="wip-btn wip-btn--secondary" id="copier">Copier</button>
    </div>
  </div>
</section>
<script>
document.getElementById('copier').addEventListener('click', function () {
  var b = this, i = document.getElementById('lien-verif');
  (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.reject()).then(function () {
    b.textContent = 'Copié'; setTimeout(function () { b.textContent = 'Copier'; }, 2000);
  }, function () { i.select(); });
});
</script>
<?php badges_public_fin();
