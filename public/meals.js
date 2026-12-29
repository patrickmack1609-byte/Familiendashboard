// Essensplan: je Tag Mittag- und Abendessen. Eltern und Küche tragen ein, Kinder sehen die Bilder.
// Angenommene Essenswünsche der Kinder landen hier (mit „Wunsch von …“).

import { h, api, load, preload, swap, speak, dateDe, isoDate, WEEKDAY_NAMES, screenKeyboard, confirmButton, dishPic } from "./ui.js";
import { loadKita, kitaLines, kitaPath } from "./kita.js";

/** Gerichte als Bildkacheln: für Kinder-Wünsche und als Schnellauswahl beim Eintragen. */
export const MEAL_CHOICES = [
  ["🍝", "Spaghetti"], ["🍕", "Pizza"], ["🥞", "Pfannkuchen"], ["🐟", "Fischstäbchen"], ["🥩", "Schnitzel"], ["🍮", "Kaiserschmarrn"],
  ["🍟", "Pommes"], ["🍔", "Burger"], ["🥣", "Suppe"], ["🍚", "Reis"], ["🥔", "Kartoffelbrei"], ["🌭", "Würstchen"],
  ["🥨", "Brezn"], ["🍗", "Hähnchen"], ["🥗", "Salat"], ["🌯", "Wraps"], ["🥟", "Maultaschen"], ["🧆", "Knödel"],
];
export const SLOTS = [["mittag", "☀️", "Mittag"], ["abend", "🌙", "Abend"]];

/** Vorschläge aus dem, was wir gern kochen (Cookidoo), für die Woche ab Montag; ohne Rezepte leer. */
export async function mealSuggestions(monday) {
  try {
    return await load(`/recipes/suggestions?from=${isoDate(monday)}`);
  } catch {
    return { favorites: [], new: [] };
  }
}

const mealMonday = (d) => { const x = new Date(d); x.setHours(12, 0, 0, 0); x.setDate(x.getDate() - ((x.getDay() + 6) % 7)); return x; };
const mealAddDays = (d, n) => { const x = new Date(d); x.setDate(x.getDate() + n); return x; };
const mealDayDate = (iso) => new Date(`${iso}T12:00`);

/** Bild aus der Schnellauswahl passend zum Text (z. B. „Spaghetti Bolognese“ → 🍝). */
export function mealImage(title) {
  const t = title.toLowerCase();
  return (MEAL_CHOICES.find(([, name]) => t.includes(name.toLowerCase())) || ["🍽️"])[0];
}

let turns = 0;

/**
 * Wochenplan zum Pflegen (Eltern-App und Küche).
 * week: ein Tag der gewünschten Woche. kitchen: Bildschirm-Tastatur. onChange: nach jeder Änderung.
 */
export async function mealPlanView(root, { week = new Date(), kitchen = false, onChange, step = 0 } = {}) {
  const turn = ++turns;
  const monday = mealMonday(week);
  const [plan, kita, ideas, cookidoo] = await Promise.all([load(`/meals?from=${isoDate(monday)}&days=7`), loadKita(isoDate(monday), 7), mealSuggestions(monday),
    load("/cookidoo").catch(() => null)]);
  if (turn !== turns) return;   // inzwischen weitergeblättert
  const redraw = (w = monday) => swap(root, () => mealPlanView(root, { week: w, kitchen, onChange, step: Math.sign(w - monday) }));
  const changed = async () => { onChange?.(); await redraw(); };
  const thisWeek = isoDate(monday) === isoDate(mealMonday(new Date()));

  const dayCard = (i) => {
    const d = mealAddDays(monday, i);
    const key = isoDate(d);
    const meals = plan.meals.filter((m) => m.day === key);
    return h("section", { class: `meal-day ${key === plan.today ? "today" : ""} ${key < plan.today ? "past" : ""}` },
      h("div", { class: "meal-dayhead" }, h("strong", {}, WEEKDAY_NAMES[d.getDay()]), h("span", { class: "quiet" }, dateDe(d))),
      kitaLines(kita, key),
      SLOTS.map(([slot, icon, label]) => {
        const box = h("div", { class: "meal-add-box", hidden: true });
        return h("div", { class: "meal-slot" },
          h("div", { class: "meal-slot-head" }, h("span", { "aria-hidden": "true" }, icon), label,
            h("button", { type: "button", class: "btn secondary small meal-add-btn", "aria-label": `${label}essen am ${dateDe(d)} eintragen`,
              onclick: () => {
                box.hidden = !box.hidden;
                box.replaceChildren(...(box.hidden ? [] : [mealForm({ day: key, slot, kitchen, onSaved: changed, onCancel: () => { box.hidden = true; } })]));
              } }, "＋")),
          meals.filter((m) => m.slot === slot).map((m) => mealRow(m, { kitchen, onChange: changed })),
          box);
      }));
  };

  root.replaceChildren(
    h("div", { class: "month-nav meal-nav" },
      h("button", { class: "btn secondary small", "aria-label": "Vorige Woche", onclick: () => redraw(mealAddDays(monday, -7)) }, "‹"),
      h("strong", {}, `${dateDe(monday)} – ${dateDe(mealAddDays(monday, 6))}`),
      h("button", { class: "btn secondary small", "aria-label": "Nächste Woche", onclick: () => redraw(mealAddDays(monday, 7)) }, "›"),
      thisWeek ? null : h("button", { class: "btn secondary small", onclick: () => redraw(new Date()) }, "Heute")),
    suggestionBar(ideas, monday, { kitchen, onChange: changed }) ?? "",
    h("div", { class: "meal-week" }, Array.from({ length: 7 }, (_, i) => dayCard(i))),
    cookidooFoot(cookidoo, changed) ?? "");
  if (step) {   // in dieselbe Richtung vorausladen
    const next = isoDate(mealAddDays(monday, 7 * step));
    preload(`/meals?from=${next}&days=7`, kitaPath(next, 7), `/recipes/suggestions?from=${next}`);
  }
}

