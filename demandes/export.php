<?php
// ============================================================
//  Demandes — export CSV (Excel) de la liste filtrée
//  Les informations confidentielles (santé, alimentation) ne sont exportées qu'avec ?sensibles=1.
// ============================================================

require_once dirname(__DIR__) . '/lib/demandes.php';

portal_start_session();
$user = demandes_require_gestion('/equipe/demandes/');
$g = ($_GET['g'] ?? 'rdv') === 'candidatures' ? 'candidatures' : 'rdv';
$suivi = (string) ($_GET['suivi'] ?? '');
$liste = demandes_lister([
    'groupe'  => $g,
    'statut'  => (string) ($_GET['statut'] ?? ''),
    'suivi'   => $suivi === 'moi' ? mb_strtolower((string) $user['email']) : $suivi,
    'q'       => (string) ($_GET['q'] ?? ''),
    'type'    => $g === 'candidatures' && demandes_est_candidature((string) ($_GET['type'] ?? '')) ? (string) $_GET['type'] : '',
    'attente' => $g === 'rdv' ? (string) ($_GET['attente'] ?? '') : '',
    'lieu'    => $g === 'candidatures' ? (int) ($_GET['lieu'] ?? 0) : 0,
]);
error_log('demandes : export CSV ' . $g . ' (' . count($liste) . ' lignes) par ' . ($user['email'] ?? '?'));
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . ($g === 'rdv' ? 'demandes-rdv' : 'candidatures') . '-' . date('Y-m-d') . '.csv"');
header('Cache-Control: private, no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // BOM : accents corrects dans Excel
foreach (demandes_csv($liste, !empty($_GET['sensibles'])) as $ligne) {
    // Neutralise les formules (=, +, -, @) à l'ouverture dans un tableur
    fputcsv($out, array_map(fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : $v, $ligne), ';', '"', '');
}
