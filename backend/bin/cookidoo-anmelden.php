<?php
declare(strict_types=1);

// Cookidoo mit dem Essensplan verbinden (docs/cookidoo.md).
//   php8.4 backend/bin/cookidoo-anmelden.php              anmelden und gleich abgleichen
//   php8.4 backend/bin/cookidoo-anmelden.php --abgleich   nur abgleichen und Stand anzeigen
//   php8.4 backend/bin/cookidoo-anmelden.php --abmelden   Verbindung trennen (der Essensplan bleibt)
// Das Passwort wird nicht gespeichert, nur die Schlüssel, die Cookidoo dafür ausstellt (data/cookidoo.json).

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$cookidoo = (new Familie\App(familie_config()))->cookidoo();
$mode = $argv[1] ?? '';
try {
    if ($mode === '--abmelden') {
        $cookidoo->logout();
        echo "Cookidoo ist getrennt. Der Essensplan bleibt, wie er ist.\n";
        exit;
    }
    if ($mode === '') {
        echo 'E-Mail bei Cookidoo: ';
        $email = trim((string) fgets(STDIN));
        echo 'Passwort (wird beim Tippen nicht angezeigt): ';
        system('stty -echo 2>/dev/null');
        $password = rtrim((string) fgets(STDIN), "\r\n");
        system('stty echo 2>/dev/null');
        echo "\n";
        $cookidoo->login($email, $password);
        echo "Anmeldung hat geklappt.\n";
    }
} catch (RuntimeException $e) {
    fwrite(STDERR, 'FEHLER: ' . $e->getMessage() . ".\n");
    exit(1);
}
if (!$cookidoo->active()) {
    fwrite(STDERR, "Cookidoo ist noch nicht verbunden, bitte ohne --abgleich aufrufen.\n");
    exit(1);
}
$ran = $cookidoo->sync(manual: true);
$status = $cookidoo->status();
if ($status['error'] !== '') {
    fwrite(STDERR, 'FEHLER: ' . $status['error'] . ".\n");
    exit(1);
}
echo $ran ? "Der Wochenplan steht jetzt im Essensplan der App.\n" : "Der letzte Abgleich ist keine Minute her, bitte gleich noch einmal.\n";