/** Unter dem Plan: wann zuletzt mit Cookidoo abgeglichen wurde, und gleich nochmal holen. */
function cookidooFoot(state, onDone) {
  if (!state?.active) return null;
  const again = h("button", { class: "btn secondary small", onclick: async () => {
    again.disabled = true;
    again.textContent = "Wird geholt …";
    try { await api("/cookidoo/sync", { method: "POST", body: {} }); } catch { /* der Stand darunter sagt, was los ist */ }
    await onDone();
  } }, "↻ Aus Cookidoo holen");
  const when = state.last_ok ? new Date(state.last_ok * 1000).toLocaleString("de-DE", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" }) : null;
  return h("div", { class: "cookidoo-foot" },
    state.error ? h("p", { class: "error" }, `Cookidoo: ${state.error}.`) : null,
    h("p", { class: "quiet kita-foot" }, when ? `Zuletzt aus Cookidoo geholt: ${when} Uhr ` : "", again));
}

/**
 * „Das kochen wir gern“: Vorschläge für die Woche. Antippen → Tag und Mahlzeit wählen → eingetragen.
 */
function suggestionBar(ideas, monday, { kitchen, onChange }) {
  const list = [...ideas.favorites, ...ideas.new];
  if (!list.length) return null;
  const picker = h("div", { class: "meal-idea-pick", hidden: true });
  const choose = (r, chip) => {
    if (!picker.hidden && picker.dataset.id === r.id) { picker.hidden = true; return; }
    picker.dataset.id = r.id;
    picker.hidden = false;
    const slot = h("select", { "aria-label": "Mahlzeit" }, SLOTS.map(([key, icon, label]) => h("option", { value: key, selected: key === "abend" }, `${icon} ${label}`)));
    const msg = h("p", { class: "error", hidden: true });
    const add = async (day) => {
      try {
        await api("/meals", { method: "POST", body: { day, slot: slot.value, title: r.title, image: r.image } });
        await onChange();
      } catch (err) { msg.textContent = err.message; msg.hidden = false; }
    };
    picker.replaceChildren(
      h("div", { class: "meal-idea-head" }, dishPic(r.image, "meal-pic"), h("strong", {}, r.title), slot),
      h("div", { class: "meal-idea-days" }, Array.from({ length: 7 }, (_, i) => {
        const d = mealAddDays(monday, i);
        return h("button", { type: "button", class: "btn secondary small", "aria-label": `${r.title} am ${WEEKDAY_NAMES[d.getDay()]} eintragen`,
          onclick: () => add(isoDate(d)) }, `${WEEKDAY_NAMES[d.getDay()].slice(0, 2)} ${d.getDate()}.`);
      })),
      msg);
  };
  const chip = (r) => {
    const b = h("button", { type: "button", class: `meal-idea ${r.due ? "due" : ""} ${r.reason === "Neu ausprobieren" ? "new" : ""}`,
      title: r.reason, onclick: () => choose(r, row) },
      dishPic(r.image, "meal-idea-pic"),
      h("span", { class: "meal-idea-text" }, h("strong", {}, r.title), h("small", {}, r.reason)));
    return b;
  };
  const row = h("div", { class: "meal-ideas-row" }, list.map(chip));
  return h("section", { class: `meal-ideas ${kitchen ? "kitchen" : ""}`, "aria-label": "Vorschläge" },
    h("div", { class: "meal-ideas-title" }, h("strong", {}, "💡 Das kochen wir gern"),
      h("span", { class: "quiet" }, "aus eurer Thermomix-Historie – antippen zum Eintragen")),
    row, picker);
}

function mealRow(m, { kitchen, onChange }) {
  const edit = h("div", { hidden: true });
  return h("div", { class: "meal" },
    h("button", { type: "button", class: "meal-tap", "aria-label": `${m.title} ändern`, onclick: () => {
      edit.hidden = !edit.hidden;
      edit.replaceChildren(...(edit.hidden ? [] : [mealForm({ meal: m, kitchen, onSaved: onChange, onCancel: () => { edit.hidden = true; } })]));
    } },
      dishPic(m.image, "meal-pic"),
      h("span", { class: "meal-main" }, h("strong", {}, m.title),
        m.wished_by_name ? h("span", { class: "tag wish" }, `⭐ Wunsch von ${m.wished_by_name}`) : null,
        m.from_cookidoo ? h("span", { class: "tag cookidoo" }, "Cookidoo") : null,
        m.note && !m.note.startsWith("Wunsch von") ? h("span", { class: "meta" }, m.note) : null)),
    confirmButton("✕", "Löschen?", async () => { await api(`/meals/${m.id}`, { method: "DELETE" }); await onChange(); }, "btn secondary small"),
    m.cookidoo_id && !kitchen ? h("div", {}, h("a", { class: "meal-recipe", href: `https://cookidoo.de/recipes/recipe/de-DE/${m.cookidoo_id}`, target: "_blank", rel: "noopener" }, "Rezept öffnen")) : null,
    edit);
}

/** Eintragen oder ändern: Schnellauswahl per Bild oder eigener Text. */
export function mealForm({ meal = null, day, slot, kitchen, onSaved, onCancel }) {
  const title = h("input", { "aria-label": "Was gibt es?", placeholder: "Was gibt es?", value: meal?.title ?? "", required: true });
  let image = meal?.image ?? "";
  const note = h("input", { "aria-label": "Notiz", placeholder: "Notiz (optional)", value: meal && !meal.note.startsWith("Wunsch von") ? meal.note : "" });
  const slotSel = h("select", { "aria-label": "Mahlzeit" }, SLOTS.map(([key, icon, label]) => h("option", { value: key, selected: key === (meal?.slot ?? slot) }, `${icon} ${label}`)));
  const msg = h("p", { class: "error", hidden: true });
  const quick = h("div", { class: "meal-quick" }, MEAL_CHOICES.map(([icon, name]) =>
    h("button", { type: "button", class: "meal-chip", title: name, "aria-label": name, onclick: () => { title.value = name; image = icon; } }, icon)));
  // Was wir gern kochen (Cookidoo): als Fotos mit Namen, passend zur Woche des Tages
  const ideas = h("div", { class: "meal-quick ideas" });
  if (day || meal?.day) {
    mealSuggestions(mealMonday(mealDayDate(day ?? meal.day))).then(({ favorites, new: fresh }) => {
      ideas.replaceChildren(...[...favorites, ...fresh].map((r) =>
        h("button", { type: "button", class: "meal-chip idea", title: r.reason, "aria-label": r.title,
          onclick: () => { title.value = r.title; image = r.image; } }, dishPic(r.image, "meal-chip-pic"), h("span", {}, r.kid_title))));
    });
  }
  title.addEventListener("input", () => { image = ""; });
  const save = async (ev) => {
    ev.preventDefault();
    const text = title.value.trim();
    if (!text) { msg.textContent = "Bitte eintragen, was es gibt."; msg.hidden = false; return; }
    const body = { title: text, image: image || mealImage(text), slot: slotSel.value };
    // Notiz nur mitschicken, wenn sie nicht der automatische Wunsch-Hinweis ist
    if (!meal || !meal.note.startsWith("Wunsch von") || note.value.trim()) body.note = note.value.trim();
    try {
      if (meal) await api(`/meals/${meal.id}`, { method: "PATCH", body });
      else await api("/meals", { method: "POST", body: { ...body, day } });
      await onSaved();
    } catch (err) { msg.textContent = err.message; msg.hidden = false; }
  };
  return h("form", { class: "meal-form", onsubmit: save },
    ideas,
    quick,
    h("div", { class: "add" }, title, slotSel),
    note,
    kitchen ? screenKeyboard(title) : null,
    msg,
    h("div", { class: "actions left" }, h("button", { class: "btn" }, meal ? "Speichern" : "Eintragen"),
      h("button", { type: "button", class: "btn secondary", onclick: onCancel }, "Abbrechen")));
}

/** Kinder-Ansicht: was es heute und morgen zu essen gibt, als Bilder zum Antippen (wird vorgelesen). */
export async function kidMeals() {
  const today = new Date();
  const plan = await api(`/meals?from=${isoDate(today)}&days=2`);
  if (!plan.meals.length) return null;
  const tomorrow = isoDate(mealAddDays(mealDayDate(plan.today), 1));
  const tile = (m) => {
    const when = `${m.day === plan.today ? "Heute" : "Morgen"} zum ${m.slot === "mittag" ? "Mittagessen" : "Abendessen"}`;
    const sentence = `${when} gibt es ${m.title}`;
    const b = h("button", { class: "kid-meal", "aria-label": sentence, onclick: () => speak(sentence, b) },
      h("span", { class: "kid-meal-when", "aria-hidden": "true" }, m.slot === "mittag" ? "☀️" : "🌙"),
      dishPic(m.image, "kid-meal-pic"));
    return b;
  };
  const group = (day, label, icon) => {
    const meals = plan.meals.filter((m) => m.day === day);
    return meals.length ? h("div", { class: "kid-meal-day" }, h("span", { class: "kid-meal-label" }, h("span", { "aria-hidden": "true" }, icon), label), meals.map(tile)) : null;
  };
  return h("div", { class: "kid-meals", role: "group", "aria-label": "Essen" },
    h("span", { class: "kid-meals-icon", "aria-hidden": "true" }, "🍽️"),
    group(plan.today, "Heute", "☀️"), group(tomorrow, "Morgen", "🌅"));
}

/**
 * Küche: Essensplan als Woche, sieben Spalten wie der Kalender, je Tag Mittag und Abend.
 * onSlot(day, slot) zum Eintragen, onMeal(meal) zum Ändern.
 */
export function kitchenMealGrid(days, meals, today, { onSlot, onMeal, weekdays, kita = null }) {
  return h("div", { class: `k-grid k-meal-grid ${kita?.days.length ? "with-kita" : ""}` }, days.map((d, i) => {
    const key = isoDate(d);
    return h("section", { class: `k-day ${key === today ? "today" : ""} ${key < today ? "past" : ""} ${i >= 5 ? "weekend" : ""}` },
      h("div", { class: "k-dayhead" }, h("span", {}, weekdays[i]), h("strong", {}, d.getDate())),
      kitaLines(kita, key, { compact: true }) ?? h("div"),
      h("div", { class: "k-meal-slots" }, SLOTS.map(([slot, icon, label]) => {
        const list = meals.filter((m) => m.day === key && m.slot === slot);
        return h("div", { class: "k-meal-slot" },
          h("div", { class: "k-meal-slot-head" }, h("span", { "aria-hidden": "true" }, icon), label),
          list.map((m) => h("button", { class: "k-meal-card", "aria-label": `${label}: ${m.title} ändern`, onclick: () => onMeal(m) },
            dishPic(m.image, "k-meal-big"),
            h("span", { class: "k-meal-title" }, m.title),
            m.wished_by_name ? h("span", { class: "k-meal-wish" }, `⭐ ${m.wished_by_name}`) : null)),
          h("button", { class: "k-meal-add", "aria-label": `${label} am ${dateDe(d)} eintragen`, onclick: () => onSlot(key, slot) }, "＋"));
      })));
  }));
}

/** Für die Wochenansicht der Küche: Essen eines Tages als kleine Zeile. */
export function mealLine(meals, onclick) {
  return h("button", { class: "k-meals", "aria-label": meals.length ? `Essen: ${meals.map((m) => m.title).join(", ")}` : "Essen eintragen", onclick },
    meals.length
      ? meals.map((m) => h("span", { class: "k-meal" }, h("span", { "aria-hidden": "true" }, m.slot === "mittag" ? "☀️" : "🌙"), " ", dishPic(m.image, "k-meal-mini"), ` ${m.title}`))
      : h("span", { class: "k-meal empty" }, "🍽️ ＋"));
}
