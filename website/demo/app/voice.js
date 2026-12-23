// Vorlesestimme: Auswahl, Tempo und Tonhöhe je Gerät (localStorage), wie das Design.
// Die Stimmen kommen vom Gerät. Auf Android liefert Chrome meist nur Sprachen/Regionen
// (z. B. "Deutsch (Deutschland)", "Deutsch (Österreich)"); welche Stimme dahinter spricht,
// legt man in den Android-Einstellungen der Sprachausgabe fest.
import { h } from "./ui.js";

const KEY = "fd-voice";
const DEFAULTS = { voice: "", rate: 0.9, pitch: 1 };
const SAMPLE = "Hallo! Heute gibt es Nudeln, und am Nachmittag gehen wir auf den Spielplatz.";

export function voicePrefs() {
  try {
    const p = JSON.parse(localStorage.getItem(KEY) || "{}");
    return {
      voice: typeof p.voice === "string" ? p.voice : DEFAULTS.voice,
      rate: clamp(Number(p.rate) || DEFAULTS.rate, 0.5, 1.5),
      pitch: clamp(Number(p.pitch) || DEFAULTS.pitch, 0.5, 1.5),
    };
  } catch { return { ...DEFAULTS }; }
}

function savePrefs(p) {
  try { localStorage.setItem(KEY, JSON.stringify(p)); } catch { /* ohne Speicher nur bis zum Neuladen */ }
}

const clamp = (n, lo, hi) => Math.min(hi, Math.max(lo, n));
const isGerman = (v) => /^de([-_]|$)/i.test(v.lang || "");
const voiceId = (v) => v.voiceURI || v.name;

/** Deutsche Stimmen des Geräts, Offline-Stimmen zuerst. */
export function germanVoices() {
  if (!("speechSynthesis" in window)) return [];
  return speechSynthesis.getVoices().filter(isGerman)
    .sort((a, b) => (b.localService - a.localService) || a.name.localeCompare(b.name, "de"));
}

/** Eine Äußerung mit den Einstellungen dieses Geräts. */
export function utterance(text, prefs = voicePrefs()) {
  const u = new SpeechSynthesisUtterance(text);
  const v = prefs.voice ? germanVoices().find((x) => voiceId(x) === prefs.voice) : null;
  if (v) try { u.voice = v; } catch { /* Stimme nicht mehr gültig: Gerätestandard */ }
  u.lang = v?.lang?.replace("_", "-") || "de-DE";
  u.rate = prefs.rate;
  u.pitch = prefs.pitch;
  return u;
}

const label = (v) => v.name.replace(/^(Microsoft|Google)\s+/, "").replace(/\s+Online\s+\(Natural\)/, " (natürlich)");

/** Einstellungen: Stimme wählen, Probe hören, Tempo und Tonhöhe. */
export function voiceSettings() {
  const box = h("div", { class: "settings-box voice-settings" }, h("h2", {}, "🗣️ Vorlesestimme"));
  if (!("speechSynthesis" in window)) {
    box.append(h("p", { class: "quiet" }, "Dieser Browser kann nicht vorlesen."));
    return box;
  }
  let prefs = voicePrefs();
  const list = h("div", { class: "voice-list", role: "radiogroup", "aria-label": "Stimme" });

  const play = (p, btn) => {
    speechSynthesis.cancel();
    const u = utterance(SAMPLE, p);
    document.querySelectorAll(".voice-play.speaking").forEach((b) => b.classList.remove("speaking"));
    btn?.classList.add("speaking");
    u.onend = u.onerror = () => btn?.classList.remove("speaking");
    speechSynthesis.speak(u);
  };

  const row = (id, title, note) => {
    const selected = prefs.voice === id;
    const choose = () => { prefs = { ...prefs, voice: id }; savePrefs(prefs); paint(); };
    const btn = h("button", { type: "button", class: "btn secondary voice-play", "aria-label": `${title} anhören`,
      onclick: (e) => { e.stopPropagation(); choose(); play(prefs, list.querySelector(`[data-voice="${CSS.escape(id)}"] .voice-play`)); } }, "▶ Probe");
    return h("div", { class: `voice-row${selected ? " selected" : ""}`, "data-voice": id, role: "radio",
      "aria-checked": String(selected), tabindex: "0", onclick: choose,
      onkeydown: (e) => { if (e.key === " " || e.key === "Enter") { e.preventDefault(); choose(); } } },
      h("span", { class: "voice-dot", "aria-hidden": "true" }),
      h("span", { class: "voice-name" }, title, note ? h("small", { class: "quiet" }, note) : null),
      btn);
  };

  const paint = () => {
    const voices = germanVoices();
    const rows = [row("", "Automatisch", "Die deutsche Stimme, die am Gerät eingestellt ist")];
    for (const v of voices) rows.push(row(voiceId(v), label(v), v.localService ? "auf dem Gerät" : "braucht Internet"));
    if (prefs.voice && !voices.some((v) => voiceId(v) === prefs.voice)) {
      rows.push(h("p", { class: "quiet" }, "Die gewählte Stimme gibt es auf diesem Gerät nicht mehr, es spricht die automatische."));
    }
    if (!voices.length) rows.push(h("p", { class: "quiet" }, "Noch keine deutschen Stimmen gefunden. Nach dem Herunterladen neuer Stimmen die Seite neu laden."));
    list.replaceChildren(...rows);
  };

  const slider = (key, title, min, max, step, words) => {
    const out = h("output", {}, words(prefs[key]));
    const input = h("input", { type: "range", min, max, step, value: prefs[key], "aria-label": title,
      oninput: () => { prefs = { ...prefs, [key]: Number(input.value) }; out.textContent = words(prefs[key]); },
      onchange: () => { savePrefs(prefs); play(prefs, null); } });
    return h("label", { class: "voice-slider" }, h("span", {}, title), input, out);
  };
  const tempo = (r) => (r < 0.8 ? "langsam" : r > 1.05 ? "schnell" : "normal");
  const height = (p) => (p < 0.9 ? "tiefer" : p > 1.1 ? "höher" : "normal");

  paint();
  speechSynthesis.addEventListener?.("voiceschanged", paint);

  box.append(
    h("p", { class: "quiet" }, "Mit dieser Stimme liest die Kinder-Ansicht auf diesem Gerät vor. Am besten am Kindertablet einstellen."),
    list,
    slider("rate", "Tempo", 0.5, 1.3, 0.05, tempo),
    slider("pitch", "Tonhöhe", 0.6, 1.4, 0.05, height),
    h("details", { class: "voice-help" },
      h("summary", {}, "Weitere Stimmen aufs Tablet laden"),
      h("ol", {},
        h("li", {}, "Android-Einstellungen → System → Sprachen → Sprachausgabe (Text-in-Sprache). Bei Samsung: Allgemeine Verwaltung → Sprache → Sprachausgabe."),
        h("li", {}, "Als Dienst „Sprachausgabedienst von Google“ wählen und aufs Zahnrad tippen."),
        h("li", {}, "Sprachdaten installieren → Deutsch (Deutschland): Stimme antippen, Probe hören, herunterladen und als Standard wählen."),
        h("li", {}, "Diese Seite neu laden. Hier „Automatisch“ oder „Deutsch (Deutschland)“ nehmen.")),
      h("p", { class: "quiet" }, "Auf Android zeigt der Browser meist nur Sprachen statt einzelner Stimmen. Welche Frauen- oder Männerstimme spricht, legt man dort in Schritt 3 fest. Tempo und Tonhöhe hier wirken trotzdem.")),
  );
  return box;
}
