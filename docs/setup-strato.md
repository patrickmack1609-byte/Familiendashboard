# Einrichtung auf Strato Hosting Basic

Ziel: Die App läuft auf dem Strato-Webspace unter deiner Domain, mit HTTPS.
Es läuft dort kein eigener Serverdienst: Jede Anfrage an `/api` startet kurz
`public/api/index.php`, die Daten liegen in einer SQLite-Datei.

> Menünamen im Strato-Kundenlogin können sich ändern. Wenn ein Punkt anders heißt,
> such nach dem Stichwort in Klammern.

## 1. Voraussetzungen im Strato-Kundenlogin

1. **PHP-Version** auf 8.1 oder neuer stellen, am besten die neueste angebotene (Stichwort „PHP-Version“).
2. **SSL** für die Domain aktivieren (Stichwort „SSL-Verwaltung“) und die
   **Weiterleitung auf HTTPS** einschalten. Ohne HTTPS funktioniert die Anmeldung nicht,
   weil das Anmelde-Cookie nur über HTTPS geschickt wird.
3. **SFTP/SSH-Zugang** einrichten bzw. das Passwort setzen (Stichwort „SFTP/SSH“).
   Dort stehen auch Server-Name und Benutzername.

## 2. Dateien hochladen

Mit einem SFTP-Programm (z.B. [FileZilla](https://filezilla-project.org/) oder Cyberduck) verbinden
und auf dem Webspace einen Ordner `familiendashboard` anlegen. Hinein kommen aus diesem Repository:

```
familiendashboard/
  backend/              ganzer Ordner
  public/               ganzer Ordner (inklusive der versteckten Datei public/.htaccess)
  config.example.php
```

Nicht nötig: `.github/`, `docs/`, `deploy/`, `backend/tests/`.
Der Ordner `data/` mit der Datenbank entsteht beim ersten Aufruf von selbst.

Dann im Kundenlogin die **Domain auf das Verzeichnis `/familiendashboard/public`** zeigen lassen
(Stichwort „Domain verwalten“, „Ziel“ oder „Verzeichnis“).
So sind `backend/`, `data/` und `config.php` von außen nicht erreichbar.
Zur Sicherheit sperren `backend/.htaccess` und `data/.htaccess` den Zugriff zusätzlich.

## 3. Passwort, PINs und Namen einrichten (per SSH)

Per SSH anmelden (`ssh <benutzer>@<server>`, Daten aus Schritt 1) und in den Ordner wechseln:

```sh
cd familiendashboard
cp config.example.php config.php
php backend/bin/passwort-hash.php      # Familien-Passwort festlegen, Ausgabe in config.php eintragen
```

Echte Namen der Familie (vor dem ersten Öffnen der App):
`backend/seed.example.json` nach `backend/seed.json` kopieren und Namen, Emojis und
Farben anpassen. Dort kann für jedes Elternteil auch gleich `"pin": "1234"` stehen;
die PIN wird beim ersten Start nur verschlüsselt gespeichert. Danach die PIN-Zeilen
aus `seed.json` wieder entfernen.

PIN später setzen oder ändern:

```sh
php backend/bin/pin-setzen.php                 # zeigt die Eltern-Profile
php backend/bin/pin-setzen.php "Elternteil 1"  # fragt die neue PIN ab
```

Ohne SSH geht es auch: `passwort-hash.php` auf dem eigenen Rechner ausführen (PHP nötig),
den Wert in `config.php` eintragen und die Datei hochladen. PINs dann über `seed.json` setzen.

## 4. Testen

- `https://<deine-domain>/api/health` zeigt `{"status":"ok"}`.
- `https://<deine-domain>` öffnen, mit dem Familien-Passwort anmelden, Profil wählen.
- Auf dem Handy über das Browser-Menü „Zum Startbildschirm hinzufügen“.

## So funktioniert die Anmeldung

1. **Gerät:** Jedes Gerät (Handys, Kinder-Tablet, Küchen-Display) wird einmal mit dem
   Familien-Passwort angemeldet und bleibt angemeldet, solange es mindestens einmal
   im Jahr genutzt wird. Ohne Passwort sieht im Internet niemand etwas, auch keine Namen.
2. **Profil:** Kinder tippen ihr Bild an. Eltern geben zusätzlich ihre PIN ein.
   - Ohne „angemeldet bleiben“ (Tablet, Küche) sperrt die Eltern-Ansicht nach 10 Minuten ohne Nutzung.
   - Mit „angemeldet bleiben“ (eigenes Handy) bleibt sie 90 Tage offen.
   - „Sperren“ oben rechts sperrt sofort.
3. Nach 10 falschen Passwörtern bzw. 5 falschen PINs ist 15 Minuten Pause.

Die Zeiten lassen sich in `config.php` ändern.

## Updates einspielen

Geänderte Dateien in `backend/` und `public/` per SFTP überschreiben.
`config.php` und `data/` dabei nicht anfassen. Neue Tabellen legt die App selbst an.

## Backup

Siehe [backup-pi.md](backup-pi.md): Der Raspberry Pi holt jede Nacht eine Kopie ab
und legt eine verschlüsselte zweite Kopie in Dropbox.
