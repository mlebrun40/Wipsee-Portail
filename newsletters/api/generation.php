<?php
// Retour de l'automatisation n8n : résultat d'une génération WIPS'NEWS.
// POST JSON {generation_id, jeton, statut: prete|erreur, objet, html, texte, modele, erreur}
// Authentification : en-tête X-Wipsee-Cle (NEWSLETTERS_GENERATION_CLE) + jeton à usage unique de la génération.
require_once dirname(__DIR__, 2) . '/lib/newsletters.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$repondre = function (int $code, array $corps): never {
    http_response_code($code);
    echo json_encode($corps, JSON_UNESCAPED_UNICODE);
    exit;
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $repondre(405, ['erreur' => 'POST attendu']);
}
$cle = nl_cle_generation();
if ($cle === '' || !hash_equals($cle, (string) ($_SERVER['HTTP_X_WIPSEE_CLE'] ?? ''))) {
    $repondre(401, ['erreur' => 'clé invalide']);
}
$r = json_decode((string) file_get_contents('php://input', false, null, 0, 8_000_000), true);
if (!is_array($r)) {
    $repondre(400, ['erreur' => 'JSON invalide']);
}
try {
    nl_recevoir_generation($r);
} catch (InvalidArgumentException $e) {
    $repondre(409, ['erreur' => $e->getMessage()]);
}
$repondre(200, ['ok' => true]);
