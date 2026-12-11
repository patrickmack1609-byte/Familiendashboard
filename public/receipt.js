// Kassenzettel: Foto → Text (Tesseract, läuft im Browser) → Vorschlag für eine Ausgabe.
// Das Foto verlässt das Handy nicht; gespeichert wird erst, wenn jemand den Vorschlag bestätigt.

// Bekannte Geschäfte → Kategorie (Name der Budget-Kategorie, ohne Groß/klein)
const STORES = [
  [/\brewe\b/i, "REWE", "Lebensmittel"], [/\bedeka\b/i, "EDEKA", "Lebensmittel"], [/\baldi\b/i, "ALDI", "Lebensmittel"],
  [/\blidl\b/i, "Lidl", "Lebensmittel"], [/\bnetto\b(?!\s*betrag)/i, "Netto", "Lebensmittel"], [/\bpenny\b/i, "Penny", "Lebensmittel"],
  [/\bkaufland\b/i, "Kaufland", "Lebensmittel"], [/\bnorma\b/i, "Norma", "Lebensmittel"], [/\bglobus\b/i, "Globus", "Lebensmittel"],
  [/\btegut\b/i, "tegut", "Lebensmittel"], [/\bdenn'?s\b/i, "denn's Biomarkt", "Lebensmittel"], [/\balnatura\b/i, "Alnatura", "Lebensmittel"],
  [/\bb[aä]ckerei\b|\bb[aä]cker\b/i, "Bäckerei", "Lebensmittel"], [/\bmetzgerei\b/i, "Metzgerei", "Lebensmittel"],
  [/\bdm[- ]?drogerie|\bdm\b/i, "dm", "Drogerie"], [/\brossmann\b/i, "Rossmann", "Drogerie"], [/\bm[uü]ller\b/i, "Müller", "Drogerie"],
  [/\bbudni\b/i, "Budni", "Drogerie"], [/\bapotheke\b/i, "Apotheke", "Drogerie"],
  [/\bh\s?&\s?m\b/i, "H&M", "Kleidung"], [/\bc\s?&\s?a\b/i, "C&A", "Kleidung"], [/\bkik\b/i, "KiK", "Kleidung"],
  [/\btakko\b/i, "Takko", "Kleidung"], [/\bdeichmann\b/i, "Deichmann", "Kleidung"], [/\bprimark\b/i, "Primark", "Kleidung"],
  [/\bzoo\b|\btierpark\b|\bschwimmbad\b|\bkino\b|\bfreibad\b/i, null, "Freizeit"],
];

// Zeilen mit der Endsumme, wichtigste zuerst
const TOTAL_WORDS = [/zu\s*zahlen/i, /\bsumme\b|\bsumme\s*eur|\bsum\b/i, /\bgesamt(betrag|summe)?\b/i, /\btotal\b/i, /\bbetrag\b/i,
  /\b(ec|karte|kartenzahlung|girocard|visa|mastercard)\b/i];
// Zeilen, deren Betrag nie die Summe ist
const NOT_TOTAL = /gegeben|r[uü]ckgeld|zur[uü]ck|wechselgeld|mwst|ust|steuer|netto\s*betrag|brutto|rabatt|pfand|bonus|punkte|zwischensumme/i;

const AMOUNT = /(-?\d{1,4}(?:[.\s]\d{3})*)\s?[,.]\s?(\d{2})(?!\d)/g;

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

function findDate(text, today) {
  const re = /(\d{1,2})\s?[.\-/]\s?(\d{1,2})\s?[.\-/]\s?(\d{4}|\d{2})(?!\d)/g;
  for (const m of text.matchAll(re)) {
    const y = m[3].length === 2 ? 2000 + Number(m[3]) : Number(m[3]);
    const d = new Date(y, Number(m[2]) - 1, Number(m[1]), 12);
    if (d.getDate() !== Number(m[1]) || d.getMonth() !== Number(m[2]) - 1) continue;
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
  for (const word of TOTAL_WORDS) {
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
  const category = catName ? categories.find((c) => c.name.toLowerCase() === catName.toLowerCase()) : null;

  const date = findDate(lines.join("\n"), today);
  return {
    amount_cents: amount, spent_on: date, store, category_id: category ? category.id : null,
    sure: { amount: sureAmount, date: date !== null, category: !!category },
  };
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
  const scale = Math.min(1, 1800 / Math.max(bitmap.width, bitmap.height));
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
export async function recognize(file, onProgress = () => {}) {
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
          if (m.status === "recognizing text") progress(m.progress, "Kassenzettel wird gelesen …");
          else if (m.progress != null) progress(m.progress * 0.2, "Texterkennung wird geladen …");
        },
      });
    })().catch((err) => { workerPromise = null; throw err; });
  }
  const worker = await workerPromise;
  const image = await prepare(file);
  onProgress(0, "Kassenzettel wird gelesen …");
  const { data } = await worker.recognize(image);
  return data.text || "";
}

// ---------- Kamera in der App ----------

/**
 * Kamera direkt in der App öffnen (Rückkamera, Vollbild) und ein Foto aufnehmen.
 * @returns Blob (JPEG) oder null bei Abbruch. Wirft, wenn es keine Kamera gibt oder sie nicht erlaubt ist.
 */
export async function takePhoto() {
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
    hint.textContent = "Kassenzettel flach hinlegen und ganz ins Bild nehmen";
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
