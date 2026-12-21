<?php
// ============================================================
//  Demandes du public — liste (RDV / candidatures), filtres, export
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

portal_start_session();
$user = demandes_require_gestion('/equipe/demandes/');

$g = ($_GET['g'] ?? 'rdv') === 'candidatures' ? 'candidatures' : 'rdv';
$f = [
    'groupe'  => $g,
    'statut'  => (string) ($_GET['statut'] ?? ''),
    'suivi'   => (string) ($_GET['suivi'] ?? ''),
    'q'       => trim((string) ($_GET['q'] ?? '')),
    'type'    => $g === 'candidatures' && demandes_est_candidature((string) ($_GET['type'] ?? '')) ? (string) $_GET['type'] : '',
    'attente' => $g === 'rdv' ? (string) ($_GET['attente'] ?? '') : '',
    'lieu'    => $g === 'candidatures' ? (int) ($_GET['lieu'] ?? 0) : 0,
];
if ($f['suivi'] === 'moi') {
    $f['suivi'] = mb_strtolower((string) $user['email']);
}
$liste = demandes_lister($f);
$statuts = $g === 'rdv' ? demandes_statuts_rdv() : demandes_statuts_candidature();
$equipe = demandes_equipe();
$suivis = array_unique(array_filter(array_column(demandes_lister(['groupe' => $g]), 'suivi_par')));
$types = demandes_types();
$champsRdv = demandes_champs('rdv');
$flash = demandes_flash();
$filtresActifs = array_filter(array_diff_key($f, ['groupe' => 1]));
$qs = http_build_query(array_filter(['g' => $g] + array_intersect_key($_GET, array_flip(['statut', 'suivi', 'q', 'type', 'attente', 'lieu']))));

