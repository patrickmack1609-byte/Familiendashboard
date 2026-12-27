// Küchen-Display: 7-Zoll-Touchscreen im Querformat (Pi 3 B+ im Kiosk-Browser).
// Grundansicht ist der Familienkalender, ohne eigene Wahl (Stern) die Woche mit Stunden. Listen und Ausgaben öffnen
// sich als Seitenleiste und schließen nach kurzer Zeit ohne Berührung von selbst,
// damit an der Wand immer wieder der Kalender steht. Die Ausgaben brauchen die Eltern-PIN
// und sperrt danach automatisch wieder.

import { h, api, load, preload, showKnownFirst, timeOf, whenOf, lastDayOf, dayOf, face, pinPad, hamburgerMenu, kitchenViews, dishPic, dateIcon, eventPic } from "./ui.js";
import { listsView } from "./lists.js";
import { budgetView } from "./budget.js";
import { wishFlow, wishesView } from "./wishes.js";
import { eventEditor } from "./events.js";
import { homeofficeToggle, isWorkday } from "./homeoffice.js";
import { calendarPane, viewPicker, countPicker, swipe, resetScroll, loadRange, loadBirthdays, pieces, spanOf, stepped, dateLabel, showsToday, SHORT, isView,
  splitDay, allDayChip, weekTimeline, startOfDay, plusDays as addDays } from "./calendar.js";
import { loadKita, kitaView } from "./kita.js";
import { mealForm, kitchenMealGrid, SLOTS } from "./meals.js";

const IDLE_CLOSE_MS = 90_000;          // Seitenleiste schließt nach 90 s ohne Berührung
const REFRESH_MS = 5 * 60_000;         // Kalender alle 5 Minuten neu laden
const SETTLE_MS = 8000;                 // Neues vom Server erst zeigen, wenn gerade niemand tippt
const REFRESH_IDLE_MS = 30_000;         // und regelmäßig neu zeichnen nur, wenn länger niemand da war
const WARM_MS = 15 * 60_000;            // Nachbarwochen so oft auffrischen
const NIGHT = ["22:00", "06:00"];        // dazwischen schwarz, Antippen weckt
const NIGHT_AFTER_MS = 2 * 60_000;     // so lange nach der letzten Berührung wieder schwarz
const WEEKDAYS = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"];
const VIEW_KEY = "fd-kueche-ansicht";    // Standardansicht dieses Displays
const COUNT_KEY = "fd-kueche-tage";      // Anzahl Tage in „Mehrere Tage“

const read = (key) => { try { return localStorage.getItem(key); } catch { return null; } };
let favourite = isView(read(VIEW_KEY)) ? read(VIEW_KEY) : null;
let count = [2, 3, 4, 5, 6, 7].find((n) => n === Number(read(COUNT_KEY))) ?? 4;
const standardView = () => favourite ?? "weekhours";
/** Merkt sich eine Wahl für dieses Display (ohne Speicher gilt sie bis zum Neuladen). */
function remember(key, value) {
  try { if (value) localStorage.setItem(key, value); else localStorage.removeItem(key); } catch { /* siehe oben */ }
}

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;

let state = null;   // bleibt zwischen Neuzeichnungen erhalten
let drawing = 0;    // nur die jüngste Zeichnung zählt, falls schnell hintereinander getippt wird
let drawn = 0;      // zuletzt fertig gewordene Zeichnung

/** Diese Daten zeigt die Küche sofort aus dem Gedächtnis und frischt sie im Hintergrund auf. */
const WALL_DATA = /^\/(profiles|calendar|birthdays|homeoffice|lists|wishes|meals|kita)\b/;
/** Was eine Änderung an der Wand veraltet. Sperren und Ausgaben ändern am Kalender nichts, Listen nur ihre Zahl im Menü. */
function affectedBy(path) {
  if (/^\/(auth|push|budget|planning)\b/.test(path)) return null;
  if (/^\/(lists|shopping)\b/.test(path)) return /^\/lists\b/;
  if (state) state.dirty = true;
  if (/^\/homeoffice\b/.test(path)) return /^\/homeoffice\b/;
  if (/^\/meals\b/.test(path)) return /^\/meals\b/;
  return WALL_DATA;
}

