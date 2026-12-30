# Budgetplanung

In der Eltern-App (Menüpunkt **Budgetplanung**, nach der Eltern-PIN) und am Küchen-Display (Menü 📊, erst nach der Eltern-PIN, sperrt wie die Ausgaben nach 2 Minuten ohne Berührung).
„Budget“ heißt jetzt **Ausgaben**: dort werden nur Ausgaben erfasst (Kassenzettel, Rechnungen).

## Was drin ist

- **Monat**: Einnahmen, Ausgaben, Saldo, Spar- und Kreditquote, Restschuld heute; Tabelle *Einkünfte / Ausgaben / Delta*
  je Person (wie in der Excel-Vorlage), Kostenarten und alle Posten mit Aufteilung auf die Personen.
- **Analysen**: Einnahmen und Ausgaben je Monat, Saldo je Monat und aufsummiert, Kostenarten im Jahr, Kennzahlen
  (Anteil am Netto für Wohnen, Kredite, Versicherungen, Vorsorge/Sparen, Fixkosten), je Person im Jahr,
  Lebensmittel und Konsum Plan gegen Ist, größte Posten, Ausblick 5 Jahre (Saldo und Restschuld, wann welcher Kredit endet).
  Jede Grafik zeigt beim Antippen die Werte und hat darunter „Zahlen als Tabelle“.
  **Entwicklung der Fixkosten**: je Monat seit Start der App (erster Aufruf der Budgetplanung bzw. erste erfasste
  Ausgabe) die Fixkosten (monatlich umgelegt, ohne den Posten der erfassten Ausgaben) und Fixkosten + erfasste Ausgaben.
  Ab dem laufenden Monat gestrichelt hochgerechnet: Laufzeiten, Kredit-Enden und Betragsänderungen der Posten, die
  Ausgaben als Mittelwert der abgeschlossenen Monate. Reicht bis Ende nächsten Jahres bzw. bis zur letzten Kreditrate;
  abgelaufene Kalenderjahre lassen sich einzeln anzeigen (Daten: `trend` in GET /planning).
  **Ausgaben und Kosten je Person** (Zeitraum Jahr bis heute oder ein Monat):
  *Wer hat welche Ausgaben?* zeigt die erfassten Ausgaben je Person als gestapelte Säule nach Kategorien, nach den Kästchen
  „Für:“ bei der Ausgabe. Mehrere angehakte Personen teilen sich eine Ausgabe gleich; ohne Haken steht sie unter „Familie“.
  *Kosten im Verhältnis zum Einkommen* stellt je Person das Einkommen neben Fixkosten + erfasste Ausgaben; die Beträge
  erscheinen beim Antippen. Ausgaben ohne Haken verteilen sich hier im Verhältnis der Plan-Beträge. Im laufenden Monat zählt nur, was schon
  erfasst ist (nicht der Plan), vor der ersten erfassten Ausgabe und in der Zukunft der Plan. Haken „Kosten und Einkommen der
  Kinder gleich auf die Eltern umlegen“ gilt je Gerät (Daten: `expense_persons`, `cost_persons` je Monat in GET /planning).
  *Mögliche Werbungskosten und Sonderausgaben* zeigt je Person die Beträge aus dem Reiter Steuererklärung.
