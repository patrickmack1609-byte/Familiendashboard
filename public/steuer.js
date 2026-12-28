// Ungefähre Simulation von Lohnsteuer, Einkommensteuer und Rückerstattung (Budgetplanung → Steuererklärung).
// Alle Beträge in Euro. Vereinfacht: ohne Kirchensteuer, Soli, Progressionsvorbehalt und weitere Einkünfte.

/**
 * Werte je Jahr; für neue Jahre hier ergänzen, ohne Eintrag gilt das nächstliegende bekannte Jahr.
 * tarif: § 32a EStG [Grundfreibetrag, Ende Zone 2, Ende Zone 3, Ende Zone 4, a (Zone 2), a (Zone 3)]
 * klasse5: Grenzen aus § 39b Abs. 2 Satz 7; rv/kv: Beitragsbemessungsgrenzen Renten-/Krankenversicherung im Jahr
 * kind: Kinder- und Betreuungsfreibetrag je Kind (beide Eltern), kindergeld: je Kind im Jahr
 */
export const TAX_YEARS = {
  2025: { tarif: [12096, 17443, 68480, 277825, 932.3, 176.64], klasse5: [13785, 34240, 222260], rv: 96600, kv: 66150, kind: 9600, kindergeld: 3060 },
  2026: { tarif: [12348, 17799, 69878, 277825, 914.51, 173.1], klasse5: [14071, 34939, 222260], rv: 101400, kv: 69750, kind: 9756, kindergeld: 3108 },
};
export const ALLOWANCE = 1230;          // Arbeitnehmer-Pauschbetrag
const SPECIAL = 36;                     // Sonderausgaben-Pauschbetrag je Person
const CARE = { share: 0.8, max: 4800 }; // Kinderbetreuung: anerkannter Anteil, höchstens je Kind
const HOUSE = { share: 0.2, service: 4000, craft: 1200 };   // § 35a: höchste Ermäßigung im Jahr

export const taxYear = (year) => { const known = Object.keys(TAX_YEARS).map(Number); return Math.max(Math.min(year, Math.max(...known)), Math.min(...known)); };

/** Einkommensteuer nach Grundtarif, auf volle Euro abgerundet. */
export function incomeTax(year, taxable) {
  const [free, z2, z3, z4, a, b] = TAX_YEARS[taxYear(year)].tarif;
  const x = Math.max(0, Math.floor(taxable));
  const zone2 = (v) => { const y = (v - free) / 10000; return (a * y + 1400) * y; };
  const zone3 = (v) => { const z = (v - z2) / 10000; return (b * z + 2397) * z + zone2(z2); };
  if (x <= free) return 0;
  if (x <= z2) return Math.floor(zone2(x));
  if (x <= z3) return Math.floor(zone3(x));
  return Math.floor(zone3(z3) + 0.42 * (Math.min(x, z4) - z3) + 0.45 * Math.max(0, x - z4));
}
const splitting = (year, x) => 2 * incomeTax(year, x / 2);

/** Abziehbare Beiträge zu Renten- (9,3 %) und Kranken-/Pflegeversicherung (rund 10 %), geschätzt aus dem Brutto. */
export function insurance(year, gross) {
  const v = TAX_YEARS[taxYear(year)];
  return 0.093 * Math.min(gross, v.rv) + 0.1 * Math.min(gross, v.kv);
}

/** Übers Jahr einbehaltene Lohnsteuer nach Steuerklasse 1 bis 6 (§ 39b EStG, vereinfacht). */
export function wageTax(year, gross, cls, kids = 0) {
  const single = cls === 2 ? 4260 + 240 * Math.max(0, kids - 1) : 0;   // Entlastungsbetrag für Alleinerziehende
  const x = Math.max(0, gross - insurance(year, gross) - (cls === 6 ? 0 : ALLOWANCE + SPECIAL) - single);
  if (cls === 3) return splitting(year, x);
  if (cls < 5) return incomeTax(year, x);
  const [w1, w2, w3] = TAX_YEARS[taxYear(year)].klasse5;
  const base = (v) => Math.max(2 * (incomeTax(year, 1.25 * v) - incomeTax(year, 0.75 * v)), 0.14 * v);
  if (x <= w1) return Math.floor(base(x));
  const upTo = (v) => Math.min(base(v), base(w1) + 0.42 * (v - w1));
  if (x <= w2) return Math.floor(upTo(x));
  return Math.floor(upTo(w2) + 0.42 * (Math.min(x, w3) - w2) + 0.45 * Math.max(0, x - w3));
}

