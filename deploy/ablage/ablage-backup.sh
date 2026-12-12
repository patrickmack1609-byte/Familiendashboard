#!/bin/sh
# Nächtliche Sicherung der Familienablage: Versionen auf der SSD + verschlüsselte Kopie außer Haus.
# Die Arbeit macht ablage-backup.py. Einstellungen: /etc/familienablage-backup.conf
# (Vorlage: familienablage-backup.conf.example). Anleitung: docs/familienablage.md
#
#   ablage-backup.sh            Sicherung machen (so läuft es nachts per cron, als root)
#   ablage-backup.sh --liste    Versionen anzeigen
#   ablage-backup.sh --suche T  Dateien mit T im Namen in allen Versionen finden
#   ablage-backup.sh --trotzdem Sicherung, auch wenn ungewöhnlich viel gelöscht wurde

set -eu
CONF="${FA_BACKUP_CONF:-/etc/familienablage-backup.conf}"
set -a
# shellcheck source=/dev/null
. "$CONF"
set +a
case "${1:-}" in
  --liste|--suche) exec python3 "$(dirname "$0")/ablage-backup.py" "$@" ;;
esac
# Nie zwei Läufe gleichzeitig (der erste Upload kann länger als eine Nacht dauern)
rc=0
flock -n -E 75 /run/familienablage-backup.lock python3 "$(dirname "$0")/ablage-backup.py" "$@" || rc=$?
if [ "$rc" = 75 ]; then echo "Sicherung läuft noch vom letzten Mal, diesmal übersprungen."; rc=0; fi
exit "$rc"
