# Einrichtung auf Strato Hosting Basic

Ziel: Die App läuft auf dem Strato-Webspace unter deiner Domain, mit HTTPS.
Es läuft dort kein eigener Serverdienst: Jede Anfrage an `/api` startet kurz
`public/api/index.php`, die Daten liegen in einer SQLite-Datei.

> Menünamen im Strato-Kundenlogin können sich ändern. Wenn ein Punkt anders heißt,
> such nach dem Stichwort in Klammern.

## 1. Voraussetzungen im Strato-Kundenlogin

1. **PHP-Version** auf **8.4** stellen (Stichwort „PHP-Version“). Achtung: Bei Strato fehlt PHP 8.5 und 8.6
   (Stand 12/2026) der SQLite-Baustein (`pdo_sqlite`), dann meldet die App „Interner Fehler“.
   Im Terminal (SSH) ebenso `php8.4` statt `php` verwenden, z. B. `php8.4 backend/bin/pin-setzen.php "Name"`.
   Prüfen: `php8.4 -m | grep -i sqlite` muss `pdo_sqlite` zeigen.
2. **SSL** für die Domain aktivieren (Stichwort „SSL-Verwaltung“) und die
   **Weiterleitung auf HTTPS** einschalten, falls angeboten. Ohne HTTPS funktioniert die Anmeldung nicht,
   weil das Anmelde-Cookie nur über HTTPS geschickt wird. Die App leitet zur Sicherheit selbst
   auf HTTPS und von `www.` auf die Domain ohne `www.` um (`public/.htaccess`).
   Weitere Domains im Paket per Strato-Umleitung auf die Haupt-Domain zeigen lassen.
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

### Profilfotos

Fotos der Familie gehören nicht ins Git und nicht in den öffentlichen Webordner. Sie liegen in
`data/fotos/` (neben der Datenbank) und werden nur an angemeldete Geräte ausgeliefert.
Am besten quadratische Ausschnitte der Gesichter, etwa 512 × 512 Pixel, oder gezeichnete Avatare als SVG
(ohne Skripte). Per SFTP hochladen und dann:

```sh
php backend/bin/foto-setzen.php "Kind 1" ~/kind1.jpg   # Name wie im Profil
php backend/bin/foto-setzen.php "Kind 1" --entfernen      # wieder Emoji
```

Ohne SSH: die Bilder per SFTP nach `data/fotos/` legen und in `seed.json` beim Profil
`"photo": "kind1.jpg"` eintragen (wirkt nur beim ersten Start mit leerer Datenbank).

### Eigenes App-Symbol (z. B. Familienfoto)

Das Symbol auf dem Startbildschirm kommt von `/api/app-icon/…`. Liegen in `data/app-symbol/` die Dateien
`icon-512.png`, `icon-192.png` und `icon-180.png` (quadratisch, randlos), bekommen **nur angemeldete Geräte**
dieses Symbol; ohne Familien-Passwort gibt es immer das allgemeine Haus. Die Bilder gehören nicht ins Git.
Nach dem Austauschen die App auf dem Handy vom Startbildschirm entfernen und neu hinzufügen.

## 4. Testen

- `https://<deine-domain>/api/health` zeigt `{"status":"ok"}`.
- `https://<deine-domain>` öffnen, mit dem Familien-Passwort anmelden, Profil wählen.
- Auf dem Handy über das Browser-Menü „Zum Startbildschirm hinzufügen“.
- Mitteilungen aufs Handy: in der Eltern-App unter „Wünsche“ den Schalter „Mitteilungen auf diesem Handy“
  einschalten und „Testmitteilung“ tippen. Auf dem iPhone geht das erst, wenn die App über Teilen →
  „Zum Home-Bildschirm“ hinzugefügt und von dort geöffnet wurde (ab iOS 16.4). In `config.php` bei
  `push_contact` eine eigene Adresse eintragen (Pflichtangabe der Push-Dienste). Die Schlüssel dafür
  entstehen von selbst in `data/vapid.json` und gehören ins Backup.
- Küchen-Display: im Kiosk-Browser die Domain öffnen, mit dem Familien-Passwort anmelden, in der
  Profilwahl „Als Küchen-Display einrichten“ tippen und mit einer Eltern-PIN bestätigen. Danach zeigt
  das Gerät dauerhaft die Wochenansicht. Beenden: Ausgaben mit PIN öffnen, „Küchenmodus beenden“.
  Wie lange die Ausgaben dort offen bleiben: `kitchen_unlock_minutes` in `config.php` (Standard 2).

