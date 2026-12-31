// Copilot der Eltern: Fragen zu den Daten der App stellen, Einträge vorbereiten lassen und bestätigen (docs/copilot.md).
import { h, api, confirmButton } from "./ui.js";

const EXAMPLES = [
  "Wie hoch ist der Schuldenstand aller Kredite in einem Jahr?",
  "Wofür haben wir diesen Monat am meisten ausgegeben?",
  "Trage eine neue Fixkostenposition ein",
  "Was steht nächste Woche an?",
];
const STATUS = {
  gespeichert: "✓ Gespeichert", verworfen: "Verworfen", verfallen: "Nicht gespeichert (neue Frage gestellt)",
  unklar: "Unklar, ob gespeichert. Bitte im Bereich nachsehen.",
};
const LOCKED = ["pin_required", "login_required", "profile_required"];
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const dollars = (cents) => (cents / 100).toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " US-$";

/** Nur Absätze, Aufzählungen und **fett**; alles andere bleibt Text (kein innerHTML). */
export function richText(text) {
  const bold = (s) => s.split(/\*\*(.+?)\*\*/).map((part, i) => (i % 2 ? h("strong", {}, part) : part));
  const out = [];
  let list = null, para = null;
  for (const line of text.split("\n")) {
    const item = line.match(/^\s*[-•*]\s+(.*)$/);
    if (item) { para = null; if (!list) out.push(list = h("ul")); list.append(h("li", {}, bold(item[1]))); continue; }
    list = null;
    if (!line.trim()) { para = null; continue; }
    if (para) para.append(h("br"), ...bold(line)); else out.push(para = h("p", {}, bold(line)));
  }
  return out;
}

