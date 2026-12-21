<?php
// ============================================================
//  API JSON v1 — routeur (voir lib/api.php et GET /api/v1/openapi.json)
// ============================================================

require_once dirname(__DIR__, 2) . '/lib/api.php';

$methode = $_SERVER['REQUEST_METHOD'];
$chemin = '/' . trim(preg_replace('#^/api/v1#', '', (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)), '/');

if ($chemin === '/openapi.json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    readfile(__DIR__ . '/openapi.json');
    exit;
}

$auth = api_utilisateur();
if (!$auth) {
    api_erreur(401, 'Connexion requise : jeton Bearer Keycloak (wipsee-interne) ou session du portail.');
}
[$user, $mode] = $auth;
if ($methode !== 'GET' && $mode !== 'jeton') {
    api_erreur(403, 'Les modifications passent par un jeton Bearer (la session du navigateur est en lecture seule sur l’API).');
}
$gerer = nl_peut_gerer($user);
if (str_starts_with($chemin, '/newsletters/') && !nl_peut_contribuer($user)) {
    api_erreur(403, 'Espace Newsletters non ouvert à ce compte (voir les droits d’accès du portail).');
}
$corps = $methode === 'GET' ? [] : api_corps();
$m = [];
$route = function (string $verbe, string $motif) use ($methode, $chemin, &$m): bool {
    return $methode === $verbe && preg_match('#^' . $motif . '$#', $chemin, $m) === 1;
};
$exiger = function (bool $ok, string $msg = 'Action réservée aux responsables des newsletters (Administration).') {
    if (!$ok) {
        api_erreur(403, $msg);
    }
};
$edition = function (int $id) {
    $e = nl_edition($id);
    if (!$e) {
        api_erreur(404, 'Édition introuvable.');
    }
    return $e;
};

