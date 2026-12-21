<?php
// Photos des newsletters : réservées aux personnes connectées. ?f=<nom>[&dl=1]
require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
if (!portal_user()) {
    http_response_code(401);
    exit;
}
session_write_close();

$f = nl_photo_chemin((string) ($_GET['f'] ?? ''));
if (!$f) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . (str_ends_with($f, '.png') ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($f));
header('Cache-Control: private, max-age=604800, immutable');   // nom aléatoire jamais réutilisé
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
if (!empty($_GET['dl'])) {
    header('Content-Disposition: attachment; filename="photo-' . basename($f) . '"');
}
readfile($f);
