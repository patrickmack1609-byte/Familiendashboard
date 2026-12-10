// Familiendashboard – Oberfläche (ohne Build-Schritt, reines JavaScript).
// Eine App für beide Rollen: Kinder sehen große Bildkarten, Eltern alle Details.

import { h, svg, api, timeOf, dayOf, picture, face, pinPad, applyTheme, themeSwitch, speak, confirmButton } from "./ui.js";
import { kidWishBar, wishFlow, wishesView, openWishCount, pushControls } from "./wishes.js";
import { listsView } from "./lists.js";
import { budgetView } from "./budget.js";
import { renderKitchen, leaveKitchen } from "./kitchen.js";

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
    themeSwitch(),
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
      themeSwitch(),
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
function renderPin(profile) {
  const remember = h("input", { type: "checkbox" });
  app.replaceChildren(pinPad({
    profile,
    title: `PIN für ${profile.name}`,
    onSubmit: (pin) => chooseProfile(profile, pin, remember.checked),
    extra: h("label", { class: "quiet" }, remember, " Auf diesem Gerät angemeldet bleiben (nur eigenes Handy)"),
    onCancel: switchProfile,
    cancelLabel: "Anderes Profil",
  }));
}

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
      + "Private Termine erscheinen dort nicht, das Budget nur nach Eltern-PIN. Welches Elternteil bestätigt?"),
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
  let timer;
  const hiddenSwitch = h("button", {
    class: "switch-hidden", "aria-label": "Profil wechseln (lange drücken)",
    onpointerdown: () => { timer = setTimeout(switchProfile, 2000); },
    onpointerup: () => clearTimeout(timer), onpointerleave: () => clearTimeout(timer),
  }, "⚙︎");

  const startWish = () => wishFlow(app, {
    who: profile,
    send: (body) => api("/wishes", { method: "POST", body }),
    onDone: render, onCancel: render,
  });
  app.replaceChildren(
    h("div", { class: "kid-header" }, face(profile, 72), h("div", { class: "actions" }, themeSwitch({ label: false }), hiddenSwitch)),
    await kidWishBar(startWish),
    ...groups.flatMap((g) => [
      h("div", { class: "day-label" }, h("span", { class: "sun", "aria-hidden": "true" }, g.icon), g.label),
      g.items.length
        ? h("div", { class: "kid-cards" }, g.items.map(kidCard))
        : h("div", { class: "empty-kid", role: "img", "aria-label": "nichts geplant" }, "🧸"),
    ])
  );
}

// ---------- Eltern-Ansicht ----------

const parentTabs = { kalender: "Kalender", listen: "Listen", wuensche: "Wünsche", budget: "Budget" };
// Mitteilungen öffnen die App mit #wuensche oder #kalender
let activeTab = parentTabs[location.hash.slice(1)] ? location.hash.slice(1) : "kalender";
addEventListener("hashchange", () => {
  if (parentTabs[location.hash.slice(1)] && me?.profile?.role === "parent") { activeTab = location.hash.slice(1); render(); }
});

async function renderParent(profile) {
  const content = h("section");
  const tabs = h("nav", { class: "tabs", role: "tablist" },
    Object.entries(parentTabs).map(([key, label]) =>
      h("button", { role: "tab", "aria-selected": String(key === activeTab), onclick: () => { activeTab = key; render(); } }, label,
        key === "wuensche" ? h("span", { class: "badge inline", hidden: true, "data-wish-badge": "" }) : null)));
  openWishCount().then((n) => {
    const b = tabs.querySelector("[data-wish-badge]");
    if (b && n) { b.textContent = n; b.hidden = false; }
  });
  app.replaceChildren(
    h("div", { class: "top" },
      h("h1", { class: "hello" }, face(profile, 40), `Hallo ${profile.name}`),
      h("div", { class: "actions" },
        themeSwitch(),
        h("button", { class: "btn secondary", onclick: lockParent }, "Sperren"),
        h("button", { class: "btn secondary", onclick: switchProfile }, "Profil wechseln"))),
    tabs, content);
  const views = {
    kalender: viewCalendar,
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
  };
  await views[activeTab](content);
}

async function updateWishBadge() {
  const n = await openWishCount();
  const b = document.querySelector("[data-wish-badge]");
  if (b) { b.textContent = n; b.hidden = !n; }
}

