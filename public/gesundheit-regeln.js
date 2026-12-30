// Gesundheitskosten: Positionen einer Arztrechnung aus dem Text lesen, die Art der Rechnung vorschlagen und ausrechnen,
// ob Einreichen oder die Rückerstattung der Versicherung mehr bringt. Nur Rechnen, keine Oberfläche (Tests: tests/js/gesundheit.test.mjs).

export const ARTS = {
  behandlung: "Behandlung",
  rezept: "Arznei- oder Hilfsmittel auf Rezept",
  zahnersatz: "Zahnersatz, Kieferorthopädie",
  vorsorge: "Vorsorge oder Impfung",
  ohne: "nicht erstattungsfähig (z. B. ohne Rezept)",
};
/** Erstattungssatz im MedBest 0 je Art; Vorsorge gefährdet die Rückerstattung nicht. */
const RATES = { behandlung: 1, rezept: 1, zahnersatz: 0.9, vorsorge: 1, ohne: 0 };

/** Voreinstellung ARAG MedBest 0: Pauschale laut Bedingungsheft, Monatsbeiträge laut arag.de (Seite „Rückerstattung“, Dezember 2026);
 * Kinder bis zum Jahr vor dem 21. Geburtstag: halbe Pauschale. */
export const MB0 = { flat: 90000, flatChild: 45000 };

// ---------- Positionen lesen ----------

const MONEY = String.raw`-?(?:\d{1,3}(?:\.\d{3})+|\d{1,6}),\d{2}`;
const LINE = new RegExp(String.raw`^(?:(\d{1,2}\.\d{1,2}\.(?:\d{4}|\d{2})?)\s+)?(.*?)\s*(${MONEY})\s*(?:€|EUR)?\s*[A-Z*]?$`, "i");
const NOT_POSITION = /summe|gesamt|betrag|übertrag|uebertrag|rechnungs?(datum|nummer|-?nr)|zu zahlen|zahlbar|überweis|iban|konto|mwst|umsatzsteuer|bereits|anzahlung|guthaben|punktwert|seite \d/i;
const MATERIAL = /porto|versand|auslage|material|sachkosten|labor|impfstoff|serum/i;
const cents = (t) => Math.round(Number(t.replace(/\./g, "").replace(",", ".")) * 100);

function isoOf(text, fallbackYear) {
  const [d, m, y] = text.split(".");
  const year = y ? (y.length === 2 ? 2000 + Number(y) : Number(y)) : fallbackYear;
  const date = new Date(Date.UTC(year, Number(m) - 1, Number(d)));
  return year && date.getUTCMonth() === Number(m) - 1 && date.getUTCDate() === Number(d) ? date.toISOString().slice(0, 10) : null;
}

/**
 * Positionen einer Arzt- oder Zahnarztrechnung: Zeilen mit Ziffer (GOÄ/GOZ), Bezeichnung und Betrag, dazu Auslagen ohne Ziffer.
 * Steht das Datum nur in der ersten Zeile eines Tages, gilt es für die folgenden.
 * @returns {{date:string|null, code:string, text:string, factor:number|null, cents:number}[]}
 */
export function parsePositions(text) {
  const year = Number(text.match(/\b\d{1,2}\.\d{1,2}\.(20\d{2})\b/)?.[1]) || null;
  const out = [];
  let date = null;
  for (const raw of text.split(/\r?\n/)) {
    const line = raw.replace(/\s+/g, " ").trim();
    const m = line.match(LINE);
    if (!m || NOT_POSITION.test(line)) continue;
    if (m[1]) date = isoOf(m[1], year) ?? date;
    let rest = m[2].trim();
    // Zahnarzt: vor der Ziffer steht oft der Zahn („36 2060 Füllung“, „17, 16 1040 …“)
    rest = rest.replace(/^(?:(?:[1-8][1-8]|OK|UK)[, ]+)+(?=Ä?\d{4}[a-z]?\s)/i, "");
    const c = rest.match(/^(?:(?:GOÄ|GOZ|GOA|Ziffer|Ziff\.?|Nr\.?)\s*)*(Ä\s?\d{1,4}|\d{1,5}(?:\.?H\d)?[a-z]{0,2})\s+(?=\S)/i);
    let code = "";
    if (c) { code = c[1].replace(/\s/g, "").toUpperCase(); rest = rest.slice(c[0].length); } else if (!MATERIAL.test(rest)) continue;
    // Hinten: Anzahl, Faktor, Einzelbetrag
    const tail = rest.match(/(?:\s+(?:\d+(?:[.,]\d+)?|x|€|EUR|\*))+$/i)?.[0] ?? "";
    const factor = (tail.match(/\d+[.,]\d+/g) ?? []).map((v) => Number(v.replace(",", "."))).find((v) => v >= 0.5 && v <= 10) ?? null;
    const name = rest.slice(0, rest.length - tail.length).trim();
    if (!/\p{L}{3}/u.test(name)) continue;
    out.push({ date, code, text: name.slice(0, 200), factor, cents: cents(m[3]) });
  }
  return out;
}

