<?php
// ============================================================
//  Badges numériques — v2.4.0
//  Repris de wipseeconnect.eu/badges (21/12/2026) et intégré au portail.
//
//  Gestion (catalogue, attribution, historique) : BADGES_GESTION_ROLES
//    (défaut groupe:administration + groupe:coordinateurs) et admins du portail.
//  Pages publiques sans connexion : /badges/v/<lien> (vérification)
//    et /badges/r/<lien> (page du ou de la titulaire : téléchargement, LinkedIn).
//
//  Stockage : data/badges/badges.sqlite + data/badges/{images,finaux,qr}/
// ============================================================

require_once __DIR__ . '/portal.php';
require_once __DIR__ . '/vendor/autoload.php';

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QRGdImagePNG;
use PHPMailer\PHPMailer\PHPMailer;

date_default_timezone_set('Europe/Paris');

const BADGES_EMETTEUR       = "Maison de l'Europe des Landes Wipsee";
const BADGES_LINKEDIN_ORGID = '20092596';   // page entreprise LinkedIn de la MDE40 Wipsee
const BADGES_IMAGE_MAX      = 5 * 1024 * 1024;

// ── Droits ───────────────────────────────────────────────────

function badges_peut_gerer(?array $user): bool
{
    return portal_peut_gerer_badges($user);
}

/** Ouvre une page de gestion : connexion + droits, sinon 403. */
function badges_require_gestion(string $redirect): array
{
    $user = portal_require_auth($redirect);
    if (!badges_peut_gerer($user)) {
        http_response_code(403);
        portal_render_head('Accès refusé');
        echo '<body>';
        portal_render_header($user, 'badges');
        echo '<main class="wp-main"><div class="wip-card" style="max-width:640px;margin:40px auto;">';
        echo '<h1 class="wip-card__title">Accès réservé</h1>';
        echo '<p class="wip-card__excerpt">La gestion des badges est réservée aux équipes Administration et Coordination.</p>';
        echo '<p><a class="wip-btn wip-btn--primary" href="/equipe/">Retour au portail</a></p></div></main>';
        portal_render_footer();
        echo '</body></html>';
        exit;
    }
    return $user;
}

// ── Stockage ─────────────────────────────────────────────────

function badges_dir(string $sous = ''): string
{
    $d = dirname(__DIR__) . '/data/badges' . ($sous !== '' ? '/' . $sous : '');
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    return $d;
}

function badges_db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . badges_dir() . '/badges.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000;');
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS badges (
  id          INTEGER PRIMARY KEY AUTOINCREMENT,
  nom         TEXT NOT NULL,
  description TEXT NOT NULL DEFAULT '',
  image       TEXT NOT NULL DEFAULT '',
  archive     INTEGER NOT NULL DEFAULT 0,
  cree_le     TEXT NOT NULL,
  cree_par    TEXT NOT NULL DEFAULT '',
  modifie_le  TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS destinataires (
  id     INTEGER PRIMARY KEY AUTOINCREMENT,
  nom    TEXT NOT NULL,
  prenom TEXT NOT NULL,
  email  TEXT NOT NULL UNIQUE COLLATE NOCASE
);
CREATE TABLE IF NOT EXISTS attributions (
  id               INTEGER PRIMARY KEY AUTOINCREMENT,
  lien             TEXT NOT NULL UNIQUE,
  badge_id         INTEGER NOT NULL REFERENCES badges(id),
  destinataire_id  INTEGER NOT NULL REFERENCES destinataires(id),
  date_attribution TEXT NOT NULL,
  attribue_par     TEXT NOT NULL DEFAULT '',
  attribue_par_nom TEXT NOT NULL DEFAULT '',
  mail_envoye_le   TEXT,
  mail_erreur      TEXT,
  revoque_le       TEXT,
  revoque_par      TEXT,
  revoque_motif    TEXT,
  origine          TEXT NOT NULL DEFAULT 'portail'
);
CREATE INDEX IF NOT EXISTS attributions_date ON attributions(date_attribution);
SQL);
    return $pdo;
}

function badges_maintenant(): string
{
    return date('Y-m-d H:i:s');
}

// ── Catalogue ────────────────────────────────────────────────

