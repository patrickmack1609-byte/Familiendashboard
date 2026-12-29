// Küchen-Timer auf dem Wanddisplay: per Alexa gestellt („Alexa, sag Familienplaner: Timer 3 Minuten“).
// Läuft groß am unteren Rand (der Kalender rückt zusammen), am Ende Vollbild mit Ton bis zum Antippen.
// Hängt am <body> statt in der App, damit Neuzeichnen des Kalenders ihn nicht berührt.

import { h, api } from "./ui.js";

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
  document.body.append(bar, done);

  const dismiss = (list) => {
    for (const t of list) {
      dismissed.add(t.id);
      const send = (tries) => api(`/timers/${t.id}`, { method: "DELETE" }).catch(() => { if (tries && !stopped) setTimeout(() => send(tries - 1), 5000); });
      send(5);
    }
    timers = timers.filter((t) => !dismissed.has(t.id));
    paint();
  };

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
      bar.replaceChildren(...running.map((t) => h("div", { class: "timer-item", "data-id": t.id },
        h("span", { class: "timer-name" }, `⏱️ ${t.label || "Timer"}`),
        h("strong", { class: "timer-digits" }),
        h("button", { class: "timer-stop", "aria-label": `${t.label || "Timer"} beenden`, onclick: () => dismiss([t]) }, "Stopp"))));
      bar.hidden = !running.length;
      bar.classList.toggle("many", running.length > 2);
      document.body.classList.toggle("has-timer", running.length > 0);
    }
    running.forEach((t, i) => {
      const digits = bar.children[i].querySelector(".timer-digits");
      const text = countdown(Math.ceil((t.end - now) / 1000));
      if (digits.textContent !== text) digits.textContent = text;
    });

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
    done.remove();
    document.body.classList.remove("has-timer");
  };
}
