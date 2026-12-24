// Familiendashboard – Oberfläche (ohne Build-Schritt, reines JavaScript).
// Eine App für beide Rollen: Kinder sehen große Bildkarten, Eltern alle Details.

import { h, svg, api, load, preload, swap, timeOf, dayOf, picture, face, pinPad, applyTheme, themeSwitch, speak, confirmButton, hamburgerMenu } from "./ui.js";
import { eventEditor } from "./events.js";
import { takeImportLink, pendingImport, dropImport, showImport } from "./termin-import.js";
import { loadHomeoffice, homeofficeToggle, isWorkday } from "./homeoffice.js";
import { hasLocalPasskey, unlockWithPasskey, passkeyError, passkeyOffer, passkeySettings } from "./passkey.js";
import { kidWishBar, wishFlow, wishesView, openWishCount, pushControls, pushOffer } from "./wishes.js";
import { spiele } from "./spiele.js";
import { listsView } from "./lists.js";
import { voiceSettings } from "./voice.js";
import { widgetSettings } from "./widget.js";
import { mealPlanView, kidMeals } from "./meals.js";
import { kitaView, kitaSettings } from "./kita.js";
import { budgetView, expenseCategorySettings } from "./budget.js";
import { planningView, categorySettings } from "./planung.js";
import { renderKitchen, leaveKitchen, weekTimeline, isoWeek, monthCalendar, monthSpan } from "./kitchen.js";

const app = document.getElementById("app");

/** Wer ist an diesem Gerät gerade dran? Kommt vom Server (/api/auth/me). */
let me = null;

function showError(err) {
  app.replaceChildren(h("p", { class: "error" }, err.message), h("button", { class: "btn", onclick: render }, "Nochmal versuchen"));
}

// ---------- Gerät anmelden ----------

function renderLogin(message = "") {
  const password = h("input", { type: "password", autocomplete: "current-password", placeholder: "Familien-Passwort", "aria-label": "Familien-Passwort" });
  const submit = async (ev) => {
    ev.preventDefault();
    try {
      me = await api("/auth/login", { method: "POST", body: { password: password.value } });
      render();
    } catch (err) {
      renderLogin(err.message);
    }
  };
  app.replaceChildren(h("div", {},
    h("h1", {}, "Familiendashboard"),
    h("p", { class: "quiet" }, "Dieses Gerät einmal mit dem Familien-Passwort anmelden. Danach bleibt es angemeldet."),
    message ? h("p", { class: "error" }, message) : null,
    h("form", { class: "add", onsubmit: submit }, password, h("button", { class: "btn" }, "Anmelden")),
  ));
  password.focus();
}

// ---------- Profilwahl ----------

async function renderProfilePicker() {
  const profiles = await api("/profiles");
  app.replaceChildren(
    h("h1", {}, "Wer bist du?"),
    h("div", { class: "profiles" },
      profiles.map((p) =>
        h("button", {
          class: "profile", style: `background:${p.color}22`,
          onclick: () => (p.role === "parent" ? renderPin(p) : chooseProfile(p)),
        }, face(p, 110), h("strong", {}, p.name))
      )
    ),
    h("div", { class: "actions left", style: "margin-top:32px" },
      h("button", { class: "btn secondary", onclick: () => renderKitchenSetup(profiles) }, "🍳 Als Küchen-Display einrichten"),
      h("button", { class: "btn secondary", onclick: logoutDevice }, "Dieses Gerät abmelden")),
  );
}

async function chooseProfile(profile, pin = "", remember = false) {
  me = await api("/auth/profile", { method: "POST", body: { profile_id: profile.id, pin, remember } });
  activeTab = "kalender";
  render();
}

