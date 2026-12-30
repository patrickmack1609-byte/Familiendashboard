# Kontoauszug einlesen (Ausgaben)

Unter **Ausgaben → 🏦 Kontoauszug (PDF) einlesen** wählt ein Elternteil den Kontoauszug, wie ihn das
Online-Banking als PDF herunterlädt. Die App liest ihn **nur im Browser** (PDF.js, gescannte Seiten per
Texterkennung), die PDF wird nicht hochgeladen und nicht gespeichert.

1. Erkannt werden Zeitraum („vom … bis …“, „Zeitraum: …“, „Kontoauszug November 2026“) und alle Buchungen:
   Datum vorn, Betrag hinten mit Minus/Plus, „S“/„H“ oder in Spalten „Soll/Haben“, „Belastung/Gutschrift“.
   Ein Kontostand hinter dem Betrag wird übergangen, Folgezeilen (Empfänger, Verwendungszweck) gehören zur Buchung.
2. Der Server prüft jede Ausgabe (`POST /api/budget/statement/check`):
   - **schon übernommen** (derselbe Auszug zum zweiten Mal) – nicht wählbar,
   - **schon erfasst**, z. B. per Kassenzettel: gleicher Betrag bis 4 Tage Abstand,
   - **Fixkosten der Budgetplanung** (Name des Postens im Buchungstext oder gleicher Betrag) – sonst zählten Miete,
     Versicherungen oder Kreditraten doppelt,
   - Bargeld vom Geldautomaten.
   Diese sind nicht angehakt, lassen sich aber anhaken. Eingänge (Gehalt, Erstattungen) werden nur angezeigt.
3. Kategorie: zuletzt gewählte Kategorie für denselben Namen, sonst bekannte Geschäfte (wie bei Kassenzetteln).
   Für den Rest gibt es oben „Ohne Vorschlag“. Name und Kategorie sind vor dem Übernehmen änderbar.
   Bei „Arzneimittel“ und „medizinische Leistungen“ erscheint der Haken „Steuererklärung“, bei
   medizinischen Leistungen schon gesetzt, bei Arzneimitteln nicht (nur mit Rezept steuerlich relevant).
4. **Übernehmen** (`POST /api/budget/statement/import`) legt die Ausgaben mit Buchungsdatum an (`source = 'csv'`,
   Spalte `import_key` = Schlüssel der Buchung, eindeutig). Danach zeigt die App den Monat des Auszugs.

Schnittstellen (nur Eltern):

```
POST /api/budget/statement/check   {rows: [{date: "JJJJ-MM-TT", amount_cents: 4312, title, text, key}]}
  → {rows: [{index, imported: bool, duplicate: {id, description, spent_on} | null,
             fixed: {name, by: "name" | "betrag"} | null, category_id: int | null}]}
POST /api/budget/statement/import  {rows: [{date, amount_cents, title, text, key, category_id, tax?, profile_ids?}]}
  → 201 {added, skipped, ids}
```

Tests: `php backend/tests/run.php` (StatementTest) und `node --test tests/js/*.test.mjs` (statement.test.mjs).
Erfundene Beispiel-Auszüge verschiedener Banken: `tests/js/kontoauszuege/` (neu erzeugen mit `erzeugen.py`).
