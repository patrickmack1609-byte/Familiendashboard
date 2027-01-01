// Budgetplanung → Reiter „Gesundheit“: Arzt- und Apothekenrechnungen je Person, was die Versicherung erstattet hat, ob Einreichen
// oder die Rückerstattung mehr bringt, und was davon in der Steuererklärung zählt. Gerechnet wird in gesundheit-regeln.js.

import { h, api, euro, dateDe, dateField, whoPick } from "./ui.js";
import { stackedColumns } from "./charts.js";
import { incomeTax, simulate, burdenCheck } from "./steuer.js";
import { isPdf, readPdf, recognize, MAX_PDF_BYTES } from "./receipt.js";
import { readUpright } from "./scan.js";
import { ARTS, MB0, isAid, needsRx, parsePositions, suggestArt, artOf, bonusOf, shareOf, advise, parseBonusLetter, personOf, isOtc, ZUSATZ, supplementClaims, expectedRefund, benefitOf, barmer, bonusYears } from "./gesundheit-regeln.js";

const de = (iso) => dateDe(new Date(`${iso}T12:00`));
const euroIn = (cents) => (cents == null ? "" : (cents / 100).toFixed(2).replace(".", ","));
/** „1.234,56“ → Cent; leer → null; unlesbar → NaN */
function parseCents(text) {
  let t = String(text ?? "").replace(/\s|€/g, "");
  if (!t) return null;
  if (t.includes(",")) t = t.replace(/\./g, "").replace(",", ".");
  const v = Number(t);
  return Number.isFinite(v) && v >= 0 ? Math.round(v * 100) : NaN;
}
const round = (cents) => `ca. ${Math.round(cents / 100).toLocaleString("de-DE")} €`;
const count = (n) => `${n} ${n === 1 ? "Rechnung" : "Rechnungen"}`;

/** Felder „eingereicht“ und „erstattet“ (auch in den Ausgaben). body() liefert die Angaben für PUT /planning/health/{id} oder wirft. */
export function refundFields({ submitted = false, refund_cents = null, amount }) {
  const sent = h("input", { type: "checkbox", checked: submitted });
  const refund = h("input", { inputmode: "decimal", class: "qty", "aria-label": "Von der Versicherung erstattet, in Euro", placeholder: "noch nichts", value: euroIn(refund_cents) });
  const rest = h("small", { class: "quiet" });
  const show = () => {
    const c = parseCents(refund.value);
    if (c !== null) sent.checked = true;
    rest.textContent = c === null ? "leer = noch keine Antwort, 0 = abgelehnt"
      : Number.isNaN(c) || c > amount() ? "Bitte den Betrag prüfen: höchstens der Rechnungsbetrag."
        : c === amount() ? "Voll erstattet: zählt nicht mehr für die Steuererklärung." : `Selbst getragen: ${euro(amount() - c)}. Nur das zählt für die Steuererklärung.`;
  };
  refund.addEventListener("input", show);
  sent.addEventListener("change", () => { if (!sent.checked) refund.value = ""; show(); });
  show();
  return {
    el: h("div", { class: "refund-fields" },
      h("label", { class: "check" }, sent, "bei der Versicherung eingereicht"),
      h("label", { class: "field" }, h("span", {}, "Von der Versicherung erstattet (€)"), refund, rest),
      h("button", { type: "button", class: "btn secondary small", onclick: () => { refund.value = euroIn(amount()); show(); } }, "Voll erstattet")),
    body() {
      const c = parseCents(refund.value);
      if (Number.isNaN(c) || c > amount()) throw new Error("Bitte den erstatteten Betrag prüfen: höchstens der Rechnungsbetrag.");
      return { submitted: sent.checked, refund_cents: c };
    },
  };
}

/** Haken „auf Rezept“: nur bei Arznei- und Hilfsmitteln zu sehen. set() nach jeder Änderung von Kategorie oder Bezeichnung. */
// onChange: Anzeige anpassen (auch nach set), onToggle: nur wenn der Haken selbst umgeschaltet wird; fits: Haken gesetzt oder gar nicht nötig
export function rxCheck({ checked = false, onChange = () => {}, onToggle = () => {} } = {}) {
  const box = h("input", { type: "checkbox", checked, onchange: () => { onChange(); onToggle(); } });
  const el = h("label", { class: "check rx-check" }, box, "auf Rezept");
  return { el, get on() { return !el.hidden && box.checked; }, get shown() { return !el.hidden; }, get fits() { return el.hidden || box.checked; }, set(x) { el.hidden = !needsRx(x); onChange(); } };
}

/** Haken „auf Rezept“ einer neuen Ausgabe speichern. */
export const saveRx = (expenseId) => api(`/planning/health/${expenseId}`, { method: "PUT", body: { art: "rezept" } });

/** Gelesene Positionen zu einer Ausgabe speichern (nach dem Hochladen einer Arztrechnung). */
export async function savePositions(expenseId, text) {
  const positions = parsePositions(text);
  if (!positions.length) return 0;
  const last = positions.map((p) => p.date).filter(Boolean).sort().at(-1);
  await api(`/planning/health/${expenseId}`, { method: "PUT", body: { positions, ...(last ? { treated_on: last } : {}) } });
  return positions.length;
}

