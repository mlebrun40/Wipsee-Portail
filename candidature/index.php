<?php
// ============================================================
//  Page publique : candidatures (mobilité, stage, service civique, bénévolat), sans connexion.
//  /candidature/ → choix ; /candidature/?type=mobilite → formulaire (étape 1).
//  Reprise de wipseeconnect.eu/index.php?page=formulaires (les comptes sont remplacés par un lien de suivi privé).
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

$types = demandes_types();
$type = (string) ($_GET['type'] ?? '');
if (!demandes_est_candidature($type)) {
    $type = '';
}
$lieux = demandes_lieux(true);
$valeurs = [];
$erreurs = [];
$alerte = '';

if ($type === 'mobilite' && isset($_GET['projet']) && ctype_digit((string) $_GET['projet'])) {
    $valeurs['lieu_id'] = (string) $_GET['projet'];   // lien direct vers un projet
}

if ($type !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $sections = demandes_sections($type, ['lieux' => $lieux]);
    [$valeurs, $erreurs, $fichiers] = demandes_valider($sections, $_POST, $_FILES);
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST) {
        $alerte = 'L’envoi est trop lourd (10 Mo maximum par document).';
        $erreurs = [];
    } elseif ($erreurs) {
        $alerte = 'Certaines réponses sont à compléter ou à corriger (voir ci-dessous).' . ($type === 'stage' || $type === 'service_civique' ? ' Pensez à joindre à nouveau vos documents.' : '');
    } elseif (($m = demandes_controle_envoi($_POST)) !== null) {
        $alerte = $m;
    } else {
        try {
            [$id, $jeton] = demandes_creer($type, $valeurs, $fichiers);
            demandes_mails_creation(demandes_get($id), $jeton);
            header('Location: /candidature/suivi/' . $jeton . '?nouveau=1', true, 303);
            exit;
        } catch (Throwable $e) {
            error_log('demandes : création candidature impossible : ' . $e->getMessage());
            $alerte = 'Votre candidature n’a pas pu être enregistrée. Réessayez dans un instant ou écrivez à ' . DEMANDES_CONTACT . '.';
        }
    }
}

demandes_public_debut($type !== '' ? $types[$type]['titre'] : 'Candidater', 'candidature');
?>
<div class="wp-dem-page">
<?php if ($type === ''): ?>
  <header class="wp-dem-intro">
    <p class="wip-hero__eyebrow">Maison de l’Europe des Landes · Wipsee</p>
    <h1>Candidater</h1>
    <p>Choisissez votre démarche. Après l’envoi, vous recevez par mail un <strong>lien personnel</strong> pour suivre votre dossier et déposer vos pièces justificatives : pas de compte à créer.</p>
  </header>
  <div class="wp-dem-types">
    <?php foreach ($types as $k => $t): if ($k === 'rdv') { continue; } ?>
    <a class="wip-card wp-dem-type" href="/candidature/?type=<?= $k ?>">
      <span class="wp-dem-type__icone" aria-hidden="true"><?= $t['icone'] ?></span>
      <span class="wp-dem-type__titre"><?= htmlspecialchars($t['court']) ?></span>
      <span class="wp-dem-type__desc"><?= htmlspecialchars($t['description']) ?></span>
      <?php if ($k === 'mobilite'): ?><span class="wp-dem-type__info"><?= count($lieux) ? count($lieux) . ' projet' . (count($lieux) > 1 ? 's' : '') . ' ouvert' . (count($lieux) > 1 ? 's' : '') : 'Aucun projet ouvert pour le moment' ?></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
  </div>
  <p class="wp-dem-aparte">Vous avez déjà candidaté et perdu votre lien de suivi ? <a href="/candidature/lien.php">Recevoir à nouveau mes liens</a>.<br>
  Une question avant de vous lancer ? <a href="/rdv/">Demandez un rendez-vous</a>.</p>

<?php elseif ($type === 'mobilite' && !$lieux): ?>
  <section class="wip-card wp-dem-merci">
    <h1>Aucun projet de mobilité ouvert</h1>
    <p>Il n’y a pas de projet de mobilité ouvert aux candidatures en ce moment. Pour être informé·e des prochains départs ou parler de votre projet, <a href="/rdv/">demandez un rendez-vous</a>.</p>
    <p><a class="wip-btn wip-btn--secondary" href="/candidature/">Retour aux candidatures</a></p>
  </section>

<?php else: $t = $types[$type]; ?>
  <nav class="wip-breadcrumb wp-dem-fil" aria-label="Fil d’Ariane"><a class="wip-breadcrumb__link" href="/candidature/">Candidater</a> <span class="wip-breadcrumb__sep">/</span> <span class="wip-breadcrumb__current"><?= htmlspecialchars($t['court']) ?></span></nav>
  <header class="wp-dem-intro">
    <p class="wip-hero__eyebrow">Étape 1 sur 2 · Vos informations</p>
    <h1><?= $t['icone'] ?> <?= htmlspecialchars($t['titre']) ?></h1>
    <p>L’équipe vérifie votre candidature, puis vous demande vos pièces justificatives (étape 2) par mail.</p>
    <p class="wp-dem-intro__oblig">Les champs marqués <span class="wp-dem-req">*</span> sont obligatoires.</p>
  </header>
  <?php if ($alerte !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert"><div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($alerte) ?></p></div></div>
  <?php endif; ?>
  <form method="post" action="/candidature/?type=<?= $type ?>" class="wp-dem-form" enctype="multipart/form-data" novalidate data-dem-form>
    <?= demandes_champs_antirobot() ?>
    <?php demandes_afficher_formulaire(demandes_sections($type, ['lieux' => $lieux]), $valeurs, $erreurs); ?>
    <?php if ($type === 'mobilite'): ?>
    <script type="application/json" id="dem-lieux"><?= json_encode(array_column(array_map(fn ($l) => ['id' => (string) $l['id'], 'description' => $l['description'], 'infopack' => $l['infopack_url'], 'dates' => trim(($l['date_debut'] ? 'Du ' . demandes_date_fr($l['date_debut']) : '') . ($l['date_fin'] ? ' au ' . demandes_date_fr($l['date_fin']) : ''))], $lieux), null, 'id'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?php endif; ?>
    <div class="wp-dem-envoi">
      <a class="wip-btn wip-btn--tertiary" href="/candidature/">Annuler</a>
      <button type="submit" class="wip-btn wip-btn--primary">Envoyer ma candidature</button>
    </div>
  </form>
<?php endif; ?>
</div>
<?php demandes_public_fin();
