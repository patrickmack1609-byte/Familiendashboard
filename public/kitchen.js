// Küchen-Display: 10,1"-Touchscreen im Querformat (Pi 3 B+ im Kiosk-Browser).
// Grundansicht ist der Familienkalender als Wochenansicht. Listen und Ausgaben öffnen
// sich als Seitenleiste und schließen nach kurzer Zeit ohne Berührung von selbst,
// damit an der Wand immer wieder der Kalender steht. Die Ausgaben brauchen die Eltern-PIN
// und sperrt danach automatisch wieder.

import { h, api, load, preload, timeOf, dayOf, dateDe, face, pinPad, hamburgerMenu, kitchenViews, dishPic, dateIcon, eventPic } from "./ui.js";
import { listsView } from "./lists.js";
import { budgetView } from "./budget.js";
import { wishFlow, wishesView } from "./wishes.js";
import { eventEditor, birthdayLabel } from "./events.js";
import { loadHomeoffice, homeofficeToggle, isWorkday } from "./homeoffice.js";
import { loadKita, kitaView } from "./kita.js";
import { mealForm, mealLine, kitchenMealGrid, SLOTS } from "./meals.js";

const IDLE_CLOSE_MS = 90_000;          // Seitenleiste schließt nach 90 s ohne Berührung
const REFRESH_MS = 5 * 60_000;         // Kalender alle 5 Minuten neu laden
const WEEKDAYS = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"];
const WEEKDAYS_LONG = ["Montag", "Dienstag", "Mittwoch", "Donnerstag", "Freitag", "Samstag", "Sonntag"];
const MONTH_NAMES = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const RANGES = [["day", "Tag"], ["week", "Woche"], ["month", "Monat"]];

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
const mondayOf = (d) => { const x = startOfDay(d); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x; };
const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
const monthOf = (d) => new Date(d.getFullYear(), d.getMonth(), 1);
const daysInMonth = (m) => new Date(m.getFullYear(), m.getMonth() + 1, 0).getDate();
export function isoWeek(d) {
  const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
  t.setUTCDate(t.getUTCDate() + 4 - (t.getUTCDay() || 7));
  return Math.ceil(((t - Date.UTC(t.getUTCFullYear(), 0, 1)) / 86400000 + 1) / 7);
}

let state = null;   // bleibt zwischen Neuzeichnungen erhalten

/**
 * @param app     Wurzel-Element
 * @param ctx     { me, setMe(me), render() } aus app.js
 */