/**
 * ctx: { data, redraw } der Budgetplanung. tools: { input, sim } der Steuer-Simulation (oder null), year, tile, uploadBox(categories),
 * saved(year, text) → neu zeichnen mit Meldung, readReceipt(receipt, onProgress) → Text, showReceipt(url, name, mime), kitchen
 */
export function healthView(root, ctx, tools) {
  const { data } = ctx;
  const { tile, year } = tools;
  const { insurance } = data.health;
  const other = (pid) => insurance[pid]?.tariff === "andere";
  const invoices = data.health.invoices.map((x) => ({ ...x, free: x.profile_ids.some(other) }));
  const today = data.today;
  const sum = (list, fn) => list.reduce((s, x) => s + fn(x), 0);
  const refund = (x) => x.refund_cents ?? 0;
  const pending = (x) => (x.submitted && x.refund_cents === null ? x.cents : 0);
  const own = (x) => x.cents - refund(x) - pending(x);

  root.append(
    h("p", { class: "quiet intro" }, `Alle Arzt- und Apothekenrechnungen aus den Ausgaben mit Behandlung ${year}. Rechnung antippen, um Erstattung, Art und Positionen zu ändern.`),
    h("div", { class: "stats" }, tile(`Rechnungen ${year}`, euro(sum(invoices, (x) => x.cents)), count(invoices.length)),
      tile("Erstattet", euro(sum(invoices, refund)), "von der Versicherung"),
      sum(invoices, pending) ? tile("Eingereicht", euro(sum(invoices, pending)), "noch ohne Antwort") : null,
      tile("Selbst getragen", euro(sum(invoices, own)), "nicht eingereicht oder nicht erstattet")));
  if (!tools.kitchen) root.append(tools.uploadBox());

  const people = data.profiles.map((profile) => ({ profile, list: invoices.filter((x) => x.profile_ids.includes(profile.id)).map((x) => ({ ...x,
    total: x.cents, cents: shareOf(x.cents, x.profile_ids, profile.id), refund_cents: shareOf(x.refund_cents, x.profile_ids, profile.id), kasse_cents: shareOf(x.kasse_cents, x.profile_ids, profile.id), free: other(profile.id), whole: x })) }));
  const nobody = invoices.filter((x) => !x.profile_ids.length);
  const cols = [...people.filter((p) => p.list.length).map((p) => [p.profile.name, p.list]), ...(nobody.length ? [["Offen", nobody]] : [])];
  if (cols.length) {
    root.append(stackedColumns({ title: `Von der Versicherung erstattet ${year}`, note: "je Person, Rechnungen für mehrere Personen gleich geteilt", labels: cols.map(([n]) => n),
      stacks: [[["Erstattet", "s3", refund], ["Eingereicht, noch offen", "s4", pending], ["Selbst getragen", "s2", own]]
        .map(([name, cls, fn]) => ({ name, cls, values: cols.map(([, list]) => sum(list, fn)) }))] }));
  }
  root.append(bonusBox(tools, people, insurance));
  if (nobody.length) {
    root.append(h("h2", {}, "Bitte Person zuordnen"),
      h("p", { class: "quiet" }, "Bei diesen Rechnungen fehlt unter „Für“ die Person. Erst dann zählen sie in der Prüfung mit."),
      h("div", { class: "item-group" }, nobody.map((x) => invoiceLine(ctx, tools, { ...x, total: x.cents, whole: x }))));
  }
  for (const { profile, list } of people) {
    root.append(h("h2", {}, profile.name), adviceBox(ctx, tools, profile, list, insurance[profile.id] ?? null, year < Number(today.slice(0, 4))));
    root.append(list.length
      ? h("details", { class: "item-group", open: true },
          h("summary", {}, h("strong", {}, count(list.length)), h("span", { class: "amt" }, euro(sum(list, (x) => x.cents)))),
          list.map((x) => invoiceLine(ctx, tools, x)))
      : h("p", { class: "quiet" }, "Keine Rechnungen."));
  }
  root.append(otcBox(ctx, tools, people, invoices), taxBox(data, tools));
}

/** Mehr Einkommensteuer, wenn eine Rückerstattung die abziehbaren Beiträge senkt (vorsichtig: in voller Höhe). */
function bonusTax(tools) {
  const part = tools.sim && [...tools.sim.parts].sort((a, b) => b.taxable - a.taxable)[0];
  if (!part) return () => 0;
  const n = part.ids.length === 2 ? 2 : 1;
  const tax = (x) => n * incomeTax(tools.year, x / n);
  return (cents) => Math.round((tax(part.taxable + cents / 100) - tax(part.taxable)) * 100);
}

