<?php
// ============================================================
//  Administration — Droits d'accès (ACL) : qui voit quoi
//   - permissions des modules (Documents, Newsletters, Badges) → data/acl.json
//   - vue d'ensemble des tuiles et de la barre (réglées dans /admin/links.php)
//   - « Voir comme » : ce qu'une personne de l'annuaire voit réellement
// ============================================================

require_once dirname(__DIR__) . '/lib/acl-annuaire.php';

$user = portal_require_admin('/equipe/admin/acces.php');
$csrf = portal_csrf_token('admin_acces_csrf');
$e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);

$flash = '';
$flashType = 'succes';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $flash = 'Votre session a expiré : rechargez la page et recommencez.';
        $flashType = 'danger';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        $perm = (string) ($_POST['perm'] ?? '');
        $perms = acl_permissions();
        if ($action === 'annuaire') {
            $err = null;
            acl_annuaire(true, $err);
            $_SESSION['acces_flash'] = $err ? ['Annuaire non actualisé : ' . $err, 'danger'] : ['Annuaire actualisé.', 'succes'];
        } elseif (isset($perms[$perm]) && $action === 'defaut') {
            acl_enregistrer($perm, null);
            $_SESSION['acces_flash'] = ['« ' . $perms[$perm]['libelle'] . ' » : réglage par défaut rétabli.', 'info'];
        } elseif (isset($perms[$perm]) && $action === 'enregistrer') {
            $roles = array_merge((array) ($_POST['roles'] ?? []), preg_split('/[\s,;]+/', (string) ($_POST['roles_libres'] ?? ''), -1, PREG_SPLIT_NO_EMPTY));
            $emails = preg_split('/[\s,;]+/', (string) ($_POST['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $mauvais = array_filter($emails, fn ($m) => !filter_var($m, FILTER_VALIDATE_EMAIL));
            if ($mauvais) {
                $_SESSION['acces_flash'] = ['Adresse non valide : ' . implode(', ', $mauvais), 'danger'];
            } else {
                acl_enregistrer($perm, ['mode' => (string) ($_POST['mode'] ?? 'tous'), 'roles' => $roles, 'emails' => $emails]);
                $_SESSION['acces_flash'] = ['« ' . $perms[$perm]['libelle'] . ' » : ' . acl_resume(acl_regle($perm)) . '.', 'succes'];
            }
        }
        $retour = '/equipe/admin/acces.php' . (!empty($_POST['voir']) ? '?voir=' . rawurlencode((string) $_POST['voir']) : '') . (isset($perms[$perm]) ? '#p-' . str_replace('.', '-', $perm) : '');
        header('Location: ' . $retour);
        exit;
    }
}
if ($flash === '' && !empty($_SESSION['acces_flash'])) {
    [$flash, $flashType] = $_SESSION['acces_flash'];
    unset($_SESSION['acces_flash']);
}

$errAnnuaire = null;
$annuaire = acl_annuaire(false, $errAnnuaire);
$personnes = $annuaire['personnes'];
// Rôles proposés : groupes Keycloak (miroir Google) + unités organisationnelles rencontrées
$ous = [];
foreach ($personnes as $p) {
    foreach ($p['roles'] as $r) {
        if (str_starts_with($r, 'ou:')) {
            $ous[$r] = true;
        }
    }
}
ksort($ous);
$choixRoles = $annuaire['groupes'] + array_map(fn ($r) => 'Unité ' . substr($r, 3), array_combine(array_keys($ous), array_keys($ous)));

$voirEmail = mb_strtolower(trim((string) ($_GET['voir'] ?? '')));
$voir = $voirEmail !== '' ? ($personnes[$voirEmail] ?? null) : null;
$vue = $voir ? acl_ce_que_voit(acl_utilisateur_annuaire($voir)) : null;

$admins = array_values(array_filter($personnes, fn ($p) => portal_is_admin(acl_utilisateur_annuaire($p))));
$parModule = [];
foreach (acl_permissions() as $k => $p) {
    $parModule[$p['module']][$k] = $p;
}
$modes = ['tous' => 'Toute l’équipe connectée', 'liste' => 'Certains groupes ou personnes', 'admins' => 'Admins du portail seulement'];
$noms = fn (array $ps) => implode(', ', array_map(fn ($p) => $p['nom'], $ps));

portal_render_head('Droits d’accès');
?>
<body>
<?php portal_render_header($user, 'acces'); ?>
<main class="wp-main">
  <nav aria-label="Fil d'Ariane" style="margin-bottom:16px;">
    <ol class="wip-breadcrumb">
      <li class="wip-breadcrumb__item"><a class="wip-breadcrumb__link" href="/">Portail</a>
        <svg class="wip-breadcrumb__sep" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3l5 5-5 5"/></svg></li>
      <li class="wip-breadcrumb__item"><a class="wip-breadcrumb__link" href="/equipe/admin/links.php">Gérer la grille</a>
        <svg class="wip-breadcrumb__sep" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 3l5 5-5 5"/></svg></li>
      <li class="wip-breadcrumb__item"><span class="wip-breadcrumb__current" aria-current="page">Droits d’accès</span></li>
    </ol>
  </nav>

  <div class="wp-acl-entete">
    <div>
      <h1 class="h1" style="margin:0 0 4px;">Droits d’accès</h1>
      <p class="corps" style="color:var(--ink-muted);margin:0;max-width:760px;">
        Qui voit quoi sur le portail. Les droits se donnent par <strong>groupe Google</strong> (synchronisés toutes les 15 min),
        par <strong>unité</strong> ou à une <strong>personne</strong>. Les tuiles et la barre de navigation se règlent dans
        <a href="/equipe/admin/links.php">Gérer la grille</a>.
      </p>
    </div>
    <form method="post" class="wp-acl-annuaire">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="action" value="annuaire">
      <span><?= count($personnes) ?> personnes, <?= count($annuaire['groupes']) ?> groupes<?= $annuaire['le'] ? ' · annuaire du ' . $e(nl_date_fr($annuaire['le'] . ':00', true)) : '' ?></span>
      <button type="submit" class="wip-btn wip-btn--secondary wip-btn--sm">Actualiser</button>
    </form>
  </div>

  <?php if ($flash !== ''): ?>
  <div class="wip-alert wip-alert--<?= $e($flashType) ?>" style="margin-bottom:20px;" role="status"><div class="wip-alert__body"><p class="wip-alert__text" style="font-weight:600;"><?= $e($flash) ?></p></div></div>
  <?php endif; ?>
  <?php if ($errAnnuaire): ?>
  <div class="wip-alert wip-alert--avertissement" style="margin-bottom:20px;"><div class="wip-alert__body"><p class="wip-alert__text">Annuaire Keycloak indisponible (<?= $e($errAnnuaire) ?>) : <?= $annuaire['le'] ? 'dernière copie utilisée.' : 'les listes de personnes sont vides, les réglages restent possibles.' ?></p></div></div>
  <?php endif; ?>

  <!-- Voir comme -->
  <section class="wip-card wp-acl-voir" id="voir">
    <form method="get" class="wp-acl-voir__form">
      <label class="wip-field__label" for="voir-qui">Voir le portail comme…</label>
      <input class="wip-input" id="voir-qui" name="voir" list="personnes" placeholder="Nom ou adresse d’une personne" value="<?= $e($voirEmail) ?>" autocomplete="off">
      <datalist id="personnes"><?php foreach ($personnes as $p): ?><option value="<?= $e($p['email']) ?>"><?= $e($p['nom']) ?></option><?php endforeach; ?></datalist>
      <button class="wip-btn wip-btn--primary wip-btn--sm" type="submit">Voir</button>
      <?php if ($voirEmail !== ''): ?><a class="wip-btn wip-btn--tertiary wip-btn--sm" href="/equipe/admin/acces.php">Fermer</a><?php endif; ?>
    </form>
    <?php if ($voirEmail !== '' && !$voir): ?>
    <p class="corps" style="margin:12px 0 0;color:var(--danger);">Personne introuvable dans l’annuaire : <?= $e($voirEmail) ?>.</p>
    <?php elseif ($vue): ?>
    <div class="wp-acl-vue">
      <div>
        <h2 class="h3" style="margin:0 0 2px;"><?= $e($voir['nom']) ?><?= $vue['admin'] ? ' <span class="wip-badge wip-badge--info">Admin du portail</span>' : '' ?></h2>
        <p class="wp-acl-petit"><?= $e($voir['email']) ?> · <?= $e(implode(', ', $voir['roles']) ?: 'aucun groupe') ?></p>
      </div>
      <div class="wp-acl-vue__cols">
        <div><h3 class="wp-acl-titre">Peut</h3><ul class="wp-acl-liste">
          <?php foreach (acl_permissions() as $k => $p): ?>
          <li class="<?= $vue['droits'][$k] ? 'is-oui' : 'is-non' ?>"><?= $vue['droits'][$k] ? '✓' : '✕' ?> <?= $e($p['libelle']) ?></li>
          <?php endforeach; ?>
        </ul></div>
        <div><h3 class="wp-acl-titre">Barre de navigation</h3><p class="corps" style="margin:0;"><?= $e(implode(' · ', $vue['barre'])) ?></p></div>
        <div><h3 class="wp-acl-titre">Tuiles visibles (<?= count($vue['tuiles']) ?> / <?= $vue['tuiles_total'] ?>)</h3><p class="corps" style="margin:0;"><?= $e(implode(' · ', $vue['tuiles'])) ?></p></div>
      </div>
    </div>
    <?php endif; ?>
  </section>

  <!-- Permissions des modules -->
  <h2 class="h2" style="margin:32px 0 12px;">Permissions des modules</h2>
  <div class="wip-card wp-acl-perm">
    <div class="wp-acl-perm__tete">
      <div><strong>Administrer le portail</strong> <span class="wip-badge">Fixé dans config.php</span>
        <p class="wp-acl-petit">Tous les droits, grille, barre, droits d’accès, connexions. Rôles <?= $e(implode(', ', defined('ADMIN_ROLES') ? ADMIN_ROLES : [])) ?> et adresses listées dans config.php (non modifiable ici : impossible de s’enfermer dehors).</p>
      </div>
      <details class="wp-acl-qui"><summary><?= count($admins) ?> personne(s)</summary><p><?= $e($noms($admins)) ?></p></details>
    </div>
  </div>

  <?php foreach ($parModule as $module => $ps): ?>
  <h3 class="wp-acl-module"><?= $e($module) ?></h3>
  <?php foreach ($ps as $k => $p):
      $r = acl_regle($k);
      $qui = acl_qui($r, $annuaire);
      $id = 'p-' . str_replace('.', '-', $k);
  ?>
  <div class="wip-card wp-acl-perm" id="<?= $e($id) ?>">
    <div class="wp-acl-perm__tete">
      <div>
        <strong><?= $e($p['libelle']) ?></strong>
        <?= acl_regle_personnalisee($k) ? '<span class="wip-badge wip-badge--info">Personnalisé</span>' : '<span class="wip-badge">Par défaut</span>' ?>
        <p class="wp-acl-petit"><?= $e($p['aide']) ?></p>
        <p class="wp-acl-regle"><?= $e(acl_resume($r)) ?></p>
      </div>
      <details class="wp-acl-qui"><summary><?= $r['mode'] === 'tous' ? 'Toute l’équipe' : count($qui) . ' personne(s)' ?></summary><p><?= $e($noms($qui)) ?></p></details>
    </div>
    <details class="wp-acl-modifier"<?= ($_GET['modifier'] ?? '') === $k ? ' open' : '' ?>>
      <summary>Modifier</summary>
      <form method="post" class="wp-form-stack">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="perm" value="<?= $e($k) ?>"><input type="hidden" name="voir" value="<?= $e($voirEmail) ?>">
        <fieldset class="wp-acl-modes">
          <?php foreach ($modes as $m => $lib): ?>
          <label class="wip-radio"><input type="radio" name="mode" value="<?= $m ?>" <?= $r['mode'] === $m ? 'checked' : '' ?>> <?= $e($lib) ?></label>
          <?php endforeach; ?>
        </fieldset>
        <div class="wp-acl-liste-choix" data-mode-liste>
          <input class="wip-input wp-acl-filtre" type="search" placeholder="Filtrer les groupes…" aria-label="Filtrer les groupes">
          <div class="wp-acl-roles">
            <?php $choisis = $r['roles'] ?? []; foreach ($choixRoles + array_fill_keys(array_diff($choisis, array_keys($choixRoles)), null) as $role => $nom): ?>
            <label class="wp-acl-role"><input type="checkbox" name="roles[]" value="<?= $e($role) ?>" <?= in_array($role, $choisis, true) ? 'checked' : '' ?>>
              <span><?= $e($nom ?? $role) ?><small><?= $e($role) ?></small></span></label>
            <?php endforeach; ?>
          </div>
          <div class="wp-form-row">
            <div class="wip-field"><label class="wip-field__label">Autres rôles</label><input class="wip-input" name="roles_libres" type="text" placeholder="ex. portail-admin"></div>
            <div class="wip-field"><label class="wip-field__label">Personnes (adresses)</label><input class="wip-input" name="emails" type="text" list="personnes" placeholder="prenom.nom@maison-europe-wipsee.fr" value="<?= $e(implode(', ', $r['emails'] ?? [])) ?>"></div>
          </div>
        </div>
        <div class="wp-actions-inline">
          <button class="wip-btn wip-btn--primary wip-btn--sm" type="submit" name="action" value="enregistrer">Enregistrer</button>
          <?php if (acl_regle_personnalisee($k)): ?><button class="wip-btn wip-btn--tertiary wip-btn--sm" type="submit" name="action" value="defaut">Revenir au réglage par défaut</button><?php endif; ?>
        </div>
      </form>
    </details>
  </div>
  <?php endforeach; endforeach; ?>

  <!-- Vue d'ensemble : tuiles et barre -->
  <h2 class="h2" style="margin:32px 0 4px;">Tuiles et barre de navigation</h2>
  <p class="corps" style="color:var(--ink-muted);margin:0 0 12px;">Visibilité réglée dans <a href="/equipe/admin/links.php">Gérer la grille</a> (bouton « Éditer » de chaque tuile ou entrée).</p>
  <div class="wip-table-wrap">
    <table class="wip-table wip-table--zebra">
      <thead><tr><th scope="col">Élément</th><th scope="col">Visible pour</th><th scope="col">Personnes</th></tr></thead>
      <tbody>
        <?php foreach (portal_load_nav() as $i => $it):
            $d = portal_nav_integrees()[$it['cle']] ?? null;
            $qui = array_values(array_filter($personnes, fn ($p) => portal_nav_visible($it, acl_utilisateur_annuaire($p)))); ?>
        <tr>
          <td><span class="wip-badge">Barre</span> <a href="/equipe/admin/links.php?nav=<?= $i ?>#nav-form"><?= $e($it['label']) ?></a><?= $it['affiche'] ? '' : ' <span class="wp-acl-petit">(masquée)</span>' ?></td>
          <td style="font-size:14px;"><?= $e(!$it['affiche'] ? 'Personne' : ($d && $d['droit'] === 'admin' ? 'Admins du portail' : acl_resume(acl_regle_visibilite($it)) . ($d && $d['droit'] ? ' + droit « ' . acl_permissions()[$d['droit']]['libelle'] . ' »' : ''))) ?></td>
          <td><details class="wp-acl-qui"><summary><?= count($qui) ?></summary><p><?= $e($noms($qui)) ?></p></details></td>
        </tr>
        <?php endforeach; ?>
        <?php foreach (portal_load_links() as $i => $l):
            $rl = acl_regle_visibilite($l);
            $mod = portal_module_de_url((string) ($l['url'] ?? ''));
            $droitMod = $mod !== null ? portal_modules()[$mod]['droit'] : null;
            $qui = array_values(array_filter(acl_qui($rl, $annuaire), fn ($p) => !$droitMod || acl_autorise($droitMod, acl_utilisateur_annuaire($p)))); ?>
        <tr>
          <td><span class="wip-badge wip-badge--info">Tuile</span> <a href="/equipe/admin/links.php?edit=<?= $i ?>#ajouter"><?= $e($l['label']) ?></a> <span class="wp-acl-petit"><?= $e($l['categorie']) ?></span></td>
          <td style="font-size:14px;"><?= $e(acl_resume($rl) . ($droitMod ? ' + droit « ' . acl_permissions()[$droitMod]['libelle'] . ' »' : '')) ?></td>
          <td><details class="wp-acl-qui"><summary><?= $rl['mode'] === 'tous' && !$droitMod ? 'Toute l’équipe' : count($qui) ?></summary><p><?= $e($noms($qui)) ?></p></details></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</main>
<?php portal_render_footer(); ?>
<script>
(function () {
  document.querySelectorAll('.wp-acl-modifier form').forEach(function (f) {
    var bloc = f.querySelector('[data-mode-liste]');
    function maj() { var m = f.querySelector('input[name=mode]:checked'); bloc.hidden = !m || m.value !== 'liste'; }
    f.querySelectorAll('input[name=mode]').forEach(function (x) { x.addEventListener('change', maj); }); maj();
    var filtre = f.querySelector('.wp-acl-filtre');
    filtre.addEventListener('input', function () {
      var q = filtre.value.toLowerCase();
      f.querySelectorAll('.wp-acl-role').forEach(function (l) { l.hidden = q && l.textContent.toLowerCase().indexOf(q) < 0 && !l.querySelector('input').checked; });
    });
  });
})();
</script>
</body>
</html>
