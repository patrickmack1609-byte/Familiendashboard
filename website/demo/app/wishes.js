// Wünsche der Kinder: per Bildkacheln wünschen (ohne Lesen), Eltern sagen Ja oder Nein.
// Dazu die Push-Mitteilungen fürs Eltern-Smartphone.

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
const KIND = { shopping: "Einkauf", event: "Unternehmung", meal: "Essen", dream: "Herzenswunsch" };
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

/** Leiste in der Kinder-Ansicht: Mikrofon (Copilot, wenn eingeschaltet), großer Wunsch-Knopf, Lernspiele und die eigenen Wünsche mit Stand als Bild. */
export async function kidWishBar(onWish, onGames, onTalk = null) {
  const wishes = await api("/wishes");
  const tile = (w) => {
    const st = STATUS[w.status];
    const sentence = `${w.title}: ${st.say}`;
    const b = h("button", { class: `wish-mini ${w.status}`, "aria-label": sentence, onclick: () => speak(sentence, b) },
      dishPic(w.image, "wish-pic"), h("span", { class: "wish-state", "aria-hidden": "true" }, st.icon));
    return b;
  };
  return h("div", { class: "wish-bar" },
    onTalk ? h("button", { class: "wish-big talk", "aria-label": "Sprechen und fragen", onclick: onTalk }, h("span", { "aria-hidden": "true" }, "🎤")) : null,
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
 * Liste der Wünsche mit Ja/Nein-Knöpfen, in der Eltern-App und am Küchen-Display.
 * onPin(retry): Der Server verlangt fürs Antworten die Eltern-PIN (einstellbar); danach retry() aufrufen.
 * profiles: für Gesichter. onChange: nach einer Entscheidung.
 */
export async function wishesView(root, { profiles = [], onChange, onPin } = {}) {
  const wishes = await api("/wishes");
  const byId = Object.fromEntries(profiles.map((p) => [p.id, p]));
  const open = wishes.filter((w) => w.status === "open");
  const decided = wishes.filter((w) => w.status !== "open");
  const refresh = async () => { onChange?.(); root.replaceChildren(); await wishesView(root, { profiles, onChange, onPin }); };

  const card = (w) => {
    const kid = byId[w.profile_id];
    const date = w.kind === "event" || w.kind === "meal" ? dateField(w.suggested_date || "") : null;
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
        if (err.code === "pin_required" || err.code === "profile_required") {
          if (onPin) return onPin(() => decide(status));
        }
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
          : null),
      w.status === "open" && date
        ? h("div", { class: "add wish-date" }, date, time ?? slot, h("span", { class: "quiet" }, slot ? "kommt in den Essensplan" : "ohne Uhrzeit = ganztägig"))
        : null,
      msg,
      w.status === "open"
        ? h("div", { class: "wish-actions" },
            h("button", { class: "btn", onclick: () => decide("accepted") }, ({ shopping: "✓ Auf die Liste", meal: "✓ In den Essensplan", dream: "✓ Ja" })[w.kind] ?? "✓ Ja, eintragen"),
            h("button", { class: "btn secondary", onclick: () => decide("declined") }, "Nein"))
        : null);
  };

  root.append(...[
    open.length ? null : h("p", { class: "quiet" }, "Gerade keine offenen Wünsche."),
    h("div", { class: "list" }, open.map(card)),
    decided.length ? h("h2", {}, "Schon beantwortet") : null,
    h("div", { class: "list" }, decided.map(card)),
  ].filter(Boolean));
}

/** Einstellung für alle Geräte: Fragt das Küchen-Display vor Ja oder Nein nach der Eltern-PIN? */
export async function wishSettings() {
  let { kitchen_pin: on } = await api("/wishes/settings");
  const msg = h("p", { class: "error", hidden: true });
  const toggle = h("button", { type: "button", class: "theme-switch", role: "switch", "aria-checked": String(on), "aria-label": "PIN am Küchen-Display für Wünsche",
    onclick: async () => {
      msg.hidden = true;
      try {
        on = (await api("/wishes/settings", { method: "PATCH", body: { kitchen_pin: !on } })).kitchen_pin;
        toggle.setAttribute("aria-checked", String(on));
      } catch (err) { msg.textContent = `Hat nicht geklappt: ${err.message}`; msg.hidden = false; }
    } },
    h("span", {}, "🔒 PIN am Küchen-Display"), h("span", { class: "track" }, h("span", { class: "knob", "aria-hidden": "true" })));
  return h("div", { class: "settings-box" }, h("h2", {}, "⭐ Wünsche der Kinder"),
    h("div", { class: "setting-row" }, toggle, h("span", { class: "quiet" },
      "Eingeschaltet fragt das Küchen-Display nach der Eltern-PIN, bevor jemand einen Wunsch annimmt oder ablehnt.")), msg);
}

