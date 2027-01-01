<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Werkzeuge des Copiloten (Copilot.php): was die KI in der App nachsehen und vorschlagen darf.
 *
 * Nachsehen: Die Zahlen kommen aus denselben Rechenfunktionen wie die Ansichten der App, die KI rechnet nicht selbst.
 * Vorschlagen: Die Eingaben werden geprüft und probeweise ausgeführt, aber nicht gespeichert. Gespeichert wird erst in save(),
 * wenn ein Elternteil die Karte bestätigt hat.
 */
final class CopilotTools implements CopilotToolset
{
    private const MAX_ROWS = 150;
    private const MAX_MONTHS = 60;
    private const INTERVALS = ['monat' => 'monatlich', 'quartal' => 'vierteljährlich', 'halbjahr' => 'halbjährlich', 'jahr' => 'jährlich', 'jahr3' => 'alle 3 Jahre'];
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    /** Was die App anzeigt, während die KI nachsieht */
    public const LABELS = [
        'schulden' => 'Schulden', 'budget_monate' => 'Budgetplanung', 'fixkosten' => 'Fixkosten und feste Einnahmen', 'gehaelter' => 'Einnahmen',
        'ausgaben' => 'Ausgaben', 'termine' => 'Kalender', 'listen' => 'Listen', 'essensplan' => 'Essensplan', 'gesundheit' => 'Gesundheit',
        'steuer' => 'Steuererklärung', 'einkaeufe' => 'Kassenbons', 'rechnen' => 'Taschenrechner',
    ];

    /** Einstellung → [Name, Wert der KI → [Wert der App, Anzeige]] */
    private const SETTINGS = [
        'kalender_grundansicht' => ['Grundansicht des Kalenders', ['automatisch' => ['', 'Automatisch'], 'liste' => ['list', 'Tage untereinander'], 'tag' => ['day', 'Tag mit Stunden'],
            'mehrere_tage' => ['days', 'Mehrere Tage mit Stunden'], 'woche_mit_stunden' => ['weekhours', 'Woche mit Stunden'], 'woche' => ['week', 'Woche'], 'monat' => ['month', 'Monat'],
            'monat_mit_tag' => ['monthday', 'Monat, Tag darunter'], 'monat_kompakt' => ['compact', 'Monat, kompakt'], 'geburtstage' => ['birthdays', 'Geburtstagskalender']]],
        'design' => ['Design', ['dunkel' => ['dark', 'Dunkel'], 'hell' => ['light', 'Hell']]],
        'kueche_pin_bei_wuenschen' => ['PIN am Küchen-Display bei Wünschen', ['an' => [true, 'Eingeschaltet'], 'aus' => [false, 'Ausgeschaltet']]],
        'copilot_kinder' => ['Copilot in der Kinder-Ansicht', ['an' => [true, 'Eingeschaltet'], 'aus' => [false, 'Ausgeschaltet']]],
    ];

    private const LOANS = ['kredit' => 'Kredit', 'karte' => 'Kreditkarte', 'dispo' => 'Dispo'];

    /** @var array<int,string>|null */
    private ?array $names = null;

