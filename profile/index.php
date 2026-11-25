<?php
// ============================================================
//  Mon profil — Portail interne Wipsee (Keycloak + Google Workspace)
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';

$user     = portal_require_auth('/profile/');
$isAdmin  = portal_is_admin($user);
$fullName = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: ($user['email'] ?? 'Membre');

// Dernières connexions de cet utilisateur
$logFile = dirname(__DIR__) . '/data/login_log.json';
$myLogs  = [];
if (is_file($logFile)) {
    $all = json_decode((string) file_get_contents($logFile), true) ?: [];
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

portal_render_head('Mon profil');
?>
<body>
<?php portal_render_header($user, 'profile'); ?>

<main class="wp-main" style="max-width:960px;">
  <nav aria-label="Fil d'Ariane" style="margin-bottom:16px;">
    <ol class="wip-breadcrumb">
      <li class="wip-breadcrumb__item">
        <a class="wip-breadcrumb__link" href="/">Portail</a>
        <svg class="wip-breadcrumb__sep" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3l5 5-5 5"/></svg>
      </li>
      <li class="wip-breadcrumb__item"><span class="wip-breadcrumb__current" aria-current="page">Mon profil</span></li>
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
          <span class="wip-badge wip-badge--info"><span class="wip-badge__dot"></span>Royaume wipsee-interne</span>
          <?php if ($isAdmin): ?>
          <span class="wip-badge wip-badge--avertissement"><span class="wip-badge__dot"></span>Administrateur du portail</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </section>

  <div class="wp-profile-grid">
    <section class="wip-card wip-card--pole" style="--pole-color:var(--bleu-petrole);">
      <p class="wip-card__eyebrow">Compte & sécurité</p>
      <h2 class="wip-card__title">Gérer mon compte Google Workspace</h2>
      <p class="wip-card__excerpt">
        Votre identité, votre mot de passe et votre double authentification sont gérés de façon centralisée par Google Workspace et Keycloak (<code>auth.sourirenumerique.fr</code>).
      </p>
      <div style="display:flex;flex-wrap:wrap;gap:10px;margin-top:12px;">
        <a href="https://myaccount.google.com/" target="_blank" rel="noopener noreferrer" class="wip-btn wip-btn--primary">Mon compte Google</a>
        <a href="<?= htmlspecialchars(OIDC_ACCOUNT_URL) ?>" target="_blank" rel="noopener noreferrer" class="wip-btn wip-btn--secondary">Session Keycloak</a>
      </div>
    </section>

    <section class="wip-card wip-card--pole" style="--pole-color:var(--vert-olive);">
      <p class="wip-card__eyebrow">Session en cours</p>
      <h2 class="wip-card__title">Informations de connexion</h2>
      <p class="wip-card__excerpt">
        <strong>Identifiant :</strong> <?= htmlspecialchars($user['username'] ?? '—') ?><br>
        <strong>Connecté depuis :</strong> <?= !empty($user['logged_at']) ? date('d/m/Y à H:i', (int) $user['logged_at']) : '—' ?>
      </p>
      <?php if (!empty($user['roles'])): ?>
      <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px;">
        <?php foreach ($user['roles'] as $r): ?>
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
