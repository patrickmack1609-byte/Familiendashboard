# Verdienstnachweise (Gehaltsabrechnungen)

> **Ein Postfach für alles:** Statt eines eigenen Lohn-Postfachs kann das gemeinsame App-Postfach
> (`app_postfach` in `config.php`) genutzt werden, siehe docs/outlook-termine.md.

In der Budgetplanung, Reiter **Einnahmen**, Kasten **Verdienstnachweise**. Nur für Eltern: in der Eltern-App
oder am Küchen-Display nach der Eltern-PIN. Drei Wege, alle enden gleich: **Brutto und Netto werden als Gehalt des Monats eingetragen,
der Nachweis liegt als PDF auf dem Server.**

| Weg | Für wen | Was passiert |
|---|---|---|
| **📄 PDF hochladen** | Abrechnung als Datei (Firmenportal, Mail) | Text wird im Browser gelesen (PDF.js), Vorschlag prüfen, *Speichern und eintragen*. Die PDF bleibt unverändert. |
| **📷 Ausdruck fotografieren** | Abrechnung auf Papier | Kamera in der App; das Blatt wird gefunden, du prüfst die Ecken (verschiebbar), die App zieht es gerade, gleicht Schatten aus und dreht es aufrecht. Bei Bedarf *＋ weitere Seite* (bis 6). Texterkennung auf dem Handy (Tesseract), Vorschlag prüfen. Auf dem Server werden die Fotos zu **einer PDF** (je Foto eine Seite in A4-Breite, Foto unverändert eingebettet). |
| **✉️ per Mail** | Abrechnung als PDF im Firmen-Postfach | PDF an das Lohn-Postfach eurer Domain weiterleiten. Die App holt sie ab, liest sie und trägt sie **automatisch** ein, wenn Brutto, Netto und Monat sicher erkannt sind. Sonst steht der Nachweis unter **Bitte prüfen**. |

Erkannt werden die üblichen Zeilen (DATEV, Lexware, SAP, Sage …):

- **Brutto**: *Gesamt-Brutto*, *Gesamtbrutto*, *Brutto gesamt*, *Bruttobezüge* … (erste Zahl der Zeile = Monatswert, nicht der Jahreswert)
- **Netto**: immer der **Auszahlungsbetrag** bzw. die *Überweisung* (das, was aufs Konto kommt). Ein abweichendes
  *gesetzliches Netto* / *Netto-Verdienst* (z. B. wegen VWL, Dienstwagen, Erstattungen) zeigt die App nur zur Info.
- **Rückrechnungen** für frühere Monate (Differenzdarstellung) und Jahreswerte werden nicht genommen.
- **Monat**: *Abrechnungsmonat November 2026*, *Abrechnungszeitraum 01.11.2026 – 30.11.2026*, *11/2026* …
- **Person**: bei Mails über die Absender-Adresse, sonst über den Vornamen im Text (nur wenn genau einer passt), sonst auswählen.
- **Lohnsteuer** (optional, für die Hochrechnung im Reiter Steuererklärung): *Steuerbrutto* und *Lohnsteuer* des Monats,
  laufende und sonstige zusammen, dazu die Jahreswerte, wenn der Nachweis eine Jahresspalte hat. Für früher gespeicherte
  Nachweise gibt es in der Simulation den Knopf *Lohnsteuer aus … Nachweisen lesen*.

## Lohnsteuerbescheinigung

Gleiche drei Wege (PDF, Foto, Mail) im Reiter **Steuererklärung**, Kasten **Lohnsteuerbescheinigung**. Gelesen werden Jahr,
Zeile 3 (Bruttoarbeitslohn) und Zeile 4 (einbehaltene Lohnsteuer); das Gehalt ändert sich dadurch nicht. Die App erkennt am
Text, ob es ein Nachweis oder eine Bescheinigung ist, im Formular lässt sich die *Art* umstellen. Mehrere Bescheinigungen
einer Person im selben Jahr werden addiert (Arbeitgeberwechsel), eine korrigierte ersetzt die alte erst, wenn die alte
gelöscht ist. Per Mail hilft der Betreff „Lohnsteuerbescheinigung 2026“.

