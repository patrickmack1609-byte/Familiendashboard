# Klick-Demo (website/demo.html und website/demo/app/)

Die echte App-Oberfläche läuft im Browser, ohne Server. Quelle ist ein lokaler Stand aus Branch claude/project-thread-3nyifu (Budgetplanung) mit hineingemergt claude/project-thread-0cu34e (PR 2: Küche, Erinnerungen) und claude/project-thread-u2heiw (Kontoauszug). Nach dem Mergen prüfen, dass styles.css ausgeglichene Klammern hat.
`demo-api.js` fängt alle Aufrufe an `/api/…` ab und antwortet aus `demo-daten.js` (erfundene Familie
Kathrin, Herbert, Lena, Adrian). Änderungen bleiben nur im Browserfenster, Neuladen setzt alles zurück.
„Heute“ ist in der Demo immer der Aufnahmetag (Uhrzeit läuft echt). Eltern-PIN in der Demo: 1234.

Neu bauen:

1. Lokale App mit Demo-Datenbank starten: `php -S 127.0.0.1:8080 -t public backend/dev-router.php`
2. `python3 aufnehmen.py http://127.0.0.1:8080 ../../../website/demo/app` (prüft, dass keine echten Namen drin sind)
3. `sh bauen.sh /pfad/zur/app` (kopiert die Oberfläche, ohne Service Worker, Texterkennung und PDF-Leser)

Nicht in der Demo: Mitteilungen, Kamera/Foto- und PDF-Auslesen, Google-Kalender, Alexa, Fingerabdruck.
Änderungen an der Budgetplanung zeigen nur einen Hinweis (die Zahlen sind aufgenommen, nicht gerechnet).
