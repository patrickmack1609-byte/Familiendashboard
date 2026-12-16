# STL-Betrachter (3d-druck.html)

Quelle: `viewer.js`, gebaut mit three.js (MIT-Lizenz) und esbuild zu `website/js/stl-viewer.min.js`:

    npm i three@0.187.0 esbuild
    npx esbuild viewer.js --bundle --minify --format=esm --legal-comments=eof --outfile=../../../website/js/stl-viewer.min.js

Die STL-Datei wird nur im Browser gelesen, nichts wird hochgeladen. Preise je kg stehen oben in `viewer.js`.
