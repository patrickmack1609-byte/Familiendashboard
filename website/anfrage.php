<?php
// Nimmt die Anfrage aus dem Konfigurator entgegen und schickt sie per E-Mail.
// Läuft auf Strato Hosting Basic (PHP mail()). Einstellungen in config.php (siehe config.beispiel.php).
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function antwort(int $code, array $daten): void { http_response_code($code); echo json_encode($daten, JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') antwort(405, ['ok' => false, 'fehler' => 'Nur POST']);
$cfgDatei = __DIR__ . '/config.php';
if (!is_file($cfgDatei)) antwort(500, ['ok' => false, 'fehler' => 'Nicht eingerichtet']);
$cfg = require $cfgDatei;

// Spam-Falle: unsichtbares Feld muss leer bleiben
if (trim((string)($_POST['website'] ?? '')) !== '') antwort(200, ['ok' => true]);

// Einfache Bremse: höchstens 5 Anfragen pro Stunde und IP
$ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . ($cfg['salz'] ?? ''));
$sperrDatei = sys_get_temp_dir() . '/fd-anfrage-' . substr($ip, 0, 16);
$zeiten = is_file($sperrDatei) ? array_filter(array_map('intval', file($sperrDatei) ?: []), fn($t) => $t > time() - 3600) : [];
if (count($zeiten) >= 5) antwort(429, ['ok' => false, 'fehler' => 'Zu viele Anfragen']);

$feld = fn(string $k, int $max = 200) => mb_substr(trim(str_replace(["\r", "\0"], '', (string)($_POST[$k] ?? ''))), 0, $max);
$name = $feld('name', 120);
$mail = $feld('email', 160);
if ($name === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) antwort(422, ['ok' => false, 'fehler' => 'Name oder E-Mail fehlt']);
if (($_POST['datenschutz'] ?? '') === '') antwort(422, ['ok' => false, 'fehler' => 'Zustimmung fehlt']);

// Paket und Preis serverseitig neu berechnen, nicht dem Browser glauben
$positionen = [
  'app'     => ['Familiendashboard App', 149.99],
  'server'  => ['Server zu Hause inkl. Einrichten der App', 179.99],
  'kueche'  => ['Smartes Küchendisplay 7 Zoll inkl. Wandgehäuse und Einrichtung', 149.99],
  'wartung' => ['Wartungsvertrag für 24 Monate', 69.99],
  'domain'  => ['Beratung und Hilfe Domain (Anbieterkosten extra)', 0.0],
  'extra'   => ['Zusätzliche Funktionen der App (siehe Nachricht)', null],
];
// Displaygröße des Küchendisplays
$groessen = ['7' => ['7 Zoll', 149.99], '10' => ['10,1 Zoll', 199.99], '14' => ['14 Zoll', 299.99]];
$g = (string)($_POST['kueche-groesse'] ?? '7');
if (!isset($groessen[$g])) $g = '7';
$positionen['kueche'] = ['Smartes Küchendisplay ' . $groessen[$g][0] . ' inkl. Wandgehäuse und Einrichtung', $groessen[$g][1]];
$aufAnfrage = false;
$zeilen = []; $summe = 0.0;
foreach ($positionen as $id => [$titel, $preis]) {
  if ($id === 'app' || ($_POST['pos-' . $id] ?? '') === '1') {
    if ($preis === null) { $zeilen[] = '- ' . $titel . ': Preis auf Anfrage'; $aufAnfrage = true; continue; }
    $zeilen[] = '- ' . $titel . ': ' . ($preis > 0 ? number_format($preis, 2, ',', '.') . ' EUR' : 'kostenlos');
    $summe += $preis;
  }
}

$text = "Neue Anfrage über die Webseite\n\n"
  . "Name: $name\nE-Mail: $mail\nTelefon: " . $feld('telefon', 40) . "\n"
  . "Erwachsene: " . (int)$feld('erwachsene', 3) . ", Kinder: " . (int)$feld('kinder', 3) . "\n\n"
  . "Paket:\n" . implode("\n", $zeilen) . "\nGesamt einmalig: " . number_format($summe, 2, ',', '.') . " EUR" . ($aufAnfrage ? ' zzgl. Positionen auf Anfrage' : '') . "\n"
  . "(Richtpreise aus dem Konfigurator, das Angebot kann abweichen)\n\n"
  . "Nachricht:\n" . $feld('nachricht', 3000) . "\n";

$kopf = [
  'From: ' . $cfg['absender'],
  'Reply-To: ' . $mail,
  'Content-Type: text/plain; charset=UTF-8',
  'Content-Transfer-Encoding: 8bit',
];
$betreff = '=?UTF-8?B?' . base64_encode('Anfrage Familiendashboard: ' . $name) . '?=';
if (!mail($cfg['empfaenger'], $betreff, $text, implode("\r\n", $kopf), '-f' . $cfg['absender'])) antwort(500, ['ok' => false, 'fehler' => 'Versand fehlgeschlagen']);

$zeiten[] = time();
@file_put_contents($sperrDatei, implode("\n", $zeiten));
antwort(200, ['ok' => true]);
