# Backup: Raspberry Pi als Hauptbackup, Dropbox als zweite Kopie

> Frühere Lösung. Seit 12/2026 übernimmt Hetzner Storage Share Backup und Dateiablage: [storage-share.md](storage-share.md).

Eigene Dateien (Netzlaufwerk statt Dropbox) und deren Sicherung: [familienablage.md](familienablage.md).

```
Strato (App)  <── holt nachts ab ──  Raspberry Pi 2 + SSD  ── verschlüsselt ──>  Dropbox
```

- Der Pi **holt** sich die Daten selbst. Er braucht keine Portfreigabe und ist aus dem Internet nicht erreichbar.
- Er holt sie über die App (`/api/admin/backup`) statt per SFTP. Die App erstellt dabei eine
  in sich stimmige Kopie der Datenbank, auch wenn gerade jemand etwas einträgt.
  Außerdem liegt auf dem Pi so nur ein Backup-Schlüssel, nicht das Strato-Passwort.
  Der Schlüssel erlaubt nur das Abholen des Backups und das Auslagern von Dateien, die älter als 2 Jahre sind.
- Jede Nacht entsteht auf der SSD eine **Version**: ein vollständiger Stand mit Datenbank und
  Belege-Familiendashboard in `versionen/JJJJ-MM-TT/`. `aktuell` zeigt immer auf den neuesten Stand.
- Aufbewahrt werden die **letzten 30 Tagesstände** und **je Monat der erste Stand für 12 Monate**.
  Wird auf Strato etwas gelöscht, kaputt gemacht oder verschlüsselt, landet das zwar im nächsten
  Stand, die älteren Stände davor bleiben aber unverändert.
- Unveränderte Dateien werden nicht neu gespeichert, sondern als Hardlink auf den Vortag angelegt.
  Ein weiterer Stand kostet nur den Platz der Änderungen (die Datenbank, meist unter 1 MB, und neue Belege).
- **Belege gehen nie vor Ablauf ihrer 10 Jahre verloren**, auch wenn die Versionen älter als 12 Monate
  gelöscht werden: Verschwindet ein Beleg vorzeitig vom Server oder ändert sich sein Inhalt, behält
  das Backup die alte Datei in `Belege-Familiendashboard/Vom-Server-entfernt/`, und zwar in jedem
  neuen Stand bis zum Ende der Frist. Im Protokoll steht dann eine WARNUNG mit dem Dateinamen.
- Datenbank, Belege, Verdienstnachweise und Excel-Abschlüsse gehen zusätzlich **verschlüsselt** nach Dropbox (Datenbank 60 Tage aufbewahrt).
  Der Schlüssel dafür liegt nur auf dem Pi. Dropbox sieht weder Inhalt noch Dateinamen.

```
/mnt/ssd/familiendashboard-backups/
├── aktuell -> versionen/2027-03-19
└── versionen/
    ├── 2027-01-01/                     Monatsstand
    ├── 2027-02-01/                     Monatsstand
    ├── 2027-02-18/ … 2027-03-19/       Tagesstände
    │   ├── familiendashboard.db
    │   └── Belege-Familiendashboard/
    │       ├── 2027/ …
    │       ├── Steuererklärung/2027/ …
    │       └── Vom-Server-entfernt/    nur wenn auf Strato etwas vorzeitig fehlt
    │   └── Verdienstnachweise/
    │       └── Name/2027/2027-02_Verdienstnachweis_Name.pdf …
    │   └── Budgetplanung/
    │       └── 2027/2027-02_Budgetplanung.xlsx, 2027_Jahresabschluss_Budgetplanung.xlsx …
```

Vor dem Backup ruft der Pi jede Nacht auch das **Lohn-Postfach** der App ab (Verdienstnachweise per Mail, siehe
[verdienstnachweise.md](verdienstnachweise.md)), weil Strato Hosting Basic keine Cronjobs hat. Danach lässt er fehlende Monats- und Jahresabschlüsse der Budgetplanung anlegen (Excel, siehe
[budgetplanung.md](budgetplanung.md)) und sichert sie mit. Klappt das nicht,
steht ein Hinweis im Protokoll, das Backup läuft trotzdem.

