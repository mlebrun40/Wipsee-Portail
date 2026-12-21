<?php
// ============================================================
//  Newsletters — liste des éditions mensuelles + ouverture d'une édition
// ============================================================

require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
$user = nl_require_acces('/equipe/newsletters/');
$gerer = nl_peut_gerer($user);
$csrf = portal_csrf_token('nl_csrf');
$erreur = '';

$prochain = date('Y-m', strtotime('first day of next month'));
$v = [
    'mois'      => (string) ($_POST['mois'] ?? $prochain),
    'titre'     => (string) ($_POST['titre'] ?? ''),
    'limite'    => (string) ($_POST['limite'] ?? ''),
    'consignes' => (string) ($_POST['consignes'] ?? ''),
    'reprendre' => $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['reprendre']) : true,
    'prevenir'  => $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['prevenir']) : true,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$gerer) {
        http_response_code(403);
        $erreur = 'Seule l’équipe Administration peut ouvrir une édition.';
    } elseif (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $erreur = 'Votre session a expiré : rechargez la page et recommencez.';
    } else {
        try {
            $id = nl_ouvrir_edition($v['mois'], $v['titre'], $v['limite'], $v['consignes'], $v['reprendre'], $user);
            $message = 'Édition de ' . nl_mois_libelle($v['mois']) . ' ouverte : l’équipe peut y contribuer.';
            if ($v['prevenir']) {
                $errAnnuaire = null;
                $equipe = nl_equipe(true, $errAnnuaire);
                if (!$equipe) {
                    $message .= ' ⚠ Mail non envoyé : annuaire de l’équipe indisponible (bouton « Annoncer » dans « Équipe et relances »).';
                } else {
                    $r = nl_envoyer_a(nl_edition($id), 'ouverture', $equipe, '', $user);
                    $message .= ($r['envoyes'] ? ' Annonce envoyée à ' . $r['envoyes'] . ' personne' . ($r['envoyes'] > 1 ? 's' : '') . '.' : ' ⚠ Annonce non envoyée.')
                        . ($r['echecs'] ? ' ⚠ Échec pour : ' . implode(', ', $r['echecs']) . '.' : '');
                }
            }
            nl_flash($message);
            header('Location: /equipe/newsletters/edition.php?id=' . $id);
            exit;
        } catch (RuntimeException $e) {
            $erreur = $e->getMessage();
        }
    }
}

$flash = nl_flash();
$editions = nl_editions();
$nbEquipe = $gerer ? count(nl_equipe()) : 0;
$ouvertes = array_values(array_filter($editions, fn ($e) => $e['statut'] === 'ouverte'));

