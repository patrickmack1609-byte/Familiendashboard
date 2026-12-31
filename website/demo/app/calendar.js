// Kalender: neun Ansichten zum Umschalten, am Smartphone der Eltern (hoch und quer) und am Küchen-Display (kitchen.js).
// Eine davon lässt sich mit dem Stern als Grundansicht festlegen (je Gerät), sie erscheint beim Öffnen.

import { h, svg, load, preload, swap, timeOf, timeOn, whenOf, lastDayOf, dayOf, dateDe, isoDate, pickDate, picture, dateIcon, eventPic, face, WEEKDAY_NAMES } from "./ui.js";
import { eventEditor, birthdayLabel } from "./events.js";
import { loadHomeoffice, homeofficeToggle, isWorkday } from "./homeoffice.js";
import { mealLine } from "./meals.js";

const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const WEEKDAYS = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"];
const DEFAULT_KEY = "fd-kalender-ansicht";
const COUNT_KEY = "fd-kalender-tage";      // Anzahl Tage in „Mehrere Tage“, getrennt für hoch und quer
const AWAY_MS = 10 * 60_000;               // danach gilt die App beim Zurückkommen als neu geöffnet
const API_DAYS = 31;                       // so viele Tage liefert der Server je Aufruf
const SWIPE_PX = 60;
const YEARS = 10;                          // so weit lässt sich vor und zurück blättern (Server: Calendar-Grenze in App.php)

export const CALENDAR_VIEWS = [
  ["list", "Tage untereinander"],
  ["day", "Tag mit Stunden"],
  ["days", "Mehrere Tage mit Stunden"],
  ["weekhours", "Woche mit Stunden"],
  ["week", "Woche"],
  ["month", "Monat"],
  ["monthday", "Monat, Tag darunter"],
  ["compact", "Monat, kompakt"],
  ["birthdays", "Geburtstagskalender"],
];
export const SHORT = { list: "Liste", day: "Tag", days: "Tage", weekhours: "Woche (Std.)", week: "Woche", month: "Monat", monthday: "Monat + Tag", compact: "Kompakt", birthdays: "Geburtstage" };
export const isView = (v) => CALENDAR_VIEWS.some(([k]) => k === v);
const isMonth = (v) => v === "month" || v === "monthday" || v === "compact";

const read = (key) => { try { return localStorage.getItem(key); } catch { return null; } };
const write = (key, value) => { try { if (value) localStorage.setItem(key, value); else localStorage.removeItem(key); } catch { /* ohne Speicher nur bis zum Schließen */ } };

let favourite = read(DEFAULT_KEY);         // Grundansicht dieses Geräts
if (!isView(favourite)) favourite = null;
let chosen = null;                         // seit dem Öffnen gewählte Ansicht
let anchor = null;                         // Tag, um den sich die Ansicht dreht (null = heute)
let backTo = null;                         // aus dem Monat in einen Tag getippt: Weg zurück
let scrollHour = null;                     // Blättern behält die gezeigte Uhrzeit
let turns = 0;                             // eine langsame ältere Antwort überschreibt nicht die neuere Ansicht

const landscape = matchMedia("(orientation: landscape)");
/** Ohne eigene Grundansicht: hochkant die Liste, quer die Woche mit Stunden. */
const currentView = () => chosen ?? favourite ?? (landscape.matches ? "weekhours" : "list");
const countKey = () => `${COUNT_KEY}-${landscape.matches ? "quer" : "hoch"}`;
const dayCount = () => { const n = Number(read(countKey())); return n >= 2 && n <= 7 ? n : landscape.matches ? 4 : 3; };

export const calendarDefault = () => favourite;
/** now: gleich zeigen, auch wenn seit dem Öffnen eine andere Ansicht gewählt wurde */
export function setCalendarDefault(view, now = false) {
  if (now) chosen = null;
  favourite = isView(view) ? view : null;
  write(DEFAULT_KEY, favourite);
}

/** Ruft fn beim Drehen des Geräts auf und wenn die App nach längerer Pause wieder erscheint (dann Grundansicht und heute). */
export function onCalendarChange(fn) {
  landscape.addEventListener("change", () => { if (!editing()) fn(); });
  let hiddenAt = 0;
  document.addEventListener("visibilitychange", () => {
    if (document.hidden) { hiddenAt = Date.now(); return; }
    if (!hiddenAt || Date.now() - hiddenAt < AWAY_MS || editing()) return;
    chosen = anchor = backTo = scrollHour = null;
    fn();
  });
}
/** Zeitleiste beim nächsten Zeichnen wieder auf die aktuelle Uhrzeit stellen. */
export function resetScroll() { scrollHour = null; }
export const editing = () => !!document.querySelector(".wk-modal, .event-edit:not([hidden]), dialog[open]");

export const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
export const plusDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
const mondayOf = (d) => plusDays(d, -((d.getDay() + 6) % 7));
const two = (n) => String(n).padStart(2, "0");
const short = (d) => `${two(d.getDate())}.${two(d.getMonth() + 1)}.`;
const weekday = (d) => WEEKDAYS[(d.getDay() + 6) % 7];
const isToday = (d) => isoDate(d) === isoDate(new Date());

// ---------- Daten ----------

/** Der Server liefert höchstens 31 Tage am Stück; sechs Wochen im Monatsblatt kommen in zwei Teilen. */
export function pieces(from, days) {
  const out = [];
  for (let i = 0; i < days; i += API_DAYS) out.push([isoDate(plusDays(from, i)), Math.min(API_DAYS, days - i)]);
  return out;
}

export async function loadRange(from, days) {
  const parts = pieces(from, days);
  const [profiles, ...rest] = await Promise.all([
    load("/profiles"),
    ...parts.map(([f, n]) => load(`/calendar?from=${f}&days=${n}`)),
    ...parts.map(([f, n]) => loadHomeoffice(f, n)),
  ]);
  const events = new Map();   // mehrtägige Termine können in beiden Teilen stehen
  for (const e of rest.slice(0, parts.length).flat()) events.set(e.id, e);
  const ho = new Set(rest.slice(parts.length).flatMap((s) => [...s]));
  return { events: [...events.values()], ho, ...people(profiles) };
}

function people(profiles) {
  return { profiles, parents: profiles.filter((p) => p.role === "parent"), byId: Object.fromEntries(profiles.map((p) => [p.id, p])) };
}

