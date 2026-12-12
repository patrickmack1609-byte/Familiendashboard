#!/bin/sh
# Nächtliches Backup auf dem Raspberry Pi (Hauptbackup, mit Versionen) plus verschlüsselte Kopie in Dropbox.
#
# Der Pi holt sich Datenbank und Belege selbst von Strato ab, er ist aus dem Internet nicht erreichbar.
# Die eigentliche Arbeit macht deploy/pi-backup.py (Versionen, Hardlinks, Schutz der Belege).
#
# Einrichtung und Wiederherstellen: docs/backup-pi.md. Einstellungen in /etc/familiendashboard-backup.conf
# (Vorlage: deploy/familiendashboard-backup.conf.example).
#
#   pi-backup.sh            Backup machen (so läuft es nachts per cron)
#   pi-backup.sh --liste    Versionen anzeigen
#   pi-backup.sh --suche T  Beleg mit T im Namen in allen Versionen suchen

set -eu
CONF="${FD_BACKUP_CONF:-/etc/familiendashboard-backup.conf}"
set -a
# shellcheck source=/dev/null
. "$CONF"
set +a
exec python3 "$(dirname "$0")/pi-backup.py" "$@"
