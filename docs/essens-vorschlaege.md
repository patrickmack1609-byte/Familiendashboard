# Essens-Vorschläge aus der Thermomix-Historie (Cookidoo)

Die App merkt sich, welche **Hauptgerichte** wir mit dem Thermomix kochen, und macht daraus

- **Favoriten für die Essenswünsche der Kinder**: Beim Wunsch „Etwas zum Essen“ stehen die Gerichte,
  die die Kinder mögen und die wir im letzten Jahr mindestens zweimal gekocht haben, mit ⭐ vorne,
  mit dem **Foto des Gerichts** (wie in Cookidoo) und einem kurzen Namen, der vorgelesen wird
  („Nudel-Auflauf“ statt „Nudel-Schinken-Gratin“). Danach kommen die üblichen Bilder.
  Nimmt ein Elternteil den Wunsch an, steht das Gericht mit Foto im Essensplan.
- **Vorschläge im Essensplan** („💡 Das kochen wir gern“ über der Woche und als Foto-Kacheln beim Eintragen,
  auch an der Küche). Antippen, Tag wählen, fertig. Reihenfolge:
  - **Lange nicht gekocht**: Seit dem letzten Mal ist so viel Zeit vergangen wie sonst zwischen zwei Malen.
  - **Passt zur Jahreszeit**: mindestens die Hälfte der Male im selben Monat ± 1 (Kürbissuppe im Herbst,
    Gazpacho im Sommer).
  - **Oft gekocht**: Häufigkeit im letzten Jahr.
  - **Neu ausprobieren**: bis zu drei gemerkte Rezepte, die wir noch nie gekocht haben (jede Woche andere).
  Was in der Woche oder in den 10 Tagen davor schon dran ist (Cookidoo oder Essensplan), fällt weg.

Süßspeisen, Kuchen, Gebäck, Brot, Aufstriche, Soßen und Babybrei sind nicht dabei.
Was im Essensplan der App steht, zählt mit (gleicher Titel wie das Rezept).

## Woher die Daten kommen

Aus Cookidoo (nur gelesen): „Meine Woche“ (alle geplanten Tage eines Jahres), „Zuletzt gekocht“,
die Rezeptliste „Hauptspeise“ und die Merkliste. Daraus entsteht eine private Datei `rezepte.json`:

```json
{"rezepte": [{"id": "r781675", "title": "Nudel-Schinken-Gratin", "kid_title": "Nudel-Auflauf", "image": "🍝",
  "kids": true, "saved": true, "cooked": ["2026-11-24", "2026-11-26"]}]}
```

`kids` = mögen die Kinder (kommt in die Wunsch-Auswahl), `saved` = in einer Rezeptliste gemerkt,
`cooked` = Tage, an denen es auf dem Plan stand oder gekocht wurde, `image` = Emoji, falls kein Foto da ist.

Einlesen auf dem Server (kann wiederholt werden, Tage werden nur ergänzt):

```sh
php backend/bin/rezepte-import.php rezepte.json
```

Das Skript lädt zu jedem Rezept das Vorschaubild von der öffentlichen Cookidoo-Rezeptseite nach
`data/rezeptbilder/` (nicht im Web, nicht im Git). Die App gibt die Fotos nur an angemeldete Geräte heraus.
Ohne Internet: `--ohne-fotos` (dann bleiben die Emojis). Die Datei ist privat: nicht ins Git und nach dem
Einlesen vom Server löschen.

## Schnittstelle

| Aufruf | Wer | Was |
|---|---|---|
| `GET /api/recipes` | Eltern | alle Rezepte mit Häufigkeit, zuletzt gekocht, üblichem Abstand |
| `GET /api/recipes/kid-favorites` | jedes Gerät | Favoriten für den Essenswunsch: `[Bild, kurzer Name, Rezepttitel]` |
| `GET /api/recipes/suggestions?from=JJJJ-MM-TT` | Eltern, Küche | Vorschläge für die Woche ab Montag `from` |
| `GET /api/recipes/r781675/photo` | jedes Gerät | Foto eines Gerichts |

Als Bild eines Wunsches oder Essens ist neben einem Emoji nur der Pfad zu einem solchen Foto erlaubt.
