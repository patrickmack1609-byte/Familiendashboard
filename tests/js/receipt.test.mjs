// Auswertung von Kassenzetteln (ohne Browser):  node --test tests/js/
import { test } from "node:test";
import assert from "node:assert/strict";
import { parseReceipt, parseItems, knownStore } from "../../public/receipt.js";

const CATS = [{ id: 1, name: "Drogerie" }, { id: 2, name: "Freizeit" }, { id: 3, name: "Kleidung" }, { id: 4, name: "Lebensmittel" }];
const TODAY = new Date(2026, 11, 11, 12);

test("Supermarkt: Summe, Datum, Kategorie", () => {
  const r = parseReceipt(`REWE Markt GmbH
Musterstraße 1, 12345 Musterstadt
Vollmilch 3,5%        1,19 B
Bananen               1,79 B
Kaffee                6,99 B
Pfand                 0,25 B
---------------------------
SUMME EUR            10,22
Geg. BAR             20,00
Rückgeld              9,78
MwSt 7%  Netto 9,55  0,67
Datum: 09.12.2026  Uhrzeit 17:42`, CATS, TODAY);
  assert.equal(r.amount_cents, 1022);
  assert.equal(r.spent_on, "2026-12-09");
  assert.equal(r.store, "REWE");
  assert.equal(r.category_id, 4);
  assert.deepEqual(r.sure, { amount: true, date: true, category: true });
});

test("Drogerie mit 'Zu zahlen' und zweistelligem Jahr", () => {
  const r = parseReceipt(`dm-drogerie markt
Windeln Gr. 4        12,95
Zahnpasta             1,45
Zwischensumme        14,40
Zu zahlen EUR        14,40
EC-Karte             14,40
05.12.26 10:03`, CATS, TODAY);
  assert.equal(r.amount_cents, 1440);
  assert.equal(r.spent_on, "2026-12-05");
  assert.equal(r.category_id, 1);
});

test("Betrag in der nächsten Zeile, OCR-Fehler O statt 0", () => {
  const r = parseReceipt(`Bäckerei Huber
Brezen 4x
SUMME
  7,2O
11.12.2026`, CATS, TODAY);
  assert.equal(r.amount_cents, 720);
  assert.equal(r.store, "Bäckerei");
  assert.equal(r.category_id, 4);
});

test("Unbekanntes Geschäft: erste Zeile, größter Betrag als unsichere Summe", () => {
  const r = parseReceipt(`Spielwaren Sonnenschein
Puzzle               14,99
Malbuch               4,50
irgendwas
`, CATS, TODAY);
  assert.equal(r.store, "Spielwaren Sonnenschein");
  assert.equal(r.amount_cents, 1499);
  assert.equal(r.sure.amount, false);
  assert.equal(r.category_id, null);
  assert.equal(r.spent_on, null);
});

test("Datum in der Zukunft oder ungültig wird ignoriert", () => {
  assert.equal(parseReceipt("Summe 5,00\n31.02.2026\n01.03.2027", CATS, TODAY).spent_on, null);
});

test("Tausenderpunkt", () => {
  assert.equal(parseReceipt("Gesamtbetrag 1.249,00 EUR", CATS, TODAY).amount_cents, 124900);
});

test("Leerer Text", () => {
  const r = parseReceipt("", CATS, TODAY);
  assert.equal(r.amount_cents, null);
  assert.equal(r.store, null);
});

test("Rechnung (PDF-Text): Rechnungsbetrag brutto, Rechnungsdatum vor Lieferdatum", () => {
  const text = [
    "Elektro Meier GmbH", "Hauptstraße 5, 80331 München", "Rechnung Nr. 2026-1187",
    "Lieferdatum: 02.12.2026", "Rechnungsdatum: 30.11.2026", "Fällig am 14.12.2026",
    "Pos. Artikel Menge Preis", "1 Waschmaschine Montage 1 75,62", "Summe netto 75,62", "zzgl. 19 % MwSt 14,37",
    "Rechnungsbetrag brutto 89,99 €", "Zahlbar ohne Abzug bis 14.12.2026",
  ].join("\n");
  const r = parseReceipt(text, [], new Date(2026, 11, 10));
  assert.equal(r.amount_cents, 8999);
  assert.equal(r.sure.amount, true);
  assert.equal(r.spent_on, "2026-11-30");
  assert.equal(r.store, "Elektro Meier GmbH");
});

test("Rechnung mit ausgeschriebenem Monat und Gesamtbetrag inkl. MwSt", () => {
  const r = parseReceipt("Stadtwerke\nDatum: 3. Dezember 2026\nNettobetrag 100,00\nGesamtbetrag inkl. MwSt 119,00", [], new Date(2026, 11, 10));
  assert.equal(r.amount_cents, 11900);
  assert.equal(r.spent_on, "2026-12-03");
});

// Beispiel-Bon (erfunden), aufgebaut wie ein REWE-eBon als PDF
const EBON = `Musterstraße 1
12345 Musterstadt
EUR
SALAMISTICKS BIO 4,98 B
2 Stk x 2,49
BANANE BIO 1,71 B
0,859 kg x 1,99 EUR/kg
F.SCHLAGRAHM 32 3,57 B
3 Stk x 1,19
REISW.O.SALZZUG. 1,59 B
2x Tomaten 3,00 -0,98 B
LEERGUT EINWEG -0,75 A
PFAND 0,25 EURO 0,25 A *
--------------------------------------
SUMME EUR 11,37
Geg. Mastercard EUR 11,37
Datum: 05.06.2026
TSE-Transaktion: 96287`;

test("Bon-Posten: Name, Menge, Preis; Rabatt und Leergut nicht", () => {
  const r = parseItems(EBON);
  assert.deepEqual(r.lines.map((l) => [l.raw, l.quantity, l.price_cents]), [
    ["SALAMISTICKS BIO", 2, 498], ["BANANE BIO", 1, 171], ["F.SCHLAGRAHM 32", 3, 357], ["REISW.O.SALZZUG.", 1, 159], ["PFAND 0,25 EURO", 1, 25]]);
  assert.equal(r.key, "05.06.2026|96287|11,37");
});

test("Bon-Posten: ohne TSE kein Schlüssel", () => {
  assert.equal(parseItems("BUTTER 2,99 B\nSUMME 2,99").key, null);
});

test("Apotheke → Arzneimittel, ohne diese Kategorie Drogerie", () => {
  const MED = [...CATS, { id: 5, name: "Arzneimittel" }];
  for (const shop of ["Marien-Apotheke", "Stadtapotheke", "Rathausapotheke", "Müller Apotheke"]) {
    const text = `${shop}\nIbuprofen 400   5,97\nSumme EUR   5,97\n05.12.2026`;
    assert.equal(parseReceipt(text, MED, TODAY).category_id, 5, shop);
    assert.equal(parseReceipt(text, CATS, TODAY).category_id, 1, shop);
    assert.equal(knownStore(text, MED).category_id, 5, shop);
  }
  assert.equal(parseReceipt("dm-drogerie markt\nReiseapotheke 5,95\nSumme EUR 5,95", MED, TODAY).category_id, 1);
});
