# Einkaufsliste nach dem Weg durch den Markt

Die Einkaufsliste ist nach Abteilungen sortiert, am Handy, am Küchen-Display und beim Vorlesen durch Alexa:

1. Obst & Gemüse
2. Brot & Backwaren
3. Wurst, Fleisch & Fisch
4. Käse
5. Milch, Eier & Kühlregal
6. Frühstück, Kaffee & Tee
7. Backzutaten
8. Nudeln, Reis & Konserven
9. Süßes & Snacks
10. Getränke
11. Drogerie & Baby
12. Haushalt
13. Sonstiges (was die App nicht zuordnen kann)
14. Tiefkühl

Innerhalb einer Abteilung steht das Neueste oben, Abgehaktes rutscht wie bisher ganz nach unten.
Eigene Listen (Packlisten …) behalten ihre Reihenfolge.

Die Reihenfolge zwischen Obst und Tiefkühl ist ein üblicher Laufweg, nicht im Markt nachgemessen. Die Kassenbons helfen
dabei nicht: REWE druckt die Posten offenbar nach Warengruppen und nicht in der Reihenfolge des Einkaufs.

## Ändern

Alles steht in `backend/src/Aisles.php`. Für eine andere Reihenfolge die Blöcke in `AISLES` umstellen, für einen falsch
einsortierten Artikel ein Stichwort bei der richtigen Abteilung ergänzen (ohne Umlaute, Einzahl). Gespeichert wird nichts
davon, jede Änderung wirkt sofort auch für Einträge, die schon auf der Liste stehen.
Tiefkühlware, die es auch frisch gibt, erkennt die App an „TK“, „Tiefkühl“ oder „gefroren“ („TK Himbeeren“).
