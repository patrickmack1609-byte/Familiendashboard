<?php
// Nimmt Anfragen von „Weitere Softwarelösungen“ und „3D-Druck“ (art=druck) entgegen und schickt sie per E-Mail.
// Gleiche Einstellungen wie anfrage.php (config.php, siehe config.beispiel.php).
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

// Einfache Bremse: höchstens 5 Anfragen pro Stunde und IP (gemeinsam mit anfrage.php)
$ip = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . ($cfg['salz'] ?? ''));
$sperrDatei = sys_get_temp_dir() . '/fd-anfrage-' . substr($ip, 0, 16);
$zeiten = is_file($sperrDatei) ? array_filter(array_map('intval', file($sperrDatei) ?: []), fn($t) => $t > time() - 3600) : [];
if (count($zeiten) >= 5) antwort(429, ['ok' => false, 'fehler' => 'Zu viele Anfragen']);

$feld = fn(string $k, int $max = 200) => mb_substr(trim(str_replace(["\r", "\0"], '', (string)($_POST[$k] ?? ''))), 0, $max);
$name = $feld('name', 120);
$mail = $feld('email', 160);
$nachricht = $feld('nachricht', 5000);
if ($name === '' || !filter_var($mail, FILTER_VALIDATE_EMAIL)) antwort(422, ['ok' => false, 'fehler' => 'Name oder E-Mail fehlt']);
if ($nachricht === '') antwort(422, ['ok' => false, 'fehler' => 'Anfrage fehlt']);
if (($_POST['datenschutz'] ?? '') === '') antwort(422, ['ok' => false, 'fehler' => 'Zustimmung fehlt']);

$druck = ($_POST['art'] ?? '') === 'druck';
$text = ($druck ? "Neue Anfrage 3D-Druck\n\n" : "Neue individuelle Anfrage (Weitere Softwarelösungen)\n\n")
  . "Name: $name\nE-Mail: $mail\nFirma: " . $feld('firma', 160) . "\nTelefon: " . $feld('telefon', 40) . "\n\n"
  . "Anfrage:\n$nachricht\n";

$kopf = [
  'From: ' . $cfg['absender'],
  'Reply-To: ' . $mail,
  'Content-Type: text/plain; charset=UTF-8',
  'Content-Transfer-Encoding: 8bit',
];
$betreff = '=?UTF-8?B?' . base64_encode(($druck ? '3D-Druck-Anfrage: ' : 'Individuelle App-Anfrage: ') . $name) . '?=';
if (!mail($cfg['empfaenger'], $betreff, $text, implode("\r\n", $kopf), '-f' . $cfg['absender'])) antwort(500, ['ok' => false, 'fehler' => 'Versand fehlgeschlagen']);

$zeiten[] = time();
@file_put_contents($sperrDatei, implode("\n", $zeiten));
antwort(200, ['ok' => true]);
