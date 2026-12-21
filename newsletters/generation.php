<?php
// ============================================================
//  Newsletters — WIPS'NEWS générée par l'IA : consultation, modification manuelle, export
//  ?id=<g>               aperçu + actions (copier le HTML, télécharger, version texte)
//  ?id=<g>&modifier=1    modification de tous les textes, photos, liens, ordre (responsables)
//  ?id=<g>&etat=1        état JSON (suivi pendant la génération)
//  ?id=<g>&brut=1[&dl=1] HTML seul (plein écran / téléchargement)
// ============================================================

require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
$gid = (int) ($_GET['id'] ?? 0);
$user = nl_require_acces('/equipe/newsletters/generation.php?id=' . $gid);
$g = nl_generation($gid);
$edition = $g ? nl_edition((int) $g['edition_id']) : null;
$gerer = nl_peut_gerer($user);
$self = '/equipe/newsletters/generation.php?id=' . $gid;

if (!empty($_GET['etat'])) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['statut' => $g['statut'] ?? 'inconnue']);
    exit;
}
if (!$g || !$edition) {
    nl_flash('Cette génération n’existe pas.');
    header('Location: /equipe/newsletters/');
    exit;
}
if (!empty($_GET['brut'])) {
    session_write_close();
    if ($g['statut'] !== 'prete') {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https://fonts.googleapis.com; font-src https:; sandbox allow-popups allow-popups-to-escape-sandbox");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (!empty($_GET['dl'])) {
        header('Content-Disposition: attachment; filename="wipsnews-' . $edition['mois'] . '.html"');
    }
    echo nl_rendu_generation($g)[0];
    exit;
}

$csrf = portal_csrf_token('nl_csrf');
$modifiable = $gerer && $g['statut'] === 'prete' && $edition['statut'] !== 'envoyee';

// ── Enregistrement des modifications ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$modifiable) {
            throw new RuntimeException('Modification réservée aux responsables des newsletters (Administration), avant l’envoi.');
        }
        if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Votre session a expiré : rechargez la page et recommencez.');
        }
        if (($_POST['action'] ?? '') === 'retablir') {
            nl_db()->prepare('UPDATE generations SET contenu = contenu_ia, objet = ?, modifie_le = NULL, modifie_par = \'\' WHERE id = ?')
                ->execute([(string) (json_decode($g['contenu_ia'], true)['objet'] ?? ''), $gid]);
            nl_flash('Version de l’IA rétablie.');
        } else {
            $c = nl_enregistrer_contenu($g, nl_contenu_depuis_formulaire($_POST), $user);
            $sans = nl_articles_sans_photo($c);
            nl_flash('Modifications enregistrées.' . ($sans ? ' ⚠ Sans photo : ' . implode(', ', $sans) . '.' : ''));
        }
        header('Location: ' . $self);
        exit;
    } catch (RuntimeException $ex) {
        nl_flash('⚠ ' . $ex->getMessage());
        header('Location: ' . $self . '&modifier=1');
        exit;
    }
}