portal_render_head('Demandes du public');
?>
<body>
<?php portal_render_header($user, 'demandes'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Demandes du public</p>
      <h1 class="wp-docs-head__titre"><?= $g === 'rdv' ? 'Demandes de rendez-vous' : 'Candidatures' ?></h1>
    </div>
    <div class="wp-dem-liens-publics">
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="<?= $g === 'rdv' ? '/rdv/' : '/candidature/' ?>" target="_blank" rel="noopener">Voir la page publique ↗</a>
      <button type="button" class="wip-btn wip-btn--tertiary wip-btn--sm" data-copier="<?= htmlspecialchars(demandes_url($g === 'rdv' ? '/rdv/' : '/candidature/')) ?>">Copier le lien public</button>
    </div>
  </section>
  <?php demandes_onglets($g); ?>

  <form class="wp-dem-filtres" method="get" action="/equipe/demandes/" role="search">
    <input type="hidden" name="g" value="<?= $g ?>">
    <div class="wp-dem-filtres__q">
      <label class="wip-sr-only" for="q">Rechercher</label>
      <input id="q" class="wip-input" type="search" name="q" value="<?= htmlspecialchars($f['q']) ?>" placeholder="Nom, e-mail, téléphone, texte…">
    </div>
    <select name="statut" class="wip-select" aria-label="Statut">
      <option value="">Tous les statuts</option>
      <option value="en_cours" <?= $f['statut'] === 'en_cours' ? 'selected' : '' ?>>À traiter</option>
      <?php foreach ($statuts as $k => $l): ?><option value="<?= $k ?>" <?= $f['statut'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($l) ?></option><?php endforeach; ?>
    </select>
    <select name="suivi" class="wip-select" aria-label="Suivi par">
      <option value="">Suivi par : tout le monde</option>
      <option value="moi" <?= ($_GET['suivi'] ?? '') === 'moi' ? 'selected' : '' ?>>Suivi par moi</option>
      <option value="aucun" <?= $f['suivi'] === 'aucun' ? 'selected' : '' ?>>Personne (à attribuer)</option>
      <?php foreach ($suivis as $s): ?><option value="<?= htmlspecialchars($s) ?>" <?= $f['suivi'] === $s && ($_GET['suivi'] ?? '') !== 'moi' ? 'selected' : '' ?>><?= htmlspecialchars(demandes_nom_equipe($s, $equipe)) ?></option><?php endforeach; ?>
    </select>
    <?php if ($g === 'rdv'): ?>
    <select name="attente" class="wip-select" aria-label="Attente">
      <option value="">Toutes les attentes</option>
      <?php foreach ($champsRdv['attentes']['options'] as $k => $l): ?><option value="<?= $k ?>" <?= $f['attente'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($l) ?></option><?php endforeach; ?>
    </select>
    <?php else: ?>
    <select name="type" class="wip-select" aria-label="Type">
      <option value="">Tous les types</option>
      <?php foreach ($types as $k => $t): if ($k === 'rdv') { continue; } ?><option value="<?= $k ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($t['court']) ?></option><?php endforeach; ?>
    </select>
    <select name="lieu" class="wip-select" aria-label="Projet de mobilité">
      <option value="">Tous les projets</option>
      <?php foreach (demandes_lieux() as $l): ?><option value="<?= (int) $l['id'] ?>" <?= $f['lieu'] === (int) $l['id'] ? 'selected' : '' ?>><?= htmlspecialchars($l['nom']) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Filtrer</button>
    <?php if ($filtresActifs): ?><a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/equipe/demandes/?g=<?= $g ?>">Effacer</a><?php endif; ?>
  </form>

  <?php if (!$liste): ?>
    <div class="wp-empty-search"><p style="margin:0;"><?= $filtresActifs ? 'Aucune demande ne correspond à ces filtres.' : ($g === 'rdv' ? 'Aucune demande de rendez-vous pour le moment.' : 'Aucune candidature pour le moment.') ?></p></div>
  <?php else: ?>
  <div class="wp-dem-barre-liste">
    <p class="wp-docs-compte" style="margin:0;"><?= count($liste) ?> demande<?= count($liste) > 1 ? 's' : '' ?></p>
    <a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/equipe/demandes/export.php?<?= htmlspecialchars($qs) ?>">Exporter (CSV)</a>
  </div>
  <div class="wip-table-wrap">
    <table class="wip-table wip-table--zebra wp-dem-table">
      <thead><tr>
        <th>Reçue le</th><th>Personne</th>
        <?php if ($g === 'rdv'): ?><th>Situation</th><th>Échange</th><th>Attentes</th><?php else: ?><th>Type</th><th>Détail</th><?php endif; ?>
        <th>Statut</th><th>Suivi par</th>
      </tr></thead>
      <tbody>
      <?php foreach ($liste as $d): $url = '/equipe/demandes/fiche.php?id=' . (int) $d['id']; ?>
        <tr>
          <td class="wp-dem-nowrap"><?= htmlspecialchars(demandes_date_fr($d['cree_le'])) ?></td>
          <td><a class="wp-dem-lien-fiche" href="<?= $url ?>"><strong><?= htmlspecialchars(demandes_nom_complet($d)) ?></strong></a><br><span class="wp-badges-sous"><?= htmlspecialchars($d['email']) ?></span></td>
          <?php if ($g === 'rdv'): ?>
          <td><?= htmlspecialchars(demandes_valeur_texte($champsRdv['statut'], $d['donnees']['statut'] ?? '')) ?></td>
          <td><?= htmlspecialchars(['visio' => 'Visio', 'presentiel' => 'Présentiel', 'telephone' => 'Téléphone'][$d['donnees']['mode_rdv'] ?? ''] ?? '') ?></td>
          <td class="wp-dem-attentes"><?= htmlspecialchars(demandes_valeur_texte($champsRdv['attentes'], $d['donnees']['attentes'] ?? [])) ?></td>
          <?php else: ?>
          <td><?= $types[$d['type']]['icone'] ?> <?= htmlspecialchars($types[$d['type']]['court']) ?></td>
          <td><?= htmlspecialchars($d['type'] === 'mobilite' ? (demandes_lieu((int) ($d['donnees']['lieu_id'] ?? 0))['nom'] ?? '') : ($d['type'] === 'stage' ? (string) ($d['donnees']['stage_domaine'] ?? '') : '')) ?><?php $age = demandes_age($d['date_naissance']); if ($age !== null): ?> <span class="wp-badges-sous">· <?= $age ?> ans</span><?php endif; ?></td>
          <?php endif; ?>
          <td><span class="wip-badge wip-badge--<?= demandes_statut_couleur($d) ?>"><?= htmlspecialchars(demandes_statut_libelle($d)) ?></span></td>
          <td><?= htmlspecialchars(demandes_nom_equipe($d['suivi_par'], $equipe)) ?: '<span class="wp-badges-sous">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</main>
<div id="wp-toast" class="wp-toast" role="status"<?= $flash === '' ? ' hidden' : '' ?>><?= htmlspecialchars($flash) ?></div>
<?php portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  if (t && !t.hidden) setTimeout(function () { t.hidden = true; }, 4000);
  document.querySelectorAll('[data-copier]').forEach(function (b) {
    b.addEventListener('click', function () { navigator.clipboard.writeText(b.dataset.copier).then(function () { b.textContent = 'Lien copié'; }); });
  });
  document.querySelectorAll('.wp-dem-filtres select').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });
})();
</script>
</body>
</html>
