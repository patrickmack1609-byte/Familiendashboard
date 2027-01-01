// Termin anlegen und bearbeiten (Eltern-App und Küchen-Display nach Eltern-PIN).
// Termine aus der App („app-…“) und aus dem Google-Kalender „Familie“ („g-…“) sind ganz änderbar
// und löschbar; andere (z. B. Beispieltermine) nur bei den Zusatzinfos (Mitnehmen, Wer bringt/holt, Notiz).

import { icsButton } from "./termin-import.js";
import { h, api, face, timeOf, isoDate, lastDayOf, dateField, timeField, screenKeyboard, confirmButton, dateIcon } from "./ui.js";

/**
 * @param e         Termin aus /api/calendar oder null für einen neuen Termin
 * @param profiles  alle Profile (für „Für wen?“)
 * @param onDone    nach Speichern/Löschen
 * @param onCancel  Abbrechen (optional)
 * @param kitchen   Bildschirm-Tastatur statt Smartphone-Tastatur
 * @param day       Datum (JJJJ-MM-TT) für einen neuen Termin, sonst heute
 * @param at        Beginn (HH:MM) für einen neuen Termin, sonst leer
 * @param kind      "birthday": bei einem neuen Eintrag gleich mit dem Geburtstag beginnen
 * @param prefill   neuer Termin mit ausgefüllten Feldern (aus einer Termin-Datei, siehe termin-import.js)
 */
export function eventEditor(opts) {
  if (opts.e?.birthday) return birthdayEditor(opts);
  if (opts.e || opts.prefill) return termEditor(opts);
  // Neu: oben wählen, ob Termin oder Geburtstag
  const box = h("div", { class: "event-new" });
  const show = (kind) => box.replaceChildren(
    h("div", { class: "kind-switch", role: "group", "aria-label": "Art" },
      [["term", [dateIcon(opts.day ? `${opts.day}T12:00` : undefined), " Termin"]], ["birthday", "🎂 Geburtstag"]].map(([k, text]) =>
        h("button", { type: "button", class: `kind-btn ${k === kind ? "active" : ""}`, "aria-pressed": String(k === kind), onclick: () => show(k) }, text))),
    kind === "birthday" ? birthdayEditor(opts) : termEditor(opts),
    kind === "term" && !opts.kitchen ? icsButton(opts.onCancel) : "");
  show(opts.kind || "term");
  return box;
}

const MONTHS_DE = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"];

/**
 * Geburtstag anlegen oder ändern: jedes Jahr, ganze Familie. Auswahllisten statt Tastatur,
 * damit es auch an der Küche ohne Tippen geht. Geburtsjahr freiwillig (dann steht das Alter dabei).
 */
