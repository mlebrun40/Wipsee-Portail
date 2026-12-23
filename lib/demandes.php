<?php
// ============================================================
//  Demandes du public — v2.9.0 (21/12/2026)
//  Repris de wipseeconnect.eu (?page=rdv_demande_info et ?page=formulaires), reconstruit dans le portail.
//
//  Côté public (sans connexion) :
//    /rdv/                         demande de rendez-vous ou d'information
//    /candidature/                 choix du type puis formulaire (mobilité, stage, service civique, bénévolat)
//    /candidature/suivi/<jeton>    lien privé envoyé par mail : avancement, dépôt des pièces, messages de l'équipe
//    /candidature/lien.php         renvoi des liens de suivi à une adresse mail
//  Côté équipe (/equipe/demandes/, permission « demandes.traiter ») : liste, fiche, statuts, suivi par,
//    notes internes, validation, pièces, messages, export CSV, projets de mobilité.
//
//  Stockage : data/demandes/demandes.sqlite + data/demandes/fichiers/<id>/ (noms aléatoires, jamais servis
//  directement : data/ est fermé par .htaccess). Le jeton de suivi (160 bits aléatoires) peut être régénéré depuis la fiche.
// ============================================================

require_once __DIR__ . '/portal.php';
require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;

date_default_timezone_set('Europe/Paris');

if (!defined('DEMANDES_CONTACT')) {
    define('DEMANDES_CONTACT', 'contact@maison-europe-wipsee.fr');
}
if (!defined('DEMANDES_ELEARNING_URL')) {
    define('DEMANDES_ELEARNING_URL', 'https://wipseeconnect.eu/elearning/index.php');
}
const DEMANDES_EMETTEUR    = "Maison de l'Europe des Landes Wipsee";
const DEMANDES_FICHIER_MAX = 10 * 1024 * 1024;
const DEMANDES_DELAI_MIN   = 4;      // secondes minimum pour remplir un formulaire (anti-robot)
const DEMANDES_LIMITE_HEURE = 6;     // envois publics max par adresse IP et par heure

require_once __DIR__ . '/demandes-champs.php';

// ── Droits ───────────────────────────────────────────────────

function demandes_peut_traiter(?array $user): bool
{
    return acl_autorise('demandes.traiter', $user);
}

function demandes_require_gestion(string $redirect): array
{
    $user = portal_require_auth($redirect);
    if (!demandes_peut_traiter($user)) {
        portal_acces_refuse($user, 'Le traitement des demandes du public');
    }
    return $user;
}

// ── Stockage ─────────────────────────────────────────────────

function demandes_dir(string $sous = ''): string
{
    $d = dirname(__DIR__) . '/data/demandes' . ($sous !== '' ? '/' . $sous : '');
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    return $d;
}