/** Neuer Termin; der andere Elternteil bekommt eine Mitteilung aufs Handy. */
function newEventForm(profiles) {
  const today = new Date();
  const iso = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, "0")}-${String(today.getDate()).padStart(2, "0")}`;
  const title = h("input", { placeholder: "Was?", "aria-label": "Titel", required: true });
  const date = h("input", { type: "date", value: iso, "aria-label": "Datum", required: true });
  const time = h("input", { type: "time", "aria-label": "Beginn (frei lassen = ganztägig)" });
  const end = h("input", { type: "time", "aria-label": "Ende" });
  const place = h("input", { placeholder: "Ort", "aria-label": "Ort" });
  const who = profiles.map((p) => [p, h("input", { type: "checkbox", value: p.id })]);
  const msg = h("p", { class: "error", hidden: true });
  const submit = async (ev) => {
    ev.preventDefault();
    try {
      await api("/calendar/events", { method: "POST", body: {
        title: title.value, date: date.value, time: time.value, end_time: end.value, location: place.value,
        profile_ids: who.filter(([, c]) => c.checked).map(([p]) => p.id),
      } });
      render();
    } catch (err) {
      msg.textContent = err.message; msg.hidden = false;
    }
  };
  return h("details", { class: "new-event" },
    h("summary", { class: "btn" }, "＋ Termin anlegen"),
    h("form", { class: "event-form", onsubmit: submit },
      title,
      h("div", { class: "add" }, date, time, h("span", { class: "quiet" }, "bis"), end),
      place,
      h("div", { class: "who-pick" }, h("span", { class: "quiet" }, "Für:"),
        who.map(([p, c]) => h("label", { class: "check" }, c, face(p, 28), p.name)),
        h("span", { class: "quiet" }, "(nichts gewählt = ganze Familie)")),
      msg,
      h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"),
        h("span", { class: "quiet" }, "Der andere Elternteil bekommt eine Mitteilung."))));
}

async function viewCalendar(root) {
  const [events, profiles] = await Promise.all([api("/calendar?days=7"), api("/profiles")]);
  const names = Object.fromEntries(profiles.map((p) => [p.id, p.name]));
  root.append(newEventForm(profiles));
  const byDay = Map.groupBy ? Map.groupBy(events, (e) => dayOf(e.start)) : groupBy(events, (e) => dayOf(e.start));
  if (!events.length) root.append(h("p", { class: "quiet" }, "Keine Termine in den nächsten 7 Tagen."));
  for (const [day, items] of byDay) {
    root.append(h("h2", {}, day), h("div", { class: "list" }, items.map((e) => eventRow(e, names))));
  }
}

function groupBy(list, keyFn) {
  const m = new Map();
  for (const x of list) { const k = keyFn(x); m.set(k, [...(m.get(k) || []), x]); }
  return m;
}

function eventRow(e, names) {
  const who = e.profile_ids.length ? e.profile_ids.map((id) => names[id]).join(", ") : "Ganze Familie";
  const field = (key, label) => h("input", { value: e[key], placeholder: label, "aria-label": label, "data-key": key });
  const form = h("div", {}, field("bring", "Mitnehmen"), field("pickup", "Wer bringt/holt?"), field("note", "Notiz"),
    h("button", {
      class: "btn", style: "margin-top:8px",
      onclick: async () => {
        const body = Object.fromEntries([...form.querySelectorAll("input")].map((i) => [i.dataset.key, i.value]));
        await api(`/calendar/${encodeURIComponent(e.id)}/note`, { method: "PUT", body });
        render();
      },
    }, "Speichern"));
  return h("div", { class: `row ${e.calendar === "privat" ? "private" : ""}` },
    h("div", { class: "pic" }, picture(e.image, "")),
    h("div", { class: "main" },
      h("strong", {}, e.title),
      h("div", { class: "meta" }, e.all_day ? "ganztägig" : `${timeOf(e.start)}–${timeOf(e.end)}`, e.location ? ` · ${e.location}` : "", ` · ${who}`),
      e.description ? h("div", { class: "meta" }, e.description) : null,
      e.bring ? h("div", {}, `🎒 ${e.bring}`) : null,
      e.pickup ? h("div", {}, `🚗 ${e.pickup}`) : null,
      e.note ? h("div", {}, `📝 ${e.note}`) : null,
      h("details", {}, h("summary", { class: "quiet" }, "Zusatzinfos bearbeiten"), form,
        e.id.startsWith("app-")
          ? confirmButton("Termin löschen", "Wirklich löschen?", async () => { await api(`/calendar/events/${e.id}`, { method: "DELETE" }); render(); })
          : null)));
}

// ---------- Start ----------

async function render() {
  try {
    if (!me) me = await api("/auth/me");
    const profile = me.profile;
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

applyTheme();
if ("serviceWorker" in navigator) navigator.serviceWorker.register("/sw.js");
render();
