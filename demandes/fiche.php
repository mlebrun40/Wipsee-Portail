<?php
// ============================================================
//  Demandes du public — fiche d'une demande (RDV ou candidature) et actions de l'équipe
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

portal_start_session();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$user = demandes_require_gestion('/equipe/demandes/fiche.php?id=' . $id);
$csrf = portal_csrf_token('demandes_csrf');
$d = demandes_get($id);
if (!$d) {
    http_response_code(404);
    demandes_flash('Demande introuvable (peut-être supprimée).');
    header('Location: /equipe/demandes/');
    exit;
}
$moi = demandes_auteur($user);
$cand = demandes_est_candidature($d['type']);
$types = demandes_types();
$t = $types[$d['type']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        demandes_flash('Session expirée : rechargez la page et recommencez.');
        header('Location: /equipe/demandes/fiche.php?id=' . $id);
        exit;
    }
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $texte = trim(str_replace("\r\n", "\n", (string) ($_POST['texte'] ?? '')));
    $replyTo = filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $user['email'] : null;
    $lien = $cand ? demandes_url_suivi(demandes_jeton($d)) : null;
    $mailOk = fn (?string $err, string $quoi) => $err === null ? $quoi . ' — mail envoyé à ' . $d['email'] . '.' : $quoi . ' — ATTENTION, mail non envoyé : ' . $err;
    $msg = '';
    switch ($_POST['action'] ?? '') {
        case 'suivi':
            $s = mb_strtolower(trim((string) ($_POST['suivi_par'] ?? '')));
            $s = filter_var($s, FILTER_VALIDATE_EMAIL) ? $s : null;
            demandes_maj($id, ['suivi_par' => $s]);
            demandes_historique_ajouter($id, $moi, 'suivi', $s ? 'Suivi par ' . demandes_nom_equipe($s) : 'Suivi retiré');
            $msg = $s ? 'Demande attribuée à ' . demandes_nom_equipe($s) . '.' : 'Plus personne ne suit cette demande.';
            // Prévenir la personne référente (sauf si elle se l'attribue elle-même)
            if ($s && $s !== ($d['suivi_par'] ?? null) && $s !== mb_strtolower((string) ($user['email'] ?? ''))) {
                $t = demandes_types()[$d['type']];
                $err = demandes_mail($s, 'Demande attribuée : ' . demandes_nom_complet($d) . ' (' . mb_strtolower($t['court']) . ')', 'Une demande vous est attribuée', [
                    $e($moi) . ' vous a attribué la ' . ($d['type'] === 'rdv' ? 'demande de rendez-vous' : $e(mb_strtolower($t['titre']))) . ' de <strong>' . $e(demandes_nom_complet($d)) . '</strong> (reçue le ' . $e(demandes_date_fr($d['cree_le'])) . ').',
                    'Vous recevrez désormais les notifications de cette demande (nouveaux dépôts, dossier complet).',
                ], ['Ouvrir la demande', demandes_url('/equipe/demandes/fiche.php?id=' . $id)], $replyTo);
                demandes_historique_ajouter($id, 'système', 'mail', $err === null ? 'Attribution signalée par mail à ' . $s : 'Mail d’attribution NON envoyé à ' . $s . ' : ' . $err);
                $msg .= $err === null ? ' Mail envoyé à ' . demandes_nom_equipe($s) . '.' : ' ATTENTION : mail non envoyé (' . $err . ').';
            }
            break;
        case 'notes':
            demandes_maj($id, ['notes' => mb_substr($texte, 0, 20000)]);
            $msg = 'Notes internes enregistrées.';
            break;
        case 'statut':
            $s = (string) ($_POST['statut'] ?? '');
            $liste = $cand ? demandes_statuts_candidature() : demandes_statuts_rdv();
            if (isset($liste[$s]) && $s !== $d['statut']) {
                demandes_maj($id, ['statut' => $s]);
                demandes_historique_ajouter($id, $moi, 'statut', 'Statut : ' . $liste[$d['statut']] . ' → ' . $liste[$s] . ' (sans mail)');
                $msg = 'Statut changé : ' . $liste[$s] . '.';
            }
            break;
        case 'message':
            if ($texte === '') {
                $msg = 'Message vide : rien n’a été envoyé.';
                break;
            }
            $paras = ['Bonjour ' . $e($d['prenom']) . ',', nl2br($e($texte))];
            if ($cand) {
                $paras[] = 'Vous retrouvez ce message et l’avancement de votre dossier sur votre page de suivi.';
            }
            $err = demandes_mail($d['email'], ($cand ? 'Votre candidature' : 'Votre demande') . ' — Wipsee', 'Message de l’équipe Wipsee', $paras, $cand ? ['Voir mon dossier', $lien] : null, $replyTo);
            demandes_historique_ajouter($id, $moi, 'message', $texte, $cand);
            if (!$cand && $d['statut'] === 'depot_demande' && $err === null) {
                demandes_maj($id, ['statut' => 'message_mail_envoye']);
            }
            $msg = $mailOk($err, 'Message envoyé');
            break;
        case 'valider':
            if (!$cand || $d['statut'] !== 'recue') {
                break;
            }
            demandes_maj($id, ['statut' => 'documents']);
            $paras = ['Bonjour ' . $e($d['prenom']) . ',', 'Bonne nouvelle : les informations de votre ' . $e(mb_strtolower($t['titre'])) . ' sont validées par l’équipe.',
                '<strong>Étape 2 :</strong> déposez maintenant vos pièces justificatives (PDF, PNG ou JPG) sur votre page de suivi.'];
            if ($texte !== '') {
                $paras[] = nl2br($e($texte));
            }
            $err = demandes_mail($d['email'], 'Étape 2 : déposez vos documents — Wipsee', 'Votre candidature avance', $paras, ['Déposer mes documents', $lien], $replyTo);
            demandes_historique_ajouter($id, $moi, 'statut', 'Informations validées : dépôt des pièces ouvert', true);
            if ($texte !== '') {
                demandes_historique_ajouter($id, $moi, 'message', $texte, true);
            }
            $msg = $mailOk($err, 'Informations validées');
            break;
        case 'piece':
            $nom = mb_substr(trim((string) ($_POST['nom'] ?? '')), 0, 150);
            if (!$cand || $nom === '') {
                $msg = 'Indiquez le nom du document demandé.';
                break;
            }
            demandes_db()->prepare('INSERT INTO pieces_demandees (demande_id, nom, description, cree_le, cree_par) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $nom, mb_substr($texte, 0, 2000), demandes_maintenant(), $moi]);
            if (in_array($d['statut'], ['recue', 'documents_recus'], true)) {
                demandes_maj($id, ['statut' => 'documents']);
            }
            $err = demandes_mail($d['email'], 'Document demandé : ' . $nom . ' — Wipsee', 'Un document à déposer', [
                'Bonjour ' . $e($d['prenom']) . ',', 'Pour compléter votre dossier, l’équipe vous demande le document suivant : <strong>' . $e($nom) . '</strong>.' . ($texte !== '' ? '<br>' . nl2br($e($texte)) : ''),
                'Déposez-le sur votre page de suivi (PDF, PNG ou JPG).',
            ], ['Déposer le document', $lien], $replyTo);
            demandes_historique_ajouter($id, $moi, 'piece', 'Document demandé : ' . $nom . ($texte !== '' ? ' (' . $texte . ')' : ''), true);
            $msg = $mailOk($err, 'Document « ' . $nom . ' » demandé');
            break;
        case 'retirer_piece':
            $pid = (int) ($_POST['piece'] ?? 0);
            foreach (demandes_pieces_demandees($id) as $p) {
                if ((int) $p['id'] === $pid) {
                    foreach (demandes_fichiers($id, 'sup' . $pid) as $f) {
                        @unlink(demandes_dir('fichiers') . '/' . $f['chemin']);
                        demandes_db()->prepare('DELETE FROM fichiers WHERE id = ?')->execute([$f['id']]);
                    }
                    demandes_db()->prepare('DELETE FROM pieces_demandees WHERE id = ?')->execute([$pid]);
                    demandes_historique_ajouter($id, $moi, 'piece', 'Document retiré de la liste : ' . $p['nom']);
                    $msg = 'Document « ' . $p['nom'] . ' » retiré de la liste.';
                }
            }
            break;
        case 'accepter':
            if (!$cand || $d['statut'] === 'acceptee') {
                break;
            }
            demandes_maj($id, ['statut' => 'acceptee', 'raison_refus' => null]);
            $paras = ['Bonjour ' . $e($d['prenom']) . ',', 'Félicitations : votre ' . $e(mb_strtolower($t['titre'])) . ' est <strong>acceptée</strong> !'];
            $paras[] = $texte !== '' ? nl2br($e($texte)) : 'L’équipe revient très vite vers vous pour la suite.';
            $err = demandes_mail($d['email'], 'Votre candidature est acceptée — Wipsee', 'Félicitations ' . $d['prenom'] . ' !', $paras, ['Voir mon dossier', $lien], $replyTo);
            demandes_historique_ajouter($id, $moi, 'statut', 'Candidature acceptée', true);
            if ($texte !== '') {
                demandes_historique_ajouter($id, $moi, 'message', $texte, true);
            }
            $msg = $mailOk($err, 'Candidature acceptée');
            break;
        case 'refuser':
            if (!$cand || $d['statut'] === 'refusee') {
                break;
            }
            demandes_maj($id, ['statut' => 'refusee', 'raison_refus' => mb_substr($texte, 0, 4000)]);
            $paras = ['Bonjour ' . $e($d['prenom']) . ',', 'Après étude, nous ne pouvons malheureusement pas donner une suite favorable à votre ' . $e(mb_strtolower($t['titre'])) . '.'];
            if ($texte !== '') {
                $paras[] = nl2br($e($texte));
            }
            $paras[] = 'Merci de l’intérêt que vous portez à nos actions. N’hésitez pas à revenir vers nous pour un autre projet.';
            $err = demandes_mail($d['email'], 'Votre candidature — Wipsee', 'Réponse à votre candidature', $paras, null, $replyTo);
            demandes_historique_ajouter($id, $moi, 'statut', 'Candidature refusée' . ($texte !== '' ? ' : ' . $texte : ''), true);
            $msg = $mailOk($err, 'Candidature refusée');
            break;
        case 'renvoyer_lien':
            if (!$cand) {
                break;
            }
            if (!empty($_POST['nouveau'])) {
                $lien = demandes_url_suivi(demandes_nouveau_jeton($id));
            }
            $err = demandes_mail($d['email'], 'Votre lien de suivi — Wipsee', 'Votre dossier', ['Bonjour ' . $e($d['prenom']) . ',', 'Voici le lien personnel pour suivre votre ' . $e(mb_strtolower($t['titre'])) . '. Ne le partagez pas.'], ['Suivre ma candidature', $lien], $replyTo);
            demandes_historique_ajouter($id, $moi, 'lien', !empty($_POST['nouveau']) ? 'Nouveau lien de suivi créé (l’ancien ne fonctionne plus) et envoyé' : 'Lien de suivi renvoyé');
            $msg = $mailOk($err, !empty($_POST['nouveau']) ? 'Nouveau lien créé' : 'Lien renvoyé');
            break;
        case 'supprimer':
            if (($_POST['confirmer'] ?? '') !== 'SUPPRIMER') {
                $msg = 'Suppression annulée : tapez SUPPRIMER pour confirmer.';
                break;
            }
            demandes_supprimer($id);
            error_log('demandes : demande ' . $id . ' (' . $d['type'] . ') supprimée par ' . ($user['email'] ?? '?'));
            demandes_flash('Demande de ' . demandes_nom_complet($d) . ' supprimée définitivement, avec ses documents.');
            header('Location: /equipe/demandes/?g=' . ($cand ? 'candidatures' : 'rdv'));
            exit;
    }
    if ($msg !== '') {
        demandes_flash($msg);
    }
    header('Location: /equipe/demandes/fiche.php?id=' . $id);
    exit;
}

