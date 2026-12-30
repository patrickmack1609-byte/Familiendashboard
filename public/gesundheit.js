// Budgetplanung → Reiter „Gesundheit“: Arzt- und Apothekenrechnungen je Person, was die Versicherung erstattet hat, ob Einreichen
// oder die Rückerstattung mehr bringt, und was davon in der Steuererklärung zählt. Gerechnet wird in gesundheit-regeln.js.

import { h, api, euro, dateDe, dateField, whoPick } from "./ui.js";
import { stackedColumns } from "./charts.js";
import { incomeTax, simulate, burdenCheck } from "./steuer.js";
import { ARTS, MB0, needsRx, parsePositions, suggestArt, artOf, bonusOf, shareOf, advise } from "./gesundheit-regeln.js";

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
export function rxCheck({ checked = false, onChange = () => {} } = {}) {
  const box = h("input", { type: "checkbox", checked, onchange: () => onChange() });
  const el = h("label", { class: "check rx-check" }, box, "auf Rezept");
  return { el, get on() { return !el.hidden && box.checked; }, get shown() { return !el.hidden; }, set(x) { el.hidden = !needsRx(x); onChange(); } };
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
 * readReceipt(receipt, onProgress) → Text, showReceipt(url, name, mime), kitchen
 */
export function healthView(root, ctx, tools) {
  const { data } = ctx;
  const { tile, year } = tools;
  const { invoices, insurance } = data.health;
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
    total: x.cents, cents: shareOf(x.cents, x.profile_ids, profile.id), refund_cents: shareOf(x.refund_cents, x.profile_ids, profile.id), whole: x })) }));
  const nobody = invoices.filter((x) => !x.profile_ids.length);
  const cols = [...people.filter((p) => p.list.length).map((p) => [p.profile.name, p.list]), ...(nobody.length ? [["Offen", nobody]] : [])];
  if (cols.length) {
    root.append(stackedColumns({ title: `Von der Versicherung erstattet ${year}`, note: "je Person, Rechnungen für mehrere Personen gleich geteilt", labels: cols.map(([n]) => n),
      stacks: [[["Erstattet", "s3", refund], ["Eingereicht, noch offen", "s4", pending], ["Selbst getragen", "s2", own]]
        .map(([name, cls, fn]) => ({ name, cls, values: cols.map(([, list]) => sum(list, fn)) }))] }));
  }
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
  root.append(taxBox(data, tools));
}

/** Mehr Einkommensteuer, wenn eine Rückerstattung die abziehbaren Beiträge senkt (vorsichtig: in voller Höhe). */
function bonusTax(tools) {
  const part = tools.sim && [...tools.sim.parts].sort((a, b) => b.taxable - a.taxable)[0];
  if (!part) return () => 0;
  const n = part.ids.length === 2 ? 2 : 1;
  const tax = (x) => n * incomeTax(tools.year, x / n);
  return (cents) => Math.round((tax(part.taxable + cents / 100) - tax(part.taxable)) * 100);
}

