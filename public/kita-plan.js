// Speiseplan-PDF eines KiTa-Caterers → Tage mit Gerichten (nur Auswertung, ohne Oberfläche).
// Zwei Formen, erkannt am Inhalt, nicht am Anbieter:
//  - Wochenblatt: „Montag, 21. Dezember 2026“, darunter ein Gericht je Zeile, Allergene in eigenen Spalten.
//  - Tabelle: Spalten Montag bis Freitag, je Zeile eine Woche („KW 51 / 14.12 - 18.12“, ohne Jahr).

/** Version des Lesers: erhöhen, wenn sich die Auswertung ändert, dann werden vorhandene PDFs neu gelesen. */
export const KITA_PARSER = 1;

const DAYS = ["montag", "dienstag", "mittwoch", "donnerstag", "freitag"];
const MONTHS = ["januar", "februar", "märz", "april", "mai", "juni", "juli", "august", "september", "oktober", "november", "dezember"];
const VEGGIE = /^(vegi|veggie|vegetarisch|veg\.)\s*:\s*/i;
// Statt eines Gerichts steht da, warum es keins gibt
const CLOSED = /heilig\s*abend|weihnacht(en|stag)|silvester|neujahr|heilige drei könige|rosenmontag|faschingsdienstag|karfreitag|ostermontag|himmelfahrt|pfingstmontag|fronleichnam|allerheiligen|tag der (arbeit|deutschen einheit)|feiertag|brückentag|ferien|geschlossen|kein essen|entfällt/i;
const CEREALS = /^(weizen|roggen|gerste|hafer|dinkel)$/i;

const DAY_MS = 86400000;
const isoUtc = (t) => new Date(t).toISOString().slice(0, 10);
/** Montag der ISO-Woche als UTC-Zeit. */
function isoMonday(year, week) {
  const jan4 = Date.UTC(year, 0, 4);
  return jan4 + ((week - 1) * 7 - ((new Date(jan4).getUTCDay() + 6) % 7)) * DAY_MS;
}
const textOf = (parts) => [...parts].sort((a, b) => a.x - b.x).map((p) => p.s).join(" ").replace(/\s+/g, " ").trim();

/** Stücke mit (fast) gleicher Höhe zu Zeilen, von oben nach unten. */
function linesOf(parts, tolerance = 3) {
  const lines = [];
  for (const p of [...parts].sort((a, b) => b.y - a.y)) {
    const last = lines[lines.length - 1];
    if (last && last.y - p.y <= tolerance) last.parts.push(p);
    else lines.push({ y: p.y, parts: [p] });
  }
  return lines.map((l) => ({ y: l.y, text: textOf(l.parts) }));
}

/** Allergen-Kürzel aus Klammern entfernen, Zutaten behalten: „(Hähnchen,I)“ → „(Hähnchen)“, „(A,Weizen)“ → „“. */
function stripAllergens(text) {
  return text.replace(/\(([^()]*)\)/g, (all, inner) => {
    const words = inner.split(",").map((w) => w.trim()).filter(Boolean);
    if (!words.some((w) => /^[A-Z]\d?$/.test(w))) return all;
    const keep = words.filter((w) => !/^[A-Z]\d?$/.test(w) && !CEREALS.test(w));
    return keep.length ? `(${keep.join(", ")})` : "";
  }).replace(/\s+/g, " ").trim();
}

