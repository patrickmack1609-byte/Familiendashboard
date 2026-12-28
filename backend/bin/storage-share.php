<?php
declare(strict_types=1);

// Backup auf Hetzner Storage Share prüfen oder sofort starten (docs/storage-share.md).
//   php8.4 backend/bin/storage-share.php           Verbindung und Rechte prüfen, Stand anzeigen
//   php8.4 backend/bin/storage-share.php --jetzt   vollständiges Backup sofort machen

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$app = new Familie\App(familie_config());
$backup = $app->shareBackup();
if ($backup === null) {
    fwrite(STDERR, "In config.php fehlt 'storage_share' (adresse mit https://, benutzer, app_passwort).\n");
    exit(1);
}
try {
    $errors = $backup->selfTest();
} catch (RuntimeException $e) {
    $errors = [$e->getMessage()];
}
if ($errors) {
    fwrite(STDERR, "FEHLER:\n  " . implode("\n  ", $errors) . "\n");
    exit(1);
}
echo "Verbindung OK: hochladen und lesen geht, überschreiben und löschen ist gesperrt.\n";
if (($argv[1] ?? '') === '--jetzt') {
    do {
        $result = $app->shareBackup()->run(30, force: true);
        echo ['weiter' => "… noch nicht fertig, weiter\n", 'fertig' => "Backup fertig.\n", 'nichts' => "Das Backup von heute ist schon fertig.\n",
            'besetzt' => "Gerade läuft schon ein Backup, bitte in ein paar Minuten noch einmal.\n"][$result] ?? '';
    } while ($result === 'weiter');
}
$state = $backup->state();
echo 'Letztes vollständiges Backup: ' . (isset($state['last_ok']) ? date('d.m.Y H:i', $state['last_ok']) . ' (Serverzeit)' : 'noch keins') . "\n";
if ($state['error'] ?? null) {
    echo "Letzter Fehler: {$state['error']}\n";
    exit(1);
}
