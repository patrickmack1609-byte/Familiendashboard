# KiTa-Speiseplan

Zeigt je Woche, was jedes Kind mittags in der KiTa isst (Menü ▸ „KiTa-Speiseplan“, auch an der Küche), mit ‹ › zum Blättern.
Im Essensplan steht es klein bei jedem Tag, damit das Abendessen dazu passt.

## Einrichten

Eltern-App ▸ ⚙️ Einstellungen ▸ **KiTa-Speiseplan**: je Kind den Link eintragen und speichern. Es geht
- der direkte Link auf eine PDF, die der Caterer immer unter derselben Adresse austauscht, oder
- die Webseite, auf der die PDF verlinkt oder eingebettet ist (die App sucht sich dort den aktuellen Speiseplan).

## So funktioniert es

- Der Server schaut alle 4 Stunden nach (sobald ein Gerät die App oder den Kalender öffnet), „↻ Neu prüfen“ sofort.
- Eine neue PDF liest das erste Eltern- oder Küchengerät, das den Speiseplan oder den Essensplan öffnet
  (`public/kita-plan.js`, PDF.js im Browser), und schickt die Tage an den Server. Danach haben sie alle Geräte.
- Gelesene Wochen bleiben gespeichert. Weiter voraus als der Caterer veröffentlicht, lässt sich nichts anzeigen;
  frühere Wochen gibt es erst ab der Einrichtung.
- Ist die Webseite nicht erreichbar oder eine PDF nicht lesbar, bleibt der letzte Plan stehen und darunter steht ein Hinweis.
  Der Link „Original-Speiseplan (PDF)“ zeigt immer das Original, auch mit den Allergenen (in der App weggelassen).

Gelesen werden zwei Formen: ein Blatt je Woche („Montag, 21. Dezember 2026“ und darunter die Gerichte, auch „Betriebsferien
vom … bis …“) und eine Tabelle mit Montag bis Freitag als Spalten und je Kalenderwoche einer Zeile. Ändert ein Caterer den
Aufbau, `kita-plan.js` anpassen und `KITA_PARSER` erhöhen; vorhandene PDFs werden dann neu gelesen.

Die PDFs liegen in `data/speiseplan/` (die letzten 6 je Kind).

Tests: `php backend/tests/run.php` (KitaTest) und `node --test tests/js/kita-plan.test.mjs`.
