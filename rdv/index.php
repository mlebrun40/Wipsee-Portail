<?php
// ============================================================
//  Page publique : demande de rendez-vous ou d'information (sans connexion)
//  Reprise de wipseeconnect.eu/index.php?page=rdv_demande_info
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

$sections = demandes_sections('rdv');
$valeurs = [];
$erreurs = [];
$alerte = '';
$envoye = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$valeurs, $erreurs] = demandes_valider($sections, $_POST, []);
    if ($erreurs) {
        $alerte = 'Certaines réponses sont à compléter ou à corriger (voir ci-dessous).';
    } elseif (($m = demandes_controle_envoi($_POST)) !== null) {
        $alerte = $m;
    } else {
        try {
            [$id] = demandes_creer('rdv', $valeurs, []);
            demandes_mails_creation(demandes_get($id), null);
            header('Location: /rdv/?envoye=1', true, 303);
            exit;
        } catch (Throwable $e) {
            error_log('demandes : création RDV impossible : ' . $e->getMessage());
            $alerte = 'Votre demande n’a pas pu être enregistrée. Réessayez dans un instant ou écrivez à ' . DEMANDES_CONTACT . '.';
        }
    }
}
$envoye = isset($_GET['envoye']);

demandes_public_debut('Prendre rendez-vous', 'rdv');
?>
<div class="wp-dem-page">
  <?php if ($envoye): ?>
  <section class="wip-card wp-dem-merci" role="status">
    <div class="wp-badge-statut wp-badge-statut--ok">Demande envoyée</div>
    <h1>Merci, votre demande est bien arrivée !</h1>
    <p>Un membre de l’équipe vous recontacte rapidement. Un mail de confirmation vient de vous être envoyé : s’il n’apparaît pas d’ici quelques minutes, regardez dans vos <strong>courriers indésirables</strong>.</p>
    <p><a class="wip-btn wip-btn--secondary" href="https://maison-europe-wipsee.fr/">Retour au site</a></p>
  </section>
  <?php else: ?>
  <header class="wp-dem-intro">
    <p class="wip-hero__eyebrow">Maison de l’Europe des Landes · Wipsee</p>
    <h1>Prendre rendez-vous ou demander une information</h1>
    <p>Un projet de mobilité, une question sur l’Europe, un stage, un service civique ? Remplissez ce formulaire : un conseiller Wipsee vous recontacte, en visio, en présentiel ou par téléphone.</p>
    <p class="wp-dem-intro__oblig">Les champs marqués <span class="wp-dem-req">*</span> sont obligatoires.</p>
  </header>
  <?php if ($alerte !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert"><div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($alerte) ?></p></div></div>
  <?php endif; ?>
  <form method="post" action="/rdv/" class="wp-dem-form" novalidate data-dem-form>
    <?= demandes_champs_antirobot() ?>
    <?php demandes_afficher_formulaire($sections, $valeurs, $erreurs); ?>
    <div class="wp-dem-envoi">
      <button type="submit" class="wip-btn wip-btn--primary">Envoyer ma demande</button>
    </div>
  </form>
  <?php endif; ?>
</div>
<?php demandes_public_fin();
