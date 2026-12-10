// Familiendashboard – Oberfläche (ohne Build-Schritt, reines JavaScript).
// Eine App für beide Rollen: Kinder sehen große Bildkarten, Eltern alle Details.

const app = document.getElementById("app");

/** Wer ist an diesem Gerät gerade dran? Kommt vom Server (/api/auth/me). */
let me = null;

// ---------- Hilfen ----------

/** Baut DOM-Elemente sicher auf (kein innerHTML mit Daten). */
function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k.startsWith("on")) el.addEventListener(k.slice(2), v);
    else if (k === "class") el.className = v;
    else el.setAttribute(k, v === true ? "" : v);
  }
  for (const c of children.flat()) if (c != null && c !== false) el.append(c.nodeType ? c : String(c));
  return el;
}

function svg(tag, attrs = {}, ...children) {
  const el = document.createElementNS("http://www.w3.org/2000/svg", tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  el.append(...children);
  return el;
}

/** Ruft die API auf. Anmeldung läuft über ein Cookie, das der Browser selbst mitschickt. */
async function api(path, options = {}) {
  const res = await fetch(`/api${path}`, {
    ...options,
    credentials: "same-origin",
    headers: { "Content-Type": "application/json", ...options.headers },
    body: options.body ? JSON.stringify(options.body) : undefined,
  });
  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    const err = new Error(data.error || `Fehler ${res.status}`);
    err.code = data.code;   // login_required, profile_required, pin_required
    throw err;
  }
  return res.json();
}

const euro = (cents) => (cents / 100).toLocaleString("de-DE", { style: "currency", currency: "EUR" });
const timeOf = (iso) => new Date(iso).toLocaleTimeString("de-DE", { hour: "2-digit", minute: "2-digit" });
const dayOf = (iso) => new Date(iso).toLocaleDateString("de-DE", { weekday: "long", day: "numeric", month: "long" });
const isImageUrl = (s) => /^(\/|https?:)/.test(s);

function picture(image, alt) {
  return isImageUrl(image) ? h("img", { src: image, alt }) : h("span", { role: "img", "aria-label": alt }, image);
}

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
        }, h("span", { class: "avatar" }, p.avatar), h("strong", {}, p.name))
      )
    ),
    h("p", { class: "quiet", style: "margin-top:32px" },
      h("button", { class: "btn secondary", onclick: logoutDevice }, "Dieses Gerät abmelden")),
  );
}

async function chooseProfile(profile, pin = "", remember = false) {
  me = await api("/auth/profile", { method: "POST", body: { profile_id: profile.id, pin, remember } });
  activeTab = "kalender";
  render();
}

/** PIN-Feld für Eltern. Ohne "angemeldet bleiben" sperrt die Ansicht nach einigen Minuten wieder. */
function renderPin(profile, message = "") {
  let pin = "";
  const dots = h("div", { class: "pin-dots", "aria-live": "polite" });
  const showDots = () => dots.replaceChildren(...Array.from({ length: Math.max(4, pin.length) }, (_, i) => h("span", { class: i < pin.length ? "on" : "" })));
  const remember = h("input", { type: "checkbox" });
  const submit = async () => {
    try {
      await chooseProfile(profile, pin, remember.checked);
    } catch (err) {
      renderPin(profile, err.message);
    }
  };
  const press = (key) => {
    if (key === "⌫") pin = pin.slice(0, -1);
    else if (key === "OK") return pin.length >= 4 && submit();
    else if (pin.length < 8) pin += key;
    showDots();
  };
  showDots();
  app.replaceChildren(
    h("div", { class: "pin" },
      h("span", { class: "avatar" }, profile.avatar),
      h("h1", {}, `PIN für ${profile.name}`),
      message ? h("p", { class: "error" }, message) : null,
      dots,
      h("div", { class: "pin-pad" },
        ["1", "2", "3", "4", "5", "6", "7", "8", "9", "⌫", "0", "OK"].map((k) =>
          h("button", { type: "button", class: k === "OK" ? "btn" : "btn secondary", "aria-label": k === "⌫" ? "löschen" : k, onclick: () => press(k) }, k))),
      h("label", { class: "quiet" }, remember, " Auf diesem Gerät angemeldet bleiben (nur eigenes Handy)"),
      h("button", { class: "btn secondary", onclick: switchProfile }, "Anderes Profil"),
    ),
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

function speak(text, card) {
  if (!("speechSynthesis" in window)) return;
  speechSynthesis.cancel();
  const u = new SpeechSynthesisUtterance(text);
  u.lang = "de-DE";
  u.rate = 0.9;
  card?.classList.add("speaking");
  u.onend = () => card?.classList.remove("speaking");
  speechSynthesis.speak(u);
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

  app.replaceChildren(
    h("div", { class: "kid-header" }, h("span", { class: "me", role: "img", "aria-label": profile.name }, profile.avatar), hiddenSwitch),
    ...groups.flatMap((g) => [
      h("div", { class: "day-label" }, h("span", { class: "sun", "aria-hidden": "true" }, g.icon), g.label),
      g.items.length
        ? h("div", { class: "kid-cards" }, g.items.map(kidCard))
        : h("div", { class: "empty-kid", role: "img", "aria-label": "nichts geplant" }, "🧸"),
    ])
  );
}

// ---------- Eltern-Ansicht ----------

const parentTabs = { kalender: "Kalender", einkauf: "Einkauf", budget: "Budget" };
let activeTab = "kalender";

async function renderParent(profile) {
  const content = h("section");
  const tabs = h("nav", { class: "tabs", role: "tablist" },
    Object.entries(parentTabs).map(([key, label]) =>
      h("button", { role: "tab", "aria-selected": String(key === activeTab), onclick: () => { activeTab = key; render(); } }, label)));
  app.replaceChildren(
    h("div", { class: "top" },
      h("h1", {}, `Hallo ${profile.name}`),
      h("div", { class: "actions" },
        h("button", { class: "btn secondary", onclick: lockParent }, "Sperren"),
        h("button", { class: "btn secondary", onclick: switchProfile }, "Profil wechseln"))),
    tabs, content);
  const views = { kalender: viewCalendar, einkauf: viewShopping, budget: viewBudget };
  await views[activeTab](content);
}

async function viewCalendar(root) {
  const [events, profiles] = await Promise.all([api("/calendar?days=7"), api("/profiles")]);
  const names = Object.fromEntries(profiles.map((p) => [p.id, p.name]));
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
      h("details", {}, h("summary", { class: "quiet" }, "Zusatzinfos bearbeiten"), form)));
}