export async function loadBirthdays() {
  const [profiles, birthdays] = await Promise.all([load("/profiles"), load("/birthdays")]);
  return { ...people(profiles), birthdays };
}

/** Termine eines Tages, mehrtägige an jedem ihrer Tage. */
function eventsOn(events, day) {
  const from = startOfDay(day), to = plusDays(day, 1);
  return events.filter((e) => {
    const s = new Date(e.start);
    return s < to && (s >= from || new Date(e.end || e.start) > from);
  }).sort(byBirthdayFirst);
}

/** Zeitraum, den die Ansicht zeigt. */
export function spanOf(view, day, count) {
  if (view === "day") return [day, 1];
  if (view === "days") return [count === 7 ? mondayOf(day) : day, count];
  if (view === "week" || view === "weekhours") return [mondayOf(day), 7];
  if (isMonth(view)) { const s = monthSpan(day); return [s.start, s.days]; }
  return [day, 7];
}

/** Anfang eines Monats; der aktuelle Monat beginnt bei heute. */
function monthStart(year, month) {
  const m = new Date(year, month, 1), t = startOfDay(new Date());
  return m.getFullYear() === t.getFullYear() && m.getMonth() === t.getMonth() ? t : m;
}

/** Hält einen Tag in den wählbaren Jahren. */
function inYears(day) {
  const year = new Date().getFullYear();
  const first = new Date(year - YEARS, 0, 1), last = new Date(year + YEARS, 11, 31);
  return day < first ? first : day > last ? last : day;
}

/** Einen Schritt weiter oder zurück. */
export function stepped(view, day, n, count) {
  if (isMonth(view)) return inYears(monthStart(day.getFullYear(), day.getMonth() + n));
  if (view === "birthdays") return inYears(new Date(day.getFullYear() + n, day.getMonth(), 1));
  return inYears(plusDays(day, n * spanOf(view, day, count)[1]));
}

/**
 * Überschrift zwischen ‹ und ›, springt direkt zu einem Datum. Monatsblätter: Monat und Jahr sind Listen,
 * Geburtstage: das Jahr. Alle anderen Ansichten öffnen die kleine Monatsansicht der Datumsfelder.
 */
export function dateLabel({ view, day, count, onPick }) {
  const months = isMonth(view);
  if (!months && view !== "birthdays") {
    const [big, small] = labelOf(view, day, count);
    const wrap = h("div", { class: "cal-jump" }, h("button", { class: "cal-label", "aria-haspopup": "dialog", "aria-label": `${big} ${small}. Datum wählen`,
      onclick: () => pickDate(wrap, { value: isoDate(day), label: "Datum", years: YEARS, onPick: (v) => onPick(startOfDay(new Date(`${v}T12:00`))) }) },
      h("strong", {}, big, h("span", { class: "cal-caret", "aria-hidden": "true" }, " ▾")), h("span", {}, small)));
    return wrap;
  }
  const now = new Date().getFullYear();
  const go = () => onPick(monthStart(Number(year.value), month ? Number(month.value) : day.getMonth()));
  const month = months ? h("select", { class: "cal-jump-month", "aria-label": "Monat", onchange: go },
    MONTHS.map((m, i) => h("option", { value: i, selected: i === day.getMonth() }, m))) : null;
  const year = h("select", { "aria-label": "Jahr", onchange: go },
    Array.from({ length: 2 * YEARS + 1 }, (_, i) => now - YEARS + i).map((y) => h("option", { value: y, selected: y === day.getFullYear() }, y)));
  return h("div", { class: "cal-jump" }, month, year);
}

function labelOf(view, day, count) {
  if (view === "birthdays") return [String(day.getFullYear()), ""];
  if (isMonth(view)) return [MONTHS[day.getMonth()], String(day.getFullYear())];
  if (view === "day") return [`${weekday(day)} ${short(day)}`, `KW ${isoWeek(day)} · ${day.getFullYear()}`];
  const [from, n] = spanOf(view, day, count);
  const range = `${short(from)} – ${short(plusDays(from, n - 1))}`;
  return view === "week" || view === "weekhours" || (view === "days" && n === 7) ? [`KW ${isoWeek(from)}`, `${range}${plusDays(from, n - 1).getFullYear()}`] : [range, `KW ${isoWeek(from)}`];
}

/** Ist heute schon zu sehen? Dann braucht es keinen Knopf „Heute“. */
export function showsToday(view, day, count) {
  const now = new Date();
  if (view === "birthdays") return day.getFullYear() === now.getFullYear();
  if (view === "monthday" || view === "compact" || view === "list") return isToday(day);
  if (view === "month") return day.getMonth() === now.getMonth() && day.getFullYear() === now.getFullYear();
  const [from, n] = spanOf(view, day, count);
  return startOfDay(now) >= from && startOfDay(now) < plusDays(from, n);
}

// ---------- Farben ----------

const whoOf = (e, byId) => e.profile_ids.map((id) => byId[id]).filter(Boolean);
const colorOf = (who) => (who.length === 1 ? who[0].color : "var(--accent)");

/** Farbpunkt: eine Person eine Farbe, mehrere als Tortenstücke, ganze Familie in der Akzentfarbe. */
function dot(who, cls = "cal-dot") {
  const colors = who.map((p) => p.color);
  const step = 100 / (colors.length || 1);
  const fill = colors.length < 2 ? colorOf(who)
    : `conic-gradient(${colors.map((c, i) => `${c} ${i * step}% ${(i + 1) * step}%`).join(", ")})`;
  return h("i", { class: cls, style: `background:${fill}`, "aria-hidden": "true" });
}

// ---------- Rahmen: Auswahl der Ansicht, Blättern ----------

