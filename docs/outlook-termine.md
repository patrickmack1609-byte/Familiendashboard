# Arbeitstermine aus Outlook in den Familienkalender

> **Ein Postfach für alles:** Mit `app_postfach` in `config.php` (z. B. `app@deine-domain.de`) teilen sich
> Arbeitstermine und Verdienstnachweise ein Postfach. Der Termin-Abruf nimmt nur Mails mit Termin
> (iCalendar), der Lohn-Abruf alle übrigen. Dann `termin_postfach` und `payslip_mail` leer lassen.

Besonders lange Arbeitstage, Dienstreisen oder Abendtermine sollen ohne Abtippen im Familienkalender
stehen. Dafür bekommt die Familie ein eigenes **Termin-Postfach** auf der Strato-Domain
(z. B. `termine@deine-domain.de`). In Outlook wird ein einzelner Termin dorthin weitergeleitet,
die App holt die Mail ab, trägt den Termin ein und löscht die Mail.

Warum so: Es braucht in der Firma **keine Admin-Rechte, kein Add-in und kein Makro** und keine
automatische Weiterleitung (die Firmen-IT oft sperrt). Es ist eine ganz normale Mail, die man selbst
verschickt, und nur für die Termine, die man bewusst auswählt.

## Was übernommen wird – und was nicht

| Wird übernommen | Wird nie gespeichert |
| --- | --- |
| Titel (= Betreff der Mail, ohne „WG:“) | Beschreibung/Agenda, Ort, Teilnehmer, Organisator |
| Beginn und Ende (auch ganztägig, mehrtägig) | Anhänge, Mailtext |
| Person (aus der Absender-Adresse) | Die Mail selbst (wird nach dem Lesen gelöscht) |

Der Termin erscheint im Familienkalender mit 💼 und der Person (Eltern-App und Küchen-Display;
die Kinder sehen ihn nicht, er betrifft sie nicht). Beide Eltern bekommen eine Push-Mitteilung,
der Absender damit auch eine Bestätigung. In der App lässt er sich wie jeder App-Termin ändern oder löschen.

**Tipp für vertrauliche Termine:** Vor dem Senden einfach den Betreff ändern, z. B. „Lange Schicht“
oder „Dienstreise“. Der Betreff wird zum Titel im Familienkalender.

## So geht's in Outlook (klassisch, Windows)

1. Im Kalender den Termin doppelklicken (öffnen).
2. Oben im Menüband **Weiterleiten ▾** → **Als iCalendar weiterleiten**.
   (Bei Besprechungen steht es ebenfalls unter „Weiterleiten ▾“. Bitte nicht das normale „Weiterleiten“
   nehmen: das schickt die Einladung weiter und kann den Organisator benachrichtigen.)
3. An: `termine@deine-domain.de` (Outlook merkt sich die Adresse nach dem ersten Mal), bei Bedarf
   Betreff ändern, **Senden**.

Nach spätestens etwa 5 Minuten steht der Termin im Familienkalender (das Küchen-Display holt die
Mails ab). Sofort geht es in der App unter ⚙️ Einstellungen → „💼 Arbeitstermine aus Outlook“ →
**Jetzt abrufen**.

Weniger Klicks: Einmalig mit Rechtsklick auf „Als iCalendar weiterleiten“ → **Zu Symbolleiste für den
Schnellzugriff hinzufügen**. Dann ist es ein Klick oben links im geöffneten Termin.

### Ändern und absagen

- **Termin verschoben:** einfach nochmal „Als iCalendar weiterleiten“. Die App erkennt ihn wieder und
  ändert den vorhandenen Eintrag (kein doppelter Termin).
- **Termin fällt aus:** nochmal weiterleiten und vor den Betreff `Abgesagt:` (oder `Zurückgezogen:`) schreiben
  (eine Outlook-Absage einer Besprechung funktioniert genauso). Der Eintrag verschwindet.
- **Serientermine:** übernommen wird nur der erste Termin der Serie (Hinweis in der Mitteilung).
  Für einzelne lange Tage einer Serie lieber den einen Termin öffnen („Nur dieses Vorkommen“).

## Mit GroupWise (statt Outlook)

