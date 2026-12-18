// Verdienstnachweis (Gehaltsabrechnung) auslesen: Brutto, Netto/Auszahlung und Abrechnungsmonat.
// Läuft nur im Browser auf dem Text aus PDF.js oder der Texterkennung (siehe receipt.js).
// Gängige Aufbauten (DATEV, Lexware, SAP, Sage …) benennen die Zeilen ähnlich, die Reihenfolge
// der Spalten unterscheidet sich aber. Deshalb gibt es Kandidaten und ein Sicherheits-Flag.

const MONTHS = ["januar", "februar", "märz", "april", "mai", "juni", "juli", "august", "september", "oktober", "november", "dezember"];

// Betrag: 5.200,00 | 5200,00 | 5 200,00 (Texterkennung) | 5.200,00- (negativ)
const AMOUNT = /(?<![\d,.])(\d{1,3}(?:[.  ]\d{3})+|\d+)\s?,\s?(\d{2})(?!\d)/g;

const GROSS = [
  /gesamt[\s-]*brutto/i, /brutto[\s-]*gesamt/i, /summe\s+brutto/i, /brutto[\s-]*bez(ü|ue)ge/i, /brutto[\s-]*verdienst/i,
  /brutto[\s-]*entgelt/i, /brutto\s+monat/i, /^\W*brutto\b/i,
];
// Auszahlung = was aufs Konto kommt (nach VWL, Kantine, Dienstwagen …), das zählt für die Planung
const PAYOUT = [/auszahlungs?[\s-]*betrag/i, /(ü|ue)berweisung(sbetrag)?/i, /^\W*auszahlung\b/i, /zahlbetrag/i];
const NET = [/gesetzl(\.|iches)?\s*netto/i, /netto[\s-]*verdienst/i, /netto[\s-]*bez(ü|ue)ge/i, /netto[\s-]*entgelt/i, /netto[\s-]*lohn/i, /gesamt[\s-]*netto/i, /^\s*netto\b/i];
const NOT_MONTHLY = /(jahr|kumul|lfd\.?\s*jahr|seit\s+jan|ytd)/i;

/** "5.200,00" → 520000 Cent */
export function cents(text) {
  const m = String(text).match(/(\d{1,3}(?:[.  ]\d{3})+|\d+)\s?,\s?(\d{2})/);
  if (!m) return null;
  return Number(m[1].replace(/[.  ]/g, "")) * 100 + Number(m[2]);
}

function amounts(line) {
  return [...line.matchAll(AMOUNT)].map((m) => Number(m[1].replace(/[.  ]/g, "")) * 100 + Number(m[2]));
}

/** Erster Betrag in der Zeile mit dem Stichwort (oder in der nächsten Zeile, wenn die Zahl darunter steht). */
function find(lines, patterns) {
  const found = [];
  for (const [pi, re] of patterns.entries()) {
    lines.forEach((line, i) => {
      const m = line.match(re);
      if (!m || NOT_MONTHLY.test(line.slice(0, m.index + m[0].length + 1))) return;
      let values = amounts(line.slice(m.index + m[0].length));
      if (!values.length && lines[i + 1]) values = amounts(lines[i + 1]);
      values = values.filter((v) => v >= 1000);   // unter 10 € ist kein Monatsgehalt
      if (values.length) found.push({ cents: values[0], rank: pi, line: i });
    });
  }
  return found.sort((a, b) => a.rank - b.rank || a.line - b.line);
}

