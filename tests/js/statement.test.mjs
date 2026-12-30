// Auswertung von Kontoauszügen (ohne Browser):  node --test tests/js/
// Die Zeilen entsprechen dem, was PDF.js aus den Beispiel-PDFs in tests/js/kontoauszuege/ liest.
import { test } from "node:test";
import assert from "node:assert/strict";
import { parseStatement, findPeriod, titleOf, kindOf, cardTitle, isCardStatement } from "../../public/statement.js";

const rows = (...lines) => lines.map((text, i) => ({ y: i * 12, text }));
const TODAY = new Date(2026, 11, 17, 12);

test("Zeitraum aus dem Kopf", () => {
  assert.deepEqual(findPeriod("Zeitraum: 01.11.2026 - 30.11.2026"), { from: "2026-11-01", to: "2026-11-30" });
  assert.deepEqual(findPeriod("Kontoauszug Nr. 12/2026 vom 01.12.2026 bis 31.12.2026"), { from: "2026-12-01", to: "2026-12-31" });
  assert.deepEqual(findPeriod("Kontoauszug Februar 2027"), { from: "2027-02-01", to: "2027-02-28" });
  assert.equal(findPeriod("nichts"), null);
});

test("Minus = Ausgabe, ohne Vorzeichen = Eingang; Folgezeilen gehören dazu", () => {
  const r = parseStatement([rows(
    "Zeitraum: 01.11.2026 - 30.11.2026",
    "Buchungstag Wert Erläuterung Betrag",
    "Kontostand am 31.10.2026 1.204,17",
    "03.11. 03.11. Kartenzahlung girocard -43,12",
    "REWE Markt GmbH//Musterstadt/DE",
    "2026-11-02T18:31:12 Karte 1 2027-12",
    "10.11. 10.11. Gutschrift 2.874,33",
    "Musterfirma AG",
    "15.11. 15.11. Lastschrift -38,50",
    "PayPal Europe S.a.r.l. et Cie S.C.A",
    "1039999999999 . Zoo Musterstadt, Ihr Einkauf bei Zoo Musterstadt",
    "Kontostand am 30.11.2026 1.360,28",
    "Seite 1 von 1",
  )], TODAY);
  assert.deepEqual(r.period, { from: "2026-11-01", to: "2026-11-30" });
  assert.deepEqual(r.transactions.map((t) => [t.date, t.amount_cents, t.debit, t.title]), [
    ["2026-11-03", 4312, true, "REWE Markt"],
    ["2026-11-10", 287433, false, "Musterfirma"],
    ["2026-11-15", 3850, true, "PayPal · Zoo Musterstadt"],
  ]);
  assert.equal(r.transactions[0].kind, "Kartenzahlung");
});

test("S/H hinter dem Betrag (Volksbank)", () => {
  const r = parseStatement([rows("vom 01.12.2026 bis 31.12.2026",
    "06.12. 05.12. Debitk. Zahlung 67,80 S", "EDEKA Mustermann", "Musterstadt",
    "09.12. 09.12. Überweisung 518,00 H", "Familienkasse", "Kindergeld",
    "neuer Kontostand vom 31.12.2026 2.311,04 H")], TODAY);
  assert.deepEqual(r.transactions.map((t) => [t.amount_cents, t.debit, t.title]), [[6780, true, "EDEKA Mustermann"], [51800, false, "Familienkasse"]]);
});

test("Spalten Soll/Haben ohne Vorzeichen, Jahreswechsel", () => {
  const row = (y, parts) => ({ y, parts, text: parts.map((p) => p.s).join(" ") });
  const r = parseStatement([[
    row(0, [{ x: 50, w: 200, s: "Abrechnungszeitraum vom 15.12.2026 bis 14.01.2027" }]),
    row(20, [{ x: 50, w: 30, s: "Buchung" }, { x: 150, w: 40, s: "Vorgang" }, { x: 450, w: 20, s: "Soll" }, { x: 513, w: 27, s: "Haben" }]),
    row(40, [{ x: 50, w: 25, s: "23.12." }, { x: 150, w: 150, s: "Kartenzahlung Thalia Buchhandlung" }, { x: 445, w: 25, s: "18,00" }]),
    row(56, [{ x: 50, w: 25, s: "02.01." }, { x: 150, w: 150, s: "Gutschrift Erstattung Amazon" }, { x: 515, w: 25, s: "24,99" }]),
  ]], TODAY);
  assert.deepEqual(r.transactions.map((t) => [t.date, t.debit]), [["2026-12-23", true], ["2027-01-02", false]]);
});

