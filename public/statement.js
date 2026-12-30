// Kontoauszug als PDF → Buchungen (nur im Browser, die PDF verlässt das Gerät nicht).
// Gelesen wird der Text der PDF mit Position (PDF.js); gescannte Auszüge per Texterkennung.
// Die Auswertung (parseStatement) kennt die üblichen Formen deutscher Banken:
//  - Datum vorn (TT.MM. oder TT.MM.JJJJ, oft Buchungs- und Wertstellungsdatum),
//  - Betrag hinten mit Vorzeichen („-12,34“, „12,34-“, „12,34 S“/„H“) oder in Spalten „Soll/Haben“, „Belastung/Gutschrift“,
//  - Folgezeilen ohne Datum gehören zur Buchung davor (Empfänger, Verwendungszweck).

const MONTHS = ["januar", "februar", "märz", "april", "mai", "juni", "juli", "august", "september", "oktober", "november", "dezember"];
const DATE_START = /^(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})?(?!\d)/;
// Betrag: 1.234,56 oder 1234,56, mit Vorzeichen davor oder danach
const AMOUNT = /(?<![\d,.])([+\-−–]\s?)?(\d{1,3}(?:\.\d{3})+|\d+),(\d{2})(?!\d)(\s?[+\-−–](?![\d]))?(\s?(?:S|H)\b)?/g;
const BALANCE = /kontostand|saldo|übertrag|uebertrag|anfangsbestand|endbestand|alter stand|neuer stand|zwischensumme|summe (der )?(umsätze|soll|haben|belastungen|gutschriften)|gesamtumsatz|umsatzsumme/i;
const FOOTER = /^(seite|blatt)\s*\d|^\d+\s*(\/|von)\s*\d+$|^iban\b|^bic\b|kontoauszug|auszug\s*(nr|nummer)|kontonummer|bankleitzahl|^blz\b|^buchungs?(tag|datum)|^bu-?tag|^wert(stellung)?\b|^datum\b|^vorgang|^umsatz|^verwendungszweck$|^erläuterung|^bitte beachten|^rechnungsabschluss|einlagensicherung|^ust-?id|^sitz\b|^vorstand|^aufsichtsrat|^amtsgericht|^handelsregister|^www\.|^tel(efon)?\b/i;
const DEBIT_HEAD = /^(soll|belastung(en)?|lastschrift(en)?|ausgang|ausgänge|abgang|abgänge|zahlungsausgang|auszahlung(en)?)$/i;
const CREDIT_HEAD = /^(haben|gutschrift(en)?|eingang|eingänge|zugang|zugänge|zahlungseingang|einzahlung(en)?)$/i;
const BALANCE_HEAD = /^(saldo|kontostand|stand)$/i;

