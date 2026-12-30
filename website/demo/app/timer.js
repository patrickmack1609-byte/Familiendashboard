// Küchen-Timer auf dem Wanddisplay: per Alexa gestellt („Alexa, sag Familienplaner: Timer 3 Minuten“).
// Läuft groß am unteren Rand (der Kalender rückt zusammen), am Ende Vollbild mit Ton bis zum Antippen.
// Für die Kinder läuft eine Torte mit ab; Antippen zeigt sie groß im ganzen Bild.
// Hängt am <body> statt in der App, damit Neuzeichnen des Kalenders ihn nicht berührt.

import { h, svg, api } from "./ui.js";

const POLL_MS = 5000;            // so schnell erscheint ein neuer Timer; die Restzeit stimmt trotzdem sekundengenau
const POLL_OFF_MS = 60_000;      // Alexa nicht eingerichtet: nur gelegentlich nachsehen
const BEEP_MS = 120_000;         // so lange piept es höchstens, die Anzeige bleibt länger stehen
const SHOW_DONE_MS = 600_000;    // „fertig“ verschwindet nach 10 Minuten von selbst

/** 161 → „2:41“, 3725 → „1:02:05“ */
export function countdown(seconds) {
  const s = Math.max(0, seconds);
  const two = (n) => String(n).padStart(2, "0");
  const hours = Math.floor(s / 3600), min = Math.floor(s / 60) % 60;
  return hours ? `${hours}:${two(min)}:${two(s % 60)}` : `${min}:${two(s % 60)}`;
}

/**
 * Antwort des Servers mit dem Bekannten zusammenführen. Das Ende steht in der Zeit dieses Geräts (at = now + Rest);
 * es bleibt stehen, solange es höchstens 2 s abweicht, sonst würde die Anzeige bei jeder Abfrage hüpfen.
 */
export function merge(known, timers, now, dismissed = new Set()) {
  return timers.filter((t) => !dismissed.has(t.id)).map((t) => {
    const end = now + t.remaining * 1000;
    const old = known.find((k) => k.id === t.id);
    return { id: t.id, label: t.label, seconds: t.seconds, end: old && Math.abs(old.end - end) <= 2000 ? old.end : end };
  });
}

/** Übriger Anteil der Torte (1 = voll, 0 = leer) und ihre Farbe: erst grün, im letzten Drittel orange, im letzten Zehntel rot. */
export function pieShare(left, seconds) {
  const share = Math.round(Math.min(1, Math.max(0, left / seconds)) * 1000) / 1000;
  return { share, tone: share > 1 / 3 ? "calm" : share > 0.1 ? "soon" : "last" };
}

/** Tortenstück als SVG-Pfad (Mitte 50/50). Die Torte leert sich ab 12 Uhr im Uhrzeigersinn, wie ein Zeiger läuft. */
export function slicePath(share) {
  if (share <= 0) return "";
  if (share >= 1) return "M50 4A46 46 0 1 1 50 96A46 46 0 1 1 50 4Z";
  const angle = (1 - share) * 2 * Math.PI;
  const x = (50 + 46 * Math.sin(angle)).toFixed(2), y = (50 - 46 * Math.cos(angle)).toFixed(2);
  return `M50 50L${x} ${y}A46 46 0 ${share > 0.5 ? 1 : 0} 1 50 4Z`;
}

/** Name, Torte und Ziffern eines Timers; show() ändert höchstens einmal pro Sekunde etwas (der Pi 3 ist langsam). */
function face() {
  const digits = h("strong", { class: "timer-digits" });
  const slice = svg("path", { class: "timer-slice" });
  const el = svg("svg", { class: "timer-pie", viewBox: "0 0 100 100", "aria-hidden": "true" },
    svg("circle", { class: "timer-plate", cx: 50, cy: 50, r: 50 }), slice);
  let text = "", drawn = -1;
  return {
    pie: el, digits,
    show(t, now) {
      const left = Math.ceil((t.end - now) / 1000);
      const next = countdown(left);
      if (next === text) return;
      digits.textContent = text = next;
      digits.classList.toggle("long", text.length > 5);
      const { share, tone } = pieShare(left, t.seconds);
      if (share === drawn) return;
      drawn = share;
      slice.setAttribute("d", slicePath(share));
      el.dataset.tone = tone;
    },
  };
}

let audio = null;
/** Drei kurze Töne. Ohne Lautsprecher oder ohne Erlaubnis des Browsers bleibt es bei der Anzeige. */
function beep() {
  try {
    audio ??= new AudioContext();
    if (audio.state === "suspended") audio.resume().catch(() => {});
    if (audio.state !== "running") return;   // sonst kämen gestaute Töne später alle auf einmal
    for (const i of [0, 1, 2]) {
      const at = audio.currentTime + 0.05 + i * 0.22;
      const tone = audio.createOscillator(), gain = audio.createGain();
      tone.type = "square";
      tone.frequency.value = 988;
      gain.gain.setValueAtTime(0, at);
      gain.gain.linearRampToValueAtTime(0.35, at + 0.01);
      gain.gain.setValueAtTime(0.35, at + 0.13);
      gain.gain.linearRampToValueAtTime(0, at + 0.16);
      tone.connect(gain).connect(audio.destination);
      tone.start(at);
      tone.stop(at + 0.17);
    }
  } catch { /* kein Ton möglich */ }
}

