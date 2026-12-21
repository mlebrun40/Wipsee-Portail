<?php
// Fragment : statut d'une attribution ($a). Inclus par index.php et historique.php.
if (!isset($a)) {
    http_response_code(404);
    exit;
}
if ($a['revoque_le'] !== null) {
    echo '<span class="wip-badge wip-badge--danger"><span class="wip-badge__dot"></span>Révoqué</span>';
} elseif ($a['mail_erreur'] !== null && $a['mail_envoye_le'] === null) {
    echo '<span class="wip-badge wip-badge--avertissement" title="' . htmlspecialchars($a['mail_erreur']) . '"><span class="wip-badge__dot"></span>Mail non envoyé</span>';
} elseif ($a['mail_envoye_le'] !== null) {
    echo '<span class="wip-badge wip-badge--succes" title="Mail envoyé le ' . htmlspecialchars(date('d/m/Y à H:i', strtotime($a['mail_envoye_le']))) . '"><span class="wip-badge__dot"></span>Envoyé</span>';
} elseif ($a['origine'] !== 'portail') {
    echo '<span class="wip-badge wip-badge--neutre" title="Attribué sur wipseeconnect.eu"><span class="wip-badge__dot"></span>Repris</span>';
} else {
    echo '<span class="wip-badge wip-badge--neutre"><span class="wip-badge__dot"></span>Sans mail</span>';
}
