<?php
// ============================================================
//  Images publiques des badges (sans connexion : elles figurent dans les mails
//  et sur les pages de vérification).
//    ?t=badge&f=<hex>.png   image du badge (catalogue)
//    ?t=qr&l=<lien>         QR code de vérification
//    ?t=final&l=<lien>      image à télécharger (badge + QR) ; &dl=1 pour l'enregistrer
// ============================================================

require_once dirname(__DIR__) . '/lib/badges.php';

$t = (string) ($_GET['t'] ?? '');
$fichier = null;
$nomTelechargement = null;

if ($t === 'badge') {
    $f = (string) ($_GET['f'] ?? '');
    if (preg_match('/^[a-f0-9]{32}\.png$/', $f)) {
        $fichier = badges_dir('images') . '/' . $f;
    }
} elseif ($t === 'qr' || $t === 'final') {
    $a = badges_attribution((string) ($_GET['l'] ?? ''));
    if ($a && $a['revoque_le'] === null) {
        $fichier = $t === 'qr' ? badges_qr_fichier($a['lien']) : badges_image_finale($a);
        if ($t === 'final' && !empty($_GET['dl'])) {
            $base = preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $a['badge_nom'] . ' ' . $a['prenom'] . ' ' . $a['nom']) ?: 'badge');
            $nomTelechargement = 'badge-wipsee-' . strtolower(trim($base, '-')) . '.png';
        }
    }
}

if ($fichier === null || !is_file($fichier)) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($fichier));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
// Les QR et images finales disparaissent si le badge est révoqué : cache court.
header('Cache-Control: public, max-age=' . ($t === 'badge' ? 604800 : 3600));
if ($nomTelechargement !== null) {
    header('Content-Disposition: attachment; filename="' . $nomTelechargement . '"');
}
readfile($fichier);
