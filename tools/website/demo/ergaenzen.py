#!/usr/bin/env python3
"""Ergänzt die lokale Demo-Datenbank um Daten für neuere Funktionen (nur erfundene Werte).

Aufruf: python3 ergaenzen.py /pfad/zur/app/data/familiendashboard.db
- KiTa-Speiseplan für Lena und Adrian (je zwei Wochen vor und nach heute, Betriebsferien zwischen den Jahren)
- „Für wen“ bei einem Teil der Ausgaben (Kleidung für die Kinder, Kinderturnen für Lena …)
"""
import sqlite3, sys, json, datetime, itertools

db = sqlite3.connect(sys.argv[1])
today = datetime.date.today()
LENA, ADRIAN, KATHRIN, HERBERT = 3, 4, 1, 2

# KiTa: Link nur als Platzhalter, checked_at weit in der Zukunft, damit nichts geholt wird
for pid in (LENA, ADRIAN):
    db.execute("INSERT OR REPLACE INTO kita_sources (profile_id, url, checked_at, error) VALUES (?, ?, ?, '')",
               (pid, "https://speiseplan.example/kita.pdf", 4102444800))
MENU = [
    (["Spaghetti Bolognese", "Apfelmus"], ["Spaghetti mit Tomatensoße"]),
    (["Gemüsesuppe mit Brot", "Joghurt"], []),
    (["Hähnchenbrust mit Reis und Erbsen", "Obst"], ["Gemüsebratling mit Reis"]),
    (["Kartoffelpuffer mit Apfelmus"], []),
    (["Fischstäbchen mit Kartoffelbrei", "Karottensalat"], ["Käsespätzle"]),
    (["Linseneintopf mit Würstchen", "Banane"], ["Linseneintopf ohne Wurst"]),
    (["Milchreis mit Kirschen"], []),
    (["Rinderfrikadelle mit Kartoffeln und Soße", "Gurkensalat"], ["Gemüsefrikadelle"]),
    (["Nudelauflauf mit Brokkoli", "Quark mit Beeren"], []),
    (["Putengeschnetzeltes mit Spätzle"], ["Champignonrahm mit Spätzle"]),
    (["Tomatensuppe mit Grießklößchen", "Pfannkuchen"], []),
    (["Schupfnudeln mit Sauerkraut"], []),
]
menu = itertools.cycle(MENU)
db.execute("DELETE FROM kita_days")
for offset in range(-21, 29):
    d = today + datetime.timedelta(days=offset)
    if d.weekday() >= 5:
        continue
    holidays = (d.month, d.day) in ((12, 24), (12, 25), (12, 26), (12, 31), (1, 1))
    dishes, veggie = next(menu)
    for pid in (LENA, ADRIAN):
        if holidays:
            db.execute("INSERT INTO kita_days (profile_id, day, dishes, veggie, note) VALUES (?, ?, '[]', '[]', ?)",
                       (pid, d.isoformat(), "Geschlossen (Feiertag)"))
        else:
            # Adrians KiTa hat einen anderen Caterer: Tage versetzt
            dd, vv = dishes, veggie
            if pid == ADRIAN:
                dd, vv = MENU[(MENU.index((dishes, veggie)) + 5) % len(MENU)]
            db.execute("INSERT INTO kita_days (profile_id, day, dishes, veggie, note) VALUES (?, ?, ?, ?, '')",
                       (pid, d.isoformat(), json.dumps(dd, ensure_ascii=False), json.dumps(vv, ensure_ascii=False)))

# Essensplan: zwei Wochen ab Montag dieser Woche (ersetzt den alten Plan)
db.execute("DELETE FROM meals WHERE wish_id IS NULL")
PLAN = [("abend", "Spaghetti Bolognese", "🍝"), ("abend", "Gemüsesuppe", "🥣"), ("mittag", "Maultaschen", "🥟"),
        ("abend", "Fischstäbchen", "🐟"), ("abend", "Pizza", "🍕"), ("mittag", "Schnitzel mit Salat", "🥩"),
        ("mittag", "Knödel mit Soße", "🧆"), ("mittag", "Nudelauflauf", "🧀"), ("abend", "Kartoffelsuppe", "🥔"),
        ("abend", "Ofengemüse", "🥕"), ("mittag", "Pfannkuchen", "🥞"), ("abend", "Tacos", "🌮"),
        ("mittag", "Hühnerfrikassee", "🍗"), ("abend", "Brotzeit", "🥨")]
