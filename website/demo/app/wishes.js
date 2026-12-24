// Wünsche der Kinder: per Bildkacheln wünschen (ohne Lesen), Eltern sagen Ja oder Nein.
// Dazu die Push-Mitteilungen fürs Eltern-Handy.

import { h, api, face, speak, dateField, timeField, dishPic } from "./ui.js";
import { MEAL_CHOICES, SLOTS } from "./meals.js";

const SHOP = [
  ["🍓", "Erdbeeren"], ["🍌", "Bananen"], ["🍎", "Äpfel"], ["🍇", "Trauben"], ["🥒", "Gurke"], ["🥕", "Karotten"],
  ["🍦", "Eis"], ["🍫", "Schokolade"], ["🍪", "Kekse"], ["🥨", "Brezel"], ["🧀", "Käse"], ["🥛", "Milch"],
  ["🧃", "Saft"], ["🍝", "Nudeln"], ["🍕", "Pizza"], ["🥞", "Pfannkuchen"], ["🧁", "Muffins"], ["🍿", "Popcorn"],
];
const DO = [
  ["🛝", "Spielplatz"], ["🏊", "Schwimmbad"], ["👵", "Oma besuchen"], ["🦁", "Zoo"], ["🍨", "Eis essen gehen"], ["🚲", "Fahrrad fahren"],
  ["🎨", "Basteln"], ["📚", "Bücherei"], ["👫", "Freunde treffen"], ["🎬", "Kino"], ["🌲", "In den Wald"], ["🐴", "Ponyreiten"],
  ["🍰", "Kuchen backen"], ["🛁", "Schaumbad"],
];
const KIND = { shopping: "Einkauf", event: "Unternehmung", meal: "Essen" };
const WHEN = [["heute", "☀️", "Heute"], ["morgen", "🌅", "Morgen"], ["wochenende", "🎈", "Am Wochenende"], ["bald", "🌙", "Irgendwann"]];
const WHEN_TEXT = { heute: "heute", morgen: "morgen", wochenende: "am Wochenende", bald: "irgendwann" };

const STATUS = {
  open: { icon: "⏳", say: "Wartet noch auf eine Antwort" },
  accepted: { icon: "💚", say: "Ja!" },
  declined: { icon: "🤗", say: "Diesmal leider nicht" },
};

// ---------- Kinder ----------

/** Beliebte Einkäufe für die Wunsch-Auswahl ([Bild, Name]), ohne Bons leer. */
async function kidFavorites() {
  try {
    return await api("/purchases/kid-favorites");
  } catch {
    return [];
  }
}

/** Was wir gern kochen (Cookidoo), mit Foto: [Bild, kurzer Name, Titel des Rezepts]; ohne Rezepte leer. */
async function kidDishes() {
  try {
    return await api("/recipes/kid-favorites");
  } catch {
    return [];
  }
}

/** Leiste in der Kinder-Ansicht: großer Wunsch-Knopf, Lernspiele und die eigenen Wünsche mit Stand als Bild. */
export async function kidWishBar(onWish, onGames) {
  const wishes = await api("/wishes");
  const tile = (w) => {
    const st = STATUS[w.status];
    const sentence = `${w.title}: ${st.say}`;
    const b = h("button", { class: `wish-mini ${w.status}`, "aria-label": sentence, onclick: () => speak(sentence, b) },
      dishPic(w.image, "wish-pic"), h("span", { class: "wish-state", "aria-hidden": "true" }, st.icon));
    return b;
  };
  return h("div", { class: "wish-bar" },
    h("button", { class: "wish-big", "aria-label": "Ich wünsche mir etwas", onclick: onWish }, h("span", { "aria-hidden": "true" }, "⭐")),
    h("button", { class: "wish-big spiel-start", "aria-label": "Spielen und lernen", onclick: onGames }, h("span", { "aria-hidden": "true" }, "🎮")),
    h("div", { class: "wish-minis" }, wishes.slice(0, 8).map(tile)));
}

/**
 * Wunsch-Ablauf ganz ohne Text: Art wählen, Bild wählen, (bei Unternehmungen und Essen) wann, absenden.
 * send(body) schickt den Wunsch; onDone() nach dem Dank-Bildschirm, onCancel() bei Zurück.
 */
