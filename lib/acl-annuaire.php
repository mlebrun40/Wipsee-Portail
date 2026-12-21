<?php
// ============================================================
//  Droits d'accès — lecture de l'annuaire Keycloak (page /admin/acces.php)
//
//  Avec le client « portail-wipsee-annuaire » (lecture seule : view-users + query-groups) :
//  groupes (→ rôles groupe:<slug>, même règle que la synchro Google), personnes, unité organisationnelle
//  (attribut google_org_unit → ou:<slug>), administrateur Google (google_is_admin → admin, google-admin).
//  Sert à proposer les groupes, à lister « qui a ce droit » et à « voir le portail comme » une personne.
//  Cache 1 h : data/acl-annuaire.json (repli sur le cache si Keycloak ne répond pas).
// ============================================================

require_once __DIR__ . '/newsletters.php';   // nl_http, nl_keycloak_admin

/** Même transformation que slugify() de synchro-google-keycloak-wipsee. */
function acl_slug(string $t): string
{
    $s = preg_replace('/[^\x00-\x7F]/', '', \Normalizer::normalize($t, \Normalizer::FORM_KD) ?: $t);   // NFKD puis ASCII seul
    $s = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', (string) $s), '-'));
    return $s !== '' ? $s : 'autre';
}

function acl_annuaire_fichier(): string
{
    return dirname(__DIR__) . '/data/acl-annuaire.json';
}

/** Annuaire : ['groupes' => [role => nom], 'personnes' => [email => [email, nom, roles[], groupes[]]], 'le' => date]. */
function acl_annuaire(bool $forcer = false, ?string &$erreur = null): array
{
    $f = acl_annuaire_fichier();
    $cache = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!$forcer && is_array($cache) && time() - filemtime($f) < 3600) {
        return $cache;
    }
    try {
        [$admin, $h] = nl_keycloak_admin();
        $groupes = [];
        $aplat = function (array $liste) use (&$aplat, &$groupes) {
            foreach ($liste as $g) {
                $groupes[] = $g;
                if (!empty($g['subGroups'])) {
                    $aplat($g['subGroups']);
                }
            }
        };
        $aplat(nl_http('GET', $admin . '/groups?max=1000&briefRepresentation=true', null, $h));
        $personnes = [];
        foreach (nl_http('GET', $admin . '/users?max=2000&briefRepresentation=false', null, $h, 25) as $u) {
            $email = mb_strtolower(trim((string) ($u['email'] ?? '')));
            if ($email === '' || empty($u['enabled'])) {
                continue;
            }
            $roles = [];
            $ou = (string) ($u['attributes']['google_org_unit'][0] ?? '');
            if ($ou !== '' && $ou !== '/') {
                $roles[] = 'ou:' . acl_slug(ltrim($ou, '/'));
            }
            if (($u['attributes']['google_is_admin'][0] ?? '') === 'true') {
                array_push($roles, 'admin', 'google-admin');
            }
            $personnes[$email] = [
                'email'   => $email,
                'nom'     => trim(($u['firstName'] ?? '') . ' ' . ($u['lastName'] ?? '')) ?: $email,
                'roles'   => $roles,
                'groupes' => [],
            ];
        }
        $tableGroupes = [];
        foreach ($groupes as $g) {
            $role = 'groupe:' . acl_slug((string) $g['name']);
            $tableGroupes[$role] = (string) $g['name'];
            foreach (nl_http('GET', $admin . '/groups/' . rawurlencode($g['id']) . '/members?max=2000&briefRepresentation=true', null, $h) as $m) {
                $email = mb_strtolower(trim((string) ($m['email'] ?? '')));
                if (isset($personnes[$email])) {
                    $personnes[$email]['roles'][] = $role;
                    $personnes[$email]['groupes'][] = (string) $g['name'];
                }
            }
        }
        ksort($tableGroupes);
        uasort($personnes, fn ($a, $b) => strcoll($a['nom'], $b['nom']));
        $data = ['groupes' => $tableGroupes, 'personnes' => $personnes, 'le' => date('Y-m-d H:i')];
        @file_put_contents($f, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        return $data;
    } catch (Throwable $e) {
        $erreur = $e->getMessage();
        return is_array($cache) ? $cache : ['groupes' => [], 'personnes' => [], 'le' => null];
    }
}

/** Utilisateur « simulé » à partir d'une personne de l'annuaire (même forme que la session du portail). */
function acl_utilisateur_annuaire(array $p): array
{
    $parts = explode(' ', $p['nom'], 2);
    return ['email' => $p['email'], 'firstname' => $parts[0], 'lastname' => $parts[1] ?? '', 'roles' => $p['roles'], 'groups' => $p['groupes']];
}

/** Ce que voit / peut faire un utilisateur : entrées de barre, tuiles, permissions. */
function acl_ce_que_voit(array $u): array
{
    $perms = [];
    foreach (acl_permissions() as $k => $p) {
        $perms[$k] = acl_autorise($k, $u);
    }
    return [
        'admin'  => portal_is_admin($u),
        'barre'  => array_values(array_map(fn ($it) => $it['label'], array_filter(portal_load_nav(), fn ($it) => portal_nav_visible($it, $u)))),
        'tuiles' => array_values(array_map(fn ($l) => $l['label'], portal_links_visibles($u))),
        'tuiles_total' => count(portal_load_links()),
        'droits' => $perms,
    ];
}

/** Personnes de l'annuaire qui ont une permission (ou voient une tuile / entrée). */
function acl_qui(array $regle, array $annuaire): array
{
    return array_values(array_filter($annuaire['personnes'], fn ($p) => acl_regle_ok($regle, acl_utilisateur_annuaire($p))));
}
