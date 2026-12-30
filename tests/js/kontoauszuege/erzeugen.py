"""Erfundene Kontoauszüge (PDF) in den Formen verschiedener Banken für die Tests von public/statement.js.

Aufruf: python3 tests/js/kontoauszuege/erzeugen.py   (braucht reportlab)
Alle Namen, IBANs und Beträge sind ausgedacht.
"""
from pathlib import Path
from reportlab.lib.pagesizes import A4
from reportlab.pdfgen import canvas

HIER = Path(__file__).parent
W, H = A4


def kopf(c, bank, zeilen):
    c.setFont("Helvetica-Bold", 14)
    c.drawString(50, H - 50, bank)
    c.setFont("Helvetica", 9)
    for i, z in enumerate(zeilen):
        c.drawString(50, H - 70 - i * 12, z)


def sparkasse():
    """Betrag in einer Spalte, Ausgaben mit Minus, Eingänge ohne Vorzeichen; Datum ohne Jahr."""
    c = canvas.Canvas(str(HIER / "sparkasse.pdf"), pagesize=A4)
    kopf(c, "Sparkasse Musterstadt", ["Kontoauszug 11/2026  Blatt 1", "Girokonto  IBAN DE12 3456 7890 1234 5678 90",
                                       "Zeitraum: 01.11.2026 - 30.11.2026"])
    y = H - 140
    c.setFont("Helvetica-Bold", 9)
    for x, t in [(50, "Buchungstag"), (115, "Wert"), (165, "Erläuterung")]:
        c.drawString(x, y, t)
    c.drawRightString(540, y, "Betrag")
    c.setFont("Helvetica", 9)
    y -= 16
    c.drawString(165, y, "Kontostand am 31.10.2026")
    c.drawRightString(540, y, "1.204,17")
    y -= 18
    rows = [
        ("02.11.", "02.11.", ["Lastschrift", "Hausverwaltung Huber GmbH", "Miete November Whg 3 EREF+ ABC123456789"], "-1.355,00"),
        ("03.11.", "03.11.", ["Kartenzahlung girocard", "REWE Markt GmbH//Musterstadt/DE", "2026-11-02T18:31:12 Karte 1 2027-12"], "-43,12"),
        ("03.11.", "03.11.", ["Lastschrift", "Spotify AB", "P1234567890 Spotify Premium Family MREF+ SPOT00042 CRED+ DE11ZZZ00000012345"], "-25,99"),
        ("05.11.", "05.11.", ["Kartenzahlung girocard", "dm-drogerie markt//Musterstadt/DE"], "-12,37"),
        ("10.11.", "10.11.", ["Gutschrift", "Musterfirma AG", "Lohn/Gehalt 11/2026"], "2.874,33"),
        ("12.11.", "12.11.", ["Bargeldauszahlung", "GA Sparkasse Musterstadt Hauptstelle"], "-100,00"),
        ("15.11.", "15.11.", ["Lastschrift", "PayPal Europe S.a.r.l. et Cie S.C.A", "1039999999999 . Zoo Musterstadt, Ihr Einkauf bei Zoo Musterstadt"], "-38,50"),
        ("20.11.", "21.11.", ["Kartenzahlung girocard", "dm-drogerie markt//Musterstadt/DE"], "-12,37"),
        ("30.11.", "30.11.", ["Entgelt", "Kontoführung 11/2026"], "-6,90"),
    ]
    for d, v, lines, betrag in rows:
        c.drawString(50, y, d); c.drawString(115, y, v); c.drawString(165, y, lines[0])
        c.drawRightString(540, y, betrag)
        for extra in lines[1:]:
            y -= 11
            c.drawString(165, y, extra)
        y -= 16
    c.drawString(165, y, "Kontostand am 30.11.2026")
    c.drawRightString(540, y, "1.360,28")
    c.drawString(50, 40, "Sparkasse Musterstadt · Seite 1 von 1")
    c.save()


