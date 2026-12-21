<?php
// ============================================================
//  Newsletters — une édition : projets et contributions (textes, photos, liens)
// ============================================================

require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
$id = (int) ($_GET['id'] ?? $_POST['edition'] ?? 0);
$user = nl_require_acces('/equipe/newsletters/edition.php?id=' . $id);
$edition = nl_edition($id);
if (!$edition) {
    nl_flash('Cette édition n’existe pas ou a été supprimée.');
    header('Location: /equipe/newsletters/');
    exit;
}
$gerer = nl_peut_gerer($user);
$csrf = portal_csrf_token('nl_csrf');
$self = '/equipe/newsletters/edition.php?id=' . $id;

// ── Actions ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $ancre = '';
    try {
        if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new RuntimeException('Envoi trop lourd (64 Mo au plus en une fois) : envoyez les photos en plusieurs fois.');
        }
        if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Votre session a expiré : rechargez la page et recommencez (copiez d’abord votre texte).');
        }
        // Projet visé (doit appartenir à cette édition)
        $projet = null;
        if (isset($_POST['projet'])) {
            $projet = nl_projet((int) $_POST['projet']);
            if (!$projet || (int) $projet['edition_id'] !== $id) {
                throw new RuntimeException('Projet introuvable.');
            }
            $ancre = '#projet-' . $projet['id'];
        }
        // Élément visé (doit appartenir à un projet de cette édition)
        $element = null;
        if (isset($_POST['element'])) {
            $element = nl_element((int) $_POST['element']);
            $pe = $element ? nl_projet((int) $element['projet_id']) : null;
            if (!$pe || (int) $pe['edition_id'] !== $id) {
                throw new RuntimeException('Contribution introuvable.');
            }
            $ancre = '#projet-' . $pe['id'];
        }
        $peutAjouter = nl_edition_modifiable($edition, $user);

        switch ($action) {
            case 'projet_ajouter':
                if (!$peutAjouter) throw new RuntimeException('Cette édition n’accepte plus de contributions.');
                $pid = nl_ajouter_projet($id, (string) ($_POST['nom'] ?? ''), $user);
                $ancre = '#projet-' . $pid;
                nl_flash('Projet ajouté : vous pouvez maintenant y déposer vos contenus.');
                break;
            case 'texte':
            case 'lien':
                if (!$peutAjouter || !$projet) throw new RuntimeException('Cette édition n’accepte plus de contributions.');
                nl_ajouter_element((int) $projet['id'], $action, $_POST, $user);
                nl_flash($action === 'texte' ? 'Texte ajouté.' : 'Lien ajouté.');
                break;
            case 'photos':
                if (!$peutAjouter || !$projet) throw new RuntimeException('Cette édition n’accepte plus de contributions.');
                $n = nl_ajouter_photos((int) $projet['id'], $_FILES['photos'] ?? [], (string) ($_POST['texte'] ?? ''), (string) ($_POST['credit'] ?? ''), $user);
                nl_flash($n > 1 ? $n . ' photos ajoutées.' : 'Photo ajoutée.');
                break;
            case 'element_modifier':
                if (!$element || !nl_peut_modifier_element($element, $edition, $user)) throw new RuntimeException('Vous ne pouvez pas modifier cette contribution.');
                nl_modifier_element($element, $_POST);
                nl_flash('Modification enregistrée.');
                break;
            case 'element_supprimer':
                if (!$element || !nl_peut_modifier_element($element, $edition, $user)) throw new RuntimeException('Vous ne pouvez pas supprimer cette contribution.');
                nl_supprimer_element($element);
                nl_flash('Contribution supprimée.');
                break;
            case 'element_monter':
            case 'element_descendre':
                if (!$gerer || !$element) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                nl_deplacer_element((int) $element['id'], $action === 'element_monter' ? -1 : 1);
                break;
            case 'projet_monter':
            case 'projet_descendre':
                if (!$gerer || !$projet) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                nl_deplacer_projet((int) $projet['id'], $action === 'projet_monter' ? -1 : 1);
                break;
            case 'projet_renommer':
                if (!$gerer || !$projet) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                nl_renommer_projet((int) $projet['id'], (string) ($_POST['nom'] ?? ''));
                nl_flash('Projet renommé.');
                break;
            case 'projet_supprimer':
                if (!$gerer || !$projet) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                nl_supprimer_projet((int) $projet['id']);
                $ancre = '';
                nl_flash('Projet « ' . $projet['nom'] . ' » supprimé avec ses contributions.');
                break;
            case 'edition_modifier':
                if (!$gerer) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                nl_modifier_edition($id, (string) ($_POST['titre'] ?? ''), (string) ($_POST['limite'] ?? ''), (string) ($_POST['consignes'] ?? ''), (string) ($_POST['statut'] ?? 'ouverte'));
                nl_flash('Édition mise à jour.');
                break;
            case 'annoncer':
            case 'relancer_sans':
            case 'relancer':
                if (!$gerer) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                if ($edition['statut'] !== 'ouverte') throw new RuntimeException('L’édition n’est plus ouverte aux contributions.');
                $ancre = '#equipe';
                $errAnnuaire = null;
                $equipe = nl_equipe(false, $errAnnuaire);
                $message = (string) ($_POST['message'] ?? '');
                if ($action === 'relancer') {
                    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
                    $membre = $equipe[$email] ?? nl_personnes_edition($id, $equipe)[$email] ?? null;
                    if (!$membre) throw new RuntimeException('Personne introuvable dans l’équipe.');
                    $err = nl_envoyer($edition, 'relance', $membre, $message, $user, nl_contributions_par_personne($id)[$email] ?? 0);
                    if ($err !== null) throw new RuntimeException('Relance non envoyée à ' . nl_nom_membre($membre) . ' : ' . $err);
                    nl_flash('Relance envoyée à ' . nl_nom_membre($membre) . '.');
                    break;
                }
                if (!$equipe) throw new RuntimeException('Annuaire de l’équipe indisponible' . ($errAnnuaire ? ' (' . $errAnnuaire . ')' : '') . '.');
                $cibles = $action === 'annoncer' ? $equipe : nl_sans_contribution($edition, $equipe);
                if (!$cibles) throw new RuntimeException('Tout le monde a déjà contribué : personne à relancer.');
                $r = nl_envoyer_a($edition, $action === 'annoncer' ? 'ouverture' : 'relance', $cibles, $message, $user);
                nl_flash(($r['envoyes'] ? ($action === 'annoncer' ? 'Annonce' : 'Relance') . ' envoyée à ' . $r['envoyes'] . ' personne' . ($r['envoyes'] > 1 ? 's' : '') . '.' : '⚠ Aucun mail parti.')
                    . ($r['echecs'] ? ' ⚠ Échec pour : ' . implode(', ', $r['echecs']) . '.' : ''));
                break;
            case 'equipe_actualiser':
                if (!$gerer) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                $errAnnuaire = null;
                $n = count(nl_equipe(true, $errAnnuaire));
                $ancre = '#equipe';
                nl_flash($errAnnuaire ? '⚠ Annuaire indisponible : ' . $errAnnuaire : 'Liste de l’équipe actualisée (' . $n . ' personnes).');
                break;
            case 'generer':
                if (!$gerer) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                $ancre = '#generation';
                nl_lancer_generation($edition, (string) ($_POST['consignes_ia'] ?? ''), (string) ($_POST['signature'] ?? ''), $user, !empty($_POST['sans_photo_ok']));
                nl_flash('Génération lancée : la WIPS’NEWS sera prête dans une à trois minutes.');
                break;
            case 'edition_supprimer':
                if (!$gerer) throw new RuntimeException('Action réservée aux responsables des newsletters (Administration).');
                nl_supprimer_edition($id);
                nl_flash('Édition supprimée.');
                header('Location: /equipe/newsletters/');
                exit;
            default:
                throw new RuntimeException('Action inconnue.');
        }
    } catch (RuntimeException $e) {
        nl_flash('⚠ ' . $e->getMessage());
        $_SESSION['nl_brouillon'] = array_intersect_key($_POST, array_flip(['projet', 'titre', 'texte', 'url', 'credit', 'action']));
    } catch (Throwable $e) {
        error_log('newsletters : ' . $e);
        nl_flash('⚠ Erreur inattendue : rien n’a été enregistré.');
    }
    header('Location: ' . $self . $ancre);
    exit;
}