/** Formulaire → contenu (lignes « Gras : texte », « Texte | adresse », etc.). */
function nl_contenu_depuis_formulaire(array $p): array
{
    $lignes = fn ($t) => array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', (string) $t))), fn ($l) => $l !== ''));
    $points = function ($t) use ($lignes) {
        return array_map(function ($l) {
            $l = preg_replace('/^[-•*]\s*/u', '', $l);
            $i = mb_strpos($l, ' : ');
            return $i !== false ? ['gras' => mb_substr($l, 0, $i), 'texte' => mb_substr($l, $i + 3)] : ['gras' => '', 'texte' => $l];
        }, $lignes($t));
    };
    $articles = [];
    foreach ((array) ($p['articles'] ?? []) as $k => $a) {
        if (!is_array($a) || !empty($a['supprimer']) || trim((string) ($a['titre'] ?? '')) === '' && trim((string) ($a['texte'] ?? '')) === '') {
            continue;
        }
        $liens = [];
        foreach ($lignes($a['liens'] ?? '') as $l) {
            [$t, $u] = str_contains($l, '|') ? array_map('trim', explode('|', $l, 2)) : ['', $l];
            $liens[] = ['titre' => $t, 'url' => $u];
        }
        $articles[] = [
            'ordre'  => (float) ($a['ordre'] ?? 0) + (is_numeric($k) ? $k / 1000 : 0.999),
            'projet' => $a['projet'] ?? '',
            'titre'  => $a['titre'] ?? '',
            'texte'  => $a['texte'] ?? '',
            'une'    => (string) ($p['une'] ?? '') === (string) $k,
            'photos' => array_values(array_filter((array) ($a['photos'] ?? []), 'is_string')),
            'liens'  => $liens,
        ];
    }
    usort($articles, fn ($x, $y) => $x['ordre'] <=> $y['ordre']);
    $aVenir = [];
    foreach ((array) ($p['a_venir'] ?? []) as $x) {
        if (is_array($x) && empty($x['supprimer'])) {
            $aVenir[] = $x;
        }
    }
    return [
        'objet'     => $p['objet'] ?? '',
        'preheader' => $p['preheader'] ?? '',
        'edito'     => [
            'paragraphes' => preg_split('/\n\s*\n/', str_replace("\r", '', (string) ($p['edito_paragraphes'] ?? ''))),
            'points'      => $points($p['edito_points'] ?? ''),
            'conclusion'  => $p['edito_conclusion'] ?? '',
            'signature'   => $p['edito_signature'] ?? '',
        ],
        'articles'  => $articles,
        'en_bref'   => ['titre' => $p['en_bref_titre'] ?? '', 'intro' => $p['en_bref_intro'] ?? '', 'points' => $points($p['en_bref_points'] ?? '')],
        'a_venir'   => $aVenir,
    ];
}

session_write_close();
$flash = nl_flash();
$contenu = json_decode((string) $g['contenu'], true);
$photos = nl_photos_edition((int) $edition['id']);
if (is_array($contenu)) {
    $contenu = nl_normaliser_contenu($contenu, $photos, [], false);
}
$modeModif = $modifiable && !empty($_GET['modifier']) && is_array($contenu);
$sansPhoto = is_array($contenu) ? nl_articles_sans_photo($contenu) : [];
$e = fn ($s) => htmlspecialchars((string) $s);
$lignesPoints = fn (array $l) => implode("\n", array_map(fn ($p) => ($p['gras'] !== '' ? $p['gras'] . ' : ' : '') . $p['texte'], $l));

