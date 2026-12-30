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
   Bei „Arzneimittel“ und „medizinische Leistungen“ erscheint der Haken „Steuererklärung“, bei
   medizinischen Leistungen schon gesetzt, bei Arzneimitteln nicht (nur mit Rezept steuerlich relevant).
4. **Übernehmen** (`POST /api/budget/statement/import`) legt die Ausgaben mit Buchungsdatum an (`source = 'csv'`,
   Spalte `import_key` = Schlüssel der Buchung, eindeutig). Danach zeigt die App den Monat des Auszugs.

## Fragen je Ausgabe (Kontoauszug und Kreditkarte)

Jede Ausgabe, die noch nicht erfasst ist, wird einzeln gefragt: Ja oder Nein, dazu Name, Kategorie und „Für“. Die gewählte
Kategorie wird für denselben Händler gleich weiter vorgeschlagen. Bargeld, vielleicht Fixkosten und Kreditraten haben einen Hinweis.

Nicht gefragt, aber in der Liste zum Aufklappen und Anhaken:

- schon Erfasstes (gleicher Betrag bis 4 Tage Abstand) und schon Übernommenes,
- mit „Nein“ Beantwortetes (gemerkt auf dem Server, gilt für beide Eltern): dieselbe Buchung und in den nächsten Monaten derselbe
  Empfänger mit gleichem Betrag, bei Lastschriften und Überweisungen vom Girokonto ±10 %. Bei Einkäufen mit Karte oder bei Amazon zählt
  nur der genaue Betrag. Anhaken und übernehmen hebt das „Nein“ auf. Gemerkt wird beim Abschließen der Liste,
- Umbuchungen: Empfänger sind die Kontoinhaber selbst (Name aus der Anschrift bzw. Karteninhaber),
- der Einzug der Kreditkartenabrechnung auf dem Girokonto (die Einkäufe kommen aus der Abrechnung),
- klare Fixkosten auf dem Girokonto: Name und ungefährer Betrag (±30 %, bei Amazon genau) oder der genaue Betrag, auch je
  Person; ein runder Betrag unter 300 € allein ist nur ein Hinweis. Kreditraten sind Fixkosten (Posten „Rate …“),
- Sollzinsen einer Kreditkarte, die unter „Kredite“ steht: Sie stecken schon in deren Rate.

Bei der Kreditkarte werden mögliche Fixkosten mit Hinweis gefragt (z. B. Amazon Prime neben anderen Einkäufen bei Amazon).

„Alle als Liste“ überspringt die Fragen. Danach kommt die Liste zum Prüfen; gespeichert wird erst mit „… Ausgaben übernehmen“.
Bis dahin merkt sich das Gerät die Antworten (localStorage `fd-auszug`), falls die App dazwischen neu lädt: dieselbe PDF noch
einmal wählen.

## Kreditkartenabrechnung

**Ausgaben → 💳 Kreditkartenabrechnung (PDF) einlesen.** Ob es ein Kontoauszug oder eine Abrechnung ist, erkennt die App
selbst (Kartennummer „1234 56XX XXXX 7890“ plus „Umsatzaufstellung“, „Karteninhaber“ usw.), beide Knöpfe nehmen beides.

- **Datum** ist das Belegdatum (Tag des Einkaufs), nicht das Buchungsdatum. Das Jahr kommt aus dem Zeitraum der Abrechnung:
  Belege vom Dezember in der Januar-Abrechnung gehören ins Vorjahr.
- **Name** ist der Händler ohne Land, Ort und Bestellnummer (alle Schreibweisen von Amazon werden „Amazon“).
- **Probe** (auch beim Kontoauszug mit altem und neuem Kontostand): alter Saldo plus alle Buchungen muss den neuen Saldo
  ergeben. Sonst warnt die App.

Geprüft an echten Abrechnungen der MLP Banking AG (Einkauf „12,34-“) und der Advanzia Bank (Einkauf „12,34“, Zahlung „-12,34“),
Kontoauszüge an MLP Banking AG und VR-Bank. Andere Banken sind nur mit erfundenen Beispielen geprüft.

Schnittstellen (nur Eltern):

```
POST /api/budget/statement/check   {rows: [{date: "JJJJ-MM-TT", amount_cents: 4312, title, text, key}], card?: bool, issuer?: string}
  → {rows: [{index, imported: bool, duplicate: {id, description, spent_on} | null,
             fixed: {name, by: "name" | "betrag" | "zinsen", sure: bool} | null, category_id: int | null}]}
POST /api/budget/statement/import  {rows: [{date, amount_cents, title, text, key, category_id, tax?, profile_ids?}]}
     declined?: [{date, amount_cents, title, text, key, recurring?: bool}]   („Nein“, geht auch mit rows: [])
  → 201 {added, skipped, ids, declined}
```

Tests: `php backend/tests/run.php` (StatementTest) und `node --test tests/js/*.test.mjs` (statement.test.mjs).
Erfundene Beispiel-Auszüge verschiedener Banken: `tests/js/kontoauszuege/` (neu erzeugen mit `erzeugen.py`).
