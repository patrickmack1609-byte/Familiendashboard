// Ausgaben (früher „Budget“; nur Eltern, am Küchen-Display nur kurz nach Eltern-PIN). Die Budgetplanung steht in planung.js.

import { h, api, load, preload, swap, euro, screenKeyboard, dateDe, confirmButton, dateField, isoDate, homeOnly, whoPick, taxCheck } from "./ui.js";
import { parseReceipt, parseItems, recognize, takePhoto, compressForArchive, isPdf, readPdf, openPdf, renderPdfPage, MAX_PDF_BYTES } from "./receipt.js";
import { cropDialog, readUpright } from "./scan.js";
import { refundFields, rxCheck, savePositions, saveRx } from "./gesundheit.js";
import { parsePositions, isMedical, mentionsRx } from "./gesundheit-regeln.js";
import { statementBox } from "./kontoauszug.js";

const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const monthName = (ym) => `${MONTHS[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}`;
const shiftMonth = (ym, n) => { const d = new Date(Number(ym.slice(0, 4)), Number(ym.slice(5, 7)) - 1 + n, 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`; };

let turns = 0;   // zählt die Aufrufe, damit eine langsame ältere Antwort die neuere Ansicht nicht überschreibt

export async function budgetView(root, { kitchen = false, onChange, month = null, openCat = null } = {}) {
  const turn = ++turns;
  const [summary, profiles] = await Promise.all([load(month ? `/budget?month=${month}` : "/budget"), load("/profiles")]);
  if (turn !== turns) return;   // inzwischen weitergeblättert: die neuere Ansicht gewinnt
  const names = Object.fromEntries(profiles.map((p) => [p.id, p.name]));
  const again = (opts = {}) => swap(root, () => budgetView(root, { kitchen, onChange, month, openCat, ...opts }));
  const cat = h("select", { "aria-label": "Kategorie" }, summary.categories.map((c) => h("option", { value: c.id }, c.name)));
  const amount = h("input", { type: kitchen ? "text" : "number", step: "0.01", min: "0", inputmode: kitchen ? "none" : "decimal", placeholder: "Betrag €", "aria-label": "Betrag in Euro", class: "qty" });
  const desc = h("input", { placeholder: "Wofür?", "aria-label": "Beschreibung", inputmode: kitchen ? "none" : null });
  const who = whoPick(profiles);
  // Arznei- und Hilfsmittel: Haken „auf Rezept“; bei Arzneimitteln hängt der Steuer-Haken daran
  const rx = rxCheck({ onToggle: () => tax.followRx() });
  const showRx = () => { const c = summary.categories.find((o) => o.id === Number(cat.value)); rx.set(c?.health ? { category: c.name, description: desc.value } : {}); };
  desc.addEventListener("input", showRx);
  cat.addEventListener("change", showRx);
  showRx();
  const tax = taxCheck(cat, summary.categories, { label: "Für die Steuererklärung", rxOn: () => rx.fits });
  let target = amount;
  const add = async (ev) => {
    ev.preventDefault();
    const cents = Math.round(parseFloat(amount.value.replace(",", ".")) * 100);
    if (!cents) return;
    const saved = await api("/budget/expenses", { method: "POST", body: { category_id: Number(cat.value), amount_cents: cents, description: desc.value, tax: tax.checked, profile_ids: who.ids() } });
    if (rx.on) await saveRx(saved.id);
    onChange?.();
    await again({ openCat: Number(cat.value) });
  };
  const form = h("form", { class: "add", onsubmit: add }, cat, amount, desc, who,
    h("label", { class: "check tax-check" }, tax, "Steuererklärung"), rx.el, h("button", { class: "btn" }, "Ausgabe erfassen"));
  // Am Touchscreen: eine Tastatur, die in das zuletzt angetippte Feld schreibt
  let keyboard = null;
  if (kitchen) {
    const proxy = h("input", { hidden: true });
    form.append(proxy);
    keyboard = screenKeyboard(proxy);
    proxy.addEventListener("input", () => { target.value = proxy.value; });
    for (const field of [amount, desc]) field.addEventListener("focus", () => { target = field; proxy.value = field.value; });
  }
  const now = new Date();
  const thisMonth = summary.month === `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`;
  // Alle Einträge einer Kategorie im gewählten Monat (Antippen klappt auf/zu).
  // Am Smartphone lässt sich jeder Eintrag antippen und nachträglich ändern.
  const entries = async (c, box) => {
    const list = await api(`/budget/expenses?month=${summary.month}&category_id=${c.id}`);
    box.replaceChildren(list.length
      ? h("div", { class: "expense-list" }, list.map((x) => expenseRow(x, c)))
      : h("p", { class: "quiet" }, "Keine Einträge in diesem Monat."));
  };
  const expenseRow = (x, c) => {
    const edit = h("div", { hidden: true });
    const line = h("div", { class: "expense" },
      h("button", { type: "button", class: "expense-tap", disabled: kitchen, "aria-label": kitchen ? null : `${x.description || "Eintrag"} bearbeiten`,
        onclick: () => {
          if (!edit.hidden) { edit.hidden = true; return; }
          edit.replaceChildren(expenseEditor(x, summary.categories, profiles, async (catId) => { onChange?.(); await again({ openCat: catId ?? c.id }); }, () => { edit.hidden = true; }));
          edit.hidden = false;
        } },
        h("span", { class: "date" }, dateDe(new Date(`${x.spent_on}T12:00`))),
        h("span", { class: "what" }, x.description || "—", Number(x.tax) ? h("span", { class: "tag tax" }, "Steuer") : null,
          x.health_art === "rezept" ? h("span", { class: "tag rx" }, "Rezept") : null,
          x.health_refund_cents ? h("span", { class: "tag refund" }, x.health_refund_cents >= x.amount_cents ? "erstattet" : `${euro(x.health_refund_cents)} erstattet`)
            : Number(x.health_submitted) ? h("span", { class: "tag refund" }, x.health_refund_cents === 0 ? "abgelehnt" : "eingereicht") : null,
          x.profile_ids.length ? h("span", { class: "tag who" }, x.profile_ids.map((id) => names[id]).filter(Boolean).join(", ")) : null,
          x.created_by_name ? h("span", { class: "quiet" }, ` · ${x.created_by_name}`) : null),
        h("strong", { class: "amt" }, euro(x.amount_cents))),
      confirmButton("✕", "Löschen?", async () => {
        await api(`/budget/expenses/${x.id}`, { method: "DELETE" });
        onChange?.();
        await again({ openCat: c.id });
      }, "btn secondary small"));
    return h("div", {}, line, x.receipt_archived ? homeOnly(x.receipt_name) : receiptLink(x.receipt_image, x.receipt_name, x.receipt_mime), edit);
  };
  const catRow = (c) => {
    const box = h("div", { hidden: c.id !== openCat });
    const head = h("button", { type: "button", class: "cat-tap", "aria-expanded": String(c.id === openCat), onclick: async () => {
      onChange?.();
      const open = box.hidden;
      box.hidden = !open;
      head.setAttribute("aria-expanded", String(open));
      head.querySelector(".chev").textContent = open ? "▾" : "▸";
      if (open) await entries(c, box);
    } },
      h("strong", {}, h("span", { class: "chev", "aria-hidden": "true" }, c.id === openCat ? "▾" : "▸"), " ", c.name),
      // Ohne Limit nur der ausgegebene Betrag, kein Balken
      c.monthly_limit_cents
        ? [h("div", { class: "meta" }, `${euro(c.spent_cents)} von ${euro(c.monthly_limit_cents)}`, c.warning ? " · ⚠️ über 80 %" : ""),
           h("div", { class: `bar ${c.warning ? "warn" : ""}` }, h("span", { style: `width:${Math.min(100, c.ratio * 100)}%` }))]
        : h("div", { class: "meta" }, euro(c.spent_cents)));
    if (c.id === openCat) entries(c, box);
    return h("div", { class: "row cat-row" }, h("div", { class: "main" }, head, box));
  };
  const note = pendingNote ? h("p", { class: "error" }, pendingNote) : pendingInfo ? h("p", { class: "notice", role: "status" }, pendingInfo) : null;
  pendingNote = "";
  pendingInfo = "";
  root.replaceChildren(...[
    note,
    h("div", { class: "month-nav" },
      h("button", { type: "button", class: "btn secondary small", "aria-label": "Monat zurück", onclick: () => again({ month: shiftMonth(summary.month, -1), openCat: null }) }, "‹"),
      h("p", {}, h("strong", {}, euro(summary.total_spent_cents)), summary.total_limit_cents ? ` von ${euro(summary.total_limit_cents)}` : "", ` im ${monthName(summary.month)}`),
      h("button", { type: "button", class: "btn secondary small", "aria-label": "Monat vor", onclick: () => again({ month: shiftMonth(summary.month, 1), openCat: null }) }, "›")),
    thisMonth ? h("p", { class: "quiet who-hint" }, "„Für“: Personen anhaken, für die die Ausgabe ist. Mehrere teilen sie sich gleich, ohne Haken gilt sie für die ganze Familie.") : null,
    thisMonth ? form : h("p", { class: "quiet" }, "Neue Ausgaben werden im aktuellen Monat erfasst."),
    kitchen ? null : receiptBox(summary.categories, profiles, async (saved) => {
      onChange?.();
      await again({ month: saved.spent_on.slice(0, 7) === summary.month ? month : saved.spent_on.slice(0, 7), openCat: saved.category_id });
    }),
    kitchen ? null : statementBox(summary.categories, async ({ added, skipped, declined, month: m, card }) => {
      pendingInfo = !added && !skipped && declined ? `✅ Gemerkt: ${declined} × „Nein“, keine Ausgabe übernommen.` : `✅ ${added === 1 ? "1 Ausgabe" : `${added} Ausgaben`} aus ${card ? "der Kreditkartenabrechnung" : "dem Kontoauszug"} übernommen`
        + (skipped ? ` (${skipped} waren schon übernommen)` : "") + ".";
      onChange?.();
      await again({ month: m ?? month, openCat: null });
    }, { profiles, demo: () => window.demoStatement() }),
    thisMonth ? keyboard : null,
    h("p", { class: "quiet" }, kitchen ? "Kategorie antippen für alle Einträge." : "Kategorie antippen für alle Einträge, Eintrag antippen zum Ändern."),
    h("div", { class: "list" }, summary.categories.map(catRow)),
    kitchen ? null : archiveBox(),
  ].filter(Boolean));
  // Nachbarmonate schon holen, damit das Blättern sofort geht
  preload(`/budget?month=${shiftMonth(summary.month, -1)}`);
  if (!thisMonth) preload(`/budget?month=${shiftMonth(summary.month, 1)}`);
}

/**
 * „Kassenzettel fotografieren“: Foto → Texterkennung auf dem Smartphone → vorbefülltes Formular.
 * Gespeichert wird erst nach „Speichern“; unsichere Felder sind markiert.
 */
export function receiptBox(categories, profiles, onSaved, { label = "📷 Kassenzettel fotografieren" } = {}) {
  const box = h("div", { class: "receipt" });
  const file = h("input", { type: "file", accept: "image/*,application/pdf,.pdf", hidden: true, "aria-label": "Foto vom Kassenzettel oder Rechnung als PDF" });
  const camMsg = h("p", { class: "quiet", hidden: true });
  const camera = async () => {
    camMsg.hidden = true;
    try {
      const shot = await takePhoto();
      // Aufs Blatt zuschneiden und gerade ziehen (Ecken prüfbar), dann auslesen
      const photo = shot && await cropDialog(shot, { title: "Beleg zuschneiden" });
      if (photo) await handle(photo);
    } catch (err) {
      // Keine Kamera oder nicht erlaubt: dann über die Fotoauswahl des Smartphones
      camMsg.textContent = err?.name === "NotAllowedError"
        ? "Die Kamera ist für diese Seite nicht erlaubt (Einstellungen des Browsers). Du kannst ein Foto oder eine PDF hochladen."
        : "Die Kamera ließ sich nicht öffnen. Du kannst ein Foto oder eine PDF hochladen.";
      camMsg.hidden = false;
    }
  };
  const start = h("div", { class: "receipt-start" },
    h("button", { type: "button", class: "btn", onclick: () => window.demoToast("Demo: In der echten App liest sie Foto oder PDF direkt auf dem Gerät aus. Hier bitte von Hand erfassen.") }, label),
    h("button", { type: "button", class: "btn secondary", onclick: () => window.demoToast("Demo: In der echten App liest sie Foto oder PDF direkt auf dem Gerät aus. Hier bitte von Hand erfassen.") }, "📎 Foto oder PDF hochladen"));
  const reset = () => { file.value = ""; box.replaceChildren(start, camMsg, file); };
  file.addEventListener("change", async () => {
    const f = file.files?.[0];
    if (!f) return;
    if (isPdf(f)) return handle(f);
    const photo = await cropDialog(f, { title: "Beleg zuschneiden" });
    if (photo) handle(photo); else file.value = "";
  });
  const handle = async (photo) => {
    const pdf = isPdf(photo);
    if (pdf && photo.size > MAX_PDF_BYTES) {
      camMsg.textContent = "Die PDF-Datei ist größer als 20 MB. Bitte eine kleinere Datei wählen.";
      camMsg.hidden = false; file.value = ""; return;
    }
    camMsg.hidden = true;
    const bar = h("progress", { max: 1, value: 0 });
    const status = h("span", { class: "quiet" }, pdf ? "PDF wird geöffnet …" : "Texterkennung wird geladen …");
    const thumb = pdf ? h("div", { class: "receipt-thumb pdf-thumb", "aria-label": "Rechnung (PDF)" }, "📄", h("small", {}, "PDF"))
      : h("img", { class: "receipt-thumb", alt: "Kassenzettel", src: URL.createObjectURL(photo) });
    box.replaceChildren(h("div", { class: "receipt-progress" }, thumb, h("div", {}, status, bar)));
    const onProgress = (p, label) => { bar.value = p; status.textContent = `${label} ${Math.round(p * 100)} %`; };
    let text = "";
    let shown = thumb;
    try {
      if (pdf) {
        const read = await readPdf(photo, onProgress);
        text = read.text;
        if (read.preview) {
          shown = h("img", { class: "receipt-thumb", alt: "Erste Seite der Rechnung", src: URL.createObjectURL(read.preview) });
        }
      } else {
        // Steht der Zettel auf dem Kopf, wird er gedreht erkannt und so gespeichert
        const up = await readUpright(photo, (b) => recognize(b, onProgress), 6);
        text = up.text;
        if (up.blob !== photo) { photo = up.blob; shown.src = URL.createObjectURL(photo); }
      }
    } catch (err) {
      status.textContent = `Das hat nicht geklappt (${err.message}). Bitte von Hand eintragen.`;
    }
    box.replaceChildren(review(parseReceipt(text, categories), text, shown, photo, parseItems(text)));
  };

  const review = (guess, text, thumb, photo, items = { key: null, lines: [] }) => {
    const pdf = isPdf(photo);
    // Arztrechnung: Positionen merken (Reiter „Gesundheit“ in der Budgetplanung)
    const positions = isMedical(text) ? parsePositions(text) : [];
    if (positions.length && !guess.category_id) {
      const health = categories.find((c) => c.health && /leistung|arzt|gesundheit/i.test(c.name)) ?? categories.find((c) => c.health);
      if (health) guess = { ...guess, category_id: health.id };
    }
    const check = (sure) => (sure ? "" : "unsure");
    const cat = h("select", { "aria-label": "Kategorie", class: check(guess.sure.category) },
      h("option", { value: "" }, "Kategorie wählen …"),
      categories.map((c) => h("option", { value: c.id, selected: c.id === guess.category_id }, c.name)));
    const amount = h("input", { inputmode: "decimal", "aria-label": "Betrag in Euro", class: `qty ${check(guess.sure.amount)}`, placeholder: "Betrag €",
      value: guess.amount_cents != null ? (guess.amount_cents / 100).toFixed(2).replace(".", ",") : "" });
    const desc = h("input", { "aria-label": "Wofür?", placeholder: "Wofür? (Geschäft)", value: guess.store || "" });
    const date = dateField(guess.spent_on || isoDate(new Date()), "Kaufdatum");
    const who = whoPick(profiles);
    const rx = rxCheck({ checked: mentionsRx(text), onToggle: () => tax.followRx() });
    const showRx = () => { const c = categories.find((o) => o.id === Number(cat.value)); rx.set(c?.health ? { category: c.name, description: desc.value, positions } : {}); };
    desc.addEventListener("input", showRx);
    cat.addEventListener("change", showRx);
    showRx();
    const tax = taxCheck(cat, categories, { rxOn: () => rx.fits });
    if (!guess.sure.date) date.classList.add("unsure");
    const msg = h("p", { class: "error", hidden: true });
    const save = async (ev) => {
      ev.preventDefault();
      const cents = Math.round(parseFloat(amount.value.replace(/\s/g, "").replace(",", ".")) * 100);
      if (!cents || cents < 0) { msg.textContent = "Bitte den Betrag prüfen."; msg.hidden = false; return; }
      if (!cat.value) { msg.textContent = "Bitte eine Kategorie wählen."; msg.hidden = false; return; }
      if (!date.iso()) { msg.textContent = "Bitte ein Datum wählen."; msg.hidden = false; return; }
      try {
        const saved = await api("/budget/expenses", { method: "POST", body: {
          category_id: Number(cat.value), amount_cents: cents, description: desc.value.trim() || (pdf ? "Rechnung" : "Kassenzettel"), spent_on: date.iso(), tax: tax.checked, profile_ids: who.ids() } });
        // Foto ins Belege-Familiendashboard (10 Jahre). Klappt das nicht, bleibt die Ausgabe trotzdem gespeichert.
        msg.hidden = true;
        try {
          // PDF unverändert (bleibt durchsuchbar), Fotos verkleinert als JPEG
          const body = pdf ? photo : await compressForArchive(photo);
          const res = await fetch(`/api/budget/expenses/${saved.id}/receipt`, { method: "POST", credentials: "same-origin",
            headers: { "Content-Type": pdf ? "application/pdf" : "image/jpeg" }, body });
          if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || `Fehler ${res.status}`);
        } catch (err) {
          alertLater(`Ausgabe gespeichert, aber ${pdf ? "die PDF" : "das Foto"} nicht (${err.message}).`);
        }
        const health = !!categories.find((c) => c.id === Number(cat.value))?.health;
        if (rx.on) await saveRx(saved.id).catch((err) => alertLater(`Ausgabe gespeichert, aber der Haken „auf Rezept“ nicht (${err.message}).`));
        let treated = null;
        if (health && positions.length) {
          try { await savePositions(saved.id, text); treated = positions.map((p) => p.date).filter(Boolean).sort().at(-1) ?? null; } catch (err) { alertLater(`Ausgabe gespeichert, aber die Positionen nicht (${err.message}).`); }
        }
        // Posten merken für die Einkaufs-Vorschläge (Einkaufsliste, Kinder-Wünsche). Fehler hier stören die Ausgabe nicht.
        if (items.lines.length && !positions.length) {
          api("/purchases", { method: "POST", body: { key: items.key, bought_on: date.iso(), store: desc.value.trim(), total_cents: cents, lines: items.lines } })
            .catch(() => {});
        }
        reset();
        await onSaved({ ...saved, spent_on: date.iso(), treated_on: treated, category_id: Number(cat.value) });
      } catch (err) {
        msg.textContent = err.message; msg.hidden = false;
      }
    };
    const unsure = !guess.sure.amount || !guess.sure.date || !guess.sure.category;
    return h("form", { class: "receipt-review", onsubmit: save },
      h("div", { class: "receipt-head" }, thumb,
        h("div", {},
          h("strong", {}, "Bitte prüfen und ergänzen"),
          h("p", { class: "quiet" }, unsure ? "Gelb markierte Felder konnte ich nicht sicher lesen." : "Alles erkannt. Stimmt es?"))),
      h("label", { class: "field" }, h("span", {}, "Betrag"), amount, h("span", { class: "quiet" }, "€")),
      h("div", { class: "field" }, h("span", {}, "Datum"), date),
      h("label", { class: "field" }, h("span", {}, "Kategorie"), cat),
      h("label", { class: "field" }, h("span", {}, "Wofür"), desc),
      who,
      h("label", { class: "check tax-check" }, tax, "Für die Steuererklärung (Beleg kommt in den Ordner Steuererklärung)"),
      rx.el,
      h("p", { class: "quiet" }, pdf ? "🧾 Die PDF wird unverändert im Belege-Familiendashboard 10 Jahre aufbewahrt."
        : "🧾 Das Foto wird als PDF im Belege-Familiendashboard 10 Jahre aufbewahrt."),
      positions.length ? h("p", { class: "quiet" }, `🩺 ${positions.length} Positionen der Arztrechnung erkannt: Budgetplanung, Reiter „Gesundheit“.`) : null,
      items.lines.length && !positions.length ? h("p", { class: "quiet" }, `🛒 ${items.lines.length} Posten erkannt: Sie helfen bei den Vorschlägen für die Einkaufsliste.`) : null,
      msg,
      h("div", { class: "actions left" },
        h("button", { class: "btn" }, "Speichern"),
        h("button", { type: "button", class: "btn secondary", onclick: reset }, "Verwerfen")),
      text ? h("details", { class: "receipt-text" }, h("summary", { class: "quiet" }, pdf ? "Text der Rechnung" : "Erkannter Text"), h("pre", {}, text)) : null);
  };

  reset();
  return box;
}

/** Hinweis oben in den Ausgaben, der nach dem Neuzeichnen stehen bleibt. */
let pendingNote = "";
let pendingInfo = "";
function alertLater(text) { pendingNote = text; }

/** Eine Ausgabe nachträglich ändern. */
function expenseEditor(x, categories, profiles, onSaved, onCancel) {
  const cat = h("select", { "aria-label": "Kategorie" }, categories.map((c) => h("option", { value: c.id, selected: c.id === Number(x.category_id) }, c.name)));
  const amount = h("input", { inputmode: "decimal", "aria-label": "Betrag in Euro", class: "qty", value: (x.amount_cents / 100).toFixed(2).replace(".", ",") });
  const desc = h("input", { "aria-label": "Wofür?", placeholder: "Wofür?", value: x.description || "" });
  const date = dateField(x.spent_on, "Datum");
  const who = whoPick(profiles, x.profile_ids);
  // Arzneimittel und medizinische Leistungen: was die Versicherung erstattet, zählt nicht für die Steuererklärung
  const isHealth = () => !!categories.find((c) => c.id === Number(cat.value))?.health;
  const centsNow = () => Math.round((parseFloat(amount.value.replace(/\s/g, "").replace(",", ".")) || 0) * 100);
  const refund = refundFields({ submitted: !!Number(x.health_submitted), refund_cents: x.health_refund_cents ?? null, amount: centsNow });
  // Arznei- und Hilfsmittel lassen sich nur mit Rezept einreichen
  const rx = rxCheck({ checked: x.health_art === "rezept", onToggle: () => tax.followRx(), onChange: () => { refund.el.hidden = !isHealth() || (rx.shown && !rx.on); } });
  const otherArt = x.health_art && !["rezept", "ohne"].includes(x.health_art); // im Reiter Gesundheit anders eingeordnet, z. B. als Impfung
  const showRefund = () => rx.set(isHealth() && !otherArt ? { category: categories.find((c) => c.id === Number(cat.value)).name, description: desc.value, free: x.health_other } : {});
  desc.addEventListener("input", showRefund);
  cat.addEventListener("change", showRefund);
  showRefund();
  const tax = taxCheck(cat, categories, { checked: !!Number(x.tax), rxOn: () => rx.fits });
  const msg = h("p", { class: "error", hidden: true });
  const save = async (ev) => {
    ev.preventDefault();
    const cents = Math.round(parseFloat(amount.value.replace(/\s/g, "").replace(",", ".")) * 100);
    if (!cents) { msg.textContent = "Bitte den Betrag prüfen."; msg.hidden = false; return; }
    if (!date.iso()) { msg.textContent = "Bitte ein Datum wählen."; msg.hidden = false; return; }
    try {
      const health = !isHealth() ? null : rx.shown ? { art: rx.on ? "rezept" : null, ...(rx.on ? refund.body() : { submitted: false, refund_cents: null }) }
        : { ...(x.health_art === "rezept" ? { art: null } : {}), ...refund.body() };
      await api(`/budget/expenses/${x.id}`, { method: "PATCH", body: { category_id: Number(cat.value), amount_cents: cents, description: desc.value.trim(), spent_on: date.iso(), tax: tax.checked, profile_ids: who.ids() } });
      if (health && (health.submitted || health.art || x.health_submitted != null)) await api(`/planning/health/${x.id}`, { method: "PUT", body: health });
      await onSaved(Number(cat.value));
    } catch (err) { msg.textContent = err.message; msg.hidden = false; }
  };
  return h("form", { class: "receipt-review expense-edit", onsubmit: save },
    h("label", { class: "field" }, h("span", {}, "Betrag"), amount, h("span", { class: "quiet" }, "€")),
    h("div", { class: "field" }, h("span", {}, "Datum"), date),
    h("label", { class: "field" }, h("span", {}, "Kategorie"), cat),
    h("label", { class: "field" }, h("span", {}, "Wofür"), desc),
    who,
    h("label", { class: "check tax-check" }, tax, x.receipt_id && !x.receipt_archived ? "Für die Steuererklärung (Beleg wird umsortiert)" : "Für die Steuererklärung"),
    rx.el, refund.el,
    x.receipt_archived ? homeOnly(x.receipt_name) : x.receipt_id ? receiptLink(x.receipt_image, x.receipt_name, x.receipt_mime) : h("p", { class: "quiet" }, "Kein Beleg zu dieser Ausgabe."),
    msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

/** Markierung „Beleg vorhanden“ mit Link (Dateiname wie im Archiv); ohne Beleg nichts. */
function receiptLink(src, name, mime = "") {
  if (!src) return null;
  const pdf = mime === "application/pdf" || /\.pdf$/i.test(name || "");
  return h("a", { class: "receipt-link", href: src, target: "_blank", rel: "noopener", title: pdf ? "Rechnung (PDF) ansehen" : "Beleg ansehen",
    onclick: (e) => { e.preventDefault(); showReceipt(src, name, mime); } },
    h("span", { class: "tag receipt" }, pdf ? "📄 PDF" : "🧾 Beleg"), h("span", { class: "receipt-name" }, name || "ansehen"));
}

/** Beleg groß ansehen. PDFs werden in der App Seite für Seite gezeigt (ohne Skripte der PDF). */
export function showReceipt(src, name = "", mime = "") {
  const pdf = mime === "application/pdf" || /\.pdf$/i.test(name || "");
  const close = () => view.remove();
  const pages = h("div", { class: "receipt-pages" }, pdf ? h("p", { class: "quiet" }, "PDF wird geladen …") : h("img", { src, alt: "Kassenzettel" }));
  const view = h("div", { class: "receipt-view", onclick: (e) => { if (e.target === view) close(); } },
    h("div", {}, name ? h("p", { class: "receipt-view-name" }, name) : null, pages,
      h("div", { class: "actions" },
        pdf ? h("a", { class: "btn secondary", href: src, download: name || "Rechnung.pdf" }, "⬇️ Herunterladen") : null,
        h("button", { class: "btn", onclick: close }, "Schließen"))));
  document.body.append(view);
  if (pdf) {
    (async () => {
      const res = await fetch(src, { credentials: "same-origin" });
      if (!res.ok) throw new Error(`Fehler ${res.status}`);
      const doc = await openPdf(await res.blob());
      try {
        const width = Math.min(1400, Math.round(Math.min(window.innerWidth, 900) * (window.devicePixelRatio || 1)));
        const canvases = [];
        for (let n = 1; n <= Math.min(doc.numPages, 20); n++) {
          const c = await renderPdfPage(doc, n, width);
          c.setAttribute("role", "img");
          c.setAttribute("aria-label", `Seite ${n} von ${doc.numPages}`);
          canvases.push(c);
          pages.replaceChildren(...canvases);
        }
        if (doc.numPages > 20) pages.append(h("p", { class: "quiet" }, `Nur die ersten 20 von ${doc.numPages} Seiten. Zum Ansehen aller Seiten herunterladen.`));
      } finally { doc.close(); }
    })().catch((err) => pages.replaceChildren(h("p", { class: "error" }, `Die PDF ließ sich nicht anzeigen (${err.message}). Bitte herunterladen.`)));
  }
}

/** Bereich „Belege-Familiendashboard“: Ordner wie auf dem Server – Jahre und Steuererklärung/Jahr. */
function archiveBox() {
  const body = h("div");
  let taxOnly = false;
  const load = async (year = null) => {
    const data = await api(`/receipts?${new URLSearchParams({ ...(year ? { year } : {}), ...(taxOnly ? { tax: "1" } : {}) })}`);
    const years = data.years.length ? data.years : [new Date().getFullYear()];
    const current = String(year ?? (data.receipts[0]?.spent_on.slice(0, 4) || years[0]));
    const shown = data.receipts.filter((r) => r.spent_on.startsWith(current));
    const sum = shown.reduce((s, r) => s + r.amount_cents, 0);
    const folderBtn = (label, on) => h("button", { type: "button", class: `chip ${taxOnly === on ? "on" : ""}`, "aria-pressed": String(taxOnly === on),
      onclick: () => { taxOnly = on; load(current); } }, label);
    body.replaceChildren(
      h("p", { class: "quiet" }, `Kassenzettel-Fotos und Rechnungen (PDF), ${data.keep_years} Jahre aufbewahrt (bis Ende des Kaufjahres + ${data.keep_years}), danach automatisch gelöscht. Nur für Eltern.`),
      h("div", { class: "chips" }, folderBtn("📁 Alle Belege", false), folderBtn("📁 Steuererklärung", true)),
      h("div", { class: "month-nav" },
        h("select", { "aria-label": "Jahr", onchange: (e) => load(e.target.value) }, years.map((y) => h("option", { value: y, selected: String(y) === current }, y))),
        h("span", { class: "quiet" }, `${shown.length} ${shown.length === 1 ? "Beleg" : "Belege"} · ${euro(sum)}`)),
      ...(shown.some((r) => r.archived) ? [h("p", { class: "quiet" }, "☁️ Belege, die älter als 2 Jahre sind, liegen nur noch auf eurem Storage Share, im selben Ordner und unter demselben Namen.")] : []),
      h("p", { class: "folder-path" }, `Belege-Familiendashboard / ${taxOnly ? "Steuererklärung / " : ""}${current}`),
      shown.length
        ? h("div", { class: "list" }, shown.map((r) => h("div", { class: "row archive-row" },
            r.archived ? h("span", { class: "pdf-tile", "aria-hidden": "true" }, "☁️") : r.mime === "application/pdf"
              ? h("button", { type: "button", class: "pdf-tile", "aria-label": `Rechnung ${r.store} (PDF) ansehen`, onclick: () => showReceipt(r.image, r.name, r.mime) }, "📄", h("small", {}, "PDF"))
              : h("img", { src: r.image, alt: `Beleg ${r.store}`, loading: "lazy", onclick: () => showReceipt(r.image, r.name) }),
            h("div", { class: "main" },
              h("strong", {}, r.store || "Kassenzettel", " · ", euro(r.amount_cents)), r.tax ? h("span", { class: "tag tax" }, "Steuer") : null,
              h("div", { class: "meta" }, `${dateDe(new Date(`${r.spent_on}T12:00`))} · ${r.category} · ${r.created_by}`),
              r.archived ? homeOnly(r.name) : receiptLink(r.image, r.name, r.mime),
              h("div", { class: "meta" }, `aufbewahrt bis ${dateDe(new Date(`${r.delete_after}T12:00`))}`, r.expense_id ? "" : " · Ausgabe gelöscht")),
            confirmButton("Löschen", "Beleg wirklich löschen?", async () => { await api(`/receipts/${r.id}`, { method: "DELETE" }); await load(current); }, "btn secondary small"))))
        : h("p", { class: "quiet" }, taxOnly ? "Keine Belege für die Steuererklärung in diesem Jahr. Haken „Steuererklärung“ bei der Ausgabe setzen." : "Noch keine Belege. Mit „📷 Kassenzettel fotografieren“ oder „📎 Foto oder PDF hochladen“ landen sie hier."));
  };
  const box = h("details", { class: "archive", ontoggle: () => { if (box.open && !body.childElementCount) load(); } },
    h("summary", {}, "🧾 Belege-Familiendashboard"), body);
  return box;
}

const centsOf = (text) => {
  let t = text.replace(/\s|€/g, "");
  if (t.includes(",")) t = t.replace(/\./g, "").replace(",", ".");   // 1.234,56 → 1234.56; ohne Komma zählt der Punkt als Komma
  if (t === "") return 0;
  const n = Number(t);
  return Number.isFinite(n) && n >= 0 ? Math.round(n * 100) : null;
};

/** Einstellungen: Kategorien der Ausgaben umbenennen, Monatslimit setzen (leer = kein Limit), ergänzen, löschen. */
export async function expenseCategorySettings() {
  const box = h("div", { class: "settings-box exp-cats" });
  const msg = h("p", { class: "error", hidden: true });
  const fail = (text) => { msg.textContent = text; msg.hidden = false; };
  const draw = async () => {
    const cats = await api("/budget/categories");
    msg.hidden = true;
    const act = async (fn) => { try { await fn(); await draw(); } catch (err) { fail(err.message); } };
    const rows = cats.map((c) => {
      const name = h("input", { value: c.name, "aria-label": `Name der Kategorie ${c.name}`, maxlength: 60 });
      const limit = h("input", { value: c.monthly_limit_cents ? (c.monthly_limit_cents / 100).toFixed(2).replace(".", ",") : "",
        inputmode: "decimal", placeholder: "kein Limit", "aria-label": `Monatslimit ${c.name} in Euro`, class: "qty" });
      const save = h("button", { type: "button", class: "btn secondary small", hidden: true, onclick: () => {
        const cents = centsOf(limit.value);
        if (cents === null) return fail("Bitte das Limit als Betrag eingeben, z. B. 80 oder 80,00.");
        if (!name.value.trim()) return fail("Bitte einen Namen eingeben.");
        act(() => api(`/budget/categories/${c.id}`, { method: "PATCH", body: { name: name.value.trim(), monthly_limit_cents: cents || null } }));
      } }, "Speichern");
      const dirty = () => { save.hidden = name.value.trim() === c.name && centsOf(limit.value) === c.monthly_limit_cents; };
      for (const el of [name, limit]) {
        el.addEventListener("input", dirty);
        el.addEventListener("keydown", (ev) => { if (ev.key === "Enter" && !save.hidden) save.click(); });
      }
      const others = cats.filter((o) => o.id !== c.id);
      const moveBox = h("div", { class: "cat-move", hidden: true });
      const del = c.used
        ? h("button", { type: "button", class: "btn secondary small", onclick: () => {
          const to = h("select", { "aria-label": "Einträge verschieben nach" }, others.map((o) => h("option", { value: o.id }, o.name)));
          moveBox.replaceChildren(h("span", {}, `${c.used} ${c.used === 1 ? "Eintrag wechselt" : "Einträge wechseln"} zu`), to,
            h("button", { type: "button", class: "btn small danger", onclick: () => act(() => api(`/budget/categories/${c.id}?move_to=${to.value}`, { method: "DELETE" })) }, "Löschen"),
            h("button", { type: "button", class: "btn secondary small", onclick: () => { moveBox.hidden = true; } }, "Abbrechen"));
          moveBox.hidden = !moveBox.hidden;
        } }, "Löschen")
        : confirmButton("Löschen", "Wirklich löschen?", () => act(() => api(`/budget/categories/${c.id}`, { method: "DELETE" })), "btn secondary small");
      if (!others.length) del.hidden = true;
      return h("div", { class: "cat-row" },
        h("label", { class: "exp-cat-name" }, h("span", { class: "quiet" }, "Kategorie"), name),
        h("label", { class: "exp-cat-limit" }, h("span", { class: "quiet" }, "Limit pro Monat (€)"), limit),
        h("div", { class: "exp-cat-actions" }, h("small", { class: "quiet" }, c.used ? `${c.used} ${c.used === 1 ? "Eintrag" : "Einträge"}` : "unbenutzt"), save, del),
        moveBox);
    });
    const add = h("input", { placeholder: "Neue Kategorie", "aria-label": "Neue Kategorie", maxlength: 60 });
    const addLimit = h("input", { placeholder: "Limit", inputmode: "decimal", "aria-label": "Limit der neuen Kategorie in Euro", class: "qty" });
    const addForm = h("form", { class: "exp-cat-add", onsubmit: (ev) => {
      ev.preventDefault();
      const cents = centsOf(addLimit.value);
      if (!add.value.trim()) return;
      if (cents === null) return fail("Bitte das Limit als Betrag eingeben, z. B. 80 oder 80,00.");
      act(() => api("/budget/categories", { method: "POST", body: { name: add.value.trim(), monthly_limit_cents: cents } }));
    } }, add, addLimit, h("button", { class: "btn small" }, "＋ Hinzufügen"));
    box.replaceChildren(h("h2", {}, "💶 Kategorien der Ausgaben"),
      h("p", { class: "quiet" }, "Limit leer lassen, wenn es für eine Kategorie keins gibt; dann zeigen die Ausgaben nur den Betrag. Umbenennen ändert auch die Namen der Belege."),
      ...rows, addForm, msg);
  };
  try { await draw(); } catch { return h("div"); }
  return box;
}