function birthdayEditor({ e = null, onDone, onCancel = null, kitchen = false, day = null }) {
  const b = e?.birthday || null;
  const msg = h("p", { class: "error", hidden: true });
  const fail = (text) => { msg.textContent = text; msg.hidden = false; };
  const base = day ? new Date(`${day}T12:00`) : new Date();
  const start = e ? new Date(e.start) : base;
  const name = h("input", { value: b?.name || "", placeholder: "Wer hat Geburtstag?", "aria-label": "Name", inputmode: kitchen ? "none" : null });
  const dd = h("select", { "aria-label": "Tag" }, Array.from({ length: 31 }, (_, i) =>
    h("option", { value: i + 1, selected: i + 1 === start.getDate() }, String(i + 1).padStart(2, "0"))));
  const mm = h("select", { "aria-label": "Monat" }, MONTHS_DE.map((m, i) => h("option", { value: i + 1, selected: i === start.getMonth() }, m)));
  const thisYear = new Date().getFullYear();
  const yy = h("select", { "aria-label": "Geburtsjahr" }, h("option", { value: "" }, "Jahr unbekannt"),
    Array.from({ length: thisYear - 1919 }, (_, i) => thisYear - i).map((y) => h("option", { value: y, selected: y === b?.year }, y)));

  const save = async (ev) => {
    ev.preventDefault();
    msg.hidden = true;
    if (!name.value.trim()) return fail("Bitte einen Namen eingeben.");
    const body = { name: name.value, day: Number(dd.value), month: Number(mm.value), year: yy.value ? Number(yy.value) : null };
    try {
      if (b) await api(`/birthdays/${b.id}`, { method: "PATCH", body });
      else await api("/birthdays", { method: "POST", body });
      onDone?.();
    } catch (err) { fail(err.message); }
  };
  const form = h("form", { class: "event-form birthday-form", onsubmit: save },
    name,
    h("div", { class: "add" }, dd, mm, yy),
    h("p", { class: "quiet hint" }, "🎂 Kommt jedes Jahr wieder und gilt für die ganze Familie. Mit Geburtsjahr steht das Alter dabei."),
    msg,
    h("div", { class: "actions left" },
      h("button", { class: "btn" }, b ? "Speichern" : "Geburtstag eintragen"),
      onCancel ? h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen") : null,
      b ? confirmButton("Geburtstag löschen", "Wirklich löschen?", async () => {
        try { await api(`/birthdays/${b.id}`, { method: "DELETE" }); onDone?.(); } catch (err) { fail(err.message); }
      }) : null));
  if (kitchen) {
    const proxy = h("input", { hidden: true });
    form.append(proxy);
    const board = screenKeyboard(proxy);
    proxy.value = name.value;
    proxy.addEventListener("input", () => { name.value = proxy.value; });
    name.addEventListener("focus", () => { proxy.value = name.value; board.hidden = false; });
    form.append(board);
  }
  return form;
}

/** „🎂 Oma Gerda · 70“ für Kalender-Anzeigen */
export function birthdayLabel(e) {
  const b = e.birthday;
  return `🎂 ${b.name}${b.age ? ` · ${b.age}` : ""}`;
}

