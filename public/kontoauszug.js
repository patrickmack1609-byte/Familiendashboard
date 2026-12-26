// Ausgaben: Kontoauszug als PDF einlesen → Buchungen prüfen → als Ausgaben übernehmen.
// Die PDF wird nur im Browser gelesen (statement.js) und nicht gespeichert; zum Server gehen nur die Buchungen.

import { h, api, euro, dateDe, whoPick, taxCheck } from "./ui.js";
import { isPdf, openPdf, renderPdfPage, recognize, knownStore, MAX_PDF_BYTES } from "./receipt.js";
import { readStatement } from "./statement.js";

// Zusätzlich zu den Geschäften der Kassenzettel: Stichwort → mögliche Namen der Kategorie (die erste vorhandene gilt)
const HINTS = [
  [/\b(aral|shell|esso|jet|avia|agip|omv|tankstelle|totalenergies)\b/i, ["Tanken", "Auto", "Mobilität", "Fahrzeug"]],
  [/\b(db vertrieb|deutsche bahn|mvv|mvg|bvg|hvv|flixbus|deutschlandticket)\b/i, ["Mobilität", "Fahrkarten", "Auto"]],
  [/\b(thalia|hugendubel|kino|cinemaxx|zoo|tierpark|schwimmbad|freibad|therme|museum|eventim)\b/i, ["Freizeit"]],
  [/\b(zalando|about you|deichmann|kik|takko|primark|h&m|c&a|esprit|s\.oliver)\b/i, ["Kleidung"]],
  [/\b(apotheke|rossmann|dm-drogerie|müller drogerie)\b/i, ["Drogerie", "Gesundheit"]],
  [/\b(ikea|bauhaus|obi|hornbach|toom|dehner)\b/i, ["Haushalt", "Wohnen"]],
  [/\b(lieferando|mcdonald|burger king|restaurant|pizzeria|gasthof|wirtshaus|biergarten|café|cafe)\b/i, ["Essen gehen", "Restaurant", "Freizeit"]],
  [/\b(entgelt|kontoführung|zinsen)\b/i, ["Bank", "Gebühren", "Sonstiges"]],
];
const FALLBACK = ["Sonstiges", "Sonstige", "Divers", "Allgemein"];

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
  const file = h("input", { type: "file", accept: "application/pdf,.pdf", hidden: true, "aria-label": "Kontoauszug als PDF" });
  const msg = h("p", { class: "error", hidden: true });
  const fail = (text) => { msg.textContent = text; msg.hidden = false; };
  const start = h("div", { class: "statement-start" },
    h("button", { type: "button", class: "btn secondary", onclick: async () => {
      if (demo) return show(await demo());
      file.click();
    } }, "🏦 Kontoauszug (PDF) einlesen"),
    h("span", { class: "quiet" }, "Ausgaben des Zeitraums auf einmal übernehmen"));
  const reset = () => { file.value = ""; box.replaceChildren(start, msg, file); };

  file.addEventListener("change", async () => {
    const f = file.files?.[0];
    if (!f) return;
    msg.hidden = true;
    if (!isPdf(f)) { file.value = ""; return fail("Bitte den Kontoauszug als PDF wählen (aus dem Online-Banking heruntergeladen)."); }
    if (f.size > MAX_PDF_BYTES) { file.value = ""; return fail("Die PDF-Datei ist größer als 20 MB. Bitte eine kleinere Datei wählen."); }
    const bar = h("progress", { max: 1, value: 0 });
    const status = h("span", { class: "quiet" }, "Kontoauszug wird geöffnet …");
    box.replaceChildren(h("div", { class: "receipt-progress" },
      h("div", { class: "receipt-thumb pdf-thumb", "aria-hidden": "true" }, "🏦", h("small", {}, "PDF")), h("div", {}, status, bar)));
    try {
      const read = await readStatement(f, { openPdf, renderPdfPage, recognize }, (p, label) => { bar.value = p; status.textContent = `${label} ${Math.round(p * 100)} %`; });
      await show(read);
    } catch (err) {
      reset();
      fail(err?.name === "PasswordException"
        ? "Die PDF ist mit einem Kennwort geschützt. Bitte im Online-Banking ohne Kennwort herunterladen."
        : `Der Kontoauszug ließ sich nicht lesen (${err.message}).`);
    }
  });

  const show = async (read) => {
    const debits = read.transactions.filter((t) => t.debit);
    const credits = read.transactions.filter((t) => !t.debit);
    if (!read.transactions.length) {
      reset();
      return fail("In dieser PDF habe ich keine Buchungen gefunden. Ist es ein Kontoauszug (nicht eine Umsatzübersicht als Bild)?");
    }
    let checks = { rows: [] };
    try {
      checks = debits.length ? await api("/budget/statement/check", { method: "POST", body: { rows: debits.map(payload) } }) : checks;
    } catch (err) {
      reset();
      return fail(`Prüfen hat nicht geklappt (${err.message}).`);
    }
    box.replaceChildren(review(read, debits, credits, checks.rows));
  };

  const payload = (t) => ({ date: t.date, amount_cents: t.amount_cents, title: t.title, text: t.text, key: t.key });

  const review = (read, debits, credits, checks) => {
    const lines = debits.map((t, i) => {
      const c = checks[i] || {};
      const why = c.imported ? "imported" : c.duplicate ? "duplicate" : c.fixed ? "fixed" : t.kind === "Bargeld" ? "cash" : "";
      const catId = c.category_id ?? guessCategory(t, categories);
      return { t, c, why, catId };
    });
    const missing = lines.filter((l) => !l.catId && !l.why).length;
    const bulk = h("select", { "aria-label": "Kategorie für Ausgaben ohne Vorschlag", onchange: () => {
      for (const l of lines) if (!l.select.value && bulk.value) { l.select.value = bulk.value; l.select.classList.remove("unsure"); l.showTax(); }
      update();
    } }, h("option", { value: "" }, "wählen …"), categories.map((cat) => h("option", { value: cat.id }, cat.name)));
    // „Für:“ oben gilt für alle Zeilen, danach je Zeile änderbar
    const bulkWho = profiles.length ? whoPick(profiles, [], { onChange: () => { for (const l of lines) l.who.set(bulkWho.ids()); } }) : null;
    const sum = h("strong");
    const count = h("span", { class: "quiet" });
    const go = h("button", { class: "btn" }, "Übernehmen");
    const err = h("p", { class: "error", hidden: true });
    const update = () => {
      const chosen = lines.filter((l) => l.box.checked);
      sum.textContent = euro(chosen.reduce((s, l) => s + l.t.amount_cents, 0));
      count.textContent = ` · ${plural(chosen.length, "Ausgabe", "Ausgaben")} ausgewählt`;
      go.disabled = !chosen.length;
      go.textContent = chosen.length ? `${plural(chosen.length, "Ausgabe", "Ausgaben")} übernehmen` : "Übernehmen";
    };
    const NOTE = {
      imported: () => "schon übernommen",
      duplicate: (l) => `schon erfasst: ${l.c.duplicate.description || "Ausgabe"} vom ${shortDe(l.c.duplicate.spent_on)}`,
      fixed: (l) => `Fixkosten der Budgetplanung: ${l.c.fixed.name}`,
      cash: () => "Bargeld: die Einkäufe damit besser per Kassenzettel erfassen",
    };
    for (const l of lines) {
      l.box = h("input", { type: "checkbox", checked: !l.why, disabled: l.why === "imported", "aria-label": `${l.t.title} übernehmen`, onchange: update });
      l.title = h("input", { value: l.t.title, "aria-label": "Wofür?", maxlength: 200, class: "statement-title" });
      l.select = h("select", { "aria-label": `Kategorie für ${l.t.title}`, class: l.catId || l.why ? "" : "unsure", onchange: () => l.select.classList.toggle("unsure", !l.select.value) },
        h("option", { value: "" }, "Kategorie …"), categories.map((cat) => h("option", { value: cat.id, selected: cat.id === l.catId }, cat.name)));
      // Steuer-Haken nur bei Kategorien mit Vorbelegung (Arzneimittel, medizinische Leistungen), dort abwählbar
      l.tax = taxCheck(l.select, categories);
      l.taxLabel = h("label", { class: "check tax-check", hidden: !l.tax.auto() }, l.tax, "Steuererklärung");
      l.showTax = () => { l.tax.sync(); l.taxLabel.hidden = !l.tax.auto(); };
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
    const fresh = lines.filter((l) => !l.why);
    const skipped = lines.filter((l) => l.why);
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
          ...payload(l.t), title: l.title.value.trim() || l.t.title, category_id: Number(l.select.value), tax: l.tax.checked, profile_ids: l.who.ids() })) } });
        // Monat mit den meisten übernommenen Ausgaben zeigen
        const months = {};
        for (const l of chosen) months[l.t.date.slice(0, 7)] = (months[l.t.date.slice(0, 7)] || 0) + 1;
        const month = Object.entries(months).sort((a, b) => b[1] - a[1])[0][0];
        reset();
        await onImported({ ...res, month });
      } catch (e) {
        err.textContent = e.message; err.hidden = false; go.disabled = false;
      }
    };
    const period = read.period
      ? `${dayDe(read.period.from)} bis ${dayDe(read.period.to)}${read.period.guessed ? " (aus den Buchungen)" : ""}`
      : "Zeitraum unbekannt";
    const form = h("form", { class: "receipt-review statement-review", onsubmit: save },
      h("div", { class: "receipt-head" },
        h("div", { class: "receipt-thumb pdf-thumb", "aria-hidden": "true" }, "🏦", h("small", {}, "PDF")),
        h("div", {},
          h("strong", {}, `Kontoauszug ${period}`),
          h("p", { class: "quiet" }, `${plural(read.transactions.length, "Buchung", "Buchungen")}: ${plural(debits.length, "Ausgabe", "Ausgaben")}, ${plural(credits.length, "Eingang", "Eingänge")}.`
            + (read.truncated ? ` Nur die ersten Seiten von ${read.pages} gelesen.` : "")))),
      debits.length ? (fresh.length ? null : h("p", {}, "Keine neuen Ausgaben: alles schon erfasst, Fixkosten oder Bargeld.")) : h("p", {}, "Keine Ausgaben in diesem Auszug."),
      missing ? h("label", { class: "field" }, h("span", {}, "Ohne Vorschlag"), bulk) : null,
      bulkWho ? h("div", {}, bulkWho, h("p", { class: "quiet" }, "Oben anhaken gilt für alle Buchungen, darunter je Buchung änderbar. Ohne Haken: ganze Familie.")) : null,
      fresh.length ? h("p", { class: "quiet" }, "Name und Kategorie lassen sich vor dem Übernehmen ändern.") : null,
      fresh.length ? h("div", { class: "statement-list" }, fresh.map((l) => l.row)) : null,
      skipped.length ? h("details", { class: "statement-skipped", open: !fresh.length },
        h("summary", {}, `${plural(skipped.length, "Buchung", "Buchungen")} nicht ausgewählt (schon erfasst, Fixkosten, Bargeld)`),
        h("p", { class: "quiet" }, "Fixkosten wie Miete, Versicherungen und Kreditraten stehen schon in der Budgetplanung; dort würden sie sonst doppelt zählen. Bei Bedarf trotzdem anhaken."),
        h("div", { class: "statement-list" }, skipped.map((l) => l.row))) : null,
      credits.length ? h("details", { class: "statement-credits" },
        h("summary", { class: "quiet" }, `${plural(credits.length, "Eingang", "Eingänge")} (werden nicht übernommen)`),
        h("div", { class: "statement-list" }, credits.map((t) => h("div", { class: "statement-credit" },
          h("span", { class: "quiet statement-date" }, shortDe(t.date)), h("span", {}, t.title), h("strong", { class: "amt" }, `+${euro(t.amount_cents)}`))))) : null,
      h("p", { class: "quiet" }, "🔒 Der Kontoauszug wird nur auf diesem Gerät gelesen und nicht gespeichert; übernommen werden nur die ausgewählten Ausgaben. Derselbe Auszug ein zweites Mal ergibt keine doppelten Einträge."),
      err,
      h("div", { class: "statement-bar" }, h("div", {}, sum, count),
        h("div", { class: "actions left" }, go, h("button", { type: "button", class: "btn secondary", onclick: reset }, "Verwerfen"))));
    update();
    return form;
  };

  reset();
  return box;
}
