// Budgetplanung → Steuererklärung: Kasten „Fürs Steuerprogramm“. Die Liste baut der Server (backend/src/Steuerprogramm.php) in der Reihenfolge
// des Steuerprogramms; hier Kopieren und Abhaken. Die Haken merkt sich das Gerät zusammen mit dem Wert: Ändert er sich, ist der Haken weg.

import { h } from "./ui.js";
import { fullEuro } from "./charts.js";

const storeKey = (year) => `taxfix-${year}`;
function readDone(year) { try { return JSON.parse(localStorage.getItem(storeKey(year))) ?? {}; } catch { return {}; } }

const plural = (n, one, many) => `${n.toLocaleString("de-DE")} ${n === 1 ? one : many}`;
/** Wert zum Lesen. */
export function shown(value, unit) {
  return { euro: () => fullEuro(value), tage: () => plural(value, "Tag", "Tage"), km: () => `${value.toLocaleString("de-DE")} km`,
    fahrten: () => plural(value, "Fahrt", "Fahrten") }[unit]?.() ?? String(value);
}
/** Wert zum Einfügen im Steuerprogramm: Komma, keine Tausenderpunkte, keine Einheit. */
export function plain(value, unit) {
  if (typeof value !== "number") return String(value);
  return (unit === "euro" ? (value / 100).toFixed(2) : String(value)).replace(".", ",");
}
/** Abgehakt nur, solange der Wert derselbe ist; changed = war abgehakt, hat sich danach geändert. */
export function state(done, row) {
  const old = done[row.key];
  return { on: old === plain(row.value, row.unit), changed: old !== undefined && old !== plain(row.value, row.unit) };
}

const de = (iso) => iso.split("-").reverse().join(".");

async function copy(text) {
  try { await navigator.clipboard.writeText(text); return true; } catch { return false; }
}

export function taxfixBox(taxfix, year) {
  if (!taxfix?.sections.length) return null;
  const done = readDone(year);
  const all = taxfix.sections.flatMap((s) => s.rows);
  const updates = [];
  const refresh = () => updates.forEach((f) => f());
  const counter = (rows) => {
    const el = h("span", { class: "amt" });
    updates.push(() => { const n = rows.filter((r) => state(done, r).on).length; el.textContent = n === rows.length ? "✓ fertig" : `${n} von ${rows.length}`; });
    return el;
  };
  const line = (r) => {
    const { on, changed } = state(done, r);
    const text = plain(r.value, r.unit);
    const note = changed ? h("small", { class: "taxfix-changed" }, `Hat sich seit dem Abhaken geändert, vorher: ${done[r.key]}${r.unit === "euro" ? " €" : ""}`) : null;
    const check = h("input", { type: "checkbox", checked: on, "aria-label": `${r.label} im Steuerprogramm eingetragen`, onchange: () => {
      if (check.checked) done[r.key] = text; else delete done[r.key];
      note?.remove();
      row.classList.toggle("done", check.checked);
      try { localStorage.setItem(storeKey(year), JSON.stringify(done)); } catch { /* nur bis zum Neuladen */ }
      refresh();
    } });
    const value = typeof r.value === "number" ? h("button", { type: "button", class: "taxfix-copy", "aria-label": `${r.label}: ${shown(r.value, r.unit)} kopieren`, onclick: async (ev) => {
      const btn = ev.currentTarget;
      const ok = await copy(text);
      btn.lastChild.textContent = ok ? "kopiert ✓" : "nicht kopiert";
      setTimeout(() => { btn.lastChild.textContent = "kopieren"; }, 1500);
    } }, h("strong", { class: "amt" }, shown(r.value, r.unit)), h("small", {}, "kopieren")) : h("strong", { class: "taxfix-text" }, r.value);
    const row = h("div", { class: `item-line taxfix-row ${on ? "done" : ""}` },
      h("label", { class: "taxfix-check" }, check, h("span", {}, r.label)), value,
      r.hint || note ? h("div", { class: "taxfix-hint" }, r.hint ? h("small", { class: "quiet" }, r.hint) : null, note) : null,
      r.lines.length ? h("details", { class: "taxfix-lines" }, h("summary", {}, r.lines.length === 1 ? "Woraus?" : `${r.lines.length} Einträge zeigen`),
        r.lines.map((l) => h("div", { class: "item-main" }, h("span", {}, l.name, h("small", { class: "quiet" }, [l.date ? de(l.date) : null, l.note].filter(Boolean).map((t) => ` · ${t}`).join(""))),
          h("span", { class: "amt" }, shown(l.value, r.unit))))) : null);
    return row;
  };
  const box = h("details", { class: "item-group taxfix-box", open: true },
    h("summary", {}, h("strong", {}, `📋 Fürs Steuerprogramm ${year}`), counter(all)),
    h("p", { class: "quiet" }, "In der Reihenfolge eines üblichen Steuerprogramms. Wert antippen kopiert ihn, danach abhaken. Pauschalen, Höchstbeträge und Eigenanteil rechnet das Steuerprogramm selbst. Die Fragen können dort etwas anders heißen."),
    taxfix.todo.length ? h("details", { class: "taxfix-todo", open: true }, h("summary", {}, `Vorher noch klären (${taxfix.todo.length})`),
      h("ul", {}, taxfix.todo.map((t) => h("li", {}, t)))) : null,
    taxfix.sections.map((s) => h("details", { class: "taxfix-section" },
      h("summary", {}, h("strong", {}, s.who ? `${s.title} · ${s.who}` : s.title), counter(s.rows)),
      s.note ? h("p", { class: "quiet" }, s.note) : null, s.rows.map(line))));
  refresh();
  return box;
}
