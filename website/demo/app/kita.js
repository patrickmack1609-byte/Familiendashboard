// KiTa-Speiseplan: was die Kinder mittags in der KiTa essen, als Wochenansicht zum Blättern,
// dazu kurze Zeilen im Essensplan. Der Server holt die PDFs der Caterer; gelesen werden sie hier
// im Browser (kita-plan.js), das Ergebnis speichert der Server für alle Geräte.

import { h, api, load, preload, face, dateDe, isoDate, WEEKDAY_NAMES } from "./ui.js";
import { openPdf } from "./receipt.js";
import { readKitaPlan, KITA_PARSER } from "./kita-plan.js";

const addDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
const mondayOf = (d) => { const x = new Date(d); x.setHours(12, 0, 0, 0); return addDays(x, -((x.getDay() + 6) % 7)); };
function weekNumber(d) {
  const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
  t.setUTCDate(t.getUTCDate() + 4 - (t.getUTCDay() || 7));
  return Math.ceil(((t - Date.UTC(t.getUTCFullYear(), 0, 1)) / 86400000 + 1) / 7);
}

let reading = null;   // läuft gerade: neue PDFs lesen (nur einmal gleichzeitig)

/** Neue PDFs lesen und die Tage zum Server schicken. */
async function readPending(ids) {
  for (const id of ids) {
    let days = [];
    try {
      const res = await fetch(`/api/kita/files/${id}`, { credentials: "same-origin" });
      if (!res.ok) continue;
      const pdf = await openPdf(await res.blob());
      try { days = await readKitaPlan(pdf); } finally { pdf.close(); }
    } catch (err) {
      // Ohne PDF-Leser (z. B. offline) später nochmal; eine unlesbare PDF meldet der Server als Hinweis
      if (/PDF-Leser|fetch/i.test(err.message)) return;
    }
    await api(`/kita/files/${id}/plan`, { method: "POST", body: { parser: KITA_PARSER, days } });
  }
}

const fetchKita = (from, days) => load(kitaPath(from, days));
export const kitaPath = (from, days) => `/kita?from=${from}&days=${days}&parser=${KITA_PARSER}`;

/** Speiseplan im Zeitraum, neue PDFs sind dann schon gelesen. */
async function kitaRange(from, days) {
  let plan = await fetchKita(from, days);
  if (plan.pending.length) {
    reading ??= readPending(plan.pending).finally(() => { reading = null; });
    await reading;
    plan = await fetchKita(from, days);
  }
  return plan;
}

/** Für den Essensplan: wie kitaRange, aber ohne Speiseplan einfach null. */
export async function loadKita(from, days) {
  try { return await kitaRange(from, days); } catch { return null; }
}

/** Eine Zeile je Kind im Essensplan; null, wenn für den Tag nichts bekannt ist. */
export function kitaLines(plan, day, { compact = false } = {}) {
  const rows = (plan?.days ?? []).filter((d) => d.day === day);
  if (!rows.length) return null;
  const name = (id) => plan.children.find((c) => c.profile_id === id)?.name ?? "";
  return h("div", { class: `kita-lines ${compact ? "compact" : ""}`, "aria-label": "Mittagessen in der KiTa" },
    rows.map((d) => h("div", { class: "kita-line" },
      h("span", { class: "kita-line-who" }, compact ? name(d.profile_id) : `🧒 ${name(d.profile_id)} in der KiTa:`), " ",
      d.dishes.length ? d.dishes.join(", ") : d.note || d.veggie.join(", "))));
}

