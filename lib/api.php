<?php
// ============================================================
//  API JSON du portail — /api/v1/ (v2.7.0, 21/12/2026)
//
//  Pensée pour être branchée telle quelle derrière un serveur MCP (outils = routes ci-dessous) ou tout
//  autre client. Mêmes droits que l'interface web.
//
//  Authentification :
//   - « Authorization: Bearer <jeton d'accès Keycloak> » (royaume wipsee-interne) : signature RS256 vérifiée
//     (JWKS), émetteur, expiration, et client émetteur (azp) dans API_CLIENTS_AUTORISES.
//     → toutes les routes (lecture et écriture). C'est le mode prévu pour un MCP (OAuth via Keycloak).
//   - Session du portail (cookie) : lecture seule (GET), pour l'usage depuis le navigateur.
//
//  Réponses : JSON { ...données } ou { erreur: "…" } avec le code HTTP adapté.
//  Description complète : GET /api/v1/openapi.json
// ============================================================

require_once __DIR__ . '/newsletters.php';
require_once dirname(__DIR__) . '/sso/oidc.php';

function api_repondre(int $code, $donnees): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function api_erreur(int $code, string $message): never
{
    api_repondre($code, ['erreur' => $message]);
}

function api_clients_autorises(): array
{
    return defined('API_CLIENTS_AUTORISES') ? API_CLIENTS_AUTORISES : [OIDC_CLIENT_ID, 'portail-wipsee-mcp'];
}

/** Utilisateur de la requête : [utilisateur, 'jeton'|'session'] ou null. */
function api_utilisateur(): ?array
{
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        try {
            $c = oidc_decode_and_verify_jwt($m[1], false);
        } catch (Throwable $ex) {
            api_erreur(401, 'Jeton refusé : ' . $ex->getMessage());
        }
        if (!in_array((string) ($c['azp'] ?? ''), api_clients_autorises(), true)) {
            api_erreur(401, 'Jeton émis pour un client non autorisé (' . ($c['azp'] ?? '?') . ').');
        }
        if (empty($c['email'])) {
            api_erreur(401, 'Jeton sans adresse e-mail (ajoutez le scope « email »).');
        }
        $groups = $c['groups'] ?? [];
        return [[
            'sub'       => (string) ($c['sub'] ?? ''),
            'email'     => mb_strtolower((string) $c['email']),
            'firstname' => (string) ($c['given_name'] ?? ''),
            'lastname'  => (string) ($c['family_name'] ?? ''),
            'roles'     => oidc_extract_roles($c, []),
            'groups'    => is_array($groups) ? array_values(array_map('strval', $groups)) : [],
        ], 'jeton'];
    }
    portal_start_session();
    $u = portal_user();
    session_write_close();
    return $u ? [$u, 'session'] : null;
}

/** Corps JSON de la requête. */
function api_corps(): array
{
    $j = json_decode((string) file_get_contents('php://input', false, null, 0, 40_000_000), true);
    return is_array($j) ? $j : [];
}

// ── Représentations ──────────────────────────────────────────

function api_edition(array $e, bool $detail, array $user): array
{
    $r = [
        'id'          => (int) $e['id'],
        'mois'        => $e['mois'],
        'titre'       => nl_edition_titre($e),
        'titre_saisi' => $e['titre'],
        'statut'      => $e['statut'],
        'date_limite' => $e['date_limite'],
        'consignes'   => $e['consignes'],
        'url'         => nl_url_edition((int) $e['id']),
        'modifiable_par_moi' => nl_edition_modifiable($e, $user),
    ];
    foreach (['nb_projets', 'nb_elements', 'nb_auteurs'] as $k) {
        if (isset($e[$k])) {
            $r[$k] = (int) $e[$k];
        }
    }
    if ($detail) {
        $r['rappel_envoye_le'] = $e['rappel_envoye_le'] ?? null;
        $r['date_rappel'] = nl_date_rappel($e);
        $r['projets_sans_photo'] = nl_projets_sans_photo((int) $e['id']);
        $r['projets'] = array_map(fn ($p) => [
            'id'       => (int) $p['id'],
            'nom'      => $p['nom'],
            'ordre'    => (int) $p['ordre'],
            'elements' => array_map(fn ($x) => api_element($x, $e, $user), $p['elements']),
        ], nl_projets((int) $e['id']));
        $r['generations'] = array_map('api_generation_resume', nl_generations((int) $e['id'], 10));
    }
    return $r;
}

function api_element(array $x, array $edition, array $user): array
{
    $r = [
        'id'         => (int) $x['id'],
        'projet_id'  => (int) $x['projet_id'],
        'type'       => $x['type'],
        'titre'      => $x['titre'],
        'texte'      => $x['texte'],
        'auteur'     => $x['auteur'],
        'auteur_nom' => $x['auteur_nom'],
        'cree_le'    => $x['cree_le'],
        'modifie_le' => $x['modifie_le'],
        'modifiable_par_moi' => nl_peut_modifier_element($x, $edition, $user),
    ];
    if ($x['type'] === 'lien') {
        $r['url'] = $x['url'];
    }
    if ($x['type'] === 'photo') {
        $r['fichier'] = $x['fichier'];
        $r['credit'] = $x['credit'];
        $r['url_image'] = rtrim(APP_URL, '/') . nl_url_photo($x['fichier']);   // connexion requise
    }
    return $r;
}

function api_generation_resume(array $g): array
{
    return [
        'id'          => (int) $g['id'],
        'statut'      => $g['statut'],
        'objet'       => $g['objet'],
        'demande_le'  => $g['demande_le'],
        'demande_par' => $g['demande_par'],
        'termine_le'  => $g['termine_le'],
        'modifie_le'  => $g['modifie_le'] ?? null,
        'modifie_par' => $g['modifie_par'] ?? '',
        'erreur'      => $g['erreur'],
        'url'         => rtrim(APP_URL, '/') . '/equipe/newsletters/generation.php?id=' . (int) $g['id'],
    ];
}

function api_generation(array $g, bool $avecHtml): array
{
    $r = api_generation_resume($g) + ['edition_id' => (int) $g['edition_id'], 'consignes' => $g['consignes'], 'signature' => $g['signature']];
    $c = json_decode((string) ($g['contenu'] ?? ''), true);
    $photos = nl_photos_edition((int) $g['edition_id']);
    $r['contenu'] = is_array($c) ? nl_normaliser_contenu($c, $photos, [], false) : null;
    $r['articles_sans_photo'] = $r['contenu'] ? nl_articles_sans_photo($r['contenu']) : [];
    $r['photos_disponibles'] = array_map(fn ($f, $p) => $p + ['fichier' => $f, 'url_image' => rtrim(APP_URL, '/') . nl_url_photo($f)], array_keys($photos), $photos);
    if ($r['contenu'] && $g['statut'] === 'prete') {
        [$html, $texte] = nl_rendu_generation($g);
        $r['texte'] = $texte;
        if ($avecHtml) {
            $r['html'] = $html;
        }
    }
    return $r;
}