async function viewShopping(root) {
  const items = await api("/shopping");
  const title = h("input", { placeholder: "Was fehlt?", "aria-label": "Artikel" });
  const qty = h("input", { placeholder: "Menge", "aria-label": "Menge", style: "max-width:110px" });
  const add = async (ev) => {
    ev.preventDefault();
    if (!title.value.trim()) return;
    await api("/shopping", { method: "POST", body: { title: title.value, quantity: qty.value } });
    render();
  };
  root.append(
    h("form", { class: "add", onsubmit: add }, title, qty, h("button", { class: "btn" }, "Hinzufügen")),
    h("p", { class: "quiet" }, "Bald auch per Alexa: „Alexa, sag Familienplaner: Milch auf die Liste.“"),
    h("div", { class: "list" }, items.map((i) =>
      h("label", { class: `row ${i.done ? "done" : ""}` },
        h("input", { type: "checkbox", checked: i.done, onchange: async (ev) => { await api(`/shopping/${i.id}`, { method: "PATCH", body: { done: ev.target.checked } }); render(); } }),
        h("div", { class: "main" }, i.title, i.quantity ? h("span", { class: "quiet" }, ` · ${i.quantity}`) : null,
          h("div", { class: "meta" }, `von ${i.added_by}`))))),
    items.some((i) => i.done)
      ? h("button", { class: "btn secondary", style: "margin-top:12px", onclick: async () => { await api("/shopping/done", { method: "DELETE" }); render(); } }, "Erledigte entfernen")
      : null,
  );
}

async function viewBudget(root) {
  const summary = await api("/budget");
  const cat = h("select", { "aria-label": "Kategorie" }, summary.categories.map((c) => h("option", { value: c.id }, c.name)));
  const amount = h("input", { type: "number", step: "0.01", min: "0", inputmode: "decimal", placeholder: "Betrag €", "aria-label": "Betrag in Euro", style: "max-width:130px" });
  const desc = h("input", { placeholder: "Wofür?", "aria-label": "Beschreibung" });
  const add = async (ev) => {
    ev.preventDefault();
    const cents = Math.round(parseFloat(amount.value.replace(",", ".")) * 100);
    if (!cents) return;
    await api("/budget/expenses", { method: "POST", body: { category_id: Number(cat.value), amount_cents: cents, description: desc.value } });
    render();
  };
  root.append(
    h("p", {}, h("strong", {}, euro(summary.total_spent_cents)), ` von ${euro(summary.total_limit_cents)} im ${summary.month}`),
    h("form", { class: "add", onsubmit: add }, cat, amount, desc, h("button", { class: "btn" }, "Ausgabe erfassen")),
    h("div", { class: "list" }, summary.categories.map((c) =>
      h("div", { class: "row" }, h("div", { class: "main" },
        h("strong", {}, c.name),
        h("div", { class: "meta" }, `${euro(c.spent_cents)} von ${euro(c.monthly_limit_cents)}`, c.warning ? " · ⚠️ über 80 %" : ""),
        h("div", { class: `bar ${c.warning ? "warn" : ""}` }, h("span", { style: `width:${Math.min(100, c.ratio * 100)}%` })))))),
    h("p", { class: "quiet" }, "CSV-Import der Kontoumsätze folgt in einer späteren Version."),
  );
}

// ---------- Start ----------

async function render() {
  try {
    if (!me) me = await api("/auth/me");
    const profile = me.profile;
    if (!profile) return await renderProfilePicker();
    if (profile.role === "parent" && !me.parent_unlocked) return renderPin(profile);
    return profile.role === "child" ? await renderKid(profile) : await renderParent(profile);
  } catch (err) {
    // Anmeldung abgelaufen oder Eltern-Ansicht gesperrt: passenden Schritt zeigen.
    if (err.code === "login_required") { me = null; return renderLogin(); }
    if (err.code === "profile_required") { me = { profile: null, parent_unlocked: false }; return render(); }
    if (err.code === "pin_required" && me?.profile) { me = { ...me, parent_unlocked: false }; return renderPin(me.profile); }
    showError(err);
  }
}

if ("serviceWorker" in navigator) navigator.serviceWorker.register("/sw.js");
render();
