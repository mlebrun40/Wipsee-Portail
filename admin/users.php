<?php
// ============================================================
//  Gestion des utilisateurs — Admin
//  Lecture  : LDAP  (liste, groupes)
//  Écriture : Synology DSM API (create / modify / delete)
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/dsm_api.php';

// ── Auth admin ────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    header('Location: ' . SSO_LOGIN_URL);
    exit;
}
$me = $_SESSION['user'];
$adminGroups = defined('ADMIN_GROUPS') ? ADMIN_GROUPS : ['administrators', 'admin'];
$isAdmin = false;
foreach ($adminGroups as $g) {
    if (in_array($g, $me['groups'] ?? [], true)) { $isAdmin = true; break; }
}
if (!$isAdmin) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>403</title></head>
    <body style="font-family:sans-serif;text-align:center;padding:4rem">
    <h1 style="color:#dc2626">403 — Accès refusé</h1><p><a href="/">Retour au portail</a></p>
    </body></html>';
    exit;
}

// ── LDAP helpers ──────────────────────────────────────────────
function ldap_admin_conn()
{
    $c = @ldap_connect(LDAP_HOST, LDAP_PORT);
    if (!$c) throw new RuntimeException('ldap_connect échoué');
    ldap_set_option($c, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($c, LDAP_OPT_REFERRALS, 0);
    if (!@ldap_bind($c, LDAP_BIND_DN, LDAP_BIND_PW)) {
        throw new RuntimeException('Bind LDAP échoué : ' . ldap_error($c));
    }
    return $c;
}

// (hash SSHA supprimé — les mots de passe transitent désormais par l'API DSM)

function ldap_get_users($conn): array
{
    $res = @ldap_search($conn, LDAP_USERS_DN, '(uid=*)',
        ['uid', 'cn', 'givenname', 'sn', 'uidnumber'], 0, 500);
    if (!$res) return [];
    $e = ldap_get_entries($conn, $res);
    $out = [];
    for ($i = 0; $i < ($e['count'] ?? 0); $i++) {
        $uid = $e[$i]['uid'][0] ?? '';
        if (!$uid || $uid === 'root') continue;
        $out[] = [
            'uid'   => $uid,
            'dn'    => $e[$i]['dn'],
            'fname' => ucfirst(mb_strtolower($e[$i]['givenname'][0] ?? '')),
            'lname' => mb_strtoupper($e[$i]['sn'][0] ?? ''),
            'cn'    => $e[$i]['cn'][0] ?? $uid,
            'email' => $uid . '@' . (defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu'),
        ];
    }
    usort($out, fn($a, $b) => strcmp($a['lname'] . $a['fname'], $b['lname'] . $b['fname']));
    return $out;
}

function ldap_get_groups($conn): array
{
    $res = @ldap_search($conn, LDAP_GROUPS_DN, '(cn=*)',
        ['cn', 'memberuid', 'gidnumber'], 0, 200);
    if (!$res) return [];
    $e = ldap_get_entries($conn, $res);
    $out = [];
    for ($i = 0; $i < ($e['count'] ?? 0); $i++) {
        $cn = $e[$i]['cn'][0] ?? '';
        if (!$cn) continue;
        $members = [];
        for ($j = 0; $j < ($e[$i]['memberuid']['count'] ?? 0); $j++) {
            $members[] = $e[$i]['memberuid'][$j];
        }
        $out[] = ['cn' => $cn, 'dn' => $e[$i]['dn'], 'members' => $members];
    }
    usort($out, fn($a, $b) => strcmp($a['cn'], $b['cn']));
    return $out;
}

function get_user_groups(array $groups, string $uid): array
{
    return array_column(
        array_filter($groups, fn($g) => in_array($uid, $g['members'], true)),
        'cn'
    );
}

// (next_uidnumber supprimé — géré automatiquement par DSM)

function update_groups($conn, string $uid, array $allGroups, array $selected): void
{
    foreach ($allGroups as $g) {
        $want   = in_array($g['cn'], $selected, true);
        $has    = in_array($uid, $g['members'], true);
        if ($want && !$has)  @ldap_mod_add($conn, $g['dn'], ['memberuid' => [$uid]]);
        if (!$want && $has)  @ldap_mod_del($conn, $g['dn'], ['memberuid' => [$uid]]);
    }
}

// Génère un mot de passe mémorisable (ex : CalmePrairie37!)
function gen_memorable_password(): string
{
    $a = ['Bleu','Vert','Clair','Grand','Vif','Fort','Beau','Calme','Libre','Doux','Sage','Gai','Vrai','Pur','Brun','Rose'];
    $b = ['Soleil','Nuage','Foret','Ocean','Oiseau','Fleuve','Vallee','Etoile','Colline','Prairie','Jardin','Riviere','Montagne','Lumiere'];
    $s = ['!','@','#','$','&'];
    return $a[array_rand($a)] . $b[array_rand($b)] . random_int(10, 99) . $s[array_rand($s)];
}

// ── Flags de configuration ─────────────────────────────────────
$ldapEnabled = defined('LDAP_BIND_PW') && LDAP_BIND_PW !== '';
$dsmEnabled  = defined('DSM_PASS')    && DSM_PASS    !== '';

// ── CSRF ──────────────────────────────────────────────────────
if (empty($_SESSION['users_csrf'])) {
    $_SESSION['users_csrf'] = bin2hex(random_bytes(16));
}
$csrf      = $_SESSION['users_csrf'];
$flash     = '';
$flashType = 'success';
$editUid   = null;
$editData  = null;

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ldapEnabled) {

    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $flash = 'Token CSRF invalide.'; $flashType = 'error';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            $conn = ldap_admin_conn();

            // ── Créer (via API DSM) ───────────────────────────
            if ($action === 'create') {
                $uid   = preg_replace('/[^a-z0-9._-]/', '', mb_strtolower(trim($_POST['uid'] ?? '')));
                $fname = trim($_POST['fname'] ?? '');
                $lname = trim($_POST['lname'] ?? '');
                $pass  = $_POST['password'] ?? '';
                $expire = trim($_POST['expire'] ?? '');
                $selectedGroups = (array)($_POST['groups'] ?? []);

                if (!$uid)   throw new RuntimeException('L\'identifiant est obligatoire.');
                if (!$fname) throw new RuntimeException('Le prénom est obligatoire.');
                if (!$lname) throw new RuntimeException('Le nom est obligatoire.');
                if (strlen($pass) < 6) throw new RuntimeException('Le mot de passe doit faire au moins 6 caractères.');
                if (!defined('DSM_PASS') || DSM_PASS === '') {
                    throw new RuntimeException('DSM_PASS non configuré dans config.php.');
                }

                // Date d'expiration (stagiaires) : valide le format AAAA-MM-JJ
                $expireParam = 'never';
                if ($expire !== '') {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expire)) {
                        throw new RuntimeException('Date d\'expiration invalide.');
                    }
                    $expireParam = $expire;
                }

                // 1. Créer le compte via l'API Synology DSM
                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                $dsm->createUser(
                    $uid, $pass,
                    trim("$fname $lname"),
                    $uid . '@' . (defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu'),
                    '',
                    $expireParam
                );
                $dsm->logout();

                // 2. Attendre que DSM propage l'entrée LDAP (bref délai)
                sleep(1);

                // 3. Enrichir l'entrée LDAP avec givenName / sn
                $dn = 'uid=' . ldap_escape($uid, '', LDAP_ESCAPE_DN) . ',' . LDAP_USERS_DN;
                @ldap_modify($conn, $dn, [
                    'givenName' => $fname,
                    'sn'        => $lname,
                    'cn'        => trim("$fname $lname"),
                ]);

                // 4. Groupes via LDAP
                $allGroups = ldap_get_groups($conn);
                update_groups($conn, $uid, $allGroups, $selectedGroups);

                // Stocker les identifiants en session pour la fiche imprimable
                $sheetToken = bin2hex(random_bytes(16));
                $_SESSION['sheet_' . $sheetToken] = [
                    'uid'     => $uid,
                    'fname'   => $fname,
                    'lname'   => $lname,
                    'email'   => $uid . '@' . (defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu'),
                    'password'=> $pass,
                    'groups'  => $selectedGroups,
                    'created' => time(),
                ];
                $_SESSION['users_flash'] = ["Utilisateur « $uid » créé avec succès.", 'success'];
                ldap_close($conn);
                header('Location: users.php?sheet=' . $sheetToken); exit;
            }

            // ── Modifier (nom/groupes → LDAP, mdp → DSM API) ──
            if ($action === 'edit') {
                $uid   = trim($_POST['uid'] ?? '');
                $fname = trim($_POST['fname'] ?? '');
                $lname = trim($_POST['lname'] ?? '');
                $pass  = $_POST['password'] ?? '';
                $selectedGroups = (array)($_POST['groups'] ?? []);

                if (!$uid)   throw new RuntimeException('UID manquant.');
                if (!$fname) throw new RuntimeException('Le prénom est obligatoire.');
                if (!$lname) throw new RuntimeException('Le nom est obligatoire.');

                // Nom complet via LDAP
                $dn = 'uid=' . ldap_escape($uid, '', LDAP_ESCAPE_DN) . ',' . LDAP_USERS_DN;
                @ldap_modify($conn, $dn, [
                    'cn'        => trim("$fname $lname"),
                    'givenName' => $fname,
                    'sn'        => $lname,
                ]);

                // Changement de mot de passe via DSM API (applique la politique DSM)
                if ($pass !== '') {
                    if (strlen($pass) < 6) throw new RuntimeException('Mot de passe trop court (min. 6 caractères).');
                    if (!defined('DSM_PASS') || DSM_PASS === '') {
                        throw new RuntimeException('DSM_PASS non configuré — impossible de changer le mot de passe.');
                    }
                    $dsm = new SynologyDsmApi(DSM_URL);
                    $dsm->login(DSM_USER, DSM_PASS);
                    $dsm->modifyUser($uid, ['password' => $pass]);
                    $dsm->logout();
                }

                // Groupes via LDAP
                $allGroups = ldap_get_groups($conn);
                update_groups($conn, $uid, $allGroups, $selectedGroups);

                $_SESSION['users_flash'] = ["Utilisateur « $uid » mis à jour.", 'success'];
                ldap_close($conn);
                header('Location: users.php'); exit;
            }

            // ── Supprimer (via API DSM) ───────────────────────
            if ($action === 'delete') {
                $uid = trim($_POST['uid'] ?? '');
                if (!$uid) throw new RuntimeException('UID manquant.');
                if ($uid === ($me['username'] ?? '')) {
                    throw new RuntimeException('Vous ne pouvez pas supprimer votre propre compte.');
                }
                if (!defined('DSM_PASS') || DSM_PASS === '') {
                    throw new RuntimeException('DSM_PASS non configuré dans config.php.');
                }

                // DSM API supprime le compte et son entrée LDAP automatiquement
                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                $dsm->deleteUser($uid);
                $dsm->logout();

                $_SESSION['users_flash'] = ["Utilisateur « $uid » supprimé.", 'success'];
                ldap_close($conn);
                header('Location: users.php'); exit;
            }

            // ── Désactiver / Réactiver (via API DSM) ──────────
            if ($action === 'disable' || $action === 'enable') {
                $uid = trim($_POST['uid'] ?? '');
                if (!$uid) throw new RuntimeException('UID manquant.');
                if ($action === 'disable' && $uid === ($me['username'] ?? '')) {
                    throw new RuntimeException('Vous ne pouvez pas désactiver votre propre compte.');
                }
                if (!defined('DSM_PASS') || DSM_PASS === '') {
                    throw new RuntimeException('DSM_PASS non configuré dans config.php.');
                }
                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                if ($action === 'disable') $dsm->disableUser($uid);
                else                        $dsm->enableUser($uid);
                $dsm->logout();

                $msg = $action === 'disable' ? "désactivé" : "réactivé";
                $_SESSION['users_flash'] = ["Compte « $uid » $msg.", 'success'];
                ldap_close($conn);
                header('Location: users.php'); exit;
            }

            // ── Réinitialiser le mot de passe (via API DSM) ───
            if ($action === 'reset_password') {
                $uid = trim($_POST['uid'] ?? '');
                if (!$uid) throw new RuntimeException('UID manquant.');
                if (!defined('DSM_PASS') || DSM_PASS === '') {
                    throw new RuntimeException('DSM_PASS non configuré dans config.php.');
                }

                // Génère un mot de passe mémorisable (même logique que le JS)
                $newPass = gen_memorable_password();

                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                $dsm->modifyUser($uid, ['password' => $newPass]);
                $dsm->logout();

                // Récupère prénom/nom depuis LDAP pour la fiche
                $names = ldap_get_names($conn);
                $n     = $names[$uid] ?? ['fname' => '', 'lname' => ''];

                $sheetToken = bin2hex(random_bytes(16));
                $_SESSION['sheet_' . $sheetToken] = [
                    'uid'      => $uid,
                    'fname'    => $n['fname'] ?? '',
                    'lname'    => $n['lname'] ?? '',
                    'email'    => $uid . '@' . (defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu'),
                    'password' => $newPass,
                    'groups'   => get_user_groups(ldap_get_groups($conn), $uid),
                    'created'  => time(),
                    'reset'    => true,
                ];
                $_SESSION['users_flash'] = ["Mot de passe de « $uid » réinitialisé. Imprimez la nouvelle fiche.", 'success'];
                ldap_close($conn);
                header('Location: users.php?sheet=' . $sheetToken); exit;
            }

            // ── Définir une date d'expiration (via API DSM) ───
            if ($action === 'set_expiry') {
                $uid    = trim($_POST['uid'] ?? '');
                $expire = trim($_POST['expire'] ?? '');
                if (!$uid) throw new RuntimeException('UID manquant.');
                if (!defined('DSM_PASS') || DSM_PASS === '') {
                    throw new RuntimeException('DSM_PASS non configuré dans config.php.');
                }
                $dsm = new SynologyDsmApi(DSM_URL);
                $dsm->login(DSM_USER, DSM_PASS);
                if ($expire === '') {
                    $dsm->enableUser($uid); // retire l'expiration
                    $msg = "L'expiration du compte « $uid » a été retirée.";
                } else {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expire)) {
                        throw new RuntimeException('Date d\'expiration invalide.');
                    }
                    $dsm->setUserExpiry($uid, $expire);
                    $msg = "Le compte « $uid » expirera le " . date('d/m/Y', strtotime($expire)) . ".";
                }
                $dsm->logout();
                $_SESSION['users_flash'] = [$msg, 'success'];
                ldap_close($conn);
                header('Location: users.php'); exit;
            }

            ldap_close($conn);

        } catch (RuntimeException $e) {
            $flash = $e->getMessage(); $flashType = 'error';
            // Si erreur de formulaire, repopuler
            if (in_array($action, ['create', 'edit'])) {
                $editUid  = trim($_POST['uid'] ?? '');
                $editData = $_POST;
                if ($action === 'create') $editUid = null;
            }
        }
    }
}

