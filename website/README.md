# Verkaufswebseite Familiendashboard

Statische Seite mit Konfigurator. Läuft auf Strato Hosting Basic (nur HTML + PHP).

- `index.html`: Startseite mit Funktionen, Konfigurator, Ablauf und Fragen
- `anfrage.php`: verschickt die Anfrage per E-Mail und rechnet Paket und Preis selbst nach
- `config.beispiel.php` nach `config.php` kopieren und Empfänger/Absender eintragen (nicht ins Git)
- `impressum.html`, `datenschutz.html`: rot markierte Stellen vor dem Veröffentlichen ausfüllen
- `img/`: Bildschirmfotos mit Demodaten (keine echten Namen oder Fotos)

Preise stehen an zwei Stellen: im Skript am Ende von `index.html` und in `anfrage.php`.

Hochladen: den ganzen Ordner per SFTP in das Webverzeichnis der Domain.
