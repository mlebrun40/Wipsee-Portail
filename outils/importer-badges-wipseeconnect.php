<?php
// ============================================================
//  Reprise des badges de wipseeconnect.eu/badges dans le portail (21/12/2026).
//  Usage (dans le conteneur, en www-data) :
//    php outils/importer-badges-wipseeconnect.php <export.json> <dossier images>
//  export.json : {"badges":[…], "attributions":[…]} (requêtes dans le journal d'infra)
//  Les liens uniques sont conservés : les QR codes déjà délivrés restent valables
//  dès que wipseeconnect.eu/badges redirige vers le portail.
//  Rejouable : les badges et attributions déjà repris sont ignorés.
// ============================================================

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/lib/badges.php';

[$_, $json, $images] = $argv + [null, null, null];
if (!$json || !$images || !is_file($json) || !is_dir($images)) {
    fwrite(STDERR, "usage : php {$argv[0]} <export.json> <dossier images>\n");
    exit(1);
}
$export = json_decode((string) file_get_contents($json), true, 512, JSON_THROW_ON_ERROR);
$db = badges_db();
$db->exec("CREATE TABLE IF NOT EXISTS reprise_wipseeconnect (ancien_id INTEGER PRIMARY KEY, badge_id INTEGER NOT NULL)");

$correspondance = [];
foreach ($db->query('SELECT ancien_id, badge_id FROM reprise_wipseeconnect') as $r) {
    $correspondance[(int) $r['ancien_id']] = (int) $r['badge_id'];
}

$db->beginTransaction();
$nb = ['badges' => 0, 'attributions' => 0, 'ignorees' => 0];
foreach ($export['badges'] as $b) {
    $ancien = (int) $b['id_badge'];
    if (isset($correspondance[$ancien])) {
        continue;
    }
    $source = $images . '/' . basename($b['image_badge']);
    $image = is_file($source) ? badges_image_depuis_fichier($source) : '';
    if ($image === '') {
        fwrite(STDERR, "attention : image absente pour « {$b['nom_badge']} »\n");
    }
    $now = badges_maintenant();
    $db->prepare('INSERT INTO badges (nom, description, image, cree_le, cree_par, modifie_le) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([trim($b['nom_badge']), trim(str_replace("\r\n", "\n", $b['description_badge'])), $image, $now, 'wipseeconnect.eu', $now]);
    $correspondance[$ancien] = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO reprise_wipseeconnect (ancien_id, badge_id) VALUES (?, ?)')->execute([$ancien, $correspondance[$ancien]]);
    $nb['badges']++;
}

foreach ($export['attributions'] as $a) {
    if (!badges_lien_valide($a['lien_unique']) || badges_attribution($a['lien_unique'])) {
        $nb['ignorees']++;
        continue;
    }
    $email = mb_strtolower(trim($a['email_destinataire']));
    $q = $db->prepare('SELECT id FROM destinataires WHERE email = ?');
    $q->execute([$email]);
    $destId = $q->fetchColumn();
    if (!$destId) {
        $db->prepare('INSERT INTO destinataires (nom, prenom, email) VALUES (?, ?, ?)')
           ->execute([trim($a['nom_destinataire']), trim($a['prenom_destinataire']), $email]);
        $destId = $db->lastInsertId();
    }
    $db->prepare("INSERT INTO attributions (lien, badge_id, destinataire_id, date_attribution, attribue_par, attribue_par_nom, origine)
                  VALUES (?, ?, ?, ?, ?, ?, 'wipseeconnect')")
       ->execute([$a['lien_unique'], $correspondance[(int) $a['badgeID']], (int) $destId, $a['date_attribution'], (string) ($a['email_admin'] ?? ''), (string) ($a['nom_admin'] ?? '')]);
    $nb['attributions']++;
}
$db->commit();

// QR codes (pointant désormais vers le portail) et images téléchargeables
foreach (badges_attributions() as $a) {
    badges_image_finale($a);
}
echo "badges repris : {$nb['badges']}, attributions reprises : {$nb['attributions']}, déjà présentes : {$nb['ignorees']}\n";