portal_render_head('Newsletters');
?>
<body>
<?php portal_render_header($user, 'newsletters'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Préparation des newsletters</p>
      <h1 class="wp-docs-head__titre">Newsletters</h1>
      <p class="wp-docs-head__texte">Chaque mois, une édition est ouverte : chacun y dépose, projet par projet, ses textes, photos et liens. L’équipe Administration assemble ensuite le tout.</p>
    </div>
    <?php if ($gerer): ?>
    <a class="wip-btn wip-btn--primary" href="#ouvrir" onclick="document.getElementById('ouvrir').open=true">+ Ouvrir une édition</a>
    <?php endif; ?>
  </section>

  <?php if ($erreur !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert" style="margin-bottom:16px;">
    <div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($erreur) ?></p></div>
  </div>
  <?php endif; ?>

  <?php if ($ouvertes): ?>
  <div class="wp-nl-a-la-une">
    <?php foreach ($ouvertes as $e): ?>
    <a class="wip-card wip-card--pole wp-nl-une" style="--pole-color:var(--vert-olive);" href="/equipe/newsletters/edition.php?id=<?= (int) $e['id'] ?>">
      <span class="wp-nl-une__eyebrow">Édition ouverte</span>
      <span class="wp-nl-une__titre"><?= htmlspecialchars(nl_edition_titre($e)) ?></span>
      <span class="wp-nl-une__meta">
        <?= (int) $e['nb_projets'] ?> projet<?= $e['nb_projets'] > 1 ? 's' : '' ?> · <?= (int) $e['nb_elements'] ?> contribution<?= $e['nb_elements'] > 1 ? 's' : '' ?>
        <?php if ($e['date_limite']): ?> · avant le <?= htmlspecialchars(nl_date_fr($e['date_limite'])) ?><?php endif; ?>
      </span>
      <span class="wip-btn wip-btn--primary wip-btn--sm">Contribuer</span>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($gerer): ?>
  <details class="wip-card wp-nl-ouvrir" id="ouvrir" <?= $erreur !== '' || !$editions ? 'open' : '' ?>>
    <summary class="wp-nl-ouvrir__titre">Ouvrir une nouvelle édition</summary>
    <form method="post" class="wp-nl-form">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
      <div class="wp-form-row">
        <div class="wip-field">
          <label class="wip-field__label" for="mois">Mois</label>
          <input class="wip-input" type="month" id="mois" name="mois" required value="<?= htmlspecialchars($v['mois']) ?>">
        </div>
        <div class="wip-field">
          <label class="wip-field__label" for="limite">Contributions jusqu’au <span class="wp-nl-facultatif">(facultatif)</span></label>
          <input class="wip-input" type="date" id="limite" name="limite" value="<?= htmlspecialchars($v['limite']) ?>">
        </div>
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="titre">Titre <span class="wp-nl-facultatif">(facultatif, sinon « Newsletter de mois année »)</span></label>
        <input class="wip-input" id="titre" name="titre" maxlength="150" value="<?= htmlspecialchars($v['titre']) ?>">
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="consignes">Consignes pour l’équipe <span class="wp-nl-facultatif">(facultatif)</span></label>
        <textarea class="wip-textarea" id="consignes" name="consignes" rows="3" maxlength="2000" placeholder="Ex. : 1 à 3 photos par projet, un texte de 5 lignes maximum, pensez aux crédits photo."><?= htmlspecialchars($v['consignes']) ?></textarea>
      </div>
      <label class="wip-checkbox wp-badges-case">
        <input type="checkbox" name="reprendre" value="1" <?= $v['reprendre'] ? 'checked' : '' ?>>
        Reprendre la liste des projets de l’édition précédente
      </label>
      <label class="wip-checkbox wp-badges-case">
        <input type="checkbox" name="prevenir" value="1" <?= $v['prevenir'] ? 'checked' : '' ?>>
        Prévenir l’équipe par mail<?php if ($nbEquipe): ?> (<?= $nbEquipe ?> personnes)<?php endif; ?> — un rappel partira automatiquement <?= (int) (defined('NEWSLETTERS_RAPPEL_JOURS') ? NEWSLETTERS_RAPPEL_JOURS : 3) ?> jours avant la date limite à celles et ceux qui n’ont rien déposé
      </label>
      <div><button class="wip-btn wip-btn--primary" type="submit">Ouvrir l’édition</button></div>
    </form>
  </details>
  <?php endif; ?>

  <div class="wp-cat-header" style="margin-top:28px;"><h2 class="wp-cat-title">Toutes les éditions</h2></div>
  <?php if (!$editions): ?>
    <div class="wp-empty-search"><p style="margin:0;">Aucune édition pour l’instant.<?= $gerer ? '' : ' L’équipe Administration ouvrira la prochaine.' ?></p></div>
  <?php else: ?>
  <div class="wip-table-wrap">
    <table class="wip-table wip-table--zebra wp-badges-table">
      <thead><tr><th>Édition</th><th>Statut</th><th>Projets</th><th>Contributions</th><th>Contributeurs</th></tr></thead>
      <tbody>
      <?php foreach ($editions as $e): ?>
        <tr>
          <td><a class="wp-nl-lien-edition" href="/equipe/newsletters/edition.php?id=<?= (int) $e['id'] ?>"><strong><?= htmlspecialchars(nl_edition_titre($e)) ?></strong></a><br><span class="wp-badges-sous"><?= htmlspecialchars(nl_mois_libelle($e['mois'])) ?></span></td>
          <td><?= nl_statut_badge($e['statut']) ?></td>
          <td><?= (int) $e['nb_projets'] ?></td>
          <td><?= (int) $e['nb_elements'] ?></td>
          <td><?= (int) $e['nb_auteurs'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</main>
<?php nl_toast($flash); portal_render_footer(); ?>
</body>
</html>
