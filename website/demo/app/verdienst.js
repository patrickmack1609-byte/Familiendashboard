// Verdienstnachweise im Reiter „Einnahmen“ der Budgetplanung:
// PDF hochladen oder Ausdruck fotografieren → Brutto, Netto, Monat erkennen → prüfen → Gehalt eintragen,
// Nachweis als PDF auf dem Server. Per Mail eingegangene Nachweise werden beim Öffnen automatisch eingetragen,
// wenn alles sicher erkannt wurde; sonst stehen sie unter „Bitte prüfen“.

import { h, api, monthField, confirmButton, homeOnly, forgetLoaded } from "./ui.js";
import { recognize, takePhoto, compressForArchive, readPdf, MAX_PDF_BYTES, isPdf } from "./receipt.js";
import { parsePayslip, parseTaxCertificate, isTaxCertificate } from "./payslip.js";
import { cropDialog, readUpright } from "./scan.js";
import { fullEuro } from "./charts.js";

const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const monthLabel = (ym) => (ym ? `${MONTHS[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}` : "Monat unbekannt");
const euroIn = (cents) => (cents == null ? "" : (cents / 100).toFixed(2).replace(".", ","));
const SOURCE = { upload: "PDF", foto: "Foto", mail: "Mail" };

function parseEuro(text) {
  let t = String(text ?? "").replace(/\s|€/g, "");
  if (!t) return null;
  if (t.includes(",")) t = t.replace(/\./g, "").replace(",", ".");
  const v = Number(t);
  return Number.isFinite(v) ? Math.round(v * 100) : NaN;
}

async function blobToBase64(blob) {
  const buf = new Uint8Array(await blob.arrayBuffer());
  let s = "";
  for (let i = 0; i < buf.length; i += 0x8000) s += String.fromCharCode(...buf.subarray(i, i + 0x8000));
  return btoa(s);
}

const TAX_FIELDS = ["tax_gross_cents", "tax_cents", "tax_gross_ytd_cents", "tax_ytd_cents"];
const taxOf = (g) => Object.fromEntries(TAX_FIELDS.map((k) => [k, g[k] ?? null]));
/** Verdienstnachweis oder Lohnsteuerbescheinigung? Der Text entscheidet, ohne Treffer der Kasten, in dem hochgeladen wurde. */
const parseAny = (text, parents, certificate = false) => (isTaxCertificate(text) || (certificate && !parsePayslip(text, parents).sure) ? parseTaxCertificate(text, parents) : parsePayslip(text, parents));

/**
 * Früher gespeicherte Nachweise ohne Lohnsteuer noch einmal lesen und Lohnsteuer/Steuerbrutto nachtragen.
 * Gehalt und Datei bleiben unverändert.
 */
export async function readMissingTax(year, profileId, onProgress = () => {}) {
  const { payslips } = await api(`/planning/payslips?year=${year}`);
  const list = payslips.filter((p) => p.kind === "nachweis" && p.status === "erfasst" && p.profile_id === profileId && p.tax_cents == null);
  let found = 0;
  for (const [i, p] of list.entries()) {
    onProgress(i + 1, list.length);
    try {
      if (p.archived) continue;
      const res = await fetch(p.file, { credentials: "same-origin" });
      if (!res.ok) continue;
      const tax = taxOf(parsePayslip((await textOf(await res.blob(), () => {})).text));
      if (tax.tax_cents == null) continue;
      await api(`/planning/payslips/${p.id}`, { method: "PATCH", body: tax });
      found++;
    } catch { /* zählt als nicht gefunden */ }
  }
  return { found, failed: list.length - found };
}

/** Als Netto zählt der Auszahlungsbetrag (was aufs Konto kommt); fehlt er, das gesetzliche Netto. */
const chosenNet = (g) => g.payout_cents ?? g.netto_cents;

/** Pro Sitzung nur einmal automatisch versuchen (danach unter „Bitte prüfen“). */
function tried(id) {
  const key = `fd-payslip-gelesen-${id}`;
  try {
    if (sessionStorage.getItem(key)) return true;
    sessionStorage.setItem(key, "1");
  } catch { /* ohne Speicher: jedes Mal versuchen */ }
  return false;
}

/** Text aus einer PDF (Datei oder vom Server geladen). */
async function textOf(blob, onProgress) {
  const read = await readPdf(blob, onProgress, "Verdienstnachweis");
  return { text: read.text, preview: read.preview };
}