/** Startet Abfrage und Anzeige; gibt eine Funktion zum Beenden zurück. */
export function startKitchenTimer() {
  let timers = [];
  let stopped = false;
  let pollId = 0, tickId = 0, lastBeep = 0;
  const dismissed = new Set();   // hier beendet, der Server weiß es vielleicht noch nicht
  const bar = h("div", { class: "timer-bar", role: "timer", "aria-label": "Küchen-Timer", hidden: true });
  const done = h("div", { class: "timer-done", role: "alertdialog", "aria-label": "Timer fertig", hidden: true });
  const big = h("div", { class: "timer-big", role: "dialog", "aria-label": "Küchen-Timer groß", hidden: true });
  document.body.append(bar, big, done);

  const dismiss = (list) => {
    for (const t of list) {
      dismissed.add(t.id);
      const send = (tries) => api(`/timers/${t.id}`, { method: "DELETE" }).catch(() => { if (tries && !stopped) setTimeout(() => send(tries - 1), 5000); });
      send(5);
    }
    timers = timers.filter((t) => !dismissed.has(t.id));
    paint();
  };

  let faces = [];                      // Anzeigen in der Leiste, gleiche Reihenfolge wie die laufenden Timer
  let bigId = null, bigFace = null;    // groß gezeigter Timer
  const title = (t) => t.label || "Timer";

  function showBig(t) {
    bigId = t?.id ?? null;
    bigFace = t ? face() : null;
    big.hidden = !t;
    big.replaceChildren(...(t ? [
      bigFace.pie,
      h("div", { class: "timer-side" },
        h("span", { class: "timer-name" }, title(t)),
        bigFace.digits,
        h("button", { class: "timer-stop", onclick: () => dismiss([t]) }, "Stopp"),
        h("button", { class: "timer-back", onclick: () => showBig(null) }, "Zum Kalender")),
    ] : []));
    bigFace?.show(t, Date.now());
  }

  let barKey = "", doneKey = "";
  function paint() {
    const now = Date.now();
    timers = timers.filter((t) => now - t.end < SHOW_DONE_MS);
    const running = timers.filter((t) => t.end > now).sort((a, b) => a.end - b.end);
    const over = timers.filter((t) => t.end <= now);

    // Nur bei anderer Zusammensetzung neu bauen, sonst nur die Ziffern tauschen (der Pi 3 ist langsam)
    const key = running.map((t) => t.id).join();
    if (key !== barKey) {
      barKey = key;
      faces = running.map(() => face());
      bar.replaceChildren(...running.map((t, i) => h("div", { class: "timer-item", "data-id": t.id },
        h("button", { class: "timer-open", "aria-label": `${t.label || "Timer"} groß zeigen`, onclick: () => showBig(t) },
          faces[i].pie, h("span", { class: "timer-name" }, title(t)), faces[i].digits),
        h("button", { class: "timer-stop", "aria-label": `${t.label || "Timer"} beenden`, onclick: () => dismiss([t]) }, running.length > 3 ? "✕" : "Stopp"))));
      bar.hidden = !running.length;
      bar.dataset.size = ["", "one", "two", "three"][running.length] ?? "more";
      document.body.classList.toggle("has-timer", running.length > 0);
    }
    running.forEach((t, i) => faces[i].show(t, now));
    const shown = bigId === null ? null : running.find((t) => t.id === bigId);
    if (shown) bigFace.show(shown, now);
    else if (bigId !== null) showBig(null);   // abgelaufen oder beendet

    const overKey = over.map((t) => t.id).join();
    if (overKey !== doneKey) {
      doneKey = overKey;
      const names = over.map((t) => t.label).filter(Boolean);
      done.replaceChildren(
        h("span", { class: "timer-bell", "aria-hidden": "true" }, "⏰"),
        h("strong", {}, names.length ? `${names.join(" und ")}: fertig!` : "Timer ist fertig!"),
        h("button", { class: "btn big", onclick: () => dismiss(over) }, "OK"));
      done.hidden = !over.length;
      lastBeep = 0;
    }
    if (over.some((t) => now - t.end < BEEP_MS) && now - lastBeep > 1400) { lastBeep = now; beep(); }

    if (timers.length && !tickId) tickId = setInterval(paint, 250);
    if (!timers.length && tickId) { clearInterval(tickId); tickId = 0; }
  }

  async function poll() {
    let wait = POLL_MS;
    try {
      const data = await api("/timers");
      if (stopped) return;
      timers = merge(timers, data.timers, Date.now(), dismissed);
      if (!data.enabled && !timers.length) wait = POLL_OFF_MS;
      paint();
    } catch { /* WLAN weg: laufende Timer zählen hier weiter */ }
    if (!stopped) pollId = setTimeout(poll, wait);
  }
  poll();

  return () => {
    stopped = true;
    clearTimeout(pollId);
    clearInterval(tickId);
    bar.remove();
    big.remove();
    done.remove();
    document.body.classList.remove("has-timer");
  };
}
