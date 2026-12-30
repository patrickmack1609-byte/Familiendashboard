# Einkaufsliste nach dem Weg durch den Markt

Die Einkaufsliste ist nach Abteilungen sortiert, am Handy, am Küchen-Display und beim Vorlesen durch Alexa:

1. Obst & Gemüse
2. Kühlregal (Tortellini, Schupfnudeln, Teig, Tofu …)
3. Brot, Backwaren & Eier
4. Wurst, Fleisch & Fisch
5. Käse
6. Milchprodukte
7. Frühstück, Kaffee & Tee
8. Backzutaten
9. Nudeln, Reis & Konserven
10. Süßes & Snacks
11. Getränke
12. Drogerie & Baby
13. Haushalt
14. Sonstiges (was die App nicht zuordnen kann)
15. Tiefkühl

Innerhalb einer Abteilung steht das Neueste oben, Abgehaktes rutscht wie bisher ganz nach unten.
Eigene Listen (Packlisten …) behalten ihre Reihenfolge.

Die Reihenfolge entspricht dem REWE der Familie (Stand 30.12.2026). Die Kassenbons helfen
dabei nicht: REWE druckt die Posten offenbar nach Warengruppen und nicht in der Reihenfolge des Einkaufs.

## Ändern

Alles steht in `backend/src/Aisles.php`. Für eine andere Reihenfolge die Blöcke in `AISLES` umstellen, für einen falsch
einsortierten Artikel ein Stichwort bei der richtigen Abteilung ergänzen (ohne Umlaute, Einzahl). Gespeichert wird nichts
davon, jede Änderung wirkt sofort auch für Einträge, die schon auf der Liste stehen.
Tiefkühlware, die es auch frisch gibt, erkennt die App an „TK“, „Tiefkühl“ oder „gefroren“ („TK Himbeeren“).
