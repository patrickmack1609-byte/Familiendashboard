// Gemeinsame Bausteine für alle Ansichten (Smartphone, Tablet, Küchen-Display).
import { utterance } from "./voice.js";

/** Baut DOM-Elemente sicher auf (kein innerHTML mit Daten). */
export function h(tag, attrs = {}, ...children) {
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

export function svg(tag, attrs = {}, ...children) {
  const el = document.createElementNS("http://www.w3.org/2000/svg", tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  el.append(...children);
  return el;
}

/**
 * Kurzes Gedächtnis fürs Blättern: load() fragt dieselbe Adresse höchstens einmal pro Minute beim Server ab.
 * Jede Änderung über api() (alles außer GET, auch Sperren und Profilwechsel) leert es sofort.
 */
const REMEMBER_MS = 60_000;
const remembered = new Map();   // Pfad → { at, data (Promise) }
const WALL_MS = 60 * 60_000;     // so alt darf ein Stand höchstens sein, der an der Küchenwand sofort gezeigt wird
let wall = null;
/**
 * Küchen-Display: Bekanntes sofort zeigen und im Hintergrund auffrischen, damit kein Antippen auf den Server wartet.
 * keeps: Pfade, für die das gilt. affects(pfad): was eine Änderung an diesem Pfad veraltet (RegExp oder null = nichts davon).
 * onFresh(): Der Server hatte etwas Neues. Ohne options wieder das normale Verhalten.
 */
export function showKnownFirst(options = null) { wall = options; remembered.clear(); }
export function forgetLoaded(path = null) {
  if (!wall || !path) return remembered.clear();
  const affected = wall.affects(path);
  for (const key of [...remembered.keys()]) if (!wall.keeps.test(key) || affected?.test(key)) remembered.delete(key);
}
function refresh(path, hit) {
  if (hit.refreshing) return;
  hit.refreshing = true;
  api(path).then(async (data) => {
    const before = JSON.stringify(await hit.data);
    if (remembered.get(path) !== hit) return;   // inzwischen geändert oder vergessen
    remembered.set(path, { at: Date.now(), data: Promise.resolve(data) });
    if (JSON.stringify(data) !== before) wall?.onFresh();
  }).catch((err) => {
    hit.refreshing = false;   // z. B. WLAN weg: der bekannte Stand bleibt stehen, höchstens WALL_MS lang
    if (["pin_required", "login_required", "profile_required"].includes(err.code)) { remembered.clear(); window.dispatchEvent(new Event("fd-locked")); }
  });
}
export function load(path) {
  const hit = remembered.get(path);
  const age = hit ? Date.now() - hit.at : Infinity;
  if (age < REMEMBER_MS) return hit.data;
  if (age < WALL_MS && wall?.keeps.test(path)) { refresh(path, hit); return hit.data; }
  const entry = { at: Date.now(), data: api(path) };
  remembered.set(path, entry);
  entry.data.catch(() => { if (remembered.get(path) === entry) remembered.delete(path); });   // Fehler nicht merken
  return entry.data;
}
/** Schon einmal holen, was vermutlich als Nächstes angetippt wird (z. B. der Nachbarmonat); Fehler sind hier egal. */
export function preload(...paths) { for (const p of paths) load(p).catch(() => {}); }

/**
 * Ansicht wechseln, ohne dass der Bildschirm zwischendurch leer wird: Das Bisherige bleibt (leicht blass) stehen,
 * bis work() die neue Ansicht mit root.replaceChildren(…) einsetzt. Ist die Sitzung inzwischen gesperrt,
 * zeigt app.js den passenden Schritt (PIN, Anmeldung).
 */
export async function swap(root, work) {
  root.classList.add("busy");
  root.setAttribute("aria-busy", "true");
  try {
    await work();
  } catch (err) {
    if (["pin_required", "login_required", "profile_required"].includes(err.code)) { window.dispatchEvent(new Event("fd-locked")); return; }
    root.querySelector(":scope > .swap-error")?.remove();
    root.prepend(h("p", { class: "error swap-error", role: "alert" }, `Laden hat nicht geklappt: ${err.message}`));
  } finally {
    root.classList.remove("busy");
    root.removeAttribute("aria-busy");
  }
}

/** Ruft die API auf. Anmeldung läuft über ein Cookie, das der Browser selbst mitschickt. */
export async function api(path, options = {}) {
  const writes = options.method && options.method !== "GET";
  if (writes) forgetLoaded(path);
  try {
    return await request(path, options);
  } finally {
    if (writes) forgetLoaded(path);   // auch, was während des Speicherns gelesen wurde
  }
}

async function request(path, options) {
  const res = await fetch(`/api${path}`, {
    ...options,
    credentials: "same-origin",
    headers: { "Content-Type": "application/json", ...options.headers },
    // Auch ohne Inhalt "{}" mitschicken: manche Server (Strato) lassen sonst bei DELETE den Content-Type weg.
    body: options.body ? JSON.stringify(options.body) : (options.method && options.method !== "GET" ? "{}" : undefined),
  });
  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    const err = new Error(data.error || `Fehler ${res.status}`);
    err.code = data.code;   // login_required, profile_required, pin_required
    err.status = res.status;
    throw err;
  }
  return res.json();
}

export const euro = (cents) => (cents / 100).toLocaleString("de-DE", { style: "currency", currency: "EUR" });
// Deutsche Anzeige unabhängig von der Spracheinstellung des Geräts: 10.12.2026 und 07:05 (24 Stunden).
const pad = (n) => String(n).padStart(2, "0");
export const WEEKDAY_NAMES = ["Sonntag", "Montag", "Dienstag", "Mittwoch", "Donnerstag", "Freitag", "Samstag"];
export const dateDe = (d) => `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.${d.getFullYear()}`;
export const isoDate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
export const timeOf = (iso) => { const d = new Date(iso); return `${pad(d.getHours())}:${pad(d.getMinutes())}`; };
export const dayOf = (iso) => { const d = new Date(iso); return `${WEEKDAY_NAMES[d.getDay()]}, ${dateDe(d)}`; };

// ---------- Mehrtägige Termine ----------

/** Letzter Tag eines Termins (ganztägige enden um Mitternacht nach ihrem letzten Tag). */
export function lastDayOf(e) {
  const start = new Date(e.start), end = new Date(e.end || e.start);
  return isoDate(e.all_day && end > start ? new Date(end - 1) : end);
}
const dayMonth = (d) => dateDe(d).slice(0, 6);
/** „10:00–11:00 Uhr“, „ganztägig“ oder über mehrere Tage „28.03.–02.04., ganztägig“ bzw. „28.03. 18:00 – 02.04. 12:00 Uhr“ */
export function whenOf(e) {
  const start = new Date(e.start), last = lastDayOf(e);
  if (last === isoDate(start)) return e.all_day ? "ganztägig" : `${timeOf(e.start)}–${timeOf(e.end)} Uhr`;
  const until = dayMonth(noon(last));
  return e.all_day ? `${dayMonth(start)}–${until}, ganztägig` : `${dayMonth(start)} ${timeOf(e.start)} – ${until} ${timeOf(e.end)} Uhr`;
}
/** Kurze Uhrzeit an einem bestimmten Tag: Beginn; an späteren Tagen eines mehrtägigen Termins „bis 12:00“ oder nichts. */
export function timeOn(e, day) {
  if (e.all_day) return "";
  const key = isoDate(day);
  if (isoDate(new Date(e.start)) === key) return timeOf(e.start);
  return lastDayOf(e) === key ? `bis ${timeOf(e.end)}` : "";
}

const MONTH_NAMES = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
const noon = (iso) => new Date(`${iso}T12:00`);   // mittags: keine Sprünge durch die Zeitumstellung
/** „Mi, 23.12.2026“ */
const dateShort = (d) => `${WEEKDAY_NAMES[d.getDay()].slice(0, 2)}, ${dateDe(d)}`;

/**
 * Datumsfeld „Mi, 23.12.2026“ mit ‹ › für einen Tag zurück/vor. Antippen öffnet eine kleine Monatsansicht (keine Tastatur).
 * Eigenes Feld statt <input type="date">, weil das je nach Gerätesprache MM/DD/YYYY zeigt.
 * Element mit .iso() → "JJJJ-MM-TT" oder "" (leer).
 * clearable: Datum ist freiwillig, die Monatsansicht bietet „Kein Datum“ an.
 * onChange(neu, alt): nach jeder Auswahl. .set(iso) ändert das Datum, ohne onChange aufzurufen.
 */
export function dateField(iso = "", label = "Datum", { clearable = false, onChange = null } = {}) {
  let value = iso || "";
  const input = h("input", { class: "date-de", readonly: true, inputmode: "none", placeholder: "Datum wählen", "aria-label": label, "aria-haspopup": "dialog" });
  const set = (v) => { value = v; input.value = v ? dateShort(noon(v)) : ""; };
  const pick = (v) => { const old = value; set(v); onChange?.(v, old); };
  const step = (n) => {
    const d = value ? noon(value) : new Date();
    if (value) d.setDate(d.getDate() + n);
    pick(isoDate(d));
  };
  const open = () => pickDate(el, { value, label, clearable, onPick: pick });
  input.addEventListener("click", open);
  input.addEventListener("keydown", (ev) => {
    if (ev.key === "Enter" || ev.key === " ") { ev.preventDefault(); open(); }
  });
  const el = h("span", { class: "date-field" },
    h("button", { type: "button", class: "step", "aria-label": "Einen Tag früher", onclick: () => step(-1) }, "‹"),
    input,
    h("button", { type: "button", class: "step", "aria-label": "Einen Tag später", onclick: () => step(1) }, "›"));
  set(value);
  el.iso = () => value;
  el.set = set;
  return el;
}

const SWIPE_PX = 40;

/**
 * Kleine Monatsansicht zum Antippen eines Tages: Monat wechseln mit ‹ ›, Wischen oder den Listen für Monat und Jahr.
 * years: so viele Jahre vor und zurück stehen zur Wahl.
 * Der Dialog hängt im Datumsfeld selbst: So verschwindet er mit, wenn das Formular geschlossen wird (z. B. Sperre an der Küche).
 */
export function pickDate(host, { value, label, clearable = false, years = 40, onPick }) {
  if (host.querySelector("dialog")) return;
  const today = isoDate(new Date());
  const month = noon(value || today);
  month.setDate(1);

  const thisYear = new Date().getFullYear();
  const firstYear = Math.min(thisYear - years, month.getFullYear());
  const lastYear = Math.max(thisYear + years, month.getFullYear());
  const go = () => { month.setFullYear(Number(yearPick.value), Number(monthPick.value)); paint(); };
  const monthPick = h("select", { "aria-label": "Monat", onchange: go }, MONTH_NAMES.map((m, i) => h("option", { value: i }, m)));
  const yearPick = h("select", { "aria-label": "Jahr", onchange: go },
    Array.from({ length: lastYear - firstYear + 1 }, (_, i) => h("option", { value: firstYear + i }, firstYear + i)));
  const move = (n) => {
    const to = new Date(month);
    to.setMonth(to.getMonth() + n);
    if (to.getFullYear() < firstYear || to.getFullYear() > lastYear) return;
    month.setTime(to.getTime());
    paint(n > 0 ? "next" : "prev");
  };
  const arrow = (n, text, name) => h("button", { type: "button", class: "dp-nav", "aria-label": name, onclick: () => move(n) }, text);

  const days = h("div", { class: "dp-days" });
  const paint = (slide = "") => {
    monthPick.value = month.getMonth();
    yearPick.value = month.getFullYear();
    const d = new Date(month);
    d.setDate(1 - (d.getDay() + 6) % 7);   // Montag vor dem Monatsersten
    const cells = [];
    for (let i = 0; i < 42; i++, d.setDate(d.getDate() + 1)) {   // immer 6 Wochen, damit beim Blättern nichts springt
      const iso = isoDate(d);
      const cls = ["dp-day", d.getMonth() !== month.getMonth() && "other", i % 7 > 4 && "weekend", iso === today && "today", iso === value && "chosen"];
      cells.push(h("button", { type: "button", class: cls.filter(Boolean).join(" "), "aria-label": dayOf(d),
        "aria-pressed": String(iso === value), "aria-current": iso === today ? "date" : null, onclick: () => done(iso) }, d.getDate()));
    }
    const grid = h("div", { class: `dp-grid ${slide}` }, cells);
    days.replaceChildren(grid);
  };

  // Wischen: nach links = nächster Monat, nach rechts = voriger
  let from = null;
  let swiped = false;
  days.addEventListener("pointerdown", (ev) => { from = ev.isPrimary ? [ev.clientX, ev.clientY] : null; swiped = false; });
  days.addEventListener("pointercancel", () => { from = null; });
  days.addEventListener("pointerup", (ev) => {
    if (!from) return;
    const [dx, dy] = [ev.clientX - from[0], ev.clientY - from[1]];
    from = null;
    if (Math.abs(dx) < SWIPE_PX || Math.abs(dx) < Math.abs(dy)) return;
    swiped = true;
    move(dx < 0 ? 1 : -1);
  });
  days.addEventListener("click", (ev) => { if (swiped) { ev.stopPropagation(); swiped = false; } }, { capture: true });

  const done = (iso) => { onPick(iso); dialog.close(); };
  const weekday = value ? (noon(value).getDay() + 6) % 7 : -1;
  const dialog = h("dialog", { class: "date-pick", "aria-label": `${label} wählen` },
    h("div", { class: "dp-card" },
      h("p", { class: "dp-now" }, value ? dayOf(noon(value)) : "Noch kein Datum gewählt"),
      h("div", { class: "dp-head" }, arrow(-1, "‹", "Voriger Monat"), monthPick, yearPick, arrow(1, "›", "Nächster Monat")),
      h("div", { class: "dp-week", "aria-hidden": "true" }, [1, 2, 3, 4, 5, 6, 0].map((n, i) =>
        h("span", { class: `${i > 4 ? "weekend" : ""} ${i === weekday ? "chosen" : ""}` }, WEEKDAY_NAMES[n].slice(0, 2)))),
      days,
      h("div", { class: "dp-foot" },
        h("button", { type: "button", class: "btn secondary", onclick: () => done(today) }, "Heute"),
        clearable ? h("button", { type: "button", class: "btn secondary", onclick: () => done("") }, "Kein Datum") : null,
        h("button", { type: "button", class: "btn secondary", onclick: () => dialog.close() }, "Abbrechen"))));
  dialog.addEventListener("click", (ev) => { if (ev.target === dialog) dialog.close(); });   // Tipp daneben
  // Listen im Dialog sollen im Formular darunter nichts auslösen
  for (const type of ["change", "input"]) dialog.addEventListener(type, (ev) => ev.stopPropagation());
  dialog.addEventListener("close", () => dialog.remove());
  paint();
  host.append(dialog);
  dialog.showModal();
  (dialog.querySelector(".dp-day.chosen") || dialog.querySelector(".dp-day.today"))?.focus();
}

/** Uhrzeit im 24-Stunden-Format (00:00–23:59) mit zwei Auswahllisten. .value() → "HH:MM" oder "". */
export function timeField(label = "Uhrzeit", value = "") {
  const [hh, mm] = value ? value.split(":") : ["", ""];
  const hour = h("select", { "aria-label": `${label}, Stunde` }, h("option", { value: "" }, "--"),
    Array.from({ length: 24 }, (_, i) => h("option", { value: pad(i), selected: pad(i) === hh }, pad(i))));
  // 5-Minuten-Schritte, dazu eine schon vorhandene krumme Minute (z. B. 14:07 aus einer Termin-Datei)
  const minutes = Array.from({ length: 12 }, (_, i) => pad(i * 5));
  if (mm && !minutes.includes(mm)) minutes.push(mm);
  const minute = h("select", { "aria-label": `${label}, Minute` },
    minutes.sort().map((m) => h("option", { value: m, selected: m === mm }, m)));
  const el = h("span", { class: "time-field" }, hour, ":", minute, h("span", { class: "quiet" }, "Uhr"));
  el.value = () => (hour.value ? `${hour.value}:${minute.value}` : "");
  return el;
}
const isImageUrl = (s) => /^(\/|https?:)/.test(s);

export function picture(image, alt) {
  return isImageUrl(image) ? h("img", { src: image, alt }) : h("span", { role: "img", "aria-label": alt }, image);
}

const CALENDAR_EMOJI = "📅";   // zeigt auf jedem Gerät fest den 17. Juli, deshalb hier ein eigenes Blatt
/** Kleines Kalenderblatt mit Monat und Tag („DEZ 24“), so groß wie ein Emoji. date: Zeitpunkt, JJJJ-MM-TT oder MM-TT. */
export function dateIcon(date = new Date()) {
  const day = /^(?:(\d{4})-)?(\d\d-\d\d)$/.exec(date);
  const d = new Date(day ? `${day[1] ?? 2000}-${day[2]}T12:00` : date);   // 2000: Schaltjahr, für den 29.02.
  if (Number.isNaN(d.getTime())) return dateIcon();   // ein falsches Datum darf nie die ganze Ansicht abbrechen
  const label = (y, size, fill, text) => svg("text", { x: 16, y, "font-size": size, fill, "text-anchor": "middle", "font-weight": 700 }, text);
  return svg("svg", { class: "date-icon", viewBox: "0 0 32 32", "aria-hidden": "true" },
    svg("rect", { x: 1, y: 2, width: 30, height: 29, rx: 6, fill: "#fff" }),
    svg("path", { d: "M1 12V8a6 6 0 0 1 6-6h18a6 6 0 0 1 6 6v4z", fill: "#e5484d" }),
    label(10.2, 8.5, "#fff", MONTH_NAMES[d.getMonth()].slice(0, 3).toUpperCase()),
    label(27.5, 16.5, "#1d2433", String(d.getDate())));
}
/** Bild eines Termins; ohne eigenes Bild das Kalenderblatt mit seinem Datum. */
export function eventPic(e, alt = "") {
  if (e.image !== CALENDAR_EMOJI) return e.image ? picture(e.image, alt) : "";
  return alt ? h("span", { role: "img", "aria-label": alt }, dateIcon(e.start)) : dateIcon(e.start);
}

/**
 * Bild eines Gerichts oder Wunsches: Emoji oder Foto (z. B. /api/recipes/r781675/photo), nur zur Zierde.
 * Fehlt das Foto, erscheint ein Teller.
 */
export function dishPic(image, cls = "") {
  if (!isImageUrl(image || "")) return h("span", { class: cls, "aria-hidden": "true" }, image || "🍽️");
  const box = h("span", { class: `${cls} has-photo`, "aria-hidden": "true" });
  const img = h("img", { src: image, alt: "", loading: "lazy" });
  img.onerror = () => { box.classList.remove("has-photo"); box.replaceChildren("🍽️"); };
  box.append(img);
  return box;
}

/** Vorlesen (Kinder können noch nicht lesen). */
export function speak(text, card) {
  if (!("speechSynthesis" in window)) return;
  speechSynthesis.cancel();
  const u = utterance(text);   // Stimme, Tempo, Tonhöhe aus den Einstellungen dieses Geräts
  card?.classList.add("speaking");
  u.onend = u.onerror = () => card?.classList.remove("speaking");
  speechSynthesis.speak(u);
}

/** Gesicht einer Person: Foto, wenn vorhanden, sonst das Emoji. */
/**
 * Kästchen „Für:“ wie beim Termin. .ids() liefert die angehakten Personen; nichts angehakt = ganze Familie.
 * compact: nur Namen ohne Gesichter (viele Zeilen untereinander, z. B. Kontoauszug).
 */
export function whoPick(profiles, selected = [], { compact = false, onChange = null } = {}) {
  const boxes = profiles.map((p) => [p, h("input", { type: "checkbox", value: p.id, checked: selected.includes(p.id), onchange: onChange })]);
  const el = h("div", { class: `who-pick ${compact ? "compact" : ""}`, role: "group", "aria-label": "Für wen?" }, h("span", { class: "quiet" }, "Für:"),
    boxes.map(([p, c]) => h("label", { class: "check" }, c, compact ? null : face(p, 28), p.name)));
  el.ids = () => boxes.filter(([, c]) => c.checked).map(([p]) => p.id);
  el.set = (ids) => { for (const [p, c] of boxes) c.checked = ids.includes(p.id); };
  return el;
}

/**
 * Haken „Steuererklärung“ passend zur Kategorie: Bei tax_default (medizinische Leistungen) ist er gesetzt, bei tax_rx (Arzneimittel)
 * nur, wenn rxOn() „auf Rezept“ meldet, bis man ihn selbst wegnimmt; bei allen anderen bleibt er, wie man ihn gesetzt hat.
 * @param checked  gespeicherter Stand beim Ändern einer Ausgabe, sonst weglassen
 * el.sync() nach dem Setzen der Kategorie per Programm aufrufen; el.offered() = Kategorie mit möglicher Vorbelegung gewählt;
 * el.followRx() nach dem Umschalten von „auf Rezept“ aufrufen
 */
export function taxCheck(select, categories, { checked = null, label = null, rxOn = () => false } = {}) {
  const chosen = () => categories.find((c) => c.id === Number(select.value));
  const auto = () => { const c = chosen(); return !!c?.tax_default || (!!c?.tax_rx && rxOn()); };
  let wasAuto = auto();
  const state = { true: true, false: false };   // Stand je Art der Kategorie (mit/ohne Vorbelegung)
  if (checked !== null) state[wasAuto] = checked;
  const el = h("input", { type: "checkbox", checked: state[wasAuto], "aria-label": label, onchange: () => { state[wasAuto] = el.checked; } });
  el.offered = () => { const c = chosen(); return !!(c?.tax_default || c?.tax_rx); };
  el.sync = () => { wasAuto = auto(); el.checked = state[wasAuto]; };
  el.followRx = () => { if (chosen()?.tax_rx) { state[auto()] = auto(); el.sync(); } };
  select.addEventListener("change", el.sync);
  return el;
}

export function face(profile, size = 64) {
  const fallback = () => h("span", { class: "face emoji", style: `--size:${size}px`, role: "img", "aria-label": profile.name }, profile.avatar);
  if (!profile.photo) return fallback();
  const img = h("img", { class: "face", style: `--size:${size}px; border-color:${profile.color}`, src: profile.photo, alt: profile.name });
  img.addEventListener("error", () => img.replaceWith(fallback()), { once: true });
  return img;
}

// ---------- Hell / Dunkel ----------

const THEME_KEY = "fd-theme";

function storedTheme() {
  try { return localStorage.getItem(THEME_KEY); } catch { return null; }
}

/** Aktuelles Design: gespeicherte Wahl dieses Geräts, sonst Einstellung des Systems. */
export function currentTheme() {
  const t = storedTheme();
  return t === "light" ? "light" : "dark";   // ohne Wahl: dunkel (Hauptlook)
}

export function applyTheme(theme = currentTheme()) {
  document.documentElement.dataset.theme = theme;
  document.querySelector('meta[name="theme-color"]')?.setAttribute("content", theme === "dark" ? "#080c17" : "#eef1f9");
}

/** Design für dieses Gerät merken und anwenden. */
export function setTheme(theme) {
  try { localStorage.setItem(THEME_KEY, theme); } catch { /* ohne Speicher nur bis zum Neuladen */ }
  applyTheme(theme);
}

/** Schalter für das dunkle Design; die Wahl gilt für dieses Gerät. */
export function themeSwitch({ label = true } = {}) {
  const knob = h("span", { class: "knob", "aria-hidden": "true" });
  const btn = h("button", { type: "button", class: "theme-switch", role: "switch", "aria-label": "Dunkles Design" },
    label ? h("span", {}, "Dunkel") : null, h("span", { class: "track" }, knob));
  const paint = () => {
    const dark = currentTheme() === "dark";
    btn.setAttribute("aria-checked", String(dark));
    knob.textContent = dark ? "🌙" : "☀️";
  };
  btn.addEventListener("click", () => {
    const next = currentTheme() === "dark" ? "light" : "dark";
    setTheme(next);
    document.querySelectorAll(".theme-switch").forEach((s) => s !== btn && s.dispatchEvent(new Event("repaint")));
    paint();
  });
  btn.addEventListener("repaint", paint);
  paint();
  return btn;
}


/** PIN-Tastatur. onSubmit(pin) wirft bei falscher PIN einen Fehler; dann erscheint die Meldung. */
export function pinPad({ profile, title, onSubmit, onCancel, cancelLabel = "Abbrechen", extra = null }) {
  let pin = "";
  const message = h("p", { class: "error", hidden: true });
  const dots = h("div", { class: "pin-dots", "aria-live": "polite" });
  const showDots = () => dots.replaceChildren(...Array.from({ length: Math.max(4, pin.length) }, (_, i) => h("span", { class: i < pin.length ? "on" : "" })));
  let checking = false;
  const submit = async () => {
    checking = true;
    message.textContent = "Einen Moment …";   // sofort zeigen, dass OK angekommen ist
    message.className = "quiet";
    message.hidden = false;
    try {
      await onSubmit(pin);
    } catch (err) {
      pin = "";
      showDots();
      message.textContent = err.message;
      message.className = "error";
    } finally {
      checking = false;
    }
  };
  const press = (key) => {
    if (checking) return;
    if (key === "⌫") pin = pin.slice(0, -1);
    else if (key === "OK") return pin.length >= 4 && submit();
    else if (pin.length < 8) pin += key;
    showDots();
  };
  showDots();
  return h("div", { class: "pin" },
    profile ? face(profile, 96) : null,
    h("h1", {}, title),
    message,
    dots,
    h("div", { class: "pin-pad" },
      ["1", "2", "3", "4", "5", "6", "7", "8", "9", "⌫", "0", "OK"].map((k) =>
        h("button", { type: "button", class: k === "OK" ? "btn" : "btn secondary", "aria-label": k === "⌫" ? "löschen" : k, onclick: () => press(k) }, k))),
    extra,
    onCancel ? h("button", { type: "button", class: "btn secondary", onclick: onCancel }, cancelLabel) : null,
  );
}

/**
 * Bildschirm-Tastatur für das Küchen-Display (Touchscreen ohne echte Tastatur).
 * Schreibt in das übergebene Eingabefeld; Enter schickt das Formular ab.
 */
export function screenKeyboard(input) {
  let shift = true;   // erster Buchstabe groß
  const rows = ["1234567890ß", "qwertzuiopü", "asdfghjklöä", "yxcvbnm,.-"];
  const letterButtons = [];
  const type = (text) => {
    input.value += text;
    input.dispatchEvent(new Event("input"));
    if (shift) { shift = false; paint(); }
  };
  const upper = (ch) => (shift && ch !== "ß" ? ch.toUpperCase() : ch);
  const paint = () => letterButtons.forEach(([b, ch]) => { b.textContent = upper(ch); });
  const key = (label, action, cls = "") => h("button", { type: "button", class: `key ${cls}`, onclick: action }, label);
  const board = h("div", { class: "osk", "aria-label": "Bildschirm-Tastatur" },
    rows.map((row) => h("div", { class: "osk-row" }, [...row].map((ch) => {
      const b = key(ch, () => type(upper(ch)));
      letterButtons.push([b, ch]);
      return b;
    }))),
    h("div", { class: "osk-row" },
      key("⇧", () => { shift = !shift; paint(); }, "wide"),
      key("Leertaste", () => type(" "), "space"),
      key("⌫", () => { input.value = input.value.slice(0, -1); if (!input.value) { shift = true; paint(); } }, "wide"),
      key("↵", () => input.form?.requestSubmit(), "wide enter"),
      key("⌄", () => { board.hidden = true; }, "wide")),
  );
  // Erst zeigen, wenn jemand ins Feld tippt; so bleibt Platz für die Liste.
  board.hidden = true;
  input.addEventListener("focus", () => { board.hidden = false; });
  input.form?.addEventListener("submit", () => { shift = true; paint(); });
  paint();
  return board;
}

/** Ein Knopf, der beim ersten Tippen nachfragt und erst beim zweiten Tippen ausführt (statt confirm()). */
export function confirmButton(label, confirmLabel, action, cls = "btn secondary") {
  let armed = false;
  let timer;
  const b = h("button", {
    type: "button", class: cls,
    onclick: async () => {
      if (!armed) {
        armed = true;
        b.textContent = confirmLabel;
        b.classList.add("danger");
        timer = setTimeout(() => { armed = false; b.textContent = label; b.classList.remove("danger"); }, 4000);
        return;
      }
      clearTimeout(timer);
      await action();
    },
  }, label);
  return b;
}

/** Hinweis statt Link: die Datei ist älter als 2 Jahre und liegt nur noch auf dem Storage Share. */
export function homeOnly(name = "") {
  return h("span", { class: "home-only", title: "Älter als 2 Jahre: Die Datei liegt nur noch auf dem Storage Share" },
    h("span", { class: "tag" }, "☁️ Storage Share"), name ? h("span", { class: "receipt-name" }, name) : null);
}

/**
 * Monatsfeld (Monat und Jahr) als zwei Auswahllisten statt <input type="month">, das je nach
 * Gerätesprache anders aussieht. .value() → "JJJJ-MM" oder "" (kein Monat gewählt).
 */
export function monthField(ym = "", label = "Monat", { empty = false } = {}) {
  const NAMES = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];
  const [yy, mm] = ym ? ym.split("-") : ["", ""];
  const now = new Date().getFullYear();
  const first = Math.min(now - 15, Number(yy) || now);
  const last = Math.max(now + 40, Number(yy) || now);
  const month = h("select", { "aria-label": `${label}, Monat` }, empty ? h("option", { value: "" }, "--") : null,
    NAMES.map((n, i) => h("option", { value: pad(i + 1), selected: pad(i + 1) === mm }, n)));
  const year = h("select", { "aria-label": `${label}, Jahr` },
    Array.from({ length: last - first + 1 }, (_, i) => String(first + i)).map((y) => h("option", { value: y, selected: y === (yy || String(now)) }, y)));
  const el = h("span", { class: "month-field" }, month, year);
  el.value = () => (month.value ? `${year.value}-${month.value}` : "");
  el.set = (v) => { if (!v) { month.value = empty ? "" : month.value; return; } const [y, m] = v.split("-"); if (![...year.options].some((o) => o.value === y)) year.append(h("option", { value: y }, y)); year.value = y; month.value = m; };
  return el;
}

