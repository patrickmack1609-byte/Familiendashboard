// Smartphone-Widget (Android-App „Familien-Widget“): App laden, dieses Smartphone koppeln, gekoppelte Widgets entfernen.

import { h, api, dateDe, confirmButton } from "./ui.js";

/** Adresse, die die Widget-App öffnet und mit der sie sich Server und Schlüssel merkt. */
const pairLink = (token) => `familienwidget://pair?server=${encodeURIComponent(location.origin)}&token=${token}`;

export async function widgetSettings() {
  const box = h("div", { class: "settings-box" });
  const android = /Android/i.test(navigator.userAgent);
  const paint = async (fresh = null) => {
    const widgets = await api("/widget/tokens");
    const msg = h("p", { class: "error", hidden: true });
    const pairBox = fresh
      ? h("div", { class: "widget-pair" },
          h("p", {}, "✅ Schlüssel erstellt. Jetzt antippen, dann öffnet sich die Widget-App und merkt ihn sich:"),
          h("a", { class: "btn", href: pairLink(fresh.token) }, "In die Widget-App übernehmen"),
          h("p", { class: "quiet" }, "Klappt das nicht: Kopieren und in der Widget-App unter „Code einfügen“ einsetzen."),
          h("button", { class: "btn secondary", onclick: async (ev) => {
            try { await navigator.clipboard.writeText(pairLink(fresh.token)); ev.target.textContent = "Kopiert ✓"; }
            catch { ev.target.textContent = "Kopieren ging nicht"; }
          } }, "Code kopieren"))
      : h("button", { class: "btn", onclick: async (ev) => {
          ev.target.disabled = true;
          try {
            const name = android ? `Android-Smartphone (${dateDe(new Date())})` : `Gerät (${dateDe(new Date())})`;
            await paint(await api("/widget/tokens", { method: "POST", body: { name } }));
          } catch (err) { msg.textContent = err.message; msg.hidden = false; ev.target.disabled = false; }
        } }, "Widget mit diesem Smartphone koppeln");
    box.replaceChildren(
      h("h2", {}, "📱 Smartphone-Widget"),
      h("p", {}, "Zeigt die nächsten 7 Tage aus dem Kalender auf dem Startbildschirm deines Android-Smartphones, ",
        "mit Geburtstagen, Arbeitsterminen und Homeoffice. Das Widget kann nur die Woche lesen, sonst nichts."),
      h("ol", { class: "widget-steps" },
        h("li", {}, h("a", { href: "/widget/familien-widget.apk", download: "familien-widget.apk" }, "Widget-App laden"),
          " und installieren (Android fragt einmal, ob der Browser Apps installieren darf)."),
        h("li", {}, "Hier auf „Widget mit diesem Smartphone koppeln“ tippen."),
        h("li", {}, "Startbildschirm lange drücken ▸ Widgets ▸ „Familien-Widget“ hinziehen.")),
      widgets.length
        ? h("div", { class: "list" }, widgets.map((w) => h("div", { class: "row" },
            h("div", { class: "main" }, h("strong", {}, w.name),
              h("div", { class: "meta" }, `gekoppelt am ${dateDe(new Date(w.created_at))}`,
                w.last_used_at ? ` · zuletzt ${dateDe(new Date(w.last_used_at))}` : " · noch nicht abgerufen")),
            confirmButton("Entfernen", "Wirklich?", async () => {
              await api(`/widget/tokens/${w.id}`, { method: "DELETE" });
              await paint();
            }))))
        : null,
      msg, pairBox);
  };
  await paint().catch(() => box.replaceChildren());
  return box;
}