/** Arten von Buchungen, erste passende gilt. */
const KINDS = [
  [/bargeld|geldautomat|\bga\b|barauszahlung|auszahlung\s*(ga|geldautomat)|bargeldauszahlung|abhebung/i, "Bargeld"],
  [/kartenzahlung|kartenumsatz|girocard|debit\s*-?\s*(mastercard|visa)?|visa\s*debit|\bpos\b|\bec[- ]?(karte|kartenzahlung)\b|apple\s*pay|google\s*pay\b/i, "Kartenzahlung"],
  [/dauerauftrag/i, "Dauerauftrag"],
  [/lastschrift|einzug|abbuchung/i, "Lastschrift"],
  [/(?:[üu]|ue)berweisung|überw\.|echtzeit/i, "Überweisung"],
  [/entgelt|geb[üu]hr|kontof[üu]hrung|abschluss|zinsen/i, "Entgelt"],
  [/gutschrift|gehalt|lohn|bez[üu]ge|kindergeld|eingang|r[üu]ckerstattung|erstattung/i, "Gutschrift"],
];
// Wörter, die nur die Art der Buchung beschreiben (kommen nicht in den Namen). Grenzen auch vor Umlauten (\b kennt nur ASCII).
const KIND_WORDS = new RegExp(String.raw`(?<![\p{L}\p{N}])(?:(?:sepa[- ]?)?(?:basis-?|firmen-?|folge-?|erst-?|einzel-?)?lastschrift(?:einzug)?|einzugserm(?:ä|ae)chtigung|(?:sepa[- ]?)?(?:echtzeit-?)?(?:[üu]|ue)berweisung(?:sauftrag|sgutschrift)?|[üu]berw\.|echtzeit|gehalt/lohn/rente|bez[üu]ge|dauerauftrag|kartenzahlung|kartenumsatz|girocard|debitk\.?|debit(?:\s*(?:mastercard|visa))?|visa|mastercard|pos|gutschrift|umbuchung|abschluss|entgelte?|online-?banking|einzug|abbuchung|zahlung|bargeldauszahlung|barauszahlung)(?![\p{L}\p{N}])`, "giu");
// Technische Angaben in Verwendungszwecken
const NOISE = [
  /\bPN:\s*\d+/g,   // Primanota (Volksbanken, MLP)
  /\b(EREF|MREF|CRED|SVWZ|ABWA|ABWE|KREF|PURP|IBAN|BIC)\s*[+:]\s*\S*/gi,
  /\b(end-?to-?end(-?ref(erenz)?)?|mandat(sref(erenz)?)?|mandats?-?ref\.?|gl[äa]ubiger-?id|creditor-?id|kundenreferenz|referenz|ref\.|auftraggeber-?id|kartennr\.?|karte\s*\d|folgenr\.?|verfalld\.?|terminal|trace-?nr\.?|transaktion|tan|uhrzeit)\s*:?\s*\S*/gi,
  /\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]{4}){3,7}(?:\s?[A-Z0-9]{1,3})?\b/g,   // IBAN
  /\b\d{4}-\d{2}-\d{2}(T[\d:.]+)?\b/g, /\b\d{1,2}\.\d{1,2}\.(\d{2,4})?\b/g, /\b\d{1,2}:\d{2}(:\d{2})?\b/g,
  /\b(?=[A-Z0-9]*\d)[A-Z0-9]{10,}\b/g, /\b\d{5,}\b/g, /\bnotprovided\b/gi, /\bnicht angegeben\b/gi,
];
const COMPANY = /\s*(,\s*)?\b(aktiengesellschaft\b.*|(?:auf gegenseitigkeit|a\.\s?g(?=\.|$))|gmbh\s*&\s*co\.?\s*kg(aa)?|gmbh\s*\+\s*co\.?\s*(?:kg)?|gmbh|ag\s*&\s*co\.?\s*kg|ag|se|kg|ohg|e\.?\s?k\.?|e\.?\s?v\.?|ltd\.?|inc\.?|s\.?\s?[àa]\.?\s?r\.?\s?l\.?.*|sarl.*|b\.?v\.?|plc|llc|s\.?a\.?|mbh)\b\.?/gi;

const iso = (y, m, d) => `${y}-${String(m).padStart(2, "0")}-${String(d).padStart(2, "0")}`;
const fullYear = (y) => (y.length === 2 ? 2000 + Number(y) : Number(y));
function validDate(y, m, d) {
  const t = new Date(y, m - 1, d, 12);
  return t.getFullYear() === y && t.getMonth() === m - 1 && t.getDate() === d;
}
function parseDe(s) {
  const m = s.match(/(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})/);
  if (!m) return null;
  const y = fullYear(m[3]);
  return validDate(y, Number(m[2]), Number(m[1])) ? iso(y, Number(m[2]), Number(m[1])) : null;
}

