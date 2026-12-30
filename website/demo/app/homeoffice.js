// Homeoffice: je Tag ein Häkchen pro Elternteil (Smartphone der Eltern und Küchen-Display).

import { h, api, load, face } from "./ui.js";

/** Homeoffice-Tage laden: Set aus "JJJJ-MM-TT|profilId" */
export async function loadHomeoffice(from, days) {
  try {
    const rows = await load(`/homeoffice?from=${from}&days=${days}`);
    return new Set(rows.map((r) => `${r.day}|${r.profile_id}`));
  } catch {
    return new Set();
  }
}

/**
 * Schalter „🏠 Name“ für einen Elternteil an einem Tag. compact: nur Gesicht + Haus (Küchen-Woche).
 * Speichert sofort; set wird mitgeführt, damit andere Anzeigen stimmen.
 */
/** Homeoffice gibt es nur Montag bis Freitag (day = "JJJJ-MM-TT"). */
export const isWorkday = (day) => { const wd = new Date(`${day}T12:00`).getDay(); return wd !== 0 && wd !== 6; };

export function homeofficeToggle(set, day, parent, { compact = false, onChange = null } = {}) {
  const key = `${day}|${parent.id}`;
  const label = () => `${parent.name} Homeoffice: ${set.has(key) ? "ja" : "nein"}`;
  const btn = h("button", {
    type: "button", class: `ho-toggle ${compact ? "compact" : ""} ${set.has(key) ? "on" : ""}`,
    "aria-pressed": String(set.has(key)), "aria-label": label(), title: `${parent.name} Homeoffice`,
    onclick: async (ev) => {
      ev.stopPropagation();
      const on = !set.has(key);
      btn.classList.toggle("on", on);
      btn.setAttribute("aria-pressed", String(on));
      try {
        await api("/homeoffice", { method: "PUT", body: { day, profile_id: parent.id, on } });
        if (on) set.add(key); else set.delete(key);
        onChange?.(on);
      } catch (err) {
        btn.classList.toggle("on", !on);
        btn.setAttribute("aria-pressed", String(!on));
        btn.title = err.message;
      }
      btn.setAttribute("aria-label", label());
    },
  },
    // Kompakt (Küchen-Woche): Gesicht + Haus. Sonst nur „🏠 Name“, das Wort „Homeoffice“ steht davor als Überschrift.
    compact ? face(parent, 18) : null,
    h("span", { class: "ho-house", "aria-hidden": "true" }, "🏠"),
    compact ? null : h("span", { class: "ho-name" }, parent.name));
  return btn;
}
