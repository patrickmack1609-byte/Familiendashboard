// Prüffälle für die Steuer-Simulation, die im Browser (public/steuer.js) und auf dem Server (backend/src/TaxSimulation.php)
// gleich rechnen muss. Nach Änderungen an steuer.js neu schreiben: node tests/steuer-faelle.mjs
import { writeFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { incomeTax, wageTax, projectYear, ownShare, specialRule, simulate } from "../public/steuer.js";

const FILE = fileURLToPath(new URL("./steuer-faelle.json", import.meta.url));

export function cases() {
  let seed = 7;   // feste Zufallszahlen: immer dieselben Fälle
  const rnd = () => (seed = (seed * 48271) % 2147483647) / 2147483647;
  const pick = (list) => list[Math.floor(rnd() * list.length)];
  const euro = (max) => Math.round(rnd() * max * 100) / 100;
  const out = { incomeTax: [], wageTax: [], projectYear: [], ownShare: [], specialRule: [], simulate: [] };
  for (const year of [2024, 2025, 2026, 2027]) {
    for (const x of [0, 12348, 12349, 17443, 17800, 45000.5, 69879, 120000, 300000]) out.incomeTax.push([[year, x], incomeTax(year, x)]);
    for (let cls = 1; cls <= 6; cls++) for (const g of [0, 9000, 16000, 33000, 61234.56, 98000, 280000]) { const kids = pick([0, 1, 2, 3]); out.wageTax.push([[year, g, cls, kids], wageTax(year, g, cls, kids)]); }
  }
  for (let i = 0; i < 80; i++) {
    const base = pick([0, euro(9000), euro(9000)]);
    const months = Array.from({ length: 12 }, () => { const source = pick(["erfasst", "erfasst", "erfasst", "simuliert", "leer"]); return { gross: source === "leer" ? 0 : pick([base, base, base + euro(6000)]), source }; });
    const slips = months.flatMap((m, k) => (m.source === "erfasst" && rnd() < 0.6 ? [{ month: k + 1, taxGross: pick([null, Math.round(m.gross * 97) / 100]), tax: pick([null, euro(1800)]),
      taxGrossYtd: pick([null, Math.round(base * (k + 1) * 100) / 100]), taxYtd: pick([null, euro(1500 * (k + 1))]) }] : []));
    const input = { year: pick([2025, 2026]), current: rnd() < 0.5, months, slips, recent: pick([[], [euro(6000), euro(6000), euro(6000)]]), cls: pick([1, 3, 4, 5]), kids: pick([0, 2]) };
    out.projectYear.push([input, projectYear(input)]);
  }
  for (const [i, k, j] of [[12000, 0, false], [30000, 2, true], [90000, 1, true], [90000, 3, true], [70000, 0, true]]) out.ownShare.push([[i, k, j], ownShare(i, k, j)]);
  for (const e of [["manual", "Versicherung", ""], ["item", "Spende Tierheim", ""], ["item", "Kita Beitrag", "Kinder"], ["expense", "Hort", ""], ["item", "Haftpflicht", "Versicherung"],
    ["item", "Riester", "Vorsorge"], ["item", "Rürup", "Vorsorge"], ["expense", "Schulgeld", "Kinder"]]) out.specialRule.push([e, specialRule({ source: e[0], name: e[1], category: e[2] })]);
  for (let i = 0; i < 80; i++) {
    const person = (id) => ({ id, gross: euro(130000), cls: pick([1, 3, 4, 5]), withheld: pick([null, euro(25000)]), werbung: euro(6000), sonder: euro(3000), betreuung: euro(9000), belastung: euro(8000), haushalt: euro(9000), handwerk: euro(9000) });
    const input = { year: pick([2025, 2026]), people: rnd() < 0.2 ? [person(1)] : [person(1), person(2)], kids: pick([0, 1, 2, 3]), joint: rnd() < 0.6 };
    const { parts, withheld, taxable, tax, refund } = simulate(input);
    out.simulate.push([input, { parts, withheld, taxable, tax, refund }]);
  }
  return out;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) writeFileSync(FILE, JSON.stringify(cases()) + "\n");
