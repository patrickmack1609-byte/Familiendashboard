"""Ordnet Terminen ein Bild zu, damit Kinder sie ohne Lesen erkennen.

Ein Bild ist entweder ein Emoji oder ein Pfad/URL zu einem Foto
(z.B. /bilder/oma.jpg). Eltern können eigene Regeln in der Tabelle
image_rules anlegen; diese haben Vorrang vor der Standardliste.
"""

import sqlite3

DEFAULT_RULES: list[tuple[str, str]] = [
    ("geburtstag", "🎂"),
    ("kita", "🏫"),
    ("kindergarten", "🏫"),
    ("schule", "🎒"),
    ("zahnarzt", "🦷"),
    ("arzt", "🩺"),
    ("kinderarzt", "🩺"),
    ("schwimm", "🏊"),
    ("turnen", "🤸"),
    ("ballett", "🩰"),
    ("tanz", "💃"),
    ("fußball", "⚽"),
    ("fussball", "⚽"),
    ("musik", "🎵"),
    ("oma", "👵"),
    ("opa", "👴"),
    ("zoo", "🦁"),
    ("spielplatz", "🛝"),
    ("urlaub", "🏖️"),
    ("ferien", "🏖️"),
    ("einkauf", "🛒"),
    ("frisör", "💇"),
    ("friseur", "💇"),
    ("bibliothek", "📚"),
    ("weihnacht", "🎄"),
    ("ostern", "🐰"),
    ("essen", "🍽️"),
    ("besuch", "🏠"),
]

FALLBACK = "📅"


def load_rules(conn: sqlite3.Connection) -> list[tuple[str, str]]:
    custom = [(r["keyword"].lower(), r["image"]) for r in conn.execute("SELECT keyword, image FROM image_rules")]
    return custom + DEFAULT_RULES


def image_for(title: str, rules: list[tuple[str, str]]) -> str:
    text = title.lower()
    for keyword, image in rules:
        if keyword in text:
            return image
    return FALLBACK