export async function calendarView(root) {
  const view = currentView();
  const day = anchor ?? startOfDay(new Date());
  const turn = ++turns;
  const count = dayCount();
  const [from, days] = spanOf(view, day, count);
  const data = view === "birthdays"
    ? await loadBirthdays()
    : await loadRange(from, days);
  if (turn !== turns) return;   // inzwischen weitergeblättert

  const redraw = () => swap(root, () => calendarView(root));
  const show = (v, d = anchor) => { chosen = v; anchor = d; redraw(); };
  const move = (n) => {
    anchor = stepped(view, day, n, count);
    // Danach in dieselbe Richtung vorausladen, damit das Weiterblättern sofort geht
    redraw().then(() => {
      if (view === "birthdays") return;
      const paths = pieces(...spanOf(view, stepped(view, anchor ?? day, n, count), count)).map(([f, c]) => `from=${f}&days=${c}`);
      preload(...paths.flatMap((q) => [`/calendar?${q}`, `/homeoffice?${q}`]));
    });
  };
  const close = () => document.querySelector(".wk-modal")?.remove();
  const edit = (opts) => {
    close();
    document.body.append(h("div", { class: "k-modal wk-modal", onclick: (ev) => { if (ev.target === ev.currentTarget) close(); } },
      h("div", { class: "k-card" }, eventEditor({ ...opts, profiles: data.profiles, onDone: () => { close(); redraw(); }, onCancel: close }))));
  };
  const ctx = { ...data, view, day, from, days, redraw, move, edit,
    select: (d) => show(view, d),
    openDay: (d) => { backTo = view; show("day", d); } };

  // Neuer Termin: der gewählte Tag, sonst heute, wenn sichtbar, sonst der erste gezeigte Tag
  const newDay = view === "day" || view === "monthday" || view === "compact" ? day
    : showsToday(view, day, count) ? new Date() : view === "month" ? day : from;
  const back = view === "day" ? backTo : null;
  const bar = h("div", { class: "cal-bar" },
    viewPicker({ view, onPick: (v) => { backTo = null; show(v); }, favourite: calendarDefault, setFavourite: setCalendarDefault }),
    h("div", { class: "cal-nav" },
      h("button", { class: "k-btn wk-nav", "aria-label": "Zurück", onclick: () => move(-1) }, "‹"),
      dateLabel({ view, day, count, onPick: (d) => show(view, d) }),
      h("button", { class: "k-btn wk-nav", "aria-label": "Weiter", onclick: () => move(1) }, "›")),
    h("div", { class: "cal-extra" },
      back ? h("button", { class: "btn secondary", onclick: () => { backTo = null; show(back); } }, `‹ ${SHORT[back]}`) : null,
      view === "days" ? countPicker(count, (n) => { write(countKey(), n); redraw(); }) : null,
      showsToday(view, day, count) ? null : h("button", { class: "btn secondary", onclick: () => { anchor = null; redraw(); } }, "Heute")),
    h("button", { class: "btn cal-new", "aria-label": "Termin oder Geburtstag anlegen", onclick: () => edit({ day: isoDate(newDay) }) },
      "＋", h("span", { class: "cal-new-text" }, " Termin")));

  const pane = h("div", { class: `cal-pane cal-${view}` }, calendarPane(ctx));
  if (view !== "list" && view !== "birthdays") swipe(pane, move);
  root.replaceChildren(bar, pane);
  // Ansichten mit Stunden und Monatsblätter füllen den Rest des Bildschirms
  pane.style.setProperty("--cal-top", `${Math.round(pane.getBoundingClientRect().top + scrollY)}px`);
  const month = view === "birthdays" && showsToday(view, day, count) ? pane.children[new Date().getMonth()] : null;   // laufender Monat
  if (landscape.matches || month) requestAnimationFrame(() => (month ?? bar).scrollIntoView({ block: "start" }));
}

/** Inhalt einer Ansicht. ctx: view, day, from, days, events, ho, profiles, parents, byId, birthdays, edit({ e } | { day, at, kind }), select(d), openDay(d). */
export const calendarPane = (ctx) => PAINT[ctx.view](ctx);

const PAINT = {
  list: listPane, day: dayPane, days: hoursPane, weekhours: weekHoursPane, week: weekPane, month: monthPane,
  monthday: monthDayPane, compact: monthDayPane, birthdays: birthdayPane,
};

/** Nach links wischen = weiter, nach rechts = zurück; senkrecht scrollt wie gewohnt. */
export function swipe(el, move) {
  let from = null, swiped = false;
  el.addEventListener("pointerdown", (ev) => { from = ev.isPrimary && ev.pointerType !== "mouse" ? [ev.clientX, ev.clientY] : null; swiped = false; });
  el.addEventListener("pointercancel", () => { from = null; });
  el.addEventListener("pointerup", (ev) => {
    if (!from) return;
    const [dx, dy] = [ev.clientX - from[0], ev.clientY - from[1]];
    from = null;
    if (Math.abs(dx) < SWIPE_PX || Math.abs(dx) < 1.5 * Math.abs(dy)) return;
    swiped = true;
    move(dx < 0 ? 1 : -1);
  });
  el.addEventListener("click", (ev) => { if (swiped) { ev.stopPropagation(); ev.preventDefault(); swiped = false; } }, { capture: true });
}

// Kleine Strichbilder für die Auswahl der Ansichten
const ICONS = {
  list: "M4 6h2M4 12h2M4 18h2M9 6h11M9 12h11M9 18h11",
  day: "M4 5h16v15H4zM4 9h16M8 3v4M16 3v4M7.5 12.5h4v4h-4z",
  days: "M4 5h16v15H4zM4 9h16M9.3 9v11M14.6 9v11",
  weekhours: "M3 5h18v15H3zM3 9h18M7.5 9v11M12 9v11M16.5 9v11M3 14.5h18",
  week: "M4 5h16v15H4zM12 5v15M4 10h8M4 15h8M12 8.7h8M12 12.5h8M12 16.3h8",
  month: "M4 5h16v15H4zM4 9h16M8 3v4M16 3v4M8 12.5h.01M12 12.5h.01M16 12.5h.01M8 16.5h.01M12 16.5h.01M16 16.5h.01",
  monthday: "M4 4h16v9H4zM4 8.5h16M9.3 4v9M14.6 4v9M4 17h16M4 20.5h11",
  compact: "M5 5h.01M10 5h.01M15 5h.01M20 5h.01M5 9.5h.01M10 9.5h.01M15 9.5h.01M20 9.5h.01M4 14.5h16M4 19h11",
  birthdays: "M4 20h16v-7H4zM4 16.5c2.7 2 5.3 2 8 0s5.3-2 8 0M8 13V9M12 13V9M16 13V9M8 6h.01M12 6h.01M16 6h.01",
};
const viewIcon = (view) => svg("svg", { class: "cal-icon", viewBox: "0 0 24 24", "aria-hidden": "true" }, svg("path", { d: ICONS[view] }));

