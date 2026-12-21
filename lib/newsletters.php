<?php
// ============================================================
//  Préparation des newsletters — v2.5.0 (21/12/2026)
//
//  Une édition par mois → plusieurs projets → éléments (texte, photo, lien).
//  Contribution : toute l'équipe connectée (NEWSLETTERS_CONTRIBUTEURS_ROLES, vide = tout le monde),
//    tant que l'édition est « ouverte » ; chacun modifie ses propres éléments.
//  Gestion : NEWSLETTERS_GESTION_ROLES (défaut groupe:administration) et admins :
//    ouvrir / clôturer une édition, réorganiser, modifier ou supprimer tout élément.
//  v2.6.0 : mails à l'équipe (ouverture, rappel avant la date limite, relances individuelles)
//    et génération WIPS'NEWS par l'IA via n8n — voir lib/newsletters-equipe.php.
//
//  Stockage : data/newsletters/newsletters.sqlite + data/newsletters/photos/
// ============================================================

require_once __DIR__ . '/portal.php';

date_default_timezone_set('Europe/Paris');

const NL_PHOTO_MAX   = 25 * 1024 * 1024;
const NL_PHOTO_COTE  = 2400;   // plus grand côté conservé (qualité suffisante pour une newsletter)
const NL_STATUTS     = [
    'ouverte'  => 'Ouverte aux contributions',
    'cloturee' => 'Clôturée (mise en forme)',
    'envoyee'  => 'Envoyée',
];
const NL_MOIS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

// ── Droits ───────────────────────────────────────────────────

/** Connexion + droit de contribuer (sinon page « accès réservé »). */
function nl_require_acces(string $redirect): array
{
    $user = portal_require_auth($redirect);
    if (!nl_peut_contribuer($user)) {
        portal_acces_refuse($user, 'L’espace Newsletters');
    }
    return $user;
}

function nl_roles(array $user): array
{
    return array_merge($user['roles'] ?? [], $user['groups'] ?? []);
}

function nl_peut_gerer(?array $user): bool
{
    if (!$user) {
        return false;
    }
    return acl_autorise('newsletters.gerer', $user);   // règle : /admin/acces.php (défaut NEWSLETTERS_GESTION_ROLES)
}

function nl_peut_contribuer(?array $user): bool
{
    if (!$user) {
        return false;
    }
    if (nl_peut_gerer($user)) {
        return true;
    }
    return acl_autorise('newsletters.contribuer', $user);   // règle : /admin/acces.php
}

/** Peut-on ajouter dans cette édition ? (ouverte, ou gestionnaire tant qu'elle n'est pas envoyée) */
function nl_edition_modifiable(array $edition, array $user): bool
{
    if (nl_peut_gerer($user)) {
        return $edition['statut'] !== 'envoyee';
    }
    return $edition['statut'] === 'ouverte' && nl_peut_contribuer($user);
}

function nl_peut_modifier_element(array $element, array $edition, array $user): bool
{
    if (nl_peut_gerer($user)) {
        return $edition['statut'] !== 'envoyee';
    }
    return $edition['statut'] === 'ouverte'
        && mb_strtolower((string) $element['auteur']) === mb_strtolower((string) ($user['email'] ?? ''));
}

function nl_nom(array $user): string
{
    $n = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''));
    return $n !== '' ? $n : (string) ($user['email'] ?? '');
}

// ── Stockage ─────────────────────────────────────────────────

function nl_dir(string $sous = ''): string
{
    $d = dirname(__DIR__) . '/data/newsletters' . ($sous !== '' ? '/' . $sous : '');
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    return $d;
}

