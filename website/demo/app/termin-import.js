// Termin-Dateien (.ics, z. B. vom Friseur) in den Familienkalender übernehmen.
// Die Datei kommt über die Widget-App (Android: Datei antippen ▸ „Familienkalender“, Link #termin-import=<Datei als Base64>)
// oder über den Knopf „Termin-Datei öffnen“. Erst prüfen, gespeichert wird nur auf Knopfdruck.

import { h, api, dayOf } from "./ui.js";

const KEY = "fd-termin-datei";
const KEEP_MS = 30 * 60_000;   // so lange wartet eine Datei auf die PIN
const MAX_BYTES = 200_000;

function stash(ics) {
  sessionStorage.setItem(KEY, JSON.stringify({ at: Date.now(), ics }));
}

export function dropImport() { sessionStorage.removeItem(KEY); }

/** Wartende Datei (Text) oder null. Liegt im sessionStorage, damit sie PIN-Eingabe und Neuladen übersteht. */
export function pendingImport() {
  try {
    const { at, ics } = JSON.parse(sessionStorage.getItem(KEY));
    return Date.now() - at < KEEP_MS ? ics : null;
  } catch { return null; }
}

/** UTF-8, sonst das alte Windows-Format (Umlaute) */
export function decodeIcs(bytes) {
  try { return new TextDecoder("utf-8", { fatal: true }).decode(bytes); } catch { return new TextDecoder("windows-1252").decode(bytes); }
}

export function fromBase64Url(text) {
  return Uint8Array.from(atob(text.replaceAll("-", "+").replaceAll("_", "/")), (c) => c.charCodeAt(0));
}

/** Datei aus der Adresse nehmen und merken. true = es war eine dabei. */
export function takeImportLink() {
  const prefix = "#termin-import=";
  if (!location.hash.startsWith(prefix)) return false;
  const data = location.hash.slice(prefix.length);
  history.replaceState(null, "", location.pathname + "#kalender");
  // Unlesbares trotzdem merken: der Server meldet dann „kein Termin“, statt dass nichts passiert
  try { stash(decodeIcs(fromBase64Url(data))); } catch { stash("unlesbar"); }
  return true;
}

/** Knopf unter „Neuer Termin“, falls die Datei nicht von selbst in der App aufgeht (z. B. am Computer oder iPhone). */
export function icsButton(onPicked = null) {
  const msg = h("p", { class: "error", hidden: true });
  const file = h("input", { type: "file", hidden: true, accept: ".ics,text/calendar,application/ics,application/octet-stream", onchange: async () => {
    const f = file.files[0];
    file.value = "";
    if (!f) return;
    msg.hidden = f.size <= MAX_BYTES;
    if (f.size > MAX_BYTES) { msg.textContent = "Die Datei ist zu groß für eine Termin-Datei."; return; }
    stash(decodeIcs(await f.arrayBuffer()));
    onPicked?.();
    dispatchEvent(new Event("fd-termin-datei"));
  } });
  return h("div", { class: "ics-pick" }, file,
    h("button", { type: "button", class: "btn secondary", onclick: () => file.click() }, "📥 Termin-Datei öffnen (.ics)"), msg);
}

function hints(t) {
  const end = new Date(`${t.date}T12:00`);
  end.setDate(end.getDate() + t.extra_days);
  return [
    t.exists ? "⚠️ Dieser Termin steht schon im Kalender." : null,
    t.recurring ? "Wiederholt sich: übernommen wird nur der erste Termin." : null,
    t.extra_days ? `Mehrtägig, bis ${dayOf(end)}. Im Kalender der App steht er am ersten Tag.` : null,
  ].filter(Boolean).map((text) => h("p", { class: "quiet import-hint" }, text));
}

/**
 * Fenster mit den Terminen der wartenden Datei.
 * @param me      Elternteil, der die Datei geöffnet hat (als „Für“ vorgewählt)
 * @param editor  eventEditor aus events.js
 * @param onDone  nach dem Schließen, wenn etwas gespeichert wurde
 */
export async function showImport({ profiles, me, editor, onDone }) {
  const ics = pendingImport();
  if (ics === null) return;
  const open = document.querySelector(".import-modal");
  if (open?.dataset.ics === ics) return;   // schon offen: Eingaben nicht verwerfen
  open?.remove();

  let saved = false;
  const close = () => { dropImport(); modal.remove(); if (saved) onDone(); };
  const body = h("div", {}, h("p", { class: "quiet" }, "Datei wird gelesen …"));
  const modal = h("div", { class: "k-modal wk-modal import-modal", role: "dialog", "aria-label": "Termin übernehmen" },
    h("div", { class: "k-card" }, h("h2", {}, "📥 Termin übernehmen"), body));
  modal.dataset.ics = ics;
  document.body.append(modal);

  const closeButton = (text) => h("button", { type: "button", class: "btn secondary", onclick: close }, text);
  let events;
  try {
    ({ events } = await api("/calendar/ics", { method: "POST", body: { ics } }));
  } catch (err) {
    // Gesperrt: nach der PIN geht es mit derselben Datei weiter
    if (["pin_required", "login_required", "profile_required"].includes(err.code)) { modal.remove(); throw err; }
    body.replaceChildren(h("p", { class: "error" }, err.message), closeButton("Schließen"));
    return;
  }

  const form = (t, done, cancel) => (t.cancelled
    ? h("div", {}, h("p", {}, `„${t.title}“ am ${dayOf(new Date(`${t.date}T12:00`))} wurde abgesagt. Falls er im Kalender steht, bitte dort löschen.`),
        h("button", { type: "button", class: "btn secondary", onclick: cancel }, "Schließen"))
    : h("div", {}, hints(t), editor({ prefill: { ...t, profile_ids: [me.id] }, profiles, onDone: done, onCancel: cancel })));

  if (events.length === 1) {
    body.replaceChildren(form(events[0], () => { saved = true; close(); }, close));
    return;
  }
  // Mehrere Termine: Liste, jeder wird einzeln geprüft und gespeichert
  const done = new Set();
  const list = () => body.replaceChildren(
    h("p", { class: "quiet" }, `${events.length} Termine in der Datei. Antippen, prüfen, speichern.`),
    h("div", { class: "list" }, events.map((t) => h("button", { type: "button", class: "row import-row", disabled: done.has(t),
      onclick: () => body.replaceChildren(form(t, () => { saved = true; done.add(t); list(); }, list)) },
      h("div", { class: "main" }, h("strong", {}, t.title),
        h("div", { class: "meta" }, dayOf(new Date(`${t.date}T12:00`)), " · ", t.time ? `${t.time} Uhr` : "ganztägig",
          t.cancelled ? " · abgesagt" : t.exists ? " · steht schon im Kalender" : "")),
      h("span", { "aria-hidden": "true" }, done.has(t) ? "✓" : "›")))),
    closeButton("Fertig"));
  list();
}
