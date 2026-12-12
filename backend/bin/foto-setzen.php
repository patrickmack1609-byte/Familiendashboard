<?php
declare(strict_types=1);

// Setzt das Foto eines Profils (z. B. Gesicht für die Profilwahl der Kinder).
//   php backend/bin/foto-setzen.php "Name" pfad/zum/bild.jpg
//   php backend/bin/foto-setzen.php "Name" --entfernen
// Das Bild wird nach data/fotos/ kopiert. Dieser Ordner liegt nicht im Web und nicht im Git;
// die App liefert Fotos nur an angemeldete Geräte aus. Am besten ein quadratischer
// Ausschnitt des Gesichts, etwa 512 x 512 Pixel.

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$config = familie_config();
$pdo = Familie\Db::connect($config->dbPath);
Familie\Db::init($pdo, $config->seedFile);

[, $name, $source] = $argv + [1 => '', 2 => ''];
$stmt = $pdo->prepare('SELECT id, name, photo FROM profiles WHERE name = ?');
$stmt->execute([$name]);
$profile = $stmt->fetch();
if (!$profile || $source === '') {
    fwrite(STDERR, "Aufruf: php backend/bin/foto-setzen.php \"Name\" bild.jpg   (oder --entfernen)\nProfile:\n");
    foreach ($pdo->query('SELECT name FROM profiles ORDER BY id') as $row) {
        fwrite(STDERR, "  {$row['name']}\n");
    }
    exit(1);
}

$dir = $config->photoDir();
if ($profile['photo']) {
    @unlink($dir . '/' . basename((string) $profile['photo']));
}
if ($source === '--entfernen') {
    $pdo->prepare('UPDATE profiles SET photo = NULL WHERE id = ?')->execute([$profile['id']]);
    fwrite(STDOUT, "Foto von {$profile['name']} entfernt.\n");
    exit(0);
}

$info = @getimagesize($source);
$ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
if ($ext === null && is_file($source)) {
    // Gezeichneter Avatar als SVG: nur reine Grafik, ohne Skripte und ohne nachgeladene Dateien
    $svg = (string) file_get_contents($source, false, null, 0, 512 * 1024);
    if (preg_match('/<svg[\s>]/i', $svg) && !preg_match('/<script|\bon\w+\s*=|<foreignObject|(href|src)\s*=\s*["\']\s*(?!#|data:image\/)/i', $svg)) {
        $ext = 'svg';
        $info = [0 => 'SVG', 1 => 'SVG'];
    }
}
if ($ext === null) {
    fwrite(STDERR, "Keine Bilddatei (JPG, PNG, WebP oder SVG ohne Skripte): $source\n");
    exit(1);
}
if (!is_dir($dir)) {
    mkdir($dir, 0700, true);
}
// Neuer Dateiname bei jedem Wechsel, damit Geräte das neue Bild laden.
$file = "profil-{$profile['id']}-" . bin2hex(random_bytes(4)) . ".$ext";
copy($source, "$dir/$file");
chmod("$dir/$file", 0600);
$pdo->prepare('UPDATE profiles SET photo = ? WHERE id = ?')->execute([$file, $profile['id']]);
fwrite(STDOUT, $ext === 'svg' ? "Avatar für {$profile['name']} gespeichert.\n" : "Foto für {$profile['name']} gespeichert ({$info[0]} x {$info[1]} Pixel).\n");