/** PIN-Feld für Eltern. Ohne "angemeldet bleiben" sperrt die Ansicht nach einigen Minuten wieder. */
function renderPin(profile, { auto = true } = {}) {
  const remember = h("input", { type: "checkbox" });
  const withKey = hasLocalPasskey(profile.id);
  const msg = h("p", { class: "error", hidden: true });
  const bio = async () => {
    msg.hidden = true;
    try {
      me = await unlockWithPasskey(profile.id, remember.checked);
      activeTab = parentTabs[location.hash.slice(1)] ? location.hash.slice(1) : "kalender";
      render();
    } catch (err) {
      msg.textContent = passkeyError(err); msg.hidden = false;
    }
  };
  app.replaceChildren(pinPad({
    profile,
    title: withKey ? `${profile.name} entsperren` : `PIN für ${profile.name}`,
    onSubmit: (pin) => chooseProfile(profile, pin, remember.checked),
    extra: h("div", { class: "pin-extra" },
      withKey ? h("button", { type: "button", class: "btn passkey-btn", onclick: bio }, "👆 Mit Fingerabdruck / Face ID") : null,
      withKey ? h("p", { class: "quiet" }, "oder PIN eingeben") : null,
      msg,
      h("label", { class: "quiet" }, remember, " Auf diesem Gerät angemeldet bleiben (nur eigenes Handy)")),
    onCancel: switchProfile,
    cancelLabel: "Anderes Profil",
  }));
  // Gleich nachfragen, außer direkt nach „Sperren“ (sonst ginge es sofort wieder auf)
  if (withKey && auto && !noAutoUnlock) bio();
  noAutoUnlock = false;
}
let noAutoUnlock = false;

/** Küchen-Display einrichten: ein Elternteil bestätigt einmal mit seiner PIN. */
function renderKitchenSetup(profiles) {
  const parents = profiles.filter((p) => p.role === "parent");
  const confirm = (parent) => app.replaceChildren(pinPad({
    profile: parent,
    title: `Küchen-Display einrichten: PIN für ${parent.name}`,
    onSubmit: async (pin) => {
      me = await api("/auth/kitchen", { method: "POST", body: { profile_id: parent.id, pin } });
      render();
    },
    onCancel: () => renderKitchenSetup(profiles),
    cancelLabel: "Zurück",
  }));
  app.replaceChildren(
    h("h1", {}, "Küchen-Display einrichten"),
    h("p", { class: "quiet" }, "Dieses Gerät zeigt dann den Familienkalender als Wochenansicht und die Listen. "
      + "Private Termine erscheinen dort nicht, die Ausgaben nur nach Eltern-PIN. Welches Elternteil bestätigt?"),
    h("div", { class: "profiles" }, parents.map((p) =>
      h("button", { class: "profile", style: `background:${p.color}22`, onclick: () => confirm(p) }, face(p, 110), h("strong", {}, p.name)))),
    h("button", { class: "btn secondary", style: "margin-top:24px", onclick: render }, "Abbrechen"),
  );
}

async function switchProfile() {
  me = await api("/auth/profile", { method: "DELETE" });
  render();
}

async function lockParent() {
  me = await api("/auth/lock", { method: "POST" });
  noAutoUnlock = true;
  render();
}

async function logoutDevice() {
  await api("/auth/logout", { method: "POST" });
  leaveKitchen();
  me = null;
  render();
}

// ---------- Kinder-Ansicht ----------

/** Analoge Uhr, damit Kinder die Uhrzeit ohne Zahlenlesen erkennen. */
function clockFace(iso) {
  const d = new Date(iso);
  const hourAngle = ((d.getHours() % 12) + d.getMinutes() / 60) * 30;
  const minuteAngle = d.getMinutes() * 6;
  const ticks = Array.from({ length: 12 }, (_, i) =>
    svg("line", { x1: 50, y1: 8, x2: 50, y2: 16, stroke: "currentColor", "stroke-width": 3, transform: `rotate(${i * 30} 50 50)` }));
  return svg("svg", { viewBox: "0 0 100 100", width: 72, height: 72, role: "img", "aria-label": `um ${timeOf(iso)} Uhr` },
    svg("circle", { cx: 50, cy: 50, r: 46, fill: "none", stroke: "currentColor", "stroke-width": 4 }),
    ...ticks,
    svg("line", { x1: 50, y1: 50, x2: 50, y2: 26, stroke: "currentColor", "stroke-width": 7, "stroke-linecap": "round", transform: `rotate(${hourAngle} 50 50)` }),
    svg("line", { x1: 50, y1: 50, x2: 50, y2: 14, stroke: "currentColor", "stroke-width": 4, "stroke-linecap": "round", transform: `rotate(${minuteAngle} 50 50)` }),
  );
}