$flash = nl_flash();
$brouillon = $_SESSION['nl_brouillon'] ?? [];
unset($_SESSION['nl_brouillon']);
$projets = nl_projets($id);
$peutAjouter = nl_edition_modifiable($edition, $user);
$nbElements = array_sum(array_map(fn ($p) => count($p['elements']), $projets));
$moi = mb_strtolower((string) ($user['email'] ?? ''));
$mesContribs = 0;
foreach ($projets as $p) {
    foreach ($p['elements'] as $x) {
        $mesContribs += mb_strtolower($x['auteur']) === $moi ? 1 : 0;
    }
}
$e = fn ($s) => htmlspecialchars((string) $s);

if ($gerer) {
    $errAnnuaire = null;
    $equipe = nl_equipe(false, $errAnnuaire);
    $personnes = nl_personnes_edition($id, $equipe);
    $contribParPersonne = nl_contributions_par_personne($id);
    $envois = nl_envois_par_personne($id);
    $sansContrib = count(array_filter($personnes, fn ($m) => empty($contribParPersonne[$m['email']])));
    $generations = nl_generations($id);
    $derniereSignature = '';
    foreach ($generations as $g) {
        if ($g['signature'] !== '') { $derniereSignature = $g['signature']; break; }
    }
    $enCours = $generations && $generations[0]['statut'] === 'en_cours' ? (int) $generations[0]['id'] : 0;
}
$projetsSansPhoto = nl_projets_sans_photo($id);
$prete = null;
foreach (nl_generations($id) as $g) {
    if ($g['statut'] === 'prete') { $prete = $g; break; }
}
$typesEnvoi = ['ouverture' => 'annonce', 'rappel' => 'rappel auto.', 'relance' => 'relance'];

/** Champs cachés communs aux formulaires. */
function nl_champs(string $csrf, int $edition, string $action, array $extra = []): string
{
    $h = '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="edition" value="' . $edition . '">'
       . '<input type="hidden" name="action" value="' . htmlspecialchars($action) . '">';
    foreach ($extra as $k => $v) {
        $h .= '<input type="hidden" name="' . htmlspecialchars($k) . '" value="' . htmlspecialchars((string) $v) . '">';
    }
    return $h;
}

