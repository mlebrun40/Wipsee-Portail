<?php
// ============================================================
//  Badges — historique des attributions (recherche, renvoi du mail, révocation)
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

portal_start_session();
$user = badges_require_gestion('/equipe/badges/historique.php');
$csrf = portal_csrf_token('badges_csrf');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $retour = (string) ($_POST['retour'] ?? '/equipe/badges/historique.php');
    if (!str_starts_with($retour, '/equipe/badges/historique.php')) {
        $retour = '/equipe/badges/historique.php';
    }
    $a = badges_attribution((string) ($_POST['lien'] ?? ''));
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        badges_flash('Session expirée : rechargez la page et recommencez.');
    } elseif (!$a) {
        badges_flash('Attribution introuvable.');
    } else {
        $qui = $a['prenom'] . ' ' . $a['nom'];
        switch ($_POST['action'] ?? '') {
            case 'renvoyer':
                if ($a['revoque_le'] !== null) {
                    badges_flash('Ce badge est révoqué : rétablissez-le avant de renvoyer le mail.');
                } else {
                    badges_flash(badges_envoyer_mail($a) ? 'Mail renvoyé à ' . $a['email'] . '.' : 'Le mail n’est pas parti : ' . (badges_attribution($a['lien'])['mail_erreur'] ?? ''));
                }
                break;
            case 'revoquer':
                badges_revoquer($a['lien'], (string) ($_POST['motif'] ?? ''), $user);
                badges_flash('Badge de ' . $qui . ' révoqué : la page de vérification l’indique désormais.');
                break;
            case 'retablir':
                badges_retablir($a['lien']);
                badges_flash('Badge de ' . $qui . ' rétabli.');
                break;
        }
    }
    header('Location: ' . $retour);
    exit;
}

$flash = badges_flash();
$annees = badges_annees();
$annee = (string) ($_GET['annee'] ?? '');
if ($annee !== '' && !in_array($annee, $annees, true)) {
    $annee = '';
}
$q = trim((string) ($_GET['q'] ?? ''));
$badgeId = (int) ($_GET['badge'] ?? 0);
$vu = (string) ($_GET['vu'] ?? '');
$liste = badges_attributions($annee, $q, $badgeId);
$catalogue = badges_lister();
$retour = $_SERVER['REQUEST_URI'] ?? '/equipe/badges/historique.php';

function badges_url_filtre(array $change): string
{
    $p = array_filter(array_merge(['annee' => $_GET['annee'] ?? '', 'q' => $_GET['q'] ?? '', 'badge' => $_GET['badge'] ?? ''], $change), fn ($x) => $x !== '' && $x !== null && $x !== 0);
    return '/equipe/badges/historique.php' . ($p ? '?' . http_build_query($p) : '');
}

