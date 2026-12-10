<?php
declare(strict_types=1);

// Fragt das Familien-Passwort ab und gibt den Wert für config.php aus.
// Aufruf (per SSH auf dem Webspace oder auf dem eigenen Rechner):
//   php backend/bin/passwort-hash.php

if (PHP_SAPI !== 'cli') {
    exit;
}
fwrite(STDOUT, "Familien-Passwort (mindestens 10 Zeichen): ");
system('stty -echo 2>/dev/null');
$password = rtrim((string) fgets(STDIN), "\r\n");
system('stty echo 2>/dev/null');
fwrite(STDOUT, "\n");
if (mb_strlen($password) < 10) {
    fwrite(STDERR, "Zu kurz. Bitte mindestens 10 Zeichen, gern ein Satz.\n");
    exit(1);
}
fwrite(STDOUT, "In config.php eintragen:\n'family_password_hash' => '" . password_hash($password, PASSWORD_DEFAULT) . "',\n");
