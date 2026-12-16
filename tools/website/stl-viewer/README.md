# STL-Betrachter (3d-druck.html)

Quelle: `viewer.js`, gebaut mit three.js (MIT-Lizenz) und esbuild zu `website/js/stl-viewer.min.js`:

    npm i three@0.187.0 esbuild
    npx esbuild viewer.js --bundle --minify --format=esm --legal-comments=eof --outfile=../../../website/js/stl-viewer.min.js

Die STL-Datei wird nur im Browser gelesen, nichts wird hochgeladen. Preise je kg stehen oben in `viewer.js`.

Farbaufteilung (ab zweifarbig): Antippen färbt eine Fläche (zusammenhängend bis 20° Knick, nur eben bis 2°, oder Pinsel mit 4 % der Modellgröße).
Die Prüfung „Farbwechsel innerhalb einer Schicht“ schneidet das Modell in 0,2-mm-Schichten: Liegen in einer Schicht mehrere Farben, kommen 50 % auf den Druck.
Eine einfarbige Deck- oder Bodenfläche ganz oben oder unten zählt nicht als Wechsel in der Schicht.
„Farbplan (3MF) speichern“ schreibt die bemalten Dreiecke als `paint_color` (Bambu Studio) und `slic3rpe:mmu_segmentation` (PrusaSlicer): Grundkörper = Extruder 1, Farbe 2 bis 4 = Extruder 2 bis 4.
