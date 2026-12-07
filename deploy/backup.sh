#!/bin/sh
# Nächtliches Backup der Datenbank (per cron, siehe docs/setup-pi.md).
# Nutzt die Online-Backup-Funktion von SQLite, damit die Kopie konsistent ist.
set -eu
DB="${FD_DB_PATH:-/mnt/ssd/familiendashboard/familiendashboard.db}"
DEST="${FD_BACKUP_DIR:-/mnt/ssd/familiendashboard/backups}"
mkdir -p "$DEST"
python3 -c "import sqlite3,sys; s=sqlite3.connect(sys.argv[1]); d=sqlite3.connect(sys.argv[2]); s.backup(d); d.close()" \
  "$DB" "$DEST/familiendashboard-$(date +%F).db"
# Backups älter als 30 Tage löschen
find "$DEST" -name 'familiendashboard-*.db' -mtime +30 -delete
