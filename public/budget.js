// Haushaltsbudget (nur Eltern; am Küchen-Display nur kurz nach Eltern-PIN).

import { h, api, euro, screenKeyboard } from "./ui.js";

export async function budgetView(root, { kitchen = false, onChange } = {}) {
  const summary = await api("/budget");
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
    root.replaceChildren();
    await budgetView(root, { kitchen, onChange });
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
  root.append(...[
    h("p", {}, h("strong", {}, euro(summary.total_spent_cents)), ` von ${euro(summary.total_limit_cents)} im ${new Date(`${summary.month}-01T12:00`).toLocaleDateString("de-DE", { month: "long", year: "numeric" })}`),
    form,
    keyboard,
    h("div", { class: "list" }, summary.categories.map((c) =>
      h("div", { class: "row" }, h("div", { class: "main" },
        h("strong", {}, c.name),
        h("div", { class: "meta" }, `${euro(c.spent_cents)} von ${euro(c.monthly_limit_cents)}`, c.warning ? " · ⚠️ über 80 %" : ""),
        h("div", { class: `bar ${c.warning ? "warn" : ""}` }, h("span", { style: `width:${Math.min(100, c.ratio * 100)}%` })))))),
    kitchen ? null : h("p", { class: "quiet" }, "CSV-Import der Kontoumsätze folgt in einer späteren Version."),
  ].filter(Boolean));
}
