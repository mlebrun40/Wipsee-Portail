<?php
// ============================================================
//  Portail interne — Maison de l'Europe des Landes Wipsee (v2.1.0)
//  SSO Keycloak (wipsee-interne) + Google Workspace + Recherche centrale & IA
// ============================================================

require_once __DIR__ . '/lib/portal.php';
require_once __DIR__ . '/sso/oidc.php';

portal_start_session();

// ── Déconnexion propre (locale + Keycloak end_session_endpoint) ──
if (isset($_GET['logout'])) {
    $idToken = $_SESSION['user']['id_token'] ?? null;
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: ' . oidc_logout_url($idToken));
    exit;
}

$user       = portal_user();
$isLoggedIn = $user !== null;

if ($isLoggedIn) {
    $links           = portal_links_visibles($user);
    $linksByCategory = [];
    foreach ($links as $l) {
        $cat = $l['categorie'] ?: 'Applications';
        $linksByCategory[$cat][] = $l;
    }
    $categories = array_keys($linksByCategory);
    $isAdmin    = portal_is_admin($user);
    $userAi     = portal_user_ai($user);

    // Recherche unifiée (documents internes + Google Drive) — voir /api/search.php
    $searchCfg = [
        'drive'   => (bool) GDRIVE_ENABLED,
        'interne' => DOCS_INTERNES_MODE !== 'off',
        'flash'   => (string) ($_SESSION['flash_drive'] ?? ''),
    ];
    unset($_SESSION['flash_drive']);
    if (($_GET['drive'] ?? '') === 'indisponible') {
        $searchCfg['flash'] = 'indisponible';
    }
    $docIcons = [
        'drive'  => portal_icon('drive', 18),
        'folder' => portal_icon('folder', 18),
        'doc'    => portal_icon('doc', 18),
        'book'   => portal_icon('book', 18),
    ];
    $searchDocs = $searchCfg['drive'] || $searchCfg['interne'];

    // Invitation à synchroniser Google Drive (posée à la connexion par sso/callback.php, affichée une fois)
    $driveInvite = GDRIVE_ENABLED && !empty($_SESSION['drive_invite']);
    unset($_SESSION['drive_invite']);
    $driveInviteCsrf = $driveInvite ? portal_csrf_token('drive_invite_csrf') : '';

    // Payload léger pour l'auto-suggestion JS
    $suggestData = array_map(function ($l) {
        return [
            'label'       => $l['label'],
            'url'         => $l['url'],
            'categorie'   => $l['categorie'],
            'description' => $l['description'] ?? '',
            'badge'       => $l['badge'] ?? '',
            'color'       => portal_color_var($l['color'] ?? 'bleu'),
            'icon'        => portal_icon($l['icon'] ?? 'globe', 18),
            'new_tab'     => !isset($l['new_tab']) || (bool) $l['new_tab'],
            'host'        => parse_url($l['url'], PHP_URL_HOST) ?: '',
        ];
    }, $links);
}

portal_render_head($isLoggedIn ? 'Applications' : 'Connexion');
?>
<body>
<?php if ($isLoggedIn): ?>

<?php portal_render_header($user, 'home'); ?>

