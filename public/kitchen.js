// Küchen-Display: 10,1"-Touchscreen im Querformat (Pi 3 B+ im Kiosk-Browser).
// Grundansicht ist der Familienkalender als Wochenansicht. Listen und Budget öffnen
// sich als Seitenleiste und schließen nach kurzer Zeit ohne Berührung von selbst,
// damit an der Wand immer wieder der Kalender steht. Das Budget braucht die Eltern-PIN
// und sperrt danach automatisch wieder.

import { h, api, timeOf, dayOf, dateDe, face, pinPad, themeSwitch } from "./ui.js";
import { listsView } from "./lists.js";
import { budgetView } from "./budget.js";
import { wishFlow, wishesView } from "./wishes.js";
import { eventEditor } from "./events.js";
import { mealForm, mealLine, kitchenMealGrid, SLOTS } from "./meals.js";

const IDLE_CLOSE_MS = 90_000;          // Seitenleiste schließt nach 90 s ohne Berührung
const REFRESH_MS = 5 * 60_000;         // Kalender alle 5 Minuten neu laden
const WEEKDAYS = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"];

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
const mondayOf = (d) => { const x = startOfDay(d); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x; };
const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
function isoWeek(d) {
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
    state = { week: mondayOf(new Date()), panel: null, timers: [], view: "calendar" };
    startTimers(ctx);
  }
  state.ctx = ctx;
  state.lastRefresh = Date.now();
  document.body.classList.add("kitchen-mode");

  const [events, profiles, lists, openWishes, plan] = await Promise.all([
    api(`/calendar?from=${iso(state.week)}&days=7`),
    api("/profiles"),
    api("/lists"),
    api("/wishes?status=open"),
    api(`/meals?from=${iso(state.week)}&days=7`).catch(() => ({ meals: [] })),
  ]);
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

  const thisWeek = iso(state.week) === iso(mondayOf(new Date()));
  const sunday = addDays(state.week, 6);
  const range = `${dateDe(state.week)} – ${dateDe(sunday)}`;

  const header = h("header", { class: "k-head" },
    clock,
    h("div", { class: "k-weeknav" },
      h("button", { class: "k-btn", "aria-label": "Vorige Woche", onclick: () => moveWeek(-1) }, "‹"),
      h("div", { class: "k-week" }, h("strong", {}, `KW ${isoWeek(state.week)}`), h("span", {}, range)),
      h("button", { class: "k-btn", "aria-label": "Nächste Woche", onclick: () => moveWeek(1) }, "›"),
      thisWeek ? null : h("button", { class: "k-btn text", onclick: () => { state.week = mondayOf(new Date()); redraw(); } }, "Heute")),
    h("nav", { class: "k-actions" },
      state.view === "calendar"
        ? h("button", { class: "k-btn text k-new-event", onclick: () => newEvent(thisWeek ? iso(new Date()) : iso(state.week)) }, "＋ Termin")
        : null,
      h("button", { class: `k-btn text k-shop ${state.panel?.kind === "shopping" ? "active" : ""}`, onclick: () => openPanel({ kind: "shopping", listId: shopping?.id }) },
        "🛒 Einkauf", shopping?.open_count ? h("span", { class: "badge" }, shopping.open_count) : null),
      h("button", { class: `k-btn text ${state.panel?.kind === "lists" ? "active" : ""}`, onclick: () => openPanel({ kind: "lists" }) }, "📋 Listen"),
      h("button", { class: `k-btn text k-meals-btn ${state.view === "meals" ? "active" : ""}`, onclick: () => switchView(state.view === "meals" ? "calendar" : "meals") },
        state.view === "meals" ? "📅 Kalender" : "🍽️ Essen"),
      h("button", { class: `k-btn text k-wish ${state.panel?.kind === "wishes" ? "active" : ""}`, onclick: () => openPanel({ kind: "wishes" }) },
        "⭐ Wünsche", openWishes.length ? h("span", { class: "badge" }, openWishes.length) : null),
      h("button", { class: `k-btn text ${state.panel?.kind === "budget" ? "active" : ""}`, onclick: () => openPanel({ kind: "budget" }) },
        ctx.me.parent_unlocked ? "🔓 Budget" : "🔒 Budget")),
  );

  const grid = state.view === "meals"
    ? kitchenMealGrid(Array.from({ length: 7 }, (_, i) => addDays(state.week, i)), plan.meals, iso(new Date()), {
        weekdays: WEEKDAYS,
        onSlot: (day, slot) => openPanel({ kind: "meal", day, slot }),
        onMeal: (meal) => openPanel({ kind: "meal", meal }),
      })
    : weekGrid(events, plan.meals);
  const panel = state.panel ? h("aside", { class: "k-panel", "aria-label": "Seitenleiste" }) : null;
  const scrim = state.panel ? h("div", { class: "k-scrim", onclick: closePanel }) : null;
  app.replaceChildren(h("div", { class: "kitchen" }, header, grid, scrim, panel));
  if (panel) await fillPanel(panel);
}

