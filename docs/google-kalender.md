# Google-Kalender „Familie“ anbinden (lesen und schreiben)

Die App liest den Google-Kalender „Familie“ und kann dort Termine **anlegen, ändern und löschen**,
am Handy der Eltern und am Küchen-Display (nach Eltern-PIN). Sie meldet sich dabei als eigenes
**Dienstkonto** bei Google an. Dem Dienstkonto gibst du nur diesen einen Kalender frei, keine
Mails, keine anderen Kalender. Das läuft ohne Anmeldung im Browser und ohne Zugang, der nach
einigen Tagen abläuft.

Einmalig, etwa 15 Minuten, am Rechner mit dem Google-Konto, dem der Kalender „Familie“ gehört.

## 1. Projekt und Kalender-Schnittstelle

1. <https://console.cloud.google.com/> öffnen, oben „Projekt auswählen“ → **Neues Projekt**,
   Name z. B. `Familiendashboard` → Erstellen.
2. Im Suchfeld oben **Google Calendar API** suchen → **Aktivieren**.

## 2. Dienstkonto mit Schlüssel

1. Menü → **IAM und Verwaltung** → **Dienstkonten** → **Dienstkonto erstellen**.
   Name `familiendashboard`, weiter, **keine Rollen** vergeben, Fertig.
2. Das neue Dienstkonto anklicken. Seine E-Mail-Adresse notieren
   (`familiendashboard@<projekt>.iam.gserviceaccount.com`).
3. Reiter **Schlüssel** → **Schlüssel hinzufügen** → **Neuen Schlüssel erstellen** → **JSON** → Erstellen.
   Eine Datei wird heruntergeladen. Sie ist ein Passwort: nicht per Mail verschicken, nicht ins Git.

## 3. Kalender für das Dienstkonto freigeben

1. <https://calendar.google.com/> → links bei „Familie“ die drei Punkte → **Einstellungen und Freigabe**.
2. **Für bestimmte Personen oder Gruppen freigeben** → **Personen und Gruppen hinzufügen** →
   die E-Mail-Adresse des Dienstkontos, Berechtigung **Änderungen an Terminen vornehmen** → Senden.
3. Weiter unten unter **Kalender integrieren** die **Kalender-ID** kopieren
   (`…@group.calendar.google.com`).

## 4. Auf Strato eintragen

1. Die JSON-Datei per SFTP nach `familiendashboard/data/google-dienstkonto.json` hochladen
   (genau dieser Name; der Ordner `data/` ist nicht aus dem Web erreichbar).
2. In `config.php`: `'google_calendar_id' => '…@group.calendar.google.com',`
3. App neu laden: statt der Beispieltermine stehen jetzt die Termine aus „Familie“ im Kalender.

## So verhält sich die App

- **Wen betrifft ein Termin?** Die Zeile `Personen: Frieda, Valeria` in der Beschreibung (so sind die
  Termine aus Klender übernommen). Die App schreibt sie beim Speichern selbst; ohne Zeile = ganze Familie.
- **Serien** (z. B. Kita jeden Werktag): Ändern gilt nur für den angetippten Termin. Beim Löschen
  gibt es „Nur diesen Termin löschen“ und „Ganze Serie löschen“.
- **Neue Termine** aus der App, von der Küche und über Alexa landen im Google-Kalender und sind so auch
  in Google Kalender auf den Handys zu sehen. Angenommene Terminwünsche der Kinder bleiben in der App.
- Die App liest beim Aufruf und merkt sich das Ergebnis zwei Minuten. Ist Google kurz nicht erreichbar,
  zeigt sie den letzten Stand; Ändern geht dann nicht und die App sagt es.
- Mitnehmen, Wer bringt/holt und Notiz bleiben Zusatzinfos der App und stehen nicht in Google.

## Zugang wieder entziehen

In Google Kalender die Freigabe für das Dienstkonto entfernen, oder in der Cloud Console den Schlüssel
löschen. Danach zeigt die App wieder Beispieltermine, sobald `google_calendar_id` leer ist.