// Flash redirect
if (!$flash && !empty($_SESSION['users_flash'])) {
    [$flash, $flashType] = $_SESSION['users_flash'];
    unset($_SESSION['users_flash']);
}

// Charger données pour GET ?edit=uid
if (!$editData && isset($_GET['edit']) && $ldapEnabled) {
    try {
        $conn     = ldap_admin_conn();
        $editUid  = $_GET['edit'];
        $filter   = '(uid=' . ldap_escape($editUid, '', LDAP_ESCAPE_FILTER) . ')';
        $res      = ldap_search($conn, LDAP_USERS_DN, $filter, ['uid','givenname','sn'], 0, 1);
        $entries  = ldap_get_entries($conn, $res);
        if ($entries['count'] > 0) {
            $editData = [
                'uid'   => $entries[0]['uid'][0]       ?? '',
                'fname' => $entries[0]['givenname'][0]  ?? '',
                'lname' => $entries[0]['sn'][0]         ?? '',
                'groups'=> ldap_get_groups($conn),
            ];
            $editData['user_groups'] = get_user_groups($editData['groups'], $editUid);
        }
        ldap_close($conn);
    } catch (RuntimeException $e) {
        $flash = $e->getMessage(); $flashType = 'error';
    }
}

// ── Charger les données ───────────────────────────────────────
// Utilisateurs : API DSM uniquement (source de vérité)
// Groupes : LDAP (lecture seule, pour les cases à cocher du formulaire)
$users  = [];
$groups = [];
$domain = defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu';

