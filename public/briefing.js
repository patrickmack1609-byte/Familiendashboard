// Morgen-Briefing (nur Eltern): Einstellung je Elternteil und große Anzeige nach Antippen der Mitteilung.

import { h, api, dayOf, timeField } from "./ui.js";

/** Große Anzeige (#briefing): zuerst, was mitzunehmen ist, darunter die Termine von heute. */
export async function showBriefing() {
  history.replaceState(null, "", location.pathname + "#kalender");
  document.querySelector(".reminder-big")?.remove();
  let b;
  try { b = await api("/briefing"); } catch { return; }
  const bring = b.events.filter((e) => e.bring);
  const box = h("div", { class: "reminder-big", role: "dialog", "aria-label": "Morgen-Briefing" },
    h("div", { class: "reminder-card briefing-card" },
      h("div", { class: "reminder-bag", "aria-hidden": "true" }, "☀️"),
      h("h2", { class: "reminder-title" }, `Guten Morgen, ${b.name}!`),
      h("p", { class: "reminder-when" }, dayOf(`${b.date}T12:00`)),
      bring.length
        ? h("div", { class: "briefing-bring" },
            h("p", { class: "reminder-label" }, "🎒 Mitnehmen"),
            bring.map((e) => h("p", {}, h("strong", {}, e.bring), h("span", { class: "quiet" }, e.title))))
        : null,
      b.events.length
        ? h("ul", { class: "briefing-events" }, b.events.map((e) => h("li", {},
            h("span", { class: "briefing-time" }, e.time),
            h("div", {}, h("strong", {}, e.title),
              [e.who.join(", "), e.location && `📍 ${e.location}`, e.pickup && `🚗 ${e.pickup}`, e.note !== e.bring && e.note]
                .filter(Boolean).map((t) => h("div", { class: "quiet" }, t))))))
        : h("div", { class: "briefing-free" }, b.free_day.split("\n").map((t) => h("p", {}, t))),
      h("button", { class: "btn reminder-done", onclick: () => box.remove() }, "✓ Alles klar")));
  document.body.append(box);
}

export async function briefingSettings() {
  let s = await api("/briefing/settings");
  const time = timeField("Uhrzeit des Briefings", s.time);
  const msg = h("p", { class: "quiet", role: "status" });
  const toggle = h("button", { type: "button", class: "theme-switch", role: "switch", "aria-label": "Morgen-Briefing",
    onclick: () => save(!s.enabled) },
    h("span", {}, "Jeden Morgen schicken"), h("span", { class: "track" }, h("span", { class: "knob", "aria-hidden": "true" })));
  const paint = () => {
    toggle.setAttribute("aria-checked", String(s.enabled));
    msg.textContent = !s.enabled ? ""
      : s.phones ? `Kommt jeden Tag um ${s.time} Uhr.`
      : "Auf deinem Handy sind die Mitteilungen noch aus. Bitte oben bei „🔔 Mitteilungen“ einschalten.";
  };
  const save = async (enabled) => {
    try {
      s = await api("/briefing/settings", { method: "PUT", body: { enabled, time: time.value() || s.time } });
      paint();
    } catch (err) { msg.textContent = `Hat nicht geklappt: ${err.message}`; }
  };
  time.addEventListener("change", () => { if (time.value()) save(s.enabled); });
  const now = h("button", { type: "button", class: "btn secondary", onclick: async () => {
    now.disabled = true;
    try {
      const { sent } = await api("/briefing/send", { method: "POST", body: {} });
      msg.textContent = sent ? "Das Briefing ist unterwegs." : "Nicht zugestellt. Sind oben bei „🔔 Mitteilungen“ die Mitteilungen an?";
    } catch (err) { msg.textContent = `Hat nicht geklappt: ${err.message}`; }
    now.disabled = false;
  } }, "Jetzt schicken");
  paint();
  return h("div", { class: "settings-box briefing-settings" }, h("h2", {}, "☀️ Morgen-Briefing"),
    h("p", { class: "quiet" }, "Die Termine von heute und was mitzunehmen ist, als Mitteilung auf dein Handy. Gilt nur für dich, der andere Elternteil stellt es selbst ein."),
    h("div", { class: "setting-row" }, toggle, time, now), msg);
}
