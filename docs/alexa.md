# Alexa: Essensplan und Einkaufsliste per Sprache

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

Ohne Tag gilt heute, ohne „Mittag“/„Abend“ das Abendessen. In der App steht als Eintrager „Alexa“.
Gerichte, die nicht in der Liste des Skills stehen, kommen trotzdem an (so wie Alexa sie verstanden hat).

## Einrichten (einmalig, ca. 15 Minuten)

1. Unter <https://developer.amazon.com/alexa/console/ask> mit **demselben Amazon-Konto** anmelden,
   mit dem eure Echos verbunden sind (ggf. kostenloses Entwicklerkonto anlegen).
2. **Create Skill**: Name `Familienplaner`, Sprache **German (DE)**, Typ **Other → Custom**,
   Hosting **Provision your own**, Vorlage **Start from Scratch**.
3. Links **Interaction Model → JSON Editor**: den Inhalt von `deploy/alexa/skill-de-DE.json`
   einfügen, **Save** und **Build skill**.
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
- Der Skill kann nur eintragen und den Essensplan vorlesen; Budget, Termine und Belege sind über Alexa
  nicht erreichbar.
- Amazons Zertifikat wird beim ersten Aufruf geladen und in `data/alexa-zertifikate/` gespeichert
  (dafür braucht der Server ausgehende HTTPS-Verbindungen; das prüfen wir beim ersten Test im Reiter **Test**).
