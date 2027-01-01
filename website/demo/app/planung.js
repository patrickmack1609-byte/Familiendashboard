// Budgetplanung (nur Eltern, nur in der Eltern-App): feste Posten mit Aufschlüsselung auf die Personen,
// Gehalt je Monat (Brutto/Netto, sonst aus der Gehaltssimulation), Lebensmittel und Konsum aus den
// Ausgaben, Schulden (Kredite, Kreditkarten, Dispo) mit tagesaktuellem Restwert und viele Auswertungen.

import { h, api, load, preload, swap, euro, dateDe, confirmButton, dateField, dateIcon, monthField, kitchenViews, homeOnly } from "./ui.js";
import { columns, stackedColumns, lines, bars, spark, timeline, fullEuro } from "./charts.js";
import { simulate, projectYear, specialRule, taxYear, ALLOWANCE } from "./steuer.js";
import { taxfixBox } from "./taxfix.js";
import { healthView } from "./gesundheit.js";
import { receiptBox, showReceipt } from "./budget.js";
import { isPdf, readPdf, recognize } from "./receipt.js";
import { payslipBox, autoPayslips, readMissingTax } from "./verdienst.js";

const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const MON = ["Jan", "Feb", "Mär", "Apr", "Mai", "Jun", "Jul", "Aug", "Sep", "Okt", "Nov", "Dez"];
const SPLITS = { alle: "gleich auf alle", erwachsene: "nur Erwachsene", auswahl: "gleich auf Auswahl", person: "je Person", ausgaben: "alle erfassten Ausgaben" };
const INTERVALS = { monat: "monatlich", quartal: "vierteljährlich", halbjahr: "halbjährlich", jahr: "jährlich", jahr3: "alle 3 Jahre" };
const LOAN_KINDS = { kredit: "Kredit", karte: "Kreditkarte", dispo: "Dispo" };
const DIV = { monat: 1, quartal: 3, halbjahr: 6, jahr: 12, jahr3: 36 };
const TABS = { monat: "Monat", jahr: "Jahr", analysen: "Analysen", posten: "Fixkosten", gehalt: "Einnahmen", kredite: "Schulden", gesundheit: "Gesundheit", steuer: "Steuererklärung" };
// Steuerarten (Planning::TAX_KINDS), Farben wie in den übrigen Grafiken
const TAX_KINDS = { werbung: "Werbungskosten", sonder: "Sonderausgaben", belastung: "Außergewöhnliche Belastungen", haushalt: "Haushaltsnahe Leistungen" };
const TAX_CLS = { werbung: "s1", sonder: "s2", belastung: "s3", haushalt: "s4" };

const SPREAD_KEY = "planung-umgelegt";
const KIDS_KEY = "planung-kinder-auf-eltern";
const TAX_KIDS_KEY = "planung-steuer-kinder-einzeln";
const ui = { tab: "monat", year: null, month: null, mailChecked: false, notice: "", spread: readFlag(SPREAD_KEY), kidsToParents: readFlag(KIDS_KEY), taxKidsApart: readFlag(TAX_KIDS_KEY), personPeriod: null, trendYear: null };
function readFlag(key) { try { return localStorage.getItem(key) === "1"; } catch { return false; } }
const ymOf = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
const monthLabel = (ym) => `${MONTHS[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}`;
const shortMonth = (ym) => `${MON[Number(ym.slice(5, 7)) - 1]} ${ym.slice(2, 4)}`;
const de = (iso) => (iso ? dateDe(new Date(`${iso}T12:00`)) : "—");
const mmYYYY = (iso) => (iso ? `${iso.slice(5, 7)}/${iso.slice(0, 4)}` : "—");
const monthsApart = (a, b) => (Number(b.slice(0, 4)) - Number(a.slice(0, 4))) * 12 + Number(b.slice(5, 7)) - Number(a.slice(5, 7));
const pct = (x) => `${(x * 100).toLocaleString("de-DE", { maximumFractionDigits: 1 })} %`;
const euroIn = (cents) => (cents == null ? "" : (cents / 100).toFixed(2).replace(".", ","));
/** „1.234,56“, „1234.56“ oder „1234“ → Cent; leer → null. */
export function parseEuro(text) {
  let t = String(text ?? "").replace(/\s|€/g, "");
  if (!t) return null;
  if (t.includes(",")) t = t.replace(/\./g, "").replace(",", ".");
  const v = Number(t);
  return Number.isFinite(v) ? Math.round(v * 100) : NaN;
}
const num = (text) => { const v = Number(String(text).replace(",", ".")); return Number.isFinite(v) ? v : null; };

// Auch am Küchen-Display: erst nach der Eltern-PIN, sperrt wie die Ausgaben nach 2 Minuten wieder (kitchen.js)
kitchenViews.planung = { icon: "📊", label: "Budgetplanung", preload: () => preload(planningPath(ui.year ?? new Date().getFullYear())), view: (root) => {
  // 7-Zoll-Display: eigene, kompakte Gestaltung (styles.css .plan-k)
  const box = h("div", { class: "plan-k" });
  root.append(box);
  return planningView(box);
} };

export async function planningView(root) {
  const today = new Date();
  ui.year ??= today.getFullYear();
  ui.month ??= ymOf(today);
  if (ui.month.slice(0, 4) !== String(ui.year)) ui.month = `${ui.year}-${ui.month.slice(5, 7)}`;
  const path = planningPath(ui.year);
  const turn = ++turns;
  const data = await load(path);
  if (turn !== turns) return;   // inzwischen weitergeblättert: die neuere Ansicht gewinnt
  drawPlanning(root, path, data);
}

const planningPath = (year) => `/planning?year=${year}${ui.spread ? "&spread=1" : ""}`;
let turns = 0;   // zählt die Aufrufe, damit eine langsame ältere Antwort die neuere Ansicht nicht überschreibt

function drawPlanning(root, path, data) {
  // Nach dem Speichern: neu vom Server
  const redraw = () => swap(root, () => planningView(root));
  // Blättern und Reiter wechseln: Die Antwort enthält das ganze Jahr, also sofort zeichnen. Ist sie älter als eine
  // Minute (load), im Hintergrund nachfragen und nur bei Änderungen neu zeichnen, aber niemandem ins Tippen.
  const go = async () => {
    if (ui.month.slice(0, 4) !== String(ui.year)) ui.month = `${ui.year}-${ui.month.slice(5, 7)}`;
    if (planningPath(ui.year) !== path) return redraw();
    drawPlanning(root, path, data);
    const turn = ++turns;
    try {
      const fresh = await load(path);
      if (fresh === data || turn !== turns || !root.isConnected) return;
      const typing = root.contains(document.activeElement) && document.activeElement.matches("input, select, textarea");
      if (!typing && JSON.stringify(fresh) !== JSON.stringify(data)) drawPlanning(root, path, fresh);
    } catch (err) {
      if (err.code) window.dispatchEvent(new Event("fd-locked"));   // sonst (kein Netz): der gezeigte Stand bleibt
    }
  };
  const ctx = { data, redraw, go, names: Object.fromEntries(data.profiles.map((p) => [p.id, p.name])) };
  const nav = h("div", { class: "chips plan-tabs", role: "tablist" }, Object.entries(TABS).map(([k, label]) =>
    h("button", { type: "button", class: `chip ${ui.tab === k ? "on" : ""}`, role: "tab", "aria-selected": String(ui.tab === k),
      onclick: () => { ui.tab = k; go(); } }, label)));
  const yearNav = h("div", { class: "month-nav" },
    h("button", { type: "button", class: "btn secondary small", "aria-label": "Jahr zurück", onclick: () => { ui.year--; go(); } }, "‹"),
    h("strong", {}, String(ui.year)),
    h("button", { type: "button", class: "btn secondary small", "aria-label": "Jahr vor", onclick: () => { ui.year++; go(); } }, "›"),
    spreadSwitch(go));
  const body = h("div", { class: "plan" });
  const notice = ui.notice ? h("p", { class: "notice", role: "status" }, ui.notice) : null;
  ui.notice = "";
  root.replaceChildren(yearNav, nav, notice ?? "", body);
  const views = { monat: monthView, jahr: yearView, analysen: analysisView, posten: itemsView, gehalt: salaryView, kredite: loansView, gesundheit: healthTab, steuer: taxView };
  views[ui.tab](body, ctx);
  // Dezember/Januar: das Nachbarjahr schon holen, damit auch der Jahreswechsel sofort da ist
  if (ui.tab === "monat" && ui.month.endsWith("-12")) preload(planningPath(ui.year + 1));
  if (ui.tab === "monat" && ui.month.endsWith("-01")) preload(planningPath(ui.year - 1));
  // Verdienstnachweise per Mail: einmal beim Öffnen abrufen und sicher Erkanntes eintragen (im Hintergrund)
  if (!ui.mailChecked) {
    ui.mailChecked = true;
    autoPayslips(data, ui.year).then((n) => {
      if (n && root.isConnected) {
        ui.notice = `✓ ${n} Nachweis${n > 1 ? "e" : ""} per Mail eingetragen.`;
        redraw();
      }
    }).catch(() => {});
  }
}

// ---------- Bausteine ----------

function tile(label, value, sub = null, cls = "") {
  return h("div", { class: `stat ${cls}` }, h("span", { class: "quiet" }, label), h("strong", {}, value), sub ? h("small", { class: "quiet" }, sub) : null);
}

/** Saldo mit Zeichen und Wort, nicht nur Farbe. */
function saldoTile(label, cents, sub) {
  return tile(label, `${cents >= 0 ? "▲ +" : "▼ −"}${fullEuro(Math.abs(cents))}`, sub ?? (cents >= 0 ? "Überschuss" : "Fehlbetrag"), cents >= 0 ? "good" : "bad");
}

function field(label, input, hint = null) {
  // Zusammengesetzte Felder (Datum mit ‹ ›, Monat + Jahr) nicht in <label>: ein Tipp auf den Text würde sonst ‹ auslösen
  const tag = ["INPUT", "SELECT", "TEXTAREA"].includes(input.tagName) ? "label" : "div";
  return h(tag, { class: "field" }, h("span", {}, label), input, hint ? h("small", { class: "quiet" }, hint) : null);
}

/** Datum TT.MM.JJJJ und Monat als Auswahl (statt type=date/month, die je nach Gerätesprache anders aussehen). .value wie bei einem Eingabefeld. */
function dateIn(iso, label) {
  const f = dateField(iso ?? "", label, { clearable: true });
  Object.defineProperty(f, "value", { get: f.iso });
  return f;
}
function monthIn(ym, label) {
  const f = monthField(ym ?? "", label, { empty: true });
  const read = f.value;
  Object.defineProperty(f, "value", { get: read });
  return f;
}

const euroInput = (cents, label) => h("input", { inputmode: "decimal", class: "qty", "aria-label": label, placeholder: "0,00", value: euroIn(cents) });

/**
 * Einstellungen: Kostenarten der Fixkosten umbenennen, ergänzen, löschen. Beim Löschen einer benutzten Kostenart
 * wird gefragt, wohin ihre Fixkosten wechseln.
 */
export async function categorySettings() {
  const box = h("div", { class: "settings-box plan-cats" });
  const msg = errorBox();
  const draw = async () => {
    const { categories } = await api("/planning/categories");
    msg.hidden = true;
    const act = async (fn) => { try { await fn(); await draw(); } catch (err) { fail(msg, err.message); } };
    const rows = categories.map((c) => {
      const name = h("input", { value: c.name, "aria-label": `Kostenart ${c.name}`, maxlength: 60 });
      const save = h("button", { type: "button", class: "btn secondary small", hidden: true,
        onclick: () => act(() => api(`/planning/categories/${c.id}`, { method: "PATCH", body: { name: name.value } })) }, "Speichern");
      name.addEventListener("input", () => { save.hidden = name.value.trim() === c.name; });
      name.addEventListener("keydown", (ev) => { if (ev.key === "Enter" && !save.hidden) save.click(); });
      const others = categories.filter((o) => o.id !== c.id);
      const moveBox = h("div", { class: "cat-move", hidden: true });
      const del = c.used
        ? h("button", { type: "button", class: "btn secondary small", onclick: () => {
          const to = h("select", { "aria-label": "Fixkosten verschieben nach" }, others.map((o) => h("option", { value: o.name }, o.name)));
          moveBox.replaceChildren(h("span", {}, `${c.used} Fixkosten wechseln zu`), to,
            h("button", { type: "button", class: "btn small danger",
              onclick: () => act(() => api(`/planning/categories/${c.id}?move_to=${encodeURIComponent(to.value)}`, { method: "DELETE" })) }, "Löschen"),
            h("button", { type: "button", class: "btn secondary small", onclick: () => { moveBox.hidden = true; } }, "Abbrechen"));
          moveBox.hidden = !moveBox.hidden;
        } }, "Löschen")
        : confirmButton("Löschen", "Wirklich löschen?", () => act(() => api(`/planning/categories/${c.id}`, { method: "DELETE" })), "btn secondary small");
      if (!others.length) del.hidden = true;
      return h("div", { class: "cat-row" },
        h("div", { class: "cat-line" }, name, h("small", { class: "quiet" }, c.used ? `${c.used} Fixkosten` : "unbenutzt"), save, del),
        moveBox);
    });
    const add = h("input", { placeholder: "Neue Kostenart, z. B. Haustiere", "aria-label": "Neue Kostenart", maxlength: 60 });
    const addForm = h("form", { class: "cat-line", onsubmit: (ev) => {
      ev.preventDefault();
      if (add.value.trim()) act(() => api("/planning/categories", { method: "POST", body: { name: add.value } }));
    } }, add, h("button", { class: "btn small" }, "＋ Hinzufügen"));
    box.replaceChildren(h("h2", {}, "🏷️ Kostenarten der Fixkosten"),
      h("p", { class: "quiet" }, "Umbenennen ändert auch alle Fixkosten dieser Art. Sparquote und Kreditraten rechnen mit den Kostenarten „Sparen“ und „Schuldentilgung“."),
      ...rows, addForm, msg);
  };
  try { await draw(); } catch { return h("div"); }
  return box;
}

/** „15.01., 15.04., 15.07., 15.10.“: alle Abbuchungen im Jahr ab Tag d im Monat m, Rhythmus n Monate. */
function dueDates(n, d, m) {
  const out = [];
  for (let k = 0; k < 12 / n; k++) out.push(((m - 1 + k * n) % 12) + 1);
  return out.sort((a, b) => a - b).map((x) => `${String(d).padStart(2, "0")}.${String(x).padStart(2, "0")}.`).join(", ");
}

/**
 * Schalter „monatlich umgelegt“: aus = vierteljährliche/halbjährliche/jährliche Fixkosten mit Abbuchungsdatum zählen voll
 * im Monat der Abbuchung; an = alles gleichmäßig auf die Monate verteilt. Gilt je Gerät.
 */
function spreadSwitch(redraw) {
  const knob = h("span", { class: "knob", "aria-hidden": "true" });
  return h("button", { type: "button", class: "theme-switch plan-spread", role: "switch", "aria-checked": String(ui.spread),
    title: "Vierteljährliche, halbjährliche und jährliche Fixkosten gleichmäßig auf die Monate verteilen",
    onclick: () => {
      ui.spread = !ui.spread;
      try { localStorage.setItem(SPREAD_KEY, ui.spread ? "1" : "0"); } catch { /* nur bis zum Neuladen */ }
      redraw();
    } }, h("span", {}, "Monatlich umgelegt"), h("span", { class: "track" }, knob));
}

function errorBox() { return h("p", { class: "error", hidden: true }); }
function fail(msg, text) { msg.textContent = text; msg.hidden = false; }

// ---------- Monat ----------

function monthView(root, { data, go, names }) {
  const m = data.months.find((x) => x.month === ui.month) ?? data.months[0];
  const shift = (n) => {
    const [y, mo] = ui.month.split("-").map(Number);
    const d = new Date(y, mo - 1 + n, 1);
    ui.month = ymOf(d);
    ui.year = d.getFullYear();
    go();
  };
  const persons = data.profiles;
  const income = m.income_cents || 1;
  const cat = (name) => m.categories[name] ?? 0;
  const debtToday = data.loans.reduce((s, l) => s + l.today_with_interest_cents, 0);
  root.append(
    h("div", { class: "month-nav" },
      h("button", { type: "button", class: "btn secondary small", "aria-label": "Monat zurück", onclick: () => shift(-1) }, "‹"),
      h("strong", {}, monthLabel(m.month)),
      h("button", { type: "button", class: "btn secondary small", "aria-label": "Monat vor", onclick: () => shift(1) }, "›")),
    h("div", { class: "stats" },
      tile("Einnahmen", fullEuro(m.income_cents), "netto"),
      tile("Ausgaben", fullEuro(m.expense_cents)),
      saldoTile("Saldo", m.saldo_cents),
      tile("Sparquote", pct(cat("Sparen") / income), `${fullEuro(cat("Sparen"))} Sparen`),
      tile("Kreditraten", pct(cat("Schuldentilgung") / income), "vom Netto"),
      tile("Restschuld heute", fullEuro(debtToday), `${data.loans.length} Schulden`)),
    personTable(m, persons),
    expenseBox(m.expenses ?? {}, data, 1, `Erfasste Ausgaben im ${monthLabel(m.month)}`),
    bars({ title: "Kostenarten im Monat", rows: Object.entries(m.categories).filter(([, v]) => v).map(([k, v]) => ({ label: k, value: v, extra: pct(v / (m.expense_cents || 1)) })) }),
    h("h2", {}, "Posten"),
    itemTable(m, data, names));
}