function adviceBox(ctx, tools, profile, list, ins, over) {
  const form = h("div", { hidden: true });
  const edit = (label, cls = "btn secondary small") => h("button", { type: "button", class: cls, onclick: () => {
    form.hidden = !form.hidden;
    if (!form.hidden) form.replaceChildren(insuranceForm(ctx, tools, profile, ins, () => { form.hidden = true; }));
  } }, label);
  if (!ins) return h("div", { class: "advice" }, h("p", { class: "quiet" }, "Für die Prüfung fehlt noch die Versicherung."), edit("Versicherung eintragen", "btn small"), form);
  if (ins.tariff !== "mb0") return h("div", { class: "advice" }, h("p", { class: "quiet" }, "Andere Versicherung: keine Prüfung der Rückerstattung."), edit("Versicherung ändern"), form);
  const r = advise({ invoices: list, bonus: bonusOf(ins), taxCost: bonusTax(tools) });
  const names = (items) => items.map((x) => x.description || x.category).join(", ");
  const head = { angaben: "Monatsbeitrag fehlt noch", leer: "Rückerstattung ist sicher", behalten: over ? "Nicht einreichen, Rückerstattung nehmen" : "Noch nicht einreichen, Rechnungen sammeln",
    einreichen: "Alles einreichen", verloren: "Alles einreichen" }[r.verdict];
  const why = {
    angaben: "Mit dem Monatsbeitrag rechnet die App aus, ab wann sich Einreichen lohnt.",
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

function insuranceForm({ redraw }, { year }, profile, ins, onCancel) {
  const child = profile.role !== "parent";
  const tariff = h("select", { "aria-label": "Versicherung" }, h("option", { value: "mb0", selected: ins?.tariff !== "andere" }, "ARAG MedBest 0"), h("option", { value: "andere", selected: ins?.tariff === "andere" }, "andere oder gesetzlich"));
  const input = (value, label) => h("input", { inputmode: "decimal", class: "qty", "aria-label": label, value, placeholder: "0,00" });
  const mb0 = ins?.tariff === "mb0" ? ins : null;
  const monthly = input(mb0?.monthly_cents ? euroIn(mb0.monthly_cents) : "", "Monatsbeitrag in Euro");
  const months = input(String(mb0?.months ?? MB0.months).replace(".", ","), "Anzahl Monatsbeiträge");
  const flat = input(euroIn(mb0?.flat_cents ?? (child ? MB0.flatChild : MB0.flat)), "Pauschalerstattung in Euro");
  const field = (label, el, hint) => h("label", { class: "field" }, h("span", {}, label), el, hint ? h("small", { class: "quiet" }, hint) : null);
  const more = h("div", { class: "plan-form", hidden: tariff.value !== "mb0" },
    field("Monatsbeitrag Krankenversicherung (€)", monthly, "nur MedBest 0, ohne Pflegeversicherung und ohne gesetzlichen Zuschlag (steht auf dem Versicherungsschein oder der Beitragsmitteilung)"),
    field("Beitragsrückerstattung in Monatsbeiträgen", months, "ARAG für 2025 und 2026: 2; wird jedes Jahr neu festgelegt"),
    field("Pauschalerstattung (€)", flat, "ARAG MedBest 0: 900 € im Jahr, Kinder und Jugendliche die Hälfte"));
  tariff.addEventListener("change", () => { more.hidden = tariff.value !== "mb0"; });
  const msg = h("p", { class: "error", hidden: true });
  return h("form", { class: "receipt-review plan-form", onsubmit: async (ev) => {
    ev.preventDefault();
    const m = parseCents(monthly.value) ?? 0, f = parseCents(flat.value) ?? 0, n = Number(months.value.replace(",", ".") || 0);
    if ([m, f, n].some(Number.isNaN)) { msg.textContent = "Bitte die Beträge prüfen."; msg.hidden = false; return; }
    try {
      await api(`/planning/health/insurance/${profile.id}/${year}`, { method: "PUT", body: { tariff: tariff.value, monthly_cents: m, months: n, flat_cents: f } });
      await redraw();
    } catch (err) { msg.textContent = err.message; msg.hidden = false; }
  } }, field(`Versicherung ${profile.name} ab ${year}`, tariff), more, msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, "Speichern"), h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

/** Eine Rechnung; x.whole ist die ganze Ausgabe, x.cents und x.refund_cents der Anteil der Person. */
function invoiceLine(ctx, tools, x) {
  const edit = h("div", { hidden: true });
  const art = suggestArt(x);
  const shown = x.art ?? art.art;
  const state = x.refund_cents !== null ? (x.refund_cents === 0 ? "abgelehnt" : x.refund_cents >= x.cents ? "erstattet" : `${euro(x.refund_cents)} erstattet`) : x.submitted ? "eingereicht" : null;
  const info = [de(x.treated_on ?? x.spent_on), needsRx(x) && shown === "ohne" ? "ohne Rezept, nicht einreichbar" : ARTS[shown], x.total !== x.cents ? `Anteil von ${euro(x.total)}` : null,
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
      const ids = who.ids();
      if (JSON.stringify([...ids].sort()) !== JSON.stringify([...x.profile_ids].sort())) {
        await api(`/budget/expenses/${x.id}`, { method: "PATCH", body: { category_id: x.category_id, amount_cents: x.cents, description: x.description, spent_on: x.spent_on, tax: x.tax, profile_ids: ids } });
      }
      await api(`/planning/health/${x.id}`, { method: "PUT", body });
      await redraw();
    } catch (err) { fail(err); }
  } },
    byRx ? rx.el : null, money.el, who,
    byRx ? null : h("label", { class: "field" }, h("span", {}, "Art der Rechnung"), art, h("small", { class: "quiet" }, guess.why)),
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
  const row = (label, value, strong = false) => h("div", { class: "item-main" }, h(strong ? "strong" : "span", {}, label), h("strong", { class: "amt" }, value));
  const box = h("details", { class: "item-group", open: true }, h("summary", {}, h("strong", {}, `Prüfung für die Steuererklärung ${year}`)),
    h("div", { class: "item-line" }, row("Selbst getragene Gesundheitskosten", euro(net)),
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
    h("p", { class: "quiet" }, "Arznei- und Hilfsmittel zahlt die Versicherung nur auf Rezept. Eine eingereichte Behandlung oder ein eingereichtes Rezept kostet laut ARAG die ganze Rückerstattung dieser Person für das Jahr. Vorsorge aus dem Verzeichnis im Bedingungsheft (auch U10 und J1, aber nicht U11 und J2), Schutzimpfungen und Zahnreinigung kosten sie nicht. Alter und Abstände der Vorsorge prüft die App nicht. "
      + "Erwartet wird die volle Erstattung, bei Zahnersatz und Kieferorthopädie 90 %. Höchstbeträge prüft die App nicht (Brillen 600 € in 24 Monaten, Heilpraktiker 2.000 € im Jahr, Zahnarzt in den ersten drei Kalenderjahren 1.000, 2.000 und 3.000 €); dann unter „erstattet“ den echten Betrag eintragen. "
      + "Die Rückerstattung senkt die abziehbaren Beiträge, deshalb zieht die App dafür Steuer ab. Voraussetzung für die Rückerstattung: das ganze Jahr versichert, Beiträge bis 31. Januar bezahlt und bis 1. Juli des Folgejahres nicht gekündigt. "
      + "Ob das Finanzamt Kosten anerkennt, die ihr freiwillig nicht einreicht, hat der Bundesfinanzhof offengelassen. Deshalb rechnet die Empfehlung keinen Steuervorteil dafür ein. Schätzung der App, keine Steuer- oder Versicherungsberatung.")));
  return box;
}
