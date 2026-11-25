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
    $links           = portal_load_links();
    $linksByCategory = [];
    foreach ($links as $l) {
        $cat = $l['categorie'] ?: 'Applications';
        $linksByCategory[$cat][] = $l;
    }
    $categories = array_keys($linksByCategory);
    $isAdmin    = portal_is_admin($user);
    $userAi     = portal_user_ai($user);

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
        <a href="/admin/links.php#ajouter" class="wip-btn wip-btn--primary wip-btn--sm">+ Ajouter une application</a>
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
        placeholder="Rechercher une application, poser une question à <?= htmlspecialchars($userAi['name']) ?> ou chercher sur Google…"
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
          Aucune application interne ne correspond — lancez votre recherche sur le web ou avec <?= htmlspecialchars($userAi['name']) ?> :
        </div>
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
      <a href="/profile/#ia-preferee" class="wp-search-actions__change">Changer d’IA préférée</a>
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

<?php portal_render_footer(); ?>

<script>
(function () {
  var APPS = <?= json_encode($suggestData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  var USER_AI = <?= json_encode($userAi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

  var input = document.getElementById('app-search');
  var clearBtn = document.getElementById('search-clear');
  var suggestBox = document.getElementById('suggest-box');
  var suggestList = document.getElementById('suggest-list');
  var suggestEmpty = document.getElementById('suggest-empty');
  var filterBtns = Array.prototype.slice.call(document.querySelectorAll('.wp-filter-btn'));
  var sections = Array.prototype.slice.call(document.querySelectorAll('.wp-cat-section'));
  var emptyBox = document.getElementById('empty-search');
  var toastEl = document.getElementById('wp-toast');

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

  function updateSelection() {
    var items = suggestList.querySelectorAll('.wp-suggest-item');
    items.forEach(function (el, i) {
      el.classList.toggle('is-selected', i === selectedIdx);
    });
  }

  function applyFilters() {
    var q = (input.value || '').trim().toLowerCase();
    if (clearBtn) clearBtn.hidden = (q === '');
    renderSuggestions(q);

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
      if ((input.value || '').trim() !== '') renderSuggestions(input.value.trim().toLowerCase());
    });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        suggestBox.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        return;
      }
      if (e.key === 'ArrowDown' && currentMatches.length > 0) {
        e.preventDefault();
        selectedIdx = (selectedIdx + 1) % currentMatches.length;
        updateSelection();
        return;
      }
      if (e.key === 'ArrowUp' && currentMatches.length > 0) {
        e.preventDefault();
        selectedIdx = (selectedIdx - 1 + currentMatches.length) % currentMatches.length;
        updateSelection();
        return;
      }
      if (e.key === 'Enter') {
        if (selectedIdx >= 0 && currentMatches[selectedIdx]) {
          e.preventDefault();
          var app = currentMatches[selectedIdx];
          if (app.new_tab) window.open(app.url, '_blank', 'noopener,noreferrer');
          else window.location.href = app.url;
        } else if ((input.value || '').trim() !== '' && currentMatches.length === 0) {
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
        <img src="<?= htmlspecialchars(APP_LOGO_HORIZONTAL) ?>" alt="<?= htmlspecialchars(APP_NAME) ?>">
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