/** Wochenansicht: Montag bis Freitag, je Tag beide Kinder. */
export async function kitaView(root, { week = null, kitchen = false, step = 0 } = {}) {
  const now = new Date();
  // Am Wochenende gleich die kommende Woche zeigen
  const current = mondayOf(now.getDay() % 6 === 0 ? addDays(now, 2) : now);
  const monday = mondayOf(week ?? current);
  const box = h("div", { class: `kita ${kitchen ? "kitchen" : ""}` }, h("p", { class: "quiet" }, "Speiseplan wird geladen …"));
  root.replaceChildren(box);
  const [plan, profiles] = await Promise.all([kitaRange(isoDate(monday), 7), load("/profiles")]);
  if (!box.isConnected) return;   // inzwischen weitergeblättert
  const go = (w) => kitaView(root, { week: w, kitchen, step: w ? Math.sign(w - monday) : 0 });
  if (step) preload(kitaPath(isoDate(addDays(monday, 7 * step)), 7));   // in dieselbe Richtung vorausladen
  const children = plan.children.filter((c) => c.url || plan.days.some((d) => d.profile_id === c.profile_id));
  const nav = h("div", { class: "month-nav meal-nav" },
    h("button", { class: "btn secondary small", "aria-label": "Vorige Woche", onclick: () => go(addDays(monday, -7)) }, "‹"),
    h("strong", {}, `KW ${weekNumber(monday)} · ${dateDe(monday).slice(0, 6)} – ${dateDe(addDays(monday, 4))}`),
    h("button", { class: "btn secondary small", "aria-label": "Nächste Woche", onclick: () => go(addDays(monday, 7)) }, "›"),
    isoDate(monday) === isoDate(current) ? null : h("button", { class: "btn secondary small", onclick: () => go(null) }, "Heute"));
  if (!children.length) {
    box.replaceChildren(h("p", {}, "Noch kein Speiseplan hinterlegt. In der Eltern-App unter ⚙️ Einstellungen ▸ KiTa-Speiseplan je Kind den Link zum Speiseplan eintragen."));
    return;
  }

  const meal = (child, key) => {
    const d = plan.days.find((x) => x.day === key && x.profile_id === child.profile_id);
    const profile = profiles.find((p) => p.id === child.profile_id);
    return h("div", { class: "kita-meal" },
      h("div", { class: "kita-who" }, profile ? face(profile, 30) : null, h("span", {}, child.name)),
      d ? h("div", { class: "kita-dishes" },
            d.dishes.map((t, i) => h("div", { class: i ? "" : "main" }, t)),
            d.veggie.length ? h("div", { class: "quiet" }, `🌱 oder ${d.veggie.join(", ")}`) : null,
            d.note ? h("div", { class: "kita-note" }, d.note) : null)
        : h("div", { class: "quiet" }, "–"));
  };
  const cards = Array.from({ length: 5 }, (_, i) => {
    const d = addDays(monday, i);
    const key = isoDate(d);
    return h("section", { class: `meal-day ${key === plan.today ? "today" : ""} ${key < plan.today ? "past" : ""}` },
      h("div", { class: "meal-dayhead" }, h("strong", {}, WEEKDAY_NAMES[d.getDay()]), h("span", { class: "quiet" }, dateDe(d).slice(0, 6))),
      children.map((c) => meal(c, key)));
  });
  const hints = children.map((c) => {
    const mine = plan.days.filter((d) => d.profile_id === c.profile_id);
    const file = mine.find((d) => d.file_id)?.file_id;
    const text = [
      mine.length ? null : `${c.name}: Für diese Woche ${isoDate(monday) < isoDate(current) ? "liegt kein Speiseplan vor" : "ist noch kein Speiseplan veröffentlicht"}.`,
      c.error ? `${c.name}: ${c.error}.` : null,
    ].filter(Boolean).join(" ");
    if (!text && !file) return null;
    return h("p", { class: "quiet" }, text, " ",
      file && !kitchen ? h("a", { href: `/api/kita/files/${file}`, target: "_blank", rel: "noopener" }, `Original-Speiseplan ${c.name} (PDF)`) : null);
  });
  const checked = Math.max(...children.map((c) => c.checked_at ?? 0));
  const again = h("button", { class: "btn secondary small", onclick: async () => {
    again.disabled = true;
    again.textContent = "Wird geprüft …";
    try { await api("/kita/check", { method: "POST", body: {} }); } catch { /* Fehler steht dann beim Kind */ }
    await go(monday);
  } }, "↻ Neu prüfen");
  box.replaceChildren(nav, h("div", { class: "kita-week" }, cards), ...hints.filter(Boolean),
    h("p", { class: "quiet kita-foot" }, checked ? `Zuletzt geprüft: ${new Date(checked * 1000).toLocaleString("de-DE", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" })} Uhr ` : "", again));
}

/** Einstellungen: je Kind der Link zum Speiseplan. */
export async function kitaSettings() {
  const box = h("div", { class: "settings-box" });
  const draw = (children, savedId = null) => box.replaceChildren(
    h("h2", {}, "🧒 KiTa-Speiseplan"),
    h("p", { class: "quiet" }, "Link zur Speiseplan-PDF oder zur Webseite, auf der sie verlinkt ist. Die App schaut mehrmals am Tag nach, ob es einen neuen Plan gibt."),
    ...children.map((c) => {
      const url = h("input", { type: "url", value: c.url, placeholder: "https://…", "aria-label": `Speiseplan-Link für ${c.name}` });
      const msg = h("p", { class: c.error ? "error" : "quiet", hidden: !c.error && c.profile_id !== savedId },
        c.error || (c.url ? "Gespeichert, Speiseplan geladen." : "Gespeichert."));
      const button = h("button", { class: "btn" }, "Speichern");
      return h("form", { class: "kita-url", onsubmit: async (ev) => {
        ev.preventDefault();
        button.disabled = true;
        try {
          draw((await api(`/kita/children/${c.profile_id}`, { method: "PUT", body: { url: url.value.trim() } })).children, c.profile_id);
        } catch (err) { msg.textContent = err.message; msg.className = "error"; msg.hidden = false; button.disabled = false; }
      } }, h("strong", {}, c.name), h("div", { class: "add" }, url, button), msg);
    }));
  try { draw((await api("/kita?days=1")).children); } catch { box.hidden = true; }
  return box;
}
