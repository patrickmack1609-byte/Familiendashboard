# Klick-Demo (website/demo.html und website/demo/app/)

Die echte App-Oberfläche läuft im Browser, ohne Server. Quelle ist der Stand von main (lokale App mit Demo-Datenbank).
`demo-api.js` fängt alle Aufrufe an `/api/…` ab und antwortet aus `demo-daten.js` (erfundene Familie
Kathrin, Herbert, Lena, Adrian). Änderungen bleiben nur im Browserfenster, Neuladen setzt alles zurück.
„Heute“ ist in der Demo immer der Aufnahmetag (Uhrzeit läuft echt). Eltern-PIN in der Demo: 1234.

Neu bauen:

1. Lokale App (Stand main) mit Demo-Datenbank starten: `php -S 127.0.0.1:8080 -t public backend/dev-router.php`
1b. `python3 ergaenzen.py /pfad/zur/app/data/familiendashboard.db` (erfundene KiTa-Speisepläne, Essensplan ab dieser Woche, Ausgaben mit Person, Arztrechnungen mit Erstattungen, Versicherung und Arbeitstage für Steuer und Gesundheit, längere Einkaufsliste)
2. `python3 aufnehmen.py http://127.0.0.1:8080 ../../../website/demo/app` (prüft, dass keine echten Namen drin sind)
3. `sh bauen.sh /pfad/zur/app` (nimmt mit `copilot-drehbuch.php` auch die Copilot-Gespräche auf, siehe unten; (kopiert die Oberfläche, ohne Service Worker, Texterkennung und PDF-Leser; ersetzt Namen von Versicherungen und Steuerprogramm durch allgemeine Begriffe, weil die Seite keine Anbieter nennt; schreibt die Supermarkt-Abteilungen aus Aisles.php nach demo-laufweg.js)

Copilot: Es antwortet keine echte KI. `copilot-drehbuch.php` stellt in der App mit Demo-Datenbank Beispielfragen; statt der KI ruft ein Drehbuch dieselben Werkzeuge auf, die App rechnet und baut die Karten, die Antwortsätze stehen im Drehbuch (mit den Zahlen aus den Werkzeugen). Ergebnis: `demo-copilot.js`. Dafür muss in `config.php` der App ein Platzhalter unter `'ki' => ['api_schluessel' => '…']` stehen. In der Demo wählt man beim Sprechen und Diktieren einen Satz (keine Spracherkennung), 📷 und 📎 hängen einen Beispiel-Kassenzettel bzw. -Verdienstnachweis an (`copilot-beispiele/`). Frei getippte Fragen bekommen das nächstliegende Beispiel mit Hinweis.

Nicht in der Demo: Mitteilungen, Kamera/Foto- und PDF-Auslesen, echtes Abrufen von KiTa-Speiseplänen, Termin-Dateien (.ics), Widget-Kopplung, Termin-Postfach, Google-Kalender, Alexa, Fingerabdruck.
Änderungen an der Budgetplanung zeigen nur einen Hinweis (die Zahlen sind aufgenommen, nicht gerechnet).

Der Küchen-Timer läuft in der Demo als erfundener „Kuchen“-Timer (in echt per Alexa gestellt). Wünsche lassen sich am Küchendisplay ohne PIN beantworten, wie in der App voreingestellt.
