import test from "node:test";
import assert from "node:assert/strict";
import { needsRx, mentionsRx, parsePositions, suggestArt, advise, bonusOf, shareOf, isMedical, parseBonusLetter, personOf, isOtc, benefitOf, supplementClaims, expectedRefund, barmer } from "../../public/gesundheit-regeln.js";

const DOCTOR = `Privatärztliche Liquidation
Rechnungsdatum: 20.11.2026  Rechnungs-Nr. 4711
Diagnose: Bronchitis
Datum Ziffer Bezeichnung Anz. Faktor EUR
12.11.26 1 Beratung, auch telefonisch 1 2,300 10,72
7 Vollständige körperliche Untersuchung 1 2,300 21,45
14.11.26 GOÄ 5 Symptombezogene Untersuchung 2,3 x 1 10,72 €
3550 Blutbild 1 1,15 4,02
Porto 1,60
Zwischensumme 48,51
Rechnungsbetrag 48,51 EUR
Zahlbar bis 20.12.2026 auf Konto DE00 1234`;

test("Arztrechnung: Positionen mit Datum, Ziffer, Faktor und Betrag, ohne Summen", () => {
  const p = parsePositions(DOCTOR);
  assert.deepEqual(p.map((x) => [x.date, x.code, x.factor, x.cents]), [["2026-11-12", "1", 2.3, 1072], ["2026-11-12", "7", 2.3, 2145],
    ["2026-11-14", "5", 2.3, 1072], ["2026-11-14", "3550", 1.15, 402], ["2026-11-14", "", null, 160]]);
  assert.equal(p[0].text, "Beratung, auch telefonisch");
  assert.equal(p.reduce((s, x) => s + x.cents, 0), 4851, "Summe wie auf der Rechnung");
  assert.ok(isMedical(DOCTOR));
  assert.ok(!isMedical("REWE Markt\nSUMME 12,00"));
});

test("Zahnarzt: Zahn vor der Ziffer, Beträge mit Tausenderpunkt", () => {
  const p = parsePositions("03.02.2026 36 2060 Kompositfüllung einflächig 1 2,3 68,17\n17, 16 1040 Professionelle Zahnreinigung 28 2,3 101,40\n2210 Vollkrone 1 2,3 1.217,28");
  assert.deepEqual(p.map((x) => [x.code, x.cents]), [["2060", 6817], ["1040", 10140], ["2210", 121728]]);
  assert.equal(suggestArt({ positions: p }).art, "behandlung", "Zahnreinigung und Füllung auf einer Rechnung");
  assert.equal(suggestArt({ positions: p.slice(2) }).art, "zahnersatz");
  assert.equal(suggestArt({ positions: p.slice(1, 2) }).art, "vorsorge");
});

const pos = (...codes) => codes.map((code) => ({ code, text: "Leistung", cents: 1000 }));

test("Art der Rechnung: Vorsorge nur ohne weitere Leistungen", () => {
  assert.equal(suggestArt({ positions: pos("26") }).art, "vorsorge", "U-Untersuchung");
  assert.equal(suggestArt({ positions: pos("1", "375") }).art, "vorsorge", "Impfung mit Beratung");
  const mixed = suggestArt({ positions: pos("26", "5", "3550") });
  assert.equal(mixed.art, "behandlung");
  assert.deepEqual(mixed.other, ["5 Leistung", "3550 Leistung"]);
  assert.equal(suggestArt({ positions: pos("1", "750") }).art, "behandlung", "Auflichtmikroskopie ohne das Wort Vorsorge");
  assert.equal(suggestArt({ positions: pos("1", "7", "750"), description: "Hautkrebsvorsorge" }).art, "vorsorge");
  assert.equal(suggestArt({ positions: pos("29", "3562.H1") }).art, "vorsorge");
  assert.equal(suggestArt({ description: "Kinderarzt U7a" }).art, "vorsorge");
  assert.equal(suggestArt({ positions: pos("26", "413") }).art, "vorsorge", "U3 mit Hüftscreening");
  assert.equal(suggestArt({ positions: pos("413") }).art, "behandlung", "Hüftultraschall ohne das Wort Vorsorge");
  assert.equal(suggestArt({ positions: pos("29", "3511", "3585.H1") }).art, "vorsorge", "Check-up mit Nierenwerten");
  assert.equal(suggestArt({ positions: pos("0010", "Ä1") }).art, "vorsorge", "Kontrolle beim Zahnarzt");
  assert.equal(suggestArt({ description: "Kinderarzt U11" }).art, "behandlung", "U11 steht nicht im Verzeichnis");
  assert.equal(suggestArt({ description: "Kinderarzt U8" }).art, "vorsorge");
  assert.equal(suggestArt({ description: "Apotheke", category: "Arzneimittel" }).art, "ohne", "ohne Haken nicht einreichbar");
});