/** Eigenanteil bei außergewöhnlichen Belastungen (§ 33 EStG), stufenweise. */
export function ownShare(income, kids, joint) {
  const rates = kids > 2 ? [0.01, 0.01, 0.02] : kids ? [0.02, 0.03, 0.04] : joint ? [0.04, 0.05, 0.06] : [0.05, 0.06, 0.07];
  return rates[0] * Math.min(income, 15340) + rates[1] * Math.max(0, Math.min(income, 51130) - 15340) + rates[2] * Math.max(0, income - 51130);
}

/**
 * Wie ein Eintrag „Sonderausgaben“ in der Simulation zählt: "voll", "betreuung" (80 %, höchstens 4.800 € je Kind) oder "nein":
 * Versicherungen und Vorsorge bringen neben der Krankenversicherung meist nichts mehr (Höchstbetrag 1.900 €), bei Riester
 * hängt der Vorteil von den Zulagen ab. Von Hand eingetragene Beträge zählen voll.
 */
export function specialRule({ source, name = "", category = "" }) {
  if (source === "manual") return "voll";
  const text = `${name} ${category}`;
  if (/rürup|basisrente|spende|kirchensteuer/i.test(name)) return "voll";
  if (/kinderbetreuung|krippe|kindergarten|kita|tagesmutter|\bhort\b/i.test(text)) return "betreuung";
  if (/versicherung|haftpflicht|vorsorge|riester|rente/i.test(text)) return "nein";
  return "voll";
}

/** Eine Einkommensteuer: für beide zusammen (joint) oder für eine Person. */
function assess(year, people, kids, joint) {
  const v = TAX_YEARS[taxYear(year)];
  const sum = (fn) => people.reduce((s, p) => s + fn(p), 0);
  const half = joint ? 1 : 0.5;   // Einzelveranlagung: Höchstbeträge und Kinder je zur Hälfte
  const income = sum((p) => Math.max(0, p.gross - Math.max(ALLOWANCE, p.werbung)));
  const special = sum((p) => p.sonder) + Math.min(sum((p) => p.betreuung) * CARE.share, CARE.max * kids * half);
  const burden = Math.max(0, sum((p) => p.belastung) - ownShare(income, kids, joint));
  const taxable = Math.max(0, income - sum((p) => insurance(year, p.gross)) - Math.max(SPECIAL * people.length, special) - burden);
  const tariff = (x) => (joint ? splitting(year, x) : incomeTax(year, x));
  // Günstigerprüfung: Kinderfreibeträge statt Kindergeld, wenn das weniger Steuer ergibt
  const plain = tariff(taxable), withKids = tariff(taxable - v.kind * kids * half) + v.kindergeld * kids * half;
  const credit = Math.min(HOUSE.share * sum((p) => p.haushalt), HOUSE.service * half) + Math.min(HOUSE.share * sum((p) => p.handwerk), HOUSE.craft * half);
  // Die Ermäßigung senkt die Steuer höchstens auf 0; das verrechnete Kindergeld bleibt davon unberührt
  const kidsBetter = withKids < plain;
  const tax = kidsBetter ? Math.max(0, withKids - v.kindergeld * kids * half - credit) + v.kindergeld * kids * half : Math.max(0, plain - credit);
  return { taxable: Math.round(taxable), tax: Math.round(tax), kidsBetter };
}

/**
 * people: [{ id, gross, cls, withheld (null = schätzen), werbung, sonder, betreuung, belastung, haushalt, handwerk }]
 * refund > 0 = Rückerstattung, < 0 = Nachzahlung. Bei Einzelveranlagung zusätzlich je Person (parts).
 */
export function simulate({ year, people, kids = 0, joint = true }) {
  const list = people.map((p) => ({ werbung: 0, sonder: 0, betreuung: 0, belastung: 0, haushalt: 0, handwerk: 0, ...p,
    withheld: p.withheld ?? wageTax(year, p.gross, p.cls, kids), estimated: p.withheld == null }));
  const together = joint && list.length === 2;
  const parts = (together ? [list] : list.map((p) => [p])).map((group) => {
    const r = assess(year, group, kids, together);
    const withheld = group.reduce((s, p) => s + p.withheld, 0);
    return { ids: group.map((p) => p.id), withheld, ...r, refund: withheld - r.tax };
  });
  const total = (k) => parts.reduce((s, p) => s + p[k], 0);
  return { people: list, parts, withheld: total("withheld"), taxable: total("taxable"), tax: total("tax"), refund: total("refund"), kidsBetter: parts.some((p) => p.kidsBetter) };
}
