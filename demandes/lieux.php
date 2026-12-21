<?php
// ============================================================
//  Demandes — projets de mobilité proposés dans le formulaire public de candidature
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

portal_start_session();
$user = demandes_require_gestion('/demandes/lieux.php');
$csrf = portal_csrf_token('demandes_csrf');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        demandes_flash('Session expirée : rechargez la page et recommencez.');
    } elseif (($_POST['action'] ?? '') === 'enregistrer') {
        if (trim((string) ($_POST['nom'] ?? '')) === '') {
            demandes_flash('Donnez un nom au projet.');
        } else {
            demandes_lieu_enregistrer($_POST);
            demandes_flash('Projet « ' . trim((string) $_POST['nom']) . ' » enregistré.');
        }
    } elseif (($_POST['action'] ?? '') === 'supprimer') {
        $l = demandes_lieu((int) ($_POST['lieu'] ?? 0));
        if ($l && demandes_lieu_utilise((int) $l['id']) === 0) {
            demandes_db()->prepare('DELETE FROM lieux WHERE id = ?')->execute([(int) $l['id']]);
            demandes_flash('Projet « ' . $l['nom'] . ' » supprimé.');
        } elseif ($l) {
            demandes_flash('Des candidatures portent sur ce projet : fermez-le plutôt (case « ouvert aux candidatures »).');
        }
    }
    header('Location: /demandes/lieux.php');
    exit;
}

$flash = demandes_flash();
$lieux = demandes_lieux();
$edit = demandes_lieu((int) ($_GET['modifier'] ?? 0));
$e = fn ($s) => htmlspecialchars((string) $s);

portal_render_head('Projets de mobilité');
?>
<body>
<?php portal_render_header($user, 'demandes'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Demandes du public</p>
      <h1 class="wp-docs-head__titre">Projets de mobilité</h1>
    </div>
  </section>
  <?php demandes_onglets('lieux'); ?>
  <p class="wp-dem-texte" style="max-width:760px;">Les projets <strong>ouverts</strong> sont proposés dans le formulaire public de <a href="/candidature/?type=mobilite" target="_blank" rel="noopener">candidature mobilité</a>. Un projet « Discover EU » rend le RIB obligatoire à l’étape 2.</p>

  <div class="wp-dem-fiche">
    <div class="wp-dem-fiche__infos">
      <?php if (!$lieux): ?>
      <div class="wp-empty-search"><p style="margin:0;">Aucun projet pour le moment : ajoutez-en un pour ouvrir les candidatures mobilité.</p></div>
      <?php else: ?>
      <div class="wip-table-wrap">
        <table class="wip-table wip-table--zebra">
          <thead><tr><th>Projet</th><th>Dates</th><th>Candidatures</th><th>État</th><th><span class="wip-sr-only">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($lieux as $l): $n = demandes_lieu_utilise((int) $l['id']); ?>
            <tr>
              <td><strong><?= $e($l['nom']) ?></strong><?= $l['discover_eu'] ? ' <span class="wip-badge wip-badge--info">Discover EU</span>' : '' ?><?php if ($l['description'] !== ''): ?><br><span class="wp-badges-sous"><?= $e(mb_strimwidth($l['description'], 0, 140, '…')) ?></span><?php endif; ?></td>
              <td class="wp-dem-nowrap"><?= $e(trim(demandes_date_fr($l['date_debut']) . ($l['date_fin'] ? ' → ' . demandes_date_fr($l['date_fin']) : ''))) ?: '—' ?></td>
              <td><?= $n ? '<a href="/demandes/?g=candidatures&amp;lieu=' . (int) $l['id'] . '">' . $n . '</a>' : '0' ?></td>
              <td><span class="wip-badge wip-badge--<?= $l['actif'] ? 'succes' : 'neutre' ?>"><?= $l['actif'] ? 'Ouvert' : 'Fermé' ?></span></td>
              <td class="wp-dem-nowrap">
                <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/demandes/lieux.php?modifier=<?= (int) $l['id'] ?>#form">Modifier</a>
                <a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/candidature/?type=mobilite&amp;projet=<?= (int) $l['id'] ?>" target="_blank" rel="noopener" title="Lien direct vers le formulaire, projet présélectionné">Lien</a>
                <?php if (!$n): ?>
                <form method="post" class="wp-dem-inline" data-confirmer="Supprimer ce projet ?"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="lieu" value="<?= (int) $l['id'] ?>"><button class="wp-dem-lien-btn wp-dem-danger" name="action" value="supprimer">Supprimer</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <aside class="wp-dem-fiche__actions">
      <form method="post" class="wip-card wp-dem-bloc wp-dem-pile" id="form">
        <h2 class="wp-dem-bloc__titre"><?= $edit ? 'Modifier le projet' : 'Ajouter un projet' ?></h2>
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="enregistrer">
        <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="wip-field"><label class="wip-field__label" for="ln">Nom</label><input class="wip-input" id="ln" name="nom" required maxlength="150" value="<?= $e($edit['nom'] ?? '') ?>" placeholder="Ex. : Échange de jeunes — Lisbonne"></div>
        <div class="wip-field"><label class="wip-field__label" for="ld">Description (affichée aux candidat·es)</label><textarea class="wip-textarea" id="ld" name="description" rows="4"><?= $e($edit['description'] ?? '') ?></textarea></div>
        <div class="wp-dem-ligne">
          <div class="wip-field"><label class="wip-field__label" for="l1">Début</label><input class="wip-input" type="date" id="l1" name="date_debut" value="<?= $e($edit['date_debut'] ?? '') ?>"></div>
          <div class="wip-field"><label class="wip-field__label" for="l2">Fin</label><input class="wip-input" type="date" id="l2" name="date_fin" value="<?= $e($edit['date_fin'] ?? '') ?>"></div>
        </div>
        <label class="wip-checkbox"><input type="checkbox" name="actif" value="1" <?= !$edit || $edit['actif'] ? 'checked' : '' ?>> <span>Ouvert aux candidatures</span></label>
        <label class="wip-checkbox"><input type="checkbox" name="discover_eu" value="1" <?= !empty($edit['discover_eu']) ? 'checked' : '' ?>> <span>Projet Discover EU (RIB obligatoire)</span></label>
        <div class="wp-dem-ligne">
          <button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Enregistrer</button>
          <?php if ($edit): ?><a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/demandes/lieux.php">Annuler</a><?php endif; ?>
        </div>
      </form>
    </aside>
  </div>
</main>
<div id="wp-toast" class="wp-toast" role="status"<?= $flash === '' ? ' hidden' : '' ?>><?= $e($flash) ?></div>
<?php portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  if (t && !t.hidden) setTimeout(function () { t.hidden = true; }, 4000);
  document.querySelectorAll('form[data-confirmer]').forEach(function (f) {
    f.addEventListener('submit', function (ev) { if (!window.confirm(f.dataset.confirmer)) ev.preventDefault(); });
  });
})();
</script>
</body>
</html>
