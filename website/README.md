# Verkaufswebseite Familiendashboard

Statische Seite mit Konfigurator. Läuft auf Strato Hosting Basic (nur HTML + PHP).

- `index.html`: Startseite mit Funktionen, Konfigurator, Ablauf und Fragen
- `anfrage.php`: verschickt die Anfrage per E-Mail und rechnet Paket und Preis selbst nach (inkl. Displaygröße)
- `kontakt.php`: Kontaktformular der Seite „Weitere Produkte“ (`produkte.html`), gleiche config.php
- `config.beispiel.php` nach `config.php` kopieren und Empfänger/Absender eintragen (nicht ins Git)
- `impressum.html`, `datenschutz.html`: Pflichtangaben
- `img/`: Bildschirmfotos mit Demodaten (keine echten Namen oder Fotos)
- `fonts/`: Poppins selbst gehostet (keine Verbindung zu Google), Lizenz in `fonts/OFL.txt`

Preise stehen an zwei Stellen: im Skript am Ende von `index.html` und in `anfrage.php`.

Hochladen: den ganzen Ordner per SFTP in das Webverzeichnis der Domain.