/**
 * @param app     Wurzel-Element
 * @param ctx     { me, setMe(me), render() } aus app.js
 */
export async function renderKitchen(app, ctx) {
  if (!state) {
    state = { day: startOfDay(new Date()), cal: standardView(), backTo: null, panel: null, timers: [], view: "calendar" };
    showKnownFirst({ keeps: WALL_DATA, affects: affectedBy, onFresh: () => { if (state) state.pending = true; } });
    startTimers(ctx);
  }
  const mine = ++drawing;
  state.pending = state.dirty = false;
  state.ctx = ctx;
  state.lastRefresh = Date.now();
  document.body.classList.add("kitchen-mode");

  // Der Essensplan ist immer eine Woche, sonst gilt der Zeitraum der gewählten Kalenderansicht
  const cal = shownView();
  const [from, days] = spanOf(cal, state.day, count);
  const withMeals = state.view === "meals" || cal === "weekhours" || cal === "day";
  const [data, lists, openWishes, plan, kita] = await Promise.all([
    cal === "birthdays" ? loadBirthdays() : loadRange(from, days),
    load("/lists"),
    load("/wishes?status=open"),
    withMeals ? load(`/meals?from=${iso(from)}&days=${days}`).catch(() => ({ meals: [] })) : { meals: [] },
    state.view === "meals" ? loadKita(iso(from), days) : null,
  ]);
  if (mine !== drawing || !state) return;   // inzwischen wurde weitergetippt
  const { profiles, events = [], ho = new Set() } = data;
  state.ho = ho;
  state.allProfiles = profiles;
  state.children = profiles.filter((p) => p.role === "child");
  state.profiles = Object.fromEntries(profiles.map((p) => [p.id, p]));
  state.parents = profiles.filter((p) => p.role === "parent");
  state.shopping = lists.find((l) => l.kind === "shopping");
  state.openWishes = openWishes.length;

  const clock = h("div", { class: "k-clock" });
  let shown = "";
  const paintClock = () => {
    const now = new Date();
    const text = `${timeOf(now)} ${dayOf(now)}`;
    if (text === shown) return;   // jede Sekunde geprüft, aber nur bei neuer Minute gezeichnet (sonst hat der Pi Dauerlast)
    shown = text;
    clock.replaceChildren(
      h("strong", {}, timeOf(now)),
      h("span", {}, dayOf(now)));
  };
  paintClock();
  state.paintClock = paintClock;

  const today = new Date();
  const current = showsToday(cal, state.day, count);
  // Vorschlag für „＋ Termin“: der gewählte Tag, sonst heute, wenn sichtbar, sonst der erste gezeigte Tag
  const newDay = iso(["day", "monthday", "compact"].includes(cal) || cal === "month" && !current ? state.day : current ? today : from);
  const back = cal === "day" ? state.backTo : null;

  const header = h("header", { class: "k-head" },
    clock,
    h("div", { class: "k-weeknav" },
      h("button", { class: "k-btn", "aria-label": "Zurück", onclick: () => move(-1) }, "‹"),
      dateLabel({ view: cal, day: state.day, count, onPick: goTo }),
      h("button", { class: "k-btn", "aria-label": "Weiter", onclick: () => move(1) }, "›"),
      back ? h("button", { class: "k-btn text", onclick: () => switchCal(back) }, `‹ ${SHORT[back]}`)
        : current ? null : h("button", { class: "k-btn text", onclick: () => goTo(new Date()) }, "Heute")),
    state.view === "calendar"
      ? h("div", { class: "k-views" },
          viewPicker({ view: cal, onPick: (v) => switchCal(v), favourite: standardView,
            setFavourite: (v) => { favourite = v; remember(VIEW_KEY, v); } }),
          cal === "days" ? countPicker(count, (n) => { count = n; remember(COUNT_KEY, n); redraw(); }) : null)
      : null,
    h("nav", { class: "k-actions" },
      state.view === "calendar"
        ? h("button", { class: "k-btn text k-new-event", onclick: () => newEvent(newDay) }, "＋ Termin")
        : null,
      kitchenMenu(ctx)),
  );

  const grid = state.view === "meals"
    ? kitchenMealGrid(Array.from({ length: 7 }, (_, i) => addDays(from, i)), plan.meals, iso(new Date()), {
        weekdays: WEEKDAYS, kita,
        onSlot: (day, slot) => openPanel({ kind: "meal", day, slot }),
        onMeal: (meal) => openPanel({ kind: "meal", meal }),
      })
    : cal === "day" ? dayView(events, plan.meals)
    : cal === "weekhours" ? weekGrid(from, events, plan.meals)
    : h("div", { class: `cal-pane cal-${cal}` }, calendarPane({ ...data, view: cal, day: state.day, from, days, inline: false, limit: monthLimit(days / 7),
        edit: ({ e, day, at, kind }) => (e ? showEvent(e) : newEvent(day, at, kind)),
        select: (d) => goTo(d),
        openDay: (d) => { state.backTo = cal; state.day = d; state.cal = "day"; touch(); redraw(); } }));
  if (state.view === "calendar") swipe(grid, move);
  const root = h("div", { class: "kitchen" }, header, grid);
  app.replaceChildren(root);
  drawn = mine;
  warmUp(cal, withMeals);
  if (state.panel) await mountPanel(root);
}