export async function renderKitchen(app, ctx) {
  if (!state) {
    state = { week: mondayOf(new Date()), day: startOfDay(new Date()), month: monthOf(new Date()), range: "week", panel: null, timers: [], view: "calendar" };
    startTimers(ctx);
  }
  state.ctx = ctx;
  state.lastRefresh = Date.now();
  document.body.classList.add("kitchen-mode");

  // Zeitraum der Kalenderansicht: Tag, Woche (Grundansicht) oder Monat; der Essensplan ist immer eine Woche
  const range = state.view === "meals" ? "week" : state.range;
  const [from, days] = range === "day" ? [state.day, 1]
    : range === "month" ? [state.month, daysInMonth(state.month)]
    : [state.week, 7];
  const [events, profiles, lists, openWishes, plan, ho, kita] = await Promise.all([
    load(`/calendar?from=${iso(from)}&days=${days}`),
    load("/profiles"),
    load("/lists"),
    load("/wishes?status=open"),
    load(`/meals?from=${iso(from)}&days=${days}`).catch(() => ({ meals: [] })),
    loadHomeoffice(iso(from), days),
    state.view === "meals" ? loadKita(iso(from), days) : null,
  ]);
  state.ho = ho;
  state.allProfiles = profiles;
  state.children = profiles.filter((p) => p.role === "child");
  state.profiles = Object.fromEntries(profiles.map((p) => [p.id, p]));
  state.parents = profiles.filter((p) => p.role === "parent");
  const shopping = lists.find((l) => l.kind === "shopping");

  const clock = h("div", { class: "k-clock" });
  const paintClock = () => {
    const now = new Date();
    clock.replaceChildren(
      h("strong", {}, timeOf(now)),
      h("span", {}, dayOf(now)));
  };
  paintClock();
  state.paintClock = paintClock;

  const today = new Date();
  const thisWeek = iso(state.week) === iso(mondayOf(today));
  const current = range === "day" ? iso(state.day) === iso(today)
    : range === "month" ? iso(state.month) === iso(monthOf(today))
    : thisWeek;
  const label = range === "day"
    ? [h("strong", {}, `${WEEKDAYS[(state.day.getDay() + 6) % 7]} ${dateDe(state.day).slice(0, 6)}`), h("span", {}, WEEKDAYS_LONG[(state.day.getDay() + 6) % 7])]
    : range === "month"
      ? [h("strong", {}, MONTH_NAMES[state.month.getMonth()]), h("span", {}, String(state.month.getFullYear()))]
      : [h("strong", {}, `KW ${isoWeek(state.week)}`), h("span", {}, `${dateDe(state.week)} – ${dateDe(addDays(state.week, 6))}`)];
  const unit = { day: "Tag", week: "Woche", month: "Monat" }[range];
  // Vorschlag für „＋ Termin“: heute, wenn der angezeigte Zeitraum heute enthält, sonst sein erster Tag
  const newDay = range === "day" ? iso(state.day) : current ? iso(today) : iso(range === "month" ? state.month : state.week);

  const header = h("header", { class: "k-head" },
    clock,
    h("div", { class: "k-weeknav" },
      h("button", { class: "k-btn", "aria-label": `Vorige(r) ${unit}`, onclick: () => move(-1) }, "‹"),
      h("div", { class: "k-week" }, label),
      h("button", { class: "k-btn", "aria-label": `Nächste(r) ${unit}`, onclick: () => move(1) }, "›"),
      current ? null : h("button", { class: "k-btn text", onclick: () => goTo(new Date()) }, "Heute")),
    state.view === "calendar"
      ? h("div", { class: "k-range", role: "group", "aria-label": "Ansicht" },
          RANGES.map(([r, text]) => h("button", { class: `k-range-btn ${r === range ? "active" : ""}`, "aria-pressed": String(r === range), onclick: () => switchRange(r) }, text)))
      : null,
    h("nav", { class: "k-actions" },
      state.view === "calendar"
        ? h("button", { class: "k-btn text k-new-event", onclick: () => newEvent(newDay) }, "＋ Termin")
        : null,
      kitchenMenu(shopping, openWishes, ctx)),
  );

  const grid = state.view === "meals"
    ? kitchenMealGrid(Array.from({ length: 7 }, (_, i) => addDays(state.week, i)), plan.meals, iso(new Date()), {
        weekdays: WEEKDAYS, kita,
        onSlot: (day, slot) => openPanel({ kind: "meal", day, slot }),
        onMeal: (meal) => openPanel({ kind: "meal", meal }),
      })
    : range === "day" ? dayView(events, plan.meals)
    : range === "month" ? monthGrid(events)
    : weekGrid(events, plan.meals);
  const panel = state.panel ? h("aside", { class: `k-panel ${state.panel.kind === "kita" || state.panel.kind in kitchenViews ? "wide" : ""}`, "aria-label": "Seitenleiste" }) : null;
  const scrim = state.panel ? h("div", { class: "k-scrim", onclick: closePanel }) : null;
  app.replaceChildren(h("div", { class: "kitchen" }, header, grid, scrim, panel));
  if (panel) await fillPanel(panel);
}

/** Hamburger-Menü der Küche: Einkauf, Listen, Essen/Kalender, Wünsche und die Eltern-Bereiche (PIN). */
function kitchenMenu(shopping, openWishes, ctx) {
  const lock = ctx.me.parent_unlocked ? "🔓" : "🔒";
  const extra = Object.entries(kitchenViews).map(([kind, v]) =>
    ({ icon: v.icon, label: v.label, after: lock, current: state.panel?.kind === kind, onClick: () => openPanel({ kind }) }));
  return hamburgerMenu([
    { icon: "🛒", label: "Einkauf", class: "k-shop", badge: shopping?.open_count, quietBadge: true, current: state.panel?.kind === "shopping",
      onClick: () => openPanel({ kind: "shopping", listId: shopping?.id }) },
    { icon: "📋", label: "Listen", current: state.panel?.kind === "lists", onClick: () => openPanel({ kind: "lists" }) },
    state.view === "meals"
      ? { icon: dateIcon(), label: "Kalender", class: "k-meals-btn", onClick: () => switchView("calendar") }
      : { icon: "🍽️", label: "Essensplan", class: "k-meals-btn", onClick: () => switchView("meals") },
    { icon: "🧒", label: "KiTa-Speiseplan", current: state.panel?.kind === "kita", onClick: () => openPanel({ kind: "kita" }) },
    { icon: "⭐", label: "Wünsche", class: "k-wish", badge: openWishes.length, current: state.panel?.kind === "wishes", onClick: () => openPanel({ kind: "wishes" }) },
    "-",
    { icon: "💶", label: "Ausgaben", after: lock, current: state.panel?.kind === "budget", onClick: () => openPanel({ kind: "budget" }) },
    ...extra,
    "-",
    // Küchen-Display wieder zum normalen Gerät machen (nur mit Eltern-PIN)
    { icon: "🚪", label: "Küchenmodus beenden", after: lock, class: "k-exit",
      onClick: () => (ctx.me.parent_unlocked ? stopKitchen().catch(() => openPanel({ kind: "exit" })) : openPanel({ kind: "exit" })) },
  ], { className: "k-menu-btn" });
}

