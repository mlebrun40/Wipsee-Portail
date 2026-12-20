<?php
// ============================================================
//  Base documentaire interne — stockage en fichiers Markdown
//
//  data/docs/<slug>.md            une ressource = un fichier Markdown avec un en-tête :
//                                   ---
//                                   titre: …
//                                   rubrique: …
//                                   acces: equipe | administration
//                                   auteur: …  cree: …  modifie: …  modifie_par: …
//                                   ---
//                                   (contenu Markdown)
//  data/docs/.historique/<slug>/  version précédente à chaque enregistrement
//  data/docs/.corbeille/          ressources supprimées (récupérables à la main)
//  data/docs-medias/              images insérées dans l'éditeur
//
//  Lecture : toute l'équipe (acces=equipe) ou rédacteurs seulement (acces=administration).
//  Écriture : rôles DOCS_EDITEURS_ROLES (par défaut groupe:administration) + admins du portail.
// ============================================================

require_once __DIR__ . '/portal.php';

const DOCS_ACCES = ['equipe' => 'Toute l’équipe', 'administration' => 'Administration seulement'];
const DOCS_MEDIA_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const DOCS_MEDIA_MAX = 8 * 1024 * 1024;
const DOCS_CONTENU_MAX = 500000;   // ~500 Ko de Markdown par ressource

function docs_dir(): string
{
    return dirname(__DIR__) . '/data/docs';
}

function docs_medias_dir(): string
{
    return dirname(__DIR__) . '/data/docs-medias';
}

function docs_url(string $slug): string
{
    return '/docs/' . rawurlencode($slug);
}

// ── Droits ───────────────────────────────────────────────────

function docs_peut_editer(?array $user): bool
{
    if (!$user) {
        return false;
    }
    if (portal_is_admin($user)) {
        return true;
    }
    $roles = defined('DOCS_EDITEURS_ROLES') ? DOCS_EDITEURS_ROLES : ['groupe:administration'];
    return count(array_intersect($roles, array_merge($user['roles'] ?? [], $user['groups'] ?? []))) > 0;
}

function docs_peut_lire(?array $user, array $doc): bool
{
    if (!$user) {
        return false;
    }
    return ($doc['acces'] ?? 'equipe') === 'equipe' || docs_peut_editer($user);
}

// ── Lecture / écriture des fichiers ──────────────────────────

function docs_slug_valide(string $slug): bool
{
    return (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) && strlen($slug) <= 90;
}

function docs_fichier(string $slug): string
{
    if (!docs_slug_valide($slug)) {
        throw new InvalidArgumentException('Identifiant de ressource invalide');
    }
    return docs_dir() . '/' . $slug . '.md';
}

function docs_analyser(string $slug, string $raw): array
{
    $meta = [];
    $body = $raw;
    if (str_starts_with($raw, "---\n") && ($fin = strpos($raw, "\n---\n", 4)) !== false) {
        foreach (explode("\n", substr($raw, 4, $fin - 4)) as $ligne) {
            if (preg_match('/^([a-z_]+):\s?(.*)$/', $ligne, $m)) {
                $meta[$m[1]] = $m[2];
            }
        }
        $body = substr($raw, $fin + 5);
    }
    return [
        'slug'        => $slug,
        'titre'       => $meta['titre'] ?? $slug,
        'rubrique'    => $meta['rubrique'] ?? '',
        'acces'       => isset(DOCS_ACCES[$meta['acces'] ?? '']) ? $meta['acces'] : 'equipe',
        'auteur'      => $meta['auteur'] ?? '',
        'cree'        => $meta['cree'] ?? '',
        'modifie'     => $meta['modifie'] ?? '',
        'modifie_par' => $meta['modifie_par'] ?? '',
        'contenu'     => ltrim($body, "\n"),
    ];
}

function docs_lire(string $slug): ?array
{
    if (!docs_slug_valide($slug)) {
        return null;
    }
    $f = docs_fichier($slug);
    if (!is_file($f)) {
        return null;
    }
    return docs_analyser($slug, (string) file_get_contents($f));
}

/** Toutes les ressources lisibles par l'utilisateur, les plus récemment modifiées d'abord. */
function docs_lister(?array $user): array
{
    $out = [];
    foreach (glob(docs_dir() . '/*.md') ?: [] as $f) {
        $doc = docs_analyser(basename($f, '.md'), (string) file_get_contents($f));
        if (docs_peut_lire($user, $doc)) {
            $out[] = $doc;
        }
    }
    usort($out, fn ($a, $b) => strcmp($b['modifie'], $a['modifie']));
    return $out;
}

function docs_rubriques(array $docs): array
{
    $r = array_values(array_unique(array_filter(array_map(fn ($d) => $d['rubrique'], $docs))));
    sort($r, SORT_LOCALE_STRING);
    return $r;
}

function docs_une_ligne(string $s, int $max): string
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $s) ?? ''), 0, $max);
}