function kidCard(e) {
  const when = e.sleeps === 0 ? "Heute" : e.sleeps === 1 ? "Morgen" : `In ${e.sleeps} Tagen`;
  const sentence = e.all_day ? `${when}: ${e.title}` : `${when} um ${timeOf(e.start)} Uhr: ${e.title}`;
  const card = h("button", { class: "kid-card", onclick: () => speak(sentence, card), "aria-label": sentence },
    h("div", { class: "pic" }, picture(e.image, e.title)),
    h("div", { class: "title" }, e.title),
    e.all_day ? null : clockFace(e.start),
    e.sleeps >= 2 ? h("div", { class: "sleeps", "aria-label": `noch ${e.sleeps} Mal schlafen` }, "🌙".repeat(e.sleeps)) : null,
  );
  return card;
}

async function renderKid(profile) {
  const events = await api("/calendar?days=7");
  const groups = [
    { label: "Heute", icon: "☀️", items: events.filter((e) => e.sleeps === 0) },
    { label: "Morgen", icon: "🌅", items: events.filter((e) => e.sleeps === 1) },
    { label: "Bald", icon: "🌙", items: events.filter((e) => e.sleeps >= 2) },
  ];

  // Profil wechseln nur mit langem Drücken (2 s), damit Kinder nicht aus Versehen wechseln.
  // Auf Android-Tablets bricht der Browser ein langes Drücken sonst ab (Textauswahl,
  // Kontextmenü, Finger wackelt aus dem Knopf): deshalb Pointer-Capture, kein Kontextmenü,
  // und ein Ring, der sich beim Halten füllt. Kurzes Tippen zeigt einen Hinweis.
  let timer;
  const hint = h("span", { class: "switch-hint", hidden: true }, "2 Sekunden gedrückt halten");
  const hiddenSwitch = h("button", {
    type: "button", class: "switch-hidden", "aria-label": "Profil wechseln (2 Sekunden gedrückt halten)",
    style: "--hold: 2s",
    onpointerdown: (e) => {
      hiddenSwitch.setPointerCapture?.(e.pointerId);
      hiddenSwitch.classList.add("holding");
      clearTimeout(timer);
      timer = setTimeout(() => { hiddenSwitch.classList.remove("holding"); switchProfile(); }, 2000);
    },
    onpointerup: () => stopHold(true), onpointercancel: () => stopHold(false),
    oncontextmenu: (e) => e.preventDefault(),
  }, h("span", { class: "hold-ring", "aria-hidden": "true" }), h("span", { class: "gear" }, "⚙︎"));
  let hintTimer;
  function stopHold(showHint) {
    if (!hiddenSwitch.classList.contains("holding")) return;
    clearTimeout(timer);
    hiddenSwitch.classList.remove("holding");
    if (showHint) { hint.hidden = false; clearTimeout(hintTimer); hintTimer = setTimeout(() => { hint.hidden = true; }, 2500); }
  }

  const startWish = () => wishFlow(app, {
    who: profile,
    send: (body) => api("/wishes", { method: "POST", body }),
    onDone: render, onCancel: render,
  });
  const startGames = async () => spiele(app, { who: profile, profiles: await api("/profiles").catch(() => []), onExit: render });
  app.replaceChildren(
    h("div", { class: "kid-header" }, face(profile, 72), h("div", { class: "actions" }, hint, hiddenSwitch)),
    await kidWishBar(startWish, startGames),
    (await kidMeals().catch(() => null)) ?? "",
    ...groups.flatMap((g) => [
      h("div", { class: "day-label" }, h("span", { class: "sun", "aria-hidden": "true" }, g.icon), g.label),
      g.items.length
        ? h("div", { class: "kid-cards" }, g.items.map(kidCard))
        : h("div", { class: "empty-kid", role: "img", "aria-label": "nichts geplant" }, "🧸"),
    ])
  );
}