- **Gesundheit** (`gesundheit.js`, Rechnen in `gesundheit-regeln.js`, Server `Health.php`): alle Ausgaben der Kategorien
  Arzneimittel und medizinische Leistungen je Person, nach **Behandlungsjahr** (Kaufdatum, wenn keins eingetragen ist).
  - **Erstattung** je Rechnung (hier oder direkt bei der Ausgabe): eingereicht, erstatteter Betrag (leer = keine Antwort,
    0 = abgelehnt). Für die Steuer zählt nur die Differenz; Voll-Erstattetes steht mit 0 € in der Liste. Für die Steuer gilt
    weiter das Datum der Ausgabe. In `tax` stehen dazu `paid_cents`, `refund_cents` und `health`.
  - **Haken „auf Rezept“** bei Arznei- und Hilfsmitteln (beim Erfassen, Ändern und hier; gespeichert als `art: "rezept"`):
    Nur mit Haken gelten sie als einreichbar. Steht auf dem Beleg etwas von einem Rezept, ist er vorgewählt.
    Bei der Kategorie Arzneimittel folgt ihm der Haken „Steuererklärung“ (`tax_rx`, § 64 EStDV); von Hand bleibt er änderbar.
  - **Arzneimittel ohne Rezept**: eigene Jahressumme, je Person und als Liste. Haben welche noch den Steuer-Haken (vor dieser
    Regel erfasst), lässt er sich dort auf einmal entfernen.
  - **Positionen**: Arztrechnung als PDF oder Foto hochladen, der Browser liest Datum, Ziffer (GOÄ/GOZ), Text, Faktor und Betrag.
    Daraus schlägt die App die Art vor (Vorsorge, Behandlung, Rezept, Zahnersatz); sie ist änderbar. Steht auf einer
    Vorsorge-Rechnung noch etwas anderes, gilt sie als Behandlung, und die App rät zu getrennten Rechnungen.
  - **Einreichen oder Rückerstattung** (ARAG MedBest 0, je Person): ohne eingereichte Behandlung gibt es 900 € Pauschale
    (Kinder 450 €) und 2 Monatsbeiträge. Vorsorge laut ARAG-Verzeichnis, Impfungen und Zahnreinigung schaden nicht, jede andere Rechnung kostet
    alles. Deshalb gibt es nur zwei Wege: alles einreichen oder nur die Vorsorge. Von der Rückerstattung geht die Steuer ab,
    weil sie die Sonderausgaben senkt. Beitragsrückerstattung und Pauschale stehen je Person und gelten in Folgejahren weiter, bis neue da sind.
    Quellen: [Bedingungsheft](https://www.arag.de/medien/pdf/bedingungen/gesundheit/arag-pkv-bedingungen.pdf) (Tarif MedBest, Ziffer 1 b, 4 und 6), [Rückerstattung](https://www.arag.de/service/kundenservice/krankenversicherung/rueckerstattung/),
    [Vorsorge-Verzeichnis MedBest](https://www.arag.de/assets/document/27-1117-vorsorgeleistungen-tarif_medbest-4.2026.pdf).
    Jedes Jahr prüfen: Verzeichnis.
  - **Gesetzlich mit Zusatzversicherung** (Versicherung „gesetzlich oder andere“, gespeichert als `tariff: "andere"`): Rechnungen und Erstattungen
    wie bei allen, dazu eine Übersicht offen, eingereicht, erstattet statt des Vergleichs mit der Rückerstattung. Hilfsmittel wie
    eine Brille lassen sich hier auch ohne Haken „auf Rezept“ einreichen, Arzneimittel nicht.
    Unter „Versicherung ändern“ lassen sich Zusatztarife anhaken (`plans`, Regeln in `ZUSATZ` und `supplementClaims`). Die App nennt
    dann je offener Rechnung Versicherer und Betrag und zählt Jahresgrenzen mit; wo die Kasse mitzahlt, steht nur die Regel.
    Dazu gehören die **Barmer** (`barmer(year, bonus)`, Beträge für 2026 und ab 2027) und das Bonusheft (`bonusheft-5`, `bonusheft-10`).
    Bei Zahnarztrechnungen gibt es das Feld „Anteil der Krankenkasse“ (`kasse_cents`, auf der Rechnung schon abgezogen); damit schätzt
    die App den Zahnersatz. Oben steht die Summe, was voraussichtlich noch zurückkommt (`expectedRefund`).
    Quellen Barmer: [Zahnersatz](https://www.barmer.de/unsere-leistungen/leistungen-a-z/zahngesundheit/zahnersatz-1003174), [Zahnreinigung](https://www.barmer.de/unsere-leistungen/leistungen-a-z/zahngesundheit/professionelle-zahnreinigung-1055474),
    [Brillen](https://www.barmer.de/unsere-leistungen/leistungen-a-z/hilfsmittel/hilfsmittel-a-z/brillen-und-kontaktlinsen-1056020), [Zuzahlungen](https://www.barmer.de/unsere-leistungen/leistungen-a-z/zuzahlung-eigenanteil/zuzahlung-und-eigenanteil-1003100),
    [Satzung](https://www.krankenkassen.de/download/krankenkassen-satzung/250/barmer-satzung-der-barmer-barrierefrei-19-data_21.07.26.pdf) (Impfungen, § 32), Vergleich 2026/2027: [Fachmakler](https://www.ihr-fachmakler.de/gkv-zuzahlungen-2027-zahnersatz-festzuschuss/).
    Quellen: [uni-GZ](https://www.universa.de/site/assets/files/7470/bedingungen-private_zusatzversicherung-ambulant_zahn-uni_gz.pdf) (Stand 11/2019; Hilfsmittel und Brillen
    laut Ziffer 2.2.1 „nach Vorleistung“ der Kasse, laut § 4 (3) mit ärztlicher Verordnung; bei Brillen zahlt uniVersa in der Praxis auch ohne Rückfrage), [uni-SZ](https://universa.de/site/assets/files/7437/bedingungen-private_zusatzversicherung-stationaer-uni_sz.pdf)
    (uni-SZ-E laut [Produktseite](https://www.universa.de/produkte/private-zusatzversicherung/stationaere-zusatzversicherung/) mit gleichen Leistungen),
    [V.I.P. dental](https://zahnzusatz.inovexx.de/downloads/die-bayerische/vip-dental/2016-12-01/B_273042_Fragen_und_Antworten_VIP_dental.pdf) (Stand 12/2016). V.I.P. dental Plus fehlt.
  - **ARAG-Vertragsinformation** („Mögliche Rückerstattung für JJJJ“, kommt jedes Jahr): PDF oder Foto hier einlesen, der Browser
    liest Jahr, Beitrags- und Pauschalerstattung je Person (`parseBonusLetter`), ordnet nach Vornamen zu und vergleicht mit dem
    Gesamtbetrag. Gespeichert werden nur die Beträge und das Datum des Schreibens, nicht die Datei.
    Laut Schreiben zählt das Behandlungsdatum, bei Arznei- und Hilfsmitteln der Tag des Bezugs. Rechnungen lassen sich auch nach der
    Auszahlung noch einreichen, die Rückerstattung wird dann verrechnet.
  - Daten: `health` in GET /planning, `PUT /api/planning/health/{Ausgabe}` (`art`, `treated_on`, `submitted`, `refund_cents`,
    `positions`), `PUT /api/planning/health/insurance/{Person}/{Jahr}`.
- **Steuererklärung**: alles mit dem Haken „Steuererklärung“ je Person: Ausgaben (nach Kaufdatum), Fixkosten (Haken im
  Formular; zählt, was im Jahr abgebucht wird, auch noch kommende Abbuchungen) und Termine. Die Raten aus
  „Schulden“ und der Posten der erfassten Ausgaben haben keinen eigenen Haken. Jeder Eintrag bekommt nach Stichworten
  eine Steuerart (Werbungskosten, Sonderausgaben, außergewöhnliche Belastungen, haushaltsnahe Leistungen); Antippen
  ändert sie, ohne Treffer steht er unter „Noch zuordnen“. Ausgaben und Termine ohne Person zählen gleich auf die Eltern,
  Anteile der Kinder ebenfalls, außer „Kinder einzeln zeigen“ ist an (je Gerät). Gezeigt werden volle Beträge, ohne
  Pauschbeträge, Höchstgrenzen oder zumutbare Belastung (die berücksichtigt erst die Simulation). Import-Feld der Fixkosten: `"steuer": true`; fehlt es, sind die
  Haken nach `--ersetzen` weg. Daten: `tax` in GET /planning, Steuerart per `PUT /api/planning/tax`
  mit `{"source": "item|expense|event", "id", "kind"}` (`kind` leer = Vorschlag).
  **Fahrten zum Arzt**: Steht bei einem Termin mit Haken und Steuerart „Außergewöhnliche Belastungen“ eine Strecke in der Notiz
  (oder in der Beschreibung im Google-Kalender), zählt die App 0,30 € je gefahrenem Kilometer (`EventTax::drivenKm`). „4 km“ ist die einfache Strecke, also
  8 km; mit „hin und zurück“ oder „gesamt“ wird nicht verdoppelt. Ohne Kilometer bleibt der Termin ohne Betrag und steht unter
  „Vorher noch klären“. Das Finanzamt darf das Auto auf die Kosten von Bus und Bahn begrenzen, wenn diese zumutbar gewesen wären
  (BFH III R 5/98, [H 33.1–33.4 EStH](https://datenbank.nwb.de/Dokument/1077356_33___1___33___4/)); das prüft die App nicht.
  **Arbeitstage je Elternteil** (`WorkTax.php`): Arbeitstage nach Wochentagen ohne gesetzliche Feiertage in Bayern (Mariä
  Himmelfahrt abwählbar) minus Homeoffice (Schalter im Kalender, dazu ein Feld für nicht eingetragene Tage), Dienstreisen,
  Urlaub und Krankheit = Bürotage. Kein Tag zählt doppelt: Feiertag vor Dienstreise vor Homeoffice. Wochentage und Entfernung
  gelten im Folgejahr weiter, Urlaub und Krankheit beginnen bei 0. Berechnet werden
  Entfernungspauschale (ab 2026 0,38 € je vollem km; bis 2025 0,30 € für die ersten 20 km, danach 0,38 €; ohne eigenes Auto höchstens
  4.500 €), Homeoffice-Pauschale (6 €, höchstens 210 Tage) und Dienstreisen (0,30 € je gefahrenem km, Verpflegung
  14/28 € im Inland, abzüglich Teil-Erstattung). Mit dem Haken „vom Arbeitgeber erstattet“ zählt eine Dienstreise
  nicht zu den Werbungskosten, ihre Tage gehen aber weiter von den Bürotagen ab. Markierte „Pendelkosten“ zählen neben der Entfernungspauschale nicht mit.
  **Einzelne Beträge** ohne Ausgabe oder Fixkosten (z. B. Zinsen eines Studienkredits) je Elternteil und Jahr:
  `POST/PATCH/DELETE /api/planning/tax-extras`; Zinsen lassen sich aus dem Tilgungsplan unter „Schulden“ übernehmen.
  **Steuer-Simulation** (`public/steuer.js`): einbehaltene Lohnsteuer minus Einkommensteuer des Jahres = Rückerstattung
  oder Nachzahlung. Steuerklasse (I bis VI, vorbelegt IV) je Person und Veranlagung (gemeinsam/getrennt) sind wählbar;
  Steuerklasse gilt in Folgejahren weiter. Bruttoarbeitslohn und einbehaltene Lohnsteuer kommen in dieser Reihenfolge aus:
  der Lohnsteuerbescheinigung (PDF, Foto oder Mail, siehe [verdienstnachweise.md](verdienstnachweise.md)), im abgelaufenen
  Jahr den von Hand eingetragenen Zeilen 3 und 4, sonst einer **Hochrechnung** (`projectYear`): Lohnsteuer laut
  Verdienstnachweisen (Jahreswerte des letzten Nachweises, sonst Monatswerte), übrige Monate geschätzt und an den
  Nachweisen ausgerichtet, kommende Monate mit dem üblichen Gehalt. Im laufenden Jahr gilt immer die Hochrechnung, solange keine
  Bescheinigung da ist. Berücksichtigt: Arbeitnehmer- und Sonderausgaben-Pauschbetrag, Vorsorge pauschal,
  Kinderbetreuung 80 %, Eigenanteil bei Belastungen, § 35a, Kindergeld oder Kinderfreibetrag. Nicht: Kirchensteuer, Soli, Elterngeld
  (bewusst weggelassen) und Versicherungen/Riester. Neue Steuerwerte: Tarif in `steuer.js` (`TAX_YEARS`), Kilometer- und
  Homeoffice-Sätze in `WorkTax.php`; für Jahre ohne Eintrag gelten die letzten bekannten (2027 war Ende 2026 noch
  nicht beschlossen: geplant 1.430 € Arbeitnehmer-Pauschbetrag).
  **Für Taxfix** (`Taxfix.php`, `public/taxfix.js`): Kasten oben im Reiter mit allen Angaben in der Reihenfolge von Taxfix (Über dich,
  Job je Elternteil, Kinder, Ausgaben). Er enthält Eingabewerte (Tage, Kilometer, volle Beträge), weil Taxfix Pauschalen,
  Höchstbeträge und Eigenanteil selbst rechnet. Bei gemeinsamer Veranlagung eine Liste mit vollen Beträgen, bei getrennter je Elternteil eine.
  Antippen kopiert ohne Tausenderpunkt; Haken liegen je Gerät und Jahr in localStorage (`taxfix-JJJJ`) und
  verschwinden, sobald sich der Wert ändert. „Vorher noch klären“ nennt fehlende Angaben. Grundlage sind die Hilfeseiten
  (support.taxfix.de, Dezember 2026), nicht die App selbst: Der Wortlaut der Fragen kann abweichen. Daten: `taxfix` in GET /planning,
  dieselbe Liste als Blatt **Taxfix** im Jahresabschluss.
  **Davon zählt für die Steuer**: Teilbetrag einer Ausgabe oder (je Jahr) eines Fixkosten-Postens, z. B. nur der Arbeitslohn einer
  Handwerkerrechnung oder die Kita ohne Essensgeld. Gilt überall (Summen, Simulation, Excel, Taxfix):
  `PUT /api/planning/tax-part` mit `{"source": "item|expense", "id", "year", "part_cents"}` (leer = alles).
- **Fixkosten** (früher „Posten“): nur feste Ausgaben. Feste Einnahmen wie Kindergeld stehen im Reiter **Einnahmen**
  unter „Feste Einnahmen“ und haben dieselben Aufteilungen.
  Die Kostenarten (Wohnen, Versicherung …) lassen sich unter ⚙️ Einstellungen umbenennen, ergänzen und löschen;
  beim Löschen einer benutzten Kostenart wählt man, wohin ihre Fixkosten wechseln.
  - Aufteilung: *gleich auf alle* (alle vier), *nur Erwachsene*, *gleich auf Auswahl* (z. B. drei Personen),
    *je Person* (eigener Betrag je Person) oder *alle erfassten Ausgaben*.
  - Rhythmus monatlich, vierteljährlich, halbjährlich oder jährlich. Mit **Abbuchung am** (TT.MM., z. B. 15.01.) zählt
    der volle Betrag nur im Monat der Abbuchung, der Rhythmus läuft von dort weiter (vierteljährlich: 15.01., 15.04.,
    15.07., 15.10.). Ohne Datum wird der Betrag gleichmäßig auf die Monate verteilt (Jahresbetrag je Monat ein Zwölftel).
    Import-Feld: `"abbuchung": "01.11."`.
    Der Schalter **Monatlich umgelegt** neben der Jahresauswahl verteilt alle Beträge trotzdem gleichmäßig auf die
    Monate (gilt je Gerät).
  - **Betrag ändert sich** (Fixkosten und feste Einnahmen): im Posten unter „Änderung wirksam ab“ ein Datum
    (TT.MM.JJJJ) und den neuen Betrag eintragen, auch schon vorab. Bis zum Monat davor rechnet die Planung mit dem
    bisherigen Betrag, ab dem Monat des Datums mit dem neuen (01.03.2027: Februar alt, März neu). Mehrere Änderungen
    hintereinander gehen; dasselbe Datum noch einmal ersetzt den Eintrag. Der Betrag im Formular oben ist der Betrag
    vor der ersten Änderung; die Liste zeigt den heute gültigen Betrag und die nächste Änderung.
    Import-Feld: `"aenderungen": [{"ab": "01.03.2027", "betrag": 25.5}]` (oder `"je_person"`).
  - *alle erfassten Ausgaben*: ein einziger Posten (z. B. „Ausgaben“) nimmt je Monat alles, was im Reiter „Ausgaben“
    erfasst ist, egal welche Kategorie; verteilt auf die bei der Ausgabe angehakten Personen („Für:“), ohne Haken im
    Verhältnis der Plan-Beträge je Person. Die Aufteilung nach
    Kategorien zeigt die Übersicht „Erfasste Ausgaben“. Ältere getrennte Posten (Lebensmittel, Konsum) legt die App
    beim Öffnen zu einem Posten „Ausgaben“ zusammen (Plan-Beträge addiert). Laufender Monat: mindestens der Plan, bis er vorbei ist. Zukunft und Monate
    vor der ersten erfassten Ausgabe: der Plan.
  - **Schuldentilgung** kommt automatisch aus dem Reiter **Kredite**: je Kredit ein Eintrag „Rate …“ mit der Monatsrate,
    auf die Person des Kredits (ohne Person gleich auf die Eltern), von der ersten bis zur letzten Rate. Neue Kredite
    kommen dazu, Änderungen ziehen mit, ein gelöschter Kredit nimmt seine Rate mit. Ändern nur im Reiter Kredite.
    Beim Import werden Posten mit „kredit“ übersprungen, weil die Rate aus dem Kredit kommt.
- **Einnahmen** (früher „Gehalt“): **Feste Einnahmen** (z. B. Kindergeld) mit Aufteilung auf die Personen, **Sondereinnahmen** wie Steuerrückerstattung, Bonus oder Verkauf mit Datum, Betrag und
  Person (ohne Person gleich auf die Eltern); sie zählen im Monat des Eingangs. Dazu das Gehalt je Elternteil und Monat Brutto und Netto eintragen (Monat antippen) oder einen
  **Verdienstnachweis** einlesen (PDF hochladen, Ausdruck fotografieren oder per Mail, siehe
  [verdienstnachweise.md](verdienstnachweise.md)). Monate ohne Eintrag rechnen mit der
  **Gehaltssimulation**: Grundentgelt × (1 + Punkte × 0,28 %) × Wochenstunden / Tarifstunden, wie in der Excel-Datei
  (z. B. 6.104 × (1 + 65 × 0,28 %) × 40/35 = 8.245,63 €). Gilt die Simulation „in der Planung“ ab einem Monat, nimmt
  jeder spätere Monat ohne Eintrag die jüngste. Das Netto schätzt die App mit eurem Netto-Anteil der letzten 12
  erfassten Monate (oder einem festen Anteil je Simulation). Weitere Simulationen (z. B. EG12B, 50 Punkte) dienen
  dem Vergleich.
- **Kredite**: Auszahlungsdatum, Auszahlungsbetrag, Beginn der Rückzahlung (erste Rate), Sollzins, Anzahl Raten und
  Monatsrate (ohne Monatsrate wird sie aus Zins und Anzahl Raten ausgerechnet). Kästchen „Zinsen bis zur ersten Rate der
  Restschuld zuschlagen“: ohne Haken (z. B. Bildungskredit) fallen bis einen Monat vor der ersten Rate keine Zinsen an,
  mit Haken kommen die Zinsen ab der Auszahlung zur Restschuld dazu (Import: `"zinsen_zuschlagen": true`). Der Tilgungsplan rechnet Zinsen monatlich (Zins / 12 auf die Restschuld). **Stand heute** = Restschuld
  nach der letzten fälligen Rate plus die seitdem aufgelaufenen Zinsen (taggenau, Tage / 365). Optional: Stand laut
  Kontoauszug an einem Tag (ab da wird von dort weitergerechnet, z. B. nach Umschuldung) und Sondertilgungen.
  Grafiken: Restschuld aller Kredite über die Zeit mit „heute“, Laufzeiten, Restschuld je Kredit, Mini-Verlauf je Kredit.
- **Kreditkarte und Dispo ausgeglichen**: Haken „<Monat> ausgeglichen“ direkt auf der Karte (oder unter „Rückzahlung
  eintragen“ für frühere Monate). Die Restschuld springt sofort auf 0 € (laufender Monat: ab heute, frühere Monate: am
  Monatsende). Gezahlt gilt Restschuld + Zinsen seit der letzten Rate; das steht im Monat als Schuldentilgung in den
  Fixkosten und zählt in allen Grafiken und Analysen. Haken weg = alter Stand. Eine eingetragene Rückzahlung, die
  mindestens die Restschuld deckt, gleicht ebenfalls aus (keine Cent-Reste aus Tageszinsen). Rückzahlungen im laufenden
  Monat zählen ab dem Tag des Eintrags. Wieder im Minus: Knopf „Neuer Stand“ (Betrag + Tag), ab dem Tag zählt die
  Schuld wieder (`PUT /api/planning/loans/{id}/settled/JJJJ-MM` mit `{"settled": true|false}`,
  `POST /api/planning/loans/{id}/balance` mit `{"balance_cents", "date"}`).
- Nach einem Update holt der Browser App-Dateien immer frisch (`.htaccess`: `Cache-Control: no-cache` für html/js/css).

## Eigene Werte einlesen

Die echten Zahlen gehören nicht ins Git. Eine private JSON-Datei (Format wie
[budgetplanung-beispiel.json](budgetplanung-beispiel.json), Beträge in Euro, Personen mit ihrem Namen in der App)
auf den Server laden und einlesen:

```sh
php backend/bin/budgetplanung-import.php budgetplanung.json --ersetzen
rm budgetplanung.json
```

`--ersetzen` löscht vorher alle Posten, Gehälter, Simulationen und Kredite; ohne kommt alles dazu.
Danach lässt sich alles in der App ändern. Die Daten liegen in der SQLite-Datenbank und sind damit im nächtlichen Backup.

## Monats- und Jahresabschluss als Excel

Nach jedem abgeschlossenen Monat legt die App eine Excel-Datei auf dem Server ab. Den Jahresabschluss legt sie **nur auf
Bestätigung** ab: Reiter **Jahr**, vergangenes Jahr wählen, unten „Jahresabschluss JJJJ ablegen“. So ist Zeit, die
Lohnsteuerbescheinigungen und die letzten Rechnungen nachzutragen. Aufbau wie die Excel-Vorlage: Blatt **Budgetplanung** mit *Bezeichnung | je Person | Gesamt |
Kostenart | Aufschlüsselung | Rhythmus*, eine Zeile je Gehalt (netto), Sondereinnahme, feste Einnahme und Fixkosten,
darunter *Summe Einkünfte*, *Summe Ausgaben* und *Delta* (als Formeln). Dazu die Blätter Kostenarten, Ausgaben (Ist
gegen Limit), Gehalt (Brutto/Netto) und Kredite (Restschuld am Monats- bzw. Jahresende). Der Jahresabschluss hat
zusätzlich das Blatt **Monate** (jede Zeile mit Januar bis Dezember und Summe), das Blatt **Steuererklärung** mit allem aus
dem gleichnamigen Reiter je Person (Summen je Steuerart, Arbeitstage, Lohnsteuer und Simulation, Dienstreisen, alle
Einträge; Kinderkosten je zur Hälfte bei den Eltern) und das Blatt **Termine Steuer**: alle
Termine mit dem Haken „Steuererklärung“ (z. B. Fahrten zum Arzt), die in dem Jahr beginnen, untereinander mit Datum,
Uhrzeit, Personen, Ort, Notiz, gefahrenen Kilometern und Fahrtkosten. Haken nachträglich gesetzt? Den Jahresabschluss mit „Neu erstellen“ neu schreiben.
Steht ein Termin nicht mehr im Kalender (z. B. direkt bei Google gelöscht), bleibt er mit einem Hinweis in der Liste.

- Ablage: `data/budgetplanung/JJJJ/JJJJ-MM_Budgetplanung.xlsx` und `JJJJ_Jahresabschluss_Budgetplanung.xlsx`
  (nicht im Web erreichbar). Im Reiter **Jahr** unten zum Herunterladen; „Neu erstellen“ schreibt eine Datei mit dem
  heutigen Stand neu, etwa nach nachträglich eingetragenen Werten.
- Ändert sich nach dem Ablegen des Jahresabschlusses noch etwas für die Steuer, steht dort ein Hinweis. Neu geschrieben
  wird er nur mit „Neu erstellen“, nie von selbst.
- Wann: Strato Basic hat keine Cronjobs. Die App legt fehlende Monatsabschlüsse beim Öffnen der Budgetplanung an, der Pi
  nachts vor dem Backup (`/api/admin/plan-exports`). Verpasste Monate werden nachgeholt (höchstens 12), los geht es mit
  dem Monat vor dem ersten Öffnen nach dem Update.
- Abbuchungsdaten zählen wie im Monat ohne den Schalter „Monatlich umgelegt“.
- Braucht die PHP-Erweiterung `zip` (bei Strato vorhanden). Fehlt sie, läuft die Budgetplanung normal weiter und
  der Fehler steht im PHP-Fehlerprotokoll.
- Backup: der Pi spiegelt die Dateien nach `Budgetplanung/` in jedem Stand (unveränderte als Hardlink).
