# Familienablage: Netzlaufwerk auf der SSD am Pi (statt Dropbox)

> Frühere Lösung. Seit 12/2026 übernimmt Hetzner Storage Share Backup und Dateiablage: [storage-share.md](storage-share.md).

Die SSD am Raspberry Pi 2 wird zum **Netzlaufwerk „Familienablage“** für eure eigenen Dateien,
getrennt vom Backup der App. Zu Hause erscheint es am Mac im Finder, am Handy in der Dateien-App.
Unterwegs kommt ihr über **Tailscale** daran, ohne dass am Router ein Port geöffnet wird.
Jede Nacht sichert der Pi die Ablage **mit Versionen** und **verschlüsselt außer Haus**.

```
Mac / Handys  ──Heimnetz oder Tailscale──>  Pi 2: Netzlaufwerk „Familienablage“
                                               │ jede Nacht
                                               ├─ Versionen auf der SSD (30 Tage + 12 Monate)
                                               └─ verschlüsselte Kopie außer Haus (Hetzner Storage Box)
```

Auf der SSD:

```
/mnt/ssd/
├── familienablage/                 Netzlaufwerk „Familienablage“ (lesen und schreiben)
│   ├── Eingang/                    Neues, Scans, Downloads: hier ablegen, später einsortieren
│   ├── Dokumente/                  Ausweise und Urkunden, Bank und Finanzen, Steuer, Versicherungen,
│   │                               Verträge, Wohnen, Auto, Gesundheit, Kinder, Arbeit
│   ├── Fotos und Videos/
│   └── Dropbox-Import/             alles aus der Dropbox, 1:1 übernommen
├── familienablage-versionen/       Freigabe „Familienablage-Versionen“ (nur lesen)
│   ├── 2027-03-18/ …               je ein vollständiger Stand
│   └── LETZTE-SICHERUNG.txt        OK oder FEHLER der letzten Nacht
└── familiendashboard-backups/      Freigabe „App-Backup“ (nur lesen), siehe docs/backup-pi.md
```

Die Ordner unter `Dokumente/` sind ein Vorschlag. Ihr könnt sie im Finder umbenennen und ergänzen.

**Geschwindigkeit:** Der Pi 2 hat 100-MBit-LAN und USB 2.0. Mehr als etwa 10 MB/s schafft er nicht.
Für Dokumente und Fotos reicht das gut. 100 GB zu kopieren dauert rund 3 Stunden.
Videos direkt vom Netzlaufwerk abzuspielen geht, große Videos zu bearbeiten eher nicht.

---

## 1. Netzlaufwerk einrichten (einmal, ca. 10 Minuten)

Voraussetzung: Der Pi ist nach [docs/backup-pi.md](backup-pi.md) Schritt 1 eingerichtet
(SSD als ext4 unter `/mnt/ssd`) und das Repository liegt in `/opt/familiendashboard`.

Am Mac im Terminal:

```sh
ssh pi@familie.local
cd /opt/familiendashboard && sudo git pull          # holt die neuen Skripte
sudo sh deploy/ablage/einrichten.sh patrick anika
```

Das Skript installiert Samba, legt die Ordner an und fragt für **patrick** und **anika** je ein
**Passwort fürs Netzlaufwerk** ab (zweimal eingeben). Es ist nur für das Netzlaufwerk, nicht für den Pi.
Ein Passwort später ändern: `sudo smbpasswd anika`.

**Am Mac verbinden:**

1. Finder → Seitenleiste **Netzwerk** → **familie** → **Mit Server verbinden als: Registrierter Benutzer**,
   Name `patrick`, Passwort von oben, „Im Schlüsselbund sichern“ anhaken.
   Erscheint „familie“ nicht: Finder → Menü **Gehe zu → Mit Server verbinden …** → `smb://familie.local`.
2. **Familienablage** auswählen. Den Ordner in die Finder-Seitenleiste unter **Favoriten** ziehen.
3. Automatisch verbinden: **Systemeinstellungen → Allgemein → Anmeldeobjekte** → „+“ →
   die Familienablage auswählen (bei älteren macOS: Benutzer & Gruppen → Anmeldeobjekte).

**iPhone:** App **Dateien** → **Durchsuchen** → oben rechts **⋯** → **Mit Server verbinden** →
`smb://familie.local` → Registrierter Benutzer, Name und Passwort. Danach steht „familie“ unter **Geteilt**.

**Android:** z.B. App **CX Dateimanager** (kostenlos) → Netzwerk → Neuer Ort → **SMB** →
Host `familie.local` (geht das nicht: die IP-Adresse des Pi aus der FRITZ!Box), Name und Passwort.