export const isMedical = (text) => /\bGO[ÄZA]\b|gebührenordnung|\bdiagnose|\bpatient|\bliquidation|zahnarzt|\barzt\b|ärzt|praxis/i.test(text);

// ---------- Art der Rechnung ----------

// Vorsorge nach Ziffer 6 der Tarifbeschreibung MedBest (ARAG-Bedingungsheft). anchor: daran erkennt man sie,
// codes: was auf derselben Rechnung stehen darf, word: nur zusammen mit einem Wort wie „Vorsorge“ (die Ziffern gibt es auch bei Beschwerden).
const KIDS = ["413", "1401", "1409", "602", "250", "250A", "4030", "4035", "3789", "3790", "4078", "4079", "4210A", "3783", "4140", "3920", "3922", "3924", "3691", "3693A", "3737A", "3796A"];
const G = [
  { name: "Kinder-Vorsorge (U1 bis U10, J1)", anchor: ["25", "26"], codes: KIDS },
  { name: "Früherkennung bei Neugeborenen", anchor: ["413", "1401", "1409", "602", "4030"], codes: KIDS, word: true },
  { name: "Chlamydien-Screening (bis 25, einmal im Jahr)", anchor: ["4504A"], codes: ["298"] },
  { name: "Schwangerschafts-Vorsorge", anchor: ["23", "24"], codes: ["415", "3613", "3511", "250", "3982", "3985", "3517", "3504", "3550", "4232", "4387", "4395", "298", "4504A"] },
  { name: "Krebsvorsorge Frauen (ab 20, einmal im Jahr)", anchor: ["27"], codes: ["1070", "4851", "4815A", "298", "4783", "250", "3501", "3503", "3504", "3505", "3506", "418", "420"] },
  { name: "Krebsvorsorge Männer (ab 45, einmal im Jahr)", anchor: ["28"], codes: ["250", "3501", "3503", "3504", "3505", "3506"] },
  { name: "Gesundheits-Check (ab 35, einmal in 2 Jahren)", anchor: ["29"], codes: ["250", "651", "3560", "3562H1", "3563H1", "3564H1", "3565H1", "3583H1", "3585H1", "3511", "3531", "4643", "4406", "410", "420"] },
  { name: "Hautkrebs-Vorsorge (ab 35, einmal im Jahr)", anchor: ["750"], codes: ["1", "7"], word: true },
  { name: "Darmkrebs-Vorsorge (ab 50)", anchor: ["687", "3735A", "3736A"], codes: ["1", "261"], word: true },
  { name: "Mammografie-Screening (ab 30)", anchor: ["5266", "5298"], codes: ["1", "60A"], word: true },
  { name: "Osteoporose-Vorsorge (ab 50, einmal in 2 Jahren)", anchor: ["5380"], codes: ["410"], word: true },
  { name: "Schutzimpfung", anchor: ["375", "376", "377", "378"], codes: ["1", "5"] },
  { name: "Zahnvorsorge", anchor: ["0010", "1000", "1010", "1020", "1030", "1040"], codes: ["Ä1"] },
];
const VORSORGE_WORD = /vorsorge|früherkennung|screening/i;
const VORSORGE_NAME = /\bU ?(?:[1-9]a?|10)\b|\bJ ?1\b|vorsorge|früherkennung|impfung|impfstoff|präventionskurs|zahnreinigung|prophylaxe|\bPZR\b/i;
const DENTAL_NAME = /zahnersatz|\bkrone|zahnbrücke|implantat|prothese|kieferorthop|zahnspange/i;
// GOZ: Kronen/Brücken/Prothesen, Kieferorthopädie, Implantate
const isDentalCode = (c) => /^\d{4}$/.test(c) && ((c >= "2200" && c <= "2320") || (c >= "5000" && c <= "5340") || (c >= "6000" && c <= "6290") || (c >= "9000" && c <= "9170"));
/** Hilfsmittel wie Brille oder Einlagen, nicht aus der Apotheke */
export const isAid = ({ description = "", category = "" }) => /hilfsmittel|sanitätshaus|optik|brille|kontaktlinse|hörgerät/i.test(`${category} ${description}`) && !/arzneimittel|apotheke/i.test(`${category} ${description}`);
/** Arznei- und Hilfsmittel zahlt die Versicherung nur auf Rezept: dafür gibt es den Haken. Impfstoff zählt als Impfung. */
// free = Person mit Zusatzversicherung: die zahlt Hilfsmittel wie Brillen auch ohne Rezept
export const needsRx = ({ positions = [], description = "", category = "", free = false }) => (isAid({ description, category }) ? !free : /arzneimittel|apotheke/i.test(`${category} ${description}`))
  && !positions.some((p) => p.code) && !VORSORGE_NAME.test(description);