/** Bereiche, die nur nach der Eltern-PIN aufgehen und nach 2 Minuten wieder sperren. */
const isLocked = (kind) => kind === "budget" || kind in kitchenViews;

// ---------- Wochenansicht ----------

// Wochenansicht als Zeitleiste: jede Tagesspalte zeigt 07:00–19:00 und lässt sich einzeln scrollen
const WEEK_FROM = 7, WEEK_TO = 19;

/** Termine eines Tages: ganztägige und zeitliche (mit Minuten ab Mitternacht und Spalten bei Überschneidung). */
export function splitDay(events, day) {
  const dayStart = startOfDay(day);
  const dayEnd = addDays(dayStart, 1);
  const mine = events.filter((e) => new Date(e.start) < dayEnd && (new Date(e.start) >= dayStart || new Date(e.end || e.start) > dayStart));
  const allDay = mine.filter((e) => e.all_day).sort((a, b) => !!b.birthday - !!a.birthday || a.title.localeCompare(b.title));
  const timed = mine.filter((e) => !e.all_day).map((e) => {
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
function allDayChip(e, onEvent = showEvent, who = people(e)) {
  if (e.birthday) return h("button", { class: "k-tl-chip bday", onclick: () => onEvent(e) }, birthdayLabel(e));
  return h("button", { class: "k-tl-chip", style: `--c:${who.length === 1 ? who[0].color : "var(--accent)"}`, onclick: () => onEvent(e) },
    eventPic(e), " ", e.title);
}

const nowMinutes = () => { const d = new Date(); return d.getHours() * 60 + d.getMinutes(); };

function weekGrid(events, meals = []) {
  return weekTimeline({
    week: state.week, events, meals, parents: state.parents, ho: state.ho, profiles: state.profiles,
    onEvent: showEvent, onNew: newEvent, onMeals: () => switchView("meals"),
    onPaintNow: (paint) => { state.paintNow = paint; },
  });
}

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
  const today = iso(new Date());
  const days = Array.from({ length: 7 }, (_, i) => addDays(week, i));
  const scrollers = [];
  let now = null;
  const columns = days.map((d, i) => {
    const key = iso(d);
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
        h("span", { class: "k-wt-time" }, timeOf(e.start)),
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
    scroller.addEventListener("scroll", marks, { passive: true });
    scrollers.push([scroller, marks]);
    return h("section", { class: `k-day k-wday ${key === today ? "today" : ""} ${past ? "past" : ""} ${i >= 5 ? "weekend" : ""}` },
      h("div", { class: "k-dayhead" }, h("span", {}, WEEKDAYS[i]), h("strong", {}, d.getDate()),
        past ? null : h("button", { class: "k-day-add", "aria-label": `Termin am ${dateDe(d)} anlegen`, onclick: () => newEvent(key) }, "+")),
      h("div", { class: "k-wt-allday" },
        ho && isWorkday(key) ? h("div", { class: "ho-row" }, parents.map((p) => homeofficeToggle(ho, key, p, { compact: true }))) : null,
        allDay.map((e) => allDayChip(e, showEvent, people(e)))),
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

// ---------- Tagesansicht: Zeitleiste wie im Google-Kalender, daneben das Essen ----------

function dayView(events, meals = []) {
  const key = iso(state.day);
  const { allDay, timed } = splitDay(events, state.day);
  const isToday = key === iso(new Date());
  const past = key < iso(new Date());
  const minutes = (d) => d.getHours() * 60 + d.getMinutes();

  const now = isToday ? h("div", { class: "k-tl-now", "aria-hidden": "true" }) : null;
  const paintNow = () => { if (now) now.style.top = `calc(var(--hour) * ${minutes(new Date()) / 60})`; };
  paintNow();
  state.paintNow = paintNow;

  const hours = Array.from({ length: 24 }, (_, hr) => {
    const at = `${String(hr).padStart(2, "0")}:00`;
    return h("div", { class: "k-tl-hour", style: `top: calc(var(--hour) * ${hr})` },
      h("span", { class: "k-tl-label" }, hr ? at : ""),
      h("button", { class: "k-tl-slot", "aria-label": `Termin um ${at} Uhr anlegen`, disabled: past, onclick: () => newEvent(key, at) }));
  });
  const blocks = timed.map(({ e, s, end, col, cols }) => {
    const who = people(e);
    const color = who.length === 1 ? who[0].color : "var(--accent)";
    const short = end - s < 50;
    const roomy = end - s >= 90;
    return h("button", {
      class: `k-tl-event ${short ? "short" : ""}`,
      style: `--c:${color}; top: calc(var(--hour) * ${s / 60}); height: calc(var(--hour) * ${(end - s) / 60} - 2px); left: calc(${col} * 100% / ${cols}); width: calc(100% / ${cols} - 4px)`,
      onclick: () => showEvent(e),
    },
      h("span", { class: "k-tl-title" }, h("span", { "aria-hidden": "true" }, eventPic(e), " "), e.title),
      h("span", { class: "k-tl-time" }, `${timeOf(e.start)}–${timeOf(e.end)}`, e.location ? ` · ${e.location}` : ""),
      !roomy ? null : h("span", { class: "k-tl-who" }, who.length ? who.map((p) => face(p, 26)) : h("span", { class: "k-all" }, "Alle")),
      roomy && e.bring ? h("span", { class: "k-tl-info" }, `🎒 ${e.bring}`) : null);
  });
  const scroller = h("div", { class: "k-tl-scroll" },
    h("div", { class: "k-tl-body" }, hours, h("div", { class: "k-tl-events" }, blocks), now));
  // Start: eine Stunde vor jetzt (heute), sonst kurz vor dem ersten Termin, sonst 7 Uhr
  const startHour = isToday ? minutes(new Date()) / 60 - 1 : timed.length ? timed[0].s / 60 - 0.5 : 7;
  requestAnimationFrame(() => {
    const hourPx = parseFloat(getComputedStyle(scroller).getPropertyValue("--hour")) || 56;
    scroller.scrollTop = Math.max(0, startHour * hourPx);
  });

  return h("div", { class: `k-dayview ${isToday ? "today" : ""}` },
    h("section", { class: "k-timeline" },
      allDay.length
        ? h("div", { class: "k-tl-allday" }, h("span", { class: "k-tl-label" }, "ganztägig"),
            h("div", { class: "k-tl-allday-items" }, allDay.map((e) => allDayChip(e))))
        : null,
      scroller),
    h("aside", { class: "k-dv-meals", "aria-label": "Homeoffice und Essen" },
      ...(isWorkday(key) ? [h("h3", {}, "🏠 Homeoffice"), ...state.parents.map((p) => homeofficeToggle(state.ho, key, p))] : []),
      h("h3", {}, "🍽️ Essen"),
      SLOTS.map(([slot, icon, name]) => {
        const m = meals.find((x) => x.day === key && x.slot === slot);
        return h("button", { class: "k-dv-meal", onclick: () => openPanel(m ? { kind: "meal", meal: m } : { kind: "meal", day: key, slot }) },
          h("span", { class: "quiet" }, `${icon} ${name}`),
          m ? h("strong", {}, dishPic(m.image, "k-meal-mini"), ` ${m.title}`) : h("span", { class: "quiet" }, "＋ eintragen"));
      })));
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

// ---------- Monatsansicht: Kalenderblatt, Tag antippen = Tagesansicht ----------

function monthGrid(events) {
  return monthCalendar({
    month: state.month, events, parents: state.parents, ho: state.ho, profiles: state.profiles,
    onDay: (d) => { touch(); state.range = "day"; setFocus(d); redraw(); },
  });
}

/** Erster und letzter Tag, die die Monatsansicht zeigt (ganze Wochen ab Montag). */
export function monthSpan(month) {
  const first = monthOf(month);
  const weeks = Math.ceil((((first.getDay() + 6) % 7) + daysInMonth(first)) / 7);
  return { start: mondayOf(first), days: weeks * 7 };
}

/**
 * Monatsansicht: je Tag der erste Termin und „+x“.
 * @param opts { month (erster Tag), events, parents, ho, profiles (id → Profil), onDay(d) }
 */
function monthCalendar({ month, events, parents = [], ho = null, profiles = {}, onDay }) {
  const people = (e) => e.profile_ids.map((id) => profiles[id]).filter(Boolean);
  const first = monthOf(month);
  const start = mondayOf(first);
  const last = addDays(first, daysInMonth(first) - 1);
  const weeks = Math.ceil((((first.getDay() + 6) % 7) + daysInMonth(first)) / 7);
  const today = iso(new Date());
  const byDay = new Map();
  for (const e of events) {
    const k = iso(new Date(e.start));
    if (!byDay.has(k)) byDay.set(k, []);
    byDay.get(k).push(e);
  }
  const cells = Array.from({ length: weeks * 7 }, (_, i) => {
    const d = addDays(start, i);
    const key = iso(d);
    const inMonth = d >= first && d <= last;
    const items = inMonth ? (byDay.get(key) || []).sort(byBirthdayFirst) : [];
    return h("button", {
      class: `k-mcell ${inMonth ? "" : "out"} ${key === today ? "today" : ""} ${key < today ? "past" : ""} ${i % 7 >= 5 ? "weekend" : ""}`,
      "aria-label": `${dayOf(d)}: ${items.length ? items.map((e) => e.title).join(", ") : "frei"}`,
      onclick: () => onDay(d),
    },
      h("span", { class: "k-mnum" }, d.getDate(),
        inMonth && ho ? parents.filter((p) => ho.has(`${key}|${p.id}`)).map((p) =>
          h("span", { class: "k-mho", title: `${p.name} Homeoffice` }, "🏠", face(p, 14))) : null),
      items.length ? (() => {
        const e = items[0];
        const who = people(e);
        if (e.birthday) return h("span", { class: "k-mchip bday" }, birthdayLabel(e));
        return h("span", { class: "k-mchip", style: `--c:${who.length === 1 ? who[0].color : "var(--accent)"}` },
          e.all_day ? null : h("span", { class: "k-mtime" }, timeOf(e.start)), ` ${e.title}`);
      })() : null,
      items.length > 1 ? h("span", { class: "k-mmore", "aria-hidden": "true" }, `+${items.length - 1}`) : null);
  });
  return h("div", { class: "k-month", style: `--weeks:${weeks}` },
    WEEKDAYS.map((w, i) => h("div", { class: `k-mhead ${i >= 5 ? "weekend" : ""}` }, w)),
    cells);
}

function people(e) {
  return e.profile_ids.length ? e.profile_ids.map((id) => state.profiles[id]).filter(Boolean) : [];
}

function closeEvent() {
  document.querySelector(".k-modal")?.remove();
}

function showEvent(e) {
  touch();
  closeEvent();
  const who = people(e);
  const card = h("div", { class: "k-modal", onclick: (ev) => { if (ev.target === ev.currentTarget) closeEvent(); } },
    h("div", { class: "k-card" },
      h("div", { class: "k-card-head" }, h("span", { class: "k-bigpic" }, eventPic(e)), h("h2", {}, e.title)),
      h("p", {}, dayOf(e.start),
        e.all_day ? " · ganztägig" : ` · ${timeOf(e.start)}–${timeOf(e.end)} Uhr`),
      e.birthday ? h("p", { class: "bday-line" }, `🎂 Geburtstag${e.birthday.age ? ` · wird ${e.birthday.age}` : ""} · jedes Jahr`) : null,
      h("div", { class: "k-who big" }, who.length ? who.map((p) => h("span", { class: "k-person" }, face(p, 40), p.name)) : "Ganze Familie"),
      e.location ? h("p", {}, `📍 ${e.location}`) : null,
      e.description && !e.birthday ? h("p", {}, e.description) : null,
      e.bring ? h("p", {}, `🎒 Mitnehmen: ${e.bring}`) : null,
      e.pickup ? h("p", {}, `🚗 Bringt/holt: ${e.pickup}`) : null,
      e.note ? h("p", {}, `📝 ${e.note}`) : null,
      h("div", { class: "k-card-actions" },
        h("button", { class: "btn big secondary", onclick: () => editEvent(e, card.firstChild) }, "✏️ Bearbeiten"),
        h("button", { class: "btn big", onclick: closeEvent }, "Schließen"))));
  document.querySelector(".kitchen")?.append(card);
}

/** Neuer Termin an der Küchenwand (geht in den Google-Kalender „Familie“, wenn eingerichtet). */
function newEvent(day, at = "") {
  touch();
  closeEvent();
  const body = h("div", { class: "k-card" });
  const card = h("div", { class: "k-modal", onclick: (ev) => { if (ev.target === ev.currentTarget) closeEvent(); } }, body);
  document.querySelector(".kitchen")?.append(card);
  editEvent(null, body, day, at);
}

/** Anlegen/Bearbeiten an der Küchenwand: erst Eltern-PIN, nach dem Speichern sofort wieder sperren. */
function editEvent(e, cardBody, day = null, at = "") {
  touch();
  const done = async () => {
    closeEvent();
    if (state.ctx.me.parent_unlocked && !isLocked(state.panel?.kind)) {
      try { const m = await api("/auth/lock", { method: "POST" }); state.ctx.setMe(m); state.ctx.me = m; } catch { /* abgemeldet */ }
    }
    redraw();
  };
  const show = () => cardBody.replaceChildren(
    e ? h("div", { class: "k-card-head" }, h("span", { class: "k-bigpic" }, eventPic(e)), h("h2", {}, `${e.title} bearbeiten`))
      : h("div", { class: "k-card-head" }, h("span", { class: "k-bigpic" }, dateIcon(day ? `${day}T12:00` : undefined)), h("h2", {}, "Neuer Termin")),
    eventEditor({ e, day, at, profiles: state.allProfiles, kitchen: true, onDone: done, onCancel: done }));
  if (state.ctx.me.parent_unlocked) return show();
  const gate = h("div");
  cardBody.replaceChildren(h("h2", {}, e ? "🔒 Termin bearbeiten" : "🔒 Neuer Termin"), gate);
  parentGate(gate, e ? "Termine bearbeiten nur Eltern. Wer bist du?" : "Termine anlegen nur Eltern. Wer bist du?", show, closeEvent);
}

// ---------- Seitenleiste: Listen und Budget ----------

async function fillPanel(panel) {
  const p = state.panel;
  const close = h("button", { class: "k-btn", "aria-label": "Schließen", onclick: closePanel }, "✕");
  const body = h("div", { class: "k-panel-body" });
  if (p.kind === "exit") {
    // Erst Eltern-PIN, dann Küchenmodus beenden
    if (state.ctx.me.parent_unlocked) return stopKitchen();
    panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, "🚪 Küchenmodus beenden"), close), body);
    return parentGate(body, "Küchenmodus beenden darf nur ein Elternteil. Wer bist du?", redraw);
  }
  if (isLocked(p.kind)) {
    const extra = kitchenViews[p.kind];
    const title = extra ? extra.label : "Ausgaben";
    if (!state.ctx.me.parent_unlocked) {
      panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, `🔒 ${title}`), close), body);
      return budgetLogin(body, title);
    }
    const countdown = h("span", { class: "k-countdown", "aria-live": "off" });
    state.lockDeadline = Date.now() + (state.ctx.me.locks_in ?? 120) * 1000;
    state.countdown = countdown;
    paintCountdown();
    panel.append(
      h("div", { class: "k-panel-head" },
        h("h2", {}, `🔓 ${title}`), countdown,
        h("button", { class: "btn secondary", onclick: lockBudget }, "Sperren"), close),
      body);
    // Jede Berührung im Bereich verlängert die 2 Minuten
    const extend = () => { state.lockDeadline = Date.now() + (state.ctx.me.locks_in ?? 120) * 1000; };
    body.addEventListener("pointerdown", extend);
    try {
      if (extra) await extra.view(body, { kitchen: true });
      else await budgetView(body, { kitchen: true, onChange: extend });
    } catch (err) {
      if (err.code === "pin_required") return lockBudget();
      throw err;
    }
    return;
  }
  if (p.kind === "meal") {
    const day = p.meal?.day ?? p.day;
    const slotLabel = SLOTS.find(([k]) => k === (p.meal?.slot ?? p.slot))?.[2] ?? "";
    const remove = p.meal ? h("button", { class: "btn secondary", onclick: async () => { await api(`/meals/${p.meal.id}`, { method: "DELETE" }); closePanel(); } }, "🗑️ Löschen") : null;
    panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, `🍽️ ${dayOf(`${day}T12:00`)} · ${slotLabel}`), close), body);
    body.append(mealForm({ meal: p.meal ?? null, day: p.day, slot: p.slot, kitchen: true, onSaved: closePanel, onCancel: closePanel }), remove ?? "");
    return;
  }
  if (p.kind === "kita") {
    panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, "🧒 KiTa-Speiseplan"), close), body);
    return kitaView(body, { kitchen: true });
  }
  if (p.kind === "wishes") {
    panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, "⭐ Wünsche"), close), body);
    return wishPanel(body);
  }
  panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, p.kind === "shopping" ? "🛒 Einkaufsliste" : "📋 Listen"), close), body);
  await listsView(body, { kitchen: true, openId: p.listId, onChange: refreshBadges });
}