    /**
     * @param \Closure(DateTimeImmutable,DateTimeImmutable):list<Event> $events Termine eines Zeitraums
     * @param \Closure(string,string,array<string,mixed>):array<string,mixed> $call Aufruf der App wie von der Oberfläche aus (Methode, Pfad, Inhalt)
     * @param \Closure(array<string,mixed>):array<string,mixed> $checkEvent prüft die Felder eines Termins, ohne zu speichern
     * @param \Closure(int,string):array<string,mixed> $storeReceipt Beleg (Foto oder PDF) zu einer Ausgabe ablegen
     * @param \Closure(array<string,mixed>,?string,list<string>):array<string,mixed> $storePayslip Verdienstnachweis ablegen (Angaben, PDF oder Fotos)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly DateTimeImmutable $today,
        private readonly \Closure $events,
        private readonly \Closure $call,
        private readonly \Closure $checkEvent,
        private readonly CopilotFiles $files,
        private readonly \Closure $storeReceipt,
        private readonly \Closure $storePayslip,
    ) {
    }

    // --- Beschreibung für die KI -----------------------------------------------------------

    public static function system(): string
    {
        return Copilot::SYSTEM;
    }

    public static function effort(): string
    {
        return 'medium';
    }

    public static function labels(): array
    {
        return self::LABELS;
    }

    /** @return list<array<string,mixed>> */
    public static function definitions(): array
    {
        $day = fn (string $d) => ['type' => 'string', 'description' => "$d (JJJJ-MM-TT)"];
        $month = fn (string $d) => ['type' => 'string', 'description' => "$d (JJJJ-MM)"];
        $text = fn (string $d) => ['type' => 'string', 'description' => $d];
        $int = fn (string $d) => ['type' => 'integer', 'description' => $d];
        $euro = fn (string $d) => ['type' => 'number', 'description' => "$d in Euro, z. B. 22.39"];
        $persons = ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'IDs der Personen; leer oder weggelassen = ganze Familie'];
        $guesses = ['type' => 'array', 'items' => ['type' => 'string'],
            'description' => 'Was du selbst angenommen hast, weil es nicht gesagt wurde, je ein kurzer Satz. Steht auf der Karte zum Prüfen.'];
        $fileIds = fn (string $d) => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => "$d: Nummern der angehängten Dateien; mehrere Fotos desselben Blatts oder Dokuments zusammen"];
        $tool = fn (string $name, string $description, array $properties, array $required = []) => ['name' => $name, 'description' => $description,
            'input_schema' => ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'required' => $required, 'additionalProperties' => false]];

        return [
            $tool('schulden', 'Restschuld aller Kredite, Kreditkarten und Dispos an einem Tag (auch in der Zukunft), einzeln und als Summe, aus dem Tilgungsplan der App. '
                . 'Dazu Rate, Zins, Ende und Restzinsen je Kredit.', ['tag' => $day('Stichtag, Standard heute')]),
            $tool('budget_monate', 'Budgetplanung je Monat: Einnahmen, Ausgaben, Saldo, Kostenarten und Beträge je Person, auch für künftige Monate. Höchstens ' . self::MAX_MONTHS . ' Monate; Summen über den Zeitraum sind dabei.',
                ['von' => $month('erster Monat'), 'bis' => $month('letzter Monat'),
                    'umgelegt' => ['type' => 'boolean', 'description' => 'true = Beträge, die nicht monatlich abgebucht werden, gleichmäßig auf die Monate verteilen; Standard false']], ['von', 'bis']),
            $tool('fixkosten', 'Fixkosten und feste Einnahmen (z. B. Kindergeld) mit ID, Betrag, Rhythmus, Kostenart, Aufteilung, Laufzeit und geplanten Änderungen. Auch zum Prüfen, ob es eine Position schon gibt.',
                ['suche' => $text('nur Positionen, deren Name oder Kostenart das enthält')]),
            $tool('gehaelter', 'Gehalt der Eltern (brutto, netto) je Monat und Sondereinnahmen eines Jahres. quelle: erfasst = echt, simuliert = geplant.', ['jahr' => $int('Jahr')], ['jahr']),
            $tool('ausgaben', 'Erfasste Ausgaben eines Zeitraums: Summe, Summe je Kategorie und je Monat, dazu die einzelnen Einträge.',
                ['von' => $day('erster Tag'), 'bis' => $day('letzter Tag'), 'kategorie_id' => $int('nur diese Kategorie'), 'suche' => $text('nur Einträge, deren Beschreibung oder Kategorie das enthält'),
                    'person_id' => $int('nur Einträge, bei denen diese Person angehakt ist'),
                    'einzeln' => ['type' => 'boolean', 'description' => 'true = auch die einzelnen Einträge liefern; nur setzen, wenn sie für die Antwort nötig sind']], ['von', 'bis']),
            $tool('termine', 'Termine und Geburtstage im Familienkalender, höchstens 370 Tage auf einmal.',
                ['von' => $day('erster Tag'), 'bis' => $day('letzter Tag'), 'suche' => $text('nur Termine, deren Titel, Ort oder Notiz das enthält')], ['von', 'bis']),
            $tool('listen', 'Einkaufsliste und eigene Listen. Ohne liste_id die Übersicht, mit liste_id die Einträge.', ['liste_id' => $int('ID der Liste')]),
            $tool('essensplan', 'Essensplan der Familie und KiTa-Speiseplan der Kinder, höchstens 31 Tage.', ['von' => $day('erster Tag'), 'bis' => $day('letzter Tag')], ['von', 'bis']),
            $tool('gesundheit', 'Arzt- und Apothekenrechnungen eines Behandlungsjahres mit Erstattungen, eingereicht oder nicht, und die Angaben zur Krankenversicherung.',
                ['jahr' => $int('Jahr'), 'person_id' => $int('nur diese Person'),
                    'positionen' => ['type' => 'boolean', 'description' => 'true = auch die einzelnen Positionen der Rechnungen; nur setzen, wenn danach gefragt ist']], ['jahr']),
            $tool('steuer', 'Reiter „Steuererklärung“ eines Jahres: Summen je Steuerart, Arbeitstage, Dienstreisen, geschätzte Rückerstattung oder Nachzahlung, alle Einträge und was noch offen ist.', ['jahr' => $int('Jahr')], ['jahr']),
            $tool('einkaeufe', 'Was die Familie laut Kassenbons kauft: wie oft, wie viel, wie viel Geld insgesamt, zuletzt wann.', ['suche' => $text('nur Produkte, deren Name das enthält')]),
            $tool('rechnen', 'Taschenrechner für Zwischenrechnungen mit Zahlen aus den anderen Werkzeugen (+ - * / und Klammern, Punkt als Komma).', ['ausdruck' => $text('z. B. (1200.50 - 980) * 12')], ['ausdruck']),

            $tool('fixkosten_anlegen', 'Neue Fixkosten-Position oder feste Einnahme vorschlagen.',
                ['name' => $text('Bezeichnung, z. B. „Haftpflicht“'), 'betrag_euro' => $euro('Betrag je Abbuchung'),
                    'art' => ['type' => 'string', 'enum' => ['ausgabe', 'einnahme']],
                    'kostenart' => $text('eine der vorhandenen Kostenarten (nur bei Ausgaben)'),
                    'rhythmus' => ['type' => 'string', 'enum' => array_keys(self::INTERVALS)],
                    'ab_monat' => $month('erster Monat'), 'bis_monat' => $month('letzter Monat, weglassen = unbefristet'),
                    'abbuchung_am' => $day('nur bei Rhythmus ungleich monat: Tag einer Abbuchung; ohne ihn verteilt die App den Betrag gleichmäßig auf die Monate'),
                    'aufteilung' => ['type' => 'string', 'enum' => ['alle', 'erwachsene', 'auswahl'], 'description' => 'gleich auf alle, nur auf die Eltern oder auf die Personen in personen'],
                    'personen' => $persons, 'notiz' => $text('optional'), 'annahmen' => $guesses],
                ['name', 'betrag_euro', 'art', 'rhythmus', 'ab_monat', 'aufteilung']),
            $tool('fixkosten_betrag_aendern', 'Neuen Betrag einer bestehenden Position ab einem Datum vorschlagen; davor gilt der alte Betrag weiter.',
                ['id' => $int('ID aus fixkosten'), 'ab' => $day('gilt ab dem Monat dieses Tages'), 'betrag_euro' => $euro('neuer Betrag'),
                    'betraege_je_person' => ['type' => 'array', 'description' => 'nur bei Aufteilung „person“, statt betrag_euro: alle Personen mit Betrag',
                        'items' => ['type' => 'object', 'properties' => ['person_id' => $int('ID'), 'betrag_euro' => $euro('Betrag')], 'required' => ['person_id', 'betrag_euro'], 'additionalProperties' => false]],
                    'annahmen' => $guesses], ['id', 'ab']),
            $tool('fixkosten_aendern', 'Name, Kostenart, Laufzeit oder Notiz einer bestehenden Position ändern, z. B. sie zu einem Monat enden lassen. Für den Betrag gibt es fixkosten_betrag_aendern.',
                ['id' => $int('ID aus fixkosten'), 'name' => $text('neuer Name'), 'kostenart' => $text('eine der vorhandenen Kostenarten'), 'ab_monat' => $month('erster Monat'),
                    'bis_monat' => $month('letzter Monat, in dem sie noch zählt'), 'notiz' => $text('neue Notiz'), 'annahmen' => $guesses], ['id']),
            $tool('sondereinnahme_anlegen', 'Einmalige Einnahme vorschlagen (z. B. Bonus, Steuererstattung).',
                ['name' => $text('Bezeichnung'), 'betrag_euro' => $euro('Betrag'), 'tag' => $day('Tag des Eingangs'), 'person_id' => $int('Person; weglassen = beide Eltern'), 'annahmen' => $guesses], ['name', 'betrag_euro', 'tag']),
            $tool('kredit_anlegen', 'Neuen Kredit, neue Kreditkarte oder neuen Dispo im Reiter „Schulden“ vorschlagen. Die Rate erscheint danach von selbst in den Fixkosten, dort nichts extra anlegen.',
                ['name' => $text('Bezeichnung'), 'art' => ['type' => 'string', 'enum' => array_keys(self::LOANS)], 'summe_euro' => $euro('ursprüngliche Kreditsumme; bei Karte und Dispo der Stand am Tag ausgezahlt_am'),
                    'zins_prozent' => ['type' => 'number', 'description' => 'Sollzins im Jahr, 0 bis 30'], 'ausgezahlt_am' => $day('Tag der Auszahlung; bei Karte und Dispo Tag des Stands'),
                    'erste_rate_am' => $day('Tag der ersten Rate, danach monatlich; weglassen = einen Monat nach der Auszahlung'),
                    'monatsrate_euro' => $euro('Monatsrate; bei Karte und Dispo der übliche Rückzahlungsbetrag, darf fehlen'), 'laufzeit_monate' => $int('Anzahl der Raten; reicht beim Kredit statt der Monatsrate'),
                    'restschuld_euro' => $euro('Restschuld laut Bank, nur zusammen mit restschuld_am'), 'restschuld_am' => $day('Tag dieses Stands, ab dem weitergerechnet wird'),
                    'rahmen_euro' => $euro('Kreditrahmen bei Karte und Dispo'), 'person_id' => $int('wem er gehört; weglassen = beide Eltern'), 'notiz' => $text('optional'), 'annahmen' => $guesses],
                ['name', 'art', 'summe_euro', 'zins_prozent', 'ausgezahlt_am']),
            $tool('kredit_aendern', 'Bestehenden Kredit, Karte oder Dispo ändern; nur angegebene Felder ändern sich. Achtung: Eine neue Monatsrate gilt im ganzen Tilgungsplan auch rückwirkend. Soll sie erst ab einem Datum gelten, '
                . 'vorher die Restschuld laut Bank zu diesem Datum erfragen und als neuer_stand mit angeben.',
                ['id' => $int('ID aus schulden'), 'name' => $text('neuer Name'), 'monatsrate_euro' => $euro('neue Monatsrate'),
                    'zinsaenderung' => ['type' => 'object', 'description' => 'neuer Zins ab einem Tag', 'properties' => ['ab' => $day('gilt ab'), 'zins_prozent' => ['type' => 'number', 'description' => 'neuer Sollzins im Jahr']], 'required' => ['ab', 'zins_prozent'], 'additionalProperties' => false],
                    'sondertilgung' => ['type' => 'object', 'description' => 'zusätzliche einmalige Tilgung', 'properties' => ['tag' => $day('Tag der Zahlung'), 'betrag_euro' => $euro('Betrag')], 'required' => ['tag', 'betrag_euro'], 'additionalProperties' => false],
                    'neuer_stand' => ['type' => 'object', 'description' => 'Restschuld laut Bank oder Konto; ab dem Tag wird von dort weitergerechnet', 'properties' => ['tag' => $day('Tag des Stands'), 'betrag_euro' => $euro('Restschuld, 0 erlaubt')], 'required' => ['tag', 'betrag_euro'], 'additionalProperties' => false],
                    'rahmen_euro' => $euro('neuer Kreditrahmen (Karte, Dispo)'), 'notiz' => $text('neue Notiz'), 'annahmen' => $guesses], ['id']),
            $tool('kredit_rueckzahlung_eintragen', 'Was in einem Monat tatsächlich zurückgezahlt wurde, statt der üblichen Monatsrate. Vor allem für Kreditkarte und Dispo; für zusätzliche Tilgungen eines Kredits gibt es kredit_aendern.',
                ['id' => $int('ID aus schulden'), 'monat' => $month('Monat der Rückzahlung'), 'betrag_euro' => $euro('zurückgezahlter Betrag, 0 erlaubt'),
                    'ausgeglichen' => ['type' => 'boolean', 'description' => 'true statt betrag_euro: Karte oder Dispo wurde in diesem Monat ganz ausgeglichen (nur dieser oder frühere Monate)'], 'annahmen' => $guesses], ['id', 'monat']),
            $tool('gehalt_eintragen', 'Gehalt eines Elternteils für einen Monat oder mehrere gleiche Monate vorschlagen. Netto ist der Auszahlungsbetrag. Schon Erfasstes in diesen Monaten wird ersetzt. Bonus und Ähnliches gehört in sondereinnahme_anlegen.',
                ['person_id' => $int('Elternteil'), 'monat' => $month('erster Monat'), 'bis_monat' => $month('letzter Monat, höchstens 12 Monate; weglassen = nur ein Monat'),
                    'brutto_euro' => $euro('Brutto im Monat'), 'netto_euro' => $euro('Auszahlungsbetrag im Monat'), 'nachweis_dateien' => $fileIds('Verdienstnachweis dieses einen Monats'),
                    'steuerbrutto_euro' => $euro('nur mit Nachweis: Steuerbrutto des Monats, falls es dort steht'), 'lohnsteuer_euro' => $euro('nur mit Nachweis: Lohnsteuer des Monats'),
                    'steuerbrutto_jahr_euro' => $euro('nur mit Nachweis: aufgelaufenes Steuerbrutto im Jahr'), 'lohnsteuer_jahr_euro' => $euro('nur mit Nachweis: aufgelaufene Lohnsteuer im Jahr'), 'notiz' => $text('optional'), 'annahmen' => $guesses], ['person_id', 'monat']),
            $tool('erstattung_eintragen', 'Bei einer Arzt- oder Apothekenrechnung eintragen, was die Versicherung erstattet hat oder dass sie eingereicht wurde. Die Rechnung muss schon als Ausgabe erfasst sein. Steuererstattungen gehören in sondereinnahme_anlegen.',
                ['id' => $int('ID der Rechnung aus gesundheit'), 'erstattet_euro' => $euro('Summe aller Erstattungen zu dieser Rechnung, 0 = abgelehnt'), 'eingereicht' => ['type' => 'boolean', 'description' => 'eingereicht, aber noch keine Antwort'],
                    'behandelt_am' => $day('Behandlungsdatum, falls es fehlt oder falsch ist'), 'annahmen' => $guesses], ['id']),
            $tool('ausgabe_anlegen', 'Einmalige Ausgabe im Bereich „Ausgaben“ vorschlagen.',
                ['beschreibung' => $text('wofür oder wo'), 'betrag_euro' => $euro('Betrag'), 'kategorie_id' => $int('ID der Ausgaben-Kategorie'), 'tag' => $day('Tag des Kaufs'), 'personen' => $persons, 'beleg_dateien' => $fileIds('Beleg zu dieser Ausgabe'), 'annahmen' => $guesses],
                ['beschreibung', 'betrag_euro', 'kategorie_id', 'tag']),
            $tool('termin_anlegen', 'Neuen Termin im Familienkalender vorschlagen.',
                ['titel' => $text('kurzer Titel'), 'tag' => $day('erster Tag'), 'uhrzeit' => $text('HH:MM; weglassen = ganztägig'), 'ende' => $text('Uhrzeit des Endes HH:MM; weglassen = eine Stunde'),
                    'letzter_tag' => $day('nur bei mehrtägigen Terminen'), 'personen' => $persons, 'ort' => $text('optional'), 'notiz' => $text('optional'), 'annahmen' => $guesses], ['titel', 'tag']),
            $tool('termin_aendern', 'Bestehenden Termin ändern oder verschieben; nur angegebene Felder ändern sich, bei Serien nur dieses eine Mal.',
                ['id' => $text('ID aus termine'), 'bisheriger_tag' => $day('Tag, an dem der Termin jetzt beginnt'), 'titel' => $text('neuer Titel'), 'tag' => $day('neuer erster Tag'), 'uhrzeit' => $text('neue Uhrzeit HH:MM'),
                    'ende' => $text('neue Uhrzeit des Endes HH:MM; weglassen = Dauer bleibt'), 'ort' => $text('neuer Ort'), 'annahmen' => $guesses], ['id', 'bisheriger_tag']),
            $tool('listeneintraege_anlegen', 'Einträge auf die Einkaufsliste oder eine eigene Liste vorschlagen.',
                ['liste_id' => $int('ID der Liste'), 'eintraege' => ['type' => 'array', 'items' => ['type' => 'object',
                    'properties' => ['titel' => $text('was'), 'menge' => $text('optional, z. B. „2 Stück“')], 'required' => ['titel'], 'additionalProperties' => false]], 'annahmen' => $guesses], ['liste_id', 'eintraege']),
            $tool('essen_eintragen', 'Essen im Essensplan vorschlagen.',
                ['tag' => $day('Tag'), 'mahlzeit' => ['type' => 'string', 'enum' => ['mittag', 'abend']], 'gericht' => $text('was es gibt'), 'notiz' => $text('optional'), 'annahmen' => $guesses], ['tag', 'mahlzeit', 'gericht']),
            $tool('einstellung_aendern', 'Eine Einstellung der App ändern. kalender_grundansicht und design gelten je Elternteil (personen, sonst leer lassen), der Rest für die ganze Familie. Werte: '
                . implode('; ', array_map(fn ($k, $s) => "$k: " . implode(', ', array_map(fn ($v, $x) => is_bool($x[0]) ? $v : "$v ({$x[1]})", array_keys($s[1]), $s[1])), array_keys(self::SETTINGS), self::SETTINGS)) . '.',
                ['einstellung' => ['type' => 'string', 'enum' => array_keys(self::SETTINGS)], 'wert' => $text('einer der Werte'),
                    'personen' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'IDs der Eltern, für die es gelten soll; „für mich“ = wer fragt'], 'annahmen' => $guesses], ['einstellung', 'wert']),
        ];
    }

    /** Verändert das Werkzeug etwas (braucht also die Bestätigung)? */
    public static function writes(string $name): bool
    {
        return in_array($name, ['fixkosten_anlegen', 'fixkosten_betrag_aendern', 'fixkosten_aendern', 'sondereinnahme_anlegen', 'ausgabe_anlegen',
            'kredit_anlegen', 'kredit_aendern', 'kredit_rueckzahlung_eintragen', 'gehalt_eintragen', 'erstattung_eintragen',
            'termin_anlegen', 'termin_aendern', 'listeneintraege_anlegen', 'essen_eintragen', 'einstellung_aendern'], true);
    }

    /** Personen und Kategorien, damit die KI Namen den IDs zuordnen kann. Steht in der ersten Frage eines Gesprächs. */
    public function facts(string $me): string
    {
        $list = fn (string $sql) => implode(', ', array_map(fn ($r) => "{$r['name']} (ID {$r['id']})", $this->pdo->query($sql)->fetchAll()));
        $p = new Planning($this->pdo, $this->today);
        return "Es fragt: $me\n"
            . 'Eltern: ' . $list("SELECT id, name FROM profiles WHERE role = 'parent' ORDER BY id") . "\n"
            . 'Kinder: ' . $list("SELECT id, name FROM profiles WHERE role = 'child' ORDER BY id") . "\n"
            . 'Kostenarten der Fixkosten: ' . implode(', ', array_column($p->categories(), 'name')) . "\n"
            . 'Ausgaben-Kategorien: ' . $list('SELECT id, name FROM budget_categories ORDER BY name') . "\n"
            . 'Listen: ' . $list('SELECT id, name FROM lists WHERE is_template = 0 ORDER BY id');
    }

    // --- Nachsehen ---------------------------------------------------------------------------

    /** @param array<string,mixed> $in @return array<string,mixed> */
    public function read(string $name, array $in): array
    {
        return match ($name) {
            'schulden' => $this->debts($in),
            'budget_monate' => $this->months($in),
            'fixkosten' => $this->fixed($in),
            'gehaelter' => $this->salaries($in),
            'ausgaben' => $this->expenses($in),
            'termine' => $this->calendar($in),
            'listen' => $this->lists($in),
            'essensplan' => $this->meals($in),
            'gesundheit' => $this->health($in),
            'steuer' => $this->tax($in),
            'einkaeufe' => $this->purchases($in),
            'rechnen' => ['ergebnis' => self::calculate((string) ($in['ausdruck'] ?? ''))],
            default => throw new HttpError(400, "Unbekanntes Werkzeug $name"),
        };
    }

    private function planning(): Planning
    {
        return new Planning($this->pdo, $this->today);
    }

    private function debts(array $in): array
    {
        $day = self::day($in, 'tag', $this->today->format('Y-m-d'));
        if ($day < $this->today->modify('-15 years')->format('Y-m-d') || $day > $this->today->modify('+60 years')->format('Y-m-d')) {
            throw new HttpError(400, 'tag liegt zu weit weg');
        }
        $p = $this->planning();
        $sum = 0;
        $open = [];
        $out = [];
        foreach ($p->loans() as $l) {
            $cents = $p->balanceAt($l, $day);
            $sum += $cents;
            // Rate deckt die Zinsen nicht oder Rückzahlung offen: ab da gibt es keinen Tilgungsplan mehr
            $end = $l['schedule'][count($l['schedule']) - 1]['date'];
            $unsure = $l['never_ends'] && $day > $end;
            if ($unsure) {
                $open[] = $l['name'];
            }
            $out[] = array_filter(['id' => $l['id'], 'name' => $l['name'], 'art' => $l['kind'], 'rahmen_euro' => $l['limit_cents'] === null ? null : $l['limit_cents'] / 100, 'person' => $l['profile_id'] !== null ? $this->name($l['profile_id']) : null,
                'restschuld_am_stichtag_euro' => $cents / 100, 'restschuld_heute_euro' => $l['today_balance_cents'] / 100,
                'ausgezahlt_am' => $l['start_date'], 'monatsrate_euro' => $l['payment_cents'] / 100, 'zins_prozent' => $l['rate_now_percent'],
                'abbezahlt_am' => $l['payoff_date'], 'noch_zu_zahlende_zinsen_euro' => $l['never_ends'] ? null : $l['interest_left_cents'] / 100,
                'plan_reicht_nur_bis' => $unsure ? $end : null], fn ($v) => $v !== null);
        }
        return ['stichtag' => $day, 'summe_euro' => $sum / 100, 'schulden' => $out,
            'hinweis' => 'Restschuld nach allen bis einschließlich Stichtag fälligen Raten, ohne die seit der letzten Rate aufgelaufenen Zinsen; Raten und Zinsen wie heute eingetragen.'
                . ($open ? ' Unsicher bei ' . implode(', ', $open) . ': Dafür gibt es keinen vollständigen Rückzahlungsplan, gezählt ist der letzte bekannte Stand.' : '')];
    }

    private function months(array $in): array
    {
        [$from, $to] = [self::ym($in, 'von'), self::ym($in, 'bis')];
        $n = ((int) substr($to, 0, 4) - (int) substr($from, 0, 4)) * 12 + (int) substr($to, 5) - (int) substr($from, 5) + 1;
        if ($n < 1 || $n > self::MAX_MONTHS) {
            throw new HttpError(400, 'von muss vor bis liegen, höchstens ' . self::MAX_MONTHS . ' Monate');
        }
        $p = $this->planning();
        $p->loans();   // gleicht die Kreditraten in den Fixkosten an
        $p->mergeExpenseItems();
        $p->spread = !empty($in['umgelegt']);
        $items = $p->items();
        $months = [];
        $sum = ['einnahmen_euro' => 0, 'ausgaben_euro' => 0, 'saldo_euro' => 0];
        $kinds = [];
        for ($i = 0, $d = new DateTimeImmutable("$from-01"); $i < $n; $i++, $d = $d->modify('+1 month')) {
            $m = $p->month($d->format('Y-m'), $items);
            $row = ['monat' => $m['month'], 'einnahmen_euro' => $m['income_cents'] / 100, 'ausgaben_euro' => $m['expense_cents'] / 100, 'saldo_euro' => $m['saldo_cents'] / 100];
            $sum['einnahmen_euro'] += $m['income_cents'];
            $sum['ausgaben_euro'] += $m['expense_cents'];
            $sum['saldo_euro'] += $m['saldo_cents'];
            foreach ($m['categories'] as $k => $c) {
                $kinds[$k] = ($kinds[$k] ?? 0) + $c;
            }
            if ($n <= 12) {
                $row['kostenarten_euro'] = array_map(fn ($c) => $c / 100, $m['categories']);
                foreach ($m['persons'] as $pid => $x) {
                    $row['personen'][$this->name((int) $pid)] = ['einnahmen_euro' => $x['income_cents'] / 100, 'ausgaben_euro' => $x['expense_cents'] / 100];
                }
            }
            $months[] = $row;
        }
        return ['summe' => array_map(fn ($c) => $c / 100, $sum), 'summe_kostenarten_euro' => array_map(fn ($c) => $c / 100, $kinds), 'monate' => $months,
            'hinweis' => 'Vergangene Monate mit den erfassten Ausgaben, künftige nach Plan. Im laufenden Monat zählen die Ausgaben mindestens in Höhe des Plans.'];
    }

    private function fixed(array $in): array
    {
        $p = $this->planning();
        $p->loans();
        $now = $this->today->format('Y-m');
        $out = [];
        foreach ($p->items() as $i) {
            if (!self::matches($in, $i['name'], $i['category'])) {
                continue;
            }
            $e = Planning::effective($i, $now);
            $by = fn (array $amounts) => array_combine(array_map(fn ($pid) => $this->name((int) $pid), array_keys($amounts)), array_map(fn ($c) => $c / 100, $amounts));
            $perPerson = in_array($i['split'], ['person', 'ausgaben'], true);
            $out[] = array_filter(['id' => $i['id'], 'name' => $i['name'], 'art' => $i['kind'] === 'income' ? 'einnahme' : 'ausgabe', 'kostenart' => $i['category'],
                'rhythmus' => $i['interval'], 'betrag_heute_euro' => $perPerson ? null : $e['amount_cents'] / 100, 'betrag_je_person_euro' => $perPerson ? $by($e['amounts']) : null,
                'aufteilung' => $i['split'], 'personen' => $i['split'] === 'auswahl' ? array_map(fn ($pid) => $this->name($pid), $i['persons']) : null,
                'ab_monat' => $i['from_month'], 'bis_monat' => $i['to_month'], 'abbuchung_am' => $i['due_date'], 'notiz' => $i['note'] ?: null,
                'aenderungen' => array_map(fn ($c) => ['ab' => $c['valid_from']] + ($perPerson ? ['betrag_je_person_euro' => $by($c['amounts'])] : ['betrag_euro' => $c['amount_cents'] / 100]), $i['changes']) ?: null,
                'steuererklaerung' => $i['tax'] ?: null,
                'aenderbar' => $i['loan_id'] !== null ? 'nein, kommt aus dem Reiter Schulden' : ($i['split'] === 'ausgaben' ? 'nein, sammelt die erfassten Ausgaben' : null)], fn ($v) => $v !== null);
        }
        return ['positionen' => $out];
    }

    private function salaries(array $in): array
    {
        $year = $this->yearOf($in);
        $p = $this->planning();
        $out = [];
        foreach ($p->profiles() as $x) {
            if ($x['role'] !== 'parent') {
                continue;
            }
            $sum = ['brutto_euro' => 0, 'netto_euro' => 0];
            $list = [];
            for ($m = 1; $m <= 12; $m++) {
                $s = $p->salary((int) $x['id'], sprintf('%04d-%02d', $year, $m));
                $sum['brutto_euro'] += $s['gross_cents'];
                $sum['netto_euro'] += $s['net_cents'];
                $list[] = ['monat' => $s['month'], 'brutto_euro' => $s['gross_cents'] / 100, 'netto_euro' => $s['net_cents'] / 100, 'quelle' => $s['source']];
            }
            $out[] = ['person_id' => (int) $x['id'], 'person' => $x['name'], 'jahressumme' => array_map(fn ($c) => $c / 100, $sum), 'monate' => $list];
        }
        return ['gehaelter' => $out, 'sondereinnahmen' => array_map(fn ($x) => ['tag' => $x['received_on'], 'name' => $x['description'], 'betrag_euro' => $x['amount_cents'] / 100,
            'person' => $x['profile_id'] !== null ? $this->name($x['profile_id']) : 'beide Eltern'], $p->extraIncome($year))];
    }

    private function expenses(array $in): array
    {
        [$from, $to] = [self::day($in, 'von'), self::day($in, 'bis')];
        $stmt = $this->pdo->prepare('SELECT e.*, c.name AS category FROM expenses e JOIN budget_categories c ON c.id = e.category_id
            WHERE e.spent_on BETWEEN ? AND ? ORDER BY e.spent_on DESC, e.id DESC');
        $stmt->execute([$from, $to]);
        $sum = $count = 0;
        $byCategory = $byMonth = $list = [];
        foreach ($stmt->fetchAll() as $e) {
            $ids = array_map('intval', json_decode((string) $e['profile_ids'], true) ?: []);
            if (isset($in['kategorie_id']) && (int) $in['kategorie_id'] !== (int) $e['category_id']
                || isset($in['person_id']) && !in_array((int) $in['person_id'], $ids, true)
                || !self::matches($in, $e['description'], $e['category'])) {
                continue;
            }
            $count++;
            $sum += (int) $e['amount_cents'];
            $byCategory[$e['category']] = ($byCategory[$e['category']] ?? 0) + (int) $e['amount_cents'];
            $byMonth[substr($e['spent_on'], 0, 7)] = ($byMonth[substr($e['spent_on'], 0, 7)] ?? 0) + (int) $e['amount_cents'];
            if (!empty($in['einzeln']) && count($list) < self::MAX_ROWS) {
                $list[] = ['tag' => $e['spent_on'], 'beschreibung' => $e['description'], 'kategorie' => $e['category'], 'betrag_euro' => (int) $e['amount_cents'] / 100,
                    'fuer' => $ids ? array_map(fn ($i) => $this->name($i), $ids) : 'ganze Familie'];
            }
        }
        arsort($byCategory);
        ksort($byMonth);
        $first = $this->pdo->query('SELECT MIN(spent_on) FROM expenses')->fetchColumn();
        return ['summe_euro' => $sum / 100, 'anzahl' => $count, 'je_kategorie_euro' => array_map(fn ($c) => $c / 100, $byCategory), 'je_monat_euro' => array_map(fn ($c) => $c / 100, $byMonth),
            'erste_erfasste_ausgabe' => $first ?: null] + (!empty($in['einzeln']) ? ['eintraege' => $list] + self::cut($count, count($list)) : []);
    }

    private function calendar(array $in): array
    {
        [$from, $to] = [self::day($in, 'von'), self::day($in, 'bis')];
        if ($to < $from || Planning::days($from, $to) > 370) {
            throw new HttpError(400, 'von muss vor bis liegen, höchstens 370 Tage');
        }
        $notes = array_column($this->pdo->query('SELECT * FROM event_notes')->fetchAll(), null, 'event_id');
        $out = [];
        $count = 0;
        foreach ($this->eventsBetween($from, $to) as $e) {
            $n = $notes[$e->id] ?? ['note' => '', 'bring' => '', 'pickup' => ''];
            if (!self::matches($in, $e->title, $e->location, $e->description, $n['note'])) {
                continue;
            }
            if (++$count > self::MAX_ROWS) {
                continue;
            }
            $b = $this->eventBody($e);
            $last = $e->start->setTimezone($this->today->getTimezone())->modify("+{$b['extra_days']} day")->format('Y-m-d');
            $out[] = array_filter(['id' => $e->id, 'titel' => $e->title, 'tag' => $b['date'], 'letzter_tag' => $last !== $b['date'] ? $last : '', 'uhrzeit' => $b['time'], 'ende' => $b['end_time'],
                'ganztaegig' => $e->allDay, 'fuer' => $e->profileIds ? array_map(fn ($i) => $this->name($i), $e->profileIds) : 'ganze Familie', 'ort' => $e->location, 'beschreibung' => $e->description,
                'notiz' => $n['note'], 'mitnehmen' => $n['bring'], 'bringen_holen' => $n['pickup'], 'aenderbar' => $e->editable ? '' : 'nein'], fn ($v) => $v !== '' && $v !== false);
        }
        return ['termine' => $out] + self::cut($count, count($out));
    }

    private function lists(array $in): array
    {
        $l = new Lists($this->pdo);
        if (!isset($in['liste_id'])) {
            return ['listen' => array_map(fn ($x) => ['id' => $x['id'], 'name' => $x['name'], 'offen' => $x['open_count'], 'gesamt' => $x['total_count']], $l->all())];
        }
        $x = $l->get((int) $in['liste_id']);
        return ['name' => $x['name'], 'eintraege' => array_map(fn ($i) => array_filter(['titel' => $i['title'], 'menge' => $i['quantity'], 'erledigt' => (bool) $i['done']]), array_slice($x['items'], 0, self::MAX_ROWS))]
            + self::cut(count($x['items']), min(count($x['items']), self::MAX_ROWS));
    }

    private function meals(array $in): array
    {
        [$from, $to] = [self::day($in, 'von'), self::day($in, 'bis')];
        $days = Planning::days($from, $to) + 1;
        if ($days < 1 || $days > 31) {
            throw new HttpError(400, 'von muss vor bis liegen, höchstens 31 Tage');
        }
        $stmt = $this->pdo->prepare("SELECT day, slot, title, note FROM meals WHERE day BETWEEN ? AND ? ORDER BY day, slot = 'abend', id");
        $stmt->execute([$from, $to]);
        $kita = $this->pdo->prepare('SELECT * FROM kita_days WHERE day BETWEEN ? AND ? ORDER BY day, profile_id');
        $kita->execute([$from, $to]);
        return ['essensplan' => array_map(fn ($m) => array_filter(['tag' => $m['day'], 'mahlzeit' => $m['slot'], 'gericht' => $m['title'], 'notiz' => $m['note']]), $stmt->fetchAll()),
            'kita' => array_map(fn ($k) => ['tag' => $k['day'], 'kind' => $this->name((int) $k['profile_id']), 'gerichte' => json_decode((string) $k['dishes'], true), 'notiz' => $k['note']], $kita->fetchAll())];
    }

    private function health(array $in): array
    {
        $year = $this->yearOf($in);
        $o = (new Health($this->pdo))->overview($year);
        $only = isset($in['person_id']) ? (int) $in['person_id'] : null;
        $sum = ['rechnungen' => 0, 'erstattet' => 0, 'eingereicht_ohne_antwort' => 0, 'nicht_eingereicht' => 0];
        $list = [];
        foreach ($o['invoices'] as $i) {
            if ($only !== null && !in_array($only, $i['profile_ids'], true)) {
                continue;
            }
            $sum['rechnungen'] += $i['cents'];
            $sum['erstattet'] += $i['refund_cents'] ?? 0;
            $sum['eingereicht_ohne_antwort'] += $i['submitted'] && $i['refund_cents'] === null ? $i['cents'] : 0;
            $sum['nicht_eingereicht'] += $i['submitted'] || $i['refund_cents'] !== null ? 0 : $i['cents'];
            $list[] = array_filter(['id' => $i['id'], 'beschreibung' => $i['description'], 'kategorie' => $i['category'], 'fuer' => $i['profile_ids'] ? array_map(fn ($p) => $this->name($p), $i['profile_ids']) : 'ganze Familie',
                'behandelt_am' => $i['treated_on'], 'bezahlt_am' => $i['spent_on'], 'betrag_euro' => $i['cents'] / 100, 'art' => $i['art'], 'eingereicht' => $i['submitted'],
                'erstattet_euro' => $i['refund_cents'] === null ? null : $i['refund_cents'] / 100, 'anteil_kasse_euro' => $i['kasse_cents'] === null ? null : $i['kasse_cents'] / 100,
                'positionen' => !empty($in['positionen']) && $i['positions'] ? $i['positions'] : null], fn ($v) => $v !== null);
        }
        $insurance = [];
        foreach ($o['insurance'] as $pid => $x) {
            if ($x !== null && ($only === null || $only === (int) $pid)) {
                $insurance[$this->name((int) $pid)] = ['tarif' => $x['tariff'] === 'mb0' ? 'ARAG MedBest 0' : 'gesetzlich oder andere', 'zusatz' => $x['plans'],
                    'beitragsrueckerstattung_euro' => $x['bonus_cents'] / 100, 'pauschale_euro' => $x['flat_cents'] / 100, 'angaben_aus_jahr' => $x['year']];
            }
        }
        return ['summen_euro' => array_map(fn ($c) => $c / 100, $sum), 'rechnungen' => array_slice($list, 0, self::MAX_ROWS), 'versicherung' => $insurance,
            'hinweis' => 'Beitragsrückerstattung und Pauschale gibt es nur, wenn im Jahr nichts Schädliches eingereicht wurde. Was sich einzureichen lohnt und welche Erstattung zu erwarten ist, rechnet nur der Reiter „Gesundheit“ der App; dorthin verweisen, nicht selbst schätzen.']
            + self::cut(count($list), min(count($list), self::MAX_ROWS));
    }

    private function tax(array $in): array
    {
        $data = $this->planning()->overview($this->yearOf($in));
        $lines = [];
        foreach ((new TaxSheet($data, $this->today))->rows() as $row) {
            $cells = [];
            foreach ($row as $c) {
                $v = is_array($c) ? $c['v'] : $c;
                if ($v !== null && $v !== '') {
                    $cells[] = is_array($c) && in_array($c['s'], [Xlsx::EURO, Xlsx::EURO_BOLD], true) ? self::money((int) round($v * 100)) : (string) $v;
                }
            }
            if ($cells) {
                $lines[] = implode(' | ', $cells);
            }
        }
        return ['blatt' => $lines, 'noch_offen' => $data['taxfix']['todo'], 'hinweis' => 'Schätzung der App, keine Steuerberatung.'];
    }

    private function purchases(array $in): array
    {
        $s = (new Purchases($this->pdo, $this->today))->stats();
        $hits = array_values(array_filter($s['products'], fn ($p) => self::matches($in, $p['name'])));
        return ['ausgewertete_bons' => $s['receipts'], 'produkte' => array_map(fn ($p) => ['name' => $p['name'], 'auf_bons' => $p['receipts'], 'menge' => $p['quantity'],
            'ausgegeben_euro' => $p['spent_cents'] / 100, 'zuletzt' => $p['last_bought'], 'alle_tage' => $p['every_days']], array_slice($hits, 0, 60))] + self::cut(count($hits), min(count($hits), 60));
    }

    /** Taschenrechner ohne eval: Punkt vor Strich, Klammern, Vorzeichen. */
    public static function calculate(string $expr): float
    {
        $s = (string) preg_replace('/\s+/', '', $expr);
        if ($s === '' || strlen($s) > 500 || !preg_match('#^[0-9.+\-*/()]+$#', $s)) {
            throw new HttpError(400, 'Nur Zahlen mit Punkt, + - * / und Klammern');
        }
        $at = 0;
        $factor = function () use (&$factor, &$sum, &$at, $s): float {
            $c = $s[$at] ?? '';
            if ($c === '-' || $c === '+') {
                $at++;
                return $c === '-' ? -$factor() : $factor();
            }
            if ($c === '(') {
                $at++;
                $v = $sum();
                if (($s[$at++] ?? '') !== ')') {
                    throw new HttpError(400, 'Klammer fehlt');
                }
                return $v;
            }
            if (!preg_match('/\G(\d+(\.\d+)?|\.\d+)/', $s, $m, 0, $at)) {
                throw new HttpError(400, 'Rechnung nicht lesbar');
            }
            $at += strlen($m[0]);
            return (float) $m[0];
        };
        $product = function () use (&$at, $s, $factor): float {
            $v = $factor();
            while (in_array($s[$at] ?? '', ['*', '/'], true)) {
                $op = $s[$at++];
                $w = $factor();
                if ($op === '/' && $w == 0.0) {
                    throw new HttpError(400, 'Durch null teilen geht nicht');
                }
                $v = $op === '*' ? $v * $w : $v / $w;
            }
            return $v;
        };
        $sum = function () use (&$at, $s, $product): float {
            $v = $product();
            while (in_array($s[$at] ?? '', ['+', '-'], true)) {
                $v = $s[$at++] === '+' ? $v + $product() : $v - $product();
            }
            return $v;
        };
        $v = $sum();
        if ($at !== strlen($s) || !is_finite($v)) {
            throw new HttpError(400, 'Rechnung nicht lesbar');
        }
        return round($v, 6);
    }

    // --- Vorschlagen und speichern -----------------------------------------------------------

    /**
     * Prüft einen Vorschlag und führt ihn zur Probe aus, ohne etwas zu speichern.
     * @param array<string,mixed> $in
     * @return array{title:string,lines:list<array{0:string,1:string}>} was auf der Karte steht: aus den geprüften Daten, nicht aus dem Text der KI
     */
    public function preview(string $name, array $in): array
    {
        $plan = $this->plan($name, $in);
        if (str_starts_with($name, 'termin_')) {
            $result = ($this->checkEvent)($plan['calls'][0][2]);
        } else {
            $this->pdo->beginTransaction();
            try {
                $result = $this->run($plan['calls']);
            } finally {
                $this->pdo->rollBack();
            }
        }
        $lines = ($plan['lines'])($result);
        foreach (array_slice(is_array($in['annahmen'] ?? null) ? $in['annahmen'] : [], 0, 5) as $guess) {
            $lines[] = ['Angenommen', mb_substr(self::text($guess), 0, 200)];
        }
        return ['title' => $plan['title'], 'lines' => array_values(array_filter($lines, fn ($l) => $l[1] !== ''))];
    }

    /** Bestätigter Vorschlag: jetzt wirklich speichern. */
    public function save(string $name, array $in): void
    {
        $plan = $this->plan($name, $in);
        $calls = $plan['calls'];
        if (count($calls) === 1) {
            $result = $this->run($calls);
            if (isset($plan['after'])) {
                ($plan['after'])($result);
            }
            return;
        }
        $this->pdo->beginTransaction();   // mehrere Einträge oder Monate: alle oder keiner
        try {
            $this->run($calls);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** @param list<array{0:string,1:string,2:array<string,mixed>}> $calls @return array<string,mixed> Antwort des ersten Aufrufs */
    private function run(array $calls): array
    {
        $results = array_map(fn ($c) => ($this->call)(...$c), $calls);
        return $results[0];
    }

    /** after: was nach dem Speichern noch dazugehört (Datei ablegen). @return array{title:string,after?:?\Closure,calls:list<array{0:string,1:string,2:array<string,mixed>}>,lines:\Closure(array<string,mixed>):list<array{0:string,1:string}>} */
    private function plan(string $name, array $in): array
    {
        switch ($name) {
            case 'fixkosten_anlegen':
                $income = ($in['art'] ?? '') === 'einnahme';
                $split = self::text($in['aufteilung'] ?? '');
                $interval = self::text($in['rhythmus'] ?? '');
                if (!in_array($split, ['alle', 'erwachsene', 'auswahl'], true)) {
                    throw new HttpError(400, 'aufteilung muss alle, erwachsene oder auswahl sein');
                }
                $body = ['name' => self::text($in['name'] ?? ''), 'kind' => $income ? 'income' : 'expense', 'category' => $income ? '' : $this->costKind($in['kostenart'] ?? null),
                    'split' => $split, 'persons' => $split === 'auswahl' ? $this->people($in) : [], 'interval' => $interval, 'amount_cents' => self::cents($in),
                    'from_month' => self::ym($in, 'ab_monat'), 'to_month' => isset($in['bis_monat']) ? self::ym($in, 'bis_monat') : null,
                    'due_date' => isset($in['abbuchung_am']) ? self::day($in, 'abbuchung_am') : null, 'note' => self::text($in['notiz'] ?? '')];
                if ($body['to_month'] !== null && $body['to_month'] < $body['from_month']) {
                    throw new HttpError(400, 'bis_monat liegt vor ab_monat');
                }
                return ['title' => $income ? 'Neue feste Einnahme' : 'Neue Fixkosten-Position', 'calls' => [['POST', '/planning/items', $body]], 'lines' => fn (array $r) => [
                    ['Bezeichnung', $r['name']], ['Betrag', self::money($r['amount_cents']) . ' ' . self::INTERVALS[$r['interval']]], ['Ab', self::monthName($r['from_month'])],
                    ['Bis', $r['to_month'] ? self::monthName($r['to_month']) : 'unbefristet'], ['Kostenart', $income ? '' : $r['category']], ['Aufteilung', $this->splitName($r)],
                    ['Abbuchung', $r['due_date'] ? 'am ' . self::dueName($r['due_date']) : ($r['interval'] === 'monat' ? '' : 'gleichmäßig auf die Monate verteilt')], ['Notiz', $r['note']]]];

            case 'fixkosten_betrag_aendern':
                $item = $this->item($in);
                $from = self::day($in, 'ab');
                $body = ['valid_from' => $from];
                if ($item['split'] === 'person') {
                    foreach (is_array($in['betraege_je_person'] ?? null) ? $in['betraege_je_person'] : [] as $x) {
                        $this->name((int) ($x['person_id'] ?? 0), strict: true);
                        $body['amounts'][(string) (int) $x['person_id']] = self::cents((array) $x);
                    }
                    if (empty($body['amounts'])) {
                        throw new HttpError(400, 'Diese Position hat Beträge je Person: betraege_je_person mit allen Personen angeben');
                    }
                } else {
                    $body['amount_cents'] = self::cents($in);
                }
                $show = fn (array $x) => $item['split'] === 'person'
                    ? implode(', ', array_map(fn ($pid, $c) => $this->name((int) $pid) . ' ' . self::money($c), array_keys($x['amounts']), $x['amounts'])) : self::money($x['amount_cents']);
                return ['title' => 'Betrag ändern: ' . $item['name'], 'calls' => [['POST', "/planning/items/{$item['id']}/changes", $body]], 'lines' => fn (array $r) => [
                    ['Bisher', $show(Planning::effective($item, substr($from, 0, 7)))], ['Neu', $show($r) . ' ' . self::INTERVALS[$item['interval']]], ['Gilt ab', self::monthName(substr($r['valid_from'], 0, 7))]]];

            case 'fixkosten_aendern':
                $item = $this->item($in);
                $new = array_filter(['name' => isset($in['name']) ? self::text($in['name']) : null, 'category' => isset($in['kostenart']) ? $this->costKind($in['kostenart']) : null,
                    'from_month' => isset($in['ab_monat']) ? self::ym($in, 'ab_monat') : null, 'to_month' => isset($in['bis_monat']) ? self::ym($in, 'bis_monat') : null,
                    'note' => isset($in['notiz']) ? self::text($in['notiz']) : null], fn ($v) => $v !== null);
                if (!$new) {
                    throw new HttpError(400, 'Es ist nichts zu ändern angegeben');
                }
                $body = $new + array_intersect_key($item, array_flip(['name', 'kind', 'category', 'split', 'interval', 'amount_cents', 'amounts', 'persons', 'from_month', 'to_month', 'note', 'due_date', 'tax', 'tax_kind']));
                if ($body['from_month'] && $body['to_month'] && $body['to_month'] < $body['from_month']) {
                    throw new HttpError(400, 'Das Ende liegt vor dem Beginn');
                }
                return ['title' => 'Position ändern: ' . $item['name'], 'calls' => [['PATCH', "/planning/items/{$item['id']}", $body]], 'lines' => function (array $r) use ($new, $item): array {
                    $show = fn (string $k, mixed $v) => $v === null || $v === '' ? ($k === 'to_month' ? 'unbefristet' : 'leer') : (str_ends_with($k, '_month') ? self::monthName($v) : (string) $v);
                    $labels = ['name' => 'Bezeichnung', 'category' => 'Kostenart', 'from_month' => 'Ab', 'to_month' => 'Zuletzt im', 'note' => 'Notiz'];
                    return array_map(fn ($k) => [$labels[$k], $show($k, $r[$k]) . ' (bisher ' . $show($k, $item[$k]) . ')'], array_keys($new));
                }];

            case 'sondereinnahme_anlegen':
                return ['title' => 'Neue Sondereinnahme', 'calls' => [['POST', '/planning/extra', ['description' => self::text($in['name'] ?? ''), 'amount_cents' => self::cents($in),
                    'received_on' => self::day($in, 'tag'), 'profile_id' => $in['person_id'] ?? null]]], 'lines' => fn (array $r) => [
                    ['Bezeichnung', $r['description']], ['Betrag', self::money($r['amount_cents'])], ['Tag', self::de($r['received_on'])], ['Für', $r['profile_id'] !== null ? $this->name($r['profile_id']) : 'beide Eltern']]];

            case 'kredit_anlegen':
                $kind = self::text($in['art'] ?? '');
                if (!isset(self::LOANS[$kind])) {
                    throw new HttpError(400, 'art muss kredit, karte oder dispo sein');
                }
                if (isset($in['restschuld_euro']) !== isset($in['restschuld_am'])) {
                    throw new HttpError(400, 'restschuld_euro und restschuld_am nur zusammen angeben');
                }
                $start = self::day($in, 'ausgezahlt_am');
                foreach (['erste_rate_am', 'restschuld_am'] as $key) {
                    if (isset($in[$key]) && self::day($in, $key) < $start) {
                        throw new HttpError(400, "$key liegt vor ausgezahlt_am");
                    }
                }
                if (isset($in['person_id'])) {
                    $this->name((int) $in['person_id'], strict: true);
                }
                $body = ['name' => self::text($in['name'] ?? ''), 'kind' => $kind, 'principal_cents' => self::cents($in, 'summe_euro'), 'rate_percent' => $in['zins_prozent'] ?? null, 'start_date' => $start,
                    'first_payment' => isset($in['erste_rate_am']) ? self::day($in, 'erste_rate_am') : null, 'payment_cents' => isset($in['monatsrate_euro']) ? self::cents($in, 'monatsrate_euro') : null,
                    'months' => $in['laufzeit_monate'] ?? null, 'known_balance_cents' => isset($in['restschuld_euro']) ? self::cents($in, 'restschuld_euro', true) : null,
                    'known_date' => isset($in['restschuld_am']) ? self::day($in, 'restschuld_am') : null, 'limit_cents' => isset($in['rahmen_euro']) ? self::cents($in, 'rahmen_euro') : null,
                    'profile_id' => $in['person_id'] ?? null, 'note' => self::text($in['notiz'] ?? '')];
                return ['title' => 'Neue Schulden: ' . self::LOANS[$kind], 'calls' => [['POST', '/planning/loans', $body]], 'lines' => fn (array $r) => [
                    ['Bezeichnung', $r['name']], [$kind === 'kredit' ? 'Kreditsumme' : 'Stand', self::money($r['principal_cents'])], ['Zins', self::percent($r['rate_percent']) . ' im Jahr'],
                    [$kind === 'kredit' ? 'Ausgezahlt am' : 'Stand vom', self::de($r['start_date'])], ['Erste Rate', $kind === 'kredit' ? self::de($r['first_payment']) : ''],
                    ['Monatsrate', $r['payment_cents'] > 0 ? self::money($r['payment_cents']) : ''], ['Anzahl Raten', (string) ($r['installments'] ?? '')], ['Rahmen', $r['limit_cents'] ? self::money($r['limit_cents']) : ''],
                    ['Laut Bank', $r['known_balance_cents'] !== null ? self::money($r['known_balance_cents']) . ' am ' . self::de($r['known_date']) : ''], ['Restschuld heute', self::money($r['today_balance_cents'])],
                    ['Abbezahlt am', $kind !== 'kredit' ? '' : ($r['never_ends'] || !$r['payoff_date'] ? 'offen, die Rate deckt die Zinsen nicht' : self::de($r['payoff_date']))],
                    ['Für', $r['profile_id'] !== null ? $this->name($r['profile_id']) : 'beide Eltern'], ['Notiz', $r['note']]]];

            case 'kredit_aendern':
                $loan = $this->debt($in);
                $body = array_intersect_key($loan, array_flip(['name', 'kind', 'profile_id', 'principal_cents', 'rate_percent', 'start_date', 'first_payment', 'payment_cents', 'capitalize',
                    'known_balance_cents', 'known_date', 'extra', 'note', 'limit_cents', 'rate_changes'])) + ['months' => $loan['installments']];
                $lines = [];
                foreach (['name' => ['name', 'Bezeichnung'], 'notiz' => ['note', 'Notiz']] as $from => [$to, $label]) {
                    if (isset($in[$from])) {
                        $body[$to] = self::text($in[$from]);
                        $lines[] = [$label, ($body[$to] ?: 'leer') . ' (bisher ' . ($loan[$to] ?: 'leer') . ')'];
                    }
                }
                foreach (['monatsrate_euro' => ['payment_cents', 'Monatsrate'], 'rahmen_euro' => ['limit_cents', 'Rahmen']] as $from => [$to, $label]) {
                    if (isset($in[$from])) {
                        $body[$to] = self::cents($in, $from);
                        $lines[] = [$label, self::money($body[$to]) . ' (bisher ' . ($loan[$to] ? self::money($loan[$to]) : 'leer') . ')'];
                    }
                }
                $changes = array_column($body['rate_changes'], null, 'date');
                if (is_array($x = $in['zinsaenderung'] ?? null)) {
                    $day = self::day($x, 'ab');
                    if (!is_numeric($x['zins_prozent'] ?? null)) {
                        throw new HttpError(400, 'zins_prozent fehlt');
                    }
                    $changes[$day] = ['date' => $day, 'rate_percent' => (float) $x['zins_prozent'], 'balance_cents' => $changes[$day]['balance_cents'] ?? null];
                    $lines[] = ['Neuer Zins', self::percent((float) $x['zins_prozent']) . ' ab ' . self::de($day) . ' (heute ' . self::percent($loan['rate_now_percent']) . ')'];
                }
                if (is_array($x = $in['neuer_stand'] ?? null)) {
                    $day = self::day($x, 'tag');
                    $cents = self::cents($x, zero: true);
                    $changes[$day] = ['date' => $day, 'rate_percent' => $changes[$day]['rate_percent'] ?? null, 'balance_cents' => $cents];
                    $lines[] = ['Neuer Stand', self::money($cents) . ' am ' . self::de($day)];
                }
                $body['rate_changes'] = array_values($changes);
                if (is_array($x = $in['sondertilgung'] ?? null)) {
                    $day = self::day($x, 'tag');
                    if ($day < $loan['start_date']) {
                        throw new HttpError(400, 'Die Sondertilgung liegt vor der Auszahlung');
                    }
                    $body['extra'][] = ['date' => $day, 'cents' => self::cents($x)];
                    $lines[] = ['Sondertilgung', self::money(self::cents($x)) . ' am ' . self::de($day)];
                }
                if (!$lines) {
                    throw new HttpError(400, 'Es ist nichts zu ändern angegeben');
                }
                return ['title' => self::LOANS[$loan['kind']] . ' ändern: ' . $loan['name'], 'calls' => [['PATCH', "/planning/loans/{$loan['id']}", $body]],
                    'lines' => fn (array $r) => [...$lines, ...self::debtEffect($loan, $r)]];

            case 'kredit_rueckzahlung_eintragen':
                $loan = $this->debt($in);
                $month = self::ym($in, 'monat');
                if ($month < substr($loan['start_date'], 0, 7)) {
                    throw new HttpError(400, 'monat liegt vor dem Beginn');
                }
                if (!empty($in['ausgeglichen'])) {
                    return ['title' => 'Ausgeglichen: ' . $loan['name'], 'calls' => [['PUT', "/planning/loans/{$loan['id']}/settled/$month", ['settled' => true]]],
                        'lines' => fn (array $r) => [['Monat', self::monthName($month)], ...self::debtEffect($loan, $r)]];
                }
                $cents = self::cents($in, zero: true);
                $was = $loan['payments'][$month] ?? null;
                return ['title' => 'Rückzahlung: ' . $loan['name'], 'calls' => [['PUT', "/planning/loans/{$loan['id']}/payments/$month", ['cents' => $cents]]], 'lines' => fn (array $r) => [
                    ['Monat', self::monthName($month)], ['Betrag', self::money($cents) . ($was !== null ? ' (bisher ' . self::money($was) . ')' : '')], ...self::debtEffect($loan, $r)]];

            case 'gehalt_eintragen':
                $pid = (int) ($in['person_id'] ?? 0);
                $person = $this->name($pid, strict: true);
                $from = self::ym($in, 'monat');
                $to = isset($in['bis_monat']) ? self::ym($in, 'bis_monat') : $from;
                $months = [];
                for ($m = new DateTimeImmutable("$from-01"); $m->format('Y-m') <= $to && count($months) < 13; $m = $m->modify('+1 month')) {
                    $months[] = $m->format('Y-m');
                }
                if (!$months || count($months) > 12) {
                    throw new HttpError(400, 'bis_monat muss nach monat liegen, höchstens 12 Monate auf einmal');
                }
                $p = $this->planning();
                $calls = $replaced = [];
                $file = $this->document($in, 'nachweis_dateien');
                if ($file !== null && count($months) > 1) {
                    throw new HttpError(400, 'Ein Nachweis gilt nur für einen Monat: bis_monat weglassen');
                }
                $tax = [];
                foreach ($file === null ? [] : ['steuerbrutto_euro' => 'tax_gross_cents', 'lohnsteuer_euro' => 'tax_cents', 'steuerbrutto_jahr_euro' => 'tax_gross_ytd_cents', 'lohnsteuer_jahr_euro' => 'tax_ytd_cents'] as $key => $field) {
                    if (isset($in[$key])) {
                        $tax[$field] = self::cents($in, $key, true);
                    }
                }
                foreach ($months as $ym) {
                    $old = $p->salary($pid, $ym);
                    $known = $old['source'] === 'erfasst';
                    $body = ['note' => isset($in['notiz']) ? self::text($in['notiz']) : ($known ? $old['note'] : '')];
                    foreach (['brutto_euro' => 'gross_cents', 'netto_euro' => 'net_cents'] as $key => $field) {
                        if (!isset($in[$key]) && !$known) {
                            throw new HttpError(400, 'Für ' . self::monthName($ym) . ' ist noch nichts erfasst: brutto_euro und netto_euro angeben, Fehlendes erfragen');
                        }
                        $body[$field] = isset($in[$key]) ? self::cents($in, $key) : $old[$field];
                    }
                    $calls[] = ['PUT', "/planning/salaries/$pid/$ym", $body];
                    if ($known) {
                        $replaced[] = [self::monthName($ym) . ' bisher', self::money($old['gross_cents']) . ' brutto, ' . self::money($old['net_cents']) . ' netto'];
                    }
                }
                return ['title' => 'Gehalt eintragen', 'after' => $file === null ? null : fn () => ($this->storePayslip)(['profile_id' => $pid, 'month' => $from, 'source' => $file['pdf'] !== null ? 'upload' : 'foto',
                    'gross_cents' => $calls[0][2]['gross_cents'], 'net_cents' => $calls[0][2]['net_cents']] + $tax, $file['pdf'], $file['photos']), 'calls' => $calls, 'lines' => fn () => [['Für', $person],
                    ['Monat', self::monthName($from) . ($to !== $from ? ' bis ' . self::monthName($to) : '')],
                    ['Brutto', isset($in['brutto_euro']) ? self::money(self::cents($in, 'brutto_euro')) : 'bleibt'], ['Netto', isset($in['netto_euro']) ? self::money(self::cents($in, 'netto_euro')) : 'bleibt'],
                    ['Lohnsteuer', isset($tax['tax_cents']) ? self::money($tax['tax_cents']) : ''], ['Lohnsteuer im Jahr bisher', isset($tax['tax_ytd_cents']) ? self::money($tax['tax_ytd_cents']) : ''],
                    ['Notiz', self::text($in['notiz'] ?? '')], ['Verdienstnachweis', $file['names'] ?? ''], ...$replaced]];

            case 'erstattung_eintragen':
                $id = (int) ($in['id'] ?? 0);
                $stmt = $this->pdo->prepare('SELECT e.description, e.amount_cents, e.spent_on, e.profile_ids, h.treated_on, h.refund_cents FROM expenses e LEFT JOIN health_invoices h ON h.expense_id = e.id WHERE e.id = ?');
                $stmt->execute([$id]);
                $bill = $stmt->fetch() ?: throw new HttpError(404, 'Rechnung nicht gefunden: id aus dem Werkzeug gesundheit nehmen');
                $body = array_filter(['refund_cents' => isset($in['erstattet_euro']) ? self::cents($in, 'erstattet_euro', true) : null, 'submitted' => is_bool($in['eingereicht'] ?? null) ? $in['eingereicht'] : null,
                    'treated_on' => isset($in['behandelt_am']) ? self::day($in, 'behandelt_am') : null], fn ($v) => $v !== null);
                if (!$body) {
                    throw new HttpError(400, 'erstattet_euro, eingereicht oder behandelt_am angeben');
                }
                $was = $bill['refund_cents'] !== null ? ' (bisher ' . self::money((int) $bill['refund_cents']) . ')' : '';
                return ['title' => isset($body['refund_cents']) ? 'Erstattung eintragen' : 'Arztrechnung ändern', 'calls' => [['PUT', "/planning/health/$id", $body]], 'lines' => fn (array $r) => [
                    ['Rechnung', $bill['description']], ['Rechnungsbetrag', self::money((int) $bill['amount_cents'])], ['Für', $this->who(json_decode((string) $bill['profile_ids'], true) ?: [])],
                    ['Behandelt am', self::de($r['treated_on'] ?? $bill['spent_on'])], ['Erstattet', $r['refund_cents'] === null ? 'noch keine Antwort' : ($r['refund_cents'] === 0 ? 'abgelehnt, 0,00 €' : self::money($r['refund_cents'])) . $was],
                    ['Eingereicht', $r['submitted'] ? 'ja' : 'nein']]];

            case 'ausgabe_anlegen':
                $file = $this->document($in, 'beleg_dateien');
                return ['title' => 'Neue Ausgabe', 'after' => $file === null ? null : function (array $r) use ($file): void {
                    try {
                        ($this->storeReceipt)((int) $r['id'], $file['pdf'] ?? (count($file['photos']) === 1 ? $file['photos'][0] : Payslips::photosToPdf($file['photos'])));
                    } catch (\Throwable $e) {
                        ($this->call)('DELETE', "/budget/expenses/{$r['id']}", []);   // ganz oder gar nicht, damit ein zweiter Versuch nichts doppelt anlegt
                        throw $e instanceof HttpError ? $e : new HttpError(500, 'Der Beleg ließ sich nicht ablegen, die Ausgabe wurde deshalb nicht gespeichert');
                    }
                }, 'calls' => [['POST', '/budget/expenses', ['description' => self::text($in['beschreibung'] ?? ''), 'amount_cents' => self::cents($in),
                    'category_id' => $in['kategorie_id'] ?? null, 'spent_on' => self::day($in, 'tag'), 'profile_ids' => $this->people($in)]]], 'lines' => fn (array $r) => [
                    ['Beschreibung', $r['description']], ['Betrag', self::money((int) $r['amount_cents'])], ['Kategorie', $this->expenseCategory((int) $r['category_id'])], ['Tag', self::de($r['spent_on'])],
                    ['Für', $this->who($r['profile_ids'])], ['Steuererklärung', $r['tax'] ? 'ja, wie bei dieser Kategorie üblich' : ''], ['Beleg', $file['names'] ?? '']]];

            case 'termin_anlegen':
                $day = self::day($in, 'tag');
                $last = self::day($in, 'letzter_tag', $day);
                $body = ['title' => self::text($in['titel'] ?? ''), 'date' => $day, 'time' => self::text($in['uhrzeit'] ?? ''), 'end_time' => self::text($in['ende'] ?? ''), 'extra_days' => Planning::days($day, $last),
                    'location' => self::text($in['ort'] ?? ''), 'description' => self::text($in['notiz'] ?? ''), 'profile_ids' => $this->people($in)];
                return ['title' => 'Neuer Termin', 'calls' => [['POST', '/calendar/events', $body]], 'lines' => fn (array $r) => $this->eventLines($r)];

            case 'termin_aendern':
                $was = self::day($in, 'bisheriger_tag');
                $event = null;
                foreach ($this->eventsBetween($was, $was) as $e) {
                    $event = $e->id === ($in['id'] ?? null) ? $e : $event;
                }
                if ($event === null) {
                    throw new HttpError(404, 'Termin nicht gefunden: id und bisheriger_tag aus dem Werkzeug termine nehmen');
                }
                if (!$event->editable) {
                    throw new HttpError(409, 'Dieser Eintrag lässt sich hier nicht ändern (z. B. Geburtstag)');
                }
                $body = $this->eventBody($event);
                if (isset($in['uhrzeit']) && !isset($in['ende'])) {   // Dauer behalten
                    $tz = $this->today->getTimezone();
                    $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', self::day($in, 'tag', $body['date']) . ' ' . self::text($in['uhrzeit']), $tz);
                    if ($start === false) {
                        throw new HttpError(400, 'Uhrzeit im Format HH:MM');
                    }
                    $end = $event->allDay ? $start->modify('+1 hour') : $start->modify('+' . ($event->end->getTimestamp() - $event->start->getTimestamp()) . ' seconds');
                    $body['end_time'] = $end->format('H:i');
                    $body['extra_days'] = Planning::days($start->format('Y-m-d'), $end->format('Y-m-d'));
                }
                foreach (['titel' => 'title', 'uhrzeit' => 'time', 'ende' => 'end_time', 'ort' => 'location'] as $from => $to) {
                    if (isset($in[$from])) {
                        $body[$to] = self::text($in[$from]);
                    }
                }
                $body['date'] = self::day($in, 'tag', $body['date']);
                $old = $this->eventLines(($this->checkEvent)($this->eventBody($event)));
                return ['title' => 'Termin ändern: ' . $event->title, 'calls' => [['PATCH', "/calendar/events/{$event->id}", $body]], 'lines' => function (array $r) use ($old, $event): array {
                    $lines = [];
                    foreach ($this->eventLines($r) as $i => [$label, $value]) {
                        $lines[] = [$label, $value === $old[$i][1] ? $value : ($value === '' ? 'leer' : $value) . ' (bisher ' . ($old[$i][1] ?: 'leer') . ')'];
                    }
                    return [...$lines, ['Hinweis', $event->recurring ? 'Serientermin: Es ändert sich nur dieses eine Mal.' : '']];
                }];

            case 'listeneintraege_anlegen':
                $id = (int) ($in['liste_id'] ?? 0);
                $list = (new Lists($this->pdo))->get($id);
                $entries = array_values(array_filter(is_array($in['eintraege'] ?? null) ? $in['eintraege'] : [], 'is_array'));
                if (!$entries || count($entries) > 50) {
                    throw new HttpError(400, '1 bis 50 Einträge angeben');
                }
                $bodies = array_map(fn ($e) => ['title' => self::text($e['titel'] ?? ''), 'quantity' => self::text($e['menge'] ?? '')], $entries);
                return ['title' => 'Auf die Liste „' . $list['name'] . '“', 'calls' => array_map(fn ($b) => ['POST', "/lists/$id/items", $b], $bodies),
                    'lines' => fn () => array_map(fn ($b) => ['Eintrag', $b['title'] . ($b['quantity'] !== '' ? " ({$b['quantity']})" : '')], $bodies)];

            case 'essen_eintragen':
                $title = self::text($in['gericht'] ?? '');
                return ['title' => 'Essen eintragen', 'calls' => [['POST', '/meals', ['day' => self::day($in, 'tag'), 'slot' => $in['mahlzeit'] ?? '', 'title' => $title, 'image' => Meals::imageFor($title), 'note' => self::text($in['notiz'] ?? '')]]],
                    'lines' => fn (array $r) => [['Tag', self::de($r['day'])], ['Mahlzeit', $r['slot'] === 'mittag' ? 'Mittagessen' : 'Abendessen'], ['Gericht', "{$r['image']} {$r['title']}"], ['Notiz', $r['note']]]];

            case 'einstellung_aendern':
                $key = self::text($in['einstellung'] ?? '');
                [$label, $values] = self::SETTINGS[$key] ?? throw new HttpError(400, 'Diese Einstellung gibt es hier nicht');
                [$value, $shown] = $values[self::text($in['wert'] ?? '')] ?? throw new HttpError(400, 'wert muss einer davon sein: ' . implode(', ', array_keys($values)));
                $personal = $key === 'kalender_grundansicht' || $key === 'design';
                $people = $personal ? $this->people($in) : [];
                if ($personal && !$people) {
                    throw new HttpError(400, 'personen fehlt: für welches Elternteil?');
                }
                return ['title' => 'Einstellung ändern', 'calls' => match ($key) {
                    'kueche_pin_bei_wuenschen' => [['PATCH', '/wishes/settings', ['kitchen_pin' => $value]]],
                    'copilot_kinder' => [['PUT', '/copilot/kinder', ['on' => $value]]],
                    default => array_map(fn ($id) => ['PUT', '/device-settings', ['profile_id' => $id, 'key' => $key === 'design' ? 'design' : 'kalender', 'value' => $value]], $people),
                }, 'lines' => fn () => [['Einstellung', $label], ['Neu', $shown], ['Für', $personal ? implode(', ', array_map(fn ($id) => $this->name($id), $people)) : 'die ganze Familie'],
                    ['Wirkt', $personal ? 'auf dem Handy und allen weiteren Geräten der Person, sobald die App dort neu geöffnet wird' : 'sofort']]];
        }
        throw new HttpError(400, "Unbekanntes Werkzeug $name");
    }

    /** Fixkosten-Position, die sich hier ändern lässt. */
    private function item(array $in): array
    {
        foreach ($this->planning()->items() as $i) {
            if ($i['id'] === (int) ($in['id'] ?? 0)) {
                return match (true) {
                    $i['loan_id'] !== null => throw new HttpError(409, 'Diese Rate kommt aus dem Reiter „Schulden“ und wird dort geändert'),
                    $i['split'] === 'ausgaben' => throw new HttpError(409, 'Dieser Posten sammelt die erfassten Ausgaben und wird in der Budgetplanung geändert'),
                    default => $i,
                };
            }
        }
        throw new HttpError(404, 'Position nicht gefunden: id aus dem Werkzeug fixkosten nehmen');
    }

    /** Angehängte Dateien als ein Dokument: eine PDF oder bis zu sechs Fotos. @return ?array{names:string,pdf:?string,photos:list<string>} */
    private function document(array $in, string $key): ?array
    {
        $ids = array_values(array_unique(array_map('intval', is_array($in[$key] ?? null) ? $in[$key] : [])));
        if (!$ids) {
            return null;
        }
        $files = array_map(fn ($id) => $this->files->get($id), $ids);
        $pdfs = array_filter($files, fn ($f) => $f['pdf']);
        if ($pdfs && count($files) > 1 || count($files) > Payslips::MAX_PAGES) {
            throw new HttpError(400, "$key: entweder eine PDF oder ein bis " . Payslips::MAX_PAGES . ' Fotos');
        }
        return ['names' => implode(', ', array_column($files, 'name')) . ' wird abgelegt', 'pdf' => $pdfs ? $files[0]['bytes'] : null, 'photos' => $pdfs ? [] : array_column($files, 'bytes')];
    }

    /** Kredit, Karte oder Dispo mit dem Stand von heute. */
    private function debt(array $in): array
    {
        foreach ($this->planning()->loans() as $l) {
            if ($l['id'] === (int) ($in['id'] ?? 0)) {
                return $l;
            }
        }
        throw new HttpError(404, 'Kredit nicht gefunden: id aus dem Werkzeug schulden nehmen');
    }

    /** Was eine Änderung am Kredit bewirkt, damit auch rückwirkende Folgen auf der Karte stehen. @return list<array{0:string,1:string}> */
    private static function debtEffect(array $old, array $new): array
    {
        $end = fn (array $l) => $l['kind'] !== 'kredit' ? '' : ($l['never_ends'] || !$l['payoff_date'] ? 'offen, die Rate deckt die Zinsen nicht' : self::de($l['payoff_date']));
        $line = fn (string $label, string $a, string $b) => [$label, $a === $b ? "$b (unverändert)" : "$b (bisher $a)"];
        return [$line('Restschuld heute', self::money($old['today_balance_cents']), self::money($new['today_balance_cents'])),
            ...($end($new) === '' ? [] : [$line('Abbezahlt am', $end($old), $end($new))])];
    }

    private static function percent(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, ',', '.'), '0'), ',') . ' %';
    }

    private function costKind(mixed $raw): string
    {
        $names = array_column($this->planning()->categories(), 'name');
        foreach ($names as $n) {
            if (mb_strtolower($n) === mb_strtolower(self::text($raw))) {
                return $n;
            }
        }
        throw new HttpError(400, 'kostenart muss eine von diesen sein: ' . implode(', ', $names));   // keine neuen Kostenarten nebenbei
    }

    /** @return list<int> */
    private function people(array $in): array
    {
        $ids = array_values(array_unique(array_map('intval', is_array($in['personen'] ?? null) ? $in['personen'] : [])));
        foreach ($ids as $id) {
            $this->name($id, strict: true);
        }
        return $ids;
    }

    private function name(int $id, bool $strict = false): string
    {
        $this->names ??= array_column($this->pdo->query('SELECT id, name FROM profiles')->fetchAll(), 'name', 'id');
        if ($strict && !isset($this->names[$id])) {
            throw new HttpError(400, "Es gibt keine Person mit der ID $id");
        }
        return $this->names[$id] ?? 'unbekannt';
    }

    private function who(array $ids): string
    {
        return $ids ? implode(', ', array_map(fn ($i) => $this->name((int) $i), $ids)) : 'ganze Familie';
    }

    private function splitName(array $item): string
    {
        return match ($item['split']) {
            'erwachsene' => 'gleich auf die Eltern',
            'auswahl' => (count($item['persons']) > 1 ? 'gleich auf ' : 'nur ') . $this->who($item['persons']),
            default => 'gleich auf alle',
        };
    }

    private function expenseCategory(int $id): string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM budget_categories WHERE id = ?');
        $stmt->execute([$id]);
        return (string) $stmt->fetchColumn();
    }

    // --- Termine -------------------------------------------------------------------------------

    /** @return list<Event> */
    private function eventsBetween(string $from, string $to): array
    {
        $tz = $this->today->getTimezone();
        return ($this->events)(new DateTimeImmutable($from, $tz), (new DateTimeImmutable($to, $tz))->modify('+1 day'));
    }

    /** Termin in den Feldern von POST /calendar/events */
    private function eventBody(Event $e): array
    {
        $tz = $this->today->getTimezone();
        [$start, $end] = [$e->start->setTimezone($tz), $e->end->setTimezone($tz)];
        $last = $e->allDay ? $end->modify('-1 day') : $end;
        return ['title' => $e->title, 'date' => $start->format('Y-m-d'), 'time' => $e->allDay ? '' : $start->format('H:i'), 'end_time' => $e->allDay ? '' : $end->format('H:i'),
            'extra_days' => max(0, Planning::days($start->format('Y-m-d'), $last->format('Y-m-d'))), 'location' => $e->location, 'description' => $e->description, 'profile_ids' => $e->profileIds];
    }

    /** @param array<string,mixed> $r geprüfte Felder (App::eventInput) @return list<array{0:string,1:string}> */
    private function eventLines(array $r): array
    {
        $last = $r['all_day'] ? $r['end']->modify('-1 day') : $r['end'];
        $first = self::de($r['start']->format('Y-m-d'));
        $until = self::de($last->format('Y-m-d'));
        $when = $r['all_day'] ? $first . ($until !== $first ? " bis $until" : '') . ', ganztägig'
            : $first . ', ' . $r['start']->format('H:i') . ' bis ' . ($until !== $first ? "$until, " : '') . $last->format('H:i') . ' Uhr';
        return [['Titel', $r['title']], ['Wann', $when], ['Für', $this->who($r['ids'])], ['Ort', $r['location']], ['Notiz', $r['description']]];
    }

    // --- Eingaben und Anzeige ------------------------------------------------------------------

    private static function text(mixed $v): string
    {
        return is_scalar($v) && !is_bool($v) ? trim((string) $v) : '';
    }

    private static function cents(array $in, string $key = 'betrag_euro', bool $zero = false): int
    {
        $v = $in[$key] ?? null;
        if (!is_int($v) && !is_float($v) || $v < 0 || !$zero && $v == 0 || $v > 10_000_000) {
            throw new HttpError(400, "$key fehlt oder ist keine positive Zahl");
        }
        return (int) round($v * 100);
    }

    private static function day(array $in, string $key, ?string $default = null): string
    {
        $v = self::text($in[$key] ?? '');
        if ($v === '' && $default !== null) {
            return $default;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new HttpError(400, "$key im Format JJJJ-MM-TT angeben");
        }
        return $v;
    }

    private static function ym(array $in, string $key): string
    {
        $v = self::text($in[$key] ?? '');
        if (!preg_match('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/', $v)) {
            throw new HttpError(400, "$key im Format JJJJ-MM angeben");
        }
        return $v;
    }

    private function yearOf(array $in): int
    {
        $y = (int) ($in['jahr'] ?? 0);
        if ($y < 2000 || $y > 2099) {
            throw new HttpError(400, 'jahr als Jahreszahl angeben');
        }
        return $y;
    }

    private static function matches(array $in, string ...$fields): bool
    {
        $q = mb_strtolower(self::text($in['suche'] ?? ''));
        return $q === '' || str_contains(mb_strtolower(implode("\n", $fields)), $q);
    }

    /** Nie stillschweigend kürzen: sagen, wie viel fehlt. */
    private static function cut(int $all, int $shown): array
    {
        return $all > $shown ? ['gekuerzt' => "Es sind $all, gezeigt werden nur $shown. Zeitraum oder Suche enger fassen."] : [];
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.') . ' €';
    }

    private static function de(string $day): string
    {
        return (new DateTimeImmutable($day))->format('d.m.Y');
    }

    private static function monthName(string $ym): string
    {
        return self::MONTHS[(int) substr($ym, 5, 2) - 1] . ' ' . substr($ym, 0, 4);
    }

    /** Abbuchungstag „MM-TT“ oder „JJJJ-MM-TT“ */
    private static function dueName(string $due): string
    {
        return strlen($due) === 10 ? self::de($due) : substr($due, 3) . '.' . substr($due, 0, 2) . '.';
    }
}
