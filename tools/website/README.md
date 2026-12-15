# Werkzeuge für die Verkaufswebseite

Erzeugen Bilder, Videos und Unterseiten von `website/`. Nur Demodaten (`backend/seed.example.json`,
`docs/budgetplanung-beispiel.json`), nie echte Namen oder Werte.

1. App lokal mit Demodaten starten (README, Passwort `familie-demo`), Budgetplanung aus
   `docs/budgetplanung-beispiel.json` einlesen (Lebensmittel+Konsum als ein Posten „Ausgaben“), PIN 1234 für Elternteil 1.
2. `node demo-1.cjs && node demo-2.cjs && node demo-3.cjs` (Ausgaben, Wünsche, Essen, Belege; demo-3 braucht /tmp/beleg-*.pdf)
3. `node bilder.cjs` (W=760 für Grafiken, W=430 für Handy-Bilder), `node bilder-extra.cjs`, `node videos.cjs` (braucht ffmpeg)
4. Im Ordner `website/`: `python3 ../tools/website/unterseiten.py` schreibt kalender/wuensche/listen/ausgaben/budgetplanung.html neu
