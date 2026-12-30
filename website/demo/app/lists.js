// Listen: Einkaufsliste, eigene Listen (Packlisten …) und Vorlagen.
// Wird in der Eltern-App und am Küchen-Display benutzt (dort mit Bildschirm-Tastatur).

import { h, api, screenKeyboard, confirmButton } from "./ui.js";

const ICONS = ["📝", "🧳", "🎒", "🏊", "⛺", "🎄", "🎁", "🧸", "🧹", "🏥"];
const QUICK = ["Milch", "Brot", "Eier", "Butter", "Käse", "Joghurt", "Obst", "Gemüse", "Nudeln", "Kaffee", "Windeln", "Klopapier"];

/**
 * Listen-Ansicht in einem Container. Zeigt die Übersicht oder eine geöffnete Liste.
 * options.kitchen: große Knöpfe und Bildschirm-Tastatur.
 * options.openId: diese Liste gleich öffnen.
 * options.onChange: wird nach jeder Änderung aufgerufen (z. B. Zähler im Küchen-Kopf).
 */
export async function listsView(root, options = {}) {
  const state = { openId: options.openId ?? null };
  const show = async () => {
    const box = h("div", { class: `lists ${options.kitchen ? "kitchen-size" : ""}` });
    if (state.openId) await listDetail(box, state.openId, { ...options, back: () => { state.openId = null; show(); }, open, changed });
    else await overview(box, { ...options, open, changed });
    root.replaceChildren(box);
  };
  const open = (id) => { state.openId = id; show(); };
  const changed = () => options.onChange?.();
  await show();
}

async function overview(root, { kitchen, open, changed }) {
  const lists = await api("/lists");
  const normal = lists.filter((l) => !l.template);
  const templates = lists.filter((l) => l.template);
  const card = (l) => h("button", { class: "list-card", onclick: () => open(l.id) },
    h("span", { class: "list-icon", "aria-hidden": "true" }, l.icon),
    h("span", { class: "list-name" }, l.name),
    h("span", { class: "list-count" }, l.template ? `${l.total_count} Sachen` : l.open_count ? `${l.open_count} offen` : "✓ fertig"));

  // Neue Liste: leer oder aus einer Vorlage
  const name = h("input", { placeholder: "Name der neuen Liste", "aria-label": "Name der neuen Liste", inputmode: kitchen ? "none" : null });
  let icon = ICONS[0];
  const iconPicker = h("div", { class: "icon-pick", role: "radiogroup", "aria-label": "Symbol" },
    ICONS.map((i) => h("button", { type: "button", role: "radio", "aria-checked": String(i === icon), onclick: (ev) => {
      icon = i;
      iconPicker.querySelectorAll("button").forEach((b) => b.setAttribute("aria-checked", String(b === ev.currentTarget)));
    } }, i)));
  const from = h("select", { "aria-label": "Vorlage" },
    h("option", { value: "" }, "leer anfangen"),
    templates.map((t) => h("option", { value: t.id }, `aus Vorlage: ${t.name}`)));
  const asTemplate = h("input", { type: "checkbox" });
  const create = async (ev) => {
    ev.preventDefault();
    const body = { name: name.value.trim(), icon, template: asTemplate.checked };
    if (from.value) body.from_id = Number(from.value);
    if (!body.name && !body.from_id) return name.focus();
    const list = await api("/lists", { method: "POST", body });
    changed();
    open(list.id);
  };
  const form = h("form", { class: "new-list", onsubmit: create },
    h("div", { class: "add" }, name, h("button", { class: "btn" }, "Anlegen")),
    iconPicker,
    h("div", { class: "add" }, from, h("label", { class: "quiet check" }, asTemplate, " als Vorlage speichern")));

  root.append(...[
    h("div", { class: "list-cards" }, normal.map(card)),
    templates.length ? h("h2", {}, "Vorlagen") : null,
    templates.length ? h("p", { class: "quiet" }, "Aus einer Vorlage wird mit einem Tipp eine neue Liste, z. B. für den nächsten Urlaub.") : null,
    h("div", { class: "list-cards" }, templates.map(card)),
    h("details", { class: "new-list-box" }, h("summary", { class: "btn secondary" }, "＋ Neue Liste"), form,
      kitchen ? screenKeyboard(name) : null),
  ].filter(Boolean));
}

/**
 * Vorschläge für die Einkaufsliste aus den Kassenbons: was wir oft kaufen, Fälliges zuerst
 * (seit dem letzten Kauf ist so viel Zeit vergangen wie sonst zwischen zwei Käufen).
 * Ohne eingelesene Bons: feste Kurzwahl (nur an der Küche).
 */