// ---------- Eltern-Ansicht ----------

const parentTabs = { kalender: "Kalender", essen: "Essen", kita: "KiTa-Speiseplan", listen: "Listen", wuensche: "Wünsche", budget: "Ausgaben", planung: "Budgetplanung", einstellungen: "⚙️" };
takeImportLink();   // Termin-Datei aus der Widget-App (#termin-import=…), vor dem Lesen des Reiters
// Mitteilungen öffnen die App mit #wuensche oder #kalender
let activeTab = parentTabs[location.hash.slice(1)] ? location.hash.slice(1) : "kalender";
addEventListener("hashchange", () => {
  if (takeImportLink()) {
    if (me?.profile?.role === "parent" && me.parent_unlocked) openImport();
    return;   // sonst nach der PIN, siehe renderParent
  }
  if (parentTabs[location.hash.slice(1)] && me?.profile?.role === "parent") { activeTab = location.hash.slice(1); render(); }
  if (location.hash.startsWith("#erinnerung=") && me?.profile?.role === "parent" && me.parent_unlocked) showReminder();
});

/** Termine aus einer .ics-Datei zum Prüfen zeigen; gespeichert wird erst auf Knopfdruck. */
async function openImport() {
  try {
    const profiles = await load("/profiles");
    await showImport({ profiles, me: me.profile, editor: eventEditor, onDone: () => { activeTab = "kalender"; render(); } });
  } catch (err) { showError(err); }
}
addEventListener("fd-termin-datei", openImport);

/**
 * Nach Antippen einer Termin-Erinnerung (#erinnerung=ID): groß, was mitzunehmen ist, darunter Termin, Zeit und Ort.
 */
async function showReminder() {
  const id = decodeURIComponent(location.hash.slice("#erinnerung=".length));
  history.replaceState(null, "", location.pathname + "#kalender");
  if (!id) return;
  document.querySelector(".reminder-big")?.remove();
  let r;
  try { r = await api(`/reminders/${encodeURIComponent(id)}`); } catch { return; }
  const when = r.all_day ? `${dayOf(r.start_at)} · ganztägig` : `${dayOf(r.start_at)} · ${timeOf(r.start_at)} Uhr`;
  const close = () => box.remove();
  const box = h("div", { class: "reminder-big", role: "dialog", "aria-label": "Erinnerung" },
    h("div", { class: "reminder-card" },
      r.bring
        ? [h("div", { class: "reminder-bag", "aria-hidden": "true" }, "🎒"),
           h("p", { class: "reminder-label" }, "Mitnehmen"),
           h("p", { class: "reminder-bring" }, r.bring)]
        : h("div", { class: "reminder-bag", "aria-hidden": "true" }, "⏰"),
      h("h2", { class: "reminder-title" }, r.title || "Termin"),
      h("p", { class: "reminder-when" }, when),
      r.location ? h("p", { class: "reminder-where" }, "📍 ", r.location) : null,
      r.pickup ? h("p", { class: "quiet" }, "Bringen/Holen: ", r.pickup) : null,
      r.note ? h("p", { class: "quiet" }, r.note) : null,
      h("button", { class: "btn reminder-done", onclick: close }, r.bring ? "✓ Eingepackt" : "✓ Alles klar")));
  document.body.append(box);
}

// Symbole im Menü; Reiter ohne Eintrag bekommen einen Punkt
const tabIcons = { kalender: "📅", essen: "🍽️", kita: "🧒", listen: "📝", wuensche: "⭐", budget: "💶", planung: "📊", einstellungen: "⚙️" };
const tabName = (key) => (key === "einstellungen" ? "Einstellungen" : parentTabs[key]);

