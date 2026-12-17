#!/bin/sh
# Baut die Klick-Demo nach website/demo/app aus der App-Oberfläche (public/ von Branch 3nyifu).
# Aufruf: sh bauen.sh /pfad/zur/app  (Demodaten vorher mit aufnehmen.py aufnehmen)
set -e
APP="$1"; HIER="$(cd "$(dirname "$0")" && pwd)"; ZIEL="$HIER/../../../website/demo/app"
mkdir -p "$ZIEL"
for f in index.html styles.css app.js budget.js charts.js events.js homeoffice.js kitchen.js kontoauszug.js lists.js meals.js passkey.js statement.js \
         payslip.js planung.js receipt.js scan.js ui.js verdienst.js wishes.js; do
  [ -f "$APP/public/$f" ] && cp "$APP/public/$f" "$ZIEL/$f"
done
mkdir -p "$ZIEL/icons" "$ZIEL/vendor/fonts"
cp "$APP/public/icons/icon.svg" "$ZIEL/icons/"
cp "$APP/public/vendor/fonts/"* "$ZIEL/vendor/fonts/"
cp "$HIER/demo-api.js" "$ZIEL/"
# Kein Service Worker, kein Manifest (die Demo ist keine installierbare App)
sed -i 's#^if ("serviceWorker" in navigator) navigator.serviceWorker.register("/sw.js");$##' "$ZIEL/app.js"
grep -q 'serviceWorker' "$ZIEL/app.js" && { echo "Service-Worker-Zeile nicht entfernt"; exit 1; }
sed -i 's#  <link rel="manifest" href="manifest.webmanifest">\n##; /rel="manifest"/d; /apple-touch-icon/d' "$ZIEL/index.html"
sed -i 's#<title>Familiendashboard</title>#<title>Familiendashboard · Demo</title>\n  <meta name="robots" content="noindex">#' "$ZIEL/index.html"
sed -i 's#  <script type="module" src="app.js"></script>#  <script src="demo-daten.js"></script>\n  <script src="demo-api.js"></script>\n  <script type="module" src="app.js"></script>#' "$ZIEL/index.html"
# Hinweise, die nur in der Demo anders lauten
sed -i 's#"🔔 Mitteilungen gehen, sobald die App über ihre https-Adresse geöffnet ist."#"🔔 In der echten App kommen hier Mitteilungen aufs Smartphone, etwa bei neuen Wünschen der Kinder oder neuen Terminen."#' "$ZIEL/wishes.js"
grep -q "In der echten App kommen" "$ZIEL/wishes.js" || { echo "Mitteilungs-Hinweis nicht ersetzt"; exit 1; }
# Kamera und Datei-Auslesen (Kassenzettel, Verdienstnachweise) gibt es nur in der echten App
MSG='() => window.demoToast("Demo: In der echten App liest sie Foto oder PDF direkt auf dem Gerät aus. Hier bitte von Hand erfassen.")'
sed -i "s#onclick: camera }, \"📷 Kassenzettel fotografieren\"#onclick: $MSG }, \"📷 Kassenzettel fotografieren\"#; s#onclick: () => file.click() }, \"📎 Foto oder PDF hochladen\"#onclick: $MSG }, \"📎 Foto oder PDF hochladen\"#" "$ZIEL/budget.js"
sed -i "s#onclick: () => file.click() }, \"📄 PDF hochladen\"#onclick: $MSG }, \"📄 PDF hochladen\"#; s#onclick: camera }, \"📷 Ausdruck fotografieren\"#onclick: $MSG }, \"📷 Ausdruck fotografieren\"#" "$ZIEL/verdienst.js"
[ "$(grep -c demoToast "$ZIEL/budget.js")" = 2 ] && [ "$(grep -c demoToast "$ZIEL/verdienst.js")" = 2 ] || { echo "Kamera-Knöpfe nicht ersetzt"; exit 1; }
# Kontoauszug: statt PDF-Auswahl ein erfundener Beispiel-Auszug aus demo-api.js
python3 - "$ZIEL/budget.js" <<'PY' || { echo "Kontoauszug-Demo nicht eingebaut"; exit 1; }
import sys, re
p = sys.argv[1]; t = open(p, encoding="utf-8").read()
s = t.index("statementBox(summary.categories,")
e = t.index("\n    }),", s) + len("\n    }")
assert t.count("statementBox(summary.categories,") == 1
t = t[:e] + ", { demo: () => window.demoStatement() }" + t[e:]
open(p, "w", encoding="utf-8").write(t)
PY
grep -q "demo: () => window.demoStatement()" "$ZIEL/budget.js" || { echo "Kontoauszug-Demo fehlt"; exit 1; }

# Termin-Fenster der Küche über dem Jetzt-Strich (z-index 2) zeigen, bis die App das selbst hat
grep -q "^\.k-modal {[^}]*z-index" "$ZIEL/styles.css" || printf '\n.k-modal { z-index: 10; }\n' >> "$ZIEL/styles.css"
# PIN-Eingabe an der Küche (600 px hoch): Bereich scrollbar und kompakter, damit OK und Zurück ganz sichtbar sind
grep -q "^\.k-panel-body {[^}]*min-height" "$ZIEL/styles.css" || cat >> "$ZIEL/styles.css" <<'CSS'
.k-panel-body, .k-modal > * { min-height: 0; }
@media (max-height: 680px) {
  .kitchen .pin { grid-template-columns: minmax(0, 1fr) auto; column-gap: 24px; row-gap: 8px; max-width: 520px; margin: 4px auto; align-items: center; }
  .kitchen .pin > * { grid-column: 1; }
  .kitchen .pin > .pin-pad { grid-column: 2; grid-row: 1 / span 7; }
  .kitchen .pin .face { --size: 64px; }
  .kitchen .pin h1 { font-size: 1.2rem; margin: 0; }
  .kitchen .pin-pad { grid-template-columns: repeat(3, 60px); gap: 8px; }
  .kitchen .pin-pad button { width: 60px; height: 60px; font-size: 1.2rem; }
}
CSS
# Kein „null“ unter der Elternwahl der Küche
sed -i 's#    onCancel ? h("button", { class: "btn secondary", onclick: onCancel }, "Abbrechen") : null);#    ...(onCancel ? [h("button", { class: "btn secondary", onclick: onCancel }, "Abbrechen")] : []));#' "$ZIEL/kitchen.js"
grep -q '\.\.\.(onCancel ? \[h("button"' "$ZIEL/kitchen.js" || { echo "null-Korrektur fehlt"; exit 1; }

# Fingerabdruck/Face ID gibt es in der Demo nicht (PIN 1234)
sed -i "s#^export async function passkeySupported() {\$#export async function passkeySupported() {\\n  return false;#" "$ZIEL/passkey.js"
grep -q "^  return false;" "$ZIEL/passkey.js" || { echo "Passkey nicht abgeschaltet"; exit 1; }
echo "Demo gebaut: $ZIEL"