function nl_db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . nl_dir() . '/newsletters.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS editions (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  mois         TEXT NOT NULL UNIQUE,              -- AAAA-MM
  titre        TEXT NOT NULL DEFAULT '',
  date_limite  TEXT,                              -- AAAA-MM-JJ
  consignes    TEXT NOT NULL DEFAULT '',
  statut       TEXT NOT NULL DEFAULT 'ouverte',
  cree_le      TEXT NOT NULL,
  cree_par     TEXT NOT NULL DEFAULT '',
  modifie_le   TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS projets (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  edition_id  INTEGER NOT NULL REFERENCES editions(id) ON DELETE CASCADE,
  nom         TEXT NOT NULL,
  ordre       INTEGER NOT NULL DEFAULT 0,
  cree_par    TEXT NOT NULL DEFAULT '',
  cree_le     TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS elements (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  projet_id   INTEGER NOT NULL REFERENCES projets(id) ON DELETE CASCADE,
  type        TEXT NOT NULL,                       -- texte | photo | lien
  titre       TEXT NOT NULL DEFAULT '',
  texte       TEXT NOT NULL DEFAULT '',            -- texte (Markdown simple), légende de photo, description de lien
  url         TEXT NOT NULL DEFAULT '',
  fichier     TEXT NOT NULL DEFAULT '',
  credit      TEXT NOT NULL DEFAULT '',
  ordre       INTEGER NOT NULL DEFAULT 0,
  auteur      TEXT NOT NULL DEFAULT '',
  auteur_nom  TEXT NOT NULL DEFAULT '',
  cree_le     TEXT NOT NULL,
  modifie_le  TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS envois (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  edition_id  INTEGER NOT NULL REFERENCES editions(id) ON DELETE CASCADE,
  email       TEXT NOT NULL,
  nom         TEXT NOT NULL DEFAULT '',
  type        TEXT NOT NULL,                       -- ouverture | rappel | relance
  message     TEXT NOT NULL DEFAULT '',
  envoye_le   TEXT NOT NULL,
  par         TEXT NOT NULL DEFAULT '',            -- vide = envoi automatique
  erreur      TEXT
);
CREATE TABLE IF NOT EXISTS generations (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  edition_id  INTEGER NOT NULL REFERENCES editions(id) ON DELETE CASCADE,
  jeton       TEXT NOT NULL,
  statut      TEXT NOT NULL DEFAULT 'en_cours',    -- en_cours | prete | erreur
  consignes   TEXT NOT NULL DEFAULT '',
  signature   TEXT NOT NULL DEFAULT '',
  demande_le  TEXT NOT NULL,
  demande_par TEXT NOT NULL DEFAULT '',
  termine_le  TEXT,
  objet       TEXT NOT NULL DEFAULT '',
  html        TEXT NOT NULL DEFAULT '',
  texte       TEXT NOT NULL DEFAULT '',
  modele      TEXT NOT NULL DEFAULT '',
  erreur      TEXT
);
CREATE INDEX IF NOT EXISTS envois_edition ON envois(edition_id, email);
CREATE INDEX IF NOT EXISTS generations_edition ON generations(edition_id, id);
CREATE INDEX IF NOT EXISTS projets_edition ON projets(edition_id, ordre);
CREATE INDEX IF NOT EXISTS elements_projet ON elements(projet_id, ordre);
SQL);
    $cols = array_column($pdo->query('PRAGMA table_info(editions)')->fetchAll(), 'name');
    if (!in_array('rappel_envoye_le', $cols, true)) {
        $pdo->exec('ALTER TABLE editions ADD COLUMN rappel_envoye_le TEXT');
    }
    $colsG = array_column($pdo->query('PRAGMA table_info(generations)')->fetchAll(), 'name');
    foreach (['contenu' => "TEXT NOT NULL DEFAULT ''", 'contenu_ia' => "TEXT NOT NULL DEFAULT ''", 'refs' => "TEXT NOT NULL DEFAULT ''",
              'modifie_le' => 'TEXT', 'modifie_par' => "TEXT NOT NULL DEFAULT ''"] as $col => $type) {
        if (!in_array($col, $colsG, true)) {
            $pdo->exec("ALTER TABLE generations ADD COLUMN $col $type");
        }
    }
    return $pdo;
}

function nl_maintenant(): string
{
    return date('Y-m-d H:i:s');
}

// ── Éditions ─────────────────────────────────────────────────