<main class="wp-main">
  <!-- Bandeau d'accueil (.wip-hero du Wipsee Design System) -->
  <section class="wip-hero wp-hero">
    <div class="wip-hero__blob" style="background:var(--rose-corail);top:-90px;right:-60px;"></div>
    <div class="wip-hero__blob" style="background:var(--jaune-ocre);width:170px;height:170px;bottom:-60px;right:140px;opacity:.32;"></div>

    <div class="wp-hero__row">
      <div class="wip-hero__content" style="max-width:650px;">
        <p class="wip-hero__eyebrow">Portail interne · Maison de l’Europe des Landes</p>
        <h1 class="wip-hero__title"><?= htmlspecialchars(portal_greeting()) ?>, <?= htmlspecialchars($user['firstname']) ?> !</h1>
        <p class="wip-hero__subtitle" style="margin-bottom:0;">
          Accédez en un clic à votre espace Google Workspace, à vos Drives partagés et à tous les outils internes de Wipsee.
        </p>

        <!-- Raccourcis directs Google Workspace -->
        <div class="wp-gws-bar" aria-label="Raccourcis Google Workspace">
          <a class="wp-gws-pill" href="https://drive.google.com/drive/my-drive" target="_blank" rel="noopener noreferrer">
            <?= portal_icon('drive', 15) ?> Mon Drive
          </a>
          <a class="wp-gws-pill" href="https://drive.google.com/drive/shared-drives" target="_blank" rel="noopener noreferrer">
            <?= portal_icon('folder', 15) ?> Drives partagés
          </a>
          <a class="wp-gws-pill" href="https://mail.google.com/" target="_blank" rel="noopener noreferrer">
            <?= portal_icon('mail', 15) ?> Gmail
          </a>
          <a class="wp-gws-pill" href="https://calendar.google.com/" target="_blank" rel="noopener noreferrer">
            <?= portal_icon('calendar', 15) ?> Agenda
          </a>
          <a class="wp-gws-pill" href="https://meet.google.com/" target="_blank" rel="noopener noreferrer">
            <?= portal_icon('video', 15) ?> Meet
          </a>
        </div>

        <div class="wp-hero__meta">
          <span class="wip-badge wip-badge--succes"><span class="wip-badge__dot"></span><?= htmlspecialchars($user['email']) ?></span>
          <?php if (!empty($user['google_org_unit']) && $user['google_org_unit'] !== '/'): ?>
          <span class="wip-badge wip-badge--info"><span class="wip-badge__dot"></span><?= htmlspecialchars(ltrim($user['google_org_unit'], '/')) ?></span>
          <?php endif; ?>
          <span class="wip-badge wip-badge--neutre"><span class="wip-badge__dot"></span><?= htmlspecialchars(portal_date_fr()) ?></span>
        </div>
      </div>

      <!-- Actions rapides à droite : Étoile IA préférée + Admin -->
      <div style="display:flex;flex-direction:column;gap:10px;align-items:flex-end;">
        <a href="<?= htmlspecialchars($userAi['url']) ?>" target="_blank" rel="noopener noreferrer" class="wp-ai-hero-fab" title="Lancer votre IA préférée : <?= htmlspecialchars($userAi['name']) ?>">
          <span class="wp-ai-hero-fab__star"><?= portal_icon('star', 18) ?></span>
          <span>
            <span style="display:block;font-size:11px;font-weight:600;color:var(--ink-muted);line-height:1.1;">Mon IA préférée</span>
            <span>Lancer <?= htmlspecialchars($userAi['name']) ?></span>
          </span>
        </a>
        <?php if ($isAdmin): ?>
        <a href="/equipe/admin/links.php#ajouter" class="wip-btn wip-btn--primary wip-btn--sm">+ Ajouter une application</a>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- Barre de recherche centrale avec auto-suggestion + boutons Google / IA préférée -->
  <section class="wp-search-center" aria-label="Recherche centrale">
    <div class="wp-search-bar">
      <span class="wp-search-bar__icon"><?= portal_icon('search', 19) ?></span>
      <label class="wip-sr-only" for="app-search">Rechercher une application, sur Google ou avec votre IA préférée</label>
      <input
        id="app-search"
        type="search"
        class="wp-search-bar__input"
        placeholder="Rechercher une application<?= $searchDocs ? ', un document' : '' ?>, poser une question à <?= htmlspecialchars($userAi['name']) ?> ou chercher sur Google…"
        autocomplete="off"
        role="combobox"
        aria-expanded="false"
        aria-controls="suggest-box"
        aria-autocomplete="list"
      >
      <button type="button" id="search-clear" class="wp-search-bar__clear" aria-label="Effacer la recherche" hidden>✕</button>

      <!-- Auto-suggestions déroulantes -->
      <div id="suggest-box" class="wp-suggest-box" hidden>
        <ul id="suggest-list" class="wp-suggest-list" role="listbox"></ul>
        <div id="suggest-empty" class="wp-suggest-empty" hidden>
          Aucune application interne ne correspond<?= $searchDocs ? '.' : ' — lancez votre recherche sur le web ou avec ' . htmlspecialchars($userAi['name']) . ' :' ?>
        </div>
        <!-- Résultats documents (base interne + Google Drive), remplis par /api/search -->
        <div id="doc-results" class="wp-doc-results" aria-live="polite" hidden></div>
        <div class="wp-suggest-foot">
          <button type="button" class="wip-btn wip-btn--secondary wip-btn--sm" data-ext-search="google">
            <?= portal_icon('search', 14) ?> Rechercher avec Google
          </button>
          <button type="button" class="wip-btn wip-btn--primary wip-btn--sm" data-ext-search="ai">
            <?= portal_icon('star', 14) ?> Rechercher avec <?= htmlspecialchars($userAi['name']) ?>
          </button>
        </div>
      </div>
    </div>

    <!-- Deux boutons directs sous la barre quand rien n'est encore tapé (ou en accès permanent) -->
    <div class="wp-search-actions" id="search-default-actions">
      <button type="button" class="wip-btn wip-btn--secondary" data-ext-search="google">
        <?= portal_icon('search', 15) ?> Rechercher avec Google
      </button>
      <button type="button" class="wip-btn wip-btn--primary" data-ext-search="ai">
        <?= portal_icon('star', 15) ?> Rechercher avec <?= htmlspecialchars($userAi['name']) ?>
      </button>
      <a href="/equipe/profile/#ia-preferee" class="wp-search-actions__change">Changer d’IA préférée</a>
    </div>
  </section>

  <!-- Filtres par catégorie -->
  <div class="wp-toolbar" style="justify-content:center;margin-top:0;">
    <div class="wp-filters" role="group" aria-label="Filtrer par catégorie">
      <button type="button" class="wp-filter-btn is-active" data-filter="all">Toutes (<?= count($links) ?>)</button>
      <?php foreach ($categories as $cat): ?>
      <button type="button" class="wp-filter-btn" data-filter="<?= htmlspecialchars($cat) ?>">
        <?= htmlspecialchars($cat) ?> (<?= count($linksByCategory[$cat]) ?>)
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Grille d'applications par catégorie -->
  <?php foreach ($linksByCategory as $category => $catLinks):
      $firstColor = portal_color_var($catLinks[0]['color'] ?? 'bleu');
  ?>
  <section class="wp-cat-section" data-cat-section="<?= htmlspecialchars($category) ?>">
    <div class="wp-cat-header">
      <h2 class="wp-cat-title">
        <span class="wp-cat-dot" style="background:<?= $firstColor ?>;"></span>
        <?= htmlspecialchars($category) ?>
      </h2>
      <span class="wp-cat-count"><?= count($catLinks) ?> <?= count($catLinks) > 1 ? 'applications' : 'application' ?></span>
    </div>

    <div class="wp-apps-grid">
      <?php foreach ($catLinks as $link):
          $poleVar    = portal_color_var($link['color'] ?? 'bleu');
          $badge      = trim((string) ($link['badge'] ?? ''));
          $newTab     = !isset($link['new_tab']) || (bool) $link['new_tab'];
          $host       = parse_url($link['url'], PHP_URL_HOST) ?: '';
          $searchText = mb_strtolower($link['label'] . ' ' . $link['description'] . ' ' . $category . ' ' . $badge . ' ' . $host);
      ?>
      <a href="<?= htmlspecialchars($link['url']) ?>"
         class="wip-card wip-card--pole wp-app-card"
         style="--pole-color:<?= $poleVar ?>;"
         data-search="<?= htmlspecialchars($searchText) ?>"
         <?= $newTab ? 'target="_blank" rel="noopener noreferrer"' : '' ?>>
        <div class="wp-app-card__top">
          <span class="wp-app-card__icon"><?= portal_icon($link['icon'] ?? 'globe', 20) ?></span>
          <?php if ($badge !== ''): ?>
          <span class="wip-badge <?= portal_badge_class($badge) ?>">
            <span class="wip-badge__dot"></span><?= htmlspecialchars($badge) ?>
          </span>
          <?php endif; ?>
        </div>
        <h3 class="wp-app-card__title"><?= htmlspecialchars($link['label']) ?></h3>
        <p class="wp-app-card__desc"><?= htmlspecialchars($link['description'] ?? '') ?></p>
        <div class="wp-app-card__foot">
          <span><?= htmlspecialchars($host ?: 'Ouvrir') ?></span>
          <?= portal_icon('external', 15) ?>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>

  <div id="empty-search" class="wp-empty-search" hidden>
    <p style="margin:0 0 12px;">Aucune application interne ne correspond à votre recherche.</p>
    <div style="display:flex;flex-wrap:wrap;gap:10px;justify-content:center;">
      <button type="button" class="wip-btn wip-btn--secondary" data-ext-search="google">Rechercher avec Google</button>
      <button type="button" class="wip-btn wip-btn--primary" data-ext-search="ai">Rechercher avec <?= htmlspecialchars($userAi['name']) ?></button>
    </div>
  </div>