/** Hamburger-Menü: alle Bereiche, Einstellungen, Sperren und Profil wechseln. */
function parentMenu() {
  const go = (key) => () => { activeTab = key; render(); };
  return hamburgerMenu([
    ...Object.keys(parentTabs).filter((k) => k !== "einstellungen").map((key) =>
      ({ icon: tabIcons[key] ?? "•", label: tabName(key), onClick: go(key), current: key === activeTab, class: `tab-${key}` })),
    "-",
    { icon: "⚙️", label: "Einstellungen", onClick: go("einstellungen"), current: activeTab === "einstellungen" },
    { icon: "🔒", label: "Sperren", onClick: lockParent },
    { icon: "👥", label: "Profil wechseln", onClick: switchProfile },
  ]);
}

async function renderParent(profile) {
  const content = h("section");
  const menu = parentMenu();
  openWishCount().then((n) => menu.setBadge("tab-wuensche", n));
  const title = h("h2", { class: "section-title" }, h("span", { "aria-hidden": "true" }, tabIcons[activeTab] ?? ""), " ", tabName(activeTab));
  app.replaceChildren(
    h("div", { class: "top" },
      h("h1", { class: "hello" }, face(profile, 40), `Hallo ${profile.name}`),
      menu),
    title, content);
  if (location.hash.startsWith("#erinnerung=")) showReminder();
  if (pendingImport()) openImport();
  // Nach der PIN: einmal anbieten, das nächste Mal mit Fingerabdruck/Face ID zu entsperren
  passkeyOffer(profile).then((el) => { if (el) title.before(el); }).catch(() => {});
  // Mitteilungen erneuern, falls das Handy sie verloren hat; sind sie aus, zum Einschalten auffordern
  pushOffer().then((el) => { if (el) title.before(el); }).catch(() => {});
  const views = {
    kalender: viewCalendar,
    essen: (root) => mealPlanView(root),
    kita: (root) => kitaView(root),
    listen: (root) => listsView(root),
    wuensche: async (root) => {
      const profiles = await api("/profiles");
      const pushBox = h("div");
      const box = h("div");
      root.append(pushBox, box);
      pushControls().then((el) => pushBox.replaceChildren(el)).catch(() => {});
      await wishesView(box, { profiles, onChange: updateWishBadge });
    },
    budget: (root) => budgetView(root),
    planung: (root) => planningView(root),
    einstellungen: async (root) => {
      root.append(h("h2", {}, "Einstellungen"));
      const push = h("div", { class: "settings-box" }, h("h2", {}, "🔔 Mitteilungen"));
      const look = h("div", { class: "settings-box" }, h("h2", {}, "🌙 Darstellung"),
        h("div", { class: "setting-row" }, themeSwitch(), h("span", { class: "quiet" },
          "Gilt nur für dieses Gerät, auch für die Kinder-Ansicht auf diesem Gerät. Ohne eigene Wahl ist die App dunkel.")));
      root.append(look, voiceSettings(), await categorySettings(), await expenseCategorySettings(), await kitaSettings(), await passkeySettings(profile), await widgetSettings(), push, await outlookSettings());
      pushControls().then((el) => push.append(el)).catch(() => {});
    },
  };
  await views[activeTab](content);
}