def volksbank():
    """Betrag mit S (Soll) / H (Haben), zwei Seiten."""
    c = canvas.Canvas(str(HIER / "volksbank.pdf"), pagesize=A4)
    kopf(c, "Volksbank Musterland eG", ["Kontoauszug Nr. 12/2026 vom 01.12.2026 bis 31.12.2026", "Kontonummer 123456789"])
    c.setFont("Helvetica-Bold", 9)
    y = H - 130
    for x, t in [(50, "Bu-Tag"), (100, "Wert"), (150, "Vorgang")]:
        c.drawString(x, y, t)
    c.drawRightString(540, y, "Betrag EUR")
    c.setFont("Helvetica", 9)
    y -= 18
    rows = [
        ("01.12.", "01.12.", "Dauerauftrag", ["Sparplan Musterbank", "Sparen"], "150,00 S"),
        ("04.12.", "04.12.", "Basislastschrift", ["Stadtwerke Musterstadt", "Abschlag Strom KD-NR 4711"], "120,00 S"),
        ("06.12.", "05.12.", "Debitk. Zahlung", ["EDEKA Mustermann", "Musterstadt"], "67,80 S"),
        ("09.12.", "09.12.", "Überweisung", ["Familienkasse", "Kindergeld"], "518,00 H"),
    ]
    for d, v, art, lines, betrag in rows:
        c.drawString(50, y, d); c.drawString(100, y, v); c.drawString(150, y, art)
        c.drawRightString(540, y, betrag)
        for extra in lines:
            y -= 11
            c.drawString(150, y, extra)
        y -= 16
    c.drawString(50, 40, "Seite 1 von 2")
    c.showPage()
    c.setFont("Helvetica", 9)
    y = H - 60
    for d, v, art, lines, betrag in [
        ("22.12.", "22.12.", "Debitk. Zahlung", ["Deichmann Schuhe", "Musterstadt"], "49,95 S"),
        ("29.12.", "29.12.", "Abschluss", ["Entgelte Kontoführung"], "7,50 S"),
    ]:
        c.drawString(50, y, d); c.drawString(100, y, v); c.drawString(150, y, art)
        c.drawRightString(540, y, betrag)
        for extra in lines:
            y -= 11
            c.drawString(150, y, extra)
        y -= 16
    c.drawString(150, y, "neuer Kontostand vom 31.12.2026")
    c.drawRightString(540, y, "2.311,04 H")
    c.drawString(50, 40, "Seite 2 von 2")
    c.save()


def spalten():
    """Spalten Soll und Haben ohne Vorzeichen (wie viele Direktbanken), Jahreswechsel im Auszug."""
    c = canvas.Canvas(str(HIER / "soll-haben.pdf"), pagesize=A4)
    kopf(c, "Musterbank Direkt", ["Kontoauszug", "Abrechnungszeitraum vom 15.12.2026 bis 14.01.2027"])
    c.setFont("Helvetica-Bold", 9)
    y = H - 130
    c.drawString(50, y, "Buchung"); c.drawString(100, y, "Valuta"); c.drawString(150, y, "Vorgang")
    c.drawRightString(470, y, "Soll"); c.drawRightString(540, y, "Haben")
    c.setFont("Helvetica", 9)
    y -= 18
    rows = [
        ("18.12.", "18.12.", ["SEPA-Lastschrift Amazon Payments Europe", "Bestellung 302-1234567-1234567 Amazon.de"], "24,99", None),
        ("23.12.", "23.12.", ["Kartenzahlung Thalia Buchhandlung"], "18,00", None),
        ("02.01.", "02.01.", ["Gutschrift Erstattung Amazon"], None, "24,99"),
        ("05.01.", "05.01.", ["Kartenzahlung ARAL Tankstelle Musterstadt"], "72,40", None),
    ]
    for d, v, lines, soll, haben in rows:
        c.drawString(50, y, d); c.drawString(100, y, v); c.drawString(150, y, lines[0])
        if soll: c.drawRightString(470, y, soll)
        if haben: c.drawRightString(540, y, haben)
        for extra in lines[1:]:
            y -= 11
            c.drawString(150, y, extra)
        y -= 16
    c.save()