/** Zeitraum des Auszugs aus dem Kopf („vom 01.11.2026 bis 30.11.2026“, „Zeitraum: …“, „Kontoauszug November 2026“). */
export function findPeriod(text) {
  const d = String.raw`(\d{1,2}\.\d{1,2}\.(?:\d{4}|\d{2}))`;
  // „alter Kontostand vom 30.12.2025“ … „neuer Kontostand vom 30.01.2026“ (Volksbanken, MLP): vor Zeiträumen in den Verwendungszwecken
  const before = text.match(new RegExp(String.raw`alter (?:kontostand|saldo) (?:vom|per|am) ${d}`, "i"));
  const after = text.match(new RegExp(String.raw`neuer (?:kontostand|saldo) (?:vom|per|am) ${d}`, "i"));
  if (before && after) {
    const last = parseDe(before[1]); const to = parseDe(after[1]);
    if (last && to && last < to) {
      const next = new Date(`${last}T12:00`);
      next.setDate(next.getDate() + 1);
      return { from: iso(next.getFullYear(), next.getMonth() + 1, next.getDate()), to };
    }
  }
  for (const re of [new RegExp(String.raw`(?:vom|zeitraum|von|abrechnungszeitraum|auszugszeitraum)\s*:?\s*${d}\s*(?:bis|-|–|—)\s*${d}`, "i"),
    new RegExp(String.raw`${d}\s*(?:bis|-|–|—)\s*${d}`)]) {
    const m = text.match(re);
    if (m) {
      const from = parseDe(m[1]); const to = parseDe(m[2]);
      if (from && to && from <= to) return { from, to };
    }
  }
  const mm = text.match(new RegExp(String.raw`(?:kontoauszug|auszug|umsätze|umsatzübersicht)[^\n]{0,30}?\b(${MONTHS.join("|")})\s+(\d{4})`, "i"));
  if (mm) {
    const y = Number(mm[2]); const m = MONTHS.indexOf(mm[1].toLowerCase()) + 1;
    return { from: iso(y, m, 1), to: iso(y, m, new Date(y, m, 0).getDate()) };
  }
  return null;
}

/** Betrag-Stücke einer Zeile: {cents (positiv), sign: -1|1|0 (0 = ohne Vorzeichen), x (rechte Kante), index im Text}. */
function amountsIn(row) {
  const out = [];
  for (const m of row.text.matchAll(AMOUNT)) {
    const cents = Number(m[2].replace(/\./g, "")) * 100 + Number(m[3]);
    let sign = 0;
    if (m[1]) sign = /[+]/.test(m[1]) ? 1 : -1;
    else if (m[4]) sign = /[+]/.test(m[4]) ? 1 : -1;
    else if (m[5]) sign = /S/.test(m[5]) ? -1 : 1;
    out.push({ cents, sign, index: m.index, end: m.index + m[0].length, x: xAt(row, m.index + m[0].length - 1) });
  }
  return out;
}

/** x-Position (rechte Kante des Textstücks) an einer Stelle im zusammengesetzten Zeilentext. */
function xAt(row, pos) {
  if (!row.parts) return null;
  let at = 0;
  for (const p of row.parts) {
    const end = at + p.s.length;
    if (pos < end) return p.x + (p.w || 0);
    at = end + 1;
  }
  return null;
}

/** Spaltenköpfe (Soll/Haben usw.) auf einer Seite: rechte Kanten. */
function columnsOf(rows) {
  for (const r of rows) {
    if (!r.parts) continue;
    const cols = {};
    for (const p of r.parts) {
      const s = p.s.trim().replace(/\s*(in\s*)?(eur|€)$/i, "").replace(/[():]/g, "").trim();
      const right = p.x + (p.w || 0);
      if (DEBIT_HEAD.test(s)) cols.debit = right;
      else if (CREDIT_HEAD.test(s)) cols.credit = right;
      else if (BALANCE_HEAD.test(s)) cols.balance = right;
    }
    if (cols.debit != null && cols.credit != null) return cols;
    if (cols.balance != null && (cols.debit != null || cols.credit != null)) return cols;
  }
  return null;
}

/** Art der Buchung aus dem Text. */
export function kindOf(text) {
  for (const [re, kind] of KINDS) if (re.test(text)) return kind;
  return "";
}

/** Zeilen verbinden; manche Banken brechen nach fester Breite mitten im Wort um („Unlim|ited“). */
function joinLines(lines) {
  return lines.reduce((s, l, i) => (i && !(lines[i - 1].length >= 51 && /\p{L}$/u.test(lines[i - 1]) && /^\p{Ll}/u.test(l)) ? `${s} ${l}` : s + l), "");
}

