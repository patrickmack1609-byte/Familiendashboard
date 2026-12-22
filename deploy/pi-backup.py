#!/usr/bin/env python3
"""Nächtliches Backup auf dem Raspberry Pi, mit Versionen.

Jede Nacht entsteht auf der SSD ein vollständiger Stand in versionen/JJJJ-MM-TT/:
Datenbank, Belege-Familiendashboard, Verdienstnachweise und Budgetplanung (Excel-Abschlüsse). Unveränderte Dateien werden nicht neu gespeichert,
sondern als Hardlink auf den Vortag angelegt; ein Stand kostet so nur den Platz der Änderungen.

Aufbewahrt werden die letzten 30 Tagesstände und je Monat der erste Stand für 12 Monate
(FD_KEEP_DAILY, FD_KEEP_MONTHLY). Belege gehen dabei nie vor Ablauf ihrer 10 Jahre verloren:
verschwindet ein Beleg vorzeitig vom Server (versehentlich gelöscht, Fehler, Angriff) oder ändert
sich sein Inhalt, bleibt die alte Datei in Belege-Familiendashboard/Vom-Server-entfernt/ bis zum
Ende ihrer Aufbewahrungsfrist in jedem neuen Stand.

Dateien, die älter als 2 Jahre sind, liegen danach nur noch hier: Ist der Stand fertig, die Kopie auf der
SSD geprüft und die Kopie außer Haus aktuell, meldet der Pi sie der App, und die löscht sie auf Strato.
Jeder neue Stand enthält sie weiter; das Aufräumen alter Stände löscht sie deshalb nie.

Vorher ruft der Pi das Lohn-Postfach der App ab (Verdienstnachweise per Mail) und lässt fehlende
Monats-/Jahresabschlüsse der Budgetplanung anlegen, weil Strato Hosting Basic keine Cronjobs hat.

Aufruf über deploy/pi-backup.sh (liest /etc/familiendashboard-backup.conf).
  pi-backup.py            Backup machen
  pi-backup.py --liste    Versionen anzeigen
  pi-backup.py --suche T  Versionen finden, in denen ein Beleg mit T im Namen liegt
Anleitung und Wiederherstellen: docs/backup-pi.md
"""
import datetime as dt
import hashlib
import json
import os
import re
import shutil
import sqlite3
import subprocess
import sys
import time
import urllib.request

BELEGE = "Belege-Familiendashboard"
LOHN = "Verdienstnachweise"
PLAN = "Budgetplanung"
ENTFERNT = "Vom-Server-entfernt"
DB_NAME = "familiendashboard.db"
LISTE = ".liste.json"
DATE_RE = re.compile(r"^\d{4}-\d{2}-\d{2}$")


def env(name, default=None):
    value = os.environ.get(name, "")
    return value if value != "" else default


DEST = env("FD_BACKUP_DIR", "/mnt/ssd/familiendashboard-backups")
VERSIONEN = os.path.join(DEST, "versionen")
TODAY = env("FD_TODAY", dt.date.today().isoformat())   # FD_TODAY nur für Tests
RETRY_DELAY = int(env("FD_RETRY_DELAY", "60"))
copied_instead_of_linked = False
lost = []   # ausgelagerte Dateien ohne Kopie: dann werden keine alten Stände gelöscht


