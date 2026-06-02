<?php
// ============================================================
//  Téléchargement sécurisé de scan — SSO requis
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';

// ── Auth ──────────────────────────────────────────────────────
if (!isset($_SESSION['user'])) {
    http_response_code(403);
    die('Accès refusé — connexion SSO requise.');
}
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy();
    http_response_code(403);
    die('Session expirée — veuillez vous reconnecter.');
}

// ── Dossier source selon le type (public / confidentiel) ─────
$username = $_SESSION['user']['username'] ?? '';
$type     = ($_GET['type'] ?? 'public') === 'confidentiel' ? 'confidentiel' : 'public';

if ($type === 'confidentiel') {
    // Dossier perso de l'utilisateur — verrouillé sur sa session
    $base    = defined('SCAN_HOME_BASE')   ? SCAN_HOME_BASE   : '/volume1/homes';
    $sub     = defined('SCAN_HOME_SUBDIR') ? SCAN_HOME_SUBDIR : 'SCAN';
    $scanDir = $base . '/' . $username . '/' . $sub;
} else {
    $scanDir = defined('SCAN_PUBLIC_DIR') ? SCAN_PUBLIC_DIR
             : (defined('SCAN_DIR') ? SCAN_DIR : '/volume1/SCAN/SCAN');
}

// ── Validation du fichier demandé ────────────────────────────
$filename = basename($_GET['file'] ?? '');

if (empty($filename)) {
    http_response_code(400);
    die('Fichier non spécifié.');
}

$filepath = $scanDir . '/' . $filename;
$realDir  = realpath($scanDir);
$realFile = realpath($filepath);

// Protection traversée de chemin
if (!$realFile || !$realDir || strpos($realFile, $realDir . DIRECTORY_SEPARATOR) !== 0) {
    http_response_code(403);
    die('Accès refusé.');
}

if (!is_file($realFile) || !is_readable($realFile)) {
    http_response_code(404);
    die('Fichier introuvable.');
}

// ── Extension autorisée ───────────────────────────────────────
$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
$mimeTypes = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'tif'  => 'image/tiff',
    'tiff' => 'image/tiff',
];

if (!array_key_exists($ext, $mimeTypes)) {
    http_response_code(403);
    die('Type de fichier non autorisé.');
}

// ── Envoi du fichier ──────────────────────────────────────────
$filesize = filesize($realFile);

header('Content-Type: ' . $mimeTypes[$ext]);
header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"');
header('Content-Length: ' . $filesize);
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

// Streaming par blocs pour les gros fichiers
$fh = fopen($realFile, 'rb');
while (!feof($fh)) {
    echo fread($fh, 1_048_576); // 1 Mo par bloc
    flush();
}
fclose($fh);
exit;
