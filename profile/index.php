<?php
// ============================================================
//  Mon profil & paramètres — Portail interne Wipsee
//  Choix de l'IA préférée + rôles/groupes Google Workspace (Keycloak)
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';

$user      = portal_require_auth('/equipe/profile/');
$isAdmin   = portal_is_admin($user);
$fullName  = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: ($user['email'] ?? 'Membre');
$csrf      = portal_csrf_token('profile_csrf');
$providers = portal_ai_providers();

$flash     = '';
$flashType = 'succes';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $flash     = 'Jeton de sécurité invalide. Veuillez réessayer.';
        $flashType = 'danger';
    } elseif (($_POST['action'] ?? '') === 'save_ai') {
        $chosen = (string) ($_POST['preferred_ai'] ?? 'gemini');
        if (!isset($providers[$chosen])) {
            $chosen = 'gemini';
        }
        portal_save_user_prefs((string) ($user['email'] ?? $user['username'] ?? ''), ['preferred_ai' => $chosen]);
        $_SESSION['profile_flash'] = ['Votre IA préférée est désormais « ' . $providers[$chosen]['name'] . ' ».', 'succes'];
        header('Location: /equipe/profile/#ia-preferee');
        exit;
    }
}

if (!empty($_SESSION['profile_flash'])) {
    [$flash, $flashType] = $_SESSION['profile_flash'];
    unset($_SESSION['profile_flash']);
}

$currentAi = portal_user_ai($user);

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

  <?php if ($flash !== ''): ?>
  <div class="wip-alert wip-alert--<?= htmlspecialchars($flashType) ?>" style="margin-bottom:20px;" role="status">
    <div class="wip-alert__body"><p class="wip-alert__text" style="font-weight:600;"><?= htmlspecialchars($flash) ?></p></div>
    <button type="button" class="wip-alert__close" data-dismiss aria-label="Fermer">✕</button>
  </div>
  <?php endif; ?>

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
          <span class="wip-badge wip-badge--succes"><span class="wip-badge__dot"></span>IA préférée : <?= htmlspecialchars($currentAi['name']) ?></span>
        </div>
      </div>
    </div>
  </section>

  <!-- Paramètre : IA préférée -->
  <section id="ia-preferee" class="wip-card wip-card--pole" style="--pole-color:var(--jaune-ocre);margin-bottom:24px;">
    <p class="wip-card__eyebrow" style="color:var(--jaune-ocre-texte);">Préférences personnelles</p>
    <h2 class="wip-card__title">Mon IA préférée</h2>
    <p class="wip-card__excerpt">
      Choisissez l’assistant IA lancé par le bouton étoile et par la barre de recherche centrale du portail (Gemini par défaut).
    </p>

    <form method="post" style="margin-top:12px;">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="action" value="save_ai">

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-bottom:16px;">
        <?php foreach ($providers as $pid => $prov):
            $checked = ($currentAi['id'] === $pid);
            $pole    = portal_color_var($prov['color']);
        ?>
        <label style="display:flex;flex-direction:column;gap:4px;padding:14px;border:2px solid <?= $checked ? $pole : 'var(--border)' ?>;border-radius:var(--radius-md);cursor:pointer;background:<?= $checked ? 'var(--surface-alt)' : 'var(--surface)' ?>;">
          <span style="display:flex;align-items:center;gap:8px;font-weight:700;color:var(--ink);">
            <input type="radio" name="preferred_ai" value="<?= htmlspecialchars($pid) ?>" <?= $checked ? 'checked' : '' ?> style="accent-color:var(--bleu-petrole-texte);width:17px;height:17px;">
            <?= htmlspecialchars($prov['name']) ?>
          </span>
          <span style="font-size:12px;color:var(--ink-muted);padding-left:25px;"><?= htmlspecialchars($prov['desc']) ?></span>
        </label>
        <?php endforeach; ?>
      </div>

      <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;">
        <button type="submit" class="wip-btn wip-btn--primary">Enregistrer mon IA préférée</button>
        <a href="<?= htmlspecialchars($currentAi['url']) ?>" target="_blank" rel="noopener noreferrer" class="wip-btn wip-btn--secondary">
          <?= portal_icon('star', 15) ?> Ouvrir <?= htmlspecialchars($currentAi['name']) ?>
        </a>
      </div>
    </form>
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