// ---------- Wochenansicht ----------

function weekGrid(events, meals = []) {
  const today = iso(new Date());
  const days = Array.from({ length: 7 }, (_, i) => addDays(state.week, i));
  const byDay = new Map(days.map((d) => [iso(d), []]));
  for (const e of events) byDay.get(iso(new Date(e.start)))?.push(e);
  return h("div", { class: "k-grid" }, days.map((d, i) => {
    const key = iso(d);
    const items = byDay.get(key).sort((a, b) => (b.all_day - a.all_day) || a.start.localeCompare(b.start));
    const past = key < today;
    return h("section", { class: `k-day ${key === today ? "today" : ""} ${past ? "past" : ""} ${i >= 5 ? "weekend" : ""}` },
      h("div", { class: "k-dayhead" }, h("span", {}, WEEKDAYS[i]), h("strong", {}, d.getDate()),
        past ? null : h("button", { class: "k-day-add", "aria-label": `Termin am ${dateDe(d)} anlegen`, onclick: () => newEvent(key) }, "+")),
      h("div", { class: "k-events" },
        items.length ? items.map(eventChip) : h("div", { class: "k-free", "aria-label": "frei" }, "·")),
      mealLine(meals.filter((m) => m.day === key), () => switchView("meals")));
  }));
}

function people(e) {
  return e.profile_ids.length ? e.profile_ids.map((id) => state.profiles[id]).filter(Boolean) : [];
}

function eventChip(e) {
  const who = people(e);
  const color = who.length === 1 ? who[0].color : "var(--accent)";
  return h("button", { class: `k-event ${e.all_day ? "allday" : ""}`, style: `--c:${color}`, onclick: () => showEvent(e) },
    h("span", { class: "k-time" }, e.all_day ? "ganztags" : timeOf(e.start)),
    h("span", { class: "k-title" }, h("span", { class: "k-pic", "aria-hidden": "true" }, e.image), e.title),
    h("span", { class: "k-who" }, who.length ? who.map((p) => face(p, 32)) : h("span", { class: "k-all" }, "Alle")),
    e.bring ? h("span", { class: "k-note" }, `🎒 ${e.bring}`) : null,
    e.pickup ? h("span", { class: "k-note" }, `🚗 ${e.pickup}`) : null);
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
      h("div", { class: "k-card-head" }, h("span", { class: "k-bigpic" }, e.image), h("h2", {}, e.title)),
      h("p", {}, dayOf(e.start),
        e.all_day ? " · ganztägig" : ` · ${timeOf(e.start)}–${timeOf(e.end)} Uhr`),
      h("div", { class: "k-who big" }, who.length ? who.map((p) => h("span", { class: "k-person" }, face(p, 40), p.name)) : "Ganze Familie"),
      e.location ? h("p", {}, `📍 ${e.location}`) : null,
      e.description ? h("p", {}, e.description) : null,
      e.bring ? h("p", {}, `🎒 Mitnehmen: ${e.bring}`) : null,
      e.pickup ? h("p", {}, `🚗 Bringt/holt: ${e.pickup}`) : null,
      e.note ? h("p", {}, `📝 ${e.note}`) : null,
      h("div", { class: "k-card-actions" },
        h("button", { class: "btn big secondary", onclick: () => editEvent(e, card.firstChild) }, "✏️ Bearbeiten"),
        h("button", { class: "btn big", onclick: closeEvent }, "Schließen"))));
  document.querySelector(".kitchen")?.append(card);
}

/** Neuer Termin an der Küchenwand (geht in den Google-Kalender „Familie“, wenn eingerichtet). */
function newEvent(day) {
  touch();
  closeEvent();
  const body = h("div", { class: "k-card" });
  const card = h("div", { class: "k-modal", onclick: (ev) => { if (ev.target === ev.currentTarget) closeEvent(); } }, body);
  document.querySelector(".kitchen")?.append(card);
  editEvent(null, body, day);
}