function docs_slug_depuis(string $titre): string
{
    $s = recherche_sans_accents(mb_strtolower($titre, 'UTF-8'));
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s) ?? '', '-');
    $s = substr($s, 0, 70);
    $s = rtrim($s, '-') ?: 'ressource';
    $slug = $s;
    for ($i = 2; is_file(docs_dir() . '/' . $slug . '.md') || is_dir(docs_dir() . '/.corbeille/' . $slug); $i++) {
        $slug = $s . '-' . $i;
    }
    return $slug;
}

/**
 * Crée ($slug = null) ou met à jour une ressource. $versionLue = valeur « modifie » lue à l'ouverture
 * de l'éditeur : si quelqu'un a enregistré entre-temps, on refuse plutôt que d'écraser son travail.
 */
function docs_enregistrer(?string $slug, array $data, array $user, string $versionLue = ''): string
{
    $titre    = docs_une_ligne((string) ($data['titre'] ?? ''), 150);
    $rubrique = docs_une_ligne((string) ($data['rubrique'] ?? ''), 60);
    $acces    = isset(DOCS_ACCES[$data['acces'] ?? '']) ? $data['acces'] : 'equipe';
    $contenu  = str_replace("\r\n", "\n", (string) ($data['contenu'] ?? ''));

    if ($titre === '') {
        throw new InvalidArgumentException('Le titre est obligatoire.');
    }
    if (strlen($contenu) > DOCS_CONTENU_MAX) {
        throw new InvalidArgumentException('Le contenu est trop long (500 Ko maximum).');
    }

    $dir = docs_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $email = (string) ($user['email'] ?? $user['username'] ?? '');
    $now   = gmdate('c');

    if ($slug === null) {
        $slug   = docs_slug_depuis($titre);
        $auteur = $email;
        $cree   = $now;
    } else {
        $ancien = docs_lire($slug);
        if ($ancien === null) {
            throw new InvalidArgumentException('Cette ressource n’existe plus.');
        }
        if ($versionLue !== '' && $versionLue !== $ancien['modifie']) {
            throw new RuntimeException('Cette ressource a été modifiée entre-temps par ' . ($ancien['modifie_par'] ?: 'quelqu’un')
                . '. Copiez votre texte, rechargez la page puis refaites vos changements.');
        }
        docs_archiver($slug, 'historique');
        $auteur = $ancien['auteur'];
        $cree   = $ancien['cree'];
    }

    $raw = "---\n"
        . "titre: $titre\n"
        . "rubrique: $rubrique\n"
        . "acces: $acces\n"
        . "auteur: $auteur\n"
        . "cree: $cree\n"
        . "modifie: $now\n"
        . "modifie_par: $email\n"
        . "---\n\n"
        . rtrim($contenu) . "\n";

    $tmp = $dir . '/.' . $slug . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, $raw, LOCK_EX) === false || !rename($tmp, docs_fichier($slug))) {
        @unlink($tmp);
        throw new RuntimeException('Impossible d’enregistrer la ressource (droits d’écriture sur data/docs ?).');
    }
    return $slug;
}

/** Copie la version actuelle dans .historique/<slug>/ ou la déplace dans .corbeille/<slug>/. */
function docs_archiver(string $slug, string $ou): void
{
    $src = docs_fichier($slug);
    if (!is_file($src)) {
        return;
    }
    $dest = docs_dir() . '/.' . ($ou === 'corbeille' ? 'corbeille' : 'historique') . '/' . $slug;
    if (!is_dir($dest)) {
        mkdir($dest, 0750, true);
    }
    $cible = $dest . '/' . gmdate('Ymd-His') . '.md';
    $ou === 'corbeille' ? rename($src, $cible) : copy($src, $cible);
}

function docs_supprimer(string $slug): void
{
    if (docs_lire($slug) === null) {
        throw new InvalidArgumentException('Cette ressource n’existe plus.');
    }
    docs_archiver($slug, 'corbeille');
}

function docs_nb_versions(string $slug): int
{
    return count(glob(docs_dir() . '/.historique/' . $slug . '/*.md') ?: []);
}

// ── Rendu Markdown (côté serveur, HTML brut désactivé) ───────

function docs_rendu(string $markdown): string
{
    require_once __DIR__ . '/vendor/Parsedown.php';
    $p = new Parsedown();
    $p->setSafeMode(true);          // échappe le HTML brut et neutralise javascript:, data:…
    $p->setBreaksEnabled(true);     // un retour à la ligne de l'éditeur = un retour à la ligne affiché
    $html = (string) @$p->text($markdown);

    // L'éditeur écrit <br> dans les cellules de tableau : seule balise HTML réautorisée.
    $html = str_replace(['&lt;br&gt;', '&lt;br/&gt;', '&lt;br /&gt;'], '<br>', $html);
    // Listes de tâches « - [ ] » / « - [x] »
    $html = preg_replace('#<li>\[ \]\s?#', '<li class="wp-doc-task"><input type="checkbox" disabled> ', $html);
    $html = preg_replace('#<li>\[[xX]\]\s?#', '<li class="wp-doc-task"><input type="checkbox" checked disabled> ', $html);
    // Liens externes dans un nouvel onglet, images chargées à la demande
    $html = preg_replace('#<a href="(https?://[^"]+)"#', '<a href="$1" target="_blank" rel="noopener noreferrer"', $html);
    $html = str_replace('<img ', '<img loading="lazy" ', $html);
    return (string) $html;
}

