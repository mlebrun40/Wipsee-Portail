<?php
// ============================================================
//  Base documentaire interne — liste, recherche et lecture
// ============================================================

require_once dirname(__DIR__) . '/lib/docs.php';

portal_start_session();
$slug = (string) ($_GET['d'] ?? '');
$user = portal_require_auth($slug !== '' ? docs_url($slug) : '/equipe/docs/');
$peutEditer = docs_peut_editer($user);
if (!$peutEditer && !acl_autorise('docs.lire', $user)) {
    portal_acces_refuse($user, 'La base documentaire');
}

$flash = (string) ($_SESSION['flash_docs'] ?? '');
unset($_SESSION['flash_docs']);

function docs_date_fr(string $iso, bool $heure = false): string
{
    $ts = $iso !== '' ? strtotime($iso) : false;
    if (!$ts) {
        return '';
    }
    $f = new IntlDateFormatter('fr_FR', IntlDateFormatter::LONG, $heure ? IntlDateFormatter::SHORT : IntlDateFormatter::NONE, 'Europe/Paris');
    return (string) $f->format($ts);
}

function docs_nom(string $email): string
{
    if ($email === '') {
        return '';
    }
    $local = explode('@', $email)[0];
    return mb_convert_case(str_replace(['.', '_', '-'], ' ', $local), MB_CASE_TITLE, 'UTF-8');
}

// ── Fiche ────────────────────────────────────────────────────
if ($slug !== '') {
    $doc = docs_lire($slug);
    if ($doc === null || !docs_peut_lire($user, $doc)) {
        http_response_code(404);   // même réponse si elle n'existe pas ou n'est pas accessible
        portal_render_head('Document introuvable');
        echo '<body>';
        portal_render_header($user, 'docs');
        echo '<main class="wp-main"><div class="wip-card" style="max-width:640px;margin:40px auto;">';
        echo '<h1 class="wip-card__title">Document introuvable</h1>';
        echo '<p class="wip-card__excerpt">Cette ressource n’existe pas ou vous n’y avez pas accès.</p>';
        echo '<p><a class="wip-btn wip-btn--primary" href="/equipe/docs/">Retour aux documents</a></p></div></main>';
        portal_render_footer();
        echo '</body></html>';
        exit;
    }
    portal_render_head($doc['titre']);
    ?>
<body>
<?php portal_render_header($user, 'docs'); ?>
<main class="wp-main wp-docs">
  <nav class="wp-docs-fil" aria-label="Fil d’Ariane">
    <a href="/equipe/docs/">Documents</a>
    <?php if ($doc['rubrique'] !== ''): ?>
      <span aria-hidden="true">›</span>
      <a href="/equipe/docs/?r=<?= rawurlencode($doc['rubrique']) ?>"><?= htmlspecialchars($doc['rubrique']) ?></a>
    <?php endif; ?>
  </nav>

  <article class="wip-card wp-doc-fiche">
    <header class="wp-doc-fiche__head">
      <div>
        <h1 class="wp-doc-fiche__titre"><?= htmlspecialchars($doc['titre']) ?></h1>
        <p class="wp-doc-fiche__meta">
          Mis à jour le <?= htmlspecialchars(docs_date_fr($doc['modifie'], true)) ?>
          <?php if ($doc['modifie_par'] !== ''): ?> par <?= htmlspecialchars(docs_nom($doc['modifie_par'])) ?><?php endif; ?>
          <?php if ($doc['acces'] === 'administration'): ?>
            <span class="wip-badge wip-badge--avertissement"><span class="wip-badge__dot"></span>Administration seulement</span>
          <?php endif; ?>
        </p>
      </div>
      <div class="wp-doc-fiche__actions">
        <button type="button" class="wip-btn wip-btn--secondary wip-btn--sm" id="copier-lien">Copier le lien</button>
        <?php if ($peutEditer): ?>
        <a class="wip-btn wip-btn--primary wip-btn--sm" href="/equipe/docs/editer.php?d=<?= rawurlencode($doc['slug']) ?>">Modifier</a>
        <?php endif; ?>
      </div>
    </header>
    <div class="wp-doc-contenu">
      <?= $doc['contenu'] !== '' ? docs_rendu($doc['contenu']) : '<p class="wp-doc-vide">Cette ressource est vide.</p>' ?>
    </div>
  </article>
</main>
<div id="wp-toast" class="wp-toast" role="status" <?= $flash === '' ? 'hidden' : '' ?>><?= htmlspecialchars($flash) ?></div>
<?php portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  if (t && !t.hidden) setTimeout(function () { t.hidden = true; }, 3500);
  document.getElementById('copier-lien').addEventListener('click', function () {
    navigator.clipboard.writeText(location.href).then(function () {
      t.textContent = 'Lien copié.'; t.hidden = false;
      setTimeout(function () { t.hidden = true; }, 2500);
    });
  });
})();
</script>
</body>
</html>
<?php
    exit;
}