/** Mögliche Rückerstattung je Person und das Hochladen der jährlichen Vertragsinformation. */
function bonusBox(tools, people, insurance) {
  const { year } = tools;
  const rows = people.map(({ profile, list }) => ({ profile, ins: insurance[profile.id], bonus: bonusOf(insurance[profile.id]), list })).filter((x) => x.bonus !== null)
    .map((x) => ({ ...x, lost: advise({ invoices: x.list, bonus: x.bonus }).verdict === "verloren" }));
  const old = rows.filter((x) => x.ins.year < year);
  const letters = [...new Set(rows.map((x) => x.ins.letter_on).filter(Boolean))].map(de).join(", ");
  const line = (label, note, value) => h("div", { class: "bonus-line" }, h("span", {}, label, note ? h("small", { class: "quiet" }, note) : null), h("strong", { class: "amt" }, value));
  return h("div", {}, h("h2", {}, `Mögliche Rückerstattung ${year}`),
    rows.length ? h("div", { class: "bonus-box" },
      rows.map((x) => line(x.profile.name, x.lost ? "entfällt, weil eine Behandlung eingereicht ist" : `Beitrag ${euro(x.ins.bonus_cents)} + Pauschale ${euro(x.ins.flat_cents)}`, euro(x.lost ? 0 : x.bonus))),
      line("Zusammen", `Auszahlung in der zweiten Jahreshälfte ${year + 1}`, euro(rows.reduce((s, x) => s + (x.lost ? 0 : x.bonus), 0))),
      letters ? h("small", { class: "quiet" }, `laut Vertragsinformation vom ${letters}`) : null,
      old.length ? h("small", { class: "quiet" }, `${old.map((x) => x.profile.name).join(", ")}: noch Werte von ${Math.min(...old.map((x) => x.ins.year))}. Bitte die Vertragsinformation für ${year} hochladen, sobald sie da ist.`) : null) : null,
    tools.kitchen ? null : letterUpload(tools));
}

function letterUpload(tools) {
  const box = h("div", {});
  const file = h("input", { type: "file", accept: "application/pdf,.pdf,image/*", hidden: true });
  const start = h("button", { type: "button", class: "btn secondary", onclick: () => window.demoToast("Demo: In der echten App liest sie die jährliche Vertragsinformation eurer Versicherung auf dem Gerät aus.") }, "📄 Vertragsinformation einlesen");
  const status = h("p", { class: "quiet" });
  const idle = (text = "Der Brief „Mögliche Rückerstattung“ kommt jedes Jahr, am besten als PDF aus der App der Versicherung. Er wird nur auf diesem Gerät gelesen und nicht gespeichert.") => {
    status.textContent = text;
    start.disabled = false;
    box.replaceChildren(start, status, file);
  };
  file.addEventListener("change", async () => {
    const f = file.files[0];
    file.value = "";
    if (!f) return;
    start.disabled = true;
    const onProgress = (p, label) => { status.textContent = `${label} ${Math.round(p * 100)} %`; };
    try {
      if (f.size > MAX_PDF_BYTES) throw new Error("Die Datei ist zu groß (höchstens 20 MB).");
      const text = isPdf(f) ? (await readPdf(f, onProgress, "Vertragsinformation")).text
        : (await readUpright(f, (b) => recognize(b, onProgress, "Vertragsinformation"))).text;
      const letter = parseBonusLetter(text);
      if (!letter) throw new Error("Das ist keine Vertragsinformation „Mögliche Rückerstattung“, oder sie ist nicht lesbar. Am besten klappt es mit der PDF aus der App der Versicherung.");
      box.replaceChildren(letterForm(tools, letter, () => idle()));
    } catch (err) { idle(err.message); }
  });
  idle();
  return box;
}

