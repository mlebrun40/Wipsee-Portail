<?php
// ============================================================
//  Page publique : suivi d'une candidature par lien privé /candidature/suivi/<jeton>
//  Avancement, messages de l'équipe, dépôt des pièces justificatives (étape 2).
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

$jeton = (string) ($_GET['j'] ?? '');
$d = demandes_par_jeton($jeton);
if (!$d || !demandes_est_candidature($d['type'])) {
    http_response_code(404);
    demandes_public_debut('Lien de suivi', 'candidature');
    echo '<div class="wp-dem-page"><section class="wip-card wp-dem-merci"><h1>Lien de suivi non reconnu</h1>'
        . '<p>Ce lien n’est plus valable : il a pu être remplacé par un lien plus récent, ou la candidature a été supprimée.</p>'
        . '<p><a class="wip-btn wip-btn--primary" href="/candidature/lien.php">Recevoir à nouveau mes liens</a></p></section></div>';
    demandes_public_fin(false);
    exit;
}

$alerte = '';
$succes = isset($_GET['nouveau']) ? 'Votre candidature est envoyée. Un mail avec ce lien de suivi vient de vous être adressé : gardez-le précieusement.' : '';
$depotOuvert = in_array($d['statut'], ['documents', 'documents_recus', 'acceptee'], true);
$erreurs = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $j = explode('.', (string) ($_POST['jf'] ?? ''), 2);
    $signe = count($j) === 2 && ctype_digit($j[0]) && hash_equals(hash_hmac('sha256', 'form|' . $j[0], demandes_secret()), $j[1]) && time() - (int) $j[0] < 6 * 3600;
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST) {
        $alerte = 'L’envoi est trop lourd : envoyez vos documents en plusieurs fois (10 Mo maximum chacun).';
    } elseif (!$signe) {
        $alerte = 'La page a expiré : rechargez-la puis recommencez.';
    } elseif (!$depotOuvert) {
        $alerte = 'Le dépôt de documents n’est pas ouvert pour cette candidature.';
    } else {
        $attendues = demandes_pieces_attendues($d);
        $recus = [];
        foreach ($attendues as $cle => $p) {
            $f = $_FILES['p_' . $cle] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (($err = demandes_controle_fichier($f)) !== null) {
                $erreurs[$cle] = $err;
                continue;
            }
            demandes_fichier_ranger((int) $d['id'], $cle, $f);
            $recus[] = $p['libelle'];
        }
        if ($d['type'] === 'mobilite' && isset($_POST['date_expiration_passeport'])) {
            $exp = demandes_date_valide((string) $_POST['date_expiration_passeport']);
            if ($exp !== '' && $exp !== ($d['donnees']['date_expiration_passeport'] ?? '')) {
                $d['donnees']['date_expiration_passeport'] = $exp;
                demandes_maj((int) $d['id'], ['donnees' => $d['donnees']]);
                $recus[] = 'date d’expiration de la pièce d’identité';
            } elseif ($exp === '' && trim((string) $_POST['date_expiration_passeport']) !== '') {
                $erreurs['date_expiration_passeport'] = 'Date invalide.';
            }
        }
        if ($recus) {
            demandes_historique_ajouter((int) $d['id'], 'candidat·e', 'depot', 'Dépôt : ' . implode(', ', $recus), true);
        }
        $d = demandes_get((int) $d['id']);
        if ($recus) {
            $complet = $d['statut'] === 'documents' && demandes_pieces_completes($d);
            if ($complet) {
                demandes_maj((int) $d['id'], ['statut' => 'documents_recus']);
                demandes_historique_ajouter((int) $d['id'], 'système', 'statut', 'Toutes les pièces obligatoires sont déposées', true);
            }
            // Notification : la personne référente si la demande est attribuée, sinon l'adresse générale
            $t = demandes_types()[$d['type']];
            $dest = demandes_destinataires_notif($d);
            $err = demandes_mail($dest,
                ($complet ? 'Pièces déposées : ' : 'Nouveau dépôt : ') . demandes_nom_complet($d) . ' (' . mb_strtolower($t['court']) . ')',
                $complet ? 'Dossier complet à vérifier' : 'Nouveaux documents déposés',
                [htmlspecialchars(demandes_nom_complet($d)) . ($complet ? ' a déposé toutes les pièces obligatoires de sa ' : ' a déposé des documents pour sa ') . htmlspecialchars(mb_strtolower($t['titre'])) . '.',
                 'Reçu : ' . htmlspecialchars(implode(', ', $recus)) . '.'],
                ['Vérifier les pièces', demandes_url('/equipe/demandes/fiche.php?id=' . $d['id'])], $d['email']);
            demandes_historique_ajouter((int) $d['id'], 'système', 'mail', $err === null ? 'Équipe prévenue du dépôt (' . implode(', ', $dest) . ')' : 'Notification du dépôt NON envoyée à ' . implode(', ', $dest) . ' : ' . $err);
            $d = demandes_get((int) $d['id']);
        }
        if (!$erreurs) {
            header('Location: /candidature/suivi/' . $jeton . ($recus ? '?depose=1' : ''), true, 303);
            exit;
        }
        $alerte = 'Certains documents n’ont pas été acceptés (voir ci-dessous).';
    }
}
if (isset($_GET['depose'])) {
    $succes = $d['statut'] === 'documents_recus' ? 'Merci ! Toutes les pièces obligatoires sont déposées : l’équipe va les vérifier.' : 'Documents bien reçus. Il en reste à déposer (voir la liste).';
}