## Nach 2 Jahren nur noch auf dem Homeserver

Belege, Verdienstnachweise und Excel-Abschlüsse bleiben **2 Jahre auf Strato** und lassen sich so lange in der App
öffnen. Danach löscht die App sie dort, und sie liegen nur noch hier auf der SSD (und verschlüsselt in der Kopie außer
Haus). Beträge, Daten und Listen bleiben in der Datenbank auf Strato, die Auswertungen ändern sich also nicht.

- Es zählt das Datum des Dokuments: Kaufdatum, Ende des Abrechnungsmonats, Ende des abgeschlossenen Monats oder Jahres.
  Ein Beleg vom 09.12.2026 wird ab dem 10.12.2028 ausgelagert. Wer einen älteren Beleg hochlädt, findet ihn schon nach
  der nächsten Nacht nur noch auf dem Homeserver.
- Gelöscht wird auf Strato erst, wenn der neue Stand fertig ist, die Kopie auf der SSD die richtige Prüfsumme hat
  **und** die Kopie außer Haus ohne Fehler durchgelaufen ist. Ist keine Kopie außer Haus eingerichtet
  (`FD_RCLONE_REMOTE` leer), bleibt alles auf Strato; im Protokoll steht ein Hinweis.
- Noch nicht geprüfte Verdienstnachweise („bitte prüfen“) bleiben auf Strato.
- Jeder neue Stand enthält die ausgelagerten Dateien weiter. Das Aufräumen nach 30 Tagen und 12 Monaten löscht nur alte
  Stände, nie die letzte Kopie. Für Belege gilt weiter die Frist von 10 Jahren.
- In der App steht dann „🏠 Homeserver“ statt des Links. Zu finden sind die Dateien unter demselben Namen in
  `aktuell/Belege-Familiendashboard/`, `aktuell/Verdienstnachweise/` und `aktuell/Budgetplanung/`, im Heimnetz und über
  Tailscale auch in der Freigabe **App-Backup** ([familienablage.md](familienablage.md)).

Steht im Protokoll „WARNUNG: ausgelagerte Datei in keinem Stand gefunden“, wurde auf der SSD etwas gelöscht. Bis das
behoben ist, löscht das Backup keine alten Stände und nichts in der Kopie außer Haus. Die Datei von dort zurückholen und
unter dem genannten Pfad in `aktuell/` ablegen, zum Beispiel:
`rclone copyto "aussenkopie:familiendashboard/Belege-Familiendashboard/2026/NAME.pdf" "/mnt/ssd/familiendashboard-backups/aktuell/Belege-Familiendashboard/2026/NAME.pdf"`

## 1. Pi vorbereiten

Raspberry Pi OS Lite (32-bit) mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/) aufspielen
(Hostname `familie`, Benutzer `pi`, SSH an, Zeitzone Europe/Berlin), per LAN-Kabel anschließen, dann:

```sh
ssh pi@familie.local
sudo apt update && sudo apt full-upgrade -y
sudo apt install -y curl python3 rclone git
```

SSD einbinden (**löscht alles auf der SSD**). Die SSD muss `ext4` sein: Das vorformatierte exFAT
kann keine Hardlinks, dann bräuchte jede Version den vollen Platz.

```sh
lsblk                                  # SSD finden, z.B. /dev/sda1
sudo mkfs.ext4 -L ssd /dev/sda1
sudo mkdir -p /mnt/ssd
echo 'LABEL=ssd /mnt/ssd ext4 defaults,noatime,nofail 0 2' | sudo tee -a /etc/fstab
sudo mount -a
sudo mkdir -p /mnt/ssd/familiendashboard-backups && sudo chown pi:pi /mnt/ssd/familiendashboard-backups
```

