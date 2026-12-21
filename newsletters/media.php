<?php
// Photos des newsletters. ?f=<nom>[&v=l|c (recadrage 16:10 ou carré)][&dl=1]
//  - personnes connectées : toutes les photos ;
//  - sans connexion : seulement avec une signature valide (&s=…), utilisée dans la newsletter générée/envoyée.
require_once dirname(__DIR__) . '/lib/newsletters.php';

$nom = (string) ($_GET['f'] ?? '');
$sig = (string) ($_GET['s'] ?? '');
$format = (string) ($_GET['v'] ?? '');
if ($format !== '' && !isset(NL_DERIVES[$format])) {
    http_response_code(404);
    exit;
}
$public = $sig !== '' && nl_cle_generation() !== '' && hash_equals(nl_signature_photo($nom, $format), $sig);
if (!$public) {
    portal_start_session();
    if (!portal_user()) {
        http_response_code(401);
        exit;
    }
    if (!nl_peut_contribuer(portal_user())) {
        http_response_code(403);
        exit;
    }
    session_write_close();
}

$f = $format !== '' ? nl_photo_derivee($nom, $format) : nl_photo_chemin($nom);
if (!$f) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . (str_ends_with($f, '.png') ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($f));
header('Cache-Control: ' . ($public ? 'public' : 'private') . ', max-age=604800, immutable');   // nom aléatoire jamais réutilisé
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
if (!empty($_GET['dl'])) {
    header('Content-Disposition: attachment; filename="photo-' . basename($f) . '"');
}
readfile($f);
