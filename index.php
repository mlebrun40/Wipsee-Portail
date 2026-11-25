<?php
// ============================================================
//  Portail interne — Maison de l'Europe des Landes Wipsee (v2.0.0)
//  Authentification SSO Keycloak (wipsee-interne) + Google Workspace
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
      <div class="wip-hero__content" style="max-width:660px;">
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
          <span class="wip-badge wip-badge--info"><span class="wip-badge__dot"></span>SSO wipsee-interne</span>
          <span class="wip-badge wip-badge--neutre"><span class="wip-badge__dot"></span><?= htmlspecialchars(portal_date_fr()) ?></span>
        </div>
      </div>

      <?php if ($isAdmin): ?>
      <div>
        <a href="/admin/links.php#ajouter" class="wip-btn wip-btn--primary">+ Ajouter une application</a>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- Frise graphique officielle Wipsee -->
  <div class="wip-frise" style="background-image:url('<?= htmlspecialchars(APP_FRISE) ?>');margin-bottom:24px;" aria-hidden="true"></div>

  <!-- Recherche instantanée + filtres par catégorie -->
  <div class="wp-toolbar">
    <div class="wp-search">
      <svg class="wp-search__icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>
      </svg>
      <label class="wip-sr-only" for="app-search">Rechercher une application</label>
      <input id="app-search" type="search" class="wip-input" placeholder="Rechercher une application (Drive, signature, coffre…)" autocomplete="off">
    </div>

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
          $poleVar = portal_color_var($link['color'] ?? 'bleu');
          $badge   = trim((string) ($link['badge'] ?? ''));
          $newTab  = !isset($link['new_tab']) || (bool) $link['new_tab'];
          $host    = parse_url($link['url'], PHP_URL_HOST) ?: '';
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
    Aucune application ne correspond à votre recherche.
  </div>
</main>

<?php portal_render_footer(); ?>

<script>
(function () {
  var input = document.getElementById('app-search');
  var filterBtns = Array.prototype.slice.call(document.querySelectorAll('.wp-filter-btn'));
  var sections = Array.prototype.slice.call(document.querySelectorAll('.wp-cat-section'));
  var emptyBox = document.getElementById('empty-search');
  var activeCat = 'all';

  function applyFilters() {
    var q = (input.value || '').trim().toLowerCase();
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
    document.addEventListener('keydown', function (e) {
      if ((e.key === '/' || (e.key === 'k' && (e.ctrlKey || e.metaKey))) && document.activeElement !== input) {
        e.preventDefault();
        input.focus();
      }
    });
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
          Connexion unique sécurisée via <strong>auth.sourirenumerique.fr</strong>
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

    <div class="wip-frise" style="background-image:url('<?= htmlspecialchars(APP_FRISE) ?>');margin-top:32px;position:relative;z-index:1;" aria-hidden="true"></div>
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

      <div class="wip-alert wip-alert--info" style="margin-top:24px;">
        <div class="wip-alert__body">
          <p class="wip-alert__title">Authentification unique (SSO)</p>
          <p class="wip-alert__text">
            La connexion passe par le royaume <strong>wipsee-interne</strong> sur <code>auth.sourirenumerique.fr</code> avec votre compte Google Workspace.
          </p>
        </div>
      </div>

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