def sha256(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for block in iter(lambda: f.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()


def fetch(path, timeout=300, body=None):
    """Von der App holen (mit body: als JSON hinschicken), bei Netzproblemen bis zu 5 Versuche."""
    url = env("FD_URL").rstrip("/") + path
    headers = {"X-Backup-Token": env("FD_BACKUP_TOKEN")}
    if body is not None:
        headers["Content-Type"] = "application/json"
    req = urllib.request.Request(url, headers=headers, data=None if body is None else json.dumps(body).encode())
    for attempt in range(5):
        try:
            with urllib.request.urlopen(req, timeout=timeout) as r:
                return r.read()
        except Exception as err:   # noqa: BLE001 – jeder Fehler: nochmal versuchen
            if attempt == 4 or getattr(err, "code", 0) in (401, 403, 404):
                raise SystemExit(f"Abholen fehlgeschlagen ({path}): {err}")
            time.sleep(RETRY_DELAY)


def link_or_copy(src, dst):
    """Unveränderte Datei aus dem Vortag übernehmen: Hardlink, sonst (z.B. exFAT) Kopie."""
    global copied_instead_of_linked
    if os.path.lexists(dst):
        raise SystemExit(f"Zwei Dateien mit demselben Namen: {dst}")   # nie überschreiben, das träfe auch ältere Stände
    os.makedirs(os.path.dirname(dst), exist_ok=True)
    try:
        os.link(src, dst)
    except OSError:
        copied_instead_of_linked = True
        shutil.copy2(src, dst)


def write_new(dst, data):
    os.makedirs(os.path.dirname(dst), exist_ok=True)
    with open(dst + ".part", "wb") as f:
        f.write(data)
    os.replace(dst + ".part", dst)


def safe_rel(rel):
    if not rel or rel.startswith("/") or ".." in rel.split("/") or "\\" in rel:
        raise SystemExit(f"Ungültiger Pfad vom Server: {rel}")
    return rel


def versions():
    if not os.path.isdir(VERSIONEN):
        return []
    return sorted(d for d in os.listdir(VERSIONEN) if DATE_RE.match(d) and os.path.isdir(os.path.join(VERSIONEN, d)))


def load_previous():
    """Letzten Stand finden: neueste Version, sonst das alte Verzeichnis ohne Versionen (Umstieg)."""
    for d in reversed(versions()):   # auch der von heute: was er schon ausgelagert hat, gibt es auf Strato nicht mehr
        root = os.path.join(VERSIONEN, d)
        with open(os.path.join(root, LISTE)) as f:
            return root, json.load(f)
    old = os.path.join(DEST, BELEGE)
    if os.path.isfile(os.path.join(old, LISTE)):
        with open(os.path.join(old, LISTE)) as f:
            items = json.load(f)
        # Altes Verzeichnis: Belege liegen direkt darin, ohne Datenbank
        return DEST, {"belege": items, "entfernt": [], "alt": True}
    return None, {"belege": [], "entfernt": []}


def find_copy(folder, key, item):
    """Ausgelagerte Datei, die im letzten Stand fehlt: in allen Ständen suchen, neuester zuerst."""
    for d in reversed(versions()):
        root = os.path.join(VERSIONEN, d)
        try:
            with open(os.path.join(root, LISTE)) as f:
                known = json.load(f).get(key, [])
        except (OSError, ValueError):
            continue
        for it in known:
            p = os.path.join(root, folder, it["file"])
            if it["sha256"] == item["sha256"] and os.path.isfile(p):
                return p
    return None


def missing_copy(folder, item):
    """Darf nicht vorkommen: laut App nur noch hier, aber in keinem Stand. Laut melden, Backup trotzdem fertig machen."""
    lost.append(f"{folder}/{item['file']}")
    print(f"WARNUNG: ausgelagerte Datei in keinem Stand gefunden: {folder}/{item['file']}. "
          "Bitte aus der Kopie außer Haus zurückholen (docs/backup-pi.md).")


def check_db(path):
    con = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
    try:
        result = con.execute("PRAGMA integrity_check").fetchone()[0]
        if result != "ok":
            raise SystemExit(f"Backup beschädigt: {result}")
        if con.execute("SELECT COUNT(*) FROM profiles").fetchone()[0] == 0:
            raise SystemExit("Backup verdächtig: keine Profile in der Datenbank")
    finally:
        con.close()


def payslip_mail():
    """Lohn-Postfach abrufen lassen (Strato Basic hat keine Cronjobs). Fehler hier stoppen das Backup nicht."""
    try:
        r = json.loads(fetch("/api/admin/payslip-mail", timeout=120))
    except SystemExit as err:
        print(f"Hinweis: Lohn-Postfach nicht abgerufen ({err})")
        return
    if r.get("configured"):
        print(f"Lohn-Postfach: {r.get('stored', 0)} Verdienstnachweis(e) neu"
              + (f", ignoriert: {', '.join(r['ignored'])}" if r.get("ignored") else "")
              + (f", Fehler: {'; '.join(r['errors'])}" if r.get("errors") else "")
              + (f", Fehler: {r['error']}" if r.get("error") else ""))


def payslips(stage, prev_root, prev):
    try:
        items = json.loads(fetch("/api/admin/payslips", timeout=120))
    except SystemExit as err:
        if "404" not in str(err):
            raise
        return carry_over(stage, prev_root, prev, LOHN, "verdienstnachweise")   # ältere App ohne Verdienstnachweise
    return mirror(stage, prev_root, prev, items, LOHN, "verdienstnachweise", "/api/admin/payslips")


def plan_exports(stage, prev_root, prev):
    """Excel-Abschlüsse der Budgetplanung: der Server legt fehlende vorher an. Fehler hier stoppen das Backup nicht."""
    try:
        r = json.loads(fetch("/api/admin/plan-exports", timeout=300))
    except SystemExit as err:
        if "404" not in str(err):
            print(f"Hinweis: Budgetplanung-Abschlüsse nicht geholt ({err})")
        return carry_over(stage, prev_root, prev, PLAN, "budgetplanung")
    if r.get("neu"):
        print(f"Budgetplanung: neu abgelegt {', '.join(r['neu'])}")
    return mirror(stage, prev_root, prev, r.get("files", []), PLAN, "budgetplanung", "/api/admin/plan-exports")


def carry_over(stage, prev_root, prev, folder, key):
    """Liste nicht bekommen: Dateien des letzten Standes behalten, ausgelagerte gibt es sonst nirgends."""
    if not prev_root or prev.get("alt"):
        return []
    items = [dict(it, due=False) for it in prev.get(key, []) if os.path.isfile(os.path.join(prev_root, folder, it["file"]))]
    for it in items:
        link_or_copy(os.path.join(prev_root, folder, it["file"]), os.path.join(stage, folder, it["file"]))
    return items


def intact(src, item):
    """Vor dem Auslagern die alte Kopie nachrechnen; ist sie beschädigt, wird die Datei neu geholt."""
    return src if not src or not item.get("due") or sha256(src) == item["sha256"] else None


def mirror(stage, prev_root, prev, items, folder, key, url):
    """Dateien aus der Liste (id, file, sha256): unverändert = Hardlink auf den Vortag, neu = herunterladen."""
    base = os.path.join(prev_root, folder) if prev_root and not prev.get("alt") else None
    by_sha = {}
    for it in prev.get(key, []):
        p = os.path.join(base, it["file"]) if base else ""
        if base and os.path.isfile(p):
            by_sha.setdefault(it["sha256"], p)
    for it in items:
        dst = os.path.join(stage, folder, safe_rel(it["file"]))
        src = intact(by_sha.get(it["sha256"]), it) or (find_copy(folder, key, it) if it.get("archived") else None)
        if src:
            link_or_copy(src, dst)
            continue
        if it.get("archived"):
            missing_copy(folder, it)
            continue
        data = fetch(f"{url}/{int(it['id'])}", timeout=120)
        if hashlib.sha256(data).hexdigest() != it["sha256"]:
            raise SystemExit(f"Prüfsumme falsch: {it['file']}")
        write_new(dst, data)
    return items


def backup():
    for name in ("FD_URL", "FD_BACKUP_TOKEN"):
        if not env(name):
            raise SystemExit(f"{name} fehlt in der Einstellungsdatei")
    os.makedirs(VERSIONEN, exist_ok=True)
    payslip_mail()
    prev_root, prev = load_previous()
    stage = os.path.join(VERSIONEN, ".neu")
    shutil.rmtree(stage, ignore_errors=True)
    os.makedirs(os.path.join(stage, BELEGE))

    # 1. Datenbank (die App liefert eine in sich stimmige Kopie)
    db = os.path.join(stage, DB_NAME)
    write_new(db, fetch("/api/admin/backup"))
    check_db(db)
    prev_db = os.path.join(prev_root, DB_NAME) if prev_root and not prev.get("alt") else None
    if prev_db and os.path.isfile(prev_db) and sha256(prev_db) == sha256(db):
        os.remove(db)
        link_or_copy(prev_db, db)

    # 2. Belege: unverändert = Hardlink, neu = herunterladen und Prüfsumme prüfen
    items = json.loads(fetch("/api/admin/receipts", timeout=120))
    prev_base = os.path.join(prev_root, BELEGE) if prev_root and not prev.get("alt") else os.path.join(DEST, BELEGE)
    by_sha = {}
    for it in prev.get("belege", []):
        p = os.path.join(prev_base, it["file"])
        if os.path.isfile(p):
            by_sha.setdefault(it["sha256"], p)
    for it in prev.get("entfernt", []):
        p = os.path.join(prev_base, it["datei"])
        if os.path.isfile(p):
            by_sha.setdefault(it["sha256"], p)
    downloaded = 0
    for it in items:
        dst = os.path.join(stage, BELEGE, safe_rel(it["file"]))
        src = intact(by_sha.get(it["sha256"]), it) or (find_copy(BELEGE, "belege", it) if it.get("archived") else None)
        if src:
            link_or_copy(src, dst)
            continue
        if it.get("archived"):
            missing_copy(BELEGE, it)
            continue
        data = fetch(f"/api/admin/receipts/{int(it['id'])}", timeout=120)
        if hashlib.sha256(data).hexdigest() != it["sha256"]:
            raise SystemExit(f"Prüfsumme falsch: {it['file']}")
        write_new(dst, data)
        downloaded += 1

    # 3. Schutz der 10 Jahre: was vor Ablauf vom Server verschwindet oder sich ändert, bleibt erhalten
    now = {it["id"]: it for it in items}
    keep = [e for e in prev.get("entfernt", []) if e.get("delete_after", "9999") >= TODAY]
    newly = []
    for it in prev.get("belege", []):
        cur = now.get(it["id"])
        if cur and cur["sha256"] == it["sha256"]:
            continue
        if it.get("delete_after", "9999") < TODAY:
            continue   # Frist abgelaufen: darf weg
        if not any(e["sha256"] == it["sha256"] for e in keep):
            newly.append(dict(it, grund="geändert" if cur else "entfernt", seit=TODAY))
    entfernt = []
    for e in keep + newly:
        src = by_sha.get(e["sha256"])
        if not src:
            print(f"WARNUNG: alte Datei nicht mehr auffindbar: {e.get('datei', e['file'])}")
            continue
        rel = e.get("datei") or f"{ENTFERNT}/{e['file']}"
        if any(x["datei"] == rel for x in entfernt):
            stem, ext = os.path.splitext(rel)
            rel = f"{stem}_id{e['id']}{ext}"
        link_or_copy(src, os.path.join(stage, BELEGE, rel))
        entfernt.append(dict(e, datei=rel))
    if newly:
        print(f"WARNUNG: {len(newly)} Beleg(e) vor Ablauf der Frist vom Server entfernt oder geändert. "
              f"Alte Fassung bleibt in {BELEGE}/{ENTFERNT}/ erhalten:")
        for e in newly:
            print(f"  {e['grund']}: {e['file']}")

    # 4. Verdienstnachweise (PDF): unverändert = Hardlink, neu = herunterladen
    lohn = payslips(stage, prev_root, prev)
    # 5. Budgetplanung: Monats- und Jahresabschlüsse (Excel), ebenso
    plan = plan_exports(stage, prev_root, prev)

    with open(os.path.join(stage, LISTE), "w") as f:
        json.dump({"datum": TODAY, "belege": items, "entfernt": entfernt, "verdienstnachweise": lohn, "budgetplanung": plan}, f, ensure_ascii=False, indent=1)

    # 6. Stand fertig: umbenennen (ein zweiter Lauf am selben Tag ersetzt den ersten)
    final = os.path.join(VERSIONEN, TODAY)
    if os.path.isdir(final):
        old = os.path.join(VERSIONEN, ".ersetzt")
        shutil.rmtree(old, ignore_errors=True)
        os.rename(final, old)
        os.rename(stage, final)
        shutil.rmtree(old)
    else:
        os.rename(stage, final)
    tmp_link = os.path.join(DEST, ".aktuell")
    if os.path.lexists(tmp_link):
        os.remove(tmp_link)
    os.symlink(os.path.join("versionen", TODAY), tmp_link)
    os.replace(tmp_link, os.path.join(DEST, "aktuell"))

    # Umstieg vom alten Aufbau: Belege-Verzeichnis ist jetzt in den Versionen enthalten
    if prev.get("alt"):
        shutil.rmtree(os.path.join(DEST, BELEGE))
        print("Umstieg auf Versionen: altes Verzeichnis Belege-Familiendashboard übernommen.")

    removed = [] if lost else rotate()
    cleanup_old_db_files()
    if copied_instead_of_linked:
        print("Hinweis: Hardlinks gehen auf diesem Laufwerk nicht, Dateien wurden kopiert (braucht mehr Platz). "
              "Die SSD sollte ext4 sein, siehe docs/backup-pi.md.")
    dropbox(final)
    release(final, {BELEGE: ("belege", items), LOHN: ("verdienstnachweise", lohn), PLAN: ("budgetplanung", plan)})
    print(f"Backup ok: {final} (Belege: {len(items)}, Verdienstnachweise: {len(lohn)}, Abschlüsse: {len(plan)}, neu geladen: {downloaded}, geschützt: {len(entfernt)}, "
          f"Versionen: {len(versions())}, gelöscht: {', '.join(removed) or '-'})")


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


def rotate():
    dates = versions()
    keep = keep_set(dates, int(env("FD_KEEP_DAILY", "30")), int(env("FD_KEEP_MONTHLY", "12")))
    removed = [d for d in dates if d not in keep]
    for d in removed:
        # Löscht nur die Verweise dieses Standes; Dateien, die andere Stände noch haben, bleiben
        shutil.rmtree(os.path.join(VERSIONEN, d))
    return removed


def cleanup_old_db_files():
    """Dateien familiendashboard-JJJJ-MM-TT.db aus der Zeit vor den Versionen nach 90 Tagen löschen."""
    limit = time.time() - int(env("FD_KEEP_DAYS", "90")) * 86400
    for name in os.listdir(DEST):
        p = os.path.join(DEST, name)
        if re.match(r"^familiendashboard-\d{4}-\d{2}-\d{2}\.db$", name) and os.path.getmtime(p) < limit:
            os.remove(p)


def read_from_disk(path):
    """Prüfsumme von der SSD, nicht aus dem Arbeitsspeicher."""
    fd = os.open(path, os.O_RDONLY)
    try:
        os.fsync(fd)
        if hasattr(os, "posix_fadvise"):
            os.posix_fadvise(fd, 0, 0, os.POSIX_FADV_DONTNEED)
    finally:
        os.close(fd)
    return sha256(path)


def release(final, lists):
    """Auslagern: Dateien älter als 2 Jahre (die App sagt welche) nach geprüfter Kopie auf Strato löschen lassen."""
    due = [(folder, key, it) for folder, (key, items) in lists.items() for it in items if it.get("due")]
    if not due:
        return
    if not env("FD_RCLONE_REMOTE") and env("FD_ARCHIVE_WITHOUT_OFFSITE") != "1":
        print(f"Hinweis: {len(due)} Datei(en) älter als 2 Jahre bleiben auf Strato, weil keine Kopie außer Haus eingerichtet ist "
              "(FD_RCLONE_REMOTE). Sonst lägen sie nur noch auf dieser SSD.")
        return
    os.sync()
    ready = []
    for folder, key, it in due:
        path = os.path.join(final, folder, it["file"])
        if os.path.isfile(path) and read_from_disk(path) == it["sha256"]:
            ready.append({"kind": key, "id": it["id"], "sha256": it["sha256"]})
        else:
            print(f"WARNUNG: Kopie fehlerhaft, Datei bleibt auf Strato: {folder}/{it['file']}")
    count = size = 0
    try:
        for i in range(0, len(ready), 200):
            r = json.loads(fetch("/api/admin/archive", timeout=120, body={"files": ready[i:i + 200]}))
            count += r["released"]
            size += r["bytes"]
    except SystemExit as err:
        print(f"Hinweis: Auslagern nicht abgeschlossen, nächste Nacht wieder ({err})")
    print(f"Ausgelagert: {count} Datei(en) älter als 2 Jahre liegen nur noch auf dem Homeserver, {size / 1048576:.1f} MB auf Strato frei")


def dropbox(final):
    """Zweite Kopie: verschlüsselt in Dropbox (rclone "crypt", der Schlüssel bleibt auf dem Pi)."""
    remote = env("FD_RCLONE_REMOTE")
    if not remote:
        return
    run = lambda *args: subprocess.run(["rclone", *args, "--quiet"], check=True)   # noqa: E731
    run("copyto", os.path.join(final, DB_NAME), f"{remote}/familiendashboard-{TODAY}.db")
    # Fehlt hier eine ausgelagerte Datei, gibt es sie nur noch in der Kopie außer Haus: dort nichts löschen
    mode = "copy" if lost else "sync"
    run(mode, os.path.join(final, BELEGE), f"{remote}/{BELEGE}", "--exclude", LISTE)
    for folder in (LOHN, PLAN):
        if os.path.isdir(os.path.join(final, folder)):
            run(mode, os.path.join(final, folder), f"{remote}/{folder}")
    run("delete", remote, "--min-age", env("FD_RCLONE_KEEP", "60d"),
        "--exclude", f"{BELEGE}/**", "--exclude", f"{LOHN}/**", "--exclude", f"{PLAN}/**")


def show_list():
    dates = versions()
    if not dates:
        print(f"Noch keine Versionen in {VERSIONEN}")
        return
    print(f"Versionen in {VERSIONEN}:")
    for d in dates:
        root = os.path.join(VERSIONEN, d)
        with open(os.path.join(root, LISTE)) as f:
            info = json.load(f)
        size = os.path.getsize(os.path.join(root, DB_NAME)) / 1024
        extra = f", {len(info['entfernt'])} geschützt" if info.get("entfernt") else ""
        print(f"  {d}   Datenbank {size:,.0f} KB   {len(info['belege'])} Belege{extra}")


def search(text):
    """Belege finden: je Datei, in welchen Versionen sie liegt, und den Pfad der neuesten."""
    text = text.lower()
    hits = {}
    for d in versions():
        base = os.path.join(VERSIONEN, d, BELEGE)
        for dirpath, _, files in os.walk(base):
            for name in files:
                if text in name.lower() and name != LISTE:
                    rel = os.path.relpath(os.path.join(dirpath, name), base)
                    hits.setdefault(rel, []).append(d)
    if not hits:
        print("Nichts gefunden.")
    for rel, dates in sorted(hits.items()):
        span = dates[0] if len(dates) == 1 else f"{dates[0]} bis {dates[-1]}"
        print(f"{rel}\n  in {len(dates)} Version(en), {span}\n  {os.path.join(VERSIONEN, dates[-1], BELEGE, rel)}")


if __name__ == "__main__":
    if sys.argv[1:2] == ["--liste"]:
        show_list()
    elif sys.argv[1:2] == ["--suche"] and len(sys.argv) > 2:
        search(sys.argv[2])
    elif len(sys.argv) == 1:
        backup()
    else:
        sys.exit(__doc__)
