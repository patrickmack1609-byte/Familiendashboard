# Handy-Widget (Android)

Eine kleine Android-App („Familien-Widget“), die auf dem Startbildschirm die nächsten 7 Tage aus dem
Familienkalender zeigt: Termine wie im Eltern-Kalender, Geburtstage, Arbeitstermine (Outlook/GroupWise) und Homeoffice.
Mit ‹ › oben blättert man durch die Kalenderwochen (bis 12 Wochen voraus, nach 10 Minuten zurück auf „ab heute“).
Antippen öffnet die Familien-App im Kalender, ↻ lädt sofort neu, sonst etwa alle 30 Minuten (nur mit Internet) und kurz nach Mitternacht.
Ohne Internet bleibt der letzte Stand mit „Offline · Stand gestern 21:40“ im Kopf, „Heute“ rückt trotzdem nach der Uhr des Handys weiter,
und sobald das Handy wieder online ist, lädt das Widget von selbst neu.

## Einrichten

1. Die APK (`familien-widget.apk`) als `public/widget/familien-widget.apk` auf den Server legen.
   Gebaut wird sie von GitHub Actions (Workflow „Android-Widget“), zu finden unter *Releases* des Repos.
2. Am Handy in der Familien-App: Menü ▸ Einstellungen ▸ „📱 Handy-Widget“ ▸ „Widget-App laden“, installieren
   (Android fragt einmal, ob der Browser Apps installieren darf).
3. Dort „Widget mit diesem Handy koppeln“ und „In die Widget-App übernehmen“ antippen.
4. Startbildschirm lange drücken ▸ Widgets ▸ „Familien-Widget“ ▸ „Familienkalender“ hinziehen
   (oder in der Widget-App „Widget auf den Startbildschirm legen“).

## Termin-Dateien (.ics) übernehmen

Bietet eine Webseite einen Termin zum Herunterladen an (z. B. der Friseur), danach auf „Öffnen“ bzw. die Datei tippen
▸ „In Familienkalender“ ▸ „Immer“. Die Familien-App zeigt den Termin ausgefüllt, gespeichert wird erst mit „Termin anlegen“.
Teilen ▸ „In Familienkalender“ geht auch (z. B. aus einer Mail). Voraussetzung: Widget-App installiert und gekoppelt.

Öffnet sich immer ein anderer Kalender: Einstellungen ▸ Apps ▸ (dieser Kalender) ▸ „Als Standard festlegen“ ▸ Standard löschen,
danach fragt Android wieder. Ohne Widget-App (Computer, iPhone): Kalender ▸ „＋ Termin“ ▸ „Termin-Datei öffnen (.ics)“.

Von Serien wird nur der erste Termin übernommen. Technik: Die Widget-App (`ImportEventActivity`) öffnet
`https://<server>/#termin-import=<Datei als Base64>`, `public/termin-import.js` lässt sie über `POST /api/calendar/ics` lesen.

## Lädt nicht von selbst neu?

Android (besonders Samsung) bremst Apps im Hintergrund, die man selten öffnet. Dann lädt das Widget nur mit ↻,
oben steht „Stand … · im Hintergrund gebremst“. Antippen öffnet die Widget-App ▸ „Im Hintergrund aktualisieren erlauben“
▸ „Zulassen“. Bei Samsung zusätzlich: Einstellungen ▸ Akku ▸ Hintergrundnutzungsbeschränkungen ▸ „Familien-Widget“ darf
nicht bei „Schlafende Apps“ oder „Apps im Tiefschlaf“ stehen.

## Sicherheit

Beim Koppeln entsteht ein Zufallsschlüssel je Gerät (auf dem Server nur sein SHA-256, Tabelle `widget_tokens`).
Er erlaubt nur `GET /api/widget/week` (Kopfzeile `X-Widget-Token`) für den Elternteil, der gekoppelt hat, sonst nichts.
In den Einstellungen lässt sich jedes Widget wieder entfernen; danach zeigt es „Nicht mehr gekoppelt“.

## Gleiche Signatur für Updates (optional)

Ohne eigenen Schlüssel signiert der Build mit einem Debug-Schlüssel, der jedes Mal neu ist: vor einem Update die
alte Widget-App deinstallieren und neu koppeln. Mit festem Schlüssel installieren sich Updates einfach darüber:
in GitHub unter *Settings ▸ Secrets and variables ▸ Actions* zwei Geheimnisse anlegen:
`WIDGET_KEYSTORE_B64` (Keystore als Base64, Alias `widget`) und `WIDGET_KEYSTORE_PASSWORD`.

## Bauen

`android-widget/` ist ein reines Gradle-Projekt (Java, ohne AndroidX), mindestens Android 10.
Lokal: `gradle -p android-widget assembleRelease` mit installiertem Android-SDK.

## Außendisplay Galaxy Z Flip

Die App bringt ein zweites Widget fürs Außendisplay (FlexWindow) mit, nach Samsungs Vorgabe
(`com.samsung.android.appwidget.provider` mit `display="sub_screen"`, Kategorie `keyguard`).
Einschalten am Handy: Einstellungen ▸ Außendisplay ▸ Widgets ▸ „Familien-Widget“. Gebaut nach Samsungs
Anleitung fürs Z Flip 5; auf neueren Modellen noch nicht ausprobiert.