/** Das ganze Kalenderjahr: alle zwölf Monate zusammengezählt, sonst wie die Monatsansicht. */
function yearView(root, { data, names }) {
  const ms = data.months;
  const y = { income_cents: 0, expense_cents: 0, saldo_cents: 0, persons: {}, categories: {}, items: {}, salaries: {}, expenses: {}, extras: [] };
  for (const m of ms) {
    y.income_cents += m.income_cents; y.expense_cents += m.expense_cents; y.saldo_cents += m.saldo_cents;
    for (const [pid, p] of Object.entries(m.persons)) {
      y.persons[pid] ??= { income_cents: 0, expense_cents: 0 };
      y.persons[pid].income_cents += p.income_cents; y.persons[pid].expense_cents += p.expense_cents;
    }
    for (const [k, v] of Object.entries(m.categories)) y.categories[k] = (y.categories[k] ?? 0) + v;
    for (const [k, v] of Object.entries(m.expenses ?? {})) y.expenses[k] = (y.expenses[k] ?? 0) + v;
    y.extras.push(...(m.extras ?? []));
    for (const [id, v] of Object.entries(m.items)) {
      const t = (y.items[id] ??= { total_cents: 0, persons: {} });
      t.total_cents += v.total_cents;
      for (const [pid, c] of Object.entries(v.persons)) t.persons[pid] = (t.persons[pid] ?? 0) + c;
      if (v.actual_cents != null) { t.actual_cents = (t.actual_cents ?? 0) + v.actual_cents; t.plan_cents = (t.plan_cents ?? 0) + v.plan_cents; }
    }
    for (const [pid, s] of Object.entries(m.salaries)) {
      const t = (y.salaries[pid] ??= { source: "jahr", gross_cents: 0, net_cents: 0, entered: 0 });
      t.gross_cents += s.gross_cents; t.net_cents += s.net_cents; if (s.source === "erfasst") t.entered++;
    }
  }
  for (const s of Object.values(y.salaries)) s.note = `${s.entered} von 12 erfasst`;
  y.categories = Object.fromEntries(Object.entries(y.categories).sort((a, b) => b[1] - a[1]));
  const income = y.income_cents || 1;
  const cat = (name) => y.categories[name] ?? 0;
  const plus = ms.filter((m) => m.saldo_cents >= 0).length;
  root.append(
    h("p", { class: "quiet intro" }, `Ganzes Jahr ${ui.year}: alle zwölf Monate zusammen. Vergangene Monate mit erfassten Werten, die übrigen nach Plan und Gehaltssimulation.`),
    h("div", { class: "stats" },
      tile(`Einnahmen ${ui.year}`, fullEuro(y.income_cents), `netto · Ø ${fullEuro(Math.round(y.income_cents / 12))} / Monat`),
      tile(`Ausgaben ${ui.year}`, fullEuro(y.expense_cents), `Ø ${fullEuro(Math.round(y.expense_cents / 12))} / Monat`),
      saldoTile(`Saldo ${ui.year}`, y.saldo_cents, `${y.saldo_cents >= 0 ? "Überschuss" : "Fehlbetrag"} · ${plus} von 12 Monaten im Plus`),
      tile("Sparquote", pct(cat("Sparen") / income), `${fullEuro(cat("Sparen"))} Sparen im Jahr`),
      tile("Kreditraten", pct(cat("Schuldentilgung") / income), `${fullEuro(cat("Schuldentilgung"))} im Jahr`),
      tile("Brutto zusammen", fullEuro(Object.values(y.salaries).reduce((s, x) => s + x.gross_cents, 0)), "Gehälter im Jahr")),
    personTable(y, data.profiles),
    expenseBox(y.expenses, data, 12, `Erfasste Ausgaben ${ui.year}`),
    columns({ title: `Erfasste Ausgaben je Monat ${ui.year}`, note: "alle Kategorien aus „Ausgaben“", labels: MON, tipLabels: ms.map((m) => monthLabel(m.month)),
      series: [{ name: "Ausgaben", values: ms.map((m) => Object.values(m.expenses ?? {}).reduce((a, b) => a + b, 0)), cls: "s2" }] }),
    bars({ title: `Kostenarten ${ui.year}`, rows: Object.entries(y.categories).filter(([, v]) => v).map(([k, v]) => ({ label: k, value: v, extra: pct(v / (y.expense_cents || 1)) })) }),
    h("h2", {}, `Posten ${ui.year}`),
    itemTable(y, data, names),
    exportsBox());
}

/**
 * Monats- und Jahresabschlüsse als Excel auf dem Server: Monate legt die App nach dem Monatsende selbst an,
 * den Jahresabschluss erst nach Bestätigung hier. Dazu Herunterladen und neu Erstellen.
 */
function exportsBox() {
  const box = h("div", { class: "plan-exports" }, h("h2", {}, `Abschlüsse ${ui.year} (Excel)`));
  const msg = errorBox();
  const draw = async () => {
    const year = ui.year;
    const { exports, year: state } = await api(`/planning/exports?year=${year}`);
    const label = (e) => e.kind === "jahr" ? `Jahresabschluss ${e.period}` : monthLabel(e.period);
    const download = async (e) => {
      try {
        const res = await fetch(`/api/planning/exports/${e.id}/file`, { credentials: "same-origin" });
        if (!res.ok) throw new Error((await res.json().catch(() => null))?.error ?? "Datei nicht verfügbar");
        const url = URL.createObjectURL(await res.blob());
        const a = h("a", { href: url, download: e.file.split("/").pop() });
        document.body.append(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 10000);
      } catch (err) { fail(msg, err.message); }
    };
    // Der Jahresabschluss wartet, bis alles nachgetragen ist (Lohnsteuerbescheinigungen, letzte Rechnungen)
    const waiting = state?.open ? h("div", { class: "card year-open" },
      h("strong", {}, `📊 Jahresabschluss ${year} ist noch nicht abgelegt`),
      h("p", { class: "quiet" }, "Tragt in Ruhe die Lohnsteuerbescheinigungen und die letzten Rechnungen nach. Die App legt ihn erst ab, wenn ihr es hier bestätigt."),
      confirmButton(`Jahresabschluss ${year} ablegen`, "Alles eingetragen? Jetzt ablegen", async () => {
        try { await api("/planning/exports", { method: "POST", body: { year } }); await draw(); } catch (err) { await draw(); fail(msg, err.message); }
      }, "btn")) : null;
    box.replaceChildren(...[box.firstChild,
      h("p", { class: "quiet intro" }, "Nach jedem Monat legt die App eine Excel-Liste wie eure Vorlage auf dem Server ab, den Jahresabschluss erst, wenn ihr ihn bestätigt. "
        + "Ändert sich danach noch etwas, „Neu erstellen“ schreibt die Liste mit dem heutigen Stand."),
      waiting,
      exports.length ? h("div", { class: "list" }, exports.map((e) => h("div", { class: "row" }, h("div", { class: "main" },
        h("div", { class: "export-line" },
          h("span", { class: "what" }, h("strong", {}, `📊 ${label(e)}`), h("span", { class: "quiet" }, ` erstellt ${de(e.created_at.slice(0, 10))}`),
            e.kind === "jahr" && state?.changed ? h("span", { class: "quiet changed" }, "⚠️ Seitdem hat sich etwas für die Steuererklärung geändert. „Neu erstellen“ übernimmt es.") : null),
          h("span", { class: "actions left" },
            e.archived ? homeOnly() : h("button", { type: "button", class: "btn small", onclick: () => download(e) }, "⬇️ Herunterladen"),
            h("button", { type: "button", class: "btn secondary small", onclick: async (ev) => {
              ev.target.disabled = true;
              try { await api(`/planning/exports/${e.id}`, { method: "POST", body: {} }); await draw(); } catch (err) { fail(msg, err.message); ev.target.disabled = false; }
            } }, "↻ Neu erstellen"))))))) 
        : h("p", { class: "quiet" }, "Noch keine Abschlüsse in diesem Jahr: der erste entsteht, sobald ein Monat vorbei ist."),
      msg].filter(Boolean));
  };
  draw().catch(() => box.replaceChildren(box.firstChild, h("p", { class: "quiet" }, "Abschlüsse gerade nicht abrufbar.")));
  return box;
}

/**
 * Die in „Ausgaben“ erfassten Kategorien: Ist gegen Limit (× Monate) und zu welchem Posten der Planung sie zählen.
 * months = 1 für einen Monat, 12 fürs Jahr.
 */
function expenseBox(map, data, months, title) {
  // alle erfassten Ausgaben zählen in einem Posten (z. B. „Ausgaben“); die Kategorien zeigt nur diese Übersicht
  const target = data.items.find((it) => it.split === "ausgaben")?.name;
  const total = Object.values(map).reduce((a, b) => a + b, 0);
  const limit = data.expense_categories.reduce((s, c) => s + (c.monthly_limit_cents ?? 0), 0) * months;
  const rows = data.expense_categories.map((c) => {
    const v = map[c.id] ?? 0;
    const lim = (c.monthly_limit_cents ?? 0) * months;
    return h("tr", {},
      h("th", {}, c.name),
      h("td", {}, fullEuro(v)),
      h("td", { class: "quiet" }, lim ? fullEuro(lim) : "—"),
      h("td", { class: lim && v > lim ? "neg" : null }, lim ? `${lim && v > lim ? "⚠️ " : ""}${pct(v / lim)}` : ""));
  });
  return h("div", {},
    h("h2", {}, title),
    h("p", { class: "quiet intro" }, target ? `Alle erfassten Ausgaben zählen zusammen im Posten „${target}“; hier die Aufteilung nach Kategorien.` : "Kein Posten nimmt die erfassten Ausgaben."),
    h("div", { class: "table-wrap" }, h("table", { class: "num-table expense-table" },
      h("thead", {}, h("tr", {}, h("th", {}, "Kategorie"), h("th", {}, "Ist"), h("th", {}, months === 1 ? "Limit" : "Limit × 12"), h("th", {}, "Anteil"))),
      h("tbody", {}, rows,
        h("tr", { class: "total" }, h("th", {}, "Summe"), h("td", {}, fullEuro(total)), h("td", { class: "quiet" }, fullEuro(limit)), h("td", {}, limit ? pct(total / limit) : ""))))));
}

/** Wie in der Excel-Tabelle: Einkünfte, Ausgaben und Delta je Person (je Person eine Zeile, damit es aufs Smartphone passt). */
function personTable(m, persons) {
  const cell = (c, signed = false) => h("td", { class: signed ? (c >= 0 ? "pos" : "neg") : null }, signed ? `${c >= 0 ? "+" : "−"}${fullEuro(Math.abs(c))}` : fullEuro(c));
  const sum = (k) => Object.values(m.persons).reduce((s, p) => s + p[k], 0);
  return h("div", { class: "table-wrap" }, h("table", { class: "num-table person-table" },
    h("thead", {}, h("tr", {}, h("th", {}, ""), h("th", {}, "Einkünfte"), h("th", {}, "Ausgaben"), h("th", {}, "Delta"))),
    h("tbody", {},
      persons.map((p) => {
        const inc = m.persons[p.id]?.income_cents ?? 0, exp = m.persons[p.id]?.expense_cents ?? 0;
        return h("tr", {}, h("th", {}, p.name), cell(inc), cell(exp), cell(inc - exp, true));
      }),
      h("tr", { class: "total" }, h("th", {}, "Gesamt"), cell(sum("income_cents")), cell(sum("expense_cents")), cell(m.saldo_cents, true)))));
}

function itemTable(m, data, names) {
  const persons = data.profiles;
  const groups = new Map();
  // Gehälter zuerst
  const salaryRows = Object.entries(m.salaries).map(([pid, s]) => ({
    name: `Gehalt ${names[pid]}`, tag: s.source === "jahr" ? s.note : s.source === "erfasst" ? "erfasst" : s.source === "simuliert" ? "simuliert" : "fehlt",
    total: s.net_cents, persons: { [pid]: s.net_cents }, note: s.source === "jahr" ? `brutto ${fullEuro(s.gross_cents)}` : s.source === "simuliert" ? `${s.note}: brutto ${fullEuro(s.gross_cents)}` : s.gross_cents ? `brutto ${fullEuro(s.gross_cents)}` : "" }));
  for (const x of m.extras ?? []) salaryRows.push({ name: x.description, tag: "Sondereinnahme", total: x.amount_cents, persons: x.persons,
    note: `${de(x.received_on)}${x.profile_id ? "" : " · gleich auf die Eltern"}` });
  groups.set("Einkommen", salaryRows);
  for (const it of data.items) {
    const v = m.items[it.id];
    if (!v) continue;
    const key = it.kind === "income" ? "Einkommen" : it.category;
    const row = { name: it.name, total: v.total_cents, persons: v.persons, interval: it.interval, item: it,
      tag: it.split === "ausgaben" ? (v.actual_cents != null ? "Ist" : "Plan") : null,
      note: it.split === "ausgaben" && v.actual_cents != null ? `Ist ${fullEuro(v.actual_cents)} · Plan ${fullEuro(v.plan_cents)}`
        : it.interval !== "monat" ? `${INTERVALS[it.interval]} ${fullEuro(it.split === "person" ? Object.values(it.amounts).reduce((a, b) => a + b, 0) : it.amount_cents)}` : "" };
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(row);
  }
  // Am Smartphone als Liste: Posten mit Gesamtbetrag, darunter die Aufteilung auf die Personen
  const short = Object.fromEntries(persons.map((p) => [p.id, p.name]));
  return h("div", { class: "item-groups" }, [...groups].map(([group, rows]) => h("details", { class: "item-group", open: true },
    h("summary", {}, h("strong", {}, group), h("span", { class: "amt" }, fullEuro(rows.reduce((s, r) => s + r.total, 0)))),
    rows.map((r) => h("div", { class: "item-line" },
      h("div", { class: "item-main" },
        h("span", {}, soft(r.name), r.tag ? h("span", { class: `tag ${r.tag === "Ist" || r.tag === "erfasst" ? "receipt" : ""}` }, r.tag) : null),
        h("strong", { class: "amt" }, fullEuro(r.total))),
      r.note ? h("small", { class: "quiet" }, r.note) : null,
      h("small", { class: "quiet split" }, Object.entries(r.persons).filter(([, c]) => c).map(([pid, c]) => `${short[pid]} ${fullEuro(c)}`).join(" · ")))))));
}

// ---------- Analysen ----------

function analysisView(root, { data }) {
  const ms = data.months;
  const labels = ms.map((m) => MON[Number(m.month.slice(5, 7)) - 1]);
  const tipLabels = ms.map((m) => monthLabel(m.month));
  const yIncome = ms.reduce((s, m) => s + m.income_cents, 0);
  const yExpense = ms.reduce((s, m) => s + m.expense_cents, 0);
  const catYear = {};
  for (const m of ms) for (const [k, v] of Object.entries(m.categories)) catYear[k] = (catYear[k] ?? 0) + v;
  const sorted = Object.entries(catYear).filter(([, v]) => v).sort((a, b) => b[1] - a[1]);
  let run = 0;
  const cumulative = ms.map((m) => (run += m.saldo_cents));
  const share = (k) => (catYear[k] ?? 0) / (yIncome || 1);
  const fromExpenses = data.items.filter((i) => i.split === "ausgaben");
  const variable = fromExpenses.reduce((s, it) => s + ms.reduce((t, m) => t + (m.items[it.id]?.total_cents ?? 0), 0), 0);

  // Top-Posten im Jahr (Gehälter ausgenommen)
  const itemYear = data.items.filter((i) => i.kind === "expense").map((it) => ({ label: it.name, value: ms.reduce((s, m) => s + (m.items[it.id]?.total_cents ?? 0), 0) }))
    .filter((r) => r.value).sort((a, b) => b.value - a.value).slice(0, 10).map((r) => ({ ...r, value: Math.round(r.value / 12), extra: "/ Monat" }));

  // Je Person übers Jahr
  const persons = data.profiles;
  const personYear = (pid, k) => ms.reduce((s, m) => s + (m.persons[pid]?.[k] ?? 0), 0);

  root.append(
    h("div", { class: "stats" },
      tile(`Einnahmen ${ui.year}`, fullEuro(yIncome), `Ø ${fullEuro(Math.round(yIncome / 12))} / Monat`),
      tile(`Ausgaben ${ui.year}`, fullEuro(yExpense), `Ø ${fullEuro(Math.round(yExpense / 12))} / Monat`),
      saldoTile(`Saldo ${ui.year}`, yIncome - yExpense, `Ø ${fullEuro(Math.round((yIncome - yExpense) / 12))} / Monat`),
      tile("Monate im Plus", `${ms.filter((m) => m.saldo_cents >= 0).length} von 12`)),
    columns({ title: "Einnahmen und Ausgaben je Monat", labels, tipLabels,
      series: [{ name: "Einnahmen", values: ms.map((m) => m.income_cents), cls: "s1" }, { name: "Ausgaben", values: ms.map((m) => m.expense_cents), cls: "s2" }] }),
    columns({ title: "Saldo je Monat", note: "über der Linie Überschuss, darunter Fehlbetrag", labels, tipLabels, signed: true,
      series: [{ name: "Saldo", values: ms.map((m) => m.saldo_cents), cls: "s1" }] }),
    lines({ title: "Saldo seit Jahresbeginn (aufsummiert)", x: ms.map((m) => `${m.month}-15`), fmtX: (d) => monthLabel(d.slice(0, 7)),
      xTicks: ms.filter((_, i) => i % 3 === 0).map((m) => ({ at: `${m.month}-15`, label: MON[Number(m.month.slice(5, 7)) - 1] })),
      series: [{ name: "Saldo aufsummiert", values: cumulative, cls: "s1" }], area: true }),
    trendBox(data),
    bars({ title: "Kostenarten im Jahr", note: "Anteil an allen Ausgaben", rows: sorted.map(([k, v]) => ({ label: k, value: v, extra: pct(v / (yExpense || 1)) })) }),
    bars({ title: "Kennzahlen", note: "Anteil am Netto-Einkommen des Jahres", fmt: pct, rows: [
      { label: "Wohnen", value: share("Wohnen") }, { label: "Kreditraten", value: share("Schuldentilgung") },
      { label: "Versicherungen", value: share("Versicherung") }, { label: "Vorsorge + Sparen", value: share("Vorsorge") + share("Sparen") },
      { label: "Fixkosten", value: (yExpense - variable) / (yIncome || 1) }, { label: "Erfasste Ausgaben", value: variable / (yIncome || 1) }] }),
    columns({ title: "Je Person im Jahr", labels: persons.map((p) => p.name),
      series: [{ name: "Einnahmen", values: persons.map((p) => personYear(p.id, "income_cents")), cls: "s1" },
        { name: "Ausgaben", values: persons.map((p) => personYear(p.id, "expense_cents")), cls: "s2" }] }),
    personBox(data),
    taxChart(data),
    ...fromExpenses.map((it) => columns({ title: `${it.name}: Plan und Ist`, note: "Ist aus den Ausgaben, Zukunft = Plan", labels, tipLabels,
      series: [{ name: "Plan", values: ms.map((m) => m.items[it.id]?.plan_cents ?? m.items[it.id]?.total_cents ?? 0), cls: "s1" },
        { name: "Ist", values: ms.map((m) => m.items[it.id]?.actual_cents ?? 0), cls: "s3" }] })),
    bars({ title: "Größte Posten", note: "Durchschnitt je Monat", rows: itemYear }),
    outlookCharts(data));
}