function termEditor({ e = null, profiles, onDone, onCancel = null, kitchen = false, day = null, at = "", prefill = null }) {
  const isApp = !e || !!e.editable || String(e.id).startsWith("app-");
  const series = !!e?.recurring;
  const msg = h("p", { class: "error", hidden: true });
  const fail = (text) => { msg.textContent = text; msg.hidden = false; };
  const text = (value, placeholder) => h("input", { value: value || "", placeholder, "aria-label": placeholder, inputmode: kitchen ? "none" : null });

  const from = e || prefill;   // woraus die Textfelder gefüllt werden
  const title = text(from?.title, "Was?");
  const firstDay = e ? isoDate(new Date(e.start)) : (prefill?.date || day || isoDate(new Date()));
  const lastDay = dateField(e ? lastDayOf(e) : plusDays(firstDay, prefill?.extra_days || 0), "Bis, Datum");
  // Beginn verschoben: ein eintägiger Termin bleibt eintägig; ein mehrtägiger behält sein Ende,
  // solange es nicht vor dem Beginn liegt (sonst wandert es mit gleicher Dauer mit)
  const date = dateField(firstDay, "Von, Datum", { onChange: (now, before) => {
    const length = daysBetween(before, lastDay.iso());
    if (length <= 0 || lastDay.iso() < now) lastDay.set(plusDays(now, Math.max(0, length)));
  } });
  const time = timeField("Beginn", e && !e.all_day ? timeOf(e.start) : (prefill?.time || at));
  const end = timeField("Ende", e && !e.all_day ? timeOf(e.end) : (prefill?.end_time || ""));
  const place = text(from?.location, "Ort");
  const who = profiles.map((p) => [p, h("input", { type: "checkbox", value: p.id, checked: !!from?.profile_ids?.includes(p.id) })]);
  const bring = text(e?.bring, "Mitnehmen");
  const pickup = text(e?.pickup, "Wer bringt/holt?");
  const note = text(from?.note, "Notiz");
  const tax = h("input", { type: "checkbox", checked: !!e?.tax });
  const textFields = isApp ? [title, place, bring, pickup, note] : [bring, pickup, note];
  // Erinnerung aufs eigene Smartphone (nur Eltern-App; an der Küche gibt es kein „eigenes“ Smartphone)
  const remind = kitchen ? null : reminderField(e?.reminder ?? null);

  const save = async (ev) => {
    ev.preventDefault();
    msg.hidden = true;
    try {
      if (isApp) {
        if (!title.value.trim()) return fail("Bitte einen Titel eingeben.");
        if (!date.iso()) return fail("Bitte ein Datum wählen.");
        const extraDays = daysBetween(date.iso(), lastDay.iso());
        if (extraDays < 0) return fail("„Bis“ liegt vor „Von“. Bitte das Datum prüfen.");
        if (extraDays > 0 && !time.value() !== !end.value()) return fail("Bitte bei „Von“ und „Bis“ eine Uhrzeit wählen oder beide leer lassen (ganztägig).");
        const body = {
          title: title.value, date: date.iso(), time: time.value(), end_time: end.value(), extra_days: extraDays, location: place.value,
          profile_ids: who.filter(([, c]) => c.checked).map(([p]) => p.id), description: e?.description || "",
          tax: tax.checked,
        };
        const saved = e
          ? await api(`/calendar/events/${e.id}`, { method: "PATCH", body })
          : await api("/calendar/events", { method: "POST", body });
        e = { ...(e || {}), id: saved.id };
      }
      if (e && (bring.value || pickup.value || note.value || e.bring || e.pickup || e.note)) {
        await api(`/calendar/${encodeURIComponent(e.id)}/note`, { method: "PUT", body: { bring: bring.value, pickup: pickup.value, note: note.value } });
      }
      if (remind && e && remind.minutes() !== (e.reminder ?? null)) {
        const minutes = remind.minutes();
        if (minutes === undefined) return fail("Bitte die Erinnerungszeit als Zahl eingeben.");
        const allDay = isApp ? !time.value() : !!e.all_day;
        const start = isApp ? isoStart(date.iso(), time.value()) : String(e.start);
        await api(`/calendar/${encodeURIComponent(e.id)}/reminder`, { method: "PUT",
          body: { minutes, start, all_day: allDay, title: isApp ? title.value : e.title, location: isApp ? place.value : (e.location || "") } });
      }
      onDone?.();
    } catch (err) {
      fail(err.message);
    }
  };

  const form = h("form", { class: "event-form", onsubmit: save },
    isApp ? title : h("p", { class: "quiet" }, "Dieser Termin kommt aus dem Familienkalender. Titel und Uhrzeit dort ändern, hier die Zusatzinfos."),
    isApp ? h("div", { class: "event-when" },
      h("span", { class: "quiet" }, "Von"), h("div", {}, date, time),
      h("span", { class: "quiet" }, "Bis"), h("div", {}, lastDay, end)) : null,
    isApp ? h("p", { class: "quiet hint" }, series ? "Ohne Uhrzeit = ganztägig. Mehrere Tage: bei „Bis“ den letzten Tag wählen. Teil einer Serie: Änderungen gelten nur für diesen einen Termin." : "Ohne Uhrzeit = ganztägig. Mehrere Tage: bei „Bis“ den letzten Tag wählen.") : null,
    isApp ? place : null,
    isApp
      ? h("div", { class: "who-pick" }, h("span", { class: "quiet" }, "Für:"),
          who.map(([p, c]) => h("label", { class: "check" }, c, face(p, 28), p.name)),
          h("span", { class: "quiet" }, "(nichts gewählt = ganze Familie)"))
      : null,
    bring, pickup, note,
    isApp ? h("div", { class: "tax-pick" },
      h("label", { class: "check tax-check" }, tax, "Steuererklärung"),
      h("p", { class: "quiet hint" }, "Zum Beispiel Fahrten zum Arzt. Dann die einfache Strecke in die Notiz schreiben, z. B. „4 km“: Die App rechnet Hin- und Rückweg mit 0,30 € je km.")) : null,
    remind,
    msg,
    h("div", { class: "actions left" },
      h("button", { class: "btn" }, e ? "Speichern" : "Termin anlegen"),
      onCancel ? h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen") : null,
      e && isApp ? confirmButton(series ? "Nur diesen Termin löschen" : "Termin löschen", "Wirklich löschen?", async () => {
        try { await api(`/calendar/events/${e.id}`, { method: "DELETE" }); onDone?.(); } catch (err) { fail(err.message); }
      }) : null,
      e && isApp && series ? confirmButton("Ganze Serie löschen", "Alle Termine dieser Serie löschen?", async () => {
        try { await api(`/calendar/events/${e.id}?serie=1`, { method: "DELETE" }); onDone?.(); } catch (err) { fail(err.message); }
      }) : null,
      isApp ? h("span", { class: "quiet" }, "Der andere Elternteil bekommt eine Mitteilung.") : null));

  if (kitchen) {
    // Eine Bildschirm-Tastatur, die in das zuletzt angetippte Textfeld schreibt.
    const proxy = h("input", { hidden: true });
    let target = textFields[0];
    form.append(proxy);
    const board = screenKeyboard(proxy);
    proxy.addEventListener("input", () => { target.value = proxy.value; });
    for (const f of textFields) f.addEventListener("focus", () => { target = f; proxy.value = f.value; board.hidden = false; });
    form.append(board);
  }
  return form;
}

