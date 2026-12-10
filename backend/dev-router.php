<?php
// Nur zum Ausprobieren auf dem eigenen Rechner:
//   php -S localhost:8080 -t public backend/dev-router.php
// Ersetzt die Weiterleitung aus public/.htaccess, die nur der Apache-Webserver kennt.

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (preg_match('#^/api(/|$)#', (string) $path)) {
    require __DIR__ . '/../public/api/index.php';
    return true;
}
return false;   // statische Dateien liefert der eingebaute Server selbst
