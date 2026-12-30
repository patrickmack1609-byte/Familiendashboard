# Werkzeuge für die Verkaufswebseite

Erzeugen Bilder, Videos und Unterseiten von `website/`. Nur Demodaten (`backend/seed.example.json`,
`docs/budgetplanung-beispiel.json`), nie echte Namen oder Werte.

1. App lokal mit Demodaten starten (README, Passwort `familie-demo`), Budgetplanung aus
   `docs/budgetplanung-beispiel.json` einlesen (Lebensmittel+Konsum als ein Posten „Ausgaben“), PIN 1234 für Elternteil 1.
   Danach die Demo-Profile umbenennen (Patrick, 16.12.2026): Elternteil 1 = Kathrin (👩), Elternteil 2 = Herbert (🧔),
   Kind 1 = Lena, Kind 2 = Adrian (Tabelle profiles, Spalten name/avatar, dazu added_by/created_by in list_items, meals, receipts).
2. `node demo-1.cjs && node demo-2.cjs && node demo-3.cjs` (Ausgaben, Wünsche, Essen, Belege; demo-3 braucht /tmp/beleg-*.pdf)
3. `node bilder.cjs` (W=760 für Grafiken, W=430 für Handy-Bilder), `node bilder-extra.cjs`, `node videos.cjs` (braucht ffmpeg)
4. Im Ordner `website/`: `python3 ../tools/website/unterseiten.py` schreibt kalender/wuensche/listen/ausgaben/budgetplanung.html neu

Küche als 3D-Visualisierung (`kueche-3d/`): Blender als Python-Paket (`pip install bpy` in einer venv),
`python scene.py A|B|C 2400 1406 <samples>` rendert drei Kamerapositionen, `python3 compose.py` baut
daraus den Anfang des Küchen-Videos (Zugehen auf das Display) und hängt die Aufnahme der Küchenansicht an.

Seit 30.12.2026 kommen Bilder und Videos aus der Klick-Demo (website/demo/app), nicht mehr aus der lokalen App:
im Ordner `website/` `php -S 127.0.0.1:8099` starten, dann `node demo-bilder.cjs` (PNG nach /tmp/kt/neu, `H=907 O=… ONLY=phone`
für die hohen Startseiten-Bilder), `node demo-bilder-neu.cjs` (Steuer, Gesundheit, Kreditkarte, Laufweg, Küchen-Timer, Wünsche,
nach /tmp/kt/shots) und `node demo-videos.cjs` (nach /tmp/v). Bilder als WebP (Qualität 82) nach website/img. Das Küchen-Video
behält die ersten 4,2 s des alten 3D-Anfangs und blendet in die neue Aufnahme über (ffmpeg xfade, Versatz 3,4 s, 0,8 s).
