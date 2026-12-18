// Auswertung von Kontoauszügen (ohne Browser):  node --test tests/js/
// Die Zeilen entsprechen dem, was PDF.js aus den Beispiel-PDFs in tests/js/kontoauszuege/ liest.
import { test } from "node:test";
import assert from "node:assert/strict";
import { parseStatement, findPeriod, titleOf, kindOf } from "../../public/statement.js";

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
