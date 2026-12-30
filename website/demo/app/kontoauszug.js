// Ausgaben: Kontoauszug oder Kreditkartenabrechnung als PDF einlesen → Buchungen prüfen → als Ausgaben übernehmen.
// Jede noch nicht erfasste Ausgabe wird einzeln gefragt, danach folgt die Liste zum Bestätigen.
// Die PDF wird nur im Browser gelesen (statement.js) und nicht gespeichert; zum Server gehen nur die Buchungen.

import { h, api, euro, dateDe, whoPick, taxCheck } from "./ui.js";
import { isPdf, openPdf, renderPdfPage, recognize, knownStore, MAX_PDF_BYTES } from "./receipt.js";
import { readStatement } from "./statement.js";

// Zusätzlich zu den Geschäften der Kassenzettel: Stichwort → mögliche Namen der Kategorie (die erste vorhandene gilt)
const HINTS = [
  [/\b(aral|shell|esso|jet|avia|agip|omv|tankstelle|totalenergies)\b/i, ["Tanken", "Auto", "Mobilität", "Fahrzeug"]],
  [/\b(db vertrieb|deutsche bahn|mvv|mvg|bvg|hvv|flixbus|deutschlandticket)\b/i, ["Mobilität", "Fahrkarten", "Auto"]],
  [/\b(thalia|hugendubel|kino|cinemaxx|zoo|tierpark|wildpark|spielplatz|freizeitpark|europa-?park|schwimmbad|freibad|therme|museum|eventim)\b/i, ["Freizeit"]],
  [/\b(zalando|about you|deichmann|kik|takko|primark|h&m|c&a|ernsting'?s|esprit|s\.oliver)\b/i, ["Kleidung"]],
  [/\b(rossmann|dm-drogerie|müller drogerie)\b/i, ["Drogerie", "Gesundheit"]],
  [/\b(ikea|bauhaus|obi|hornbach|toom|dehner)\b/i, ["Haushalt", "Wohnen"]],
  [/\b(lieferando|mcdonald'?s?|burger king|restaurant|pizzeria|gasthof|wirtshaus|biergarten|café|cafe|bistro|grill|imbiss)\b/i, ["Essen gehen", "Restaurant", "Freizeit"]],
  [/\b(b(ae|ä)ckerei|getr(ae|ä)nke|metzgerei|hipp)(?!\p{L})/iu, ["Lebensmittel"]],
  [/\b(booking\.com|airbnb|hotel|hostel|lufthansa|ryanair|eurowings)\b/i, ["Urlaub", "Reisen", "Reise", "Freizeit"]],
  [/\b(entgelt|kontoführung|zinsen)\b/i, ["Bank", "Gebühren", "Sonstiges"]],
];
// Lastschriften und Überweisungen vom Girokonto kommen oft jeden Monat wieder, mit leicht anderem Betrag. Einkäufe (Karte, Amazon) nicht.
const recurs = (t, read) => !read.card && ["Lastschrift", "Überweisung", "Dauerauftrag", "Kreditrate", "Entgelt"].includes(t.kind) && !/^amazon/i.test(t.title);
const FALLBACK = ["Sonstiges", "Sonstige", "Divers", "Allgemein"];
// Auf dem Girokonto: der Einzug der Kreditkartenabrechnung. Die Einkäufe kommen einzeln aus der Abrechnung.
const CARD_BILL = /kreditkarten?-?\s?(abrechnung|saldo|ausgleich|ums[aä]tz)|ausgleich kreditkart|kartenabrechnung|(master|mlp|visa)[ -]?card.{0,30}abrechnung/i;
// Antworten auf die Fragen, bis sie übernommen oder verworfen sind (falls die App dazwischen neu lädt)
const DRAFT = "fd-auszug";
const readDraft = () => { try { return JSON.parse(localStorage.getItem(DRAFT)) || {}; } catch { return {}; } };
const writeDraft = (d) => { try { localStorage.setItem(DRAFT, JSON.stringify(d)); } catch { /* ohne Speicher geht es auch */ } };
const dropDraft = () => { try { localStorage.removeItem(DRAFT); } catch { /* egal */ } };

function guessCategory(t, categories) {
  const byStore = knownStore(`${t.title} ${t.text}`, categories);
  if (byStore?.category_id) return byStore.category_id;
  const find = (names) => names.map((n) => categories.find((c) => c.name.toLowerCase() === n.toLowerCase())).find(Boolean);
  for (const [re, names] of HINTS) {
    if (re.test(`${t.title} ${t.text}`)) {
      const c = find(names);
      if (c) return c.id;
    }
  }
  return null;
}

const dayDe = (iso) => dateDe(new Date(`${iso}T12:00`));
const shortDe = (iso) => dayDe(iso).slice(0, 6);
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

/**
 * Bereich „🏦 Kontoauszug einlesen“ in den Ausgaben.
 * @param categories  Kategorien der Ausgaben
 * @param onImported  ({added, skipped, month}) nach dem Übernehmen
 * @param profiles    Personen für die Kästchen „Für:“
 * @param demo        nur Webseiten-Demo: liefert statt einer PDF einen fertig gelesenen Beispiel-Auszug
 */
export function statementBox(categories, onImported, { demo = null, profiles = [] } = {}) {
  const box = h("div", { class: "statement" });
  const file = h("input", { type: "file", accept: "application/pdf,.pdf", hidden: true, "aria-label": "Kontoauszug oder Kreditkartenabrechnung als PDF" });
  const msg = h("p", { class: "error", hidden: true });
  const fail = (text) => { msg.textContent = text; msg.hidden = false; };
  const start = h("div", { class: "statement-start" },
    h("button", { type: "button", class: "btn secondary", onclick: async () => {
      if (demo) return show(await demo());
      file.click();
    } }, "🏦 Kontoauszug (PDF) einlesen"),
    demo ? null : h("button", { type: "button", class: "btn secondary", onclick: () => file.click() }, "💳 Kreditkartenabrechnung (PDF) einlesen"),
    h("span", { class: "quiet" }, "Ausgaben des Zeitraums auf einmal übernehmen"));
  const reset = () => { file.value = ""; box.replaceChildren(start, msg, file); };

  file.addEventListener("change", async () => {
    const f = file.files?.[0];
    if (!f) return;
    msg.hidden = true;
    if (!isPdf(f)) { file.value = ""; return fail("Bitte den Kontoauszug oder die Kreditkartenabrechnung als PDF wählen (aus dem Online-Banking heruntergeladen)."); }
    if (f.size > MAX_PDF_BYTES) { file.value = ""; return fail("Die PDF-Datei ist größer als 20 MB. Bitte eine kleinere Datei wählen."); }
    const bar = h("progress", { max: 1, value: 0 });
    const status = h("span", { class: "quiet" }, "PDF wird geöffnet …");
    box.replaceChildren(h("div", { class: "receipt-progress" },
      h("div", { class: "receipt-thumb pdf-thumb", "aria-hidden": "true" }, "🏦", h("small", {}, "PDF")), h("div", {}, status, bar)));
    try {
      const read = await readStatement(f, { openPdf, renderPdfPage, recognize }, (p, label) => { bar.value = p; status.textContent = `${label} ${Math.round(p * 100)} %`; });
      await show(read);
    } catch (err) {
      reset();
      fail(err?.name === "PasswordException"
        ? "Die PDF ist mit einem Kennwort geschützt. Bitte im Online-Banking ohne Kennwort herunterladen."
        : `Die PDF ließ sich nicht lesen (${err.message}).`);
    }
  });

  const show = async (read) => {
    const debits = read.transactions.filter((t) => t.debit);
    const credits = read.transactions.filter((t) => !t.debit);
    if (!read.transactions.length) {
      reset();
      return fail("In dieser PDF habe ich keine Buchungen gefunden. Ist es ein Kontoauszug oder eine Kreditkartenabrechnung (nicht eine Umsatzübersicht als Bild)?");
    }
    let checks = { rows: [] };
    try {
      checks = debits.length ? await api("/budget/statement/check", { method: "POST", body: { rows: debits.map(payload), card: !!read.card, issuer: read.issuer } }) : checks;
    } catch (err) {
      reset();
      return fail(`Prüfen hat nicht geklappt (${err.message}).`);
    }
    box.replaceChildren(review(read, debits, credits, checks.rows));
  };

  const payload = (t) => ({ date: t.date, amount_cents: t.amount_cents, title: t.title, text: t.text, key: t.key });

  const review = (read, debits, credits, checks) => {
    const doc = read.card ? "Kreditkartenabrechnung" : "Kontoauszug";
    const lines = debits.map((t, i) => {
      const c = checks[i] || {};
      const why = c.imported ? "imported" : c.duplicate ? "duplicate" : t.kind === "Eigenes Konto" ? "own"
        : c.declined ? "declined" : c.fixed ? "fixed" : t.kind === "Bargeld" ? "cash" : t.kind === "Kreditrate" ? "loan" : !read.card && CARD_BILL.test(t.text) ? "cardbill" : "";
      const catId = c.category_id ?? guessCategory(t, categories);
      return { t, c, why, catId };
    });
    const missing = lines.filter((l) => !l.catId && !l.why).length;
    const bulk = h("select", { "aria-label": "Kategorie für Ausgaben ohne Vorschlag", onchange: () => {
      for (const l of lines) if (!l.select.value && bulk.value) { l.select.value = bulk.value; l.select.classList.remove("unsure"); l.showTax(); }
      update();
    } }, h("option", { value: "" }, "wählen …"), categories.map((cat) => h("option", { value: cat.id }, cat.name)));
    // „Für:“ oben gilt für alle Zeilen, danach je Zeile änderbar
    const bulkWho = profiles.length ? whoPick(profiles, [], { onChange: () => { for (const l of lines) if (!l.answered) l.who.set(bulkWho.ids()); } }) : null;
    const sum = h("strong");
    const count = h("span", { class: "quiet" });
    const go = h("button", { class: "btn" }, "Übernehmen");
    const err = h("p", { class: "error", hidden: true });
    // Ausdrücklich mit „Nein“ beantwortet und danach nicht doch angehakt: merkt sich der Server
    const noes = () => lines.filter((l) => l.answered && l.no && !l.box.checked);
    const update = () => {
      const chosen = lines.filter((l) => l.box.checked);
      sum.textContent = euro(chosen.reduce((s, l) => s + l.t.amount_cents, 0));
      count.textContent = ` · ${plural(chosen.length, "Ausgabe", "Ausgaben")} ausgewählt`;
      go.disabled = !chosen.length && !noes().length;
      go.textContent = chosen.length ? `${plural(chosen.length, "Ausgabe", "Ausgaben")} übernehmen` : noes().length ? "Fertig, „Nein“ merken" : "Übernehmen";
    };
    const NOTE = {
      imported: () => "schon übernommen",
      duplicate: (l) => `schon erfasst: ${l.c.duplicate.description || "Ausgabe"} vom ${shortDe(l.c.duplicate.spent_on)}`,
      fixed: (l) => l.c.fixed.by === "zinsen" ? `Zinsen: ${l.c.fixed.sure ? "stecken schon" : "stecken vielleicht schon"} in „${l.c.fixed.name}“ (Budgetplanung)` : `${l.c.fixed.sure ? "Fixkosten" : "Vielleicht Fixkosten"} der Budgetplanung: ${l.c.fixed.name}`,
      cash: () => "Bargeld: die Einkäufe damit besser per Kassenzettel erfassen",
      own: () => "Umbuchung an dich selbst, keine Ausgabe",
      loan: () => "Kreditrate: zählt schon, wenn der Kredit in der Budgetplanung steht",
      declined: () => "Schon einmal „Nein“ gesagt. Anhaken, um sie doch zu übernehmen",
      cardbill: () => "Kreditkartenabrechnung: die Einkäufe besser einzeln aus der Abrechnung (PDF) übernehmen",
    };
    for (const l of lines) {
      l.box = h("input", { type: "checkbox", checked: !l.why, disabled: l.why === "imported", "aria-label": `${l.t.title} übernehmen`, onchange: update });
      l.title = h("input", { value: l.t.title, "aria-label": "Wofür?", maxlength: 200, class: "statement-title" });
      l.select = h("select", { "aria-label": `Kategorie für ${l.t.title}`, class: l.catId || l.why ? "" : "unsure", onchange: () => l.select.classList.toggle("unsure", !l.select.value) },
        h("option", { value: "" }, "Kategorie …"), categories.map((cat) => h("option", { value: cat.id, selected: cat.id === l.catId }, cat.name)));
      // Steuer-Haken nur bei Kategorien mit Vorbelegung (Arzneimittel, medizinische Leistungen), dort abwählbar
      l.tax = taxCheck(l.select, categories);
      l.taxLabel = h("label", { class: "check tax-check", hidden: !l.tax.offered() }, l.tax, "Steuererklärung");
      l.showTax = () => { l.tax.sync(); l.taxLabel.hidden = !l.tax.offered(); };
      l.select.addEventListener("change", l.showTax);
      l.who = whoPick(profiles, [], { compact: true });
      l.row = h("div", { class: `statement-row ${l.why ? "statement-skip" : ""}` },
        l.box,
        h("div", { class: "statement-main" },
          h("div", { class: "statement-line" }, h("span", { class: "quiet statement-date" }, shortDe(l.t.date)), l.title, h("strong", { class: "amt" }, euro(l.t.amount_cents))),
          h("div", { class: "statement-line" }, l.select,
            h("span", { class: "quiet statement-kind", title: l.t.text }, l.t.kind || "Buchung")),
          l.taxLabel,
          profiles.length ? l.who : null,
          l.why ? h("p", { class: `statement-why ${l.why}` }, NOTE[l.why](l)) : null));
    }
    // Alles fragen, was noch nicht erfasst ist; unsichere Fälle (Bargeld, vielleicht Fixkosten) mit Hinweis.
    // Klare Fixkosten vom Girokonto stehen schon in der Budgetplanung, der Einzug der Kreditkarte in deren Abrechnung.
    const known = (l) => ["imported", "duplicate", "cardbill", "own", "declined"].includes(l.why)
      || (l.why === "fixed" && l.c.fixed.sure && (!read.card || l.c.fixed.by === "zinsen"));
    const fresh = lines.filter((l) => !known(l));
    const skipped = lines.filter(known);
    const save = async (ev) => {
      ev.preventDefault();
      err.hidden = true;
      const chosen = lines.filter((l) => l.box.checked);
      const noCat = chosen.filter((l) => !l.select.value);
      if (noCat.length) {
        noCat.forEach((l) => l.select.classList.add("unsure"));
        noCat[0].select.focus();
        err.textContent = `Bitte für ${plural(noCat.length, "Ausgabe", "Ausgaben")} eine Kategorie wählen (oder oben „Ohne Vorschlag“ setzen).`;
        err.hidden = false;
        return;
      }
      go.disabled = true;
      try {
        const res = await api("/budget/statement/import", { method: "POST", body: { rows: chosen.map((l) => ({
          ...payload(l.t), title: l.title.value.trim() || l.t.title, name: l.t.title, category_id: Number(l.select.value), tax: l.tax.checked, profile_ids: l.who.ids() })),
        declined: noes().map((l) => ({ ...payload(l.t), recurring: recurs(l.t, read) })) } });
        // Monat mit den meisten übernommenen Ausgaben zeigen
        const months = {};
        for (const l of chosen) months[l.t.date.slice(0, 7)] = (months[l.t.date.slice(0, 7)] || 0) + 1;
        const month = Object.entries(months).sort((a, b) => b[1] - a[1])[0]?.[0] ?? null;
        dropDraft();
        reset();
        await onImported({ ...res, month, card: !!read.card });
      } catch (e) {
        err.textContent = e.message; err.hidden = false; go.disabled = false;
      }
    };
    const period = read.period
      ? `${dayDe(read.period.from)} bis ${dayDe(read.period.to)}${read.period.guessed ? " (aus den Buchungen)" : ""}`
      : "Zeitraum unbekannt";
    const discard = () => { dropDraft(); reset(); };
    const head = () => h("div", { class: "receipt-head" },
        h("div", { class: "receipt-thumb pdf-thumb", "aria-hidden": "true" }, read.card ? "💳" : "🏦", h("small", {}, "PDF")),
        h("div", {},
          h("strong", {}, `${doc} ${period}`),
          h("p", { class: "quiet" }, `${plural(read.transactions.length, "Buchung", "Buchungen")}: ${plural(debits.length, "Ausgabe", "Ausgaben")}, ${plural(credits.length, "Eingang", "Eingänge")}.`
            + (read.truncated ? ` Nur die ersten Seiten von ${read.pages} gelesen.` : "")),
          read.total ? h("p", { class: read.total.ok ? "quiet" : "error" }, read.total.ok
            ? `✅ Vollständig gelesen: Die Buchungen ergeben genau den neuen Saldo von ${euro(read.total.cents)}.`
            : `⚠️ Die gelesenen Buchungen ergeben nicht den neuen Saldo von ${euro(read.total.cents)}. Bitte mit der Abrechnung vergleichen.`) : null));
    const form = h("form", { class: "receipt-review statement-review", onsubmit: save },
      head(),
      debits.length ? (fresh.length ? null : h("p", {}, "Keine neuen Ausgaben: alles schon erfasst, mit „Nein“ beantwortet, Fixkosten oder Umbuchungen.")) : h("p", {}, "Keine Ausgaben in dieser PDF."),
      missing ? h("label", { class: "field statement-bulk" }, h("span", {}, "Ohne Vorschlag"), bulk) : null,
      bulkWho ? h("div", { class: "statement-bulk" }, bulkWho, h("p", { class: "quiet" }, "Oben anhaken gilt für alle Buchungen, darunter je Buchung änderbar. Ohne Haken: ganze Familie.")) : null,
      fresh.length ? h("p", { class: "quiet" }, "Name und Kategorie lassen sich vor dem Übernehmen ändern.") : null,
      fresh.length ? h("div", { class: "statement-list" }, fresh.map((l) => l.row)) : null,
      skipped.length ? h("details", { class: "statement-skipped", open: !fresh.length },
        h("summary", {}, `${plural(skipped.length, "Buchung", "Buchungen")} ${read.card ? "schon erfasst, „Nein“ oder keine Ausgabe" : "schon erfasst, „Nein“, Fixkosten oder Umbuchung"}`),
        read.card ? null : h("p", { class: "quiet" }, "Fixkosten wie Miete, Versicherungen und Kreditraten stehen schon in der Budgetplanung; dort würden sie sonst doppelt zählen. Bei Bedarf trotzdem anhaken."),
        h("div", { class: "statement-list" }, skipped.map((l) => l.row))) : null,
      credits.length ? h("details", { class: "statement-credits" },
        h("summary", { class: "quiet" }, `${plural(credits.length, "Eingang", "Eingänge")} (werden nicht übernommen)`),
        h("div", { class: "statement-list" }, credits.map((t) => h("div", { class: "statement-credit" },
          h("span", { class: "quiet statement-date" }, shortDe(t.date)), h("span", {}, t.title), h("strong", { class: "amt" }, `+${euro(t.amount_cents)}`))))) : null,
      h("p", { class: "quiet" }, "🔒 Die PDF wird nur auf diesem Gerät gelesen und nicht gespeichert; übernommen werden nur die ausgewählten Ausgaben. Dieselbe PDF ein zweites Mal ergibt keine doppelten Einträge."),
      err,
      h("div", { class: "statement-bar" }, h("div", {}, sum, count),
        h("div", { class: "actions left" }, go, h("button", { type: "button", class: "btn secondary", onclick: discard }, "Verwerfen"))));
    update();
    return fresh.length ? questions({ head, asked: fresh, form, update, discard }) : form;
  };

  /** Eine Ausgabe nach der anderen fragen, am Ende die Liste (form) zum Bestätigen. */
  const questions = ({ head, asked, form, update, discard }) => {
    const draft = readDraft();
    const answer = (l, yes) => {
      l.answered = true;
      l.no = !yes;
      l.box.checked = yes;
      draft[l.t.key] = { yes, title: l.title.value, cat: l.select.value, tax: l.tax.checked, who: l.who.ids() };
      writeDraft(draft);
      update();
    };
    for (const l of asked) {
      l.main = l.row.querySelector(".statement-main");
      const d = draft[l.t.key];
      if (!d) continue;
      l.answered = true;
      l.no = !d.yes;
      l.box.checked = d.yes;
      l.title.value = d.title;
      l.select.value = d.cat;
      l.select.classList.toggle("unsure", d.yes && !l.select.value);
      l.showTax();
      l.tax.checked = d.tax;
      l.who.set(d.who ?? []);
    }
    update();
    const view = h("div");
    // Die Felder einer Buchung gibt es nur einmal: für die Frage herausnehmen, danach zurück in die Liste
    const putBack = () => { for (const l of asked) if (l.main.parentNode !== l.row) l.row.append(l.main); };
    const showList = () => { putBack(); if (asked.every((l) => l.answered)) form.querySelectorAll(".statement-bulk").forEach((el) => { el.hidden = true; }); view.replaceChildren(form); view.scrollIntoView({ block: "start" }); };
    const next = (i) => {
      const n = asked.findIndex((l, k) => k >= i && !l.answered);
      if (n < 0) showList(); else ask(n);
    };
    const ask = (i) => {
      putBack();
      const l = asked[i];
      const err = h("p", { class: "error", hidden: true });
      const yes = (ev) => {
        ev.preventDefault();
        if (!l.select.value) {
          l.select.classList.add("unsure");
          l.select.focus();
          err.textContent = "Bitte noch eine Kategorie wählen.";
          err.hidden = false;
          return;
        }
        answer(l, true);
        // Gleicher Händler weiter hinten: die gewählte Kategorie vorschlagen
        for (const o of asked) {
          if (!o.answered && o.t.title === l.t.title) { o.select.value = l.select.value; o.select.classList.remove("unsure"); o.showTax(); }
        }
        next(i + 1);
      };
      const day = new Date(`${l.t.date}T12:00`).toLocaleDateString("de-DE", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
      view.replaceChildren(h("form", { class: "receipt-review statement-review statement-ask", onsubmit: yes },
        i === 0 ? head() : null,
        h("div", {},
          h("p", { class: "quiet" }, `Ausgabe ${i + 1} von ${asked.length} · ${day}`),
          h("progress", { max: asked.length, value: i, "aria-label": "Fortschritt" })),
        h("strong", {}, "Als Ausgabe übernehmen?"),
        l.main,
        h("p", { class: "quiet" }, `Auf dem Auszug: ${l.t.text}`),
        err,
        h("div", { class: "statement-answer" },
          h("button", { type: "button", class: "btn secondary", onclick: () => { answer(l, false); next(i + 1); } }, "Nein"),
          h("button", { class: "btn" }, "Ja")),
        h("p", { class: "quiet" }, "Ein „Nein“ merkt sich die App für die nächsten Monate."),
        h("div", { class: "actions left" },
          i > 0 ? h("button", { type: "button", class: "btn secondary small", onclick: () => ask(i - 1) }, "‹ Zurück") : null,
          h("button", { type: "button", class: "btn secondary small", onclick: showList }, "Alle als Liste"),
          h("button", { type: "button", class: "btn secondary small", onclick: discard }, "Verwerfen"))));
    };
    next(0);
    return view;
  };

  reset();
  return box;
}
