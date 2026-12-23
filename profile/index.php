<?php
// ============================================================
//  Mon profil & paramètres — Portail interne Wipsee
//  Rôles/groupes Google Workspace (Keycloak), Google Drive, connexions
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';

$user      = portal_require_auth('/equipe/profile/');
$isAdmin   = portal_is_admin($user);
$fullName  = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: ($user['email'] ?? 'Membre');

// Dernières connexions de cet utilisateur
$logFile = dirname(__DIR__) . '/data/login_log.json';
$myLogs  = [];
if (is_file($logFile)) {
    $all     = json_decode((string) file_get_contents($logFile), true) ?: [];
    $meEmail = mb_strtolower((string) ($user['email'] ?? ''));
    foreach (array_reverse($all) as $e) {
        if (mb_strtolower((string) ($e['email'] ?? $e['user'] ?? '')) === $meEmail) {
            $myLogs[] = $e;
            if (count($myLogs) >= 10) {
                break;
            }
        }
    }
}

portal_render_head('Mon profil & paramètres');
?>
<body>
<?php portal_render_header($user, 'profile'); ?>

<main class="wp-main" style="max-width:960px;">
  <nav aria-label="Fil d'Ariane" style="margin-bottom:16px;">
    <ol class="wip-breadcrumb">
      <li class="wip-breadcrumb__item">
        <a class="wip-breadcrumb__link" href="/equipe/">Portail</a>
        <svg class="wip-breadcrumb__sep" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3l5 5-5 5"/></svg>
      </li>
      <li class="wip-breadcrumb__item"><span class="wip-breadcrumb__current" aria-current="page">Mon profil & paramètres</span></li>
    </ol>
  </nav>

  <section class="wip-hero wp-hero" style="padding:32px;">
    <div class="wip-hero__blob" style="background:var(--bleu-petrole);opacity:.22;top:-90px;right:-60px;"></div>
    <div style="position:relative;z-index:1;display:flex;flex-wrap:wrap;align-items:center;gap:20px;">
      <div style="width:72px;height:72px;border-radius:50%;background:var(--surface);border:3px solid var(--bleu-petrole);color:var(--bleu-petrole-texte);font-size:26px;font-weight:800;display:flex;align-items:center;justify-content:center;">
        <?= htmlspecialchars(portal_initials($user)) ?>
      </div>
      <div>
        <h1 class="h1" style="margin:0 0 4px;"><?= htmlspecialchars($fullName) ?></h1>
        <p class="corps" style="color:var(--ink-muted);margin:0 0 10px;"><?= htmlspecialchars($user['email'] ?? '') ?></p>
        <div style="display:flex;flex-wrap:wrap;gap:8px;">
          <?php if (!empty($user['google_org_unit']) && $user['google_org_unit'] !== '/'): ?>
          <span class="wip-badge wip-badge--info"><span class="wip-badge__dot"></span><?= htmlspecialchars(ltrim($user['google_org_unit'], '/')) ?></span>
          <?php endif; ?>
          <?php if ($isAdmin): ?>
          <span class="wip-badge wip-badge--avertissement"><span class="wip-badge__dot"></span>Administrateur</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </section>

  <?php if (GDRIVE_ENABLED): ?>
  <section id="google-drive" class="wip-card wip-card--pole" style="--pole-color:var(--vert-olive);margin-bottom:24px;">
    <p class="wip-card__eyebrow">Recherche unifiée</p>
    <h2 class="wip-card__title">Google Drive dans la recherche du portail</h2>
    <p class="wip-card__excerpt">
      Après une autorisation unique, la barre de recherche du portail affiche les fichiers de votre Drive et des Drives partagés
      auxquels <strong>votre</strong> compte a accès, en lecture seule. Personne d’autre ne voit vos résultats.
    </p>
    <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px;">
      <a href="/sso/drive-link.php" class="wip-btn wip-btn--primary">Connecter ou reconnecter Google Drive</a>
      <a href="<?= htmlspecialchars(OIDC_ACCOUNT_URL) ?>/#/account-security/linked-accounts" target="_blank" rel="noopener noreferrer" class="wip-btn wip-btn--secondary">Retirer l’autorisation</a>
    </div>
  </section>
  <?php endif; ?>

  <section id="application" class="wip-card wip-card--pole" style="--pole-color:var(--bleu-petrole);margin-bottom:24px;">
    <p class="wip-card__eyebrow">Ordinateur et téléphone</p>
    <h2 class="wip-card__title">Installer le portail comme une application</h2>
    <p class="wip-card__excerpt">
      Le portail peut s’installer sur votre ordinateur ou votre téléphone : il s’ouvre alors dans sa propre fenêtre,
      avec l’icône WIPSEE, comme une application. Vos données restent sur le serveur : rien de privé n’est stocké sur l’appareil.
    </p>
    <p id="app-deja" class="corps-sm" style="margin:12px 0 0;color:var(--ink-muted);" hidden>✓ Vous utilisez déjà le portail installé.</p>
    <div id="app-bouton" style="margin-top:12px;" hidden>
      <button type="button" class="wip-btn wip-btn--primary" id="app-installer">Installer le portail</button>
    </div>
    <details id="app-aide" style="margin-top:12px;">
      <summary style="cursor:pointer;font-weight:600;">Comment l’installer ?</summary>
      <ul class="corps-sm" style="margin:8px 0 0;padding-left:20px;line-height:1.6;">
        <li><strong>Chrome ou Edge (ordinateur)</strong> : icône d’installation à droite de la barre d’adresse, ou menu ⋮ › <em>Installer Portail WIPSEE</em> (Edge : <em>Applications › Installer ce site en tant qu’application</em>).</li>
        <li><strong>Android (Chrome)</strong> : menu ⋮ › <em>Ajouter à l’écran d’accueil</em> › <em>Installer</em>.</li>
        <li><strong>iPhone / iPad (Safari)</strong> : bouton Partager <span aria-hidden="true">⎋</span> › <em>Sur l’écran d’accueil</em> › <em>Ajouter</em>.</li>
        <li><strong>Mac (Safari)</strong> : menu <em>Fichier › Ajouter au Dock</em>.</li>
      </ul>
    </details>
  </section>
  <script>
  (function () {
    var bloc = document.getElementById('app-bouton'), bouton = document.getElementById('app-installer');
    var installe = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    if (installe) { document.getElementById('app-deja').hidden = false; document.getElementById('app-aide').hidden = true; return; }
    function montrer() { if (window.wipInstallation) bloc.hidden = false; }
    montrer();
    document.addEventListener('wip-installable', montrer);
    bouton.addEventListener('click', function () {
      var e = window.wipInstallation; if (!e) return;
      e.prompt();
      e.userChoice.finally(function () { window.wipInstallation = null; bloc.hidden = true; });
    });
    window.addEventListener('appinstalled', function () { bloc.hidden = true; document.getElementById('app-deja').hidden = false; });
  })();
  </script>

  <div class="wp-profile-grid">
    <section class="wip-card wip-card--pole" style="--pole-color:var(--bleu-petrole);">
      <p class="wip-card__eyebrow">Compte & sécurité</p>
      <h2 class="wip-card__title">Gérer mon compte Google Workspace</h2>
      <p class="wip-card__excerpt">
        Votre identité, votre mot de passe et votre double authentification sont gérés de façon centralisée via Google Workspace.
      </p>
      <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px;">
        <a href="https://myaccount.google.com/" target="_blank" rel="noopener noreferrer" class="wip-btn wip-btn--primary">Mon compte Google</a>
        <a href="<?= htmlspecialchars(OIDC_ACCOUNT_URL) ?>" target="_blank" rel="noopener noreferrer" class="wip-btn wip-btn--secondary">Mon compte SSO</a>
      </div>
    </section>

    <section class="wip-card wip-card--pole" style="--pole-color:var(--vert-olive);">
      <p class="wip-card__eyebrow">Google Workspace → Keycloak</p>
      <h2 class="wip-card__title">Mes groupes & rôles</h2>
      <p class="wip-card__excerpt">
        <strong>Unité organisationnelle :</strong> <?= htmlspecialchars($user['google_org_unit'] ?: '/') ?><br>
        <strong>Connecté depuis :</strong> <?= !empty($user['logged_at']) ? date('d/m/Y à H:i', (int) $user['logged_at']) : '—' ?>
      </p>
      <?php if (!empty($user['groups'])): ?>
      <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;">
        <?php foreach ($user['groups'] as $g): ?>
        <span class="wip-tag wip-tag--bleu"><?= htmlspecialchars($g) ?></span>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php
        $displayRoles = array_values(array_filter($user['roles'] ?? [], fn($r) => !str_starts_with($r, 'default-roles-') && $r !== 'offline_access' && $r !== 'uma_authorization'));
        if (!empty($displayRoles)):
      ?>
      <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;">
        <?php foreach ($displayRoles as $r): ?>
        <span class="wip-tag wip-tag--vert"><?= htmlspecialchars($r) ?></span>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>
  </div>

  <?php if (!empty($myLogs)): ?>
  <section style="margin-top:32px;">
    <h2 class="h3" style="margin:0 0 12px;">Mes dernières connexions</h2>
    <div class="wip-table-wrap">
      <table class="wip-table wip-table--zebra">
        <thead>
          <tr>
            <th scope="col">Date</th>
            <th scope="col">Adresse IP</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($myLogs as $row): ?>
          <tr>
            <td><?= !empty($row['ts']) ? date('d/m/Y H:i', (int) $row['ts']) : '—' ?></td>
            <td><code><?= htmlspecialchars($row['ip'] ?? '—') ?></code></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <?php endif; ?>
</main>

<?php portal_render_footer(); ?>
</body>
</html>
