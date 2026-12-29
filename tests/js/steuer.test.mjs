import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { cases } from "../steuer-faelle.mjs";
import { incomeTax, wageTax, projectYear, ownShare, specialRule, simulate, taxYear } from "../../public/steuer.js";

const person = (x) => ({ id: 1, gross: 60000, cls: 4, withheld: null, ...x });

test("Einkommensteuertarif 2026 wie § 32a EStG", () => {
  assert.equal(incomeTax(2026, 12348), 0);
  assert.equal(incomeTax(2026, 17799), 1034);
  assert.equal(incomeTax(2026, 69879), Math.floor(0.42 * 69879 - 11135.63));
  assert.equal(incomeTax(2026, 100000), Math.floor(0.42 * 100000 - 11135.63));
  assert.equal(incomeTax(2026, 300000), Math.floor(0.45 * 300000 - 19470.38));
  assert.equal(incomeTax(2025, 100000), Math.floor(0.42 * 100000 - 10911.92));
  assert.equal(taxYear(2027), 2026);
  assert.equal(taxYear(2020), 2025);
});

test("Steuerklassen: III zieht weniger ab als IV, V und VI mehr", () => {
  const t = (cls) => wageTax(2026, 50000, cls);
  assert.equal(t(1), t(4));
  assert.ok(t(3) < t(4) && t(4) < t(5) && t(5) < t(6), [t(3), t(4), t(5), t(6)].join());
  assert.ok(t(2) < t(1));
  for (const cls of [5, 6]) for (let g = 0, last = 0; g < 320000; g += 500) { const v = wageTax(2026, g, cls); assert.ok(v >= last, `${cls}/${g}`); last = v; }
});

test("Ohne Abzüge: allein mit Klasse I keine Erstattung, gemeinsam mit IV/IV der Splittingvorteil", () => {
  assert.equal(simulate({ year: 2026, people: [person({ cls: 1 })] }).refund, 0);
  const same = simulate({ year: 2026, people: [person(), person({ id: 2 })] });
  assert.ok(Math.abs(same.refund) <= 2, `gleiches Gehalt: ${same.refund}`);
  const diff = simulate({ year: 2026, people: [person({ gross: 90000 }), person({ id: 2, gross: 30000 })] });
  assert.ok(diff.refund > 500);
  const apart = simulate({ year: 2026, joint: false, people: [person({ gross: 90000 }), person({ id: 2, gross: 30000 })] });
  assert.equal(apart.refund, 0);
  assert.equal(apart.parts.length, 2);
});

test("III/V statt IV/IV: gleiche Jahressteuer, weniger Erstattung", () => {
  const run = (a, b) => simulate({ year: 2026, people: [person({ gross: 90000, cls: a }), person({ id: 2, gross: 30000, cls: b })] });
  assert.equal(run(3, 5).tax, run(4, 4).tax);
  assert.ok(run(3, 5).refund < run(4, 4).refund);
});

test("Werbungskosten wirken erst über 1.230 €, eingetragene Lohnsteuer ersetzt die Schätzung", () => {
  const run = (x) => simulate({ year: 2026, people: [person({ cls: 1, ...x })] });
  assert.equal(run({ werbung: 1230 }).refund, 0);
  const r = run({ werbung: 2230 }).refund;
  assert.ok(r > 280 && r < 420, String(r));
  assert.equal(run({ withheld: 12000 }).refund, 12000 - run({}).tax);
  assert.equal(run({ sonder: 36 }).refund, 0);
  assert.ok(run({ sonder: 1036 }).refund > 280);
});

test("Kinderbetreuung 80 %, § 35a und Eigenanteil", () => {
  const run = (x, kids = 1) => simulate({ year: 2026, kids, people: [person({ cls: 1, ...x })] });
  const base = run({}).taxable;
  assert.equal(base - run({ betreuung: 2000 }).taxable, 1600 - 36);
  assert.equal(base - run({ betreuung: 100000 }).taxable, 2400 - 36, "einzeln: halber Höchstbetrag");
  assert.equal(run({}).tax - run({ handwerk: 1000 }).tax, 200);
  assert.equal(run({}).tax - run({ handwerk: 100000 }).tax, 600);
  assert.equal(ownShare(51130, 2, true), 0.02 * 15340 + 0.03 * 35790);
  assert.equal(run({ belastung: 500 }).tax, run({}).tax, "unter dem Eigenanteil");
  assert.ok(run({ belastung: 5000 }).tax < run({}).tax);
});

