<?php
// Rappels automatiques des newsletters — à lancer chaque matin (cron de l'hôte) :
//   docker exec -u www-data portail-wipsee-php-1 php /var/www/html/outils/newsletters-rappels.php
// Envoie, NEWSLETTERS_RAPPEL_JOURS jours avant la date limite, un rappel aux membres de l'équipe
// qui n'ont encore rien déposé. Un seul rappel par édition.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once dirname(__DIR__) . '/lib/newsletters.php';

foreach (nl_rappels_du_jour($argv[1] ?? null) as $ligne) {
    echo date('Y-m-d H:i') . ' ' . $ligne . "\n";
}