> Tipp: In der FRITZ!Box beim Pi „Diesem Netzwerkgerät immer die gleiche IPv4-Adresse zuweisen“ anhaken.
> Dann funktioniert auch die Adresse `smb://192.168.178.xx`, falls ein Gerät `familie.local` nicht findet.

---

## 2. Dateien finden

- **Durch die Ordnerstruktur:** Neues erst in `Eingang/`, beim Einsortieren in den passenden Ordner unter
  `Dokumente/`. Dateinamen nach dem Muster der App-Belege: `JJJJ-MM-TT_Was_Von-wem.pdf`,
  z.B. `2027-03-18_Kfz-Versicherung_HUK.pdf`. So sortiert der Finder nach Datum und die Suche findet Stichworte.
- **Suche im Finder:** In der Familienablage oben rechts die Lupe, Suchbegriff eingeben und oben
  **„Familienablage“** statt „Dieser Mac“ wählen. Gesucht wird nach **Dateinamen**. Den Inhalt von PDFs
  durchsucht der Finder auf dem Netzlaufwerk nicht (dafür bräuchte der Pi einen Suchdienst, der für den
  Pi 2 zu schwer ist). Gute Dateinamen sind deshalb wichtig. Die Suche dauert über das Netz einige Sekunden.
- **Am Handy** am besten durch die Ordner blättern. Für eine Suche nach Namen ist der Mac zuverlässiger.
- **Gelöscht oder überschrieben?** Freigabe **Familienablage-Versionen** öffnen (wie oben verbinden),
  Ordner mit dem Datum vor dem Missgeschick öffnen, Datei herausziehen. Siehe Abschnitt 6.

---

## 3. Von unterwegs: Tailscale (einmal, ca. 10 Minuten)

Tailscale verbindet Handy/Laptop und Pi verschlüsselt miteinander, egal wo ihr seid. Der Router bleibt zu,
der Pi bleibt aus dem Internet unsichtbar. Für eine Familie ist Tailscale kostenlos.

**Auf dem Pi:**

```sh
curl -fsSL https://tailscale.com/install.sh | sh     # erkennt Raspberry Pi OS 32-bit selbst
sudo tailscale up
```

