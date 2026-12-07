"""SQLite-Datenbank: Schema, Verbindung und Startdaten.

Bewusst nur die Standardbibliothek, damit alles auch auf einem
Raspberry Pi 2 (32-bit ARM) ohne Kompilieren läuft.
"""

import json
import sqlite3
from pathlib import Path

SCHEMA = """
CREATE TABLE IF NOT EXISTS profiles (
    id      INTEGER PRIMARY KEY,
    name    TEXT NOT NULL,
    role    TEXT NOT NULL CHECK (role IN ('parent', 'child')),
    avatar  TEXT NOT NULL DEFAULT '🙂',
    color   TEXT NOT NULL DEFAULT '#4f7cff'
);

CREATE TABLE IF NOT EXISTS shopping_items (
    id          INTEGER PRIMARY KEY,
    title       TEXT NOT NULL,
    quantity    TEXT NOT NULL DEFAULT '',
    done        INTEGER NOT NULL DEFAULT 0,
    added_by    TEXT NOT NULL DEFAULT 'app',
    created_at  TEXT NOT NULL DEFAULT (datetime('now')),
    done_at     TEXT
);

-- Stichwort -> Bild für die Kinder-Ansicht (überschreibt die Standardliste)
CREATE TABLE IF NOT EXISTS image_rules (
    id       INTEGER PRIMARY KEY,
    keyword  TEXT NOT NULL UNIQUE COLLATE NOCASE,
    image    TEXT NOT NULL
);

-- Zusatzinfos der Eltern zu einem Kalendertermin
CREATE TABLE IF NOT EXISTS event_notes (
    event_id  TEXT PRIMARY KEY,
    note      TEXT NOT NULL DEFAULT '',
    bring     TEXT NOT NULL DEFAULT '',
    pickup    TEXT NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS budget_categories (
    id                   INTEGER PRIMARY KEY,
    name                 TEXT NOT NULL UNIQUE,
    monthly_limit_cents  INTEGER NOT NULL CHECK (monthly_limit_cents >= 0)
);

CREATE TABLE IF NOT EXISTS expenses (
    id            INTEGER PRIMARY KEY,
    category_id   INTEGER NOT NULL REFERENCES budget_categories(id) ON DELETE CASCADE,
    amount_cents  INTEGER NOT NULL,
    description   TEXT NOT NULL DEFAULT '',
    spent_on      TEXT NOT NULL,            -- YYYY-MM-DD
    source        TEXT NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'csv')),
    created_by    INTEGER REFERENCES profiles(id),
    created_at    TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS idx_expenses_month ON expenses (spent_on);
"""

DEFAULT_SEED = {
    "profiles": [
        {"name": "Elternteil 1", "role": "parent", "avatar": "🧔", "color": "#4f7cff"},
        {"name": "Elternteil 2", "role": "parent", "avatar": "👩", "color": "#e0569b"},
        {"name": "Kind 1", "role": "child", "avatar": "🦄", "color": "#9b5de5"},
        {"name": "Kind 2", "role": "child", "avatar": "🐣", "color": "#f4a261"},
    ],
    "budget_categories": [
        {"name": "Lebensmittel", "monthly_limit_cents": 60000},
        {"name": "Drogerie", "monthly_limit_cents": 8000},
        {"name": "Freizeit", "monthly_limit_cents": 15000},
        {"name": "Kleidung", "monthly_limit_cents": 10000},
    ],
}


def connect(path: Path | str) -> sqlite3.Connection:
    if str(path) != ":memory:":
        Path(path).parent.mkdir(parents=True, exist_ok=True)
    conn = sqlite3.connect(path, check_same_thread=False)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA foreign_keys = ON")
    conn.execute("PRAGMA journal_mode = WAL")
    return conn


def init_db(conn: sqlite3.Connection, seed_file: Path | None = None) -> None:
    conn.executescript(SCHEMA)
    if conn.execute("SELECT COUNT(*) FROM profiles").fetchone()[0] == 0:
        seed = json.loads(seed_file.read_text("utf-8")) if seed_file else DEFAULT_SEED
        _apply_seed(conn, seed)
    conn.commit()


def _apply_seed(conn: sqlite3.Connection, seed: dict) -> None:
    for p in seed.get("profiles", []):
        conn.execute(
            "INSERT INTO profiles (name, role, avatar, color) VALUES (?, ?, ?, ?)",
            (p["name"], p["role"], p.get("avatar", "🙂"), p.get("color", "#4f7cff")),
        )
    for c in seed.get("budget_categories", []):
        conn.execute(
            "INSERT INTO budget_categories (name, monthly_limit_cents) VALUES (?, ?)",
            (c["name"], c["monthly_limit_cents"]),
        )


def rows(cursor: sqlite3.Cursor) -> list[dict]:
    return [dict(r) for r in cursor.fetchall()]
