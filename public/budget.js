// Haushaltsbudget (nur Eltern; am Küchen-Display nur kurz nach Eltern-PIN).

import { h, api, euro, screenKeyboard, dateDe, confirmButton, dateField, isoDate } from "./ui.js";
import { parseReceipt, recognize } from "./receipt.js";

const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const monthName = (ym) => `${MONTHS[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}`;
const shiftMonth = (ym, n) => { const d = new Date(Number(ym.slice(0, 4)), Number(ym.slice(5, 7)) - 1 + n, 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`; };

export async function budgetView(root, { kitchen = false, onChange, month = null, openCat = null } = {}) {
  const summary = await api(month ? `/budget?month=${month}` : "/budget");
  const again = async (opts = {}) => { root.replaceChildren(); await budgetView(root, { kitchen, onChange, month, openCat, ...opts }); };
  const cat = h("select", { "aria-label": "Kategorie" }, summary.categories.map((c) => h("option", { value: c.id }, c.name)));
  const amount = h("input", { type: kitchen ? "text" : "number", step: "0.01", min: "0", inputmode: kitchen ? "none" : "decimal", placeholder: "Betrag €", "aria-label": "Betrag in Euro", class: "qty" });
  const desc = h("input", { placeholder: "Wofür?", "aria-label": "Beschreibung", inputmode: kitchen ? "none" : null });
  let target = amount;
  const add = async (ev) => {
    ev.preventDefault();
    const cents = Math.round(parseFloat(amount.value.replace(",", ".")) * 100);
    if (!cents) return;
    await api("/budget/expenses", { method: "POST", body: { category_id: Number(cat.value), amount_cents: cents, description: desc.value } });
    onChange?.();
    await again({ openCat: Number(cat.value) });
  };
  const form = h("form", { class: "add", onsubmit: add }, cat, amount, desc, h("button", { class: "btn" }, "Ausgabe erfassen"));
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
  // Alle Einträge einer Kategorie im gewählten Monat (Antippen klappt auf/zu)
  const entries = async (c, box) => {
    const list = await api(`/budget/expenses?month=${summary.month}&category_id=${c.id}`);
    box.replaceChildren(list.length
      ? h("div", { class: "expense-list" }, list.map((x) => h("div", { class: "expense" },
          h("span", { class: "date" }, dateDe(new Date(`${x.spent_on}T12:00`))),
          h("span", { class: "what" }, x.description || "—", x.created_by_name ? h("span", { class: "quiet" }, ` · ${x.created_by_name}`) : null),
          h("strong", { class: "amt" }, euro(x.amount_cents)),
          confirmButton("✕", "Löschen?", async () => {
            await api(`/budget/expenses/${x.id}`, { method: "DELETE" });
            onChange?.();
            await again({ openCat: c.id });
          }, "btn secondary small"))))
      : h("p", { class: "quiet" }, "Keine Einträge in diesem Monat."));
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
  root.append(...[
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
    h("p", { class: "quiet" }, "Kategorie antippen für alle Einträge."),
    h("div", { class: "list" }, summary.categories.map(catRow)),
    kitchen ? null : h("p", { class: "quiet" }, "CSV-Import der Kontoumsätze folgt in einer späteren Version."),
  ].filter(Boolean));
}

/**
 * „Kassenzettel fotografieren“: Foto → Texterkennung auf dem Handy → vorbefülltes Formular.
 * Gespeichert wird erst nach „Speichern“; unsichere Felder sind markiert.
 */
function receiptBox(categories, onSaved) {
  const box = h("div", { class: "receipt" });
  const file = h("input", { type: "file", accept: "image/*", capture: "environment", hidden: true, "aria-label": "Foto vom Kassenzettel" });
  const start = h("button", { type: "button", class: "btn secondary", onclick: () => file.click() }, "📷 Kassenzettel fotografieren");
  const reset = () => { file.value = ""; box.replaceChildren(start, file); };
  file.addEventListener("change", async () => {
    const photo = file.files?.[0];
    if (!photo) return;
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
    box.replaceChildren(review(parseReceipt(text, categories), text, thumb));
  });

  const review = (guess, text, thumb) => {
    const check = (sure) => (sure ? "" : "unsure");
    const cat = h("select", { "aria-label": "Kategorie", class: check(guess.sure.category) },
      h("option", { value: "" }, "Kategorie wählen …"),
      categories.map((c) => h("option", { value: c.id, selected: c.id === guess.category_id }, c.name)));
    const amount = h("input", { inputmode: "decimal", "aria-label": "Betrag in Euro", class: `qty ${check(guess.sure.amount)}`, placeholder: "Betrag €",
      value: guess.amount_cents != null ? (guess.amount_cents / 100).toFixed(2).replace(".", ",") : "" });
    const desc = h("input", { "aria-label": "Wofür?", placeholder: "Wofür? (Geschäft)", value: guess.store || "" });
    const date = dateField(guess.spent_on || isoDate(new Date()), "Kaufdatum");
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
          category_id: Number(cat.value), amount_cents: cents, description: desc.value.trim() || "Kassenzettel", spent_on: date.iso() } });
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
      msg,
      h("div", { class: "actions left" },
        h("button", { class: "btn" }, "Speichern"),
        h("button", { type: "button", class: "btn secondary", onclick: reset }, "Verwerfen")),
      text ? h("details", { class: "receipt-text" }, h("summary", { class: "quiet" }, "Erkannter Text"), h("pre", {}, text)) : null);
  };

  reset();
  return box;
}