export function wishFlow(root, { send, onDone, onCancel, who = null }) {
  const big = (icon, label, onclick, cls = "") => {
    const b = h("button", { class: `wish-tile ${cls}`, "aria-label": label, onclick: () => { speak(label, b); onclick(b); } },
      dishPic(icon, "wish-pic"), h("span", { class: "wish-label" }, label));
    return b;
  };
  const screen = (...children) => root.replaceChildren(h("div", { class: "wish-flow" },
    h("div", { class: "wish-top" },
      h("button", { class: "wish-back", "aria-label": "Zurück", onclick: onCancel }, "⬅️"),
      who ? face(who, 64) : null),
    ...children));

  const done = async (body) => {
    try {
      await send(body);
    } catch (err) {
      if (err.code === "too_many_wishes") {
        speak("Warte erst, was Mama und Papa zu deinen anderen Wünschen sagen.");
        return screen(h("div", { class: "wish-thanks" }, "⏳"));
      }
      throw err;
    }
    speak("Super! Dein Wunsch ist unterwegs.");
    screen(h("div", { class: "wish-thanks", role: "img", "aria-label": "Wunsch ist unterwegs" }, "⭐", h("span", {}, "📨")));
    setTimeout(onDone, 2500);
  };

  const pickWhen = (kind, title, image) => screen(
    h("div", { class: "wish-grid when" }, WHEN.map(([key, icon, label]) =>
      big(icon, label, () => done({ kind, title, image, when: key })))));

  const pickItem = async (kind) => {
    // Einkauf: was wir oft kaufen (aus den Kassenbons); Essen: was wir gern kochen (mit Foto). Mit Stern vorne, dann die üblichen Bilder.
    const favs = kind === "shopping" ? await kidFavorites() : kind === "meal" ? await kidDishes() : [];
    const names = new Set(favs.map(([, label]) => label.toLowerCase()));
    const choices = [...favs.map(([icon, label, title]) => [icon, label, "fav", title ?? label]),
      ...({ shopping: SHOP, event: DO, meal: MEAL_CHOICES })[kind].filter(([, label]) => !names.has(label.toLowerCase()))];
    screen(h("div", { class: `wish-grid ${kind}` }, choices.map(([icon, label, cls = "", title = label]) =>
      big(icon, label, () => (kind === "shopping" ? done({ kind, title, image: icon }) : pickWhen(kind, title, icon)), cls))));
  };

  screen(h("div", { class: "wish-grid kinds" },
    big("🛒", "Etwas zum Einkaufen", () => pickItem("shopping"), "kind"),
    big("🎈", "Etwas unternehmen", () => pickItem("event"), "kind"),
    big("🍽️", "Etwas zum Essen", () => pickItem("meal"), "kind")));
}

// ---------- Eltern und Küche ----------

/** Zahl der offenen Wünsche (für Zähler an Tab und Knopf). */
export async function openWishCount() {
  try {
    return (await api("/wishes?status=open")).length;
  } catch {
    return 0;
  }
}

/**
 * Liste der Wünsche für Eltern. canDecide: Ja/Nein-Knöpfe zeigen (Eltern-App oder Küche nach PIN).
 * profiles: für Gesichter. onChange: nach einer Entscheidung.
 */
export async function wishesView(root, { canDecide = true, profiles = [], onChange } = {}) {
  const wishes = await api("/wishes");
  const byId = Object.fromEntries(profiles.map((p) => [p.id, p]));
  const open = wishes.filter((w) => w.status === "open");
  const decided = wishes.filter((w) => w.status !== "open");
  const refresh = async () => { onChange?.(); root.replaceChildren(); await wishesView(root, { canDecide, profiles, onChange }); };

  const card = (w) => {
    const kid = byId[w.profile_id];
    const date = w.kind !== "shopping" ? dateField(w.suggested_date || "") : null;
    const time = w.kind === "event" ? timeField("Uhrzeit") : null;
    const slot = w.kind === "meal" ? h("select", { "aria-label": "Mahlzeit" }, SLOTS.map(([key, icon, label]) => h("option", { value: key, selected: key === "abend" }, `${icon} ${label}`))) : null;
    const msg = h("p", { class: "error", hidden: true });
    const decide = async (status) => {
      const body = { status };
      if (status === "accepted" && date) {
        if (!date.iso()) { msg.textContent = "Bitte ein Datum wählen."; msg.hidden = false; return; }
        body.date = date.iso();
        if (time?.value()) body.time = time.value();
        if (slot) body.slot = slot.value;
      }
      try {
        await api(`/wishes/${w.id}`, { method: "PATCH", body });
        await refresh();
      } catch (err) {
        msg.textContent = err.message; msg.hidden = false;
      }
    };
    const when = w.when ? ` · ${WHEN_TEXT[w.when]}` : "";
    return h("div", { class: `row wish-row ${w.status}` },
      kid ? face(kid, 48) : null,
      dishPic(w.image, "wish-pic"),
      h("div", { class: "main" },
        h("strong", {}, w.title),
        h("div", { class: "meta" }, `${KIND[w.kind] ?? w.kind}${when} · von ${w.profile_name}`),
        w.status !== "open"
          ? h("div", { class: "meta" }, `${STATUS[w.status].icon} ${w.status === "accepted" ? "Ja" : "Nein"}, ${w.decided_by}`)
          : null,
        w.status === "open" && canDecide && date
          ? h("div", { class: "add wish-date" }, date, time ?? slot, h("span", { class: "quiet" }, slot ? "kommt in den Essensplan" : "ohne Uhrzeit = ganztägig"))
          : null,
        msg),
      w.status === "open" && canDecide
        ? h("div", { class: "wish-actions" },
            h("button", { class: "btn", onclick: () => decide("accepted") }, ({ shopping: "✓ Auf die Liste", meal: "✓ In den Essensplan" })[w.kind] ?? "✓ Ja, eintragen"),
            h("button", { class: "btn secondary", onclick: () => decide("declined") }, "Nein"))
        : null);
  };

  root.append(...[
    open.length ? null : h("p", { class: "quiet" }, "Gerade keine offenen Wünsche."),
    h("div", { class: "list" }, open.map(card)),
    !canDecide && open.length ? h("p", { class: "quiet" }, "Ja oder Nein sagen Eltern mit ihrer PIN (Knopf „Ausgaben“) oder in der App.") : null,
    decided.length ? h("h2", {}, "Schon beantwortet") : null,
    h("div", { class: "list" }, decided.map(card)),
  ].filter(Boolean));
}