/** Wünsche am Küchen-Display: Kinder tippen ihr Gesicht und wünschen sich etwas. */
async function wishPanel(body) {
  const list = h("div");
  const start = (child) => wishFlow(body, {
    who: child,
    send: (wish) => api("/wishes", { method: "POST", body: { ...wish, profile_id: child.id } }),
    onDone: () => { touch(); wishPanel(body); refreshWishBadge(); },
    onCancel: () => wishPanel(body),
  });
  body.replaceChildren(
    h("div", { class: "wish-kids" },
      h("span", { class: "wish-pic", "aria-hidden": "true" }, "⭐"),
      state.children.map((c) => h("button", { class: "wish-kid", "aria-label": `${c.name} wünscht sich etwas`, onclick: () => start(c) }, face(c, 96)))),
    list);
  await wishesView(list, { canDecide: state.ctx.me.parent_unlocked, profiles: state.allProfiles, onChange: refreshWishBadge });
}

async function refreshWishBadge() {
  touch();
  const n = (await api("/wishes?status=open")).length;
  document.querySelector(".k-head .menu")?.setBadge("k-wish", n);
}

function budgetLogin(body, title = "Ausgaben") {
  parentGate(body, `${title === "Ausgaben" ? "Die Ausgaben" : `Die ${title}`} sehen nur Eltern. Wer bist du?`, redraw);
}