// Mittags rechnen: keine Sprünge durch die Zeitumstellung
const daysBetween = (from, to) => Math.round((new Date(`${to}T12:00`) - new Date(`${from}T12:00`)) / 86_400_000);
function plusDays(iso, n) {
  const d = new Date(`${iso}T12:00`);
  d.setDate(d.getDate() + n);
  return isoDate(d);
}

/** "JJJJ-MM-TT" + "HH:MM" (Ortszeit des Smartphones) → ISO mit Zeitzone; ohne Uhrzeit Mitternacht (ganztägig). */
function isoStart(day, hhmm) {
  return new Date(`${day}T${hhmm || "00:00"}`).toISOString().replace(/\.\d{3}Z$/, "Z");
}

const REMINDER_CHOICES = [[0, "Keine"], [10, "10 Min vorher"], [15, "15 Min vorher"], [30, "30 Min vorher"],
  [60, "1 Std vorher"], [120, "2 Std vorher"], [1440, "1 Tag vorher"], [-1, "Eigene Zeit …"]];
const UNITS = [[1, "Minuten"], [60, "Stunden"], [1440, "Tage"]];

/** Auswahl „⏰ Erinnerung aufs Smartphone“. .minutes() → Zahl, null (keine) oder undefined (ungültige eigene Zeit). */
function reminderField(current) {
  const preset = REMINDER_CHOICES.some(([m]) => m === current) ? current : (current ? -1 : 0);
  const unit = current && current % 1440 === 0 ? 1440 : current && current % 60 === 0 ? 60 : 1;
  const amount = h("input", { type: "number", min: 1, max: 999, inputmode: "numeric", class: "remind-amount",
    "aria-label": "Wie lange vorher", value: preset === -1 ? String(current / unit) : "" });
  const units = h("select", { "aria-label": "Einheit" }, UNITS.map(([v, l]) => h("option", { value: v, selected: v === unit }, l)));
  const custom = h("span", { class: "remind-custom", hidden: preset !== -1 }, amount, units, h("span", { class: "quiet" }, "vorher"));
  const pick = h("select", { "aria-label": "Erinnerung", onchange: () => {
    custom.hidden = pick.value !== "-1";
    if (!custom.hidden && !amount.value) amount.focus();
  } }, REMINDER_CHOICES.map(([m, l]) => h("option", { value: m, selected: m === preset }, l)));
  const el = h("div", { class: "remind-pick" },
    h("label", { class: "remind-row" }, h("span", {}, "⏰ Erinnerung aufs Smartphone"), pick), custom,
    h("p", { class: "quiet hint" }, "Nur für dich. Die Mitteilung zeigt groß, was mitzunehmen ist. Ganztägig: ab 07:00 Uhr. Mitteilungen müssen in den Einstellungen eingeschaltet sein."));
  el.minutes = () => {
    const v = Number(pick.value);
    if (v === 0) return null;
    if (v > 0) return v;
    const n = Number(amount.value);
    return Number.isInteger(n) && n > 0 ? n * Number(units.value) : undefined;
  };
  return el;
}
