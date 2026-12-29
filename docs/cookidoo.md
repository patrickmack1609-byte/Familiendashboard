# Wochenplan aus Cookidoo im Essensplan

Was in Cookidoo unter „Meine Woche“ eingeplant ist, steht von selbst im Essensplan der App (diese und die nächsten drei
Wochen), mit Foto und der Markierung „Cookidoo“. Die App liest nur, in Cookidoo ändert sie nie etwas.

## Regeln

- Cookidoo kennt nur Tage. Neue Gerichte stehen deshalb beim **Abendessen**; in der App lässt sich das auf Mittag ändern.
- **Was in der App geändert, ergänzt oder gelöscht wird, bleibt so.** Der nächste Abgleich fasst es nicht an.
- In Cookidoo gelöscht: verschwindet auch in der App, außer es wurde dort geändert.
- In Cookidoo auf einen anderen Tag gelegt: wandert mit, samt Notiz und Mahlzeit.
- Steht das Gericht an dem Tag schon im Essensplan (gleicher Name), kommt es nicht doppelt.
- Wird in Cookidoo für einen Tag ein **neues** Rezept geplant, kommt es dazu, auch wenn an dem Tag schon etwas Eigenes steht.

Abgeglichen wird höchstens alle drei Stunden, sobald ein Gerät den Kalender lädt (das Küchen-Display macht das ständig).
Sofort geht es im Essensplan ganz unten mit „↻ Aus Cookidoo holen“.

## Einrichten

Per SSH auf dem Webspace im Ordner der App:

```sh
php8.4 backend/bin/cookidoo-anmelden.php
```

E-Mail und Passwort von Cookidoo eingeben (nur dort, nie in den Chat oder ins Git). Das Passwort wird **nicht gespeichert**:
Die App tauscht es bei Vorwerk gegen Schlüssel, die in `data/cookidoo.json` liegen und sich selbst erneuern.
Läuft die Anmeldung doch einmal ab, bekommen die Eltern eine Mitteilung; dann denselben Befehl noch einmal ausführen.

- `… cookidoo-anmelden.php --abgleich`: gleich abgleichen und Fehler anzeigen
- `… cookidoo-anmelden.php --abmelden`: Verbindung trennen, der Essensplan bleibt

## Gut zu wissen

Vorwerk bietet keine offizielle Schnittstelle. Der Weg folgt dem Projekt
[cookidoo-api](https://github.com/miaucl/cookidoo-api) und kann ausfallen, wenn Vorwerk etwas umbaut. Die Nutzungsbedingungen
(Stand 6. Mai 2026) verbieten automatische Zugriffe nicht ausdrücklich, erlauben sie aber auch nicht. Die App nennt sich gegenüber
Cookidoo „Familiendashboard“ und umgeht keine Sperren: Bei Ablehnung (Fehler 403 oder 429) wartet sie zwölf Stunden,
der Fehler steht unter dem Essensplan und der letzte Plan bleibt stehen.

Tests: `php backend/tests/run.php` (CookidooTest, mit einem künstlichen Cookidoo).
