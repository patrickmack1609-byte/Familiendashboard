// Copilot der Eltern: Fragen zu den Daten der App stellen, Einträge vorbereiten lassen und bestätigen (docs/copilot.md).
import { h, api, confirmButton } from "./ui.js";
import { takePhoto, compressForArchive, isPdf, openPdf } from "./receipt.js";
import { cropDialog } from "./scan.js";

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
const MAX_PDF = 10 * 1024 * 1024, MAX_PDF_PAGES = 30, MAX_FILES = 6;   // jede PDF-Seite kostet
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const dollars = (cents) => (cents / 100).toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + " US-$";

/** Datei hochladen (roh, wie Belege); api() kann nur JSON. */
async function upload(file) {
  const res = await fetch(`/api/copilot/files?name=${encodeURIComponent(file.name)}`, { method: "POST", credentials: "same-origin",
    headers: { "Content-Type": file.pdf ? "application/pdf" : "image/jpeg" }, body: file.blob });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw Object.assign(new Error(data.error || `Fehler ${res.status}`), { code: data.code, status: res.status });
  return data.id;
}

/** Gewählte Datei prüfen und vorbereiten: PDF unverändert, Fotos verkleinert. */
async function prepareFile(f) {
  if (isPdf(f)) {
    if (f.size > MAX_PDF) throw new Error(`„${f.name}“ ist größer als 10 MB.`);
    let doc;
    try { doc = await openPdf(f); } catch { throw new Error(`„${f.name}“ lässt sich nicht öffnen. Ist die PDF mit einem Passwort geschützt?`); }
    const pages = doc.numPages;
    doc.close();
    if (pages > MAX_PDF_PAGES) throw new Error(`„${f.name}“ hat ${pages} Seiten, möglich sind höchstens ${MAX_PDF_PAGES}.`);
    return { name: f.name, pdf: true, blob: f };
  }
  try { return { name: f.name, pdf: false, blob: await compressForArchive(f) }; } catch { throw new Error(`„${f.name}“ lässt sich nicht lesen. Möglich sind Fotos und PDF-Dateien.`); }
}

/**
 * Diktieren mit der Spracherkennung des Browsers (Chrome: über Google). Der Text landet im Feld, abgeschickt wird er von Hand.
 * @returns Knopf oder null, wenn der Browser das nicht kann
 */