function nl_mois_libelle(string $mois): string
{
    [$a, $m] = array_map('intval', explode('-', $mois) + [0, 0]);
    return ucfirst((NL_MOIS[$m] ?? '?') . ' ' . $a);
}

function nl_edition_titre(array $e): string
{
    return $e['titre'] !== '' ? $e['titre'] : 'Newsletter de ' . NL_MOIS[(int) substr($e['mois'], 5, 2)] . ' ' . substr($e['mois'], 0, 4);
}

function nl_editions(): array
{
    return nl_db()->query(
        'SELECT e.*,
            (SELECT COUNT(*) FROM projets p WHERE p.edition_id = e.id) AS nb_projets,
            (SELECT COUNT(*) FROM elements x JOIN projets p ON p.id = x.projet_id WHERE p.edition_id = e.id) AS nb_elements,
            (SELECT COUNT(DISTINCT x.auteur) FROM elements x JOIN projets p ON p.id = x.projet_id WHERE p.edition_id = e.id) AS nb_auteurs
         FROM editions e ORDER BY e.mois DESC'
    )->fetchAll();
}

function nl_edition(int $id): ?array
{
    $q = nl_db()->prepare('SELECT * FROM editions WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

function nl_valider_date(string $d, bool $facultative = true): ?string
{
    $d = trim($d);
    if ($d === '' && $facultative) {
        return null;
    }
    $x = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    if (!$x || $x->format('Y-m-d') !== $d) {
        throw new RuntimeException('Date invalide.');
    }
    return $d;
}

/** Ouvre une édition ; reprend au besoin les projets de l'édition précédente. */
function nl_ouvrir_edition(string $mois, string $titre, string $dateLimite, string $consignes, bool $reprendre, array $user): int
{
    if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $mois)) {
        throw new RuntimeException('Choisissez le mois de l’édition.');
    }
    $db = nl_db();
    $q = $db->prepare('SELECT id FROM editions WHERE mois = ?');
    $q->execute([$mois]);
    if ($q->fetchColumn()) {
        throw new RuntimeException('Une édition existe déjà pour ' . nl_mois_libelle($mois) . '.');
    }
    $limite = nl_valider_date($dateLimite);
    $now = nl_maintenant();
    $db->beginTransaction();
    $db->prepare('INSERT INTO editions (mois, titre, date_limite, consignes, cree_le, cree_par, modifie_le) VALUES (?, ?, ?, ?, ?, ?, ?)')
       ->execute([$mois, mb_substr(trim($titre), 0, 150), $limite, mb_substr(trim($consignes), 0, 2000), $now, (string) ($user['email'] ?? ''), $now]);
    $id = (int) $db->lastInsertId();
    if ($reprendre) {
        $q = $db->prepare('SELECT id FROM editions WHERE mois < ? ORDER BY mois DESC LIMIT 1');
        $q->execute([$mois]);
        $prec = $q->fetchColumn();
        if ($prec) {
            $db->prepare('INSERT INTO projets (edition_id, nom, ordre, cree_par, cree_le) SELECT ?, nom, ordre, ?, ? FROM projets WHERE edition_id = ? ORDER BY ordre')
               ->execute([$id, (string) ($user['email'] ?? ''), $now, $prec]);
        }
    }
    $db->commit();
    return $id;
}

function nl_modifier_edition(int $id, string $titre, string $dateLimite, string $consignes, string $statut): void
{
    if (!isset(NL_STATUTS[$statut])) {
        throw new RuntimeException('Statut inconnu.');
    }
    nl_db()->prepare('UPDATE editions SET titre = ?, date_limite = ?, consignes = ?, statut = ?, modifie_le = ? WHERE id = ?')
        ->execute([mb_substr(trim($titre), 0, 150), nl_valider_date($dateLimite), mb_substr(trim($consignes), 0, 2000), $statut, nl_maintenant(), $id]);
}