Es erscheint ein Link `https://login.tailscale.com/a/…`. Ihn am Mac oder Handy öffnen und mit einem
Konto anmelden (z.B. Google oder Apple). Danach in der Tailscale-Verwaltung
([login.tailscale.com/admin/machines](https://login.tailscale.com/admin/machines)):

1. Beim Pi **⋯ → Disable key expiry** (sonst müsste sich der Pi alle 6 Monate neu anmelden).
2. Prüfen, dass er **familie** heißt (sonst **⋯ → Edit machine name**).
3. Unter **DNS** muss **MagicDNS** an sein (ist es bei neuen Konten).

**Auf den Handys:** App **Tailscale** aus dem App Store / Play Store, mit **demselben Konto** anmelden,
VPN erlauben. Am zweiten Handy geht dasselbe Konto (oder über *Users → Invite* ein eigenes).

**Unterwegs verbinden:** Tailscale-App an, dann in der Dateien-App einen zweiten Server hinzufügen:
`smb://familie` (ohne `.local`). Geht das nicht: `smb://100.x.y.z` mit der Adresse, die
`tailscale ip -4` auf dem Pi zeigt. Zu Hause funktioniert beides, mit und ohne Tailscale.

Über Tailscale ist der Pi auch per `ssh pi@familie` erreichbar, praktisch für Wartung von unterwegs.

---

## 4. Daten aus der Dropbox umziehen

Der Pi kopiert direkt aus der Dropbox, der Mac muss dafür nicht laufen. Den Dropbox-Zugang hat rclone
auf dem Pi schon vom App-Backup (`dropbox`, docs/backup-pi.md Schritt 4). Fehlt er, dort Schritt 4 bis
`rclone config` mit dem Namen `dropbox` machen.

```sh
ssh pi@familie.local
# einmal ab- und wieder anmelden, damit „pi“ in der Gruppe familie ist (passiert durch einrichten.sh)
exit
ssh pi@familie.local

rclone size dropbox: --exclude "/Familiendashboard-Backup/**"     # wie viel ist es?
nohup rclone copy dropbox: /mnt/ssd/familienablage/Dropbox-Import \
  --exclude "/Familiendashboard-Backup/**" --transfers 2 --checkers 4 \
  --log-file ~/dropbox-import.log --log-level INFO --stats 5m &
```

Das läuft im Hintergrund weiter, auch wenn das Terminal zu ist. Fortschritt: `tail ~/dropbox-import.log`.
`Familiendashboard-Backup` ist die verschlüsselte App-Kopie, die braucht ihr nicht im Import.
Wird die Verbindung unterbrochen, den Befehl einfach noch einmal starten; Vorhandenes wird übersprungen.

**Prüfen, ob alles da ist** (meldet jede Datei, die fehlt oder anders ist):

```sh
rclone check dropbox: /mnt/ssd/familienablage/Dropbox-Import --one-way --exclude "/Familiendashboard-Backup/**"
```

Danach die Rechte vereinheitlichen, damit beide Eltern alles bearbeiten können:

```sh
sudo chown -R root:familie /mnt/ssd/familienablage
sudo chmod -R u+rwX,g+rwX,o-rwx /mnt/ssd/familienablage
sudo find /mnt/ssd/familienablage -type d -exec chmod g+s {} +
```

Hinweise:
- **Dropbox-Paper-Dokumente** kann rclone nicht immer herunterladen. Wer Paper nutzt: vorher in Dropbox
  als Word oder Markdown exportieren. Im Log stehen übersprungene Dateien als `ERROR`.
- **Mit euch geteilte Ordner** anderer Leute kopiert rclone nur, wenn sie in eurer Dropbox hinzugefügt sind.
- Einsortieren aus `Dropbox-Import/` in die neue Struktur in Ruhe am Mac per Finder.

**Dropbox erst kündigen, wenn** `rclone check` keine Unterschiede meldet, die erste Kopie außer Haus
fertig ist (`LETZTE-SICHERUNG.txt` zeigt OK, Abschnitt 5) und das App-Backup nicht mehr nach Dropbox
geht (docs/backup-pi.md, „Kopie außer Haus ohne Dropbox“).

---

## 5. Sicherung: Versionen + verschlüsselte Kopie außer Haus

Ohne Sicherung lägen die Dateien nach dem Umzug nur auf einer SSD. Deshalb jede Nacht:

1. **Versionen auf der SSD:** ein vollständiger Stand je Nacht, unveränderte Dateien als Hardlink
   (kostet kaum Platz). Aufbewahrt: **letzte 30 Tage + je Monat ein Stand für 12 Monate**.
   Hilft bei versehentlich gelöschten oder überschriebenen Dateien und bei einem Erpressungstrojaner
   am Mac, denn die Versionen sind übers Netz nur lesbar.
2. **Kopie außer Haus, verschlüsselt:** hilft, wenn die SSD kaputtgeht, der Pi gestohlen wird oder es brennt.
   Geänderte und gelöschte Dateien bleiben dort **90 Tage** in `aenderungen/DATUM/` erhalten.
   Der Anbieter sieht weder Inhalte noch Dateinamen.
3. **Schutz vor Unfällen:** Fehlt plötzlich mehr als die Hälfte der Dateien, wird die Kopie außer Haus
   nicht angefasst (WARNUNG in `LETZTE-SICHERUNG.txt`). Ist die SSD nicht eingehängt, passiert gar nichts.

### Wohin außer Haus?

**Empfehlung: Hetzner Storage Box BX11** (1 TB, Rechenzentrum in Deutschland, rund 4 € im Monat,
Preis bei der Bestellung prüfen). Läuft vollautomatisch und kann auch das App-Backup statt Dropbox aufnehmen.
Für mehr als etwa 800 GB die nächstgrößere Box nehmen.

*Alternative ohne laufende Kosten:* zweite SSD, die ihr regelmäßig bei Verwandten gegen eine andere tauscht
(siehe unten „Tausch-SSD“). Die Kopie ist dann nur so aktuell wie der letzte Tausch.

### Storage Box einrichten

1. Bei [hetzner.com/storage/storage-box](https://www.hetzner.com/storage/storage-box) die BX11 bestellen.
   In der Verwaltung der Box ein Passwort setzen und **SSH-Unterstützung** einschalten.
   Notieren: Benutzer `uXXXXXX` und Server `uXXXXXX.your-storagebox.de`.
2. Auf dem Pi einen Schlüssel erzeugen und auf die Box legen (fragt einmal das Box-Passwort):

   ```sh
   ssh-keygen -t ed25519 -N "" -f ~/.ssh/storagebox
   cat ~/.ssh/storagebox.pub | ssh -p 23 uXXXXXX@uXXXXXX.your-storagebox.de install-ssh-key
   ```

3. rclone einrichten (als `pi`):

   ```sh
   rclone config
   # n → Name: storagebox → Typ: sftp
   #   host: uXXXXXX.your-storagebox.de, user: uXXXXXX, port: 23
   #   pass: leer lassen, key_file: /home/pi/.ssh/storagebox, Rest: Enter
   #
   # n → Name: aussenkopie → Typ: crypt
   #   remote: storagebox:backup
   #   filename_encryption: standard, directory_name_encryption: true
   #   Passwort: y, eigenes starkes Passwort; zweites Passwort: y, ebenfalls eigenes
   ```

   **Die beiden crypt-Passwörter und den Storage-Box-Zugang unbedingt aufschreiben** (Passwort-Manager
   und ausgedruckt im Ordner mit wichtigen Unterlagen). Ohne sie ist die Kopie außer Haus wertlos,
   wenn der Pi ausfällt.

   Test: `rclone mkdir aussenkopie:familienablage && rclone lsd aussenkopie:`

### Sicherung einschalten

```sh
sudo cp /opt/familiendashboard/deploy/ablage/familienablage-backup.conf.example /etc/familienablage-backup.conf
sudo nano /etc/familienablage-backup.conf      # FA_RCLONE_REMOTE=aussenkopie:familienablage
sudo chmod 600 /etc/familienablage-backup.conf
sudo /opt/familiendashboard/deploy/ablage/ablage-backup.sh     # erster Lauf, siehe unten
```

Jede Nacht um 1:30 Uhr:

```sh
echo '30 1 * * * root /opt/familiendashboard/deploy/ablage/ablage-backup.sh >> /var/log/familienablage-backup.log 2>&1' \
  | sudo tee /etc/cron.d/familienablage
```

**Der erste Lauf dauert lange**: Alles muss einmal hoch. Bei 40 MBit/s Upload sind 100 GB etwa
6 Stunden, der Pi 2 verschlüsselt dabei mit etwa 5–10 MB/s. Ihr könnt den ersten Lauf auch einfach
nachts per cron machen lassen; dauert er länger, macht die nächste Nacht weiter (zwei Läufe gleichzeitig
gibt es nicht). Soll das Internet tagsüber nicht stocken: `FA_RCLONE_BWLIMIT=2M` setzen.

**Kontrolle:** Im Finder in **Familienablage-Versionen** die Datei `LETZTE-SICHERUNG.txt` öffnen
(OK oder FEHLER). Ausführlich: `tail -50 /var/log/familienablage-backup.log` auf dem Pi.

### Tausch-SSD statt Storage Box

Zweite SSD mit ext4 formatieren (Label `tausch`), in `/etc/fstab` als
`LABEL=tausch /mnt/tausch ext4 defaults,noatime,nofail 0 2` eintragen. In `rclone config` nur ein
crypt-Ziel `aussenkopie` mit `remote: /mnt/tausch/backup` anlegen. In der Einstellungsdatei
`FA_RCLONE_REMOTE=aussenkopie:familienablage` und `FA_PRUEFE_PFAD=/mnt/tausch`. Steckt die SSD nicht,
wird die Kopie außer Haus übersprungen (steht in `LETZTE-SICHERUNG.txt`). Zum Tauschen: `sudo umount /mnt/tausch`,
abziehen, die andere anstecken, `sudo mount -a`.

---

## 6. Zurückholen

**Einzelne Datei oder Ordner (Pi läuft):** Finder → **Familienablage-Versionen** → Ordner mit dem Datum
vor dem Missgeschick → Datei in die Familienablage ziehen. Ältere Stände: je Monat der erste.

Nicht sicher, wo eine gelöschte Datei lag? Auf dem Pi:

```sh
sudo /opt/familiendashboard/deploy/ablage/ablage-backup.sh --suche Mietvertrag
sudo /opt/familiendashboard/deploy/ablage/ablage-backup.sh --liste
```

**Aus der Kopie außer Haus (nur letzte 90 Tage Änderungen):**

```sh
rclone ls aussenkopie:familienablage/aktuell | grep Mietvertrag
rclone copy "aussenkopie:familienablage/aktuell/Dokumente/Wohnen" ./zurueck
rclone copy "aussenkopie:familienablage/aenderungen/2027-03-18" ./zurueck-alt   # Stand vor Änderung/Löschung
```

**Pi oder SSD kaputt:** Auf dem Mac [rclone installieren](https://rclone.org/install/), mit `rclone config`
dieselben zwei Ziele anlegen wie oben (Storage-Box-Passwort statt Schlüssel, **dieselben zwei crypt-Passwörter**),
dann `rclone copy aussenkopie:familienablage/aktuell ./Familienablage --progress`.
Danach neuen Pi/neue SSD einrichten (Abschnitt 1) und die Dateien per Finder zurück auf das Netzlaufwerk ziehen.
