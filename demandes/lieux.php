<?php
// ============================================================
//  Demandes — projets de mobilité proposés dans le formulaire public de candidature
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

portal_start_session();
$user = demandes_require_gestion('/equipe/demandes/lieux.php');
$csrf = portal_csrf_token('demandes_csrf');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        demandes_flash('Session expirée : rechargez la page et recommencez.');
    } elseif (($_POST['action'] ?? '') === 'enregistrer') {
        if (trim((string) ($_POST['nom'] ?? '')) === '') {
            demandes_flash('Donnez un nom au projet.');
        } else {
            demandes_lieu_enregistrer($_POST);
            $lienKo = trim((string) ($_POST['infopack_url'] ?? '')) !== '' && demandes_url_web((string) $_POST['infopack_url']) === '';
            demandes_flash('Projet « ' . trim((string) $_POST['nom']) . ' » enregistré.' . ($lienKo ? ' ATTENTION : lien de l’info pack ignoré (il doit commencer par https://).' : ''));
        }
    } elseif (($_POST['action'] ?? '') === 'doc_ajouter') {
        $l = demandes_lieu((int) ($_POST['lieu'] ?? 0));
        $nom = mb_substr(trim((string) ($_POST['doc_nom'] ?? '')), 0, 150);
        $desc = mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST['doc_description'] ?? ''))), 0, 2000);
        $oblig = !empty($_POST['doc_obligatoire']);
        if (!$l || $nom === '') {
            demandes_flash('Indiquez le nom du document.');
        } else {
            demandes_db()->prepare('INSERT INTO lieux_documents (lieu_id, nom, description, obligatoire, cree_le, cree_par) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([(int) $l['id'], $nom, $desc, $oblig ? 1 : 0, demandes_maintenant(), demandes_auteur($user)]);
            $prevenus = 0;
            $echecs = 0;
            foreach (demandes_candidatures_lieu((int) $l['id']) as $d) {
                if (!in_array($d['statut'], ['documents', 'documents_recus'], true)) {
                    continue;   // les autres le verront à l'ouverture du dépôt
                }
                if ($oblig && $d['statut'] === 'documents_recus') {
                    demandes_maj((int) $d['id'], ['statut' => 'documents']);
                }
                demandes_historique_ajouter((int) $d['id'], demandes_auteur($user), 'piece', 'Document demandé pour tout le projet « ' . $l['nom'] . ' » : ' . $nom . ($oblig ? '' : ' (facultatif)'), true);
                if (!empty($_POST['doc_prevenir'])) {
                    $e = fn ($x) => htmlspecialchars((string) $x, ENT_QUOTES, 'UTF-8');
                    $err = demandes_mail($d['email'], 'Document demandé : ' . $nom . ' — Wipsee', 'Un document à déposer', [
                        'Bonjour ' . $e($d['prenom']) . ',',
                        'Pour le projet <strong>' . $e($l['nom']) . '</strong>, l’équipe demande à chaque participant·e le document suivant : <strong>' . $e($nom) . '</strong>' . ($oblig ? '' : ' (facultatif)') . '.' . ($desc !== '' ? '<br>' . nl2br($e($desc)) : ''),
                        'Déposez-le sur votre page de suivi (PDF, PNG ou JPG).',
                    ], ['Déposer le document', demandes_url_suivi(demandes_jeton($d))], filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $user['email'] : null);
                    demandes_historique_ajouter((int) $d['id'], 'système', 'mail', $err === null ? 'Demande du document « ' . $nom . ' » envoyée à ' . $d['email'] : 'Demande du document « ' . $nom . ' » NON envoyée : ' . $err);
                    $err === null ? $prevenus++ : $echecs++;
                }
            }
            demandes_flash('Document « ' . $nom . ' » ajouté au projet.' . ($prevenus ? ' ' . $prevenus . ' candidat·e' . ($prevenus > 1 ? 's' : '') . ' prévenu·e' . ($prevenus > 1 ? 's' : '') . ' par mail.' : '') . ($echecs ? ' ATTENTION : ' . $echecs . ' mail(s) non envoyé(s).' : ''));
            header('Location: /equipe/demandes/lieux.php?modifier=' . (int) $l['id'] . '#docs');
            exit;
        }
    } elseif (($_POST['action'] ?? '') === 'doc_retirer') {
        $st = demandes_db()->prepare('SELECT * FROM lieux_documents WHERE id = ?');
        $st->execute([(int) ($_POST['doc'] ?? 0)]);
        if ($doc = $st->fetch()) {
            $cle = 'lieu' . $doc['id'];
            foreach (demandes_db()->query('SELECT * FROM fichiers WHERE cle = ' . demandes_db()->quote($cle))->fetchAll() as $f) {
                @unlink(demandes_dir('fichiers') . '/' . $f['chemin']);
            }
            demandes_db()->prepare('DELETE FROM fichiers WHERE cle = ?')->execute([$cle]);
            demandes_db()->prepare('DELETE FROM lieux_documents WHERE id = ?')->execute([(int) $doc['id']]);
            demandes_flash('Document « ' . $doc['nom'] . ' » retiré du projet (et les fichiers déposés pour lui).');
            header('Location: /equipe/demandes/lieux.php?modifier=' . (int) $doc['lieu_id'] . '#docs');
            exit;
        }
    } elseif (($_POST['action'] ?? '') === 'supprimer') {
        $l = demandes_lieu((int) ($_POST['lieu'] ?? 0));
        if ($l && demandes_lieu_utilise((int) $l['id']) === 0) {
            demandes_db()->prepare('DELETE FROM lieux WHERE id = ?')->execute([(int) $l['id']]);
            demandes_flash('Projet « ' . $l['nom'] . ' » supprimé.');
        } elseif ($l) {
            demandes_flash('Des candidatures portent sur ce projet : fermez-le plutôt (case « ouvert aux candidatures »).');
        }
    }
    header('Location: /equipe/demandes/lieux.php');
    exit;
}