/** Arbeitstermine aus Outlook: Adresse des Termin-Postfachs, letzter Abruf, „Jetzt abrufen“. */
async function outlookSettings() {
  const box = h("div", { class: "settings-box" });
  const two = (n) => String(n).padStart(2, "0");
  const stamp = (sec) => { const d = new Date(sec * 1000); return `${two(d.getDate())}.${two(d.getMonth() + 1)}.${d.getFullYear()}, ${two(d.getHours())}:${two(d.getMinutes())} Uhr`; };
  const paint = async () => {
    const s = await api("/termin-postfach");
    const head = h("h2", {}, "💼 Arbeitstermine aus Outlook");
    if (!s.active) {
      box.replaceChildren(head, h("p", { class: "quiet" }, "Noch nicht eingerichtet (Termin-Postfach in config.php, siehe Anleitung docs/outlook-termine.md)."));
      return;
    }
    const last = s.last;
    const result = !last ? "Noch nicht abgerufen."
      : last.ok ? `Zuletzt abgerufen: ${stamp(last.at)}` + (last.imported || last.updated || last.deleted
          ? ` · ${last.imported} neu, ${last.updated} geändert, ${last.deleted} entfernt` : "")
      : `Abruf am ${stamp(last.at)} fehlgeschlagen: ${last.error}`;
    box.replaceChildren(head,
      h("p", {}, "In Outlook den Termin öffnen, ", h("strong", {}, "Weiterleiten ▸ Als iCalendar weiterleiten"),
        " und an ", h("strong", {}, s.address), " schicken. Übernommen werden nur Titel und Uhrzeit (Titel = Betreff der Mail, ",
        "also vorher bei Bedarf ändern). Mit „Abgesagt:“ vor dem Betreff wird er wieder entfernt."),
      h("p", { class: last && !last.ok ? "error" : "quiet" }, result),
      h("button", { class: "btn", onclick: async (ev) => {
        ev.target.disabled = true;
        try { await api("/termin-postfach/abrufen", { method: "POST", body: {} }); } catch { /* steht dann im Status */ }
        await paint();
      } }, "Jetzt abrufen"));
  };
  await paint().catch(() => box.replaceChildren());
  return box;
}

async function updateWishBadge() {
  const n = await openWishCount();
  const b = document.querySelector("[data-wish-badge]");
  if (b) { b.textContent = n; b.hidden = !n; }
}

/** Neuer Termin; der andere Elternteil bekommt eine Mitteilung aufs Handy. */
function newEventForm(profiles) {
  return h("details", { class: "new-event" },
    h("summary", { class: "btn" }, "＋ Termin oder Geburtstag"),
    eventEditor({ profiles, onDone: render }));
}

// Querformat: Kalender als Wochen-Zeitleiste wie an der Küche; beim Drehen neu zeichnen
const landscape = matchMedia("(orientation: landscape)");
landscape.addEventListener("change", () => { if (me?.profile?.role === "parent" && activeTab === "kalender") render(); });
let calWeek = null;   // Montag der Woche, die im Querformat gezeigt wird
let calTurns = 0;     // eine langsame ältere Antwort überschreibt nicht die neuere Ansicht
let calMonth = null;  // erster Tag des Monats in der Monatsansicht
let calRange = localStorage.getItem("calRange") === "month" ? "month" : "week";   // Querformat: Woche oder Monat, merkt sich das Gerät

async function viewCalendar(root) {
  if (landscape.matches) return viewCalendarWeek(root);
  const today = new Date();
  const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
  const [events, profiles, ho] = await Promise.all([load("/calendar?days=7"), load("/profiles"), loadHomeoffice(ymd(today), 7)]);
  const names = Object.fromEntries(profiles.map((p) => [p.id, p.name]));
  const parents = profiles.filter((p) => p.role === "parent");
  root.append(newEventForm(profiles));
  // Alle sieben Tage zeigen (auch freie), damit sich Homeoffice überall setzen lässt
  for (let i = 0; i < 7; i++) {
    const d = new Date(today.getFullYear(), today.getMonth(), today.getDate() + i);
    const key = ymd(d);
    const items = events.filter((e) => ymd(new Date(e.start)) === key);
    root.append(h("h2", {}, dayOf(d)),
      ...(isWorkday(key) ? [h("div", { class: "ho-day" }, h("span", { class: "ho-label" }, "Homeoffice:"), parents.map((p) => homeofficeToggle(ho, key, p)))] : []),
      items.length ? h("div", { class: "list" }, items.map((e) => eventRow(e, names, profiles))) : h("p", { class: "quiet free-day" }, "Keine Termine"));
  }
}

