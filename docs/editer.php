<?php
// ============================================================
//  Base documentaire — création / modification / suppression
//  Réservé aux rédacteurs (DOCS_EDITEURS_ROLES, par défaut groupe:administration) et aux admins.
//  Éditeur : Toast UI Editor (mode visuel par défaut, enregistre en Markdown).
// ============================================================

require_once dirname(__DIR__) . '/lib/docs.php';

portal_start_session();
$slug = (string) ($_GET['d'] ?? $_POST['d'] ?? '');
$user = portal_require_auth('/equipe/docs/editer.php' . ($slug !== '' ? '?d=' . rawurlencode($slug) : ''));

if (!docs_peut_editer($user)) {
    http_response_code(403);
    portal_render_head('Accès refusé');
    echo '<body>';
    portal_render_header($user, 'docs');
    echo '<main class="wp-main"><div class="wip-card" style="max-width:640px;margin:40px auto;">';
    echo '<h1 class="wip-card__title">Accès refusé</h1>';
    echo '<p class="wip-card__excerpt">Seule l’équipe Administration peut créer ou modifier des ressources.</p>';
    echo '<p><a class="wip-btn wip-btn--primary" href="/equipe/docs/">Retour aux documents</a></p></div></main>';
    portal_render_footer();
    echo '</body></html>';
    exit;
}

$csrf   = portal_csrf_token('docs_csrf');
$erreur = '';
$doc    = null;
if ($slug !== '') {
    $doc = docs_lire($slug);
    if ($doc === null) {
        header('Location: /equipe/docs/');
        exit;
    }
}

$valeurs = [
    'titre'    => $doc['titre'] ?? '',
    'rubrique' => $doc['rubrique'] ?? '',
    'acces'    => $doc['acces'] ?? 'equipe',
    'contenu'  => $doc['contenu'] ?? '',
    'version'  => $doc['modifie'] ?? '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $erreur = 'Votre session a expiré. Copiez votre texte, rechargez la page et recommencez.';
    } elseif (($_POST['action'] ?? '') === 'supprimer' && $doc !== null) {
        docs_supprimer($doc['slug']);
        $_SESSION['flash_docs'] = '« ' . $doc['titre'] . ' » a été supprimée.';
        header('Location: /equipe/docs/');
        exit;
    } else {
        $valeurs = [
            'titre'    => (string) ($_POST['titre'] ?? ''),
            'rubrique' => (string) ($_POST['rubrique'] ?? ''),
            'acces'    => (string) ($_POST['acces'] ?? 'equipe'),
            'contenu'  => (string) ($_POST['contenu'] ?? ''),
            'version'  => (string) ($_POST['version'] ?? ''),
        ];
        try {
            $nouveau = docs_enregistrer($doc['slug'] ?? null, $valeurs, $user, $valeurs['version']);
            $_SESSION['flash_docs'] = $doc ? 'Modifications enregistrées.' : 'Ressource créée.';
            header('Location: ' . docs_url($nouveau));
            exit;
        } catch (Throwable $e) {
            $erreur = $e->getMessage();
        }
    }
}

$rubriques = docs_rubriques(docs_lister($user));
portal_render_head($doc ? 'Modifier « ' . $doc['titre'] . ' »' : 'Nouvelle ressource',
    '<link rel="stylesheet" href="/assets/vendor/toastui/toastui-editor.min.css">');
