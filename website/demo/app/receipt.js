// Kassenzettel und Rechnungen: Foto oder PDF → Text (Tesseract bzw. PDF.js, beides im Browser) → Vorschlag für eine Ausgabe.
// Foto/PDF verlassen das Smartphone nicht; gespeichert wird erst, wenn jemand den Vorschlag bestätigt.

import { isMedical } from "./gesundheit-regeln.js";

// Bekannte Geschäfte → Kategorie (Name der Budget-Kategorie, ohne Groß/klein; bei mehreren gilt die erste vorhandene)
const STORES = [
  [/\brewe\b/i, "REWE", "Lebensmittel"], [/\bedeka\b/i, "EDEKA", "Lebensmittel"], [/\baldi\b/i, "ALDI", "Lebensmittel"],
  [/\blidl\b/i, "Lidl", "Lebensmittel"], [/(?<!(summe|betrag|gesamt|preis|wert)\s*)\bnetto\b(?!\s*(betrag|summe|preis|wert|\d))/i, "Netto", "Lebensmittel"], [/\bpenny\b/i, "Penny", "Lebensmittel"],
  [/\bkaufland\b/i, "Kaufland", "Lebensmittel"], [/\bnorma\b/i, "Norma", "Lebensmittel"], [/\bglobus\b/i, "Globus", "Lebensmittel"],
  [/\btegut\b/i, "tegut", "Lebensmittel"], [/\bdenn'?s\b/i, "denn's Biomarkt", "Lebensmittel"], [/\balnatura\b/i, "Alnatura", "Lebensmittel"],
  [/\bb[aä]ckerei\b|\bb[aä]cker\b/i, "Bäckerei", "Lebensmittel"], [/\bmetzgerei\b/i, "Metzgerei", "Lebensmittel"],
  [/(?<!reise|\bhaus)apotheke\b/i, "Apotheke", ["Arzneimittel", "Drogerie", "Gesundheit"]],
  [/\bdm[- ]?drogerie|\bdm\b/i, "dm", "Drogerie"], [/\brossmann\b/i, "Rossmann", "Drogerie"], [/\bm[uü]ller\b/i, "Müller", "Drogerie"],
  [/\bbudni\b/i, "Budni", "Drogerie"],
  [/\bh\s?&\s?m\b/i, "H&M", "Kleidung"], [/\bc\s?&\s?a\b/i, "C&A", "Kleidung"], [/\bkik\b/i, "KiK", "Kleidung"],
  [/\btakko\b/i, "Takko", "Kleidung"], [/\bdeichmann\b/i, "Deichmann", "Kleidung"], [/\bprimark\b/i, "Primark", "Kleidung"],
  [/\bzoo\b|\btierpark\b|\bschwimmbad\b|\bkino\b|\bfreibad\b/i, null, "Freizeit"],
];

const findCategory = (names, categories) => [names].flat()
  .map((n) => categories.find((c) => c.name.toLowerCase() === n.toLowerCase())).find(Boolean) ?? null;

/** Bekanntes Geschäft im Text (auch für Kontoauszüge): Name und passende Kategorie, falls es sie gibt. */
export function knownStore(text, categories = []) {
  for (const [re, name, cat] of STORES) {
    if (re.test(text)) {
      const c = findCategory(cat, categories);
      return { store: name, category_id: c ? c.id : null };
    }
  }
  return null;
}

// Rechnungen: Endbetrag (auch „brutto“ und „inkl. MwSt“ ist hier richtig)
const INVOICE_TOTAL = /rechnungsbetrag|rechnungssumme|gesamtbetrag|gesamtsumme|endbetrag|zahlbetrag|zu\s*zahlende[rn]?\s*betrag|offener\s*betrag|betrag\s*brutto|summe\s*brutto|brutto\s*(summe|betrag|gesamt)|total\s*eur/i;
const INVOICE_NOT = /netto|zwischensumme|rabatt|skonto|bereits\s*(bezahlt|gezahlt)|anzahlung|abschlag/i;
// Zeilen mit der Endsumme, wichtigste zuerst
const TOTAL_WORDS = [/zu\s*zahlen/i, /\bsumme\b|\bsumme\s*eur|\bsum\b/i, /\bgesamt(betrag|summe)?\b/i, /\btotal\b/i, /\bbetrag\b/i,
  /\b(ec|karte|kartenzahlung|girocard|visa|mastercard)\b/i];
// Zeilen, deren Betrag nie die Summe ist
const NOT_TOTAL = /gegeben|r[uü]ckgeld|zur[uü]ck|wechselgeld|mwst|ust|steuer|netto\s*betrag|brutto|rabatt|pfand|bonus|punkte|zwischensumme/i;

const AMOUNT = /(?<![\d.,])(-?\d{1,4}(?:[.\s]\d{3})*)\s?[,.]\s?(\d{2})(?!\d|[.,]\d)/g;   // nicht in Datumsangaben wie 14.12.2026

function amounts(line) {
  const out = [];
  for (const m of line.matchAll(AMOUNT)) {
    const euros = Number(m[1].replace(/[.\s]/g, ""));
    if (!Number.isFinite(euros)) continue;
    out.push(Math.round(euros * 100) + (euros < 0 ? -Number(m[2]) : Number(m[2])));
  }
  return out;
}

/** OCR-Fehler in Zahlen glätten (O → 0, l/I → 1, S → 5 zwischen Ziffern). */
function cleanDigits(line) {
  return line.replace(/(?<=\d)[oO](?=[\d,.])|(?<=[\d,.])[oO](?=\d|\b)/g, "0")
    .replace(/(?<=\d)[lI|](?=[\d,.])|(?<=[,.])[lI|](?=\d)/g, "1")
    .replace(/(?<=\d)S(?=\d)/g, "5")
    .replace(/(\d)\s*[,.]\s*(\d)\s+(\d)\b/g, "$1,$2$3");   // "12, 4 9" → "12,49"
}

const RECEIPT_MONTHS = ["januar", "februar", "märz", "april", "mai", "juni", "juli", "august", "september", "oktober", "november", "dezember"];

function findDate(text, today) {
  // Rechnungen: „Rechnungsdatum“ hat Vorrang vor Liefer- und Fälligkeitsdatum
  const labelled = text.split("\n").filter((l) => /rechnungs-?datum|belegdatum|^datum\b|\bdatum\s*:/i.test(l) && !/liefer|fällig|faellig|leistung|bestell/i.test(l));
  for (const part of [labelled.join("\n"), text]) {
    const found = firstDate(part, today);
    if (found) return found;
  }
  return null;
}

function firstDate(text, today) {
  const re = /(\d{1,2})\s?(?:[.\-/]\s?(\d{1,2})\s?[.\-/]|\.\s?([a-zäöü]{3,9})\.?)\s?(\d{4}|\d{2})(?!\d)/gi;
  for (const m of text.matchAll(re)) {
    const monthName = m[3] ? RECEIPT_MONTHS.findIndex((n) => n.startsWith(m[3].toLowerCase().replace("mrz", "mär"))) + 1 : 0;
    const month = m[2] ? Number(m[2]) : monthName;
    if (!month || (m[3] && m[3].length < 3)) continue;
    const y = m[4].length === 2 ? 2000 + Number(m[4]) : Number(m[4]);
    const d = new Date(y, month - 1, Number(m[1]), 12);
    if (d.getDate() !== Number(m[1]) || d.getMonth() !== month - 1) continue;
    const ageDays = (today - d) / 864e5;
    if (ageDays < -1 || ageDays > 400) continue;   // Zukunft oder uralt: wohl keine Kaufdatum
    return `${y}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
  }
  return null;
}

/**
 * Erkannten Text auswerten.
 * @param text        Ausgabe der Texterkennung
 * @param categories  [{id, name}] aus /api/budget
 * @returns {{amount_cents:number|null, spent_on:string|null, store:string|null, category_id:number|null, sure:{amount:boolean,date:boolean,category:boolean}}}
 */
export function parseReceipt(text, categories = [], today = new Date()) {
  const lines = text.split(/\r?\n/).map((l) => cleanDigits(l.trim())).filter(Boolean);

  // Summe: erst nach Stichwort (Reihenfolge = Priorität), dann größter plausibler Betrag
  let amount = null;
  let sureAmount = false;
  // Rechnung: das letzte „Rechnungsbetrag/Gesamtbetrag …“ gilt (steht unter Netto und MwSt)
  for (let i = lines.length - 1; i >= 0 && amount === null; i--) {
    if (!INVOICE_TOTAL.test(lines[i]) || INVOICE_NOT.test(lines[i])) continue;
    const found = amounts(lines[i]).filter((c) => c > 0);
    const next = !found.length && lines[i + 1] ? amounts(lines[i + 1]).filter((c) => c > 0) : [];
    const pick = found.length ? found : next;
    if (pick.length) { amount = pick[pick.length - 1]; sureAmount = true; }
  }
  for (const word of amount === null ? TOTAL_WORDS : []) {
    for (let i = 0; i < lines.length && amount === null; i++) {
      if (!word.test(lines[i]) || NOT_TOTAL.test(lines[i])) continue;
      // Betrag steht in derselben Zeile oder (bei schmalen Bons) in der nächsten
      const found = amounts(lines[i]).filter((c) => c > 0);
      const next = !found.length && lines[i + 1] ? amounts(lines[i + 1]).filter((c) => c > 0) : [];
      const pick = found.length ? found : next;
      if (pick.length) { amount = pick[pick.length - 1]; sureAmount = true; }
    }
    if (amount !== null) break;
  }
  if (amount === null) {
    const all = lines.filter((l) => !NOT_TOTAL.test(l)).flatMap(amounts).filter((c) => c > 0 && c < 500000);
    if (all.length) amount = Math.max(...all);
  }

  // Geschäft: bekannte Kette, sonst erste Zeile mit Buchstaben (Kopf des Bons)
  let store = null;
  let catName = null;
  for (const [re, name, cat] of STORES) {
    if (re.test(text)) { store = name; catName = cat; break; }
  }
  if (!store) {
    const head = lines.slice(0, 4).find((l) => /[a-zäöü]{3,}/i.test(l) && !/^(beleg|bon|kasse|datum|uhrzeit|tel|www|ust)/i.test(l));
    if (head) store = head.replace(/[^\p{L}\p{N}&'.\- ]/gu, "").trim().slice(0, 40) || null;
  }
  const category = catName ? findCategory(catName, categories) : null;

  const date = findDate(lines.join("\n"), today);
  return {
    amount_cents: amount, spent_on: date, store, category_id: category ? category.id : null,
    sure: { amount: sureAmount, date: date !== null, category: !!category },
  };
}

// ---------- Posten des Kassenbons (für die Einkaufs-Vorschläge) ----------

// "H-MILCH 3,5%   5,96 B" (Name, Preis, Steuerklasse A/B, evtl. * für ohne Rabatt)
const ITEM = /^(?!\s*(summe|zwischensumme|geg\.|gegeben|r[uü]ckgeld|mwst|steuer|netto|brutto|betrag|total|ec|karte)\b)([A-ZÄÖÜ0-9][^\n]*?\S)\s+(-?\d{1,4},\d{2})\s*[AB12]?\s*\*?$/i;
// "2 Stk x 1,45" unter dem Posten
const QTY = /^(\d{1,2})\s*(stk|st)\.?\s*x\s*\d/i;

/**
 * Posten aus dem Text eines Kassenbons (REWE-eBon als PDF, Fotos ähnlich): Name, Menge, Preis.
 * Liest bis zur Zeile „SUMME“. key = Datum|TSE-Transaktion|Summe, damit derselbe Bon nicht doppelt zählt.
 * @returns {{key:string|null, lines:{raw:string, quantity:number, price_cents:number}[]}}
 */
export function parseItems(text) {
  // Ohne cleanDigits: das machte aus „REISW.O.SALZZUG.“ ein „.0.“
  const rows = text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
  const lines = [];
  let total = null;
  for (const row of rows) {
    if (/^summe\b/i.test(row)) { total = amounts(row).pop() ?? null; break; }
    const qty = row.match(QTY);
    if (qty && lines.length) { lines[lines.length - 1].quantity = Number(qty[1]); continue; }
    const m = row.match(ITEM);
    if (!m || /kg\s*x|eur\/kg|handeingabe/i.test(row)) continue;
    const raw = m[2].replace(/\s+/g, " ").trim();
    if (raw.length < 3 || /^\d+$/.test(raw)) continue;
    const price = amounts(m[3])[0] ?? 0;
    if (price <= 0 || m[3].startsWith("-")) continue;   // Rabatt- oder Leergut-Zeile
    lines.push({ raw, quantity: 1, price_cents: price });
  }
  const tse = text.match(/TSE-Transaktion:?\s*(\d+)/i)?.[1];
  const date = text.match(/Datum:?\s*(\d{2}\.\d{2}\.\d{4})/)?.[1];
  const key = tse && date && total != null ? `${date}|${tse}|${(total / 100).toFixed(2).replace(".", ",")}` : null;
  return { key, lines };
}

// ---------- Texterkennung im Browser ----------

let workerPromise = null;
let progress = () => {};

function loadScript(src) {
  return new Promise((resolve, reject) => {
    if (window.Tesseract) return resolve();
    const s = document.createElement("script");
    s.src = src; s.onload = resolve; s.onerror = () => reject(new Error("Texterkennung konnte nicht geladen werden"));
    document.head.append(s);
  });
}

/** Foto verkleinern, grau und kontrastreicher machen: schneller und genauer. */
async function prepare(file) {
  const bitmap = await createImageBitmap(file);
  const scale = Math.min(1, 2400 / Math.max(bitmap.width, bitmap.height));   // ganze A4-Seite: kleine Schrift bleibt lesbar
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bitmap.width * scale);
  canvas.height = Math.round(bitmap.height * scale);
  const ctx = canvas.getContext("2d");
  ctx.filter = "grayscale(1) contrast(1.4)";
  ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  bitmap.close?.();
  return canvas;
}

/**
 * Text eines Fotos erkennen (Deutsch). Lädt die Erkennung beim ersten Mal (ca. 6 MB).
 * @param onProgress  (anteil 0..1, text) für die Anzeige
 */
let readingLabel = "Kassenzettel";
export async function recognize(file, onProgress = () => {}, what = "Kassenzettel") {
  progress = onProgress;
  const base = new URL("vendor/ocr/", document.baseURI).href;
  if (!workerPromise) {
    workerPromise = (async () => {
      onProgress(0, "Texterkennung wird geladen …");
      await loadScript(base + "tesseract.min.js");
      return window.Tesseract.createWorker("deu", 1, {
        workerPath: base + "worker.min.js",
        corePath: base + "tesseract-core-simd-lstm.wasm.js",
        langPath: base.replace(/\/$/, ""),
        gzip: false,
        workerBlobURL: false,
        logger: (m) => {
          if (m.status === "recognizing text") progress(m.progress, `${readingLabel} wird gelesen …`);
          else if (m.progress != null) progress(m.progress * 0.2, "Texterkennung wird geladen …");
        },
      });
    })().catch((err) => { workerPromise = null; throw err; });
  }
  readingLabel = what;
  const worker = await workerPromise;
  const image = await prepare(file);
  onProgress(0, `${what} wird gelesen …`);
  const { data } = await worker.recognize(image);
  return data.text || "";
}

// ---------- Rechnungen als PDF ----------

export const MAX_PDF_BYTES = 20 * 1024 * 1024;

export function isPdf(file) {
  return file?.type === "application/pdf" || /\.pdf$/i.test(file?.name || "");
}

let pdfjsPromise = null;
function loadPdfJs() {
  const base = new URL("vendor/pdf/", document.baseURI).href;
  pdfjsPromise ??= import(base + "pdf.min.mjs").then((lib) => {
    lib.GlobalWorkerOptions.workerSrc = base + "pdf.worker.min.mjs";
    return { lib, base };
  }).catch((err) => { pdfjsPromise = null; throw new Error("PDF-Leser konnte nicht geladen werden"); });
  return pdfjsPromise;
}

/** PDF öffnen (nur im Browser, ohne Skripte aus der PDF). Danach doc.close() aufrufen. */
export async function openPdf(file) {
  const { lib, base } = await loadPdfJs();
  const data = new Uint8Array(await file.arrayBuffer());
  const task = lib.getDocument({ data, cMapUrl: base + "cmaps/", cMapPacked: true, standardFontDataUrl: base + "standard_fonts/",
    wasmUrl: base + "wasm/", isEvalSupported: false, enableScripting: false });
  const doc = await task.promise;
  doc.close = () => task.destroy();   // Speicher und Worker wieder freigeben
  return doc;
}

/** Seite als Bild (Canvas), Breite in Pixeln. */
export async function renderPdfPage(pdf, number, width) {
  const page = await pdf.getPage(number);
  const viewport = page.getViewport({ scale: width / page.getViewport({ scale: 1 }).width });
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(viewport.width);
  canvas.height = Math.round(viewport.height);
  const ctx = canvas.getContext("2d");
  ctx.fillStyle = "#fff";
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  await page.render({ canvasContext: ctx, canvas, viewport }).promise;
  return canvas;
}

/** Text einer Seite, Zeile für Zeile (Stücke mit gleicher Höhe = eine Zeile). */
async function pageText(page) {
  const { items } = await page.getTextContent();
  const rows = [];
  for (const it of items) {
    if (!it.str?.trim()) continue;
    const y = it.transform[5];
    let row = rows.find((r) => Math.abs(r.y - y) < Math.max(2, (it.height || 8) * 0.4));
    if (!row) rows.push(row = { y, parts: [] });
    row.parts.push({ x: it.transform[4], s: it.str });
  }
  return rows.sort((a, b) => b.y - a.y)
    .map((r) => r.parts.sort((a, b) => a.x - b.x).map((p) => p.s).join(" ").replace(/\s+/g, " ").trim()).join("\n");
}

/**
 * Rechnung als PDF lesen: Text direkt aus der PDF; ist sie nur ein Scan, erste Seite per Texterkennung.
 * @returns {{text:string, preview:Blob|null, pages:number, scanned:boolean}}
 */
export async function readPdf(file, onProgress = () => {}, what = "Rechnung") {
  onProgress(0, "PDF wird geöffnet …");
  const pdf = await openPdf(file);
  try {
    const first = await renderPdfPage(pdf, 1, 600);
    const preview = await new Promise((r) => first.toBlob(r, "image/jpeg", 0.85));
    let text = "";
    const pages = Math.min(pdf.numPages, 10);
    for (let n = 1; n <= pages; n++) {
      onProgress((n - 1) / pages, `${what} wird gelesen …`);
      text += (text ? "\n" : "") + await pageText(await pdf.getPage(n));
    }
    const scanned = text.replace(/\s/g, "").length < 30;
    if (scanned) {
      const big = await renderPdfPage(pdf, 1, 1800);
      text = await recognize(big, onProgress, what);
      // Arztrechnung: die Positionen gehen oft auf den nächsten Seiten weiter
      for (let n = 2; n <= Math.min(pages, 5) && isMedical(text); n++) text += "\n" + await recognize(await renderPdfPage(pdf, n, 1800), onProgress, `${what}, Seite ${n}`);
    }
    return { text, preview, pages: pdf.numPages, scanned };
  } finally {
    pdf.close();
  }
}

// ---------- Kamera in der App ----------

/**
 * Kamera direkt in der App öffnen (Rückkamera, Vollbild) und ein Foto aufnehmen.
 * @returns Blob (JPEG) oder null bei Abbruch. Wirft, wenn es keine Kamera gibt oder sie nicht erlaubt ist.
 */
export async function takePhoto(hintText = "Kassenzettel flach hinlegen und ganz ins Bild nehmen") {
  if (!navigator.mediaDevices?.getUserMedia) throw new Error("Keine Kamera verfügbar");
  const stream = await navigator.mediaDevices.getUserMedia({
    audio: false, video: { facingMode: { ideal: "environment" }, width: { ideal: 1920 }, height: { ideal: 1440 } },
  });
  return new Promise((resolve) => {
    const video = document.createElement("video");
    Object.assign(video, { autoplay: true, playsInline: true, muted: true, srcObject: stream });
    video.setAttribute("playsinline", "");
    const done = (blob) => {
      stream.getTracks().forEach((t) => t.stop());
      overlay.remove();
      document.removeEventListener("keydown", onKey);
      resolve(blob);
    };
    const shoot = () => {
      if (!video.videoWidth) return;
      const canvas = document.createElement("canvas");
      canvas.width = video.videoWidth; canvas.height = video.videoHeight;
      canvas.getContext("2d").drawImage(video, 0, 0);
      canvas.toBlob((b) => done(b), "image/jpeg", 0.9);
    };
    const onKey = (e) => { if (e.key === "Escape") done(null); };
    const btn = (cls, label, aria, fn) => { const b = document.createElement("button"); b.type = "button"; b.className = cls; b.textContent = label; b.setAttribute("aria-label", aria); b.onclick = fn; return b; };
    const overlay = document.createElement("div");
    overlay.className = "camera";
    const frame = document.createElement("div");
    frame.className = "camera-frame";
    const hint = document.createElement("p");
    hint.className = "camera-hint";
    hint.textContent = hintText;
    const bar = document.createElement("div");
    bar.className = "camera-bar";
    bar.append(btn("camera-cancel", "Abbrechen", "Abbrechen", () => done(null)), btn("camera-shoot", "", "Foto aufnehmen", shoot), document.createElement("span"));
    overlay.append(video, frame, hint, bar);
    document.body.append(overlay);
    document.addEventListener("keydown", onKey);
  });
}

/** Foto fürs Belege-Archiv verkleinern (lesbar, aber sparsam: meist 200–500 KB). */
export async function compressForArchive(blob) {
  const bitmap = await createImageBitmap(blob);
  const scale = Math.min(1, 2000 / Math.max(bitmap.width, bitmap.height));
  const canvas = document.createElement("canvas");
  canvas.width = Math.round(bitmap.width * scale);
  canvas.height = Math.round(bitmap.height * scale);
  canvas.getContext("2d").drawImage(bitmap, 0, 0, canvas.width, canvas.height);
  bitmap.close?.();
  return new Promise((resolve) => canvas.toBlob((b) => resolve(b || blob), "image/jpeg", 0.8));
}