$flash = demandes_flash();
$equipe = demandes_equipe();
$ctx = ['lieux' => demandes_lieux()];
$sections = demandes_sections($d['type'], $ctx);
$historique = array_reverse(demandes_historique($id));
$fichiers = demandes_fichiers($id);
$catalogue = demandes_documents_catalogue();
$age = demandes_age($d['date_naissance']);
$e = fn ($s) => htmlspecialchars((string) $s);
$form = fn (string $action, string $contenu, string $extra = '') => '<form method="post" action="/equipe/demandes/fiche.php"' . $extra . '><input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="action" value="' . $action . '">' . $contenu . '</form>';

portal_render_head(demandes_nom_complet($d) . ' — ' . $t['court']);
?>
<body>
<?php portal_render_header($user, 'demandes'); ?>
<main class="wp-main wp-docs">
  <nav class="wip-breadcrumb" aria-label="Fil d’Ariane" style="margin-bottom:12px;">
    <a class="wip-breadcrumb__link" href="/equipe/demandes/?g=<?= $cand ? 'candidatures' : 'rdv' ?>"><?= $cand ? 'Candidatures' : 'Demandes de RDV' ?></a>
    <span class="wip-breadcrumb__sep">/</span><span class="wip-breadcrumb__current"><?= $e(demandes_nom_complet($d)) ?></span>
  </nav>
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;"><?= $t['icone'] ?> <?= $e($t['titre']) ?> · n°<?= $id ?> · reçue le <?= $e(demandes_date_fr($d['cree_le'], true)) ?></p>
      <h1 class="wp-docs-head__titre"><?= $e(demandes_nom_complet($d)) ?><?= $age !== null ? ' <span class="wp-dem-age">' . $age . ' ans' . ($age < 18 ? ' · mineur·e' : '') . '</span>' : '' ?></h1>
      <p class="wp-dem-contact"><a href="mailto:<?= $e($d['email']) ?>"><?= $e($d['email']) ?></a><?php if ($d['telephone'] !== ''): ?> · <a href="tel:<?= $e(preg_replace('/[^+0-9]/', '', $d['telephone'])) ?>"><?= $e($d['telephone']) ?></a><?php endif; ?></p>
    </div>
    <span class="wip-badge wip-badge--<?= demandes_statut_couleur($d) ?> wp-dem-statut-grand"><?= $e(demandes_statut_libelle($d)) ?></span>
  </section>

  <div class="wp-dem-fiche">
    <div class="wp-dem-fiche__infos">
      <?php foreach ($sections as $s):
          $lignes = [];
          $sensibles = [];
          foreach ($s['champs'] as $c) {
              if ($c['type'] === 'fichier' || in_array($c['cle'], ['prenom', 'nom', 'email', 'telephone', 'consentement_rgpd'], true)) {
                  continue;
              }
              $v = demandes_valeur_texte($c, demandes_valeur($d, $c['cle']));
              if ($v === '') {
                  continue;
              }
              if (!empty($c['sensible'])) {
                  $sensibles[] = [$c['label'], $v];
              } else {
                  $lignes[] = [$c['label'], $v];
              }
          }
          if (!$lignes && !$sensibles) {
              continue;
          } ?>
      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre"><?= $e($s['titre']) ?></h2>
        <?php if ($lignes): ?><dl class="wp-dem-dl"><?php foreach ($lignes as [$l, $v]): ?><div><dt><?= $e($l) ?></dt><dd><?= nl2br($e($v)) ?></dd></div><?php endforeach; ?></dl><?php endif; ?>
        <?php if ($sensibles): ?>
        <details class="wp-dem-sensible"><summary>Informations confidentielles (santé, alimentation) — afficher</summary>
          <dl class="wp-dem-dl"><?php foreach ($sensibles as [$l, $v]): ?><div><dt><?= $e($l) ?></dt><dd><?= nl2br($e($v)) ?></dd></div><?php endforeach; ?></dl>
        </details>
        <?php endif; ?>
      </section>
      <?php endforeach; ?>

      <?php if ($cand): $attendues = demandes_pieces_attendues($d); $premiers = array_filter($fichiers, fn ($f) => in_array($f['cle'], ['cv', 'lettre_motivation'], true) && !isset($attendues[$f['cle']])); ?>
      <section class="wip-card wp-dem-bloc" id="documents">
        <h2 class="wp-dem-bloc__titre">Documents</h2>
        <?php if ($d['type'] === 'mobilite' && !empty($d['donnees']['date_expiration_passeport'])): ?>
        <p class="wp-dem-texte">Pièce d’identité valable jusqu’au <strong><?= $e(demandes_date_fr($d['donnees']['date_expiration_passeport'])) ?></strong>.</p>
        <?php endif; ?>
        <ul class="wp-dem-docs">
          <?php foreach ($premiers as $f): ?>
          <li><span class="wp-dem-docs__nom"><?= $e($catalogue[$f['cle']] ?? $f['cle']) ?> <small>(envoyé avec la candidature)</small></span>
            <a href="/equipe/demandes/fichier.php?id=<?= (int) $f['id'] ?>" target="_blank" rel="noopener"><?= $e($f['nom_original']) ?></a></li>
          <?php endforeach; ?>
          <?php foreach ($attendues as $cle => $p): ?>
          <li class="<?= $p['fichier'] ? 'is-recu' : ($p['obligatoire'] ? 'is-manquant' : '') ?>">
            <span class="wp-dem-docs__nom"><?= $e($p['libelle']) ?><?= $p['obligatoire'] ? '' : ' <small>(facultatif)</small>' ?><?= str_starts_with($cle, 'sup') ? ' <small>(demandé en plus)</small>' : (str_starts_with($cle, 'lieu') ? ' <small>(demandé pour le projet)</small>' : '') ?></span>
            <?php if ($p['fichier']): ?>
              <a href="/equipe/demandes/fichier.php?id=<?= (int) $p['fichier']['id'] ?>" target="_blank" rel="noopener"><?= $e($p['fichier']['nom_original']) ?></a> <small><?= $e(demandes_date_fr($p['fichier']['depose_le'])) ?></small>
            <?php else: ?>
              <span class="wp-badges-sous"><?= in_array($d['statut'], ['documents', 'documents_recus', 'acceptee'], true) ? 'pas encore déposé' : ($d['statut'] === 'recue' ? 'demandé à l’étape 2' : 'non fourni') ?></span>
            <?php endif; ?>
            <?php if (str_starts_with($cle, 'sup')): ?>
              <?= $form('retirer_piece', '<input type="hidden" name="piece" value="' . (int) substr($cle, 3) . '"><button class="wp-dem-lien-btn" type="submit">retirer</button>', ' class="wp-dem-inline" data-confirmer="Retirer ce document de la liste demandée (et le fichier déposé, s’il existe) ?"') ?>
            <?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($d['type'] === 'mobilite' && ($lieuFiche = demandes_lieu((int) ($d['donnees']['lieu_id'] ?? 0)))): ?>
        <?php if ($lieuFiche['infopack_url'] !== ''): ?><p class="wp-dem-texte" style="font-size:14px;"><a href="<?= $e($lieuFiche['infopack_url']) ?>" target="_blank" rel="noopener">Info pack du projet « <?= $e($lieuFiche['nom']) ?> » ↗</a></p><?php endif; ?>
        <p class="wp-dem-texte" style="font-size:14px;"><a href="/equipe/demandes/lieux.php?modifier=<?= (int) $lieuFiche['id'] ?>#docs">Documents demandés à toutes les candidatures du projet « <?= $e($lieuFiche['nom']) ?> » →</a></p>
        <?php endif; ?>
        <?php if ($d['statut'] !== 'refusee'): ?>
        <details class="wp-dem-action-sup">
          <summary>+ Demander un document à <?= $e($d['prenom']) ?></summary>
          <?= $form('piece', '<div class="wip-field"><label class="wip-field__label" for="pn">Document demandé</label><input class="wip-input" id="pn" name="nom" required maxlength="150" placeholder="Ex. : attestation de scolarité"></div>'
              . '<div class="wip-field"><label class="wip-field__label" for="pd">Précisions (facultatif, envoyées à la personne)</label><textarea class="wip-textarea" id="pd" name="texte" rows="2"></textarea></div>'
              . '<button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Demander par mail</button>') ?>
        </details>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Historique</h2>
        <ol class="wp-dem-histo">
          <?php foreach ($historique as $h): ?>
          <li class="wp-dem-histo--<?= $e($h['action']) ?>">
            <span class="wp-dem-histo__le"><?= $e(demandes_date_fr($h['le'], true)) ?> · <?= $e($h['par']) ?><?= $h['public'] ? ' · <span title="Visible sur la page de suivi">visible par la personne</span>' : '' ?></span>
            <span class="wp-dem-histo__txt"><?= $h['action'] === 'message' ? '<strong>Message :</strong> ' : '' ?><?= nl2br($e($h['detail'])) ?></span>
          </li>
          <?php endforeach; ?>
        </ol>
      </section>
    </div>

    <aside class="wp-dem-fiche__actions">
      <?php if ($cand): ?>
      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Étape suivante</h2>
        <?php if ($d['statut'] === 'recue'): ?>
          <p class="wp-dem-texte">Vérifiez les informations, puis ouvrez le dépôt des pièces : la personne reçoit un mail avec son lien.</p>
          <?= $form('valider', '<label class="wip-field__label" for="vt">Message joint (facultatif)</label><textarea class="wip-textarea" id="vt" name="texte" rows="2"></textarea><button class="wip-btn wip-btn--primary" type="submit">Valider les informations</button>', ' class="wp-dem-pile"') ?>
        <?php elseif ($d['statut'] === 'documents'): ?>
          <p class="wp-dem-texte">En attente des pièces de la personne. Vous recevrez un mail dès que tout est déposé.</p>
        <?php elseif ($d['statut'] === 'documents_recus'): ?>
          <p class="wp-dem-texte">Toutes les pièces obligatoires sont déposées : vérifiez-les puis acceptez, ou demandez un document.</p>
        <?php elseif ($d['statut'] === 'acceptee'): ?>
          <p class="wp-dem-texte">Candidature acceptée.</p>
        <?php else: ?>
          <p class="wp-dem-texte">Candidature refusée<?= trim((string) $d['raison_refus']) !== '' ? ' : « ' . $e($d['raison_refus']) . ' »' : '' ?>.</p>
        <?php endif; ?>
        <?php if (!in_array($d['statut'], ['acceptee', 'refusee'], true)): ?>
        <details class="wp-dem-action-sup">
          <summary>Accepter la candidature</summary>
          <?= $form('accepter', '<label class="wip-field__label" for="at">Message (facultatif, par mail)</label><textarea class="wip-textarea" id="at" name="texte" rows="3" placeholder="Prochaines étapes, réunion de préparation…"></textarea><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Accepter et prévenir</button>', ' class="wp-dem-pile"') ?>
        </details>
        <details class="wp-dem-action-sup">
          <summary>Refuser la candidature</summary>
          <?= $form('refuser', '<label class="wip-field__label" for="rt">Raison (envoyée à la personne)</label><textarea class="wip-textarea" id="rt" name="texte" rows="3"></textarea><button class="wip-btn wip-btn--secondary wip-btn--sm wp-dem-danger" type="submit">Refuser et prévenir</button>', ' class="wp-dem-pile" data-confirmer="Refuser cette candidature et prévenir la personne par mail ?"') ?>
        </details>
        <?php endif; ?>
      </section>
      <?php else: ?>
      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Statut</h2>
        <?= $form('statut', '<select class="wip-select" name="statut" aria-label="Statut de la demande">' . implode('', array_map(fn ($k, $l) => '<option value="' . $k . '"' . ($k === $d['statut'] ? ' selected' : '') . '>' . $e($l) . '</option>', array_keys(demandes_statuts_rdv()), demandes_statuts_rdv())) . '</select><button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Enregistrer</button>', ' class="wp-dem-ligne"') ?>
      </section>
      <?php endif; ?>

      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Écrire à <?= $e($d['prenom']) ?></h2>
        <?= $form('message', '<textarea class="wip-textarea" name="texte" rows="4" required aria-label="Message" placeholder="' . ($cand ? 'Le message part par mail et s’affiche sur sa page de suivi.' : 'Proposition de créneau, réponse à sa question…') . '"></textarea>'
            . '<p class="wip-field__hint">Réponses par mail : vers ' . $e($user['email'] ?? DEMANDES_CONTACT) . '.</p><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Envoyer par mail</button>', ' class="wp-dem-pile"') ?>
      </section>

      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Suivi par</h2>
        <?php $opts = '<option value="">— Personne —</option>'; $vu = false;
        foreach ($equipe as $em => $nom) { $sel = $em === $d['suivi_par']; $vu = $vu || $sel; $opts .= '<option value="' . $e($em) . '"' . ($sel ? ' selected' : '') . '>' . $e($nom) . '</option>'; }
        if ($d['suivi_par'] && !$vu) { $opts .= '<option value="' . $e($d['suivi_par']) . '" selected>' . $e($d['suivi_par']) . '</option>'; } ?>
        <?= $form('suivi', '<select class="wip-select" name="suivi_par" aria-label="Personne qui suit la demande">' . $opts . '</select><button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Enregistrer</button>', ' class="wp-dem-ligne"') ?>
        <?php if ($d['suivi_par'] !== mb_strtolower((string) ($user['email'] ?? ''))): ?>
        <?= $form('suivi', '<input type="hidden" name="suivi_par" value="' . $e(mb_strtolower((string) ($user['email'] ?? ''))) . '"><button class="wp-dem-lien-btn" type="submit">Je m’en occupe</button>') ?>
        <?php endif; ?>
      </section>

      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Notes internes</h2>
        <?= $form('notes', '<textarea class="wip-textarea" name="texte" rows="5" aria-label="Notes internes" placeholder="Visibles par l’équipe seulement.">' . $e($d['notes']) . '</textarea><button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Enregistrer les notes</button>', ' class="wp-dem-pile"') ?>
      </section>

      <section class="wip-card wp-dem-bloc">
        <h2 class="wp-dem-bloc__titre">Autres actions</h2>
        <?php if ($cand): ?>
        <p class="wp-dem-texte"><a href="<?= $e(demandes_url_suivi(demandes_jeton($d))) ?>" target="_blank" rel="noopener">Ouvrir sa page de suivi ↗</a></p>
        <?= $form('renvoyer_lien', '<button class="wip-btn wip-btn--tertiary wip-btn--sm" type="submit">Renvoyer son lien de suivi</button>') ?>
        <?= $form('renvoyer_lien', '<input type="hidden" name="nouveau" value="1"><button class="wp-dem-lien-btn" type="submit">Créer un nouveau lien (si l’ancien a fuité)</button>', ' data-confirmer="L’ancien lien cessera de fonctionner. Créer et envoyer un nouveau lien ?"') ?>
        <details class="wp-dem-action-sup">
          <summary>Corriger l’étape</summary>
          <?= $form('statut', '<select class="wip-select" name="statut" aria-label="Étape">' . implode('', array_map(fn ($k, $l) => '<option value="' . $k . '"' . ($k === $d['statut'] ? ' selected' : '') . '>' . $e($l) . '</option>', array_keys(demandes_statuts_candidature()), demandes_statuts_candidature())) . '</select><button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit">Changer (sans mail)</button>', ' class="wp-dem-ligne"') ?>
        </details>
        <?php endif; ?>
        <details class="wp-dem-action-sup">
          <summary class="wp-dem-danger">Supprimer la demande</summary>
          <?= $form('supprimer', '<p class="wp-dem-texte">Suppression définitive de la fiche, des documents et de l’historique (par exemple à la demande de la personne, RGPD). Tapez <strong>SUPPRIMER</strong> :</p><input class="wip-input" name="confirmer" autocomplete="off" required><button class="wip-btn wip-btn--secondary wip-btn--sm wp-dem-danger" type="submit">Supprimer définitivement</button>', ' class="wp-dem-pile"') ?>
        </details>
      </section>
    </aside>
  </div>
</main>
<div id="wp-toast" class="wp-toast" role="status"<?= $flash === '' ? ' hidden' : '' ?>><?= $e($flash) ?></div>
<?php portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  if (t && !t.hidden) setTimeout(function () { t.hidden = true; }, 6000);
  document.querySelectorAll('form[data-confirmer]').forEach(function (f) {
    f.addEventListener('submit', function (ev) { if (!window.confirm(f.dataset.confirmer)) ev.preventDefault(); });
  });
  document.querySelectorAll('.wp-dem-fiche form').forEach(function (f) {
    f.addEventListener('submit', function (ev) { if (ev.defaultPrevented) return; var b = f.querySelector('button[type=submit]'); if (b) setTimeout(function () { b.disabled = true; }, 0); });
  });
})();
</script>
</body>
</html>