/** Vor- und Nachnamen der Kontoinhaber aus Anschrift oder Karteninhaber, klein geschrieben; der Nachname steht hinten. */
export function holderOf(pages) {
  const rows = (pages[0] ?? []).map((r) => ({ s: (r.parts?.[0]?.s ?? r.text).trim(), x: r.parts?.[0]?.x ?? 0 }));
  const salutation = rows.findIndex(({ s }) => /^(eheleute|herrn?|frau|herrn? und frau|frau und herrn?|familie)$/i.test(s));
  const all = pages.map((rows) => rows.map((r) => r.text).join("\n")).join("\n");
  const name = (salutation >= 0 && rows.slice(salutation + 1).find((r) => Math.abs(r.x - rows[salutation].x) < 3)?.s) || all.match(/(?:karteninhaber(?:\/in|in)?|begünstigter)\s*:\s*([\p{L} .-]+)/iu)?.[1] || "";
  return name.toLowerCase().split(/[^\p{L}]+/u).filter((w) => w.length > 2 && w !== "und");
}

/** Geht die Zahlung an die Kontoinhaber selbst (Umbuchung)? Nachname und ein Vorname müssen vorkommen, sonst nichts (außer weiteren Vornamen). */
function isOwn(name, holder) {
  const words = name.toLowerCase().split(/[^\p{L}]+/u).filter((w) => w.length > 2 && w !== "und");
  return holder.length > 1 && words.length >= 2 && words.length <= 5 && words.includes(holder.at(-1)) && holder.slice(0, -1).some((w) => words.includes(w));
}