/** Abrechnungsmonat als "JJJJ-MM". */
export function findMonth(text) {
  // Rückrechnungen („Rückrechnung für den Monat 07 / 2026“) nennen frühere Monate: nicht als Abrechnungsmonat nehmen
  const t = text.toLowerCase().split("\n").filter((l) => !/r(ü|ue)ckrechnung|differenz/.test(l)).join("\n");
  const label = /(abrechnungs(monat|zeitraum|periode)|abrechnung\s+(für|fuer|vom|monat)|lohnzahlungszeitraum|monat|zeitraum|periode|\bfür|\bfuer)\s*:?\s*/g;
  const pick = (s) => {
    let m = s.match(new RegExp(`\\b(${MONTHS.join("|")}|jänner|maerz)\\s*(20\\d{2})\\b`));
    if (m) {
      const idx = m[1] === "jänner" ? 0 : m[1] === "maerz" ? 2 : MONTHS.indexOf(m[1]);
      return `${m[2]}-${String(idx + 1).padStart(2, "0")}`;
    }
    m = s.match(/\b(\d{1,2})\.(\d{1,2})\.(20\d{2})\b/);   // Zeitraum 01.11.2026 – 30.11.2026
    if (m && +m[2] >= 1 && +m[2] <= 12) return `${m[3]}-${m[2].padStart(2, "0")}`;
    m = s.match(/\b(0?[1-9]|1[0-2])\s*[/.-]\s*(20\d{2}|\d{2})\b(?![.,]\d)/);
    if (m && m[2].length === 2) m[2] = `20${m[2]}`;
    if (m) return `${m[2]}-${m[1].padStart(2, "0")}`;
    m = s.match(/\b(20\d{2})\s*[/-]\s*(0[1-9]|1[0-2])\b/);
    if (m) return `${m[1]}-${m[2]}`;
    return null;
  };
  for (const m of t.matchAll(label)) {
    const hit = pick(t.slice(m.index + m[0].length, m.index + m[0].length + 40));
    if (hit) return hit;
  }
  // ohne Stichwort: der häufigste Monat mit Jahreszahl
  const count = new Map();
  for (const line of t.split("\n")) {
    const hit = pick(line);
    if (hit) count.set(hit, (count.get(hit) || 0) + 1);
  }
  return [...count.entries()].sort((a, b) => b[1] - a[1])[0]?.[0] ?? null;
}

/** Welcher Elternteil? Vorname im Text (nur wenn genau einer passt). */
function findPerson(text, parents) {
  const t = text.toLowerCase();
  const hits = parents.filter((p) => p.name && new RegExp(`(^|[^\\p{L}])${p.name.toLowerCase().replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}([^\\p{L}]|$)`, "u").test(t));
  return hits.length === 1 ? hits[0].id : null;
}

/**
 * Verdienstnachweis auswerten.
 * @param text      Text der Abrechnung (PDF.js oder Texterkennung)
 * @param parents   [{id, name}] zur Zuordnung über den Vornamen
 * @returns {{gross_cents, net_cents, payout_cents, netto_cents, month, profile_id, sure, candidates}}
 *   net_cents = Auszahlungsbetrag, sonst Nettoverdienst. sure = alles gefunden und stimmig.
 */
export function parsePayslip(text, parents = []) {
  let lines = String(text || "").replace(/\r/g, "").split("\n").map((l) => l.replace(/[ \t]+/g, " ").trim()).filter(Boolean);
  // Rückrechnungen für frühere Monate (Differenzdarstellung) folgen dem Hauptmonat: nicht mitlesen
  const back = lines.findIndex((l) => /r(ü|ue)ckrechnung\s+f(ü|ue)r|differenzdarstellung/i.test(l));
  if (back > 5) lines = lines.slice(0, back);
  const gross = find(lines, GROSS);
  const payout = find(lines, PAYOUT);
  const netto = find(lines, NET);
  const g = gross[0]?.cents ?? null;
  // Kein Jahreswert: Netto bzw. Auszahlung höchstens 1,5 × Brutto (Auszahlung kann über Brutto liegen,
  // z. B. mit steuerfreier Reisekostenerstattung; gleich hoch z. B. beim Minijob)
  const below = (list) => list.find((x) => g == null || x.cents <= g * 1.5)?.cents ?? null;
  const p = below(payout);
  const n = below(netto);
  const net = p ?? n;
  const month = findMonth(lines.join("\n"));
  const sure = g != null && net != null && month != null && net <= g * 1.5 && net >= g * 0.3;
  const uniq = (list) => [...new Set(list.map((x) => x.cents))].slice(0, 4);
  return {
    gross_cents: g, net_cents: net, payout_cents: p, netto_cents: n, month,
    profile_id: findPerson(lines.join("\n"), parents), sure,
    candidates: { gross: uniq(gross), net: uniq([...payout, ...netto]) },
  };
}