Nichts davon geht an einen fremden Dienst: Lesen und Texterkennung laufen auf dem Handy, die Dateien liegen nur auf
eurem Strato-Server und im Backup auf dem Pi.

## Ablage

```
data/verdienstnachweise/
├── Name/2026/2026-11_Verdienstnachweis_Name.pdf
├── Name/2026/2026-11_Verdienstnachweis_Name_2.pdf    zweiter Nachweis im selben Monat (z. B. Korrektur)
├── Name/2026/2026_Lohnsteuerbescheinigung_Name.pdf
└── Eingang/2026-12-03_Verdienstnachweis.pdf           per Mail, Monat oder Person noch unbekannt
```

Gespeicherte Nachweise lassen sich jederzeit antippen und ändern (Person, Monat, Brutto, Netto) oder löschen.
Wird Person oder Monat geändert, wird die Datei umbenannt bzw. verschoben. Verdienstnachweise werden nicht
automatisch gelöscht (Rente, Elterngeld, Kredite). Löschen eines Nachweises lässt das eingetragene Gehalt stehen.
Der Pi sichert sie jede Nacht mit, in `Verdienstnachweise/` (siehe [backup-pi.md](backup-pi.md)).

## Per Mail: was du auf Strato einrichten musst

Strato Hosting Basic hat keinen dauerhaft laufenden Dienst und keine Cronjobs. Deshalb holt die App das Postfach ab,
**wenn ein Elternteil die Budgetplanung öffnet** (höchstens alle 5 Minuten; *✉️ Postfach jetzt abrufen* geht
jederzeit) und **jede Nacht über den Raspberry Pi** vor dem Backup. Eine Mail, die du morgens schickst, ist also
spätestens beim nächsten Öffnen der Budgetplanung eingetragen.

1. **Postfach anlegen**: Strato-Kundenlogin → *E-Mail* → *E-Mail-Adresse anlegen*, z. B. `lohn@deine-domain.de`,
   mit eigenem, langem Passwort. Nur dafür benutzen.
2. **Zugang in `config.php`** auf dem Server eintragen (Vorlage in `config.example.php`):
   ```php
   'payslip_mail' => [
       'host' => 'imap.strato.de',
       'port' => 993,
       'user' => 'lohn@deine-domain.de',
       'password' => '…',
       'senders' => [
           'vorname.nachname@firma.de' => 'Vorname',   // deine Firmen-Adresse => dein Name in der App
       ],
   ],
   ```
   Unter `senders` stehen **nur** die Adressen, deren Mails übernommen werden, mit dem Namen des Elternteils genau wie
   in der App. Mails von anderen Absendern werden gelöscht und in der App als „nicht übernommen“ angezeigt.
3. **Test**: von der Firmen-Adresse eine Mail mit der Abrechnung als PDF-Anhang an `lohn@…` schicken, in der App
   Budgetplanung → Einnahmen → *✉️ Postfach jetzt abrufen*.
4. **Nachts über den Pi** (optional, empfohlen): nichts weiter zu tun, wenn das Backup auf dem Pi schon läuft
   (`deploy/pi-backup.py` ruft `/api/admin/payslip-mail` mit dem Backup-Schlüssel auf). Das Skript auf dem Pi
   dafür einmal aktualisieren.

Hinweise:

- Abgeholte Mails werden aus dem Postfach gelöscht, die PDF bleibt auf dem Server.
- Ein Absender lässt sich fälschen. Deshalb trägt die App per Mail nur in eure Budgetplanung ein (nichts wird
  verschickt oder freigegeben), und jeder Nachweis lässt sich prüfen, ändern oder löschen.
- Manche Firmen verbieten das Weiterleiten von Gehaltsabrechnungen an private Adressen. Im Zweifel die PDF aus dem
  Firmenportal am Handy speichern und über *📄 PDF hochladen* einlesen.
- Passwortgeschützte PDFs kann der Browser nicht lesen: dann Brutto und Netto von Hand eintragen.