/** Knopf mit der aktuellen Ansicht; öffnet die Auswahl mit Stern. favourite() → Grundansicht oder null, setFavourite(view | null). */
export function viewPicker({ view, onPick, favourite, setFavourite }) {
  const panel = h("div", { class: "cal-menu", hidden: true, role: "group", "aria-label": "Kalenderansicht wählen" });
  const button = h("button", { class: "cal-view-btn", "aria-expanded": "false", "aria-label": `Ansicht: ${SHORT[view]}. Ändern`,
    onclick: (ev) => { ev.stopPropagation(); toggle(panel.hidden); } },
    dateIcon(), h("span", {}, SHORT[view]), h("span", { class: "cal-caret", "aria-hidden": "true" }, "▾"));
  const outside = (ev) => { if (!panel.isConnected || !panel.contains(ev.target)) toggle(false); };
  const esc = (ev) => { if (ev.key === "Escape") { toggle(false); button.focus(); } };
  function toggle(open) {
    panel.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
    const act = open ? "addEventListener" : "removeEventListener";
    document[act]("click", outside);
    document[act]("keydown", esc);
    if (open) paint();
  }
  const paint = () => panel.replaceChildren(
    ...CALENDAR_VIEWS.map(([key, name]) => h("div", { class: `cal-menu-row ${key === view ? "current" : ""}` },
      h("button", { class: "cal-menu-item", "aria-current": key === view ? "true" : null, onclick: () => { toggle(false); onPick(key); } },
        viewIcon(key), h("span", {}, name)),
      h("button", { class: `cal-star ${key === favourite() ? "on" : ""}`, "aria-pressed": String(key === favourite()),
        "aria-label": `${name} als Grundansicht`,
        onclick: (ev) => { ev.stopPropagation(); setFavourite(key === favourite() ? null : key); paint(); } },
        key === favourite() ? "★" : "☆"))),
    h("p", { class: "cal-menu-hint" }, favourite()
      ? `★ Grundansicht: ${CALENDAR_VIEWS.find(([k]) => k === favourite())[1]}`
      : "Stern antippen: Diese Ansicht erscheint beim Öffnen."));
  return h("div", { class: "cal-view" }, button, panel);
}

/** „3 Tage ▾“: wie viele Tage nebeneinander stehen . */
export function countPicker(n, onPick) {
  return h("select", { class: "cal-count", "aria-label": "Anzahl Tage", onchange: (ev) => onPick(Number(ev.target.value)) },
    [2, 3, 4, 5, 6, 7].map((c) => h("option", { value: c, selected: c === n }, `${c} Tage`)));
}

/** Einstellungen: Grundansicht des Kalenders auf diesem Gerät. */
export function calendarSettings() {
  return h("div", { class: "settings-box" }, h("h2", {}, dateIcon(), " Kalender"),
    h("label", { class: "setting-row" }, h("span", {}, "Grundansicht"),
      h("select", { onchange: (ev) => { setCalendarDefault(ev.target.value); chosen = null; } },
        h("option", { value: "" }, "Automatisch (hoch: Liste, quer: Woche mit Stunden)"),
        CALENDAR_VIEWS.map(([k, name]) => h("option", { value: k, selected: k === favourite }, name)))),
    h("p", { class: "quiet" }, "Erscheint beim Öffnen der App. Gilt nur für dieses Gerät."));
}

// ---------- Tage untereinander ----------

function listPane({ events, profiles, parents, ho, from, days, redraw, edit, inline = true }) {
  const names = Object.fromEntries(profiles.map((p) => [p.id, p.name]));
  // Alle Tage zeigen (auch freie), damit sich Homeoffice überall setzen lässt
  return Array.from({ length: days }, (_, i) => {
    const d = plusDays(from, i), key = isoDate(d), items = eventsOn(events, d);
    return h("section", {}, h("h2", { class: isToday(d) ? "cal-today-title" : "" }, dayOf(d)),
      isWorkday(key) ? h("div", { class: "ho-day" }, h("span", { class: "ho-label" }, "Homeoffice:"), parents.map((p) => homeofficeToggle(ho, key, p))) : null,
      items.length ? h("div", { class: "list" }, items.map((e) => eventRow(e, names, profiles, redraw, inline ? null : () => edit({ e })))) : h("p", { class: "quiet free-day" }, "Keine Termine"));
  });
}

/** Ein Termin; Antippen öffnet das Bearbeiten direkt darunter oder ruft onTap auf. */
function eventRow(e, names, profiles, onDone, onTap = null) {
  const who = e.profile_ids.length ? e.profile_ids.map((id) => names[id]).join(", ") : "Ganze Familie";
  const editBox = h("div", { class: "event-edit", hidden: true });
  const toggle = onTap ?? (() => {
    if (!editBox.hidden) { editBox.hidden = true; editBox.replaceChildren(); return; }
    editBox.replaceChildren(eventEditor({ e, profiles, onDone, onCancel: toggle }));
    editBox.hidden = false;
  });
  if (e.birthday) {
    return h("div", { class: "row event-row bday" },
      h("button", { type: "button", class: "event-tap", "aria-label": `${e.title} bearbeiten`, onclick: toggle },
        h("div", { class: "pic" }, picture("🎂", "")),
        h("div", { class: "main" },
          h("strong", {}, e.birthday.name),
          h("div", { class: "meta" }, "Geburtstag", e.birthday.age ? ` · wird ${e.birthday.age}` : "", " · ganze Familie")),
        h("span", { class: "edit-hint", "aria-hidden": "true" }, "✏️")),
      editBox);
  }
  return h("div", { class: `row event-row ${e.calendar === "privat" ? "private" : ""}` },
    h("button", { type: "button", class: "event-tap", "aria-label": `${e.title} bearbeiten`, onclick: toggle },
      h("div", { class: "pic" }, eventPic(e)),
      h("div", { class: "main" },
        h("strong", {}, e.title, e.tax ? h("span", { class: "tag tax" }, "Steuer") : null),
        h("div", { class: "meta" }, whenOf(e), e.location ? ` · ${e.location}` : "", ` · ${who}`),
        e.description ? h("div", { class: "meta" }, e.description) : null,
        e.bring ? h("div", {}, `🎒 ${e.bring}`) : null,
        e.pickup ? h("div", {}, `🚗 ${e.pickup}`) : null,
        e.note ? h("div", {}, `📝 ${e.note}`) : null),
      h("span", { class: "edit-hint", "aria-hidden": "true" }, "✏️")),
    editBox);
}