portal_render_head(nl_edition_titre($edition));
?>
<body>
<?php portal_render_header($user, 'newsletters'); ?>
<main class="wp-main wp-docs wp-nl">
  <nav class="wp-docs-fil" aria-label="Fil d’Ariane">
    <a href="/equipe/newsletters/">Newsletters</a> <span aria-hidden="true">›</span> <span><?= $e(nl_mois_libelle($edition['mois'])) ?></span>
  </nav>

  <section class="wp-nl-entete">
    <div class="wp-nl-entete__texte">
      <h1 class="wp-docs-head__titre"><?= $e(nl_edition_titre($edition)) ?></h1>
      <p class="wp-nl-entete__meta">
        <?= nl_statut_badge($edition['statut']) ?>
        <?php if ($edition['date_limite']): ?>
          <span>Contributions jusqu’au <strong><?= $e(nl_date_fr($edition['date_limite'])) ?></strong></span>
        <?php endif; ?>
        <span><?= count($projets) ?> projet<?= count($projets) > 1 ? 's' : '' ?> · <?= $nbElements ?> contribution<?= $nbElements > 1 ? 's' : '' ?><?= $mesContribs ? ' dont ' . $mesContribs . ' de vous' : '' ?></span>
      </p>
    </div>
    <div class="wp-nl-entete__actions">
      <?php if ($prete): ?>
      <a class="wip-btn wip-btn--primary wip-btn--sm" href="/equipe/newsletters/generation.php?id=<?= (int) $prete['id'] ?>">WIPS’NEWS générée</a>
      <?php endif; ?>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/equipe/newsletters/apercu.php?id=<?= $id ?>">Aperçu assemblé</a>
      <?php if ($nbElements > 0): ?>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/equipe/newsletters/photos.php?id=<?= $id ?>">Photos (ZIP)</a>
      <?php endif; ?>
    </div>
  </section>

  <?php if (trim($edition['consignes']) !== ''): ?>
  <div class="wip-alert wip-alert--info wp-nl-consignes">
    <div class="wip-alert__body"><p class="wip-alert__title">Consignes</p><div class="wip-alert__text"><?= nl_rendu_texte($edition['consignes']) ?></div></div>
  </div>
  <?php endif; ?>
  <?php if (!$peutAjouter): ?>
  <div class="wip-alert wip-alert--avertissement" style="margin-bottom:16px;">
    <div class="wip-alert__body"><p class="wip-alert__text">
      <?= $edition['statut'] === 'envoyee' ? 'Cette newsletter a été envoyée : elle est consultable en lecture seule.' : 'Les contributions sont closes : l’équipe Administration met en forme cette édition.' ?>
    </p></div>
  </div>
  <?php endif; ?>

  <?php if ($gerer): ?>
  <details class="wip-card wp-nl-reglages">
    <summary>Réglages de l’édition</summary>
    <form method="post" class="wp-nl-form">
      <?= nl_champs($csrf, $id, 'edition_modifier') ?>
      <div class="wp-form-row">
        <div class="wip-field">
          <label class="wip-field__label" for="r-statut">Statut</label>
          <select class="wip-select" id="r-statut" name="statut">
            <?php foreach (NL_STATUTS as $k => $l): ?><option value="<?= $k ?>" <?= $edition['statut'] === $k ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
          </select>
        </div>
        <div class="wip-field">
          <label class="wip-field__label" for="r-limite">Contributions jusqu’au</label>
          <input class="wip-input" type="date" id="r-limite" name="limite" value="<?= $e($edition['date_limite']) ?>">
        </div>
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="r-titre">Titre</label>
        <input class="wip-input" id="r-titre" name="titre" maxlength="150" value="<?= $e($edition['titre']) ?>" placeholder="<?= $e(nl_edition_titre(['titre' => ''] + $edition)) ?>">
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="r-consignes">Consignes pour l’équipe</label>
        <textarea class="wip-textarea" id="r-consignes" name="consignes" rows="3" maxlength="2000"><?= $e($edition['consignes']) ?></textarea>
      </div>
      <div class="wp-nl-form__boutons">
        <button class="wip-btn wip-btn--primary" type="submit">Enregistrer</button>
      </div>
    </form>
    <form method="post" data-confirmer="Supprimer définitivement cette édition, tous ses projets et toutes les contributions ?">
      <?= nl_champs($csrf, $id, 'edition_supprimer') ?>
      <button class="wip-btn wip-btn--tertiary wip-btn--sm wp-badges-danger" type="submit">Supprimer l’édition</button>
    </form>
  </details>
  <?php endif; ?>

  <?php if ($gerer): ?>
  <details class="wip-card wp-nl-reglages wp-nl-equipe" id="equipe" <?= str_contains($flash, 'elanc') || str_contains($flash, 'nnonce') || str_contains($flash, 'nnuaire') ? 'open' : '' ?>>
    <summary>Équipe et relances <span class="wp-badges-sous">— <?= count($personnes) ?> personne<?= count($personnes) > 1 ? 's' : '' ?>, <?= $sansContrib ?> sans contribution</span></summary>
    <?php if ($errAnnuaire && !$equipe): ?>
    <div class="wip-alert wip-alert--danger" role="alert"><div class="wip-alert__body"><p class="wip-alert__text">Annuaire de l’équipe indisponible : <?= $e($errAnnuaire) ?></p></div></div>
    <?php endif; ?>
    <p class="wp-badges-sous wp-nl-equipe__rappel">
      <?php $dr = nl_date_rappel($edition); ?>
      <?php if ($edition['rappel_envoye_le']): ?>Rappel automatique envoyé le <?= $e(nl_date_fr($edition['rappel_envoye_le'], true)) ?>.
      <?php elseif ($dr && $edition['statut'] === 'ouverte'): ?>Rappel automatique prévu le <strong><?= $e(nl_date_fr($dr)) ?></strong> (matin) aux personnes qui n’auront rien déposé.
      <?php elseif (!$dr): ?>Pas de date limite : aucun rappel automatique (ajoutez-en une dans les réglages).
      <?php endif; ?>
    </p>
    <?php if ($edition['statut'] === 'ouverte'): ?>
    <form method="post" class="wp-nl-form wp-nl-relance-groupe">
      <?= nl_champs($csrf, $id, 'relancer_sans') ?>
      <div class="wip-field"><label class="wip-field__label" for="msg-groupe">Message personnel <span class="wp-nl-facultatif">(facultatif, ajouté au mail)</span></label>
        <textarea class="wip-textarea" id="msg-groupe" name="message" rows="2" maxlength="2000" placeholder="Ex. : Pensez aux photos de l’Apéro citoyen !"></textarea></div>
      <div class="wp-nl-form__boutons">
        <button class="wip-btn wip-btn--primary wip-btn--sm" type="submit" <?= $sansContrib ? '' : 'disabled' ?>>Relancer les <?= $sansContrib ?> personne<?= $sansContrib > 1 ? 's' : '' ?> sans contribution</button>
        <button class="wip-btn wip-btn--secondary wip-btn--sm" type="submit" name="action" value="annoncer" data-confirmer-clic="Renvoyer l’annonce d’ouverture à toute l’équipe (<?= count($equipe) ?> personnes) ?">Annoncer à toute l’équipe</button>
      </div>
    </form>
    <?php endif; ?>
    <div class="wip-table-wrap">
      <table class="wip-table wip-table--zebra wp-badges-table wp-nl-equipe__table">
        <thead><tr><th>Personne</th><th>Contributions</th><th>Dernier mail</th><th><span class="wip-sr-only">Relancer</span></th></tr></thead>
        <tbody>
        <?php foreach ($personnes as $m): $n = $contribParPersonne[$m['email']] ?? 0; $env = $envois[$m['email']] ?? null; $rid = substr(md5($m['email']), 0, 10); ?>
          <tr>
            <td data-label="Personne"><strong><?= $e(nl_nom_membre($m)) ?></strong><br><span class="wp-badges-sous"><?= $e($m['email']) ?><?= isset($equipe[$m['email']]) ? '' : ' · hors équipe' ?></span></td>
            <td data-label="Contributions"><?= $n ? '<span class="wip-badge wip-badge--succes">' . $n . '</span>' : '<span class="wip-badge wip-badge--neutre">aucune</span>' ?></td>
            <td data-label="Dernier mail">
              <?php if ($env && $env['dernier']): ?><?= $e($typesEnvoi[$env['dernier']['type']] ?? $env['dernier']['type']) ?> · <?= $e(nl_date_fr($env['dernier']['envoye_le'], true)) ?><?= $env['relances'] > 1 ? ' (' . $env['relances'] . ' relances)' : '' ?><?php else: ?><span class="wp-badges-sous">—</span><?php endif; ?>
              <?php if ($env && $env['erreur']): ?><br><span class="wp-badges-danger" title="<?= $e($env['erreur']['erreur']) ?>">⚠ dernier envoi en échec</span><?php endif; ?>
            </td>
            <td data-label="">
              <?php if ($edition['statut'] === 'ouverte'): ?>
              <button type="button" class="wp-nl-lien-btn" data-ouvrir="rel-<?= $rid ?>">Relancer</button>
              <?php endif; ?>
            </td>
          </tr>
          <?php if ($edition['statut'] === 'ouverte'): ?>
          <tr class="wp-nl-equipe__relance" id="rel-<?= $rid ?>" hidden><td colspan="4">
            <form method="post" class="wp-nl-form">
              <?= nl_champs($csrf, $id, 'relancer', ['email' => $m['email']]) ?>
              <label class="wip-field__label" for="msg-<?= $rid ?>">Message pour <?= $e($m['prenom'] ?: nl_nom_membre($m)) ?> <span class="wp-nl-facultatif">(facultatif — la réponse vous arrivera directement)</span></label>
              <textarea class="wip-textarea" id="msg-<?= $rid ?>" name="message" rows="2" maxlength="2000" placeholder="Ex. : Tu aurais deux ou trois photos de l’atelier de jeudi ?"></textarea>
              <div class="wp-nl-form__boutons"><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Envoyer la relance</button><button class="wip-btn wip-btn--secondary wip-btn--sm" type="button" data-fermer="rel-<?= $rid ?>">Annuler</button></div>
            </form>
          </td></tr>
          <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" class="wp-nl-equipe__actualiser">
      <?= nl_champs($csrf, $id, 'equipe_actualiser') ?>
      <button class="wp-nl-lien-btn" type="submit">Actualiser la liste</button>
      <span class="wp-badges-sous">Membres du groupe <?= $e(implode(', ', defined('NEWSLETTERS_EQUIPE_GROUPES') ? NEWSLETTERS_EQUIPE_GROUPES : ['Personnes travaillant chez Wipsee'])) ?> (Google Workspace).</span>
    </form>
  </details>

  <section class="wip-card wp-nl-generation" id="generation">
    <div class="wp-nl-generation__tete">
      <div>
        <h2 class="wp-nl-generation__titre">Générer la WIPS’NEWS</h2>
        <p class="wp-badges-sous">L’IA rédige l’édito, les articles, « En bref » et « À venir » à partir des contributions ; le portail met le tout en page au modèle WIPS’NEWS (une photo par article au moins). Vous pourrez ensuite tout modifier à la main avant l’envoi.</p>
      </div>
    </div>
    <?php if (!nl_generation_configuree()): ?>
      <p class="wp-badges-sous">La liaison avec automatisations.maison-europe-wipsee.fr n’est pas encore configurée.</p>
    <?php else: ?>
    <form method="post" class="wp-nl-form" data-generer>
      <?= nl_champs($csrf, $id, 'generer') ?>
      <div class="wp-form-row">
        <div class="wip-field"><label class="wip-field__label" for="g-consignes">Consignes pour l’IA <span class="wp-nl-facultatif">(facultatif)</span></label>
          <textarea class="wip-textarea" id="g-consignes" name="consignes_ia" rows="3" maxlength="3000" placeholder="Ex. : mettre Qué Bel País ! en avant dans l’édito, rester court, ton chaleureux."></textarea></div>
        <div class="wip-field"><label class="wip-field__label" for="g-signature">Signature de l’édito <span class="wp-nl-facultatif">(facultatif)</span></label>
          <input class="wip-input" id="g-signature" name="signature" maxlength="120" value="<?= $e($derniereSignature) ?>" placeholder="Ex. : Séverine Gallais"></div>
      </div>
      <?php if ($projetsSansPhoto): ?>
      <div class="wip-alert wip-alert--avertissement"><div class="wip-alert__body"><p class="wip-alert__text">
        Une photo est obligatoire par projet. Il en manque pour : <strong><?= $e(implode(', ', $projetsSansPhoto)) ?></strong>. Ajoutez-en ou relancez les auteurs.
      </p>
      <label class="wip-checkbox wp-badges-case"><input type="checkbox" name="sans_photo_ok" value="1"> Générer quand même (ces projets iront dans « En bref »)</label></div></div>
      <?php endif; ?>
      <div class="wp-nl-form__boutons">
        <button class="wip-btn wip-btn--primary" type="submit" <?= $nbElements && !$enCours ? '' : 'disabled' ?>><?= $enCours ? 'Génération en cours…' : 'Générer la WIPS’NEWS' ?></button>
        <?php if (!$nbElements): ?><span class="wp-badges-sous">Il faut au moins une contribution.</span><?php endif; ?>
      </div>
    </form>
    <?php endif; ?>
    <?php if ($generations): ?>
    <ul class="wp-nl-generations">
      <?php foreach ($generations as $g): ?>
      <li>
        <?php if ($g['statut'] === 'prete'): ?><span class="wip-badge wip-badge--succes">prête</span>
        <?php elseif ($g['statut'] === 'en_cours'): ?><span class="wip-badge wip-badge--avertissement" data-en-cours="<?= (int) $g['id'] ?>">en cours…</span>
        <?php else: ?><span class="wip-badge wip-badge--danger">échec</span><?php endif; ?>
        <span><?= $e(nl_date_fr($g['demande_le'], true)) ?> · <?= $e($g['demande_par']) ?></span>
        <?php if ($g['statut'] === 'prete'): ?><?php if ($g['modifie_le']): ?><span class="wp-badges-sous">modifiée à la main</span><?php endif; ?><a class="wp-nl-lien-btn" href="/equipe/newsletters/generation.php?id=<?= (int) $g['id'] ?>">Voir</a><a class="wp-nl-lien-btn" href="/equipe/newsletters/generation.php?id=<?= (int) $g['id'] ?>&amp;modifier=1">Modifier</a><?php endif; ?>
        <?php if ($g['statut'] === 'erreur' && $g['erreur']): ?><span class="wp-badges-sous wp-badges-danger"><?= $e($g['erreur']) ?></span><?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($projets): ?>
  <nav class="wp-filters wp-nl-sommaire" aria-label="Projets de l’édition">
    <?php foreach ($projets as $p): ?>
    <a class="wp-filter-btn" href="#projet-<?= (int) $p['id'] ?>"><?= $e($p['nom']) ?> <span class="wp-nl-compte"><?= count($p['elements']) ?></span></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php foreach ($projets as $i => $p): $pid = (int) $p['id']; $b = (int) ($brouillon['projet'] ?? 0) === $pid ? $brouillon : []; ?>
  <section class="wip-card wp-nl-projet" id="projet-<?= $pid ?>">
    <header class="wp-nl-projet__tete">
      <h2 class="wp-nl-projet__nom"><?= $e($p['nom']) ?></h2>
      <span class="wp-badges-sous"><?= count($p['elements']) ?: 'Aucune' ?> contribution<?= count($p['elements']) > 1 ? 's' : '' ?></span>
      <?php if (in_array($p['nom'], $projetsSansPhoto, true)): ?><span class="wip-badge wip-badge--avertissement" title="Une photo au moins est obligatoire pour la newsletter">Photo manquante</span><?php endif; ?>
      <?php if ($gerer && $edition['statut'] !== 'envoyee'): ?>
      <div class="wp-nl-projet__gestion">
        <form method="post"><?= nl_champs($csrf, $id, 'projet_monter', ['projet' => $pid]) ?><button class="wp-nl-icone" title="Monter le projet" aria-label="Monter le projet" <?= $i === 0 ? 'disabled' : '' ?>>↑</button></form>
        <form method="post"><?= nl_champs($csrf, $id, 'projet_descendre', ['projet' => $pid]) ?><button class="wp-nl-icone" title="Descendre le projet" aria-label="Descendre le projet" <?= $i === count($projets) - 1 ? 'disabled' : '' ?>>↓</button></form>
        <details class="wp-badges-menu">
          <summary class="wp-nl-icone" title="Plus d’actions" aria-label="Plus d’actions sur le projet">⋯</summary>
          <div class="wp-badges-menu__panneau">
            <form method="post" class="wp-nl-renommer">
              <?= nl_champs($csrf, $id, 'projet_renommer', ['projet' => $pid]) ?>
              <label class="wip-sr-only" for="ren-<?= $pid ?>">Nouveau nom</label>
              <input class="wip-input" id="ren-<?= $pid ?>" name="nom" value="<?= $e($p['nom']) ?>" maxlength="120" required>
              <button type="submit">Renommer</button>
            </form>
            <form method="post" data-confirmer="Supprimer le projet « <?= $e($p['nom']) ?> » et ses <?= count($p['elements']) ?> contribution(s) ?">
              <?= nl_champs($csrf, $id, 'projet_supprimer', ['projet' => $pid]) ?>
              <button type="submit" class="wp-badges-danger">Supprimer le projet</button>
            </form>
          </div>
        </details>
      </div>
      <?php endif; ?>
    </header>

    <?php if ($p['elements']): ?>
    <ul class="wp-nl-elements">
      <?php foreach ($p['elements'] as $k => $x): $xid = (int) $x['id']; $modif = nl_peut_modifier_element($x, $edition, $user); ?>
      <li class="wp-nl-el wp-nl-el--<?= $e($x['type']) ?>" id="el-<?= $xid ?>">
        <?php if ($x['type'] === 'photo'): ?>
          <a class="wp-nl-el__photo" href="<?= $e(nl_url_photo($x['fichier'])) ?>" target="_blank" rel="noopener"><img src="<?= $e(nl_url_photo($x['fichier'])) ?>" alt="<?= $e($x['texte']) ?>" loading="lazy"></a>
          <div class="wp-nl-el__corps">
            <span class="wp-nl-el__type">Photo</span>
            <?php if ($x['texte'] !== ''): ?><p class="wp-nl-el__legende"><?= $e($x['texte']) ?></p><?php endif; ?>
            <?php if ($x['credit'] !== ''): ?><p class="wp-badges-sous">© <?= $e($x['credit']) ?></p><?php endif; ?>
          </div>
        <?php elseif ($x['type'] === 'lien'): ?>
          <div class="wp-nl-el__corps">
            <span class="wp-nl-el__type">Lien</span>
            <a class="wp-nl-el__lien" href="<?= $e($x['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $e($x['titre'] !== '' ? $x['titre'] : $x['url']) ?></a>
            <?php if ($x['titre'] !== ''): ?><p class="wp-badges-sous wp-nl-el__url"><?= $e($x['url']) ?></p><?php endif; ?>
            <?php if ($x['texte'] !== ''): ?><p class="wp-nl-el__legende"><?= $e($x['texte']) ?></p><?php endif; ?>
          </div>
        <?php else: ?>
          <div class="wp-nl-el__corps">
            <span class="wp-nl-el__type">Texte</span>
            <?php if ($x['titre'] !== ''): ?><h3 class="wp-nl-el__titre"><?= $e($x['titre']) ?></h3><?php endif; ?>
            <div class="wp-doc-contenu wp-nl-el__texte" data-texte-brut="<?= $e($x['texte']) ?>"><?= nl_rendu_texte($x['texte']) ?></div>
          </div>
        <?php endif; ?>

        <footer class="wp-nl-el__pied">
          <span class="wp-badges-sous"><?= $e($x['auteur_nom'] ?: $x['auteur']) ?> · <?= $e(nl_date_fr($x['cree_le'], true)) ?><?= $x['modifie_le'] !== $x['cree_le'] ? ' (modifié)' : '' ?></span>
          <span class="wp-nl-el__actions">
            <?php if ($x['type'] === 'texte'): ?><button type="button" class="wp-nl-lien-btn" data-copier-texte>Copier</button><?php endif; ?>
            <?php if ($x['type'] === 'photo'): ?><a class="wp-nl-lien-btn" href="<?= $e(nl_url_photo($x['fichier'], true)) ?>">Télécharger</a><?php endif; ?>
            <?php if ($gerer && $edition['statut'] !== 'envoyee'): ?>
              <form method="post"><?= nl_champs($csrf, $id, 'element_monter', ['element' => $xid]) ?><button class="wp-nl-icone wp-nl-icone--petit" title="Monter" aria-label="Monter" <?= $k === 0 ? 'disabled' : '' ?>>↑</button></form>
              <form method="post"><?= nl_champs($csrf, $id, 'element_descendre', ['element' => $xid]) ?><button class="wp-nl-icone wp-nl-icone--petit" title="Descendre" aria-label="Descendre" <?= $k === count($p['elements']) - 1 ? 'disabled' : '' ?>>↓</button></form>
            <?php endif; ?>
            <?php if ($modif): ?>
              <button type="button" class="wp-nl-lien-btn" data-ouvrir="modif-<?= $xid ?>">Modifier</button>
              <form method="post" data-confirmer="Supprimer cette contribution ?"><?= nl_champs($csrf, $id, 'element_supprimer', ['element' => $xid]) ?><button class="wp-nl-lien-btn wp-badges-danger">Supprimer</button></form>
            <?php endif; ?>
          </span>
        </footer>

        <?php if ($modif): ?>
        <form method="post" class="wp-nl-form wp-nl-modif" id="modif-<?= $xid ?>" hidden>
          <?= nl_champs($csrf, $id, 'element_modifier', ['element' => $xid]) ?>
          <?php if ($x['type'] !== 'photo'): ?>
          <div class="wip-field"><label class="wip-field__label">Titre <span class="wp-nl-facultatif">(facultatif)</span></label><input class="wip-input" name="titre" maxlength="200" value="<?= $e($x['titre']) ?>"></div>
          <?php endif; ?>
          <?php if ($x['type'] === 'lien'): ?>
          <div class="wip-field"><label class="wip-field__label">Adresse</label><input class="wip-input" name="url" type="url" required value="<?= $e($x['url']) ?>"></div>
          <?php endif; ?>
          <div class="wip-field"><label class="wip-field__label"><?= $x['type'] === 'texte' ? 'Texte' : ($x['type'] === 'photo' ? 'Légende' : 'Description') ?></label>
            <textarea class="wip-textarea" name="texte" rows="<?= $x['type'] === 'texte' ? 8 : 3 ?>" <?= $x['type'] === 'texte' ? 'required' : '' ?>><?= $e($x['texte']) ?></textarea></div>
          <?php if ($x['type'] === 'photo'): ?>
          <div class="wip-field"><label class="wip-field__label">Crédit photo</label><input class="wip-input" name="credit" maxlength="150" value="<?= $e($x['credit']) ?>"></div>
          <?php endif; ?>
          <div class="wp-nl-form__boutons"><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Enregistrer</button><button class="wip-btn wip-btn--secondary wip-btn--sm" type="button" data-fermer="modif-<?= $xid ?>">Annuler</button></div>
        </form>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if ($peutAjouter): ?>
    <div class="wp-nl-ajout" data-projet="<?= $pid ?>">
      <span class="wp-nl-ajout__label">Ajouter :</span>
      <div class="wp-nl-ajout__onglets" role="tablist" aria-label="Type de contenu">
        <button type="button" role="tab" class="wp-filter-btn" data-onglet="texte">Texte</button>
        <button type="button" role="tab" class="wp-filter-btn" data-onglet="photos">Photos</button>
        <button type="button" role="tab" class="wp-filter-btn" data-onglet="lien">Lien</button>
      </div>

      <form method="post" class="wp-nl-form" data-panneau="texte" hidden>
        <?= nl_champs($csrf, $id, 'texte', ['projet' => $pid]) ?>
        <div class="wip-field"><label class="wip-field__label" for="t-titre-<?= $pid ?>">Titre <span class="wp-nl-facultatif">(facultatif)</span></label>
          <input class="wip-input" id="t-titre-<?= $pid ?>" name="titre" maxlength="200" value="<?= $e(($b['action'] ?? '') === 'texte' ? ($b['titre'] ?? '') : '') ?>"></div>
        <div class="wip-field"><label class="wip-field__label" for="t-texte-<?= $pid ?>">Texte</label>
          <textarea class="wip-textarea" id="t-texte-<?= $pid ?>" name="texte" rows="7" required placeholder="Ce qui s’est passé, les chiffres clés, une citation…"><?= $e(($b['action'] ?? '') === 'texte' ? ($b['texte'] ?? '') : '') ?></textarea>
          <p class="wip-field__hint">Mise en forme simple : **gras**, *italique*, une ligne commençant par « - » pour une liste.</p></div>
        <div class="wp-nl-form__boutons"><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Ajouter le texte</button></div>
      </form>

      <form method="post" enctype="multipart/form-data" class="wp-nl-form" data-panneau="photos" hidden>
        <?= nl_champs($csrf, $id, 'photos', ['projet' => $pid]) ?>
        <div class="wip-field"><label class="wip-field__label" for="p-fichiers-<?= $pid ?>">Photos <span class="wp-nl-facultatif">(20 au plus, 25 Mo chacune)</span></label>
          <input class="wip-input" id="p-fichiers-<?= $pid ?>" type="file" name="photos[]" multiple required accept="image/jpeg,image/png,image/webp,image/gif">
          <div class="wp-nl-vignettes" aria-live="polite"></div></div>
        <div class="wp-form-row">
          <div class="wip-field"><label class="wip-field__label" for="p-legende-<?= $pid ?>">Légende <span class="wp-nl-facultatif">(facultatif)</span></label>
            <input class="wip-input" id="p-legende-<?= $pid ?>" name="texte" maxlength="1000"></div>
          <div class="wip-field"><label class="wip-field__label" for="p-credit-<?= $pid ?>">Crédit photo <span class="wp-nl-facultatif">(facultatif)</span></label>
            <input class="wip-input" id="p-credit-<?= $pid ?>" name="credit" maxlength="150"></div>
        </div>
        <p class="wip-field__hint">Vérifiez que les personnes reconnaissables ont donné leur accord pour la diffusion.</p>
        <div class="wp-nl-form__boutons"><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Envoyer les photos</button></div>
      </form>

      <form method="post" class="wp-nl-form" data-panneau="lien" hidden>
        <?= nl_champs($csrf, $id, 'lien', ['projet' => $pid]) ?>
        <div class="wp-form-row">
          <div class="wip-field"><label class="wip-field__label" for="l-url-<?= $pid ?>">Adresse</label>
            <input class="wip-input" id="l-url-<?= $pid ?>" name="url" type="url" required placeholder="https://…" value="<?= $e(($b['action'] ?? '') === 'lien' ? ($b['url'] ?? '') : '') ?>"></div>
          <div class="wip-field"><label class="wip-field__label" for="l-titre-<?= $pid ?>">Texte du lien <span class="wp-nl-facultatif">(facultatif)</span></label>
            <input class="wip-input" id="l-titre-<?= $pid ?>" name="titre" maxlength="200" placeholder="Ex. : Voir l’article de Sud Ouest" value="<?= $e(($b['action'] ?? '') === 'lien' ? ($b['titre'] ?? '') : '') ?>"></div>
        </div>
        <div class="wip-field"><label class="wip-field__label" for="l-texte-<?= $pid ?>">Description <span class="wp-nl-facultatif">(facultatif)</span></label>
          <input class="wip-input" id="l-texte-<?= $pid ?>" name="texte" maxlength="1000" value="<?= $e(($b['action'] ?? '') === 'lien' ? ($b['texte'] ?? '') : '') ?>"></div>
        <div class="wp-nl-form__boutons"><button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Ajouter le lien</button></div>
      </form>
    </div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>

  <?php if ($peutAjouter): ?>
  <form method="post" class="wip-card wp-nl-nouveau-projet">
    <?= nl_champs($csrf, $id, 'projet_ajouter') ?>
    <div class="wip-field">
      <label class="wip-field__label" for="nouveau-projet"><?= $projets ? 'Votre projet n’est pas dans la liste ?' : 'Commencez par ajouter un projet' ?></label>
      <div class="wp-nl-nouveau-projet__ligne">
        <input class="wip-input" id="nouveau-projet" name="nom" list="noms-projets" maxlength="120" required placeholder="Nom du projet (ex. : Erasmus+ Jeunesse, Café des langues…)">
        <button class="wip-btn wip-btn--primary" type="submit">Ajouter le projet</button>
      </div>
      <datalist id="noms-projets"><?php foreach (nl_noms_projets() as $n): ?><option value="<?= $e($n) ?>"><?php endforeach; ?></datalist>
    </div>
  </form>
  <?php elseif (!$projets): ?>
    <div class="wp-empty-search"><p style="margin:0;">Aucun projet dans cette édition.</p></div>
  <?php endif; ?>
