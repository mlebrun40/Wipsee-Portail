<?php
// ============================================================
//  Newsletters — aperçu assemblé d'une édition (lecture, copie, impression)
// ============================================================

require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
$id = (int) ($_GET['id'] ?? 0);
$user = nl_require_acces('/equipe/newsletters/apercu.php?id=' . $id);
$edition = nl_edition($id);
if (!$edition) {
    header('Location: /equipe/newsletters/');
    exit;
}
$projets = array_values(array_filter(nl_projets($id), fn ($p) => $p['elements']));
$vides = count(nl_projets($id)) - count($projets);
$e = fn ($s) => htmlspecialchars((string) $s);

portal_render_head('Aperçu — ' . nl_edition_titre($edition));
?>
<body>
<?php portal_render_header($user, 'newsletters'); ?>
<main class="wp-main wp-docs wp-nl">
  <nav class="wp-docs-fil wp-nl-pas-imprimer" aria-label="Fil d’Ariane">
    <a href="/equipe/newsletters/">Newsletters</a> <span aria-hidden="true">›</span>
    <a href="/equipe/newsletters/edition.php?id=<?= $id ?>"><?= $e(nl_mois_libelle($edition['mois'])) ?></a> <span aria-hidden="true">›</span> <span>Aperçu</span>
  </nav>

  <div class="wp-nl-apercu-barre wp-nl-pas-imprimer">
    <p class="wp-badges-sous">Tous les contenus, dans l’ordre des projets. Copiez-les dans votre outil d’envoi ; les photos en pleine taille sont dans le ZIP.<?= $vides ? ' ' . $vides . ' projet(s) sans contenu masqué(s).' : '' ?></p>
    <div class="wp-actions-inline">
      <button type="button" class="wip-btn wip-btn--primary wip-btn--sm" id="copier-tout">Copier tout le contenu</button>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/equipe/newsletters/photos.php?id=<?= $id ?>">Photos (ZIP)</a>
      <button type="button" class="wip-btn wip-btn--secondary wip-btn--sm" onclick="print()">Imprimer / PDF</button>
    </div>
  </div>

  <article class="wip-card wp-nl-apercu" id="contenu">
    <header class="wp-nl-apercu__tete">
      <p class="wp-nl-apercu__mois"><?= $e(nl_mois_libelle($edition['mois'])) ?></p>
      <h1><?= $e(nl_edition_titre($edition)) ?></h1>
    </header>
    <?php if (!$projets): ?>
      <p class="wp-badges-sous">Aucune contribution pour l’instant.</p>
    <?php endif; ?>
    <?php foreach ($projets as $p): ?>
    <section class="wp-nl-apercu__projet">
      <h2><?= $e($p['nom']) ?></h2>
      <?php foreach ($p['elements'] as $x): ?>
        <?php if ($x['type'] === 'texte'): ?>
          <?php if ($x['titre'] !== ''): ?><h3><?= $e($x['titre']) ?></h3><?php endif; ?>
          <div class="wp-doc-contenu"><?= nl_rendu_texte($x['texte']) ?></div>
        <?php elseif ($x['type'] === 'photo'): ?>
          <figure class="wp-nl-apercu__photo">
            <img src="<?= $e(nl_url_photo($x['fichier'])) ?>" alt="<?= $e($x['texte']) ?>" loading="lazy">
            <?php if ($x['texte'] !== '' || $x['credit'] !== ''): ?>
            <figcaption><?= $e($x['texte']) ?><?= $x['credit'] !== '' ? ' <span>© ' . $e($x['credit']) . '</span>' : '' ?></figcaption>
            <?php endif; ?>
          </figure>
        <?php else: ?>
          <p class="wp-nl-apercu__lien">→ <a href="<?= $e($x['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($x['titre'] !== '' ? $x['titre'] : $x['url']) ?></a><?= $x['texte'] !== '' ? ' — ' . $e($x['texte']) : '' ?></p>
        <?php endif; ?>
      <?php endforeach; ?>
      <p class="wp-nl-apercu__auteurs wp-nl-pas-imprimer">Contributions : <?= $e(implode(', ', array_unique(array_map(fn ($x) => $x['auteur_nom'] ?: $x['auteur'], $p['elements'])))) ?></p>
    </section>
    <?php endforeach; ?>
  </article>
</main>
<div id="wp-toast" class="wp-toast" role="status" hidden></div>
<?php portal_render_footer(); ?>
<script>
document.getElementById('copier-tout').addEventListener('click', function () {
  var src = document.getElementById('contenu').cloneNode(true), t = document.getElementById('wp-toast');
  src.querySelectorAll('.wp-nl-pas-imprimer').forEach(function (n) { n.remove(); });
  var html = src.innerHTML, texte = src.innerText;
  var fin = function () { t.textContent = 'Contenu copié : collez-le dans votre outil de newsletter.'; t.hidden = false; setTimeout(function () { t.hidden = true; }, 3500); };
  if (window.ClipboardItem) {
    navigator.clipboard.write([new ClipboardItem({ 'text/html': new Blob([html], { type: 'text/html' }), 'text/plain': new Blob([texte], { type: 'text/plain' }) })]).then(fin, function () { navigator.clipboard.writeText(texte).then(fin); });
  } else { navigator.clipboard.writeText(texte).then(fin); }
});
</script>
</body>
</html>
