<?php
// ============================================================
//  Page publique : recevoir à nouveau ses liens de suivi (par mail uniquement).
//  Réponse identique que l'adresse soit connue ou non (aucune fuite d'information).
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

$alerte = '';
$envoye = false;
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerte = 'Adresse e-mail invalide.';
    } elseif (($m = demandes_controle_envoi($_POST)) !== null) {
        $alerte = $m;
    } else {
        $st = demandes_db()->prepare("SELECT * FROM demandes WHERE email = ? AND type <> 'rdv' ORDER BY id");
        $st->execute([$email]);
        $liste = array_map('demandes_hydrater', $st->fetchAll());
        if ($liste) {
            $lignes = [];
            foreach ($liste as $d) {
                $j = demandes_jeton($d);
                demandes_historique_ajouter((int) $d['id'], 'candidat·e', 'lien', 'Lien de suivi renvoyé à la demande de la personne (page « Retrouver mes liens »)');
                $lignes[] = '<a href="' . htmlspecialchars(demandes_url_suivi($j)) . '">' . htmlspecialchars(demandes_types()[$d['type']]['titre']) . ' du ' . htmlspecialchars(demandes_date_fr($d['cree_le'])) . '</a>';
            }
            demandes_mail($email, 'Vos liens de suivi — Wipsee', 'Vos candidatures', [
                'Voici les liens de suivi de vos candidatures.',
                implode('<br>', $lignes),
                'Vous n’êtes pas à l’origine de cette demande ? Ignorez ce mail : vos liens restent privés.',
            ]);
        }
        $envoye = true;
    }
}

demandes_public_debut('Retrouver mes liens de suivi', 'candidature');
?>
<div class="wp-dem-page wp-dem-page--etroite">
  <header class="wp-dem-intro">
    <h1>Retrouver mes liens de suivi</h1>
    <p>Indiquez l’adresse e-mail utilisée pour candidater : nous vous renvoyons le lien de suivi de chacune de vos candidatures.</p>
  </header>
  <?php if ($envoye): ?>
  <div class="wip-alert wip-alert--succes" role="status"><div class="wip-alert__body"><p class="wip-alert__text">Si une candidature correspond à cette adresse, un mail vient d’être envoyé. Pensez à regarder dans vos courriers indésirables.</p></div></div>
  <?php else: ?>
    <?php if ($alerte !== ''): ?>
    <div class="wip-alert wip-alert--danger" role="alert"><div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($alerte) ?></p></div></div>
    <?php endif; ?>
  <form method="post" class="wip-card wp-dem-bloc">
    <?= demandes_champs_antirobot() ?>
    <div class="wip-field">
      <label class="wip-field__label" for="email">Adresse e-mail</label>
      <input class="wip-input" type="email" id="email" name="email" required autocomplete="email" value="<?= htmlspecialchars($email) ?>">
    </div>
    <div class="wp-dem-envoi"><button class="wip-btn wip-btn--primary" type="submit">Recevoir mes liens</button></div>
  </form>
  <?php endif; ?>
</div>
<?php demandes_public_fin(false);