// ── Liste ────────────────────────────────────────────────────
$q        = trim((string) ($_GET['q'] ?? ''));
$rubrique = trim((string) ($_GET['r'] ?? ''));
$tous     = docs_lister($user);
$rubriques = docs_rubriques($tous);

if ($q !== '') {
    $docs = docs_rechercher($q, $user, 200);
} else {
    $docs = array_map(function ($d) {
        $d['extrait'] = mb_substr(docs_texte_brut($d['contenu']), 0, 180);
        return $d;
    }, $tous);
}
if ($rubrique !== '') {
    $docs = array_values(array_filter($docs, fn ($d) => $d['rubrique'] === $rubrique));
}

portal_render_head('Documents');
?>
<body>
<?php portal_render_header($user, 'docs'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Base documentaire interne</p>
      <h1 class="wp-docs-head__titre">Documents</h1>
      <p class="wp-docs-head__texte">Procédures, guides et ressources de la Maison de l’Europe des Landes. Ils apparaissent aussi dans la recherche de l’accueil.</p>
    </div>
    <?php if ($peutEditer): ?>
    <a class="wip-btn wip-btn--primary" href="/equipe/docs/editer.php">+ Nouvelle ressource</a>
    <?php endif; ?>
  </section>

  <form class="wp-docs-recherche" method="get" action="/equipe/docs/" role="search">
    <label class="wip-sr-only" for="docs-q">Rechercher dans les documents</label>
    <span class="wp-search-bar__icon"><?= portal_icon('search', 18) ?></span>
    <input id="docs-q" type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Rechercher dans les documents…" class="wp-docs-recherche__input">
    <?php if ($rubrique !== ''): ?><input type="hidden" name="r" value="<?= htmlspecialchars($rubrique) ?>"><?php endif; ?>
    <button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Rechercher</button>
  </form>

  <?php if ($rubriques): ?>
  <div class="wp-filters" role="group" aria-label="Rubriques" style="margin-bottom:20px;">
    <a class="wp-filter-btn<?= $rubrique === '' ? ' is-active' : '' ?>" href="/equipe/docs/<?= $q !== '' ? '?q=' . rawurlencode($q) : '' ?>">Toutes</a>
    <?php foreach ($rubriques as $r): ?>
    <a class="wp-filter-btn<?= $rubrique === $r ? ' is-active' : '' ?>" href="/equipe/docs/?r=<?= rawurlencode($r) ?><?= $q !== '' ? '&amp;q=' . rawurlencode($q) : '' ?>"><?= htmlspecialchars($r) ?></a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!$docs): ?>
  <div class="wp-empty-search">
    <?php if ($q !== '' || $rubrique !== ''): ?>
      <p style="margin:0;">Aucune ressource ne correspond.</p>
    <?php elseif ($peutEditer): ?>
      <p style="margin:0 0 12px;">La base documentaire est vide pour l’instant.</p>
      <a class="wip-btn wip-btn--primary" href="/equipe/docs/editer.php">Créer la première ressource</a>
    <?php else: ?>
      <p style="margin:0;">Aucune ressource n’a encore été publiée.</p>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <p class="wp-docs-compte"><?= count($docs) ?> ressource<?= count($docs) > 1 ? 's' : '' ?></p>
  <div class="wp-docs-liste">
    <?php foreach ($docs as $d): ?>
    <a class="wip-card wip-card--pole wp-docs-item" style="--pole-color:var(--bleu-petrole);" href="<?= htmlspecialchars(docs_url($d['slug'])) ?>">
      <div class="wp-docs-item__top">
        <span class="wp-docs-item__rubrique"><?= htmlspecialchars($d['rubrique'] ?: 'Sans rubrique') ?></span>
        <?php if ($d['acces'] === 'administration'): ?>
        <span class="wip-badge wip-badge--avertissement"><span class="wip-badge__dot"></span>Administration</span>
        <?php endif; ?>
      </div>
      <h2 class="wp-docs-item__titre"><?= htmlspecialchars($d['titre']) ?></h2>
      <p class="wp-docs-item__extrait"><?= htmlspecialchars($d['extrait']) ?></p>
      <p class="wp-docs-item__date">Mis à jour le <?= htmlspecialchars(docs_date_fr($d['modifie'])) ?></p>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</main>
<div id="wp-toast" class="wp-toast" role="status" <?= $flash === '' ? 'hidden' : '' ?>><?= htmlspecialchars($flash) ?></div>
<?php portal_render_footer(); ?>
<script>
(function () { var t = document.getElementById('wp-toast'); if (t && !t.hidden) setTimeout(function () { t.hidden = true; }, 3500); })();
</script>
</body>
</html>
