<?php
// ============================================================
//  Badges — attribuer un badge (formulaire + aperçu)
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

portal_start_session();
$user = badges_require_gestion('/equipe/badges/attribuer.php');
$csrf = portal_csrf_token('badges_csrf');
$catalogue = badges_lister(false);
$erreur = '';

$v = [
    'badge'  => (int) ($_POST['badge'] ?? $_GET['badge'] ?? 0),
    'prenom' => (string) ($_POST['prenom'] ?? ''),
    'nom'    => (string) ($_POST['nom'] ?? ''),
    'email'  => (string) ($_POST['email'] ?? ''),
    'date'   => (string) ($_POST['date'] ?? date('Y-m-d')),
    'mail'   => $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['mail']) : true,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $erreur = 'Votre session a expiré : rechargez la page et recommencez.';
    } else {
        try {
            $a = badges_attribuer($v['badge'], $v['prenom'], $v['nom'], $v['email'], $v['date'], $v['mail'], $user);
            $qui = $a['prenom'] . ' ' . $a['nom'];
            if (!$v['mail']) {
                badges_flash('Badge attribué à ' . $qui . ' (sans mail).');
            } elseif ($a['mail_envoye_le'] !== null) {
                badges_flash('Badge attribué à ' . $qui . ' : le mail est parti.');
            } else {
                badges_flash('Badge attribué à ' . $qui . ', mais le mail n’est pas parti : utilisez « Renvoyer le mail » dans l’historique.');
            }
            header('Location: /equipe/badges/historique.php?vu=' . $a['lien']);
            exit;
        } catch (Throwable $e) {
            $erreur = $e instanceof RuntimeException ? $e->getMessage() : 'Erreur inattendue : le badge n’a pas été attribué.';
            if (!$e instanceof RuntimeException) {
                error_log('badges : ' . $e);
            }
        }
    }
}

portal_render_head('Attribuer un badge');
?>
<body>
<?php portal_render_header($user, 'badges'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Badges numériques</p>
      <h1 class="wp-docs-head__titre">Attribuer un badge</h1>
    </div>
  </section>
  <?php badges_onglets('attribuer'); ?>

  <?php if ($erreur !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert" style="margin-bottom:16px;">
    <div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($erreur) ?></p></div>
  </div>
  <?php endif; ?>

  <?php if (!$catalogue): ?>
    <div class="wp-empty-search"><p style="margin:0 0 12px;">Le catalogue est vide.</p><a class="wip-btn wip-btn--primary" href="/equipe/badges/badge.php">Créer un badge</a></div>
  <?php else: ?>
  <form method="post" class="wp-badges-attribuer" id="form-attribuer">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">

    <fieldset class="wip-card wp-badges-choix">
      <legend class="wip-field__label">Badge</legend>
      <div class="wp-badges-choix__liste">
        <?php foreach ($catalogue as $b): ?>
        <label class="wp-badges-choix__item">
          <input type="radio" name="badge" value="<?= (int) $b['id'] ?>" required <?= $v['badge'] === (int) $b['id'] ? 'checked' : '' ?>>
          <img src="<?= htmlspecialchars(badges_url_image($b['image'])) ?>" alt="">
          <span><?= htmlspecialchars($b['nom']) ?></span>
        </label>
        <?php endforeach; ?>
      </div>
    </fieldset>

    <div class="wip-card wp-badges-dest">
      <div class="wp-form-row">
        <div class="wip-field">
          <label class="wip-field__label" for="prenom">Prénom</label>
          <input class="wip-input" id="prenom" name="prenom" required maxlength="100" autocomplete="off" value="<?= htmlspecialchars($v['prenom']) ?>">
        </div>
        <div class="wip-field">
          <label class="wip-field__label" for="nom">Nom</label>
          <input class="wip-input" id="nom" name="nom" required maxlength="100" autocomplete="off" value="<?= htmlspecialchars($v['nom']) ?>">
        </div>
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="email">Adresse e-mail</label>
        <input class="wip-input" id="email" name="email" type="email" required maxlength="190" autocomplete="off" value="<?= htmlspecialchars($v['email']) ?>" placeholder="prenom.nom@exemple.fr">
        <p class="wip-field__hint">Une adresse personnelle de préférence : le badge doit rester accessible après le départ de la structure.</p>
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="date">Date d’attribution</label>
        <input class="wip-input" id="date" name="date" type="date" required max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($v['date']) ?>">
      </div>
      <label class="wip-checkbox wp-badges-case">
        <input type="checkbox" name="mail" value="1" <?= $v['mail'] ? 'checked' : '' ?>>
        Envoyer le badge par mail (depuis <?= htmlspecialchars(defined('BADGES_SMTP_FROM') ? BADGES_SMTP_FROM : 'notifications@' . MAIL_DOMAIN) ?>)
      </label>
      <div class="wp-doc-form__boutons" style="margin-top:16px;">
        <button class="wip-btn wip-btn--primary" type="submit" id="envoyer">Attribuer le badge</button>
        <a class="wip-btn wip-btn--secondary" href="/equipe/badges/">Annuler</a>
      </div>
    </div>
  </form>
  <?php endif; ?>
</main>
<?php portal_render_footer(); ?>
<script>
(function () {
  var f = document.getElementById('form-attribuer');
  if (!f) return;
  f.addEventListener('submit', function () {
    var b = document.getElementById('envoyer');
    b.disabled = true; b.textContent = 'Attribution en cours…';
  });
})();
</script>
</body>
</html>