async function suggestions(onList, addItem, kitchen) {
  let tips = [];
  try {
    tips = await api("/purchases/suggestions");
  } catch {
    tips = [];
  }
  if (!tips.length) {
    return kitchen ? h("div", { class: "quick" }, QUICK.filter((q) => !onList.includes(q.toLowerCase())).map((q) =>
      h("button", { type: "button", class: "chip", onclick: () => addItem(q) }, `＋ ${q}`))) : null;
  }
  const hint = (t) => [t.due ? "Wahrscheinlich bald wieder nötig." : null,
    `In ${Math.round(t.share * 100)} % unserer Einkäufe`, t.every_days ? `meist alle ${t.every_days} Tage` : null,
    `zuletzt am ${t.last_bought.split("-").reverse().join(".")}`].filter(Boolean).join(", ");
  return h("div", { class: "suggest" },
    h("p", { class: "quiet suggest-title" }, "🧾 Das kaufen wir oft", tips.some((t) => t.due) ? h("span", {}, " · ", h("span", { class: "due-dot" }), " bald wieder fällig") : null),
    h("div", { class: "quick" }, tips.map((t) =>
      h("button", { type: "button", class: `chip ${t.due ? "due" : ""}`, title: hint(t), "aria-label": `${t.name} hinzufügen. ${hint(t)}`,
        onclick: () => addItem(t.name) }, `＋ ${t.image} ${t.name}`))));
}