function demandes_db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . demandes_dir() . '/demandes.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS demandes (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  type            TEXT NOT NULL,
  cree_le         TEXT NOT NULL,
  modifie_le      TEXT NOT NULL,
  prenom          TEXT NOT NULL,
  nom             TEXT NOT NULL,
  email           TEXT NOT NULL,
  telephone       TEXT NOT NULL DEFAULT '',
  date_naissance  TEXT,
  donnees         TEXT NOT NULL DEFAULT '{}',
  statut          TEXT NOT NULL,
  raison_refus    TEXT,
  suivi_par       TEXT,
  notes           TEXT NOT NULL DEFAULT '',
  jeton           TEXT,
  consentement_le TEXT,
  ip_hash         TEXT
);
CREATE INDEX IF NOT EXISTS demandes_type ON demandes(type, statut);
CREATE UNIQUE INDEX IF NOT EXISTS demandes_jeton ON demandes(jeton) WHERE jeton IS NOT NULL;
CREATE TABLE IF NOT EXISTS fichiers (
  id           INTEGER PRIMARY KEY AUTOINCREMENT,
  demande_id   INTEGER NOT NULL REFERENCES demandes(id) ON DELETE CASCADE,
  cle          TEXT NOT NULL,
  nom_original TEXT NOT NULL,
  chemin       TEXT NOT NULL,
  mime         TEXT NOT NULL,
  taille       INTEGER NOT NULL,
  depose_le    TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS fichiers_demande ON fichiers(demande_id, cle);
CREATE TABLE IF NOT EXISTS pieces_demandees (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  demande_id  INTEGER NOT NULL REFERENCES demandes(id) ON DELETE CASCADE,
  nom         TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  cree_le     TEXT NOT NULL,
  cree_par    TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS historique (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  demande_id  INTEGER NOT NULL REFERENCES demandes(id) ON DELETE CASCADE,
  le          TEXT NOT NULL,
  par         TEXT NOT NULL,
  action      TEXT NOT NULL,
  detail      TEXT NOT NULL DEFAULT '',
  public      INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS historique_demande ON historique(demande_id);
CREATE TABLE IF NOT EXISTS lieux (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  nom         TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  date_debut  TEXT,
  date_fin    TEXT,
  actif       INTEGER NOT NULL DEFAULT 1,
  discover_eu INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS lieux_documents (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  lieu_id     INTEGER NOT NULL REFERENCES lieux(id) ON DELETE CASCADE,
  nom         TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  obligatoire INTEGER NOT NULL DEFAULT 1,
  cree_le     TEXT NOT NULL,
  cree_par    TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS envois (
  ip_hash TEXT NOT NULL,
  le      INTEGER NOT NULL
);
SQL);
    // v2.12.0 : lien de l'info pack des projets de mobilité
    $cols = array_column($pdo->query('PRAGMA table_info(lieux)')->fetchAll(), 'name');
    if (!in_array('infopack_url', $cols, true)) {
        $pdo->exec("ALTER TABLE lieux ADD COLUMN infopack_url TEXT NOT NULL DEFAULT ''");
    }
    return $pdo;
}

function demandes_maintenant(): string
{
    return date('Y-m-d H:i:s');
}

/** Clé secrète locale (signature des formulaires, empreintes d'IP). Créée au premier usage, jamais versionnée. */
function demandes_secret(): string
{
    $f = demandes_dir() . '/.secret';
    if (!is_file($f)) {
        @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
        @chmod($f, 0600);
    }
    return (string) file_get_contents($f);
}

// ── Lecture / écriture des demandes ──────────────────────────

function demandes_hydrater(?array $d): ?array
{
    if (!$d) {
        return null;
    }
    $d['donnees'] = json_decode((string) $d['donnees'], true) ?: [];
    return $d;
}

function demandes_get(int $id): ?array
{
    $st = demandes_db()->prepare('SELECT * FROM demandes WHERE id = ?');
    $st->execute([$id]);
    return demandes_hydrater($st->fetch() ?: null);
}

function demandes_par_jeton(string $jeton): ?array
{
    if (!preg_match('/^[a-f0-9]{40}$/', $jeton)) {
        return null;
    }
    $st = demandes_db()->prepare('SELECT * FROM demandes WHERE jeton = ?');
    $st->execute([$jeton]);
    return demandes_hydrater($st->fetch() ?: null);
}

/** Nouveau jeton de suivi (l'ancien lien cesse de fonctionner). */
function demandes_nouveau_jeton(int $id): string
{
    $j = bin2hex(random_bytes(20));
    demandes_db()->prepare('UPDATE demandes SET jeton = ? WHERE id = ?')->execute([$j, $id]);
    return $j;
}

/** Jeton de suivi d'une candidature (créé s'il manque). */
function demandes_jeton(array $d): string
{
    return (string) ($d['jeton'] ?: demandes_nouveau_jeton((int) $d['id']));
}

function demandes_url(string $chemin): string
{
    return rtrim(APP_URL, '/') . $chemin;
}

function demandes_url_suivi(string $jeton): string
{
    return demandes_url('/candidature/suivi/' . $jeton);
}

function demandes_maj(int $id, array $champs): void
{
    $champs['modifie_le'] = demandes_maintenant();
    if (isset($champs['donnees']) && is_array($champs['donnees'])) {
        $champs['donnees'] = json_encode($champs['donnees'], JSON_UNESCAPED_UNICODE);
    }
    $set = implode(', ', array_map(fn ($k) => $k . ' = ?', array_keys($champs)));
    demandes_db()->prepare('UPDATE demandes SET ' . $set . ' WHERE id = ?')->execute([...array_values($champs), $id]);
}

function demandes_historique_ajouter(int $id, string $par, string $action, string $detail = '', bool $public = false): void
{
    demandes_db()->prepare('INSERT INTO historique (demande_id, le, par, action, detail, public) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, demandes_maintenant(), $par, $action, $detail, $public ? 1 : 0]);
}

function demandes_historique(int $id, bool $publicSeul = false): array
{
    $st = demandes_db()->prepare('SELECT * FROM historique WHERE demande_id = ?' . ($publicSeul ? ' AND public = 1' : '') . ' ORDER BY id');
    $st->execute([$id]);
    return $st->fetchAll();
}

/** Liste filtrée. $f : groupe (rdv|candidatures|''), type, statut, suivi (email|'aucun'), q, attente, lieu. */
function demandes_lister(array $f): array
{
    $where = [];
    $p = [];
    if (($f['groupe'] ?? '') === 'rdv') {
        $where[] = "type = 'rdv'";
    } elseif (($f['groupe'] ?? '') === 'candidatures') {
        $where[] = "type <> 'rdv'";
    }
    if (($f['type'] ?? '') !== '') {
        $where[] = 'type = ?';
        $p[] = $f['type'];
    }
    if (($f['statut'] ?? '') === 'en_cours') {
        $where[] = "statut IN ('depot_demande','recue','documents_recus')";
    } elseif (($f['statut'] ?? '') !== '') {
        $where[] = 'statut = ?';
        $p[] = $f['statut'];
    }
    if (($f['suivi'] ?? '') === 'aucun') {
        $where[] = "(suivi_par IS NULL OR suivi_par = '')";
    } elseif (($f['suivi'] ?? '') !== '') {
        $where[] = 'suivi_par = ?';
        $p[] = $f['suivi'];
    }
    if (trim($f['q'] ?? '') !== '') {
        $where[] = "(prenom || ' ' || nom || ' ' || nom || ' ' || prenom || ' ' || email || ' ' || telephone || ' ' || donnees || ' ' || notes) LIKE ?";
        $p[] = '%' . trim($f['q']) . '%';
    }
    $st = demandes_db()->prepare('SELECT * FROM demandes' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY cree_le DESC, id DESC');
    $st->execute($p);
    $out = array_map('demandes_hydrater', $st->fetchAll());
    if (($f['attente'] ?? '') !== '') {
        $out = array_values(array_filter($out, fn ($d) => in_array($f['attente'], (array) ($d['donnees']['attentes'] ?? []), true)));
    }
    if ((int) ($f['lieu'] ?? 0) > 0) {
        $out = array_values(array_filter($out, fn ($d) => (int) ($d['donnees']['lieu_id'] ?? 0) === (int) $f['lieu']));
    }
    return $out;
}

/** Compteurs pour les onglets : demandes « à traiter ». */
function demandes_compteurs(): array
{
    $r = demandes_db()->query("SELECT type = 'rdv' AS rdv, COUNT(*) AS n FROM demandes WHERE statut IN ('depot_demande','recue','documents_recus') GROUP BY type = 'rdv'")->fetchAll();
    $c = ['rdv' => 0, 'candidatures' => 0];
    foreach ($r as $l) {
        $c[$l['rdv'] ? 'rdv' : 'candidatures'] = (int) $l['n'];
    }
    return $c;
}

/** Suppression complète (droit à l'effacement) : fiche, pièces, historique. */
function demandes_supprimer(int $id): void
{
    foreach (demandes_fichiers($id) as $f) {
        @unlink(demandes_dir('fichiers') . '/' . $f['chemin']);
    }
    @rmdir(demandes_dir('fichiers') . '/' . $id);
    demandes_db()->prepare('DELETE FROM demandes WHERE id = ?')->execute([$id]);
}

// ── Projets de mobilité (lieux) ──────────────────────────────

function demandes_lieux(bool $actifsSeuls = false): array
{
    return demandes_db()->query('SELECT * FROM lieux' . ($actifsSeuls ? ' WHERE actif = 1' : '') . ' ORDER BY actif DESC, COALESCE(date_debut, \'9999\'), nom')->fetchAll();
}

function demandes_lieu(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $st = demandes_db()->prepare('SELECT * FROM lieux WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function demandes_lieu_enregistrer(array $l): int
{
    $v = [
        mb_substr(trim((string) ($l['nom'] ?? '')), 0, 150),
        mb_substr(trim((string) ($l['description'] ?? '')), 0, 4000),
        demandes_date_valide((string) ($l['date_debut'] ?? '')) ?: null,
        demandes_date_valide((string) ($l['date_fin'] ?? '')) ?: null,
        empty($l['actif']) ? 0 : 1,
        empty($l['discover_eu']) ? 0 : 1,
        demandes_url_web((string) ($l['infopack_url'] ?? '')),
    ];
    if ((int) ($l['id'] ?? 0) > 0) {
        demandes_db()->prepare('UPDATE lieux SET nom = ?, description = ?, date_debut = ?, date_fin = ?, actif = ?, discover_eu = ?, infopack_url = ? WHERE id = ?')->execute([...$v, (int) $l['id']]);
        return (int) $l['id'];
    }
    demandes_db()->prepare('INSERT INTO lieux (nom, description, date_debut, date_fin, actif, discover_eu, infopack_url) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute($v);
    return (int) demandes_db()->lastInsertId();
}

/** Adresse web http(s) valide, sinon chaîne vide (lien d'info pack, d'offre…). */
function demandes_url_web(string $u): string
{
    $u = mb_substr(trim($u), 0, 500);
    return preg_match('#^https?://[^\s<>"]+$#i', $u) && filter_var($u, FILTER_VALIDATE_URL) ? $u : '';
}

/**
 * Destinataires des notifications d'une démarche faite par le public :
 * la personne référente si la demande est attribuée, sinon l'adresse générale (DEMANDES_NOTIF_EMAILS).
 */
function demandes_destinataires_notif(array $d): array
{
    $ref = mb_strtolower(trim((string) ($d['suivi_par'] ?? '')));
    return filter_var($ref, FILTER_VALIDATE_EMAIL) ? [$ref] : demandes_destinataires_equipe();
}

/** Documents demandés à toutes les candidatures d'un projet de mobilité (clé de fichier « lieu<id> »). */
function demandes_lieu_documents(int $lieuId): array
{
    $st = demandes_db()->prepare('SELECT * FROM lieux_documents WHERE lieu_id = ? ORDER BY id');
    $st->execute([$lieuId]);
    return $st->fetchAll();
}

/** Candidatures mobilité d'un projet. */
function demandes_candidatures_lieu(int $lieuId): array
{
    $out = [];
    foreach (demandes_db()->query("SELECT * FROM demandes WHERE type = 'mobilite' ORDER BY id")->fetchAll() as $r) {
        $d = demandes_hydrater($r);
        if ((int) ($d['donnees']['lieu_id'] ?? 0) === $lieuId) {
            $out[] = $d;
        }
    }
    return $out;
}

function demandes_lieu_utilise(int $id): int
{
    $n = 0;
    foreach (demandes_db()->query("SELECT donnees FROM demandes WHERE type = 'mobilite'")->fetchAll() as $r) {
        $n += (int) ((json_decode($r['donnees'], true)['lieu_id'] ?? 0) === $id);
    }
    return $n;
}

// ── Dates, âge ───────────────────────────────────────────────

function demandes_date_valide(string $d): string
{
    $t = DateTime::createFromFormat('!Y-m-d', $d);
    return $t && $t->format('Y-m-d') === $d ? $d : '';
}

function demandes_est_mineur(string $naissance): bool
{
    $d = demandes_date_valide($naissance);
    return $d !== '' && (new DateTime($d))->diff(new DateTime('today'))->y < 18;
}

function demandes_date_fr(?string $d, bool $heure = false): string
{
    if (!$d) {
        return '';
    }
    $t = strtotime($d);
    return $t ? date($heure ? 'd/m/Y à H:i' : 'd/m/Y', $t) : $d;
}

// ── Formulaires publics : affichage ──────────────────────────

/** Une condition (« si » / « requis ») est-elle remplie pour ces valeurs ? */
function demandes_condition($cond, array $valeurs): bool
{
    if ($cond === true || $cond === false) {
        return $cond;
    }
    if ($cond === 'mineur') {
        return demandes_est_mineur((string) ($valeurs['date_naissance'] ?? ''));
    }
    if (is_array($cond)) {
        return (string) ($valeurs[$cond['cle']] ?? '') === (string) $cond['val'];
    }
    return false;
}

function demandes_attr_si($si): string
{
    if ($si === 'mineur') {
        return ' data-si-mineur';
    }
    if (is_array($si)) {
        return ' data-si-cle="' . htmlspecialchars($si['cle']) . '" data-si-val="' . htmlspecialchars((string) $si['val']) . '"';
    }
    return '';
}

/** Affiche les sections d'un formulaire public avec les valeurs déjà saisies et les erreurs. */
function demandes_afficher_formulaire(array $sections, array $valeurs, array $erreurs): void
{
    $n = 0;
    foreach ($sections as $s) {
        $n++;
        echo '<fieldset class="wp-dem-section"' . demandes_attr_si($s['si'] ?? null) . '>';
        echo '<legend class="wp-dem-section__titre"><span class="wp-dem-section__num">' . $n . '</span>' . htmlspecialchars($s['titre']) . '</legend>';
        if (!empty($s['intro'])) {
            echo '<p class="wp-dem-section__intro">' . htmlspecialchars($s['intro']) . '</p>';
        }
        echo '<div class="wp-dem-grille">';
        foreach ($s['champs'] as $c) {
            demandes_afficher_champ($c, $valeurs, $erreurs[$c['cle']] ?? null);
        }
        echo '</div></fieldset>';
    }
}

function demandes_afficher_champ(array $c, array $valeurs, ?string $erreur): void
{
    $cle = $c['cle'];
    $id = 'f-' . $cle;
    $v = $valeurs[$cle] ?? ($c['type'] === 'cases' ? [] : '');
    $req = $c['requis'] ?? false;
    $toujours = $req === true;
    $etoile = $req !== false ? ' <span class="wp-dem-req" aria-hidden="true"' . ($toujours ? '' : ' data-req-cond') . '>*</span>' : '';
    $large = in_array($c['type'], ['textarea', 'cases', 'case', 'radio', 'lieu'], true) ? ' wp-dem-champ--large' : '';
    $attrReq = $toujours ? ' required' : '';
    $condReq = '';
    if ($req === 'mineur') {
        $condReq = ' data-requis-mineur';
    } elseif (is_array($req)) {
        $condReq = ' data-requis-cle="' . htmlspecialchars($req['cle']) . '" data-requis-val="' . htmlspecialchars((string) $req['val']) . '"';
    }
    $err = $erreur !== null ? ' aria-invalid="true" aria-describedby="' . $id . '-err"' : '';
    $e = fn ($s) => htmlspecialchars((string) $s);

    echo '<div class="wip-field wp-dem-champ' . $large . ($erreur !== null ? ' wp-dem-champ--erreur' : '') . '"' . demandes_attr_si($c['si'] ?? null) . $condReq . '>';
    switch ($c['type']) {
        case 'case':
            echo '<label class="wip-checkbox wp-dem-case"><input type="checkbox" name="' . $e($cle) . '" value="1" id="' . $id . '"' . ((string) $v === '1' ? ' checked' : '') . $attrReq . $err . '> <span>' . $e($c['label']) . $etoile . '</span></label>';
            break;
        case 'cases':
            echo '<fieldset class="wp-dem-choix" id="' . $id . '"' . ($toujours ? ' data-une-au-moins' : '') . '><legend class="wip-field__label">' . $e($c['label']) . $etoile . '</legend><div class="wp-dem-choix__grille">';
            foreach ($c['options'] as $k => $l) {
                echo '<label class="wip-checkbox wp-dem-case"><input type="checkbox" name="' . $e($cle) . '[]" value="' . $e($k) . '"' . (in_array((string) $k, array_map('strval', (array) $v), true) ? ' checked' : '') . '> <span>' . $e($l) . '</span></label>';
            }
            echo '</div></fieldset>';
            break;
        case 'radio':
            echo '<fieldset class="wp-dem-choix" id="' . $id . '"><legend class="wip-field__label">' . $e($c['label']) . $etoile . '</legend><div class="wp-dem-choix__ligne">';
            foreach ($c['options'] as $k => $l) {
                echo '<label class="wip-radio wp-dem-case"><input type="radio" name="' . $e($cle) . '" value="' . $e($k) . '"' . ((string) $v === (string) $k ? ' checked' : '') . $attrReq . '> <span>' . $e($l) . '</span></label>';
            }
            echo '</div></fieldset>';
            break;
        case 'select':
        case 'lieu':
            echo '<label class="wip-field__label" for="' . $id . '">' . $e($c['label']) . $etoile . '</label>';
            echo '<select class="wip-select" name="' . $e($cle) . '" id="' . $id . '"' . $attrReq . $err . '><option value="">— Choisir —</option>';
            foreach ($c['options'] as $k => $l) {
                echo '<option value="' . $e($k) . '"' . ((string) $v === (string) $k ? ' selected' : '') . '>' . $e($l) . '</option>';
            }
            echo '</select>';
            break;
        case 'textarea':
            echo '<label class="wip-field__label" for="' . $id . '">' . $e($c['label']) . $etoile . '</label>';
            echo '<textarea class="wip-textarea" name="' . $e($cle) . '" id="' . $id . '" rows="4" maxlength="5000"' . $attrReq . $err . '>' . $e($v) . '</textarea>';
            break;
        case 'fichier':
            echo '<label class="wip-field__label" for="' . $id . '">' . $e($c['label']) . $etoile . '</label>';
            echo '<input class="wip-input" type="file" name="' . $e($cle) . '" id="' . $id . '" accept="' . (!empty($c['pdf']) ? 'application/pdf,.pdf' : 'application/pdf,image/png,image/jpeg,.pdf,.png,.jpg,.jpeg') . '"' . $attrReq . $err . '>';
            break;
        default:
            $types = ['email' => 'email', 'tel' => 'tel', 'date' => 'date', 'nombre' => 'number'];
            echo '<label class="wip-field__label" for="' . $id . '">' . $e($c['label']) . $etoile . '</label>';
            echo '<input class="wip-input" type="' . ($types[$c['type']] ?? 'text') . '" name="' . $e($cle) . '" id="' . $id . '" value="' . $e($v) . '"'
                . (!empty($c['auto']) ? ' autocomplete="' . $e($c['auto']) . '"' : '') . ($c['type'] === 'nombre' ? ' min="1" max="104"' : ' maxlength="200"')
                . ($c['type'] === 'date' && $c['cle'] === 'date_naissance' ? ' max="' . date('Y-m-d') . '"' : '') . $attrReq . $err . '>';
    }
    if (!empty($c['aide'])) {
        echo '<p class="wip-field__hint">' . $e($c['aide']) . '</p>';
    }
    if ($erreur !== null) {
        echo '<p class="wp-dem-erreur" id="' . $id . '-err">' . $e($erreur) . '</p>';
    }
    echo '</div>';
}

// ── Formulaires publics : validation ─────────────────────────

/** Valide la saisie. Renvoie [valeurs propres, erreurs (cle => message), fichiers acceptés (cle => $_FILES[x])]. */
function demandes_valider(array $sections, array $post, array $files): array
{
    $valeurs = [];
    $erreurs = [];
    $fichiers = [];
    $champs = [];
    foreach ($sections as $s) {
        foreach ($s['champs'] as $c) {
            $champs[$c['cle']] = $c;
        }
    }
    // 1. Nettoyage
    foreach ($champs as $cle => $c) {
        $brut = $post[$cle] ?? null;
        switch ($c['type']) {
            case 'case':
                $valeurs[$cle] = (string) $brut === '1' ? '1' : '';
                break;
            case 'cases':
                $valeurs[$cle] = array_values(array_intersect(array_keys($c['options']), array_map('strval', (array) $brut)));
                break;
            case 'radio':
            case 'select':
            case 'lieu':
                $valeurs[$cle] = isset($c['options'][(string) $brut]) ? (string) $brut : '';
                break;
            case 'fichier':
                break;
            case 'textarea':
                $valeurs[$cle] = mb_substr(trim(str_replace("\r\n", "\n", (string) $brut)), 0, 5000);
                break;
            default:
                $valeurs[$cle] = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $brut)), 0, 200);
        }
    }
    // 2. Contrôles
    foreach ($champs as $cle => $c) {
        $visible = !isset($c['si']) || demandes_condition($c['si'], $valeurs);
        $requis = $visible && demandes_condition($c['requis'] ?? false, $valeurs);
        if ($c['type'] === 'fichier') {
            $f = $files[$cle] ?? null;
            if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $err = demandes_controle_fichier($f, !empty($c['pdf']));
                if ($err) {
                    $erreurs[$cle] = $err;
                } else {
                    $fichiers[$cle] = $f;
                }
            } elseif ($requis) {
                $erreurs[$cle] = 'Ce document est obligatoire.';
            }
            continue;
        }
        if (!$visible) {
            $valeurs[$cle] = $c['type'] === 'cases' ? [] : '';
            continue;
        }
        $v = $valeurs[$cle];
        if ($requis && ($v === '' || $v === [])) {
            $erreurs[$cle] = $c['type'] === 'case' ? 'Cette case doit être cochée.' : ($c['type'] === 'cases' ? 'Choisissez au moins une option.' : 'Ce champ est obligatoire.');
            continue;
        }
        if ($v === '' || $v === []) {
            continue;
        }
        if ($c['type'] === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
            $erreurs[$cle] = 'Adresse e-mail invalide.';
        } elseif ($c['type'] === 'tel' && !preg_match('/^[+0-9 ().\-]{6,25}$/', $v)) {
            $erreurs[$cle] = 'Numéro de téléphone invalide.';
        } elseif ($c['type'] === 'date' && demandes_date_valide($v) === '') {
            $erreurs[$cle] = 'Date invalide.';
        } elseif ($c['type'] === 'date' && $cle === 'date_naissance' && ($v > date('Y-m-d') || $v < '1920-01-01')) {
            $erreurs[$cle] = 'Date de naissance invalide.';
        } elseif ($c['type'] === 'nombre' && (!ctype_digit($v) || (int) $v < 1 || (int) $v > 104)) {
            $erreurs[$cle] = 'Nombre de semaines invalide.';
        }
    }
    if (($valeurs['stage_date_debut'] ?? '') !== '' && ($valeurs['stage_date_fin'] ?? '') !== '' && $valeurs['stage_date_fin'] < $valeurs['stage_date_debut']) {
        $erreurs['stage_date_fin'] = 'La date de fin doit suivre la date de début.';
    }
    if (isset($valeurs['email'])) {
        $valeurs['email'] = mb_strtolower($valeurs['email']);
    }
    return [$valeurs, $erreurs, $fichiers];
}

/** Contrôle d'un fichier envoyé : taille, type réel (PDF, PNG, JPEG). Renvoie un message d'erreur ou null. */
function demandes_controle_fichier(array $f, bool $pdfSeul = false): ?string
{
    if (($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($f['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE || ($f['size'] ?? 0) > DEMANDES_FICHIER_MAX) {
        return 'Fichier trop lourd (10 Mo maximum).';
    }
    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return 'Le fichier n’a pas pu être reçu, réessayez.';
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ok = $pdfSeul ? ['application/pdf'] : ['application/pdf', 'image/png', 'image/jpeg'];
    if (!in_array($mime, $ok, true)) {
        return $pdfSeul ? 'Format accepté : PDF.' : 'Formats acceptés : PDF, PNG, JPG.';
    }
    return null;
}

/** Range un fichier reçu (déjà contrôlé) et l'enregistre. Remplace le précédent de même clé. */
function demandes_fichier_ranger(int $demandeId, string $cle, array $f): void
{
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'][$mime] ?? 'bin';
    $rel = $demandeId . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
    demandes_dir('fichiers/' . $demandeId);
    if (!move_uploaded_file($f['tmp_name'], demandes_dir('fichiers') . '/' . $rel)) {
        throw new RuntimeException('fichier non enregistré');
    }
    foreach (demandes_fichiers($demandeId, $cle) as $ancien) {
        @unlink(demandes_dir('fichiers') . '/' . $ancien['chemin']);
        demandes_db()->prepare('DELETE FROM fichiers WHERE id = ?')->execute([$ancien['id']]);
    }
    $nom = mb_substr(preg_replace('/[^\p{L}\p{N} ._()\-]/u', '_', basename((string) $f['name'])) ?: ('document.' . $ext), 0, 120);
    demandes_db()->prepare('INSERT INTO fichiers (demande_id, cle, nom_original, chemin, mime, taille, depose_le) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$demandeId, $cle, $nom, $rel, $mime, (int) $f['size'], demandes_maintenant()]);
}

function demandes_fichiers(int $demandeId, ?string $cle = null): array
{
    $st = demandes_db()->prepare('SELECT * FROM fichiers WHERE demande_id = ?' . ($cle !== null ? ' AND cle = ?' : '') . ' ORDER BY id');
    $st->execute($cle !== null ? [$demandeId, $cle] : [$demandeId]);
    return $st->fetchAll();
}

function demandes_fichier(int $id): ?array
{
    $st = demandes_db()->prepare('SELECT * FROM fichiers WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function demandes_pieces_demandees(int $demandeId): array
{
    $st = demandes_db()->prepare('SELECT * FROM pieces_demandees WHERE demande_id = ? ORDER BY id');
    $st->execute([$demandeId]);
    return $st->fetchAll();
}

/** Pièces attendues à l'étape 2 : [cle => [libelle, obligatoire, fichier|null]]. */
function demandes_pieces_attendues(array $d): array
{
    $cat = demandes_documents_catalogue();
    $out = [];
    foreach (demandes_documents_requis($d) as $cle => $oblig) {
        $out[$cle] = ['libelle' => $cat[$cle], 'obligatoire' => $oblig, 'aide' => '', 'fichier' => demandes_fichiers((int) $d['id'], $cle)[0] ?? null];
    }
    if ($d['type'] === 'mobilite') {
        foreach (demandes_lieu_documents((int) ($d['donnees']['lieu_id'] ?? 0)) as $p) {
            $cle = 'lieu' . $p['id'];
            $out[$cle] = ['libelle' => $p['nom'], 'obligatoire' => (bool) $p['obligatoire'], 'aide' => $p['description'], 'projet' => true, 'fichier' => demandes_fichiers((int) $d['id'], $cle)[0] ?? null];
        }
    }
    foreach (demandes_pieces_demandees((int) $d['id']) as $p) {
        $cle = 'sup' . $p['id'];
        $out[$cle] = ['libelle' => $p['nom'], 'obligatoire' => true, 'aide' => $p['description'], 'fichier' => demandes_fichiers((int) $d['id'], $cle)[0] ?? null];
    }
    return $out;
}

function demandes_pieces_completes(array $d): bool
{
    foreach (demandes_pieces_attendues($d) as $p) {
        if ($p['obligatoire'] && !$p['fichier']) {
            return false;
        }
    }
    if ($d['type'] === 'mobilite' && ($d['donnees']['date_expiration_passeport'] ?? '') === '') {
        return false;
    }
    return true;
}

// ── Anti-robot (sans cookie ni service tiers) ────────────────

/** Jeton de formulaire signé (date d'affichage). */
function demandes_jeton_formulaire(): string
{
    $t = (string) time();
    return $t . '.' . hash_hmac('sha256', 'form|' . $t, demandes_secret());
}

function demandes_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    // Derrière le proxy du cœur (réseau NetBird 100.64.0.0/10) : adresse transmise par nginx
    if (preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip) && !empty($_SERVER['HTTP_X_REAL_IP'])) {
        $ip = (string) $_SERVER['HTTP_X_REAL_IP'];   // posé (écrasé) par nginx sur le cœur
    }
    return $ip;
}

function demandes_ip_hash(): string
{
    return substr(hash_hmac('sha256', 'ip|' . demandes_ip(), demandes_secret()), 0, 32);
}

/** Contrôle anti-robot d'un envoi public. Renvoie un message d'erreur ou null. Enregistre l'envoi si accepté. */
function demandes_controle_envoi(array $post): ?string
{
    if (trim((string) ($post['site_web'] ?? '')) !== '') {
        return 'Envoi refusé.';   // champ piège rempli : robot
    }
    $j = explode('.', (string) ($post['jf'] ?? ''), 2);
    if (count($j) !== 2 || !ctype_digit($j[0]) || !hash_equals(hash_hmac('sha256', 'form|' . $j[0], demandes_secret()), $j[1])) {
        return 'Le formulaire a expiré : vérifiez vos réponses et renvoyez-le.';
    }
    $age = time() - (int) $j[0];
    if ($age < DEMANDES_DELAI_MIN) {
        return 'Envoi trop rapide : vérifiez vos réponses et renvoyez le formulaire.';
    }
    if ($age > 6 * 3600) {
        return 'Le formulaire a expiré : vérifiez vos réponses et renvoyez-le.';
    }
    $db = demandes_db();
    $db->prepare('DELETE FROM envois WHERE le < ?')->execute([time() - 3600]);
    $st = $db->prepare('SELECT COUNT(*) FROM envois WHERE ip_hash = ?');
    $st->execute([demandes_ip_hash()]);
    if ((int) $st->fetchColumn() >= DEMANDES_LIMITE_HEURE) {
        return 'Trop d’envois depuis votre connexion : réessayez dans une heure ou écrivez à ' . DEMANDES_CONTACT . '.';
    }
    $db->prepare('INSERT INTO envois (ip_hash, le) VALUES (?, ?)')->execute([demandes_ip_hash(), time()]);
    return null;
}

function demandes_champs_antirobot(): string
{
    // Après une erreur de saisie, on garde le jeton d'origine (sinon le délai minimum repartirait de zéro)
    $jf = (string) ($_POST['jf'] ?? '');
    $j = explode('.', $jf, 2);
    $valide = count($j) === 2 && ctype_digit($j[0]) && time() - (int) $j[0] < 6 * 3600 && hash_equals(hash_hmac('sha256', 'form|' . $j[0], demandes_secret()), $j[1]);
    return '<input type="hidden" name="jf" value="' . htmlspecialchars($valide ? $jf : demandes_jeton_formulaire()) . '">'
        . '<div class="wp-dem-piege" aria-hidden="true"><label>Ne pas remplir <input type="text" name="site_web" tabindex="-1" autocomplete="off"></label></div>';
}

// ── Création d'une demande ───────────────────────────────────

/** Enregistre une demande publique validée. Renvoie [id, jeton de suivi (candidatures) ou null]. */
function demandes_creer(string $type, array $valeurs, array $fichiers): array
{
    $col = ['prenom', 'nom', 'email', 'telephone', 'date_naissance'];
    $donnees = array_diff_key($valeurs, array_flip([...$col, 'consentement_rgpd']));
    $now = demandes_maintenant();
    $db = demandes_db();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO demandes (type, cree_le, modifie_le, prenom, nom, email, telephone, date_naissance, donnees, statut, consentement_le, ip_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $type, $now, $now, $valeurs['prenom'], mb_strtoupper($valeurs['nom']), $valeurs['email'], $valeurs['telephone'] ?? '',
                ($valeurs['date_naissance'] ?? '') ?: null, json_encode($donnees, JSON_UNESCAPED_UNICODE),
                $type === 'rdv' ? 'depot_demande' : 'recue', $now, demandes_ip_hash(),
            ]);
        $id = (int) $db->lastInsertId();
        foreach ($fichiers as $cle => $f) {
            demandes_fichier_ranger($id, $cle, $f);
        }
        demandes_historique_ajouter($id, 'public', 'creation', $type === 'rdv' ? 'Demande envoyée depuis le formulaire public' : 'Candidature envoyée depuis le formulaire public', true);
        $jeton = $type === 'rdv' ? null : demandes_nouveau_jeton($id);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        foreach (demandes_fichiers($id ?? 0) as $f) {
            @unlink(demandes_dir('fichiers') . '/' . $f['chemin']);
        }
        throw $e;
    }
    return [$id, $jeton];
}

// ── Affichage d'une valeur (fiche, export) ───────────────────

function demandes_valeur_texte(array $c, $v): string
{
    if ($v === null || $v === '' || $v === []) {
        return '';
    }
    switch ($c['type']) {
        case 'case':
            return $v === '1' ? 'Oui' : '';
        case 'cases':
            return implode(', ', array_map(fn ($k) => $c['options'][$k] ?? $k, (array) $v));
        case 'radio':
        case 'select':
            return (string) ($c['options'][$v] ?? $v);
        case 'lieu':
            return (string) (demandes_lieu((int) $v)['nom'] ?? ('Projet n°' . $v));
        case 'date':
            return demandes_date_fr((string) $v);
    }
    return (string) $v;
}

function demandes_valeur(array $d, string $cle)
{
    return in_array($cle, ['prenom', 'nom', 'email', 'telephone', 'date_naissance'], true) ? ($d[$cle] ?? '') : ($d['donnees'][$cle] ?? '');
}

function demandes_nom_complet(array $d): string
{
    return trim($d['prenom'] . ' ' . $d['nom']);
}

function demandes_age(?string $naissance): ?int
{
    $d = demandes_date_valide((string) $naissance);
    return $d !== '' ? (new DateTime($d))->diff(new DateTime('today'))->y : null;
}

// ── Mails ────────────────────────────────────────────────────

/**
 * Envoie un mail mis en page (charte Wipsee). $paragraphes : HTML déjà échappé.
 * Renvoie null si parti, sinon le message d'erreur.
 */
function demandes_mail(array|string $a, string $sujet, string $titre, array $paragraphes, ?array $bouton = null, ?string $replyTo = null): ?string
{
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $logo = $e(APP_LOGO_BLANC);
    $corps = implode('', array_map(fn ($p) => '<p style="color:#444;font-size:15px;line-height:1.6;margin:0 0 14px;">' . $p . '</p>', $paragraphes));
    $btn = $bouton ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px auto 6px;"><tr><td><a href="' . $e($bouton[1]) . '" style="background:#00556b;color:#ffffff;padding:13px 26px;text-decoration:none;border-radius:6px;font-size:15px;display:inline-block;font-weight:bold;">' . $e($bouton[0]) . '</a></td></tr></table>' : '';
    $emetteur = $e(DEMANDES_EMETTEUR);
    $contact = $e(DEMANDES_CONTACT);
    $annee = date('Y');
    $html = <<<HTML
<div style="background-color:#f2f4f5;padding:32px 0;font-family:Arial,Helvetica,sans-serif;">
  <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
    <div style="background:#00556b;padding:26px;text-align:center;">
      <img src="{$logo}" alt="Wipsee" style="height:48px;">
      <h1 style="color:#ffffff;margin:14px 0 0;font-size:21px;">{$e($titre)}</h1>
    </div>
    <div style="padding:30px 36px;">{$corps}{$btn}</div>
    <div style="background:#00556b;padding:16px;text-align:center;">
      <p style="color:#ffffff;font-size:12px;margin:0;">© {$annee} {$emetteur} · <a href="mailto:{$contact}" style="color:#ffffff;">{$contact}</a></p>
    </div>
  </div>
</div>
HTML;
    $texte = $titre . "\n\n" . implode("\n\n", array_map(fn ($p) => html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<li>'], ["\n", "\n", "\n- "], $p)), ENT_QUOTES, 'UTF-8'), $paragraphes))
        . ($bouton ? "\n\n" . $bouton[0] . " :\n" . $bouton[1] : '') . "\n\n— " . DEMANDES_EMETTEUR . "\n" . DEMANDES_CONTACT . "\n";
    try {
        if (!defined('BADGES_SMTP_HOST') || BADGES_SMTP_HOST === '') {
            throw new RuntimeException('envoi de mails non configuré (BADGES_SMTP_* dans config.php)');
        }
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host       = BADGES_SMTP_HOST;
        $m->Port       = defined('BADGES_SMTP_PORT') ? BADGES_SMTP_PORT : 587;
        $m->SMTPAuth   = true;
        $m->Username   = BADGES_SMTP_USER;
        $m->Password   = BADGES_SMTP_PASS;
        $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $m->CharSet    = PHPMailer::CHARSET_UTF8;
        $m->Timeout    = 20;
        $m->setFrom(BADGES_SMTP_FROM, DEMANDES_EMETTEUR);
        $m->addReplyTo($replyTo ?: DEMANDES_CONTACT);
        foreach ((array) $a as $dest) {
            $m->addAddress($dest);
        }
        $m->isHTML(true);
        $m->Subject = $sujet;
        $m->Body    = $html;
        $m->AltBody = $texte;
        $m->send();
        return null;
    } catch (Throwable $ex) {
        $err = mb_substr($ex->getMessage(), 0, 300);
        error_log('demandes : mail « ' . $sujet . ' » non envoyé : ' . $err);
        return $err;
    }
}

/** Destinataires des notifications d'équipe. */
function demandes_destinataires_equipe(): array
{
    $l = defined('DEMANDES_NOTIF_EMAILS') ? (array) DEMANDES_NOTIF_EMAILS : [DEMANDES_CONTACT];
    return array_values(array_filter($l, fn ($x) => filter_var($x, FILTER_VALIDATE_EMAIL)));
}

/** Mails d'une nouvelle demande : accusé de réception + notification d'équipe. */
function demandes_mails_creation(array $d, ?string $jeton): void
{
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $t = demandes_types()[$d['type']];
    if ($d['type'] === 'rdv') {
        $mode = demandes_champs('rdv')['mode_rdv']['options'][$d['donnees']['mode_rdv'] ?? ''] ?? '';
        $err = demandes_mail($d['email'], 'Votre demande a bien été reçue — Wipsee', 'Merci ' . $d['prenom'] . ' !', [
            'Nous avons bien reçu votre demande de rendez-vous ou d’information. Un membre de l’équipe vous recontacte rapidement' . ($mode !== '' ? ' (' . $e(mb_strtolower($mode)) . ')' : '') . '.',
            'Pour toute précision, répondez simplement à ce mail.',
        ]);
    } else {
        $lieuL = $d['type'] === 'mobilite' ? demandes_lieu((int) ($d['donnees']['lieu_id'] ?? 0)) : null;
        $lieu = (string) ($lieuL['nom'] ?? '');
        $infopack = (string) ($lieuL['infopack_url'] ?? '');
        $err = demandes_mail($d['email'], 'Votre candidature a bien été reçue — Wipsee', 'Merci ' . $d['prenom'] . ' !', [
            'Nous avons bien reçu votre ' . $e(mb_strtolower($t['titre'])) . ($lieu !== '' ? ' pour le projet <strong>' . $e($lieu) . '</strong>' : '') . '.'
                . ($infopack !== '' ? ' Pour (re)lire l’info pack du projet : <a href="' . $e($infopack) . '">' . $e($infopack) . '</a>.' : ''),
            'L’équipe va vérifier vos informations. Vous recevrez ensuite un mail pour déposer vos pièces justificatives.',
            'Vous pouvez suivre l’avancement de votre dossier à tout moment avec votre lien personnel ci-dessous. <strong>Gardez ce mail</strong> : ce lien est privé, ne le partagez pas.',
        ], ['Suivre ma candidature', demandes_url_suivi((string) $jeton)]);
    }
    demandes_historique_ajouter((int) $d['id'], 'système', 'mail', $err === null ? 'Accusé de réception envoyé à ' . $d['email'] : 'Accusé de réception NON envoyé : ' . $err);

    $lien = demandes_url('/equipe/demandes/fiche.php?id=' . $d['id']);
    $resume = [
        '<strong>' . $e(demandes_nom_complet($d)) . '</strong> — ' . $e($d['email']) . ($d['telephone'] !== '' ? ' — ' . $e($d['telephone']) : ''),
    ];
    if ($d['type'] === 'rdv') {
        $ch = demandes_champs('rdv');
        $resume[] = 'Situation : ' . $e(demandes_valeur_texte($ch['statut'], $d['donnees']['statut'] ?? '')) . '<br>Échange souhaité : ' . $e(demandes_valeur_texte($ch['mode_rdv'], $d['donnees']['mode_rdv'] ?? ''))
            . '<br>Attentes : ' . $e(demandes_valeur_texte($ch['attentes'], $d['donnees']['attentes'] ?? []));
        $resume[] = 'Demande :<br>' . nl2br($e($d['donnees']['raison'] ?? ''));
    } elseif ($d['type'] === 'mobilite') {
        $resume[] = 'Projet : ' . $e(demandes_lieu((int) ($d['donnees']['lieu_id'] ?? 0))['nom'] ?? '?');
    }
    if (($d['donnees']['offre_publiee'] ?? '') !== '') {
        $resume[] = 'Suite à une offre publiée : ' . (($d['donnees']['offre_publiee'] ?? '') === 'oui' ? 'oui' . (($d['donnees']['offre_reference'] ?? '') !== '' ? ' — ' . $e($d['donnees']['offre_reference']) : '') : 'non');
    }
    $dest = demandes_destinataires_notif($d);
    $err = demandes_mail($dest, 'Nouvelle ' . ($d['type'] === 'rdv' ? 'demande de RDV' : 'candidature ' . mb_strtolower($t['court'])) . ' : ' . demandes_nom_complet($d), $t['titre'], $resume, ['Ouvrir la demande sur le portail', $lien], $d['email']);
    demandes_historique_ajouter((int) $d['id'], 'système', 'mail', $err === null ? 'Équipe prévenue (' . implode(', ', $dest) . ')' : 'Notification NON envoyée à ' . implode(', ', $dest) . ' : ' . $err);
}

// ── Pages publiques : gabarit ────────────────────────────────

function demandes_public_debut(string $titre, string $actif = ''): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    portal_render_head($titre, '  <meta name="robots" content="noindex">', false);
    echo '<body class="wp-badge-public wp-dem-public">';
    echo '<header class="wp-dem-public__head"><a href="/" class="wp-dem-public__logo" aria-label="Accueil"><img src="' . htmlspecialchars(portal_logo_horizontal()) . '" alt="' . htmlspecialchars(DEMANDES_EMETTEUR) . '"></a>';
    echo '<nav class="wp-dem-public__nav" aria-label="Démarches">';
    foreach (['accueil' => ['/', 'Accueil'], 'rdv' => ['/rdv/', 'Prendre rendez-vous'], 'candidature' => ['/candidature/', 'Candidater']] as $k => [$u, $l]) {
        echo '<a href="' . $u . '"' . ($k === $actif ? ' class="is-active" aria-current="page"' : '') . '>' . $l . '</a>';
    }
    echo '<a href="' . htmlspecialchars(DEMANDES_ELEARNING_URL) . '" target="_blank" rel="noopener">E-learning <span aria-hidden="true">↗</span></a>';
    echo '<a href="/equipe/" class="wp-dem-public__equipe">' . portal_icon('users', 16) . ' Connexion équipe</a>';
    echo '</nav></header>';
    echo '<main class="wp-badge-public__main">';
}

function demandes_public_fin(bool $script = true): void
{
    echo '</main><footer class="wp-badge-public__pied">© ' . date('Y') . ' ' . htmlspecialchars(DEMANDES_EMETTEUR) . ' · <a href="mailto:' . htmlspecialchars(DEMANDES_CONTACT) . '">' . htmlspecialchars(DEMANDES_CONTACT) . '</a></footer>';
    if ($script) {
        echo '<script src="/assets/demandes.js?v=' . htmlspecialchars(APP_VERSION) . '"></script>';
    }
    echo '</body></html>';
}

// ── Pages de l'équipe ────────────────────────────────────────

function demandes_flash(?string $nouveau = null): string
{
    portal_start_session();
    if ($nouveau !== null) {
        $_SESSION['flash_demandes'] = $nouveau;
        return '';
    }
    $f = (string) ($_SESSION['flash_demandes'] ?? '');
    unset($_SESSION['flash_demandes']);
    return $f;
}

function demandes_onglets(string $actif): void
{
    $c = demandes_compteurs();
    $o = [
        'rdv'          => ['/equipe/demandes/?g=rdv', 'Demandes de RDV', $c['rdv']],
        'candidatures' => ['/equipe/demandes/?g=candidatures', 'Candidatures', $c['candidatures']],
        'lieux'        => ['/equipe/demandes/lieux.php', 'Projets de mobilité', 0],
    ];
    echo '<nav class="wp-filters wp-badges-onglets" aria-label="Demandes">';
    foreach ($o as $k => [$url, $label, $n]) {
        echo '<a class="wp-filter-btn' . ($k === $actif ? ' is-active' : '') . '" href="' . $url . '"' . ($k === $actif ? ' aria-current="page"' : '') . '>' . $label
            . ($n > 0 ? ' <span class="wp-dem-compte" title="À traiter">' . $n . '</span>' : '') . '</a>';
    }
    echo '</nav>';
}

/** Personnes de l'équipe proposées pour « suivi par » (annuaire Keycloak, repli : rien). */
function demandes_equipe(): array
{
    require_once __DIR__ . '/acl-annuaire.php';
    $a = acl_annuaire();
    $out = [];
    foreach ($a['personnes'] ?? [] as $p) {
        $out[$p['email']] = $p['nom'];
    }
    return $out;
}

function demandes_nom_equipe(?string $email, ?array $equipe = null): string
{
    if (!$email) {
        return '';
    }
    $equipe ??= demandes_equipe();
    return $equipe[$email] ?? $email;
}

function demandes_auteur(array $user): string
{
    return trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')) ?: (string) ($user['email'] ?? '?');
}

/** Lignes CSV d'une liste de demandes d'un même groupe. */
function demandes_csv(array $liste, bool $sensibles): array
{
    $ctx = ['lieux' => demandes_lieux()];
    $types = array_unique(array_map(fn ($d) => $d['type'], $liste)) ?: ['rdv'];
    $colonnes = [];
    foreach ($types as $t) {
        foreach (demandes_champs($t, $ctx) as $cle => $c) {
            if ($c['type'] === 'fichier' || $cle === 'consentement_rgpd' || (!$sensibles && !empty($c['sensible']))) {
                continue;
            }
            $colonnes[$cle] ??= $c;
        }
    }
    $entete = ['N°', 'Type', 'Reçue le', 'Statut', 'Suivi par', ...array_map(fn ($c) => $c['label'], array_values($colonnes)), 'Notes internes'];
    $lignes = [$entete];
    $equipe = demandes_equipe();
    foreach ($liste as $d) {
        $l = [$d['id'], demandes_types()[$d['type']]['court'], demandes_date_fr($d['cree_le'], true), demandes_statut_libelle($d), demandes_nom_equipe($d['suivi_par'], $equipe)];
        foreach ($colonnes as $cle => $c) {
            $l[] = demandes_valeur_texte($c, demandes_valeur($d, $cle));
        }
        $l[] = $d['notes'];
        $lignes[] = $l;
    }
    return $lignes;
}