- Termin-Erinnerung: Termin antippen, „⏰ Erinnerung aufs Handy“ wählen (z. B. 30 Min vorher oder eigene Zeit).
  Was unter „Mitnehmen“ steht, zeigt die Mitteilung groß; Antippen öffnet eine große Anzeige. Verschickt wird,
  sobald die App oder das Küchen-Display läuft (siehe docs/backup-pi.md für pünktliche Erinnerungen über den Pi).
  Damit Erinnerungen auch ohne offene App pünktlich kommen, muss etwas jede Minute
  `https://<deine-domain>/api/reminders/tick` aufrufen: das Küchen-Display, der Pi oder ein kostenloser Dienst wie
  cron-job.org (dort nur diese Adresse eintragen, „jede Minute“; die Antwort enthält nur eine Zahl, keine Termine).
- Morgen-Briefing: Jeder Elternteil schaltet es auf seinem Handy unter „⚙️ Einstellungen ▸ ☀️ Morgen-Briefing“ ein und wählt
  die Uhrzeit. Es nennt alle Termine von heute und was mitzunehmen ist (Feld „Mitnehmen“, sonst Zeilen wie „Karte mitnehmen“
  aus Notiz oder Google-Beschreibung), an freien Tagen „Für heute ist nichts geplant.“ mit einer netten Botschaft. Es kommt auf die Geräte, auf denen dieser Elternteil Mitteilungen eingeschaltet hat,
  und braucht wie die Erinnerungen den Aufruf jede Minute. War der unterbrochen, wird es bis zu 3 Stunden nachgeholt.
- Mitteilungen kommen nicht an: Nach dem Neuinstallieren der App verwirft Android die Anmeldung oft. Die Eltern-App
  erneuert sie beim Öffnen selbst oder zeigt „Mitteilungen sind auf diesem Handy aus“ mit „Einschalten“.
  Lehnt der Push-Dienst eine Mitteilung ab, steht der Grund im PHP-Fehlerprotokoll („Push abgelehnt: HTTP …“).

## So funktioniert die Anmeldung

1. **Gerät:** Jedes Gerät (Handys, Kinder-Tablet, Küchen-Display) wird einmal mit dem
   Familien-Passwort angemeldet und bleibt angemeldet, solange es mindestens einmal
   im Jahr genutzt wird. Ohne Passwort sieht im Internet niemand etwas, auch keine Namen.
2. **Profil:** Kinder tippen ihr Bild an. Eltern geben zusätzlich ihre PIN ein.
   - Ohne „angemeldet bleiben“ (Tablet, Küche) sperrt die Eltern-Ansicht nach 10 Minuten ohne Nutzung.
   - Mit „angemeldet bleiben“ (eigenes Handy) bleibt sie 90 Tage offen.
   - „Sperren“ oben rechts sperrt sofort.
   - **Fingerabdruck / Face ID** (eigenes Handy): Nach der ersten PIN-Eingabe fragt die App
     „Nächstes Mal mit Fingerabdruck oder Face ID entsperren?“. Danach erscheint statt der PIN
     gleich die Abfrage des Handys; die PIN geht weiter als Ersatz. Verwalten und entfernen unter ⚙️.
     Auf Samsung-Handys geht nur der Fingerabdruck: Die Gesichtserkennung zählt bei Android nicht als starke
     Biometrie (Klasse 3) und steht Passkeys nicht zur Verfügung. Wer nur per Gesicht entsperren will, setzt
     bei der PIN „angemeldet bleiben“; dann schützt die Bildschirmsperre des Handys.
     Der Fingerabdruck verlässt das Handy nie, der Server speichert nur einen öffentlichen Schlüssel.
     Voraussetzung: HTTPS (bei Strato mit SSL-Zertifikat gegeben) und immer dieselbe Adresse; ein
     Umzug auf eine andere Domain heißt neu einrichten. Am Küchen-Display gibt es nur die PIN.
3. Nach 10 falschen Passwörtern bzw. 5 falschen PINs ist 15 Minuten Pause.

Die Zeiten lassen sich in `config.php` ändern.

## Kassenzettel fotografieren

In den Ausgaben „📷 Kassenzettel fotografieren“ antippen. Das Handy liest den Bon selbst (beim ersten Mal werden
etwa 6 MB aus `vendor/ocr/` geladen, danach aus dem Speicher). Das Foto wird nicht hochgeladen und nicht
gespeichert. Danach Betrag, Datum, Kategorie und „Wofür“ prüfen; gelb heißt „nicht sicher gelesen“.
Tipp: Bon glatt hinlegen, von oben und hell fotografieren. Lange Bons notfalls nur den unteren Teil mit der Summe.