/** Umbrochene Gerichte in einer Tabellenzelle wieder zusammensetzen. */
function joinLines(lines) {
  const out = [];
  for (const raw of lines) {
    const text = stripAllergens(raw);
    if (!text) continue;
    const prev = out[out.length - 1];
    if (prev == null) { out.push(text); continue; }
    if (/-$/.test(prev) && /^\p{Lu}/u.test(text)) out[out.length - 1] = prev + text;
    else if (/^[(\p{Ll}]/u.test(text)                     // „mit …“, „und …“, „(Couscous)“
      || /(^|\s)\p{Ll}+$/u.test(prev)                     // „… vom“, „… niederbayerischen“
      || (/bäcker$/i.test(prev) && /^\p{Lu}\p{Ll}+$/u.test(text))) out[out.length - 1] = `${prev} ${text}`;   // Name des Bäckers
    else out.push(text);
  }
  return out;
}

function dayOf(day, dishes) {
  const veggie = [], main = [], notes = [];
  for (const d of dishes) {
    if (CLOSED.test(d)) notes.push(d);
    else if (VEGGIE.test(d)) veggie.push(d.replace(VEGGIE, ""));
    else if (/^(vegi|veggie)-/i.test(d)) veggie.push(d);
    else main.push(d);
  }
  return { day, dishes: main, veggie, note: notes.join(", ") };
}

// ---------- Wochenblatt ----------

function parseSheet(parts) {
  const heading = new RegExp(String.raw`^(?:${DAYS.join("|")}),?\s+(\d{1,2})\.\s*(${MONTHS.join("|")})\s+(\d{4})`, "i");
  const heads = [];
  for (const p of parts) {
    const m = p.s.match(heading);
    if (m) heads.push({ x: p.x, y: p.y, time: Date.UTC(Number(m[3]), MONTHS.indexOf(m[2].toLowerCase()), Number(m[1])) });
  }
  if (!heads.length) return [];
  heads.sort((a, b) => b.y - a.y);
  // Rechts stehen Allergene, unten Siegel und Mitteilungen
  const right = Math.min(...parts.filter((p) => /^(allergene|anliefern|ausgabe|temperatur)$/i.test(p.s) && p.x > heads[0].x + 100).map((p) => p.x), Infinity);
  const gap = heads.length > 1 ? Math.max(...heads.slice(1).map((h, i) => heads[i].y - h.y)) : 80;
  const days = heads.map((h, i) => {
    const bottom = i + 1 < heads.length ? heads[i + 1].y : h.y - gap;
    const cell = parts.filter((p) => p.y < h.y - 3 && p.y > bottom + 3 && p.x < Math.min(right, h.x + 260) && Math.abs(p.x - h.x) < 200
      && !/^(anliefern|ausgabe|zertifizierung|eu|bio)$/i.test(p.s) && !/informationen/i.test(p.s));
    return dayOf(isoUtc(h.time), linesOf(cell).map((l) => stripAllergens(l.text)).filter((t) => /\p{L}{2}/u.test(t)));
  });
  return addHolidays(days, linesOf(parts).map((l) => l.text).join(" "));
}

/** „Betriebsferien vom 24.12.2026 bis zum 10. Januar 2027“: diese Werktage ohne Essen kennzeichnen. */
function addHolidays(days, text) {
  const date = String.raw`(\d{1,2})\.\s*(\d{1,2}\.|${MONTHS.join("|")})\s*(\d{4}|\d{2}(?!\d))?`;
  const m = text.match(new RegExp(String.raw`(\p{Lu}\p{Ll}*ferien)\s+(?:sind\s+)?(?:vom|von)\s+${date}\s*(?:bis|-|–)\s*(?:(?:einschließlich|zum|den)\s+)*${date}`, "iu"));
  if (!m) return days.filter((d) => d.dishes.length || d.veggie.length || d.note);
  const month = (s) => (/^\d/.test(s) ? parseInt(s, 10) - 1 : MONTHS.indexOf(s.toLowerCase()));
  const full = (y) => (y ? (y.length === 2 ? 2000 + Number(y) : Number(y)) : null);
  const planYear = Number(days[0].day.slice(0, 4));
  const y2 = full(m[7]) ?? full(m[4]) ?? planYear;
  const to = Date.UTC(y2, month(m[6]), Number(m[5]));
  let from = Date.UTC(full(m[4]) ?? y2, month(m[3]), Number(m[2]));
  if (from > to && !m[4]) from = Date.UTC(y2 - 1, month(m[3]), Number(m[2]));
  const byDay = new Map(days.map((d) => [d.day, d]));
  if (from <= to && to - from < 60 * DAY_MS) {
    for (let t = from; t <= to; t += DAY_MS) {
      const weekday = new Date(t).getUTCDay();
      const key = isoUtc(t);
      // Nur nach vorn auffüllen, nie Tage vor diesem Plan
      if (weekday === 0 || weekday === 6 || key < days[0].day) continue;
      const d = byDay.get(key) ?? { day: key, dishes: [], veggie: [], note: "" };
      if (!d.dishes.length && !d.note) d.note = m[1];
      byDay.set(key, d);
    }
  }
  return [...byDay.values()].filter((d) => d.dishes.length || d.veggie.length || d.note).sort((a, b) => a.day.localeCompare(b.day));
}

// ---------- Tabelle ----------

function parseTable(parts, today) {
  const cols = DAYS.map((name) => parts.find((p) => p.s.toLowerCase() === name)).map((p) => p && { x: p.x + p.w / 2, y: p.y });
  if (cols.some((c) => !c)) return [];
  const width = (cols[4].x - cols[0].x) / 4;
  const head = Math.min(...cols.map((c) => c.y));
  const weeks = [];
  for (const p of parts) {
    const m = p.y < head && p.x + p.w / 2 < cols[0].x - width / 2 && p.s.match(/^KW\s*(\d{1,2})\b/i);
    if (!m) continue;
    // Zeitraum steht unter der KW; die Mitte beider Zeilen ist die Mitte der Tabellenzeile
    const range = parts.find((q) => q !== p && q.y < p.y && p.y - q.y < 25 && Math.abs(q.x + q.w / 2 - p.x - p.w / 2) < 30 && /^\d{1,2}\.\d{1,2}/.test(q.s));
    const start = range?.s.match(/^(\d{1,2})\.(\d{1,2})/);
    weeks.push({ week: Number(m[1]), y: range ? (p.y + range.y) / 2 : p.y, start: start && [Number(start[1]), Number(start[2])] });
  }
  weeks.sort((a, b) => b.y - a.y);
  const days = [];
  weeks.forEach((w, i) => {
    const up = i ? (weeks[i - 1].y - w.y) / 2 : null;
    const down = i + 1 < weeks.length ? (w.y - weeks[i + 1].y) / 2 : null;
    const top = w.y + (up ?? Math.min(down ?? Infinity, head - w.y - 5));
    const bottom = w.y - (down ?? up ?? (head - w.y - 5));
    const monday = mondayFor(w, today);
    if (monday == null) return;
    cols.forEach((c, d) => {
      const cell = parts.filter((p) => p.y < top && p.y > bottom && p.w < width * 1.3 && Math.abs(p.x + p.w / 2 - c.x) < width / 2);
      const entry = dayOf(isoUtc(monday + d * DAY_MS), joinLines(linesOf(cell).map((l) => l.text)));
      if (entry.dishes.length || entry.veggie.length || entry.note) days.push(entry);
    });
  });
  return days;
}

/** Jahr zur Kalenderwoche finden: das, bei dem KW und Datum zusammenpassen und das am nächsten an heute liegt. */
function mondayFor({ week, start }, today) {
  const y = today.getFullYear();
  const options = [y - 1, y, y + 1].map((year) => isoMonday(year, week));
  const matching = start ? options.filter((t) => [-1, 0, 1].some((n) => {
    const s = Date.UTC(new Date(t).getUTCFullYear() + n, start[1] - 1, start[0]);
    return s >= t && s < t + 7 * DAY_MS;
  })) : options;
  return (matching.length ? matching : options).sort((a, b) => Math.abs(a - today) - Math.abs(b - today))[0] ?? null;
}

/**
 * Auswertung einer Seite.
 * @param parts  Textstücke {x, y (nach oben), w, s}
 * @returns [{ day: "JJJJ-MM-TT", dishes: [], veggie: [], note }]
 */
export function parseKitaPage(parts, today = new Date()) {
  const clean = parts.map((p) => ({ ...p, s: p.s.replace(/\s+/g, " ").trim() })).filter((p) => p.s);
  const sheet = parseSheet(clean);
  return sheet.length ? sheet : parseTable(clean, today);
}

/** Alle Seiten einer geöffneten PDF (PDF.js) lesen. */
export async function readKitaPlan(pdf, today = new Date()) {
  const byDay = new Map();
  for (let n = 1; n <= Math.min(pdf.numPages, 10); n++) {
    const { items } = await (await pdf.getPage(n)).getTextContent();
    const parts = items.filter((it) => it.str?.trim()).map((it) => ({ x: it.transform[4], y: it.transform[5], w: it.width || 0, s: it.str }));
    for (const d of parseKitaPage(parts, today)) if (!byDay.has(d.day)) byDay.set(d.day, d);
  }
  return [...byDay.values()].sort((a, b) => a.day.localeCompare(b.day));
}