monday = today - datetime.timedelta(days=today.weekday())
for i, (slot, title, image) in enumerate(PLAN):
    db.execute("INSERT INTO meals (day, slot, title, image, note, created_by) VALUES (?, ?, ?, ?, '', 'Kathrin')",
               ((monday + datetime.timedelta(days=i)).isoformat(), slot, title, image))

# Einige Ausgaben mit Person (wiederholbar: vorher löschen, was dieses Skript angelegt hat)
db.execute("DELETE FROM expenses WHERE import_key LIKE 'demo-person-%'")
cats = {name: cid for cid, name in db.execute("SELECT id, name FROM budget_categories")}
EXTRA = [  # (Tage zurück, Kategorie, Cent, Beschreibung, Personen)
    (3, "Kleidung", 4999, "Winterschuhe", [ADRIAN]), (9, "Freizeit", 6500, "Schwimmkurs", [LENA]),
    (12, "Drogerie", 3200, "Friseur", [KATHRIN]), (16, "Freizeit", 2490, "Fahrradreparatur", [HERBERT]),
    (20, "Freizeit", 1299, "Buch Vorlesegeschichten", [LENA, ADRIAN]), (35, "Kleidung", 8990, "Winterjacke", [HERBERT]),
    (41, "Freizeit", 1999, "Spielzeugauto", [ADRIAN]), (47, "Kleidung", 3990, "Schuhe Kindergarten", [LENA]),
]
for back, cat, cents, desc, ids in EXTRA:
    if cat in cats:
        db.execute("INSERT INTO expenses (category_id, amount_cents, description, spent_on, source, created_by, profile_ids, import_key) VALUES (?, ?, ?, ?, 'manual', ?, ?, ?)",
                   (cats[cat], cents, desc, (today - datetime.timedelta(days=back)).isoformat(), KATHRIN, json.dumps(ids), f'demo-person-{back}'))

# Arzneimittel und medizinische Leistungen: Steuer-Haken ist dort vorbelegt (App::taxByDefault)
for name, limit in (("Arzneimittel", 6000), ("Medizinische Leistungen", 0)):
    db.execute("INSERT OR IGNORE INTO budget_categories (name, monthly_limit_cents) VALUES (?, ?)", (name, limit))
cats = {name: cid for cid, name in db.execute("SELECT id, name FROM budget_categories")}
db.execute("UPDATE expenses SET category_id = ?, tax = 1 WHERE description LIKE '%Apotheke%'", (cats["Arzneimittel"],))
db.execute("DELETE FROM expenses WHERE import_key LIKE 'demo-med-%'")
MED = [(2, "Arzneimittel", 1295, "Hustensaft", [ADRIAN]), (11, "Arzneimittel", 849, "Nasenspray", [HERBERT]),
       (6, "Medizinische Leistungen", 2000, "Zuzahlung Physiotherapie", [KATHRIN]),
       (24, "Medizinische Leistungen", 4500, "Zahnreinigung", [HERBERT])]
for back, cat, cents, desc, ids in MED:
    db.execute("INSERT INTO expenses (category_id, amount_cents, description, spent_on, source, created_by, profile_ids, import_key, tax) VALUES (?, ?, ?, ?, 'manual', ?, ?, ?, 1)",
               (cats[cat], cents, desc, (today - datetime.timedelta(days=back)).isoformat(), KATHRIN, json.dumps(ids), f'demo-med-{back}'))

# Gesundheit und Steuer: erfundene Versicherung, Erstattungen und Arbeitstage (keine echten Tarife oder Beträge)
y = today.year
MED2 = [(15, "Medizinische Leistungen", 6430, "Kinderarzt Rechnung", [LENA]),
        (20, "Medizinische Leistungen", 11880, "Hautarzt Rechnung", [KATHRIN])]
for back, cat, cents, desc, ids in MED2:
    db.execute("INSERT INTO expenses (category_id, amount_cents, description, spent_on, source, created_by, profile_ids, import_key, tax) VALUES (?, ?, ?, ?, 'manual', ?, ?, ?, 1)",
               (cats[cat], cents, desc, (today - datetime.timedelta(days=back)).isoformat(), KATHRIN, json.dumps(ids), f'demo-med-{back}'))
