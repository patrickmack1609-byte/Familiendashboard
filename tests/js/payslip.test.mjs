// Auswertung von Verdienstnachweisen (ohne Browser):  node --test tests/js/
// Beispieltexte sind erfunden, im Aufbau aber wie gängige Abrechnungen.
import { test } from "node:test";
import assert from "node:assert/strict";
import { parsePayslip, findMonth, cents } from "../../public/payslip.js";

const PARENTS = [{ id: 1, name: "Elternteil 1" }, { id: 2, name: "Alex" }];

test("DATEV-artig: Gesamt-Brutto, Netto-Verdienst, Auszahlungsbetrag", () => {
  const r = parsePayslip(`Abrechnung der Brutto/Netto-Bezüge für November 2026
Musterfirma GmbH · Personal-Nr. 00123
Herrn Alex Beispiel
Bezeichnung Betrag
Gehalt 4.850,00
Leistungszulage 350,00
Gesamt-Brutto 5.200,00
Steuer-Brutto 5.200,00
Lohnsteuer 812,33
Solidaritätszuschlag 0,00
KV-Beitrag 427,70
RV-Beitrag 483,60
Netto-Verdienst 3.312,45
VWL 40,00
Auszahlungsbetrag 3.272,45
Jahreswerte Gesamt-Brutto 57.200,00`, PARENTS);
  assert.equal(r.gross_cents, 520000);
  assert.equal(r.netto_cents, 331245);
  assert.equal(r.payout_cents, 327245);
  assert.equal(r.net_cents, 327245, "Auszahlung zählt");
  assert.equal(r.month, "2026-11");
  assert.equal(r.profile_id, 2);
  assert.equal(r.sure, true);
});

test("Spalten Monat und Jahr, Zeitraum als Datum, Zahl unter dem Stichwort", () => {
  const r = parsePayslip(`Entgeltabrechnung
Abrechnungszeitraum 01.03.2026 - 31.03.2026
Gesamtbrutto           3.980,12    11.940,36
Nettobezüge            2.701,09     8.103,27
Überweisung
2.651,09`);
  assert.equal(r.gross_cents, 398012);
  assert.equal(r.netto_cents, 270109);
  assert.equal(r.payout_cents, 265109);
  assert.equal(r.month, "2026-03");
  assert.equal(r.profile_id, null);
  assert.equal(r.sure, true);
});

test("Texterkennung mit Leerzeichen in Zahlen", () => {
  const r = parsePayslip(`Verdienstabrechnung Monat 02/2027
Brutto gesamt 4 100, 00
Netto 2 800,55`);
  assert.equal(r.gross_cents, 410000);
  assert.equal(r.net_cents, 280055);
  assert.equal(r.month, "2027-02");
  assert.equal(r.sure, true);
});

test("Unvollständig: nicht sicher", () => {
  const r = parsePayslip("Gesamt-Brutto 5.200,00\nLohnsteuer 812,33");
  assert.equal(r.gross_cents, 520000);
  assert.equal(r.net_cents, null);
  assert.equal(r.sure, false);
  assert.equal(parsePayslip("").sure, false);
});

test("Auszahlung über Brutto (Reisekosten), Jahreswert wird nicht genommen", () => {
  const r = parsePayslip(`Abrechnungsmonat 05/2026
Gesamtbrutto 1.800,00
Auszahlungsbetrag 21.600,00 2.100,00`);
  assert.equal(r.gross_cents, 180000);
  assert.equal(r.payout_cents, null, "erste Zahl ist hier der Jahreswert");
  const s = parsePayslip(`Abrechnungsmonat 05/2026\nGesamtbrutto 1.800,00\nReisekosten 300,00\nAuszahlungsbetrag 2.100,00`);
  assert.equal(s.net_cents, 210000);
  assert.equal(s.sure, true);
});

test("Großer Arbeitgeber: Rückrechnungen und Jahreswerte werden nicht genommen", () => {
  const r = parsePayslip(`Beispiel AG Datenstand: 14.08.2026 Erstellung: 19.08.2026 Seite 1 / 3
Verdienstnachweis
für August 2026
Stunden / Woche* Stunden / Monat* bezahlte Tage
Bezahltes Monatsentgelt L L J 6.000,00
Bruttoentgelt
Gesamtbrutto (EBeschV) 7.500,00 61.000,00
Lfd. Steuerbrutto 6.200,00 50.000,00
Nettoentgelt
Gesetzl. Netto (EBeschV) 4.700,00 38.000,00
Auszahlungsbetrag
Auszahlungsbetrag 5.100,00
Rückrechnung für den Monat 07 / 2026 (Differenzdarstellung)
Bruttoentgelt
Gesamtbrutto (EBeschV) 300,00
Gesetzl. Netto (EBeschV) 180,00`, PARENTS);
  assert.equal(r.month, "2026-08");
  assert.equal(r.gross_cents, 750000);
  assert.equal(r.netto_cents, 470000);
  assert.equal(r.payout_cents, 510000);
  assert.equal(r.net_cents, 510000);
  assert.equal(r.sure, true);
});

test("Foto vom Ausdruck (Texterkennung, Spalten ZV-/SV-/ST-Brutto)", () => {
  const r = parsePayslip(`Si MAI 2026 123+4/000000
GEHALTSABRECHNUNG
Lfd. Nr./Jahr für Monat/Jahr Rückrechnung bis
2/2026 05/2026
zv-Brutt D av-arutto Sr-Brusto Eav-Brutte
*k Brutto Monat 05/26 2.100,00 2.150,00 2.100,00 2.100,00 2.100,00
Krankenversicherung 8,945 % 2.150,00 190,00- 190,00-
7 _## Nettoentgelt gem. EBV 1.540,00
Betrag MAI 2026 1.540,00
=— *** Auszahlung 1.540,00`);
  assert.equal(r.gross_cents, 210000);
  assert.equal(r.net_cents, 154000);
  assert.equal(r.month, "2026-05");
  assert.equal(r.sure, true);
});

test("Monat und Beträge", () => {
  assert.equal(findMonth("Abrechnungsmonat: Dezember 2026"), "2026-12");
  assert.equal(findMonth("Periode 2026/07"), "2026-07");
  assert.equal(findMonth("nichts"), null);
  assert.equal(cents("1.234,56"), 123456);
  assert.equal(cents("12,30"), 1230);
});