/** Elternteil wählen und PIN eingeben; danach onUnlocked(). */
function parentGate(body, question, onUnlocked, onCancel = null) {
  const choose = (parent) => {
    body.replaceChildren(pinPad({
      profile: parent,
      title: `PIN für ${parent.name}`,
      onSubmit: async (pin) => {
        await api("/auth/profile", { method: "POST", body: { profile_id: parent.id, pin } });
        const m = await api("/auth/me");
        state.ctx.setMe(m);
        state.ctx.me = m;
        onUnlocked();
      },
      onCancel: () => parentGate(body, question, onUnlocked, onCancel),
      cancelLabel: "Zurück",
      extra: h("p", { class: "quiet" }, "Sperrt nach kurzer Zeit ohne Berührung von selbst wieder."),
    }));
  };
  body.replaceChildren(...[
    h("p", { class: "gate-question" }, question),
    h("div", { class: "profiles gate-profiles" }, state.parents.map((p) =>
      h("button", { class: "profile", style: `background:${p.color}22`, onclick: () => choose(p) }, face(p, 88), h("strong", {}, p.name)))),
    onCancel ? h("button", { class: "btn secondary", onclick: onCancel }, "Abbrechen") : null].filter(Boolean));
}

function paintCountdown() {
  if (!state.countdown) return;
  const left = Math.max(0, Math.round((state.lockDeadline - Date.now()) / 1000));
  state.countdown.textContent = `sperrt in ${Math.floor(left / 60)}:${String(left % 60).padStart(2, "0")}`;
  if (left === 0) lockBudget();
}