function nl_supprimer_edition(int $id): void
{
    $q = nl_db()->prepare('SELECT x.fichier FROM elements x JOIN projets p ON p.id = x.projet_id WHERE p.edition_id = ? AND x.fichier <> \'\'');
    $q->execute([$id]);
    $fichiers = $q->fetchAll(PDO::FETCH_COLUMN);
    nl_db()->prepare('DELETE FROM editions WHERE id = ?')->execute([$id]);
    foreach ($fichiers as $f) {
        nl_photo_corbeille($f);
    }
}

// ── Projets ──────────────────────────────────────────────────

function nl_projets(int $editionId): array
{
    $q = nl_db()->prepare('SELECT * FROM projets WHERE edition_id = ? ORDER BY ordre, id');
    $q->execute([$editionId]);
    $projets = $q->fetchAll();
    $q = nl_db()->prepare('SELECT x.* FROM elements x JOIN projets p ON p.id = x.projet_id WHERE p.edition_id = ? ORDER BY x.ordre, x.id');
    $q->execute([$editionId]);
    $parProjet = [];
    foreach ($q->fetchAll() as $x) {
        $parProjet[(int) $x['projet_id']][] = $x;
    }
    foreach ($projets as &$p) {
        $p['elements'] = $parProjet[(int) $p['id']] ?? [];
    }
    return $projets;
}

