# Texterkennung für Kassenzettel (läuft nur im Browser)

Unverändert übernommene Dateien, damit kein externer Dienst nötig ist und das Foto das Handy nie verlässt:

| Datei | Herkunft (npm) | Lizenz |
|---|---|---|
| `tesseract.min.js`, `worker.min.js` | tesseract.js 7.0.0 (`dist/`) | Apache-2.0 |
| `tesseract-core-simd-lstm.wasm.js` | tesseract.js-core 7.0.0 | Apache-2.0 |
| `deu.traineddata` | @tesseract.js-data/deu 1.0.0 (`4.0.0_best_int`, entpackt) | Apache-2.0 |

Die Dateien werden erst geladen, wenn jemand im Budget „Kassenzettel fotografieren“ antippt (ca. 6 MB, danach im Browser-Cache).
Benötigt WebAssembly mit SIMD (alle aktuellen Handys: iOS ab 16.4, Android-Chrome ab 91).