test("Kinderfreibetrag nur, wenn er mehr bringt als das Kindergeld", () => {
  const run = (gross) => simulate({ year: 2026, kids: 2, people: [person({ gross }), person({ id: 2, gross })] });
  assert.equal(run(40000).kidsBetter, false);
  assert.equal(run(100000).kidsBetter, true);
});

test("Sonderausgaben: Versicherungen zählen nicht, Betreuung anteilig, eigene Einträge voll", () => {
  const rule = (name, more) => specialRule({ source: "item", name, ...more });
  assert.equal(rule("Haftpflicht"), "nein");
  assert.equal(rule("Riester-Rente"), "nein");
  assert.equal(rule("Krippe", { category: "Kinderbetreuung" }), "betreuung");
  assert.equal(rule("Spende Tierheim"), "voll");
  assert.equal(specialRule({ source: "manual", name: "Riester nach Zulagen" }), "voll");
});

const year = (gross, upTo = 12, rest = "leer") => Array.from({ length: 12 }, (_, i) => (i < upTo ? { gross, source: "erfasst" } : { gross: 0, source: rest }));
const run = (x) => projectYear({ year: 2026, current: true, cls: 4, months: year(5000), ...x });

test("Hochrechnung: fehlende Monate nur im laufenden Jahr, ganzes Jahr = Jahreslohnsteuer", () => {
  assert.deepEqual([run({}).gross, run({}).withheld, run({}).planned], [60000, wageTax(2026, 60000, 4), 0]);
  const part = run({ months: year(5000, 7) });
  assert.deepEqual([part.gross, part.planned, part.months], [60000, 5, 12]);
  assert.deepEqual([run({ months: year(5000, 7), current: false }).gross, run({ months: year(5000, 7), current: false }).planned], [35000, 0]);
  // Neues Jahr ohne Eintrag: übliches Gehalt der letzten Monate
  assert.equal(run({ months: year(0, 0), recent: [5000, 9000, 5000] }).gross, 60000);
  assert.equal(run({ months: year(0, 0) }).withheld, 0);
});

test("Hochrechnung: Beginn im März, Bonus zählt einmal, nicht für die übrigen Monate", () => {
  const months = year(5000, 9);
  months[0] = months[1] = { gross: 0, source: "leer" };
  assert.equal(run({ months }).gross, 50000);
  // Zehn Monate Gehalt, monatlich einbehalten wie bei zwölf: mehr als die Jahressteuer auf 50.000 €
  assert.ok(run({ months }).withheld > wageTax(2026, 50000, 4));
  const bonus = year(5000, 10);
  bonus[5] = { gross: 12000, source: "erfasst" };
  assert.equal(run({ months: bonus }).gross, 67000);
});

test("Hochrechnung: echte Lohnsteuer ersetzt die Schätzung und verbessert die übrigen Monate", () => {
  const month = wageTax(2026, 60000, 4) / 12;
  const slip = (m, tax, more) => ({ month: m, taxGross: 5000, tax, taxGrossYtd: null, taxYtd: null, ...more });
  const slips = [1, 2, 3].map((m) => slip(m, month * 1.1));
  const p = run({ months: year(5000, 3), slips });
  assert.equal(p.taxMonths, 3);
  assert.ok(Math.abs(p.withheld - month * 1.1 * 12) < 2, String(p.withheld));
  const all = run({ slips: Array.from({ length: 12 }, (_, i) => slip(i + 1, 700 + i)) });
  assert.deepEqual([all.withheld, all.taxMonths], [12 * 700 + 66, 12]);
  // Jahreswerte des Nachweises gelten bis zu diesem Monat, Steuerbrutto kleiner als Brutto
  const ytd = run({ months: year(5000, 8), slips: [slip(8, 800, { taxGross: 4900, taxGrossYtd: 39500, taxYtd: 6500 })] });
  assert.deepEqual([ytd.gross, ytd.taxMonths, ytd.planned], [39500 + 4 * 4900, 8, 4]);
  assert.ok(ytd.withheld > 6500 + 4 * 650 && ytd.withheld < 6500 + 4 * 900, String(ytd.withheld));
  // Neuer Arbeitgeber: Jahreswerte kennen nur einen Teil des Jahres und zählen nicht
  assert.equal(run({ months: year(5000, 8), slips: [slip(8, 800, { taxGrossYtd: 10000, taxYtd: 1600 })] }).taxMonths, 1);
});

test("Gemeinsame Prüffälle mit dem Server sind aktuell (sonst: node tests/steuer-faelle.mjs)", () => {
  const stored = JSON.parse(readFileSync(new URL("../steuer-faelle.json", import.meta.url), "utf8"));
  assert.deepEqual(JSON.parse(JSON.stringify(cases())), stored);
});