med = {k: i for i, k in db.execute("SELECT id, import_key FROM expenses WHERE import_key LIKE 'demo-med-%'")}
db.execute("DELETE FROM health_invoices WHERE expense_id NOT IN (SELECT id FROM expenses) OR expense_id IN (SELECT id FROM expenses WHERE import_key LIKE 'demo-med-%')")
for key, art, sub, refund in [("demo-med-24", "vorsorge", 1, 4500), ("demo-med-15", "behandlung", 0, None),
                              ("demo-med-20", "behandlung", 1, None), ("demo-med-6", "behandlung", 0, None)]:
    db.execute("INSERT INTO health_invoices (expense_id, art, submitted, refund_cents) VALUES (?, ?, ?, ?)", (med[key], art, sub, refund))
for pid, tariff, bonus, flat, plans in [(KATHRIN, "mb0", 64000, 90000, []), (LENA, "mb0", 18000, 45000, []), (ADRIAN, "mb0", 18000, 45000, []),
                                        (HERBERT, "andere", 0, 0, ["barmer", "vip-prestige", "bonusheft-10"])]:
    db.execute("INSERT OR REPLACE INTO health_insurance (profile_id, year, tariff, bonus_cents, flat_cents, letter_on, plans) VALUES (?, ?, ?, ?, ?, NULL, ?)",
               (pid, y, tariff, bonus, flat, json.dumps(plans)))
for pid, km, vac, sick in [(KATHRIN, 18, 30, 4), (HERBERT, 9, 28, 2)]:
    db.execute("INSERT OR REPLACE INTO work_years (profile_id, year, km, vacation_days, sick_days) VALUES (?, ?, ?, ?, ?)", (pid, y, km, vac, sick))

# Einkaufsliste etwas länger, damit der Laufweg (Obst zuerst, Tiefkühl zuletzt) sichtbar wird
for title, qty, who in [("Tomaten", "500 g", "Herbert"), ("Nudeln", "", "Herbert"), ("Joghurt", "4", "Kathrin"),
                        ("Fischstäbchen", "", "Herbert"), ("Spülmittel", "", "Kathrin"), ("Gouda", "", "Kathrin")]:
    if not db.execute("SELECT 1 FROM list_items WHERE list_id = 1 AND title = ?", (title,)).fetchone():
        db.execute("INSERT INTO list_items (list_id, title, quantity, added_by) VALUES (1, ?, ?, ?)", (title, qty, who))

# Ein Termin über mehrere Tage (Von/Bis mit Datum)
db.execute("DELETE FROM app_events WHERE source_key = 'demo-mehrtaegig'")
start = today + datetime.timedelta(days=(4 - today.weekday()) % 7 or 7)   # nächster Freitag
db.execute("INSERT INTO app_events (title, image, start_at, end_at, all_day, profile_ids, location, description, created_by, source_key) VALUES (?, ?, ?, ?, 1, '[]', ?, ?, 'Kathrin', 'demo-mehrtaegig')",
           ("Skiurlaub", "⛷️", f"{start.isoformat()}T00:00:00+01:00", f"{(start + datetime.timedelta(days=4)).isoformat()}T00:00:00+01:00",   # Ende ausschließlich: Fr bis Mo
            "Berghütte", "Skier, Helme, warme Socken"))

# Für wen: nach Beschreibung/Kategorie
rules = [("Kinderkleidung", [LENA, ADRIAN]), ("Kinderturnen", [LENA]), ("Schwimm", [LENA]), ("Apotheke", [ADRIAN]),
         ("Friseur", [KATHRIN]), ("Schuhe", [LENA]), ("Spielzeug", [ADRIAN]), ("Buch", [LENA])]
n = 0
for eid, desc, cat in db.execute("SELECT e.id, e.description, c.name FROM expenses e JOIN budget_categories c ON c.id = e.category_id").fetchall():
    ids = next((v for k, v in rules if k.lower() in (desc or "").lower()), None)
    if ids is None and cat == "Kleidung":
        ids = [[LENA], [ADRIAN], [HERBERT], [KATHRIN]][eid % 4]
    if ids is not None:
        db.execute("UPDATE expenses SET profile_ids = ? WHERE id = ?", (json.dumps(ids), eid)); n += 1
db.commit()
print("KiTa-Tage:", db.execute("SELECT COUNT(*) FROM kita_days").fetchone()[0], "· Ausgaben mit Person:", n)