// Groupes depuis LDAP
if ($ldapEnabled) {
    try {
        $conn   = ldap_admin_conn();
        $groups = ldap_get_groups($conn);
        ldap_close($conn);
    } catch (RuntimeException) {}
}

// Utilisateurs depuis API DSM
if ($dsmEnabled) {
    try {
        $dsm2    = new SynologyDsmApi(DSM_URL);
        $dsm2->login(DSM_USER, DSM_PASS);
        $dsmList = $dsm2->listUsers();
        $quotas  = $dsm2->getQuotas();
        $dsm2->logout();

        foreach ($dsmList as $u) {
            $uid = $u['name'] ?? '';
            if (!$uid || $uid === 'root') continue;

            // Nom : depuis le champ description (format "Prénom NOM")
            // ou depuis givenname/sn si disponibles via additional
            $desc   = trim($u['description'] ?? '');
            $parts  = $desc ? explode(' ', $desc, 2) : [];
            $fname  = ucfirst(mb_strtolower($parts[0] ?? ''));
            $lname  = mb_strtoupper($parts[1] ?? '');

            // Email : fourni par DSM ou construit
            $email  = ($u['email'] ?? '') ?: $uid . '@' . $domain;

            // Groupes : fournis par DSM si additional a fonctionné, sinon LDAP
            $grps   = $u['groups'] ?? get_user_groups($groups, $uid);

            // Statut du compte d'après le champ "expired" de DSM :
            //   "now"/true → désactivé ; "normal"/"never"/false → actif ;
            //   date → expire à cette date
            $exp = $u['expired'] ?? 'normal';
            if ($exp === true || $exp === 'now') {
                $status = 'disabled'; $expiryDate = '';
            } elseif (is_string($exp) && preg_match('/^\d{4}-\d{2}-\d{2}/', $exp)) {
                $status = 'expires'; $expiryDate = substr($exp, 0, 10);
            } else {
                $status = 'active'; $expiryDate = '';
            }

            $users[] = [
                'uid'    => $uid,
                'fname'  => $fname,
                'lname'  => $lname,
                'cn'     => $desc ?: $uid,
                'email'  => $email,
                'groups' => $grps,
                'status' => $status,
                'expiry' => $expiryDate,
                'quota'  => $quotas[$uid] ?? null,
            ];
        }

        usort($users, fn($a, $b) => strcmp($a['lname'] . $a['uid'], $b['lname'] . $b['uid']));

    } catch (RuntimeException $e) {
        $flash     = 'API DSM : ' . $e->getMessage();
        $flashType = 'error';
    }
} elseif (!$dsmEnabled) {
    $flash     = 'DSM_PASS non configuré dans config.php.';
    $flashType = 'error';
}

function adm_initials(string $fname, string $lname): string {
    return strtoupper(($fname[0] ?? '') . ($lname[0] ?? ''));
}
function adm_bytes($b): string {
    $b = (float)$b;
    if ($b <= 0) return '0 o';
    $u = ['o','Ko','Mo','Go','To']; $i = min((int)floor(log($b,1024)), 4);
    return round($b / (1024 ** $i), 1) . ' ' . $u[$i];
}

