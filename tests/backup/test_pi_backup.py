"""Tests für deploy/pi-backup.py ohne Netz: die App wird durch ein Wörterbuch ersetzt.

python3 -m unittest discover -s tests/backup
"""
import hashlib
import importlib.util
import json
import os
import sqlite3
import tempfile
import types
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPT = os.path.join(HERE, "..", "..", "deploy", "pi-backup.py")


def load(dest, today):
    os.environ.update(FD_BACKUP_DIR=dest, FD_TODAY=today, FD_URL="http://app", FD_BACKUP_TOKEN="x", FD_RCLONE_REMOTE="")
    spec = importlib.util.spec_from_file_location("pi_backup", SCRIPT)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def database():
    path = tempfile.mktemp()
    con = sqlite3.connect(path)
    con.execute("CREATE TABLE profiles (id INTEGER)")
    con.execute("INSERT INTO profiles VALUES (1)")
    con.commit()
    con.close()
    with open(path, "rb") as f:
        data = f.read()
    os.remove(path)
    return data


class Server:
    def __init__(self):
        self.db = database()
        self.files = {}   # id -> (file, bytes, delete_after)
        self.payslips = {}   # id -> (file, bytes)
        self.exports = {}    # id -> (file, bytes)
        self.due = set()     # (Art, id): älter als 2 Jahre
        self.archived = {}   # (Art, id) -> Prüfsumme: auf dem Server gelöscht
        self.posts = 0

    def flags(self, kind, i):
        away = (kind, i) in self.archived
        return {"archived": away, "due": (kind, i) in self.due and not away}

    def put(self, rid, file, data, delete_after="2036-12-31"):
        self.files[rid] = (file, data, delete_after)

    def fetch(self, path, timeout=0, body=None):
        if path == "/api/admin/archive":
            self.posts += 1
            for f in body["files"]:
                self.archived[(f["kind"], f["id"])] = f["sha256"]
            return json.dumps({"released": len(body["files"]), "bytes": 1, "skipped": []}).encode()
        for kind, prefix in (("belege", "receipts"), ("verdienstnachweise", "payslips"), ("budgetplanung", "plan-exports")):
            last = path.rsplit("/", 1)[1]
            if path.startswith(f"/api/admin/{prefix}/") and (kind, int(last)) in self.archived:
                raise SystemExit("Abholen fehlgeschlagen: HTTP Error 410")
        if path == "/api/admin/backup":
            return self.db
        if path == "/api/admin/receipts":
            return json.dumps([{"id": i, "file": f, "bytes": len(d), "sha256": hashlib.sha256(d).hexdigest(), "delete_after": a, **self.flags("belege", i)}
                               for i, (f, d, a) in sorted(self.files.items())]).encode()
        if path == "/api/admin/payslip-mail":
            return json.dumps({"configured": False}).encode()
        if path == "/api/admin/payslips":
            return json.dumps([{"id": i, "file": f, "bytes": len(d), "sha256": hashlib.sha256(d).hexdigest(), **self.flags("verdienstnachweise", i)}
                               for i, (f, d) in sorted(self.payslips.items())]).encode()
        if path == "/api/admin/plan-exports":
            return json.dumps({"neu": [], "files": [{"id": i, "file": f, "bytes": len(d), "sha256": hashlib.sha256(d).hexdigest(), **self.flags("budgetplanung", i)}
                                                   for i, (f, d) in sorted(self.exports.items())]}).encode()
        if path.startswith("/api/admin/plan-exports/"):
            return self.exports[int(path.rsplit("/", 1)[1])][1]
        if path.startswith("/api/admin/payslips/"):
            return self.payslips[int(path.rsplit("/", 1)[1])][1]
        return self.files[int(path.rsplit("/", 1)[1])][1]


class PiBackupTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.server = Server()

    def run_on(self, day, remote="", rclone_ok=True):
        mod = load(self.dir, day)
        mod.fetch = self.server.fetch
        os.environ["FD_RCLONE_REMOTE"] = remote
        self.rclone = []

        def run(args, check):
            self.rclone.append(args)
            if not rclone_ok:
                raise RuntimeError("rclone")
        mod.subprocess = types.SimpleNamespace(run=run)
        mod.backup()
        return mod, os.path.join(self.dir, "versionen", day)

    def test_versions_share_unchanged_files(self):
        self.server.put(1, "2026/2026-12-01_Lebensmittel_01.jpg", b"bon1")
        _, a = self.run_on("2026-12-01")
        self.server.put(2, "2026/2026-12-02_Drogerie_01.pdf", b"%PDF rechnung")
        _, b = self.run_on("2026-12-02")
        f = "Belege-Familiendashboard/2026/2026-12-01_Lebensmittel_01.jpg"
        self.assertEqual(os.stat(os.path.join(a, f)).st_ino, os.stat(os.path.join(b, f)).st_ino, "Hardlink statt Kopie")
        self.assertFalse(os.path.exists(os.path.join(a, "Belege-Familiendashboard/2026/2026-12-02_Drogerie_01.pdf")), "alter Stand bleibt alt")
        self.assertEqual(os.readlink(os.path.join(self.dir, "aktuell")), "versionen/2026-12-02")

    def test_payslips_are_backed_up_with_hardlinks(self):
        self.server.payslips[1] = ("Elternteil-1/2026/2026-11_Verdienstnachweis_Elternteil-1.pdf", b"%PDF nov")
        _, a = self.run_on("2026-12-01")
        self.server.payslips[2] = ("Eingang/2026-12-02_Verdienstnachweis.pdf", b"%PDF dez")
        _, b = self.run_on("2026-12-02")
        f = "Verdienstnachweise/Elternteil-1/2026/2026-11_Verdienstnachweis_Elternteil-1.pdf"
        self.assertEqual(os.stat(os.path.join(a, f)).st_ino, os.stat(os.path.join(b, f)).st_ino)
        with open(os.path.join(b, "Verdienstnachweise/Eingang/2026-12-02_Verdienstnachweis.pdf"), "rb") as fh:
            self.assertEqual(fh.read(), b"%PDF dez")

    def test_plan_exports_are_backed_up(self):
        self.server.exports[1] = ("2026/2026-11_Budgetplanung.xlsx", b"PK nov")
        _, a = self.run_on("2026-12-01")
        self.server.exports[2] = ("2026/2026-12_Budgetplanung.xlsx", b"PK dez")
        _, b = self.run_on("2027-01-02")
        f = "Budgetplanung/2026/2026-11_Budgetplanung.xlsx"
        self.assertEqual(os.stat(os.path.join(a, f)).st_ino, os.stat(os.path.join(b, f)).st_ino)
        with open(os.path.join(b, "Budgetplanung/2026/2026-12_Budgetplanung.xlsx"), "rb") as fh:
            self.assertEqual(fh.read(), b"PK dez")

    def test_receipts_survive_deletion_and_change_until_deadline(self):
        self.server.put(1, "2026/a.jpg", b"original a")
        self.server.put(2, "2026/b.jpg", b"original b")
        self.run_on("2026-12-01")
        del self.server.files[1]                                 # vorzeitig gelöscht
        self.server.put(2, "2026/b.jpg", b"verschluesselt")      # Inhalt verändert
        _, v = self.run_on("2026-12-02")
        kept = os.path.join(v, "Belege-Familiendashboard", "Vom-Server-entfernt", "2026")
        with open(os.path.join(kept, "a.jpg"), "rb") as f:
            self.assertEqual(f.read(), b"original a")
        with open(os.path.join(kept, "b.jpg"), "rb") as f:
            self.assertEqual(f.read(), b"original b")
        # Ein Jahr später, alle Tagesstände von damals sind weg: geschützte Belege sind noch da
        _, later = self.run_on("2027-12-02")
        self.assertTrue(os.path.isfile(os.path.join(later, "Belege-Familiendashboard/Vom-Server-entfernt/2026/a.jpg")))
        # Nach Ablauf der Frist dürfen sie weg
        _, after = self.run_on("2037-01-01")
        self.assertFalse(os.path.exists(os.path.join(after, "Belege-Familiendashboard/Vom-Server-entfernt")))

    def old_files(self):
        self.server.put(1, "2026/a.pdf", b"beleg")
        self.server.payslips[1] = ("P/2026/n.pdf", b"nachweis")
        self.server.exports[1] = ("2026/2026-11_Budgetplanung.xlsx", b"PK nov")
        self.server.due = {("belege", 1), ("verdienstnachweise", 1), ("budgetplanung", 1)}
        return {"Belege-Familiendashboard/2026/a.pdf": b"beleg", "Verdienstnachweise/P/2026/n.pdf": b"nachweis",
                "Budgetplanung/2026/2026-11_Budgetplanung.xlsx": b"PK nov"}

    def assertFiles(self, root, files):
        for rel, data in files.items():
            with open(os.path.join(root, rel), "rb") as f:
                self.assertEqual(f.read(), data, rel)

    def test_old_files_move_to_homeserver_and_survive_rotation(self):
        files = self.old_files()
        self.run_on("2028-12-20", remote="x:y")
        self.assertEqual(len(self.server.archived), 3)
        synced = [a[3] for a in self.rclone if a[1] == "sync"]
        self.assertEqual(synced, ["x:y/Belege-Familiendashboard", "x:y/Verdienstnachweise", "x:y/Budgetplanung"], "Kopie außer Haus vollständig")
        # zweiter Lauf am selben Tag ersetzt den ersten Stand, die Dateien gibt es auf Strato nicht mehr
        _, again = self.run_on("2028-12-20", remote="x:y")
        self.assertFiles(again, files)
        # Jahre später, der Stand von damals ist längst aufgeräumt
        for day in [f"{y}-{m:02d}-01" for y in (2029, 2030) for m in range(1, 13)] + [f"2031-01-{d:02d}" for d in range(1, 32)]:
            mod, last = self.run_on(day, remote="x:y")
        self.assertNotIn("2028-12-20", mod.versions())
        self.assertFiles(last, files)
        self.assertEqual(self.server.posts, 1)

    def test_nothing_is_released_without_verified_copies(self):
        files = self.old_files()
        self.run_on("2028-12-20")                                 # keine Kopie außer Haus eingerichtet
        with self.assertRaises(RuntimeError):
            self.run_on("2028-12-21", remote="x:y", rclone_ok=False)   # Kopie außer Haus fehlgeschlagen
        self.assertEqual(self.server.archived, {})
        # Alte Kopie auf der SSD beschädigt: wird vor dem Auslagern neu geholt
        with open(os.path.join(self.dir, "versionen/2028-12-21/Belege-Familiendashboard/2026/a.pdf"), "wb") as f:
            f.write(b"kaputt")
        _, v = self.run_on("2028-12-22", remote="x:y")
        self.assertEqual(len(self.server.archived), 3)
        self.assertFiles(v, files)

    def test_damaged_copy_is_not_released(self):
        self.old_files()
        mod = load(self.dir, "2028-12-20")
        with open(os.path.join(self.dir, "a.pdf"), "wb") as f:
            f.write(b"kaputt")
        os.environ["FD_RCLONE_REMOTE"] = "x:y"
        mod.fetch = self.server.fetch
        mod.release(self.dir, {"": ("belege", [{"id": 1, "file": "a.pdf", "sha256": hashlib.sha256(b"beleg").hexdigest(), "due": True}])})
        self.assertEqual(self.server.archived, {})

    def test_archived_files_stay_when_server_list_fails(self):
        files = self.old_files()
        self.run_on("2028-12-20", remote="x:y")
        normal = self.server.fetch

        def broken(path, timeout=0, body=None):
            if path == "/api/admin/plan-exports":
                raise SystemExit("Abholen fehlgeschlagen: HTTP Error 500")
            return normal(path, timeout, body)
        self.server.fetch = broken
        _, v = self.run_on("2028-12-21", remote="x:y")
        self.assertFiles(v, files)

    def test_lost_archived_file_stops_rotation(self):
        self.old_files()
        self.run_on("2028-12-20", remote="x:y")
        os.remove(os.path.join(self.dir, "versionen/2028-12-20/Belege-Familiendashboard/2026/a.pdf"))
        os.environ["FD_KEEP_DAILY"] = os.environ["FD_KEEP_MONTHLY"] = "1"
        try:
            mod, _ = self.run_on("2029-02-02", remote="x:y")
        finally:
            del os.environ["FD_KEEP_DAILY"], os.environ["FD_KEEP_MONTHLY"]
        self.assertEqual(mod.versions(), ["2028-12-20", "2029-02-02"])
        self.assertNotIn("sync", [a[1] for a in self.rclone], "außer Haus wird dann nichts gelöscht")

    def test_keep_30_days_and_12_months(self):
        mod = load(self.dir, "2027-06-30")
        import datetime as dt
        days = [(dt.date(2026, 1, 1) + dt.timedelta(n)).isoformat() for n in range(546)]   # bis 2027-06-30
        keep = mod.keep_set(days, 30, 12)
        self.assertEqual(len([d for d in keep if d >= "2027-06-01"]), 30)
        self.assertIn("2026-07-01", keep)
        self.assertNotIn("2026-06-01", keep, "13. Monat ist weg")
        self.assertEqual(len(keep), 30 + 11)   # Juni 2027 ist schon unter den 30 Tagen

    def test_broken_database_is_not_a_version(self):
        self.server.db = b"kaputt"
        with self.assertRaises(BaseException):
            self.run_on("2026-12-01")
        self.assertEqual(load(self.dir, "2026-12-01").versions(), [])


if __name__ == "__main__":
    unittest.main()