GroupWise schickt Termine an Adressen außerhalb der Firma als normale Kalender-Einladung (iCalendar).
Die App versteht das genauso wie die Mail aus Outlook. Ziel ist dieselbe Adresse wie bei Outlook: das
Termin-Postfach bzw. das gemeinsame App-Postfach (`app_postfach`, z. B. `app@deine-domain.de`). Zwei Wege:

- **Eigener Termin:** Beim Anlegen oder nachträglich die Postfach-Adresse als zusätzlichen
  Empfänger (An/CC) eintragen und senden. Verschieben schickt GroupWise automatisch als Änderung
  hinterher, Zurückziehen/Löschen entfernt den Eintrag wieder. Hinweis: Bei Besprechungen mit
  Kollegen sehen diese die Adresse in der Teilnehmerliste. Dann lieber den zweiten Weg nehmen.
- **Termin von jemand anderem** (oder wenn niemand die Adresse sehen soll): Termin markieren →
  **Weiterleiten** → an die Postfach-Adresse → Senden. Titel ist auch hier der Betreff
  (ohne „Fwd:“), also bei Bedarf vorher ändern.

Nimmt das Postfach die Einladung an, bekommt der Absender keine automatische Zusage zurück; die App
schickt keine Antworten an die Firma.

### Wenn die Firma das Senden nach außen blockt

Manche Firmen blockieren Mails mit Kalender-Anhängen an private Adressen. Merkt man daran, dass
keine Mitteilung kommt und unter Einstellungen nichts Neues steht. Dann bitte kurz Bescheid geben;
Ausweichweg ist der Termin über die App (+ Termin anlegen) oder Alexa.

## Einrichten (einmalig, Patrick)

1. **Postfach anlegen:** Strato-Kundenlogin → E-Mail → Verwaltung → neue Adresse, z. B.
   `termine@deine-domain.de`, mit eigenem, langem Passwort. Tipp: eine nicht zu erratende Adresse
   (z. B. `termine-k7m2@…`) hält Spam fern; die App nimmt ohnehin nur Mails von bekannten Absendern.
2. **config.php** auf dem Server ergänzen (Vorlage in `config.example.php`):

   ```php
   'termin_postfach' => [
       'server' => 'imap.strato.de',
       'port' => 993,
       'benutzer' => 'termine@deine-domain.de',
       'passwort' => '…',
       // Arbeits-Adressen => Name des Elternprofils in der App
       'absender' => [
           'vorname.nachname@firma-patrick.de' => 'Patrick',
           'vorname.nachname@firma-anika.de' => 'Anika',
       ],
       'abruf_minuten' => 3,
   ],
   ```

   Nur Mails von diesen Adressen werden übernommen; alles andere wird ungelesen gelöscht.
   Wer auch vom privaten Handy weiterleiten möchte, trägt die private Adresse zusätzlich ein.
3. In der App unter ⚙️ Einstellungen prüfen: Die Adresse wird angezeigt, „Jetzt abrufen“ meldet
   „Zuletzt abgerufen …“ ohne Fehler.
4. Testtermin aus Outlook weiterleiten.

## Technik in Kürze

- `backend/src/MailImport.php`: IMAP-Abruf (ohne PHP-Erweiterung `imap`), Zerlegen der Mail,
  iCalendar lesen (auch Outlooks Windows-Zeitzonen wie „W. Europe Standard Time“).
- Strato Hosting Basic hat keine Cronjobs. Deshalb holt die App nach Kalender-Abrufen ab
  (`public/api/index.php`, nach der Antwort), höchstens alle `abruf_minuten`. Das Küchen-Display lädt den
  Kalender alle 5 Minuten neu und sorgt so für regelmäßigen Abruf.
- Termine liegen in `app_events` (`created_by = 'Outlook'`, `source_key` = SHA-256 aus Termin-UID und Person
  zum Wiedererkennen). Sobald der Google-Kalender „Familie“ angebunden ist, wandern sie mit.
- Absender-Adressen lassen sich fälschen. Schaden wäre höchstens ein falscher Termin im Familienkalender
  (mit Mitteilung an beide Eltern); daher keine weitere Prüfung.
