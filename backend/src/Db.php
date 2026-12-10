<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/** SQLite-Datenbank: Schema, Verbindung und Startdaten. */
final class Db
{
    public const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS profiles (
            id        INTEGER PRIMARY KEY,
            name      TEXT NOT NULL,
            role      TEXT NOT NULL CHECK (role IN ('parent', 'child')),
            avatar    TEXT NOT NULL DEFAULT '🙂',
            color     TEXT NOT NULL DEFAULT '#4f7cff',
            pin_hash  TEXT                       -- nur Eltern; password_hash() der PIN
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

        -- Angemeldete Geräte. Im Cookie steht ein Zufallswert, hier nur sein SHA-256.
        CREATE TABLE IF NOT EXISTS sessions (
            token_hash       TEXT PRIMARY KEY,
            created_at       INTEGER NOT NULL,
            expires_at       INTEGER NOT NULL,
            profile_id       INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
            parent_until     INTEGER,               -- Eltern-PIN gilt bis (Unix-Zeit)
            parent_remember  INTEGER NOT NULL DEFAULT 0
        );

        -- Fehlversuche (Passwort, PIN, Backup-Schlüssel) zum Bremsen von Rateversuchen
        CREATE TABLE IF NOT EXISTS auth_failures (
            id    INTEGER PRIMARY KEY,
            kind  TEXT NOT NULL,
            key   TEXT NOT NULL,
            at    INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_auth_failures ON auth_failures (kind, key, at);
        SQL;

    public const DEFAULT_SEED = [
        'profiles' => [
            ['name' => 'Elternteil 1', 'role' => 'parent', 'avatar' => '🧔', 'color' => '#4f7cff'],
            ['name' => 'Elternteil 2', 'role' => 'parent', 'avatar' => '👩', 'color' => '#e0569b'],
            ['name' => 'Kind 1', 'role' => 'child', 'avatar' => '🦄', 'color' => '#9b5de5'],
            ['name' => 'Kind 2', 'role' => 'child', 'avatar' => '🐣', 'color' => '#f4a261'],
        ],
        'budget_categories' => [
            ['name' => 'Lebensmittel', 'monthly_limit_cents' => 60000],
            ['name' => 'Drogerie', 'monthly_limit_cents' => 8000],
            ['name' => 'Freizeit', 'monthly_limit_cents' => 15000],
            ['name' => 'Kleidung', 'monthly_limit_cents' => 10000],
        ],
    ];

    public static function connect(string $path): PDO
    {
        $dir = dirname($path);
        if ($path !== ':memory:' && !is_dir($dir)) {
            mkdir($dir, 0700, true);
            // Falls der Ordner doch im Web liegt: Zugriff sperren.
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        return $pdo;
    }

    public static function init(PDO $pdo, ?string $seedFile = null): void
    {
        $pdo->exec(self::SCHEMA);
        if ((int) $pdo->query('SELECT COUNT(*) FROM profiles')->fetchColumn() > 0) {
            return;
        }
        $seed = self::DEFAULT_SEED;
        if ($seedFile !== null && is_file($seedFile)) {
            $seed = json_decode((string) file_get_contents($seedFile), true, 16, JSON_THROW_ON_ERROR);
        }
        $pdo->beginTransaction();
        $insert = $pdo->prepare('INSERT INTO profiles (name, role, avatar, color, pin_hash) VALUES (?, ?, ?, ?, ?)');
        foreach ($seed['profiles'] ?? [] as $p) {
            $pin = isset($p['pin']) && $p['role'] === 'parent' ? self::hashPin((string) $p['pin']) : null;
            $insert->execute([$p['name'], $p['role'], $p['avatar'] ?? '🙂', $p['color'] ?? '#4f7cff', $pin]);
        }
        $insert = $pdo->prepare('INSERT INTO budget_categories (name, monthly_limit_cents) VALUES (?, ?)');
        foreach ($seed['budget_categories'] ?? [] as $c) {
            $insert->execute([$c['name'], (int) $c['monthly_limit_cents']]);
        }
        $pdo->commit();
    }

    public static function hashPin(string $pin): string
    {
        if (!preg_match('/^\d{4,8}$/', $pin)) {
            throw new \InvalidArgumentException('Die PIN muss aus 4 bis 8 Ziffern bestehen.');
        }
        return password_hash($pin, PASSWORD_DEFAULT);
    }
}
