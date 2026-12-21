<?php
// ============================================================
//  Droits d'accès du portail (ACL) — v2.8.0, 21/12/2026
//
//  Une règle = qui a le droit :
//    ['mode' => 'tous'   ]  toute personne connectée
//    ['mode' => 'admins' ]  administrateurs du portail seulement
//    ['mode' => 'liste', 'roles' => ['groupe:xxx', 'ou:yyy'], 'emails' => ['prenom.nom@…']]
//  Les administrateurs du portail ont toujours tous les droits (ADMIN_ROLES / ADMIN_EMAILS de config.php,
//  volontairement non modifiables depuis l'interface : impossible de s'enfermer dehors).
//
//  Permissions des modules : réglées dans /admin/acces.php (data/acl.json) ; sans réglage, valeurs de
//  config.php (DOCS_EDITEURS_ROLES, NEWSLETTERS_*_ROLES, BADGES_GESTION_ROLES, DEMANDES_GESTION_ROLES).
//  Les tuiles de la grille et les entrées de la barre portent leur propre règle de visibilité.
// ============================================================

/** Catalogue des permissions, par module. */
function acl_permissions(): array
{
    $liste = fn (array $roles) => $roles ? ['mode' => 'liste', 'roles' => $roles, 'emails' => []] : ['mode' => 'tous'];
    return [
        'docs.lire' => [
            'module' => 'Documents', 'libelle' => 'Consulter la base documentaire',
            'aide'   => 'Voir l’onglet Documents et lire les fiches « Toute l’équipe ». Les fiches « Administration seulement » restent réservées aux rédacteurs.',
            'defaut' => ['mode' => 'tous'],
        ],
        'docs.ecrire' => [
            'module' => 'Documents', 'libelle' => 'Rédiger les fiches',
            'aide'   => 'Créer, modifier, supprimer des fiches et lire les fiches « Administration seulement ».',
            'defaut' => $liste(defined('DOCS_EDITEURS_ROLES') ? DOCS_EDITEURS_ROLES : ['groupe:administration']),
        ],
        'newsletters.contribuer' => [
            'module' => 'Newsletters', 'libelle' => 'Contribuer aux newsletters',
            'aide'   => 'Voir l’onglet Newsletters, déposer textes, photos et liens dans une édition ouverte (et modifier les siens).',
            'defaut' => $liste(defined('NEWSLETTERS_CONTRIBUTEURS_ROLES') ? NEWSLETTERS_CONTRIBUTEURS_ROLES : []),
        ],
        'newsletters.gerer' => [
            'module' => 'Newsletters', 'libelle' => 'Gérer les newsletters',
            'aide'   => 'Ouvrir et clôturer les éditions, relancer l’équipe par mail, générer la WIPS’NEWS et la relire.',
            'defaut' => $liste(defined('NEWSLETTERS_GESTION_ROLES') ? NEWSLETTERS_GESTION_ROLES : ['groupe:administration']),
        ],
        'badges.gerer' => [
            'module' => 'Badges', 'libelle' => 'Gérer les badges numériques',
            'aide'   => 'Voir l’onglet Badges : catalogue, attribution, historique, révocation.',
            'defaut' => $liste(defined('BADGES_GESTION_ROLES') ? BADGES_GESTION_ROLES : ['groupe:administration', 'groupe:coordinateurs']),
        ],
        'demandes.traiter' => [
            'module' => 'Demandes du public', 'libelle' => 'Traiter les demandes de RDV et les candidatures',
            'aide'   => 'Voir l’onglet Demandes : demandes de rendez-vous et candidatures reçues par les pages publiques /rdv/ et /candidature/, documents déposés, réponses par mail, export, projets de mobilité.',
            'defaut' => $liste(defined('DEMANDES_GESTION_ROLES') ? DEMANDES_GESTION_ROLES : ['groupe:administration', 'groupe:coordinateurs']),
        ],
    ];
}

function acl_fichier(): string
{
    return dirname(__DIR__) . '/data/acl.json';
}

/** Réglages enregistrés (permission → règle). Mémorisés pour la requête. */
function acl_reglages(bool $recharger = false): array
{
    static $cache = null;
    if ($cache === null || $recharger) {
        $j = is_file(acl_fichier()) ? json_decode((string) file_get_contents(acl_fichier()), true) : null;
        $cache = is_array($j) ? $j : [];
    }
    return $cache;
}