test("Kontostand hinter dem Betrag wird ignoriert; gleiche Buchung zweimal = zwei Schlüssel", () => {
  const r = parseStatement([rows("Kontoauszug Oktober 2026",
    "07.10.2026 Lastschrift H&M Online -59,98 3.041,41", "07.10.2026 Bestellung 4711",
    "07.10.2026 Lastschrift H&M Online -59,98 2.981,43", "07.10.2026 Bestellung 4711")], TODAY);
  assert.deepEqual(r.transactions.map((t) => t.amount_cents), [5998, 5998]);
  assert.equal(r.transactions[0].title, "H&M Online");
  assert.notEqual(r.transactions[0].key, r.transactions[1].key);
});

test("Ohne Zeitraum: aus den Buchungen; ohne jedes Vorzeichen entscheidet die Art", () => {
  const r = parseStatement([rows("03.11.2026 Lastschrift Stadtwerke 120,00", "05.11.2026 Gutschrift Gehalt 2.000,00")], TODAY);
  assert.deepEqual(r.period, { from: "2026-11-03", to: "2026-11-05", guessed: true });
  assert.deepEqual(r.transactions.map((t) => t.debit), [true, false]);
});

test("Namen und Arten", () => {
  assert.equal(titleOf(["Lastschrift", "Spotify AB", "P1234567890 Spotify Premium MREF+ SPOT00042 CRED+ DE11ZZZ00000012345"]), "Spotify AB");
  assert.equal(titleOf(["Bargeldauszahlung", "GA Sparkasse Musterstadt"]), "Bargeld (Geldautomat)");
  assert.equal(titleOf(["Überweisung", "Familienkasse"]), "Familienkasse");
  assert.equal(kindOf("Debitk. Zahlung EDEKA"), "Kartenzahlung");
  assert.equal(kindOf("Dauerauftrag Sparplan"), "Dauerauftrag");
});

const CARD = [rows("Abrechnungsdatum: 30.01.2027",
  "Umsatzaufstellung vom 31.12.2026 bis 30.01.2027 Verfügungsrahmen", "Karteninhaber/in: Erika-Maria Muster 5.000 EUR", "Mastercard 1234 56XX XXXX 7890",
  "Saldo Vormonat 410,20-",
  "09.01. 30.12. Ausgleich Kreditkartensaldo vom 30.12.26 410,20+",
  "02.01. 30.12. SPARDA-BANK MUSTER DEU SB-LA-W 300,00-", "02.01. 12.01. Einzug vom Referenzkonto für Bargeldverf. 300,00+",
  "02.01. 31.12. REWE Musterstadt DEU Musterstadt 100,89-",
  "07.01. 06.01. AMZN Mktp DE*AB1CD2EF3 LUX LUXEMBOURG 63,96-", "Mobil bezahlter Umsatz",
  "09.01. 08.01. PAYPAL *erika_muster DEU 35314369001 1.000,00-", "Mobil bezahlter Umsatz",
  "Seite: 1 von 2 Zwischensaldo 1.164,85-"),
rows("Umsatzaufstellung vom 31.12.2026 bis 30.01.2027", "Übertrag 1.164,85-",
  "20.01. 18.01. COFFEE HOUSE USA New York 12,50 USD 1,08 11,57-",
  "28.01. 28.01. Belastung auf Karte 48,00-", "Kumulierter Jahresumsatz seit 10.2026 7.037,47-",
  "Seite: 2 von 2 Saldo 1.224,42-")];

test("Kreditkartenabrechnung: Belegdatum mit richtigem Jahr, Händler ohne Ort, Summe passt zum Saldo", () => {
  const r = parseStatement(CARD, TODAY);
  assert.equal(r.card, true);
  assert.deepEqual(r.period, { from: "2026-12-31", to: "2027-01-30" });
  assert.deepEqual(r.transactions.filter((t) => t.debit).map((t) => [t.date, t.amount_cents, t.title, t.kind]), [
    ["2026-12-30", 30000, "Bargeld (Geldautomat)", "Bargeld"],
    ["2026-12-31", 10089, "REWE Musterstadt", "Kreditkarte"],
    ["2027-01-06", 6396, "Amazon", "Kreditkarte"],
    ["2027-01-08", 100000, "PayPal · erika muster", "Eigenes Konto"],
    ["2027-01-18", 1157, "COFFEE HOUSE", "Kreditkarte"],
    ["2027-01-28", 4800, "Belastung auf Karte", "Kreditkarte"],
  ]);
  assert.deepEqual(r.total, { cents: 122442, ok: true });
  const missing = parseStatement([CARD[0], CARD[1].filter((x) => !x.text.includes("COFFEE"))], TODAY);
  assert.equal(missing.total.ok, false, "fehlende Buchung fällt auf");
});

