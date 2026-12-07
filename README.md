# Familiendashboard

Eine App für die ganze Familie, installierbar auf Handy und Tablet (PWA).
Jede Person sieht nach Rolle das Wichtigste:

- **Kinder** (gemeinsames Android-Tablet): Termine für heute, morgen und bald als große Bildkarten,
  Uhrzeit als analoge Uhr, „noch X Mal schlafen“ als Monde, Vorlesen per Tipp. Ganz ohne Lesen bedienbar.
- **Eltern** (Smartphones): Wochenkalender mit Ort, Notizen, „Mitnehmen“ und „Wer bringt/holt?“,
  gemeinsame Einkaufsliste, Haushaltsbudget je Kategorie mit Warnung ab 80 %.

Konzept und Hosting-Entscheidung: siehe Konzept-Dokument im Projekt.

## Aufbau

```
backend/     Python-API (Starlette + SQLite), liefert auch die Oberfläche aus
  app/       main.py (API), db.py (Schema), calendar.py (Kalenderquellen), images.py (Bilder zu Terminen)
  tests/     pytest
frontend/    PWA ohne Build-Schritt: index.html, app.js, styles.css, sw.js, manifest
deploy/      systemd-Dienst und Backup-Skript für den Raspberry Pi
docs/        Einrichtung auf dem Pi
```

Warum so schlank: Die App läuft auf einem Raspberry Pi 2 (32-bit ARM, 1 GB RAM).
Node.js gibt es dort ab Version 24 nicht mehr, und Pakete mit kompilierten Teilen
sind auf dem Pi mühsam. Deshalb nur reine Python-Pakete und eine Oberfläche ohne Build-Werkzeuge.

## Lokal starten

```sh
cd backend
python3 -m venv .venv && . .venv/bin/activate
pip install -r requirements-dev.txt
uvicorn app.main:create_app --factory --reload --port 8080
```

Dann <http://localhost:8080> öffnen und ein Profil wählen.
Beim ersten Start entstehen vier Beispielprofile. Eigene Namen: `seed.example.json` nach
`seed.json` kopieren und anpassen (diese Datei wird nicht eingecheckt), dann `data/` löschen und neu starten.

Tests: `cd backend && python -m pytest -q`

## API (Kurzüberblick)

Alle Aufrufe unter `/api`, Profil im Header `X-Profile-Id`.

| Methode | Pfad | Wer | Zweck |
| --- | --- | --- | --- |
| GET | `/profiles` | alle | Profile für die Auswahl |
| GET | `/calendar?days=7` | alle | Termine; Kinder bekommen nur Bild, Titel, Zeit, „Mal schlafen“ |
| PUT | `/calendar/{id}/note` | Eltern | Zusatzinfos speichern |
| GET/POST | `/shopping` | Eltern | Einkaufsliste lesen / Eintrag anlegen |
| PATCH/DELETE | `/shopping/{id}` | Eltern | abhaken / löschen |
| DELETE | `/shopping/done` | Eltern | Erledigte entfernen |
| GET | `/budget?month=JJJJ-MM` | Eltern | Monatsübersicht je Kategorie |
| GET/POST | `/budget/expenses` | Eltern | Ausgaben lesen / erfassen (Cent) |
| POST | `/budget/categories` | Eltern | Kategorie anlegen |

## Fahrplan

- [x] Grundgerüst: Profile, Rollen, Kinder- und Eltern-Ansicht, Einkaufsliste, Budget, Demo-Kalender
- [ ] **Anmeldung:** Eltern mit PIN und Sitzungs-Cookie, Kinder-Tablet fest einem Kinderprofil-Satz zugeordnet.
      Vorher die App **nicht** über den Tunnel nach außen freigeben.
- [ ] Google-Kalender „Familie“ anbinden, private Kalender der Eltern zusätzlich in der Eltern-Ansicht
- [ ] Bilder-Regeln und eigene Fotos in der Eltern-Ansicht pflegen
- [ ] Alexa-Skill: Einträge per Sprache auf die Einkaufsliste („Alexa, sag Familienplaner: Milch auf die Liste“)
- [ ] CSV-Import der Kontoumsätze ins Budget
- [ ] Einrichtung auf dem Pi mit Cloudflare Tunnel (siehe `docs/setup-pi.md`)