// ---------- Tag und mehrere Tage mit Stunden ----------

function dayPane(ctx) {
  const monday = mondayOf(ctx.day);
  const strip = h("div", { class: "cal-strip", role: "group", "aria-label": "Tag wählen" }, Array.from({ length: 7 }, (_, i) => {
    const d = plusDays(monday, i), on = isoDate(d) === isoDate(ctx.day);
    return h("button", { class: `${on ? "chosen" : ""} ${isToday(d) ? "today" : ""}`, "aria-pressed": String(on), "aria-label": dayOf(d), onclick: () => ctx.select(d) },
      h("span", {}, WEEKDAYS[i]), h("strong", {}, d.getDate()));
  }));
  return [strip, hoursPane(ctx)];
}

/** Zeitleiste für 1 bis 7 Tage nebeneinander, die alle gemeinsam scrollen. */
function hoursPane({ events, parents, byId, ho, from, days, view, edit }) {
  const single = view === "day";
  const today = isoDate(new Date());
  const list = Array.from({ length: days }, (_, i) => plusDays(from, i));
  let now = null, firstStart = 24;
  const heads = list.map((d) => {
    const key = isoDate(d);
    return h("button", { class: `cal-hhead ${key === today ? "today" : ""}`, "aria-label": `Termin am ${dayOf(d)} anlegen`, onclick: () => edit({ day: key }) },
      h("span", {}, weekday(d)), h("strong", {}, d.getDate()));
  });
  const split = list.map((d) => splitDay(events, d));
  const tops = list.map((d, i) => {
    const key = isoDate(d);
    return h("div", { class: "cal-allday" },
      isWorkday(key) ? parents.map((p) => homeofficeToggle(ho, key, p, { compact: !single })) : null,
      split[i].allDay.map((e) => eventBar(e, whoOf(e, byId), () => edit({ e }), d)));
  });
  const columns = list.map((d, i) => {
    const key = isoDate(d);
    const blocks = split[i].timed.map(({ e, s, end, col, cols }) => {
      const who = whoOf(e, byId), len = end - s;
      firstStart = Math.min(firstStart, s / 60);
      return h("button", { class: `k-wt-event ${len < 50 ? "short" : ""}`,
        style: `--c:${colorOf(who)}; top: calc(var(--hour) * ${s / 60}); height: calc(var(--hour) * ${len / 60} - 2px); left: calc(${col} * 100% / ${cols}); width: calc(100% / ${cols} - 2px)`,
        onclick: () => edit({ e }) },
        h("span", { class: "k-wt-title" }, single || days < 4 ? h("span", { class: "k-pic", "aria-hidden": "true" }, eventPic(e)) : null, e.title),
        h("span", { class: "k-wt-time" }, single ? `${whenOf(e).replace(" Uhr", "")}${e.location ? ` · ${e.location}` : ""}` : timeOn(e, d)),
        single && e.bring && len >= 90 ? h("span", { class: "k-wt-time" }, `🎒 ${e.bring}`) : null,
        len >= 90 ? h("span", { class: "k-who" }, who.length ? who.map((p) => face(p, 22)) : h("span", { class: "k-all" }, "Alle")) : null);
    });
    const col = h("div", { class: `cal-hcol ${key === today ? "today" : ""}` },
      Array.from({ length: 24 }, (_, hr) => h("button", { class: "cal-slot", tabindex: "-1", "aria-label": `Termin am ${dayOf(d)} um ${hr} Uhr anlegen`,
        style: `top: calc(var(--hour) * ${hr})`, onclick: () => edit({ day: key, at: `${two(hr)}:00` }) })),
      h("div", { class: "cal-blocks" }, blocks));
    if (key === today) { now = h("div", { class: "cal-now", "aria-hidden": "true" }); col.append(now); }
    return col;
  });
  const minutes = () => { const d = new Date(); return d.getHours() * 60 + d.getMinutes(); };
  if (now) {
    const paintNow = () => { now.style.top = `calc(var(--hour) * ${minutes() / 60})`; };
    paintNow();
    const timer = setInterval(() => { if (now.isConnected) paintNow(); else clearInterval(timer); }, 60_000);
  }
  const scroller = h("div", { class: "cal-hscroll" }, h("div", { class: "cal-hbody" },
    h("div", { class: "cal-hours", "aria-hidden": "true" }, Array.from({ length: 23 }, (_, i) =>
      h("span", { style: `top: calc(var(--hour) * ${i + 1})` }, `${i + 1}:00`))),
    columns));
  // Start: kurz vor jetzt (heute), sonst kurz vor dem ersten Termin, spätestens 7 Uhr; beim Blättern bleibt die Uhrzeit stehen
  requestAnimationFrame(() => {
    const px = parseFloat(getComputedStyle(scroller).getPropertyValue("--hour"));
    scroller.scrollTop = (scrollHour ?? (now ? Math.max(0, minutes() / 60 - 1) : Math.min(7, Math.max(0, firstStart - 0.5)))) * px;
    const remember = () => { scrollHour = scroller.scrollTop / px; };
    for (const type of ["pointerdown", "wheel"]) scroller.addEventListener(type, () => scroller.addEventListener("scroll", remember, { passive: true }), { once: true, passive: true });
  });
  return h("div", { class: `cal-hgrid ${single ? "single" : ""} ${days > 4 ? "tight" : ""}`, style: `--n:${days}` },
    single ? null : h("div", { class: "cal-hrow" }, h("span", { class: "cal-corner" }, MONTHS[from.getMonth()].slice(0, 3)), heads),
    h("div", { class: "cal-hrow cal-tops" }, h("span"), tops),
    scroller);
}

/** Woche mit Stunden: quer dieselbe Zeitleiste wie an der Küche (ab 07:00 Uhr, jeder Tag scrollt einzeln), hochkant sieben schmale Spalten. */
function weekHoursPane(ctx) {
  if (!landscape.matches) return hoursPane(ctx);
  const { events, parents, ho, byId, from, edit } = ctx;
  return weekTimeline({ week: from, events, parents, ho, profiles: byId, onEvent: (e) => edit({ e }), onNew: (day, at = "") => edit({ day, at }) });
}

