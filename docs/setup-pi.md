# Einrichtung auf dem Raspberry Pi 2

Ziel: Die App läuft dauerhaft auf dem Pi, die Datenbank liegt auf der SSD,
und von außen ist sie nur über den Cloudflare Tunnel erreichbar (keine Portfreigabe am Router).

> **Wichtig:** Die App hat noch keine echte Anmeldung (siehe README, Fahrplan).
> Den Tunnel erst einrichten, wenn die Anmeldung mit Eltern-PIN fertig ist.
> Bis dahin nur im Heimnetz nutzen.

## 1. Betriebssystem

1. Mit dem [Raspberry Pi Imager](https://www.raspberrypi.com/software/) **Raspberry Pi OS Lite (32-bit)** auf die SD-Karte schreiben.
   Im Imager vorab einstellen: Hostname `familie`, Benutzer `pi`, SSH an, Zeitzone Europe/Berlin.
2. Pi per **LAN-Kabel** an den Router (der Pi 2 hat kein WLAN), Netzteil mit mindestens 2,5 A.
3. Per SSH verbinden: `ssh pi@familie.local`, dann `sudo apt update && sudo apt full-upgrade -y`.

## 2. SSD einbinden

```sh
lsblk                                  # SSD finden, z.B. /dev/sda1
sudo mkfs.ext4 -L ssd /dev/sda1        # ACHTUNG: löscht alles auf der SSD
sudo mkdir -p /mnt/ssd
echo 'LABEL=ssd /mnt/ssd ext4 defaults,noatime,nofail 0 2' | sudo tee -a /etc/fstab
sudo mount -a
sudo mkdir -p /mnt/ssd/familiendashboard && sudo chown pi:pi /mnt/ssd/familiendashboard
```

## 3. App installieren

```sh
sudo apt install -y git python3-venv
sudo git clone https://github.com/<dein-konto>/familiendashboard.git /opt/familiendashboard
sudo chown -R pi:pi /opt/familiendashboard
cd /opt/familiendashboard
python3 -m venv .venv
.venv/bin/pip install -r backend/requirements.txt
cp backend/seed.example.json backend/seed.json   # echte Namen und Emojis eintragen (vor dem ersten Start!)
```

## 4. Als Dienst starten

```sh
sudo cp deploy/familiendashboard.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now familiendashboard
curl http://127.0.0.1:8080/api/health          # {"status":"ok"}
```

Für Tests im Heimnetz in der Service-Datei vorübergehend `--host 0.0.0.0` setzen
und im Browser `http://familie.local:8080` öffnen.

## 5. Nächtliches Backup

```sh
crontab -e
# Zeile ergänzen:
30 3 * * * /opt/familiendashboard/deploy/backup.sh
```

Zusätzlich sollte ab und zu eine Kopie des Backup-Ordners an einen zweiten Ort
(z.B. einen USB-Stick oder den PC).

## 6. Cloudflare Tunnel (erst nach der Anmeldung)

Voraussetzung: eigene Domain, deren DNS bei Cloudflare verwaltet wird (siehe Konzept).
`cloudflared` gibt es auch für 32-bit-ARM. Anleitung:
[Cloudflare Tunnel auf dem Raspberry Pi](https://pimylifeup.com/raspberry-pi-cloudflare-tunnel/).
Der Tunnel zeigt dann z.B. `app.<deine-domain>.de` auf `http://127.0.0.1:8080`.

## 7. Updates einspielen

```sh
cd /opt/familiendashboard && git pull
.venv/bin/pip install -r backend/requirements.txt
sudo systemctl restart familiendashboard
```