portal_render_head('Historique des badges');
?>
<body>
<?php portal_render_header($user, 'badges'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Badges numériques</p>
      <h1 class="wp-docs-head__titre">Historique</h1>
    </div>
    <a class="wip-btn wip-btn--primary" href="/equipe/badges/attribuer.php">+ Attribuer un badge</a>
  </section>
  <?php badges_onglets('historique'); ?>

  <form class="wp-docs-recherche" method="get" action="/equipe/badges/historique.php" role="search">
    <label class="wip-sr-only" for="hq">Rechercher une personne ou un badge</label>
    <span class="wp-search-bar__icon"><?= portal_icon('search', 18) ?></span>
    <input id="hq" type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Nom, e-mail ou badge…" class="wp-docs-recherche__input">
    <?php if ($annee !== ''): ?><input type="hidden" name="annee" value="<?= htmlspecialchars($annee) ?>"><?php endif; ?>
    <select name="badge" class="wip-select wp-badges-filtre" aria-label="Filtrer par badge" onchange="this.form.submit()">
      <option value="">Tous les badges</option>
      <?php foreach ($catalogue as $b): ?>
      <option value="<?= (int) $b['id'] ?>" <?= $badgeId === (int) $b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['nom']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Rechercher</button>
  </form>

  <?php if (count($annees) > 1): ?>
  <div class="wp-filters" role="group" aria-label="Années" style="margin-bottom:20px;">
    <a class="wp-filter-btn<?= $annee === '' ? ' is-active' : '' ?>" href="<?= htmlspecialchars(badges_url_filtre(['annee' => ''])) ?>">Toutes</a>
    <?php foreach ($annees as $an): ?>
    <a class="wp-filter-btn<?= $annee === $an ? ' is-active' : '' ?>" href="<?= htmlspecialchars(badges_url_filtre(['annee' => $an])) ?>"><?= htmlspecialchars($an) ?></a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!$liste): ?>
    <div class="wp-empty-search"><p style="margin:0;">Aucune attribution ne correspond.</p></div>
  <?php else: ?>
  <p class="wp-docs-compte"><?= count($liste) ?> attribution<?= count($liste) > 1 ? 's' : '' ?></p>
  <div class="wip-table-wrap">
    <table class="wip-table wip-table--zebra wp-badges-table">
      <thead><tr><th>Titulaire</th><th>Badge</th><th>Date</th><th>Attribué par</th><th>Statut</th><th><span class="wip-sr-only">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($liste as $a): ?>
        <tr<?= $vu === $a['lien'] ? ' class="wp-badges-ligne--vu"' : '' ?>>
          <td><strong><?= htmlspecialchars($a['prenom'] . ' ' . $a['nom']) ?></strong><br><span class="wp-badges-sous"><?= htmlspecialchars($a['email']) ?></span></td>
          <td><?= htmlspecialchars($a['badge_nom']) ?></td>
          <td><?= htmlspecialchars(date('d/m/Y', strtotime($a['date_attribution']))) ?></td>
          <td><?= htmlspecialchars($a['attribue_par_nom'] ?: $a['attribue_par']) ?></td>
          <td><?php include __DIR__ . '/_statut.php'; ?></td>
          <td class="wp-badges-actions-ligne">
            <details class="wp-badges-menu">
              <summary class="wip-btn wip-btn--secondary wip-btn--sm">Actions</summary>
              <div class="wp-badges-menu__panneau">
                <a href="<?= htmlspecialchars(badges_url_verif($a['lien'])) ?>" target="_blank" rel="noopener">Page de vérification</a>
                <a href="<?= htmlspecialchars(badges_url_recu($a['lien'])) ?>" target="_blank" rel="noopener">Page du titulaire</a>
                <button type="button" data-copier="<?= htmlspecialchars(badges_url_recu($a['lien'])) ?>">Copier le lien du titulaire</button>
                <?php if ($a['revoque_le'] === null): ?>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                  <input type="hidden" name="lien" value="<?= htmlspecialchars($a['lien']) ?>">
                  <input type="hidden" name="retour" value="<?= htmlspecialchars($retour) ?>">
                  <button name="action" value="renvoyer"><?= $a['mail_envoye_le'] ? 'Renvoyer le mail' : 'Envoyer le mail' ?></button>
                </form>
                <form method="post" data-revoquer>
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                  <input type="hidden" name="lien" value="<?= htmlspecialchars($a['lien']) ?>">
                  <input type="hidden" name="retour" value="<?= htmlspecialchars($retour) ?>">
                  <input type="hidden" name="motif" value="">
                  <button name="action" value="revoquer" class="wp-badges-danger">Révoquer…</button>
                </form>
                <?php else: ?>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                  <input type="hidden" name="lien" value="<?= htmlspecialchars($a['lien']) ?>">
                  <input type="hidden" name="retour" value="<?= htmlspecialchars($retour) ?>">
                  <button name="action" value="retablir">Rétablir le badge</button>
                </form>
                <?php endif; ?>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</main>
<?php badges_toast($flash); portal_render_footer(); ?>
<script>
(function () {
  document.querySelectorAll('[data-copier]').forEach(function (b) {
    b.addEventListener('click', function () {
      navigator.clipboard.writeText(b.dataset.copier).then(function () { b.textContent = 'Lien copié'; });
    });
  });
  document.querySelectorAll('form[data-revoquer]').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
      var m = window.prompt('Révoquer ce badge ? La page de vérification indiquera qu’il n’est plus valable.\n\nMotif (facultatif, interne) :', '');
      if (m === null) { ev.preventDefault(); return; }
      f.querySelector('[name=motif]').value = m;
    });
  });
  // Un seul menu ouvert à la fois
  document.querySelectorAll('.wp-badges-menu').forEach(function (d) {
    d.addEventListener('toggle', function () {
      if (d.open) document.querySelectorAll('.wp-badges-menu[open]').forEach(function (o) { if (o !== d) o.open = false; });
    });
  });
})();
</script>
</body>
</html>