function nl_projet(int $id): ?array
{
    $q = nl_db()->prepare('SELECT * FROM projets WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** Noms de projets déjà utilisés (suggestions). */
function nl_noms_projets(): array
{
    return nl_db()->query('SELECT nom FROM projets GROUP BY nom COLLATE NOCASE ORDER BY MAX(id) DESC LIMIT 60')->fetchAll(PDO::FETCH_COLUMN);
}

function nl_ajouter_projet(int $editionId, string $nom, array $user): int
{
    $nom = trim($nom);
    if ($nom === '' || mb_strlen($nom) > 120) {
        throw new RuntimeException('Donnez un nom au projet (120 caractères au plus).');
    }
    $db = nl_db();
    $q = $db->prepare('SELECT id FROM projets WHERE edition_id = ? AND nom = ? COLLATE NOCASE');
    $q->execute([$editionId, $nom]);
    if ($id = $q->fetchColumn()) {
        return (int) $id;   // déjà présent : on y ajoute simplement
    }
    $q = $db->prepare('SELECT COALESCE(MAX(ordre), 0) + 1 FROM projets WHERE edition_id = ?');
    $q->execute([$editionId]);
    $db->prepare('INSERT INTO projets (edition_id, nom, ordre, cree_par, cree_le) VALUES (?, ?, ?, ?, ?)')
       ->execute([$editionId, $nom, (int) $q->fetchColumn(), (string) ($user['email'] ?? ''), nl_maintenant()]);
    return (int) $db->lastInsertId();
}

function nl_renommer_projet(int $id, string $nom): void
{
    $nom = trim($nom);
    if ($nom === '' || mb_strlen($nom) > 120) {
        throw new RuntimeException('Nom de projet invalide.');
    }
    nl_db()->prepare('UPDATE projets SET nom = ? WHERE id = ?')->execute([$nom, $id]);
}

function nl_supprimer_projet(int $id): void
{
    $q = nl_db()->prepare('SELECT fichier FROM elements WHERE projet_id = ? AND fichier <> \'\'');
    $q->execute([$id]);
    $fichiers = $q->fetchAll(PDO::FETCH_COLUMN);
    nl_db()->prepare('DELETE FROM projets WHERE id = ?')->execute([$id]);
    foreach ($fichiers as $f) {
        nl_photo_corbeille($f);
    }
}

/** Déplace un projet (sens -1 = monter, +1 = descendre) en renumérotant l'ordre. */
function nl_deplacer_projet(int $id, int $sens): void
{
    $p = nl_projet($id);
    if (!$p) {
        return;
    }
    nl_deplacer(nl_db()->prepare('SELECT id FROM projets WHERE edition_id = ? ORDER BY ordre, id'), [(int) $p['edition_id']], 'projets', $id, $sens);
}

function nl_deplacer_element(int $id, int $sens): void
{
    $x = nl_element($id);
    if (!$x) {
        return;
    }
    nl_deplacer(nl_db()->prepare('SELECT id FROM elements WHERE projet_id = ? ORDER BY ordre, id'), [(int) $x['projet_id']], 'elements', $id, $sens);
}

function nl_deplacer(PDOStatement $liste, array $param, string $table, int $id, int $sens): void
{
    $liste->execute($param);
    $ids = array_map('intval', $liste->fetchAll(PDO::FETCH_COLUMN));
    $i = array_search($id, $ids, true);
    $j = $i === false ? false : $i + $sens;
    if ($j === false || $j < 0 || $j >= count($ids)) {
        return;
    }
    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    $db = nl_db();
    $db->beginTransaction();
    $u = $db->prepare("UPDATE {$table} SET ordre = ? WHERE id = ?");
    foreach ($ids as $k => $v) {
        $u->execute([$k + 1, $v]);
    }
    $db->commit();
}

// ── Éléments ─────────────────────────────────────────────────

function nl_element(int $id): ?array
{
    $q = nl_db()->prepare('SELECT * FROM elements WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

function nl_url_valide(string $url): string
{
    $url = trim($url);
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url) || mb_strlen($url) > 2000) {
        throw new RuntimeException('Adresse du lien invalide.');
    }
    return $url;
}

/** Ajoute un élément texte ou lien. */
function nl_ajouter_element(int $projetId, string $type, array $d, array $user): void
{
    [$titre, $texte, $url] = nl_champs_element($type, $d);
    $db = nl_db();
    $now = nl_maintenant();
    $db->prepare('INSERT INTO elements (projet_id, type, titre, texte, url, ordre, auteur, auteur_nom, cree_le, modifie_le)
                  VALUES (?, ?, ?, ?, ?, (SELECT COALESCE(MAX(ordre), 0) + 1 FROM elements WHERE projet_id = ?), ?, ?, ?, ?)')
       ->execute([$projetId, $type, $titre, $texte, $url, $projetId, (string) ($user['email'] ?? ''), nl_nom($user), $now, $now]);
}

function nl_champs_element(string $type, array $d): array
{
    $titre = mb_substr(trim((string) ($d['titre'] ?? '')), 0, 200);
    $texte = trim(str_replace("\r\n", "\n", (string) ($d['texte'] ?? '')));
    if (mb_strlen($texte) > 20000) {
        throw new RuntimeException('Texte trop long (20 000 caractères au plus).');
    }
    $url = '';
    if ($type === 'texte') {
        if ($texte === '') {
            throw new RuntimeException('Le texte est vide.');
        }
    } elseif ($type === 'lien') {
        $url = nl_url_valide((string) ($d['url'] ?? ''));
    } elseif ($type !== 'photo') {
        throw new RuntimeException('Type d’élément inconnu.');
    }
    return [$titre, $texte, $url];
}

function nl_modifier_element(array $x, array $d): void
{
    [$titre, $texte, $url] = nl_champs_element($x['type'], $d);
    $credit = mb_substr(trim((string) ($d['credit'] ?? $x['credit'])), 0, 150);
    nl_db()->prepare('UPDATE elements SET titre = ?, texte = ?, url = ?, credit = ?, modifie_le = ? WHERE id = ?')
        ->execute([$titre, $texte, $url, $credit, nl_maintenant(), $x['id']]);
}

function nl_supprimer_element(array $x): void
{
    nl_db()->prepare('DELETE FROM elements WHERE id = ?')->execute([$x['id']]);
    if ($x['fichier'] !== '') {
        nl_photo_corbeille($x['fichier']);
    }
}

/** Ajoute une ou plusieurs photos (entrée $_FILES multiple). Renvoie le nombre ajouté. */
function nl_ajouter_photos(int $projetId, array $files, string $legende, string $credit, array $user): int
{
    $liste = [];
    if (is_array($files['name'] ?? null)) {
        foreach ($files['name'] as $i => $n) {
            if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $liste[] = ['name' => $n, 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
        }
    } elseif (($files['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $liste[] = $files;
    }
    if (!$liste) {
        throw new RuntimeException('Choisissez au moins une photo.');
    }
    if (count($liste) > 20) {
        throw new RuntimeException('20 photos au plus par envoi.');
    }
    $db = nl_db();
    $now = nl_maintenant();
    $n = 0;
    foreach ($liste as $f) {
        $fichier = nl_photo_enregistrer($f);
        $db->prepare('INSERT INTO elements (projet_id, type, titre, texte, fichier, credit, ordre, auteur, auteur_nom, cree_le, modifie_le)
                      VALUES (?, \'photo\', \'\', ?, ?, ?, (SELECT COALESCE(MAX(ordre), 0) + 1 FROM elements WHERE projet_id = ?), ?, ?, ?, ?)')
           ->execute([$projetId, mb_substr(trim($legende), 0, 1000), $fichier, mb_substr(trim($credit), 0, 150), $projetId,
                      (string) ($user['email'] ?? ''), nl_nom($user), $now, $now]);
        $n++;
    }
    return $n;
}

/** Contrôle, oriente (EXIF), réduit à NL_PHOTO_COTE et ré-encode en JPEG (ou PNG si transparence). */
function nl_photo_enregistrer(array $f): string
{
    // « _interne » : fichier temporaire créé par le portail lui-même (API), jamais présent dans $_FILES
    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || (empty($f['_interne']) && !is_uploaded_file($f['tmp_name'] ?? ''))) {
        throw new RuntimeException('Une photo n’a pas pu être reçue' . (($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? ' (trop lourde)' : '') . '.');
    }
    if ((int) $f['size'] > NL_PHOTO_MAX) {
        throw new RuntimeException('Photo trop lourde (25 Mo au plus) : ' . $f['name']);
    }
    $chemin = $f['tmp_name'];
    $info = @getimagesize($chemin);
    $type = $info[2] ?? 0;
    $src = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($chemin),
        IMAGETYPE_PNG  => @imagecreatefrompng($chemin),
        IMAGETYPE_WEBP => @imagecreatefromwebp($chemin),
        IMAGETYPE_GIF  => @imagecreatefromgif($chemin),
        default        => false,
    };
    if (!$src) {
        throw new RuntimeException('« ' . $f['name'] . ' » n’est pas une photo reconnue (JPEG, PNG, WebP ou GIF). Les photos HEIC d’iPhone doivent être envoyées en « Plus compatible ».');
    }
    if ($type === IMAGETYPE_JPEG) {
        $o = function_exists('exif_read_data') ? (int) (@exif_read_data($chemin)['Orientation'] ?? 1) : nl_orientation_jpeg($chemin);
        $src = match ($o) {
            3 => imagerotate($src, 180, 0),
            6 => imagerotate($src, -90, 0),
            8 => imagerotate($src, 90, 0),
            default => $src,
        };
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $r = min(1, NL_PHOTO_COTE / max($w, $h));
    $nw = max(1, (int) round($w * $r));
    $nh = max(1, (int) round($h * $r));
    $transparent = in_array($type, [IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true);
    $dst = imagecreatetruecolor($nw, $nh);
    if ($transparent) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $nom = bin2hex(random_bytes(16)) . ($transparent ? '.png' : '.jpg');
    $transparent ? imagepng($dst, nl_dir('photos') . '/' . $nom, 8) : imagejpeg($dst, nl_dir('photos') . '/' . $nom, 88);
    imagedestroy($src);
    imagedestroy($dst);
    return $nom;
}

/** Lit l'orientation EXIF d'un JPEG sans l'extension exif (1 = normale). */
function nl_orientation_jpeg(string $chemin): int
{
    $h = @fopen($chemin, 'rb');
    if (!$h) {
        return 1;
    }
    $data = (string) fread($h, 131072);
    fclose($h);
    if (substr($data, 0, 2) !== "\xFF\xD8") {
        return 1;
    }
    $pos = 2;
    $len = strlen($data);
    while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
        $marqueur = ord($data[$pos + 1]);
        $taille = unpack('n', substr($data, $pos + 2, 2))[1];
        if ($marqueur === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") {
            $tiff = $pos + 10;
            $le = substr($data, $tiff, 2) === 'II';
            $u16 = fn ($o) => unpack($le ? 'v' : 'n', substr($data, $o, 2))[1] ?? 0;
            $u32 = fn ($o) => unpack($le ? 'V' : 'N', substr($data, $o, 4))[1] ?? 0;
            $ifd = $tiff + $u32($tiff + 4);
            $n = $u16($ifd);
            for ($i = 0; $i < $n && $ifd + 2 + ($i + 1) * 12 <= $len; $i++) {
                $e = $ifd + 2 + $i * 12;
                if ($u16($e) === 0x0112) {
                    $v = $u16($e + 8);
                    return $v >= 1 && $v <= 8 ? $v : 1;
                }
            }
            return 1;
        }
        if ($marqueur === 0xDA) {
            break;
        }
        $pos += 2 + $taille;
    }
    return 1;
}

function nl_photo_chemin(string $nom): ?string
{
    if (!preg_match('/^[a-f0-9]{32}\.(jpg|png)$/', $nom)) {
        return null;
    }
    $f = nl_dir('photos') . '/' . $nom;
    return is_file($f) ? $f : null;
}

/** Les photos supprimées partent dans une corbeille (récupérables, à vider à la main). */
function nl_photo_corbeille(string $nom): void
{
    $f = nl_photo_chemin($nom);
    if ($f) {
        @rename($f, nl_dir('photos/.corbeille') . '/' . $nom);
    }
    // recadrages (régénérables) : supprimés avec la photo
    foreach (glob(nl_dir('photos/.derives') . '/' . pathinfo(basename($nom), PATHINFO_FILENAME) . '-*.jpg') ?: [] as $d) {
        @unlink($d);
    }
}

function nl_url_photo(string $nom, bool $telecharger = false): string
{
    return '/newsletters/media.php?f=' . rawurlencode($nom) . ($telecharger ? '&dl=1' : '');
}

// ── Rendu ────────────────────────────────────────────────────

/** Texte en Markdown simple (gras, italique, listes, liens) → HTML sûr. */
function nl_rendu_texte(string $texte): string
{
    require_once __DIR__ . '/vendor/Parsedown.php';
    $p = new Parsedown();
    $p->setSafeMode(true);
    $p->setBreaksEnabled(true);
    $p->setUrlsLinked(true);
    return (string) @$p->text($texte);
}

function nl_date_fr(string $date, bool $heure = false): string
{
    $ts = strtotime($date);
    if (!$ts) {
        return '';
    }
    $f = new IntlDateFormatter('fr_FR', IntlDateFormatter::LONG, $heure ? IntlDateFormatter::SHORT : IntlDateFormatter::NONE, 'Europe/Paris');
    return (string) $f->format($ts);
}

function nl_statut_badge(string $statut): string
{
    $c = match ($statut) {
        'ouverte'  => 'wip-badge--succes',
        'cloturee' => 'wip-badge--avertissement',
        default    => 'wip-badge--neutre',
    };
    return '<span class="wip-badge ' . $c . '"><span class="wip-badge__dot"></span>' . htmlspecialchars(NL_STATUTS[$statut] ?? $statut) . '</span>';
}

function nl_flash(?string $nouveau = null): string
{
    portal_start_session();
    if ($nouveau !== null) {
        $_SESSION['flash_nl'] = $nouveau;
        return '';
    }
    $f = (string) ($_SESSION['flash_nl'] ?? '');
    unset($_SESSION['flash_nl']);
    return $f;
}

function nl_toast(string $flash): void
{
    echo '<div id="wp-toast" class="wp-toast" role="status"' . ($flash === '' ? ' hidden' : '') . '>' . htmlspecialchars($flash) . '</div>';
    echo '<script>(function(){var t=document.getElementById("wp-toast");if(t&&!t.hidden)setTimeout(function(){t.hidden=true;},4500);})();</script>';
}

require_once __DIR__ . '/newsletters-equipe.php';
require_once __DIR__ . '/newsletters-rendu.php';
