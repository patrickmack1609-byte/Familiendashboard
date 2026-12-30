# Kontoauszug und Kreditkartenabrechnung einlesen (Ausgaben)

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
   Diese sind nicht angehakt, lassen sich aber anhaken (was davon gefragt wird: siehe unten). Eingänge (Gehalt, Erstattungen) werden nur angezeigt.
3. Kategorie: zuletzt gewählte Kategorie für denselben Namen, sonst bekannte Geschäfte (wie bei Kassenzetteln).
   Für den Rest gibt es oben „Ohne Vorschlag“. Name und Kategorie sind vor dem Übernehmen änderbar.
   Bei „Arzneimittel“ und „medizinische Leistungen“ erscheint der Haken „Steuererklärung“, schon gesetzt und abwählbar.
4. **Übernehmen** (`POST /api/budget/statement/import`) legt die Ausgaben mit Buchungsdatum an (`source = 'csv'`,
   Spalte `import_key` = Schlüssel der Buchung, eindeutig). Danach zeigt die App den Monat des Auszugs.

## Fragen je Ausgabe (Kontoauszug und Kreditkarte)

Jede Ausgabe, die noch nicht erfasst ist, wird einzeln gefragt: Ja oder Nein, dazu Name, Kategorie und „Für“. Die gewählte
Kategorie wird für denselben Händler gleich weiter vorgeschlagen. Bargeld, vielleicht Fixkosten (nur der Name passt) und
PayPal-Zahlungen an den Karteninhaber selbst haben einen Hinweis. Nicht gefragt, aber in der Liste anhakbar: schon Erfasstes, klare
Fixkosten vom Girokonto (Name und ungefährer Betrag oder genauer Betrag) und der Einzug der Kreditkartenabrechnung.
Bei der Kreditkarte werden auch mögliche Fixkosten gefragt.

„Alle als Liste“ überspringt die Fragen. Danach kommt die Liste zum Prüfen; gespeichert wird erst mit „… Ausgaben übernehmen“.
Bis dahin merkt sich das Gerät die Antworten (localStorage `fd-auszug`), falls die App dazwischen neu lädt: dieselbe PDF noch
einmal wählen.

## Kreditkartenabrechnung

**Ausgaben → 💳 Kreditkartenabrechnung (PDF) einlesen.** Ob es ein Kontoauszug oder eine Abrechnung ist, erkennt die App
selbst (Kartennummer „1234 56XX XXXX 7890“ plus „Umsatzaufstellung“, „Karteninhaber“ usw.), beide Knöpfe nehmen beides.

- **Datum** ist das Belegdatum (Tag des Einkaufs), nicht das Buchungsdatum. Das Jahr kommt aus dem Zeitraum der Abrechnung:
  Belege vom Dezember in der Januar-Abrechnung gehören ins Vorjahr.
- **Name** ist der Händler ohne Land, Ort und Bestellnummer (alle Schreibweisen von Amazon werden „Amazon“).
- **Probe**: Saldo Vormonat plus alle Buchungen muss den neuen Saldo ergeben. Sonst warnt die App.
- Auf dem Kontoauszug vom Girokonto ist der Einzug der Kreditkartenabrechnung nicht angehakt, sonst zählten die Einkäufe doppelt.

Gebaut nach der Abrechnung der MLP Banking AG (Mastercard). Andere Banken sind nicht geprüft.

Schnittstellen (nur Eltern):

```
POST /api/budget/statement/check   {rows: [{date: "JJJJ-MM-TT", amount_cents: 4312, title, text, key}], card?: bool}
  → {rows: [{index, imported: bool, duplicate: {id, description, spent_on} | null,
             fixed: {name, by: "name" | "betrag", sure: bool} | null, category_id: int | null}]}
POST /api/budget/statement/import  {rows: [{date, amount_cents, title, text, key, category_id, tax?, profile_ids?}]}
  → 201 {added, skipped, ids}
```

Tests: `php backend/tests/run.php` (StatementTest) und `node --test tests/js/*.test.mjs` (statement.test.mjs).
Erfundene Beispiel-Auszüge verschiedener Banken: `tests/js/kontoauszuege/` (neu erzeugen mit `erzeugen.py`).