async function viewCalendarWeek(root) {
  const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
  const plusDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
  const mondayOf = (d) => plusDays(d, -((d.getDay() + 6) % 7));
  const now = new Date();
  const thisWeek = mondayOf(now), thisMonth = new Date(now.getFullYear(), now.getMonth(), 1);
  calWeek ??= thisWeek;
  calMonth ??= thisMonth;
  const month = calRange === "month";
  const span = month ? monthSpan(calMonth) : { start: calWeek, days: 7 };
  const from = ymd(span.start);
  const turn = ++calTurns;
  const [events, profiles, ho] = await Promise.all([load(`/calendar?from=${from}&days=${span.days}`), load("/profiles"), loadHomeoffice(from, span.days)]);
  if (turn !== calTurns) return;   // inzwischen weitergeblättert
  const byId = Object.fromEntries(profiles.map((p) => [p.id, p]));
  const parents = profiles.filter((p) => p.role === "parent");
  const close = () => document.querySelector(".wk-modal")?.remove();
  const edit = (opts) => {
    close();
    document.body.append(h("div", { class: "k-modal wk-modal", onclick: (ev) => { if (ev.target === ev.currentTarget) close(); } },
      h("div", { class: "k-card" }, eventEditor({ ...opts, profiles, onDone: () => { close(); render(); }, onCancel: close }))));
  };
  const redraw = () => swap(root, () => viewCalendarWeek(root));   // nur den Kalender, nicht die ganze Seite
  const setRange = (r) => { calRange = r; localStorage.setItem("calRange", r); redraw(); };
  const dateShort = (d) => `${String(d.getDate()).padStart(2, "0")}.${String(d.getMonth() + 1).padStart(2, "0")}.`;
  const MONTHS = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
  const current = month ? ymd(calMonth) === ymd(thisMonth) : ymd(calWeek) === ymd(thisWeek);
  const move = (n) => {
    if (month) calMonth = new Date(calMonth.getFullYear(), calMonth.getMonth() + n, 1);
    else calWeek = plusDays(calWeek, 7 * n);
    // Danach in dieselbe Richtung vorausladen, damit das Weiterblättern sofort geht
    redraw().then(() => {
      const next = month ? monthSpan(new Date(calMonth.getFullYear(), calMonth.getMonth() + n, 1)) : { start: plusDays(calWeek, 7 * n), days: 7 };
      const q = `from=${ymd(next.start)}&days=${next.days}`;
      preload(`/calendar?${q}`, `/homeoffice?${q}`);
    });
  };
  const label = month
    ? [h("strong", {}, MONTHS[calMonth.getMonth()]), h("span", {}, String(calMonth.getFullYear()))]
    : [h("strong", {}, `KW ${isoWeek(calWeek)}`), h("span", {}, `${dateShort(calWeek)} – ${dateShort(plusDays(calWeek, 6))}${calWeek.getFullYear()}`)];
  const bar = h("div", { class: "wk-bar" },
    h("button", { class: "k-btn wk-nav", "aria-label": month ? "Voriger Monat" : "Vorige Woche", onclick: () => move(-1) }, "‹"),
    h("div", { class: "wk-label" }, label),
    h("button", { class: "k-btn wk-nav", "aria-label": month ? "Nächster Monat" : "Nächste Woche", onclick: () => move(1) }, "›"),
    current ? null : h("button", { class: "btn secondary", onclick: () => { calWeek = thisWeek; calMonth = thisMonth; redraw(); } }, "Heute"),
    h("div", { class: "k-range wk-range", role: "group", "aria-label": "Ansicht" },
      [["week", "Woche"], ["month", "Monat"]].map(([r, text]) =>
        h("button", { class: `k-range-btn ${r === calRange ? "active" : ""}`, "aria-pressed": String(r === calRange), onclick: () => setRange(r) }, text))),
    h("button", { class: "btn wk-new", onclick: () => edit({ day: current ? ymd(now) : from }) }, "＋ Termin"));
  const view = month
    ? monthCalendar({ month: calMonth, events, parents, ho, profiles: byId,
        // Tag antippen: dessen Woche als Zeitleiste
        onDay: (d) => { calWeek = mondayOf(d); setRange("week"); } })
    : weekTimeline({ week: calWeek, events, parents, ho, profiles: byId,
        onEvent: (e) => edit({ e }), onNew: (day, at = "") => edit({ day, at }) });
  root.replaceChildren(bar, h("div", { class: `wk-phone ${month ? "month" : ""}` }, view));
  // Die Ansicht soll den ganzen Bildschirm nutzen
  requestAnimationFrame(() => bar.scrollIntoView({ block: "start" }));
}