async function listDetail(root, id, { kitchen, back, open, changed, host = root }) {
  const list = await api(`/lists/${id}`);
  // Neu zeichnen immer in den sichtbaren Bereich (host), nicht in den Zwischenspeicher des letzten Neuzeichnens:
  // sonst wirkte ab dem zweiten Haken nichts mehr sichtbar.
  const refresh = async () => { changed(); const box = h("div"); await listDetail(box, id, { kitchen, back, open, changed, host }); host.replaceChildren(...box.childNodes); };
  const isShopping = list.kind === "shopping";

  const title = h("input", { placeholder: isShopping ? "Was fehlt?" : "Was soll auf die Liste?", "aria-label": "Eintrag", inputmode: kitchen ? "none" : null, autocomplete: "off" });
  const qty = h("input", { placeholder: "Menge", "aria-label": "Menge", class: "qty", inputmode: kitchen ? "none" : null });
  const addItem = async (text, quantity = "") => {
    if (!text.trim()) return;
    await api(`/lists/${id}/items`, { method: "POST", body: { title: text, quantity } });
    await refresh();
  };
  const form = h("form", { class: "add", onsubmit: async (ev) => { ev.preventDefault(); await addItem(title.value, qty.value); } },
    title, kitchen ? null : qty, h("button", { class: "btn" }, "Hinzufügen"));
  const open_ = list.items.filter((i) => !i.done).map((i) => i.title.toLowerCase());
  const quick = isShopping ? await suggestions(open_, addItem, kitchen) : null;

  // Eintrag ändern: Text und Menge an Ort und Stelle, immer nur einer zur Zeit
  let stopEditing = null;
  const edit = (i, rowEl) => {
    stopEditing?.();
    const text = h("input", { value: i.title, maxlength: 200, "aria-label": "Eintrag ändern", inputmode: kitchen ? "none" : null, autocomplete: "off" });
    const amount = h("input", { value: i.quantity, maxlength: 50, placeholder: "Menge", "aria-label": "Menge ändern", class: "qty", inputmode: kitchen ? "none" : null, autocomplete: "off" });
    const error = h("p", { class: "error", role: "alert", hidden: true });
    const save = h("button", { class: "btn" }, "Speichern");
    const cancel = () => { stopEditing = null; editor.replaceWith(rowEl); rowEl.querySelector(".edit-btn")?.focus(); };
    const editor = h("form", { class: "row item-edit", onsubmit: async (ev) => {
      ev.preventDefault();
      const body = { title: text.value.trim(), quantity: amount.value.trim() };
      if (!body.title) return text.focus();
      if (body.title === i.title && body.quantity === i.quantity) return cancel();
      save.disabled = true;
      try {
        await api(`/lists/${id}/items/${i.id}`, { method: "PATCH", body });
        await refresh();
      } catch (err) {
        save.disabled = false;
        error.textContent = `Speichern hat nicht geklappt: ${err.message}`;
        error.hidden = false;
        return;
      }
      // Mit neuem Namen steht der Artikel eventuell in einer anderen Abteilung: dorthin mitgehen und kurz hervorheben
      const moved = host.querySelector(`[data-item="${i.id}"]`);
      moved?.scrollIntoView({ block: "nearest" });
      moved?.classList.add("changed");
    }, onkeydown: (ev) => { if (ev.key === "Escape") cancel(); } },
      text, amount, save, h("button", { type: "button", class: "btn secondary", onclick: cancel }, "Abbrechen"), error);
    if (kitchen) {
      // Eine Tastatur je Feld, sichtbar ist nur die des angetippten
      const boards = [text, amount].map((input) => [input, screenKeyboard(input)]);
      for (const [input, board] of boards) {
        input.addEventListener("focus", () => { host.querySelectorAll(".osk").forEach((o) => { o.hidden = o !== board; }); });
        editor.append(board);
      }
    }
    stopEditing = () => { stopEditing = null; editor.replaceWith(rowEl); };
    rowEl.replaceWith(editor);
    text.focus();
    text.setSelectionRange(text.value.length, text.value.length);
    if (kitchen) editor.scrollIntoView({ block: "nearest" });
  };

  const row = (i) => h("div", { "data-item": i.id, class: `row item ${i.done ? "done" : ""}` },
    h("label", { class: "main" },
      h("input", { type: "checkbox", checked: i.done, onchange: async (ev) => {
        const done = ev.target.checked;
        await api(`/lists/${id}/items/${i.id}`, { method: "PATCH", body: { done } });
        // Erst kurz an Ort und Stelle durchstreichen (bzw. wieder normal), dann rutscht der Eintrag
        // nach unten zu den Erledigten (bzw. zurück nach oben)
        const rowEl = ev.target.closest(".row");
        const text = rowEl?.querySelector(".item-text");
        if (rowEl && text) {
          rowEl.classList.toggle("done", done);
          const swapped = h(done ? "s" : "span", { class: "item-text" }, ...text.childNodes);
          text.replaceWith(swapped);
          rowEl.classList.add("moving");
          await new Promise((r) => setTimeout(r, 450));
        }
        await refresh();
      } }),
      // Abgehakt: Text in <s>, so streicht jeder Browser durch (auch Safari im Flex-Layout)
      h("span", {}, h(i.done ? "s" : "span", { class: "item-text" }, i.title, i.quantity ? h("span", { class: "quiet" }, ` · ${i.quantity}`) : null,
        kitchen || i.added_by === "app" ? null : h("span", { class: "meta" }, ` von ${i.added_by}`)))),
    h("button", { type: "button", class: "icon-btn edit-btn", "aria-label": `${i.title} ändern`, onclick: (ev) => edit(i, ev.currentTarget.closest(".row")) }, "✏️"),
    h("button", { type: "button", class: "icon-btn", "aria-label": `${i.title} löschen`, onclick: async () => {
      await api(`/lists/${id}/items/${i.id}`, { method: "DELETE" });
      await refresh();
    } }, "✕"));

  // Einkaufsliste: Überschrift je Abteilung, in der Reihenfolge des Wegs durch den Markt (sortiert der Server)
  let section = null;
  const rows = list.items.flatMap((i) => {
    const name = !i.aisle ? null : i.done ? "Erledigt" : `${i.aisle.icon} ${i.aisle.name}`;
    if (!name || name === section) return [row(i)];
    section = name;
    return [h("h3", { class: "aisle" }, name), row(i)];
  });

  const doneCount = list.items.length - list.open_count;
  const actions = h("div", { class: "actions left" },
    !isShopping && doneCount ? h("button", { class: "btn secondary", onclick: async () => { await api(`/lists/${id}/reset`, { method: "POST" }); await refresh(); } }, "↺ Haken zurücksetzen") : null,
    doneCount ? h("button", { class: "btn secondary", onclick: async () => { await api(`/lists/${id}/items/done`, { method: "DELETE" }); await refresh(); } }, "Erledigte entfernen") : null,
    list.template
      ? h("button", { class: "btn", onclick: async () => { const copy = await api("/lists", { method: "POST", body: { from_id: id } }); changed(); open(copy.id); } }, "Liste daraus machen")
      : !isShopping ? h("button", { class: "btn secondary", onclick: async () => {
          await api("/lists", { method: "POST", body: { from_id: id, name: `${list.name} (Vorlage)`, template: true } });
          changed();
          back();
        } }, "Als Vorlage speichern") : null,
    !isShopping ? confirmButton("Liste löschen", "Wirklich löschen?", async () => { await api(`/lists/${id}`, { method: "DELETE" }); changed(); back(); }) : null,
  );

  root.append(...[
    h("div", { class: "list-head" },
      h("button", { class: "btn secondary", onclick: back }, "‹ Alle Listen"),
      h("h2", {}, `${list.icon} ${list.name}`, list.template ? h("span", { class: "tag" }, "Vorlage") : null),
      h("span", { class: "quiet" }, list.items.length ? `${list.open_count} von ${list.items.length} offen` : "noch leer")),
    form,
    kitchen ? screenKeyboard(title) : null,
    quick,
    isShopping && !kitchen ? h("p", { class: "quiet" }, "Auch per Alexa: „Alexa, sag Familienplaner: Milch auf die Einkaufsliste.“") : null,
    h("div", { class: "list" }, rows),
    actions,
  ].filter(Boolean));
}