/** Texte sans syntaxe Markdown, pour la recherche et les extraits. */
function docs_texte_brut(string $markdown): string
{
    $t = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $markdown);       // images
    $t = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $t);             // liens → texte
    $t = preg_replace('/<[^>]+>/u', ' ', $t);
    $t = preg_replace('/^[ \t]*(#{1,6}|>|[-*+]|\d+\.)[ \t]+/mu', '', $t);
    $t = preg_replace('/^\|?[\s:|-]+\|[\s:|-]*$/mu', ' ', $t);           // séparateurs de tableaux
    $t = str_replace(['**', '__', '~~', '`', '|', '[ ]', '[x]'], ' ', $t);
    return trim(preg_replace('/\s+/u', ' ', $t) ?? '');
}

// ── Recherche ────────────────────────────────────────────────

function recherche_sans_accents(string $s): string
{
    static $t = null;
    if ($t === null) {
        $t = class_exists('Transliterator') ? Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC') : false;
    }
    return $t ? (string) $t->transliterate($s) : $s;
}

function docs_normaliser(string $s): string
{
    return recherche_sans_accents(mb_strtolower($s, 'UTF-8'));
}

/**
 * Recherche plein texte, insensible à la casse et aux accents : tous les mots doivent être présents.
 * Renvoie les ressources lisibles par $user avec 'score' et 'extrait'.
 */
function docs_rechercher(string $q, ?array $user, int $limite = 10): array
{
    $mots = array_values(array_filter(preg_split('/\s+/u', docs_normaliser($q)) ?: [], fn ($m) => mb_strlen($m) >= 2));
    if (!$mots) {
        return [];
    }
    $res = [];
    foreach (docs_lister($user) as $d) {
        $texte  = docs_texte_brut($d['contenu']);
        $nTitre = docs_normaliser($d['titre']);
        $nRub   = docs_normaliser($d['rubrique']);
        $nTexte = docs_normaliser($texte);
        $score  = 0;
        foreach ($mots as $m) {
            $s = 10 * substr_count($nTitre, $m) + 4 * substr_count($nRub, $m) + min(5, substr_count($nTexte, $m));
            if ($s === 0) {
                continue 2;   // un mot absent : ressource écartée
            }
            $score += $s;
        }
        $d['score']   = $score;
        $d['extrait'] = docs_extrait($texte, $nTexte, $mots[0]);
        $res[] = $d;
    }
    usort($res, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($b['modifie'], $a['modifie']));
    return array_slice($res, 0, $limite);
}

function docs_extrait(string $texte, string $norm, string $mot, int $long = 180): string
{
    // La normalisation garde le nombre de caractères (minuscules, accents retirés) : même position.
    $pos = mb_strpos($norm, $mot);
    $deb = $pos === false ? 0 : max(0, $pos - 60);
    $ext = mb_substr($texte, $deb, $long);
    return ($deb > 0 ? '… ' : '') . $ext . (mb_strlen($texte) > $deb + $long ? ' …' : '');
}

// ── Images de l'éditeur ──────────────────────────────────────

/** Enregistre une image envoyée par l'éditeur ; renvoie son URL. */
function docs_media_enregistrer(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Envoi de l’image incomplet.');
    }
    if ($file['size'] > DOCS_MEDIA_MAX) {
        throw new InvalidArgumentException('Image trop lourde (8 Mo maximum).');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(DOCS_MEDIA_TYPES[$mime]) || @getimagesize($file['tmp_name']) === false) {
        throw new InvalidArgumentException('Format refusé : PNG, JPEG, GIF ou WebP uniquement.');
    }
    $dir = docs_medias_dir();
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $nom = bin2hex(random_bytes(16)) . '.' . DOCS_MEDIA_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $nom)) {
        throw new RuntimeException('Impossible d’enregistrer l’image.');
    }
    return '/docs/media.php?f=' . $nom;
}

// ── Format de la recherche unifiée ───────────────────────────

/** Résultats pour /api/search (format recherche_resultat). */
function docs_pour_recherche(string $q, ?array $user): array
{
    $out = [];
    foreach (docs_rechercher($q, $user, 10) as $d) {
        $out[] = [
            'title'       => $d['titre'],
            'source'      => 'interne',
            'url'         => docs_url($d['slug']),
            'mime_type'   => 'text/markdown',
            'type'        => 'doc',
            'type_label'  => 'Fiche',
            'modified_at' => $d['modifie'] !== '' ? $d['modifie'] : null,
            'location'    => $d['rubrique'] !== '' ? $d['rubrique'] : 'Base documentaire',
            'excerpt'     => $d['extrait'],
        ];
    }
    return $out;
}