$flash = demandes_flash();
$lieux = demandes_lieux();
$edit = demandes_lieu((int) ($_GET['modifier'] ?? 0));
$e = fn ($s) => htmlspecialchars((string) $s);

portal_render_head('Projets de mobilité');
?>
<body>
<?php portal_render_header($user, 'demandes'); ?>
<main class="wp-main wp-docs">
  <section class="wp-docs-head">
    <div>
      <p class="wip-hero__eyebrow" style="margin:0 0 4px;">Demandes du public</p>
      <h1 class="wp-docs-head__titre">Projets de mobilité</h1>
    </div>
  </section>
  <?php demandes_onglets('lieux'); ?>
  <p class="wp-dem-texte" style="max-width:760px;">Les projets <strong>ouverts</strong> sont proposés dans le formulaire public de <a href="/candidature/?type=mobilite" target="_blank" rel="noopener">candidature mobilité</a>. Un projet « Discover EU » rend le RIB obligatoire à l’étape 2.</p>

  <div class="wp-dem-fiche">
    <div class="wp-dem-fiche__infos">
      <?php if (!$lieux): ?>
      <div class="wp-empty-search"><p style="margin:0;">Aucun projet pour le moment : ajoutez-en un pour ouvrir les candidatures mobilité.</p></div>
      <?php else: ?>
      <div class="wip-table-wrap">
        <table class="wip-table wip-table--zebra">
          <thead><tr><th>Projet</th><th>Dates</th><th>Documents du projet</th><th>Candidatures</th><th>État</th><th><span class="wip-sr-only">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($lieux as $l): $n = demandes_lieu_utilise((int) $l['id']); ?>
            <tr>
              <td><strong><?= $e($l['nom']) ?></strong><?= $l['discover_eu'] ? ' <span class="wip-badge wip-badge--info">Discover EU</span>' : '' ?><?php if ($l['description'] !== ''): ?><br><span class="wp-badges-sous"><?= $e(mb_strimwidth($l['description'], 0, 140, '…')) ?></span><?php endif; ?><?php if ($l['infopack_url'] !== ''): ?><br><a href="<?= $e($l['infopack_url']) ?>" target="_blank" rel="noopener">Info pack ↗</a><?php else: ?><br><span class="wp-badges-sous">Pas d’info pack</span><?php endif; ?></td>
              <td class="wp-dem-nowrap"><?= $e(trim(demandes_date_fr($l['date_debut']) . ($l['date_fin'] ? ' → ' . demandes_date_fr($l['date_fin']) : ''))) ?: '—' ?></td>
              <td><?php $docs = demandes_lieu_documents((int) $l['id']); ?><?= $docs ? $e(implode(', ', array_column($docs, 'nom'))) : '<span class="wp-badges-sous">—</span>' ?></td>
              <td><?= $n ? '<a href="/equipe/demandes/?g=candidatures&amp;lieu=' . (int) $l['id'] . '">' . $n . '</a>' : '0' ?></td>
              <td><span class="wip-badge wip-badge--<?= $l['actif'] ? 'succes' : 'neutre' ?>"><?= $l['actif'] ? 'Ouvert' : 'Fermé' ?></span></td>
              <td class="wp-dem-nowrap">
                <a class="wip-btn wip-btn--secondary wip-btn--sm" href="/equipe/demandes/lieux.php?modifier=<?= (int) $l['id'] ?>#form">Modifier</a>
                <a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/candidature/?type=mobilite&amp;projet=<?= (int) $l['id'] ?>" target="_blank" rel="noopener" title="Lien direct vers le formulaire, projet présélectionné">Lien</a>
                <?php if (!$n): ?>
                <form method="post" class="wp-dem-inline" data-confirmer="Supprimer ce projet ?"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="lieu" value="<?= (int) $l['id'] ?>"><button class="wp-dem-lien-btn wp-dem-danger" name="action" value="supprimer">Supprimer</button></form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <aside class="wp-dem-fiche__actions">
      <form method="post" class="wip-card wp-dem-bloc wp-dem-pile" id="form">
        <h2 class="wp-dem-bloc__titre"><?= $edit ? 'Modifier le projet' : 'Ajouter un projet' ?></h2>
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="enregistrer">
        <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="wip-field"><label class="wip-field__label" for="ln">Nom</label><input class="wip-input" id="ln" name="nom" required maxlength="150" value="<?= $e($edit['nom'] ?? '') ?>" placeholder="Ex. : Échange de jeunes — Lisbonne"></div>
        <div class="wip-field"><label class="wip-field__label" for="ld">Description (affichée aux candidat·es)</label><textarea class="wip-textarea" id="ld" name="description" rows="4"><?= $e($edit['description'] ?? '') ?></textarea></div>
        <div class="wip-field"><label class="wip-field__label" for="li">Lien de l’info pack</label><input class="wip-input" type="url" id="li" name="infopack_url" maxlength="500" value="<?= $e($edit['infopack_url'] ?? '') ?>" placeholder="https://… (Google Drive, Canva, PDF en ligne…)"><p class="wip-field__hint">Affiché sur l’accueil public, dans le formulaire de candidature, sur la page de suivi et dans l’accusé de réception. Pensez à partager le document « à toute personne disposant du lien ».</p></div>
        <div class="wp-dem-ligne">
          <div class="wip-field"><label class="wip-field__label" for="l1">Début</label><input class="wip-input" type="date" id="l1" name="date_debut" value="<?= $e($edit['date_debut'] ?? '') ?>"></div>
          <div class="wip-field"><label class="wip-field__label" for="l2">Fin</label><input class="wip-input" type="date" id="l2" name="date_fin" value="<?= $e($edit['date_fin'] ?? '') ?>"></div>
        </div>
        <label class="wip-checkbox"><input type="checkbox" name="actif" value="1" <?= !$edit || $edit['actif'] ? 'checked' : '' ?>> <span>Ouvert aux candidatures</span></label>
        <label class="wip-checkbox"><input type="checkbox" name="discover_eu" value="1" <?= !empty($edit['discover_eu']) ? 'checked' : '' ?>> <span>Projet Discover EU (RIB obligatoire)</span></label>
        <div class="wp-dem-ligne">
          <button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Enregistrer</button>
          <?php if ($edit): ?><a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/equipe/demandes/lieux.php">Annuler</a><?php endif; ?>
        </div>
      </form>
      <?php if ($edit): $docs = demandes_lieu_documents((int) $edit['id']); ?>
      <section class="wip-card wp-dem-bloc" id="docs">
        <h2 class="wp-dem-bloc__titre">Documents demandés pour ce projet</h2>
        <p class="wp-dem-texte">En plus des pièces habituelles (identité, assurance…), demandés à <strong>chaque candidature</strong> de « <?= $e($edit['nom']) ?> » à l’étape 2.</p>
        <?php if ($docs): ?>
        <ul class="wp-dem-docs">
          <?php foreach ($docs as $doc): ?>
          <li><span class="wp-dem-docs__nom"><?= $e($doc['nom']) ?><?= $doc['obligatoire'] ? '' : ' <small>(facultatif)</small>' ?><?php if ($doc['description'] !== ''): ?><br><small><?= $e($doc['description']) ?></small><?php endif; ?></span>
            <form method="post" class="wp-dem-inline" data-confirmer="Retirer ce document du projet ? Les fichiers déjà déposés pour lui seront supprimés."><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="doc" value="<?= (int) $doc['id'] ?>"><button class="wp-dem-lien-btn wp-dem-danger" name="action" value="doc_retirer">retirer</button></form></li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <form method="post" class="wp-dem-pile" action="/equipe/demandes/lieux.php">
          <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="action" value="doc_ajouter">
          <input type="hidden" name="lieu" value="<?= (int) $edit['id'] ?>">
          <div class="wip-field"><label class="wip-field__label" for="dn">Document</label><input class="wip-input" id="dn" name="doc_nom" required maxlength="150" placeholder="Ex. : certificat médical, autorisation parentale signée…"></div>
          <div class="wip-field"><label class="wip-field__label" for="dd">Précisions (affichées aux candidat·es)</label><textarea class="wip-textarea" id="dd" name="doc_description" rows="2" placeholder="Modèle à télécharger, date limite…"></textarea></div>
          <label class="wip-checkbox"><input type="checkbox" name="doc_obligatoire" value="1" checked> <span>Obligatoire</span></label>
          <label class="wip-checkbox"><input type="checkbox" name="doc_prevenir" value="1" checked> <span>Prévenir par mail les candidat·es dont le dépôt est déjà ouvert</span></label>
          <button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Ajouter le document</button>
        </form>
      </section>
      <?php endif; ?>
    </aside>
  </div>
</main>
<div id="wp-toast" class="wp-toast" role="status"<?= $flash === '' ? ' hidden' : '' ?>><?= $e($flash) ?></div>
<?php portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  if (t && !t.hidden) setTimeout(function () { t.hidden = true; }, 4000);
  document.querySelectorAll('form[data-confirmer]').forEach(function (f) {
    f.addEventListener('submit', function (ev) { if (!window.confirm(f.dataset.confirmer)) ev.preventDefault(); });
  });
})();
</script>
</body>
</html>