// ---------- Push-Mitteilungen ----------

const b64ToBytes = (s) => {
  const raw = atob(s.replace(/-/g, "+").replace(/_/g, "/") + "===".slice((s.length + 3) % 4));
  return Uint8Array.from(raw, (c) => c.charCodeAt(0));
};

/** Bereich "Mitteilungen auf diesem Handy" für die Eltern-App. */
export async function pushControls() {
  const box = h("div", { class: "push-box" });
  const supported = "serviceWorker" in navigator && "PushManager" in window && "Notification" in window;
  if (!supported) {
    const ios = /iPhone|iPad/.test(navigator.userAgent);
    box.append(h("p", { class: "quiet" }, ios
      ? "🔔 Mitteilungen auf dem iPhone: die App erst über Teilen → „Zum Home-Bildschirm“ hinzufügen und von dort öffnen."
      : "🔔 Dieser Browser kann keine Mitteilungen empfangen."));
    return box;
  }
  const reg = await navigator.serviceWorker.getRegistration().catch(() => null);
  if (!reg) {
    box.append(h("p", { class: "quiet" }, "🔔 In der echten App kommen hier Mitteilungen aufs Smartphone, etwa bei neuen Wünschen der Kinder oder neuen Terminen."));
    return box;
  }
  let sub = await reg.pushManager.getSubscription();
  let on = false;
  if (sub) {
    try { on = (await api("/push/status", { method: "POST", body: { endpoint: sub.endpoint } })).subscribed; } catch { on = false; }
  }
  const status = h("span", { class: "quiet" });
  const toggle = h("button", { type: "button", class: "theme-switch", role: "switch", "aria-label": "Mitteilungen auf diesem Handy" },
    h("span", {}, "🔔 Mitteilungen auf diesem Handy"), h("span", { class: "track" }, h("span", { class: "knob", "aria-hidden": "true" })));
  const test = h("button", { type: "button", class: "btn secondary" }, "Testmitteilung");
  const paint = () => {
    toggle.setAttribute("aria-checked", String(on));
    test.hidden = !on;
    status.textContent = Notification.permission === "denied" ? "Mitteilungen sind in den Browser-Einstellungen blockiert." : "";
  };
  toggle.addEventListener("click", async () => {
    try {
      if (on) {
        if (sub) {
          await api("/push/unsubscribe", { method: "POST", body: { endpoint: sub.endpoint } });
          await sub.unsubscribe();
        }
        sub = null; on = false;
      } else {
        if ((await Notification.requestPermission()) !== "granted") { paint(); return; }
        const { public_key } = await api("/push/key");
        sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(public_key) });
        await api("/push/subscribe", { method: "POST", body: sub.toJSON() });
        on = true;
      }
    } catch (err) {
      status.textContent = `Hat nicht geklappt: ${err.message}`;
      return;
    }
    paint();
  });
  test.addEventListener("click", async () => {
    const { sent } = await api("/push/test", { method: "POST" });
    status.textContent = sent ? "Testmitteilung ist unterwegs." : "Keine Mitteilung zugestellt.";
  });
  paint();
  box.append(h("div", { class: "actions left" }, toggle, test), status);
  return box;
}
