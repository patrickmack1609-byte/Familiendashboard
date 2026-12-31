# Copilot (KI-Assistent für Eltern)

Eltern stellen in der App Fragen zu ihren Daten („Wie hoch wird der Schuldenstand aller Kredite zum 01.01.2028 sein?“) oder
geben Aufträge („Trage eine neue Fixkostenposition ab 01.02.2027 mit 22,39 € im Monat ein“). Zu finden über ✨ neben dem Menü
und im Menü unter „Copilot“. Ohne Schlüssel in `config.php` ist er ausgeblendet. Kinder und das Küchen-Display haben keinen Zugang.

## Einrichten

1. Auf <https://platform.claude.com> ein Konto anlegen. Das ist getrennt von einem Claude-Abo (Pro/Max), ein Abo deckt die Nutzung nicht ab.
2. Dort Guthaben aufladen und am besten zusätzlich ein Ausgabenlimit setzen.
3. Unter „API Keys“ einen Schlüssel erzeugen.
4. Auf dem Server in `config.php` eintragen (nie ins Git, in einen Chat oder eine Mail):

   ```php
   'ki' => [
       'api_schluessel' => 'sk-ant-…',
       'modell' => 'claude-opus-5-6',   // günstiger, etwas schwächer: claude-sonnet-5-6
   ],
   ```

5. App neu öffnen. Der Schlüssel gilt für beide Eltern auf allen Geräten.

## Was er kann

- **Nachsehen**: Schulden zu einem Stichtag, Budgetplanung je Monat, Fixkosten, Gehälter, Ausgaben, Termine, Listen, Essensplan,
  Gesundheit (Arztrechnungen, Erstattungen), Steuererklärung, Kassenbons. Die Zahlen rechnet die App, nicht die KI; für den Rest gibt es einen Taschenrechner.
- **Vorbereiten**: Fixkosten anlegen und ändern, Kredite, Kreditkarten und Dispos anlegen und ändern (Rate, Zins, Sondertilgung, Stand laut Bank, Rückzahlung),
  Gehalt je Monat, Erstattung einer Arztrechnung, Sondereinnahme, Ausgabe, Termin anlegen und ändern, Listeneinträge, Essensplan.
  Die App prüft die Angaben und zeigt eine Karte; gespeichert wird erst mit „Speichern“. Eine neue Frage lässt offene Karten verfallen.
- **Unterlagen lesen**: 📷 fotografieren oder 📎 Foto/PDF anhängen, auch ohne Text dazu. Aus Kassenzettel oder Rechnung wird ein Vorschlag für eine Ausgabe,
  aus dem Verdienstnachweis ein Gehalt, aus dem Schreiben der Versicherung eine Erstattung, aus einer Einladung ein Termin. Beim Speichern legt die App das Foto oder die PDF
  als Beleg bzw. Verdienstnachweis ab. Höchstens 6 Dateien je Frage, PDF bis 10 MB und 30 Seiten, 12 MB im ganzen Gespräch.
- **Diktieren** 🎤: Der Text erscheint im Feld und wird von Hand abgeschickt. Kann der Browser das nicht, fehlt der Knopf; das Mikrofon der Tastatur geht immer.
- **Nicht**: löschen, Einstellungen ändern. Eine neue Monatsrate gilt in der App immer für den ganzen Tilgungsplan;
  die Karte zeigt deshalb, wie sich Restschuld und Ende ändern.

## Kosten

Abgerechnet wird nach Verbrauch über das Konto aus Schritt 1, in US-Dollar. Die App schätzt den Verbrauch aus den gemeldeten Token und
den Preisen in `Copilot::PRICES` (Stand Dezember 2026, bei Preisänderungen anpassen). Ist das Monatslimit erreicht (Vorgabe 10 US-$, änderbar unter
„Kosten und Datenschutz“), stellt sie keine Anfragen mehr. Die letzte Anfrage davor kann das Limit leicht überschreiten.

## Datenschutz

- An Anthropic (USA) gehen die Frage, die Namen und Rollen der Familie und nur die Daten, die für die Antwort abgerufen werden, auch Gesundheits- und Finanzdaten.
  Dazu die Fotos und PDFs, die ihr selbst anhängt. Schon abgelegte Belege und Nachweise, Passwörter und PINs gehen nicht mit.
- Beim Diktieren wandelt der Browser Sprache in Text um; Chrome schickt den Ton dafür an Google. Der Copilot selbst bekommt nur den Text.
- Claude Opus 5.6 setzt voraus, dass Anfragen dort 30 Tage gespeichert werden.
- In der App sieht jeder Elternteil nur sein eigenes Gespräch. Es wird einen Tag nach der letzten Frage gelöscht, samt Anhängen (`data/copilot/`). Abgelegte Belege bleiben.
- Texte aus Terminen und Notizen können von Fremden stammen. Die KI soll ihnen nicht folgen; die Bestätigung vor jedem Speichern ist die eigentliche Absicherung.

## Technik

`backend/src/Copilot.php` (Gespräch, Limit, Anfrage), `backend/src/CopilotTools.php` (Werkzeuge), `backend/src/CopilotFiles.php` (Anhänge), `public/copilot.js` (Oberfläche).
Jeder Aufruf von `POST /api/copilot/step` stellt höchstens eine KI-Anfrage, damit kein Aufruf auf dem Shared Webspace zu lange dauert.
Die Anfrage läuft direkt über cURL statt über das offizielle PHP-SDK, weil das Projekt ohne Composer auskommt.
Lehnt das Modell eine Frage aus Sicherheitsgründen ab, versucht es der Anbieter mit einem Ersatzmodell (`fallbacks`).
Gespräche werden nur verlängert, nie nachträglich verändert (sonst weist die Schnittstelle sie ab).
