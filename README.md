# Familiendashboard

Eine App für die ganze Familie, installierbar auf Handy und Tablet (PWA).
Jede Person sieht nach Rolle das Wichtigste:

- **Kinder** (gemeinsames Android-Tablet): Termine für heute, morgen und bald als große Bildkarten,
  Uhrzeit als analoge Uhr, „noch X Mal schlafen“ als Monde, Vorlesen per Tipp. Ganz ohne Lesen bedienbar.
- **Eltern** (Smartphones): Wochenkalender mit Ort, Notizen, „Mitnehmen“ und „Wer bringt/holt?“,
  Einkaufsliste (sortiert nach dem [Weg durch den Markt](docs/einkaufsliste-laufweg.md)) und eigene Listen (z. B. Packlisten aus Vorlagen), **Ausgaben** je Kategorie mit Warnung ab 80 %
  und die **Budgetplanung** (siehe unten).
- **Küchen-Display** (7"-Touchscreen an der Wand, ausgelegt auf 1024×600, geht auch mit 800×480 und größer): Familienkalender mit denselben Ansichten
  wie am Smartphone (Standardansicht wählbar, sonst Woche mit Stunden), Einkaufsliste
  und Listen per Touch mit Bildschirm-Tastatur, Ausgaben nur nach Eltern-PIN (sperrt nach 2 Minuten von selbst).
- **Essensplan**: je Tag Mittag- und Abendessen, Eintragen per Bild-Schnellauswahl oder Text (Eltern-App „Essen“ und
  Küchen-Display: unten in jedem Tag des Kalenders, „🍽️ Essen“ zeigt den Plan als eigene Wochenansicht). Kinder sehen heute und morgen als Bilder, die vorgelesen werden.
- **Handy-Widget** (Android): die nächsten 7 Tage aus dem Kalender auf dem Startbildschirm, einmal in den
  Einstellungen koppeln. Einrichtung: [docs/handy-widget.md](docs/handy-widget.md).
- **Alexa** (eigener privater Skill „Familienplaner“): Termine abfragen und anlegen,
  Essen in den Essensplan eintragen und vorlesen lassen,
  Einkaufsliste und andere Listen pflegen, KiTa-Speiseplan vorlesen, Timer auf dem Küchendisplay stellen. Einrichtung: [docs/alexa.md](docs/alexa.md).
- **Wünsche der Kinder**: Per Stern-Knopf und Bildkacheln wünschen sich die Kinder etwas zum Einkaufen,
  eine Unternehmung oder ein Essen (heute, morgen, am Wochenende, irgendwann), auch am Küchen-Display. Eltern bekommen eine
  Push-Mitteilung und sagen Ja (Einkaufsliste, Termin im Kalender bzw. Essensplan) oder Nein, in der App oder am Küchen-Display (PIN-Abfrage dort einschaltbar unter ⚙️, sonst ohne); das Kind sieht die Antwort als Bild.
- **Lernspiele der Kinder** (🎮 neben dem Wunsch-Stern): Buchstaben, Zahlen und Wörter mit dem Finger in der richtigen
  Strichfolge nachspuren, entdeckte Wörter (Prospekt, Zettel) abtippen, vorlesen lassen und nachschreiben, Buchstaben
  finden, dazu Zählen, Plus, Minus, Mal und Teilen mit Bildern. Die Uhr: frei drehen, ablesen,
  selbst stellen (volle, halbe, Viertelstunden) und was man wann macht (`public/uhr-aufgaben.js`). Rätsel: Fehler im Bild, Zahlenreihen, Muster, was gehört
  zusammen, was passiert dann, einsortieren, Paare finden und „Was fehlt?“ (Inhalte in `public/raetsel-aufgaben.js`). Alles wird vorgelesen; die Aufgaben werden von selbst
  schwerer oder leichter. Der Lernstand liegt je Kind auf dem Gerät. Code: `public/spiele.js`, Striche in `public/buchstaben.js`.
- **Kontoauszug einlesen** (Ausgaben): PDF aus dem Online-Banking wählen, die App liest Zeitraum und Buchungen im
  Browser, markiert schon Erfasstes, Fixkosten der Budgetplanung und Bargeld und übernimmt die bestätigten Ausgaben
  ohne Doppelte. Das geht auch mit der **Kreditkartenabrechnung**; jede noch nicht erfasste Ausgabe wird einzeln gefragt
  ([docs/kontoauszug.md](docs/kontoauszug.md)).
- **Kassenzettel fotografieren** (Ausgaben): Die Texterkennung läuft im Browser des Handys (Tesseract, Dateien in
  `public/vendor/ocr/`, kein externer Dienst, das Foto wird nicht hochgeladen). Betrag, Datum, Geschäft und Kategorie
  werden vorgeschlagen, unsichere Felder gelb markiert; gespeichert wird erst nach „Speichern“. Die Kamera öffnet
  direkt in der App (Hochladen geht auch). Das Foto kommt ins **Belege-Familiendashboard**: auf dem Server in
  `data/belege/` (nicht im Web), nur für Eltern, 10 Jahre ab Ende des Kaufjahres, danach automatisch gelöscht.
  Nach 2 Jahren liegt die Datei nur noch auf dem Storage Share ([docs/storage-share.md](docs/storage-share.md)).
  Mit dem Haken **„Steuererklärung“** liegt der Beleg in `Steuererklärung/JAHR/` (Jahr = Kaufdatum); ändern sich
  Haken oder Datum, wird er umsortiert. Bei **„medizinische Leistungen“** ist der
  Haken vorbelegt (auch beim Kontoauszug), bei **„Arzneimittel“** nur zusammen mit dem Haken „auf Rezept“; beides lässt sich
  von Hand ändern, erkannt werden die Kategorien am Namen.
- **Rechnungen als PDF** (Ausgaben, „📎 Foto oder PDF hochladen“): Text kommt direkt aus der PDF (PDF.js in
  `public/vendor/pdf/`, im Browser), bei gescannten PDFs per Texterkennung. Rechnungsbetrag, Rechnungsdatum und Absender
  werden vorgeschlagen; die PDF wird unverändert (bis 20 MB) wie ein Foto abgelegt und in der App Seite für Seite gezeigt.
- **Ausgaben** lassen sich nachträglich ändern (Eintrag antippen) und löschen. Kästchen „Für:“ halten fest, für wen eine
  Ausgabe ist; die Budgetplanung wertet das unter „Analysen“ je Person aus.
- **Budgetplanung** (nur Eltern-App): feste Einnahmen und Ausgaben mit Aufteilung auf die Personen (gleich auf alle,
  nur Erwachsene, Auswahl oder je Person; monatlich bis jährlich), Lebensmittel und Konsum jeden Monat aus den Ausgaben,
  Gehalt je Monat (Brutto/Netto) mit Gehaltssimulation, Kredite mit tagesaktuellem Restwert und viele Auswertungen.
  Einzelheiten und Import: [docs/budgetplanung.md](docs/budgetplanung.md).
- **Copilot** (✨ in der Eltern-App, 🎤 in der Kinder-Ansicht nur für Kalender und Wünsche): Fragen zu den Daten der App stellen und Einträge vorbereiten lassen (z. B. Schuldenstand zu einem
  Stichtag, neue Fixkosten); gespeichert wird erst nach Bestätigung. Braucht einen eigenen KI-Schlüssel: [docs/copilot.md](docs/copilot.md).
- **Verdienstnachweise**: als PDF hochladen, Ausdruck fotografieren oder per Mail an ein Lohn-Postfach der Domain;
  Brutto, Netto und Monat werden im Browser gelesen und als Gehalt eingetragen, der Nachweis liegt als PDF auf dem
  Server: [docs/verdienstnachweise.md](docs/verdienstnachweise.md).
- **Was wir gern kochen** (aus der Thermomix-/Cookidoo-Historie, nur Hauptgerichte): Lieblingsgerichte mit Foto
  vorne beim Essenswunsch der Kinder und Vorschläge im Essensplan (lange nicht gekocht, passt zur Jahreszeit,
  neu ausprobieren). Einzelheiten und Import: [docs/essens-vorschlaege.md](docs/essens-vorschlaege.md).
- **Wochenplan aus Cookidoo**: Was dort eingeplant ist, steht von selbst im Essensplan; eigene Änderungen in der App bleiben.
  Nur lesend, inoffizieller Weg. Regeln und Einrichtung: [docs/cookidoo.md](docs/cookidoo.md).
- **KiTa-Speiseplan** (Eltern-App und Küche): Wochenansicht zum Blättern, was jedes Kind mittags in der KiTa isst; steht auch
  im Essensplan bei jedem Tag. Neue Pläne der Caterer holt die App selbst: [docs/kita-speiseplan.md](docs/kita-speiseplan.md).
- **Termine anlegen**: Eltern tragen Termine in der App ein; der andere Elternteil bekommt eine Push-Mitteilung.
- **Arbeitstermine aus Outlook**: Einzelnen Termin in Outlook „Als iCalendar weiterleiten“ an das Termin-Postfach der
  Familie; die App übernimmt nur Titel (= Betreff) und Zeit in den Familienkalender (💼, mit Person), löscht die Mail und
  schickt eine Push-Mitteilung. Nochmal weiterleiten ändert, „Abgesagt:“ im Betreff entfernt. Ohne Admin-Rechte in der Firma.
  Anleitung: [docs/outlook-termine.md](docs/outlook-termine.md).
- **Kalenderansichten** (Eltern-Smartphone hoch und quer, Küchen-Display; `public/calendar.js`): Tage untereinander, Tag mit Stunden, mehrere Tage
  mit Stunden (2–7), Woche mit Stunden (quer wie an der Küche), Woche, Monat, Monat mit Tag darunter, Monat kompakt, Geburtstagskalender. Der Stern in der Auswahl macht eine
  Ansicht zur Grundansicht dieses Geräts (auch in den Einstellungen). Blättern mit ‹ › oder Wischen.
  Tipp auf Monat oder Jahr springt direkt dorthin (10 Jahre vor und zurück), in den anderen Ansichten öffnet die Überschrift die Datumsauswahl.
  Das Küchen-Display kehrt nach 90 Sekunden ohne Berührung zu seiner Standardansicht und zum heutigen Tag zurück.
- **Datum wählen**: Tipp auf ein Datum öffnet überall eine kleine Monatsansicht (‹ ›, Wischen, Monat/Jahr als Liste), der Wochentag steht im Feld.
- **Hell/Dunkel**: Schalter in jeder Ansicht, die Wahl merkt sich jedes Gerät (sonst wie das System).
- **Profilfotos**: Gesichter statt Emojis in der Profilwahl, im Kalender und in der Kinder-Ansicht.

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
deploy/      storage-share/: SSD-Kopie und Archiv am Windows-Laptop; Backup-Skripte für den Raspberry Pi (mit Versionen); ablage/: Netzlaufwerk + Sicherung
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

Einrichtung auf Strato: [docs/setup-strato.md](docs/setup-strato.md). Backup, eigene Dateien und Archiv auf Hetzner Storage Share: [docs/storage-share.md](docs/storage-share.md). Frühere Lösung mit Raspberry Pi: [docs/backup-pi.md](docs/backup-pi.md), [docs/familienablage.md](docs/familienablage.md).

## Anmeldung

Jedes Gerät meldet sich einmal mit dem **Familien-Passwort** an und bleibt angemeldet (Cookie, nur HTTPS).
Kinder wählen dann ihr Bild, Eltern brauchen zusätzlich ihre **PIN**. Ohne „angemeldet bleiben“
sperrt die Eltern-Ansicht nach 10 Minuten ohne Nutzung (Tablet, Küchen-Display). Falsche Passwörter
und PINs werden gebremst. Am eigenen Handy können Eltern statt der PIN **Fingerabdruck oder Face ID**
nutzen (Passkeys/WebAuthn, eingerichtet nach der ersten PIN-Eingabe oder unter ⚙️); am Küchen-Display
und auf fremden Geräten bleibt die PIN. Details: [docs/setup-strato.md](docs/setup-strato.md#so-funktioniert-die-anmeldung).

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
| PUT | `/calendar/{id}/reminder` | Eltern | eigene Push-Erinnerung `{minutes|null, start, all_day, title, location}` |
| GET | `/reminders/{id}` | Eltern | Erinnerung mit Mitnehmen/Bringen/Notiz (große Anzeige) |
| GET, POST, DELETE | `/copilot` | Eltern | Gespräch lesen, Frage stellen (`{text}`), neu beginnen |
| POST | `/copilot/files?name=…` | Eltern | Foto (JPEG) oder PDF für die nächste Frage hochladen (Rohdaten), dann `{text, files: [ID]}` |
| POST | `/copilot/step` | Eltern | nächster Schritt der Antwort (solange `waiting`) |
| POST | `/copilot/actions/{id}` | Eltern | Vorschlag speichern oder verwerfen (`{save}`) |
| PUT | `/device-settings` | Eltern | Grundansicht oder Design für ein Elternteil (`{profile_id, key, value}`), Geräte übernehmen es aus `/auth/me` |
| PUT | `/copilot/limit` | Eltern | Monatslimit in US-Cent (`{cents}`) |
| GET, POST | `/copilot/kind` | Kind | Gespräch lesen, Frage stellen (`{text}`); nur eigener Kalender und Wünsche |
| POST | `/copilot/kind/step`, `/copilot/kind/actions/{id}` | Kind | nächster Schritt, Wunsch abschicken oder verwerfen |
| GET, PUT | `/copilot/kinder` | Eltern | Copilot der Kinder: Schalter (`{on}`), Fragen der letzten 7 Tage |
| GET | `/briefing` | Eltern | Morgen-Briefing: Termine von heute mit Mitnehmen (große Anzeige) |
| GET/PUT | `/briefing/settings` | Eltern | eigenes Briefing `{enabled, time: "HH:MM"}` |
| POST | `/briefing/send` | Eltern | Briefing sofort aufs eigene Handy |
| GET | `/reminders/tick` | – | fällige Erinnerungen und Briefings senden (Küchen-Display jede Minute, optional Pi-Cron) |
| POST | `/auth/kitchen` | Gerät | Als Küchen-Display einrichten (`profile_id` + `pin` eines Elternteils) |
| DELETE | `/auth/kitchen` | Eltern (mit PIN) | Küchenmodus beenden |
| POST | `/auth/passkey/register-options`, `/auth/passkey/register` | Eltern (nicht Küche) | Fingerabdruck/Face ID auf diesem Handy einrichten |
| POST | `/auth/passkey/options`, `/auth/passkey/login` | Gerät (nicht Küche) | Mit Fingerabdruck/Face ID entsperren (`profile_id`, Antwort des Handys) |
| GET/DELETE | `/auth/passkeys`, `/auth/passkeys/{id}` | Eltern | Eingerichtete Geräte ansehen / entfernen |
| GET | `/profiles/{id}/photo` | Gerät | Profilfoto (nur angemeldete Geräte) |
| GET | `/calendar?from=JJJJ-MM-TT&days=7` | alle | Termine ab Datum (Wochenansicht); Küche: nur Familienkalender |
| POST | `/calendar/events` | Eltern | Termin anlegen (`title`, `date`, `time`, `end_time`, `profile_ids`, `location`, `tax` = Haken „Steuererklärung“); Mitteilung an den anderen Elternteil |
| PATCH | `/calendar/events/app-{id}` | Eltern | In der App angelegten Termin ändern (Felder wie beim Anlegen); Mitteilung an den anderen Elternteil |
| DELETE | `/calendar/events/app-{id}` | Eltern | In der App angelegten Termin löschen |
| PATCH | `/calendar/events/g-{id}` | Eltern | Termin im Google-Kalender ändern (nur dieses eine Vorkommen einer Serie) |
| DELETE | `/calendar/events/g-{id}` | Eltern | Termin im Google-Kalender löschen; `?serie=1` löscht die ganze Serie |
| GET | `/homeoffice?from=JJJJ-MM-TT&days=N` | alle | Homeoffice-Tage der Eltern (`day`, `profile_id`) |
| PUT | `/homeoffice` | Eltern, Küche | Homeoffice setzen/entfernen (`day`, `profile_id` eines Elternteils, `on`) |
| GET | `/birthdays` | Eltern | Alle Geburtstage (Name, Tag, Monat, Geburtsjahr oder leer) |
| POST | `/birthdays` | Eltern | Geburtstag anlegen (`name`, `day`, `month`, `year` optional); erscheint jedes Jahr im Kalender, für alle |
| PATCH/DELETE | `/birthdays/{id}` | Eltern | Geburtstag ändern oder löschen |
| GET | `/termin-postfach` | Eltern | Termin-Postfach (Outlook): eingerichtet?, Adresse, letzter Abruf |
| POST | `/termin-postfach/abrufen` | Eltern | Termin-Postfach sofort abrufen |
| GET | `/wishes?status=open` | Kind (eigene), Eltern, Küche | Wünsche |
| POST | `/alexa` | Amazon (signiert) | Alexa-Skill, nur mit `alexa_skill_id` in config.php |
| GET, DELETE | `/timers`, `/timers/{id}` | Eltern, Küche | Küchen-Timer (per Alexa gestellt) abfragen, beenden |
| GET | `/meals?from=JJJJ-MM-TT&days=7` | alle Profile, Küche | Essensplan (ohne `from`: Montag dieser Woche) |
| POST | `/meals` | Eltern, Küche | Essen eintragen (`day`, `slot` mittag/abend, `title`, `image`, `note`) |
| PATCH/DELETE | `/meals/{id}` | Eltern, Küche | Essen ändern bzw. löschen |
| GET | `/recipes/suggestions?from=JJJJ-MM-TT` | Eltern, Küche | Vorschläge für den Essensplan aus dem, was wir gern kochen |
| GET | `/kita?from=JJJJ-MM-TT&days=7` | Eltern, Küche | KiTa-Speiseplan je Kind und Tag, dazu PDFs, die noch gelesen werden müssen |
| POST | `/kita/check` | Eltern, Küche | sofort nach neuen Speiseplänen schauen |
| GET, POST | `/kita/files/{id}`, `/kita/files/{id}/plan` | Eltern, Küche | PDF abholen, gelesene Tage speichern |
| PUT | `/kita/children/{id}` | Eltern | Link zum Speiseplan eines Kindes |
| GET | `/recipes/kid-favorites` | alle Geräte | Lieblingsgerichte mit Foto für den Essenswunsch |
| POST | `/wishes` | Kind, Küche (mit `profile_id`) | Wunsch (`kind` shopping/event/meal/dream, `title`, `image`, `when`); Mitteilung an die Eltern |
| GET/PATCH | `/wishes/settings` | Eltern | `kitchen_pin`: Küchen-Display fragt vor Ja/Nein nach der PIN |
| PATCH | `/wishes/{id}` | Eltern, Küche (PIN je nach Einstellung) | `status` accepted/declined, bei Terminen `date`, `time` |
| GET | `/push/key` | Eltern | Öffentlicher Schlüssel für Push |
| POST | `/push/subscribe`, `/push/unsubscribe`, `/push/status`, `/push/test` | Eltern | Mitteilungen auf diesem Handy an/aus, Test |
| GET/POST | `/lists` | Eltern, Küche | Alle Listen / neue Liste (`name`, `icon`, `template`, `from_id` = Kopie z. B. einer Vorlage) |
| GET/PATCH/DELETE | `/lists/{id}` | Eltern, Küche | Liste mit Einträgen / umbenennen, Vorlage ja/nein / löschen |
| POST | `/lists/{id}/reset` | Eltern, Küche | Alle Haken zurücksetzen |
| POST | `/lists/{id}/items` | Eltern, Küche | Eintrag anlegen (`title`, `quantity`) |
| PATCH/DELETE | `/lists/{id}/items/{item}` | Eltern, Küche | abhaken, ändern (`done`, `title`, `quantity`) / löschen |
| DELETE | `/lists/{id}/items/done` | Eltern, Küche | Erledigte entfernen |
| GET/POST | `/shopping` | Eltern, Küche | Kurzform für die Einkaufsliste (z. B. für Alexa) |
| PATCH/DELETE | `/shopping/{id}` | Eltern, Küche | abhaken / löschen |
| DELETE | `/shopping/done` | Eltern, Küche | Erledigte entfernen |
| GET | `/budget?month=JJJJ-MM` | Eltern | Monatsübersicht je Kategorie |
| GET/POST | `/budget/expenses?month=JJJJ-MM&category_id=` | Eltern | Ausgaben lesen (optional nur eine Kategorie) / erfassen (Cent) |
| PATCH/DELETE | `/budget/expenses/{id}` | Eltern | Ausgabe ändern (Felder wie beim Erfassen) / löschen (Beleg bleibt im Archiv) |
| | | | Ausgaben haben zusätzlich `tax` (true = Steuererklärung; fehlt es, gilt `tax_default` der Kategorie aus `/budget`) |
| POST | `/budget/expenses/{id}/receipt` | Eltern | Beleg: Foto (JPEG/PNG/WebP, max. 8 MB) oder Rechnung als PDF (max. 20 MB) |
| GET | `/receipts?year=JJJJ&tax=1` | Eltern | Belege-Familiendashboard (`tax=1`: nur Ordner Steuererklärung) |
| GET/DELETE | `/receipts/{id}/image`, `/receipts/{id}` | Eltern | Beleg ansehen / löschen |
| GET | `/admin/receipts`, `/admin/receipts/{id}` | Backup-Schlüssel | Belege fürs Backup (Liste mit SHA-256, Datei) |
| POST | `/budget/categories` | Eltern | Kategorie anlegen |
| GET | `/budget/categories` | Eltern | Kategorien mit Limit und Anzahl Einträge |
| PATCH | `/budget/categories/{id}` | Eltern | Umbenennen, Limit ändern (`null` = kein Limit) |
| DELETE | `/budget/categories/{id}?move_to=ID` | Eltern | Löschen; vorhandene Einträge wechseln vorher |
| GET | `/admin/backup` | Backup-Schlüssel | Kopie der Datenbank (für den Pi) |

Fehler kommen als `{"error": "...", "code": "..."}`; `code` ist `login_required`,
`profile_required` oder `pin_required`, wenn die Oberfläche einen Anmeldeschritt zeigen soll.

## Fahrplan

- [x] Grundgerüst: Profile, Rollen, Kinder- und Eltern-Ansicht, Einkaufsliste, Budget, Demo-Kalender
- [x] Umzug auf Strato Hosting (PHP + SQLite)
- [x] Anmeldung: Familien-Passwort je Gerät, Eltern-PIN mit automatischer Sperre
- [x] Backup: nachts von Strato auf Hetzner Storage Share, monatliche SSD-Kopie am Laptop, Archiv nach Jahren
- [x] (frühere Lösung) Backup: Raspberry Pi holt nachts ab (Versionen: 30 Tage, 12 Monate, Belege 10 Jahre), verschlüsselte Kopie in Dropbox
- [x] Google-Kalender „Familie“ lesen und schreiben (Dienstkonto, beim Aufruf lesen und zwei Minuten
      zwischenspeichern; anlegen, ändern, löschen, auch Serien): [docs/google-kalender.md](docs/google-kalender.md)
- [ ] private Kalender der Eltern zusätzlich
- [x] Profilfotos (per Skript, privat in `data/fotos/`)
- [ ] Bilder-Regeln und Fotos in der Eltern-Ansicht pflegen
- [x] Eigene Listen (Packlisten) mit Vorlagen, Küchen-Ansicht für das Wanddisplay
- [x] Termine am Küchen-Display anlegen („＋ Termin“ oben oder „+“ am Tag, nach Eltern-PIN; geht in den Google-Kalender)
- [x] Küche: Kalender als Tag (Zeitleiste mit Stunden und Jetzt-Linie), Woche (Grundansicht, Zeitleiste 07–19 Uhr, jeder Tag einzeln scrollbar) oder Monat; nach 90 s ohne Berührung zurück zur Woche
- [x] Geburtstage: jedes Jahr, ganze Familie, mit 🎂 und Alter golden hervorgehoben (App, Küche, Kinder)
- [x] Homeoffice je Tag und Elternteil (Häkchen am Handy und an der Küche, grün markiert)
- [x] Pi 3 als Kiosk einrichten ([Anleitung](docs/kuechendisplay.md))
- [x] Kontoauszug (PDF) in die Ausgaben einlesen (docs/kontoauszug.md)