/** Arzneimittel ohne Haken „auf Rezept“ (Hilfsmittel und Impfungen nicht) */
export const isOtc = (x) => !isAid(x) && needsRx(x) && artOf(x) === "ohne";
/** Steht auf dem Beleg etwas von einem Rezept? (nicht „rezeptfrei“ und nicht das Grüne Rezept) */
export const mentionsRx = (text) => /(?<!grünes\s+)\b(privat)?rezept\b|verordnung|verordnet/i.test(text);
const norm = (code) => code.toUpperCase().replace(/[^0-9A-ZÄ]/g, "");

/**
 * Vorschlag für die Art einer Rechnung.
 * @returns {{art:string, why:string, other:string[], sure:boolean}} other: Positionen, die aus der Vorsorge eine Behandlung machen
 */
export function suggestArt({ positions = [], description = "", category = "", free = false }) {
  const name = `${description} ${positions.map((p) => p.text).join(" ")}`;
  const coded = positions.filter((p) => p.code);
  if (coded.length) {
    const hits = G.filter((g) => coded.some((p) => g.anchor.includes(norm(p.code))) && (!g.word || VORSORGE_WORD.test(name)));
    if (hits.length) {
      const allowed = new Set(hits.flatMap((g) => [...g.anchor, ...g.codes]));
      const other = coded.filter((p) => !allowed.has(norm(p.code))).map((p) => `${p.code} ${p.text}`);
      const label = hits.map((g) => g.name).join(", ");
      return other.length ? { art: "behandlung", why: `${label}, aber mit weiteren Leistungen`, other, sure: true } : { art: "vorsorge", why: label, other: [], sure: true };
    }
    if (coded.some((p) => isDentalCode(norm(p.code)))) return { art: "zahnersatz", why: "Zahnersatz oder Kieferorthopädie laut GOZ-Ziffern", other: [], sure: true };
    return { art: "behandlung", why: "keine Vorsorge laut Ziffern", other: [], sure: true };
  }
  if (VORSORGE_NAME.test(description)) return { art: "vorsorge", why: "nach der Bezeichnung", other: [], sure: false };
  if (needsRx({ positions, description, category, free })) return { art: "ohne", why: "ohne Haken „auf Rezept“", other: [], sure: true };
  if (DENTAL_NAME.test(description)) return { art: "zahnersatz", why: "nach der Bezeichnung", other: [], sure: false };
  return { art: "behandlung", why: "Positionen noch nicht gelesen", other: [], sure: false };
}

export const artOf = (x) => x.art ?? suggestArt(x).art;

// ---------- Einreichen oder Rückerstattung ----------

/** Was es ohne eingereichte Rechnungen zurück gibt (Cent): Pauschale und Monatsbeiträge. null = Angaben fehlen oder anderer Tarif. */
export function bonusOf(insurance) {
  if (insurance?.tariff !== "mb0" || !insurance.bonus_cents) return null;
  return insurance.flat_cents + insurance.bonus_cents;
}

/**
 * Jährliche ARAG-Vertragsinformation „Mögliche Rückerstattung für JJJJ“: Beitragsrückerstattung und Pauschalerstattung je Person.
 * @returns {{year:number, date:string|null, persons:{name:string, bonus_cents:number, flat_cents:number}[], total_cents:number|null}|null}
 */
