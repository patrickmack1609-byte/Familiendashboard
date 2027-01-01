// Klick-Demo des Familiendashboards: ersetzt den Server durch Daten im Browser.
// Lädt vor der App (nach demo-daten.js). Alle Änderungen bleiben nur in diesem Browserfenster
// und sind nach dem Neuladen wieder weg. Erfundene Familie: Kathrin, Herbert, Lena, Adrian.
(() => {
  "use strict";
  const D = window.DEMO_DATEN;
  const clone = (x) => JSON.parse(JSON.stringify(x));

  // ---------- Feste Demo-Woche: "heute" ist der Aufnahmetag, die Uhrzeit läuft echt ----------
  const RealDate = Date;
  const [Y, M, T] = D.today.split("-").map(Number);
  const real = new RealDate();
  const OFFSET = new RealDate(Y, M - 1, T, real.getHours(), real.getMinutes(), real.getSeconds()).getTime() - real.getTime();
  class DemoDate extends RealDate {
    constructor(...a) { if (a.length === 0) super(RealDate.now() + OFFSET); else super(...a); }
    static now() { return RealDate.now() + OFFSET; }
  }
  window.Date = DemoDate;

  // ---------- Hilfen ----------
  const pad = (n) => String(n).padStart(2, "0");
  const isoDay = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const addDays = (iso, n) => { const d = new RealDate(`${iso}T12:00:00`); d.setDate(d.getDate() + n); return isoDay(d); };
  const dayDiff = (a, b) => Math.round((new RealDate(`${b}T12:00:00`) - new RealDate(`${a}T12:00:00`)) / 86400000);
  const today = () => isoDay(new DemoDate());
  const nowSql = () => new DemoDate().toISOString().slice(0, 19).replace("T", " ");
  const offsetOf = (iso, time = "12:00") => { const m = new RealDate(`${iso}T${time}:00`).getTimezoneOffset(); const s = m <= 0 ? "+" : "-"; return `${s}${pad(Math.abs(m) / 60 | 0)}:${pad(Math.abs(m) % 60)}`; };
  const atom = (day, time) => `${day}T${time || "00:00"}:00${offsetOf(day, time || "00:00")}`;
  const text = (v, max) => (typeof v === "string" || typeof v === "number") ? String(v).trim().slice(0, max) : "";
  class HttpError extends Error { constructor(status, msg, code) { super(msg); this.status = status; this.code = code; } }
  const fail = (status, msg, code) => { throw new HttpError(status, msg, code); };
  let ids = 1000;
  const nextId = () => ++ids;

  // Hinweis unten im Bild, wenn etwas in der Demo nicht gespeichert wird
  let toastTimer;
  function toast(msg) {
    let el = document.getElementById("demo-toast");
    if (!el) {
      el = document.createElement("div");
      el.id = "demo-toast";
      el.setAttribute("role", "status");
      el.style.cssText = "position:fixed;left:50%;bottom:18px;transform:translateX(-50%);z-index:9999;max-width:min(92vw,460px);"
        + "background:#1d2440;color:#eef1f7;border:1px solid #3a4572;border-radius:14px;padding:10px 16px;font:500 14px/1.4 Poppins,system-ui,sans-serif;"
        + "box-shadow:0 8px 30px rgb(0 0 0/.45);text-align:center";
      document.body.append(el);
    }
    el.textContent = msg;
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 4200);
  }
  const notSaved = (what = "Diese Änderung") => toast(`Demo: ${what} wird hier nicht gespeichert.`);

  // ---------- Zustand ----------
  const profiles = D.profiles;
  const profile = (id) => profiles.find((p) => p.id === Number(id));
  const events = clone(D.events);
  // Beispieltermine des Familienkalenders sind wie in der App ganz änderbar (Serie = gleicher Name ohne Datum)
  const seriesOf = (id) => String(id).replace(/-\d{4}-\d{2}-\d{2}$/, "");
  const seriesCount = {};
  for (const e of events) seriesCount[seriesOf(e.id)] = (seriesCount[seriesOf(e.id)] || 0) + 1;
  for (const e of events) if (e.calendar === "familie" && !e.birthday) { e.editable = true; e.recurring = !String(e.id).startsWith("app-") && seriesCount[seriesOf(e.id)] > 1; }
  const notes = {};
  const birthdays = [
    { id: 1, name: "Lena", day: 21, month: 12, year: 2020 },
    { id: 2, name: "Oma Gerda", day: 9, month: 1, year: 1957 },
    { id: 3, name: "Herbert", day: 3, month: 2, year: 1988 },
  ];
  const monday = addDays(D.today, -((new RealDate(`${D.today}T12:00:00`).getDay() + 6) % 7));
  const homeoffice = [
    { day: addDays(monday, 1), profile_id: 1 }, { day: addDays(monday, 3), profile_id: 1 },
    { day: addDays(monday, 4), profile_id: 2 }, { day: addDays(monday, 9), profile_id: 2 },
  ];
  const lists = clone(D.lists);
  const wishes = clone(D.wishes);
  const meals = clone(D.meals);
  const categories = clone(D.budget_categories);
  const expenses = clone(D.expenses);
  const receipts = clone(D.receipts);
  for (const r of receipts.receipts) r.image = `dateien/beleg-${r.id}.pdf`;
  for (const e of expenses) if (e.receipt_id) e.receipt_image = `dateien/beleg-${e.receipt_id}.pdf`;

  let kidCopilotOn = true;   // Copilot in der Kinder-Ansicht (Schalter der Eltern)
  const start = new URLSearchParams(location.search).get("rolle");
  const session = {
    device: true,
    profileId: start === "kind" ? 3 : start === "eltern" ? 1 : null,
    until: start === "eltern" ? Infinity : 0,
    remember: start === "eltern",
    kitchen: start === "kueche",
  };

  // Kalender am Smartphone startet in der Demo mit „Monat, Tag darunter“ (eigener Stern des Besuchers geht vor)
  try { if (!localStorage.getItem("fd-kalender-ansicht")) localStorage.setItem("fd-kalender-ansicht", "monthday"); } catch { /* ohne Speicher: Liste */ }

  // ---------- Anmeldung ----------
  const unlocked = () => {
    const p = profile(session.profileId);
    return !!p && p.role === "parent" && session.until > DemoDate.now();
  };
  function me() {
    const p = profile(session.profileId) ?? null;
    const u = unlocked();
    const locksAt = u && !session.remember ? Math.floor(session.until / 1000) : null;
    return { profile: p, parent_unlocked: u, kitchen: session.kitchen, locks_at: locksAt,
      locks_in: locksAt === null ? null : locksAt - Math.floor(DemoDate.now() / 1000),
      copilot: !!p && !session.kitchen && (p.role === "parent" || kidCopilotOn), ...(p?.role === "parent" ? { device_settings: {} } : {}) };
  }
  function currentProfile() {
    const p = profile(session.profileId);
    if (!p) fail(401, "Profil wählen", "profile_required");
    if (p.role === "parent") {
      if (!unlocked()) fail(401, "Eltern-PIN nötig", "pin_required");
      if (!session.remember) session.until = DemoDate.now() + (session.kitchen ? 2 : 10) * 60000;
    }
    return p;
  }
  function requireParent() {
    const p = currentProfile();
    if (p.role !== "parent") fail(403, "Nur für Eltern");
    return p;
  }
  const listAccess = () => (session.kitchen ? (unlocked() ? profile(session.profileId).name : "Küche") : requireParent().name);
  function checkPin(p, pin) {
    if (String(pin) !== "1234") fail(401, "PIN stimmt nicht (in der Demo: 1234)", "pin_required");
  }

  // ---------- Kalender ----------
  function birthdayEvents(from, to) {
    const out = [];
    for (let y = Number(from.slice(0, 4)); y <= Number(to.slice(0, 4)); y++) {
      for (const b of birthdays) {
        const day = `${y}-${pad(b.month)}-${pad(b.day)}`;
        if (day < from || day >= to) continue;
        const age = b.year ? y - b.year : null;
        out.push({ id: `bday-${b.id}-${y}`, title: `Geburtstag ${b.name}`, image: "🎂", start: atom(day), end: atom(addDays(day, 1)),
          all_day: true, location: "", description: age > 0 ? `wird ${age}` : "", calendar: "familie", profile_ids: [], editable: false,
          recurring: false, birthday: { id: b.id, name: b.name, age: age > 0 ? age : null, year: b.year }, note: "", bring: "", pickup: "" });
      }
    }
    return out;
  }
  function calendar(q) {
    const p = session.kitchen ? null : currentProfile();
    const days = Math.max(1, Math.min(31, parseInt(q.get("days") ?? "7", 10) || 7));
    const from = q.get("from") || today();
    const to = addDays(from, days);
    const list = [...birthdayEvents(from, to), ...events.filter((e) => new Date(e.end) > new Date(`${from}T00:00`) && new Date(e.start) < new Date(`${to}T00:00`))]
      .sort((a, b) => (a.start < b.start ? -1 : a.start > b.start ? 1 : (b.all_day - a.all_day)));
    if (p && p.role === "child") {
      return list.filter((e) => e.calendar === "familie" && (!e.profile_ids.length || e.profile_ids.includes(p.id))).map((e) => {
        const k = { id: e.id, title: e.title, image: e.image, start: e.start, all_day: e.all_day || e.start.slice(0, 10) < today(), sleeps: Math.max(0, dayDiff(today(), e.start.slice(0, 10))) };
        if (e.birthday) k.birthday = { name: e.birthday.name, age: e.birthday.age };
        return k;
      });
    }
    return list.filter((e) => !session.kitchen || e.calendar === "familie")
      .map((e) => ({ ...e, ...(notes[e.id] ?? { note: e.note ?? "", bring: e.bring ?? "", pickup: e.pickup ?? "" }), reminder: e.id in reminders ? reminders[e.id] : (e.reminder ?? null) }));
  }
  function eventInput(b) {
    const title = text(b.title, 120);
    if (!title) fail(400, "title fehlt");
    const date = text(b.date, 10);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) fail(400, "date im Format JJJJ-MM-TT");
    const time = text(b.time, 5), endTime = text(b.end_time, 5);
    for (const t of [time, endTime]) if (t && !/^([01]\d|2[0-3]):[0-5]\d$/.test(t)) fail(400, "Uhrzeit im Format HH:MM");
    const extra = Math.max(0, Math.min(366, Math.trunc(Number(b.extra_days) || 0)));
    let s, e;
    if (!time) { s = atom(date); e = atom(addDays(date, 1 + extra)); } else {
      s = atom(date, time);
      let et = endTime;
      if (!et) { const [h, m] = time.split(":").map(Number); et = `${pad(Math.min(23, h + 1))}:${pad(m)}`; }
      if (!extra && et <= time) fail(400, "Das Ende muss nach dem Beginn liegen");
      e = atom(addDays(date, extra), et);
    }
    const pids = Array.isArray(b.profile_ids) ? b.profile_ids.map(Number) : [];
    return { title, start: s, end: e, all_day: !time, profile_ids: pids, location: text(b.location, 120), description: text(b.description, 500) };
  }
  function saveEvent(id, b, image) {
    const inp = eventInput(b);
    let e = events.find((x) => x.id === id);
    if (!e) {
      e = { id, image: image || text(b.image, 16) || "📅", calendar: "familie", editable: true, recurring: false, birthday: null, note: "", bring: "", pickup: "" };
      events.push(e);
    }
    Object.assign(e, inp);
    events.sort((a, c) => (a.start < c.start ? -1 : 1));
    return e;
  }

  // ---------- Listen ----------
  const findList = (id) => lists.find((l) => l.id === Number(id)) ?? fail(404, "Liste nicht gefunden");
  const shopping = () => lists.find((l) => l.kind === "shopping");
  // Einkaufsliste nach dem Laufweg im Supermarkt (wie Aisles.php, Tabelle aus demo-laufweg.js)
  const AI = window.DEMO_AISLES;
  const aisleIndex = new Map();
  for (const [key, , , words] of AI.aisles) for (const w of words) aisleIndex.set(w, key);
  const aisleWord = (word) => {
    let best = null, score = [0, 0];
    for (const [kw, key] of aisleIndex) {
      const len = kw.length;
      let end;
      if (new RegExp(`${kw}(e|n|en|er|s|es)?$`).test(word)) {
        if (len < 3 && !new RegExp(`^${kw}(er)?$|${kw}er$`).test(word)) continue;
        end = word.length;
      } else if (len >= 3 && word.startsWith(kw)) end = len;
      else if (len >= 5 && word.lastIndexOf(kw) >= 0) end = word.lastIndexOf(kw) + len;
      else continue;
      if (end > score[0] || (end === score[0] && len > score[1])) { score = [end, len]; best = [kw, key]; }
    }
    return best;
  };
  const aisleMatch = (text) => {
    let flavour = null;
    for (const word of text.split(/[^a-z]+/).filter(Boolean).reverse()) {
      const hit = aisleWord(word);
      if (!hit) continue;
      if (hit[1] !== "obst" && !AI.flavours.includes(hit[0])) return hit[1];
      flavour ??= hit[1];
    }
    return flavour;
  };
  const aisleOf = (title) => {
    let t = title.toLowerCase().replace(/[äöüßéèêî]/g, (c) => ({ ä: "ae", ö: "oe", ü: "ue", ß: "ss", é: "e", è: "e", ê: "e", î: "i" })[c]);
    t = t.replace(/[^a-z0-9/,(]+/g, " ").trim();
    let key = /\btk\b|tiefkuehl|tiefgekuehlt|tiefgefroren|\bgefroren/.test(t) ? AI.frozen : AI.phrases.find(([re]) => new RegExp(re).test(t))?.[1];
    if (!key) key = aisleMatch(t.split(/\s(?:fuer|mit|ohne|zum|zur|aus|von|in)\s|[/,(]/)[0]) ?? aisleMatch(t) ?? AI.other;
    const rank = AI.aisles.findIndex(([k]) => k === key);
    return { rank, name: AI.aisles[rank][1], icon: AI.aisles[rank][2] };
  };
  const sortItems = (l) => {
    if (l.kind === "shopping") for (const i of l.items) i.aisle = aisleOf(i.title);
    l.items.sort((a, b) => (a.done - b.done) || (l.kind === "shopping"
      ? (a.done ? 0 : a.aisle.rank - b.aisle.rank) || (a.created_at < b.created_at ? 1 : a.created_at > b.created_at ? -1 : b.id - a.id) : a.id - b.id));
    return l.items;
  };
  const listOut = (l) => ({ ...l, items: sortItems(l).slice(), total_count: l.items.length, open_count: l.items.filter((i) => !i.done).length });
  const listSummary = (l) => { const { items, ...rest } = listOut(l); return rest; };
  function allLists() {
    return lists.slice().sort((a, b) => ((b.kind === "shopping") - (a.kind === "shopping")) || (a.template - b.template)
      || a.name.localeCompare(b.name, "de", { sensitivity: "base" }) || a.id - b.id).map(listSummary);
  }
  function addItem(l, b, by) {
    const title = text(b.title, 200);
    if (!title) fail(400, "title fehlt");
    const item = { id: nextId(), list_id: l.id, title, quantity: text(b.quantity, 50), done: false, added_by: by, created_at: nowSql(), done_at: null };
    l.items.push(item);
    return item;
  }
  const findItem = (l, id) => l.items.find((i) => i.id === Number(id)) ?? fail(404, "Eintrag nicht gefunden");
  function updateItem(l, id, b) {
    const i = findItem(l, id);
    if ("done" in b) { i.done = !!b.done; i.done_at = i.done ? nowSql() : null; }
    if ("title" in b) { const t = text(b.title, 200); if (!t) fail(400, "title darf nicht leer sein"); i.title = t; }
    if ("quantity" in b) i.quantity = text(b.quantity, 50);
    return i;
  }
  const deleteItem = (l, id) => { findItem(l, id); l.items = l.items.filter((i) => i.id !== Number(id)); return { deleted: Number(id) }; };
  const clearDone = (l) => { const n = l.items.filter((i) => i.done).length; l.items = l.items.filter((i) => !i.done); return { deleted: n }; };

  // ---------- Wünsche ----------
  function suggested(when) {
    const t = today(), dow = new RealDate(`${t}T12:00:00`).getDay();
    if (when === "heute") return t;
    if (when === "morgen") return addDays(t, 1);
    if (when === "wochenende") return dow === 6 || dow === 0 ? t : addDays(t, 6 - dow);
    return null;
  }
  const wishOut = (w) => ({ ...w, suggested_date: suggested(w.when) });
  const recent = (w) => w.status === "open" || (w.decided_at && dayDiff(w.decided_at.slice(0, 10), today()) <= 14);
  const sortWishes = (a) => a.sort((x, y) => ((y.status === "open") - (x.status === "open")) || (x.created_at < y.created_at ? 1 : -1) || y.id - x.id).map(wishOut);
  function addWish(childId, b) {
    const kind = b.kind;
    if (!["shopping", "event", "meal", "dream"].includes(kind)) fail(400, "kind muss shopping, event, meal oder dream sein");
    const title = text(b.title, 80);
    if (!title) fail(400, "title fehlt");
    const when = kind === "event" || kind === "meal" ? String(b.when ?? "") : "";
    const same = wishes.find((w) => w.profile_id === childId && w.status === "open" && w.kind === kind && w.title === title);
    if (same) return [wishOut(same), false];
    if (wishes.filter((w) => w.profile_id === childId && w.status === "open").length >= 10) fail(429, "Erst auf die Antwort zu den anderen Wünschen warten", "too_many_wishes");
    const w = { id: nextId(), profile_id: childId, profile_name: profile(childId).name, kind, title, image: text(b.image, 16) || "⭐", when,
      status: "open", answer: "", decided_by: null, decided_at: null, created_at: nowSql() };
    wishes.unshift(w);
    return [wishOut(w), true];
  }
  function decideWish(id, b, by) {
    const w = wishes.find((x) => x.id === Number(id)) ?? fail(404, "Wunsch nicht gefunden");
    if (!["accepted", "declined"].includes(b.status)) fail(400, "status muss accepted oder declined sein");
    if (w.status !== "open") fail(409, "Über diesen Wunsch wurde schon entschieden");
    if (b.status === "accepted") {
      const date = b.date || suggested(w.when);
      if (w.kind === "shopping") addItem(shopping(), { title: w.title }, `Wunsch von ${w.profile_name}`);
      if ((w.kind === "event" || w.kind === "meal") && !date) fail(400, "Für diesen Wunsch bitte ein Datum (date, JJJJ-MM-TT) angeben");
      if (w.kind === "event") {
        const id2 = `app-${nextId()}`;
        let endTime = "";
        if (b.time) { const [h, m] = b.time.split(":").map(Number); endTime = `${pad(Math.min(23, h + 2))}:${pad(m)}`; }
        saveEvent(id2, { title: w.title, date, time: b.time || "", end_time: endTime, profile_ids: [w.profile_id], description: `Wunsch von ${w.profile_name}` }, w.image);
      }
      if (w.kind === "meal") saveMeal(null, { day: date, slot: b.slot || "abend", title: w.title, image: w.image, note: `Wunsch von ${w.profile_name}` }, by, w);
    }
    Object.assign(w, { status: b.status, answer: text(b.answer, 200), decided_by: by, decided_at: nowSql() });
    return wishOut(w);
  }

  // ---------- Essensplan ----------
  const sortMeals = () => meals.sort((a, b) => (a.day < b.day ? -1 : a.day > b.day ? 1 : ((a.slot === "abend") - (b.slot === "abend")) || a.id - b.id));
  function saveMeal(id, b, by, wish = null) {
    const old = id ? meals.find((m) => m.id === Number(id)) ?? fail(404, "Essen nicht gefunden") : null;
    const v = { day: old?.day, slot: old?.slot, title: old?.title, image: old?.image, note: old?.note, ...b };
    if (!/^\d{4}-\d{2}-\d{2}$/.test(v.day ?? "")) fail(400, "day im Format JJJJ-MM-TT");
    if (!["mittag", "abend"].includes(v.slot ?? "abend")) fail(400, "slot muss mittag oder abend sein");
    const title = text(v.title, 80);
    if (!title) fail(400, "Was gibt es? (title fehlt)");
    const m = old ?? { id: nextId(), wish_id: wish?.id ?? null, wished_by: wish?.profile_id ?? null, wished_by_name: wish?.profile_name ?? null, created_by: by };
    Object.assign(m, { day: v.day, slot: v.slot ?? "abend", title, image: text(v.image, 16) || "🍽️", note: text(v.note, 200) });
    if (!old) meals.push(m);
    sortMeals();
    return m;
  }
  function listMeals(q) {
    const t = today();
    const from = q.get("from") || addDays(t, -((new RealDate(`${t}T12:00:00`).getDay() + 6) % 7));
    const days = parseInt(q.get("days") ?? "7", 10);
    if (!(days >= 1 && days <= 42)) fail(400, "days zwischen 1 und 42");
    const to = addDays(from, days - 1);
    return { from, to, today: t, meals: meals.filter((m) => m.day >= from && m.day <= to) };
  }

  // ---------- Ausgaben ----------
  const monthOf = (q) => q.get("month") || today().slice(0, 7);
  function budgetSummary(q) {
    const month = monthOf(q);
    let tl = 0, ts = 0;
    const cats = categories.slice().sort((a, b) => a.name.localeCompare(b.name, "de")).map((c) => {
      const spent = expenses.filter((e) => e.category_id === c.id && e.spent_on.startsWith(month)).reduce((s, e) => s + e.amount_cents, 0);
      const limit = c.monthly_limit_cents;
      tl += limit; ts += spent;
      const ratio = limit ? Math.round(spent / limit * 1000) / 1000 : 0;
      return { id: c.id, name: c.name, monthly_limit_cents: limit, spent_cents: spent, ratio, warning: limit > 0 && ratio >= 0.8,
        tax_default: /\b(arzneimittel|medizinische leistung(en)?)\b/iu.test(c.name) };   // wie App::taxByDefault
    });
    return { month, categories: cats, total_limit_cents: tl, total_spent_cents: ts };
  }
  function expenseInput(b) {
    const cat = categories.find((c) => c.id === Number(b.category_id));
    if (!Number.isInteger(Number(b.amount_cents)) || !cat) fail(400, "category_id und amount_cents (ganze Zahl in Cent) nötig");
    if (Number(b.amount_cents) === 0) fail(400, "Betrag darf nicht 0 sein");
    const spent = text(b.spent_on, 10) || today();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(spent)) fail(400, "spent_on im Format JJJJ-MM-TT");
    const pids = Array.isArray(b.profile_ids) ? b.profile_ids.map(Number).filter((id) => profiles.some((p) => p.id === id)) : undefined;
    return { category_id: cat.id, category: cat.name, amount_cents: Number(b.amount_cents), description: text(b.description, 200), spent_on: spent, tax: b.tax ? 1 : 0,
      ...(pids !== undefined ? { profile_ids: pids } : {}) };
  }

  // ---------- Router ----------
  const routes = [];
  const on = (method, pattern, fn) => routes.push([method, pattern, fn]);

  on("POST", /^\/auth\/login$/, () => me());
  on("POST", /^\/auth\/logout$/, () => { toast("Demo: Abmelden ist hier nicht nötig, das Gerät bleibt angemeldet."); session.profileId = null; session.kitchen = false; return {}; });
  on("GET", /^\/auth\/me$/, () => me());
  on("POST", /^\/auth\/profile$/, ({ body }) => {
    const p = profile(body.profile_id) ?? fail(404, "Unbekanntes Profil");
    if (session.kitchen && p.role !== "parent") fail(409, "Am Küchen-Display gibt es keine Kinder-Profile");
    if (p.role === "parent") checkPin(p, body.pin ?? "");
    session.profileId = p.id;
    session.remember = !session.kitchen && !!body.remember;
    session.until = p.role === "parent" ? (session.remember ? Infinity : DemoDate.now() + (session.kitchen ? 2 : 10) * 60000) : 0;
    return { profile: p, parent_unlocked: p.role === "parent" };
  });
  on("DELETE", /^\/auth\/profile$/, () => { session.profileId = null; session.until = 0; session.remember = false; return me(); });
  on("POST", /^\/auth\/lock$/, () => { if (session.kitchen) session.profileId = null; session.until = 0; session.remember = false; return me(); });
  on("POST", /^\/auth\/kitchen$/, ({ body }) => {
    const p = profile(body.profile_id);
    if (!p || p.role !== "parent") fail(403, "Nur Eltern können das Küchen-Display einrichten");
    checkPin(p, body.pin ?? "");
    Object.assign(session, { kitchen: true, profileId: null, until: 0, remember: false });
    return me();
  });
  on("DELETE", /^\/auth\/kitchen$/, () => { requireParent(); Object.assign(session, { kitchen: false, profileId: null, until: 0, remember: false }); return me(); });
  on("GET", /^\/auth\/passkeys$/, () => []);
  on("*", /^\/auth\/passkey/, () => fail(409, "Fingerabdruck und Face ID gibt es in der Demo nicht. PIN: 1234"));

  on("GET", /^\/profiles$/, () => profiles);
  on("GET", /^\/profiles\/\d+\/photo$/, () => fail(404, "Kein Foto"));

  on("GET", /^\/calendar$/, ({ q }) => calendar(q));
  on("POST", /^\/calendar\/events$/, ({ body }) => { requireParent(); return saveEvent(`app-${nextId()}`, body); });
  const editableEvent = (id) => {
    const e = events.find((x) => x.id === id) ?? fail(404, "Termin nicht gefunden");
    if (!e.editable) fail(403, "Dieser Termin lässt sich hier nicht ändern.");
    return e;
  };
  on("PATCH", /^\/calendar\/events\/([^/?]+)$/, ({ m, body }) => {
    requireParent();
    const id = decodeURIComponent(m[1]); const e = editableEvent(id);
    const out = saveEvent(id, body);
    if (e.recurring) e.recurring = false; // nur dieser eine Termin der Serie
    return out;
  });
  on("DELETE", /^\/calendar\/events\/([^/?]+)$/, ({ m, q }) => {
    requireParent();
    const id = decodeURIComponent(m[1]); const e = editableEvent(id);
    if (q.get("serie") === "1" && e.recurring) {
      const s = seriesOf(id);
      for (let i = events.length - 1; i >= 0; i--) if (events[i].recurring && seriesOf(events[i].id) === s) events.splice(i, 1);
    } else events.splice(events.indexOf(e), 1);
    return { deleted: id };
  });
  const reminders = {};
  on("PUT", /^\/calendar\/([^/]+)\/reminder$/, ({ m, body }) => {
    requireParent();
    const id = decodeURIComponent(m[1]);
    reminders[id] = body.minutes == null || body.minutes === "" ? null : Number(body.minutes);
    if (reminders[id] != null) window.demoToast?.("In der echten App kommt die Erinnerung als Mitteilung aufs Smartphone.");
    return { event_id: id, minutes: reminders[id] };
  });
  on("PUT", /^\/calendar\/([^/]+)\/note$/, ({ m, body }) => {
    requireParent();
    const id = decodeURIComponent(m[1]);
    notes[id] = { note: text(body.note, 1000), bring: text(body.bring, 1000), pickup: text(body.pickup, 1000) };
    return { event_id: id, ...notes[id] };
  });

  on("GET", /^\/homeoffice$/, ({ q }) => {
    if (!session.kitchen) currentProfile();
    const from = q.get("from") ?? "", days = parseInt(q.get("days") ?? "7", 10);
    const to = addDays(from, days - 1);
    return homeoffice.filter((h) => h.day >= from && h.day <= to).sort((a, b) => (a.day < b.day ? -1 : a.day > b.day ? 1 : a.profile_id - b.profile_id));
  });
  on("PUT", /^\/homeoffice$/, ({ body }) => {
    listAccess();
    const pid = Number(body.profile_id);
    if (profile(pid)?.role !== "parent") fail(400, "Homeoffice nur für Eltern");
    const i = homeoffice.findIndex((h) => h.day === body.day && h.profile_id === pid);
    if (body.on && i < 0) homeoffice.push({ day: body.day, profile_id: pid });
    if (!body.on && i >= 0) homeoffice.splice(i, 1);
    return { day: body.day, profile_id: pid, on: !!body.on };
  });

  on("GET", /^\/birthdays$/, () => { if (!session.kitchen) requireParent(); return birthdays.slice().sort((a, b) => a.month - b.month || a.day - b.day || a.name.localeCompare(b.name)); });
  const bdayInput = (b) => {
    const name = text(b.name, 80);
    if (!name) fail(400, "Bitte einen Namen eingeben (höchstens 80 Zeichen).");
    const day = Number(b.day), month = Number(b.month);
    if (!(day >= 1 && day <= 31 && month >= 1 && month <= 12)) fail(400, "Bitte ein gültiges Datum eingeben.");
    const year = b.year === null || b.year === "" || b.year === undefined ? null : Number(b.year);
    return { name, day, month, year };
  };
  on("POST", /^\/birthdays$/, ({ body }) => { requireParent(); const b = { id: nextId(), ...bdayInput(body) }; birthdays.push(b); return b; });
  on("PATCH", /^\/birthdays\/(\d+)$/, ({ m, body }) => {
    requireParent();
    const b = birthdays.find((x) => x.id === Number(m[1])) ?? fail(404, "Geburtstag nicht gefunden");
    return Object.assign(b, bdayInput(body));
  });
  on("DELETE", /^\/birthdays\/(\d+)$/, ({ m }) => {
    requireParent();
    const i = birthdays.findIndex((x) => x.id === Number(m[1]));
    if (i < 0) fail(404, "Geburtstag nicht gefunden");
    birthdays.splice(i, 1);
    return { deleted: Number(m[1]) };
  });

  // Einkaufsliste (Kurzform) und Listen
  on("GET", /^\/shopping$/, () => { listAccess(); return sortItems(shopping()).slice(); });
  on("POST", /^\/shopping$/, ({ body }) => addItem(shopping(), body, listAccess()));
  on("DELETE", /^\/shopping\/done$/, () => { listAccess(); return clearDone(shopping()); });
  on("PATCH", /^\/shopping\/(\d+)$/, ({ m, body }) => { listAccess(); return updateItem(shopping(), m[1], body); });
  on("DELETE", /^\/shopping\/(\d+)$/, ({ m }) => { listAccess(); return deleteItem(shopping(), m[1]); });
  on("GET", /^\/lists$/, () => { listAccess(); return allLists(); });
  on("POST", /^\/lists$/, ({ body }) => {
    const by = listAccess();
    const src = body.from_id !== undefined ? findList(body.from_id) : null;
    const name = text(body.name, 80) || src?.name || fail(400, "name fehlt");
    const l = { id: nextId(), name, icon: text(body.icon, 16) || src?.icon || "📝", kind: "custom", template: !!body.template, created_by: by, items: [] };
    if (src) for (const i of src.items) l.items.push({ ...i, id: nextId(), list_id: l.id, done: false, done_at: null });
    lists.push(l);
    return listOut(l);
  });
  on("GET", /^\/lists\/(\d+)$/, ({ m }) => { listAccess(); return listOut(findList(m[1])); });
  on("PATCH", /^\/lists\/(\d+)$/, ({ m, body }) => {
    listAccess();
    const l = findList(m[1]);
    if ("name" in body) { const n = text(body.name, 80); if (!n) fail(400, "name darf nicht leer sein"); l.name = n; }
    if ("icon" in body) l.icon = text(body.icon, 16) || "📝";
    if ("template" in body) { if (l.kind === "shopping" && body.template) fail(409, "Die Einkaufsliste kann keine Vorlage sein"); l.template = !!body.template; }
    return listOut(l);
  });
  on("DELETE", /^\/lists\/(\d+)$/, ({ m }) => {
    listAccess();
    const l = findList(m[1]);
    if (l.kind === "shopping") fail(409, "Die Einkaufsliste kann nicht gelöscht werden");
    lists.splice(lists.indexOf(l), 1);
    return { deleted: l.id };
  });
  on("POST", /^\/lists\/(\d+)\/reset$/, ({ m }) => { listAccess(); const l = findList(m[1]); for (const i of l.items) { i.done = false; i.done_at = null; } return listOut(l); });
  on("POST", /^\/lists\/(\d+)\/items$/, ({ m, body }) => addItem(findList(m[1]), body, listAccess()));
  on("DELETE", /^\/lists\/(\d+)\/items\/done$/, ({ m }) => { listAccess(); return clearDone(findList(m[1])); });
  on("PATCH", /^\/lists\/(\d+)\/items\/(\d+)$/, ({ m, body }) => { listAccess(); return updateItem(findList(m[1]), m[2], body); });
  on("DELETE", /^\/lists\/(\d+)\/items\/(\d+)$/, ({ m }) => { listAccess(); return deleteItem(findList(m[1]), m[2]); });

  // Ausgaben
  on("GET", /^\/budget$/, ({ q }) => { requireParent(); return budgetSummary(q); });
  on("GET", /^\/budget\/expenses$/, ({ q }) => {
    requireParent();
    const month = monthOf(q), cat = q.get("category_id");
    return expenses.filter((e) => e.spent_on.startsWith(month) && (!cat || e.category_id === Number(cat)))
      .sort((a, b) => (a.spent_on < b.spent_on ? 1 : a.spent_on > b.spent_on ? -1 : b.id - a.id));
  });
  on("POST", /^\/budget\/expenses$/, ({ body }) => {
    const p = requireParent();
    const e = { id: nextId(), profile_ids: [], ...expenseInput(body), source: "manual", created_by: p.id, created_at: nowSql(), created_by_name: p.name,
      receipt_id: null, receipt_mime: null, receipt_image: null, receipt_name: null };
    expenses.unshift(e);
    return e;
  });
  on("PATCH", /^\/budget\/expenses\/(\d+)$/, ({ m, body }) => {
    requireParent();
    const e = expenses.find((x) => x.id === Number(m[1])) ?? fail(404, "Ausgabe nicht gefunden");
    return Object.assign(e, expenseInput(body));
  });
  on("DELETE", /^\/budget\/expenses\/(\d+)$/, ({ m }) => {
    requireParent();
    const i = expenses.findIndex((x) => x.id === Number(m[1]));
    if (i < 0) fail(404, "Ausgabe nicht gefunden");
    expenses.splice(i, 1);
    return { deleted: Number(m[1]) };
  });
  // Kontoauszug einlesen: erfundener Beispiel-Auszug (statt PDF), Prüfen und Übernehmen wie in der echten App
  const imported = new Set();
  const FIXED = [[/miete|wohnbau/i, "Miete + NK"], [/stadtwerke|strom/i, "Strom"], [/versicherung/i, "Haftpflicht"], [/mobilfunk|telefon/i, "Mobilfunkvertrag"]];
  window.demoStatement = async () => {
    const m = today().slice(0, 7);
    const b = (day, cents, kind, title, text, debit = true) => ({ date: `${m}-${String(day).padStart(2, "0")}`, amount_cents: cents, debit, kind, title, text, key: `demo-${day}-${cents}` });
    return {
      period: { from: `${m}-01`, to: today() },
      pages: 1,
      transactions: [
        b(1, 318000, "Gutschrift", "Gehalt Musterfirma GmbH", "Lohn/Gehalt 12/2026", false),
        b(1, 129000, "Dauerauftrag", "Wohnbau Beispielstadt eG", "Miete inkl. Nebenkosten"),
        b(2, 6418, "Kartenzahlung", "REWE Markt", "Kartenzahlung girocard"),
        b(4, 7740, "Kartenzahlung", "EDEKA Center", "Kartenzahlung girocard"),
        b(5, 2345, "Kartenzahlung", "Apotheke am Markt", "Kartenzahlung girocard"),
        b(6, 10000, "Bargeld", "Geldautomat Sparkasse", "Bargeldauszahlung"),
        b(8, 3995, "Lastschrift", "Zalando SE", "Bestellung Kinderjacke"),
        b(8, 51000, "Gutschrift", "Familienkasse", "Kindergeld 12/2026", false),
        b(9, 8900, "Lastschrift", "Stadtwerke Beispielstadt", "Abschlag Strom"),
        b(10, 1870, "Kartenzahlung", "dm-drogerie markt", "Kartenzahlung girocard"),
        b(12, 3200, "Kartenzahlung", "Kino am Stadtpark", "Kartenzahlung girocard"),
        b(13, 860, "Kartenzahlung", "Bäckerei Sonnenschein", "Kartenzahlung girocard"),
        b(15, 6412, "Kartenzahlung", "Aral Tankstelle", "Kartenzahlung girocard"),
      ].filter((t) => t.date <= today()),
    };
  };
  const days = (a, b) => Math.abs(new Date(`${a}T12:00`) - new Date(`${b}T12:00`)) / 864e5;
  on("POST", /^\/budget\/statement\/check$/, ({ body }) => {
    requireParent();
    return { rows: (body.rows || []).map((r, index) => {
      const dup = expenses.find((e) => e.amount_cents === r.amount_cents && days(e.spent_on, r.date) <= 3);
      const fx = FIXED.find(([re]) => re.test(`${r.title} ${r.text}`));
      return { index, imported: imported.has(r.key), duplicate: dup ? { id: dup.id, description: dup.description, spent_on: dup.spent_on } : null,
        fixed: fx ? { name: fx[1], by: "name" } : null, category_id: null };
    }) };
  });
  on("POST", /^\/budget\/statement\/import$/, ({ body }) => {
    const p = requireParent();
    let added = 0, skipped = 0; const ids = [];
    for (const r of body.rows || []) {
      if (imported.has(r.key)) { skipped++; continue; }
      imported.add(r.key);
      const e = { id: nextId(), profile_ids: [], ...expenseInput({ category_id: r.category_id, amount_cents: r.amount_cents, description: r.title, spent_on: r.date, profile_ids: r.profile_ids }),
        source: "statement", created_by: p.id, created_at: nowSql(), created_by_name: p.name, receipt_id: null, receipt_mime: null, receipt_image: null, receipt_name: null };
      expenses.unshift(e); ids.push(e.id); added++;
    }
    return { added, skipped, ids };
  });
  // Essens-Vorschläge (in der echten App aus dem, was die Familie oft kocht); hier erfundene Beispiele
  const IDEAS = [
    ["Nudel-Schinken-Gratin", "Nudelauflauf", "🧀", "11× gekocht, zuletzt vor 5 Wochen"],
    ["Erbsen-Risotto", "Risotto", "🍚", "9× gekocht, mögen die Kinder"],
    ["Brokkoli-Hackfleisch-Auflauf", "Auflauf", "🥦", "8× gekocht, zuletzt vor 6 Wochen"],
    ["Kartoffelsuppe mit Würstchen", "Suppe", "🥣", "passt zur Jahreszeit"],
    ["Lachs mit Zitronenreis", "Fisch", "🐟", "7× gekocht, lange nicht mehr"],
  ];
  on("GET", /^\/recipes\/suggestions$/, () => {
    const pick = (list, fav) => list.map(([title, kid_title, emoji, reason], i) => ({ id: `demo-${fav ? "f" : "n"}${i}`, title, kid_title, image: emoji, emoji, reason, kids: true }));
    return { favorites: pick(IDEAS.slice(0, 3), true), new: pick(IDEAS.slice(3), false) };
  });
  on("GET", /^\/recipes\/kid-favorites$/, () => []);

  // KiTa-Speiseplan: aufgenommene Tage (erfundene Gerichte), Abruf beim Caterer gibt es nur in der echten App
  const kita = clone(D.kita ?? { children: [], days: [] });
  for (const c of kita.children) { c.checked_at = Math.floor(DemoDate.now() / 1000) - 3600; c.url = "https://speiseplan.beispiel/kita.pdf"; }
  const kitaOut = (q) => {
    const from = q.get("from") ?? today(), days = Math.min(62, parseInt(q.get("days") ?? "7", 10) || 7);
    const to = addDays(from, days - 1);
    return { today: today(), children: clone(kita.children), days: kita.days.filter((d) => d.day >= from && d.day <= to), pending: [] };
  };
  on("GET", /^\/kita$/, ({ q }) => { if (!session.kitchen) currentProfile(); return kitaOut(q); });
  on("POST", /^\/kita\/check$/, () => { toast("In der echten App holt sie jetzt den neuesten Speiseplan vom Caterer."); return { children: clone(kita.children) }; });
  on("PUT", /^\/kita\/children\/(\d+)$/, () => { requireParent(); toast("Demo: Den Link zum Speiseplan tragt ihr in der echten App einmal je Kind ein."); return { children: clone(kita.children) }; });
  on("GET", /^\/kita\/files\//, () => fail(404, "In der Demo gibt es keine Original-PDF."));

  // Widget, Termin-Dateien, Arbeitstermine: nur in der echten App
  // Küchen-Timer: in der echten App per Alexa gestellt; die Demo zeigt einen laufenden Kuchen-Timer
  const timerStart = Date.now() - 9 * 60_000;
  let timerOn = true;
  on("GET", /^\/timers$/, () => ({ enabled: true, timers: timerOn ? [{ id: 1, label: "Kuchen", seconds: 25 * 60, remaining: Math.max(0, Math.round((timerStart + 25 * 60_000 - Date.now()) / 1000)) }] : [] }));
  on("DELETE", /^\/timers\/\d+$/, () => { timerOn = false; return { deleted: 1 }; });

  on("GET", /^\/widget\/tokens$/, () => { requireParent(); return []; });
  on("POST", /^\/widget\/tokens$/, () => fail(403, "Das Widget für den Startbildschirm lässt sich nur mit der echten App koppeln."));
  on("POST", /^\/calendar\/ics$/, () => fail(403, "Termin-Dateien (z. B. vom Friseur) übernimmt die echte App direkt vom Smartphone. In der Demo bitte von Hand eintragen."));
  on("GET", /^\/termin-postfach$/, () => ({ active: true, last: { ok: true, at: Math.floor(DemoDate.now() / 1000) - 1800, imported: 1, updated: 0, deleted: 0 } }));
  on("POST", /^\/termin-postfach\/abrufen$/, () => { toast("In der echten App holt sie jetzt weitergeleitete Arbeitstermine aus dem Postfach."); return {}; });

  on("POST", /^\/budget\/expenses\/\d+\/receipt$/, () => fail(403, "In der Demo werden keine Fotos oder Dateien hochgeladen. Die Ausgabe selbst ist gespeichert."));
  on("GET", /^\/budget\/categories$/, () => {
    requireParent();
    return categories.map((c) => ({ ...c, used: expenses.filter((e) => e.category_id === c.id).length }));
  });
  on("POST", /^\/budget\/categories$/, ({ body }) => {
    requireParent();
    const name = text(body.name, 80), limit = Number(body.monthly_limit_cents ?? 0);
    if (!name || !(limit >= 0)) fail(400, "name und ein Limit >= 0 nötig");
    if (categories.some((c) => c.name === name)) fail(409, "Kategorie gibt es schon");
    const c = { id: nextId(), name, monthly_limit_cents: limit };
    categories.push(c);
    return c;
  });
  on("PATCH", /^\/budget\/categories\/(\d+)$/, ({ m, body }) => {
    requireParent();
    const c = categories.find((x) => x.id === Number(m[1])) ?? fail(404, "Kategorie nicht gefunden");
    if ("name" in body && text(body.name, 80)) c.name = text(body.name, 80);
    if ("monthly_limit_cents" in body) c.monthly_limit_cents = Number(body.monthly_limit_cents) || 0;
    for (const e of expenses) if (e.category_id === c.id) e.category = c.name;
    return c;
  });
  on("DELETE", /^\/budget\/categories\/(\d+)$/, ({ m, q }) => {
    requireParent();
    const id = Number(m[1]), to = q.get("move_to");
    const used = expenses.filter((e) => e.category_id === id);
    if (used.length && !to) fail(409, "Kategorie hat Ausgaben: bitte eine Kategorie zum Verschieben wählen", "category_in_use");
    const target = categories.find((c) => c.id === Number(to));
    for (const e of used) { e.category_id = target.id; e.category = target.name; }
    categories.splice(categories.findIndex((c) => c.id === id), 1);
    return { deleted: id };
  });
  on("GET", /^\/receipts$/, ({ q }) => {
    requireParent();
    const year = q.get("year"), tax = q.get("tax") === "1";
    return { ...receipts, receipts: receipts.receipts.filter((r) => (!year || r.spent_on.startsWith(year)) && (!tax || r.tax)) };
  });
  on("GET", /^\/receipts\/(\d+)\/image$/, ({ m }) => ({ __file: `dateien/beleg-${m[1]}.pdf` }));
  on("DELETE", /^\/receipts\/(\d+)$/, () => { notSaved("Das Löschen von Belegen"); return { deleted: 0 }; });

  // Budgetplanung: Ansicht aus den aufgenommenen Daten, Änderungen werden nicht gerechnet
  const planning = (q) => {
    const y = q.get("year") || today().slice(0, 4);
    const key = `${y}${q.get("spread") === "1" ? "&spread=1" : ""}`;
    return clone(D.planning[key] ?? D.planning[`${today().slice(0, 4)}${q.get("spread") === "1" ? "&spread=1" : ""}`]);
  };
  on("GET", /^\/planning$/, ({ q }) => { requireParent(); return planning(q); });
  on("GET", /^\/planning\/categories$/, () => { requireParent(); return clone(D.planning_categories); });
  on("GET", /^\/planning\/exports$/, ({ q }) => { requireParent(); return clone(D.planning_exports[q.get("year")] ?? { exports: [] }); });
  on("GET", /^\/planning\/exports\/(\d+)\/file$/, ({ m }) => ({ __file: `dateien/abschluss-${m[1]}.xlsx` }));
  on("GET", /^\/planning\/payslips$/, ({ q }) => {
    requireParent();
    // Lohn-Postfach in der Demo als eingerichtet zeigen (erfundene Adresse)
    const r = clone(D.payslips[q.get("year")] ?? { payslips: [] });
    r.mail = { configured: true, address: "lohn@familie-beispiel.de", last: { checked_at: new Date(DemoDate.now() - 3 * 3600_000).toISOString(), imported: 0 } };
    return r;
  });
  on("POST", /^\/planning\/payslips\/mail/, () => ({ fetched: 0, imported: [] }));
  on("POST", /^\/planning\/payslips$/, () => fail(403, "In der Demo werden keine Verdienstnachweise hochgeladen."));
  on("*", /^\/planning\//, ({ method, body }) => {
    requireParent();
    notSaved("Diese Änderung an der Budgetplanung");
    return method === "DELETE" ? { deleted: 0 } : { id: 0, ...body };
  });

  on("GET", /^\/purchases\/(stats|suggestions|kid-favorites)$/, ({ m }) => clone(D.purchases[m[1]]));
  on("POST", /^\/purchases$/, () => ({ imported: 0 }));

  // Essensplan
  on("GET", /^\/meals$/, ({ q }) => { if (!session.kitchen) currentProfile(); return listMeals(q); });
  on("POST", /^\/meals$/, ({ body }) => saveMeal(null, body, listAccess()));
  on("PATCH", /^\/meals\/(\d+)$/, ({ m, body }) => saveMeal(m[1], body, listAccess()));
  on("DELETE", /^\/meals\/(\d+)$/, ({ m }) => {
    listAccess();
    const i = meals.findIndex((x) => x.id === Number(m[1]));
    if (i < 0) fail(404, "Essen nicht gefunden");
    meals.splice(i, 1);
    return { deleted: Number(m[1]) };
  });

  // Wünsche
  on("GET", /^\/wishes$/, ({ q }) => {
    if (!session.kitchen) {
      const p = currentProfile();
      if (p.role === "child") return sortWishes(wishes.filter((w) => w.profile_id === p.id && recent(w)));
    }
    const s = q.get("status");
    return sortWishes(wishes.filter((w) => (s ? w.status === s : recent(w))));
  });
  on("POST", /^\/wishes$/, ({ body }) => {
    let child;
    if (session.kitchen) {
      child = profile(body.profile_id);
      if (child?.role !== "child") fail(400, "profile_id eines Kindes nötig");
    } else {
      child = currentProfile();
      if (child.role !== "child") fail(403, "Wünsche sind für die Kinder");
    }
    const [w, isNew] = addWish(child.id, body);
    if (isNew) toast(`Demo: Kathrin und Herbert würden jetzt eine Mitteilung bekommen: „⭐ Wunsch von ${child.name}“.`);
    return w;
  });
  // Am Küchen-Display ohne PIN, solange die Eltern die Abfrage nicht einschalten
  let wishKitchenPin = false;
  on("GET", /^\/wishes\/settings$/, () => ({ kitchen_pin: wishKitchenPin }));
  on("PATCH", /^\/wishes\/settings$/, ({ body }) => { requireParent(); wishKitchenPin = body.kitchen_pin === true; return { kitchen_pin: wishKitchenPin }; });
  on("PATCH", /^\/wishes\/(\d+)$/, ({ m, body }) => decideWish(m[1], body, wishKitchenPin ? requireParent().name : listAccess()));
  on("GET", /^\/cookidoo$/, () => ({ active: false }));
  on("DELETE", /^\/wishes\/(\d+)$/, ({ m }) => {
    requireParent();
    const i = wishes.findIndex((w) => w.id === Number(m[1]));
    if (i < 0) fail(404, "Wunsch nicht gefunden");
    wishes.splice(i, 1);
    return { deleted: Number(m[1]) };
  });

  // Mitteilungen gibt es in der Demo nicht
  on("GET", /^\/push\/key$/, () => fail(404, "In der Demo gibt es keine Mitteilungen aufs Smartphone."));
  on("POST", /^\/push\/status$/, () => ({ subscribed: false }));
  on("POST", /^\/push\//, () => fail(409, "In der Demo gibt es keine Mitteilungen aufs Smartphone."));
  on("POST", /^\/reminders\/tick$/, () => ({ sent: 0 }));
  on("GET", /^\/reminders/, () => []);

  // ---------- Copilot (nachgestellt) ----------
  // Keine echte KI: Die Antworten wurden mit copilot-drehbuch.php aus der App auf diese Demo-Daten aufgenommen (demo-copilot.js).
  const COP = window.DEMO_COPILOT ?? { eltern: [], kinder: [] };
  const pause = (ms) => new Promise((r) => setTimeout(r, ms));
  const norm = (t) => String(t ?? "").toLowerCase().replace(/\s+/g, " ").trim();
  const writes = (g) => g.items.some((i) => i.type === "action");
  window.DEMO_COPILOT_BEISPIELE = COP.eltern.filter((g) => g.frage).map((g) => g.frage);
  const DEMO_HINT = "Das ist die Demo: Hier antwortet keine echte KI, sondern vorbereitete Beispiele mit den erfundenen Daten. Probier zum Beispiel:";
  function findTalk(textIn, files) {
    const t = norm(textIn);
    if (files.length) return COP.eltern.find((g) => g.items[0].files?.some((f) => f.pdf === files[0].pdf));
    return COP.eltern.find((g) => norm(g.frage) === t)
      ?? [...COP.eltern.filter(writes), ...COP.eltern.filter((g) => !writes(g))].find((g) => g.frage && new RegExp(g.stichworte).test(t));
  }
  const talk = { items: [], pending: null, steps: [], spent: 186, limit: 1000 };
  const kidTalk = {};
  const kidLog = [
    { name: "Lena", asked_at: Math.floor(DemoDate.now() / 1000) - 26 * 3600, question: "Wann kommt Oma Gerda?", answer: "🎂👵 Oma Gerda hat am 9. Januar Geburtstag. Ob sie kommt, weiß ich nicht. Frag doch Mama oder Papa." },
    { name: "Lena", asked_at: Math.floor(DemoDate.now() / 1000) - 25 * 3600, question: "Ich wünsche mir Erdbeeren", answer: "🍓 Lecker! Soll ich das an Mama und Papa schicken?" },
  ];
  const copState = () => ({ items: clone(talk.items), waiting: !!talk.pending, busy: false, steps: talk.pending ? talk.steps : [], spent_cents: talk.spent, limit_cents: talk.limit, model: "claude-opus-5-6" });
  const expire = (items) => { for (const i of items) if (i.type === "action" && i.status === "offen") i.status = "verfallen"; };
  const files = {};
  function copilotAsk(body) {
    requireParent();
    if (talk.pending) fail(409, "Die Frage wird gerade beantwortet", "copilot_busy");
    const sent = (Array.isArray(body.files) ? body.files : []).map((id) => files[id] ?? fail(404, "Datei nicht gefunden"));
    const t = text(body.text, 2000);
    if (!t && !sent.length) fail(400, "Bitte eine Frage eingeben");
    expire(talk.items);
    talk.items.push({ type: "me", text: t, files: sent.map((f) => ({ name: f.name, pdf: f.pdf })) });
    let g = findTalk(t, sent);
    if (g && !sent.length && norm(g.frage) !== norm(t)) g = adapt(g, t);
    talk.pending = g ?? { items: [null, { type: "ai", sources: [], text: `${DEMO_HINT}\n\n${window.DEMO_COPILOT_BEISPIELE.slice(0, 6).map((q) => `- ${q}`).join("\n")}\n\nDie Vorschläge unten im leeren Gespräch gehen auch alle. Mit „Neues Gespräch“ siehst du sie wieder.` }] };
    talk.steps = [];
    talk.round = 0;
    talk.spent += 2;
    return copState();
  }
  /** Frei getippte Frage, die nur ungefähr passt: Einkaufsliste mit den genannten Dingen, sonst das Beispiel mit Hinweis. */
  function adapt(g, t) {
    const items = g.werkzeug === "listeneintraege_anlegen" && t.match(/^(?:bitte\s+)?(?:setz|setze|schreib|schreibe|pack|packe|füg|füge|trag|trage)?\s*(?:bitte\s+|mal\s+|noch\s+)*(.+?)\s+(?:auf|in|zur) (?:die |unsere )?(?:einkaufs)?liste/i);
    if (items) {
      const names = items[1].split(/\s*,\s*|\s+und\s+/).map((x) => x.trim()).filter(Boolean).slice(0, 8);
      if (names.length) {
        const out = clone(g);
        out.eingabe = { liste_id: g.eingabe.liste_id, eintraege: names.map((titel) => ({ titel })) };
        out.items = out.items.map((i) => (i?.type === "action" ? { ...i, lines: names.map((n) => ["Eintrag", n[0].toUpperCase() + n.slice(1)]) } : i));
        out.eingabe.eintraege = names.map((n) => ({ titel: n[0].toUpperCase() + n.slice(1) }));
        return out;
      }
    }
    const out = clone(g);
    out.items.splice(1, 0, { type: "ai", sources: [], text: `Demo: Hier antwortet keine echte KI. Am nächsten kommt das vorbereitete Beispiel **„${g.frage}“**, so sieht die Antwort dazu aus:` });
    return out;
  }
  async function copilotStep() {
    requireParent();
    if (!talk.pending) return copState();
    const g = talk.pending;
    if (talk.round++ === 0 && g.sieht_nach?.length) {   // erst „Sieht nach: …“, dann die Antwort
      await pause(900);
      talk.steps = g.sieht_nach;
      return copState();
    }
    await pause(g.sieht_nach?.length ? 1300 : 1600);
    for (const i of g.items.slice(1)) talk.items.push(i.type === "action" ? { ...clone(i), id: nextId(), talk: g } : clone(i));
    talk.pending = null;
    return copState();
  }
  function copilotDecide(id, save) {
    requireParent();
    const a = talk.items.find((i) => i.type === "action" && i.id === Number(id)) ?? fail(404, "Vorschlag nicht gefunden");
    if (a.status !== "offen") fail(409, "Dieser Vorschlag ist schon erledigt");
    a.status = save ? "gespeichert" : "verworfen";
    if (save) copilotSave(a.talk);
    return copState();
  }
  /** Was „Speichern“ in der Demo wirklich ändert; die Budgetzahlen sind aufgenommen und bleiben gleich. */
  function copilotSave(g) {
    const e = g.eingabe ?? {};
    const by = profile(session.profileId).name;
    switch (g.werkzeug) {
      case "listeneintraege_anlegen": for (const x of e.eintraege) addItem(shopping(), { title: x.titel, quantity: x.menge ?? "" }, by); return toast("Steht jetzt auf der Einkaufsliste.");
      case "termin_anlegen": saveEvent(`app-${nextId()}`, { title: e.titel, date: e.tag, time: e.uhrzeit ?? "", end_time: e.ende ?? "", profile_ids: e.personen ?? [] }); return toast("Steht jetzt im Kalender.");
      case "essen_eintragen": saveMeal(null, { day: e.tag, slot: e.mahlzeit, title: e.gericht, image: "🍝" }, by); return toast("Steht jetzt im Essensplan.");
      default: return toast("Demo: In der echten App ist es jetzt gespeichert. Die Beispielzahlen der Demo bleiben gleich.");
    }
  }
  on("GET", /^\/copilot$/, () => { requireParent(); return copState(); });
  on("POST", /^\/copilot$/, ({ body }) => copilotAsk(body));
  on("DELETE", /^\/copilot$/, () => { requireParent(); Object.assign(talk, { items: [], pending: null, steps: [] }); return copState(); });
  on("POST", /^\/copilot\/step$/, () => copilotStep());
  on("POST", /^\/copilot\/actions\/(\d+)$/, ({ m, body }) => copilotDecide(m[1], body.save === true));
  on("PUT", /^\/copilot\/limit$/, ({ body }) => { requireParent(); const c = Number(body.cents); if (!(c >= 0 && c <= 100000)) fail(400, "Limit zwischen 0 und 1000 US-$"); talk.limit = Math.round(c); return copState(); });
  on("POST", /^\/copilot\/files$/, ({ q }) => { requireParent(); const id = nextId(); const name = text(q.get("name"), 120) || "Datei"; files[id] = { name, pdf: /\.pdf$/i.test(name) }; return { id }; });

  // Kinder: sprechen, Kalender vorlesen, Wünsche vorbereiten
  const kid = () => { const p = currentProfile(); if (p.role !== "child" || !kidCopilotOn) fail(403, "Der Copilot für Kinder ist ausgeschaltet"); return p; };
  function kidFind(t) {
    const q = norm(t);
    const exact = COP.kinder.find((g) => norm(g.frage) === q);
    if (exact) return clone(exact);
    const by = (re) => COP.kinder.find((g) => re.test(norm(g.frage)));
    if (/pferd|pony/.test(q)) return clone(by(/pferd/));
    if (/schwimm/.test(q)) return clone(by(/schwimm/));
    if (/morgen|ski|urlaub/.test(q)) return clone(by(/morgen/));
    if (/mensch|wer bist|roboter|computer/.test(q)) return clone(by(/mensch/));
    if (/essen|hunger|kochen|kaiserschmarrn|pfannkuchen/.test(q)) return clone(by(/essen/));
    const wish = q.match(/(?:wünsche mir|wünsch mir|ich will|ich möchte|ich hätte gern)\s+(.+)$/);
    if (wish) {   // freier Herzenswunsch, wie die KI ihn vorbereiten würde
      const title = wish[1].replace(/[.!?]+$/, "");
      return { werkzeug: "wunsch", eingabe: { art: "herzenswunsch", titel: title, bild: "🎁" }, items: [null,
        { type: "action", title, lines: [["Bild", "🎁"], ["Wann", ""]], status: "offen" }, { type: "ai", sources: [], text: `🎁 ${title[0].toUpperCase()}${title.slice(1)}! Soll ich den Wunsch an Mama und Papa schicken?` }] };
    }
    return clone(by(/witz/));
  }
  const kidState = (k) => ({ items: clone(k.items), waiting: !!k.pending, busy: false });
  on("POST", /^\/copilot\/kind$/, ({ body }) => {
    const p = kid();
    const t = text(body.text, 300) || fail(400, "Nichts verstanden");
    const k = kidTalk[p.id] ??= { items: [], pending: null };
    expire(k.items);
    k.items.push({ type: "me", text: t, files: [] });
    k.pending = kidFind(t);
    kidLog.push({ name: p.name, asked_at: Math.floor(DemoDate.now() / 1000), question: t, answer: k.pending.items.filter((i) => i?.type === "ai").at(-1)?.text ?? "" });
    return kidState(k);
  });
  on("POST", /^\/copilot\/kind\/step$/, async () => {
    const k = kidTalk[kid().id];
    if (!k?.pending) return kidState(k ?? { items: [] });
    await pause(1200);
    for (const i of k.pending.items.slice(1)) k.items.push(i.type === "action" ? { ...clone(i), id: nextId(), talk: k.pending } : clone(i));
    k.pending = null;
    return kidState(k);
  });
  on("POST", /^\/copilot\/kind\/actions\/(\d+)$/, ({ m, body }) => {
    const p = kid();
    const k = kidTalk[p.id] ?? fail(404, "Vorschlag nicht gefunden");
    const a = k.items.find((i) => i.type === "action" && i.id === Number(m[1])) ?? fail(404, "Vorschlag nicht gefunden");
    if (a.status !== "offen") fail(409, "Dieser Vorschlag ist schon erledigt");
    if (body.save === true) {
      const e = a.talk.eingabe;
      const kind = { einkaufen: "shopping", unternehmen: "event", essen: "meal", herzenswunsch: "dream" }[e.art];
      addWish(p.id, { kind, title: e.titel, image: e.bild, when: e.wann ?? "bald" });
    }
    a.status = body.save === true ? "gespeichert" : "verworfen";
    return kidState(k);
  });
  on("GET", /^\/copilot\/kinder$/, () => { requireParent(); return { on: kidCopilotOn, log: [...kidLog].reverse() }; });
  on("PUT", /^\/copilot\/kinder$/, ({ body }) => { requireParent(); if (typeof body.on !== "boolean") fail(400, "on muss true oder false sein"); kidCopilotOn = body.on; return { on: kidCopilotOn, log: [...kidLog].reverse() }; });

  // Kamera und Dateien: in der Demo feste Beispiele (Kassenzettel, Verdienstnachweis)
  window.demoCopilotFile = async (kind) => {
    toast(kind === "pdf" ? "Demo: Statt einer eigenen Datei hängt die Demo einen Beispiel-Verdienstnachweis an." : "Demo: Statt der Kamera hängt die Demo einen Beispiel-Kassenzettel an.");
    return kind === "pdf" ? { name: "Verdienstnachweis Dezember.pdf", pdf: true, blob: new Blob(["%PDF-1.4"], { type: "application/pdf" }) }
      : { name: "Foto 1.jpg", pdf: false, blob: new Blob([""], { type: "image/jpeg" }) };
  };

  // Sprechen und Diktieren: In der Demo wählt man einen Satz, statt zu sprechen (keine Spracherkennung, kein Mikrofon)
  class DemoRecognition {
    start() {
      const forKid = !!document.querySelector(".kc");
      const sentences = forKid ? [...COP.kinder.map((g) => g.frage), "Ich wünsche mir ein Fahrrad"] : window.DEMO_COPILOT_BEISPIELE.slice(0, 8);
      this.sheet?.remove();
      const sheet = this.sheet = document.createElement("div");
      sheet.className = "demo-speak";
      sheet.setAttribute("role", "dialog");
      sheet.style.cssText = "position:fixed;inset:auto 0 0 0;z-index:9998;max-height:70vh;overflow:auto;background:#141a30;color:#eef1f7;border-top:1px solid #3a4572;"
        + "border-radius:18px 18px 0 0;padding:14px 14px 18px;box-shadow:0 -10px 40px rgb(0 0 0/.5);font:500 15px/1.35 Poppins,system-ui,sans-serif";
      const head = document.createElement("p");
      head.style.cssText = "margin:0 0 10px;font-size:13px;opacity:.85";
      head.textContent = forKid ? "Demo: Statt zu sprechen, tipp auf einen Satz. In der echten App hört das Tablet zu." : "Demo: Statt zu diktieren, tipp auf einen Satz.";
      sheet.append(head);
      for (const t of sentences) {
        const b = document.createElement("button");
        b.type = "button";
        b.textContent = `🗣️ ${t}`;
        b.style.cssText = "display:block;width:100%;text-align:left;margin:6px 0;padding:11px 14px;border-radius:12px;border:1px solid #3a4572;background:#1d2440;color:inherit;font:inherit;cursor:pointer";
        b.onclick = () => this.say(t);
        sheet.append(b);
      }
      const no = document.createElement("button");
      no.type = "button";
      no.textContent = "Abbrechen";
      no.style.cssText = "margin-top:6px;padding:8px 14px;border-radius:10px;border:0;background:transparent;color:#aab4d6;font:inherit;cursor:pointer";
      no.onclick = () => this.abort();
      sheet.append(no);
      document.body.append(sheet);
    }
    say(t) {
      this.sheet?.remove();
      this.onresult?.({ results: [[{ transcript: t }]] });
      setTimeout(() => this.onend?.(), 150);
    }
    stop() { this.sheet?.remove(); setTimeout(() => this.onend?.(), 50); }
    abort() { this.sheet?.remove(); this.onerror?.({ error: "aborted" }); setTimeout(() => this.onend?.(), 50); }
  }
  window.SpeechRecognition = window.webkitSpeechRecognition = DemoRecognition;

  // ---------- fetch abfangen ----------
  const realFetch = window.fetch.bind(window);
  const json = (data, status = 200) => new Response(JSON.stringify(data), { status, headers: { "Content-Type": "application/json" } });
  window.fetch = async (input, init = {}) => {
    const url = new URL(typeof input === "string" ? input : input.url, location.href);
    if (url.origin !== location.origin || !url.pathname.startsWith("/api/")) return realFetch(input, init);
    const method = (init.method || (typeof input === "string" ? "GET" : input.method) || "GET").toUpperCase();
    const path = url.pathname.slice(4).replace(/\/+$/, "") || "/";
    let body = {};
    if (typeof init.body === "string") { try { body = JSON.parse(init.body); } catch { body = {}; } }
    await new Promise((r) => setTimeout(r, 40));   // kurze "Netzwerk"-Pause wie im echten Betrieb
    let pathMatched = false;
    for (const [m, re, fn] of routes) {
      const hit = path.match(re);
      if (!hit) continue;
      pathMatched = true;
      if (m !== "*" && m !== method && !(m === "GET" && method === "HEAD")) continue;
      try {
        const out = await fn({ m: hit, q: url.searchParams, body, method });
        if (out && out.__file) return realFetch(out.__file);
        const status = method === "POST" && /^\/(calendar\/events|lists(\/\d+\/items)?|shopping|wishes|meals|budget\/expenses|budget\/categories|budget\/statement\/import|birthdays)$/.test(path) ? 201 : 200;
        return json(out ?? {}, status);
      } catch (err) {
        if (err instanceof HttpError) return json({ error: err.message, ...(err.code ? { code: err.code } : {}) }, err.status);
        console.error("Demo-API", method, path, err);
        return json({ error: "Fehler in der Demo" }, 500);
      }
    }
    console.warn("Demo-API ohne Route:", method, path);
    return json({ error: pathMatched ? "Methode nicht erlaubt" : "In der Demo nicht verfügbar" }, pathMatched ? 405 : 404);
  };
  window.demoToast = toast;
})();