function badges_lister(bool $avecArchives = true): array
{
    $sql = 'SELECT b.*, (SELECT COUNT(*) FROM attributions a WHERE a.badge_id = b.id AND a.revoque_le IS NULL) AS nb
            FROM badges b' . ($avecArchives ? '' : ' WHERE b.archive = 0') . ' ORDER BY b.archive, b.nom COLLATE NOCASE';
    return badges_db()->query($sql)->fetchAll();
}

function badges_lire(int $id): ?array
{
    $q = badges_db()->prepare('SELECT b.*, (SELECT COUNT(*) FROM attributions a WHERE a.badge_id = b.id) AS nb_total FROM badges b WHERE b.id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** Crée ou met à jour un badge. $fichier = entrée de $_FILES (facultative en modification). */
function badges_enregistrer(?int $id, string $nom, string $description, array $fichier, array $user): int
{
    $nom = trim($nom);
    $description = trim(str_replace("\r\n", "\n", $description));
    if ($nom === '' || mb_strlen($nom) > 120) {
        throw new RuntimeException('Le nom du badge est obligatoire (120 caractères au plus).');
    }
    if (mb_strlen($description) > 4000) {
        throw new RuntimeException('La description est trop longue (4 000 caractères au plus).');
    }
    $image = null;
    if (($fichier['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $image = badges_image_enregistrer($fichier);
    } elseif ($id === null) {
        throw new RuntimeException('Ajoutez l’image du badge (PNG, JPEG, WebP ou GIF).');
    }
    $db = badges_db();
    $now = badges_maintenant();
    if ($id === null) {
        $q = $db->prepare('INSERT INTO badges (nom, description, image, cree_le, cree_par, modifie_le) VALUES (?, ?, ?, ?, ?, ?)');
        $q->execute([$nom, $description, $image, $now, (string) ($user['email'] ?? ''), $now]);
        return (int) $db->lastInsertId();
    }
    if ($image !== null) {
        $q = $db->prepare('UPDATE badges SET nom = ?, description = ?, image = ?, modifie_le = ? WHERE id = ?');
        $q->execute([$nom, $description, $image, $now, $id]);
    } else {
        $q = $db->prepare('UPDATE badges SET nom = ?, description = ?, modifie_le = ? WHERE id = ?');
        $q->execute([$nom, $description, $now, $id]);
    }
    return $id;
}

/** Archive (retire du formulaire d'attribution) un badge déjà attribué, supprime sinon. */
function badges_supprimer_ou_archiver(int $id): string
{
    $b = badges_lire($id);
    if (!$b) {
        return '';
    }
    if ((int) $b['nb_total'] > 0) {
        badges_db()->prepare('UPDATE badges SET archive = 1, modifie_le = ? WHERE id = ?')->execute([badges_maintenant(), $id]);
        return 'archive';
    }
    badges_db()->prepare('DELETE FROM badges WHERE id = ?')->execute([$id]);
    return 'supprime';
}

function badges_restaurer(int $id): void
{
    badges_db()->prepare('UPDATE badges SET archive = 0, modifie_le = ? WHERE id = ?')->execute([badges_maintenant(), $id]);
}

// ── Images ───────────────────────────────────────────────────

/** Contrôle et ré-encode l'image envoyée en PNG (nom aléatoire). Renvoie le nom du fichier. */
function badges_image_enregistrer(array $f): string
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'] ?? '')) {
        throw new RuntimeException('L’image n’a pas pu être reçue.');
    }
    if ((int) $f['size'] > BADGES_IMAGE_MAX) {
        throw new RuntimeException('Image trop lourde (5 Mo au plus).');
    }
    return badges_image_depuis_fichier($f['tmp_name']);
}

/** Ré-encode un fichier image en PNG ≤ 800 px (transparence conservée) dans data/badges/images. */
function badges_image_depuis_fichier(string $chemin): string
{
    $info = @getimagesize($chemin);
    $src = match ($info[2] ?? 0) {
        IMAGETYPE_PNG  => @imagecreatefrompng($chemin),
        IMAGETYPE_JPEG => @imagecreatefromjpeg($chemin),
        IMAGETYPE_GIF  => @imagecreatefromgif($chemin),
        IMAGETYPE_WEBP => @imagecreatefromwebp($chemin),
        default        => false,
    };
    if (!$src) {
        throw new RuntimeException('Format non reconnu : envoyez une image PNG, JPEG, WebP ou GIF.');
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $r = min(1, 800 / max($w, $h));
    $nw = max(1, (int) round($w * $r));
    $nh = max(1, (int) round($h * $r));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $nomFichier = bin2hex(random_bytes(16)) . '.png';
    imagepng($dst, badges_dir('images') . '/' . $nomFichier, 9);
    imagedestroy($src);
    imagedestroy($dst);
    return $nomFichier;
}

function badges_url_publique(string $chemin): string
{
    return rtrim(APP_URL, '/') . $chemin;
}

function badges_url_image(string $image): string
{
    return badges_url_publique('/badges/media.php?t=badge&f=' . rawurlencode($image));
}

function badges_url_verif(string $lien): string
{
    return badges_url_publique('/badges/v/' . $lien);
}

function badges_url_recu(string $lien): string
{
    return badges_url_publique('/badges/r/' . $lien);
}

/** QR code PNG de vérification (généré une fois, puis gardé). */
function badges_qr_fichier(string $lien): string
{
    $f = badges_dir('qr') . '/' . $lien . '.png';
    if (!is_file($f)) {
        $opt = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'outputBase64'  => false,
            'scale'         => 10,
            'quietzoneSize' => 2,
        ]);
        file_put_contents($f, (new QRCode($opt))->render(badges_url_verif($lien)), LOCK_EX);
    }
    return $f;
}

/** Image téléchargeable : badge + QR de vérification (PNG 800 × 1000). */
function badges_image_finale(array $a, bool $forcer = false): string
{
    $f = badges_dir('finaux') . '/' . $a['lien'] . '.png';
    if (is_file($f) && !$forcer) {
        return $f;
    }
    $W = 800;
    $H = 1000;
    $img = imagecreatetruecolor($W, $H);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    imagealphablending($img, true);

    $srcFichier = badges_dir('images') . '/' . $a['image'];
    $badge = is_file($srcFichier) ? @imagecreatefrompng($srcFichier) : false;
    if ($badge) {
        $bw = imagesx($badge);
        $bh = imagesy($badge);
        $r = min(600 / $bw, 600 / $bh);
        $nw = (int) round($bw * $r);
        $nh = (int) round($bh * $r);
        imagecopyresampled($img, $badge, (int) (($W - $nw) / 2), 40 + (int) ((600 - $nh) / 2), 0, 0, $nw, $nh, $bw, $bh);
        imagedestroy($badge);
    }
    $qr = @imagecreatefrompng(badges_qr_fichier($a['lien']));
    if ($qr) {
        imagecopyresampled($img, $qr, (int) (($W - 300) / 2), 670, 0, 0, 300, 300, imagesx($qr), imagesy($qr));
        imagedestroy($qr);
    }
    imagepng($img, $f, 9);
    imagedestroy($img);
    return $f;
}

// ── Attributions ─────────────────────────────────────────────

const BADGES_SELECT_ATTR = 'SELECT a.*, b.nom AS badge_nom, b.description AS badge_description, b.image,
       d.nom, d.prenom, d.email
  FROM attributions a
  JOIN badges b ON b.id = a.badge_id
  JOIN destinataires d ON d.id = a.destinataire_id';

function badges_lien_valide(string $lien): bool
{
    return (bool) preg_match('/^[a-f0-9]{32}$/', $lien);
}

function badges_attribution(string $lien): ?array
{
    if (!badges_lien_valide($lien)) {
        return null;
    }
    $q = badges_db()->prepare(BADGES_SELECT_ATTR . ' WHERE a.lien = ?');
    $q->execute([$lien]);
    return $q->fetch() ?: null;
}

function badges_attributions(string $annee = '', string $recherche = '', int $badgeId = 0): array
{
    $where = [];
    $p = [];
    if ($annee !== '') {
        $where[] = "strftime('%Y', a.date_attribution) = ?";
        $p[] = $annee;
    }
    if ($badgeId > 0) {
        $where[] = 'a.badge_id = ?';
        $p[] = $badgeId;
    }
    if ($recherche !== '') {
        $where[] = "(d.nom LIKE ? OR d.prenom LIKE ? OR d.email LIKE ? OR (d.prenom || ' ' || d.nom) LIKE ? OR b.nom LIKE ?)";
        array_push($p, ...array_fill(0, 5, '%' . $recherche . '%'));
    }
    $sql = BADGES_SELECT_ATTR . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY a.date_attribution DESC, a.id DESC';
    $q = badges_db()->prepare($sql);
    $q->execute($p);
    return $q->fetchAll();
}

function badges_annees(): array
{
    return badges_db()->query("SELECT DISTINCT strftime('%Y', date_attribution) AS an FROM attributions ORDER BY an DESC")->fetchAll(PDO::FETCH_COLUMN);
}

function badges_stats(): array
{
    $db = badges_db();
    return [
        'badges'        => (int) $db->query('SELECT COUNT(*) FROM badges WHERE archive = 0')->fetchColumn(),
        'attributions'  => (int) $db->query('SELECT COUNT(*) FROM attributions WHERE revoque_le IS NULL')->fetchColumn(),
        'destinataires' => (int) $db->query('SELECT COUNT(DISTINCT destinataire_id) FROM attributions WHERE revoque_le IS NULL')->fetchColumn(),
        'annee'         => (int) $db->query("SELECT COUNT(*) FROM attributions WHERE revoque_le IS NULL AND strftime('%Y', date_attribution) = strftime('%Y', 'now')")->fetchColumn(),
    ];
}

/** Attribue un badge, produit le QR et l'image finale, puis envoie le mail si demandé. */
function badges_attribuer(int $badgeId, string $prenom, string $nom, string $email, string $date, bool $envoyer, array $user): array
{
    $prenom = trim($prenom);
    $nom = trim($nom);
    $email = mb_strtolower(trim($email));
    if ($prenom === '' || $nom === '' || mb_strlen($prenom . $nom) > 200) {
        throw new RuntimeException('Indiquez le prénom et le nom du ou de la destinataire.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Adresse e-mail invalide.');
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date || $d > new DateTimeImmutable('tomorrow')) {
        throw new RuntimeException('Date d’attribution invalide (pas de date future).');
    }
    $badge = badges_lire($badgeId);
    if (!$badge || (int) $badge['archive'] === 1) {
        throw new RuntimeException('Choisissez un badge du catalogue.');
    }

    $db = badges_db();
    $db->beginTransaction();
    $q = $db->prepare('SELECT id FROM destinataires WHERE email = ?');
    $q->execute([$email]);
    $destId = $q->fetchColumn();
    if ($destId) {
        $db->prepare('UPDATE destinataires SET nom = ?, prenom = ? WHERE id = ?')->execute([$nom, $prenom, $destId]);
    } else {
        $db->prepare('INSERT INTO destinataires (nom, prenom, email) VALUES (?, ?, ?)')->execute([$nom, $prenom, $email]);
        $destId = $db->lastInsertId();
    }
    $lien = bin2hex(random_bytes(16));
    $nomAuteur = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''));
    $db->prepare('INSERT INTO attributions (lien, badge_id, destinataire_id, date_attribution, attribue_par, attribue_par_nom) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$lien, $badgeId, (int) $destId, $date, (string) ($user['email'] ?? ''), $nomAuteur]);
    $db->commit();

    $a = badges_attribution($lien);
    badges_image_finale($a);
    if ($envoyer) {
        badges_envoyer_mail($a);
        $a = badges_attribution($lien);
    }
    return $a;
}