/** Seitenleiste über den Kalender legen; der bleibt darunter stehen und wird nicht neu gezeichnet. */
async function mountPanel(root) {
  const { kind } = state.panel;
  const panel = h("aside", { class: `k-panel ${kind === "kita" || kind in kitchenViews ? "wide" : ""}`, "aria-label": "Seitenleiste" });
  root.append(h("div", { class: "k-scrim", onclick: closePanel }), panel);
  await fillPanel(panel);
}

function unmountPanel() {
  document.querySelectorAll(".kitchen > .k-scrim, .kitchen > .k-panel").forEach((el) => el.remove());
}

/** Menü mit aktuellem Stand (offener Bereich, Schloss, Zahlen), ohne den Kalender neu zu zeichnen. */
function refreshMenu() {
  document.querySelector(".k-head .menu")?.replaceWith(kitchenMenu(state.ctx));
}

/** Die Zeiträume davor und danach schon holen, damit Blättern sofort geht. */
function warmUp(cal, withMeals) {
  if (cal === "birthdays" || state.view !== "calendar") return;
  const key = `${cal}|${iso(state.day)}|${count}`;
  if (state.warm?.key === key && Date.now() - state.warm.at < WARM_MS) return;
  state.warm = { key, at: Date.now() };
  const { day } = state;
  setTimeout(() => {
    if (state?.warm?.key !== key) return;
    for (const n of [1, -1]) {
      const [from, days] = spanOf(cal, stepped(cal, day, n, count), count);
      preload(...pieces(from, days).flatMap(([f, c]) => [`/calendar?from=${f}&days=${c}`, `/homeoffice?from=${f}&days=${c}`]));
      if (withMeals) preload(`/meals?from=${iso(from)}&days=${days}`);
    }
  }, 400);
}

