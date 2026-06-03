<?php
// ============================================================
//  Téléchargement sécurisé d'un dépôt — SSO requis
//  Seuls le destinataire et le déposant peuvent télécharger
// ============================================================
session_start();
require_once dirname(__DIR__) . '/config.php';

if (!isset($_SESSION['user'])) {
    http_response_code(403); die('Accès refusé — connexion requise.');
}
if (isset($_SESSION['user']['logged_at']) && time() - $_SESSION['user']['logged_at'] > 14400) {
    session_destroy(); http_response_code(403); die('Session expirée.');
}

$me       = $_SESSION['user']['username'] ?? '';
$baseDir  = defined('DEPOSIT_DIR') ? DEPOSIT_DIR : dirname(__DIR__) . '/data/deposits';
$id       = basename($_GET['id'] ?? '');

if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{8}$/', $id)) {
    http_response_code(400); die('Identifiant invalide.');
}

// Retrouve le dépôt : il est dans le dossier du destinataire = $me
function safe_user(string $u): string { return preg_replace('/[^a-z0-9._-]/', '', mb_strtolower($u)); }

$metaPath = $baseDir . '/' . safe_user($me) . '/' . $id . '.meta.json';

// Si pas dans mon dossier, je suis peut-être le déposant : on scanne
if (!is_file($metaPath)) {
    $found = null;
    foreach (glob($baseDir . '/*/' . $id . '.meta.json') as $p) {
        $d = json_decode(file_get_contents($p), true);
        if (is_array($d) && ($d['sender'] ?? '') === $me) { $found = $p; break; }
    }
    if (!$found) { http_response_code(403); die('Accès refusé.'); }
    $metaPath = $found;
}

$meta = json_decode(file_get_contents($metaPath), true);
if (!is_array($meta)) { http_response_code(404); die('Dépôt introuvable.'); }

// Vérifie l'autorisation : destinataire OU déposant
if (($meta['recipient'] ?? '') !== $me && ($meta['sender'] ?? '') !== $me) {
    http_response_code(403); die('Accès refusé.');
}

$binPath  = dirname($metaPath) . '/' . $id . '.bin';
$realBin  = realpath($binPath);
$realBase = realpath($baseDir);
if (!$realBin || !$realBase || strpos($realBin, $realBase . DIRECTORY_SEPARATOR) !== 0 || !is_file($realBin)) {
    http_response_code(404); die('Fichier introuvable.');
}

// Marque comme téléchargé (si c'est le destinataire)
if (($meta['recipient'] ?? '') === $me && empty($meta['downloaded'])) {
    $meta['downloaded'] = true;
    $meta['downloaded_at'] = time();
    @file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

$name = $meta['orig_name'] ?? 'document';

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"');
header('Content-Length: ' . filesize($realBin));
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$fh = fopen($realBin, 'rb');
while (!feof($fh)) { echo fread($fh, 1048576); flush(); }
fclose($fh);
exit;