/** Gelesene Beträge prüfen und je Person speichern. */
function letterForm(tools, letter, onCancel) {
  const rows = letter.persons.map((p) => {
    const hit = personOf(p.name, tools.profiles);
    const who = h("select", { "aria-label": `Person für ${p.name}` }, h("option", { value: "", selected: !hit }, "nicht übernehmen"),
      tools.profiles.map((x) => h("option", { value: String(x.id), selected: x.id === hit?.id }, x.name)));
    const input = (value, label) => h("input", { inputmode: "decimal", class: "qty", "aria-label": `${label} ${p.name}`, value: euroIn(value) });
    return { p, who, bonus: input(p.bonus_cents, "Beitragsrückerstattung"), flat: input(p.flat_cents, "Pauschalerstattung") };
  });
  const field = (label, el) => h("label", { class: "field" }, h("span", {}, label), el);
  const read = letter.persons.reduce((s, p) => s + p.bonus_cents + p.flat_cents, 0);
  const msg = h("p", { class: "error", hidden: true });
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    msg.hidden = true;
    try {
      const todo = rows.filter((r) => r.who.value).map((r) => ({ pid: r.who.value, bonus_cents: parseCents(r.bonus.value), flat_cents: parseCents(r.flat.value) ?? 0 }));
      if (!todo.length) throw new Error("Bitte mindestens eine Person zuordnen.");
      if (new Set(todo.map((x) => x.pid)).size < todo.length) throw new Error("Eine Person ist doppelt zugeordnet.");
      if (todo.some((x) => !x.bonus_cents || Number.isNaN(x.flat_cents))) throw new Error("Bitte die Beträge prüfen.");
      for (const { pid, ...amounts } of todo) {
        await api(`/planning/health/insurance/${pid}/${letter.year}`, { method: "PUT", body: { tariff: "mb0", ...amounts, letter_on: letter.date } });
      }
      await tools.saved(letter.year, `✓ Rückerstattung ${letter.year} übernommen.`);
    } catch (err) { msg.textContent = err.message; msg.hidden = false; }
  } }, h("strong", {}, `Mögliche Rückerstattung für ${letter.year}`),
    letter.total_cents === null || letter.total_cents === read ? (letter.total_cents === null ? h("p", { class: "quiet" }, "Bitte mit dem Schreiben vergleichen.") : h("p", { class: "quiet" }, `Zusammen ${euro(read)}, stimmt mit dem Gesamtbetrag im Schreiben überein.`))
      : h("p", { class: "error" }, `Gelesen sind zusammen ${euro(read)}, im Schreiben stehen ${euro(letter.total_cents)}. Bitte die Beträge prüfen.`),
    rows.map((r) => h("fieldset", { class: "letter-person" }, h("legend", {}, r.p.name || "Ohne Namen"), field("Person", r.who), field("Beitragsrückerstattung (€)", r.bonus), field("Pauschalerstattung (€)", r.flat))),
    msg, h("div", { class: "actions left" }, h("button", { class: "btn" }, "Übernehmen"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

function adviceBox(ctx, tools, profile, list, ins, over) {
  const form = h("div", { hidden: true });
  const edit = (label, cls = "btn secondary small") => h("button", { type: "button", class: cls, onclick: () => {
    form.hidden = !form.hidden;
    if (!form.hidden) form.replaceChildren(insuranceForm(ctx, tools, profile, ins, () => { form.hidden = true; }));
  } }, label);
  if (!ins) return h("div", { class: "advice" }, h("p", { class: "quiet" }, "Für die Prüfung oben die Vertragsinformation einlesen oder die Versicherung von Hand eintragen (auch gesetzlich mit Zusatzversicherung)."), edit("Versicherung eintragen", "btn small"), form);
  if (ins.tariff !== "mb0") return h("div", { class: "advice" }, refundStatus(list, ins.plans ?? [], tools.year), edit("Versicherung ändern"), form);
  const r = advise({ invoices: list, bonus: bonusOf(ins), taxCost: bonusTax(tools) });
  const names = (items) => items.map((x) => x.description || x.category).join(", ");
  const head = { angaben: "Rückerstattung fehlt noch", leer: "Rückerstattung ist sicher", behalten: over ? "Nicht einreichen, Rückerstattung nehmen" : "Noch nicht einreichen, Rechnungen sammeln",
    einreichen: "Alles einreichen", verloren: "Alles einreichen" }[r.verdict];
  const why = {
    angaben: "Mit der Vertragsinformation rechnet die App aus, ab wann sich Einreichen lohnt.",
    leer: "Bisher gibt es keine Rechnung, die die Rückerstattung gefährdet.",
    behalten: `Die Rückerstattung bringt ${round(r.advantage ?? 0)} mehr als das Einreichen.`,
    einreichen: `Einreichen bringt ${round(r.advantage ?? 0)} mehr als die Rückerstattung.`,
    verloren: r.submit.length ? "Es ist schon eine Behandlung eingereicht, damit entfällt die Rückerstattung. Jede weitere Rechnung einreichen." : "Es ist schon eine Behandlung eingereicht, damit entfällt die Rückerstattung. Es ist nichts mehr offen.",
  }[r.verdict];
  const row = (label, value, strong = false) => h("div", { class: "item-main" }, h(strong ? "strong" : "span", {}, label), h("strong", { class: "amt" }, value));
  return h("div", { class: `advice ${r.verdict}` },
    h("strong", { class: "advice-head" }, head), h("p", {}, why),
    r.net !== null && r.verdict !== "verloren" ? h("div", { class: "advice-math" },
      row("Erstattung, wenn alles eingereicht wird", euro(r.claim)),
      row("Rückerstattung ohne Einreichen", euro(r.bonus)),
      r.bonus !== r.net ? row("davon bleibt nach Steuer", round(r.net)) : null,
      h("div", { class: "bar" }, h("span", { style: `width:${Math.min(100, (r.claim / Math.max(1, r.net)) * 100)}%` })),
      h("small", { class: "quiet" }, r.claim < r.net ? `Einreichen lohnt sich ab ${round(r.net)}. Bis dahin fehlen ${round(r.net - r.claim)}.` : "Die Grenze ist überschritten.")) : null,
    r.submit.length ? h("p", {}, h("strong", {}, "Jetzt einreichen: "), `${names(r.submit)} (${euro(r.submitCents)})`,
      r.verdict === "behalten" || r.verdict === "leer" || r.verdict === "angaben" ? ". Nur Vorsorge und Impfungen, sie gefährden die Rückerstattung nicht." : "") : null,
    r.keep.length ? h("p", {}, h("strong", {}, "Zurückhalten: "), names(r.keep)) : null,
    list.some((x) => needsRx(x) && artOf(x) === "ohne") ? h("p", { class: "quiet" }, "Arznei- und Hilfsmittel ohne Haken „auf Rezept“ zählen hier nicht mit. Gab es ein Rezept, bitte die Rechnung antippen und den Haken setzen.") : null,
    edit("Versicherung ändern"), form);
}

/** Gesetzlich oder anders versichert, auch mit Zusatzversicherung: Stand der Erstattungen, ohne Vergleich mit einer Rückerstattung. */
function refundStatus(list, plans, year) {
  const sum = (items, fn = (x) => x.cents) => items.reduce((s, x) => s + fn(x), 0);
  const names = (items) => items.map((x) => x.description || x.category).join(", ");
  const claims = supplementClaims(plans, list);
  const pays = (x) => claims.get(x.id).some((c) => c.cents !== 0);
  const left = list.filter((x) => !x.submitted && artOf(x) !== "ohne");
  const open = plans.length ? left.filter(pays) : left;
  const none = plans.length ? left.filter((x) => !pays(x)) : [];
  const waiting = list.filter((x) => x.submitted && x.refund_cents === null);
  const done = list.filter((x) => x.refund_cents !== null);
  const part = (label, items, cents) => (items.length ? h("p", {}, h("strong", {}, `${label}: `), `${names(items)} (${euro(cents)})`) : null);
  const more = expectedRefund(claims, [...open, ...waiting]);
  const row = (label, value) => h("div", { class: "item-main" }, h("span", {}, label), h("strong", { class: "amt" }, value));
  const rules = plans.includes("barmer") ? barmer(year, bonusYears(plans)) : null;
  const extra = plans.map((id) => ZUSATZ[id]?.name).filter(Boolean);
  return h("div", { class: "refund-status" },
    plans.length ? h("div", { class: "expected" }, row("Noch zu erwarten", more.cents || !more.unknown ? `ca. ${euro(more.cents)}` : "noch offen"),
      more.unknown ? h("small", { class: "quiet" }, `Dazu ${count(more.unknown)}, bei ${more.unknown === 1 ? "der" : "denen"} die App den Betrag nicht schätzen kann.`) : null,
      done.length ? row("Schon erstattet", euro(sum(done, (x) => x.refund_cents))) : null) : null,
    h("strong", { class: "advice-head" }, open.length ? "Noch nicht eingereicht" : waiting.length ? "Alles eingereicht" : "Nichts offen"),
    plans.length ? open.map((x) => h("div", { class: "claim" }, h("strong", {}, `${x.description || x.category} (${euro(x.cents)})`),
      claims.get(x.id).map((c) => h("p", {}, `${c.name}: ${c.cents === null ? "" : `ca. ${euro(c.cents)}, `}${c.note}`))))
      : part("Einreichen, falls die Zusatzversicherung zahlt", open, sum(open)),
    part("Eingereicht, noch ohne Antwort", waiting, sum(waiting)),
    part("Erstattet", done, sum(done, (x) => x.refund_cents)),
    part("Keine Leistung gefunden oder Jahresbetrag ausgeschöpft", none, sum(none)),
    rules ? h("details", { class: "kasse-rules" }, h("summary", {}, `Was die Krankenkasse ${year} zahlt`),
      Object.values(rules).map((k) => h("p", {}, h("strong", {}, `${k.label}: `), k.note)),
      h("p", { class: "quiet" }, "Zuzahlungsbelege sammeln: Was im Jahr über eurer Belastungsgrenze liegt, erstattet die Krankenkasse auf Antrag.")) : null,
    h("p", { class: "quiet" }, plans.length ? `${extra.length ? `Zusatzversichert: ${extra.join(", ")}. ` : ""}Die Beträge sind Schätzungen, maßgeblich ist euer Vertrag. Zahlen mehrere, bei der Rechnung die Summe eintragen, bei einer Ablehnung 0.`
      : "Unter „Versicherung ändern“ Krankenkasse und Zusatzversicherungen angeben, dann zeigt die App, wer was zahlt."));
}

/** Arzneimittel ohne Rezept: eigene Summe, je Person und als Liste. */
function otcBox({ redraw }, { year }, people, invoices) {
  const list = invoices.filter((x) => isOtc(x));
  const total = list.reduce((s, x) => s + x.cents, 0);
  const row = (label, value) => h("div", { class: "item-main" }, h("span", {}, label), h("strong", { class: "amt" }, value));
  const shares = [...people.map(({ profile, list: own }) => [profile.name, own.filter((x) => isOtc(x)).reduce((s, x) => s + x.cents, 0)]),
    ["Ohne Person", list.filter((x) => !x.profile_ids.length).reduce((s, x) => s + x.cents, 0)]].filter(([, c]) => c);
  const taxed = list.filter((x) => x.tax && /arzneimittel/i.test(x.category));
  const msg = h("p", { class: "error", hidden: true });
  const clear = h("button", { type: "button", class: "btn secondary small", onclick: async () => {
    clear.disabled = true;
    try {
      for (const x of taxed) await patchExpense(x, { tax: false });
      await redraw();
    } catch (err) { msg.textContent = err.message; msg.hidden = false; clear.disabled = false; }
  } }, "Steuer-Haken entfernen");
  return h("details", { class: "item-group otc-box", open: true }, h("summary", {}, h("strong", {}, `Arzneimittel ohne Rezept ${year}`), h("span", { class: "amt" }, euro(total))),
    list.length ? [
      h("div", { class: "item-line" }, shares.map(([name, c]) => row(name, euro(c)))),
      h("details", { class: "item-line" }, h("summary", {}, count(list.length)), list.map((x) => row(`${de(x.treated_on ?? x.spent_on)} ${x.description || x.category}`, euro(x.cents)))),
      h("p", { class: "quiet" }, "Sie lassen sich nicht einreichen und zählen in der Regel nicht für die Steuer. Gab es ein Rezept, bei der Rechnung oben „auf Rezept“ anhaken."),
      taxed.length ? h("div", { class: "item-line" }, h("p", {}, `${taxed.length === 1 ? "Eine Ausgabe hat" : `${taxed.length} Ausgaben haben`} noch den Haken „Steuererklärung“ (${euro(taxed.reduce((s, x) => s + x.cents, 0))}).`), clear, msg) : null,
    ] : h("p", { class: "quiet" }, "Keine erfasst."));
}

const patchExpense = (x, more) => api(`/budget/expenses/${x.id}`, { method: "PATCH", body: { category_id: x.category_id, amount_cents: x.cents, description: x.description,
  spent_on: x.spent_on, tax: x.tax, profile_ids: x.profile_ids, ...more } });

function insuranceForm({ redraw }, { year }, profile, ins, onCancel) {
  const child = profile.role !== "parent";
  const tariff = h("select", { "aria-label": "Versicherung" }, h("option", { value: "mb0", selected: ins?.tariff !== "andere" }, "Beispieltarif mit Rückerstattung"), h("option", { value: "andere", selected: ins?.tariff === "andere" }, "gesetzlich oder andere, auch mit Zusatzversicherung"));
  const input = (value, label) => h("input", { inputmode: "decimal", class: "qty", "aria-label": label, value, placeholder: "0,00" });
  const mb0 = ins?.tariff === "mb0" ? ins : null;
  const bonus = input(mb0?.bonus_cents ? euroIn(mb0.bonus_cents) : "", "Beitragsrückerstattung in Euro");
  const flat = input(euroIn(mb0?.flat_cents ?? (child ? MB0.flatChild : MB0.flat)), "Pauschalerstattung in Euro");
  const field = (label, el, hint) => h("label", { class: "field" }, h("span", {}, label), el, hint ? h("small", { class: "quiet" }, hint) : null);
  const more = h("div", { class: "plan-form", hidden: tariff.value !== "mb0" },
    field("Beitragsrückerstattung (€)", bonus, "steht in der jährlichen Vertragsinformation; für 2026 sind es 2 Monatsbeiträge ohne Pflegeversicherung und gesetzlichen Zuschlag"),
    field("Pauschalerstattung (€)", flat, "Beispieltarif mit Rückerstattung: 900 € im Jahr, Kinder und Jugendliche die Hälfte"));
  // Zusatzversicherungen; vom Zahntarif der Zusatzversicherung gibt es genau eine Variante
  const have = ins?.plans ?? [];
  const boxes = Object.entries(ZUSATZ).filter(([id]) => !id.startsWith("vip-")).map(([id, z]) => [id, h("input", { type: "checkbox", checked: have.includes(id) }), z.name]);
  const dental = h("select", { "aria-label": "Zahnzusatzversicherung" }, h("option", { value: "" }, "keine"),
    Object.entries(ZUSATZ).filter(([id]) => id.startsWith("vip-")).map(([id, z]) => h("option", { value: id, selected: have.includes(id) }, z.name.replace("", ""))));
  const kasse = h("select", { "aria-label": "Gesetzliche Krankenkasse" }, h("option", { value: "" }, "andere"), h("option", { value: "barmer", selected: have.includes("barmer") }, "gesetzliche Krankenkasse"));
  const booklet = h("select", { "aria-label": "Bonusheft beim Zahnarzt" }, [["", "nicht lückenlos"], ["bonusheft-5", "mindestens 5 Jahre lückenlos"], ["bonusheft-10", "mindestens 10 Jahre lückenlos"]]
    .map(([v, l]) => h("option", { value: v, selected: !!v && have.includes(v) }, l)));
  const extra = h("div", { class: "plan-form", hidden: tariff.value !== "andere" }, field("Gesetzliche Krankenkasse", kasse), field("Bonusheft beim Zahnarzt", booklet, "bestimmt den Anteil bei Zahnersatz"), h("span", {}, "Zusatzversicherungen"),
    boxes.map(([, box, name]) => h("label", { class: "check" }, box, name)),
    field("Zahnzusatzversicherung", dental, "Smart, Komfort oder Prestige steht auf dem Versicherungsschein"));
  tariff.addEventListener("change", () => { more.hidden = tariff.value !== "mb0"; extra.hidden = !more.hidden; });
  const msg = h("p", { class: "error", hidden: true });
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const b = parseCents(bonus.value) ?? 0, f = parseCents(flat.value) ?? 0;
    if ([b, f].some(Number.isNaN)) { msg.textContent = "Bitte die Beträge prüfen."; msg.hidden = false; return; }
    try {
      await api(`/planning/health/insurance/${profile.id}/${year}`, { method: "PUT", body: { tariff: tariff.value, bonus_cents: b, flat_cents: f,
        plans: tariff.value === "andere" ? [...boxes.filter(([, box]) => box.checked).map(([id]) => id), dental.value, kasse.value, booklet.value].filter(Boolean) : [] } });
      await redraw();
    } catch (err) { msg.textContent = err.message; msg.hidden = false; }
  } }, field(`Versicherung ${profile.name} ab ${year}`, tariff), more, extra, msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

/** Eine Rechnung; x.whole ist die ganze Ausgabe, x.cents und x.refund_cents der Anteil der Person. */
function invoiceLine(ctx, tools, x) {
  const edit = h("div", { hidden: true });
  const art = suggestArt(x);
  const shown = x.art ?? art.art;
  const state = x.refund_cents !== null ? (x.refund_cents === 0 ? "abgelehnt" : x.refund_cents >= x.cents ? "erstattet" : `${euro(x.refund_cents)} erstattet`) : x.submitted ? "eingereicht" : null;
  const info = [de(x.treated_on ?? x.spent_on), needsRx(x) && shown === "ohne" ? "ohne Rezept, nicht einreichbar" : !x.art && x.free && isAid(x) ? "Hilfsmittel" : ARTS[shown], x.total !== x.cents ? `Anteil von ${euro(x.total)}` : null,
    x.positions.length ? `${x.positions.length} Positionen` : null, x.tax ? null : "ohne Haken Steuererklärung"].filter(Boolean).join(" · ");
  return h("div", { class: "item-line tax-line" },
    h("button", { type: "button", class: "expense-tap", onclick: () => {
      edit.hidden = !edit.hidden;
      if (!edit.hidden) edit.replaceChildren(invoiceForm(ctx, tools, x.whole, () => { edit.hidden = true; }));
    } }, h("span", { class: "what" }, x.description || x.category, state ? h("span", { class: "tag refund" }, state) : null), h("strong", { class: "amt" }, euro(x.cents))),
    h("small", { class: "quiet" }, info),
    !x.art && art.other.length ? h("small", { class: "quiet" }, `Enthält Vorsorge und Behandlung. Bitte die Praxis um zwei getrennte Rechnungen, dann kann die Vorsorge eingereicht werden. Behandlung: ${art.other.join(", ")}.`) : null,
    edit);
}

function invoiceForm({ redraw }, tools, x, onCancel) {
  const guess = suggestArt(x);
  const art = h("select", { "aria-label": "Art der Rechnung" }, h("option", { value: "", selected: !x.art }, `Vorschlag: ${ARTS[guess.art]}`),
    Object.entries(ARTS).map(([k, l]) => h("option", { value: k, selected: x.art === k }, l)));
  const treated = dateField(x.treated_on ?? x.spent_on, "Datum der Behandlung");
  const who = whoPick(tools.profiles, x.profile_ids);
  const money = refundFields({ ...x, amount: () => x.cents });
  // Arznei- und Hilfsmittel: statt der Auswahl nur der Haken „auf Rezept“; ohne ihn gibt es nichts einzureichen
  const byRx = needsRx(x) && [null, "rezept", "ohne"].includes(x.art);
  const rx = rxCheck({ checked: x.art === "rezept", onChange: () => { money.el.hidden = byRx && !rx.on; } });
  if (byRx) rx.set(x);
  // Gesetzlich versichert, Zahnarzt: Anteil der Kasse, damit die App die Zusatzversicherung schätzen kann
  const dental = x.free && ["zahnersatz", "zahnbehandlung"].includes(benefitOf(x));
  const kasse = h("input", { inputmode: "decimal", class: "qty", "aria-label": "Anteil der Krankenkasse in Euro", placeholder: "unbekannt", value: euroIn(x.kasse_cents) });
  const msg = h("p", { class: "error", hidden: true });
  const fail = (err) => { msg.textContent = err.message; msg.hidden = false; };
  const read = h("button", { type: "button", class: "btn secondary small", onclick: async () => {
    read.disabled = true;
    msg.hidden = true;
    try {
      const n = await savePositions(x.id, await tools.readReceipt(x.receipt, (p, label) => { read.textContent = `${label} ${Math.round(p * 100)} %`; }));
      if (!n) throw new Error("Keine Positionen gefunden. Am besten klappt es mit der PDF der Praxis oder einem geraden, scharfen Foto.");
      await redraw();
    } catch (err) { fail(err); read.disabled = false; read.textContent = "Positionen auslesen"; }
  } }, x.positions.length ? "Positionen neu auslesen" : "Positionen auslesen");
  const total = x.positions.reduce((s, p) => s + p.cents, 0);
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    try {
      const body = { art: byRx ? (rx.on ? "rezept" : null) : art.value || null, treated_on: treated.iso() || null,
        ...(byRx && !rx.on ? { submitted: false, refund_cents: null } : money.body()) };
      if (dental) {
        body.kasse_cents = parseCents(kasse.value);
        if (Number.isNaN(body.kasse_cents)) throw new Error("Bitte den Anteil der Krankenkasse prüfen.");
      }
      const ids = who.ids();
      // Bei Arzneimitteln folgt der Steuer-Haken dem Haken „auf Rezept“
      const rxChanged = byRx && rx.on !== (x.art === "rezept") && /arzneimittel/i.test(x.category);
      if (rxChanged || JSON.stringify([...ids].sort()) !== JSON.stringify([...x.profile_ids].sort())) {
        await patchExpense(x, { profile_ids: ids, ...(rxChanged ? { tax: rx.on } : {}) });
      }
      await api(`/planning/health/${x.id}`, { method: "PUT", body });
      await redraw();
    } catch (err) { fail(err); }
  } },
    byRx ? rx.el : null, money.el,
    dental ? h("label", { class: "field" }, h("span", {}, "Anteil der Krankenkasse (€)"), kasse, h("small", { class: "quiet" }, "schon von der Rechnung abgezogen, steht dort oder im Heil- und Kostenplan; 0 = zahlt nichts")) : null, who,
    byRx || (x.free && isAid(x)) ? null : h("label", { class: "field" }, h("span", {}, "Art der Rechnung"), art, h("small", { class: "quiet" }, guess.why)),
    h("div", { class: "field" }, h("span", {}, "Datum der Behandlung"), treated, h("small", { class: "quiet" }, "zählt für die Rückerstattung, bei Arzneimitteln der Kauftag")),
    x.positions.length ? h("details", { class: "positions" }, h("summary", {}, `${x.positions.length} Positionen, ${euro(total)}`),
      total !== x.cents ? h("p", { class: "quiet" }, `Die Summe weicht um ${euro(Math.abs(total - x.cents))} von der Rechnung ab. Bitte mit dem Beleg vergleichen.`) : null,
      x.positions.map((p) => h("div", { class: "position" }, h("span", {}, p.code ? h("strong", {}, `${p.code} `) : null, p.text,
        h("small", { class: "quiet" }, [p.date ? de(p.date) : null, p.factor ? `Faktor ${String(p.factor).replace(".", ",")}` : null].filter(Boolean).join(" · "))), h("span", { class: "amt" }, euro(p.cents))))) : null,
    x.receipt ? h("div", { class: "actions left" }, tools.kitchen ? null : read,
      h("button", { type: "button", class: "btn secondary small", onclick: () => tools.showReceipt(x.receipt.url, x.receipt.name, x.receipt.mime) }, "Beleg ansehen"))
      : h("p", { class: "quiet" }, "Kein Beleg in der App. Neue Rechnungen oben als PDF oder Foto hochladen."),
    msg, h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