function badges_revoquer(string $lien, string $motif, array $user): void
{
    badges_db()->prepare('UPDATE attributions SET revoque_le = ?, revoque_par = ?, revoque_motif = ? WHERE lien = ? AND revoque_le IS NULL')
        ->execute([badges_maintenant(), (string) ($user['email'] ?? ''), mb_substr(trim($motif), 0, 300), $lien]);
}

function badges_retablir(string $lien): void
{
    badges_db()->prepare('UPDATE attributions SET revoque_le = NULL, revoque_par = NULL, revoque_motif = NULL WHERE lien = ?')->execute([$lien]);
}

// ── Mail au ou à la titulaire ────────────────────────────────

function badges_lien_linkedin(array $a): string
{
    $ts = strtotime($a['date_attribution']);
    return 'https://www.linkedin.com/profile/add?' . http_build_query([
        'startTask'        => 'CERTIFICATION_NAME',
        'name'             => $a['badge_nom'],
        'organizationId'   => BADGES_LINKEDIN_ORGID,
        'organizationName' => BADGES_EMETTEUR,
        'issueYear'        => date('Y', $ts),
        'issueMonth'       => date('n', $ts),
        'certUrl'          => badges_url_verif($a['lien']),
        'certId'           => $a['lien'],
    ]);
}

