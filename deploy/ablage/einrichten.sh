#!/bin/sh
# Richtet auf dem Pi das Netzlaufwerk „Familienablage“ ein (Samba), samt Ordnerstruktur.
# Aufruf auf dem Pi:  sudo sh einrichten.sh patrick anika
# Für jeden Namen wird ein Zugang angelegt; das Passwort fragt das Skript ab.
# Kann gefahrlos mehrmals laufen (z.B. um später ein Passwort zu ändern). Anleitung: docs/familienablage.md
set -eu

HIER="$(cd "$(dirname "$0")" && pwd)"
SSD=/mnt/ssd
ABLAGE=$SSD/familienablage
VERSIONEN=$SSD/familienablage-versionen

[ "$(id -u)" = 0 ] || { echo "Bitte mit sudo starten: sudo sh $0 patrick anika"; exit 1; }
[ $# -ge 1 ] || { echo "Aufruf: sudo sh $0 NAME [NAME ...]   (z.B. patrick anika)"; exit 1; }
mountpoint -q $SSD || { echo "Die SSD ist nicht unter $SSD eingehängt (siehe docs/backup-pi.md, Schritt 1)."; exit 1; }

echo "== Programme installieren"
apt-get update -q
DEBIAN_FRONTEND=noninteractive apt-get install -y -q samba avahi-daemon rsync rclone

echo "== Gruppe „familie“ und Zugänge"
getent group familie >/dev/null || groupadd familie
usermod -aG familie pi 2>/dev/null || true
for name in "$@"; do
  if ! id "$name" >/dev/null 2>&1; then
    # Konto nur für das Netzlaufwerk: keine Anmeldung am Pi möglich
    useradd -M -s /usr/sbin/nologin -G familie "$name"
  else
    usermod -aG familie "$name"
  fi
  echo "Passwort fürs Netzlaufwerk für $name (zweimal eingeben):"
  smbpasswd -a "$name"
  smbpasswd -e "$name" >/dev/null
done

echo "== Ordner"
mkdir -p "$ABLAGE" "$VERSIONEN"
touch "$ABLAGE/.familienablage"   # Merkzeichen für die Sicherung: SSD ist eingehängt
for ordner in \
  "Eingang" \
  "Dokumente/Ausweise und Urkunden" \
  "Dokumente/Bank und Finanzen" \
  "Dokumente/Steuer" \
  "Dokumente/Versicherungen" \
  "Dokumente/Verträge" \
  "Dokumente/Wohnen" \
  "Dokumente/Auto" \
  "Dokumente/Gesundheit" \
  "Dokumente/Kinder" \
  "Dokumente/Arbeit" \
  "Fotos und Videos" \
  "Dropbox-Import"
do
  mkdir -p "$ABLAGE/$ordner"
done
chown -R root:familie "$ABLAGE"
chmod -R u+rwX,g+rwX,o-rwx "$ABLAGE"
find "$ABLAGE" -type d -exec chmod g+s {} +
chown root:familie "$VERSIONEN"
chmod 750 "$VERSIONEN"

echo "== Freigaben"
install -m 644 "$HIER/smb-familienablage.conf" /etc/samba/familienablage.conf
grep -q '^include = /etc/samba/familienablage.conf' /etc/samba/smb.conf \
  || printf '\n# Familienablage (deploy/ablage)\ninclude = /etc/samba/familienablage.conf\n' >> /etc/samba/smb.conf
testparm -s >/dev/null
install -m 644 "$HIER/avahi-smb.service" /etc/avahi/services/samba.service
systemctl enable --now smbd avahi-daemon >/dev/null
systemctl restart smbd avahi-daemon

echo
echo "Fertig. Am Mac: Finder > Netzwerk > $(hostname) > Familienablage"
echo "             oder Finder > Gehe zu > Mit Server verbinden > smb://$(hostname).local"
