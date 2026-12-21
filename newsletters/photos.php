<?php
// Newsletters — toutes les photos d'une édition en ZIP (rangées par projet).
require_once dirname(__DIR__) . '/lib/newsletters.php';

portal_start_session();
$id = (int) ($_GET['id'] ?? 0);
$user = nl_require_acces('/equipe/newsletters/photos.php?id=' . $id);
session_write_close();
$edition = nl_edition($id);
if (!$edition) {
    http_response_code(404);
    exit;
}

$propre = function (string $s): string {
    $s = iconv('UTF-8', 'ASCII//TRANSLIT', $s) ?: 'projet';
    return trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-') ?: 'projet';
};

$tmp = tempnam(sys_get_temp_dir(), 'nl');
$zip = new ZipArchive();
$zip->open($tmp, ZipArchive::OVERWRITE);
$n = 0;
foreach (nl_projets($id) as $i => $p) {
    $dossier = sprintf('%02d-%s', $i + 1, $propre($p['nom']));
    $k = 0;
    foreach ($p['elements'] as $x) {
        $f = $x['type'] === 'photo' ? nl_photo_chemin($x['fichier']) : null;
        if (!$f) {
            continue;
        }
        $k++;
        $nom = sprintf('%s/%02d%s.%s', $dossier, $k, $x['credit'] !== '' ? '-' . $propre($x['credit']) : '', pathinfo($f, PATHINFO_EXTENSION));
        $zip->addFile($f, $nom);
        $zip->setCompressionName($nom, ZipArchive::CM_STORE);   // déjà compressées
        $legendes[$dossier][] = sprintf('%02d : %s%s', $k, $x['texte'] !== '' ? $x['texte'] : '(sans légende)', $x['credit'] !== '' ? ' — © ' . $x['credit'] : '');
        $n++;
    }
}
foreach ($legendes ?? [] as $dossier => $lignes) {
    $zip->addFromString($dossier . '/legendes.txt', implode("\n", $lignes) . "\n");
}
if ($n === 0) {
    $zip->addFromString('aucune-photo.txt', "Aucune photo dans cette édition pour l'instant.\n");
}
$zip->close();

header('Content-Type: application/zip');
header('Content-Length: ' . filesize($tmp));
header('Content-Disposition: attachment; filename="newsletter-' . $edition['mois'] . '-photos.zip"');
header('Cache-Control: no-store');
readfile($tmp);
unlink($tmp);