try {
    // ── Moi ──
    if ($route('GET', '/moi')) {
        api_repondre(200, [
            'email' => $user['email'], 'nom' => nl_nom($user), 'roles' => $user['roles'] ?? [], 'groupes' => $user['groups'] ?? [],
            'droits' => ['admin' => portal_is_admin($user)] + array_combine(array_keys(acl_permissions()), array_map(fn ($k) => acl_autorise($k, $user), array_keys(acl_permissions()))),
            'authentification' => $mode,
        ]);
    }

    // ── Éditions ──
    if ($route('GET', '/newsletters/editions')) {
        api_repondre(200, ['editions' => array_map(fn ($e) => api_edition($e, false, $user), nl_editions())]);
    }
    if ($route('POST', '/newsletters/editions')) {
        $exiger($gerer);
        $id = nl_ouvrir_edition((string) ($corps['mois'] ?? ''), (string) ($corps['titre'] ?? ''), (string) ($corps['date_limite'] ?? ''),
            (string) ($corps['consignes'] ?? ''), (bool) ($corps['reprendre_projets'] ?? true), $user);
        $annonce = null;
        if (!empty($corps['prevenir_equipe'])) {
            $equipe = nl_equipe(true);
            $annonce = $equipe ? nl_envoyer_a(nl_edition($id), 'ouverture', $equipe, '', $user) : ['envoyes' => 0, 'echecs' => ['annuaire indisponible']];
        }
        api_repondre(201, ['edition' => api_edition(nl_edition($id), true, $user), 'annonce' => $annonce]);
    }
    if ($route('GET', '/newsletters/editions/(\d+)')) {
        api_repondre(200, ['edition' => api_edition($edition((int) $m[1]), true, $user)]);
    }
    if ($route('PATCH', '/newsletters/editions/(\d+)')) {
        $exiger($gerer);
        $e = $edition((int) $m[1]);
        nl_modifier_edition((int) $e['id'], (string) ($corps['titre'] ?? $e['titre']), (string) (array_key_exists('date_limite', $corps) ? (string) $corps['date_limite'] : (string) $e['date_limite']),
            (string) ($corps['consignes'] ?? $e['consignes']), (string) ($corps['statut'] ?? $e['statut']));
        api_repondre(200, ['edition' => api_edition(nl_edition((int) $e['id']), true, $user)]);
    }

    // ── Projets ──
    if ($route('POST', '/newsletters/editions/(\d+)/projets')) {
        $e = $edition((int) $m[1]);
        $exiger(nl_edition_modifiable($e, $user), 'Cette édition n’accepte plus de contributions.');
        $pid = nl_ajouter_projet((int) $e['id'], (string) ($corps['nom'] ?? ''), $user);
        api_repondre(201, ['projet' => ['id' => $pid, 'nom' => nl_projet($pid)['nom']]]);
    }
    if ($route('PATCH', '/newsletters/projets/(\d+)') || $route('DELETE', '/newsletters/projets/(\d+)')) {
        $exiger($gerer);
        $p = nl_projet((int) $m[1]) ?? api_erreur(404, 'Projet introuvable.');
        if ($methode === 'DELETE') {
            nl_supprimer_projet((int) $p['id']);
            api_repondre(200, ['supprime' => true]);
        }
        if (isset($corps['nom'])) {
            nl_renommer_projet((int) $p['id'], (string) $corps['nom']);
        }
        if (isset($corps['deplacer']) && in_array((int) $corps['deplacer'], [-1, 1], true)) {
            nl_deplacer_projet((int) $p['id'], (int) $corps['deplacer']);
        }
        api_repondre(200, ['projet' => nl_projet((int) $p['id'])]);
    }

    // ── Éléments (texte, lien, photo) ──
    if ($route('POST', '/newsletters/projets/(\d+)/elements')) {
        $p = nl_projet((int) $m[1]) ?? api_erreur(404, 'Projet introuvable.');
        $e = $edition((int) $p['edition_id']);
        $exiger(nl_edition_modifiable($e, $user), 'Cette édition n’accepte plus de contributions.');
        $type = (string) ($corps['type'] ?? '');
        if ($type === 'photo') {
            $donnees = base64_decode((string) ($corps['image_base64'] ?? ''), true);
            if ($donnees === false || $donnees === '') {
                api_erreur(400, 'Photo : champ « image_base64 » attendu.');
            }
            $tmp = tempnam(sys_get_temp_dir(), 'nlapi');
            file_put_contents($tmp, $donnees);
            try {
                nl_ajouter_photos((int) $p['id'], ['name' => (string) ($corps['nom_fichier'] ?? 'photo'), 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK,
                    'size' => strlen($donnees), '_interne' => true], (string) ($corps['legende'] ?? ''), (string) ($corps['credit'] ?? ''), $user);
            } finally {
                @unlink($tmp);
            }
        } elseif (in_array($type, ['texte', 'lien'], true)) {
            nl_ajouter_element((int) $p['id'], $type, $corps, $user);
        } else {
            api_erreur(400, 'Type attendu : texte, lien ou photo.');
        }
        $id = (int) nl_db()->lastInsertId();
        api_repondre(201, ['element' => api_element(nl_element($id), $e, $user)]);
    }
    if ($route('PATCH', '/newsletters/elements/(\d+)') || $route('DELETE', '/newsletters/elements/(\d+)')) {
        $x = nl_element((int) $m[1]) ?? api_erreur(404, 'Élément introuvable.');
        $e = $edition((int) nl_projet((int) $x['projet_id'])['edition_id']);
        $exiger(nl_peut_modifier_element($x, $e, $user), 'Vous ne pouvez pas modifier cet élément.');
        if ($methode === 'DELETE') {
            nl_supprimer_element($x);
            api_repondre(200, ['supprime' => true]);
        }
        nl_modifier_element($x, array_merge(['titre' => $x['titre'], 'texte' => $x['texte'], 'url' => $x['url'], 'credit' => $x['credit']], $corps));
        if (isset($corps['deplacer']) && in_array((int) $corps['deplacer'], [-1, 1], true)) {
            $exiger($gerer);
            nl_deplacer_element((int) $x['id'], (int) $corps['deplacer']);
        }
        api_repondre(200, ['element' => api_element(nl_element((int) $x['id']), $e, $user)]);
    }

    // ── Équipe, relances ──
    if ($route('GET', '/newsletters/editions/(\d+)/equipe')) {
        $exiger($gerer);
        $e = $edition((int) $m[1]);
        $err = null;
        $equipe = nl_equipe(false, $err);
        $contrib = nl_contributions_par_personne((int) $e['id']);
        $envois = nl_envois_par_personne((int) $e['id']);
        api_repondre(200, ['annuaire_erreur' => $err, 'personnes' => array_values(array_map(fn ($p) => $p + [
            'dans_equipe'   => isset($equipe[$p['email']]),
            'contributions' => $contrib[$p['email']] ?? 0,
            'dernier_mail'  => isset($envois[$p['email']]['dernier']) ? array_intersect_key($envois[$p['email']]['dernier'], array_flip(['type', 'envoye_le', 'par'])) : null,
            'relances'      => $envois[$p['email']]['relances'] ?? 0,
        ], nl_personnes_edition((int) $e['id'], $equipe)))]);
    }
    if ($route('POST', '/newsletters/editions/(\d+)/relances')) {
        $exiger($gerer);
        $e = $edition((int) $m[1]);
        $exiger($e['statut'] === 'ouverte', 'L’édition n’est plus ouverte aux contributions.');
        $equipe = nl_equipe();
        $message = (string) ($corps['message'] ?? '');
        if (!empty($corps['email'])) {
            $email = mb_strtolower(trim((string) $corps['email']));
            $membre = nl_personnes_edition((int) $e['id'], $equipe)[$email] ?? api_erreur(404, 'Personne introuvable dans l’équipe.');
            $err = nl_envoyer($e, 'relance', $membre, $message, $user, nl_contributions_par_personne((int) $e['id'])[$email] ?? 0);
            api_repondre($err === null ? 200 : 502, ['envoyes' => $err === null ? 1 : 0, 'echecs' => $err === null ? [] : [$err]]);
        }
        $cibles = ($corps['cible'] ?? 'sans_contribution') === 'toute_equipe' ? $equipe : nl_sans_contribution($e, $equipe);
        api_repondre(200, nl_envoyer_a($e, ($corps['cible'] ?? '') === 'toute_equipe' ? 'ouverture' : 'relance', $cibles, $message, $user));
    }

    // ── Générations WIPS'NEWS ──
    if ($route('POST', '/newsletters/editions/(\d+)/generations')) {
        $exiger($gerer);
        $e = $edition((int) $m[1]);
        $gid = nl_lancer_generation($e, (string) ($corps['consignes'] ?? ''), (string) ($corps['signature'] ?? ''), $user, !empty($corps['generer_sans_photo']));
        api_repondre(202, ['generation' => api_generation_resume(nl_generation($gid)), 'message' => 'Génération lancée : interrogez GET /newsletters/generations/' . $gid . ' (30 à 60 s).']);
    }
    if ($route('GET', '/newsletters/generations/(\d+)')) {
        $g = nl_generation((int) $m[1]) ?? api_erreur(404, 'Génération introuvable.');
        api_repondre(200, ['generation' => api_generation($g, !empty($_GET['html']))]);
    }
    if ($route('GET', '/newsletters/generations/(\d+)/html')) {
        $g = nl_generation((int) $m[1]) ?? api_erreur(404, 'Génération introuvable.');
        if ($g['statut'] !== 'prete') {
            api_erreur(409, 'Génération pas encore prête.');
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo nl_rendu_generation($g)[0];
        exit;
    }
    if ($route('PUT', '/newsletters/generations/(\d+)/contenu')) {
        $exiger($gerer);
        $g = nl_generation((int) $m[1]) ?? api_erreur(404, 'Génération introuvable.');
        $e = $edition((int) $g['edition_id']);
        $exiger($g['statut'] === 'prete' && $e['statut'] !== 'envoyee', 'Génération non modifiable (pas prête, ou newsletter déjà envoyée).');
        if (!is_array($corps['contenu'] ?? null)) {
            api_erreur(400, 'Corps attendu : { "contenu": { objet, preheader, edito, articles, en_bref, a_venir } } (voir GET de la génération).');
        }
        nl_enregistrer_contenu($g, $corps['contenu'], $user);
        api_repondre(200, ['generation' => api_generation(nl_generation((int) $g['id']), false)]);
    }

    api_erreur(404, 'Route inconnue : ' . $methode . ' ' . $chemin . ' (voir /api/v1/openapi.json).');
} catch (RuntimeException $ex) {
    api_erreur(422, $ex->getMessage());
} catch (Throwable $ex) {
    error_log('api v1 : ' . $ex);
    api_erreur(500, 'Erreur inattendue.');
}