</main>

<div id="wp-toast" class="wp-toast" role="status" hidden></div>

<?php if ($driveInvite): ?>
<!-- Invitation à synchroniser Google Drive (une fois par connexion, tant que le compte n'est pas lié) -->
<div class="wip-modal-overlay wp-drive-invite" id="drive-invite">
  <div class="wip-modal" role="dialog" aria-modal="true" aria-labelledby="drive-invite-titre" aria-describedby="drive-invite-texte">
    <div class="wip-modal__header">
      <h2 class="wip-modal__title" id="drive-invite-titre">Synchronisez votre portail avec Google Drive</h2>
      <button type="button" class="wip-modal__close" data-modal-close aria-label="Fermer">
        <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
      </button>
    </div>
    <div class="wip-modal__body">
      <div class="wp-drive-invite__icone" aria-hidden="true"><?= portal_icon('drive', 30) ?></div>
      <p id="drive-invite-texte" class="wp-drive-invite__texte">
        Retrouvez vos fichiers Google Drive et ceux des <strong>Drives partagés</strong> directement dans la barre de recherche du portail,
        à côté des applications et des documents internes.
      </p>
      <ul class="wp-drive-invite__liste">
        <li><?= portal_icon('shield', 16) ?> <span><strong>Lecture seule</strong> : le portail ne peut rien modifier ni supprimer.</span></li>
        <li><?= portal_icon('users', 16) ?> <span>Vous ne voyez que <strong>vos</strong> fichiers, avec vos droits Google habituels.</span></li>
        <li><?= portal_icon('star', 16) ?> <span>Une seule fois : Google vous demande votre accord, puis c’est terminé.</span></li>
      </ul>
    </div>
    <div class="wip-modal__footer wp-drive-invite__pied">
      <button type="button" class="wp-drive-invite__jamais" id="drive-invite-jamais">Ne plus me le proposer</button>
      <span class="wp-drive-invite__boutons">
        <button type="button" class="wip-btn wip-btn--secondary" data-modal-close>Plus tard</button>
        <a class="wip-btn wip-btn--primary" id="drive-invite-ok" href="/sso/drive-link.php"><?= portal_icon('drive', 16) ?> Synchroniser avec Google Drive</a>
      </span>
    </div>
  </div>
</div>
<script>
(function () {
  var ov = document.getElementById('drive-invite');
  var ok = document.getElementById('drive-invite-ok');
  setTimeout(function () { ok.focus(); }, 50);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') ov.hidden = true; });
  document.getElementById('drive-invite-jamais').addEventListener('click', function () {
    var fd = new FormData();
    fd.append('csrf', <?= json_encode($driveInviteCsrf) ?>);
    fetch('/sso/drive-invite.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
    ov.hidden = true;
    var t = document.getElementById('wp-toast');
    t.textContent = 'C’est noté. Vous pourrez synchroniser Google Drive plus tard depuis votre profil.';
    t.hidden = false;
    setTimeout(function () { t.hidden = true; }, 4500);
  });
})();
</script>
<?php endif; ?>

<?php portal_render_footer(); ?>

<script>
(function () {
  var APPS = <?= json_encode($suggestData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  var USER_AI = <?= json_encode($userAi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  var SEARCH_CFG = <?= json_encode($searchCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
  var DOC_ICONS = <?= json_encode($docIcons, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;

  var input = document.getElementById('app-search');
  var clearBtn = document.getElementById('search-clear');
  var suggestBox = document.getElementById('suggest-box');
  var suggestList = document.getElementById('suggest-list');
  var suggestEmpty = document.getElementById('suggest-empty');
  var filterBtns = Array.prototype.slice.call(document.querySelectorAll('.wp-filter-btn'));
  var sections = Array.prototype.slice.call(document.querySelectorAll('.wp-cat-section'));
  var emptyBox = document.getElementById('empty-search');
  var toastEl = document.getElementById('wp-toast');
  var docBox = document.getElementById('doc-results');

  var activeCat = 'all';
  var selectedIdx = -1;
  var currentMatches = [];

  function showToast(msg) {
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.hidden = false;
    clearTimeout(toastEl._t);
    toastEl._t = setTimeout(function () { toastEl.hidden = true; }, 3500);
  }

  function launchExternal(mode) {
    var q = (input ? input.value : '').trim();
    if (mode === 'google') {
      var gUrl = q ? ('https://www.google.com/search?q=' + encodeURIComponent(q)) : 'https://www.google.com/';
      window.open(gUrl, '_blank', 'noopener,noreferrer');
      return;
    }
    if (mode === 'ai') {
      if (!q) {
        window.open(USER_AI.url, '_blank', 'noopener,noreferrer');
        return;
      }
      if (USER_AI.supports_q) {
        if (USER_AI.id === 'claude' && navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(q).catch(function () {});
        }
        window.open(USER_AI.search_url + encodeURIComponent(q), '_blank', 'noopener,noreferrer');
      } else {
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(q).catch(function () {});
          showToast('Requête copiée — collez-la dans ' + USER_AI.name + ' (Ctrl+V)');
        }
        window.open(USER_AI.url, '_blank', 'noopener,noreferrer');
      }
    }
  }

  function escapeHtml(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function renderSuggestions(q) {
    if (!suggestBox || !suggestList) return;
    if (!q) {
      suggestBox.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      selectedIdx = -1;
      currentMatches = [];
      return;
    }

    currentMatches = APPS.filter(function (a) {
      var hay = (a.label + ' ' + a.description + ' ' + a.categorie + ' ' + a.badge + ' ' + a.host).toLowerCase();
      return hay.indexOf(q) !== -1;
    }).slice(0, 6);

    suggestList.innerHTML = '';
    selectedIdx = -1;

    if (currentMatches.length === 0) {
      suggestEmpty.hidden = false;
    } else {
      suggestEmpty.hidden = true;
      currentMatches.forEach(function (app, idx) {
        var li = document.createElement('li');
        li.className = 'wp-suggest-item';
        li.setAttribute('role', 'option');
        li.setAttribute('data-idx', String(idx));
        var targetAttr = app.new_tab ? ' target="_blank" rel="noopener noreferrer"' : '';
        li.innerHTML =
          '<a href="' + escapeHtml(app.url) + '"' + targetAttr + '>' +
            '<span class="wp-suggest-item__icon" style="color:' + escapeHtml(app.color) + ';">' + app.icon + '</span>' +
            '<span class="wp-suggest-item__text">' +
              '<span class="wp-suggest-item__label">' + escapeHtml(app.label) +
                ' <span style="font-size:11px;font-weight:600;color:var(--ink-subtle);">· ' + escapeHtml(app.categorie) + '</span>' +
              '</span>' +
              '<span class="wp-suggest-item__desc">' + escapeHtml(app.description || app.host) + '</span>' +
            '</span>' +
          '</a>';
        suggestList.appendChild(li);
      });
    }

    suggestBox.hidden = false;
    input.setAttribute('aria-expanded', 'true');
  }

  function navItems() {
    return Array.prototype.slice.call(suggestBox.querySelectorAll('.wp-suggest-item'));
  }

  function updateSelection() {
    navItems().forEach(function (el, i) {
      el.classList.toggle('is-selected', i === selectedIdx);
      if (i === selectedIdx) el.scrollIntoView({ block: 'nearest' });
    });
  }

  // ── Recherche de documents : debounce + annulation + petit cache ──────────
  var DEBOUNCE_MS = 300;
  var debounceT = null;
  var inflight = null;
  var docCache = new Map();
  var lastDocs = { count: 0 };

  var SOURCE_LABELS = { interne: 'Documents internes', drive: 'Google Drive' };
  var TYPE_COLORS = {
    doc: 'var(--bleu-petrole)', sheet: 'var(--vert-olive)', slides: 'var(--jaune-ocre)',
    pdf: 'var(--rose-corail)', form: 'var(--violet, var(--bleu-petrole))', folder: 'var(--ink-muted)'
  };
  var dateFmt = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });

  function cancelDocSearch() {
    clearTimeout(debounceT);
    if (inflight) { inflight.abort(); inflight = null; }
  }

  function scheduleDocSearch(raw) {
    if (!docBox || (!SEARCH_CFG.drive && !SEARCH_CFG.interne)) return;
    cancelDocSearch();
    var q = (raw || '').trim();
    if (q.length < 2) {
      docBox.hidden = true;
      docBox.innerHTML = '';
      lastDocs = { count: 0 };
      return;
    }
    if (docCache.has(q)) { renderDocs(docCache.get(q)); return; }
    renderDocsMessage('<span class="wp-doc-spinner" aria-hidden="true"></span> Recherche dans les documents…');
    debounceT = setTimeout(function () { fetchDocs(q); }, DEBOUNCE_MS);
  }

  function fetchDocs(q) {
    var ctrl = new AbortController();
    inflight = ctrl;
    fetch('/api/search?q=' + encodeURIComponent(q), {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
      signal: ctrl.signal
    }).then(function (r) {
      if (r.status === 401) {
        return r.json().catch(function () { return {}; }).then(function (j) {
          throw { auth: true, login: j.login_url || '/sso/login.php?reauth=1' };
        });
      }
      if (r.status === 429) throw { rate: true };
      if (!r.ok) throw { http: r.status };
      return r.json();
    }).then(function (data) {
      if (inflight !== ctrl) return;
      inflight = null;
      var driveSt = data.sources && data.sources.drive ? data.sources.drive.status : 'ok';
      if (driveSt === 'ok' || driveSt === 'disabled') {       // on ne garde pas les états à corriger
        if (docCache.size >= 30) docCache.delete(docCache.keys().next().value);
        docCache.set(q, data);
      }
      if ((input.value || '').trim() === q) renderDocs(data);
    }).catch(function (e) {
      if (e && e.name === 'AbortError') return;
      if (inflight === ctrl) inflight = null;
      if (e && e.auth) {
        renderDocsMessage('Votre session a expiré. <a class="wp-doc-action" href="' + escapeHtml(e.login) + '">Se reconnecter</a>');
      } else if (e && e.rate) {
        renderDocsMessage('Trop de recherches d’affilée, patientez quelques secondes.');
      } else {
        renderDocsMessage('La recherche de documents est momentanément indisponible.');
      }
    });
  }

  function renderDocsMessage(html) {
    lastDocs = { count: 0 };
    docBox.innerHTML = '<p class="wp-doc-note">' + html + '</p>';
    docBox.hidden = false;
  }

  function docItemHtml(d) {
    var icon = d.type === 'folder' ? DOC_ICONS.folder
      : (d.source === 'interne' ? DOC_ICONS.book : (TYPE_COLORS[d.type] ? DOC_ICONS.doc : DOC_ICONS.drive));
    var color = TYPE_COLORS[d.type] || 'var(--bleu-petrole)';
    var meta = [];
    if (d.location) meta.push(escapeHtml(d.location));
    if (d.modified_at) {
      var dt = new Date(d.modified_at);
      if (!isNaN(dt)) meta.push('modifié le ' + dateFmt.format(dt));
    }
    // Défense en profondeur : jamais de « javascript: » ou « data: » même si le serveur en laissait passer.
    var url = /^(https?:\/\/|\/(?!\/))/i.test(d.url || '') ? d.url : '#';
    return '<li class="wp-suggest-item" role="option">' +
      '<a href="' + escapeHtml(url) + '"' + (url.charAt(0) === '/' ? '' : ' target="_blank" rel="noopener noreferrer"') + '>' +
        '<span class="wp-suggest-item__icon" style="color:' + color + ';">' + icon + '</span>' +
        '<span class="wp-suggest-item__text">' +
          '<span class="wp-suggest-item__label"><span class="wp-doc-title">' + escapeHtml(d.title) + '</span>' +
            '<span class="wp-doc-type">' + escapeHtml(d.type_label) + '</span></span>' +
          '<span class="wp-suggest-item__desc">' + meta.join(' · ') + '</span>' +
        '</span>' +
      '</a></li>';
  }

  function sourceStatusHtml(src, st, data) {
    var link = escapeHtml(data.drive_link_url || '/sso/drive-link.php');
    switch (st.status) {
      case 'link_required':
        return '<p class="wp-doc-note">Reliez votre compte Google une fois pour chercher dans vos fichiers et Drives partagés. ' +
               (st.detail && st.detail.indexOf('n’est pas') !== -1 ? '<strong>' + escapeHtml(st.detail) + '.</strong> ' : '') +
               '<a class="wp-doc-action" href="' + link + '">Connecter mon Google Drive</a></p>';
      case 'token_expired':
        return '<p class="wp-doc-note">Votre autorisation Google a expiré. <a class="wp-doc-action" href="' + link + '">Reconnecter Google Drive</a></p>';
      case 'session_expired':
        return '<p class="wp-doc-note">Votre session a expiré. <a class="wp-doc-action" href="' +
               escapeHtml(data.login_url || '/sso/login.php?reauth=1') + '">Se reconnecter</a></p>';
      case 'error':
        return '<p class="wp-doc-note">' + escapeHtml(st.detail || 'Source indisponible') + '.</p>';
      default:
        return '';
    }
  }

  function renderDocs(data) {
    var html = '';
    var total = 0;
    ['interne', 'drive'].forEach(function (src) {
      if (!SEARCH_CFG[src]) return;
      var st = (data.sources && data.sources[src]) || { status: 'ok' };
      if (st.status === 'disabled') return;
      var items = (data.results || []).filter(function (r) { return r.source === src; });
      total += items.length;
      html += '<div class="wp-doc-group" role="group" aria-label="' + SOURCE_LABELS[src] + '">' +
        '<div class="wp-doc-group__head"><span>' + SOURCE_LABELS[src] + '</span>' +
        (st.status === 'ok' ? '<span>' + items.length + '</span>' : '') + '</div>';
      if (st.status !== 'ok') {
        html += sourceStatusHtml(src, st, data);
      } else if (items.length === 0) {
        html += '<p class="wp-doc-note">Aucun document trouvé.</p>';
      } else {
        html += '<ul class="wp-suggest-list wp-doc-list" role="listbox">' + items.map(docItemHtml).join('') + '</ul>';
      }
      html += '</div>';
    });
    lastDocs = { count: total };
    docBox.innerHTML = html;
    docBox.hidden = html === '';
    selectedIdx = -1;
    updateSelection();
  }

  function applyFilters() {
    var q = (input.value || '').trim().toLowerCase();
    if (clearBtn) clearBtn.hidden = (q === '');
    renderSuggestions(q);
    scheduleDocSearch(input.value);

    var visibleTotal = 0;
    sections.forEach(function (sec) {
      var cat = sec.getAttribute('data-cat-section');
      var catMatch = (activeCat === 'all' || activeCat === cat);
      var cards = Array.prototype.slice.call(sec.querySelectorAll('.wp-app-card'));
      var visibleInCat = 0;

      cards.forEach(function (card) {
        var text = card.getAttribute('data-search') || '';
        var show = catMatch && (q === '' || text.indexOf(q) !== -1);
        card.style.display = show ? '' : 'none';
        if (show) visibleInCat++;
      });

      sec.style.display = visibleInCat > 0 ? '' : 'none';
      visibleTotal += visibleInCat;
    });

    if (emptyBox) emptyBox.hidden = visibleTotal > 0;
  }

  if (input) {
    input.addEventListener('input', applyFilters);
    input.addEventListener('focus', function () {
      if ((input.value || '').trim() !== '') {
        renderSuggestions(input.value.trim().toLowerCase());
        if (docBox && docBox.innerHTML !== '') docBox.hidden = false;
      }
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        cancelDocSearch();
        suggestBox.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        return;
      }
      var items = navItems();
      if (e.key === 'ArrowDown' && items.length > 0) {
        e.preventDefault();
        selectedIdx = (selectedIdx + 1) % items.length;
        updateSelection();
        return;
      }
      if (e.key === 'ArrowUp' && items.length > 0) {
        e.preventDefault();
        selectedIdx = (selectedIdx - 1 + items.length) % items.length;
        updateSelection();
        return;
      }
      if (e.key === 'Enter') {
        var sel = selectedIdx >= 0 && items[selectedIdx] ? items[selectedIdx].querySelector('a') : null;
        if (sel) {
          e.preventDefault();
          sel.click();   // respecte target="_blank" et rel
        } else if ((input.value || '').trim() !== '' && currentMatches.length === 0 && lastDocs.count === 0) {
          e.preventDefault();
          launchExternal('google');
        }
      }
    });

    document.addEventListener('keydown', function (e) {
      if ((e.key === '/' || (e.key === 'k' && (e.ctrlKey || e.metaKey))) && document.activeElement !== input) {
        e.preventDefault();
        input.focus();
      }
    });

    document.addEventListener('click', function (e) {
      if (!e.target.closest('.wp-search-center')) {
        suggestBox.hidden = true;
        input.setAttribute('aria-expanded', 'false');
      }
    });
  }

  if (clearBtn) {
    clearBtn.addEventListener('click', function () {
      cancelDocSearch();
      input.value = '';
      applyFilters();
      input.focus();
    });
  }

  document.querySelectorAll('[data-ext-search]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      launchExternal(btn.getAttribute('data-ext-search'));
    });
  });

  document.querySelectorAll('.wp-ai-star-btn, .wp-ai-hero-fab').forEach(function (link) {
    link.addEventListener('click', function (e) {
      if (input && input.value.trim() !== '') {
        e.preventDefault();
        launchExternal('ai');
      }
    });
  });

  // Retour de la liaison Google Drive (action Keycloak idp_link)
  var FLASH = {
    success: 'Google Drive est relié : vos fichiers et Drives partagés apparaissent dans la recherche.',
    cancelled: 'Liaison Google Drive annulée.',
    error: 'La liaison Google Drive a échoué. Réessayez ou contactez l’administrateur.',
    indisponible: 'La recherche Google Drive n’est pas encore activée sur le portail.'
  };
  if (SEARCH_CFG.flash && FLASH[SEARCH_CFG.flash]) {
    showToast(FLASH[SEARCH_CFG.flash]);
    if (window.history && history.replaceState && location.search) history.replaceState(null, '', '/equipe/');
  }

  filterBtns.forEach(function (btn) {
    btn.addEventListener('click', function () {
      activeCat = btn.getAttribute('data-filter');
      filterBtns.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
      applyFilters();
    });
  });
})();
</script>

