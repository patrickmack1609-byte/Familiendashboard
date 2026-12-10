# Backup: Raspberry Pi als Hauptbackup, Dropbox als zweite Kopie

```
Strato (App)  <── holt nachts ab ──  Raspberry Pi 2 + SSD  ── verschlüsselt ──>  Dropbox
```

- Der Pi **holt** sich die Daten selbst. Er braucht keine Portfreigabe und ist aus dem Internet nicht erreichbar.
- Er holt sie über die App (`/api/admin/backup`) statt per SFTP. Die App erstellt dabei eine
  in sich stimmige Kopie der Datenbank, auch wenn gerade jemand etwas einträgt.
  Außerdem liegt auf dem Pi so nur ein Backup-Schlüssel, nicht das Strato-Passwort.
  Der Schlüssel erlaubt nur das Abholen des Backups, sonst nichts.
- Jede Nacht entsteht eine Datei `familiendashboard-JJJJ-MM-TT.db` auf der SSD (90 Tage aufbewahrt).
- Dieselbe Datei geht **verschlüsselt** nach Dropbox (60 Tage aufbewahrt).
  Der Schlüssel dafür liegt nur auf dem Pi. Dropbox sieht weder Inhalt noch Dateinamen.

## 1. Pi vorbereiten

Raspberry Pi OS Lite (32-bit) mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/) aufspielen
(Hostname `familie`, Benutzer `pi`, SSH an, Zeitzone Europe/Berlin), per LAN-Kabel anschließen, dann:

```sh
ssh pi@familie.local
sudo apt update && sudo apt full-upgrade -y
sudo apt install -y curl python3 rclone git
```

SSD einbinden (**löscht alles auf der SSD**):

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
alternativ nur `deploy/pi-backup.sh` per `scp` auf den Pi kopieren.

Erster Test ohne Dropbox (`FD_RCLONE_REMOTE=` leer lassen):

```sh
/opt/familiendashboard/deploy/pi-backup.sh
ls -l /mnt/ssd/familiendashboard-backups
```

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

## 5. Jede Nacht automatisch

```sh
crontab -e
# Zeile ergänzen (3:30 Uhr, Ausgabe ins Protokoll):
30 3 * * * /opt/familiendashboard/deploy/pi-backup.sh >> /mnt/ssd/familiendashboard-backups/backup.log 2>&1
```

## Wiederherstellen

1. Passende Datei wählen: von der SSD oder aus Dropbox mit
   `rclone copy dropbox-crypt:familiendashboard/familiendashboard-JJJJ-MM-TT.db .`
2. Per SFTP auf Strato `familiendashboard/data/familiendashboard.db` durch die Datei ersetzen
   (gleicher Name). Falls dort `familiendashboard.db-wal` und `-shm` liegen, diese löschen.
3. App neu laden. Angemeldete Geräte bleiben angemeldet, sofern die Sitzung im Backup schon existierte.