async function lockBudget() {
  state.countdown = null;
  state.lockDeadline = null;
  try {
    state.ctx.setMe(await api("/auth/lock", { method: "POST" }));
  } catch { /* Gerät abgemeldet: render() zeigt die Anmeldung */ }
  if (isLocked(state.panel?.kind)) state.panel = null;
  redraw();
}

async function stopKitchen() {
  const me = await api("/auth/kitchen", { method: "DELETE" });
  const ctx = state.ctx;
  leaveKitchen();
  ctx.setMe(me);
  ctx.render();
}

/** Küchen-Ansicht verlassen (Küchenmodus beendet oder Gerät abgemeldet). */
export function leaveKitchen() {
  stopTimers();
  state = null;
  document.body.classList.remove("kitchen-mode");
}

function switchView(view) {
  touch();
  closeEvent();
  state.view = view;
  state.panel = null;
  redraw();
}

function openPanel(panel) {
  touch();
  closeEvent();
  state.panel = panel;
  redraw();
}

async function closePanel() {
  const wasBudget = isLocked(state.panel?.kind);
  state.panel = null;
  // Ausgaben nach dem Schließen sofort wieder sperren
  if (wasBudget && state.ctx.me.parent_unlocked) return lockBudget();
  redraw();
}

async function refreshBadges() {
  touch();
  const lists = await api("/lists");
  const shopping = lists.find((l) => l.kind === "shopping");
  document.querySelector(".k-head .menu")?.setBadge("k-shop", shopping?.open_count ?? 0);
}