function dictateButton(input, onError) {
  const Recognition = window.SpeechRecognition ?? window.webkitSpeechRecognition;
  if (!Recognition) return null;
  let active = null;
  const button = h("button", { type: "button", class: "copilot-tool", "aria-pressed": "false", onclick: () => { if (active) active.stop(); else start(); } },
    h("span", { "aria-hidden": "true" }, "🎤"), h("span", { class: "label" }, "Diktieren"));
  const show = (on) => { button.setAttribute("aria-pressed", String(on)); button.querySelector(".label").textContent = on ? "Fertig" : "Diktieren"; };
  function start() {
    const rec = new Recognition();
    const before = input.value.trim();
    Object.assign(rec, { lang: "de-DE", interimResults: true, continuous: false });
    rec.onresult = (ev) => {
      if (active !== rec) return;   // schon abgeschickt
      input.value = [before, [...ev.results].map((r) => r[0].transcript.trim()).join(" ")].filter(Boolean).join(" ").slice(0, 2000);
    };
    rec.onerror = (ev) => {
      if (ev.error === "aborted" || ev.error === "no-speech") return;
      onError(ev.error === "not-allowed" ? "Das Mikrofon ist nicht erlaubt. Bitte in den Einstellungen des Browsers für diese App freigeben."
        : "Das Diktieren klappt gerade nicht. Das Mikrofon auf der Tastatur geht auch.");
    };
    rec.onend = () => { if (active === rec) { active = null; show(false); } };
    try { rec.start(); active = rec; show(true); } catch { onError("Das Diktieren klappt gerade nicht. Das Mikrofon auf der Tastatur geht auch."); }
  }
  button.cancel = () => { const rec = active; active = null; show(false); rec?.abort(); };
  return button;
}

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
  let files = [];   // angehängt, noch nicht abgeschickt: { name, pdf, blob, id? }
  const chips = h("div", { class: "copilot-files" });
  const picker = h("input", { type: "file", accept: "image/*,application/pdf", multiple: true, hidden: true, onchange: async () => {
    const chosen = [...picker.files];
    picker.value = "";
    await addFiles(async () => { for (const f of chosen) attach(await prepareFile(f)); });
  } });
  const camera = h("button", { type: "button", class: "copilot-tool", onclick: () => addFiles(async () => {
    let shot;
    try { shot = await takePhoto("Unterlage flach hinlegen und ganz ins Bild nehmen"); } catch { throw new Error("Die Kamera ist nicht verfügbar oder nicht erlaubt. Über „Datei“ lässt sich ein Foto auswählen."); }
    const photo = shot && await cropDialog(shot, { title: "Unterlage zuschneiden" });
    if (photo) attach({ name: `Foto ${files.filter((f) => !f.pdf).length + 1}.jpg`, pdf: false, blob: await compressForArchive(photo) });
  }) }, h("span", { "aria-hidden": "true" }, "📷"), "Foto");
  const attachBtn = h("button", { type: "button", class: "copilot-tool", onclick: () => picker.click() }, h("span", { "aria-hidden": "true" }, "📎"), "Datei");
  const dictate = dictateButton(input, (message) => showError(message));
  const form = h("form", { class: "copilot-form", onsubmit: (ev) => { ev.preventDefault(); send(); } }, chips, input,
    h("div", { class: "copilot-tools" }, camera, attachBtn, dictate, sendBtn), picker);
  function attach(file) {
    if (files.length >= MAX_FILES) throw new Error(`Höchstens ${MAX_FILES} Dateien auf einmal.`);
    files.push(file);
    paintFiles();
  }
  async function addFiles(work) {
    note.replaceChildren();
    camera.disabled = attachBtn.disabled = true;
    try { await work(); } catch (err) { showError(err.message); }
    camera.disabled = attachBtn.disabled = false;
  }
  function paintFiles() {
    chips.replaceChildren(...files.map((f) => h("span", { class: "copilot-file" }, h("span", { class: "name" }, `${f.pdf ? "📄" : "🖼️"} ${f.name}`),
      h("button", { type: "button", "aria-label": `${f.name} entfernen`, disabled: running, onclick: () => { files = files.filter((x) => x !== f); paintFiles(); } }, "✕"))));
  }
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
      await act(async () => { note.replaceChildren(); state = await api(`/copilot/actions/${a.id}`, { method: "POST", body: { save } }); if (save) window.dispatchEvent(new Event("fd-einstellungen")); });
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
      if (i.type === "me") return h("div", { class: "copilot-me" }, i.text || null, i.files.map((f) => h("div", { class: "copilot-sent" }, `${f.pdf ? "📄" : "🖼️"} ${f.name}`)));
      return h("div", { class: "copilot-ai" }, richText(i.text), i.sources.length ? h("p", { class: "copilot-sources" }, `Daten aus: ${i.sources.join(", ")}`) : null);
    }) : [
      h("p", { class: "quiet" }, "Frag etwas zu euren Daten, lass einen Eintrag vorbereiten oder fotografiere einen Kassenzettel. Gespeichert wird erst, wenn du auf „Speichern“ tippst."),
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
      h("p", { class: "quiet" }, "Deine Frage, angehängte Fotos und PDFs und die Daten, die für die Antwort nötig sind (auch Gesundheit und Finanzen, mit Namen), gehen an den KI-Anbieter Anthropic in den USA. ",
        "Dort werden sie je nach Modell bis zu 30 Tage gespeichert. In der App wird ein Gespräch einen Tag nach der letzten Frage gelöscht, samt Anhängen; abgelegte Belege bleiben. ",
        "Beim Diktieren wandelt der Browser die Sprache in Text um, in Chrome über Google. ",
        "Die KI kann sich irren: Bei Wichtigem bitte im jeweiligen Bereich nachsehen."),
      h("p", { class: "quiet" }, `Modell: ${state.model}`));
  }
  const toEnd = () => (log.lastElementChild ?? log).scrollIntoView({ block: "nearest", behavior: "smooth" });

  async function send() {
    const text = input.value.trim();
    if ((!text && !files.length) || running) return;
    dictate?.cancel();
    running = true;
    sendBtn.disabled = true;
    paintFiles();
    note.replaceChildren(files.length ? h("p", { class: "quiet" }, "Dateien werden hochgeladen …") : "");
    let asking = false;
    try {
      for (const f of files) f.id ??= await upload(f);   // beim zweiten Versuch nur, was noch fehlt
      asking = true;
      state = await api("/copilot", { method: "POST", body: { text, files: files.map((f) => f.id) } });
      input.value = "";
      files = []; paintFiles();
    } catch (err) {
      running = false;
      if (LOCKED.includes(err.code)) return window.dispatchEvent(new Event("fd-locked"));
      if (err.status === 404) for (const f of files) delete f.id;   // auf dem Server aufgeräumt: neu hochladen
      paintFiles();
      showError(err.status ? err.message : "Keine Verbindung zum Server.");
      state = await api("/copilot").catch(() => state);
      // Antwort ging unterwegs verloren, die Frage ist aber angekommen
      if (asking && !err.status && state.waiting && state.items.findLast((i) => i.type === "me")?.text === text) { input.value = ""; files = []; paintFiles(); note.replaceChildren(); return run(); }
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
