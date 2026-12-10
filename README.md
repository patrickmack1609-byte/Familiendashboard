# Familiendashboard

Eine App für die ganze Familie, installierbar auf Handy und Tablet (PWA).
Jede Person sieht nach Rolle das Wichtigste:

- **Kinder** (gemeinsames Android-Tablet): Termine für heute, morgen und bald als große Bildkarten,
  Uhrzeit als analoge Uhr, „noch X Mal schlafen“ als Monde, Vorlesen per Tipp. Ganz ohne Lesen bedienbar.
- **Eltern** (Smartphones): Wochenkalender mit Ort, Notizen, „Mitnehmen“ und „Wer bringt/holt?“,
  gemeinsame Einkaufsliste, Haushaltsbudget je Kategorie mit Warnung ab 80 %.

Läuft auf Strato Hosting Basic (PHP + SQLite). Konzept: siehe Konzept-Dokument im Projekt.

## Aufbau

```
public/      Alles, was der Webserver ausliefert (Domain zeigt hierher)
  api/       index.php: Einstieg für alle Aufrufe unter /api
  ...        PWA ohne Build-Schritt: index.html, app.js, styles.css, sw.js, manifest
backend/     PHP-API mit SQLite, von außen nicht erreichbar
  src/       App.php (Routen), Auth.php (Anmeldung), Db.php (Schema), Calendar.php, Images.php
  bin/       Hilfsskripte: Familien-Passwort, Eltern-PIN, Backup-Schlüssel
  tests/     Tests ohne Zusatzpakete
deploy/      Backup-Skript für den Raspberry Pi
docs/        Einrichtung auf Strato und Backup
config.example.php   Vorlage für config.php (Passwort-Hash, Zeiten)
```

Warum PHP: Die App läuft auf Strato Hosting Basic (Shared Webspace). Dort gibt es PHP und
SQLite, aber keine dauerhaft laufenden eigenen Programme wie Node.js oder einen Python-Server.
Ohne Zusatzpakete (kein Composer), damit Hochladen per SFTP reicht.

## Lokal ausprobieren

PHP 8.1 oder neuer mit `pdo_sqlite`:

```sh
cp config.example.php config.php
php backend/bin/passwort-hash.php        # Wert in config.php eintragen
# in config.php zum lokalen Testen ohne HTTPS: 'secure_cookies' => false
php -S localhost:8080 -t public backend/dev-router.php
php backend/bin/pin-setzen.php "Elternteil 1"
```

Dann <http://localhost:8080> öffnen, mit dem Familien-Passwort anmelden und ein Profil wählen.
Beim ersten Start entstehen vier Beispielprofile. Eigene Namen: `backend/seed.example.json` nach
`backend/seed.json` kopieren und anpassen (wird nicht eingecheckt), dann `data/` löschen und neu laden.

Tests: `php backend/tests/run.php`

Einrichtung auf Strato: [docs/setup-strato.md](docs/setup-strato.md). Backup: [docs/backup-pi.md](docs/backup-pi.md).

## Anmeldung

Jedes Gerät meldet sich einmal mit dem **Familien-Passwort** an und bleibt angemeldet (Cookie, nur HTTPS).
Kinder wählen dann ihr Bild, Eltern brauchen zusätzlich ihre **PIN**. Ohne „angemeldet bleiben“
sperrt die Eltern-Ansicht nach 10 Minuten ohne Nutzung (Tablet, Küchen-Display). Falsche Passwörter
und PINs werden gebremst. Details: [docs/setup-strato.md](docs/setup-strato.md#so-funktioniert-die-anmeldung).

## API (Kurzüberblick)

Alle Aufrufe unter `/api`. Wer fragt, ergibt sich aus dem Anmelde-Cookie (früher Header `X-Profile-Id`).
Schreibende Aufrufe brauchen `Content-Type: application/json`.

| Methode | Pfad | Wer | Zweck |
| --- | --- | --- | --- |
| POST | `/auth/login` | alle | Gerät mit Familien-Passwort anmelden |
| POST | `/auth/logout` | Gerät | Gerät abmelden |
| GET | `/auth/me` | Gerät | Gewähltes Profil, Eltern-Ansicht offen? |
| POST | `/auth/profile` | Gerät | Profil wählen (`profile_id`, bei Eltern `pin`, `remember`) |
| DELETE | `/auth/profile` | Gerät | Profil wechseln |
| POST | `/auth/lock` | Gerät | Eltern-Ansicht sofort sperren |
| GET | `/profiles` | Gerät | Profile für die Auswahl |
| GET | `/calendar?days=7` | alle | Termine; Kinder bekommen nur Bild, Titel, Zeit, „Mal schlafen“ |
| PUT | `/calendar/{id}/note` | Eltern | Zusatzinfos speichern |
| GET/POST | `/shopping` | Eltern | Einkaufsliste lesen / Eintrag anlegen |
| PATCH/DELETE | `/shopping/{id}` | Eltern | abhaken / löschen |
| DELETE | `/shopping/done` | Eltern | Erledigte entfernen |
| GET | `/budget?month=JJJJ-MM` | Eltern | Monatsübersicht je Kategorie |
| GET/POST | `/budget/expenses` | Eltern | Ausgaben lesen / erfassen (Cent) |
| POST | `/budget/categories` | Eltern | Kategorie anlegen |
| GET | `/admin/backup` | Backup-Schlüssel | Kopie der Datenbank (für den Pi) |

Fehler kommen als `{"error": "...", "code": "..."}`; `code` ist `login_required`,
`profile_required` oder `pin_required`, wenn die Oberfläche einen Anmeldeschritt zeigen soll.

## Fahrplan

- [x] Grundgerüst: Profile, Rollen, Kinder- und Eltern-Ansicht, Einkaufsliste, Budget, Demo-Kalender
- [x] Umzug auf Strato Hosting (PHP + SQLite)
- [x] Anmeldung: Familien-Passwort je Gerät, Eltern-PIN mit automatischer Sperre
- [x] Backup: Raspberry Pi holt nachts ab, verschlüsselte Kopie in Dropbox
- [ ] Google-Kalender „Familie“ anbinden (beim Aufruf lesen und einige Minuten zwischenspeichern,
      weil es auf dem Webspace keine Hintergrundjobs gibt), private Kalender der Eltern zusätzlich
- [ ] Bilder-Regeln und eigene Fotos in der Eltern-Ansicht pflegen
- [ ] Alexa-Skill: Einträge per Sprache auf die Einkaufsliste („Alexa, sag Familienplaner: Milch auf die Liste“),
      Endpunkt direkt auf Strato (HTTPS ist dort schon da)
- [ ] Eigene Listen (Packlisten), Küchen-Ansicht für das Wanddisplay
- [ ] CSV-Import der Kontoumsätze ins Budget
