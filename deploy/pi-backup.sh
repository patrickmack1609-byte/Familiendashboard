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

# 3. Belege-Familiendashboard (Kassenzettel-Fotos und PDF-Rechnungen): nur fehlende oder geänderte holen.
#    Die Liste enthält Pfad und SHA-256; was auf dem Server gelöscht wurde (nach 10 Jahren),
#    wird auch hier entfernt, damit die Aufbewahrungsfrist überall gilt.
BELEGE="$DEST/Belege-Familiendashboard"
mkdir -p "$BELEGE"
curl --fail --silent --show-error --retry 5 --retry-delay 60 --max-time 120 \
  -H "X-Backup-Token: $FD_BACKUP_TOKEN" -o "$BELEGE/.liste.json" "$FD_URL/api/admin/receipts"
python3 - "$BELEGE" "$FD_URL" "$FD_BACKUP_TOKEN" <<'PY'
import hashlib, json, os, sys, urllib.request
root, url, token = sys.argv[1], sys.argv[2], sys.argv[3]
items = json.load(open(os.path.join(root, ".liste.json")))
wanted = set()
for it in items:
    rel = it["file"]
    if rel.startswith("/") or ".." in rel.split("/"):
        sys.exit(f"Ungültiger Pfad: {rel}")
    path = os.path.join(root, rel)
    wanted.add(os.path.normpath(path))
    if os.path.exists(path) and hashlib.sha256(open(path, "rb").read()).hexdigest() == it["sha256"]:
        continue
    req = urllib.request.Request(f"{url}/api/admin/receipts/{it['id']}", headers={"X-Backup-Token": token})
    data = urllib.request.urlopen(req, timeout=120).read()
    if hashlib.sha256(data).hexdigest() != it["sha256"]:
        sys.exit(f"Prüfsumme falsch: {rel}")
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path + ".part", "wb") as f:
        f.write(data)
    os.replace(path + ".part", path)
for dirpath, _, files in os.walk(root):
    for name in files:
        p = os.path.normpath(os.path.join(dirpath, name))
        if not name.startswith(".") and p not in wanted:
            os.remove(p)
print(f"Belege: {len(items)}")
PY

# 4. Alte Backups auf der SSD aufräumen
find "$DEST" -name 'familiendashboard-*.db' -mtime +"$KEEP" -delete

# 5. Zweite Kopie: verschlüsselt in Dropbox (rclone "crypt", der Schlüssel bleibt auf dem Pi)
if [ -n "${FD_RCLONE_REMOTE:-}" ]; then
  rclone copy "$FILE" "$FD_RCLONE_REMOTE" --quiet
  rclone sync "$BELEGE" "$FD_RCLONE_REMOTE/Belege-Familiendashboard" --exclude ".liste.json" --quiet
  rclone delete "$FD_RCLONE_REMOTE" --min-age "${FD_RCLONE_KEEP:-60d}" --exclude "Belege-Familiendashboard/**" --quiet
fi

echo "Backup ok: $FILE"