function groupBy(list, keyFn) {
  const m = new Map();
  for (const x of list) { const k = keyFn(x); m.set(k, [...(m.get(k) || []), x]); }
  return m;
}

/** Ein Termin; Antippen öffnet das Bearbeiten direkt darunter. */
function eventRow(e, names, profiles) {
  const who = e.profile_ids.length ? e.profile_ids.map((id) => names[id]).join(", ") : "Ganze Familie";
  const editBox = h("div", { class: "event-edit", hidden: true });
  const toggle = () => {
    if (!editBox.hidden) { editBox.hidden = true; editBox.replaceChildren(); return; }
    editBox.replaceChildren(eventEditor({ e, profiles, onDone: render, onCancel: toggle }));
    editBox.hidden = false;
  };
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
      h("div", { class: "pic" }, picture(e.image, "")),
      h("div", { class: "main" },
        h("strong", {}, e.title),
        h("div", { class: "meta" }, e.all_day ? "ganztägig" : `${timeOf(e.start)}–${timeOf(e.end)} Uhr`, e.location ? ` · ${e.location}` : "", ` · ${who}`),
        e.description ? h("div", { class: "meta" }, e.description) : null,
        e.bring ? h("div", {}, `🎒 ${e.bring}`) : null,
        e.pickup ? h("div", {}, `🚗 ${e.pickup}`) : null,
        e.note ? h("div", {}, `📝 ${e.note}`) : null),
      h("span", { class: "edit-hint", "aria-hidden": "true" }, "✏️")),
    editBox);
}

// ---------- Start ----------

/** Eigenes App-Symbol (z. B. Familienfoto) nur für angemeldete Geräte. Das Manifest (/api/app-manifest) regelt das selbst, hier nur das iPhone-Symbol. */
function useAppIcon(key) {
  if (!key) return;
  const k = encodeURIComponent(key);
  document.querySelector('link[rel="apple-touch-icon"]')?.setAttribute("href", `/api/app-icon/180?k=${k}`);
}

async function render() {
  try {
    if (!me) me = await api("/auth/me");
    useAppIcon(me.app_icon_key);
    const profile = me.profile;
    if (me.kitchen) dropImport();   // an der Küchenwand gibt es keine Termin-Dateien
    if (me.kitchen) return await renderKitchen(app, { me, setMe: (m) => { me = m; }, render });
    if (!profile) return await renderProfilePicker();
    if (profile.role === "parent" && !me.parent_unlocked) return renderPin(profile);
    return profile.role === "child" ? await renderKid(profile) : await renderParent(profile);
  } catch (err) {
    // Anmeldung abgelaufen oder Eltern-Ansicht gesperrt: passenden Schritt zeigen.
    if (err.code === "login_required") { me = null; leaveKitchen(); return renderLogin(); }
    if (err.code === "profile_required") { me = { profile: null, parent_unlocked: false }; return render(); }
    if (err.code === "pin_required" && me?.profile) { me = { ...me, parent_unlocked: false }; return renderPin(me.profile); }
    showError(err);
  }
}

addEventListener("fd-locked", render);   // beim Blättern gemerkt: Sitzung gesperrt oder abgemeldet
applyTheme();
if ("serviceWorker" in navigator) {
  const updating = !!navigator.serviceWorker.controller;   // beim allerersten Besuch gibt es nichts zu erneuern
  let touched = false;
  addEventListener("pointerdown", () => { touched = true; }, { once: true, capture: true });
  // Neue Version der App ist da: gleich neu laden, solange noch niemand etwas angetippt hat, sonst gilt sie ab dem nächsten Start
  navigator.serviceWorker.addEventListener("controllerchange", () => { if (updating && !touched) location.reload(); });
  navigator.serviceWorker.register("/sw.js", { updateViaCache: "none" });
}
render();