/**
 * Per Mail eingegangene, noch nicht erfasste Nachweise auslesen und – wenn alles sicher erkannt ist – eintragen.
 * Läuft beim Öffnen der Budgetplanung im Hintergrund. Gibt die Zahl der eingetragenen Nachweise zurück.
 */
export async function autoPayslips(data, year) {
  const parents = data.profiles.filter((p) => p.role === "parent");
  await api("/planning/payslips/mail?auto=1", { method: "POST", body: {} }).catch(() => null);
  const { payslips } = await api(`/planning/payslips?year=${year}`);
  let entered = 0;
  for (const p of payslips.filter((x) => x.status === "neu" && x.source === "mail")) {
    if (tried(p.id)) continue;   // schon versucht: wartet unter „Bitte prüfen“
    try {
      const blob = await (await fetch(p.file, { credentials: "same-origin" })).blob();
      const { text } = await textOf(blob, () => {});
      const g = parseAny(text, parents, p.kind === "bescheinigung");
      const profile = p.profile_id ?? g.profile_id;
      if (!g.sure || !profile) continue;
      const amounts = g.kind === "bescheinigung" ? {} : { gross_cents: g.gross_cents, net_cents: chosenNet(g) };
      await api(`/planning/payslips/${p.id}`, { method: "PATCH", body: {
        profile_id: profile, month: g.month ?? p.month, kind: g.kind, ...amounts, ...taxOf(g) } });
      entered++;
    } catch { /* bleibt unter „Bitte prüfen“ */ }
  }
  return entered;
}