/**
 * Farbe je Kategorie: fest nach Anlage-Reihenfolge, damit sie im Jahr und in jedem Monat gleich bleibt.
 * Mehr als acht Kategorien: die sieben größten des Jahres einzeln, der Rest als „Übrige“.
 */
function categorySeries(data) {
  const year = {};
  for (const m of data.months) for (const [k, v] of Object.entries(m.expenses ?? {})) year[k] = (year[k] ?? 0) + v;
  const byId = [...data.expense_categories].sort((a, b) => a.id - b.id);
  const top = byId.length <= 8 ? byId : [...byId].sort((a, b) => (year[b.id] ?? 0) - (year[a.id] ?? 0)).slice(0, 7).sort((a, b) => a.id - b.id);
  const out = top.map((c, i) => ({ name: c.name, ids: [c.id], cls: `s${i + 1}` }));
  const rest = byId.filter((c) => !top.includes(c));
  if (rest.length) out.push({ name: "Übrige", ids: rest.map((c) => c.id), cls: "s0" });
  return out;
}

/**
 * Je Person: erfasste Ausgaben als gestapelte Säule nach Kategorien („Für:“ bei der Ausgabe) und die gesamten Kosten
 * (Fixkosten + erfasste Ausgaben) neben dem Einkommen. Zeitraum: Jahr (laufendes Jahr bis heute) oder ein Monat.
 */
function personBox(data) {
  const box = h("div", { class: "person-box" });
  const current = data.today.slice(0, 7);
  const future = `${ui.year}-01` > current;
  const months = future ? data.months : data.months.filter((m) => m.month <= current);
  const yearLabel = future ? `${ui.year} (Plan)` : `${ui.year}-12` >= current ? `${ui.year} bis heute` : `Ganzes Jahr ${ui.year}`;
  const parents = data.profiles.filter((p) => p.role === "parent");
  const kids = data.profiles.filter((p) => p.role !== "parent");
  const draw = () => {
    const picked = months.find((m) => m.month === ui.personPeriod);
    const ms = picked ? [picked] : months;
    const label = picked ? monthLabel(picked.month) : yearLabel;
    const sum = (fn) => ms.reduce((s, m) => s + (fn(m) ?? 0), 0);

    // 1. Wer hat welche Ausgaben?
    const spentBy = (key, ids) => ids.reduce((s, id) => s + sum((m) => m.expense_persons?.[key]?.[id]), 0);
    const cats = categorySeries(data);
    const keys = data.profiles.map((p) => [p.id, p.name]);
    if (ms.some((m) => m.expense_persons?.family)) keys.push(["family", "Familie"]);
    const series = cats.map((c) => ({ name: c.name, cls: c.cls, values: keys.map(([k]) => spentBy(k, c.ids)) })).filter((x) => x.values.some(Boolean));
    const totals = keys.map((_, i) => series.reduce((s, x) => s + x.values[i], 0));

    // 2. Kosten im Verhältnis zum Einkommen
    let people = data.profiles.map((p) => ({ id: p.id, name: p.name, income: sum((m) => m.persons[p.id]?.income_cents),
      fixed: sum((m) => m.cost_persons?.[p.id]?.fixed_cents), variable: sum((m) => m.cost_persons?.[p.id]?.variable_cents) }));
    if (ui.kidsToParents && parents.length) {
      const isKid = (x) => kids.some((k) => k.id === x.id);
      const part = (k) => people.filter(isKid).reduce((s, x) => s + x[k], 0) / parents.length;
      const add = { income: part("income"), fixed: part("fixed"), variable: part("variable") };
      people = people.filter((x) => !isKid(x)).map((x) => ({ ...x, income: Math.round(x.income + add.income), fixed: Math.round(x.fixed + add.fixed), variable: Math.round(x.variable + add.variable) }));
    }
    const all = { name: "Zusammen", income: 0, fixed: 0, variable: 0 };
    for (const x of people) for (const k of ["income", "fixed", "variable"]) all[k] += x[k];
    const cost = (x) => x.fixed + x.variable;
    const ratio = (x) => (x.income > 0 ? `${Math.round((cost(x) / x.income) * 100)} %` : "ohne Eink.");

    box.replaceChildren(
      h("h2", {}, "Ausgaben und Kosten je Person"),
      h("label", { class: "field" }, h("span", {}, "Zeitraum"),
        h("select", { "aria-label": "Zeitraum", onchange: (e) => { ui.personPeriod = e.target.value || null; draw(); } },
          h("option", { value: "" }, yearLabel),
          [...months].reverse().map((m) => h("option", { value: m.month, selected: m === picked }, monthLabel(m.month))))),
      series.length
        ? stackedColumns({ title: "Wer hat welche Ausgaben?", note: `${label} · nur erfasste Ausgaben${keys.length > data.profiles.length ? "; Familie = ohne Haken bei „Für“" : ""}`,
          labels: keys.map(([, n]) => n), stacks: [series], tops: totals.map((t) => (t ? shortSum(t) : "")), rows: [{ name: "Summe", values: totals.map(fullEuro) }] })
        : h("p", { class: "quiet" }, `Wer hat welche Ausgaben? Keine erfassten Ausgaben (${label}).`),
      stackedColumns({ title: "Kosten im Verhältnis zum Einkommen", note: `${label} · Säule antippen für die Beträge`,
        labels: people.map((x) => x.name),
        stacks: [[{ name: "Einkommen", cls: "s1", values: people.map((x) => x.income) }],
          [{ name: "Fixkosten", cls: "s2", values: people.map((x) => x.fixed) }, { name: "Ausgaben", cls: "s3", values: people.map((x) => x.variable) }]],
        rows: [{ name: "Kosten gesamt", values: people.map((x) => fullEuro(cost(x))) }] }),
      h("p", { class: "quiet" }, `Zusammen: ${fullEuro(cost(all))} Kosten bei ${fullEuro(all.income)} Einkommen (${ratio(all)}). `
        + "Ausgaben ohne Haken verteilt die App wie den Posten der erfassten Ausgaben in den Fixkosten. Monate vor der ersten erfassten Ausgabe zählen mit dem Plan."),
      kids.length ? h("label", { class: "check" }, h("input", { type: "checkbox", checked: ui.kidsToParents, onchange: (e) => {
        ui.kidsToParents = e.target.checked;
        try { localStorage.setItem(KIDS_KEY, ui.kidsToParents ? "1" : "0"); } catch { /* nur bis zum Neuladen */ }
        draw();
      } }), "Kosten und Einkommen der Kinder gleich auf die Eltern umlegen") : "");
  };
  draw();
  return box;
}

const shortSum = (cents) => `${Math.round(cents / 100).toLocaleString("de-DE")} €`;

/** Ausblick: wie sich das freie Geld entwickelt, wenn Kredite auslaufen. */
/**
 * Entwicklung der Fixkosten seit Start der App: bis heute durchgezogen, danach gestrichelt hochgerechnet
 * (Kredite laufen aus, befristete Posten enden, Betragsänderungen; Ausgaben = Ø der abgeschlossenen Monate).
 * Abgelaufene Kalenderjahre lassen sich einzeln anzeigen.
 */
function trendBox(data) {
  const t = data.trend;
  if (!t?.months?.length) return null;
  const box = h("div", { class: "trend-box" });
  const thisYear = Number(t.current.slice(0, 4));
  const pastYears = [...new Set(t.months.map((m) => Number(m.month.slice(0, 4))))].filter((y) => y < thisYear);
  const draw = () => {
    const year = pastYears.includes(ui.trendYear) ? ui.trendYear : null;
    const ms = year ? t.months.filter((m) => m.month.startsWith(`${year}-`)) : t.months;
    const x = ms.map((m) => `${m.month}-15`);
    const past = (m) => !m.projected;
    const fut = (m, i) => m.projected || (i + 1 < ms.length && ms[i + 1].projected);   // Prognose schließt an den laufenden Monat an
    const fixed = ms.map((m) => m.fixed_cents), total = ms.map((m) => m.fixed_cents + m.variable_cents);
    const series = [
      { name: "Fixkosten", values: ms.map((m, i) => (past(m) ? fixed[i] : null)), cls: "s1" },
      { name: "Fixkosten + Ausgaben", values: ms.map((m, i) => (past(m) ? total[i] : null)), cls: "s2" },
    ];
    if (ms.some((m) => m.projected)) {
      series.push({ name: "Hochrechnung", tipName: "Fixkosten", values: ms.map((m, i) => (fut(m, i) ? fixed[i] : null)), cls: "s1", dashed: true },
        { name: "Hochrechnung", tipName: "Fixkosten + Ausgaben", values: ms.map((m, i) => (fut(m, i) ? total[i] : null)), cls: "s2", dashed: true, legend: false });
    }
    const span = ms.length;
    const xTicks = span <= 30
      ? ms.filter((m) => (Number(m.month.slice(5, 7)) - 1) % (span <= 14 ? 2 : 3) === 0)
        .map((m) => ({ at: `${m.month}-15`, label: `${MON[Number(m.month.slice(5, 7)) - 1]}${m.month.slice(5, 7) === "01" || span > 14 ? ` ${m.month.slice(2, 4)}` : ""}` }))
      : null;
    const avg = t.average_variable_cents;
    const note = year
      ? `${year}: je Monat, Fixkosten monatlich umgelegt`
      : `seit ${monthLabel(t.start)}, ab ${monthLabel(t.current)} gestrichelt hochgerechnet · Ausgaben in der Zukunft: ${avg != null ? `Ø ${fullEuro(avg)} aus ${t.average_months} ${t.average_months === 1 ? "Monat" : "Monaten"}` : "Plan (noch kein Monat abgeschlossen)"}`;
    const now = t.months.find((m) => m.month === t.current);
    const last = t.months.at(-1);
    box.replaceChildren(...[
      pastYears.length ? h("div", { class: "chips trend-years" },
        h("button", { type: "button", class: `chip ${year ? "" : "on"}`, onclick: () => { ui.trendYear = null; draw(); } }, "Gesamt"),
        pastYears.map((y) => h("button", { type: "button", class: `chip ${year === y ? "on" : ""}`, onclick: () => { ui.trendYear = y; draw(); } }, String(y)))) : null,
      lines({ title: "Entwicklung der Fixkosten", note, x, fmtX: (d) => monthLabel(d.slice(0, 7)), xTicks, series,
        marker: year ? null : { at: `${t.current}-15`, label: "heute" } }),
      !year && now && last && last.month !== now.month
        ? h("p", { class: "quiet" }, `Fixkosten heute ${fullEuro(now.fixed_cents)} im Monat, ${monthLabel(last.month)} voraussichtlich ${fullEuro(last.fixed_cents)}`
          + (last.fixed_cents === now.fixed_cents ? " (gleich)." : ` (${last.fixed_cents < now.fixed_cents ? "−" : "+"}${fullEuro(Math.abs(last.fixed_cents - now.fixed_cents))}).`))
        : null].filter(Boolean));
  };
  draw();
  return box;
}

function outlookCharts(data) {
  const o = data.outlook;
  const ends = data.loans.filter((l) => l.payoff_date && l.payoff_date > data.today && l.payoff_date.slice(0, 7) <= o.at(-1).month)
    .sort((a, b) => a.payoff_date.localeCompare(b.payoff_date));
  const x = o.map((m) => `${m.month}-15`);
  return h("div", {},
    h("h2", {}, "Ausblick 5 Jahre"),
    lines({ title: "Saldo je Monat", note: "mit Gehaltssimulation und Plan-Werten; Punkte: ein Kredit ist abbezahlt",
      x, fmtX: (d) => monthLabel(d.slice(0, 7)), series: [{ name: "Saldo", values: o.map((m) => m.saldo_cents), cls: "s1" }],
      events: ends.map((l) => ({ at: `${l.payoff_date.slice(0, 7)}-15`, value: o.find((m) => m.month === l.payoff_date.slice(0, 7))?.saldo_cents ?? 0, cls: "s2" })) }),
    ends.length ? h("div", { class: "list" }, ends.map((l) => h("div", { class: "row" }, h("div", { class: "main" },
      h("strong", {}, `${mmYYYY(l.payoff_date)}: ${l.name} abbezahlt`),
      h("div", { class: "meta" }, `danach ${fullEuro(l.payment_cents)} im Monat mehr frei`))))) : null,
    lines({ title: "Restschuld aller Kredite", x, fmtX: (d) => monthLabel(d.slice(0, 7)), area: true,
      series: [{ name: "Restschuld", values: o.map((m) => m.debt_cents), cls: "s2" }] }));
}

// ---------- Steuererklärung ----------

/**
 * Einträge mit Haken „Steuererklärung“ je Person: [{ profile, entries: [{ ...Eintrag, share }] }].
 * Kinder geben keine Steuererklärung ab: ihre Anteile gehen gleich auf die Eltern, außer „Kinder einzeln zeigen“ ist an.
 */
function taxPeople(data, kidsApart = ui.taxKidsApart) {
  const parents = data.profiles.filter((p) => p.role === "parent");
  const apart = kidsApart || !parents.length;
  const people = (apart ? data.profiles : parents).map((profile) => ({ profile, entries: [] }));
  for (const e of data.tax ?? []) {
    const shares = {};
    const add = (pid, cents) => { shares[pid] = (shares[pid] ?? 0) + cents; };
    for (const [pid, cents] of Object.entries(e.persons)) {
      if (apart || parents.some((p) => p.id === Number(pid))) { add(pid, cents); continue; }
      let rest = cents;
      parents.forEach((p, i) => { const part = Math.round(rest / (parents.length - i)); add(p.id, part); rest -= part; });
    }
    for (const x of people) if (x.profile.id in shares) x.entries.push({ ...e, share: shares[x.profile.id] });
  }
  for (const x of people) {
    x.work = data.work?.persons[x.profile.id] ?? null;
    if (!x.work) continue;
    // Entfernungspauschale gilt die Fahrten zur Arbeit ab: markierte Pendelkosten zählen dann nicht zusätzlich
    if (x.work.commute_cents) for (const e of x.entries) if (e.kind === "werbung" && e.source !== "event" && /pendel/i.test(`${e.name} ${e.category}`)) e.skip = true;
    x.entries.push(...workEntries(x.work));
  }
  return people;
}
const taxSum = (entries, kind) => entries.reduce((s, e) => s + (e.kind === kind && !e.skip ? e.share : 0), 0);
const days = (n) => `${n} ${n === 1 ? "Tag" : "Tage"}`;
const kmText = (km) => `${km.toLocaleString("de-DE")} km`;
const tripDates = (t) => (t.from === t.to ? de(t.from) : `${de(t.from)} bis ${de(t.to)}`);

/** Aus Arbeitstagen und Dienstreisen berechnete Werbungskosten als Einträge für Liste, Summen und Grafik. */
function workEntries(w) {
  const line = (name, cents, note) => ({ source: "work", name, kind: "werbung", cents, share: cents, note });
  return [
    w.commute_cents ? line("Fahrten ins Büro", w.commute_cents, `${days(w.office_days)} · ${kmText(Math.floor(w.settings.km))} einfach`) : null,
    w.home_cents ? line("Homeoffice-Pauschale", w.home_cents, `${days(w.home_days)}${w.home_days > 210 ? ", höchstens 210 zählen" : ""} · 6 € je Tag`) : null,
    ...w.trips.map((t) => (t.cents ? line(`Dienstreise ${t.place}`, t.cents, tripNote(t)) : null)),
  ].filter(Boolean);
}
const tripNote = (t) => [tripDates(t), t.drive_cents ? `Fahrt ${fullEuro(t.drive_cents)}` : null, t.meal_cents ? `Verpflegung ${fullEuro(t.meal_cents)}` : null,
  t.reimbursed ? "vom Arbeitgeber erstattet, zählt nicht" : t.refund_cents ? `erstattet ${fullEuro(t.refund_cents)}` : null].filter(Boolean).join(" · ");

/** Arbeitstage einer Person: Rechnung der Bürotage, Angaben und Dienstreisen. */
function workBox(ctx, profile, w) {
  const { data } = ctx;
  const s = w.settings;
  const edit = h("div", { hidden: true });
  const tripBox = h("div", { hidden: true });
  const toggle = (box, make) => () => { box.hidden = !box.hidden; if (!box.hidden) box.replaceChildren(make()); };
  const row = (label, n, minus = true) => (n || !minus ? h("div", { class: "item-main" }, h("span", {}, label), h("span", { class: "amt" }, `${minus ? "− " : ""}${n}`)) : null);
  const WD = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"];
  return h("details", { class: "item-group work-box", open: true },
    h("summary", {}, h("strong", {}, "Arbeitstage"), h("span", { class: "amt" }, `${days(w.office_days)} im Büro`)),
    h("div", { class: "item-line" },
      row(`Arbeitstage ${s.weekdays.map((d) => WD[d - 1]).join(", ")} (ohne ${w.holidays} Feiertage)`, w.work_days, false),
      row("Homeoffice laut Kalender", w.home_calendar_days - w.home_off_days),
      row("Homeoffice, nicht im Kalender", s.extra_home_days),
      row("Dienstreisen", w.trip_days), row("Urlaub", s.vacation_days), row("Krank", s.sick_days),
      h("div", { class: "item-main work-total" }, h("strong", {}, "Bürotage"), h("strong", { class: "amt" }, String(w.office_days))),
      w.home_off_days ? h("small", { class: "quiet" }, `Dazu ${days(w.home_off_days)} Homeoffice an sonst freien Wochentagen: zählt nur für die Pauschale.`) : null,
      w.home_ignored_days ? h("small", { class: "quiet" }, `${days(w.home_ignored_days)} Homeoffice an Feiertagen oder auf Dienstreise: zählt nicht.`) : null,
      `${ui.year}-12-31` > data.today ? h("small", { class: "quiet" }, "Kommende Tage ohne Homeoffice-Eintrag zählen schon als Bürotage.") : null,
      s.km ? null : h("small", { class: "error" }, "Entfernung zum Büro fehlt noch: bitte unter „Angaben ändern“ eintragen.")),
    h("div", { class: "actions left" },
      h("button", { type: "button", class: "btn small", onclick: toggle(edit, () => workForm(ctx, profile, s, () => { edit.hidden = true; })) }, "Angaben ändern"),
      h("button", { type: "button", class: "btn secondary small", onclick: toggle(tripBox, () => tripForm(ctx, profile, null, () => { tripBox.hidden = true; })) }, "＋ Dienstreise")),
    edit, tripBox,
    w.trips.map((t) => {
      const change = h("div", { hidden: true });
      return h("div", { class: "item-line tax-line" },
        h("button", { type: "button", class: "expense-tap", onclick: toggle(change, () => tripForm(ctx, profile, t, () => { change.hidden = true; })) },
          h("span", { class: "what" }, t.place, h("span", { class: "tag" }, "Dienstreise")), h("strong", { class: "amt" }, fullEuro(t.cents))),
        h("small", { class: "quiet" }, `${tripNote(t)}${t.km ? ` · ${kmText(t.km)} einfach` : ""}`), change);
    }));
}

