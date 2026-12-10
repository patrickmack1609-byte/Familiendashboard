#!/bin/sh
# Nächtliches Backup auf dem Raspberry Pi (Hauptbackup) plus verschlüsselte Kopie in Dropbox.
#
# Der Pi holt sich die Datenbank selbst von Strato ab, er ist aus dem Internet nicht erreichbar.
# Die App erstellt dafür eine in sich stimmige Kopie der laufenden Datenbank (VACUUM INTO);
# eine einfache Dateikopie per SFTP könnte mitten in einem Schreibvorgang landen.
#
# Einrichtung: docs/backup-pi.md. Einstellungen in /etc/familiendashboard-backup.conf
# (Vorlage: deploy/familiendashboard-backup.conf.example).

set -eu
CONF="${FD_BACKUP_CONF:-/etc/familiendashboard-backup.conf}"
# shellcheck source=/dev/null
. "$CONF"

: "${FD_URL:?FD_URL fehlt in $CONF}"
: "${FD_BACKUP_TOKEN:?FD_BACKUP_TOKEN fehlt in $CONF}"
DEST="${FD_BACKUP_DIR:-/mnt/ssd/familiendashboard-backups}"
KEEP="${FD_KEEP_DAYS:-90}"

mkdir -p "$DEST"
FILE="$DEST/familiendashboard-$(date +%F).db"
TMP="$FILE.part"
trap 'rm -f "$TMP"' EXIT

# 1. Abholen (bei Netzproblemen bis zu 5 Versuche)
curl --fail --silent --show-error --retry 5 --retry-delay 60 --max-time 300 \
  -H "X-Backup-Token: $FD_BACKUP_TOKEN" \
  -o "$TMP" "$FD_URL/api/admin/backup"

# 2. Prüfen, ob die Datei eine heile SQLite-Datenbank ist
python3 - "$TMP" <<'PY'
import sqlite3, sys
con = sqlite3.connect(f"file:{sys.argv[1]}?mode=ro", uri=True)
result = con.execute("PRAGMA integrity_check").fetchone()[0]
if result != "ok":
    sys.exit(f"Backup beschädigt: {result}")
con.execute("SELECT COUNT(*) FROM profiles").fetchone()
PY
mv "$TMP" "$FILE"

# 3. Alte Backups auf der SSD aufräumen
find "$DEST" -name 'familiendashboard-*.db' -mtime +"$KEEP" -delete

# 4. Zweite Kopie: verschlüsselt in Dropbox (rclone "crypt", der Schlüssel bleibt auf dem Pi)
if [ -n "${FD_RCLONE_REMOTE:-}" ]; then
  rclone copy "$FILE" "$FD_RCLONE_REMOTE" --quiet
  rclone delete "$FD_RCLONE_REMOTE" --min-age "${FD_RCLONE_KEEP:-60d}" --quiet
fi

echo "Backup ok: $FILE"