/** Kasten „Verdienstnachweise“ im Reiter Einnahmen; mit certificate der Kasten „Lohnsteuerbescheinigung“ im Reiter Steuererklärung. */
export function payslipBox({ data, redraw }, year, { certificate = false } = {}) {
  const WHAT = certificate ? "Lohnsteuerbescheinigung" : "Verdienstnachweis";
  const PLURAL = certificate ? "Lohnsteuerbescheinigungen" : "Verdienstnachweise";
  const parents = data.profiles.filter((p) => p.role === "parent");
  const box = h("div", { class: "payslips" });
  const work = h("div", {});
  const listBox = h("div", {}, h("p", { class: "quiet" }, `${PLURAL} werden geladen …`));
  const mailBox = h("div", {});
  const msg = h("p", { class: "quiet", hidden: true });
  const file = h("input", { type: "file", accept: "application/pdf,.pdf,image/jpeg,image/*", hidden: true, "aria-label": `${WHAT} als PDF oder Foto` });
  let pages = [];   // Fotos (Blobs) eines Ausdrucks, eine je Seite

  const say = (text) => { msg.textContent = text; msg.hidden = !text; };
  const reset = () => { pages = []; file.value = ""; work.replaceChildren(); say(""); };

  const progress = (thumb) => {
    const bar = h("progress", { max: 1, value: 0 });
    const status = h("span", { class: "quiet" }, "Wird gelesen …");
    work.replaceChildren(h("div", { class: "receipt-progress" }, thumb, h("div", {}, status, bar)));
    return (p, label) => { bar.value = p; status.textContent = `${label} ${Math.round(p * 100)} %`; };
  };

  const fromPdf = async (pdf) => {
    if (pdf.size > MAX_PDF_BYTES) return say("Die PDF-Datei ist größer als 20 MB.");
    const onProgress = progress(h("div", { class: "receipt-thumb pdf-thumb" }, "📄", h("small", {}, "PDF")));
    let text = "", preview = null;
    try { ({ text, preview } = await textOf(pdf, onProgress)); } catch (err) { say(`PDF nicht lesbar (${err.message}). Bitte von Hand eintragen.`); }
    work.replaceChildren(review({ guess: parseAny(text, parents, certificate), preview, pdf }));
  };

  const fromPhotos = async () => {
    const onProgress = progress(h("img", { class: "receipt-thumb", alt: "Verdienstnachweis", src: URL.createObjectURL(pages[0]) }));
    let text = "";
    try {
      for (const [i, photo] of pages.entries()) {
        // Steht die Seite auf dem Kopf, wird sie gedreht erkannt und so auch gespeichert
        const up = await readUpright(photo, (b) => recognize(b, (p, l) => onProgress((i + p) / pages.length, l), "Verdienstnachweis"));
        pages[i] = up.blob;
        text += "\n" + up.text;
      }
    } catch (err) { say(`Texterkennung fehlgeschlagen (${err.message}). Bitte von Hand eintragen.`); }
    work.replaceChildren(review({ guess: parseAny(text, parents, certificate), preview: pages[0], photos: pages }));
  };

  const camera = async () => {
    say("");
    try {
      const shot = await takePhoto(`${WHAT} flach hinlegen, ganze Seite ins Bild`);
      if (!shot) return;
      const photo = await cropDialog(shot, { title: `${WHAT} zuschneiden` });
      if (!photo) return;
      pages.push(photo);
      work.replaceChildren(h("div", { class: "receipt-progress" },
        ...pages.map((p, i) => h("img", { class: "receipt-thumb", alt: `Seite ${i + 1}`, src: URL.createObjectURL(p) })),
        h("div", { class: "actions left" },
          h("button", { type: "button", class: "btn", onclick: fromPhotos }, pages.length > 1 ? `Auslesen (${pages.length} Seiten)` : "Auslesen"),
          pages.length < 6 ? h("button", { type: "button", class: "btn secondary", onclick: camera }, "＋ weitere Seite") : null,
          h("button", { type: "button", class: "btn secondary", onclick: reset }, "Abbrechen"))));
    } catch (err) {
      say(err?.name === "NotAllowedError"
        ? "Die Kamera ist für diese Seite nicht erlaubt (Einstellungen des Browsers). Du kannst ein Foto hochladen."
        : "Die Kamera ließ sich nicht öffnen. Du kannst ein Foto oder eine PDF hochladen.");
    }
  };

  file.addEventListener("change", async () => {
    const f = file.files?.[0];
    if (!f) return;
    if (isPdf(f)) return fromPdf(f);
    const photo = await cropDialog(f, { title: `${WHAT} zuschneiden` });
    file.value = "";
    if (!photo) return;
    pages = [photo];
    return fromPhotos();
  });

  /** Prüfen-Formular: neu (pdf/photos) oder ein schon gespeicherter Nachweis (slip). */
  const review = ({ guess, preview, pdf = null, photos = null, slip = null }) => {
    const cert = guess.kind === "bescheinigung";
    const unsure = (ok) => (ok || guess.saved ? "" : "unsure");
    const person = h("select", { "aria-label": "Wer", class: unsure(slip?.profile_id ?? guess.profile_id) },
      h("option", { value: "" }, "Wer? …"), parents.map((p) => h("option", { value: p.id, selected: p.id === (slip?.profile_id ?? guess.profile_id) }, p.name)));
    const month = monthField(guess.month ?? slip?.month ?? "", "Abrechnungsmonat", { empty: true });
    if (!guess.month && !guess.saved) month.classList.add("unsure");
    const taxYearIn = h("input", { type: "number", min: 2000, max: 2100, class: `qty ${unsure(guess.month)}`, "aria-label": "Jahr der Bescheinigung", value: (guess.month ?? slip?.month ?? `${year}`).slice(0, 4) });
    const euroField = (label, cents, sure = true) => h("input", { inputmode: "decimal", class: `qty ${sure ? "" : unsure(false)}`, "aria-label": label, placeholder: "0,00", value: euroIn(cents) });
    const wage = euroField(cert ? "Bruttoarbeitslohn" : "Steuerbrutto", guess.tax_gross_cents, !cert || guess.tax_gross_cents != null);
    const wageTax = euroField(cert ? "Einbehaltene Lohnsteuer" : "Lohnsteuer", guess.tax_cents, !cert || guess.tax_cents != null);
    const wageYear = euroField("Steuerbrutto seit Januar", guess.tax_gross_ytd_cents), taxSoFar = euroField("Lohnsteuer seit Januar", guess.tax_ytd_cents);
    // Falsch erkannt? Art umstellen, die Datei bleibt dieselbe
    const kindIn = h("select", { "aria-label": "Art", onchange: () => work.replaceChildren(review({ preview, pdf, photos, slip,
      guess: { month: guess.month, profile_id: Number(person.value) || null, kind: kindIn.value } })) },
      h("option", { value: "nachweis", selected: !cert }, "Verdienstnachweis"), h("option", { value: "bescheinigung", selected: cert }, "Lohnsteuerbescheinigung"));
    const gross = h("input", { inputmode: "decimal", class: `qty ${unsure(guess.gross_cents != null)}`, "aria-label": "Brutto", placeholder: "0,00", value: euroIn(guess.gross_cents) });
    const startNet = slip?.net_cents ?? chosenNet(guess);
    const net = h("input", { inputmode: "decimal", class: `qty ${unsure(startNet != null)}`, "aria-label": "Netto", placeholder: "0,00", value: euroIn(startNet) });
    // Steht daneben ein anderes gesetzliches Netto, nur zur Info zeigen (eingetragen wird die Auszahlung)
    const choice = guess.payout_cents != null && guess.netto_cents != null && guess.payout_cents !== guess.netto_cents
      ? h("p", { class: "quiet" }, `Eingetragen wird der Auszahlungsbetrag. Gesetzliches Netto laut Nachweis: ${fullEuro(guess.netto_cents)}.`) : null;
    const err = h("p", { class: "error", hidden: true });
    const fail = (t) => { err.textContent = t; err.hidden = false; };
    const busy = h("button", { class: "btn" }, slip ? "Änderungen speichern" : "Speichern und eintragen");
    const save = async (ev) => {
      ev.preventDefault();
      const g = parseEuro(gross.value), n = parseEuro(net.value);
      const tax = { tax_gross_cents: parseEuro(wage.value), tax_cents: parseEuro(wageTax.value),
        tax_gross_ytd_cents: cert ? null : parseEuro(wageYear.value), tax_ytd_cents: cert ? null : parseEuro(taxSoFar.value) };
      if (!person.value) return fail(`Bitte auswählen, wessen ${cert ? "Bescheinigung" : "Verdienstnachweis"} das ist.`);
      if (Object.values(tax).some(Number.isNaN)) return fail("Bitte die Beträge zur Lohnsteuer prüfen.");
      if (cert && !/^20\d\d$/.test(taxYearIn.value)) return fail("Bitte das Jahr eintragen.");
      if (cert && (tax.tax_gross_cents == null || tax.tax_cents == null)) return fail("Bitte Zeile 3 und Zeile 4 eintragen.");
      if (!cert && !month.value()) return fail("Bitte den Abrechnungsmonat wählen.");
      if (!cert && (g == null || n == null || Number.isNaN(g) || Number.isNaN(n))) return fail("Bitte Brutto und Netto eintragen.");
      const body = { profile_id: Number(person.value), kind: cert ? "bescheinigung" : "nachweis", ...(cert ? { month: `${taxYearIn.value}-12` } : { month: month.value(), gross_cents: g, net_cents: n }), ...tax };
      busy.disabled = true;
      try {
        if (slip) {
          await api(`/planning/payslips/${slip.id}`, { method: "PATCH", body });
        } else if (pdf) {
          const q = new URLSearchParams(Object.entries(body).filter(([, v]) => v != null).map(([k, v]) => [k, String(v)]));
          const res = await fetch(`/api/planning/payslips?${q}`, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/pdf" }, body: pdf });
          if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || `Fehler ${res.status}`);
          forgetLoaded();   // geht nicht über api(): gemerkten Stand der Budgetplanung verwerfen
        } else {
          const jpegs = await Promise.all(photos.map(async (p) => blobToBase64(await compressForArchive(p))));
          await api("/planning/payslips", { method: "POST", body: { ...body, pages: jpegs } });
        }
        reset();
        await redraw();
      } catch (e) { busy.disabled = false; fail(e.message); }
    };
    return h("form", { class: "receipt-review plan-form", onsubmit: save },
      h("div", { class: "receipt-head" },
        preview ? h("img", { class: "receipt-thumb", alt: "Verdienstnachweis", src: URL.createObjectURL(preview) }) : null,
        h("p", { class: "quiet" }, guess.saved ? "Gespeicherte Werte – alles lässt sich ändern."
          : guess.sure ? "Erkannt – bitte kurz prüfen." : "Nicht alles sicher erkannt: gelb markierte Felder bitte prüfen.")),
      h("label", { class: "field" }, h("span", {}, "Wer"), person),
      h("label", { class: "field" }, h("span", {}, "Art"), kindIn),
      ...(cert ? [
        h("label", { class: "field" }, h("span", {}, "Jahr"), taxYearIn),
        h("label", { class: "field" }, h("span", {}, "Bruttoarbeitslohn"), wage, h("small", { class: "quiet" }, "Zeile 3")),
        h("label", { class: "field" }, h("span", {}, "Einbehaltene Lohnsteuer"), wageTax, h("small", { class: "quiet" }, "Zeile 4")),
      ] : [
        h("div", { class: "field" }, h("span", {}, "Monat"), month),
        h("label", { class: "field" }, h("span", {}, "Brutto"), gross, h("small", { class: "quiet" }, "Gesamtbrutto")),
        h("label", { class: "field" }, h("span", {}, "Netto"), net, h("small", { class: "quiet" }, "Auszahlungsbetrag")),
        choice,
        h("details", { class: "slip-tax", open: guess.tax_cents != null }, h("summary", {}, "Lohnsteuer für die Steuererklärung"),
          h("label", { class: "field" }, h("span", {}, "Steuerbrutto"), wage),
          h("label", { class: "field" }, h("span", {}, "Lohnsteuer"), wageTax, h("small", { class: "quiet" }, "laufende und sonstige zusammen")),
          h("label", { class: "field" }, h("span", {}, "Steuerbrutto seit Januar"), wageYear, h("small", { class: "quiet" }, "nur wenn der Nachweis Jahreswerte zeigt")),
          h("label", { class: "field" }, h("span", {}, "Lohnsteuer seit Januar"), taxSoFar)),
      ]), err,
      slip?.archived ? homeOnly(slip.name) : slip ? h("p", { class: "quiet" }, h("a", { href: slip.file, target: "_blank", rel: "noopener" }, `📄 ${slip.name} ansehen`)) : null,
      h("div", { class: "actions left" }, busy, h("button", { type: "button", class: "btn secondary", onclick: reset }, "Abbrechen"),
        slip ? confirmButton("Löschen", "Nachweis löschen?", async () => {
          try { await api(`/planning/payslips/${slip.id}`, { method: "DELETE" }); reset(); await redraw(); } catch (e) { fail(e.message); }
        }) : null));
  };

  /** Gespeicherten Nachweis öffnen: erfasste Werte direkt bearbeiten; noch nicht erfasste erst auslesen. */
  const openSlip = async (slip) => {
    if (slip.status === "erfasst") {
      work.replaceChildren(review({ guess: { kind: slip.kind, ...taxOf(slip), gross_cents: slip.gross_cents, net_cents: slip.net_cents, month: slip.month, profile_id: slip.profile_id, saved: true }, slip }));
      work.scrollIntoView?.({ block: "nearest" });
      return;
    }
    const onProgress = progress(h("div", { class: "receipt-thumb pdf-thumb" }, "📄", h("small", {}, "PDF")));
    let text = "", preview = null;
    try {
      const blob = await (await fetch(slip.file, { credentials: "same-origin" })).blob();
      ({ text, preview } = await textOf(blob, onProgress));
    } catch (err) { say(`PDF nicht lesbar (${err.message}). Bitte von Hand eintragen.`); }
    const guess = parseAny(text, parents, slip.kind === "bescheinigung");
    if (slip.gross_cents != null) Object.assign(guess, { gross_cents: slip.gross_cents, net_cents: slip.net_cents });
    work.replaceChildren(review({ guess, preview, slip }));
    work.scrollIntoView?.({ block: "nearest" });
  };

  const row = (slip) => h("div", { class: "row salary-row" }, h("div", { class: "main" },
    h("button", { type: "button", class: "expense-tap", onclick: () => openSlip(slip) },
      h("span", { class: "date" }, slip.kind === "bescheinigung" ? slip.month?.slice(0, 4) ?? "?" : slip.month ? MONTHS[Number(slip.month.slice(5, 7)) - 1] : "?"),
      h("span", { class: "what" },
        h("span", { class: `tag ${slip.status === "erfasst" ? "receipt" : "tax"}` }, slip.status === "erfasst" ? "erfasst" : "bitte prüfen"),
        ` ${slip.person ?? "Person unbekannt"}`, h("span", { class: "quiet" }, ` · ${SOURCE[slip.source] ?? slip.source}${slip.month ? "" : ` · ${monthLabel(null)}`}`)),
      h("span", { class: "amt" }, slip.gross_cents != null ? h("small", { class: "quiet" }, `brutto ${fullEuro(slip.gross_cents)} `) : null,
        slip.kind === "bescheinigung" && slip.tax_cents != null ? [h("small", { class: "quiet" }, `brutto ${fullEuro(slip.tax_gross_cents)}`), h("small", { class: "quiet" }, "Lohnsteuer"), h("strong", {}, fullEuro(slip.tax_cents))] : null,
        slip.net_cents != null ? h("strong", {}, fullEuro(slip.net_cents)) : null)),
    slip.archived ? homeOnly(slip.name) : h("a", { class: "quiet", href: slip.file, target: "_blank", rel: "noopener" }, `📄 ${slip.name}`)));

  const showMail = (mail) => {
    if (!mail.configured) {
      mailBox.replaceChildren(h("p", { class: "quiet" }, "Per Mail: noch nicht eingerichtet. Sobald das Lohn-Postfach in config.php steht, "
        + "kannst du Verdienstnachweise als PDF dorthin schicken (Anleitung: docs/verdienstnachweise.md)."));
      return;
    }
    const last = mail.last;
    const btn = h("button", { type: "button", class: "btn secondary", onclick: async () => {
      btn.disabled = true; btn.textContent = "Postfach wird abgerufen …";
      try {
        const r = await api("/planning/payslips/mail", { method: "POST", body: {} });
        if (r.error) throw new Error(r.error);
        await autoPayslips(data, year);
        await redraw();
      } catch (e) { btn.disabled = false; btn.textContent = "✉️ Postfach jetzt abrufen"; say(`Abruf fehlgeschlagen: ${e.message}`); }
    } }, "✉️ Postfach jetzt abrufen");
    const when = last?.checked_at ? new Date(last.checked_at) : null;
    mailBox.replaceChildren(...[
      h("p", { class: "quiet" }, `Per Mail: PDF an ${mail.address} schicken (nur von den freigegebenen Adressen). `
        + (when ? `Zuletzt abgerufen ${String(when.getDate()).padStart(2, "0")}.${String(when.getMonth() + 1).padStart(2, "0")}.${when.getFullYear()} `
          + `${String(when.getHours()).padStart(2, "0")}:${String(when.getMinutes()).padStart(2, "0")} Uhr.` : "")),
      last?.ignored?.length ? h("p", { class: "error" }, `Nicht übernommen (Absender nicht freigegeben): ${last.ignored.join(", ")}`) : null,
      last?.errors?.length ? h("p", { class: "error" }, last.errors.join(" · ")) : null,
      btn].filter(Boolean));
  };

  const load = async () => {
    try {
      const { payslips, mail } = await api(`/planning/payslips?year=${year}`);
      showMail(mail);
      const open = payslips.filter((x) => x.status === "neu");
      const done = payslips.filter((x) => x.status !== "neu" && (x.kind === "bescheinigung") === certificate);
      const twice = certificate && parents.find((p) => done.filter((x) => x.profile_id === p.id).length > 1);
      listBox.replaceChildren(...[
        open.length ? h("h3", {}, `Bitte prüfen (${open.length})`) : null,
        open.length ? h("div", { class: "list" }, open.map(row)) : null,
        h("h3", {}, `Gespeichert ${year}`),
        done.length ? h("div", { class: "list" }, done.map(row)) : h("p", { class: "quiet" }, `Noch keine ${PLURAL} für dieses Jahr.`),
        twice ? h("p", { class: "quiet" }, `Mehrere Bescheinigungen für ${twice.name} werden zusammengezählt (Arbeitgeberwechsel). Ist eine davon eine Korrektur, bitte die alte löschen.`) : null,
      ].filter(Boolean));
    } catch (err) {
      listBox.replaceChildren(h("p", { class: "error" }, `${PLURAL} nicht geladen (${err.message}).`));
    }
  };
  load();

  box.append(...[
    certificate ? null : h("h2", {}, PLURAL),
    certificate ? h("p", { class: "quiet" }, "PDF hochladen, Ausdruck fotografieren oder per Mail schicken: Jahr, Zeile 3 und Zeile 4 werden auf dem Smartphone ausgelesen. "
      + "Nach dem Prüfen rechnet die Simulation mit diesen Werten.") : h("p", { class: "quiet" }, "PDF hochladen oder den Ausdruck fotografieren: Brutto, Netto und Monat werden auf dem Smartphone ausgelesen. "
      + "Nach dem Prüfen wird das Gehalt eingetragen und der Nachweis als PDF auf eurem Server abgelegt."),
    h("div", { class: "receipt-start" },
      h("button", { type: "button", class: "btn", onclick: () => window.demoToast("Demo: In der echten App liest sie Foto oder PDF direkt auf dem Gerät aus. Hier bitte von Hand erfassen.") }, "📄 PDF hochladen"),
      h("button", { type: "button", class: "btn secondary", onclick: () => window.demoToast("Demo: In der echten App liest sie Foto oder PDF direkt auf dem Gerät aus. Hier bitte von Hand erfassen.") }, "📷 Ausdruck fotografieren")),
    file, msg, work, mailBox, listBox].filter(Boolean));
  return box;
}
