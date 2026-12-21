<?php
// Chargeur minimal des bibliothèques embarquées (sans Composer dans le conteneur) :
//   chillerlan/php-qrcode 6.0.1 + php-settings-container 3.3.0 (MIT/Apache-2.0), PHPMailer 7.1.1 (LGPL-2.1).
spl_autoload_register(static function (string $classe): void {
    $prefixes = [
        'chillerlan\\QRCode\\'   => __DIR__ . '/chillerlan/php-qrcode/src/',
        'chillerlan\\Settings\\' => __DIR__ . '/chillerlan/php-settings-container/src/',
        'PHPMailer\\PHPMailer\\' => __DIR__ . '/phpmailer/src/',
    ];
    foreach ($prefixes as $prefixe => $dossier) {
        if (strncmp($classe, $prefixe, strlen($prefixe)) === 0) {
            $fichier = $dossier . str_replace('\\', '/', substr($classe, strlen($prefixe))) . '.php';
            if (is_file($fichier)) {
                require $fichier;
            }
            return;
        }
    }
});