// ---------- Push-Mitteilungen ----------

const b64ToBytes = (s) => {
  const raw = atob(s.replace(/-/g, "+").replace(/_/g, "/") + "===".slice((s.length + 3) % 4));
  return Uint8Array.from(raw, (c) => c.charCodeAt(0));
};

const OFF = "fd-push-aus";   // auf diesem Gerät bewusst ausgeschaltet oder Hinweis weggetippt

/** Service Worker für Mitteilungen; null, wenn dieser Browser keine empfangen kann. */
async function pushWorker() {
  if (!("serviceWorker" in navigator && "PushManager" in window && "Notification" in window)) return null;
  return await navigator.serviceWorker.getRegistration().catch(() => null) ?? null;
}

const isRegistered = async (sub) => (await api("/push/status", { method: "POST", body: { endpoint: sub.endpoint } })).subscribed;

/** Gehört das Abo noch zum Schlüssel des Servers? Sonst lehnt der Push-Dienst jede Mitteilung ab. */
function sameKey(sub, key) {
  const used = sub.options?.applicationServerKey;
  if (!used) return true;   // Browser verrät es nicht
  const a = new Uint8Array(used), b = b64ToBytes(key);
  return a.length === b.length && a.every((v, i) => v === b[i]);
}

/** Dieses Gerät für Mitteilungen anmelden (Erlaubnis muss schon erteilt sein). */
async function subscribePush(reg) {
  const { public_key } = await api("/push/key");
  let sub = await reg.pushManager.getSubscription();
  if (sub && !sameKey(sub, public_key)) { await sub.unsubscribe(); sub = null; }
  sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(public_key) });
  await api("/push/subscribe", { method: "POST", body: sub.toJSON() });
  localStorage.removeItem(OFF);
  return sub;
}

/**
 * Beim Öffnen der Eltern-App: Android verwirft die Anmeldung für Mitteilungen z. B., wenn die App neu installiert wird.
 * Ist die Erlaubnis noch da, still erneuern; sonst einen Hinweis zum Einschalten zurückgeben (null = alles in Ordnung).
 */
export async function pushOffer() {
  if (localStorage.getItem(OFF)) return null;
  const reg = await pushWorker();
  if (!reg) return null;
  if (Notification.permission === "granted") {
    const sub = await reg.pushManager.getSubscription();
    const { public_key } = await api("/push/key");
    if (!sub || !sameKey(sub, public_key) || !(await isRegistered(sub))) await subscribePush(reg);
    return null;
  }
  const msg = h("p", { class: "error", hidden: true });
  const say = (text) => { msg.textContent = text; msg.hidden = false; };
  const blocked = "Mitteilungen sind für diese App blockiert. Bitte in den Android- bzw. Browser-Einstellungen der App erlauben.";
  const box = h("div", { class: "passkey-offer push-offer" },
    h("span", { class: "big-icon", "aria-hidden": "true" }, "🔕"),
    h("div", { class: "main" },
      h("strong", {}, "Mitteilungen sind auf diesem Smartphone aus"),
      h("p", { class: "quiet" }, "Wünsche der Kinder, neue Termine und Erinnerungen kommen hier nicht an."),
      msg,
      h("div", { class: "actions left" },
        h("button", { class: "btn", onclick: async () => {
          try {
            if ((await Notification.requestPermission()) !== "granted") return say(blocked);
            await subscribePush(reg);
            box.replaceChildren(h("p", {}, "✅ Mitteilungen sind an."));
          } catch (err) { say(`Hat nicht geklappt: ${err.message}`); }
        } }, "Einschalten"),
        h("button", { class: "btn secondary", onclick: () => { localStorage.setItem(OFF, "1"); box.remove(); } }, "Auf diesem Gerät nicht"))));
  if (Notification.permission === "denied") say(blocked);
  return box;
}

/** Bereich "Mitteilungen auf diesem Smartphone" für die Eltern-App. */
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
    try { on = await isRegistered(sub); } catch { on = false; }
  }
  const status = h("span", { class: "quiet" });
  const toggle = h("button", { type: "button", class: "theme-switch", role: "switch", "aria-label": "Mitteilungen auf diesem Smartphone" },
    h("span", {}, "🔔 Mitteilungen auf diesem Smartphone"), h("span", { class: "track" }, h("span", { class: "knob", "aria-hidden": "true" })));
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
        localStorage.setItem(OFF, "1");
      } else {
        if ((await Notification.requestPermission()) !== "granted") { paint(); return; }
        sub = await subscribePush(reg);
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