/** Alle drei Ansichten auf einen Tag ausrichten (Tag, seine Woche, sein Monat). */
function setFocus(d) {
  state.day = startOfDay(d);
  state.week = mondayOf(d);
  state.month = monthOf(d);
}

/** Der Tag, auf den die aktuelle Ansicht zeigt: heute, wenn er darin liegt, sonst ihr erster Tag. */
function focusDay() {
  const today = startOfDay(new Date());
  if (state.range === "day") return state.day;
  if (state.range === "month") return iso(monthOf(today)) === iso(state.month) ? today : state.month;
  return iso(mondayOf(today)) === iso(state.week) ? today : state.week;
}

function switchRange(r) {
  touch();
  closeEvent();
  setFocus(focusDay());
  state.range = r;
  redraw();
}

function goTo(d) {
  touch();
  setFocus(d);
  redraw();
}

function move(n) {
  touch();
  const range = state.view === "meals" ? "week" : state.range;
  if (range === "day") setFocus(addDays(state.day, n));
  else if (range === "month") setFocus(new Date(state.month.getFullYear(), state.month.getMonth() + n, 1));
  else setFocus(addDays(state.week, 7 * n));
  // Danach in dieselbe Richtung vorausladen, damit das Weiterblättern sofort geht
  Promise.resolve(redraw()).then(() => {
    const next = range === "day" ? addDays(state.day, n)
      : range === "month" ? new Date(state.month.getFullYear(), state.month.getMonth() + n, 1) : addDays(state.week, 7 * n);
    const span = `from=${iso(next)}&days=${range === "day" ? 1 : range === "month" ? daysInMonth(next) : 7}`;
    preload(`/calendar?${span}`, `/meals?${span}`, `/homeoffice?${span}`);
  });
}

