"""Tests für deploy/ablage/ablage-backup.py: Versionen mit rsync, Kopie außer Haus mit rclone auf ein lokales Ziel.

python3 -m unittest discover -s tests/backup
"""
import importlib.util
import io
import os
import shutil
import tempfile
import unittest
from contextlib import redirect_stdout

HERE = os.path.dirname(os.path.abspath(__file__))
SCRIPT = os.path.join(HERE, "..", "..", "deploy", "ablage", "ablage-backup.py")
HAS_TOOLS = shutil.which("rsync") and shutil.which("rclone")


def write(path, text):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w") as f:
        f.write(text)


def read(path):
    with open(path) as f:
        return f.read()


@unittest.skipUnless(HAS_TOOLS, "rsync und rclone nötig")
class AblageBackupTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.quelle = os.path.join(self.tmp, "familienablage")
        self.versionen = os.path.join(self.tmp, "versionen")
        self.aussen = os.path.join(self.tmp, "aussen")
        write(os.path.join(self.quelle, ".familienablage"), "")
        write(os.path.join(self.quelle, "Dokumente", "Steuer", "2025.pdf"), "steuer")
        write(os.path.join(self.quelle, "Fotos und Videos", "Urlaub.jpg"), "foto")
        write(os.path.join(self.quelle, ".DS_Store"), "mac")

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def run_day(self, today, *args, **extra):
        settings = dict(FA_QUELLE=self.quelle, FA_VERSIONEN=self.versionen, FA_TODAY=today,
                        FA_RCLONE_REMOTE=self.aussen, FA_RCLONE_KEEP_DAYS="90", FA_MAX_DELETE="2000",
                        FA_KEEP_DAILY="30", FA_KEEP_MONTHLY="12", FA_PRUEFE_PFAD="", FA_RCLONE_BWLIMIT="")
        settings.update(extra)
        os.environ.update(settings)
        spec = importlib.util.spec_from_file_location("ablage_backup", SCRIPT)
        mod = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mod)
        out = io.StringIO()
        with redirect_stdout(out):
            code = mod.main(list(args))
        return code, out.getvalue()

    def test_versionen_mit_hardlinks_und_aussenkopie(self):
        self.assertEqual(self.run_day("2027-01-01")[0], 0)
        v1 = os.path.join(self.versionen, "2027-01-01")
        self.assertEqual(read(os.path.join(v1, "Dokumente", "Steuer", "2025.pdf")), "steuer")
        self.assertFalse(os.path.exists(os.path.join(v1, ".DS_Store")))
        self.assertEqual(read(os.path.join(self.aussen, "aktuell", "Fotos und Videos", "Urlaub.jpg")), "foto")

        # Tag 2: Foto gelöscht, Steuer unverändert, neue Datei
        os.remove(os.path.join(self.quelle, "Fotos und Videos", "Urlaub.jpg"))
        write(os.path.join(self.quelle, "Eingang", "Brief.pdf"), "brief")
        self.assertEqual(self.run_day("2027-01-02")[0], 0)
        v2 = os.path.join(self.versionen, "2027-01-02")
        a = os.stat(os.path.join(v1, "Dokumente", "Steuer", "2025.pdf"))
        b = os.stat(os.path.join(v2, "Dokumente", "Steuer", "2025.pdf"))
        self.assertEqual(a.st_ino, b.st_ino, "unveränderte Datei ist ein Hardlink")
        self.assertTrue(os.path.exists(os.path.join(v1, "Fotos und Videos", "Urlaub.jpg")))
        self.assertFalse(os.path.exists(os.path.join(v2, "Fotos und Videos", "Urlaub.jpg")))
        # außer Haus: gelöschtes Foto liegt in aenderungen/2027-01-02
        self.assertFalse(os.path.exists(os.path.join(self.aussen, "aktuell", "Fotos und Videos", "Urlaub.jpg")))
        self.assertEqual(read(os.path.join(self.aussen, "aenderungen", "2027-01-02", "Fotos und Videos", "Urlaub.jpg")), "foto")
        self.assertIn("OK", read(os.path.join(self.versionen, "LETZTE-SICHERUNG.txt")))

        # 100 Tage später sind die alten Änderungen außer Haus weg
        self.run_day("2027-04-15")
        self.assertFalse(os.path.exists(os.path.join(self.aussen, "aenderungen", "2027-01-02")))

    def test_zweiter_lauf_am_selben_tag(self):
        self.run_day("2027-01-01")
        write(os.path.join(self.quelle, "Eingang", "neu.txt"), "x")
        self.assertEqual(self.run_day("2027-01-01")[0], 0)
        self.assertTrue(os.path.exists(os.path.join(self.versionen, "2027-01-01", "Eingang", "neu.txt")))
        self.assertEqual(sorted(os.listdir(self.versionen)), ["2027-01-01", "LETZTE-SICHERUNG.txt"])

    def test_ohne_ssd_wird_nichts_angefasst(self):
        os.remove(os.path.join(self.quelle, ".familienablage"))
        code, out = self.run_day("2027-01-01")
        self.assertEqual(code, 2)
        self.assertIn("SSD", out)
        self.assertFalse(os.path.exists(self.versionen))
        self.assertFalse(os.path.exists(self.aussen))

    def test_massenloeschung_bremst_aussenkopie(self):
        for i in range(150):
            write(os.path.join(self.quelle, "Eingang", f"{i}.txt"), str(i))
        self.run_day("2027-01-01")
        shutil.rmtree(os.path.join(self.quelle, "Eingang"))
        code, out = self.run_day("2027-01-02")
        self.assertEqual(code, 1)
        self.assertIn("WARNUNG", out)
        self.assertTrue(os.path.exists(os.path.join(self.aussen, "aktuell", "Eingang", "5.txt")))
        self.assertTrue(os.path.exists(os.path.join(self.versionen, "2027-01-01", "Eingang", "5.txt")))
        # gewollt: mit --trotzdem
        self.assertEqual(self.run_day("2027-01-02", "--trotzdem")[0], 1)   # Warnung bleibt, Kopie läuft
        self.assertFalse(os.path.exists(os.path.join(self.aussen, "aktuell", "Eingang", "5.txt")))

    def test_max_delete_bricht_ab(self):
        for i in range(10):
            write(os.path.join(self.quelle, "Eingang", f"{i}.txt"), str(i))
        self.run_day("2027-01-01")
        for i in range(5):
            os.remove(os.path.join(self.quelle, "Eingang", f"{i}.txt"))
        code, out = self.run_day("2027-01-02", FA_MAX_DELETE="2")
        self.assertEqual(code, 1)
        self.assertIn("FEHLER bei der Kopie", out)

    def test_aufbewahrung_und_suche(self):
        for day in range(1, 41):
            self.run_day(f"2027-01-{day:02d}" if day <= 31 else f"2027-02-{day - 31:02d}", FA_RCLONE_REMOTE="")
        dates = [d for d in os.listdir(self.versionen) if d.startswith("2027")]
        self.assertEqual(len(dates), 31)   # 30 Tage + Monatsstand 2027-01-01
        self.assertIn("2027-01-01", dates)
        _, out = self.run_day("2027-02-09", "--suche", "urlaub")
        self.assertIn("Fotos und Videos/Urlaub.jpg", out)

    def test_tauschplatte_nicht_da(self):
        code, out = self.run_day("2027-01-01", FA_PRUEFE_PFAD=os.path.join(self.tmp, "gibtsnicht"))
        self.assertEqual(code, 0)
        self.assertIn("übersprungen", out)
        self.assertFalse(os.path.exists(self.aussen))


if __name__ == "__main__":
    unittest.main()