export async function copilotView(root) {
  let state = await api("/copilot");
  let running = false;
  const log = h("div", { class: "copilot-log" });
  const note = h("div", { "aria-live": "polite" });
  const costs = h("details", { class: "settings-box copilot-costs" });
  const input = h("textarea", { rows: 2, maxlength: 2000, enterkeyhint: "send", "aria-label": "Frage oder Auftrag", placeholder: "Frage oder Auftrag …",
    onkeydown: (ev) => { if (ev.key === "Enter" && !ev.shiftKey && !ev.isComposing) { ev.preventDefault(); send(); } } });
  const sendBtn = h("button", { class: "btn copilot-send", type: "submit", "aria-label": "Senden" }, "➤");
  const form = h("form", { class: "copilot-form", onsubmit: (ev) => { ev.preventDefault(); send(); } }, input, sendBtn);
  const reset = confirmButton("Neues Gespräch", "Gespräch löschen?", () => act(async () => { state = await api("/copilot", { method: "DELETE" }); note.replaceChildren(); }), "btn secondary small");
  const head = h("div", { class: "copilot-head" }, reset);
  root.append(head, log, note, form, costs);

  const showError = (message, retry = null) => note.replaceChildren(h("div", { class: "error", role: "alert" }, message,
    retry ? h("div", { class: "actions" }, h("button", { class: "btn secondary small", onclick: retry }, "Noch einmal versuchen")) : null));
  /** Etwas ausführen, Fehler anzeigen, danach neu zeichnen. */
  async function act(work) {
    try { await work(); } catch (err) {
      if (LOCKED.includes(err.code)) return window.dispatchEvent(new Event("fd-locked"));
      showError(err.message);
      state = await api("/copilot").catch(() => state);
    }
    paint();
  }

  function card(a) {
    const open = a.status === "offen";
    const decide = (save) => async () => {
      buttons.querySelectorAll("button").forEach((b) => { b.disabled = true; });
      await act(async () => { note.replaceChildren(); state = await api(`/copilot/actions/${a.id}`, { method: "POST", body: { save } }); });
    };
    const buttons = h("div", { class: "actions" },
      h("button", { class: "btn secondary", onclick: decide(false) }, "Verwerfen"),
      h("button", { class: "btn", onclick: decide(true) }, "Speichern"));
    return h("article", { class: `copilot-card ${a.status}`, "aria-label": a.title },
      h("h3", {}, a.title),
      h("dl", {}, a.lines.map(([label, value]) => h("div", {}, h("dt", {}, label), h("dd", {}, value)))),
      open ? buttons : h("p", { class: "copilot-status" }, STATUS[a.status] ?? a.status));
  }

  function paint() {
    log.replaceChildren(...(state.items.length ? state.items.map((i) => {
      if (i.type === "action") return card(i);
      if (i.type === "me") return h("p", { class: "copilot-me" }, i.text);
      return h("div", { class: "copilot-ai" }, richText(i.text), i.sources.length ? h("p", { class: "copilot-sources" }, `Daten aus: ${i.sources.join(", ")}`) : null);
    }) : [
      h("p", { class: "quiet" }, "Frag etwas zu euren Daten oder lass einen Eintrag vorbereiten. Gespeichert wird erst, wenn du auf „Speichern“ tippst."),
      h("div", { class: "copilot-examples" }, EXAMPLES.map((t) => h("button", { class: "chip", type: "button", onclick: () => { input.value = t; input.focus(); } }, t))),
    ]));
    if (running) log.append(h("p", { class: "copilot-busy", role: "status" }, h("span", { class: "copilot-dots", "aria-hidden": "true" }, h("i"), h("i"), h("i")),
      state.steps.length ? `Sieht nach: ${state.steps.join(", ")} …` : "Denkt nach …"));
    head.hidden = !state.items.length;
    reset.disabled = sendBtn.disabled = running;
    paintCosts();
  }
  function paintCosts() {
    const limit = h("input", { type: "text", inputmode: "decimal", size: 6, value: (state.limit_cents / 100).toLocaleString("de-DE", { useGrouping: false }), "aria-label": "Monatslimit in US-Dollar" });
    if (costs.contains(document.activeElement)) return;   // nicht unter den Fingern austauschen
    costs.replaceChildren(
      h("summary", {}, "Kosten und Datenschutz"),
      h("p", {}, `Diesen Monat verbraucht: ${dollars(state.spent_cents)} von ${dollars(state.limit_cents)}. Das Limit gilt für beide Eltern zusammen.`),
      h("form", { class: "copilot-limit", onsubmit: (ev) => {
        ev.preventDefault();
        const cents = Math.round(parseFloat(limit.value.replace(",", ".")) * 100);
        ev.submitter?.blur(); limit.blur();
        if (!(cents >= 0)) return showError("Bitte das Limit als Zahl eingeben, z. B. 10");
        act(async () => { state = { ...state, ...await api("/copilot/limit", { method: "PUT", body: { cents } }) }; note.replaceChildren(h("p", { class: "notice" }, "Limit gespeichert")); });
      } }, h("label", {}, "Limit im Monat (US-$)", limit), h("button", { class: "btn secondary" }, "Speichern")),
      h("p", { class: "quiet" }, "Deine Frage und die Daten, die für die Antwort nötig sind (auch Gesundheit und Finanzen, mit Namen), gehen an den KI-Anbieter Anthropic in den USA. ",
        "Dort werden sie je nach Modell bis zu 30 Tage gespeichert. In der App wird ein Gespräch einen Tag nach der letzten Frage gelöscht. ",
        "Die KI kann sich irren: Bei Wichtigem bitte im jeweiligen Bereich nachsehen."),
      h("p", { class: "quiet" }, `Modell: ${state.model}`));
  }
  const toEnd = () => (log.lastElementChild ?? log).scrollIntoView({ block: "nearest", behavior: "smooth" });

  async function send() {
    const text = input.value.trim();
    if (!text || running) return;
    running = true;
    sendBtn.disabled = true;
    note.replaceChildren();
    try {
      state = await api("/copilot", { method: "POST", body: { text } });
      input.value = "";
    } catch (err) {
      running = false;
      if (LOCKED.includes(err.code)) return window.dispatchEvent(new Event("fd-locked"));
      showError(err.message);
      state = await api("/copilot").catch(() => state);
      // Antwort ging unterwegs verloren, die Frage ist aber angekommen
      if (!err.status && state.waiting && state.items.findLast((i) => i.type === "me")?.text === text) { input.value = ""; note.replaceChildren(); return run(); }
      return paint();
    }
    await run();
  }

  /** Schritt für Schritt bis zur Antwort. Wechselt man den Bereich, geht es beim Zurückkommen weiter. */
  async function run() {
    running = true;
    note.replaceChildren();
    paint(); toEnd();
    let lost = 0;
    while (state.waiting && root.isConnected) {
      try {
        if (state.busy) { await wait(2000); state = await api("/copilot"); }
        else state = await api("/copilot/step", { method: "POST" });
        lost = 0;
      } catch (err) {
        if (LOCKED.includes(err.code)) return window.dispatchEvent(new Event("fd-locked"));
        if (err.code === "copilot_busy" || (!err.status && ++lost < 3)) {   // läuft noch oder kurz kein Netz
          await wait(2000);
          state = await api("/copilot").catch(() => state);
        } else {
          running = false;
          paint();
          showError(err.status ? err.message : "Keine Verbindung zum Server.", run);
          return toEnd();
        }
      }
      paint(); toEnd();
    }
    running = false;
    paint(); toEnd();
  }

  paint();
  if (state.waiting) run(); else if (state.items.length) requestAnimationFrame(toEnd);
}
