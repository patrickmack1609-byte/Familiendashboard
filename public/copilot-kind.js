// Copilot am Kindertablet: sprechen, zuhören, Wunsch abschicken. Ohne Lesen, ohne Dateien und Fotos (docs/copilot.md).
import { h, api, face, speak, dishPic } from "./ui.js";

const EMOJI = /^(?:[\p{Extended_Pictographic}\p{Regional_Indicator}\u{1F3FB}-\u{1F3FF}\u200D\uFE0F]\s*)+/u;
const NO_MIC = "Ich kann dich gerade nicht hören. Hol bitte Mama oder Papa.";
const BROKEN = "Das hat gerade nicht geklappt. Probier es gleich noch einmal.";
const recognizer = () => window.SpeechRecognition ?? window.webkitSpeechRecognition;

/** „🤸 Morgen ist Turnen.“ → Bild und Satz getrennt: das Bild groß, der Satz zum Vorlesen. */
export function splitAnswer(text) {
  const pics = text.match(EMOJI)?.[0].trim() ?? "";
  return { pics: pics || "💬", say: text.slice(text.match(EMOJI)?.[0].length ?? 0).replace(/[*_#]|\p{Extended_Pictographic}|\uFE0F/gu, "").replace(/\s+/g, " ").trim() };
}

/** Vollbild zum Sprechen; hört sofort zu. onExit() bei Zurück. */
export function kidCopilot(root, { who, onExit }) {
  let rec = null, busy = false, last = "", run = 0;
  const pic = h("div", { class: "kc-pic", "aria-hidden": "true" });
  const text = h("p", { class: "kc-text", "aria-live": "polite" });
  const extra = h("div", { class: "kc-extra" });
  const mic = h("button", { type: "button", class: "kc-mic", onclick: () => { if (rec) rec.stop(); else listen(); } }, h("span", { "aria-hidden": "true" }, "🎤"));
  const again = h("button", { type: "button", class: "kc-again", "aria-label": "Noch einmal vorlesen", hidden: true, onclick: () => speak(last) }, "🔊");
  const leave = () => { run++; hush(); if ("speechSynthesis" in window) speechSynthesis.cancel(); onExit(); };
  const box = h("div", { class: "kc" },
    h("div", { class: "wish-top" }, h("button", { class: "wish-back", "aria-label": "Zurück", onclick: leave }, "⬅️"), face(who, 64)),
    h("div", { class: "kc-stage" }, pic, text, extra), h("div", { class: "kc-foot" }, mic, again));
  root.replaceChildren(box);

  const show = (mode, image, words = "", ...more) => {
    box.dataset.mode = mode;
    pic.replaceChildren(...[image].flat());
    text.textContent = words;
    extra.replaceChildren(...more);
    mic.setAttribute("aria-label", mode === "hoert" ? "Fertig gesprochen" : "Sprechen");
    mic.disabled = mode === "denkt";
    again.hidden = mode !== "antwort";
  };
  const tell = (image, words, ...more) => { last = words; show("antwort", image, words, ...more); speak(words); };
  const hush = () => { const r = rec; rec = null; r?.abort(); };

  function listen() {
    if (busy) return;
    const Recognition = recognizer();
    if (!Recognition) return tell("🙉", NO_MIC);
    if ("speechSynthesis" in window) speechSynthesis.cancel();   // sonst hört das Mikrofon die Vorlesestimme
    const r = new Recognition();
    let heard = "", failed = "";
    Object.assign(r, { lang: "de-DE", interimResults: true, continuous: false });
    r.onresult = (ev) => { if (rec === r) text.textContent = heard = [...ev.results].map((x) => x[0].transcript.trim()).join(" "); };
    r.onerror = (ev) => { failed = ev.error; };
    r.onend = () => {
      if (rec !== r) return;
      rec = null;
      if (heard.trim()) return ask(heard.trim());
      tell("🙉", !failed || failed === "no-speech" || failed === "aborted" ? "Ich habe nichts gehört. Tipp auf das Mikrofon und sprich noch einmal." : NO_MIC);
    };
    try { r.start(); rec = r; show("hoert", "👂"); } catch { tell("🙉", NO_MIC); }
  }

  async function ask(question) {
    const mine = ++run;
    busy = true;
    show("denkt", h("span", { class: "copilot-dots" }, h("i"), h("i"), h("i")), question);
    try {
      let state = await api("/copilot/kind", { method: "POST", body: { text: question } });
      while (state.waiting && mine === run) {
        if (state.busy) await new Promise((ok) => setTimeout(ok, 1500));
        state = await api("/copilot/kind/step", { method: "POST" });
      }
      if (mine === run) answer(state);
    } catch (err) {
      if (mine === run) tell(err.status === 429 || err.status === 402 ? "😴" : "🙈", err.code === "copilot_kid_limit" ? "Für heute habe ich genug geredet. Morgen geht es weiter." : err.code === "copilot_limit" ? "Ich brauche eine lange Pause. Sag bitte Mama oder Papa Bescheid." : BROKEN);
    }
    busy = false;
    if (mine === run) mic.disabled = false;
  }

  function answer(state) {
    const from = state.items.findLastIndex((i) => i.type === "me") + 1;
    const now = state.items.slice(from);
    const wish = now.find((i) => i.type === "action" && i.status === "offen");
    if (wish) return offer(wish, state);
    const { pics, say } = splitAnswer(now.filter((i) => i.type === "ai").at(-1)?.text ?? "");
    tell(pics, say || BROKEN);
  }

  function offer(wish, state) {
    const line = (name) => wish.lines.find(([label]) => label === name)?.[1] ?? "";
    const decide = (save) => async () => {
      buttons.querySelectorAll("button").forEach((b) => { b.disabled = true; });
      const mine = ++run;
      try {
        const next = await api(`/copilot/kind/actions/${wish.id}`, { method: "POST", body: { save } });
        if (mine !== run) return;
        const more = next.items.find((i) => i.type === "action" && i.status === "offen");
        if (more) return offer(more, next);
        if (save) tell("⭐📨", "Super! Dein Wunsch ist unterwegs."); else tell("👌", "Gut, dann nicht.");
      } catch (err) {
        if (mine === run) tell("⏳", err.code === "too_many_wishes" ? "Warte erst, was Mama und Papa zu deinen anderen Wünschen sagen." : BROKEN);
      }
    };
    const buttons = h("div", { class: "kc-choice" },
      h("button", { type: "button", class: "no", "aria-label": "Nein, nicht abschicken", onclick: decide(false) }, "✕"),
      h("button", { type: "button", class: "yes", "aria-label": "Ja, Wunsch abschicken", onclick: decide(true) }, "✓"));
    const words = [wish.title, line("Wann")].filter(Boolean).join(", ");
    tell(dishPic(line("Bild"), "wish-pic"), `Du wünschst dir: ${words}. Soll ich das abschicken?`, buttons);
  }

  listen();
}

/** Einstellungen der Eltern: Schalter und nachlesen, was gefragt wurde. */
export async function kidCopilotSettings() {
  let { on, log } = await api("/copilot/kinder");
  const msg = h("p", { class: "error", hidden: true });
  const toggle = h("button", { type: "button", class: "theme-switch", role: "switch", "aria-checked": String(on), "aria-label": "Copilot in der Kinder-Ansicht",
    onclick: async () => {
      msg.hidden = true;
      try {
        ({ on } = await api("/copilot/kinder", { method: "PUT", body: { on: !on } }));
        toggle.setAttribute("aria-checked", String(on));
      } catch (err) { msg.textContent = `Hat nicht geklappt: ${err.message}`; msg.hidden = false; }
    } },
    h("span", {}, "🎤 In der Kinder-Ansicht"), h("span", { class: "track" }, h("span", { class: "knob", "aria-hidden": "true" })));
  const when = (t) => new Date(t * 1000).toLocaleString("de-DE", { weekday: "short", hour: "2-digit", minute: "2-digit" });
  return h("div", { class: "settings-box" }, h("h2", {}, "✨ Copilot für die Kinder"),
    h("div", { class: "setting-row" }, toggle, h("span", { class: "quiet" }, "Die Kinder sprechen mit einer KI: Sie liest ihren Kalender vor und bereitet Wünsche vor. Mehr kann sie dort nicht. "
      + "Zum Verstehen geht der Ton bei Chrome an Google, der Text der Frage und die passenden Termine gehen an Anthropic.")), msg,
    h("details", { class: "kc-log" }, h("summary", {}, `Fragen der letzten 7 Tage (${log.length === 100 ? "die neuesten 100" : log.length})`),
      log.length ? log.map((l) => h("div", { class: "kc-entry" }, h("small", { class: "quiet" }, `${l.name}, ${when(l.asked_at)} Uhr`), h("p", {}, `„${l.question}“`), l.answer ? h("p", { class: "quiet" }, l.answer) : null))
        : h("p", { class: "quiet" }, "Noch keine Fragen.")));
}