?>
<body>
<?php portal_render_header($user, 'docs'); ?>
<main class="wp-main wp-docs">
  <nav class="wp-docs-fil" aria-label="Fil d’Ariane">
    <a href="/equipe/docs/">Documents</a>
    <span aria-hidden="true">›</span>
    <?php if ($doc): ?>
      <a href="<?= htmlspecialchars(docs_url($doc['slug'])) ?>"><?= htmlspecialchars($doc['titre']) ?></a>
      <span aria-hidden="true">›</span> <span>Modifier</span>
    <?php else: ?>
      <span>Nouvelle ressource</span>
    <?php endif; ?>
  </nav>

  <?php if ($erreur !== ''): ?>
  <div class="wip-alert wip-alert--danger" role="alert" style="margin-bottom:16px;">
    <div class="wip-alert__body"><p class="wip-alert__text"><?= htmlspecialchars($erreur) ?></p></div>
  </div>
  <?php endif; ?>

  <form id="doc-form" method="post" class="wip-card wp-doc-form">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="version" value="<?= htmlspecialchars($valeurs['version']) ?>">
    <?php if ($doc): ?><input type="hidden" name="d" value="<?= htmlspecialchars($doc['slug']) ?>"><?php endif; ?>
    <textarea name="contenu" id="contenu" hidden><?= htmlspecialchars($valeurs['contenu']) ?></textarea>

    <div class="wp-doc-form__champs">
      <div class="wip-field wp-doc-form__titre">
        <label class="wip-field__label" for="titre">Titre</label>
        <input class="wip-input" id="titre" name="titre" required maxlength="150" value="<?= htmlspecialchars($valeurs['titre']) ?>" placeholder="Ex. : Procédure d’accueil des volontaires">
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="rubrique">Rubrique</label>
        <input class="wip-input" id="rubrique" name="rubrique" list="rubriques" maxlength="60" value="<?= htmlspecialchars($valeurs['rubrique']) ?>" placeholder="Ex. : Ressources humaines">
        <datalist id="rubriques">
          <?php foreach ($rubriques as $r): ?><option value="<?= htmlspecialchars($r) ?>"><?php endforeach; ?>
        </datalist>
      </div>
      <div class="wip-field">
        <label class="wip-field__label" for="acces">Visible par</label>
        <select class="wip-select" id="acces" name="acces">
          <?php foreach (DOCS_ACCES as $k => $label): ?>
          <option value="<?= $k ?>"<?= $valeurs['acces'] === $k ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div id="editeur" class="wp-doc-editeur" aria-label="Contenu de la ressource"></div>
    <p class="wp-doc-form__aide">
      Mise en forme avec la barre d’outils, ou en Markdown (<code>## titre</code>, <code>**gras**</code>, <code>- liste</code>) : l’onglet « Markdown » est en bas à droite.
      Les images se collent ou se glissent directement dans le texte. <kbd>Ctrl</kbd>+<kbd>S</kbd> enregistre.
    </p>

    <div class="wp-doc-form__boutons">
      <button type="submit" class="wip-btn wip-btn--primary"><?= $doc ? 'Enregistrer les modifications' : 'Publier la ressource' ?></button>
      <a class="wip-btn wip-btn--secondary" href="<?= $doc ? htmlspecialchars(docs_url($doc['slug'])) : '/equipe/docs/' ?>">Annuler</a>
      <?php if ($doc): ?>
      <span class="wp-doc-form__info"><?= docs_nb_versions($doc['slug']) ?> version(s) précédente(s) conservée(s)</span>
      <?php endif; ?>
    </div>
  </form>

  <?php if ($doc): ?>
  <form method="post" id="form-suppr" class="wp-doc-suppr">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
    <input type="hidden" name="d" value="<?= htmlspecialchars($doc['slug']) ?>">
    <input type="hidden" name="action" value="supprimer">
    <button type="submit" class="wip-btn wip-btn--tertiary wip-btn--sm wp-doc-suppr__btn">Supprimer cette ressource</button>
  </form>
  <?php endif; ?>
</main>
<div id="wp-toast" class="wp-toast" role="status" hidden></div>
<?php portal_render_footer(); ?>
<script src="/assets/vendor/toastui/toastui-editor-all.min.js"></script>
<script src="/assets/vendor/toastui/fr-fr.min.js"></script>
<script>
(function () {
  var CSRF = <?= json_encode($csrf) ?>;
  var form = document.getElementById('doc-form');
  var champ = document.getElementById('contenu');
  var toast = document.getElementById('wp-toast');
  var modifie = false;
  var envoi = false;

  function notifier(msg) {
    toast.textContent = msg; toast.hidden = false;
    clearTimeout(toast._t); toast._t = setTimeout(function () { toast.hidden = true; }, 4000);
  }

  var editor = new toastui.Editor({
    el: document.getElementById('editeur'),
    height: '560px',
    initialEditType: 'wysiwyg',          // éditeur visuel par défaut, Markdown à un clic
    previewStyle: window.innerWidth > 900 ? 'vertical' : 'tab',
    initialValue: champ.value,
    language: 'fr-FR',
    usageStatistics: false,              // pas de statistiques envoyées à l'éditeur du logiciel
    placeholder: 'Rédigez votre ressource ici…',
    toolbarItems: [
      ['heading', 'bold', 'italic', 'strike'],
      ['hr', 'quote'],
      ['ul', 'ol', 'task', 'indent', 'outdent'],
      ['table', 'image', 'link'],
      ['code', 'codeblock']
    ],
    hooks: {
      // Images collées, glissées ou choisies : envoyées au serveur (jamais en base64 dans le texte)
      addImageBlobHook: function (blob, callback) {
        var fd = new FormData();
        fd.append('image', blob, blob.name || 'image.png');
        notifier('Envoi de l’image…');
        fetch('/docs/media.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': CSRF } })
          .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'Envoi refusé'); return j; }); })
          .then(function (j) { callback(j.url, (blob.name || 'image').replace(/\.[a-z]+$/i, '')); notifier('Image ajoutée.'); })
          .catch(function (e) { notifier(e.message); });
        return false;
      }
    }
  });

  editor.on('change', function () { modifie = true; });
  form.addEventListener('input', function () { modifie = true; });

  form.addEventListener('submit', function () {
    champ.value = editor.getMarkdown();
    envoi = true;
  });

  window.addEventListener('beforeunload', function (e) {
    if (modifie && !envoi) { e.preventDefault(); e.returnValue = ''; }
  });

  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
      e.preventDefault();
      if (form.reportValidity()) { form.requestSubmit(); }
    }
  });

  var suppr = document.getElementById('form-suppr');
  if (suppr) {
    suppr.addEventListener('submit', function (e) {
      if (!confirm('Supprimer définitivement cette ressource pour toute l’équipe ?')) { e.preventDefault(); return; }
      envoi = true;
    });
  }
})();
</script>
</body>
</html>