function redraw() {
  return state?.ctx.render();
}

// ---------- Zeitgeber: Uhr, Leerlauf, Auffrischen ----------

function touch() {
  if (state) state.lastTouch = Date.now();
}

function startTimers() {
  state.lastTouch = Date.now();
  state.lastRefresh = Date.now();
  document.addEventListener("pointerdown", touch, { capture: true });
  // Termin-Erinnerungen der Eltern: Strato hat keinen Zeitplaner, das Küchen-Display stößt jede Minute an
  state.timers.push(setInterval(() => api("/reminders/tick").catch(() => {}), 60_000));
  state.timers.push(setInterval(() => {
    state.paintClock?.();
    state.paintNow?.();
    paintCountdown();
    const idle = Date.now() - state.lastTouch;
    // Ohne Berührung zurück zur Grundansicht: aktuelle Woche, nichts geöffnet
    const modal = document.querySelector(".k-modal");
    if (idle > IDLE_CLOSE_MS && (state.panel || modal || state.view !== "calendar" || state.range !== "week" || iso(state.week) !== iso(mondayOf(new Date())))) {
      closeEvent();
      setFocus(new Date());
      state.range = "week";
      state.view = "calendar";
      if (state.panel) closePanel(); else redraw();
      return;
    }
    if (!state.panel && !modal && Date.now() - state.lastRefresh > REFRESH_MS) {
      state.lastRefresh = Date.now();
      if (iso(state.week) !== iso(mondayOf(new Date())) && idle > IDLE_CLOSE_MS) state.week = mondayOf(new Date());
      redraw();
    }
  }, 1000));
}

function stopTimers() {
  state?.timers.forEach(clearInterval);
  document.removeEventListener("pointerdown", touch, { capture: true });
}