/** Prüfung für die Steuererklärung: gezahlt im Jahr, minus Erstattung, minus Eigenanteil. Zahlen wie im Reiter „Steuererklärung“. */
function taxBox(data, { input, sim, year }) {
  const list = (data.tax ?? []).filter((e) => e.source === "expense" && e.health && e.kind === "belastung");
  const net = list.reduce((s, e) => s + e.cents, 0);
  const trips = (data.tax ?? []).reduce((s, e) => s + (e.source === "event" && e.kind === "belastung" ? e.cents : 0), 0);
  const row = (label, value, strong = false) => h("div", { class: "item-main" }, h(strong ? "strong" : "span", {}, label), h("strong", { class: "amt" }, value));
  const box = h("details", { class: "item-group", open: true }, h("summary", {}, h("strong", {}, `Prüfung für die Steuererklärung ${year}`)),
    h("div", { class: "item-line" }, row("Selbst getragene Gesundheitskosten", euro(net)), trips ? row("Fahrten zum Arzt", euro(trips)) : null,
      h("small", { class: "quiet" }, `${year} bezahlte Rechnungen mit Haken „Steuererklärung“, ohne Erstattungen. Steht so im Reiter „Steuererklärung“ unter „Außergewöhnliche Belastungen“.`)));
  if (sim) {
    const b = burdenCheck(input);
    const gain = sim.refund - simulate({ ...input, people: input.people.map((p) => ({ ...p, belastung: 0 })) }).refund;
    const full = (eur) => `${Math.round(eur).toLocaleString("de-DE")} €`;
    box.append(h("div", { class: "item-line" }, row("Außergewöhnliche Belastungen zusammen", full(b.total)), row("Zumutbarer Eigenanteil", `ca. ${full(b.own)}`),
      row("Davon wirkt sich aus", `ca. ${full(b.counts)}`, true), row("Weniger Steuer dadurch", `ca. ${full(gain)}`),
      b.counts > 0 ? null : h("small", { class: "quiet" }, `Bis zum Eigenanteil fehlen ca. ${full(b.own - b.total)}, vorher bringen die Kosten keine Steuerersparnis.`)));
  }
  box.append(h("details", { class: "sim-notes" }, h("summary", {}, "Was die App annimmt"),
    h("p", { class: "quiet" }, "Arznei- und Hilfsmittel zahlt die Versicherung nur auf Rezept. Eine eingereichte Behandlung oder ein eingereichtes Rezept kostet laut Tarif die ganze Rückerstattung dieser Person für das Jahr. Vorsorge aus dem Verzeichnis im Bedingungsheft (auch U10 und J1, aber nicht U11 und J2), Schutzimpfungen und Zahnreinigung kosten sie nicht. Alter und Abstände der Vorsorge prüft die App nicht. "
      + "Erwartet wird die volle Erstattung, bei Zahnersatz und Kieferorthopädie 90 %. Höchstbeträge prüft die App nicht (Brillen 600 € in 24 Monaten, Heilpraktiker 2.000 € im Jahr, Zahnarzt in den ersten drei Kalenderjahren 1.000, 2.000 und 3.000 €); dann unter „erstattet“ den echten Betrag eintragen. "
      + "Die Rückerstattung senkt die abziehbaren Beiträge, deshalb zieht die App dafür Steuer ab. Voraussetzung für die Rückerstattung: das ganze Jahr versichert, Beiträge bis 31. Januar bezahlt und bis 1. Juli des Folgejahres nicht gekündigt. "
      + "Ob das Finanzamt Kosten anerkennt, die ihr freiwillig nicht einreicht, hat der Bundesfinanzhof offengelassen. Deshalb rechnet die Empfehlung keinen Steuervorteil dafür ein. Schätzung der App, keine Steuer- oder Versicherungsberatung.")));
  return box;
}