## Rechnungen als PDF

„📎 Foto oder PDF hochladen“ nimmt auch PDF-Rechnungen (z. B. aus einer E-Mail). Die App liest den Text direkt
aus der PDF (PDF.js, Dateien in `vendor/pdf/`, etwa 5 MB, nur beim ersten PDF geladen); ist die PDF nur ein Scan,
liest die Texterkennung die erste Seite. Vorgeschlagen werden Rechnungsbetrag bzw. Gesamtbetrag (brutto),
Rechnungsdatum und Absender, wie beim Foto zum Prüfen. Gespeichert wird die PDF unverändert (bis 20 MB), mit denselben
Regeln wie Fotos: Name, Ordner, Haken „Steuererklärung“, 10 Jahre, Pi-Backup und Dropbox. In der App öffnet ein
Tippen auf „📄 PDF“ die Rechnung Seite für Seite; „Herunterladen“ speichert sie aufs Gerät.

Falls große PDFs beim Hochladen scheitern: Im Strato-Kundenbereich bzw. in einer `.user.ini` im Ordner `public/`
`post_max_size = 25M` setzen (PHP liest den Beleg als Rohdaten, daher zählt `post_max_size`).

### Belege-Familiendashboard

Beim Speichern kommt das Foto (verkleinert, meist 200–500 KB) ins Belege-Familiendashboard: auf dem
Server unter `data/belege/JAHR/`, nicht über das Web erreichbar, nur für Eltern in der App. Aufbewahrt
wird bis zum Ende des Kaufjahres plus 10 Jahre; danach löscht die App den Beleg von selbst (sie prüft
das einmal am Tag beim Öffnen der Belege, ein Cronjob ist nicht nötig). Bei 300 Bons im Jahr sind das
grob 100 MB pro Jahr. Der Pi holt die Belege beim nächtlichen Backup mit ab (Ordner
`Belege-Familiendashboard`, nur neue Dateien) und spiegelt sie verschlüsselt in die Dropbox.
Wird eine Ausgabe gelöscht, bleibt ihr Beleg im Archiv. Nach 2 Jahren liegt die Datei nur noch auf dem Homeserver
([storage-share.md](storage-share.md)).

Ordner (auf dem Server unter `data/belege/`, auf dem Pi unter `Belege-Familiendashboard/`):

```
Belege-Familiendashboard/
├── 2026/                     Belege ohne Haken, nach Kaufjahr
│   ├── 2026-12-09_Lebensmittel_01.jpg
│   ├── 2026-12-09_Lebensmittel_02.jpg
│   └── 2026-12-10_Haushalt_01.pdf     Rechnung als PDF
└── Steuererklärung/
    ├── 2025/                 Haken „Steuererklärung“, nach Kaufjahr
    └── 2026/
```

Dateinamen: `Datum_Kategorie_Nummer` (Datum als JJJJ-MM-TT, damit der Ordner nach Datum sortiert ist;
die Nummer zählt Belege mit gleichem Tag und gleicher Kategorie). Ändert sich Datum, Kategorie oder der
Haken an der Ausgabe, benennt die App den Beleg um bzw. verschiebt ihn.

Für die Steuererklärung eines Jahres reicht es, auf dem Pi (oder in der Dropbox-Kopie) den Ordner
`Steuererklärung/JAHR` zu nehmen. In der App zeigt der Belege-Bereich dieselbe Einteilung.

## Verdienstnachweise per Mail (optional)

Eigenes Postfach (z. B. `lohn@deine-domain.de`) anlegen und in `config.php` unter `payslip_mail` eintragen,
siehe [verdienstnachweise.md](verdienstnachweise.md#per-mail-was-du-auf-strato-einrichten-musst).
Die Nachweise liegen in `data/verdienstnachweise/`, nicht über das Web erreichbar.

## Arbeitstermine aus Outlook (optional)

Eigenes Postfach `termine@…` anlegen und in `config.php` unter `termin_postfach` eintragen:
[outlook-termine.md](outlook-termine.md).

## Updates einspielen

Geänderte Dateien in `backend/` und `public/` per SFTP überschreiben.
`config.php` und `data/` dabei nicht anfassen. Neue Tabellen legt die App selbst an.

## Backup

Siehe [storage-share.md](storage-share.md). Frühere Lösung, [backup-pi.md](backup-pi.md): Der Raspberry Pi holt jede Nacht eine Kopie ab
und legt eine verschlüsselte zweite Kopie in Dropbox.
