// Haushaltsbudget (nur Eltern; am Küchen-Display nur kurz nach Eltern-PIN).

import { h, api, euro, screenKeyboard, dateDe, confirmButton, dateField, isoDate } from "./ui.js";
import { parseReceipt, recognize, takePhoto, compressForArchive } from "./receipt.js";

const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const monthName = (ym) => `${MONTHS[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}`;
const shiftMonth = (ym, n) => { const d = new Date(Number(ym.slice(0, 4)), Number(ym.slice(5, 7)) - 1 + n, 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`; };

export async function budgetView(root, { kitchen = false, onChange, month = null, openCat = null } = {}) {
  const summary = await api(month ? `/budget?month=${month}` : "/budget");
  const again = async (opts = {}) => { root.replaceChildren(); await budgetView(root, { kitchen, onChange, month, openCat, ...opts }); };
  const cat = h("select", { "aria-label": "Kategorie" }, summary.categories.map((c) => h("option", { value: c.id }, c.name)));
  const amount = h("input", { type: kitchen ? "text" : "number", step: "0.01", min: "0", inputmode: kitchen ? "none" : "decimal", placeholder: "Betrag €", "aria-label": "Betrag in Euro", class: "qty" });
  const desc = h("input", { placeholder: "Wofür?", "aria-label": "Beschreibung", inputmode: kitchen ? "none" : null });
  const tax = h("input", { type: "checkbox", "aria-label": "Für die Steuererklärung" });
  let target = amount;
  const add = async (ev) => {
    ev.preventDefault();
    const cents = Math.round(parseFloat(amount.value.replace(",", ".")) * 100);
    if (!cents) return;
    await api("/budget/expenses", { method: "POST", body: { category_id: Number(cat.value), amount_cents: cents, description: desc.value, tax: tax.checked } });
    onChange?.();
    await again({ openCat: Number(cat.value) });
  };
  const form = h("form", { class: "add", onsubmit: add }, cat, amount, desc,
    h("label", { class: "check tax-check" }, tax, "Steuererklärung"), h("button", { class: "btn" }, "Ausgabe erfassen"));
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
  // Am Handy lässt sich jeder Eintrag antippen und nachträglich ändern.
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
          edit.replaceChildren(expenseEditor(x, summary.categories, async (catId) => { onChange?.(); await again({ openCat: catId ?? c.id }); }, () => { edit.hidden = true; }));
          edit.hidden = false;
        } },
        h("span", { class: "date" }, dateDe(new Date(`${x.spent_on}T12:00`))),
        h("span", { class: "what" }, x.description || "—", Number(x.tax) ? h("span", { class: "tag tax" }, "Steuer") : null,
          x.created_by_name ? h("span", { class: "quiet" }, ` · ${x.created_by_name}`) : null),
        h("strong", { class: "amt" }, euro(x.amount_cents))),
      confirmButton("✕", "Löschen?", async () => {
        await api(`/budget/expenses/${x.id}`, { method: "DELETE" });
        onChange?.();
        await again({ openCat: c.id });
      }, "btn secondary small"));
    return h("div", {}, line, receiptLink(x.receipt_image, x.receipt_name), edit);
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
      h("div", { class: "meta" }, `${euro(c.spent_cents)} von ${euro(c.monthly_limit_cents)}`, c.warning ? " · ⚠️ über 80 %" : ""),
      h("div", { class: `bar ${c.warning ? "warn" : ""}` }, h("span", { style: `width:${Math.min(100, c.ratio * 100)}%` })));
    if (c.id === openCat) entries(c, box);
    return h("div", { class: "row cat-row" }, h("div", { class: "main" }, head, box));
  };
  const note = pendingNote ? h("p", { class: "error" }, pendingNote) : null;
  pendingNote = "";
  root.append(...[
    note,
    h("div", { class: "month-nav" },
      h("button", { type: "button", class: "btn secondary small", "aria-label": "Monat zurück", onclick: () => again({ month: shiftMonth(summary.month, -1), openCat: null }) }, "‹"),
      h("p", {}, h("strong", {}, euro(summary.total_spent_cents)), ` von ${euro(summary.total_limit_cents)} im ${monthName(summary.month)}`),
      h("button", { type: "button", class: "btn secondary small", "aria-label": "Monat vor", onclick: () => again({ month: shiftMonth(summary.month, 1), openCat: null }) }, "›")),
    thisMonth ? form : h("p", { class: "quiet" }, "Neue Ausgaben werden im aktuellen Monat erfasst."),
    kitchen ? null : receiptBox(summary.categories, async (saved) => {
      onChange?.();
      await again({ month: saved.spent_on.slice(0, 7) === summary.month ? month : saved.spent_on.slice(0, 7), openCat: saved.category_id });
    }),
    thisMonth ? keyboard : null,
    h("p", { class: "quiet" }, kitchen ? "Kategorie antippen für alle Einträge." : "Kategorie antippen für alle Einträge, Eintrag antippen zum Ändern."),
    h("div", { class: "list" }, summary.categories.map(catRow)),
    kitchen ? null : archiveBox(),
    kitchen ? null : h("p", { class: "quiet" }, "CSV-Import der Kontoumsätze folgt in einer späteren Version."),
  ].filter(Boolean));
}

/**
 * „Kassenzettel fotografieren“: Foto → Texterkennung auf dem Handy → vorbefülltes Formular.
 * Gespeichert wird erst nach „Speichern“; unsichere Felder sind markiert.
 */
function receiptBox(categories, onSaved) {
  const box = h("div", { class: "receipt" });
  const file = h("input", { type: "file", accept: "image/*", hidden: true, "aria-label": "Foto vom Kassenzettel" });
  const camMsg = h("p", { class: "quiet", hidden: true });
  const camera = async () => {
    camMsg.hidden = true;
    try {
      const photo = await takePhoto();
      if (photo) await handle(photo);
    } catch (err) {
      // Keine Kamera oder nicht erlaubt: dann über die Fotoauswahl des Handys
      camMsg.textContent = err?.name === "NotAllowedError"
        ? "Die Kamera ist für diese Seite nicht erlaubt (Einstellungen des Browsers). Du kannst ein Foto hochladen."
        : "Die Kamera ließ sich nicht öffnen. Du kannst ein Foto hochladen.";
      camMsg.hidden = false;
    }
  };
  const start = h("div", { class: "receipt-start" },
    h("button", { type: "button", class: "btn", onclick: camera }, "📷 Kassenzettel fotografieren"),
    h("button", { type: "button", class: "btn secondary", onclick: () => file.click() }, "🖼️ Foto hochladen"));
  const reset = () => { file.value = ""; box.replaceChildren(start, camMsg, file); };
  file.addEventListener("change", () => { const photo = file.files?.[0]; if (photo) handle(photo); });
  const handle = async (photo) => {
    const bar = h("progress", { max: 1, value: 0 });
    const status = h("span", { class: "quiet" }, "Texterkennung wird geladen …");
    const thumb = h("img", { class: "receipt-thumb", alt: "Kassenzettel", src: URL.createObjectURL(photo) });
    box.replaceChildren(h("div", { class: "receipt-progress" }, thumb, h("div", {}, status, bar)));
    let text = "";
    try {
      text = await recognize(photo, (p, label) => { bar.value = p; status.textContent = `${label} ${Math.round(p * 100)} %`; });
    } catch (err) {
      status.textContent = `Das hat nicht geklappt (${err.message}). Bitte von Hand eintragen.`;
    }
    box.replaceChildren(review(parseReceipt(text, categories), text, thumb, photo));
  };

  const review = (guess, text, thumb, photo) => {
    const check = (sure) => (sure ? "" : "unsure");
    const cat = h("select", { "aria-label": "Kategorie", class: check(guess.sure.category) },
      h("option", { value: "" }, "Kategorie wählen …"),
      categories.map((c) => h("option", { value: c.id, selected: c.id === guess.category_id }, c.name)));
    const amount = h("input", { inputmode: "decimal", "aria-label": "Betrag in Euro", class: `qty ${check(guess.sure.amount)}`, placeholder: "Betrag €",
      value: guess.amount_cents != null ? (guess.amount_cents / 100).toFixed(2).replace(".", ",") : "" });
    const desc = h("input", { "aria-label": "Wofür?", placeholder: "Wofür? (Geschäft)", value: guess.store || "" });
    const date = dateField(guess.spent_on || isoDate(new Date()), "Kaufdatum");
    const tax = h("input", { type: "checkbox" });
    if (!guess.sure.date) date.classList.add("unsure");
    const msg = h("p", { class: "error", hidden: true });
    const save = async (ev) => {
      ev.preventDefault();
      const cents = Math.round(parseFloat(amount.value.replace(/\s/g, "").replace(",", ".")) * 100);
      if (!cents || cents < 0) { msg.textContent = "Bitte den Betrag prüfen."; msg.hidden = false; return; }
      if (!cat.value) { msg.textContent = "Bitte eine Kategorie wählen."; msg.hidden = false; return; }
      if (!date.iso()) { msg.textContent = "Bitte das Datum als TT.MM.JJJJ eingeben."; msg.hidden = false; return; }
      try {
        const saved = await api("/budget/expenses", { method: "POST", body: {
          category_id: Number(cat.value), amount_cents: cents, description: desc.value.trim() || "Kassenzettel", spent_on: date.iso(), tax: tax.checked } });
        // Foto ins Belege-Familiendashboard (10 Jahre). Klappt das nicht, bleibt die Ausgabe trotzdem gespeichert.
        msg.hidden = true;
        try {
          const jpeg = await compressForArchive(photo);
          const res = await fetch(`/api/budget/expenses/${saved.id}/receipt`, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "image/jpeg" }, body: jpeg });
          if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || `Fehler ${res.status}`);
        } catch (err) {
          alertLater(`Ausgabe gespeichert, aber das Foto nicht (${err.message}).`);
        }
        reset();
        await onSaved({ ...saved, spent_on: date.iso(), category_id: Number(cat.value) });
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
      h("label", { class: "field" }, h("span", {}, "Datum"), date),
      h("label", { class: "field" }, h("span", {}, "Kategorie"), cat),
      h("label", { class: "field" }, h("span", {}, "Wofür"), desc),
      h("label", { class: "check tax-check" }, tax, "Für die Steuererklärung (Beleg kommt in den Ordner Steuererklärung)"),
      h("p", { class: "quiet" }, "🧾 Das Foto wird im Belege-Familiendashboard 10 Jahre aufbewahrt."),
      msg,
      h("div", { class: "actions left" },
        h("button", { class: "btn" }, "Speichern"),
        h("button", { type: "button", class: "btn secondary", onclick: reset }, "Verwerfen")),
      text ? h("details", { class: "receipt-text" }, h("summary", { class: "quiet" }, "Erkannter Text"), h("pre", {}, text)) : null);
  };

  reset();
  return box;
}

/** Hinweis oben im Budget, der nach dem Neuzeichnen stehen bleibt. */
let pendingNote = "";
function alertLater(text) { pendingNote = text; }

/** Eine Ausgabe nachträglich ändern. */
function expenseEditor(x, categories, onSaved, onCancel) {
  const cat = h("select", { "aria-label": "Kategorie" }, categories.map((c) => h("option", { value: c.id, selected: c.id === Number(x.category_id) }, c.name)));
  const amount = h("input", { inputmode: "decimal", "aria-label": "Betrag in Euro", class: "qty", value: (x.amount_cents / 100).toFixed(2).replace(".", ",") });
  const desc = h("input", { "aria-label": "Wofür?", placeholder: "Wofür?", value: x.description || "" });
  const date = dateField(x.spent_on, "Datum");
  const tax = h("input", { type: "checkbox", checked: !!Number(x.tax) });
  const msg = h("p", { class: "error", hidden: true });
  const save = async (ev) => {
    ev.preventDefault();
    const cents = Math.round(parseFloat(amount.value.replace(/\s/g, "").replace(",", ".")) * 100);
    if (!cents) { msg.textContent = "Bitte den Betrag prüfen."; msg.hidden = false; return; }
    if (!date.iso()) { msg.textContent = "Bitte das Datum als TT.MM.JJJJ eingeben."; msg.hidden = false; return; }
    try {
      await api(`/budget/expenses/${x.id}`, { method: "PATCH", body: { category_id: Number(cat.value), amount_cents: cents, description: desc.value.trim(), spent_on: date.iso(), tax: tax.checked } });
      await onSaved(Number(cat.value));
    } catch (err) { msg.textContent = err.message; msg.hidden = false; }
  };
  return h("form", { class: "receipt-review expense-edit", onsubmit: save },
    h("label", { class: "field" }, h("span", {}, "Betrag"), amount, h("span", { class: "quiet" }, "€")),
    h("label", { class: "field" }, h("span", {}, "Datum"), date),
    h("label", { class: "field" }, h("span", {}, "Kategorie"), cat),
    h("label", { class: "field" }, h("span", {}, "Wofür"), desc),
    h("label", { class: "check tax-check" }, tax, x.receipt_id ? "Für die Steuererklärung (Beleg wird umsortiert)" : "Für die Steuererklärung"),
    x.receipt_id ? receiptLink(x.receipt_image, x.receipt_name) : h("p", { class: "quiet" }, "Kein Beleg zu dieser Ausgabe."),
    msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

/** Markierung „Beleg vorhanden“ mit Link (Dateiname wie im Archiv); ohne Beleg nichts. */
function receiptLink(src, name) {
  if (!src) return null;
  return h("a", { class: "receipt-link", href: src, target: "_blank", rel: "noopener", title: "Beleg ansehen",
    onclick: (e) => { e.preventDefault(); showReceipt(src, name); } },
    h("span", { class: "tag receipt" }, "🧾 Beleg"), h("span", { class: "receipt-name" }, name || "ansehen"));
}

/** Beleg groß ansehen. */
function showReceipt(src, name = "") {
  const close = () => view.remove();
  const view = h("div", { class: "receipt-view", onclick: (e) => { if (e.target === view) close(); } },
    h("div", {}, name ? h("p", { class: "receipt-view-name" }, name) : null, h("img", { src, alt: "Kassenzettel" }),
      h("div", { class: "actions" }, h("button", { class: "btn", onclick: close }, "Schließen"))));
  document.body.append(view);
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
      h("p", { class: "quiet" }, `Fotos der Kassenzettel, ${data.keep_years} Jahre aufbewahrt (bis Ende des Kaufjahres + ${data.keep_years}), danach automatisch gelöscht. Nur für Eltern.`),
      h("div", { class: "chips" }, folderBtn("📁 Alle Belege", false), folderBtn("📁 Steuererklärung", true)),
      h("div", { class: "month-nav" },
        h("select", { "aria-label": "Jahr", onchange: (e) => load(e.target.value) }, years.map((y) => h("option", { value: y, selected: String(y) === current }, y))),
        h("span", { class: "quiet" }, `${shown.length} ${shown.length === 1 ? "Beleg" : "Belege"} · ${euro(sum)}`)),
      h("p", { class: "folder-path" }, `Belege-Familiendashboard / ${taxOnly ? "Steuererklärung / " : ""}${current}`),
      shown.length
        ? h("div", { class: "list" }, shown.map((r) => h("div", { class: "row archive-row" },
            h("img", { src: r.image, alt: `Beleg ${r.store}`, loading: "lazy", onclick: () => showReceipt(r.image, r.name) }),
            h("div", { class: "main" },
              h("strong", {}, r.store || "Kassenzettel", " · ", euro(r.amount_cents)), r.tax ? h("span", { class: "tag tax" }, "Steuer") : null,
              h("div", { class: "meta" }, `${dateDe(new Date(`${r.spent_on}T12:00`))} · ${r.category} · ${r.created_by}`),
              receiptLink(r.image, r.name),
              h("div", { class: "meta" }, `aufbewahrt bis ${dateDe(new Date(`${r.delete_after}T12:00`))}`, r.expense_id ? "" : " · Ausgabe gelöscht")),
            confirmButton("Löschen", "Beleg wirklich löschen?", async () => { await api(`/receipts/${r.id}`, { method: "DELETE" }); await load(current); }, "btn secondary small"))))
        : h("p", { class: "quiet" }, taxOnly ? "Keine Belege für die Steuererklärung in diesem Jahr. Haken „Steuererklärung“ bei der Ausgabe setzen." : "Noch keine Belege. Mit „📷 Kassenzettel fotografieren“ landen sie hier."));
  };
  const box = h("details", { class: "archive", ontoggle: () => { if (box.open && !body.childElementCount) load(); } },
    h("summary", {}, "🧾 Belege-Familiendashboard"), body);
  return box;
}