<?php else: ?>

<!-- ─── PAGE DE CONNEXION (Charte Wipsee) ─────────────────────── -->
<div class="wp-login-split">
  <aside class="wp-login-brand">
    <div class="wp-login-brand__inner">
      <img class="wp-login-brand__logo" src="<?= htmlspecialchars(APP_LOGO_BLANC) ?>" alt="<?= htmlspecialchars(APP_NAME) ?>">

      <h1 class="wp-login-brand__title">Votre portail interne associatif</h1>
      <p class="wp-login-brand__text">
        Retrouvez Google Drive, votre messagerie Google Workspace et l’ensemble des outils internes
        de la Maison de l’Europe des Landes — Wipsee avec votre compte unique.
      </p>

      <ul class="wp-login-features">
        <li>
          <span class="wp-login-features__dot" style="color:var(--bleu-petrole);"><?= portal_icon('shield', 15) ?></span>
          Connexion unique sécurisée avec votre compte Wipsee
        </li>
        <li>
          <span class="wp-login-features__dot" style="color:var(--jaune-ocre);"><?= portal_icon('drive', 15) ?></span>
          Accès direct à Google Drive, Drives partagés, Gmail et Agenda
        </li>
        <li>
          <span class="wp-login-features__dot" style="color:var(--rose-corail);"><?= portal_icon('pen', 15) ?></span>
          Signature électronique, coffre-fort, WipsIA et outils internes
        </li>
      </ul>
    </div>
  </aside>

  <main class="wp-login-panel">
    <div class="wp-login-box">
      <div class="wp-login-box__logo">
        <img src="<?= htmlspecialchars(portal_logo_horizontal()) ?>" alt="<?= htmlspecialchars(APP_NAME) ?>">
      </div>

      <p class="wip-card__eyebrow" style="margin-bottom:8px;">Espace équipe · MDE40 Wipsee</p>
      <h2 class="h1" style="margin:0 0 8px;">Bienvenue</h2>
      <p class="corps" style="color:var(--ink-muted);margin:0 0 28px;">
        Connectez-vous avec votre compte <strong>@<?= htmlspecialchars(MAIL_DOMAIN) ?></strong> pour accéder à vos applications.
      </p>

      <a href="<?= htmlspecialchars(SSO_LOGIN_URL) ?>" class="wip-btn wip-btn--primary wip-btn--lg" style="width:100%;">
        <?= portal_icon('shield', 18) ?>
        Se connecter avec Wipsee / Google
      </a>

      <p class="legende" style="color:var(--ink-subtle);margin-top:28px;">
        © <?= date('Y') ?> <?= htmlspecialchars(APP_NAME) ?> · Portail v<?= htmlspecialchars(APP_VERSION) ?>
      </p>
    </div>
  </main>
</div>

<script src="<?= htmlspecialchars(WIPSEE_DS_CDN) ?>/js/wipsee.js"></script>
<?php endif; ?>
</body>
</html>