/** Envoie (ou renvoie) le mail. Enregistre la date d'envoi ou l'erreur ; renvoie true si parti. */
function badges_envoyer_mail(array $a): bool
{
    $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $urlRecu = $e(badges_url_recu($a['lien']));
    $urlVerif = $e(badges_url_verif($a['lien']));
    $linkedin = $e(badges_lien_linkedin($a));
    $date = date('d/m/Y', strtotime($a['date_attribution']));
    $logo = $e(APP_LOGO_BLANC);
    $desc = nl2br($e($a['badge_description']));
    $prenom = $e($a['prenom']);
    $nom = $e($a['nom']);
    $badgeNom = $e($a['badge_nom']);
    $preheader = 'Félicitations ' . $prenom . ', votre badge est prêt : téléchargez-le et ajoutez-le à votre profil LinkedIn.';
    $emetteur = $e(BADGES_EMETTEUR);
    $annee = date('Y');
    $imgBadge = $e(badges_url_image($a['image']));
    $imgQr = $e(badges_url_publique('/badges/media.php?t=qr&l=' . $a['lien']));

    $html = <<<HTML
<div style="background-color:#f2f4f5;padding:32px 0;font-family:Arial,Helvetica,sans-serif;">
  <span style="display:none!important;opacity:0;color:#f2f4f5;font-size:1px;line-height:1px;max-height:0;max-width:0;overflow:hidden;">{$preheader}</span>
  <div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
    <div style="background:#00556b;padding:30px;text-align:center;">
      <img src="{$logo}" alt="Wipsee" style="height:52px;">
      <h1 style="color:#ffffff;margin:16px 0 0;font-size:22px;">Félicitations {$prenom} !</h1>
    </div>
    <div style="padding:34px 38px;text-align:center;">
      <p style="color:#555;font-size:16px;margin:0 0 4px;">Vous avez reçu le badge</p>
      <h2 style="color:#00556b;font-size:24px;margin:6px 0 18px;">{$badgeNom}</h2>
      <img src="{$imgBadge}" alt="{$badgeNom}" width="170" style="width:170px;height:auto;margin-bottom:14px;">
      <p style="color:#666;font-size:14px;line-height:1.5;margin:0 0 22px;text-align:left;">{$desc}</p>
      <div style="background:#f2f4f5;border-radius:8px;padding:14px 18px;margin:0 0 24px;text-align:left;">
        <p style="margin:4px 0;color:#444;font-size:14px;"><strong>Attribué à :</strong> {$prenom} {$nom}</p>
        <p style="margin:4px 0;color:#444;font-size:14px;"><strong>Date :</strong> {$date}</p>
        <p style="margin:4px 0;color:#444;font-size:14px;"><strong>Émetteur :</strong> {$emetteur}</p>
      </div>
      <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
        <tr><td style="padding:6px;"><a href="{$urlRecu}" style="background:#00556b;color:#ffffff;padding:13px 26px;text-decoration:none;border-radius:6px;font-size:15px;display:inline-block;font-weight:bold;">Voir &amp; télécharger mon badge</a></td></tr>
        <tr><td style="padding:6px;"><a href="{$linkedin}" style="background:#0a66c2;color:#ffffff;padding:13px 26px;text-decoration:none;border-radius:6px;font-size:15px;display:inline-block;font-weight:bold;">Ajouter à mon profil LinkedIn</a></td></tr>
      </table>
      <hr style="border:none;border-top:1px solid #e5e7eb;margin:28px 0 18px;">
      <p style="color:#777;font-size:13px;margin:0 0 8px;">Vérifiez l’authenticité de ce badge à tout moment :</p>
      <img src="{$imgQr}" alt="QR code de vérification" width="120" style="width:120px;height:120px;">
      <p style="margin:6px 0 0;"><a href="{$urlVerif}" style="color:#00556b;font-size:13px;">{$urlVerif}</a></p>
    </div>
    <div style="background:#00556b;padding:16px;text-align:center;">
      <p style="color:#ffffff;font-size:12px;margin:0;">© {$annee} {$emetteur}</p>
    </div>
  </div>
</div>
HTML;

    $texte = "Félicitations {$a['prenom']} !\n\n"
        . "Vous avez reçu le badge : {$a['badge_nom']}\n{$a['badge_description']}\n\n"
        . "Attribué à : {$a['prenom']} {$a['nom']}\nDate : {$date}\nÉmetteur : " . BADGES_EMETTEUR . "\n\n"
        . "Voir et télécharger votre badge :\n" . badges_url_recu($a['lien']) . "\n\n"
        . "Ajouter à votre profil LinkedIn :\n" . badges_lien_linkedin($a) . "\n\n"
        . "Vérifier l'authenticité du badge :\n" . badges_url_verif($a['lien']) . "\n";

    $erreur = null;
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
        $m->setFrom(BADGES_SMTP_FROM, BADGES_EMETTEUR);
        if (defined('BADGES_REPLY_TO') && BADGES_REPLY_TO !== '') {
            $m->addReplyTo(BADGES_REPLY_TO, BADGES_EMETTEUR);
        }
        $m->addAddress($a['email'], $a['prenom'] . ' ' . $a['nom']);
        $m->isHTML(true);
        $m->Subject = 'Votre badge « ' . $a['badge_nom'] . ' » — Wipsee';
        $m->Body    = $html;
        $m->AltBody = $texte;
        $m->send();
    } catch (Throwable $ex) {
        $erreur = mb_substr($ex->getMessage(), 0, 300);
        error_log('badges : mail non envoyé (attribution ' . $a['id'] . ') : ' . $erreur);
    }
    if ($erreur === null) {
        badges_db()->prepare('UPDATE attributions SET mail_envoye_le = ?, mail_erreur = NULL WHERE id = ?')->execute([badges_maintenant(), $a['id']]);
        return true;
    }
    badges_db()->prepare('UPDATE attributions SET mail_erreur = ? WHERE id = ?')->execute([$erreur, $a['id']]);
    return false;
}