## 2. Backup-Schlüssel

Auf Strato per SSH (oder auf dem eigenen Rechner mit PHP):

```sh
php backend/bin/backup-schluessel.php
```

Den **Hash** in `config.php` auf Strato eintragen (`backup_token_hash`),
den **Schlüssel** gleich in die Einstellungsdatei auf dem Pi.

## 3. Skript und Einstellungen auf dem Pi

```sh
sudo git clone https://github.com/<dein-konto>/familiendashboard.git /opt/familiendashboard
sudo cp /opt/familiendashboard/deploy/familiendashboard-backup.conf.example /etc/familiendashboard-backup.conf
sudo nano /etc/familiendashboard-backup.conf       # Domain und Schlüssel eintragen
sudo chown pi:pi /etc/familiendashboard-backup.conf && chmod 600 /etc/familiendashboard-backup.conf
```

Das Repository ist privat. Für `git clone` braucht der Pi deshalb einen
[Zugriffsschlüssel](https://docs.github.com/de/authentication/connecting-to-github-with-ssh/managing-deploy-keys#deploy-keys);
alternativ nur `deploy/pi-backup.sh` und `deploy/pi-backup.py` per `scp` auf den Pi kopieren
(beide in denselben Ordner).

Erster Test ohne Dropbox (`FD_RCLONE_REMOTE=` leer lassen):

```sh
/opt/familiendashboard/deploy/pi-backup.sh
/opt/familiendashboard/deploy/pi-backup.sh --liste
```

Wer das Backup schon vor den Versionen eingerichtet hatte: Der erste Lauf übernimmt das alte Verzeichnis
`Belege-Familiendashboard` in die erste Version. Alte Dateien `familiendashboard-JJJJ-MM-TT.db` bleiben liegen
und werden nach 90 Tagen gelöscht.

## 4. Verschlüsselte Kopie in Dropbox (rclone)

Dropbox verlangt eine Anmeldung im Browser. Der Pi hat keinen, deshalb einmal auf dem
eigenen Rechner [rclone installieren](https://rclone.org/install/) und dort ausführen:

```sh
rclone authorize "dropbox"
```

Im Browser bei Dropbox anmelden und zustimmen. Die ausgegebene Zeile (`{"access_token": ...}`) kopieren.
Dann auf dem Pi:

```sh
rclone config
# n (neues Ziel) → Name: dropbox → Typ: dropbox → client_id/secret leer lassen
# "Use web browser to automatically authenticate?" → n → Zeile von oben einfügen
#
# n (neues Ziel) → Name: dropbox-crypt → Typ: crypt
# remote: dropbox:Familiendashboard-Backup
# filename_encryption: standard, directory_name_encryption: true
# Passwort: y, eigenes starkes Passwort eingeben (zweites Passwort ebenfalls)
```

**Die beiden crypt-Passwörter unbedingt zusätzlich aufschreiben** (z.B. im Passwort-Manager).
Ohne sie lassen sich die Dropbox-Kopien nicht mehr öffnen, wenn der Pi ausfällt.

Test:

```sh
/opt/familiendashboard/deploy/pi-backup.sh
rclone ls dropbox-crypt:familiendashboard      # zeigt die Datei im Klartext
rclone ls dropbox:Familiendashboard-Backup     # so sieht Dropbox sie: verschlüsselt
```

### Kopie außer Haus ohne Dropbox

Wer die Dropbox kündigt (siehe [familienablage.md](familienablage.md)), legt die verschlüsselte Kopie
stattdessen auf die Storage Box. Das crypt-Ziel `aussenkopie` gibt es dann schon (familienablage.md, Abschnitt 5).
In `/etc/familiendashboard-backup.conf`:

```sh
FD_RCLONE_REMOTE=aussenkopie:familiendashboard
```

Nach dem nächsten Lauf prüfen: `rclone ls aussenkopie:familiendashboard`. Erst dann die alte Kopie in Dropbox
(`Familiendashboard-Backup`) löschen und die Dropbox kündigen.

## 5. Jede Nacht automatisch

```sh
crontab -e
# Zeile ergänzen (3:30 Uhr, Ausgabe ins Protokoll):
30 3 * * * /opt/familiendashboard/deploy/pi-backup.sh >> /mnt/ssd/familiendashboard-backups/backup.log 2>&1
```

**Optional: Termin-Erinnerungen pünktlich, auch wenn das Küchen-Display aus ist.** Strato Basic hat keinen
Zeitplaner; die App verschickt fällige Erinnerungen, sobald jemand sie benutzt, und das Küchen-Display fragt
jede Minute nach. Der Pi kann das zusätzlich übernehmen (`DOMAIN` durch die eigene Domain ersetzen):

```sh
* * * * * curl -fsS -m 20 https://DOMAIN/api/reminders/tick > /dev/null 2>&1
```

## Version zurückholen

Der Pi kommt nicht an Strato heran (Absicht: auf ihm liegt kein Strato-Passwort). Zurückholen heißt deshalb:
Datei vom Pi auf den eigenen Rechner holen und von dort per SFTP auf Strato legen.

**Welche Versionen gibt es?**

```sh
/opt/familiendashboard/deploy/pi-backup.sh --liste
#   2027-03-18   Datenbank 140 KB   312 Belege
#   2027-03-19   Datenbank 140 KB   311 Belege, 1 geschützt
```

Ein Sprung bei den Belegen oder „geschützt“ zeigt, wann auf Strato etwas verschwunden ist. Die Zeile
mit WARNUNG im Protokoll (`backup.log`) nennt die Datei.

**Einzelnen Beleg zurückholen** (z.B. versehentlich gelöscht):

```sh
/opt/familiendashboard/deploy/pi-backup.sh --suche 2026-12-09_Lebensmittel
# zeigt, in welchen Versionen die Datei liegt, und den vollständigen Pfad
```

Auf dem eigenen Rechner: `scp "pi@familie.local:<Pfad von oben>" .` und die Datei aufbewahren.
In der App ist der Beleg damit nicht wieder verknüpft; dafür die ganze Datenbank (unten) samt Belegen zurückholen.

**Ganzen Stand zurückholen** (Datenbank und Belege, z.B. nach einem Fehler oder Angriff):

1. Version wählen, etwa den letzten Stand vor dem Problem: `2027-03-18`.
2. Auf dem eigenen Rechner abholen:
   `scp -r pi@familie.local:/mnt/ssd/familiendashboard-backups/versionen/2027-03-18 .`
   (Ohne Pi: `rclone copy dropbox-crypt:familiendashboard/familiendashboard-2027-03-18.db .` und
   `rclone copy dropbox-crypt:familiendashboard/Belege-Familiendashboard ./Belege-Familiendashboard`;
   die Belege in Dropbox sind immer der neueste Stand.)
3. Per SFTP auf Strato `familiendashboard/data/familiendashboard.db` durch `familiendashboard.db` aus der
   Version ersetzen (gleicher Name). Falls dort `familiendashboard.db-wal` und `-shm` liegen, diese löschen.
4. Den Ordner `familiendashboard/data/belege/` durch den Inhalt von `Belege-Familiendashboard/` ersetzen
   (ohne `Vom-Server-entfernt/` und ohne `.liste.json`). Dateien aus `Vom-Server-entfernt/` gehören zu
   Belegen, die die Datenbank dieser Version nicht mehr kennt; sie bleiben auf dem Pi aufbewahrt.
5. App neu laden. Angemeldete Geräte bleiben angemeldet, sofern die Sitzung im Backup schon existierte.

Die Versionen auf dem Pi bleiben dabei unverändert; der nächste nächtliche Lauf legt einfach einen neuen Stand an.
