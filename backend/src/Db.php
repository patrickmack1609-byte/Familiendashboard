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
            pin_hash  TEXT,                      -- nur Eltern; password_hash() der PIN
            photo     TEXT                       -- Dateiname in data/fotos/ (privat, nicht im Git)
        );

        -- Listen der Eltern: die Einkaufsliste (genau eine, kind = 'shopping') und eigene
        -- Listen wie Packlisten. is_template = 1: Vorlage, aus der neue Listen entstehen.
        CREATE TABLE IF NOT EXISTS lists (
            id           INTEGER PRIMARY KEY,
            name         TEXT NOT NULL,
            icon         TEXT NOT NULL DEFAULT '📝',
            kind         TEXT NOT NULL DEFAULT 'custom' CHECK (kind IN ('shopping', 'custom')),
            is_template  INTEGER NOT NULL DEFAULT 0,
            created_by   TEXT NOT NULL DEFAULT 'app',
            created_at   TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_lists_one_shopping ON lists (kind) WHERE kind = 'shopping';

        CREATE TABLE IF NOT EXISTS list_items (
            id          INTEGER PRIMARY KEY,
            list_id     INTEGER NOT NULL REFERENCES lists(id) ON DELETE CASCADE,
            title       TEXT NOT NULL,
            quantity    TEXT NOT NULL DEFAULT '',
            done        INTEGER NOT NULL DEFAULT 0,
            added_by    TEXT NOT NULL DEFAULT 'app',
            created_at  TEXT NOT NULL DEFAULT (datetime('now')),
            done_at     TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_list_items_list ON list_items (list_id, done);

        -- Wünsche der Kinder (Einkauf, Unternehmung oder Essen), die Eltern annehmen oder ablehnen
        CREATE TABLE IF NOT EXISTS wishes (
            id            INTEGER PRIMARY KEY,
            profile_id    INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            kind          TEXT NOT NULL CHECK (kind IN ('shopping', 'event', 'meal', 'dream')),
            title         TEXT NOT NULL,
            image         TEXT NOT NULL DEFAULT '⭐',
            wish_when     TEXT NOT NULL DEFAULT '',        -- heute, morgen, wochenende, bald
            status        TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'accepted', 'declined')),
            answer        TEXT NOT NULL DEFAULT '',
            decided_by    TEXT,
            decided_at    TEXT,
            created_at    TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS idx_wishes_status ON wishes (status, profile_id);

        -- Termine aus der App selbst (z. B. angenommene Terminwünsche)
        CREATE TABLE IF NOT EXISTS app_events (
            id           INTEGER PRIMARY KEY,
            title        TEXT NOT NULL,
            image        TEXT NOT NULL DEFAULT '',
            start_at     TEXT NOT NULL,                     -- ISO 8601 mit Zeitzone
            end_at       TEXT NOT NULL,
            all_day      INTEGER NOT NULL DEFAULT 0,
            profile_ids  TEXT NOT NULL DEFAULT '[]',        -- JSON, leer = ganze Familie
            location     TEXT NOT NULL DEFAULT '',
            description  TEXT NOT NULL DEFAULT '',
            created_by   TEXT NOT NULL DEFAULT 'app',
            wish_id      INTEGER REFERENCES wishes(id) ON DELETE SET NULL,
            source_key   TEXT                               -- Termin aus Outlook (Termin-Postfach): SHA-256 aus UID und Person
        );

        -- Essensplan: je Tag Mittag- und Abendessen (auch angenommene Essenswünsche der Kinder)
        CREATE TABLE IF NOT EXISTS meals (
            id          INTEGER PRIMARY KEY,
            day         TEXT NOT NULL,                      -- JJJJ-MM-TT
            slot        TEXT NOT NULL CHECK (slot IN ('mittag', 'abend')),
            title       TEXT NOT NULL,
            image       TEXT NOT NULL DEFAULT '🍽️',
            note        TEXT NOT NULL DEFAULT '',
            wish_id     INTEGER REFERENCES wishes(id) ON DELETE SET NULL,
            wished_by   INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
            created_by  TEXT NOT NULL DEFAULT 'app',
            created_at  TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX IF NOT EXISTS idx_meals_day ON meals (day);

        -- Was aus dem Cookidoo-Wochenplan übernommen wurde (Cookidoo.php); meal_id leer = in der App gelöscht
        CREATE TABLE IF NOT EXISTS cookidoo_meals (
            day        TEXT NOT NULL,                       -- Tag in Cookidoo, JJJJ-MM-TT
            recipe_id  TEXT NOT NULL,                       -- z. B. r781675
            title      TEXT NOT NULL,                       -- Name in Cookidoo
            meal_id    INTEGER UNIQUE REFERENCES meals(id) ON DELETE SET NULL,
            PRIMARY KEY (day, recipe_id)
        );

        -- KiTa-Speiseplan: Link je Kind, geholte PDFs, gelesene Tage
        CREATE TABLE IF NOT EXISTS kita_sources (
            profile_id  INTEGER PRIMARY KEY REFERENCES profiles(id) ON DELETE CASCADE,
            url         TEXT NOT NULL,
            checked_at  INTEGER,
            error       TEXT NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS kita_files (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            sha256      TEXT NOT NULL,
            url         TEXT NOT NULL,
            fetched_at  INTEGER NOT NULL,
            parser      INTEGER NOT NULL DEFAULT 0,         -- Version des Lesers (public/kita-plan.js), 0 = noch nicht gelesen
            UNIQUE (profile_id, sha256)
        );
        CREATE TABLE IF NOT EXISTS kita_days (
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            day         TEXT NOT NULL,                      -- JJJJ-MM-TT
            dishes      TEXT NOT NULL DEFAULT '[]',         -- JSON-Liste
            veggie      TEXT NOT NULL DEFAULT '[]',         -- JSON-Liste, vegetarische Alternative
            note        TEXT NOT NULL DEFAULT '',           -- z. B. Betriebsferien
            file_id     INTEGER REFERENCES kita_files(id) ON DELETE SET NULL,
            PRIMARY KEY (profile_id, day)
        );

        -- Handys der Eltern, die Push-Mitteilungen bekommen
        CREATE TABLE IF NOT EXISTS push_subscriptions (
            id          INTEGER PRIMARY KEY,
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            endpoint    TEXT NOT NULL UNIQUE,
            p256dh      TEXT NOT NULL,
            auth        TEXT NOT NULL,
            created_at  INTEGER NOT NULL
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

        -- Termine mit Haken „Steuererklärung“ (EventTax.php), Angaben zum Termin als Kopie für den Jahresabschluss
        CREATE TABLE IF NOT EXISTS event_tax (
            event_id     TEXT PRIMARY KEY,
            title        TEXT NOT NULL,
            start_at     TEXT NOT NULL,                     -- ISO 8601 mit Zeitzone
            end_at       TEXT NOT NULL,
            all_day      INTEGER NOT NULL DEFAULT 0,
            profile_ids  TEXT NOT NULL DEFAULT '[]',        -- JSON, leer = ganze Familie
            location     TEXT NOT NULL DEFAULT '',
            tax_kind     TEXT,                              -- wie expenses.tax_kind
            description  TEXT NOT NULL DEFAULT ''           -- Beschreibung aus dem Google-Kalender, dort können die Kilometer stehen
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
            source        TEXT NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'csv')),   -- csv = aus den Kontoumsätzen (Kontoauszug)
            created_by    INTEGER REFERENCES profiles(id),
            created_at    TEXT NOT NULL DEFAULT (datetime('now')),
            tax           INTEGER NOT NULL DEFAULT 0, -- 1 = für die Steuererklärung
            tax_kind      TEXT,                       -- von Hand gewählte Steuerart (Planning::TAX_KINDS), NULL = Vorschlag der App
            tax_part_cents INTEGER,                   -- nur dieser Teil zählt für die Steuer (z. B. Arbeitslohn), NULL = alles
            profile_ids   TEXT NOT NULL DEFAULT '[]', -- JSON, für wen die Ausgabe ist; leer = ganze Familie
            import_key    TEXT                        -- Buchung aus dem Kontoauszug (verhindert doppeltes Übernehmen)
        );
        CREATE INDEX IF NOT EXISTS idx_expenses_month ON expenses (spent_on);
        CREATE UNIQUE INDEX IF NOT EXISTS idx_expenses_import ON expenses (import_key) WHERE import_key IS NOT NULL;
        -- „Nein“ beim Einlesen von Kontoauszug/Kreditkarte: dieselbe Buchung und gleiche Buchungen der nächsten Monate nicht mehr fragen
        CREATE TABLE IF NOT EXISTS statement_declined (
            import_key    TEXT PRIMARY KEY,                    -- wie expenses.import_key
            name          TEXT NOT NULL,                       -- Empfänger, nur Buchstaben und Ziffern; leer = gilt nur für diese Buchung
            amount_cents  INTEGER NOT NULL,
            recurring     INTEGER NOT NULL DEFAULT 0,          -- Lastschrift o. ä.: Betrag darf etwas schwanken
            created_at    TEXT NOT NULL DEFAULT (datetime('now'))
        );

        -- Budgetplanung (nur Eltern): feste Posten je Monat/Jahr mit Aufschlüsselung auf die Personen.
        -- split: alle = gleich auf alle, erwachsene = gleich auf die Eltern, auswahl = gleich auf persons,
        --        person = Betrag je Person (amounts), ausgaben = Ist-Werte aus den Ausgaben (expense_categories),
        --        amounts sind dann der Plan je Person.
        CREATE TABLE IF NOT EXISTS plan_items (
            id                  INTEGER PRIMARY KEY,
            name                TEXT NOT NULL,
            kind                TEXT NOT NULL DEFAULT 'expense' CHECK (kind IN ('expense', 'income')),
            category            TEXT NOT NULL DEFAULT 'Divers',
            split               TEXT NOT NULL DEFAULT 'alle' CHECK (split IN ('alle', 'erwachsene', 'auswahl', 'person', 'ausgaben')),
            interval            TEXT NOT NULL DEFAULT 'monat' CHECK (interval IN ('monat', 'quartal', 'halbjahr', 'jahr', 'jahr3')),
            amount_cents        INTEGER NOT NULL DEFAULT 0,
            amounts             TEXT NOT NULL DEFAULT '{}',   -- JSON {profile_id: cents}
            persons             TEXT NOT NULL DEFAULT '[]',   -- JSON [profile_id]
            expense_categories  TEXT NOT NULL DEFAULT '[]',   -- JSON [budget_categories.id]
            loan_id             INTEGER REFERENCES loans(id) ON DELETE SET NULL,
            from_month          TEXT,                         -- JJJJ-MM, leer = immer
            to_month            TEXT,
            note                TEXT NOT NULL DEFAULT '',
            sort                INTEGER NOT NULL DEFAULT 0,
            tax                 INTEGER NOT NULL DEFAULT 0,   -- 1 = für die Steuererklärung
            tax_kind            TEXT,                         -- wie expenses.tax_kind
            tax_parts           TEXT,                         -- {"JJJJ": Cent}: nur dieser Teil zählt für die Steuer
            due_date            TEXT                          -- MM-TT der Abbuchung bei vierteljährlich/halbjährlich/jährlich (alle 3 Jahre: JJJJ-MM-TT); leer = auf die Monate verteilt
        );

        -- Kostenarten der Fixkosten (in den Einstellungen änderbar); plan_items.category enthält den Namen
        CREATE TABLE IF NOT EXISTS plan_categories (
            id    INTEGER PRIMARY KEY,
            name  TEXT NOT NULL UNIQUE COLLATE NOCASE,
            sort  INTEGER NOT NULL DEFAULT 0
        );

        -- Betragsänderungen eines Postens: ab valid_from (JJJJ-MM-TT, zählt ab diesem Monat) gilt der neue Betrag, davor der alte
        CREATE TABLE IF NOT EXISTS plan_item_changes (
            id            INTEGER PRIMARY KEY,
            item_id       INTEGER NOT NULL REFERENCES plan_items(id) ON DELETE CASCADE,
            valid_from    TEXT NOT NULL,
            amount_cents  INTEGER NOT NULL DEFAULT 0,
            amounts       TEXT NOT NULL DEFAULT '{}',   -- JSON {profile_id: cents} bei Aufteilung „je Person“/„aus den Ausgaben“
            UNIQUE (item_id, valid_from)
        );

        -- Monats- (JJJJ-MM) und Jahresabschlüsse (JJJJ) der Budgetplanung als Excel-Datei unter data/budgetplanung/
        CREATE TABLE IF NOT EXISTS plan_exports (
            id          INTEGER PRIMARY KEY,
            period      TEXT NOT NULL UNIQUE,
            file        TEXT NOT NULL,
            bytes       INTEGER NOT NULL,
            sha256      TEXT NOT NULL,
            created_at  TEXT NOT NULL,
            archived_at TEXT                     -- Datei liegt nur noch auf dem Storage Share (Archive.php)
        );

        -- Gehalt je Person und Monat (brutto und netto), von Hand erfasst
        CREATE TABLE IF NOT EXISTS salaries (
            profile_id   INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            month        TEXT NOT NULL,                       -- JJJJ-MM
            gross_cents  INTEGER NOT NULL DEFAULT 0,
            net_cents    INTEGER NOT NULL DEFAULT 0,
            note         TEXT NOT NULL DEFAULT '',
            PRIMARY KEY (profile_id, month)
        );

        -- Sondereinnahmen (z. B. Steuerrückerstattung): einmalig an einem Tag; ohne Person = gleich auf die Eltern
        CREATE TABLE IF NOT EXISTS extra_income (
            id            INTEGER PRIMARY KEY,
            received_on   TEXT NOT NULL,                      -- JJJJ-MM-TT
            amount_cents  INTEGER NOT NULL,
            description   TEXT NOT NULL DEFAULT '',
            profile_id    INTEGER REFERENCES profiles(id) ON DELETE SET NULL
        );

        -- Gehaltssimulation: Grundentgelt × (1 + Punkte × Prozent je Punkt) × Wochenstunden / Tarifstunden
        CREATE TABLE IF NOT EXISTS salary_scenarios (
            id                 INTEGER PRIMARY KEY,
            profile_id         INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            name               TEXT NOT NULL,
            base_cents         INTEGER NOT NULL,
            points             REAL NOT NULL DEFAULT 0,
            percent_per_point  REAL NOT NULL DEFAULT 0.28,
            hours              REAL NOT NULL DEFAULT 35,
            standard_hours     REAL NOT NULL DEFAULT 35,
            from_month         TEXT,                          -- ab wann es für die Planung gilt
            use_in_plan        INTEGER NOT NULL DEFAULT 0,    -- 1 = Monate ohne Eintrag rechnen damit
            net_ratio          REAL                           -- Netto-Anteil, leer = aus den erfassten Monaten
        );

        -- Kredite: Tilgungsplan aus Summe, Zins und Rate; Stand wird tagesgenau gerechnet
        CREATE TABLE IF NOT EXISTS loans (
            id                    INTEGER PRIMARY KEY,
            name                  TEXT NOT NULL,
            profile_id            INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
            principal_cents       INTEGER NOT NULL,           -- ursprüngliche Summe
            rate_percent          REAL NOT NULL DEFAULT 0,    -- Sollzins p. a.
            start_date            TEXT NOT NULL,              -- Auszahlung
            first_payment         TEXT NOT NULL,              -- erste Rate (danach monatlich am selben Tag)
            payment_cents         INTEGER NOT NULL,           -- Monatsrate
            installments          INTEGER,                    -- Anzahl Raten laut Vertrag (optional)
            known_balance_cents   INTEGER,                    -- Stand laut Bank (optional) ...
            known_date            TEXT,                       -- ... an diesem Tag; ab da wird weitergerechnet
            extra                 TEXT NOT NULL DEFAULT '[]', -- Sondertilgungen JSON [{date, cents}]
            capitalize            INTEGER NOT NULL DEFAULT 0, -- 1 = Zinsen bis zur ersten Rate werden der Restschuld zugeschlagen
            note                  TEXT NOT NULL DEFAULT '',
            kind                  TEXT NOT NULL DEFAULT 'kredit', -- kredit | karte | dispo
            limit_cents           INTEGER,                    -- Kreditrahmen (Karte/Dispo, optional)
            rate_changes          TEXT NOT NULL DEFAULT '[]', -- Zinsänderungen/Stände laut Bank JSON [{date, rate_percent, balance_cents}]
            payments              TEXT NOT NULL DEFAULT '{}', -- eingetragene Rückzahlungen je Monat JSON {JJJJ-MM: cents}
            settled               TEXT NOT NULL DEFAULT '{}', -- Karte/Dispo ausgeglichen JSON {JJJJ-MM: JJJJ-MM-TT}
            paid_on               TEXT NOT NULL DEFAULT '{}'  -- Tag des Eintrags einer Rückzahlung im laufenden Monat JSON {JJJJ-MM: JJJJ-MM-TT}
        );

        -- Verdienstnachweise der Eltern als PDF (Dateien in data/verdienstnachweise/), nicht automatisch gelöscht
        CREATE TABLE IF NOT EXISTS payslips (
            id            INTEGER PRIMARY KEY,
            profile_id    INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
            month         TEXT,                    -- Abrechnungsmonat JJJJ-MM (NULL = noch nicht erkannt)
            file          TEXT NOT NULL UNIQUE,    -- relativ zu data/verdienstnachweise
            bytes         INTEGER NOT NULL,
            sha256        TEXT NOT NULL,
            source        TEXT NOT NULL,           -- upload | foto | mail
            status        TEXT NOT NULL DEFAULT 'neu',   -- neu | erfasst (Brutto/Netto als Gehalt eingetragen)
            gross_cents   INTEGER,
            net_cents     INTEGER,
            kind          TEXT NOT NULL DEFAULT 'nachweis',   -- nachweis | bescheinigung (Lohnsteuerbescheinigung, month = JJJJ-12)
            tax_gross_cents     INTEGER,                      -- Steuerbrutto des Monats bzw. Zeile 3 der Bescheinigung
            tax_cents           INTEGER,                      -- Lohnsteuer des Monats bzw. Zeile 4 der Bescheinigung
            tax_gross_ytd_cents INTEGER,                      -- beides aufgelaufen seit Jahresbeginn (Spalte „Jahr“ des Nachweises)
            tax_ytd_cents       INTEGER,
            from_addr     TEXT NOT NULL DEFAULT '',
            subject       TEXT NOT NULL DEFAULT '',
            created_at    TEXT NOT NULL,
            archived_at   TEXT                     -- Datei liegt nur noch auf dem Storage Share (Archive.php)
        );

        -- Belege-Archiv: Fotos der Kassenzettel (Dateien in data/belege/), 10 Jahre aufbewahrt.
        -- Angaben zur Ausgabe sind kopiert, damit der Beleg auch ohne die Ausgabe verständlich bleibt.
        CREATE TABLE IF NOT EXISTS receipts (
            id            INTEGER PRIMARY KEY,
            expense_id    INTEGER UNIQUE,          -- NULL, wenn die Ausgabe gelöscht wurde
            file          TEXT NOT NULL,           -- relativ zu data/belege/
            mime          TEXT NOT NULL,
            bytes         INTEGER NOT NULL,
            sha256        TEXT NOT NULL,
            store         TEXT NOT NULL DEFAULT '',
            amount_cents  INTEGER NOT NULL,
            spent_on      TEXT NOT NULL,
            category      TEXT NOT NULL DEFAULT '',
            tax           INTEGER NOT NULL DEFAULT 0,  -- liegt dann in Steuererklärung/JAHR/
            created_by    TEXT NOT NULL DEFAULT '',
            created_at    TEXT NOT NULL,
            delete_after  TEXT NOT NULL,           -- JJJJ-MM-TT, danach wird gelöscht
            archived_at   TEXT                     -- Datei liegt nur noch auf dem Storage Share (Archive.php)
        );
        CREATE INDEX IF NOT EXISTS idx_receipts_delete ON receipts (delete_after);

        -- Was wir einkaufen: Posten der Kassenbons, nur für Einkaufs-Vorschläge (Products.php ordnet die Bon-Texte zu).
        -- key = Datum|TSE-Transaktion|Summe, damit derselbe Bon nicht doppelt zählt.
        CREATE TABLE IF NOT EXISTS purchase_receipts (
            key          TEXT PRIMARY KEY,
            bought_on    TEXT NOT NULL,            -- JJJJ-MM-TT
            store        TEXT NOT NULL DEFAULT '',
            total_cents  INTEGER NOT NULL DEFAULT 0,
            created_at   TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE IF NOT EXISTS purchases (
            id           INTEGER PRIMARY KEY,
            receipt_key  TEXT NOT NULL REFERENCES purchase_receipts(key) ON DELETE CASCADE,
            raw          TEXT NOT NULL,            -- Text auf dem Bon, z. B. "H-MILCH 3,5%"
            quantity     INTEGER NOT NULL DEFAULT 1,
            price_cents  INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_purchases_receipt ON purchases (receipt_key);

        -- Was wir gern kochen (aus Cookidoo/Thermomix eingelesen): nur Hauptgerichte
        CREATE TABLE IF NOT EXISTS recipes (
            id         TEXT PRIMARY KEY,                -- Cookidoo-Nummer, z. B. r781675
            title      TEXT NOT NULL,
            kid_title  TEXT NOT NULL DEFAULT '',        -- kurz, wird den Kindern vorgelesen
            image      TEXT NOT NULL DEFAULT '🍽️',      -- Emoji, falls kein Foto da ist
            photo      TEXT,                            -- Dateiname in data/rezeptbilder/ (privat)
            kids       INTEGER NOT NULL DEFAULT 0,      -- 1: mögen die Kinder, kommt in die Wunsch-Auswahl
            saved      INTEGER NOT NULL DEFAULT 0       -- 1: gemerkt (Rezeptliste), auch wenn noch nie gekocht
        );
        CREATE TABLE IF NOT EXISTS recipe_cooks (
            recipe_id  TEXT NOT NULL REFERENCES recipes(id) ON DELETE CASCADE,
            day        TEXT NOT NULL,                   -- JJJJ-MM-TT
            PRIMARY KEY (recipe_id, day)
        );

        -- Kleine Merkwerte (z. B. wann zuletzt aufgeräumt wurde)
        -- Geprüfte Kopien auf dem Storage Share (ShareBackup.php)
        CREATE TABLE IF NOT EXISTS share_files (
            kind        TEXT NOT NULL,             -- belege, verdienstnachweise, budgetplanung
            file        TEXT NOT NULL,             -- Pfad auf Strato
            sha256      TEXT NOT NULL,
            path        TEXT NOT NULL,             -- Pfad im freigegebenen Ordner
            verified_at INTEGER NOT NULL,
            PRIMARY KEY (kind, file, sha256)
        );
        -- Küchen-Timer (Timers.php), per Alexa gestellt
        CREATE TABLE IF NOT EXISTS timers (
            id       INTEGER PRIMARY KEY AUTOINCREMENT,   -- nie wiederverwenden: das Display merkt sich beendete Timer
            label    TEXT NOT NULL DEFAULT '',            -- z. B. „Nudeln“, oft leer
            seconds  INTEGER NOT NULL,                    -- gestellte Dauer
            ends_at  INTEGER NOT NULL                     -- Unix-Zeit
        );
        CREATE TABLE IF NOT EXISTS settings (
            key    TEXT PRIMARY KEY,
            value  TEXT NOT NULL
        );

        -- Angemeldete Geräte. Im Cookie steht ein Zufallswert, hier nur sein SHA-256.
        CREATE TABLE IF NOT EXISTS sessions (
            token_hash       TEXT PRIMARY KEY,
            created_at       INTEGER NOT NULL,
            expires_at       INTEGER NOT NULL,
            profile_id       INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
            parent_until     INTEGER,               -- Eltern-PIN gilt bis (Unix-Zeit)
            parent_remember  INTEGER NOT NULL DEFAULT 0,
            kitchen          INTEGER NOT NULL DEFAULT 0,  -- 1 = Küchen-Display
            challenge        TEXT,                  -- Passkey: "profil:challenge", einmalig
            challenge_until  INTEGER
        );

        -- Passkeys (Fingerabdruck/Face ID) der Eltern; nur der öffentliche Schlüssel
        CREATE TABLE IF NOT EXISTS passkeys (
            id             INTEGER PRIMARY KEY,
            profile_id     INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            credential_id  TEXT NOT NULL UNIQUE,   -- base64url
            public_key     TEXT NOT NULL,          -- PEM
            sign_count     INTEGER NOT NULL DEFAULT 0,
            name           TEXT NOT NULL,
            created_at     INTEGER NOT NULL,
            last_used_at   INTEGER
        );

        -- Geburtstage: jedes Jahr, ganze Familie; year leer = Geburtsjahr unbekannt
        CREATE TABLE IF NOT EXISTS birthdays (
            id          INTEGER PRIMARY KEY,
            name        TEXT NOT NULL,
            day         INTEGER NOT NULL,
            month       INTEGER NOT NULL,
            year        INTEGER,
            created_by  TEXT NOT NULL DEFAULT 'app'
        );

        -- Homeoffice: welcher Elternteil an welchem Tag zu Hause arbeitet
        CREATE TABLE IF NOT EXISTS homeoffice (
            day         TEXT NOT NULL,                                   -- JJJJ-MM-TT
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            set_by      TEXT NOT NULL DEFAULT '',
            PRIMARY KEY (day, profile_id)
        );

        -- Arbeitstage je Elternteil und Jahr für die Steuererklärung (WorkTax.php)
        CREATE TABLE IF NOT EXISTS work_years (
            profile_id       INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            year             INTEGER NOT NULL,
            weekdays         TEXT NOT NULL DEFAULT '[1,2,3,4,5]',        -- JSON, 1 = Montag … 7 = Sonntag
            km               REAL NOT NULL DEFAULT 0,                    -- einfache Entfernung zum Büro
            own_car          INTEGER NOT NULL DEFAULT 1,                 -- 0 = Höchstbetrag 4.500 € gilt
            assumption_day   INTEGER NOT NULL DEFAULT 1,                 -- Mariä Himmelfahrt ist am Arbeitsort Feiertag
            vacation_days    INTEGER NOT NULL DEFAULT 0,
            sick_days        INTEGER NOT NULL DEFAULT 0,
            extra_home_days  INTEGER NOT NULL DEFAULT 0,                 -- Homeoffice, das nicht im Kalender steht
            tax_class        INTEGER NOT NULL DEFAULT 4,                 -- Steuerklasse 1 bis 6
            withheld_cents   INTEGER,                                    -- Zeile 4 der Lohnsteuerbescheinigung von Hand, NULL = schätzen
            wage_cents       INTEGER,                                    -- Zeile 3 (Bruttoarbeitslohn) von Hand, NULL = aus den Gehältern
            PRIMARY KEY (profile_id, year)
        );

        CREATE TABLE IF NOT EXISTS tax_years (
            year   INTEGER PRIMARY KEY,
            joint  INTEGER NOT NULL DEFAULT 1                            -- 1 = Zusammenveranlagung, 0 = Einzelveranlagung
        );

        -- einzelne Werbungskosten, Sonderausgaben usw. ohne Ausgabe oder Fixkosten (z. B. Zinsen Studienkredit)
        CREATE TABLE IF NOT EXISTS tax_extras (
            id            INTEGER PRIMARY KEY,
            profile_id    INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            year          INTEGER NOT NULL,
            name          TEXT NOT NULL,
            kind          TEXT NOT NULL,                                 -- Planning::TAX_KINDS
            amount_cents  INTEGER NOT NULL
        );

        CREATE TABLE IF NOT EXISTS business_trips (
            id            INTEGER PRIMARY KEY,
            profile_id    INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            place         TEXT NOT NULL,
            from_day      TEXT NOT NULL,                                 -- JJJJ-MM-TT
            to_day        TEXT NOT NULL,
            km            REAL NOT NULL DEFAULT 0,                       -- einfache Entfernung
            own_car       INTEGER NOT NULL DEFAULT 1,
            meals         INTEGER NOT NULL DEFAULT 1,                    -- Verpflegungspauschale ansetzen
            refund_cents  INTEGER NOT NULL DEFAULT 0,                    -- vom Arbeitgeber teilweise erstattet
            reimbursed    INTEGER NOT NULL DEFAULT 0                     -- ganz erstattet: zählt nicht zu den Werbungskosten
        );

        -- Krankenversicherung je Person ab einem Jahr (Health.php): was es ohne eingereichte Rechnungen zurück gibt
        CREATE TABLE IF NOT EXISTS health_insurance (
            profile_id     INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            year           INTEGER NOT NULL,
            tariff         TEXT NOT NULL,                                -- mb0 (ARAG MedBest 0) | andere (keine Prüfung)
            bonus_cents    INTEGER NOT NULL DEFAULT 0,                   -- Beitragsrückerstattung laut Vertragsinformation
            flat_cents     INTEGER NOT NULL DEFAULT 0,                   -- Pauschalerstattung
            letter_on      TEXT,                                         -- Datum der Vertragsinformation, null = von Hand eingetragen
            plans          TEXT NOT NULL DEFAULT '[]',                   -- Kasse, Bonusheft und Zusatzversicherungen, Kürzel aus gesundheit-regeln.js
            PRIMARY KEY (profile_id, year)
        );

        -- Zusatzangaben zu Arzt- und Apothekenrechnungen (Ausgaben)
        CREATE TABLE IF NOT EXISTS health_invoices (
            expense_id    INTEGER PRIMARY KEY REFERENCES expenses(id) ON DELETE CASCADE,
            treated_on    TEXT,                                          -- JJJJ-MM-TT, leer = Kaufdatum
            art           TEXT,                                          -- Health::ARTS, leer = Vorschlag der App
            submitted     INTEGER NOT NULL DEFAULT 0,                    -- 1 = bei der Versicherung eingereicht
            refund_cents  INTEGER,                                       -- erstattet; leer = noch keine Antwort, 0 = abgelehnt
            positions     TEXT NOT NULL DEFAULT '[]',                    -- JSON [{date, code, text, factor, cents}]
            kasse_cents   INTEGER                                        -- Anteil der gesetzlichen Kasse, auf der Rechnung schon abgezogen; leer = unbekannt
        );

        -- Push-Erinnerung vor einem Termin, je Elternteil; start_at/title werden beim Kalender-Laden nachgeführt
        CREATE TABLE IF NOT EXISTS event_reminders (
            event_id    TEXT NOT NULL,
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            minutes     INTEGER NOT NULL CHECK (minutes > 0),
            start_at    TEXT NOT NULL,                                   -- ISO 8601 mit Zeitzone
            all_day     INTEGER NOT NULL DEFAULT 0,
            title       TEXT NOT NULL DEFAULT '',
            location    TEXT NOT NULL DEFAULT '',
            sent_at     TEXT,                                            -- gesendet für diesen Beginn
            PRIMARY KEY (event_id, profile_id)
        );

        -- Morgen-Briefing je Elternteil (Briefing.php)
        CREATE TABLE IF NOT EXISTS briefings (
            profile_id  INTEGER PRIMARY KEY REFERENCES profiles(id) ON DELETE CASCADE,
            enabled     INTEGER NOT NULL DEFAULT 0,
            time        TEXT NOT NULL,                 -- HH:MM, Ortszeit
            sent_on     TEXT                           -- JJJJ-MM-TT, zuletzt verschickt
        );

        -- Handy-Widget (Android-App „Familien-Widget“): je gekoppeltem Gerät ein Schlüssel, nur sein SHA-256.
        -- Das Widget darf damit nur die Wochenübersicht des Elternteils lesen.
        CREATE TABLE IF NOT EXISTS widget_tokens (
            id            INTEGER PRIMARY KEY,
            profile_id    INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            token_hash    TEXT NOT NULL UNIQUE,
            name          TEXT NOT NULL,
            created_at    INTEGER NOT NULL,
            last_used_at  INTEGER
        );

        -- Copilot (Copilot.php): je Elternteil ein Gespräch, nach einem Tag ohne neue Frage gelöscht
        CREATE TABLE IF NOT EXISTS copilot_chats (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            profile_id  INTEGER NOT NULL UNIQUE REFERENCES profiles(id) ON DELETE CASCADE,
            head        TEXT NOT NULL,                 -- JSON: Anweisungen und Werkzeuge, wie sie zu Beginn galten
            tokens      INTEGER NOT NULL DEFAULT 0,    -- Länge des Gesprächs bei der letzten Anfrage
            busy_until  INTEGER NOT NULL DEFAULT 0,    -- eine Anfrage läuft (Unix-Zeit)
            used_at     INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS copilot_messages (
            id        INTEGER PRIMARY KEY AUTOINCREMENT,
            chat_id   INTEGER NOT NULL REFERENCES copilot_chats(id) ON DELETE CASCADE,
            role      TEXT NOT NULL,                   -- user | assistant
            content   TEXT NOT NULL,                   -- JSON, wie an den Anbieter geschickt bzw. von dort bekommen
            question  TEXT                             -- getippte Frage; leer bei Antworten und nachgesehenen Daten
        );
        -- Angehängte Fotos und PDFs (Dateien in data/copilot/); ohne chat_id = hochgeladen, aber noch nicht abgeschickt
        CREATE TABLE IF NOT EXISTS copilot_files (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            chat_id     INTEGER REFERENCES copilot_chats(id) ON DELETE CASCADE,
            file        TEXT NOT NULL UNIQUE,
            name        TEXT NOT NULL,
            pdf         INTEGER NOT NULL DEFAULT 0,
            bytes       INTEGER NOT NULL,
            created_at  INTEGER NOT NULL
        );
        -- Vorschläge der KI: offen → gespeichert | verworfen | verfallen (unklar = beim Speichern abgebrochen)
        CREATE TABLE IF NOT EXISTS copilot_actions (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            chat_id     INTEGER NOT NULL REFERENCES copilot_chats(id) ON DELETE CASCADE,
            message_id  INTEGER NOT NULL,
            name        TEXT NOT NULL,                 -- Werkzeug aus CopilotTools
            input       TEXT NOT NULL,
            title       TEXT NOT NULL,
            lines       TEXT NOT NULL,                 -- JSON [[Bezeichnung, Wert]] für die Karte
            status      TEXT NOT NULL DEFAULT 'offen',
            reported    INTEGER NOT NULL DEFAULT 0     -- 1 = die KI weiß, was daraus geworden ist
        );
        -- Was die Kinder den Copilot gefragt haben, damit die Eltern es nachlesen können (7 Tage)
        CREATE TABLE IF NOT EXISTS copilot_kid_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            profile_id  INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
            asked_at    INTEGER NOT NULL,
            question    TEXT NOT NULL,
            answer      TEXT NOT NULL DEFAULT ''
        );
        -- Kosten je Monat (Millionstel US-Dollar), für das Monatslimit
        CREATE TABLE IF NOT EXISTS copilot_usage (
            month      TEXT NOT NULL,                  -- JJJJ-MM
            model      TEXT NOT NULL,
            requests   INTEGER NOT NULL DEFAULT 0,
            micro_usd  INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (month, model)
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
        // Beispiel-Vorlagen; die Einkaufsliste entsteht immer von selbst.
        'lists' => [
            ['name' => 'Packliste Urlaub', 'icon' => '🧳', 'template' => true, 'items' => [
                'Zahnbürsten', 'Schlafanzüge', 'Kuscheltiere', 'Sonnencreme', 'Ladekabel', 'Reiseapotheke', 'Snacks für die Fahrt',
            ]],
            ['name' => 'Schwimmtasche', 'icon' => '🏊', 'template' => true, 'items' => [
                'Badeanzug', 'Handtuch', 'Schwimmflügel', 'Duschgel', 'Haarbürste',
            ]],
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
        self::migrate($pdo);
        $pdo->exec(self::SCHEMA);
        self::ensureShoppingList($pdo);
        if ((int) $pdo->query('SELECT COUNT(*) FROM profiles')->fetchColumn() > 0) {
            return;
        }
        $seed = self::DEFAULT_SEED;
        if ($seedFile !== null && is_file($seedFile)) {
            $seed = json_decode((string) file_get_contents($seedFile), true, 16, JSON_THROW_ON_ERROR);
        }
        $pdo->beginTransaction();
        $insert = $pdo->prepare('INSERT INTO profiles (name, role, avatar, color, pin_hash, photo) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($seed['profiles'] ?? [] as $p) {
            $pin = isset($p['pin']) && $p['role'] === 'parent' ? self::hashPin((string) $p['pin']) : null;
            $photo = isset($p['photo']) ? self::photoName((string) $p['photo']) : null;
            $insert->execute([$p['name'], $p['role'], $p['avatar'] ?? '🙂', $p['color'] ?? '#4f7cff', $pin, $photo]);
        }
        $insert = $pdo->prepare('INSERT INTO budget_categories (name, monthly_limit_cents) VALUES (?, ?)');
        foreach ($seed['budget_categories'] ?? [] as $c) {
            $insert->execute([$c['name'], (int) $c['monthly_limit_cents']]);
        }
        $insertList = $pdo->prepare('INSERT INTO lists (name, icon, is_template) VALUES (?, ?, ?)');
        $insertItem = $pdo->prepare('INSERT INTO list_items (list_id, title) VALUES (?, ?)');
        foreach ($seed['lists'] ?? [] as $l) {
            $insertList->execute([$l['name'], $l['icon'] ?? '📝', (int) (bool) ($l['template'] ?? false)]);
            $listId = (int) $pdo->lastInsertId();
            foreach ($l['items'] ?? [] as $title) {
                $insertItem->execute([$listId, (string) $title]);
            }
        }
        $pdo->commit();
    }

    /** Id der Einkaufsliste (legt sie an, falls es sie noch nicht gibt). */
    public static function ensureShoppingList(PDO $pdo): int
    {
        $id = $pdo->query("SELECT id FROM lists WHERE kind = 'shopping'")->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $pdo->exec("INSERT INTO lists (name, icon, kind) VALUES ('Einkaufsliste', '🛒', 'shopping')");
        return (int) $pdo->lastInsertId();
    }

    /** Ältere Datenbanken auf den aktuellen Stand bringen (ohne Daten zu verlieren). */
    private static function migrate(PDO $pdo): void
    {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('profiles', $tables, true)) {
            $columns = array_column($pdo->query('PRAGMA table_info(profiles)')->fetchAll(), 'name');
            if (!in_array('photo', $columns, true)) {
                $pdo->exec('ALTER TABLE profiles ADD COLUMN photo TEXT');
            }
        }
        if (in_array('sessions', $tables, true)) {
            $columns = array_column($pdo->query('PRAGMA table_info(sessions)')->fetchAll(), 'name');
            if (!in_array('kitchen', $columns, true)) {
                $pdo->exec('ALTER TABLE sessions ADD COLUMN kitchen INTEGER NOT NULL DEFAULT 0');
            }
            if (!in_array('challenge', $columns, true)) {
                $pdo->exec('ALTER TABLE sessions ADD COLUMN challenge TEXT');
                $pdo->exec('ALTER TABLE sessions ADD COLUMN challenge_until INTEGER');
            }
        }
        if (in_array('app_events', $tables, true)
            && !in_array('source_key', array_column($pdo->query('PRAGMA table_info(app_events)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE app_events ADD COLUMN source_key TEXT');
        }
        if (in_array('expenses', $tables, true)
            && !in_array('tax', array_column($pdo->query('PRAGMA table_info(expenses)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE expenses ADD COLUMN tax INTEGER NOT NULL DEFAULT 0');
        }
        if (in_array('expenses', $tables, true)
            && !in_array('import_key', array_column($pdo->query('PRAGMA table_info(expenses)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE expenses ADD COLUMN import_key TEXT');
        }
        if (in_array('expenses', $tables, true)
            && !in_array('profile_ids', array_column($pdo->query('PRAGMA table_info(expenses)')->fetchAll(), 'name'), true)) {
            $pdo->exec("ALTER TABLE expenses ADD COLUMN profile_ids TEXT NOT NULL DEFAULT '[]'");
        }
        if (in_array('receipts', $tables, true)
            && !in_array('tax', array_column($pdo->query('PRAGMA table_info(receipts)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE receipts ADD COLUMN tax INTEGER NOT NULL DEFAULT 0');
        }
        foreach (['expenses' => ['tax_kind' => 'TEXT', 'tax_part_cents' => 'INTEGER'], 'event_tax' => ['tax_kind' => 'TEXT', 'description' => "TEXT NOT NULL DEFAULT ''"],
            'plan_items' => ['tax' => 'INTEGER NOT NULL DEFAULT 0', 'tax_kind' => 'TEXT', 'tax_parts' => 'TEXT']] as $t => $new) {
            $have = in_array($t, $tables, true) ? array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name') : null;
            foreach ($have === null ? [] : $new as $col => $type) {
                if (!in_array($col, $have, true)) {
                    $pdo->exec("ALTER TABLE $t ADD COLUMN $col $type");
                }
            }
        }
        foreach (['receipts', 'payslips', 'plan_exports'] as $t) {
            if (in_array($t, $tables, true)
                && !in_array('archived_at', array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name'), true)) {
                $pdo->exec("ALTER TABLE $t ADD COLUMN archived_at TEXT");
            }
        }
        if (in_array('wishes', $tables, true)) {
            // Seit Dezember 2026 gibt es Essenswünsche und Herzenswünsche: die Prüfung der Wunschart muss 'meal' und 'dream' kennen.
            // SQLite kann eine CHECK-Regel nicht ändern, also Tabelle neu anlegen und umkopieren.
            $sql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'wishes'")->fetchColumn();
            if (!str_contains($sql, "'dream'")) {
                $pdo->exec('PRAGMA foreign_keys = OFF');   // sonst würden Verweise aus app_events umgebogen
                $pdo->beginTransaction();
                $pdo->exec(str_replace(["kind IN ('shopping', 'event')", "kind IN ('shopping', 'event', 'meal')"], "kind IN ('shopping', 'event', 'meal', 'dream')",
                    preg_replace('/^CREATE TABLE "?wishes"?/', 'CREATE TABLE wishes_neu', $sql)));
                $pdo->exec('INSERT INTO wishes_neu SELECT * FROM wishes');
                $pdo->exec('DROP TABLE wishes');
                $pdo->exec('ALTER TABLE wishes_neu RENAME TO wishes');
                $pdo->commit();
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
        foreach (['work_years' => ['tax_class' => 'INTEGER NOT NULL DEFAULT 4', 'withheld_cents' => 'INTEGER', 'wage_cents' => 'INTEGER'],
            'payslips' => ['kind' => "TEXT NOT NULL DEFAULT 'nachweis'", 'tax_gross_cents' => 'INTEGER', 'tax_cents' => 'INTEGER', 'tax_gross_ytd_cents' => 'INTEGER', 'tax_ytd_cents' => 'INTEGER'],
            'business_trips' => ['reimbursed' => 'INTEGER NOT NULL DEFAULT 0'],
            'health_insurance' => ['bonus_cents' => 'INTEGER NOT NULL DEFAULT 0', 'letter_on' => 'TEXT', 'plans' => "TEXT NOT NULL DEFAULT '[]'"],
            'health_invoices' => ['kasse_cents' => 'INTEGER']] as $table => $columns) {
            $have = in_array($table, $tables, true) ? array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name') : array_keys($columns);
            foreach (array_diff_key($columns, array_flip($have)) as $col => $type) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$type}");
            }
        }
        if (in_array('loans', $tables, true)
            && !in_array('installments', array_column($pdo->query('PRAGMA table_info(loans)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE loans ADD COLUMN installments INTEGER');
        }
        if (in_array('loans', $tables, true)) {
            $have = array_column($pdo->query('PRAGMA table_info(loans)')->fetchAll(), 'name');
            foreach (['kind' => "TEXT NOT NULL DEFAULT 'kredit'", 'limit_cents' => 'INTEGER', 'rate_changes' => "TEXT NOT NULL DEFAULT '[]'",
                'payments' => "TEXT NOT NULL DEFAULT '{}'", 'settled' => "TEXT NOT NULL DEFAULT '{}'", 'paid_on' => "TEXT NOT NULL DEFAULT '{}'"] as $col => $type) {
                if (!in_array($col, $have, true)) {
                    $pdo->exec("ALTER TABLE loans ADD COLUMN {$col} {$type}");
                }
            }
        }
        if (in_array('loans', $tables, true)
            && !in_array('capitalize', array_column($pdo->query('PRAGMA table_info(loans)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE loans ADD COLUMN capitalize INTEGER NOT NULL DEFAULT 0');
        }
        if (in_array('plan_items', $tables, true)
            && !in_array('due_date', array_column($pdo->query('PRAGMA table_info(plan_items)')->fetchAll(), 'name'), true)) {
            $pdo->exec('ALTER TABLE plan_items ADD COLUMN due_date TEXT');
        }
        if (in_array('plan_items', $tables, true)) {
            // Seit Dezember 2026 gibt es den Rhythmus „alle 3 Jahre“ (jahr3): CHECK-Regel per Neuanlage erweitern
            $sql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'plan_items'")->fetchColumn();
            if (!str_contains($sql, "'jahr3'")) {
                $pdo->exec('PRAGMA foreign_keys = OFF');
                $pdo->beginTransaction();
                $pdo->exec(str_replace("'halbjahr', 'jahr')", "'halbjahr', 'jahr', 'jahr3')",
                    str_replace('CREATE TABLE plan_items', 'CREATE TABLE plan_items_neu', $sql)));
                $pdo->exec('INSERT INTO plan_items_neu SELECT * FROM plan_items');
                $pdo->exec('DROP TABLE plan_items');
                $pdo->exec('ALTER TABLE plan_items_neu RENAME TO plan_items');
                $pdo->commit();
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
        if (in_array('shopping_items', $tables, true)) {
            // Bis Dezember 2026 hatte die Einkaufsliste eine eigene Tabelle; jetzt ist sie eine der Listen.
            $pdo->beginTransaction();
            $pdo->exec(self::SCHEMA);
            $listId = self::ensureShoppingList($pdo);
            $pdo->prepare('INSERT INTO list_items (list_id, title, quantity, done, added_by, created_at, done_at)
                SELECT ?, title, quantity, done, added_by, created_at, done_at FROM shopping_items ORDER BY id')
                ->execute([$listId]);
            $pdo->exec('DROP TABLE shopping_items');
            $pdo->commit();
        }
    }

    /** Nur ein schlichter Dateiname (kein Pfad), Endung jpg, png, webp oder svg (gezeichneter Avatar). */
    public static function photoName(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,80}\.(jpe?g|png|webp|svg)$/i', $name)) {
            throw new \InvalidArgumentException("Ungültiger Bild-Dateiname: $name");
        }
        return $name;
    }

    public static function hashPin(string $pin): string
    {
        if (!preg_match('/^\d{4,8}$/', $pin)) {
            throw new \InvalidArgumentException('Die PIN muss aus 4 bis 8 Ziffern bestehen.');
        }
        return password_hash($pin, PASSWORD_DEFAULT);
    }
}