/** Hamburger-Menü der Küche: Einkauf, Listen, Essen/Kalender, Wünsche und die Eltern-Bereiche (PIN). */
function kitchenMenu(ctx) {
  const { shopping, openWishes } = state;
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
    { icon: "⭐", label: "Wünsche", class: "k-wish", badge: openWishes, current: state.panel?.kind === "wishes", onClick: () => openPanel({ kind: "wishes" }) },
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

/** Ansicht, nach der sich Zeitraum und Beschriftung richten. */
const shownView = () => (state.view === "meals" ? "week" : state.cal);

/** So viele Titel passen im Monatsblatt in einen Tag, ohne dass der Bildschirm scrollt. */
const monthLimit = (weeks) => Math.max(2, Math.floor(((innerHeight - 78) / weeks - 28) / 17));

// ---------- Wochenansicht ----------

function weekGrid(week, events, meals = []) {
  return weekTimeline({
    week, events, meals, parents: state.parents, ho: state.ho, profiles: state.profiles,
    onEvent: showEvent, onNew: newEvent, onMeals: () => switchView("meals"),
    onPaintNow: (paint) => { state.paintNow = paint; },
  });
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
      h("span", { class: "k-tl-time" }, whenOf(e).replace(" Uhr", ""), e.location ? ` · ${e.location}` : ""),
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
            h("div", { class: "k-tl-allday-items" }, allDay.map((e) => allDayChip(e, showEvent, people(e), state.day))))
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
      h("p", {}, lastDayOf(e) === iso(new Date(e.start)) ? `${dayOf(e.start)} · ${whenOf(e)}` : whenOf(e)),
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
function newEvent(day, at = "", kind = undefined) {
  touch();
  closeEvent();
  const body = h("div", { class: "k-card" });
  const card = h("div", { class: "k-modal", onclick: (ev) => { if (ev.target === ev.currentTarget) closeEvent(); } }, body);
  document.querySelector(".kitchen")?.append(card);
  editEvent(null, body, day, at, kind);
}

/** Anlegen/Bearbeiten an der Küchenwand: erst Eltern-PIN, nach dem Speichern sofort wieder sperren. */
function editEvent(e, cardBody, day = null, at = "", kind = undefined) {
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
    eventEditor({ e, day, at, kind, profiles: state.allProfiles, kitchen: true, onDone: done, onCancel: done }));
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
    return parentGate(body, "Küchenmodus beenden darf nur ein Elternteil. Wer bist du?", showPanel);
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
    const wait = h("p", { class: "quiet" }, "Wird geladen …");
    panel.insertBefore(wait, body);
    try {
      if (extra) await extra.view(body, { kitchen: true });
      else await budgetView(body, { kitchen: true, onChange: extend });
    } catch (err) {
      if (err.code === "pin_required") return lockBudget();
      throw err;
    } finally {
      wait.remove();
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
  if (state) state.openWishes = n;
  document.querySelector(".k-head .menu")?.setBadge("k-wish", n);
}

function budgetLogin(body, title = "Ausgaben") {
  parentGate(body, `${title === "Ausgaben" ? "Die Ausgaben" : `Die ${title}`} sehen nur Eltern. Wer bist du?`, showPanel);
}

/** Elternteil wählen und PIN eingeben; danach onUnlocked(). */
function parentGate(body, question, onUnlocked, onCancel = null) {
  const choose = (parent) => {
    body.replaceChildren(pinPad({
      profile: parent,
      title: `PIN für ${parent.name}`,
      onSubmit: async (pin) => {
        const entered = await api("/auth/profile", { method: "POST", body: { profile_id: parent.id, pin } });
        if (!state) return;
        const m = { ...state.ctx.me, ...entered, locks_in: null };   // null = 2 Minuten, bis der Server die genaue Zeit nennt
        state.ctx.setMe(m);
        state.ctx.me = m;
        const kind = state.panel?.kind;
        if (kind === "budget") preload("/budget"); else kitchenViews[kind]?.preload?.();
        onUnlocked();
        api("/auth/me").then((now) => { if (now.locks_in != null) m.locks_in = now.locks_in; }).catch(() => {});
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
  if (isLocked(state.panel?.kind)) state.panel = null;
  if (!state.panel) unmountPanel();   // sofort weg, dann erst dem Server Bescheid geben
  try {
    const m = await api("/auth/lock", { method: "POST" });
    if (!state) return;
    state.ctx.setMe(m);
    state.ctx.me = m;
  } catch { return redraw(); /* Gerät abgemeldet: render() zeigt die Anmeldung */ }
  if (state.dirty || state.pending) redraw(); else refreshMenu();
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
  showKnownFirst();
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
  showPanel();
}

/** Seitenleiste zum aktuellen Stand (neu) aufbauen, z. B. nach der PIN; der Kalender bleibt stehen. */
function showPanel() {
  const root = document.querySelector(".kitchen");
  if (!root || drawn !== drawing) return redraw();   // Kalender wird gerade neu gezeichnet: die Leiste kommt mit
  unmountPanel();
  refreshMenu();
  mountPanel(root).catch((err) => {
    if (["pin_required", "login_required", "profile_required"].includes(err.code)) return redraw();
    root.querySelector(".k-panel-body")?.append(h("p", { class: "error", role: "alert" }, `Laden hat nicht geklappt: ${err.message}`));
  });
}

async function closePanel() {
  const wasBudget = isLocked(state.panel?.kind);
  state.panel = null;
  unmountPanel();                 // sofort weg, alles Weitere danach
  // Ausgaben nach dem Schließen sofort wieder sperren
  if (wasBudget && state.ctx.me.parent_unlocked) return lockBudget();
  if (state.dirty || state.pending) redraw(); else refreshMenu();
}

async function refreshBadges() {
  touch();
  const lists = await api("/lists");
  const shopping = lists.find((l) => l.kind === "shopping");
  if (state) state.shopping = shopping;
  document.querySelector(".k-head .menu")?.setBadge("k-shop", shopping?.open_count ?? 0);
}

function switchCal(view) {
  touch();
  closeEvent();
  state.cal = view;
  state.backTo = null;
  redraw();
}

function goTo(d) {
  touch();
  state.day = startOfDay(d);
  redraw();
}

function move(n) {
  touch();
  const cal = shownView();
  state.day = stepped(cal, state.day, n, count);
  redraw();
}

function redraw() {
  document.querySelector(".kitchen")?.classList.add("busy");   // zeigt nach kurzer Zeit: es wird geladen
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
    if (state.nowMinute !== new Date().getMinutes()) { state.nowMinute = new Date().getMinutes(); state.paintNow?.(); }
    paintCountdown();
    const idle = Date.now() - state.lastTouch;
    paintNight(idle);
    // Ohne Berührung zurück zur Standardansicht: heute, nichts geöffnet
    const modal = document.querySelector(".k-modal, .cal-jump dialog");
    if (idle > IDLE_CLOSE_MS && (state.panel || modal || state.view !== "calendar" || state.cal !== standardView() || iso(state.day) !== iso(new Date()))) {
      closeEvent();
      state.day = startOfDay(new Date());
      state.cal = standardView();
      state.backTo = null;
      resetScroll();
      state.view = "calendar";
      if (state.panel) closePanel(); else redraw();
      return;
    }
    const menuOpen = idle < IDLE_CLOSE_MS && document.querySelector(".k-head .menu-panel:not([hidden])");
    if (!state.panel && !modal && !menuOpen && (state.pending ? idle > SETTLE_MS : idle > REFRESH_IDLE_MS && Date.now() - state.lastRefresh > REFRESH_MS)) {
      state.lastRefresh = Date.now();
      if (idle > IDLE_CLOSE_MS) resetScroll();   // Zeitleiste folgt der Uhrzeit
      redraw();
    }
  }, 1000));
}

/**
 * Nachts ein schwarzes Bild über allem. Das Display bekommt weiter ein Signal, denn ohne Signal zeigt es ein
 * buntes Testbild. Die weckende Berührung landet nur auf dem Schwarz und löst darunter nichts aus.
 */
function paintNight(idle) {
  const now = timeOf(new Date()).slice(0, 5);
  const dark = (now >= NIGHT[0] || now < NIGHT[1]) && idle > NIGHT_AFTER_MS && !window.DEMO_DATEN;
  const cover = document.querySelector(".k-night");
  if (!dark) { if (cover && !cover.classList.contains("waking")) cover.remove(); return; }
  if (cover) return;
  const el = h("div", { class: "k-night", "aria-hidden": "true",
    onpointerdown: () => el.classList.add("waking"),            // sofort durchsichtig, fängt den Tipp aber noch ab
    onclick: (ev) => { ev.stopPropagation(); el.remove(); },
    onpointerup: () => setTimeout(() => el.remove(), 400),      // Wischen löst kein click aus
    onpointercancel: () => el.remove() });
  document.body.append(el);
}

function stopTimers() {
  document.querySelector(".k-night")?.remove();
  state?.timers.forEach(clearInterval);
  document.removeEventListener("pointerdown", touch, { capture: true });
}