function acl_normaliser(array $r): array
{
    $mode = in_array($r['mode'] ?? '', ['tous', 'admins', 'liste'], true) ? $r['mode'] : 'tous';
    $roles = array_values(array_unique(array_filter(array_map(fn ($x) => mb_strtolower(trim((string) $x)), (array) ($r['roles'] ?? [])), fn ($x) => $x !== '')));
    $emails = array_values(array_unique(array_filter(array_map(fn ($x) => mb_strtolower(trim((string) $x)), (array) ($r['emails'] ?? [])), fn ($x) => filter_var($x, FILTER_VALIDATE_EMAIL))));
    if ($mode === 'liste' && !$roles && !$emails) {
        $mode = 'admins';   // liste vide = personne d'autre que les admins
    }
    return $mode === 'liste' ? ['mode' => 'liste', 'roles' => $roles, 'emails' => $emails] : ['mode' => $mode];
}

/** Règle en vigueur pour une permission (réglage, sinon valeur par défaut issue de config.php). */
function acl_regle(string $perm): array
{
    $p = acl_permissions()[$perm] ?? null;
    if (!$p) {
        return ['mode' => 'admins'];
    }
    $r = acl_reglages()[$perm] ?? null;
    return acl_normaliser(is_array($r) ? $r : $p['defaut']);
}

function acl_regle_personnalisee(string $perm): bool
{
    return isset(acl_reglages()[$perm]);
}

function acl_enregistrer(string $perm, ?array $regle): bool
{
    if (!isset(acl_permissions()[$perm])) {
        return false;
    }
    $tout = acl_reglages(true);
    if ($regle === null) {
        unset($tout[$perm]);   // retour à la valeur par défaut
    } else {
        $tout[$perm] = acl_normaliser($regle);
    }
    $f = acl_fichier();
    if (!is_dir(dirname($f))) {
        @mkdir(dirname($f), 0750, true);
    }
    $ok = file_put_contents($f, json_encode($tout, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
    acl_reglages(true);
    return $ok;
}

/** Rôles et groupes de l'utilisateur, en minuscules. */
function acl_roles_utilisateur(array $user): array
{
    return array_map(fn ($x) => mb_strtolower((string) $x), array_merge((array) ($user['roles'] ?? []), (array) ($user['groups'] ?? [])));
}

/** La règle laisse-t-elle passer cet utilisateur ? (admins toujours) */
function acl_regle_ok(array $r, ?array $user): bool
{
    if (!$user) {
        return false;
    }
    if (portal_is_admin($user)) {
        return true;
    }
    $r = acl_normaliser($r);
    if ($r['mode'] === 'tous') {
        return true;
    }
    if ($r['mode'] === 'admins') {
        return false;
    }
    return (bool) array_intersect($r['roles'], acl_roles_utilisateur($user))
        || in_array(mb_strtolower((string) ($user['email'] ?? '')), $r['emails'], true);
}

function acl_autorise(string $perm, ?array $user): bool
{
    return acl_regle_ok(acl_regle($perm), $user);
}

/** Résumé lisible d'une règle. */
function acl_resume(array $r): string
{
    $r = acl_normaliser($r);
    if ($r['mode'] === 'tous') {
        return 'Toute l’équipe connectée';
    }
    if ($r['mode'] === 'admins') {
        return 'Admins du portail seulement';
    }
    return implode(', ', array_merge($r['roles'], $r['emails']));
}

/** Règle de visibilité d'une tuile ou d'une entrée de barre (champs visible_pour / roles / emails). */
function acl_regle_visibilite(array $it): array
{
    $vp = $it['visible_pour'] ?? 'tous';
    return acl_normaliser(['mode' => $vp === 'roles' ? 'liste' : $vp, 'roles' => $it['roles'] ?? [], 'emails' => $it['emails'] ?? []]);
}

/** Page « accès refusé » complète (avec l'en-tête du portail), puis arrêt. */
function portal_acces_refuse(array $user, string $quoi): never
{
    http_response_code(403);
    portal_render_head('Accès réservé');
    echo '<body>';
    portal_render_header($user, '');
    echo '<main class="wp-main"><div class="wip-alert wip-alert--avertissement" role="alert" style="max-width:720px;margin:40px auto;"><div class="wip-alert__body">'
        . '<p class="wip-alert__text" style="font-weight:700;">Accès réservé</p>'
        . '<p class="wip-alert__text">' . htmlspecialchars($quoi) . ' n’est pas ouvert à votre compte. Si vous pensez en avoir besoin, demandez-le à un administrateur du portail.</p>'
        . '<p class="wip-alert__text"><a href="/equipe/">Retour aux applications</a></p></div></div></main>';
    portal_render_footer();
    echo '</body></html>';
    exit;
}