// ── Affichage ────────────────────────────────────────────────

function badges_date_fr(string $date): string
{
    $ts = strtotime($date);
    if (!$ts) {
        return '';
    }
    return (string) (new IntlDateFormatter('fr_FR', IntlDateFormatter::LONG, IntlDateFormatter::NONE, 'Europe/Paris'))->format($ts);
}

/** Sous-navigation des pages de gestion. */
function badges_onglets(string $actif): void
{
    $o = [
        'accueil'    => ['/equipe/badges/', 'Tableau de bord'],
        'attribuer'  => ['/equipe/badges/attribuer.php', 'Attribuer un badge'],
        'historique' => ['/equipe/badges/historique.php', 'Historique'],
        'catalogue'  => ['/equipe/badges/catalogue.php', 'Catalogue'],
    ];
    echo '<nav class="wp-filters wp-badges-onglets" aria-label="Badges">';
    foreach ($o as $k => [$url, $label]) {
        echo '<a class="wp-filter-btn' . ($k === $actif ? ' is-active' : '') . '" href="' . $url . '"' . ($k === $actif ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }
    echo '</nav>';
}

/** Message flash (toast) des pages de gestion. */
function badges_flash(?string $nouveau = null): string
{
    portal_start_session();
    if ($nouveau !== null) {
        $_SESSION['flash_badges'] = $nouveau;
        return '';
    }
    $f = (string) ($_SESSION['flash_badges'] ?? '');
    unset($_SESSION['flash_badges']);
    return $f;
}

function badges_toast(string $flash): void
{
    echo '<div id="wp-toast" class="wp-toast" role="status"' . ($flash === '' ? ' hidden' : '') . '>' . htmlspecialchars($flash) . '</div>';
    echo '<script>(function(){var t=document.getElementById("wp-toast");if(t&&!t.hidden)setTimeout(function(){t.hidden=true;},4000);})();</script>';
}

/** Gabarit des pages publiques (sans session ni connexion). */
function badges_public_debut(string $titre, string $description = ''): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: DENY');
    $extra = '  <meta name="robots" content="noindex">';
    if ($description !== '') {
        $extra .= "\n  <meta name=\"description\" content=\"" . htmlspecialchars($description) . '">';
    }
    portal_render_head($titre, $extra, false);
    echo '<body class="wp-badge-public">';
    echo '<header class="wp-badge-public__head"><a href="https://maison-europe-wipsee.fr/"><img src="' . htmlspecialchars(portal_logo_horizontal()) . '" alt="' . htmlspecialchars(BADGES_EMETTEUR) . '"></a></header>';
    echo '<main class="wp-badge-public__main">';
}

function badges_public_fin(): void
{
    echo '</main><footer class="wp-badge-public__pied">© ' . date('Y') . ' ' . htmlspecialchars(BADGES_EMETTEUR) . ' · Badges numériques</footer></body></html>';
}