export function parseBonusLetter(text) {
  const year = Number(text.match(/mögliche\s+rückerstattung\s+für\s+(20\d\d)/i)?.[1]);
  if (!year) return null;
  const amount = (label) => new RegExp(String.raw`${label}\s+(?:gesamt\s+)?(${MONEY})\s*(?:€|EUR)`, "i");
  const persons = [];
  let total = null, before = "";
  for (const line of text.split("\n").map((l) => l.replace(/\s+/g, " ").trim()).filter(Boolean)) {
    const bonus = line.match(amount("Beitragsrückerstattung")), flat = line.match(amount("Pauschalerstattung")), sum = line.match(amount("Erstattungsbetrag"));
    if (bonus) {
      // Name steht links in derselben Zeile, bei Fotos manchmal in der Zeile darüber
      const name = line.slice(0, bonus.index).trim() || before;
      persons.push({ name, bonus_cents: cents(bonus[1]), flat_cents: 0 });
    } else if (flat && persons.length) persons.at(-1).flat_cents = cents(flat[1]);
    else if (sum) { total = cents(sum[1]); break; }
    before = line;
  }
  if (!persons.length) return null;
  const head = text.match(/(?<!\d)(\d{2})\.(\d{2})\.(20\d\d)(?!\d)/);
  return { year, date: head ? `${head[3]}-${head[2]}-${head[1]}` : null, persons, total_cents: total };
}

/**
 * Zusatzversicherungen für gesetzlich Versicherte. share: Anteil, max: Höchstbetrag je Rechnung in Cent, yearly: Höchstbetrag im Jahr,
 * times: so oft im Jahr. Ohne share hängt die Leistung von der Kasse ab, dann nennt die App nur den Hinweis.
 * Quellen: docs/budgetplanung.md. Alte Verträge können abweichen.
 */
const HKP = "Vor der Behandlung den Heil- und Kostenplan einreichen.";
export const ZUSATZ = {
  "uni-gz": { name: "uniVersa uni-GZ", pays: { sehhilfe: { share: 1, yearly: 8000, note: "höchstens 80 € im Jahr, laut Bedingungen mit ärztlicher Verordnung und nach Vorleistung der Kasse" },
    hilfsmittel: { share: 0.2, note: "20 %, laut Bedingungen mit ärztlicher Verordnung und nach Vorleistung der Kasse" }, zahnersatz: { note: `30 %, mit der Kasse höchstens 90 %. ${HKP}` }, ausland: { note: "akute Behandlung im Ausland" } } },
  "uni-sz": { name: "uniVersa uni-SZ oder uni-SZ-E", pays: { klinik: { note: "Ein- oder Zweibettzimmer und Chefarzt; bei Verzicht darauf Tagegeld" } } },
  "vip-smart": { name: "die Bayerische V.I.P. dental Smart", pays: { zahnersatz: { note: "nur im Umfang der Regelversorgung" } } },
  "vip-komfort": { name: "die Bayerische V.I.P. dental Komfort", pays: { zahnreinigung: { share: 1, max: 5000, times: 2, note: "höchstens 50 €, zweimal im Jahr" },
    zahnbehandlung: { note: "100 %, wenn die Kasse dafür nichts zahlt" }, zahnersatz: { note: `60 bis 70 % je nach Bonusheft, mit der Kasse. ${HKP}` } } },
  "vip-prestige": { name: "die Bayerische V.I.P. dental Prestige", pays: { zahnreinigung: { share: 1, max: 8000, times: 2, note: "höchstens 80 €, zweimal im Jahr" },
    zahnbehandlung: { note: "100 %, abzüglich der Kasse" }, zahnersatz: { note: `80 bis 90 % je nach Bonusheft, mit der Kasse. ${HKP}` } } },
};

/** Wofür die Rechnung ist, aus Sicht der Zusatzversicherungen; null = keine davon. */
export function benefitOf(x) {
  const name = `${x.description ?? ""} ${(x.positions ?? []).map((p) => p.text).join(" ")}`;
  if (/ausland|urlaub/i.test(x.description ?? "")) return "ausland";
  if (/brille|optik|kontaktlinse|sehhilfe/i.test(name)) return "sehhilfe";
  if (isAid(x)) return "hilfsmittel";
  if (/zahnreinigung|prophylaxe|\bPZR\b/i.test(name)) return "zahnreinigung";
  if (artOf(x) === "zahnersatz") return "zahnersatz";
  if (/zahn|dental|kieferorth/i.test(name)) return "zahnbehandlung";
  if (/krankenhaus|klinik|stationär|wahlleistung|chefarzt/i.test(name)) return "klinik";
  return null;
}