/**
 * Weitere Bereiche für das Küchen-Display, die erst nach der Eltern-PIN aufgehen.
 * Ein Modul trägt sich selbst ein, z. B. kitchenViews.planung = { icon: "📊", label: "Budgetplanung", view: (root) => … }.
 */
export const kitchenViews = {};

/**
 * Hamburger-Menü (☰). entries: { icon, label, onClick, current, badge, quietBadge, after, class } oder "-" für eine Trennlinie.
 * Die Zahl am Knopf ist die Summe der badge-Werte; setBadge(cls, n) ändert sie später.
 * quietBadge: Zahl nur unauffällig am Eintrag, zählt nicht am Knopf (z. B. offene Einkäufe).
 */
export function hamburgerMenu(entries, { label = "Menü", className = "" } = {}) {
  const panel = h("div", { class: "menu-panel", role: "menu", "aria-label": label, hidden: true });
  const total = h("span", { class: "badge", hidden: true });
  const counts = new Map();
  const paintTotal = () => {
    const n = [...counts.values()].reduce((a, b) => a + b, 0);
    total.textContent = n; total.hidden = !n;
  };
  for (const e of entries) {
    if (e === "-") { panel.append(h("hr")); continue; }
    const badge = h("span", { class: e.quietBadge ? "badge inline quiet-badge" : "badge inline", hidden: true });
    const item = h("button", { class: `menu-item ${e.class ?? ""}`, role: "menuitem", "aria-current": e.current ? "page" : null,
      onclick: () => { close(); e.onClick(); } },
      h("span", { class: "menu-icon", "aria-hidden": "true" }, e.icon), h("span", { class: "menu-label" }, e.label), badge,
      e.after ? h("span", { class: "menu-after", "aria-hidden": "true" }, e.after) : null);
    item.setBadge = (n) => { badge.textContent = n; badge.hidden = !n; if (!e.quietBadge) { counts.set(item, n || 0); paintTotal(); } };
    if (e.badge) item.setBadge(e.badge);
    panel.append(item);
  }
  const button = h("button", { class: `menu-btn ${className}`, "aria-label": label, "aria-haspopup": "menu", "aria-expanded": "false",
    onclick: (ev) => { ev.stopPropagation(); panel.hidden ? open() : close(); } },
    h("span", { class: "menu-bars", "aria-hidden": "true" }, h("i"), h("i"), h("i")), total);
  const outside = (ev) => { if (!panel.contains(ev.target)) close(); };
  const esc = (ev) => { if (ev.key === "Escape") { close(); button.focus(); } };
  function open() {
    panel.hidden = false; button.setAttribute("aria-expanded", "true");
    document.addEventListener("click", outside); document.addEventListener("keydown", esc);
    (panel.querySelector("[aria-current=page]") ?? panel.querySelector(".menu-item"))?.focus();
  }
  function close() {
    panel.hidden = true; button.setAttribute("aria-expanded", "false");
    document.removeEventListener("click", outside); document.removeEventListener("keydown", esc);
  }
  const root = h("div", { class: "menu" }, button, panel);
  /** Zahl an einem Eintrag (über seine class) ändern. */
  root.setBadge = (cls, n) => panel.querySelector(`.menu-item.${cls}`)?.setBadge(n);
  return root;
}
