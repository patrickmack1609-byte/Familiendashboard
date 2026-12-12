#!/usr/bin/env python3
"""Nächtliche Sicherung der Familienablage (Netzlaufwerk auf der SSD am Pi).

1. Versionen auf der SSD: jede Nacht ein vollständiger Stand in FA_VERSIONEN/JJJJ-MM-TT/.
   Unveränderte Dateien sind Hardlinks auf den Vortag, ein Stand kostet nur den Platz der Änderungen.
   Aufbewahrt: die letzten 30 Tagesstände und je Monat der erste Stand für 12 Monate.
   Schützt vor versehentlichem Löschen/Überschreiben und vor einem Erpressungstrojaner am Mac
   (die Versionen sind im Netz nur lesbar freigegeben).
2. Kopie außer Haus: verschlüsselt per rclone (z.B. Hetzner Storage Box oder eine Tausch-SSD).
   Was sich ändert oder gelöscht wird, wandert dort nach aenderungen/JJJJ-MM-TT/ und bleibt
   FA_RCLONE_KEEP_DAYS Tage erhalten. Schützt vor Ausfall der SSD, Diebstahl, Brand.

Aufruf über deploy/ablage/ablage-backup.sh (liest /etc/familienablage-backup.conf).
  ablage-backup.py            Sicherung machen (nachts per cron)
  ablage-backup.py --liste    Versionen anzeigen
  ablage-backup.py --suche T  Dateien mit T im Namen in allen Versionen finden
Anleitung: docs/familienablage.md
"""
import datetime as dt
import os
import re
import shutil
import subprocess
import sys

DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")
MARKER = ".familienablage"   # liegt in der Quelle; fehlt er, ist die SSD nicht eingehängt
STATUS = "LETZTE-SICHERUNG.txt"
# Hilfsdateien von Mac/Windows/Office, die niemand zurückholen will
EXCLUDES = [".DS_Store", ".TemporaryItems", ".Spotlight-V100", ".fseventsd", ".Trashes",
            "Thumbs.db", "desktop.ini", "~$*", ".~lock.*#"]


def env(name, default=None):
    value = os.environ.get(name, "")
    return value if value != "" else default


QUELLE = env("FA_QUELLE", "/mnt/ssd/familienablage")
VERSIONEN = env("FA_VERSIONEN", "/mnt/ssd/familienablage-versionen")
TODAY = env("FA_TODAY", dt.date.today().isoformat())   # FA_TODAY nur für Tests
meldungen = []


def log(text):
    line = f"{dt.datetime.now():%Y-%m-%d %H:%M:%S} {text}"
    meldungen.append(line)
    print(line, flush=True)


def versions():
    if not os.path.isdir(VERSIONEN):
        return []
    return sorted(d for d in os.listdir(VERSIONEN) if DATE_RE.match(d) and os.path.isdir(os.path.join(VERSIONEN, d)))


def count_files(root):
    n = 0
    for _, _, files in os.walk(root):
        n += len(files)
    return n


def keep_set(dates, daily, monthly):
    """Die letzten `daily` Stände plus je Monat der erste Stand für die letzten `monthly` Monate."""
    keep = set(dates[-daily:]) if daily > 0 else set()
    first_of_month = {}
    for d in dates:
        first_of_month.setdefault(d[:7], d)
    for month in sorted(first_of_month)[-monthly:] if monthly > 0 else []:
        keep.add(first_of_month[month])
    if dates:
        keep.add(dates[-1])   # den neuesten nie
    return keep


def snapshot():
    """Heutigen Stand anlegen. Gibt (Pfad, Dateien heute, Dateien im Stand davor) zurück."""
    os.makedirs(VERSIONEN, exist_ok=True)
    final = os.path.join(VERSIONEN, TODAY)
    tmp = final + ".neu"
    older = [d for d in versions() if d < TODAY]
    if os.path.isdir(tmp):
        shutil.rmtree(tmp)   # Rest eines abgebrochenen Laufs
    if os.path.isdir(final):
        os.rename(final, tmp)   # zweiter Lauf am selben Tag: Stand aktualisieren
    cmd = ["rsync", "-a", "-X", "--delete", "--delete-excluded"]
    cmd += [f"--exclude={e}" for e in EXCLUDES]
    prev_count = None
    if older:
        prev = os.path.join(VERSIONEN, older[-1])
        cmd.append(f"--link-dest={prev}")
        prev_count = count_files(prev)
    cmd += [QUELLE.rstrip("/") + "/", tmp]
    result = subprocess.run(cmd)
    # 24 = Dateien verschwanden während des Laufs (jemand arbeitet gerade): kein Fehler
    if result.returncode not in (0, 24):
        raise RuntimeError(f"rsync meldet Fehler {result.returncode}")
    os.rename(tmp, final)
    return final, count_files(final), prev_count


def rotate():
    dates = versions()
    keep = keep_set(dates, int(env("FA_KEEP_DAILY", "30")), int(env("FA_KEEP_MONTHLY", "12")))
    removed = [d for d in dates if d not in keep]
    for d in removed:
        # Entfernt nur die Verweise dieses Standes; Dateien, die andere Stände noch haben, bleiben
        shutil.rmtree(os.path.join(VERSIONEN, d))
    return removed