/**
 * Was die Zusatzversicherungen zu den Rechnungen eines Jahres zahlen, in der Reihenfolge der Behandlung (für Jahresgrenzen).
 * @returns {Map<number, {name:string, cents:number|null, note:string}[]>} je Rechnung; leere Liste = keine Leistung
 */
export function supplementClaims(plans, invoices) {
  const used = {}, out = new Map();
  for (const x of [...invoices].sort((a, b) => (a.treated_on ?? a.spent_on).localeCompare(b.treated_on ?? b.spent_on) || a.id - b.id)) {
    const kind = artOf(x) === "ohne" ? null : benefitOf(x);
    const claims = [];
    let left = x.cents;
    for (const id of plans) {
      const pay = kind && ZUSATZ[id]?.pays[kind];
      if (!pay) continue;
      if (!pay.share) { claims.push({ name: ZUSATZ[id].name, cents: null, note: pay.note }); continue; }
      const u = (used[`${id} ${kind}`] ??= { cents: 0, times: 0 });
      const open = pay.times && u.times >= pay.times ? 0 : pay.yearly ? pay.yearly - u.cents : Infinity;
      const cents = Math.max(0, Math.min(left, Math.round(x.cents * pay.share), pay.max ?? Infinity, open));
      if (x.refund_cents === 0) { claims.push({ name: ZUSATZ[id].name, cents: 0, note: "abgelehnt" }); continue; }   // verbraucht nichts
      u.cents += cents;
      u.times += 1;
      left -= cents;
      claims.push({ name: ZUSATZ[id].name, cents, note: cents ? pay.note : `für dieses Jahr schon ausgeschöpft (${pay.note})` });
    }
    out.set(x.id, claims.some((c) => c.cents !== 0) ? claims.filter((c) => c.cents !== 0) : claims.map((c) => ({ ...c, cents: 0 })));
  }
  return out;
}

/** Person der App zu einem Namen im Schreiben („Paul-Emil Muster“ → Paul); null, wenn keine oder mehrere passen. */
export function personOf(name, profiles) {
  const words = name.toLowerCase().split(/[^\p{L}]+/u);
  const hits = profiles.filter((p) => words.includes(p.name.toLowerCase().split(/[^\p{L}]+/u)[0]));
  return hits.length === 1 ? hits[0] : null;
}

/** Anteil einer Person an einem Betrag; mehrere Personen teilen sich eine Rechnung gleich (Rest-Cents bei den ersten). */
export function shareOf(total, ids, pid) {
  const i = ids.indexOf(pid);
  if (i < 0 || total == null) return total == null ? null : 0;
  return Math.floor(total / ids.length) + (i < total % ids.length ? 1 : 0);
}

/**
 * Empfehlung für eine Person und ein Jahr. Eine einzige eingereichte Behandlung kostet die ganze Rückerstattung,
 * deshalb gibt es nur zwei sinnvolle Wege: alles einreichen oder nur Vorsorge und Impfungen.
 * @param invoices  [{ id, cents, refund_cents, submitted, art }] mit den Anteilen der Person
 * @param bonus     bonusOf(); taxCost(cents) = höhere Steuer, weil die Rückerstattung die Sonderausgaben senkt
 * @returns verdict: "leer" | "angaben" | "verloren" | "einreichen" | "behalten"
 */
export function advise({ invoices, bonus, taxCost = () => 0 }) {
  const list = invoices.map((x) => ({ ...x, art: artOf(x) }));
  const harmful = list.filter((x) => x.art !== "vorsorge" && x.art !== "ohne");
  const expect = (x) => x.refund_cents ?? Math.round(x.cents * RATES[x.art]);
  const claim = harmful.reduce((s, x) => s + expect(x), 0);
  const free = list.filter((x) => x.art === "vorsorge" && !x.submitted);
  const open = harmful.filter((x) => !x.submitted);
  const lost = harmful.some((x) => x.submitted);
  const net = bonus == null ? null : bonus - taxCost(bonus);
  const verdict = lost ? "verloren" : bonus == null ? "angaben" : claim > net ? "einreichen" : harmful.length ? "behalten" : "leer";
  const submit = verdict === "verloren" || verdict === "einreichen" ? [...free, ...open] : free;
  return { verdict, bonus, net, claim, submit, keep: verdict === "behalten" ? open : [],
    submitCents: submit.reduce((s, x) => s + expect(x), 0), advantage: net == null || lost ? null : Math.abs(claim - net) };
}
