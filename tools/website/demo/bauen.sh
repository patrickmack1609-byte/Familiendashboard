#!/bin/sh
# Baut die Klick-Demo nach website/demo/app aus der App-Oberfläche (public/ aus main).
# Aufruf: sh bauen.sh /pfad/zur/app  (Demodaten vorher mit aufnehmen.py aufnehmen)
set -e
APP="$1"; HIER="$(cd "$(dirname "$0")" && pwd)"; ZIEL="$HIER/../../../website/demo/app"
mkdir -p "$ZIEL"
# Alle Oberflächen-Dateien außer dem Service Worker
rm -f "$ZIEL"/*.js.tmp
for f in "$APP"/public/*.js "$APP/public/index.html" "$APP/public/styles.css"; do
  case "$(basename "$f")" in sw.js) continue ;; esac
  cp "$f" "$ZIEL/$(basename "$f")"
done
mkdir -p "$ZIEL/icons" "$ZIEL/vendor/fonts"
cp "$APP/public/icons/icon.svg" "$ZIEL/icons/"
cp "$APP/public/vendor/fonts/"* "$ZIEL/vendor/fonts/"
cp "$HIER/demo-api.js" "$ZIEL/"
# Copilot: Beispiel-Gespräche aus der App mit den Demo-Daten (nachgestellte KI, siehe copilot-drehbuch.php)
if [ -f "$APP/public/copilot.js" ]; then
  php "$HIER/copilot-drehbuch.php" "$APP" "$ZIEL/demo-copilot.js" || { echo "Copilot-Gespräche nicht aufgenommen"; exit 1; }
fi
# Kein Service Worker, kein Manifest (die Demo ist keine installierbare App)
sed -i 's#^if ("serviceWorker" in navigator) {$#if (false) {   // Demo: kein Service Worker#' "$ZIEL/app.js"
grep -q '^if ("serviceWorker" in navigator)' "$ZIEL/app.js" && { echo "Service-Worker-Zeile nicht entfernt"; exit 1; }
grep -q '^if (false) {   // Demo: kein Service Worker' "$ZIEL/app.js" || { echo "Service-Worker-Block nicht gefunden"; exit 1; }
sed -i 's#  <link rel="manifest" href="manifest.webmanifest">\n##; /rel="manifest"/d; /apple-touch-icon/d' "$ZIEL/index.html"
sed -i 's#<title>Familiendashboard</title>#<title>Familiendashboard · Demo</title>\n  <meta name="robots" content="noindex">#' "$ZIEL/index.html"
sed -i 's#  <script type="module" src="app.js"></script>#  <script src="demo-daten.js"></script>\n  <script src="demo-laufweg.js"></script>\n  <script src="demo-copilot.js"></script>\n  <script src="demo-api.js"></script>\n  <script type="module" src="app.js"></script>#' "$ZIEL/index.html"
# Laufweg im Supermarkt: Abteilungen aus Aisles.php, damit auch neue Einträge in der Demo richtig einsortiert werden
php -r '
require $argv[1] . "/backend/src/Aisles.php";
$c = new ReflectionClass("Familie\\Aisles");
$a = [];
foreach ($c->getConstant("AISLES") as $k => [$n, $i, $w]) $a[] = [$k, $n, $i, preg_split("/\s+/", $w, -1, PREG_SPLIT_NO_EMPTY)];
$p = [];
foreach ($c->getConstant("PHRASES") as $re => $k) $p[] = [substr($re, 1, -1), $k];
echo "window.DEMO_AISLES = ", json_encode(["aisles" => $a, "flavours" => $c->getConstant("FLAVOURS"), "phrases" => $p, "other" => $c->getConstant("OTHER"), "frozen" => $c->getConstant("FROZEN")], JSON_UNESCAPED_UNICODE), ";\n";
' "$APP" > "$ZIEL/demo-laufweg.js" || { echo "Laufweg nicht exportiert"; exit 1; }

# Hinweise, die nur in der Demo anders lauten
sed -i 's#"🔔 Mitteilungen gehen, sobald die App über ihre https-Adresse geöffnet ist."#"🔔 In der echten App kommen hier Mitteilungen aufs Smartphone, etwa bei neuen Wünschen der Kinder oder neuen Terminen."#' "$ZIEL/wishes.js"
grep -q "In der echten App kommen" "$ZIEL/wishes.js" || { echo "Mitteilungs-Hinweis nicht ersetzt"; exit 1; }
# Kamera und Datei-Auslesen (Kassenzettel, Verdienstnachweise) gibt es nur in der echten App
MSG='() => window.demoToast("Demo: In der echten App liest sie Foto oder PDF direkt auf dem Gerät aus. Hier bitte von Hand erfassen.")'
sed -i "s#onclick: camera }, \"📷 Kassenzettel fotografieren\"#onclick: $MSG }, \"📷 Kassenzettel fotografieren\"#; s#onclick: camera }, label)#onclick: $MSG }, label)#; s#onclick: () => file.click() }, \"📎 Foto oder PDF hochladen\"#onclick: $MSG }, \"📎 Foto oder PDF hochladen\"#" "$ZIEL/budget.js"
sed -i "s#onclick: () => file.click() }, \"📄 PDF hochladen\"#onclick: $MSG }, \"📄 PDF hochladen\"#; s#onclick: camera }, \"📷 Ausdruck fotografieren\"#onclick: $MSG }, \"📷 Ausdruck fotografieren\"#" "$ZIEL/verdienst.js"
[ "$(grep -c demoToast "$ZIEL/budget.js")" = 2 ] && [ "$(grep -c demoToast "$ZIEL/verdienst.js")" = 2 ] || { echo "Kamera-Knöpfe nicht ersetzt"; exit 1; }
# Kontoauszug: statt PDF-Auswahl ein erfundener Beispiel-Auszug aus demo-api.js
python3 - "$ZIEL/budget.js" <<'PY' || { echo "Kontoauszug-Demo nicht eingebaut"; exit 1; }
import sys, re
p = sys.argv[1]; t = open(p, encoding="utf-8").read()
assert t.count("statementBox(summary.categories,") == 1
s = t.index("statementBox(summary.categories,")
e = t.index("\n    }", s)
if t.startswith("\n    }, { profiles })", e):   # Optionen gibt es schon: demo dazu
    t = t[:e] + "\n    }, { profiles, demo: () => window.demoStatement() })" + t[e + len("\n    }, { profiles })"):]
else:
    e += len("\n    }")
    t = t[:e] + ", { demo: () => window.demoStatement() }" + t[e:]
open(p, "w", encoding="utf-8").write(t)
PY
grep -q "demo: () => window.demoStatement()" "$ZIEL/budget.js" || { echo "Kontoauszug-Demo fehlt"; exit 1; }

# Fingerabdruck/Face ID gibt es in der Demo nicht (PIN 1234)
sed -i "s#^export async function passkeySupported() {\$#export async function passkeySupported() {\\n  return false;#" "$ZIEL/passkey.js"
grep -q "^  return false;" "$ZIEL/passkey.js" || { echo "Passkey nicht abgeschaltet"; exit 1; }
# Versicherungen und Steuerprogramm nur allgemein zeigen (Werbung nennt keine Anbieter)
for f in gesundheit.js gesundheit-regeln.js planung.js steuer.js taxfix.js budget.js demo-daten.js; do
  [ -f "$ZIEL/$f" ] || continue
  sed -i 's#ARAG MedBest 0#Beispieltarif mit Rückerstattung#g; s#ARAG-Vertragsinformation#Vertragsinformation#g; s#aus der ARAG-App#aus der App der Versicherung#g; s#laut ARAG#laut Tarif#g; s#ARAG#Versicherung#g; s#arag\.de#Seite des Versicherers#g; s#MedBest 0#Beispieltarif#g; s#MedBest#Beispieltarif#g' "$ZIEL/$f"
  sed -i 's#Zahnzusatz die Bayerische#Zahnzusatzversicherung#g; s#die Bayerische V\.I\.P\. dental #Zahnzusatz #g; s#die Bayerische ##g; s#der Bayerischen#der Zusatzversicherung#g; s#uniVersa uni-GZ#Zusatztarif Sehhilfe#g; s#uniVersa uni-SZ oder uni-SZ-E#Zusatztarif Klinik#g; s#uniVersa ##g; s#uniVersa#Zusatzversicherung#g' "$ZIEL/$f"
  sed -i 's#Was die Barmer#Was die Krankenkasse#g; s#erstattet die Barmer#erstattet die Krankenkasse#g; s#"Barmer"#"gesetzliche Krankenkasse"#g; s#Barmer#Krankenkasse#g' "$ZIEL/$f"
  sed -i 's#Für Taxfix#Fürs Steuerprogramm#g; s#In der Reihenfolge von Taxfix#In der Reihenfolge eines üblichen Steuerprogramms#g; s#rechnet Taxfix selbst#rechnet das Steuerprogramm selbst#g; s#in Taxfix#im Steuerprogramm#g; s#Taxfix fragt#Das Steuerprogramm fragt#g; s#bei Taxfix#im Steuerprogramm#g; s#von Taxfix#des Steuerprogramms#g; s#rechnet Taxfix#rechnet das Steuerprogramm#g; s#Taxfix#Steuerprogramm#g' "$ZIEL/$f"
done
sed -i 's#aus eurer Thermomix-Historie#aus eurer Rezeptsammlung#g' "$ZIEL/meals.js"
! grep -q "Thermomix" "$ZIEL/meals.js" || { echo "Thermomix noch in der Demo"; exit 1; }
# Die Webseite schreibt immer „Smartphone“, nie „Handy“
for f in "$ZIEL"/*.js; do case "$f" in */demo-daten.js|*/demo-api.js|*/demo-laufweg.js) continue;; esac; sed -i 's#Handys#Smartphones#g; s#Handy#Smartphone#g' "$f"; done
! grep -l "Handy" "$ZIEL"/*.js | grep -v "demo-daten\|demo-laufweg" || { echo "Handy noch in der Demo"; exit 1; }
! grep -l "ARAG\|Barmer\|uniVersa\|Bayerische\|Taxfix\|MedBest" "$ZIEL"/*.js || { echo "Anbieternamen noch in der Demo"; exit 1; }
# Vertragsinformation einlesen: nur in der echten App
sed -i 's#onclick: () => file.click() }, "📄 Vertragsinformation einlesen")#onclick: () => window.demoToast("Demo: In der echten App liest sie die jährliche Vertragsinformation eurer Versicherung auf dem Gerät aus.") }, "📄 Vertragsinformation einlesen")#' "$ZIEL/gesundheit.js"
grep -q "jährliche Vertragsinformation eurer" "$ZIEL/gesundheit.js" || { echo "Vertragsinformation-Knopf nicht ersetzt"; exit 1; }
# Copilot: Beispielfragen als Vorschläge, Foto und Datei als feste Beispiele (keine eigenen Dateien in der Demo)
if [ -f "$ZIEL/copilot.js" ]; then
python3 - "$ZIEL/copilot.js" <<'PY' || { echo "Copilot-Demo nicht eingebaut"; exit 1; }
import sys, re
p = sys.argv[1]; t = open(p, encoding="utf-8").read()
def sub(old, new):
    global t
    assert t.count(old) == 1, old
    t = t.replace(old, new)
sub("const EXAMPLES = [", "const EXAMPLES = window.DEMO_COPILOT_BEISPIELE ?? [")
s = t.index('const camera = h("button"'); e = t.index('"📷"), "Foto");', s)
t = t[:s] + 'const camera = h("button", { type: "button", class: "copilot-tool", onclick: () => addFiles(async () => attach(await window.demoCopilotFile("foto"))) }, h("span", { "aria-hidden": "true" }, ' + t[e:]
sub('onclick: () => picker.click() }', 'onclick: () => addFiles(async () => attach(await window.demoCopilotFile("pdf"))) }')
open(p, "w", encoding="utf-8").write(t)
PY
grep -q 'demoCopilotFile("foto")' "$ZIEL/copilot.js" && grep -q 'demoCopilotFile("pdf")' "$ZIEL/copilot.js" || { echo "Copilot-Dateiknöpfe nicht ersetzt"; exit 1; }
grep -q 'demo-copilot.js' "$ZIEL/index.html" || { echo "demo-copilot.js nicht eingebunden"; exit 1; }
fi
echo "Demo gebaut: $ZIEL"