/** Kurzer Name für die Ausgabe: Empfänger (bei PayPal/Klarna mit Händler), ohne Referenzen und Rechtsform. */
export function titleOf(lines) {
  const parts = [];
  for (const l of lines) {
    for (const piece of l.split(/\/\/|\s{2,}|\|/)) {
      let s = piece;
      // SEPA-Felder: SVWZ+ ist der Verwendungszweck; ABWA+ der abweichende Auftraggeber
      const svwz = s.match(/SVWZ\+\s*(.*)$/i);
      if (svwz) s = s.replace(/SVWZ\+.*$/i, "") + "  " + svwz[1];
      for (const re of NOISE) s = s.replace(re, " ");
      s = s.replace(KIND_WORDS, " ").replace(/\b(sepa|nr\.?|ihre?|kd\.?-?nr\.?|re\.?-?nr\.?)\b/gi, " ");
      s = s.replace(/[*_#]+/g, " ").replace(/\s+/g, " ").replace(/^[\s,.;:/\-]+|[\s,.;:/\-]+$/g, "");
      if (s.length >= 2 && /\p{L}{2,}/u.test(s)) parts.push(s);
    }
  }
  if (!parts.length) return "";
  const all = joinLines(lines);
  if (/^(amazon|amzn)\b/i.test(parts[0])) return /prime/i.test(all) ? "Amazon Prime" : "Amazon";
  const shorten = (s) => s.replace(COMPANY, " ").replace(/\s+/g, " ").trim().replace(/[,.\-]+$/, "");
  let name = shorten(parts[0]);
  // Ortsangabe der Kartenzahlung („REWE Markt München DE“) bleibt, nur Ländercode weg
  name = name.replace(/\s+(DE|DEU|AT|NL|IE|LU|GB)$/, "");
  if (/^kontof[üu]hrung/i.test(name)) return "Kontoführung";
  if (kindOf(all) === "Bargeld") return "Bargeld (Geldautomat)";
  const purpose = all.split(/\b(?:EREF|MREF|CRED|IBAN|BIC|ABWA)\s*[:+]/)[0];
  const shop = purpose.match(/(?:ihr einkauf bei|einkauf bei|bestellung bei|zahlung an|purchase at)\s+([\p{L}\p{N}&+.' -]{2,80}?)(?=[,.;]|\s{2}|\s+(?:\d|vom|am|ihr|order|bestell)|$)/iu);
  if (shop && /paypal|klarna|sofort|amazon payments|giropay|mollie|adyen|stripe/i.test(name)) {
    name = `${name.split(/\s/)[0]} · ${shorten(shop[1]).slice(0, 40).trim()}`;
  } else if (/^(paypal|klarna)\b/i.test(name) && parts[1]) {
    name = `${name.split(/\s/)[0]} · ${shorten(parts[1]).slice(0, 30)}`;
  }
  return name.slice(0, 60).trim();
}

// ---------- Kreditkartenabrechnung ----------

const CARD_NUMBER = /[X*•]{6,} ?\d{4}\b|\b\d{4} ?[\dX*•]{4} ?[X*•]{4} ?[\dX*•]{2,4}\b/i;   // 5249 41XX XXXX 1234
const CARD_HEAD = /umsatzaufstellung|kreditkarten?-?\s?(abrechnung|umsatz|umsätze|konto)|abrechnungsdatum|karteninhaber|kreditkartennummer/i;
const CARD_NOISE = /^mobil bezahlter umsatz$|^kontaktlos/i;
const CARD_END = /^kumulierter|^den fälligen betrag|^einzahlungen auf/i;
// Hinter dem Händler steht das Land (dreistellig) und der Ort
const CARD_PLACE = /\s+(DEU|AUT|CHE|LUX|NLD|IRL|GBR|FRA|ITA|ESP|PRT|BEL|DNK|SWE|NOR|FIN|POL|CZE|SVK|HUN|SVN|HRV|GRC|TUR|MLT|CYP|EST|LVA|LTU|ROU|BGR|LIE|USA|CAN|CHN|HKG|SGP|JPN|AUS)(\s+.*)?$/;

/** Ist das eine Kreditkartenabrechnung (und kein Auszug vom Girokonto)? */
export function isCardStatement(text) {
  return CARD_NUMBER.test(text) && CARD_HEAD.test(text) && /kreditkarte|mastercard|\bvisa\b|american express/i.test(text);
}

/** Name des Händlers aus einer Zeile der Kreditkartenabrechnung, ohne Ort und Bestellnummern. */
export function cardTitle(line) {
  const s = line.replace(CARD_PLACE, "").replace(/\s+sagt danke$/i, "").trim();
  if (/^(www\.)?(amazon|amzn)\b/i.test(s)) return /prime/i.test(s) ? "Amazon Prime" : "Amazon";
  const pay = s.match(/^(paypal|klarna|sumup|zettle|sq)\s*\*\s*(.+)$/i);
  if (pay) {
    const via = { paypal: "PayPal", klarna: "Klarna", sumup: "SumUp", zettle: "Zettle", sq: "Square" }[pay[1].toLowerCase()];
    return `${via} · ${pay[2].replace(/[_.]+/g, " ").trim()}`.slice(0, 60);
  }
  return s.replace(/\s+\d{3,}$/, "").replace(COMPANY, " ").replace(/\s+/g, " ").trim().slice(0, 60) || line.slice(0, 60);
}

/** Saldo-Zeile mit Vorzeichen („4.909,76-“ = Schulden) in Cent. */
function signedAmount(text) {
  const a = amountsIn({ text }).at(-1);
  return a ? (a.sign === -1 ? -a.cents : a.cents) : null;
}

/**
 * Kreditkartenabrechnung: Buchungsdatum, Belegdatum, Händler mit Land und Ort, evtl. Fremdwährung mit Kurs, ganz hinten der Betrag in Euro.
 * Als Datum gilt das Belegdatum (Tag des Einkaufs). Ohne Jahr gilt der letzte solche Tag vor dem Ende der Abrechnung.
 * total: Rechnet Saldo Vormonat plus Buchungen gegen den neuen Saldo ({cents, ok}), null ohne Salden.
 */
function parseCard(pages, allText, today) {
  const period = findPeriod(allText);
  const billed = allText.match(/abrechnungsdatum\s*:?\s*(\d{1,2}\.\d{1,2}\.\d{4})/i);
  const end = period?.to ?? (billed && parseDe(billed[1])) ?? iso(today.getFullYear(), today.getMonth() + 1, today.getDate());
  const dateOf = (d, m, y) => {
    const month = Number(m);
    const year = y ? fullYear(y) : Number(end.slice(0, 4)) - (month > Number(end.slice(5, 7)) ? 1 : 0);
    return validDate(year, month, Number(d)) ? iso(year, month, Number(d)) : null;
  };
  const holder = holderOf(pages);
  let opening = null;
  let closing = null;
  const tx = [];
  for (const rows of pages) {
    let cur = null;
    let lastY = null;
    for (const row of rows) {
      const text = row.text.replace(/\s+/g, " ").trim();
      if (!text) continue;
      const amounts = amountsIn({ text });
      const dm = text.match(/^(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})?(?!\d)(?:\s+(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})?(?!\d))?/);
      const balance = /saldo|kontostand/i.test(text) && !/ausgleich/i.test(text) && amounts.length > 0;
      if (dm && amounts.length && !balance) {
        const booked = dateOf(dm[1], dm[2], dm[3]);
        const date = (dm[4] && dateOf(dm[4], dm[5], dm[6])) || booked;
        const pick = amounts[amounts.length - 1];
        const line = text.slice(dm[0].length, amounts[0].index).trim();
        cur = null;
        if (!date) continue;
        cur = { date, amount_cents: pick.cents, sign: pick.sign, line, more: [] };
        tx.push(cur);
        lastY = row.y;
        continue;
      }
      if (balance && !/zwischensaldo/i.test(text)) {
        if (/vormonat|alter|letzte/i.test(text)) opening ??= signedAmount(text);
        else closing = signedAmount(text);
      }
      if (!cur) continue;
      const gap = row.y != null && lastY != null ? Math.abs(lastY - row.y) : 0;
      if (amounts.length || CARD_END.test(text) || FOOTER.test(text) || BALANCE.test(text) || gap > 18 || cur.more.length >= 3) { cur = null; continue; }
      if (!CARD_NOISE.test(text)) cur.more.push(text);
      lastY = row.y;
    }
  }
  // Zwei Schreibweisen: Einkauf „12,34-“ und Zahlung „12,34+“ (MLP) oder Einkauf „12,34“ und Zahlung „-12,34“ (Advanzia, Saldo = Schulden)
  const plain = tx.some((t) => t.sign === 0);
  for (const t of tx) t.debit = plain ? t.sign !== -1 : t.sign === -1;
  // Bargeld: Die Abrechnung bucht den Betrag gleich wieder vom Girokonto ein („Einzug vom Referenzkonto für Bargeldverf.“)
  const cashBack = tx.filter((t) => !t.debit && /bargeld/i.test(t.line)).map((t) => t.amount_cents);
  const seen = new Map();
  const transactions = tx.map((t) => {
    const text = [t.line, ...t.more].join(" ");
    let kind = t.debit ? "Kreditkarte" : "Gutschrift";
    let title = cardTitle(t.line) || "Kreditkarte";
    if (t.debit) {
      const back = cashBack.indexOf(t.amount_cents);
      if (/bargeld|geldautomat|\bATM\b|\bSB-LA\b/i.test(text) || back >= 0) {
        if (back >= 0) cashBack.splice(back, 1);
        kind = "Bargeld"; title = "Bargeld (Geldautomat)";
      } else if (/^sollzins|^zinsen\b/i.test(t.line)) {
        kind = "Zinsen"; title = "Sollzinsen Kreditkarte";
      } else if (isOwn(title.replace(/^PayPal · /, ""), holder)) kind = "Eigenes Konto";
    }
    const base = `kk|${t.date}|${t.amount_cents}|${t.debit ? "S" : "H"}|${t.line.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, "").slice(0, 80)}`;
    const n = seen.get(base) || 0;
    seen.set(base, n + 1);
    return { date: t.date, amount_cents: t.amount_cents, debit: t.debit, unsure: false, kind, title, text, key: `${base}|${n}` };
  });
  const sum = tx.reduce((s, t) => s + (t.debit ? -t.amount_cents : t.amount_cents), 0);
  const total = opening != null && closing != null ? { cents: Math.abs(closing), ok: opening + (plain ? -sum : sum) === closing } : null;
  const issuer = allText.match(/([\p{L}-]{3,}) Bank(?:ing)?\b/u)?.[1] ?? "";
  return { card: true, issuer, period, total, transactions };
}

/**
 * Buchungen aus den Zeilen eines Kontoauszugs (oder einer Kreditkartenabrechnung, dann mit card: true und total).
 * @param pages  Seiten mit Zeilen: [{text, y, parts?: [{x, w, s}]}] (Reihenfolge von oben nach unten)
 * @param today  für das Jahr, wenn im Auszug keins steht
 * @returns {{period:{from,to}|null, transactions:{date, amount_cents, debit, unsure, kind, title, text, key}[]}}
 */
export function parseStatement(pages, today = new Date()) {
  const allText = pages.map((rows) => rows.map((r) => r.text).join("\n")).join("\n");
  if (isCardStatement(allText)) return parseCard(pages, allText, today);
  let period = findPeriod(allText);
  const fallbackYear = period ? Number(period.to.slice(0, 4)) : (Number(allText.match(/\b(20\d{2})\b/)?.[1]) || today.getFullYear());
  const holder = holderOf(pages);
  let opening = null;
  let closing = null;
  const tx = [];
  for (const rows of pages) {
    const cols = columnsOf(rows);
    let cur = null;
    let lastY = null;
    for (const row of rows) {
      const text = row.text.replace(/\s+/g, " ").trim();
      if (!text) continue;
      const dm = text.match(DATE_START);
      const amounts = dm ? amountsIn({ ...row, text }) : [];
      // Spaltenkopf oder Saldo-Zeilen beenden die laufende Buchung
      if (BALANCE.test(text)) {
        if (/alter (kontostand|saldo)/i.test(text)) opening ??= signedAmount(text);
        else if (/neuer (kontostand|saldo)/i.test(text)) closing = signedAmount(text) ?? closing;
        cur = null;
        continue;
      }
      if (dm && amounts.length) {
        const pick = pickAmount(amounts, cols, text);
        if (!pick) { cur = null; continue; }
        const day = Number(dm[1]); const month = Number(dm[2]);
        let year = dm[3] ? fullYear(dm[3]) : fallbackYear;
        // Auszug Dezember/Januar: Buchung im Dezember gehört ins Vorjahr
        if (!dm[3] && period && month > Number(period.to.slice(5, 7)) + 1) year -= 1;
        if (!validDate(year, month, day)) { cur = null; continue; }
        // Text ohne Datumsangaben vorn und ohne Beträge hinten
        const body = text.slice(dm[0].length, pick.amount.index).replace(/^\s*(\d{1,2}\.\d{1,2}\.(\d{2,4})?\s*)+/, "").trim();
        cur = { date: iso(year, month, day), amount_cents: pick.amount.cents, debit: pick.debit, unsure: pick.unsure, lines: [body] };
        tx.push(cur);
        lastY = row.y;
        continue;
      }
      if (!cur) continue;
      // Folgezeile: gehört zur Buchung, solange sie nah dran ist und kein Seitenfuß
      const gap = row.y != null && lastY != null ? Math.abs(lastY - row.y) : 0;
      if (FOOTER.test(text) || cur.lines.length >= 10 || gap > 40) { cur = null; continue; }
      // Zweite Zeile mit dem Wertstellungsdatum vorn (z. B. ING): Datum weg, Rest gehört dazu
      const rest = text.replace(/^(\d{1,2}\.\d{1,2}\.(\d{2,4})?\s*)+/, "").trim();
      if (rest) cur.lines.push(rest);
      lastY = row.y;
    }
  }
  const seen = new Map();
  // Tragen die Ausgaben ein Minus (Sparkasse, ING …), sind Beträge ohne Vorzeichen Eingänge
  const signed = tx.some((t) => !t.unsure && t.debit);
  const transactions = tx.map((t) => {
    const text = t.lines.join(" ").replace(/\s+/g, " ").trim();
    let kind = kindOf(text);
    let debit = t.debit;
    if (t.unsure && signed) { debit = false; t.unsure = false; }
    // Ohne Vorzeichen und Spalten: Art der Buchung entscheidet
    else if (t.unsure) debit = kind !== "Gutschrift";
    const title = titleOf(t.lines) || kind || "Kontoumsatz";
    if (debit && isOwn(title, holder)) kind = "Eigenes Konto";
    else if (debit && /darlehensrate|studienkredit|bildungskredit|\bihre rate\b|\brate (per|vom|f[üu]e?r)\b|kreditrate|\btilg(ung)?\b/i.test(text)) kind = "Kreditrate";
    const base = `${t.date}|${t.amount_cents}|${debit ? "S" : "H"}|${text.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, "").slice(0, 80)}`;
    const n = seen.get(base) || 0;
    seen.set(base, n + 1);
    return { date: t.date, amount_cents: t.amount_cents, debit, unsure: t.unsure, kind, title, text, key: `${base}|${n}` };
  });
  if (!period && transactions.length) {
    const dates = transactions.map((t) => t.date).sort();
    period = { from: dates[0], to: dates[dates.length - 1], guessed: true };
  }
  const sum = transactions.reduce((s, t) => s + (t.debit ? -t.amount_cents : t.amount_cents), 0);
  const total = opening != null && closing != null ? { cents: closing, ok: opening + sum === closing } : null;
  return { period, total, transactions };
}

/** Welcher Betrag der Zeile ist die Buchung, und ist sie Soll (Ausgabe)? */
function pickAmount(amounts, cols, text) {
  if (cols && amounts.every((a) => a.x != null)) {
    const near = (a) => {
      let best = null;
      for (const [name, x] of Object.entries(cols)) {
        const d = Math.abs(a.x - x);
        if (!best || d < best.d) best = { name, d };
      }
      return best.name;
    };
    for (const a of amounts) {
      const col = near(a);
      if (col === "debit") return { amount: a, debit: a.sign !== 1, unsure: false };
      if (col === "credit") return { amount: a, debit: a.sign === -1, unsure: false };
    }
  }
  // Ohne Spalten: hinterster Betrag; stehen zwei hinten, ist der letzte meist der Kontostand
  let pick = amounts[amounts.length - 1];
  if (amounts.length >= 2) {
    const prev = amounts[amounts.length - 2];
    const between = text.slice(prev.end, pick.index).trim();
    if (!between && (cols?.balance != null || prev.sign !== 0)) pick = prev;
  }
  if (pick.sign === 0) return { amount: pick, debit: true, unsure: true };
  return { amount: pick, debit: pick.sign === -1, unsure: false };
}

// ---------- PDF lesen ----------

/** Zeilen einer PDF-Seite mit Positionen (Stücke mit gleicher Höhe = eine Zeile). */
async function pageRows(page) {
  const { items } = await page.getTextContent();
  const rows = [];
  for (const it of items) {
    if (!it.str?.trim()) continue;
    const y = it.transform[5];
    let row = rows.find((r) => Math.abs(r.y - y) < Math.max(2, (it.height || 8) * 0.45));
    if (!row) rows.push(row = { y, parts: [] });
    row.parts.push({ x: it.transform[4], w: it.width || 0, s: it.str.replace(/\s+/g, " ").trim() });
  }
  return rows.sort((a, b) => b.y - a.y).map((r) => {
    r.parts.sort((a, b) => a.x - b.x);
    // Nah beieinander liegende Stücke (z. B. „12,34“ und „-“) zusammenfassen
    const merged = [];
    for (const p of r.parts) {
      const last = merged[merged.length - 1];
      if (last && p.x - (last.x + last.w) < 1.5 && /^[+\-−–SH]$|^[+\-−–]$/.test(p.s)) { last.s += p.s; last.w = p.x + p.w - last.x; }
      else merged.push({ ...p });
    }
    return { y: -r.y, parts: merged, text: merged.map((p) => p.s).join(" ") };
  });
}

export const MAX_STATEMENT_PAGES = 30;

/**
 * Kontoauszug-PDF lesen. Textlose (gescannte) Seiten gehen durch die Texterkennung.
 * @param readers  { openPdf, renderPdfPage, recognize } aus receipt.js
 */
export async function readStatement(file, { openPdf, renderPdfPage, recognize }, onProgress = () => {}, today = new Date()) {
  onProgress(0, "Kontoauszug wird geöffnet …");
  const pdf = await openPdf(file);
  try {
    const n = Math.min(pdf.numPages, MAX_STATEMENT_PAGES);
    const pages = [];
    for (let i = 1; i <= n; i++) {
      onProgress((i - 1) / n, "Kontoauszug wird gelesen …");
      let rows = await pageRows(await pdf.getPage(i));
      if (rows.map((r) => r.text).join("").replace(/\s/g, "").length < 30 && i <= 8) {
        const big = await renderPdfPage(pdf, i, 2000);
        const text = await recognize(big, (p) => onProgress((i - 1 + p) / n, `Seite ${i} wird erkannt …`), "Kontoauszug");
        rows = text.split(/\r?\n/).map((t, k) => ({ y: k * 12, text: t.trim() })).filter((r) => r.text);
      }
      pages.push(rows);
    }
    return { ...parseStatement(pages, today), pages: pdf.numPages, truncated: pdf.numPages > n };
  } finally {
    pdf.close();
  }
}