// Récupère un map [uid => {fname, lname}] depuis LDAP
// Cherche sur tout l'arbre LDAP_BASE_DN pour trouver tous les utilisateurs
// (Directory Server + comptes locaux DSM)
function ldap_get_names($conn): array
{
    $out  = [];
    $bases = array_unique([LDAP_USERS_DN, LDAP_BASE_DN]);

    foreach ($bases as $base) {
        // objectClass=inetOrgPerson couvre tous les vrais comptes utilisateurs
        foreach (['(objectClass=inetOrgPerson)', '(uid=*)'] as $filter) {
            $res = @ldap_search($conn, $base, $filter, ['uid', 'cn', 'givenname', 'sn'], 0, 500);
            if (!$res) continue;
            $e = ldap_get_entries($conn, $res);
            for ($i = 0; $i < ($e['count'] ?? 0); $i++) {
                $uid = $e[$i]['uid'][0] ?? '';
                if (!$uid || isset($out[$uid])) continue;
                $out[$uid] = [
                    'fname' => ucfirst(mb_strtolower($e[$i]['givenname'][0] ?? '')),
                    'lname' => mb_strtoupper($e[$i]['sn'][0] ?? ''),
                    'cn'    => $e[$i]['cn'][0] ?? '',
                ];
            }
        }
    }
    return $out;
}

// Liste complète via LDAP (utilisée en fallback si DSM API insuffisante)
function ldap_list_all_users($conn): array
{
    $out  = [];
    $seen = [];
    $bases   = array_unique([LDAP_USERS_DN, LDAP_BASE_DN]);
    $filters = ['(objectClass=inetOrgPerson)', '(uid=*)'];
    $domain  = defined('MAIL_DOMAIN') ? MAIL_DOMAIN : 'wipseeconnect.eu';

    foreach ($bases as $base) {
        foreach ($filters as $filter) {
            $res = @ldap_search($conn, $base, $filter,
                ['uid', 'cn', 'givenname', 'sn', 'uidnumber'], 0, 500);
            if (!$res) continue;
            $e = ldap_get_entries($conn, $res);
            for ($i = 0; $i < ($e['count'] ?? 0); $i++) {
                $uid = $e[$i]['uid'][0] ?? '';
                if (!$uid || $uid === 'root' || isset($seen[$uid])) continue;
                $seen[$uid] = true;
                $out[] = [
                    'uid'   => $uid,
                    'fname' => ucfirst(mb_strtolower($e[$i]['givenname'][0] ?? '')),
                    'lname' => mb_strtoupper($e[$i]['sn'][0] ?? ''),
                    'cn'    => $e[$i]['cn'][0] ?? $uid,
                    'email' => $uid . '@' . $domain,
                ];
            }
        }
    }
    usort($out, fn($a, $b) => strcmp($a['lname'] . $a['fname'], $b['lname'] . $b['fname']));
    return $out;
}

