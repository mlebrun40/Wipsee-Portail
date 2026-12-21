<?php
// ============================================================
//  Demandes — téléchargement d'un document déposé (équipe connectée seulement)
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

portal_start_session();
$id = (int) ($_GET['id'] ?? 0);
$user = demandes_require_gestion('/equipe/demandes/fichier.php?id=' . $id);
$f = demandes_fichier($id);
$chemin = $f ? demandes_dir('fichiers') . '/' . $f['chemin'] : '';
if (!$f || !is_file($chemin) || !preg_match('#^\d+/[a-f0-9]{32}\.(pdf|png|jpg)$#', $f['chemin'])) {
    http_response_code(404);
    exit('Document introuvable.');
}
$nom = preg_replace('/[^\w .()\-]/u', '_', $f['nom_original']);
header('Content-Type: ' . $f['mime']);
header('Content-Length: ' . filesize($chemin));
header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . addcslashes(iconv('UTF-8', 'ASCII//TRANSLIT', $nom) ?: 'document', '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($nom));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($chemin);
