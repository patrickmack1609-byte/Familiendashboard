<?php
declare(strict_types=1);

// Setzt oder ändert die PIN eines Elternteils.
//   php backend/bin/pin-setzen.php "Name"
// Ohne Namen werden die Eltern-Profile aufgelistet.

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$config = familie_config();
$pdo = Familie\Db::connect($config->dbPath);
Familie\Db::init($pdo, $config->seedFile);

$name = $argv[1] ?? '';
$stmt = $pdo->prepare("SELECT id, name FROM profiles WHERE role = 'parent' AND name = ?");
$stmt->execute([$name]);
$profile = $stmt->fetch();
if (!$profile) {
    fwrite(STDERR, "Bitte einen dieser Namen angeben:\n");
    foreach ($pdo->query("SELECT name FROM profiles WHERE role = 'parent' ORDER BY id") as $row) {
        fwrite(STDERR, "  php backend/bin/pin-setzen.php \"{$row['name']}\"\n");
    }
    exit(1);
}
fwrite(STDOUT, "Neue PIN für {$profile['name']} (4 bis 8 Ziffern): ");
system('stty -echo 2>/dev/null');
$pin = trim((string) fgets(STDIN));
system('stty echo 2>/dev/null');
fwrite(STDOUT, "\n");
try {
    $hash = Familie\Db::hashPin($pin);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$pdo->prepare('UPDATE profiles SET pin_hash = ? WHERE id = ?')->execute([$hash, $profile['id']]);
// Bestehende Eltern-Freigaben aufheben, damit überall die neue PIN gilt.
$pdo->prepare('UPDATE sessions SET parent_until = NULL, parent_remember = 0 WHERE profile_id = ?')->execute([$profile['id']]);
fwrite(STDOUT, "PIN gespeichert.\n");
