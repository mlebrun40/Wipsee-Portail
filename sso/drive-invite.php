<?php
// POST : « Ne plus me proposer la synchronisation Google Drive » (préférence par personne).
// La liaison reste possible à tout moment depuis la recherche ou le profil.

require_once dirname(__DIR__) . '/lib/portal.php';

portal_start_session();
$user = portal_user();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$user) {
    http_response_code($user ? 405 : 401);
    echo '{"ok":false}';
    exit;
}
if (!hash_equals(portal_csrf_token('drive_invite_csrf'), (string) ($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    echo '{"ok":false}';
    exit;
}
$ok = portal_set_user_pref((string) ($user['email'] ?? ''), 'drive_invite_off', true);
echo json_encode(['ok' => $ok]);