test("Haken „auf Rezept“ nur bei Arznei- und Hilfsmitteln", () => {
  assert.ok(needsRx({ category: "Arzneimittel", description: "Nasenspray" }));
  assert.ok(needsRx({ category: "Medizinische Leistungen", description: "Sanitätshaus Einlagen" }));
  assert.ok(!needsRx({ category: "Medizinische Leistungen", description: "Hautarzt" }));
  assert.ok(!needsRx({ category: "Arzneimittel", description: "Impfstoff FSME" }), "Impfung");
  const brille = { category: "Medizinische Leistungen", description: "Brille Optik Muster" };
  assert.deepEqual([needsRx(brille), needsRx({ ...brille, free: true }), needsRx({ category: "Arzneimittel", description: "Salbe", free: true })], [true, false, true], "Zusatzversicherung");
  assert.deepEqual([suggestArt(brille).art, suggestArt({ ...brille, free: true }).art], ["ohne", "behandlung"]);
  assert.deepEqual(["Privatrezept Dr. A", "Ibuprofen rezeptfrei", "Grünes Rezept", "Ärztliche Verordnung"].map(mentionsRx), [true, false, false, true]);
  const list = [{ id: 1, cents: 5000, refund_cents: null, submitted: false, category: "Arzneimittel", description: "Apotheke", positions: [] }];
  assert.equal(advise({ invoices: list, bonus: 170000 }).verdict, "leer");
  assert.equal(advise({ invoices: [{ ...list[0], art: "rezept" }], bonus: 170000 }).claim, 5000);
});

test("Rückerstattung: Pauschale und Monatsbeiträge", () => {
  assert.equal(bonusOf({ tariff: "mb0", bonus_cents: 80000, flat_cents: 90000 }), 170000);
  assert.equal(bonusOf({ tariff: "mb0", bonus_cents: 0, flat_cents: 90000 }), null);
  assert.equal(bonusOf({ tariff: "andere", bonus_cents: 80000 }), null);
  assert.equal(bonusOf(null), null);
});

const inv = (id, cents, art, more = {}) => ({ id, cents, art, refund_cents: null, submitted: false, ...more });
const ids = (list) => list.map((x) => x.id);

test("Empfehlung: unter der Grenze nur Vorsorge einreichen, darüber alles", () => {
  const few = advise({ invoices: [inv(1, 30000, "behandlung"), inv(2, 8000, "vorsorge"), inv(3, 1500, "ohne")], bonus: 170000, taxCost: (c) => c * 0.3 });
  assert.equal(few.verdict, "behalten");
  assert.deepEqual([ids(few.submit), ids(few.keep)], [[2], [1]]);
  assert.deepEqual([few.net, few.claim, few.advantage], [119000, 30000, 89000]);
  const many = advise({ invoices: [inv(1, 130000, "behandlung"), inv(2, 8000, "vorsorge"), inv(3, 1500, "ohne")], bonus: 170000, taxCost: (c) => c * 0.3 });
  assert.equal(many.verdict, "einreichen");
  assert.deepEqual(ids(many.submit), [2, 1]);
  assert.equal(advise({ invoices: [inv(1, 100000, "zahnersatz")], bonus: 95000 }).verdict, "behalten", "nur 90 % werden erstattet");
});

test("Empfehlung: schon eingereicht, keine Rechnung, fehlende Angaben", () => {
  const lost = advise({ invoices: [inv(1, 5000, "behandlung", { submitted: true, refund_cents: 0 }), inv(2, 3000, "rezept")], bonus: 170000 });
  assert.equal(lost.verdict, "verloren");
  assert.deepEqual(ids(lost.submit), [2]);
  assert.equal(advise({ invoices: [inv(1, 8000, "vorsorge", { submitted: true, refund_cents: 8000 })], bonus: 170000 }).verdict, "leer", "Vorsorge schadet nicht");
  assert.equal(advise({ invoices: [inv(1, 8000, "behandlung")], bonus: null }).verdict, "angaben");
});

test("Anteile gehen genau auf", () => {
  assert.deepEqual([shareOf(1001, [3, 4], 3), shareOf(1001, [3, 4], 4), shareOf(1001, [3, 4], 1), shareOf(null, [3], 3)], [501, 500, 0, null]);
});

