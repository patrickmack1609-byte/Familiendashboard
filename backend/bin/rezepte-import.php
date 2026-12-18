<?php
declare(strict_types=1);

// Liest ein, was wir gern kochen (Hauptgerichte aus Cookidoo/Thermomix), für Kinder-Essenswünsche und Essensplan-Vorschläge.
//   php backend/bin/rezepte-import.php rezepte.json              (lädt fehlende Fotos von cookidoo.de)
//   php backend/bin/rezepte-import.php rezepte.json --ohne-fotos
// Format: {"rezepte": [{id: "r781675", title, kid_title, image: "🍝", kids: true, saved: true, cooked: ["JJJJ-MM-TT", ...]}]}
// Koch-Tage werden nur ergänzt; die Datei kann also mehrfach eingelesen werden.
// Die Fotos landen in data/rezeptbilder/ (nicht im Web, nicht im Git) und gehen nur an angemeldete Geräte.
// Die Datei enthält private Daten: nicht ins Git, nach dem Einlesen vom Server löschen.

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$file = $argv[1] ?? '';
$data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
$list = is_array($data) ? ($data['rezepte'] ?? $data) : null;
if (!is_array($list)) {
    fwrite(STDERR, "Bitte die JSON-Datei mit den Rezepten angeben:\n  php backend/bin/rezepte-import.php rezepte.json\n");
    exit(1);
}
$withPhotos = !in_array('--ohne-fotos', $argv, true);

$config = familie_config();
$pdo = Familie\Db::connect($config->dbPath);
Familie\Db::init($pdo, $config->seedFile);
$recipes = new Familie\Recipes($pdo, new DateTimeImmutable('today', new DateTimeZone($config->timezone)));
$dir = $config->recipePhotoDir();
if ($withPhotos && !is_dir($dir)) {
    mkdir($dir, 0750, true);
}

/** Seite oder Bild laden (höchstens 3 MB). */
function laden(string $url): ?string
{
    $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "User-Agent: Familiendashboard\r\n"]]);
    $body = @file_get_contents($url, false, $ctx, 0, 3 * 1024 * 1024);
    return $body === false ? null : $body;
}

/** Vorschaubild eines Cookidoo-Rezepts (og:image der öffentlichen Rezeptseite), kleiner Ausschnitt. */
function fotoUrl(string $id): ?string
{
    $html = laden("https://cookidoo.de/recipes/recipe/de-DE/$id");
    if ($html === null || !preg_match('#<meta[^>]+property="og:image"[^>]+content="(https://assets\.tmecosys\.com/[^"]+)"#', $html, $m)) {
        return null;
    }
    // 584x480 reicht für die Kacheln; kleinere Datei
    return preg_replace('#/t_web_[a-z_0-9x]+/#', '/t_web_shared_recipe_221x240_2x/', html_entity_decode($m[1]));
}

$count = $cooks = $photos = $missing = 0;
foreach ($list as $r) {
    $cooks += $recipes->import($r);
    $count++;
    $id = (string) $r['id'];
    if (!$withPhotos || $recipes->photoFile($id) !== null && is_file("$dir/" . $recipes->photoFile($id))) {
        continue;
    }
    $url = fotoUrl($id);
    $img = $url ? laden($url) : null;
    $info = $img ? @getimagesizefromstring($img) : false;
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
    if ($ext === null) {
        $missing++;
        continue;
    }
    file_put_contents("$dir/$id.$ext", $img);
    $recipes->setPhoto($id, "$id.$ext");
    $photos++;
    usleep(300000);   // freundlich zu cookidoo.de
}
fwrite(STDOUT, "$count Rezepte eingelesen, $cooks neue Koch-Tage, $photos Fotos geladen" . ($missing ? ", $missing ohne Foto (Emoji bleibt)" : '') . ".\n");