/** „ · ab 18:00“ / „ · bis 12:00“ in der Leiste eines mehrtägigen Termins mit Uhrzeit */
const barTime = (e, day) => { const t = timeOn(e, day); return !t ? "" : t.startsWith("bis") ? ` · ${t}` : ` · ab ${t}`; };

/** Ganztägiger oder langer mehrtägiger Termin oder Geburtstag als Leiste. */
function eventBar(e, who, onclick, day) {
  if (e.birthday) return h("button", { class: "k-tl-chip bday", onclick }, birthdayLabel(e));
  return h("button", { class: "k-tl-chip", style: `--c:${colorOf(who)}`, onclick }, e.title, barTime(e, day));
}

// ---------- Woche ----------

function weekPane({ events, parents, byId, ho, from, edit }) {
  const box = (i) => {
    const d = plusDays(from, i), key = isoDate(d);
    return h("section", { class: `cal-wday ${isToday(d) ? "today" : ""} ${i > 4 ? "weekend" : ""}` },
      h("div", { class: "cal-whead" }, h("strong", {}, `${WEEKDAYS[i]} ${d.getDate()}.`), h("span", {}, MONTHS[d.getMonth()].slice(0, 3)),
        h("button", { class: "cal-add", "aria-label": `Termin am ${dayOf(d)} anlegen`, onclick: () => edit({ day: key }) }, "+")),
      eventLines(eventsOn(events, d), byId, edit, d),
      isWorkday(key) ? h("div", { class: "ho-row" }, parents.map((p) => homeofficeToggle(ho, key, p, { compact: true }))) : null);
  };
  // Hochkant wie ein Wochenplaner: links Mo–Mi, rechts Do–So; quer sieben Spalten
  return [h("div", { class: "cal-wcol" }, [0, 1, 2].map(box)), h("div", { class: "cal-wcol" }, [3, 4, 5, 6].map(box))];
}

/** Termine als kurze Zeilen: Uhrzeit, Farbpunkt, Titel. Antippen öffnet das Bearbeiten. */
function eventLines(items, byId, edit, day, { details = false } = {}) {
  return h("div", { class: `cal-lines ${details ? "details" : ""}` }, items.map((e) => {
    const who = whoOf(e, byId), several = lastDayOf(e) !== isoDate(new Date(e.start));
    const time = details && !several && !e.all_day ? `${timeOf(e.start)}–${timeOf(e.end)}` : timeOn(e, day);
    return h("button", { class: `cal-line ${e.birthday ? "bday" : ""}`, onclick: () => edit({ e }) },
      e.birthday ? birthdayLabel(e) : [
        time ? h("b", {}, time) : null, " ",
        dot(who), " ", h("span", {}, e.title),
        details ? h("small", {}, [several && whenOf(e), who.length ? who.map((p) => p.name).join(", ") : "Ganze Familie", e.location, e.bring && `🎒 ${e.bring}`, e.pickup && `🚗 ${e.pickup}`].filter(Boolean).join(" · ")) : null]);
  }));
}

// ---------- Monat ----------

function monthPane(ctx) { return monthSheet(ctx, { limit: ctx.limit ?? (landscape.matches ? 2 : 5), onDay: ctx.openDay }); }

function monthDayPane(ctx) {
  const { day, events, parents, byId, ho, view, edit, select } = ctx;
  const key = isoDate(day), items = eventsOn(events, day);
  return [
    monthSheet(ctx, { limit: ctx.limit ?? (landscape.matches ? 2 : 3), dots: view === "compact", onDay: select, chosen: key }),
    h("section", { class: "cal-below" },
      h("div", { class: "cal-below-head" },
        h("button", { class: "cal-add", "aria-label": "Einen Tag zurück", onclick: () => select(plusDays(day, -1)) }, "‹"),
        h("strong", {}, `${WEEKDAY_NAMES[day.getDay()]}, ${short(day)}`),
        h("button", { class: "cal-add", "aria-label": "Einen Tag weiter", onclick: () => select(plusDays(day, 1)) }, "›"),
        h("button", { class: "cal-add plus", "aria-label": `Termin am ${dayOf(day)} anlegen`, onclick: () => edit({ day: key }) }, "+")),
      isWorkday(key) ? h("div", { class: "ho-day" }, h("span", { class: "ho-label" }, "Homeoffice:"), parents.map((p) => homeofficeToggle(ho, key, p))) : null,
      items.length ? eventLines(items, byId, edit, day, { details: true }) : h("p", { class: "quiet" }, "Keine Termine")),
  ];
}

/** Monatsblatt mit ganzen Wochen: je Tag Titel (höchstens limit, dann „+x“) oder nur Farbpunkte. */
function monthSheet({ events, parents, byId, ho, day, from, days }, { limit, dots = false, onDay, chosen: picked = "" }) {
  const cells = Array.from({ length: days }, (_, i) => {
    const d = plusDays(from, i), key = isoDate(d), items = eventsOn(events, d);
    const shown = items.length > limit ? items.slice(0, limit - 1) : items;
    const home = parents.filter((p) => ho.has(`${key}|${p.id}`));
    return h("button", {
      class: ["cal-mcell", d.getMonth() !== day.getMonth() && "out", isToday(d) && "today", key === picked && "chosen", i % 7 > 4 && "weekend"].filter(Boolean).join(" "),
      "aria-label": `${dayOf(d)}: ${items.length ? items.map((e) => e.title).join(", ") : "frei"}${home.length ? `, Homeoffice ${home.map((p) => p.name).join(", ")}` : ""}`,
      "aria-current": isToday(d) ? "date" : null, onclick: () => onDay(d),
    },
      h("span", { class: "cal-mnum" }, h("strong", {}, d.getDate()), !dots && home.length ? h("span", { class: "cal-mho" }, "🏠") : null,
        i % 7 === 0 ? h("small", {}, dots ? `KW ${isoWeek(d)}` : isoWeek(d)) : null),
      ...(dots
        ? [h("span", { class: "cal-dots" }, items.slice(0, 4).map((e) => (e.birthday ? h("i", { class: "cal-dot bday" }) : dot(whoOf(e, byId)))))]
        : [...shown.map((e) => {
            const who = whoOf(e, byId);
            return h("span", { class: `cal-mtext ${e.birthday ? "bday" : ""}` },
              e.birthday ? birthdayLabel(e) : [dot(who, who.length > 1 ? "cal-dot" : "cal-stripe"), h("span", { class: "cal-mtime" }, timeOn(e, d) ? `${timeOn(e, d)} ` : ""), e.title]);
          }), items.length > shown.length ? h("span", { class: "cal-mmore" }, `+${items.length - shown.length}`) : null]));
  });
  return h("div", { class: `cal-sheet ${dots ? "dots" : ""}`, style: `--weeks:${days / 7}` },
    WEEKDAYS.map((w, i) => h("div", { class: `cal-mhead ${i > 4 ? "weekend" : ""}` }, w)), cells);
}

