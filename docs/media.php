<?php
// ============================================================
//  Images de la base documentaire
//  GET  ?f=<nom>  : affiche une image (personnes connectées uniquement)
//  POST image=…   : envoi depuis l'éditeur (rédacteurs, jeton CSRF)
// ============================================================

require_once dirname(__DIR__) . '/lib/docs.php';

portal_start_session();
$user = portal_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!$user || !docs_peut_editer($user)) {
        http_response_code(403);
        echo json_encode(['error' => 'Accès refusé']);
        exit;
    }
    if (!hash_equals(portal_csrf_token('docs_csrf'), $csrf)) {
        http_response_code(403);
        echo json_encode(['error' => 'Jeton de sécurité expiré, rechargez la page.']);
        exit;
    }
    session_write_close();
    try {
        echo json_encode(['url' => docs_media_enregistrer($_FILES['image'] ?? [])], JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (!$user) {
    http_response_code(401);
    exit;
}
if (!docs_peut_editer($user) && !acl_autorise('docs.lire', $user)) {
    http_response_code(403);
    exit;
}
session_write_close();

$f = (string) ($_GET['f'] ?? '');
if (!preg_match('/^[a-f0-9]{32}\.(png|jpg|gif|webp)$/', $f, $m) || !is_file(docs_medias_dir() . '/' . $f)) {
    http_response_code(404);
    exit;
}
$types = array_flip(DOCS_MEDIA_TYPES);
header('Content-Type: ' . $types[$m[1]]);
header('Content-Length: ' . filesize(docs_medias_dir() . '/' . $f));
header('Cache-Control: private, max-age=604800, immutable');   // nom aléatoire jamais réutilisé
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
readfile(docs_medias_dir() . '/' . $f);