// Fiche imprimable disponible ?
$sheetToken = $_GET['sheet'] ?? '';
$sheetData  = ($sheetToken && isset($_SESSION['sheet_' . $sheetToken]))
    ? $_SESSION['sheet_' . $sheetToken] : null;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Utilisateurs — Admin | <?= htmlspecialchars(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Figtree:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --blue:       #0042AD;
            --blue-deep:  #00297A;
            --gold:       #F0C130;
            --gold-border:rgba(240,193,48,.4);
            --white:      #FFFFFF;
            --bg:         #F4F6FB;
            --text:       #0D1B3E;
            --text-mid:   #3A4D72;
            --text-light: #7A90BB;
            --border:     rgba(0,66,173,.12);
            --shadow:     0 4px 16px rgba(0,41,122,.1);
            --radius:     14px;
            --radius-sm:  10px;
            --green:      #16a34a;
            --red:        #dc2626;
            --tr:         0.2s cubic-bezier(0.4,0,0.2,1);
        }
        *, *::before, *::after { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:'Figtree',sans-serif; background:var(--bg); color:var(--text); min-height:100vh; }

        /* Topbar */
        .topbar { background:var(--blue-deep); padding:0 clamp(1.5rem,4vw,2.5rem); display:flex; align-items:center; justify-content:space-between; height:60px; gap:1rem; }
        .topbar-left { display:flex; align-items:center; gap:1.5rem; }
        .topbar-brand { display:flex; align-items:center; gap:.75rem; }
        .topbar-brand h1 { font-family:'Playfair Display',serif; font-size:1.125rem; font-weight:700; color:#fff; }
        .topbar-badge { background:rgba(240,193,48,.25); border:1px solid rgba(240,193,48,.5); color:#F0C130; font-size:.7rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; padding:.2rem .55rem; border-radius:999px; }
        .topbar-nav { display:flex; gap:.25rem; }
        .topbar-nav a { padding:.45rem 1rem; font-size:.8125rem; font-weight:600; color:rgba(255,255,255,.6); text-decoration:none; border-radius:8px; transition:all var(--tr); }
        .topbar-nav a:hover { color:#fff; background:rgba(255,255,255,.1); }
        .topbar-nav a.active { color:#fff; background:rgba(255,255,255,.15); }
        .btn-back { display:flex; align-items:center; gap:.4rem; color:rgba(255,255,255,.6); text-decoration:none; font-size:.8125rem; font-weight:500; transition:color var(--tr); }
        .btn-back:hover { color:#fff; }

        /* Page */
        .page { max-width:1100px; margin:0 auto; padding:2rem clamp(1rem,3vw,2rem) 4rem; }

        /* Flash */
        .flash { display:flex; align-items:center; gap:.75rem; padding:.875rem 1.25rem; border-radius:10px; margin-bottom:1.75rem; font-size:.875rem; font-weight:500; }
        .flash.success { background:#f0fdf4; color:var(--green); border:1px solid #bbf7d0; }
        .flash.error   { background:#fef2f2; color:var(--red);   border:1px solid #fecaca; }

        /* Warn LDAP */
        .ldap-warn { background:#fffbeb; border:1px solid #fde68a; border-radius:var(--radius-sm); padding:1rem 1.25rem; margin-bottom:1.75rem; font-size:.875rem; color:#92400E; }
        .ldap-warn code { background:#fef3c7; padding:.1rem .35rem; border-radius:4px; font-size:.8rem; }

        /* Toolbar */
        .toolbar { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; margin-bottom:1.5rem; }
        .toolbar-title { font-size:1rem; font-weight:700; color:var(--text); }
        .toolbar-title span { background:rgba(0,66,173,.1); color:var(--blue); font-size:.75rem; font-weight:600; padding:.15rem .5rem; border-radius:999px; margin-left:.5rem; }

        /* Buttons */
        .btn { display:inline-flex; align-items:center; gap:.4rem; padding:.55rem 1.1rem; border-radius:8px; font-family:'Figtree',sans-serif; font-size:.8125rem; font-weight:600; cursor:pointer; border:none; text-decoration:none; transition:all var(--tr); }
        .btn-primary { background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; box-shadow:0 3px 10px rgba(0,66,173,.3); }
        .btn-primary:hover { transform:translateY(-1px); box-shadow:0 5px 16px rgba(0,66,173,.4); }
        .btn-ghost   { background:var(--white); color:var(--text-mid); border:1px solid var(--border); }
        .btn-ghost:hover { background:var(--bg); }
        .btn-danger  { background:#fef2f2; color:var(--red); border:1px solid #fecaca; }
        .btn-danger:hover { background:#fee2e2; }
        .btn-sm { padding:.35rem .7rem; font-size:.75rem; }
        .btn-icon { padding:.35rem .45rem; }

        /* Form panel */
        .form-panel { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); box-shadow:var(--shadow); overflow:hidden; margin-bottom:2rem; }
        .form-panel-header { padding:1rem 1.5rem; background:linear-gradient(135deg,var(--blue-deep),var(--blue)); display:flex; align-items:center; justify-content:space-between; }
        .form-panel-header h2 { font-size:.9375rem; font-weight:700; color:#fff; }
        .form-panel-body { padding:1.5rem; }

        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:1rem 1.5rem; }
        .form-grid .full { grid-column:1 / -1; }
        @media (max-width:600px) { .form-grid { grid-template-columns:1fr; } }

        .form-group { display:flex; flex-direction:column; gap:.4rem; }
        .form-label { font-size:.75rem; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--text-mid); }
        .form-label .req { color:var(--red); }
        .form-input, .form-select {
            padding:.65rem .875rem; border:1px solid var(--border); border-radius:8px;
            font-family:'Figtree',sans-serif; font-size:.875rem; color:var(--text);
            background:var(--white); outline:none; width:100%;
            transition:border-color var(--tr), box-shadow var(--tr);
        }
        .form-input:focus, .form-select:focus { border-color:var(--blue); box-shadow:0 0 0 3px rgba(0,66,173,.1); }
        .form-input:read-only { background:var(--bg); color:var(--text-light); cursor:not-allowed; }
        .form-hint { font-size:.75rem; color:var(--text-light); }

        /* Groups checkboxes */
        .groups-grid { display:flex; flex-wrap:wrap; gap:.5rem; }
        .group-check { display:flex; align-items:center; gap:.4rem; }
        .group-check input { accent-color:var(--blue); width:14px; height:14px; cursor:pointer; }
        .group-check label { font-size:.8125rem; font-weight:500; cursor:pointer; color:var(--text-mid); }

        .form-actions { display:flex; gap:.75rem; margin-top:1.5rem; padding-top:1.25rem; border-top:1px solid var(--border); flex-wrap:wrap; align-items:center; }

        /* Users table */
        .users-table { background:var(--white); border:1px solid var(--border); border-radius:var(--radius); overflow:hidden; box-shadow:var(--shadow); }
        .users-table table { width:100%; border-collapse:collapse; }
        .users-table thead th { background:var(--bg); padding:.65rem 1rem; text-align:left; font-size:.7rem; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:var(--text-light); border-bottom:1px solid var(--border); }
        .users-table tbody tr { transition:background var(--tr); }
        .users-table tbody tr:not(:last-child) td { border-bottom:1px solid var(--border); }
        .users-table tbody tr:hover { background:#fafbff; }
        .users-table td { padding:.875rem 1rem; vertical-align:middle; }

        .u-avatar { width:36px; height:36px; border-radius:50%; background:linear-gradient(135deg,var(--blue),var(--blue-deep)); color:#fff; font-size:.7rem; font-weight:700; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
        .u-name { font-weight:600; font-size:.9rem; color:var(--text); }
        .u-uid  { font-size:.78rem; color:var(--text-light); margin-top:.1rem; font-family:monospace; }
        .u-email{ font-size:.8rem; color:var(--text-mid); }
        .group-tag { display:inline-block; background:rgba(0,66,173,.08); border:1px solid rgba(0,66,173,.15); color:var(--blue); font-size:.68rem; font-weight:700; padding:.15rem .5rem; border-radius:999px; margin:.1rem; }
        .group-tag.admin { background:rgba(240,193,48,.15); border-color:rgba(240,193,48,.4); color:#7A5A00; }
        .td-actions { display:flex; gap:.375rem; align-items:center; flex-wrap:wrap; }

        /* Badges de statut */
        .status-badge { display:inline-block; font-size:.72rem; font-weight:700; padding:.2rem .6rem; border-radius:999px; white-space:nowrap; }
        .st-active   { background:#dcfce7; color:#15803d; }
        .st-disabled { background:#fee2e2; color:#b91c1c; }
        .st-expires  { background:#fef9c3; color:#854d0e; }

        /* Modal expiration */
        .modal-overlay { position:fixed; inset:0; background:rgba(13,27,62,.45); backdrop-filter:blur(2px); display:none; align-items:center; justify-content:center; z-index:1000; }
        .modal-overlay.open { display:flex; }
        .modal { background:#fff; border-radius:var(--radius); box-shadow:0 24px 64px rgba(0,41,122,.3); width:100%; max-width:420px; overflow:hidden; animation:modalIn .2s ease both; }
        @keyframes modalIn { from{opacity:0;transform:translateY(12px) scale(.98)} to{opacity:1;transform:none} }
        .modal-header { background:linear-gradient(135deg,var(--blue-deep),var(--blue)); padding:1.1rem 1.5rem; color:#fff; font-weight:700; font-size:.95rem; }
        .modal-body { padding:1.5rem; }
        .modal-actions { display:flex; gap:.6rem; justify-content:flex-end; margin-top:1.25rem; }

        .empty-state { padding:3rem; text-align:center; color:var(--text-light); }
        .empty-state p { margin-top:.5rem; font-size:.875rem; }

        /* Password strength */
        .pw-strength { height:3px; border-radius:2px; margin-top:.35rem; background:var(--border); transition:all .3s; }
        .pw-strength div { height:100%; border-radius:2px; transition:all .3s; }

        /* Danger zone */
        .danger-zone { margin-top:2.5rem; background:#fef2f2; border:1px solid #fecaca; border-radius:var(--radius); padding:1.25rem 1.5rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:1rem; }
        .danger-zone h3 { font-size:.875rem; font-weight:700; color:var(--red); }
        .danger-zone p  { font-size:.8rem; color:#9B1C1C; margin-top:.2rem; }
    </style>
</head>
<body>

<!-- Topbar -->
<div class="topbar">
    <div class="topbar-left">
        <div class="topbar-brand">
            <h1>Portail Admin</h1>
            <span class="topbar-badge">Wipsee</span>
        </div>
        <nav class="topbar-nav">
            <a href="links.php">Liens</a>
            <a href="users.php" class="active">Utilisateurs</a>
            <a href="system.php">Supervision</a>
            <a href="security.php">Sécurité</a>
        </nav>
    </div>
    <a href="/" class="btn-back">
        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
        Retour au portail
    </a>
</div>

<div class="page">

    <?php if ($flash): ?>
    <div class="flash <?= $flashType ?>">
        <?php if ($flashType === 'success'): ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
        <?php else: ?>
        <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        <?php endif; ?>
        <?= htmlspecialchars($flash) ?>
    </div>
    <?php endif; ?>

    <?php if ($sheetData): ?>
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:1rem;
                background:linear-gradient(135deg,#00297A,#0042AD);border-radius:var(--radius);
                padding:1.25rem 1.5rem;margin-bottom:1.75rem;box-shadow:0 4px 16px rgba(0,41,122,.25)">
        <div style="display:flex;align-items:center;gap:.875rem">
            <div style="width:40px;height:40px;border-radius:50%;background:rgba(240,193,48,.25);
                        border:2px solid rgba(240,193,48,.5);display:flex;align-items:center;justify-content:center;flex-shrink:0">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#F0C130" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
            </div>
            <div>
                <p style="color:#fff;font-weight:700;font-size:.9375rem">
                    <?php $who = trim($sheetData['fname'] . ' ' . mb_strtoupper($sheetData['lname'])) ?: $sheetData['uid']; ?>
                    <?= !empty($sheetData['reset'])
                        ? 'Mot de passe de ' . htmlspecialchars($who) . ' réinitialisé'
                        : 'Compte ' . htmlspecialchars($who) . ' créé' ?>
                </p>
                <p style="color:rgba(255,255,255,.7);font-size:.8rem;margin-top:.15rem">
                    Imprimez la fiche d'accès pour la remettre à l'utilisateur
                </p>
            </div>
        </div>
        <a href="user_sheet.php?token=<?= urlencode($sheetToken) ?>" target="_blank"
           style="display:inline-flex;align-items:center;gap:.5rem;padding:.65rem 1.375rem;
                  background:#F0C130;color:#00297A;border-radius:8px;font-weight:700;
                  font-size:.875rem;text-decoration:none;flex-shrink:0;
                  box-shadow:0 3px 10px rgba(0,0,0,.2);transition:all .2s"
           onmouseover="this.style.background='#FFD95C'" onmouseout="this.style.background='#F0C130'">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
            Imprimer la fiche d'accès
        </a>
    </div>
    <?php endif; ?>

    <?php if (!$ldapEnabled || !$dsmEnabled): ?>
    <div class="ldap-warn">
        <?php if (!$ldapEnabled): ?>
        <strong>LDAP_BIND_PW manquant</strong> — nécessaire pour lire l'annuaire et gérer les groupes.<br>
        <?php endif; ?>
        <?php if (!$dsmEnabled): ?>
        <strong>DSM_PASS manquant</strong> — nécessaire pour créer/modifier/supprimer des comptes.<br>
        Renseignez <code>DSM_USER</code> et <code>DSM_PASS</code> dans <code>config.php</code>
        (compte administrateur DSM, ex : <code>admin</code>).
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ═══ Formulaire créer / modifier ═══ -->
    <?php
    $isEdit    = ($editData !== null && isset($editData['uid']) && $editData['uid'] !== '');
    $formTitle = $isEdit ? 'Modifier l\'utilisateur' : 'Créer un utilisateur';
    $formAction= $isEdit ? 'edit' : 'create';
    $f = [
        'uid'   => $editData['uid']   ?? '',
        'fname' => $editData['fname'] ?? '',
        'lname' => $editData['lname'] ?? '',
    ];
    $fGroups = $editData['user_groups'] ?? ($editData['groups'] ?? []);
    if (is_array($fGroups) && isset($fGroups[0]) && is_array($fGroups[0])) {
        // c'est la liste complète des groupes, pas les groupes de l'user
        $fGroups = get_user_groups($groups, $f['uid']);
    }
    ?>
    <div class="form-panel" id="form-panel">
        <div class="form-panel-header">
            <h2 id="form-title"><?= $formTitle ?></h2>
            <?php if (!$isEdit): ?>
            <button type="button" class="btn btn-ghost btn-sm" id="form-toggle" onclick="toggleForm()" style="color:#fff;border-color:rgba(255,255,255,.3);background:rgba(255,255,255,.1)">
                <span id="form-toggle-label">Masquer</span>
            </button>
            <?php else: ?>
            <a href="users.php" class="btn btn-ghost btn-sm" style="color:#fff;border-color:rgba(255,255,255,.3);background:rgba(255,255,255,.1)">Annuler</a>
            <?php endif; ?>
        </div>

        <div id="form-body" <?= (!$isEdit && !($flash && $flashType === 'error' && isset($_POST['action']))) ? 'style="display:none"' : '' ?>>
        <?php if ($ldapEnabled): ?>
        <div class="form-panel-body">
            <form method="POST" action="users.php">
                <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="<?= $formAction ?>">

                <div class="form-grid">

                    <div class="form-group">
                        <label class="form-label">Identifiant (uid) <span class="req">*</span></label>
                        <input class="form-input" type="text" name="uid" required
                               value="<?= htmlspecialchars($f['uid']) ?>"
                               <?= $isEdit ? 'readonly' : 'pattern="[a-z0-9._-]+" title="Minuscules, chiffres, . _ - uniquement"' ?>
                               placeholder="ex : maxence">
                        <?php if (!$isEdit): ?>
                        <p class="form-hint">Minuscules, chiffres, points et tirets. Email : identifiant@<?= htmlspecialchars(MAIL_DOMAIN) ?></p>
                        <?php else: ?>
                        <p class="form-hint">Email : <?= htmlspecialchars($f['uid']) ?>@<?= htmlspecialchars(MAIL_DOMAIN) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Mot de passe <?= $isEdit ? '' : '<span class="req">*</span>' ?></label>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <div style="position:relative;flex:1">
                                <input class="form-input" type="text" name="password" id="pw-field"
                                       <?= $isEdit ? '' : 'required' ?>
                                       placeholder="<?= $isEdit ? 'Laisser vide pour ne pas changer' : 'Cliquez sur Suggérer →' ?>"
                                       autocomplete="new-password" style="padding-right:2.5rem">
                                <button type="button" id="pw-toggle" onclick="togglePwVisibility()"
                                        title="Afficher / masquer"
                                        style="position:absolute;right:.625rem;top:50%;transform:translateY(-50%);
                                               background:none;border:none;cursor:pointer;color:var(--text-light);padding:0;line-height:1">
                                    <svg xmlns="http://www.w3.org/2000/svg" id="pw-eye" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                </button>
                            </div>
                            <button type="button" onclick="suggestPassword()"
                                    style="display:flex;align-items:center;gap:.375rem;padding:.65rem 1rem;
                                           background:var(--gold-bg,rgba(240,193,48,.1));border:1px solid var(--gold-border,rgba(240,193,48,.4));
                                           border-radius:8px;font-family:'Figtree',sans-serif;font-size:.8rem;
                                           font-weight:600;color:#7A5A00;cursor:pointer;white-space:nowrap;transition:all .2s"
                                    onmouseover="this.style.background='rgba(240,193,48,.2)'"
                                    onmouseout="this.style.background='rgba(240,193,48,.1)'">
                                <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>
                                Suggérer
                            </button>
                        </div>
                        <div class="pw-strength" style="margin-top:.35rem"><div id="pw-bar" style="width:0;background:#e5e7eb;height:3px;border-radius:2px;transition:all .3s"></div></div>
                        <p class="form-hint" id="pw-hint" style="margin-top:.3rem">
                            <?= $isEdit ? 'Laisser vide pour conserver le mot de passe actuel.' : 'Le mot de passe sera affiché sur la fiche imprimable.' ?>
                        </p>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Prénom <span class="req">*</span></label>
                        <input class="form-input" type="text" name="fname" required
                               value="<?= htmlspecialchars($f['fname']) ?>" placeholder="ex : Maxence">
                    </div>

                    <div class="form-group">
                        <label class="form-label">Nom <span class="req">*</span></label>
                        <input class="form-input" type="text" name="lname" required
                               value="<?= htmlspecialchars($f['lname']) ?>" placeholder="ex : LEBRUN">
                    </div>

                    <?php if (!$isEdit): ?>
                    <div class="form-group full">
                        <label class="form-label">Date d'expiration <span style="font-weight:400;text-transform:none;color:var(--text-light)">(facultatif — idéal pour les stagiaires)</span></label>
                        <input class="form-input" type="date" name="expire"
                               value="<?= htmlspecialchars($f['expire'] ?? '') ?>"
                               min="<?= date('Y-m-d', strtotime('+1 day')) ?>">
                        <p class="form-hint">Laissez vide pour un compte permanent. Sinon, le compte se désactivera automatiquement à cette date.</p>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($groups)): ?>
                    <div class="form-group full">
                        <label class="form-label">Groupes</label>
                        <div class="groups-grid">
                            <?php foreach ($groups as $g): ?>
                            <div class="group-check">
                                <input type="checkbox" name="groups[]"
                                       id="grp-<?= htmlspecialchars($g['cn']) ?>"
                                       value="<?= htmlspecialchars($g['cn']) ?>"
                                       <?= in_array($g['cn'], (array)$fGroups, true) ? 'checked' : '' ?>>
                                <label for="grp-<?= htmlspecialchars($g['cn']) ?>"><?= htmlspecialchars($g['cn']) ?></label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        <?= $isEdit ? 'Enregistrer' : 'Créer l\'utilisateur' ?>
                    </button>
                    <?php if ($isEdit): ?>
                    <a href="users.php" class="btn btn-ghost">Annuler</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <?php else: ?>
        <div class="form-panel-body" style="color:var(--text-light);font-size:.875rem;padding:2rem;text-align:center">
            Configurez <code>LDAP_BIND_PW</code> dans <code>config.php</code> pour activer cette fonctionnalité.
        </div>
        <?php endif; ?>
        </div>
    </div>

    <!-- ═══ Liste des utilisateurs ═══ -->
    <div class="toolbar">
        <div class="toolbar-title">
            Comptes SSO
            <span><?= count($users) ?></span>
        </div>
        <div style="display:flex;gap:.625rem">
            <?php if (!$isEdit): ?>
            <button type="button" class="btn btn-primary" onclick="openForm()">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Créer un compte
            </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="users-table">
        <?php if (empty($users)): ?>
        <div class="empty-state">
            <svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" style="color:var(--text-light)"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg>
            <p><?= $ldapEnabled ? 'Aucun utilisateur trouvé.' : 'LDAP non configuré.' ?></p>
        </div>
        <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Utilisateur</th>
                    <th>Statut</th>
                    <th>Groupes</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
            <tr>
                <td>
                    <div style="display:flex;align-items:center;gap:.75rem">
                        <div class="u-avatar"><?= htmlspecialchars(adm_initials($u['fname'], $u['lname'])) ?></div>
                        <div>
                            <div class="u-name"><?= htmlspecialchars(trim($u['fname'] . ' ' . $u['lname']) ?: $u['uid']) ?></div>
                            <div class="u-uid"><?= htmlspecialchars($u['uid']) ?></div>
                        </div>
                    </div>
                </td>
                <td>
                    <?php
                    $st = $u['status'] ?? 'active';
                    if ($st === 'disabled'): ?>
                        <span class="status-badge st-disabled">● Désactivé</span>
                    <?php elseif ($st === 'expires'):
                        $isPast = $u['expiry'] && strtotime($u['expiry']) < time();
                    ?>
                        <span class="status-badge <?= $isPast ? 'st-disabled' : 'st-expires' ?>">
                            <?= $isPast ? '● Expiré' : '● Expire le ' . date('d/m/Y', strtotime($u['expiry'])) ?>
                        </span>
                    <?php else: ?>
                        <span class="status-badge st-active">● Actif</span>
                    <?php endif; ?>
                    <div style="font-size:.72rem;color:var(--text-light);margin-top:.3rem"><?= htmlspecialchars($u['email']) ?></div>
                    <?php if (!empty($u['quota'])):
                        $qu = $u['quota']['used'] ?? 0; $ql = $u['quota']['limit'] ?? 0;
                        $qp = $ql > 0 ? min(100, round($qu / $ql * 100)) : 0;
                    ?>
                    <div style="font-size:.7rem;color:var(--text-light);margin-top:.25rem" title="Espace de stockage">
                        💾 <?= adm_bytes($qu) ?><?= $ql > 0 ? ' / ' . adm_bytes($ql) . " ($qp%)" : '' ?>
                    </div>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (empty($u['groups'])): ?>
                    <span style="color:var(--text-light);font-size:.8rem">—</span>
                    <?php else: ?>
                    <?php foreach ($u['groups'] as $g): ?>
                    <span class="group-tag <?= in_array($g, ['administrators','admin'], true) ? 'admin' : '' ?>">
                        <?= htmlspecialchars($g) ?>
                    </span>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </td>
                <td class="td-actions">
                    <a href="users.php?edit=<?= urlencode($u['uid']) ?>" class="btn btn-ghost btn-sm">
                        <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                        Modifier
                    </a>

                    <!-- Expiration -->
                    <button type="button" class="btn btn-ghost btn-sm"
                            onclick="openExpiry('<?= htmlspecialchars(addslashes($u['uid'])) ?>', '<?= htmlspecialchars($u['expiry'] ?? '') ?>')"
                            title="Définir une date d'expiration">
                        <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        Expiration
                    </button>

                    <?php if ($u['uid'] !== ($me['username'] ?? '')): ?>
                    <!-- Activer / Désactiver -->
                    <form method="POST" style="display:inline">
                        <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="<?= ($u['status'] ?? 'active') === 'disabled' ? 'enable' : 'disable' ?>">
                        <input type="hidden" name="uid"    value="<?= htmlspecialchars($u['uid']) ?>">
                        <?php if (($u['status'] ?? 'active') === 'disabled'): ?>
                        <button type="submit" class="btn btn-sm" style="background:#dcfce7;color:#15803d;border:1px solid #bbf7d0">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M22 11.08V12a10 10 0 11-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            Réactiver
                        </button>
                        <?php else: ?>
                        <button type="submit" class="btn btn-sm" style="background:#fef9c3;color:#854d0e;border:1px solid #fde68a"
                                onclick="return confirm('Désactiver le compte « <?= addslashes(htmlspecialchars($u['uid'])) ?> » ?\nIl ne pourra plus se connecter mais ses données sont conservées.')">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
                            Désactiver
                        </button>
                        <?php endif; ?>
                    </form>

                    <!-- Réinitialiser le mot de passe -->
                    <form method="POST" style="display:inline"
                          onsubmit="return confirm('Réinitialiser le mot de passe de « <?= addslashes(htmlspecialchars($u['uid'])) ?> » ?\nUne nouvelle fiche imprimable sera générée.')">
                        <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="uid"    value="<?= htmlspecialchars($u['uid']) ?>">
                        <button type="submit" class="btn btn-ghost btn-sm" title="Générer un nouveau mot de passe">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>
                            Mot de passe
                        </button>
                    </form>

                    <!-- Supprimer -->
                    <form method="POST" style="display:inline"
                          onsubmit="return confirm('Supprimer le compte « <?= addslashes(htmlspecialchars($u['uid'])) ?> » ?\n\nCette action est irréversible.')">
                        <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="uid"    value="<?= htmlspecialchars($u['uid']) ?>">
                        <button type="submit" class="btn btn-danger btn-sm">
                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4h6v2"/></svg>
                            Supprimer
                        </button>
                    </form>
                    <?php else: ?>
                    <span style="font-size:.75rem;color:var(--text-light);padding:.35rem .5rem">(vous)</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

</div><!-- /page -->

<!-- Modale : date d'expiration -->
<div class="modal-overlay" id="expiry-modal">
    <div class="modal">
        <div class="modal-header">Date d'expiration du compte</div>
        <div class="modal-body">
            <form method="POST" action="users.php">
                <input type="hidden" name="csrf"   value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="set_expiry">
                <input type="hidden" name="uid"    id="expiry-uid">
                <p style="font-size:.875rem;color:var(--text-mid);margin-bottom:1rem">
                    Le compte <strong id="expiry-name"></strong> sera automatiquement
                    désactivé à la date choisie. Laissez vide pour un compte permanent.
                </p>
                <input class="form-input" type="date" name="expire" id="expiry-date"
                       min="<?= date('Y-m-d', strtotime('+1 day')) ?>" style="width:100%">
                <div class="modal-actions">
                    <button type="button" class="btn btn-ghost" onclick="closeExpiry()">Annuler</button>
                    <button type="submit" class="btn btn-primary">Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// ── Modale expiration ────────────────────────────────────────
function openExpiry(uid, current) {
    document.getElementById('expiry-uid').value  = uid;
    document.getElementById('expiry-name').textContent = uid;
    document.getElementById('expiry-date').value  = current || '';
    document.getElementById('expiry-modal').classList.add('open');
}
function closeExpiry() {
    document.getElementById('expiry-modal').classList.remove('open');
}
document.getElementById('expiry-modal')?.addEventListener('click', e => {
    if (e.target.id === 'expiry-modal') closeExpiry();
});

// ── Formulaire toggle ────────────────────────────────────────
function toggleForm() {
    const body  = document.getElementById('form-body');
    const label = document.getElementById('form-toggle-label');
    const open  = body.style.display === 'none';
    body.style.display = open ? 'block' : 'none';
    if (label) label.textContent = open ? 'Masquer' : 'Afficher';
}
function openForm() {
    document.getElementById('form-body').style.display = 'block';
    document.getElementById('form-panel')?.scrollIntoView({ behavior:'smooth', block:'start' });
}

// ── Générateur de mot de passe mémorisable ───────────────────
const MOTS_A = ['Bleu','Vert','Clair','Grand','Vif','Fort','Beau','Calme',
                'Libre','Doux','Sage','Gai','Vrai','Pur','Brun','Rose'];
const MOTS_B = ['Soleil','Nuage','Foret','Ocean','Oiseau','Fleuve','Vallee',
                'Etoile','Colline','Prairie','Jardin','Riviere','Montagne','Lumiere'];
const SYMBOLES = ['!','@','#','$','&'];

function suggestPassword() {
    const a   = MOTS_A[Math.floor(Math.random() * MOTS_A.length)];
    const b   = MOTS_B[Math.floor(Math.random() * MOTS_B.length)];
    const num = Math.floor(Math.random() * 90) + 10; // 10–99
    const sym = SYMBOLES[Math.floor(Math.random() * SYMBOLES.length)];
    const pw  = a + b + num + sym;                   // ex : CalmePrairie37!
    const field = document.getElementById('pw-field');
    if (field) {
        field.type  = 'text'; // rendre visible
        field.value = pw;
        field.dispatchEvent(new Event('input'));
        field.focus();
        field.select();
    }
}

// ── Afficher / masquer le mot de passe ───────────────────────
function togglePwVisibility() {
    const f = document.getElementById('pw-field');
    if (!f) return;
    f.type = f.type === 'password' ? 'text' : 'password';
}

// ── Indicateur de force ──────────────────────────────────────
const pwField = document.getElementById('pw-field');
const pwBar   = document.getElementById('pw-bar');
const pwHint  = document.getElementById('pw-hint');
if (pwField) {
    pwField.addEventListener('input', () => {
        const v = pwField.value;
        let score = 0;
        if (v.length >= 6)  score++;
        if (v.length >= 10) score++;
        if (/[A-Z]/.test(v)) score++;
        if (/[0-9]/.test(v)) score++;
        if (/[^A-Za-z0-9]/.test(v)) score++;
        const pct   = Math.min(score * 20, 100);
        const color = score <= 1 ? '#dc2626' : score <= 3 ? '#f59e0b' : '#16a34a';
        const label = score <= 1 ? 'Faible' : score <= 3 ? 'Moyen' : 'Fort';
        if (pwBar) { pwBar.style.width = pct + '%'; pwBar.style.background = color; }
        if (pwHint && v) pwHint.textContent = 'Force : ' + label + (score >= 4 ? ' ✓' : '');
        else if (pwHint && !v) pwHint.textContent = '';
    });
}
</script>
</body>
</html>
