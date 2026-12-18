# Einkaufs-Vorschläge aus den Kassenbons

Die App merkt sich, was auf den Kassenbons steht, und macht daraus

- **Vorschläge für die Einkaufsliste** („🧾 Das kaufen wir oft“ über der Liste, am Handy und an der Küche).
  Umrandet sind die Sachen, die wahrscheinlich bald wieder nötig sind: Seit dem letzten Kauf ist so viel Zeit
  vergangen wie sonst zwischen zwei Käufen. Was schon auf der Liste steht, wird nicht vorgeschlagen.
  Was bei vielen Einkäufen hintereinander fehlte (z. B. Heidelbeeren im Winter), rutscht nach hinten.
- **Favoriten für die Kinder-Wünsche**: Beim Einkaufs-Wunsch stehen die oft gekauften, kindgerechten Sachen
  mit ⭐ vorne (Obst, Gurke, Würstchen …), danach die üblichen Bilder.

## Woher die Bons kommen

- **In den Ausgaben**: Kassenzettel fotografieren oder den eBon als PDF hochladen. Beim Speichern der Ausgabe
  gehen die erkannten Posten mit (Name, Menge, Preis). Derselbe Bon zählt nur einmal
  (Schlüssel: Datum, TSE-Transaktion und Summe).
- **Alte Bons auf einmal**: `php backend/bin/einkaeufe-import.php einkaeufe.json` (Format steht im Skript).
  Die Datei mit den Bons ist privat: nicht ins Git und nach dem Einlesen vom Server löschen.

## Bon-Texte → Produkte

`backend/src/Products.php` ordnet die Kürzel der Bons Produkten zu, z. B. „BAERL. SCHEIBEN“ → Bärlauch-Käse,
„H-MILCH 3,5%“ und „H-MILCH1,5%“ → Milch. Die Regeln werden bei jeder Auswertung neu angewendet: Eine neue
oder bessere Regel wirkt auch für alle schon eingelesenen Bons. Unbekannte Kürzel erscheinen lesbar gemacht
(„BIO CHIA SAMEN“ → „Bio Chia Samen“). `kids = true` macht ein Produkt zum Kandidaten für die Kinder-Wünsche.

## Schnittstelle

| Aufruf | Wer | Was |
|---|---|---|
| `POST /api/purchases` | Eltern | Bon mit Posten übernehmen (doppelte werden übersprungen) |
| `GET /api/purchases/stats` | Eltern | alle Produkte mit Häufigkeit, Abstand, zuletzt gekauft |
| `GET /api/purchases/suggestions` | Eltern, Küche | Vorschläge für die Einkaufsliste |
| `GET /api/purchases/kid-favorites` | jedes Gerät | Favoriten für die Wunsch-Auswahl |
