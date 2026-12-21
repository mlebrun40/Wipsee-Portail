<?php
// ============================================================
//  Newsletters — WIPS'NEWS générée par l'IA (proposition à relire)
//  ?id=<génération>            page de consultation (aperçu, copie, téléchargement)
//  ?id=<génération>&etat=1     état JSON (suivi pendant la génération)
//  ?id=<génération>&brut=1     HTML seul (plein écran / téléchargement avec &dl=1)
// ============================================================

require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
$gid = (int) ($_GET['id'] ?? 0);
$user = portal_require_auth('/newsletters/generation.php?id=' . $gid);
session_write_close();
$g = nl_generation($gid);
$edition = $g ? nl_edition((int) $g['edition_id']) : null;

if (!empty($_GET['etat'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['statut' => $g['statut'] ?? 'inconnue']);
    exit;
}
if (!$g || !$edition) {
    nl_flash('Cette génération n’existe pas.');
    header('Location: /newsletters/');
    exit;
}
if (!empty($_GET['brut'])) {
    if ($g['statut'] !== 'prete') {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'; font-src https:; sandbox allow-popups allow-popups-to-escape-sandbox");
    header('X-Content-Type-Options: nosniff');
    if (!empty($_GET['dl'])) {
        header('Content-Disposition: attachment; filename="wipsnews-' . $edition['mois'] . '.html"');
    }
    echo $g['html'];
    exit;
}

$e = fn ($s) => htmlspecialchars((string) $s);
portal_render_head('WIPS’NEWS — ' . nl_mois_libelle($edition['mois']));
?>
<body>
<?php portal_render_header($user, 'newsletters'); ?>
<main class="wp-main wp-docs wp-nl">
  <nav class="wp-docs-fil" aria-label="Fil d’Ariane">
    <a href="/newsletters/">Newsletters</a> <span aria-hidden="true">›</span>
    <a href="/newsletters/edition.php?id=<?= (int) $edition['id'] ?>"><?= $e(nl_mois_libelle($edition['mois'])) ?></a> <span aria-hidden="true">›</span> <span>WIPS’NEWS générée</span>
  </nav>

  <?php if ($g['statut'] !== 'prete'): ?>
    <div class="wip-alert <?= $g['statut'] === 'en_cours' ? 'wip-alert--info' : 'wip-alert--danger' ?>">
      <div class="wip-alert__body"><p class="wip-alert__text">
        <?= $g['statut'] === 'en_cours' ? 'La génération est en cours : cette page se rechargera automatiquement.' : 'La génération a échoué : ' . $e($g['erreur']) ?>
      </p></div>
    </div>
    <?php if ($g['statut'] === 'en_cours'): ?><script>setTimeout(function () { location.reload(); }, 8000);</script><?php endif; ?>
  <?php else: ?>
  <section class="wp-nl-entete">
    <div class="wp-nl-entete__texte">
      <h1 class="wp-docs-head__titre">WIPS’NEWS — <?= $e(nl_mois_libelle($edition['mois'])) ?></h1>
      <p class="wp-nl-entete__meta">
        <span class="wip-badge wip-badge--avertissement">Proposition de l’IA à relire</span>
        <span>Générée le <?= $e(nl_date_fr($g['termine_le'] ?: $g['demande_le'], true)) ?><?= $g['modele'] ? ' · ' . $e($g['modele']) : '' ?></span>
      </p>
    </div>
    <div class="wp-nl-entete__actions">
      <button type="button" class="wip-btn wip-btn--primary wip-btn--sm" id="copier-html">Copier le HTML</button>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="?id=<?= $gid ?>&amp;brut=1&amp;dl=1">Télécharger (.html)</a>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="?id=<?= $gid ?>&amp;brut=1" target="_blank" rel="noopener">Plein écran</a>
    </div>
  </section>

  <div class="wp-nl-gen-objet wip-card">
    <span class="wp-badges-sous">Objet du mail proposé</span>
    <strong id="objet"><?= $e($g['objet']) ?></strong>
    <button type="button" class="wp-nl-lien-btn" data-copier="objet">Copier</button>
  </div>

  <iframe class="wp-nl-gen-cadre" title="Aperçu de la WIPS’NEWS générée" sandbox="allow-popups allow-popups-to-escape-sandbox" src="?id=<?= $gid ?>&amp;brut=1" loading="lazy"></iframe>

  <details class="wip-card wp-nl-reglages">
    <summary>Version texte (sans mise en forme)</summary>
    <pre class="wp-nl-gen-texte" id="texte"><?= $e($g['texte']) ?></pre>
    <button type="button" class="wp-nl-lien-btn" data-copier="texte">Copier le texte</button>
  </details>
  <?php endif; ?>
</main>
<div id="wp-toast" class="wp-toast" role="status" hidden></div>
<?php portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  function dire(m) { t.textContent = m; t.hidden = false; setTimeout(function () { t.hidden = true; }, 3000); }
  var b = document.getElementById('copier-html');
  if (b) b.addEventListener('click', function () {
    fetch('?id=<?= $gid ?>&brut=1', { credentials: 'same-origin' }).then(function (r) { return r.text(); })
      .then(function (h) { return navigator.clipboard.writeText(h); }).then(function () { dire('HTML copié : collez-le dans votre outil d’envoi (bloc « HTML »).'); });
  });
  document.querySelectorAll('[data-copier]').forEach(function (x) {
    x.addEventListener('click', function () { navigator.clipboard.writeText(document.getElementById(x.dataset.copier).textContent).then(function () { dire('Copié.'); }); });
  });
})();
</script>
</body>
</html>