def offsite_ready():
    remote = env("FA_RCLONE_REMOTE")
    if not remote:
        return None
    pfad = env("FA_PRUEFE_PFAD")   # z.B. Tausch-SSD: nur sichern, wenn sie eingehängt ist
    if pfad and not os.path.ismount(pfad):
        log(f"Kopie außer Haus übersprungen: {pfad} ist nicht eingehängt.")
        return None
    return remote


def rclone(*args, capture=False):
    cmd = ["rclone", *args]
    if env("FA_RCLONE_BWLIMIT"):
        cmd.append(f"--bwlimit={env('FA_RCLONE_BWLIMIT')}")
    return subprocess.run(cmd, check=True, text=True, capture_output=capture)


def offsite(remote, source):
    """Heutigen Stand verschlüsselt außer Haus spiegeln, Geändertes/Gelöschtes nach aenderungen/DATUM."""
    rclone("sync", source.rstrip("/") + "/", f"{remote}/aktuell",
           f"--backup-dir={remote}/aenderungen/{TODAY}",
           f"--max-delete={env('FA_MAX_DELETE', '2000')}",
           "--skip-links", "--transfers=2", "--checkers=4", "--stats-one-line", "--stats=0", "--quiet")
    keep_days = int(env("FA_RCLONE_KEEP_DAYS", "90"))
    limit = (dt.date.fromisoformat(TODAY) - dt.timedelta(days=keep_days)).isoformat()
    try:
        out = rclone("lsf", "--dirs-only", f"{remote}/aenderungen", capture=True).stdout
    except subprocess.CalledProcessError:
        return []   # gibt es noch nicht
    removed = []
    for name in out.split():
        name = name.rstrip("/")
        if DATE_RE.match(name) and name < limit:
            rclone("purge", f"{remote}/aenderungen/{name}", "--quiet")
            removed.append(name)
    return removed


def write_status(ok):
    text = "Sicherung der Familienablage\n\n" + ("OK" if ok else "FEHLER, bitte nachsehen") + "\n\n"
    text += "\n".join(meldungen) + "\n"
    try:
        with open(os.path.join(VERSIONEN, STATUS), "w", encoding="utf-8") as f:
            f.write(text)
    except OSError:
        pass


def backup(trotzdem=False):
    if not os.path.isfile(os.path.join(QUELLE, MARKER)):
        log(f"FEHLER: {QUELLE}/{MARKER} fehlt. Ist die SSD eingehängt? Nichts gesichert.")
        return 2
    ok = True
    final, now, before = snapshot()
    log(f"Version {TODAY} angelegt: {now} Dateien.")
    schwund = before is not None and before >= 100 and now < before * 0.5
    if schwund:
        log(f"WARNUNG: Nur noch {now} statt {before} Dateien. Kopie außer Haus wird heute nicht angefasst. "
            "Wurde absichtlich so viel gelöscht, einmal von Hand mit --trotzdem laufen lassen.")
        ok = False
    for d in rotate():
        log(f"Alte Version {d} entfernt.")
    remote = offsite_ready()
    if remote and (not schwund or trotzdem):
        try:
            for d in offsite(remote, final):
                log(f"Außer Haus: Änderungen vom {d} entfernt.")
            log(f"Kopie außer Haus aktuell ({remote}).")
        except subprocess.CalledProcessError as e:
            log(f"FEHLER bei der Kopie außer Haus (rclone {e.returncode}). Wurde zu viel gelöscht "
                f"(mehr als FA_MAX_DELETE), steht das im Protokoll darüber.")
            ok = False
    write_status(ok)
    return 0 if ok else 1


def show_list():
    dates = versions()
    if not dates:
        print("Noch keine Versionen.")
        return
    first_of_month = {}
    for d in dates:
        first_of_month.setdefault(d[:7], d)
    monthly = set(first_of_month.values())
    for d in dates:
        print(f"  {d}{'   Monatsstand' if d in monthly else ''}")
    print(f"\nIm Netz: Freigabe „Familienablage-Versionen“, Ordner {dates[-1]} ist der neueste Stand.")


def search(text):
    text = text.lower()
    found = {}
    for d in versions():
        root = os.path.join(VERSIONEN, d)
        for path, _, files in os.walk(root):
            for name in files:
                if text in name.lower():
                    found.setdefault(os.path.relpath(os.path.join(path, name), root), []).append(d)
    if not found:
        print("Nichts gefunden.")
        return
    for rel, dates in sorted(found.items()):
        print(f"{rel}\n   in {len(dates)} Versionen, {dates[0]} bis {dates[-1]}")
        print(f"   z.B. {os.path.join(VERSIONEN, dates[-1], rel)}")


def main(argv):
    if "--liste" in argv:
        show_list()
        return 0
    if "--suche" in argv:
        i = argv.index("--suche")
        if i + 1 >= len(argv):
            print("Aufruf: --suche TEXT")
            return 2
        search(argv[i + 1])
        return 0
    try:
        return backup(trotzdem="--trotzdem" in argv)
    except Exception as e:   # noqa: BLE001 - ins Protokoll und in die Statusdatei
        log(f"FEHLER: {e}")
        write_status(False)
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