const dayInput = (n, label) => h("input", { inputmode: "numeric", class: "qty", "aria-label": label, value: n || "", placeholder: "0" });

function workForm({ redraw }, profile, s, onCancel) {
  const wd = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"].map((label, i) => [i + 1, h("input", { type: "checkbox", checked: s.weekdays.includes(i + 1) }), label]);
  const km = h("input", { inputmode: "decimal", class: "qty", "aria-label": "Entfernung zum Büro", value: s.km ? String(s.km).replace(".", ",") : "", placeholder: "z. B. 12,5" });
  const vacation = dayInput(s.vacation_days, "Urlaubstage"), sick = dayInput(s.sick_days, "Kranktage"), extra = dayInput(s.extra_home_days, "Homeoffice nicht im Kalender");
  const car = h("input", { type: "checkbox", checked: s.own_car }), assumption = h("input", { type: "checkbox", checked: s.assumption_day });
  const msg = errorBox();
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const body = { weekdays: wd.filter(([, c]) => c.checked).map(([d]) => d), km: num(km.value || 0), vacation_days: num(vacation.value || 0),
      sick_days: num(sick.value || 0), extra_home_days: num(extra.value || 0), own_car: car.checked, assumption_day: assumption.checked };
    if ([body.km, body.vacation_days, body.sick_days, body.extra_home_days].includes(null)) return fail(msg, "Bitte nur Zahlen eintragen.");
    try { await api(`/planning/work/${profile.id}/${ui.year}`, { method: "PUT", body }); await redraw(); } catch (err) { fail(msg, err.message); }
  } },
    field("Arbeitstage", h("div", { class: "chips" }, wd.map(([, c, label]) => h("label", { class: "check" }, c, label)))),
    field("Entfernung zum Büro in km", km, "einfache Strecke; steuerlich zählen nur volle Kilometer"),
    field(`Urlaubstage ${ui.year}`, vacation, "nur Tage, an denen du sonst gearbeitet hättest, auch 24. und 31.12."),
    field(`Kranktage ${ui.year}`, sick, "nur Arbeitstage"),
    field("Homeoffice-Tage, die nicht im Kalender stehen", extra, "z. B. aus der Zeit vor der App"),
    h("label", { class: "check" }, car, "Fahrt mit eigenem Auto oder Leasingauto (sonst höchstens 4.500 € im Jahr)"),
    h("label", { class: "check" }, assumption, "Mariä Himmelfahrt (15.8.) ist am Arbeitsort Feiertag"), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

