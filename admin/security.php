<?php
// ============================================================
//  Administration — Journal des connexions SSO (wipsee-interne)
// ============================================================

require_once dirname(__DIR__) . '/lib/portal.php';

$user = portal_require_admin('/equipe/admin/security.php');

$logFile = dirname(__DIR__) . '/data/login_log.json';
$log     = is_file($logFile) ? (json_decode((string) file_get_contents($logFile), true) ?: []) : [];
$log     = array_reverse($log);

$query = trim((string) ($_GET['q'] ?? ''));
if ($query !== '') {
    $qLower = mb_strtolower($query);
    $log = array_values(array_filter($log, function ($e) use ($qLower) {
        $hay = mb_strtolower(($e['name'] ?? '') . ' ' . ($e['email'] ?? $e['user'] ?? '') . ' ' . ($e['ip'] ?? ''));
        return str_contains($hay, $qLower);
    }));
}

$shown = array_slice($log, 0, 150);

function ua_short(string $ua): string
{
    if (stripos($ua, 'edg') !== false)     return 'Edge';
    if (stripos($ua, 'chrome') !== false)  return 'Chrome';
    if (stripos($ua, 'firefox') !== false) return 'Firefox';
    if (stripos($ua, 'safari') !== false)  return 'Safari';
    return $ua !== '' ? mb_substr($ua, 0, 28) : '—';
}

portal_render_head('Journal des connexions');
?>
<body>
<?php portal_render_header($user, 'security'); ?>

<main class="wp-main">
  <nav aria-label="Fil d'Ariane" style="margin-bottom:16px;">
    <ol class="wip-breadcrumb">
      <li class="wip-breadcrumb__item">
        <a class="wip-breadcrumb__link" href="/">Portail</a>
        <svg class="wip-breadcrumb__sep" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3l5 5-5 5"/></svg>
      </li>
      <li class="wip-breadcrumb__item"><span class="wip-breadcrumb__current" aria-current="page">Journal des connexions</span></li>
    </ol>
  </nav>

  <div style="display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:16px;margin-bottom:24px;">
    <div>
      <h1 class="h1" style="margin:0 0 4px;">Journal des connexions</h1>
      <p class="corps" style="color:var(--ink-muted);margin:0;">
        Historique des connexions SSO Keycloak (royaume <strong>wipsee-interne</strong>). Les comptes et la sécurité avancée se gèrent depuis Google Workspace Admin et Keycloak.
      </p>
    </div>

    <form method="get" style="display:flex;gap:8px;align-items:center;">
      <input class="wip-input" type="search" name="q" placeholder="Filtrer (nom, e-mail, IP…)" value="<?= htmlspecialchars($query) ?>" style="width:240px;">
      <button type="submit" class="wip-btn wip-btn--secondary">Filtrer</button>
    </form>
  </div>

  <div class="wip-table-wrap">
    <table class="wip-table wip-table--zebra">
      <thead>
        <tr>
          <th scope="col">Date et heure</th>
          <th scope="col">Membre</th>
          <th scope="col">E-mail</th>
          <th scope="col">Adresse IP</th>
          <th scope="col">Navigateur</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($shown)): ?>
        <tr>
          <td colspan="5" style="text-align:center;padding:32px;color:var(--ink-subtle);">Aucune connexion enregistrée pour le moment.</td>
        </tr>
        <?php else: foreach ($shown as $row): ?>
        <tr>
          <td><?= !empty($row['ts']) ? date('d/m/Y H:i', (int) $row['ts']) : '—' ?></td>
          <td style="font-weight:600;color:var(--ink);"><?= htmlspecialchars($row['name'] ?? '—') ?></td>
          <td><?= htmlspecialchars($row['email'] ?? $row['user'] ?? '—') ?></td>
          <td><code><?= htmlspecialchars($row['ip'] ?? '—') ?></code></td>
          <td><?= htmlspecialchars(ua_short((string) ($row['ua'] ?? ''))) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</main>

<?php portal_render_footer(); ?>
</body>
</html>