portal_render_head('WIPS’NEWS — ' . nl_mois_libelle($edition['mois']));
?>
<body>
<?php portal_render_header($user, 'newsletters'); ?>
<main class="wp-main wp-docs wp-nl<?= $modeModif ? ' wp-nl-editeur-page' : '' ?>">
  <nav class="wp-docs-fil" aria-label="Fil d’Ariane">
    <a href="/equipe/newsletters/">Newsletters</a> <span aria-hidden="true">›</span>
    <a href="/equipe/newsletters/edition.php?id=<?= (int) $edition['id'] ?>"><?= $e(nl_mois_libelle($edition['mois'])) ?></a> <span aria-hidden="true">›</span>
    <?php if ($modeModif): ?><a href="<?= $e($self) ?>">WIPS’NEWS</a> <span aria-hidden="true">›</span> <span>Modifier</span><?php else: ?><span>WIPS’NEWS générée</span><?php endif; ?>
  </nav>

  <?php if ($g['statut'] !== 'prete'): ?>
    <div class="wip-alert <?= $g['statut'] === 'en_cours' ? 'wip-alert--info' : 'wip-alert--danger' ?>">
      <div class="wip-alert__body"><p class="wip-alert__text">
        <?= $g['statut'] === 'en_cours' ? 'La génération est en cours : cette page se rechargera automatiquement.' : 'La génération a échoué : ' . $e($g['erreur']) ?>
      </p></div>
    </div>
    <?php if ($g['statut'] === 'en_cours'): ?><script>setTimeout(function () { location.reload(); }, 8000);</script><?php endif; ?>

  <?php elseif ($modeModif): ?>
  <section class="wp-nl-entete">
    <div class="wp-nl-entete__texte">
      <h1 class="wp-docs-head__titre">Modifier la WIPS’NEWS</h1>
      <p class="wp-badges-sous">Tout est modifiable : textes, titres, photos de chaque article, ordre, liens. L’aperçu se met à jour à l’enregistrement.</p>
    </div>
  </section>
  <div class="wp-nl-editeur">
    <form method="post" class="wp-nl-form wp-nl-editeur__form" id="form-contenu">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <div class="wp-nl-editeur__barre">
        <button class="wip-btn wip-btn--primary" type="submit">Enregistrer</button>
        <a class="wip-btn wip-btn--secondary" href="<?= $e($self) ?>">Annuler</a>
      </div>

      <fieldset class="wip-card wp-nl-bloc">
        <legend>Mail</legend>
        <div class="wip-field"><label class="wip-field__label" for="objet">Objet</label><input class="wip-input" id="objet" name="objet" maxlength="200" value="<?= $e($contenu['objet']) ?>"></div>
        <div class="wip-field"><label class="wip-field__label" for="preheader">Phrase d’aperçu <span class="wp-nl-facultatif">(affichée après l’objet dans la boîte de réception)</span></label><input class="wip-input" id="preheader" name="preheader" maxlength="250" value="<?= $e($contenu['preheader']) ?>"></div>
      </fieldset>

      <fieldset class="wip-card wp-nl-bloc">
        <legend>Édito</legend>
        <div class="wip-field"><label class="wip-field__label" for="ed-p">Texte <span class="wp-nl-facultatif">(une ligne vide entre deux paragraphes)</span></label>
          <textarea class="wip-textarea" id="ed-p" name="edito_paragraphes" rows="7"><?= $e(implode("\n\n", $contenu['edito']['paragraphes'])) ?></textarea></div>
        <div class="wip-field"><label class="wip-field__label" for="ed-pts">Points forts <span class="wp-nl-facultatif">(un par ligne : « En gras : suite »)</span></label>
          <textarea class="wip-textarea" id="ed-pts" name="edito_points" rows="3"><?= $e($lignesPoints($contenu['edito']['points'])) ?></textarea></div>
        <div class="wp-form-row">
          <div class="wip-field"><label class="wip-field__label" for="ed-c">Conclusion</label><textarea class="wip-textarea" id="ed-c" name="edito_conclusion" rows="2"><?= $e($contenu['edito']['conclusion']) ?></textarea></div>
          <div class="wip-field"><label class="wip-field__label" for="ed-s">Signature</label><input class="wip-input" id="ed-s" name="edito_signature" maxlength="120" value="<?= $e($contenu['edito']['signature']) ?>"></div>
        </div>
      </fieldset>

      <?php
      $articlesForm = $contenu['articles'];
      $articlesForm[] = ['projet' => '', 'titre' => '', 'texte' => '', 'une' => false, 'photos' => [], 'liens' => [], 'nouveau' => true];
      foreach ($articlesForm as $k => $a): $nouveau = !empty($a['nouveau']);
      ?>
      <fieldset class="wip-card wp-nl-bloc wp-nl-bloc--article<?= $nouveau ? ' wp-nl-bloc--nouveau' : '' ?><?= !$nouveau && !$a['photos'] ? ' wp-nl-bloc--alerte' : '' ?>" id="art-<?= $k ?>">
        <legend><?= $nouveau ? '+ Ajouter un article' : 'Article ' . ($k + 1) . ($a['une'] ? ' — à la une' : '') ?></legend>
        <?php if (!$nouveau && !$a['photos']): ?><p class="wp-badges-danger wp-nl-bloc__alerte">Photo obligatoire : choisissez au moins une photo ci-dessous.</p><?php endif; ?>
        <div class="wp-nl-bloc__ligne">
          <div class="wip-field wp-nl-bloc__titre"><label class="wip-field__label" for="a-t-<?= $k ?>">Titre <span class="wp-nl-facultatif">(mis en majuscules)</span></label><input class="wip-input" id="a-t-<?= $k ?>" name="articles[<?= $k ?>][titre]" maxlength="200" value="<?= $e($a['titre']) ?>"></div>
          <div class="wip-field wp-nl-bloc__ordre"><label class="wip-field__label" for="a-o-<?= $k ?>">Ordre</label><input class="wip-input" type="number" id="a-o-<?= $k ?>" name="articles[<?= $k ?>][ordre]" value="<?= $k + 1 ?>" min="0" step="1"></div>
        </div>
        <div class="wip-field"><label class="wip-field__label" for="a-x-<?= $k ?>">Texte <span class="wp-nl-facultatif">(**gras** possible ; ligne vide = nouveau paragraphe)</span></label>
          <textarea class="wip-textarea" id="a-x-<?= $k ?>" name="articles[<?= $k ?>][texte]" rows="<?= $nouveau ? 3 : 6 ?>" data-compteur><?= $e($a['texte']) ?></textarea>
          <p class="wip-field__hint" data-compteur-pour="a-x-<?= $k ?>"></p></div>
        <div class="wip-field">
          <span class="wip-field__label">Photos <span class="wp-nl-facultatif">(1 à <?= NL_PHOTOS_PAR_ARTICLE ?> ; 1 photo = à côté du texte, 2 à 4 = grille ; la première est la principale)</span></span>
          <div class="wp-nl-choix-photos">
            <?php
            $ordre = array_merge($a['photos'], array_diff(array_keys($photos), $a['photos']));
            foreach ($ordre as $f): $p = $photos[$f]; $coche = in_array($f, $a['photos'], true);
            ?>
            <label class="wp-nl-choix-photo<?= $coche ? ' is-coche' : '' ?><?= !$coche && mb_strtolower($p['projet']) !== mb_strtolower($a['projet']) ? ' is-autre' : '' ?>" title="<?= $e($p['projet'] . ($p['legende'] !== '' ? ' — ' . $p['legende'] : '')) ?>">
              <input type="checkbox" name="articles[<?= $k ?>][photos][]" value="<?= $e($f) ?>" <?= $coche ? 'checked' : '' ?>>
              <img src="<?= $e(nl_url_photo($f)) ?>" alt="<?= $e($p['legende']) ?>" loading="lazy">
              <span><?= $e($p['projet']) ?></span>
            </label>
            <?php endforeach; ?>
            <?php if (!$photos): ?><p class="wp-badges-sous">Aucune photo dans l’édition.</p><?php endif; ?>
          </div>
        </div>
        <div class="wp-form-row">
          <div class="wip-field"><label class="wip-field__label" for="a-l-<?= $k ?>">Liens <span class="wp-nl-facultatif">(un par ligne : « Texte | https://… »)</span></label>
            <textarea class="wip-textarea" id="a-l-<?= $k ?>" name="articles[<?= $k ?>][liens]" rows="2"><?= $e(implode("\n", array_map(fn ($l) => ($l['titre'] !== '' ? $l['titre'] . ' | ' : '') . $l['url'], $a['liens']))) ?></textarea></div>
          <div class="wip-field"><label class="wip-field__label" for="a-p-<?= $k ?>">Projet <span class="wp-nl-facultatif">(rubrique de l’article à la une)</span></label><input class="wip-input" id="a-p-<?= $k ?>" name="articles[<?= $k ?>][projet]" maxlength="120" value="<?= $e($a['projet']) ?>" list="noms-projets-ed"></div>
        </div>
        <div class="wp-nl-bloc__options">
          <label class="wip-checkbox"><input type="radio" name="une" value="<?= $k ?>" <?= $a['une'] ? 'checked' : '' ?>> À la une</label>
          <?php if (!$nouveau): ?><label class="wip-checkbox wp-badges-danger"><input type="checkbox" name="articles[<?= $k ?>][supprimer]" value="1"> Retirer cet article</label><?php endif; ?>
        </div>
      </fieldset>
      <?php endforeach; ?>
      <datalist id="noms-projets-ed"><?php foreach (array_unique(array_column($photos, 'projet')) as $n): ?><option value="<?= $e($n) ?>"><?php endforeach; ?></datalist>

      <fieldset class="wip-card wp-nl-bloc">
        <legend>En bref</legend>
        <div class="wp-form-row">
          <div class="wip-field"><label class="wip-field__label" for="eb-t">Titre</label><input class="wip-input" id="eb-t" name="en_bref_titre" maxlength="200" value="<?= $e($contenu['en_bref']['titre'] ?? '') ?>"></div>
          <div class="wip-field"><label class="wip-field__label" for="eb-i">Introduction</label><input class="wip-input" id="eb-i" name="en_bref_intro" maxlength="1000" value="<?= $e($contenu['en_bref']['intro'] ?? '') ?>"></div>
        </div>
        <div class="wip-field"><label class="wip-field__label" for="eb-p">Brèves <span class="wp-nl-facultatif">(une par ligne : « En gras : suite » ; vide = pas de rubrique)</span></label>
          <textarea class="wip-textarea" id="eb-p" name="en_bref_points" rows="4"><?= $e($lignesPoints($contenu['en_bref']['points'] ?? [])) ?></textarea></div>
      </fieldset>

      <fieldset class="wip-card wp-nl-bloc">
        <legend>À venir</legend>
        <?php foreach (array_merge($contenu['a_venir'], [['date' => '', 'titre' => '', 'texte' => '', 'lieu' => ''], ['date' => '', 'titre' => '', 'texte' => '', 'lieu' => '']]) as $i => $x): ?>
        <div class="wp-nl-venir">
          <input class="wip-input" name="a_venir[<?= $i ?>][date]" maxlength="80" placeholder="Date (ex. : 10 décembre)" value="<?= $e($x['date']) ?>" aria-label="Date">
          <input class="wip-input" name="a_venir[<?= $i ?>][titre]" maxlength="200" placeholder="Titre" value="<?= $e($x['titre']) ?>" aria-label="Titre">
          <input class="wip-input" name="a_venir[<?= $i ?>][lieu]" maxlength="200" placeholder="Lieu" value="<?= $e($x['lieu']) ?>" aria-label="Lieu">
          <textarea class="wip-textarea" name="a_venir[<?= $i ?>][texte]" rows="2" placeholder="Description" aria-label="Description"><?= $e($x['texte']) ?></textarea>
          <?php if ($x['titre'] !== ''): ?><label class="wip-checkbox wp-badges-danger"><input type="checkbox" name="a_venir[<?= $i ?>][supprimer]" value="1"> Retirer</label><?php endif; ?>
        </div>
        <?php endforeach; ?>
      </fieldset>

      <div class="wp-nl-editeur__barre wp-nl-editeur__barre--bas">
        <button class="wip-btn wip-btn--primary" type="submit">Enregistrer</button>
        <a class="wip-btn wip-btn--secondary" href="<?= $e($self) ?>">Annuler</a>
      </div>
    </form>
    <aside class="wp-nl-editeur__apercu" aria-label="Aperçu (dernier enregistrement)">
      <p class="wp-badges-sous">Aperçu du dernier enregistrement</p>
      <iframe class="wp-nl-gen-cadre" title="Aperçu de la WIPS’NEWS" sandbox="allow-popups allow-popups-to-escape-sandbox" src="<?= $e($self) ?>&amp;brut=1"></iframe>
    </aside>
  </div>

  <?php else: ?>
  <section class="wp-nl-entete">
    <div class="wp-nl-entete__texte">
      <h1 class="wp-docs-head__titre">WIPS’NEWS — <?= $e(nl_mois_libelle($edition['mois'])) ?></h1>
      <p class="wp-nl-entete__meta">
        <?php if ($g['modifie_le']): ?>
        <span class="wip-badge wip-badge--succes">Relue et modifiée</span>
        <span>par <?= $e($g['modifie_par']) ?> le <?= $e(nl_date_fr($g['modifie_le'], true)) ?></span>
        <?php else: ?>
        <span class="wip-badge wip-badge--avertissement">Proposition de l’IA à relire</span>
        <span>Générée le <?= $e(nl_date_fr($g['termine_le'] ?: $g['demande_le'], true)) ?></span>
        <?php endif; ?>
      </p>
    </div>
    <div class="wp-nl-entete__actions">
      <?php if ($modifiable): ?><a class="wip-btn wip-btn--primary wip-btn--sm" href="<?= $e($self) ?>&amp;modifier=1">Modifier le texte et les photos</a><?php endif; ?>
      <button type="button" class="wip-btn wip-btn--primary wip-btn--sm" id="copier-gmail" title="Copie la newsletter mise en forme : collez-la directement dans un nouveau message Gmail (Ctrl+V)">Copier pour Gmail</button>
      <button type="button" class="wip-btn wip-btn--secondary wip-btn--sm" id="copier-html" title="Code source, pour un outil d’envoi qui accepte un bloc HTML">Copier le HTML</button>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="<?= $e($self) ?>&amp;brut=1&amp;dl=1">Télécharger (.html)</a>
      <a class="wip-btn wip-btn--secondary wip-btn--sm" href="<?= $e($self) ?>&amp;brut=1" target="_blank" rel="noopener">Plein écran</a>
    </div>
  </section>

  <?php if ($sansPhoto): ?>
  <div class="wip-alert wip-alert--avertissement" style="margin-bottom:16px;"><div class="wip-alert__body"><p class="wip-alert__text">
    Article(s) sans photo : <?= $e(implode(', ', $sansPhoto)) ?>. <?php if ($modifiable): ?><a href="<?= $e($self) ?>&amp;modifier=1">Choisir une photo</a><?php endif; ?>
  </p></div></div>
  <?php endif; ?>

  <div class="wp-nl-gen-objet wip-card">
    <span class="wp-badges-sous">Objet du mail</span>
    <strong id="objet"><?= $e($contenu['objet'] ?? $g['objet']) ?></strong>
    <button type="button" class="wp-nl-lien-btn" data-copier="objet">Copier</button>
  </div>

  <iframe class="wp-nl-gen-cadre" title="Aperçu de la WIPS’NEWS" sandbox="allow-popups allow-popups-to-escape-sandbox" src="<?= $e($self) ?>&amp;brut=1"></iframe>

  <details class="wip-card wp-nl-reglages">
    <summary>Version texte (sans mise en forme)</summary>
    <pre class="wp-nl-gen-texte" id="texte"><?= $e(nl_rendu_generation($g)[1]) ?></pre>
    <button type="button" class="wp-nl-lien-btn" data-copier="texte">Copier le texte</button>
  </details>

  <?php if ($modifiable && $g['modifie_le']): ?>
  <form method="post" class="wp-nl-retablir" data-confirmer="Annuler toutes les modifications manuelles et revenir au texte de l’IA ?">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="retablir">
    <button class="wp-nl-lien-btn wp-badges-danger" type="submit">Revenir à la version de l’IA</button>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</main>
<?php nl_toast($flash); portal_render_footer(); ?>
<script>
(function () {
  var t = document.getElementById('wp-toast');
  function dire(m) { t.textContent = m; t.hidden = false; setTimeout(function () { t.hidden = true; }, 3000); }
  var b = document.getElementById('copier-html');
  if (b) b.addEventListener('click', function () {
    fetch('<?= $self ?>&brut=1', { credentials: 'same-origin' }).then(function (r) { return r.text(); })
      .then(function (h) { return navigator.clipboard.writeText(h); }).then(function () { dire('HTML copié : collez-le dans votre outil d’envoi (bloc « HTML »).'); });
  });
  // Copier pour Gmail : contenu mis en forme (text/html) + version texte, collable tel quel dans un message
  var gm = document.getElementById('copier-gmail');
  if (gm) gm.addEventListener('click', function () {
    fetch('<?= $self ?>&brut=1', { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (h) {
      var doc = new DOMParser().parseFromString(h, 'text/html');
      doc.querySelectorAll('[data-preheader]').forEach(function (x) { x.remove(); });   // texte d'aperçu masqué : Gmail l'afficherait
      var html = '<div style="background:' + (doc.body.style.background || '#f2f4f3') + ';padding:16px 0;">' + doc.body.innerHTML + '</div>';
      var texte = (document.getElementById('texte') || {}).textContent || '';
      if (window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
        return navigator.clipboard.write([new ClipboardItem({
          'text/html': new Blob([html], { type: 'text/html' }),
          'text/plain': new Blob([texte], { type: 'text/plain' })
        })]);
      }
      // Navigateurs sans ClipboardItem : sélection d'une copie rendue puis copie
      var d = document.createElement('div');
      d.contentEditable = 'true'; d.style.cssText = 'position:fixed;left:-9999px;top:0;';
      d.innerHTML = html; document.body.appendChild(d);
      var r = document.createRange(); r.selectNodeContents(d);
      var sel = getSelection(); sel.removeAllRanges(); sel.addRange(r);
      var ok = document.execCommand('copy'); sel.removeAllRanges(); d.remove();
      if (!ok) throw new Error('copie refusée');
    }).then(function () {
      dire('Newsletter copiée : dans Gmail, ouvrez « Nouveau message » et collez (Ctrl+V). Pensez à copier l’objet.');
    }).catch(function () { dire('Copie impossible dans ce navigateur : utilisez « Plein écran », Ctrl+A puis Ctrl+C.'); });
  });
  document.querySelectorAll('[data-copier]').forEach(function (x) {
    x.addEventListener('click', function () { navigator.clipboard.writeText(document.getElementById(x.dataset.copier).textContent).then(function () { dire('Copié.'); }); });
  });
  document.querySelectorAll('form[data-confirmer]').forEach(function (f) { f.addEventListener('submit', function (ev) { if (!confirm(f.dataset.confirmer)) ev.preventDefault(); }); });
  // Éditeur : photos cochées en surbrillance, 4 au plus ; compteur de mots
  document.querySelectorAll('.wp-nl-choix-photos').forEach(function (box) {
    box.addEventListener('change', function (ev) {
      var l = ev.target.closest('.wp-nl-choix-photo'); if (!l) return;
      if (ev.target.checked && box.querySelectorAll('input:checked').length > <?= NL_PHOTOS_PAR_ARTICLE ?>) { ev.target.checked = false; dire('<?= NL_PHOTOS_PAR_ARTICLE ?> photos au plus par article.'); }
      l.classList.toggle('is-coche', ev.target.checked);
    });
  });
  document.querySelectorAll('[data-compteur]').forEach(function (ta) {
    var out = document.querySelector('[data-compteur-pour="' + ta.id + '"]');
    function maj() { var n = (ta.value.trim().match(/\S+/g) || []).length; out.textContent = n ? n + ' mots' + (n > 140 ? ' — un peu long pour une newsletter' : '') : ''; }
    ta.addEventListener('input', maj); maj();
  });
  var f = document.getElementById('form-contenu'), modifie = false;
  if (f) {
    f.addEventListener('input', function () { modifie = true; });
    f.addEventListener('submit', function () { modifie = false; });
    window.addEventListener('beforeunload', function (ev) { if (modifie) { ev.preventDefault(); ev.returnValue = ''; } });
  }
})();
</script>
</body>
</html>