test("Kreditkarte: Namen der Händler", () => {
  assert.deepEqual(["dm.de sagt Danke DEU Karlsruhe", "PAYPAL *KAFFEEROEST DEU 98515551711", "WWW.AMAZON.* 9A14M9AD5 LUX LUXEMBOURG", "MCDONALDS 01172 DEU MUSTERSTADT", "Muster Retail GmbH DEU Koblenz"].map(cardTitle),
    ["dm.de", "PayPal · KAFFEEROEST", "Amazon", "MCDONALDS", "Muster Retail"]);
});

test("Kartenzahlungen auf dem Girokonto sind keine Kreditkartenabrechnung", () => {
  assert.equal(isCardStatement("Kontoauszug 11/2026 Kartenzahlung Debit Mastercard Karte 1234 56XX XXXX 7890"), false);
});

test("Kreditkarte mit Einkäufen ohne Vorzeichen: alter/neuer Saldo und Einzahlung sind keine Ausgaben", () => {
  const r = parseStatement([rows("Muster Bank S.A.", "Rechnung Mastercard Gold (Kreditkartennummer: ************1234)",
    "Abrechnung vom 04.05.2026 bis 03.06.2026 Rechnung vom 03.06.2026", "Datum Beschreibung Ort Betrag EUR", "ALTER SALDO 1.000,00",
    "19.05.2026 EINZAHLUNG -115,00", "28.05.2026 Tankstelle Musterstadt 12,34", "03.06.2026 SOLLZINSEN 20,50", "03.06.2026 NEUER SALDO 917,84",
    "Mindestbetrag fällig am 22.06.2026 30,00")], TODAY);
  assert.equal(r.issuer, "Muster");
  assert.deepEqual(r.transactions.map((t) => [t.date, t.amount_cents, t.debit, t.kind]), [["2026-05-19", 11500, false, "Gutschrift"],
    ["2026-05-28", 1234, true, "Kreditkarte"], ["2026-06-03", 2050, true, "Zinsen"]]);
  assert.deepEqual(r.total, { cents: 91784, ok: true });
});

test("Kontoauszug mit PN-Nummern: Empfänger als Name, Umbuchung und Kreditrate erkannt, Zeitraum aus den Kontoständen", () => {
  const r = parseStatement([rows("Eheleute", "Erika-Maria und Max Muster", "alter Kontostand vom 30.12.2025 1.000,00 H",
    "02.01. 02.01. EINZUGSERMAECHTIGUNG PN:931 27,06 S", "Musterleben Lebensversicherung a.G.", "ABO: 27.12.25 - 21.01.26 EREF: 1",
    "02.01. 02.01. SEPA-Ueberweisung PN:900 200,00 S", "Erika Muster", "Konsum IBAN: DE00123456780000000000",
    "02.01. 02.01. EINZUGSERMAECHTIGUNG PN:931 114,22 S", "KREDITBANK", "Darlehensrate 4711",
    "13.01. 13.01. EINZUGSERMAECHTIGUNG PN:931 11,99 S", "PayPal Europe S.a.r.l. et Cie S.C.A", "1047539065883/PP.7860.PP/. Wolke International Unlimi",
    "ted Company, Ihr Einkauf bei Wolke International Unlim", "ited Company EREF: 1047539065883",
    "26.01. 26.01. GUTSCHRIFT PN:932 100,00 H", "Oma Muster", "neuer Kontostand vom 30.01.2026 746,73 H")], TODAY);
  assert.deepEqual(r.period, { from: "2025-12-31", to: "2026-01-30" });
  assert.deepEqual(r.transactions.map((t) => [t.title, t.kind, t.debit]), [["Musterleben Lebensversicherung", "Lastschrift", true],
    ["Erika Muster", "Eigenes Konto", true], ["KREDITBANK", "Kreditrate", true],
    ["PayPal · Wolke International Unlimited Company", "Lastschrift", true], ["Oma Muster", "Gutschrift", false]]);
  assert.deepEqual(r.total, { cents: 74673, ok: true });
});