// ---------- Geburtstagskalender ----------

function birthdayPane({ birthdays, day, edit }) {
  const year = day.getFullYear(), today = isoDate(new Date());
  const rows = birthdays.map((b) => {
    const date = new Date(year, b.month - 1, b.day);
    if (date.getMonth() !== b.month - 1) date.setDate(0);   // 29. Februar in anderen Jahren am 28.
    return { b, date, age: b.year && year > b.year ? year - b.year : null };
  }).sort((x, y) => x.date - y.date);
  return MONTHS.map((name, m) => {
    const mine = rows.filter((r) => r.date.getMonth() === m);
    return h("section", { class: "cal-bmonth" },
      h("div", { class: "cal-whead" }, h("strong", {}, name),
        h("button", { class: "cal-add", "aria-label": `Geburtstag im ${name} eintragen`, onclick: () => edit({ day: `${year}-${two(m + 1)}-01`, kind: "birthday" }) }, "+")),
      mine.length ? mine.map(({ b, date, age }) => h("button", { class: `cal-brow ${isoDate(date) === today ? "today" : ""}`,
        onclick: () => edit({ e: { id: `bday-${b.id}`, title: `Geburtstag ${b.name}`, image: "🎂", start: `${isoDate(date)}T00:00:00`, all_day: true, profile_ids: [], birthday: { ...b, age } } }) },
        h("strong", { class: "cal-bnum" }, date.getDate()), h("span", { class: "quiet" }, weekday(date)),
        h("span", { class: "cal-bname" }, b.name), age ? h("span", { class: "tag" }, `wird ${age}`) : null))
        : h("p", { class: "quiet" }, "keine"));
  });
}

// ---------- Wochen-Zeitleiste und Tagesaufteilung (auch Küche) ----------

export function isoWeek(d) {
  const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
  t.setUTCDate(t.getUTCDate() + 4 - (t.getUTCDay() || 7));
  return Math.ceil(((t - Date.UTC(t.getUTCFullYear(), 0, 1)) / 86400000 + 1) / 7);
}

// Wochenansicht als Zeitleiste: jede Tagesspalte zeigt 07:00–19:00 und lässt sich einzeln scrollen
const WEEK_FROM = 7, WEEK_TO = 19;

/** Dauert mindestens 24 Stunden: steht oben bei den ganztägigen statt als Block über ganze Tage. */
const isLong = (e) => new Date(e.end || e.start) - new Date(e.start) >= 86_400_000;

/** Termine eines Tages: ganztägige (auch lange mehrtägige) und zeitliche (mit Minuten ab Mitternacht und Spalten bei Überschneidung). */
export function splitDay(events, day) {
  const dayStart = startOfDay(day);
  const dayEnd = plusDays(dayStart, 1);
  const mine = events.filter((e) => new Date(e.start) < dayEnd && (new Date(e.start) >= dayStart || new Date(e.end || e.start) > dayStart));
  const allDay = mine.filter((e) => e.all_day || isLong(e)).sort((a, b) => !!b.birthday - !!a.birthday || a.title.localeCompare(b.title));
  const timed = mine.filter((e) => !e.all_day && !isLong(e)).map((e) => {
    const s = Math.max(0, (new Date(e.start) - dayStart) / 60000);
    const end = Math.min(1440, (new Date(e.end || e.start) - dayStart) / 60000);
    return { e, s, end: Math.max(end, s + 30) };   // kurze Termine mindestens eine halbe Stunde hoch
  }).sort((a, b) => a.s - b.s || b.end - a.end);
  layoutColumns(timed);
  return { allDay, timed };
}

/** Geburtstage zuerst, dann ganztägige, dann nach Uhrzeit */
export const byBirthdayFirst = (a, b) => (!!b.birthday - !!a.birthday) || (b.all_day - a.all_day) || a.start.localeCompare(b.start);

/** Ganztägiger Termin als Leiste; Geburtstage besonders hervorgehoben */
export function allDayChip(e, onEvent, who, day) {
  if (e.birthday) return h("button", { class: "k-tl-chip bday", onclick: () => onEvent(e) }, birthdayLabel(e));
  return h("button", { class: "k-tl-chip", style: `--c:${who.length === 1 ? who[0].color : "var(--accent)"}`, onclick: () => onEvent(e) },
    eventPic(e), " ", e.title, barTime(e, day));
}

const nowMinutes = () => { const d = new Date(); return d.getHours() * 60 + d.getMinutes(); };

let refitWeek = null;   // die zuletzt gezeichnete Wochen-Zeitleiste passt sich bei Größenänderung an

/**
 * Woche als Zeitleiste (Küche und Eltern-Smartphone quer): 07:00–19:00 passt genau,
 * jeder Tag lässt sich einzeln scrollen.
 * @param opts { week (Montag), events, meals (null = ohne Essenszeile), parents, ho, profiles (id → Profil),
 *               onEvent(e), onNew(day, at), onMeals(), onPaintNow(fn) }
 */
