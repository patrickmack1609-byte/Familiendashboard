<?php
declare(strict_types=1);

// Liest ausgewertete Kassenbons ein (für die Einkaufs-Vorschläge), z. B. die alten Bons von 2025/26.
//   php backend/bin/einkaeufe-import.php einkaeufe.json
// Format: Liste von Bons [{key, bought_on: "JJJJ-MM-TT", store, total_cents, lines: [{raw, quantity, price_cents}]}].
// Schon vorhandene Bons (gleicher key) werden übersprungen; die Datei kann also mehrfach eingelesen werden.
// Die Datei enthält private Einkaufsdaten: nicht ins Git, nach dem Einlesen vom Server löschen.

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$file = $argv[1] ?? '';
$bons = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (!is_array($bons)) {
    fwrite(STDERR, "Bitte die JSON-Datei mit den Bons angeben:\n  php backend/bin/einkaeufe-import.php einkaeufe.json\n");
    exit(1);
}
$config = familie_config();
$pdo = Familie\Db::connect($config->dbPath);
Familie\Db::init($pdo, $config->seedFile);
$purchases = new Familie\Purchases($pdo, new DateTimeImmutable('today', new DateTimeZone($config->timezone)));

$new = $skipped = 0;
foreach ($bons as $bon) {
    $result = $purchases->import($bon);
    $result['imported'] ? $new++ : $skipped++;
}
fwrite(STDOUT, "$new Bons eingelesen, $skipped waren schon da.\n");
