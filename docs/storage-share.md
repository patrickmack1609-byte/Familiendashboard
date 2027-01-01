# Storage Share: App-Backup, eigene Dateien, Archiv und SSD-Kopie

Hetzner Storage Share (eine fertig betriebene Nextcloud) ersetzt Homeserver und Dropbox.

```
Strato (App) ── jede Nacht ──> Storage Share <── eigene Dateien ── Handys, Laptop
                                    │
                                    └── einmal im Monat, Skript am Laptop ──> SSD, danach abstecken
```

- **App-Backup:** Die App schickt nachts ab 3 Uhr selbst Datenbank, Belege, Verdienstnachweise und Excel-Abschlüsse nach
  `Familiendashboard/`. Den Anstoß gibt das Küchen-Display mit seinem minütlichen Aufruf. Ist es aus, macht die App es ab
  6 Uhr nebenbei, wenn jemand den Kalender öffnet. Jede Datei wird zurückgelesen und verglichen.
- **Nur ablegen:** Der Zugang der App darf in diesem Ordner lesen und neue Dateien anlegen, aber nichts überschreiben oder
  löschen, und er sieht keine anderen Ordner. Ein Angriff auf Strato kommt so nicht an alte Backups und eigene Dokumente.
- **Warnung:** Kommt 2 Tage lang kein vollständiges Backup zustande, bekommen die Eltern eine Mitteilung (höchstens eine am Tag).
- **SSD:** Hetzner hebt eigene Sicherungen [nur 7 Tage](https://docs.hetzner.com/storage/storage-share/faq/backup-snapshot/) auf
  und stellt nur alles auf einmal wieder her. Die SSD hilft, wenn ein Fehler später auffällt oder das Konto weg ist.

```
Familiendashboard/
├── Datenbank/2026/2026-12-28_familiendashboard.db     ein Stand je Nacht
├── Belege/2026/ …
├── Verdienstnachweise/Name/2026/ …
├── Budgetplanung/2026/ …
├── Steuererklärung/2026/                              alles für die Steuer eines Jahres
│   ├── Belege/ …                                      mit Haken „Steuererklärung“
│   ├── 2026_Lohnsteuerbescheinigung_Name.pdf
│   └── 2026_Jahresabschluss_Budgetplanung_Stand_2027-02-11.xlsx   darin die Blätter „Steuererklärung“ und „Termine Steuer“
└── SSD-Kopie/letzte.txt                               schreibt das Laptop-Skript
```

Den Ordner `Steuererklärung` legt die App selbst an. Der Jahresabschluss kommt in der Nacht dazu, nachdem ihr ihn in der App
bestätigt habt (Budgetplanung → Jahr). Schreibt ihr ihn später neu, liegt der neue Stand zusätzlich dort; es gilt der mit dem
jüngsten Datum im Namen.

Wird ein Beleg in der App gelöscht, umsortiert oder geändert, bleibt die alte Datei hier liegen. Wer sie loswerden will,
löscht sie von Hand auf dem Storage Share. Dasselbe gilt für alte Stände der Datenbank.

## 1. Storage Share einrichten (einmal)

1. [NX11 (1 TB) bestellen](https://www.hetzner.com/de/storage/storage-share), Adresse (`https://nx….your-storageshare.de`) und
   Zugang aus der E-Mail notieren, anmelden.
2. Oben rechts auf das Profilbild → **Benutzer** (oder „Konten“): einen Benutzer für dich anlegen, weitere für die Familie, und
   einen Benutzer **`app-backup`** mit langem Zufallspasswort. Den mitgelieferten Verwalter nur noch zum Verwalten nehmen.
3. Als Verwalter und mit dem eigenen Benutzer: **Einstellungen → Sicherheit → Zwei-Faktor-Authentifizierung** einschalten.
   Fehlt der Punkt, unter **Apps** „Two-Factor TOTP Provider“ einschalten. Wiederherstellungscodes ausdrucken.
4. Mit dem **eigenen** Benutzer: **Einstellungen → Sicherheit → Geräte & Sitzungen** → Name „Laptop SSD-Kopie“ →
   **Neues App-Passwort erstellen**. Das Passwort braucht Schritt 2.

## 2. Laptop: Ordner anlegen und SSD vorbereiten (einmal)

1. Im Terminal `winget install Rclone.Rclone` eingeben, danach das Terminal schließen.
2. Den Ordner `storage-share` (aus `deploy/storage-share/`) z. B. nach *Dokumente* legen. Daneben muss **`ordner.txt`** liegen:
   die Ordnerliste mit den Archivregeln (Muster: `ordner.example.txt`; die echte Liste gehört nicht ins Git).
3. SSD anstecken, **`1-Einrichten.cmd`** doppelklicken, Adresse, Benutzer und App-Passwort eingeben, Buchstaben der SSD wählen.
   Auf der SSD entsteht der Ordner `Storage-Share-Kopie`; vorhandene Dateien bleiben unberührt.

Ordner später ergänzen: Zeile in `ordner.txt` eintragen, `1-Einrichten.cmd` noch einmal starten. Umbenennen geht im Browser,
danach auch die Zeile in `ordner.txt` anpassen. Das App-Passwort liegt danach in der rclone-Einstellung des Windows-Benutzers.

## 3. App-Backup einschalten (einmal)

1. Mit dem eigenen Benutzer den Ordner **`Familiendashboard`** teilen: Teilen-Symbol → `app-backup` → eigene Berechtigungen:
   **Lesen** und **Erstellen** an, **Bearbeiten**, **Löschen** und **Teilen** aus.
2. Als `app-backup` anmelden → **Einstellungen → Sicherheit** → App-Passwort „Familiendashboard“ erstellen.
   Prüfen, dass der Ordner `Familiendashboard` dort zu sehen ist.
3. Auf Strato in `config.php` eintragen:

   ```php
   'storage_share' => [
       'adresse' => 'https://nx12345.your-storageshare.de',
       'benutzer' => 'app-backup',
       'app_passwort' => '…',
       'ordner' => 'Familiendashboard',
   ],
   ```
4. Per SSH prüfen und gleich das erste Backup machen:

   ```sh
   cd familiendashboard && php8.4 backend/bin/storage-share.php --jetzt
   ```

   Es muss „Verbindung OK“ und „Backup fertig“ erscheinen. Ohne `--jetzt` zeigt der Befehl nur Verbindung und letzten Stand.

`config.php`, `data/google-dienstkonto.json` und `data/vapid.json` enthalten Zugangsdaten und werden **nicht** mitgesichert.
`config.php` im Passwort-Manager aufheben; die beiden anderen lassen sich neu erzeugen.

## 4. Einmal im Monat: SSD-Kopie

**`SSD-Assistent.cmd`** doppelklicken. Das Fenster führt durch alle Schritte: SSD anstecken, kopieren, prüfen, Archiv,
auswerfen, **abstecken**. Die Datei muss im selben Ordner wie `storage-share.ps1` liegen. Abbrechen ist jederzeit möglich,
beim nächsten Mal geht es dort weiter.

Ohne Fenster geht es weiterhin mit `2-SSD-Kopie.cmd` (SSD vorher anstecken, danach selbst auswerfen). Beide machen dasselbe:

1. Kopiert alles nach `Storage-Share-Kopie\Aktuell`. Was seit dem letzten Mal geändert oder gelöscht wurde, liegt danach unter
   `Geändert und gelöscht\DATUM`. Das Skript löscht dort nie etwas; wird die SSD voll, alte Daten-Ordner von Hand löschen.
2. Prüft die Kopie: alle Dateien nach Name und Größe, die Dateien der App Byte für Byte. Danach meldet es der App den Zeitpunkt.
3. Räumt alte Jahresordner ins Archiv (nächster Abschnitt), erst nach der fehlerfreien Kopie.

## 5. Archivregeln

In `ordner.txt` steht hinter `|`, nach wie vielen **vollen Kalenderjahren** die Jahresordner darunter ins Archiv wandern:
`Dokumente/Banken | 2` verschiebt `Dokumente/Banken/DSL/2026` ab dem 01.01.2029 nach `Archiv/Dokumente/Banken/DSL/2026`.

- Verschoben werden nur Ordner, die genau aus einer Jahreszahl bestehen (`2026`), egal wie viele Ordner dazwischen liegen.
  Dateien außerhalb von Jahresordnern bleiben liegen.
- Die Regel gilt auch für neue Unterordner, z. B. eine neue Bank. Hat ein Unterordner eine eigene Zahl, gilt die.
- Gibt es im Archiv schon eine gleichnamige Datei, wird nichts überschrieben; die Datei bleibt, wo sie ist, und das Skript nennt sie.
- Das macht der Laptop und nicht die App, damit Strato nie Zugriff auf eure privaten Dokumente braucht.

## 6. App-Dateien nach 2 Jahren

Belege, Verdienstnachweise und Excel-Abschlüsse bleiben 2 Jahre auf Strato und lassen sich so lange in der App öffnen. Es zählt
das Datum des Dokuments. Danach löscht die App sie dort, aber erst, wenn die Kopie auf dem Storage Share erneut geprüft ist
**und** nach dem Hochladen eine SSD-Kopie gelaufen ist. Ohne SSD-Kopie bleibt alles auf Strato. Beträge und Auswertungen bleiben immer
in der App; statt des Links steht dort „☁️ Storage Share“, die Datei liegt dort unter demselben Namen.

## 7. Zurückholen

- **Einzelne Datei:** im Browser unter **Gelöschte Dateien** oder bei der Datei unter **Versionen** (mindestens 30 Tage, solange Platz
  ist), sonst auf der SSD in `Geändert und gelöscht`.
- **App-Datenbank:** Datei vom gewünschten Tag aus `Familiendashboard/Datenbank/` holen, per SFTP auf Strato als
  `familiendashboard/data/familiendashboard.db` ablegen, vorher `familiendashboard.db-wal` und `-shm` dort löschen.
- **Belege und Nachweise:** Inhalt von `Belege/` nach `data/belege/`, `Verdienstnachweise/` nach `data/verdienstnachweise/`,
  `Budgetplanung/` nach `data/budgetplanung/`. Aus `Steuererklärung/JAHR/`: `Belege/` nach
  `data/belege/Steuererklärung/JAHR/`, Lohnsteuerbescheinigungen nach `data/verdienstnachweise/NAME/JAHR/`.

## 8. Dropbox kündigen

Erst wenn alles übertragen ist, die Anzahl der Dateien stimmt und einmal die SSD-Kopie ohne Fehler durchgelaufen ist.