/** Anlegen/Bearbeiten an der Küchenwand: erst Eltern-PIN, nach dem Speichern sofort wieder sperren. */
function editEvent(e, cardBody, day = null) {
  touch();
  const done = async () => {
    closeEvent();
    if (state.ctx.me.parent_unlocked && state.panel?.kind !== "budget") {
      try { const m = await api("/auth/lock", { method: "POST" }); state.ctx.setMe(m); state.ctx.me = m; } catch { /* abgemeldet */ }
    }
    redraw();
  };
  const show = () => cardBody.replaceChildren(
    e ? h("div", { class: "k-card-head" }, h("span", { class: "k-bigpic" }, e.image), h("h2", {}, `${e.title} bearbeiten`))
      : h("div", { class: "k-card-head" }, h("span", { class: "k-bigpic" }, "📅"), h("h2", {}, "Neuer Termin")),
    eventEditor({ e, day, profiles: state.allProfiles, kitchen: true, onDone: done, onCancel: done }));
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
  if (p.kind === "budget") {
    if (!state.ctx.me.parent_unlocked) {
      panel.append(h("div", { class: "k-panel-head" }, h("h2", {}, "🔒 Budget"), close), body);
      return budgetLogin(body);
    }
    const countdown = h("span", { class: "k-countdown", "aria-live": "off" });
    state.lockDeadline = Date.now() + (state.ctx.me.locks_in ?? 120) * 1000;
    state.countdown = countdown;
    paintCountdown();
    panel.append(
      h("div", { class: "k-panel-head" },
        h("h2", {}, "🔓 Budget"), countdown,
        h("button", { class: "btn secondary", onclick: lockBudget }, "Sperren"), close),
      body,
      h("div", { class: "k-panel-foot" },
        h("span", { class: "quiet" }, `Entsperrt von ${state.ctx.me.profile?.name ?? ""}.`),
        themeSwitch(),
        h("button", { class: "btn secondary", onclick: stopKitchen }, "Küchenmodus beenden")));
    try {
      await budgetView(body, { kitchen: true, onChange: () => { state.lockDeadline = Date.now() + (state.ctx.me.locks_in ?? 120) * 1000; } });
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
  const btn = document.querySelector(".k-wish");
  if (!btn) return;
  btn.querySelector(".badge")?.remove();
  if (n) btn.append(h("span", { class: "badge" }, n));
}

function budgetLogin(body) {
  parentGate(body, "Das Budget sehen nur Eltern. Wer bist du?", redraw);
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
  body.replaceChildren(
    h("p", {}, question),
    h("div", { class: "profiles" }, state.parents.map((p) =>
      h("button", { class: "profile", style: `background:${p.color}22`, onclick: () => choose(p) }, face(p, 110), h("strong", {}, p.name)))),
    onCancel ? h("button", { class: "btn secondary", onclick: onCancel }, "Abbrechen") : null);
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
  if (state.panel?.kind === "budget") state.panel = null;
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
  const wasBudget = state.panel?.kind === "budget";
  state.panel = null;
  // Budget nach dem Schließen sofort wieder sperren
  if (wasBudget && state.ctx.me.parent_unlocked) return lockBudget();
  redraw();
}

async function refreshBadges() {
  touch();
  const lists = await api("/lists");
  const shopping = lists.find((l) => l.kind === "shopping");
  const btn = document.querySelector(".k-shop");
  if (!btn) return;
  btn.querySelector(".badge")?.remove();
  if (shopping?.open_count) btn.append(h("span", { class: "badge" }, shopping.open_count));
}

function moveWeek(n) {
  touch();
  state.week = addDays(state.week, 7 * n);
  redraw();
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
  state.timers.push(setInterval(() => {
    state.paintClock?.();
    paintCountdown();
    const idle = Date.now() - state.lastTouch;
    // Ohne Berührung zurück zur Grundansicht: aktuelle Woche, nichts geöffnet
    const modal = document.querySelector(".k-modal");
    if (idle > IDLE_CLOSE_MS && (state.panel || modal || state.view !== "calendar" || iso(state.week) !== iso(mondayOf(new Date())))) {
      closeEvent();
      state.week = mondayOf(new Date());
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