def saldo():
    """Vorzeichen vorn, dahinter der Kontostand nach jeder Buchung; Datum mit Jahr, Wertstellung in der Folgezeile."""
    c = canvas.Canvas(str(HIER / "mit-saldo.pdf"), pagesize=A4)
    kopf(c, "Musterbank Online", ["Girokonto Nummer 1234567890", "Kontoauszug Oktober 2026"])
    c.setFont("Helvetica-Bold", 9)
    y = H - 130
    c.drawString(50, y, "Buchung / Valuta"); c.drawString(150, y, "Auftraggeber/Empfänger, Buchungsdetails")
    c.drawRightString(470, y, "Betrag (EUR)"); c.drawRightString(540, y, "Saldo")
    c.setFont("Helvetica", 9)
    y -= 18
    rows = [
        ("01.10.2026", "01.10.2026", "Lastschrift Allianz Versicherungs-AG", "Hausratversicherung Vertrag 123", "-98,61", "3.101,39"),
        ("07.10.2026", "07.10.2026", "Lastschrift H&M Online", "Bestellung 4711", "-59,98", "3.041,41"),
        ("07.10.2026", "07.10.2026", "Lastschrift H&M Online", "Bestellung 4711", "-59,98", "2.981,43"),
        ("15.10.2026", "15.10.2026", "Gutschrift Muster Arbeitgeber GmbH", "Gehalt Oktober", "+2.950,00", "5.931,43"),
    ]
    for d, v, l1, l2, betrag, stand in rows:
        c.drawString(50, y, d); c.drawString(150, y, l1)
        c.drawRightString(470, y, betrag); c.drawRightString(540, y, stand)
        y -= 11
        c.drawString(50, y, v); c.drawString(150, y, l2)
        y -= 16
    c.save()


def kreditkarte():
    """Kreditkartenabrechnung: Buchungs- und Belegdatum ohne Jahr, Händler mit Land und Ort, Betrag mit Minus dahinter, Salden."""
    c = canvas.Canvas(str(HIER / "kreditkarte.pdf"), pagesize=A4)
    kopf(c, "Muster Banking AG", ["Abrechnungsdatum:  30.01.2027", "Umsatzaufstellung  vom 31.12.2026 bis 30.01.2027",
                                   "Karteninhaber/in:  Erika-Maria Muster", "Mastercard  1234 56XX XXXX 7890"])
    c.setFont("Helvetica", 9)
    y = H - 150
    for x, s in [(49, "Buchung"), (90, "Beleg"), (127, "Umsatzinformationen"), (363, "Währungsbetrag"), (479, "Kurs")]:
        c.drawString(x, y, s)
    c.drawRightString(560, y, "Betrag (EUR)")
    rows = [
        ("", "", "Saldo Vormonat", "", "410,20-", False),
        ("09.01.", "30.12.", "Ausgleich Kreditkartensaldo vom 30.12.26", "", "410,20+", False),
        ("02.01.", "30.12.", "SPARDA-BANK MUSTER", "DEU SB-LA-W", "300,00-", False),
        ("02.01.", "12.01.", "Einzug vom Referenzkonto", "für Bargeldverf.", "300,00+", False),
        ("02.01.", "31.12.", "REWE Musterstadt", "DEU Musterstadt", "100,89-", False),
        ("05.01.", "03.01.", "dm.de sagt Danke", "DEU Karlsruhe", "78,80-", False),
        ("06.01.", "05.01.", "Wildpark Muster", "DEU Musterstadt", "31,00-", False),
        ("07.01.", "06.01.", "AMZN Mktp DE*AB1CD2EF3", "LUX LUXEMBOURG", "63,96-", True),
        ("09.01.", "08.01.", "PAYPAL *erika_muster", "DEU 35314369001", "500,00-", True),
        ("13.01.", "12.01.", "REWE Musterstadt", "DEU Musterstadt", "119,78-", False),
        ("28.01.", "28.01.", "Belastung auf Karte", "", "48,00-", False),
        ("", "", "Kumulierter Jahresumsatz seit 10.2026", "", "7.037,47-", False),
    ]
    for d, b, name, ort, betrag, mobil in rows:
        y -= 12
        c.drawString(49, y, d); c.drawString(90, y, b); c.drawString(127, y, name); c.drawString(260, y, ort)
        c.drawRightString(560, y, betrag)
        if mobil:
            y -= 12
            c.drawString(127, y, "Mobil bezahlter Umsatz")
    c.drawString(49, 180, "Seite: 1 von 1"); c.drawString(366, 180, "Saldo"); c.drawRightString(560, 180, "942,43-")
    c.save()


if __name__ == "__main__":
    sparkasse(); volksbank(); spalten(); saldo(); kreditkarte()
    print("fertig:", ", ".join(sorted(p.name for p in HIER.glob("*.pdf"))))
