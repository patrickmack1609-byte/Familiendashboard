<?php
declare(strict_types=1);

// Erzeugt einen zufälligen Backup-Schlüssel.
//   php backend/bin/backup-schluessel.php
// Der Schlüssel kommt auf den Raspberry Pi (deploy/pi-backup.sh), nur der Hash in config.php.

if (PHP_SAPI !== 'cli') {
    exit;
}
$token = bin2hex(random_bytes(32));
fwrite(STDOUT, "Schlüssel für den Pi (geheim halten):\n$token\n\n");
fwrite(STDOUT, "In config.php eintragen:\n'backup_token_hash' => '" . hash('sha256', $token) . "',\n");