function tripForm({ redraw }, profile, t, onCancel) {
  const place = h("input", { value: t?.place ?? "", placeholder: "z. B. Hamburg", "aria-label": "Ort", maxlength: 120 });
  const from = dateIn(t?.from ?? "", "von"), to = dateIn(t?.to ?? "", "bis");
  const km = h("input", { inputmode: "decimal", class: "qty", "aria-label": "Einfache Entfernung", value: t?.km ? String(t.km).replace(".", ",") : "", placeholder: "0" });
  const car = h("input", { type: "checkbox", checked: t?.own_car ?? true }), meals = h("input", { type: "checkbox", checked: t?.meals ?? true });
  const refund = euroInput(t?.refund_cents || null, "Teilweise erstattet");
  const refundField = field("Nur teilweise erstattet", refund, "steuerfreier Betrag für Fahrt und Verpflegung, wird abgezogen");
  const paid = h("input", { type: "checkbox", checked: t?.reimbursed ?? false, onchange: () => { refundField.hidden = paid.checked; } });
  refundField.hidden = paid.checked;
  const msg = errorBox();
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const cents = parseEuro(refund.value) ?? 0, dist = num(km.value || 0);
    if (!place.value.trim() || !from.value) return fail(msg, "Bitte Ort und Datum eintragen.");
    if (Number.isNaN(cents) || dist === null) return fail(msg, "Bitte Entfernung und Erstattung prüfen.");
    try {
      await api(t ? `/planning/trips/${t.id}` : "/planning/trips", { method: t ? "PATCH" : "POST", body: { profile_id: profile.id, place: place.value.trim(),
        from: from.value, to: to.value || from.value, km: dist, own_car: car.checked, meals: meals.checked, refund_cents: cents, reimbursed: paid.checked } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    field("Ort", place), field("von", from), field("bis", to, "leer = eintägig"), field("Einfache Entfernung in km", km),
    h("label", { class: "check" }, car, "mit eigenem Auto gefahren (0,30 € je km, hin und zurück)"),
    h("label", { class: "check" }, meals, "Verpflegungspauschale (eintägig nur bei über 8 Stunden; 14 €, volle Tage 28 €)"),
    h("label", { class: "check" }, paid, "vom Arbeitgeber erstattet (zählt nicht zu den Werbungskosten, die Tage gehen trotzdem von den Bürotagen ab)"),
    refundField, msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen"),
      t ? confirmButton("Löschen", "Dienstreise löschen?", async () => { await api(`/planning/trips/${t.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary") : null));
}

/**
 * Bruttoarbeitslohn und Lohnsteuer einer Person in Euro: Lohnsteuerbescheinigung, sonst im abgelaufenen Jahr der von Hand
 * eingetragene Betrag, sonst Hochrechnung aus Gehältern und Verdienstnachweisen (im laufenden Jahr immer).
 */
function wageInput(data, pid, work, kids) {
  const eur = (c) => (c == null ? null : c / 100);
  const { certificate: cert, settings: s } = work;
  if (cert) return { gross: cert.gross_cents / 100, withheld: cert.tax_cents / 100, from: "bescheinigung" };
  const running = ui.year >= Number(data.today.slice(0, 4));
  const list = data.salaries[pid] ?? [];
  const p = projectYear({ year: ui.year, current: running, cls: s.tax_class, kids, recent: work.recent_gross_cents.map(eur),
    months: Array.from({ length: 12 }, (_, i) => { const m = list.find((x) => Number(x.month.slice(5)) === i + 1); return { gross: (m?.gross_cents ?? 0) / 100, source: m?.source ?? "leer" }; }),
    slips: work.slips.map((x) => ({ month: Number(x.month.slice(5)), taxGross: eur(x.tax_gross_cents), tax: eur(x.tax_cents), taxGrossYtd: eur(x.tax_gross_ytd_cents), taxYtd: eur(x.tax_ytd_cents) })) });
  if (!running && s.withheld_cents != null) return { gross: eur(s.wage_cents) ?? p.gross, withheld: eur(s.withheld_cents), from: "hand", projection: p };
  return { gross: p.gross, withheld: p.withheld, from: running ? "hochrechnung" : "schaetzung", projection: p };
}

/** Angaben aus dem Reiter für die Simulation (public/steuer.js), in Euro. Kinderkosten hier immer je zur Hälfte bei den Eltern. */
function taxInput(data) {
  const kids = data.profiles.filter((p) => p.role !== "parent").length;
  const people = taxPeople(data, false).map(({ profile, entries, work }) => {
    const x = { id: profile.id, name: profile.name, cls: work.settings.tax_class, ...wageInput(data, profile.id, work, kids),
      werbung: taxSum(entries, "werbung") / 100, belastung: taxSum(entries, "belastung") / 100, sonder: 0, betreuung: 0, haushalt: 0, handwerk: 0 };
    for (const e of entries) {
      if (e.kind === "sonder") { const rule = specialRule(e); if (rule !== "nein") x[rule === "voll" ? "sonder" : "betreuung"] += e.share / 100; }
      if (e.kind === "haushalt") x[/handwerk|schornstein|kaminkehrer|reparatur|renovier/i.test(`${e.name} ${e.category}`) ? "handwerk" : "haushalt"] += e.share / 100;
    }
    return x;
  });
  return { year: ui.year, people, kids, joint: data.work.joint };
}
const euroRound = (eur) => `ca. ${Math.abs(Math.round(eur)).toLocaleString("de-DE")} €`;
const refundWord = (eur) => (eur >= 0 ? "Rückerstattung" : "Nachzahlung");
const TAX_CLASSES = { 1: "I", 2: "II", 3: "III", 4: "IV", 5: "V", 6: "VI" };

/** Simulation der Steuererklärung: Steuerklassen, Veranlagung, einbehaltene Lohnsteuer und Ergebnis. */
function simulationBox({ data, redraw }, input, sim) {
  const msg = errorBox();
  const save = async (path, body) => { try { await api(path, { method: "PUT", body }); await redraw(); } catch (err) { fail(msg, err.message); } };
  const two = input.people.length === 2;
  const joint = h("select", { "aria-label": "Veranlagung", onchange: () => save(`/planning/tax-year/${ui.year}`, { joint: joint.value === "1" }) },
    h("option", { value: "1", selected: input.joint }, "gemeinsam"), h("option", { value: "0", selected: !input.joint }, "getrennt (einzeln)"));
  const other = two ? simulate({ ...input, joint: !input.joint }) : null;
  const row = (label, value, note = null, strong = false) => h("div", { class: `item-line ${strong ? "work-total" : ""}` },
    h("div", { class: "item-main" }, h(strong ? "strong" : "span", {}, label), h("strong", { class: "amt" }, value)), note ? h("small", { class: "quiet" }, note) : null);
  const full = (eur) => `${Math.round(eur).toLocaleString("de-DE")} €`;
  const classes = input.people.map((p) => p.cls).sort().join();
  const odd = two && !["4,4", "3,5"].includes(classes) && classes !== "1,1";
  const noGross = input.people.filter((p) => !p.gross).map((p) => p.name);
  return h("details", { class: "item-group sim-box", open: true },
    h("summary", {}, h("strong", {}, `Simulation ${ui.year}`), h("span", { class: "amt" }, `${refundWord(sim.refund)} ${euroRound(sim.refund)}`)),
    h("div", { class: "plan-form" }, two ? field("Veranlagung", joint) : null,
      input.people.map((p) => {
        const cls = h("select", { "aria-label": `Steuerklasse ${p.name}`, onchange: () => save(`/planning/work/${p.id}/${ui.year}`, { tax_class: Number(cls.value) }) },
          Object.entries(TAX_CLASSES).map(([k, l]) => h("option", { value: k, selected: Number(k) === p.cls }, l)));
        return field(`Steuerklasse ${p.name}`, cls);
      })),
    odd ? h("p", { class: "quiet" }, "Hinweis: Ehepaare haben sonst IV/IV oder III/V.") : null,
    noGross.length ? h("p", { class: "quiet" }, `Ohne Bruttogehalt ${ui.year}: ${noGross.join(", ")}. Bitte im Reiter „Einnahmen“ eintragen.`) : null,
    sim.people.map((p) => {
      const { settings, slips } = data.work.persons[p.id];
      const edit = h("div", { hidden: true });
      const fill = () => {
        if (p.from === "bescheinigung") return h("p", { class: "quiet" }, "Werte aus der Lohnsteuerbescheinigung. Ändern oder löschen: unten unter „Lohnsteuerbescheinigung“ antippen.");
        if (p.from === "hochrechnung") return h("p", { class: "quiet" }, `${ui.year} ist noch nicht abgeschlossen, deshalb rechnet die App hoch. `
          + "Jeder Verdienstnachweis (Reiter „Einnahmen“) mit Lohnsteuer macht die Zahl genauer. Nach Jahresende zählt die Lohnsteuerbescheinigung.");
        const wage = euroInput(settings.wage_cents, "Bruttoarbeitslohn"), tax = euroInput(settings.withheld_cents, "Einbehaltene Lohnsteuer");
        return h("form", { class: "receipt-review plan-form", onsubmit: (ev) => {
          ev.preventDefault();
          const g = parseEuro(wage.value), t = parseEuro(tax.value);
          if (Number.isNaN(g) || Number.isNaN(t) || g < 0 || t < 0) return fail(msg, "Bitte die Beträge prüfen.");
          if (g != null && t == null) return fail(msg, "Bitte auch die Lohnsteuer (Zeile 4) eintragen.");
          save(`/planning/work/${p.id}/${ui.year}`, { wage_cents: g, withheld_cents: t });
        } }, field("Bruttoarbeitslohn", wage, "Zeile 3 der Lohnsteuerbescheinigung; leer = aus „Einnahmen“"),
          field("Einbehaltene Lohnsteuer", tax, "Zeile 4; leer = Schätzung der App"),
          h("div", { class: "actions left" }, h("button", { class: "btn small" }, "Speichern")));
      };
      const missing = p.from === "bescheinigung" || p.from === "hand" ? 0 : slips.filter((s) => s.tax_cents == null).length;
      const months = (n) => `${n} ${n === 1 ? "Monat" : "Monate"}`;
      const base = p.projection && p.from !== "hand" ? [p.projection.taxMonths ? `Lohnsteuer für ${months(p.projection.taxMonths)} laut Nachweis` : "Lohnsteuer aus dem Brutto geschätzt",
        p.projection.planned ? `${months(p.projection.planned)} hochgerechnet` : null, p.projection.months < 12 ? `Gehalt für ${months(p.projection.months)}` : null] : [];
      return h("div", { class: "item-line tax-line" },
        h("button", { type: "button", class: "expense-tap", onclick: () => { edit.hidden = !edit.hidden; if (!edit.hidden) edit.replaceChildren(fill()); } },
          h("span", { class: "what" }, `Lohnsteuer ${p.name}`, h("span", { class: "tag" },
            { bescheinigung: "Bescheinigung", hand: "eingetragen", hochrechnung: "Hochrechnung", schaetzung: "geschätzt" }[p.from])), h("strong", { class: "amt" }, full(p.withheld))),
        h("small", { class: "quiet" }, [`Klasse ${TAX_CLASSES[p.cls]}`, `Brutto ${full(p.gross)}`, ...base, p.from === "schaetzung" ? "antippen für die Werte der Bescheinigung" : null].filter(Boolean).join(" · ")),
        missing ? h("button", { type: "button", class: "btn secondary small tax-add", onclick: async (ev) => {
          const btn = ev.currentTarget;
          btn.disabled = true;
          const { found, failed } = await readMissingTax(ui.year, p.id, (i, n) => { btn.textContent = `Nachweis ${i} von ${n} wird gelesen …`; });
          if (failed) ui.notice = `Lohnsteuer in ${found} Nachweis${found === 1 ? "" : "en"} gefunden, in ${failed} nicht. Dort bitte im Reiter „Einnahmen“ von Hand eintragen.`;
          await redraw();
        } }, `Lohnsteuer aus ${missing} gespeicherten Nachweis${missing === 1 ? "" : "en"} lesen`) : null, edit);
    }),
    sim.parts.flatMap((part) => {
      const who = sim.parts.length > 1 ? ` ${sim.people.find((p) => p.id === part.ids[0]).name}` : "";
      return [row(`Einkommensteuer im Jahr${who}`, `− ${full(part.tax)}`, `zu versteuern ${full(part.taxable)}${part.kidsBetter ? " · mit Kinderfreibetrag statt Kindergeld" : ""}`),
        row(`${refundWord(part.refund)}${who}`, euroRound(part.refund), null, true)];
    }),
    sim.parts.length > 1 ? row("Zusammen", `${refundWord(sim.refund)} ${euroRound(sim.refund)}`, null, true) : null,
    other ? h("p", { class: "quiet" }, `Zum Vergleich ${input.joint ? "getrennt" : "gemeinsam"} veranlagt: ${refundWord(other.refund)} ${euroRound(other.refund)}.`) : null,
    msg,
    h("details", { class: "sim-notes" }, h("summary", {}, "Was die App annimmt"),
      h("p", { class: "quiet" }, "Lohnsteuer minus Einkommensteuer des Jahres. Im laufenden Jahr rechnet die App aus Gehältern und Verdienstnachweisen hoch, danach zählt die Lohnsteuerbescheinigung. Renten- und Krankenversicherung pauschal vom Brutto geschätzt (eine private Krankenversicherung kann abweichen). "
        + "Werbungskosten zählen über 1.230 € je Person, Kinderbetreuung zu 80 % bis 4.800 € je Kind, außergewöhnliche Belastungen erst über dem Eigenanteil, haushaltsnahe Leistungen zu 20 %. "
        + "Versicherungen und Riester zählen nicht mit: Der Höchstbetrag ist durch die Krankenversicherung meist ausgeschöpft, bei Riester kommt es auf die Zulagen an. "
        + `Eine Schätzung, keine Steuerberatung.${ui.year !== taxYear(ui.year) ? ` Für ${ui.year} rechnet sie vorläufig mit den Werten von ${taxYear(ui.year)}.` : ""}`)));
}

/** Einzelne Werbungskosten, Sonderausgaben usw., die keine Ausgabe und keine Fixkosten sind (z. B. Zinsen Studienkredit). */
function extraTaxForm({ data, redraw }, profile, e, onCancel) {
  const name = h("input", { value: e?.name ?? "", placeholder: "z. B. Zinsen Studienkredit", "aria-label": "Bezeichnung", maxlength: 120 });
  const amount = euroInput(e?.cents ?? null, "Betrag im Jahr");
  const kind = h("select", { "aria-label": "Steuerart" }, Object.entries(TAX_KINDS).map(([k, l]) => h("option", { value: k, selected: k === (e?.kind ?? "werbung") }, l)));
  // Zinsen des Jahres aus dem Tilgungsplan der Studien- und Bildungskredite dieser Person übernehmen
  const loans = e ? [] : data.loans.filter((l) => /studi|bildung/i.test(l.name)
    && !data.profiles.some((p) => p.id !== profile.id && l.name.toLowerCase().includes(p.name.toLowerCase())))
    .map((l) => ({ name: `Zinsen ${l.name}`, cents: loanInterest(l, ui.year) })).filter((l) => l.cents > 0);
  const msg = errorBox();
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const cents = parseEuro(amount.value);
    if (!name.value.trim() || !cents || Number.isNaN(cents) || cents < 0) return fail(msg, "Bitte Bezeichnung und Betrag eintragen.");
    try {
      await api(e ? `/planning/tax-extras/${e.id}` : "/planning/tax-extras", { method: e ? "PATCH" : "POST",
        body: { profile_id: profile.id, year: ui.year, name: name.value.trim(), kind: kind.value, amount_cents: cents } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    loans.length ? h("div", { class: "field" }, h("span", {}, "Aus „Schulden“ übernehmen"), h("div", { class: "chips" }, loans.map((l) =>
      h("button", { type: "button", class: "chip", onclick: () => { name.value = l.name; amount.value = euroIn(l.cents); } }, `${l.name}: ${fullEuro(l.cents)}`))),
      h("small", { class: "quiet" }, "laut Tilgungsplan der App; genauer ist die Zinsbescheinigung der Bank")) : null,
    field("Bezeichnung", name), field(`Betrag ${ui.year}`, amount, "€, nur was steuerlich zählt (bei Krediten die Zinsen, nicht die Tilgung)"),
    field("Steuerart", kind, "Studienkredit: Zinsen fürs Zweitstudium (z. B. Master) oder nach einer Ausbildung sind Werbungskosten, fürs Erststudium Sonderausgaben (höchstens 6.000 €)"), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen"),
      e ? confirmButton("Löschen", "Eintrag löschen?", async () => { await api(`/planning/tax-extras/${e.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary") : null));
}

/** Zinsen eines Kredits in einem Kalenderjahr aus dem Tilgungsplan (interest_cents läuft dort auf). */
function loanInterest(loan, year) {
  const until = (date) => (loan.schedule ?? []).filter((p) => p.date <= date).at(-1)?.interest_cents ?? 0;
  return until(`${year}-12-31`) - until(`${year - 1}-12-31`);
}

/** Analysen: mögliche Werbungskosten und Sonderausgaben je Person (weitere Steuerarten nur, wenn es welche gibt). */
function taxChart(data) {
  const people = taxPeople(data);
  const kinds = Object.keys(TAX_KINDS).filter((k) => k === "werbung" || k === "sonder" || people.some((x) => taxSum(x.entries, k)));
  if (!people.some((x) => kinds.some((k) => taxSum(x.entries, k)))) {
    return h("p", { class: "quiet" }, `Mögliche Werbungskosten und Sonderausgaben ${ui.year}: noch keine zugeordneten Beträge mit Haken „Steuererklärung“.`);
  }
  return stackedColumns({ title: `Mögliche Werbungskosten und Sonderausgaben ${ui.year}`,
    note: "Arbeitstage, Dienstreisen und alles mit Haken „Steuererklärung“, volle Beträge", labels: people.map((x) => x.profile.name),
    stacks: kinds.map((k) => [{ name: TAX_KINDS[k], cls: TAX_CLS[k], values: people.map((x) => taxSum(x.entries, k)) }]) });
}

/** Reiter „Gesundheit“ (gesundheit.js) mit Steuer-Simulation, Hochladen und Belegen aus der übrigen App. */
async function healthTab(root, ctx) {
  const { data, redraw } = ctx;
  const profiles = await load("/profiles");   // mit Bildern für „Für:“
  const input = data.work ? taxInput(data) : null;
  const kitchen = !!document.querySelector(".plan-k");
  healthView(root, ctx, { year: ui.year, input, sim: input?.people.length ? simulate(input) : null, tile, kitchen, showReceipt, profiles,
    uploadBox: () => {
      const cats = data.expense_categories.filter((c) => c.health);
      return cats.length ? receiptBox(cats, profiles, async (saved) => {
        ui.notice = "✓ Rechnung gespeichert, sie steht auch in den Ausgaben.";
        ui.year = Number((saved.treated_on ?? saved.spent_on).slice(0, 4));
        await redraw();
      }, { label: "📷 Rechnung fotografieren" }) : h("p", { class: "quiet" }, "Für Arztrechnungen bitte zuerst unter ⚙️ Einstellungen eine Kategorie „Medizinische Leistungen“ oder „Arzneimittel“ anlegen.");
    },
    saved: async (year, text) => { ui.notice = text; ui.year = year; await redraw(); },
    readReceipt: async (receipt, onProgress) => {
      const res = await fetch(receipt.url, { credentials: "same-origin" });
      if (!res.ok) throw new Error(`Beleg nicht lesbar (Fehler ${res.status})`);
      const blob = await res.blob();
      return isPdf(blob) ? (await readPdf(blob, onProgress)).text : recognize(blob, onProgress, "Rechnung");
    } });
}

function taxView(root, ctx) {
  const { data } = ctx;
  const people = taxPeople(data);
  const all = people.flatMap((x) => x.entries);
  const input = data.work ? taxInput(data) : null;
  const sim = input?.people.length ? simulate(input) : null;
  const open = new Set(all.filter((e) => !e.kind).map((e) => `${e.source}-${e.id}`)).size;
  const planned = (data.tax ?? []).reduce((s, e) => s + e.planned_cents, 0);
  root.append(
    h("p", { class: "quiet intro" }, "Alles mit dem Haken „Steuererklärung“: Ausgaben, Fixkosten und Termine des Jahres. Eintrag antippen, um die Steuerart zu ändern. "
      + "Es sind die vollen Beträge; was das Finanzamt davon ungefähr anerkennt, berücksichtigt erst die Steuer-Simulation."),
    taxfixBox(data.taxfix, ui.year) ?? "",
    h("div", { class: "stats" }, Object.entries(TAX_KINDS).filter(([k]) => k === "werbung" || k === "sonder" || all.some((e) => e.kind === k))
      .map(([k, label]) => tile(`${label} ${ui.year}`, fullEuro(taxSum(all, k)))),
      sim ? tile(`${refundWord(sim.refund)} ${ui.year}`, euroRound(sim.refund), "Simulation, siehe unten", sim.refund >= 0 ? "good" : "bad") : null,
      open ? tile("Noch zuordnen", String(open), open === 1 ? "Eintrag ohne Steuerart" : "Einträge ohne Steuerart") : null),
    planned ? h("p", { class: "quiet" }, `Darin ${fullEuro(planned)} Fixkosten, die ${ui.year} erst noch abgebucht werden.`) : "",
    data.profiles.some((p) => p.role !== "parent") ? h("label", { class: "check tax-kids" }, h("input", { type: "checkbox", checked: ui.taxKidsApart, onchange: (ev) => {
      ui.taxKidsApart = ev.target.checked;
      try { localStorage.setItem(TAX_KIDS_KEY, ui.taxKidsApart ? "1" : "0"); } catch { /* nur bis zum Neuladen */ }
      ctx.go();
    } }), "Kinder einzeln zeigen (sonst je zur Hälfte bei den Eltern)") : "");
  if (!all.length && !data.work) {
    root.append(h("p", { class: "quiet" }, `Für ${ui.year} ist noch nichts angehakt. Den Haken „Steuererklärung“ gibt es bei Ausgaben, bei Terminen und hier in den Fixkosten.`));
    return;
  }
  if (sim) {
    const over = ui.year < Number(data.today.slice(0, 4));
    root.append(simulationBox(ctx, input, sim), h("details", { class: "item-group cert-box", open: over && input.people.some((p) => p.from !== "bescheinigung") },
      h("summary", {}, h("strong", {}, "Lohnsteuerbescheinigung"), h("span", { class: "amt" }, `${input.people.filter((p) => p.from === "bescheinigung").length} von ${input.people.length}`)),
      payslipBox(ctx, ui.year, { certificate: true })));
  }
  for (const { profile, entries, work } of people) {
    root.append(h("h2", {}, profile.name));
    if (work) {
      const sum = taxSum(entries, "werbung"), missing = ALLOWANCE * 100 - sum;
      // Wirkung der Werbungskosten dieser Person: Ergebnis mit und ohne sie
      const gain = sim.refund - simulate({ ...input, people: input.people.map((p) => (p.id === profile.id ? { ...p, werbung: 0 } : p)) }).refund;
      const extraBox = h("div", { hidden: true });
      root.append(h("div", { class: "stats" }, tile("Werbungskosten", fullEuro(sum), missing > 0 ? `noch ${fullEuro(missing)} bis über den Pauschbetrag` : `${fullEuro(-missing)} über dem Pauschbetrag`),
        tile("Erstattung dadurch", euroRound(gain), missing >= 0 ? "Pauschbetrag gilt schon ohne Nachweis" : "Anteil der Werbungskosten")),
      workBox(ctx, profile, work),
      h("button", { type: "button", class: "btn secondary small tax-add", onclick: () => {
        extraBox.hidden = !extraBox.hidden;
        if (!extraBox.hidden) extraBox.replaceChildren(extraTaxForm(ctx, profile, null, () => { extraBox.hidden = true; }));
      } }, "＋ Einzelne Werbungskosten / Sonderausgaben"), extraBox);
    }
    if (!entries.length) { root.append(h("p", { class: "quiet" }, "Keine Einträge.")); continue; }
    root.append(h("div", { class: "item-groups" }, [null, ...Object.keys(TAX_KINDS)].map((kind) => {
      const list = entries.filter((e) => e.kind === kind);
      if (!list.length) return null;
      return h("details", { class: "item-group", open: true },
        h("summary", {}, h("strong", {}, kind ? TAX_KINDS[kind] : "Noch zuordnen"),
          h("span", { class: "amt" }, list.some((e) => e.cents !== null) ? fullEuro(taxSum(list, kind)) : `${list.length} ${list.length === 1 ? "Termin" : "Termine"}`)),
        list.map((e) => taxLine(ctx, e)));
    })));
  }
}

const PART_HINT = { haushalt: "Arbeitslohn mit Mehrwertsteuer laut Rechnung, ohne Material", sonder: "Bei der Kinderbetreuung ohne Essensgeld", werbung: "z. B. der beruflich genutzte Anteil" };

function taxLine(ctx, e) {
  const { data, redraw } = ctx;
  if (e.source === "work") {
    return h("div", { class: "item-line tax-line" }, h("div", { class: "item-main" }, h("span", {}, e.name, h("span", { class: "tag" }, "berechnet")), h("strong", { class: "amt" }, fullEuro(e.share))),
      h("small", { class: "quiet" }, e.note));
  }
  const edit = h("div", { hidden: true });
  const names = Object.keys(e.persons).map((pid) => data.profiles.find((p) => p.id === Number(pid))?.name).filter(Boolean);
  const info = [e.date ? de(e.date) : e.source === "manual" ? `im Jahr ${ui.year}` : INTERVALS[e.interval], e.source === "expense" && e.category !== e.name ? e.category : null,
    e.part_cents != null ? `zählt mit ${fullEuro(e.part_cents)} von ${fullEuro(e.full_cents)}` : null,
    e.cents !== null && e.share !== e.cents ? `Anteil von ${fullEuro(e.cents)}` : null,
    e.skip ? "zählt nicht, steckt in der Entfernungspauschale" : null,
    e.kind === "sonder" && specialRule(e) === "nein" ? "in der Simulation nicht gezählt" : null,
    e.source === "event" && e.kind === "belastung" && e.cents === null ? "keine Kilometer in der Notiz" : null,
    e.source === "item" && names.length === data.profiles.length ? null : `für ${names.join(", ")}`, e.note].filter(Boolean).join(" · ");
  const toggle = () => {
    edit.hidden = !edit.hidden;
    if (edit.hidden) return;
    if (e.source === "manual") {
      const profile = data.profiles.find((p) => String(p.id) === Object.keys(e.persons)[0]);
      edit.replaceChildren(extraTaxForm(ctx, profile, e, () => { edit.hidden = true; }));
      return;
    }
    const msg = errorBox();
    const select = h("select", { "aria-label": `Steuerart für ${e.name}`, onchange: async () => {
      try {
        await api("/planning/tax", { method: "PUT", body: { source: e.source, id: e.id, kind: select.value || null } });
        await redraw();
      } catch (err) { fail(msg, err.message); }
    } }, h("option", { value: "", selected: e.kind_auto }, `Vorschlag der App${e.kind_auto ? ` (${e.kind ? TAX_KINDS[e.kind] : "keiner"})` : ""}`),
      Object.entries(TAX_KINDS).map(([k, l]) => h("option", { value: k, selected: !e.kind_auto && e.kind === k }, l)));
    // Nur ein Teil zählt (Arbeitslohn, Kita ohne Essensgeld, beruflicher Anteil); bei Arztrechnungen regelt das die Erstattung
    const part = e.source !== "event" && !e.health && e.full_cents > 0 ? euroInput(e.part_cents, "Davon zählt für die Steuer") : null;
    edit.replaceChildren(h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
      ev.preventDefault();
      const cents = parseEuro(part?.value);
      if (Number.isNaN(cents) || cents < 0 || cents > e.full_cents) return fail(msg, `Bitte einen Betrag bis ${fullEuro(e.full_cents)} eintragen.`);
      try {
        await api("/planning/tax-part", { method: "PUT", body: { source: e.source, id: e.id, year: ui.year, part_cents: cents } });
        await redraw();
      } catch (err) { fail(msg, err.message); }
    } }, field("Steuerart", select), part ? field(`Davon zählt für die Steuer ${ui.year}`, part, `leer = alles (${fullEuro(e.full_cents)}). ${PART_HINT[e.kind] ?? ""}`) : null,
      e.source === "event" && e.kind === "belastung" ? h("p", { class: "quiet" }, "Fahrtkosten: im Kalender die einfache Strecke in die Notiz schreiben, z. B. „4 km“. Gezählt werden Hin- und Rückweg mit 0,30 € je km.") : null, msg,
      part ? h("div", { class: "actions left" }, h("button", { class: "btn small" }, "Speichern")) : null));
  };
  return h("div", { class: "item-line tax-line" },
    h("button", { type: "button", class: "expense-tap", onclick: toggle },
      h("span", { class: "what" }, soft(e.name), h("span", { class: "tag" }, { item: "Fixkosten", expense: "Ausgabe", event: "Termin", manual: "einzeln" }[e.source])),
      e.cents !== null ? h("strong", { class: "amt" }, fullEuro(e.share)) : null),
    h("small", { class: "quiet" }, info), edit);
}

// ---------- Fixkosten (feste Ausgaben) ----------

function itemsView(root, ctx) {
  const { data } = ctx;
  const addBox = h("div", { hidden: true });
  const expenses = data.items.filter((it) => it.kind !== "income");
  root.append(
    h("p", { class: "quiet intro" }, "Feste Ausgaben mit Aufschlüsselung auf die Personen. Vierteljährliche, halbjährliche und jährliche Beträge zählen mit Abbuchungsdatum voll im Monat der Abbuchung, ohne Datum anteilig je Monat. "
      + "Der Posten mit „alle erfassten Ausgaben“ nimmt jeden Monat alles, was in „Ausgaben“ erfasst ist (egal welche Kategorie), für die Zukunft den Plan. "
      + "Feste Einnahmen wie Kindergeld stehen im Reiter „Einnahmen“."),
    h("button", { class: "btn", onclick: () => { addBox.hidden = !addBox.hidden; if (!addBox.hidden) addBox.replaceChildren(itemForm(ctx, null, () => { addBox.hidden = true; })); } }, "＋ Fixkosten"),
    addBox);
  const byCat = new Map();
  for (const it of expenses) {
    if (!byCat.has(it.category)) byCat.set(it.category, []);
    byCat.get(it.category).push(it);
  }
  for (const [catName, items] of byCat) {
    root.append(h("h2", {}, catName), h("div", { class: "list" }, items.map((it) => itemRow(ctx, it))));
  }
  if (!expenses.length) root.append(h("p", { class: "quiet" }, "Noch keine Fixkosten. Die Werte aus der Excel-Datei lassen sich mit backend/bin/budgetplanung-import.php einlesen."));
}

/** Feste Einnahmen (z. B. Kindergeld): im Reiter „Einnahmen“, gleiche Aufteilung wie die Fixkosten. */
function fixedIncomeBox(ctx) {
  const list = ctx.data.items.filter((it) => it.kind === "income");
  const addBox = h("div", { hidden: true });
  return h("div", {},
    h("h2", {}, "Feste Einnahmen"),
    h("p", { class: "quiet intro" }, "Regelmäßige Einnahmen außer dem Gehalt, z. B. Kindergeld, mit Aufteilung auf die Personen."),
    list.length ? h("div", { class: "list" }, list.map((it) => itemRow(ctx, it))) : h("p", { class: "quiet" }, "Noch keine festen Einnahmen."),
    h("button", { class: "btn secondary", onclick: () => { addBox.hidden = !addBox.hidden; if (!addBox.hidden) addBox.replaceChildren(itemForm(ctx, null, () => { addBox.hidden = true; }, "income")); } }, "＋ Feste Einnahme"),
    addBox);
}

/** Weiche Trennstellen an Wortfugen langer Namen (z. B. Berufsunfähigkeits-versicherung), damit sie am Smartphone sauber umbrechen. */
const soft = (name) => String(name)
  .replace(/(keits|heits|ungs|schafts|tions|tags|jahres|monats)(?=[a-zäöüß]{5,})/gi, "$1\u00AD")
  .replace(/([a-zäöüß]{4})(versicherung|vorsorge|beitrag|vertrag)/g, "$1\u00AD$2");
const todayIso = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`; };
const perPersonSplit = (split) => split === "person" || split === "ausgaben";
/** Betrag eines Postens, der im Monat ym gilt: letzte Änderung „wirksam ab“ bis zu diesem Monat, sonst der Grundbetrag. */
function amountAt(it, ym) {
  let v = { amount_cents: it.amount_cents, amounts: it.amounts };
  for (const c of it.changes ?? []) {
    if (c.valid_from.slice(0, 7) > ym) break;
    v = { amount_cents: c.amount_cents, amounts: c.amounts };
  }
  return v;
}
const changeSum = (split, v) => (perPersonSplit(split) ? Object.values(v.amounts).reduce((a, b) => a + b, 0) : v.amount_cents);

function itemRow(ctx, it) {
  const { names, data } = ctx;
  const edit = h("div", { hidden: true });
  const now = todayIso().slice(0, 7);
  const cur = amountAt(it, now);
  const next = (it.changes ?? []).find((c) => c.valid_from.slice(0, 7) > now);
  const perMonth = changeSum(it.split, cur);
  const who = perPersonSplit(it.split)
    ? Object.entries(cur.amounts).map(([pid, c]) => `${names[pid]} ${fullEuro(c)}`).join(" · ")
    : it.split === "auswahl" ? `${it.persons.map((p) => names[p]).join(", ")} je ${fullEuro(Math.round(cur.amount_cents / it.persons.length))}`
      : `je Person ${fullEuro(Math.round(cur.amount_cents / data.profiles.filter((p) => it.split === "alle" || p.role === "parent").length))}`;
  const loan = it.loan_id ? data.loans.find((l) => l.id === it.loan_id) : null;
  return h("div", { class: "row" }, h("div", { class: "main" },
    h("button", { type: "button", class: "expense-tap", onclick: () => {
      edit.hidden = !edit.hidden;
      if (edit.hidden) return;
      edit.replaceChildren(it.loan_id
        ? h("div", { class: "receipt-review" },
          h("p", {}, `Diese Rate kommt automatisch aus dem Kredit „${loan?.name ?? "?"}“: Monatsrate, Person und Laufzeit änderst du im Reiter „Schulden“. Sie zählt bis zur letzten Rate${loan && loan.kind !== "kredit" ? "; eingetragene Rückzahlungen eines Monats ersetzen dort die Monatsrate" : ""}.`),
          h("div", { class: "actions left" },
            h("button", { type: "button", class: "btn", onclick: () => { ui.tab = "kredite"; ctx.go(); } }, "🏦 Zu den Schulden"),
            h("button", { type: "button", class: "btn secondary", onclick: () => { edit.hidden = true; } }, "Schließen")))
        : itemForm(ctx, it, () => { edit.hidden = true; }));
    } },
      h("span", { class: "what" }, h("strong", {}, soft(it.name)), h("span", { class: "tag" }, SPLITS[it.split]),
        it.interval !== "monat" ? h("span", { class: "tag" }, INTERVALS[it.interval]) : null,
        it.due_date ? h("span", { class: "tag" }, dateIcon(it.due_date), ` ${it.interval === "jahr3" ? `alle 3 Jahre ab ${de(it.due_date)}` : dueDates({ quartal: 3, halbjahr: 6, jahr: 12 }[it.interval] ?? 12, ...it.due_date.slice(-5).split("-").map(Number).reverse())}`) : null,
        loan ? h("span", { class: "tag" }, "🏦 aus Schulden") : null,
        it.tax ? h("span", { class: "tag tax" }, "Steuer") : null,
        next ? h("span", { class: "tag change-tag" }, `ab ${de(next.valid_from)}: ${fullEuro(changeSum(it.split, next))}`) : null),
      h("strong", { class: "amt" }, fullEuro(perMonth))),
    h("div", { class: "meta" }, who, it.from_month || it.to_month ? ` · ${it.from_month ?? "…"} bis ${it.to_month ?? "…"}` : "", it.note ? ` · ${it.note}` : ""),
    edit));
}

function itemForm({ data, redraw }, it, onCancel, newKind = "expense") {
  const v = it ?? { name: "", kind: newKind, category: newKind === "income" ? "Einkommen" : (data.categories[0] ?? "Divers"), split: "alle", interval: "monat", amount_cents: 0, amounts: {}, persons: [], expense_categories: [], loan_id: null, from_month: "", to_month: "", note: "" };
  const name = h("input", { value: v.name, "aria-label": "Bezeichnung" });
  // Art steht fest: Fixkosten sind Ausgaben, feste Einnahmen werden im Reiter „Einnahmen“ angelegt
  const kind = { value: v.kind === "income" ? "income" : "expense" };
  const cats = [...new Set([...data.categories, ...data.items.filter((i) => i.kind !== "income").map((i) => i.category)])].filter((c) => c !== "Einkommen" && (c !== "Schuldentilgung" || c === v.category));
  // Schuldentilgung kommt aus den Krediten: neue Fixkosten nicht dort einordnen
  const category = h("select", {}, cats.map((c) => h("option", { value: c, selected: c === v.category }, c)));
  const split = h("select", {}, Object.entries(SPLITS).map(([k, l]) => h("option", { value: k, selected: k === v.split }, l)));
  const interval = h("select", {}, Object.entries(INTERVALS).map(([k, l]) => h("option", { value: k, selected: k === v.interval }, l)));
  const amount = euroInput(v.amount_cents, "Betrag");
  const perPerson = Object.fromEntries(data.profiles.map((p) => [p.id, euroInput(v.amounts[p.id] ?? null, p.name)]));
  const checks = Object.fromEntries(data.profiles.map((p) => [p.id, h("input", { type: "checkbox", checked: v.persons.includes(p.id) })]));
  const from = monthIn(v.from_month, "ab Monat");
  const to = monthIn(v.to_month, "bis Monat");
  const note = h("input", { value: v.note ?? "", "aria-label": "Notiz" });
  const firstChange = it?.changes?.[0];
  const until = firstChange ? (() => { const d = new Date(`${firstChange.valid_from}T12:00`); d.setDate(d.getDate() - 1); return dateDe(d); })() : null;
  const amountRow = field("Betrag", amount, until ? `gesamt je Rhythmus, gilt bis ${until}, danach siehe „Betrag ändert sich“` : "gesamt je Rhythmus");
  // Abbuchung (nur vierteljährlich/halbjährlich/jährlich): Tag + Monat, danach läuft der Rhythmus von selbst weiter
  const [dueM, dueD] = v.due_date ? v.due_date.slice(-5).split("-").map(Number) : [0, 0];
  const dueY = v.due_date?.length === 10 ? Number(v.due_date.slice(0, 4)) : new Date().getFullYear();
  const dueYear = h("select", { "aria-label": "Abbuchung Jahr" },
    Array.from({ length: 12 }, (_, i) => new Date().getFullYear() - 8 + i).map((y) => h("option", { value: y, selected: y === dueY }, String(y))));
  const dueDay = h("select", { "aria-label": "Abbuchung Tag" }, h("option", { value: "" }, "Tag"),
    Array.from({ length: 31 }, (_, i) => h("option", { value: i + 1, selected: i + 1 === dueD }, `${String(i + 1).padStart(2, "0")}.`)));
  const dueMonth = h("select", { "aria-label": "Abbuchung Monat" }, h("option", { value: "" }, "Monat"),
    MONTHS.map((m, i) => h("option", { value: i + 1, selected: i + 1 === dueM }, m)));
  const dueHint = h("small", { class: "quiet" });
  const dueRow = h("div", { class: "field" }, h("span", {}, "Abbuchung am"), h("div", { class: "due-field" }, dueDay, dueMonth, dueYear), dueHint);
  const syncDue = () => {
    dueRow.hidden = interval.value === "monat";
    const n = { quartal: 3, halbjahr: 6, jahr: 12 }[interval.value];
    const d = Number(dueDay.value), m = Number(dueMonth.value);
    dueYear.hidden = interval.value !== "jahr3";
    dueHint.textContent = !d || !m
      ? "Ohne Datum wird der Betrag gleichmäßig auf die Monate verteilt."
      : interval.value === "jahr3" ? `Voller Betrag am ${String(d).padStart(2, "0")}.${String(m).padStart(2, "0")}.${dueYear.value}, danach alle 3 Jahre`
        : `Voller Betrag jeweils am ${dueDates(n, d, m)}`;
  };
  for (const el of [interval, dueDay, dueMonth, dueYear]) el.addEventListener("change", syncDue);
  syncDue();
  const personRows = h("div", { class: "person-amounts" }, until ? h("p", { class: "quiet" }, `Beträge gelten bis ${until}, danach siehe „Betrag ändert sich“.`) : null,
    data.profiles.map((p) => field(p.name, perPerson[p.id])));
  const pickRow = h("div", { class: "chips" }, data.profiles.map((p) => h("label", { class: "check" }, checks[p.id], p.name)));
  const catRow = h("p", { class: "quiet" }, "Nimmt alle in „Ausgaben“ erfassten Beträge, egal welche Kategorie. Die Beträge je Person oben sind der Plan für Monate ohne erfasste Ausgaben.");
  // Haken „Steuererklärung“ (nicht bei Einnahmen und dem Posten der erfassten Ausgaben, die haben eigene Haken)
  const tax = h("input", { type: "checkbox", checked: !!v.tax });
  const taxKind = h("select", {}, h("option", { value: "" }, "Vorschlag der App"),
    Object.entries(TAX_KINDS).map(([k, l]) => h("option", { value: k, selected: k === v.tax_kind }, l)));
  const taxLabel = h("label", { class: "check tax-check" }, tax, "Steuererklärung");
  const taxKindRow = field("Steuerart", taxKind);
  const sync = () => {
    const s = split.value;
    taxLabel.hidden = v.kind === "income" || s === "ausgaben";
    taxKindRow.hidden = taxLabel.hidden || !tax.checked;
    amountRow.hidden = s === "person" || s === "ausgaben";
    personRows.hidden = !(s === "person" || s === "ausgaben");
    pickRow.hidden = s !== "auswahl";
    catRow.hidden = s !== "ausgaben";
  };
  const catField = field("Kostenart", category);
  catField.hidden = kind.value === "income";
  split.addEventListener("change", sync);
  tax.addEventListener("change", sync);
  sync();
  const msg = errorBox();
  const save = async (ev) => {
    ev.preventDefault();
    const amounts = {};
    for (const [pid, inp] of Object.entries(perPerson)) { const c = parseEuro(inp.value); if (c) amounts[pid] = c; }
    const body = { name: name.value.trim(), kind: kind.value, category: kind.value === "income" ? (v.kind === "income" ? v.category : "Einkommen") : category.value, split: split.value, interval: interval.value,
      due_date: interval.value !== "monat" && dueDay.value && dueMonth.value ? `${dueDay.value}.${dueMonth.value}.${interval.value === "jahr3" ? dueYear.value : ""}` : null,
      amount_cents: parseEuro(amount.value) ?? 0, amounts,
      persons: Object.entries(checks).filter(([, c]) => c.checked).map(([pid]) => Number(pid)),
      expense_categories: [],
      from_month: from.value || null, to_month: to.value || null, note: note.value, tax: tax.checked, tax_kind: taxKind.value || null };
    if (Number.isNaN(body.amount_cents) || Object.values(amounts).some(Number.isNaN)) return fail(msg, "Bitte die Beträge prüfen.");
    try {
      await api(it ? `/planning/items/${it.id}` : "/planning/items", { method: it ? "PATCH" : "POST", body });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  };
  const form = h("form", { class: "receipt-review plan-form", onsubmit: save },
    field("Bezeichnung", name), catField, field("Aufteilung", split), field("Rhythmus", interval), dueRow,
    amountRow, personRows, pickRow, catRow,
    field("ab", from), field("bis", to), field("Notiz", note), taxLabel, taxKindRow, msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen"),
      it ? confirmButton("Löschen", `${v.kind === "income" ? "Einnahme" : "Fixkosten"} löschen?`, async () => { await api(`/planning/items/${it.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary") : null));
  // Betragsänderungen mit eigenem Speichern-Knopf, außerhalb des Formulars (Enter speichert sie nicht mit dem Posten)
  return it ? h("div", { class: "plan-item-edit" }, form, changesBox({ data, redraw }, it, split)) : form;
}

/** Betragsänderungen „wirksam ab“: bis zum Monat davor gilt der alte Betrag, ab dem Monat des Datums der neue. */
function changesBox({ data, redraw }, it, splitSel) {
  // folgt der Aufteilung oben im Formular (auch vor dem Speichern): „je Person“ zeigt Beträge je Person, sonst einen Gesamtbetrag
  const byPerson = () => perPersonSplit(splitSel?.value ?? it.split);
  const list = it.changes ?? [];
  const date = dateIn("", "Änderung wirksam ab");
  const amount = euroInput(null, "Neuer Betrag");
  const perPerson = Object.fromEntries(data.profiles.map((p) => [p.id, euroInput(amountAt(it, "9999-12").amounts[p.id] ?? null, p.name)]));
  const personRows = h("div", { class: "person-amounts" }, data.profiles.map((p) => field(p.name, perPerson[p.id])));
  const amountRow = field("Neuer Betrag", amount, "gesamt je Rhythmus");
  const sync = () => { personRows.hidden = !byPerson(); amountRow.hidden = byPerson(); };
  splitSel?.addEventListener("change", sync);
  sync();
  const msg = errorBox();
  const add = async () => {
    msg.hidden = true;
    if (!date.value) return fail(msg, "Bitte das Datum „Änderung wirksam ab“ wählen.");
    const amounts = {};
    for (const [pid, inp] of Object.entries(perPerson)) { const c = parseEuro(inp.value); if (c) amounts[pid] = c; }
    const cents = byPerson() ? 0 : parseEuro(amount.value);
    if (cents === null || Number.isNaN(cents) || Object.values(amounts).some(Number.isNaN)) return fail(msg, "Bitte den neuen Betrag prüfen.");
    try {
      await api(`/planning/items/${it.id}/changes`, { method: "POST", body: { valid_from: date.value, amount_cents: cents, amounts: byPerson() ? amounts : {} } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  };
  return h("div", { class: "receipt-review plan-form plan-changes" },
    h("h3", {}, "Betrag ändert sich"),
    h("p", { class: "quiet" }, "Neuen Betrag schon jetzt eintragen: bis zum Monat davor rechnet die Planung mit dem bisherigen Betrag, ab dem Monat des Datums mit dem neuen."),
    list.length ? h("div", { class: "list" }, list.map((c) => h("div", { class: "row change-row" },
      h("span", {}, `ab ${de(c.valid_from)}`),
       h("strong", { class: "amt" }, perPersonSplit(it.split) ? Object.entries(c.amounts).map(([pid, x]) => `${data.profiles.find((p) => p.id === Number(pid))?.name ?? "?"} ${fullEuro(x)}`).join(" · ") || fullEuro(0) : fullEuro(c.amount_cents)),
      confirmButton("✕", `Änderung ab ${de(c.valid_from)} löschen?`, async () => { await api(`/planning/items/${it.id}/changes/${c.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary small")))) : null,
    h("div", { class: "change-add" },
      field("Änderung wirksam ab", date),
      personRows, amountRow,
      msg,
      h("div", { class: "actions left" }, h("button", { type: "button", class: "btn", onclick: add }, "＋ Änderung speichern"))));
}

// ---------- Gehalt ----------

function salaryView(root, ctx) {
  const { data, names } = ctx;
  const parents = data.profiles.filter((p) => p.role === "parent");
  const sums = parents.map((p) => {
    const list = data.salaries[p.id] ?? [];
    return { p, list, gross: list.reduce((s, x) => s + x.gross_cents, 0), net: list.reduce((s, x) => s + x.net_cents, 0) };
  });
  root.append(
    h("div", { class: "stats" },
      ...sums.map((x) => tile(`${x.p.name} ${ui.year}`, fullEuro(x.net), `netto · brutto ${fullEuro(x.gross)}`)),
      tile("Zusammen netto", fullEuro(sums.reduce((s, x) => s + x.net, 0)), `Netto-Anteil ${pct(sums.reduce((s, x) => s + x.net, 0) / Math.max(1, sums.reduce((s, x) => s + x.gross, 0)))}`),
      tile("Zusammen brutto", fullEuro(sums.reduce((s, x) => s + x.gross, 0)), `Ø ${fullEuro(Math.round(sums.reduce((s, x) => s + x.gross, 0) / 12))} / Monat`),
      tile(`Sondereinnahmen ${ui.year}`, fullEuro((data.extra_income ?? []).reduce((s, x) => s + x.amount_cents, 0)), `${(data.extra_income ?? []).length} Einträge`)),
    payslipBox(ctx, ui.year),
    fixedIncomeBox(ctx),
    extraIncomeBox(ctx),
    h("p", { class: "quiet intro" }, "Monat antippen und Brutto/Netto eintragen (oder oben einen Verdienstnachweis einlesen). Monate ohne Eintrag rechnen mit der Gehaltssimulation (unten); "
      + "das Netto schätzt die App dann mit eurem Netto-Anteil der letzten 12 erfassten Monate."));
  for (const x of sums) {
    const labels = MON;
    root.append(h("h2", {}, `Gehalt ${x.p.name}`),
      columns({ title: "Brutto und Netto je Monat", note: `Netto-Anteil ${pct(data.net_ratio[x.p.id] ?? 0.7)}`, labels,
        tipLabels: x.list.map((s) => `${monthLabel(s.month)} (${s.source})`),
        series: [{ name: "Brutto", values: x.list.map((s) => s.gross_cents), cls: "s1" }, { name: "Netto", values: x.list.map((s) => s.net_cents), cls: "s2" }] }),
      h("div", { class: "list" }, x.list.map((s) => salaryRow(ctx, x.p, s))));
  }
  root.append(h("h2", {}, "Gehaltssimulation"),
    h("p", { class: "quiet intro" }, "Wie in der Excel-Datei: Grundentgelt × (1 + Punkte × 0,28 %) × Wochenstunden / 35. "
      + "„In der Planung“ heißt: Monate ohne Eintrag ab dem Startmonat rechnen damit. Eine Simulation antippen, um sie zu ändern oder zu löschen."));
  for (const p of parents) {
    const list = data.scenarios.filter((s) => s.profile_id === p.id);
    const addBox = h("div", { hidden: true });
    const current = list.filter((s) => s.use_in_plan).at(-1);
    root.append(h("h2", {}, p.name),
      list.length ? bars({ title: `Brutto im Monat je Simulation`, note: current ? `Unterschied zu „${current.name}“` : null,
        rows: list.map((s) => ({ label: s.name, value: s.gross_cents, cls: s.use_in_plan ? "s1" : "s3",
          extra: current && s.id !== current.id ? `${s.gross_cents >= current.gross_cents ? "+" : "−"}${fullEuro(Math.abs(s.gross_cents - current.gross_cents))}` : "" })) }) : null,
      h("div", { class: "list" }, list.map((s) => scenarioRow(ctx, s))),
      h("button", { class: "btn secondary", onclick: () => { addBox.hidden = !addBox.hidden; if (!addBox.hidden) addBox.replaceChildren(scenarioForm(ctx, { profile_id: p.id }, () => { addBox.hidden = true; })); } }, `＋ Simulation für ${p.name}`),
      addBox);
  }
  void names;
}

/** Sondereinnahmen (z. B. Steuerrückerstattung): zählen im Monat des Eingangs als Einkommen. */
function extraIncomeBox(ctx) {
  const { data, names } = ctx;
  const list = data.extra_income ?? [];
  const addBox = h("div", { hidden: true });
  return h("div", {},
    h("h2", {}, `Sondereinnahmen ${ui.year}`),
    h("p", { class: "quiet intro" }, "Einmalige Einnahmen wie Steuerrückerstattung, Bonus oder Verkauf. Sie zählen im Monat des Eingangs; ohne Person gleich auf euch beide."),
    list.length ? h("div", { class: "list" }, list.map((x) => {
      const edit = h("div", { hidden: true });
      return h("div", { class: "row salary-row" }, h("div", { class: "main" },
        h("button", { type: "button", class: "expense-tap", onclick: () => {
          edit.hidden = !edit.hidden;
          if (!edit.hidden) edit.replaceChildren(extraForm(ctx, x, () => { edit.hidden = true; }));
        } },
          h("span", { class: "date" }, de(x.received_on)),
          h("span", { class: "what" }, x.description, h("span", { class: "quiet" }, x.profile_id ? names[x.profile_id] : "gemeinsam")),
          h("strong", { class: "amt" }, fullEuro(x.amount_cents))),
        edit));
    })) : h("p", { class: "quiet" }, "Noch keine Sondereinnahmen in diesem Jahr."),
    h("button", { class: "btn secondary", onclick: () => { addBox.hidden = !addBox.hidden; if (!addBox.hidden) addBox.replaceChildren(extraForm(ctx, null, () => { addBox.hidden = true; })); } }, "＋ Sondereinnahme"),
    addBox);
}

function extraForm({ data, redraw }, x, onCancel) {
  const today = new Date();
  const v = x ?? { received_on: `${ui.year}-${String(today.getMonth() + 1).padStart(2, "0")}-${String(today.getDate()).padStart(2, "0")}`, amount_cents: null, description: "", profile_id: null };
  const desc = h("input", { value: v.description, placeholder: "z. B. Steuerrückerstattung", "aria-label": "Bezeichnung" });
  const amount = euroInput(v.amount_cents, "Betrag");
  const date = dateIn(v.received_on, "Eingang am");
  const person = h("select", { "aria-label": "Wer" }, h("option", { value: "" }, "gemeinsam (gleich auf die Eltern)"),
    data.profiles.map((p) => h("option", { value: p.id, selected: p.id === v.profile_id }, p.name)));
  const msg = errorBox();
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const cents = parseEuro(amount.value);
    if (!cents || Number.isNaN(cents)) return fail(msg, "Bitte den Betrag prüfen.");
    try {
      await api(x ? `/planning/extra/${x.id}` : "/planning/extra", { method: x ? "PATCH" : "POST",
        body: { description: desc.value.trim(), amount_cents: cents, received_on: date.value, profile_id: person.value ? Number(person.value) : null } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    field("Bezeichnung", desc), field("Betrag", amount, "€"), field("Eingang am", date), field("Wer", person), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen"),
      x ? confirmButton("Löschen", "Sondereinnahme löschen?", async () => { await api(`/planning/extra/${x.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary") : null));
}

function salaryRow({ redraw }, p, s) {
  const edit = h("div", { hidden: true });
  const open = () => {
    edit.hidden = !edit.hidden;
    if (edit.hidden) return;
    const gross = euroInput(s.source === "erfasst" ? s.gross_cents : null, "Brutto");
    const net = euroInput(s.source === "erfasst" ? s.net_cents : null, "Netto");
    const note = h("input", { value: s.source === "erfasst" ? s.note : "", placeholder: "z. B. Prämie", "aria-label": "Notiz" });
    if (s.source !== "erfasst") { gross.placeholder = euroIn(s.gross_cents); net.placeholder = euroIn(s.net_cents); }
    const msg = errorBox();
    edit.replaceChildren(h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
      ev.preventDefault();
      const g = parseEuro(gross.value), n = parseEuro(net.value);
      if (g == null || n == null || Number.isNaN(g) || Number.isNaN(n)) return fail(msg, "Bitte Brutto und Netto eintragen.");
      try {
        await api(`/planning/salaries/${p.id}/${s.month}`, { method: "PUT", body: { gross_cents: g, net_cents: n, note: note.value } });
        await redraw();
      } catch (err) { fail(msg, err.message); }
    } },
      field("Brutto", gross, "€"), field("Netto", net, "€"), field("Notiz", note), msg,
      h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
        h("button", { type: "button", class: "btn secondary", onclick: () => { edit.hidden = true; } }, "Abbrechen"),
        s.source === "erfasst" ? confirmButton("Eintrag löschen", "Wieder simulieren?", async () => {
          await api(`/planning/salaries/${p.id}/${s.month}`, { method: "DELETE" }); await redraw();
        }, "btn secondary") : null)));
  };
  return h("div", { class: "row salary-row" }, h("div", { class: "main" },
    h("button", { type: "button", class: "expense-tap", onclick: open },
      h("span", { class: "date" }, MONTHS[Number(s.month.slice(5, 7)) - 1]),
      h("span", { class: "what" }, h("span", { class: `tag ${s.source === "erfasst" ? "receipt" : ""}` }, s.source),
        s.note ? h("span", { class: "quiet" }, ` ${s.note}`) : null),
      h("span", { class: "amt" }, h("small", { class: "quiet" }, `brutto ${fullEuro(s.gross_cents)} `), h("strong", {}, fullEuro(s.net_cents)))),
    edit));
}

function scenarioRow(ctx, s) {
  const edit = h("div", { hidden: true });
  const formula = `${fullEuro(s.base_cents)} × (1 + ${String(s.points).replace(".", ",")} × ${String(s.percent_per_point).replace(".", ",")} %) × ${String(s.hours).replace(".", ",")}/${String(s.standard_hours).replace(".", ",")}`;
  return h("div", { class: "row" }, h("div", { class: "main" },
    h("button", { type: "button", class: "expense-tap", onclick: () => {
      edit.hidden = !edit.hidden;
      if (!edit.hidden) edit.replaceChildren(scenarioForm(ctx, s, () => { edit.hidden = true; }));
    } },
      h("span", { class: "what" }, h("strong", {}, s.name), s.use_in_plan ? h("span", { class: "tag receipt" }, `in der Planung${s.from_month ? ` ab ${s.from_month.slice(5)}/${s.from_month.slice(0, 4)}` : ""}`) : null),
      h("strong", { class: "amt" }, fullEuro(s.gross_cents))),
    h("div", { class: "meta" }, `${formula} = ${fullEuro(s.gross_cents)} brutto · netto ca. ${fullEuro(s.net_cents)} (${pct(s.ratio_used)}) · im Jahr ${fullEuro(s.gross_cents * 12)} brutto`),
    edit));
}

function scenarioForm({ redraw }, s, onCancel) {
  const v = { name: "", base_cents: null, points: 0, percent_per_point: 0.28, hours: 35, standard_hours: 35, from_month: "", use_in_plan: false, net_ratio: null, ...s };
  const name = h("input", { value: v.name, placeholder: "z. B. EG12B, 50 Pkt.", "aria-label": "Name" });
  const base = euroInput(v.base_cents, "Grundentgelt");
  const nIn = (val, label) => h("input", { inputmode: "decimal", class: "qty", value: String(val ?? "").replace(".", ","), "aria-label": label });
  const points = nIn(v.points, "Punkte"), ppp = nIn(v.percent_per_point, "Prozent je Punkt"), hours = nIn(v.hours, "Wochenstunden"), std = nIn(v.standard_hours, "Tarifstunden");
  const ratio = nIn(v.net_ratio != null ? Math.round(v.net_ratio * 1000) / 10 : "", "Netto-Anteil in Prozent");
  ratio.placeholder = "automatisch";
  const from = monthIn(v.from_month, "ab Monat");
  const plan = h("input", { type: "checkbox", checked: v.use_in_plan });
  const preview = h("p", { class: "quiet" });
  const calc = () => {
    const b = parseEuro(base.value) ?? 0, pt = num(points.value) ?? 0, pp = num(ppp.value) ?? 0, hh = num(hours.value) ?? 0, st = num(std.value) || 35;
    preview.textContent = `= ${fullEuro(Math.round(b * (1 + (pt * pp) / 100) * (hh / st)))} brutto im Monat`;
  };
  for (const i of [base, points, ppp, hours, std]) i.addEventListener("input", calc);
  calc();
  const msg = errorBox();
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const r = num(ratio.value);
    try {
      await api(s.id ? `/planning/scenarios/${s.id}` : "/planning/scenarios", { method: s.id ? "PATCH" : "POST", body: {
        profile_id: v.profile_id, name: name.value.trim(), base_cents: parseEuro(base.value), points: num(points.value) ?? 0,
        percent_per_point: num(ppp.value) ?? 0, hours: num(hours.value) ?? 35, standard_hours: num(std.value) ?? 35,
        from_month: from.value || null, use_in_plan: plan.checked, net_ratio: r ? r / 100 : null } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    field("Name", name), field("Grundentgelt", base, "€ im Monat"), field("Punkte", points), field("% je Punkt", ppp),
    field("Wochenstunden", hours), field("Tarifstunden", std), preview,
    field("Netto-Anteil", ratio, "% (leer = aus euren Gehältern)"), field("gilt ab", from),
    h("label", { class: "check" }, plan, "In der Planung verwenden (für Monate ohne Eintrag)"), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen"),
      s.id ? confirmButton("Löschen", "Simulation löschen?", async () => { await api(`/planning/scenarios/${s.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary") : null));
}

// ---------- Schulden (Kredite, Kreditkarten, Dispo) ----------

/** Restschuld eines Kredits an einem Tag (aus dem Tilgungsplan). */
function balanceAt(loan, date) {
  if (date < loan.start_date) return 0;
  let b = loan.principal_cents;
  for (const p of loan.schedule) { if (p.date > date) break; b = p.balance_cents; }
  return b;
}

/** Tilgung seit 1. Januar bis heute (Server rechnet sie aus; ältere Stände: aus dem Tilgungsplan geschätzt). */
function repaidThisYear(l, today) {
  if (l.repaid_this_year_cents != null) return l.repaid_this_year_cents;
  const yearStart = `${today.slice(0, 4)}-01-01`;
  const upTo = (pred) => (l.schedule ?? []).filter((p) => pred(p.date)).at(-1)?.principal_cents ?? 0;
  return Math.max(0, upTo((d) => d <= today) - upTo((d) => d < yearStart));
}

function loansView(root, ctx) {
  const { data } = ctx;
  const loans = data.loans;
  const addBox = h("div", { hidden: true });
  const total = loans.reduce((s, l) => s + l.today_with_interest_cents, 0);
  const active = loans.filter((l) => (l.today_balance_cents > 0 && l.first_payment <= data.today) || l.settled?.[data.today.slice(0, 7)] || ((l.kind ?? "kredit") !== "kredit" && l.payments?.[data.today.slice(0, 7)] != null));
  const fixed = loans.filter((l) => (l.kind ?? "kredit") === "kredit");
  const revolving = loans.filter((l) => (l.kind ?? "kredit") !== "kredit");
  const free = fixed.filter((l) => l.payoff_date).map((l) => l.payoff_date).sort().at(-1);
  const ym = data.today.slice(0, 7);
  const payNow = (l) => l.settled?.[ym] ? (l.settled_cents?.[ym] ?? 0) : l.payments?.[ym] ?? l.payment_cents;
  root.append(
    h("p", { class: "quiet intro" }, `Stand heute, ${de(data.today)}: Restschuld nach der letzten Rate plus die seitdem aufgelaufenen Zinsen. `
      + "Alle Raten und Rückzahlungen stehen automatisch in den Fixkosten unter „Schuldentilgung“."),
    h("div", { class: "stats" },
      tile("Restschuld heute", fullEuro(total), `davon ${fullEuro(loans.reduce((s, l) => s + l.accrued_interest_cents, 0))} Zinsen seit der letzten Rate`, "bad-ink"),
      tile("Schon getilgt", fullEuro(loans.reduce((s, l) => s + l.repaid_cents, 0)),
        pct(loans.reduce((s, l) => s + l.repaid_cents, 0) / Math.max(1, loans.reduce((s, l) => s + l.repaid_cents + l.today_balance_cents, 0)))),
      tile(`Getilgt ${data.today.slice(0, 4)} bisher`, fullEuro(loans.reduce((s, l) => s + repaidThisYear(l, data.today), 0)),
        `seit 01.01.${data.today.slice(0, 4)}, Raten ohne Zinsen + Sondertilgungen`),
      tile("Raten im Monat", fullEuro(active.reduce((s, l) => s + payNow(l), 0)), `${active.length} laufend, ${MONTHS[Number(ym.slice(5)) - 1]}`),
      tile("Zinsen pro Tag", fullEuro(loans.reduce((s, l) => s + l.daily_interest_cents, 0)), `noch ${fullEuro(fixed.reduce((s, l) => s + l.interest_left_cents, 0))} Zinsen offen (Kredite)`),
      tile("Kredite abbezahlt", free ? mmYYYY(free) : "—", fixed.some((l) => l.never_ends) ? "⚠️ ein Kredit endet nie" : revolving.length ? "ohne Karten und Dispo" : "wenn alles nach Plan läuft")));
  if (loans.length) {
    // Gesamtverlauf: ein Punkt je Monat vom ersten Kredit bis zum letzten
    const start = loans.map((l) => l.start_date).sort()[0];
    const end = loans.map((l) => l.payoff_date ?? data.today).sort().at(-1);
    const xs = [];
    for (let d = new Date(`${start.slice(0, 7)}-01T12:00`); ymOf(d) <= end.slice(0, 7); d.setMonth(d.getMonth() + 1)) xs.push(`${ymOf(d)}-28`);
    root.append(
      lines({ title: "Restschuld aller Schulden", note: "Linie = heute", x: xs, fmtX: (d) => monthLabel(d.slice(0, 7)), area: true,
        series: [{ name: "Restschuld", values: xs.map((d) => loans.reduce((s, l) => s + balanceAt(l, d), 0)), cls: "s2" }],
        marker: { at: data.today, label: "heute" } }),
      fixed.length ? timeline({ title: "Laufzeiten der Kredite", note: "dunkel = schon getilgt", today: data.today,
        rows: [...fixed].sort((a, b) => (a.payoff_date ?? "9").localeCompare(b.payoff_date ?? "9")).map((l) => ({
          label: l.name, start: l.start_date, end: l.payoff_date ?? data.today, progress: l.progress,
          startLabel: mmYYYY(l.start_date), endLabel: l.payoff_date ? mmYYYY(l.payoff_date) : "nie" })) }) : "",
      bars({ title: "Restschuld je Posten heute", rows: [...loans].sort((a, b) => b.today_balance_cents - a.today_balance_cents)
        .map((l) => ({ label: l.name, value: l.today_with_interest_cents, extra: (l.kind ?? "kredit") === "kredit" ? `${pct(l.progress)} getilgt` : LOAN_KINDS[l.kind] })), cls: "s2" }));
  }
  const add = (kind) => () => {
    addBox.hidden = !addBox.hidden || addBox.dataset.kind !== kind ? false : true;
    addBox.dataset.kind = kind;
    if (!addBox.hidden) addBox.replaceChildren(loanForm(ctx, null, () => { addBox.hidden = true; }, kind));
  };
  root.append(h("h2", {}, "Kredite"),
    fixed.length ? h("div", { class: "list" }, fixed.map((l) => loanCard(ctx, l))) : h("p", { class: "quiet" }, "Keine Kredite."),
    h("h2", {}, "Kreditkarten und Dispo"),
    revolving.length ? h("div", { class: "list" }, revolving.map((l) => loanCard(ctx, l))) : h("p", { class: "quiet" }, "Keine Kreditkarten oder Dispo-Kredite."),
    h("div", { class: "actions left" },
      h("button", { class: "btn", onclick: add("kredit") }, "＋ Kredit"),
      h("button", { class: "btn secondary", onclick: add("karte") }, "＋ Kreditkarte"),
      h("button", { class: "btn secondary", onclick: add("dispo") }, "＋ Dispo")),
    addBox);
}

/** Rückzahlung eines Monats bei Karte/Dispo: Monat wählen, Betrag eintragen; leer = wieder Richtwert. */
function paymentBox({ data, redraw }, l) {
  const cur = data.today.slice(0, 7);
  const month = monthField(cur, "Monat der Rückzahlung");
  const amount = euroInput(l.payments?.[cur] ?? null, "Rückzahlung");
  const syncAmount = () => { const v = l.payments?.[month.value()]; amount.value = v != null ? euroIn(v) : ""; };
  month.addEventListener("change", syncAmount);
  const msg = errorBox();
  // Haken „ausgeglichen“ für den gewählten Monat (nur dieser und frühere Monate): Restschuld springt auf 0
  const settle = h("input", { type: "checkbox", checked: !!l.settled?.[cur] });
  const settleLabel = h("label", { class: "check" }, settle, "In diesem Monat ausgeglichen (Restschuld 0 €)");
  const syncSettle = () => { const m = month.value(); settle.checked = !!l.settled?.[m]; settle.disabled = m > cur; };
  month.addEventListener("change", syncSettle);
  settle.addEventListener("change", async () => {
    try {
      await api(`/planning/loans/${l.id}/settled/${month.value()}`, { method: "PUT", body: { settled: settle.checked } });
      await redraw();
    } catch (err) { settle.checked = !settle.checked; fail(msg, err.message); }
  });
  const recent = Object.entries(l.payments ?? {}).sort(([a], [b]) => b.localeCompare(a)).slice(0, 6);
  return h("form", { class: "receipt-review plan-form loan-pay", onsubmit: async (ev) => {
    ev.preventDefault();
    const cents = amount.value.trim() ? parseEuro(amount.value) : null;
    if (Number.isNaN(cents)) return fail(msg, "Bitte den Betrag prüfen.");
    try {
      await api(`/planning/loans/${l.id}/payments/${month.value()}`, { method: "PUT", body: { cents } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    field("Monat", month), settleLabel, field("Zurückgezahlt", amount, `€, zählt sofort (auch Teilbeträge); leer = Richtwert ${fullEuro(l.payment_cents)}`), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Rückzahlung speichern")),
    recent.length ? h("p", { class: "quiet" }, "Eingetragen: ", recent.map(([m, c]) => `${monthLabel(m)} ${fullEuro(c)}`).join(" · ")) : null,
    Object.keys(l.settled ?? {}).length ? h("p", { class: "quiet" }, "Ausgeglichen: ", Object.entries(l.settled).sort(([a], [b]) => b.localeCompare(a)).slice(0, 6)
      .map(([m, d]) => `${monthLabel(m)} (${de(d)}, ${fullEuro(l.settled_cents?.[m] ?? 0)})`).join(" · ")) : null);
}

/** Neuer Stand laut Konto bei Karte/Dispo (z. B. nach dem Ausgleich wieder ins Minus): ab dem Tag zählt diese Restschuld. */
function balanceBox({ data, redraw }, l) {
  const amount = euroInput(null, "Restschuld laut Konto");
  const day = dateIn(data.today, "Stand am");
  const msg = errorBox();
  return h("form", { class: "receipt-review plan-form loan-pay", onsubmit: async (ev) => {
    ev.preventDefault();
    const cents = parseEuro(amount.value);
    if (Number.isNaN(cents) || cents == null) return fail(msg, "Bitte den Betrag prüfen.");
    try {
      await api(`/planning/loans/${l.id}/balance`, { method: "POST", body: { balance_cents: cents, date: day.value || data.today } });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    field("Restschuld laut Konto", amount, "€, so viel ist gerade im Minus"), field("Stand am", day), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Stand speichern")));
}

function loanCard(ctx, l) {
  const { names, data } = ctx;
  const edit = h("div", { hidden: true });
  const pay = h("div", { hidden: true });
  const kind = l.kind ?? "kredit";
  const revolving = kind !== "kredit";
  const done = l.today_balance_cents <= 0 && l.payoff_date && l.payoff_date <= data.today;
  const rateNow = l.rate_now_percent ?? l.rate_percent;
  const nextChange = (l.rate_changes ?? []).find((c) => c.date > data.today && c.rate_percent != null);
  const ym = data.today.slice(0, 7);
  const thisMonth = l.payments?.[ym];
  const settledNow = l.settled?.[ym];
  const settledOn = Object.values(l.settled ?? {}).sort().at(-1);
  // ausgeglichen: per Haken oder weil die Rückzahlung die ganze Restschuld gedeckt hat
  const lastPaid = Object.keys(l.payments ?? {}).filter((m) => m <= ym).sort().at(-1);
  const isSettled = revolving && l.today_balance_cents <= 0 && (settledOn || lastPaid);
  const settledLabel = settledOn ? `am ${de(settledOn)}` : lastPaid ? `im ${monthLabel(lastPaid)}` : "";
  const settleBox = h("input", { type: "checkbox", checked: !!settledNow });
  const settleMsg = errorBox();
  settleBox.addEventListener("change", async () => {
    settleBox.disabled = true;
    try {
      await api(`/planning/loans/${l.id}/settled/${ym}`, { method: "PUT", body: { settled: settleBox.checked } });
      await ctx.redraw();
    } catch (err) { settleBox.checked = !settleBox.checked; settleBox.disabled = false; fail(settleMsg, err.message); }
  });
  const comma = (x) => String(x).replace(".", ",");
  return h("div", { class: "row loan" }, h("div", { class: "main" },
    h("div", { class: "loan-head" },
      h("div", {}, h("strong", {}, l.name), revolving ? h("span", { class: "tag" }, LOAN_KINDS[kind]) : null,
        l.profile_id ? h("span", { class: "tag" }, names[l.profile_id]) : null, isSettled ? h("span", { class: "tag receipt" }, "✓ ausgeglichen") : done ? h("span", { class: "tag receipt" }, "✓ abbezahlt") : null,
        h("div", { class: "loan-balance" }, fullEuro(l.today_with_interest_cents)),
        h("div", { class: "meta" }, l.accrued_interest_cents ? `Restschuld ${fullEuro(l.today_balance_cents)} + ${fullEuro(l.accrued_interest_cents)} Zinsen seit der letzten Rate` : "Restschuld heute")),
      spark(l.schedule.map((p) => ({ date: p.date, value: p.balance_cents })), data.today, "s2")),
    revolving && l.limit_cents
      ? h("div", { class: "bar", role: "progressbar", "aria-valuenow": Math.round(l.today_balance_cents / l.limit_cents * 100), "aria-valuemin": 0, "aria-valuemax": 100, "aria-label": `${l.name} vom Rahmen genutzt` },
        h("span", { style: `width:${Math.min(100, l.today_balance_cents / l.limit_cents * 100)}%` }))
      : h("div", { class: "bar", role: "progressbar", "aria-valuenow": Math.round(l.progress * 100), "aria-valuemin": 0, "aria-valuemax": 100, "aria-label": `${l.name} getilgt` },
        h("span", { style: `width:${Math.min(100, l.progress * 100)}%` })),
    revolving
      ? h("div", { class: "meta" }, l.limit_cents ? `${pct(l.today_balance_cents / l.limit_cents)} vom Rahmen ${fullEuro(l.limit_cents)} · ` : "",
        `Zins ${comma(rateNow)} % · Richtwert ${fullEuro(l.payment_cents)} im Monat · ${MONTHS[Number(ym.slice(5)) - 1]}: `,
        settledNow ? `ausgeglichen am ${de(settledNow)} (${fullEuro(l.settled_cents?.[ym] ?? 0)})`
          : thisMonth != null ? `${fullEuro(thisMonth)} eingetragen` : "noch nichts eingetragen")
      : h("div", { class: "meta" }, `${pct(l.progress)} getilgt (${fullEuro(l.repaid_cents)}) · Rate ${fullEuro(l.payment_cents)} · Zins ${comma(rateNow)} %`,
        l.installments ? ` · Rate ${Math.min(l.paid_installments, l.installments)} von ${l.installments}` : " · Laufzeit offen"),
    nextChange ? h("div", { class: "meta" }, `Ab ${de(nextChange.date)}: Zins ${comma(nextChange.rate_percent)} %`) : null,
    !revolving && l.installments && l.planned_end && l.payoff_date && Math.abs(monthsApart(l.planned_end, l.payoff_date)) > 1
      ? h("div", { class: "meta" }, `⚠️ Laut Vertrag letzte Rate ${mmYYYY(l.planned_end)}, gerechnet ${mmYYYY(l.payoff_date)}: Zinssatz, Summe oder Rate prüfen.`) : null,
    revolving ? h("label", { class: "check settle" }, settleBox, `${MONTHS[Number(ym.slice(5)) - 1]} ausgeglichen`) : null,
    revolving ? settleMsg : null,
    isSettled ? h("div", { class: "meta" }, `Ausgeglichen ${settledLabel}: keine Schuld mehr. Wieder ${kind === "dispo" ? "im Dispo" : "mit der Karte im Minus"}? Unter „Neuer Stand“ den Betrag eintragen.`)
    : h("div", { class: "meta" }, l.never_ends
      ? (revolving ? "Mit dem Richtwert wird die Schuld nicht kleiner: Rückzahlungen je Monat eintragen." : "⚠️ Die Rate deckt nicht einmal die Zinsen: so wird der Kredit nie fertig.")
      : `${revolving ? "Mit dem Richtwert getilgt" : "Schuldenfrei"} ${mmYYYY(l.payoff_date)}${l.months_left ? ` (noch ${l.months_left} Monate)` : ""} · Zinsen gesamt ${fullEuro(l.interest_total_cents)}, davon noch ${fullEuro(l.interest_left_cents)}`),
    h("div", { class: "meta" }, revolving ? (() => {
        const st = (l.rate_changes ?? []).filter((c) => c.balance_cents != null && c.date <= data.today && c.date >= l.start_date).at(-1);
        return st ? `Stand ${fullEuro(st.balance_cents)} am ${de(st.date)}` : `Stand ${fullEuro(l.principal_cents)} am ${de(l.start_date)}`;
      })() : `Ausgezahlt ${fullEuro(l.principal_cents)} am ${de(l.start_date)} · Rückzahlung ab ${de(l.first_payment)}`,
      (l.rate_changes ?? []).length || l.known_balance_cents != null ? ` · ${(l.rate_changes ?? []).length + (l.known_balance_cents != null ? 1 : 0)} Stand/Zinsänderung(en)` : "",
      l.extra.length ? ` · ${l.extra.length} Sondertilgung(en)` : "",
      l.capitalize ? ` · Zinsen bis zur ersten Rate zugeschlagen${l.grace_interest_cents ? ` (${fullEuro(l.grace_interest_cents)})` : ""}` : ""),
    l.note ? h("div", { class: "meta" }, l.note) : null,
    h("div", { class: "actions left" },
      revolving ? h("button", { type: "button", class: "btn small", onclick: () => {
        const show = pay.hidden || pay.dataset.box !== "pay";
        pay.hidden = !show; edit.hidden = true; pay.dataset.box = "pay";
        if (show) pay.replaceChildren(paymentBox(ctx, l));
      } }, "Rückzahlung eintragen") : null,
      revolving ? h("button", { type: "button", class: "btn secondary small", onclick: () => {
        const show = pay.hidden || pay.dataset.box !== "stand";
        pay.hidden = !show; edit.hidden = true; pay.dataset.box = "stand";
        if (show) pay.replaceChildren(balanceBox(ctx, l));
      } }, "Neuer Stand") : null,
      h("button", { type: "button", class: "btn secondary small", onclick: () => {
        edit.hidden = !edit.hidden; pay.hidden = true;
        if (!edit.hidden) edit.replaceChildren(loanForm(ctx, l, () => { edit.hidden = true; }));
      } }, revolving ? "Bearbeiten" : "Bearbeiten / Zinsänderung")),
    pay, edit));
}

function loanForm({ data, redraw }, l, onCancel, newKind = "kredit") {
  const v = l ?? { name: "", kind: newKind, profile_id: null, principal_cents: null, limit_cents: null, rate_percent: 0, start_date: "", first_payment: "", payment_cents: null,
    known_balance_cents: null, known_date: "", rate_changes: [], extra: [], note: "" };
  const kindSel = h("select", {}, Object.entries(LOAN_KINDS).map(([k, label]) => h("option", { value: k, selected: k === (v.kind ?? "kredit") }, label)));
  const name = h("input", { value: v.name, "aria-label": "Name" });
  const person = h("select", {}, h("option", { value: "" }, "gemeinsam"), data.profiles.filter((p) => p.role === "parent").map((p) => h("option", { value: p.id, selected: p.id === v.profile_id }, p.name)));
  const principal = euroInput(v.principal_cents, "Ursprüngliche Summe");
  const limit = euroInput(v.limit_cents, "Kreditrahmen");
  const rate = h("input", { inputmode: "decimal", class: "qty", value: String(v.rate_percent).replace(".", ","), "aria-label": "Zinssatz" });
  const start = dateIn(v.start_date, "Auszahlungsdatum");
  const first = dateIn(v.first_payment, "Beginn der Rückzahlung");
  const payment = euroInput(v.payment_cents, "Monatsrate");
  const months = h("input", { inputmode: "numeric", class: "qty", placeholder: "leer = offen", "aria-label": "Anzahl Raten", value: v.installments ?? "" });
  // Stände laut Bank / Zinsänderungen: Datum, neuer Zins (leer = gleich), Restschuld an dem Tag (leer = gerechnet)
  const changeBox = h("div", { class: "list rate-changes" });
  const changeRow = (c = { date: "", rate_percent: null, balance_cents: null }) => {
    const d = dateIn(c.date, "gültig ab");
    const r = h("input", { inputmode: "decimal", class: "qty", placeholder: "gleich", "aria-label": "neuer Zinssatz", value: c.rate_percent != null ? String(c.rate_percent).replace(".", ",") : "" });
    const b = euroInput(c.balance_cents, "Restschuld an dem Tag");
    const row = h("div", { class: "rate-change" }, field("gültig ab", d), field("Zinssatz neu", r, "% p. a., leer = unverändert"),
      field("Restschuld an dem Tag", b, "€ laut Bank, leer = gerechnet"),
      h("button", { type: "button", class: "btn secondary small", "aria-label": "entfernen", onclick: () => row.remove() }, "✕ entfernen"));
    row.read = () => ({ date: d.value, rate_percent: r.value.trim() ? num(r.value) : null, balance_cents: b.value.trim() ? parseEuro(b.value) : null });
    return row;
  };
  const rows = [...(v.rate_changes ?? [])];
  if (v.known_balance_cents != null && v.known_date) rows.push({ date: v.known_date, rate_percent: null, balance_cents: v.known_balance_cents });
  rows.sort((a, b) => a.date.localeCompare(b.date));
  for (const c of rows) changeBox.append(changeRow(c));
  const extraBox = h("div", { class: "list" });
  const extraRow = (x = { date: "", cents: null }) => {
    const d = dateIn(x.date, "Datum der Sondertilgung");
    const c = euroInput(x.cents, "Betrag der Sondertilgung");
    const row = h("div", { class: "add" }, d, c, h("button", { type: "button", class: "btn secondary small", "aria-label": "entfernen", onclick: () => row.remove() }, "✕"));
    row.read = () => ({ date: d.value, cents: parseEuro(c.value) });
    return row;
  };
  for (const x of v.extra) extraBox.append(extraRow(x));
  const note = h("textarea", { rows: 3, "aria-label": "Notiz" }, v.note ?? "");
  const capitalize = h("input", { type: "checkbox", checked: !!v.capitalize });
  const msg = errorBox();
  // Felder, die je nach Art anders heißen oder wegfallen
  const startField = field("Auszahlungs­datum", start, "Tag, an dem das Geld ausgezahlt wurde");
  const principalField = field("Auszahlungs­betrag", principal, "€, ursprüngliche Summe");
  const firstField = field("Beginn der Rück­zahlung", first, "Tag der ersten Rate, danach monatlich am selben Tag (leer = einen Monat nach Auszahlung)");
  const monthsField = field("Anzahl Raten", months, "laut Vertrag; leer = offen (z. B. KfW mit variablem Zins); ohne Monatsrate wird die Rate daraus berechnet");
  const paymentField = field("Monatsrate", payment, "€");
  const limitField = field("Kreditrahmen", limit, "€, optional");
  const capField = h("div", {}, h("label", { class: "check" }, capitalize, "Zinsen bis zur ersten Rate der Restschuld zuschlagen"),
    h("p", { class: "quiet" }, "Nicht angehakt: bis einen Monat vor der ersten Rate fallen keine Zinsen an. Angehakt: die Zinsen ab der Auszahlung kommen zur Restschuld dazu."));
  const extraField = h("div", {}, h("p", { class: "quiet" }, "Sondertilgungen"), extraBox,
    h("button", { type: "button", class: "btn secondary small", onclick: () => extraBox.append(extraRow()) }, "＋ Sondertilgung"));
  const syncKind = () => {
    const rev = kindSel.value !== "kredit";
    startField.firstChild.textContent = rev ? "Stand am" : "Auszahlungs­datum";
    startField.lastChild.textContent = rev ? "Tag, an dem der Schuldenstand galt (z. B. Kontoauszug)" : "Tag, an dem das Geld ausgezahlt wurde";
    principalField.firstChild.textContent = rev ? "Schuldenstand" : "Auszahlungs­betrag";
    principalField.lastChild.textContent = rev ? "€ an diesem Tag" : "€, ursprüngliche Summe";
    paymentField.firstChild.textContent = rev ? "Richtwert Rückzahlung" : "Monatsrate";
    paymentField.lastChild.textContent = rev ? "€ im Monat; die tatsächliche Rückzahlung trägst du je Monat ein (0 = keine)" : "€";
    for (const el of [firstField, monthsField, capField, extraField]) el.hidden = rev;
    limitField.hidden = !rev;
  };
  kindSel.addEventListener("change", syncKind);
  syncKind();
  return h("form", { class: "receipt-review plan-form stacked", onsubmit: async (ev) => {
    ev.preventDefault();
    const rev = kindSel.value !== "kredit";
    const changes = [...changeBox.children].map((r) => r.read()).filter((c) => c.date && (c.rate_percent != null || c.balance_cents != null));
    if (changes.some((c) => Number.isNaN(c.balance_cents))) return fail(msg, "Bitte die Beträge der Zinsänderungen prüfen.");
    const body = { kind: kindSel.value, name: name.value.trim(), profile_id: person.value ? Number(person.value) : null, principal_cents: parseEuro(principal.value),
      limit_cents: rev ? parseEuro(limit.value) : null,
      rate_percent: num(rate.value) ?? 0, start_date: start.value, first_payment: rev ? null : (first.value || null), payment_cents: parseEuro(payment.value) ?? (rev ? 0 : null),
      months: !rev && months.value ? Number(months.value) : null, capitalize: !rev && capitalize.checked, known_balance_cents: null, known_date: null,
      rate_changes: changes, extra: rev ? [] : [...extraBox.children].map((r) => r.read()).filter((x) => x.date && x.cents), note: note.value };
    try {
      await api(l ? `/planning/loans/${l.id}` : "/planning/loans", { method: l ? "PATCH" : "POST", body });
      await redraw();
    } catch (err) { fail(msg, err.message); }
  } },
    field("Art", kindSel), field("Name", name), field("Wer", person, "Raten und Rückzahlungen stehen automatisch in den Fixkosten unter „Schuldentilgung“, ohne Person gleich auf euch beide."),
    startField, principalField, limitField, firstField,
    field("Zinssatz", rate, "% p. a. (Sollzins) bei Auszahlung; spätere Änderungen unten"), monthsField, paymentField,
    capField,
    h("h3", {}, "Zinsänderungen und Stände laut Bank"),
    h("p", { class: "quiet" }, "Ab dem Tag rechnet die App mit dem neuen Zinssatz und, falls eingetragen, mit der Restschuld laut Bank weiter (z. B. KfW: Zins ändert sich bis zu zweimal im Jahr; Kreditkarte: neuer Stand laut Abrechnung)."),
    changeBox,
    h("button", { type: "button", class: "btn secondary small", onclick: () => changeBox.append(changeRow()) }, "＋ Zinsänderung / Stand"),
    extraField,
    field("Notiz", note), msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen"),
      l ? confirmButton("Löschen", `${LOAN_KINDS[v.kind ?? "kredit"]} löschen?`, async () => { await api(`/planning/loans/${l.id}`, { method: "DELETE" }); await redraw(); }, "btn secondary") : null));
}