export function weekTimeline({ week, events, meals = null, parents = [], ho = null, profiles = {}, onEvent, onNew, onMeals = null, onPaintNow = null }) {
  const people = (e) => e.profile_ids.map((id) => profiles[id]).filter(Boolean);
  const showEvent = onEvent, newEvent = onNew;
  const today = isoDate(new Date());
  const days = Array.from({ length: 7 }, (_, i) => plusDays(week, i));
  const scrollers = [];
  let now = null;
  const columns = days.map((d, i) => {
    const key = isoDate(d);
    const past = key < today;
    const { allDay, timed } = splitDay(events, d);
    const hours = Array.from({ length: 24 }, (_, hr) => h("div", { class: "k-wt-hour", style: `top: calc(var(--hour) * ${hr})` },
      hr ? h("span", { class: "k-wt-label" }, String(hr).padStart(2, "0")) : null,
      h("button", { class: "k-wt-slot", tabindex: "-1", "aria-label": `Termin am ${dateDe(d)} um ${hr} Uhr anlegen`, disabled: past,
        onclick: () => newEvent(key, `${String(hr).padStart(2, "0")}:00`) })));
    const blocks = timed.map(({ e, s, end, col, cols }) => {
      const who = people(e);
      const color = who.length === 1 ? who[0].color : "var(--accent)";
      const len = end - s;
      return h("button", {
        class: `k-wt-event ${len < 50 ? "short" : ""}`,
        style: `--c:${color}; top: calc(var(--hour) * ${s / 60}); height: calc(var(--hour) * ${len / 60} - 2px); left: calc(${col} * 100% / ${cols}); width: calc(100% / ${cols} - 2px)`,
        onclick: () => showEvent(e),
      },
        h("span", { class: "k-wt-title" }, e.image ? h("span", { class: "k-pic", "aria-hidden": "true" }, eventPic(e)) : null, e.title),
        h("span", { class: "k-wt-time" }, timeOn(e, d)),
        len >= 90 ? h("span", { class: "k-who" }, who.length ? who.map((p) => face(p, 22)) : h("span", { class: "k-all" }, "Alle")) : null);
    });
    const early = timed.filter((t) => t.end <= WEEK_FROM * 60);
    const late = timed.filter((t) => t.s >= WEEK_TO * 60);
    const body = h("div", { class: "k-wt-body" }, hours, h("div", { class: "k-wt-events" }, blocks));
    if (key === today) { now = h("div", { class: "k-tl-now k-wt-now", "aria-hidden": "true" }); body.append(now); }
    const scroller = h("div", { class: "k-wt-scroll" }, body);
    const hourPx = () => parseFloat(scroller.style.getPropertyValue("--hour")) || 40;
    const jump = (hour) => scroller.scrollTo({ top: hour * hourPx(), behavior: "smooth" });
    const span = WEEK_TO - WEEK_FROM;
    const up = early.length ? h("button", { class: "k-wt-more up", onclick: () => jump(Math.max(0, early[0].s / 60 - 0.25)) }, `▲ ${early.length} früher`) : null;
    const down = late.length ? h("button", { class: "k-wt-more down", onclick: () => jump(Math.min(24 - span, Math.max(...late.map((t) => t.end)) / 60 - span + 0.25)) }, `▼ ${late.length} später`) : null;
    // Hinweise nur, solange die Termine außerhalb des sichtbaren Bereichs liegen
    const marks = () => {
      const top = scroller.scrollTop / hourPx(), bottom = top + scroller.clientHeight / hourPx();
      if (up) up.hidden = early.every((t) => t.s / 60 >= top - 0.01);
      if (down) down.hidden = late.every((t) => t.end / 60 <= bottom + 0.01);
    };
    let due = false;   // höchstens einmal je Bild und nur, wenn es etwas zu zeigen gibt
    if (up || down) scroller.addEventListener("scroll", () => { if (!due) { due = true; requestAnimationFrame(() => { due = false; marks(); }); } }, { passive: true });
    scrollers.push([scroller, marks]);
    return h("section", { class: `k-day k-wday ${key === today ? "today" : ""} ${past ? "past" : ""} ${i >= 5 ? "weekend" : ""}` },
      h("div", { class: "k-dayhead" }, h("span", {}, WEEKDAYS[i]), h("strong", {}, d.getDate()),
        past ? null : h("button", { class: "k-day-add", "aria-label": `Termin am ${dateDe(d)} anlegen`, onclick: () => newEvent(key) }, "+")),
      h("div", { class: "k-wt-allday" },
        ho && isWorkday(key) ? h("div", { class: "ho-row" }, parents.map((p) => homeofficeToggle(ho, key, p, { compact: true }))) : null,
        allDay.map((e) => allDayChip(e, showEvent, people(e), d))),
      h("div", { class: "k-wt-wrap" }, scroller, up, down),
      meals ? mealLine(meals.filter((m) => m.day === key), onMeals) : null);
  });
  const paintNow = () => { if (now) now.style.top = `calc(var(--hour) * ${nowMinutes() / 60})`; };
  paintNow();
  onPaintNow?.(paintNow);
  // Stundenhöhe so, dass 07:00–19:00 genau in die Spalte passt; dann auf 07:00 scrollen
  const fit = () => {
    for (const [sc, marks] of scrollers) {
      if (!sc.isConnected) continue;
      const hour = Math.max(24, sc.clientHeight / (WEEK_TO - WEEK_FROM));
      sc.style.setProperty("--hour", `${hour}px`);
      sc.scrollTop = WEEK_FROM * hour;
      marks();
    }
  };
  requestAnimationFrame(fit);
  if (!refitWeek) window.addEventListener("resize", () => refitWeek?.());
  refitWeek = fit;
  return h("div", { class: "k-grid k-wgrid" }, columns);
}

/** Überlappende Termine nebeneinander: jede Gruppe von Überschneidungen teilt sich die Breite. */
function layoutColumns(items) {
  let group = [], groupEnd = -1;
  const flush = () => {
    const cols = Math.max(1, ...group.map((x) => x.col + 1));
    for (const x of group) x.cols = cols;
    group = [];
  };
  for (const it of items) {
    if (it.s >= groupEnd && group.length) flush();
    const used = new Set(group.filter((x) => x.end > it.s).map((x) => x.col));
    let c = 0;
    while (used.has(c)) c++;
    it.col = c;
    group.push(it);
    groupEnd = Math.max(groupEnd, it.end);
  }
  if (group.length) flush();
}

/** Erster und letzter Tag, die die Monatsansicht zeigt (ganze Wochen ab Montag). */
export function monthSpan(month) {
  const first = new Date(month.getFullYear(), month.getMonth(), 1);
  const weeks = Math.ceil((((first.getDay() + 6) % 7) + new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate()) / 7);
  return { start: mondayOf(first), days: weeks * 7 };
}