</main>
<?php nl_toast($flash); portal_render_footer(); ?>
<script>
(function () {
  // Onglets « Ajouter : Texte / Photos / Lien » de chaque projet
  document.querySelectorAll('.wp-nl-ajout').forEach(function (bloc) {
    var onglets = bloc.querySelectorAll('[data-onglet]'), panneaux = bloc.querySelectorAll('[data-panneau]');
    function ouvrir(nom) {
      onglets.forEach(function (o) { var on = o.dataset.onglet === nom && !o.classList.contains('is-active'); o.classList.toggle('is-active', on); o.setAttribute('aria-selected', on); });
      var actif = bloc.querySelector('[data-onglet].is-active');
      panneaux.forEach(function (p) { p.hidden = !actif || p.dataset.panneau !== actif.dataset.onglet; });
      var champ = actif && bloc.querySelector('[data-panneau="' + nom + '"] input:not([type=hidden]), [data-panneau="' + nom + '"] textarea');
      if (champ) champ.focus();
    }
    onglets.forEach(function (o) { o.addEventListener('click', function () { ouvrir(o.dataset.onglet); }); });
    // Rouvre le formulaire après une erreur (brouillon conservé)
    var b = <?= json_encode(['projet' => (int) ($brouillon['projet'] ?? 0), 'action' => (string) ($brouillon['action'] ?? '')]) ?>;
    if (b.projet === +bloc.dataset.projet && ['texte', 'lien', 'photos'].indexOf(b.action) >= 0) ouvrir(b.action);
  });
  // Aperçu des photos choisies
  document.querySelectorAll('input[type=file][name="photos[]"]').forEach(function (inp) {
    inp.addEventListener('change', function () {
      var box = inp.parentNode.querySelector('.wp-nl-vignettes'); box.innerHTML = '';
      Array.prototype.slice.call(inp.files, 0, 20).forEach(function (f) {
        var i = document.createElement('img'); i.src = URL.createObjectURL(f); i.alt = f.name; box.appendChild(i);
      });
    });
  });
  // Envoi : bouton désactivé (évite les doubles envois de photos)
  document.querySelectorAll('form.wp-nl-form').forEach(function (f) {
    f.addEventListener('submit', function () { var b = f.querySelector('button[type=submit]'); if (b) { b.disabled = true; b.textContent = 'Envoi…'; } });
  });
  // Modifier / annuler
  document.querySelectorAll('[data-ouvrir]').forEach(function (b) { b.addEventListener('click', function () { var f = document.getElementById(b.dataset.ouvrir); f.hidden = !f.hidden; }); });
  document.querySelectorAll('[data-fermer]').forEach(function (b) { b.addEventListener('click', function () { document.getElementById(b.dataset.fermer).hidden = true; }); });
  // Confirmation d'un bouton précis
  document.querySelectorAll('[data-confirmer-clic]').forEach(function (b) { b.addEventListener('click', function (ev) { if (!confirm(b.dataset.confirmerClic)) ev.preventDefault(); }); });
  // Génération en cours : on surveille l'état et on recharge quand c'est terminé
  var suivi = document.querySelector('[data-en-cours]');
  if (suivi) {
    var tic = setInterval(function () {
      fetch('/equipe/newsletters/generation.php?id=' + suivi.dataset.enCours + '&etat=1', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
        if (j.statut !== 'en_cours') { clearInterval(tic); location.hash = 'generation'; location.reload(); }
      }).catch(function () {});
    }, 8000);
  }
  // Confirmations
  document.querySelectorAll('form[data-confirmer]').forEach(function (f) { f.addEventListener('submit', function (ev) { if (!confirm(f.dataset.confirmer)) ev.preventDefault(); }); });
  // Copier un texte brut
  document.querySelectorAll('[data-copier-texte]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = b.closest('.wp-nl-el').querySelector('[data-texte-brut]');
      navigator.clipboard.writeText(t.dataset.texteBrut).then(function () { b.textContent = 'Copié'; setTimeout(function () { b.textContent = 'Copier'; }, 2000); });
    });
  });
})();
</script>
</body>
</html>
