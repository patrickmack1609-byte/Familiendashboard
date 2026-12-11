// Haushaltsbudget (nur Eltern; am Küchen-Display nur kurz nach Eltern-PIN).

import { h, api, euro, screenKeyboard, dateDe, confirmButton } from "./ui.js";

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
          h("span", { class: "what" }, x.description || "—", x.created_by ? h("span", { class: "quiet" }, ` · ${x.created_by}`) : null),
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
    thisMonth ? keyboard : null,
    h("p", { class: "quiet" }, "Kategorie antippen für alle Einträge."),
    h("div", { class: "list" }, summary.categories.map(catRow)),
    kitchen ? null : h("p", { class: "quiet" }, "CSV-Import der Kontoumsätze folgt in einer späteren Version."),
  ].filter(Boolean));
}
