# Alexa: Termine, Essensplan, Einkaufsliste und Küchen-Timer per Sprache

Ein eigener, privater Alexa-Skill „Familienplaner“. Er läuft nur auf den Echo-Geräten, die mit
demselben Amazon-Konto verbunden sind, mit dem du den Skill anlegst, und wird nicht veröffentlicht.
Die App auf Strato beantwortet die Anfragen unter `https://DEINE-DOMAIN/api/alexa`.

## Was man sagen kann

| Gesagt | Ergebnis |
|---|---|
| „Alexa, sag Familienplaner: morgen gibt es Spaghetti“ | Essensplan, morgen Abend |
| „Alexa, sag Familienplaner: am Samstag zum Mittag Kaiserschmarrn“ | Essensplan, Samstag Mittag |
| „Alexa, sag Familienplaner: trag Pfannkuchen für Sonntag ein“ | Essensplan, Sonntag Abend |
| „Alexa, frag Familienplaner, was es heute zu essen gibt“ | liest den Plan für heute vor |
| „Alexa, frag Familienplaner: was essen wir morgen zum Mittag?“ | liest Mittag morgen vor |
| „Alexa, sag Familienplaner: Milch auf die Einkaufsliste“ | Einkaufsliste |
| „Alexa, frag Familienplaner, was morgen ansteht“ | liest die Termine von morgen vor |
| „Alexa, frag Familienplaner: welche Termine haben wir am Wochenende?“ | Samstag und Sonntag |
| „Alexa, frag Familienplaner, was ansteht“ | die nächsten sieben Tage (höchstens 8 Termine) |
| „Alexa, sag Familienplaner: neuer Termin Zahnarzt am Dienstag um 10 Uhr“ | Termin im Familienkalender |
| „Alexa, sag Familienplaner: neuer Termin“ | Alexa fragt „Was für ein Termin?“ und „An welchem Tag?“ |
| „Alexa, sag Familienplaner: Timer 3 Minuten“ | Timer läuft groß auf dem Küchendisplay ab |
| „Alexa, sag Familienplaner: Timer 9 Minuten für die Nudeln“ | Timer mit Namen, bis zu 6 gleichzeitig |
| „Alexa, frag Familienplaner, wie lange der Timer noch läuft“ | sagt die Restzeit |
| „Alexa, sag Familienplaner: Timer stoppen“ / „alle Timer stoppen“ | beendet Timer (oder ✕ am Display) |

Küchen-Timer: Er erscheint nach höchstens 5 Sekunden am Display, die Restzeit stimmt trotzdem. Am Ende steht „fertig!“
groß im Bild, bis jemand auf OK tippt (höchstens 10 Minuten), dazu piept das Display bis zu 2 Minuten. Dafür braucht es einen
Lautsprecher am Display und auf dem Pi die Richtlinie `AutoplayAllowed` ([kuechendisplay.md](kuechendisplay.md), Punkt 8).
Der Echo selbst klingelt nicht, das macht nur der normale Alexa-Timer („Alexa, Timer 3 Minuten“), den die App nicht sehen kann.

Termine: Alexa liest nur den Familienkalender vor, nie private Termine (der Echo steht für alle hörbar
in der Küche). Neue Termine gelten für die ganze Familie, dauern eine Stunde (ohne Uhrzeit: ganztägig),
und beide Eltern bekommen eine Mitteilung aufs Handy. „Vormittags/nachmittags/abends“ ohne Uhrzeit wird
9, 15 bzw. 18 Uhr. Ändern oder löschen geht in der App. Solange der Google-Kalender noch nicht mit
Schreibrecht verbunden ist, landen neue Termine im App-Kalender (wie Termine, die ihr in der App anlegt).

Essen: Ohne Tag gilt heute, ohne „Mittag“/„Abend“ das Abendessen. In der App steht als Eintrager „Alexa“.
Gerichte, die nicht in der Liste des Skills stehen, kommen trotzdem an (so wie Alexa sie verstanden hat).

## Einrichten (einmalig, ca. 15 Minuten)

1. Unter <https://developer.amazon.com/alexa/console/ask> mit **demselben Amazon-Konto** anmelden,
   mit dem eure Echos verbunden sind (ggf. kostenloses Entwicklerkonto anlegen).
2. **Create Skill**: Name `Familienplaner`, Sprache **German (DE)**, Typ **Other → Custom**,
   Hosting **Provision your own**, Vorlage **Start from Scratch**.
3. Links **Interaction Model → JSON Editor**: den Inhalt von `deploy/alexa/skill-de-DE.json`
   einfügen, **Save** und **Build skill**. (Wer den Skill schon angelegt hat: nach einem Update
   die Datei einfach erneut einfügen und neu bauen.)
4. Links **Endpoint**: **HTTPS** wählen, Default Region `https://DEINE-DOMAIN/api/alexa`,
   darunter „My development endpoint has a certificate from a trusted certificate authority“
   (das SSL-Zertifikat von Strato). **Save**.
5. Oben bei **Your Skill ID** die ID kopieren (`amzn1.ask.skill.…`) und in `config.php` eintragen:
   `'alexa_skill_id' => 'amzn1.ask.skill.…',` und die Datei per SFTP hochladen.
6. Reiter **Test**: „Skill testing is enabled in“ auf **Development** stellen. Dort kann man
   „sag familienplaner morgen gibt es spaghetti“ tippen und sieht die Antwort.
   Ab jetzt geht es auch auf euren Echos.

Soll Anika eigene Echos mit einem anderen Amazon-Konto nutzen: unter **Distribution → Availability →
Beta Test** ihre E-Mail-Adresse einladen.

## Sicherheit

- Die App nimmt nur Anfragen an, die nachweislich von Amazon kommen (Zertifikat und Signatur
  werden geprüft, Anfragen älter als 150 Sekunden abgelehnt) und deren Skill-ID zu `alexa_skill_id`
  passt. Fremde Skills oder nachgebaute Anfragen bekommen „400“.
- Ohne `alexa_skill_id` ist die Schnittstelle aus.
- Der Skill kann eintragen sowie Essensplan und Familienkalender vorlesen. Private Termine, Ausgaben, Budgetplanung,
  Belege und Wünsche sind über Alexa nicht erreichbar, und außer Küchen-Timern wird nichts gelöscht oder geändert.
- Amazons Zertifikat wird beim ersten Aufruf geladen und in `data/alexa-zertifikate/` gespeichert
  (dafür braucht der Server ausgehende HTTPS-Verbindungen; das prüfen wir beim ersten Test im Reiter **Test**).