$types = demandes_types();
$t = $types[$d['type']];
$ctx = ['lieux' => demandes_lieux()];
$etapes = [
    ['Candidature envoyée', true],
    ['Informations vérifiées', in_array($d['statut'], ['documents', 'documents_recus', 'acceptee'], true)],
    ['Pièces déposées', in_array($d['statut'], ['documents_recus', 'acceptee'], true)],
    ['Candidature acceptée', $d['statut'] === 'acceptee'],
];
$messages = array_values(array_filter(demandes_historique((int) $d['id'], true), fn ($h) => $h['action'] === 'message'));
$lieu = $d['type'] === 'mobilite' ? demandes_lieu((int) ($d['donnees']['lieu_id'] ?? 0)) : null;

demandes_public_debut('Suivi de ma candidature', 'candidature');
?>
<div class="wp-dem-page">
  <header class="wp-dem-intro">
    <p class="wip-hero__eyebrow"><?= $t['icone'] ?> <?= htmlspecialchars($t['titre']) ?><?= $lieu ? ' · ' . htmlspecialchars($lieu['nom']) : '' ?></p>
    <h1>Bonjour <?= htmlspecialchars($d['prenom']) ?>, voici votre dossier</h1>
    <p>Candidature envoyée le <?= htmlspecialchars(demandes_date_fr($d['cree_le'], true)) ?>. Ce lien est personnel : ne le partagez pas.</p>
    <?php if ($lieu && $lieu['infopack_url'] !== ''): ?><p><a class="wp-dem-infopack" href="<?= htmlspecialchars($lieu['infopack_url']) ?>" target="_blank" rel="noopener">Lire l’info pack du projet ↗</a></p><?php endif; ?>
  </header>

  <?php if ($succes !== ''): ?>
  <div class="wip-alert wip-alert--succes" role="status"><div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($succes) ?></p></div></div>
  <?php endif; ?>
  <?php if ($alerte !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert"><div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($alerte) ?></p></div></div>
  <?php endif; ?>

  <section class="wip-card wp-dem-bloc">
    <h2 class="wp-dem-bloc__titre">Avancement</h2>
    <?php if ($d['statut'] === 'refusee'): ?>
      <div class="wp-badge-statut wp-badge-statut--ko">Candidature non retenue</div>
      <?php if (trim((string) $d['raison_refus']) !== ''): ?><p class="wp-dem-texte"><?= nl2br(htmlspecialchars($d['raison_refus'])) ?></p><?php endif; ?>
      <p class="wp-dem-texte">Pour en parler, écrivez-nous à <a href="mailto:<?= htmlspecialchars(DEMANDES_CONTACT) ?>"><?= htmlspecialchars(DEMANDES_CONTACT) ?></a>.</p>
    <?php else: ?>
      <ol class="wp-dem-etapes">
        <?php foreach ($etapes as $i => [$l, $fait]): ?>
        <li class="<?= $fait ? 'is-fait' : '' ?>"><span class="wp-dem-etapes__pastille"><?= $fait ? '✓' : $i + 1 ?></span><?= htmlspecialchars($l) ?></li>
        <?php endforeach; ?>
      </ol>
      <p class="wp-dem-texte"><?= match ($d['statut']) {
          'recue' => 'L’équipe vérifie vos informations. Vous recevrez un mail dès que vous pourrez déposer vos pièces justificatives.',
          'documents' => 'Vos informations sont validées : déposez maintenant vos pièces justificatives ci-dessous.',
          'documents_recus' => 'Vos pièces sont déposées : l’équipe les vérifie. Vous pouvez encore remplacer un document si besoin.',
          'acceptee' => 'Félicitations, votre candidature est acceptée ! L’équipe revient vers vous pour la suite.',
          default => '',
      } ?></p>
    <?php endif; ?>
  </section>

  <?php if ($messages): ?>
  <section class="wip-card wp-dem-bloc">
    <h2 class="wp-dem-bloc__titre">Messages de l’équipe</h2>
    <?php foreach (array_reverse($messages) as $m): ?>
    <div class="wp-dem-message"><p class="wp-dem-message__le"><?= htmlspecialchars(demandes_date_fr($m['le'], true)) ?></p><p><?= nl2br(htmlspecialchars($m['detail'])) ?></p></div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if ($depotOuvert): $attendues = demandes_pieces_attendues($d); ?>
  <?php if ($d['statut'] === 'acceptee' && !array_filter($attendues, fn ($p) => !$p['fichier'])): ?>
  <?php else: ?>
  <section class="wip-card wp-dem-bloc" id="pieces">
    <h2 class="wp-dem-bloc__titre"><?= $d['statut'] === 'acceptee' ? 'Documents à déposer' : 'Étape 2 · Vos pièces justificatives' ?></h2>
    <p class="wp-dem-texte">Formats acceptés : PDF, PNG ou JPG, 10 Mo maximum par document. Vous pouvez les déposer en plusieurs fois.</p>
    <form method="post" enctype="multipart/form-data" action="/candidature/suivi/<?= htmlspecialchars($jeton) ?>" class="wp-dem-pieces">
      <input type="hidden" name="jf" value="<?= htmlspecialchars(demandes_jeton_formulaire()) ?>">
      <?php if ($d['type'] === 'mobilite'): ?>
      <div class="wp-dem-piece<?= isset($erreurs['date_expiration_passeport']) ? ' wp-dem-champ--erreur' : '' ?>">
        <label class="wp-dem-piece__nom" for="exp">Date d’expiration de votre pièce d’identité <span class="wp-dem-req">*</span></label>
        <input class="wip-input wp-dem-piece__date" type="date" id="exp" name="date_expiration_passeport" value="<?= htmlspecialchars((string) ($d['donnees']['date_expiration_passeport'] ?? '')) ?>">
        <?php if (isset($erreurs['date_expiration_passeport'])): ?><p class="wp-dem-erreur"><?= htmlspecialchars($erreurs['date_expiration_passeport']) ?></p><?php endif; ?>
      </div>
      <?php endif; ?>
      <?php foreach ($attendues as $cle => $p): ?>
      <div class="wp-dem-piece<?= isset($erreurs[$cle]) ? ' wp-dem-champ--erreur' : '' ?>">
        <label class="wp-dem-piece__nom" for="p_<?= $cle ?>"><?= htmlspecialchars($p['libelle']) ?><?= $p['obligatoire'] ? ' <span class="wp-dem-req">*</span>' : ' <span class="wp-dem-facultatif">(facultatif)</span>' ?></label>
        <?php if ($p['aide'] !== ''): ?><p class="wip-field__hint"><?= htmlspecialchars($p['aide']) ?></p><?php endif; ?>
        <?php if ($p['fichier']): ?>
        <p class="wp-dem-piece__recu">✓ Reçu : <?= htmlspecialchars($p['fichier']['nom_original']) ?> (<?= htmlspecialchars(demandes_date_fr($p['fichier']['depose_le'])) ?>)<?= ' — vous pouvez le remplacer' ?></p>
        <?php endif; ?>
        <input class="wip-input" type="file" id="p_<?= $cle ?>" name="p_<?= $cle ?>" accept="application/pdf,image/png,image/jpeg,.pdf,.png,.jpg,.jpeg">
        <?php if (isset($erreurs[$cle])): ?><p class="wp-dem-erreur"><?= htmlspecialchars($erreurs[$cle]) ?></p><?php endif; ?>
      </div>
      <?php endforeach; ?>
      <div class="wp-dem-envoi"><button type="submit" class="wip-btn wip-btn--primary">Envoyer les documents</button></div>
    </form>
  </section>
  <?php endif; ?>
  <?php endif; ?>

  <details class="wip-card wp-dem-bloc wp-dem-recap">
    <summary class="wp-dem-bloc__titre">Les informations que vous avez envoyées</summary>
    <?php foreach (demandes_sections($d['type'], $ctx) as $s): $lignes = []; foreach ($s['champs'] as $c) { if ($c['type'] === 'fichier') { continue; } $v = demandes_valeur_texte($c, demandes_valeur($d, $c['cle'])); if ($v !== '') { $lignes[] = [$c['label'], $v]; } } if (!$lignes) { continue; } ?>
    <h3 class="wp-dem-recap__titre"><?= htmlspecialchars($s['titre']) ?></h3>
    <dl class="wp-dem-dl"><?php foreach ($lignes as [$l, $v]): ?><div><dt><?= htmlspecialchars($l) ?></dt><dd><?= nl2br(htmlspecialchars($v)) ?></dd></div><?php endforeach; ?></dl>
    <?php endforeach; ?>
    <p class="wp-dem-texte">Une erreur ? Vous souhaitez retirer votre candidature ou faire supprimer vos données ? Écrivez à <a href="mailto:<?= htmlspecialchars(DEMANDES_CONTACT) ?>"><?= htmlspecialchars(DEMANDES_CONTACT) ?></a>.</p>
  </details>
</div>
<?php demandes_public_fin(false);