test("ARAG-Vertragsinformation: Rückerstattung je Person", () => {
  const text = `ARAG Kranken-
Mögliche Rückerstattung für 2026
18.02.2026
Versicherte Person Mögliche Rückerstattung für 2026 Fax
Paul-Emil Muster Beitragsrückerstattung 1.000,50 Euro (089) 000-000
Pauschalerstattung 900,00 Euro
Internet
Mia Sofie Muster Beitragsrückerstattung 400,20 Euro
Pauschalerstattung 450,00 Euro
Erstattungsbetrag gesamt 2.750,70 Euro
So berechnet sich Ihre Beitragsrückerstattung
Pauschalerstattung nach Tarifen
300 Euro 600 Euro 900 Euro`;
  const r = parseBonusLetter(text);
  assert.deepEqual(r, { year: 2026, date: "2026-02-18", total_cents: 275070, persons: [
    { name: "Paul-Emil Muster", bonus_cents: 100050, flat_cents: 90000 }, { name: "Mia Sofie Muster", bonus_cents: 40020, flat_cents: 45000 }] });
  const profiles = [{ id: 1, name: "Paul" }, { id: 2, name: "Mia" }, { id: 3, name: "Anna" }];
  assert.deepEqual(r.persons.map((p) => personOf(p.name, profiles)?.id), [1, 2]);
  assert.equal(personOf("Emma Muster", profiles), null);
  assert.equal(parseBonusLetter("Rechnung 12,00 Euro"), null);
});

test("Zusatzversicherungen: wer zahlt was, mit Jahresgrenzen", () => {
  const x = (id, description, cents, spent_on, more = {}) => ({ id, description, cents, spent_on, treated_on: null, category: "Medizinische Leistungen", positions: [], free: true, ...more });
  const list = [x(3, "Zahnreinigung", 9500, "2026-11-01"), x(1, "Brille Optik Muster", 5000, "2026-02-01"), x(2, "Kontaktlinsen", 6000, "2026-05-01"),
    x(4, "Hautarzt", 7000, "2026-06-01"), x(5, "Einlagen Sanitätshaus", 10000, "2026-06-02"), x(6, "Brille Optik Muster", 9000, "2026-12-01"), x(7, "Krone Zahnarzt", 80000, "2026-12-02")];
  const r = supplementClaims(["uni-gz", "vip-komfort"], list);
  const cents = (id) => r.get(id).map((c) => c.cents);
  assert.deepEqual([1, 2, 3, 4, 5, 6, 7].map(cents), [[5000], [3000], [5000], [], [2000], [0], [null, null]]);
  assert.deepEqual(expectedRefund(r, list.map((e) => ({ ...e, refund_cents: null }))), { cents: 15000, unknown: 1 });
  assert.match(r.get(6)[0].note, /ausgeschöpft/);
  assert.equal(benefitOf(x(8, "Chefarzt Klinikum", 1, "2026-01-01")), "klinik");
});

test("Arzneimittel ohne Rezept", () => {
  const x = { category: "Arzneimittel", description: "Nasenspray", positions: [], art: null };
  assert.deepEqual([x, { ...x, art: "rezept" }, { ...x, description: "Impfstoff FSME" }, { ...x, category: "Medizinische Leistungen", description: "Brille" }, { ...x, category: "Medizinische Leistungen", description: "Hautarzt" }].map(isOtc),
    [true, false, false, false, false]);
});

test("Zahnersatz mit Anteil der Kasse, Barmer 2026 und 2027", () => {
  const x = { id: 1, description: "Krone Dr. Muster", cents: 100000, kasse_cents: 50000, refund_cents: null, spent_on: "2026-05-01", treated_on: null, category: "Medizinische Leistungen", positions: [], free: true };
  const cents = (plans, more = {}) => supplementClaims(plans, [{ ...x, ...more }]).get(1).map((c) => c.cents);
  assert.deepEqual(cents(["vip-prestige"]), [70000], "80 % von 1.500 € minus 500 €");
  assert.deepEqual(cents(["vip-prestige", "bonusheft-10"]), [85000]);
  assert.deepEqual(cents(["uni-gz"]), [45000]);
  assert.deepEqual(cents(["uni-gz"], { kasse_cents: 100000 }), [60000], "30 % von 2.000 €");
  assert.deepEqual(cents(["uni-gz"], { kasse_cents: 400000 }), [50000], "mit der Kasse höchstens 90 %");
  assert.deepEqual(cents(["uni-gz", "vip-prestige", "bonusheft-10"]), [45000, 55000], "zusammen nie mehr als die Rechnung");
  assert.deepEqual(cents(["vip-prestige"], { kasse_cents: null }), [null]);
  const filling = { description: "Zahnarzt Füllung" };
  assert.deepEqual([cents(["vip-prestige"], { ...filling, kasse_cents: null }), cents(["vip-komfort"], { ...filling, kasse_cents: null }), cents(["vip-komfort"], { ...filling, kasse_cents: 0 }), cents(["vip-komfort"], filling)], [[100000], [null], [100000], [0]]);
  assert.match(barmer(2026, 10).zahnersatz.note, /75 %/);
  assert.match(barmer(2027, 10).zahnersatz.note, /65 %/);
  assert.match(barmer(2027).arznei.note, /7,50 €/);
  assert.deepEqual(supplementClaims(["barmer"], [{ ...x, description: "Reiseimpfung Hepatitis" }]).get(1).map((c) => [c.name, c.cents]), [["Barmer", null]]);
});
