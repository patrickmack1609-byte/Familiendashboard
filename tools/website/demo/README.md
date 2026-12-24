# Klick-Demo (website/demo.html und website/demo/app/)

Die echte App-Oberfläche läuft im Browser, ohne Server. Quelle ist der Stand von main (lokale App mit Demo-Datenbank).
`demo-api.js` fängt alle Aufrufe an `/api/…` ab und antwortet aus `demo-daten.js` (erfundene Familie
Kathrin, Herbert, Lena, Adrian). Änderungen bleiben nur im Browserfenster, Neuladen setzt alles zurück.
„Heute“ ist in der Demo immer der Aufnahmetag (Uhrzeit läuft echt). Eltern-PIN in der Demo: 1234.

Neu bauen:

1. Lokale App (Stand main) mit Demo-Datenbank starten: `php -S 127.0.0.1:8080 -t public backend/dev-router.php`
1b. `python3 ergaenzen.py /pfad/zur/app/data/familiendashboard.db` (erfundene KiTa-Speisepläne, Essensplan ab dieser Woche, Ausgaben mit Person)
2. `python3 aufnehmen.py http://127.0.0.1:8080 ../../../website/demo/app` (prüft, dass keine echten Namen drin sind)
3. `sh bauen.sh /pfad/zur/app` (kopiert die Oberfläche, ohne Service Worker, Texterkennung und PDF-Leser)

Nicht in der Demo: Mitteilungen, Kamera/Foto- und PDF-Auslesen, echtes Abrufen von KiTa-Speiseplänen, Termin-Dateien (.ics), Widget-Kopplung, Termin-Postfach, Google-Kalender, Alexa, Fingerabdruck.
Änderungen an der Budgetplanung zeigen nur einen Hinweis (die Zahlen sind aufgenommen, nicht gerechnet).
