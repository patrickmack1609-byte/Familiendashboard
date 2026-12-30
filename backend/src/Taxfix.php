<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;

/**
 * Alles aus dem Reiter „Steuererklärung“ so geordnet, wie Taxfix fragt: Über dich, Job (je Elternteil), Kinder, Ausgaben.
 * Taxfix rechnet Pauschalen, Höchstbeträge und Eigenanteil selbst. Deshalb stehen hier die Angaben zum Eintippen
 * (Tage, Kilometer, volle Beträge) und nicht die Ergebnisse der App. Grundlage sind die Hilfeseiten von Taxfix
 * (support.taxfix.de, Stand Dezember 2026); der Wortlaut der Fragen kann abweichen.
 * Genutzt von public/taxfix.js (Feld `taxfix` in GET /planning) und dem Blatt „Taxfix“ im Jahresabschluss.
 */
final class Taxfix
{
    public const WIDTHS = [22, 44, 18, 16, 70];
    /** Weitere Arbeitskosten nach Stichwort; die erste passende Zeile gewinnt. */
    private const JOB = [
        'Zinsen für den Studienkredit' => 'studienkredit|bildungskredit|zinsen.*(studi|kfw|bildung)',
        'Gewerkschaft und Berufsverband' => 'gewerkschaft|ig metall|ver\.di|berufsverband',
        'Fortbildung' => 'fortbildung|weiterbildung|seminar|lehrgang|\bkurs|fachliteratur|fachbuch',
        'Bewerbungen' => 'bewerbung',
        'Telefon und Internet' => 'telefon|internet|handy|mobilfunk',
        'Berufskleidung' => 'berufskleidung|arbeitskleidung|arbeitsschuh|sicherheitsschuh',
        'Versicherungen für den Beruf' => 'berufshaftpflicht|rechts?schutz',
        'Arbeitsmittel' => 'arbeitsmittel|laptop|notebook|computer|\bpc\b|monitor|bildschirm|drucker|tastatur|headset|software|schreibtisch|bürostuhl|werkzeug|büro',
    ];
    private const JOB_HINTS = [
        'Zinsen für den Studienkredit' => 'Nur die Zinsen, nicht die Tilgung. Steht bei Taxfix unter Job, wenn es ein Zweitstudium war (z. B. Master). Beim Erststudium gehört es zu den Ausbildungskosten.',
        'Telefon und Internet' => 'Nur der beruflich genutzte Anteil.',
        'Arbeitsmittel' => 'Bei privater Mitnutzung nur der berufliche Anteil.',
    ];
    private const SPECIAL = [
        'Riester-Beiträge' => 'riester',
        'Rürup / Basisrente' => 'rürup|basisrente',
        'Spenden und Mitgliedsbeiträge' => 'spende|mitgliedsbeitrag',
        'Kirchensteuer' => 'kirchensteuer',
        'Schulgeld' => 'schulgeld',
        'Versicherungen' => 'versicherung|haftpflicht|vorsorge|rente',
    ];
    private const SPECIAL_HINTS = [
        'Riester-Beiträge' => 'Eigene Beiträge ohne Zulagen, laut Bescheinigung des Anbieters.',
        'Spenden und Mitgliedsbeiträge' => 'Taxfix fragt nach Empfänger und Betrag. Bis 300 € genügt der Kontoauszug.',
        'Versicherungen' => 'Jede Versicherung einzeln wählen. Was auf der Lohnsteuerbescheinigung steht (Kranken-, Pflege-, Rentenversicherung), hier nicht noch einmal.',
    ];
    private const HEALTH = [
        'Medikamente' => 'arznei|medikament|apotheke',
        'Zahnarzt und Kieferorthopädie' => 'zahn|kiefer',
        'Brille, Hörgerät, Hilfsmittel' => 'brille|optiker|kontaktlinse|hörgerät|einlagen|orthopädietechnik',
        'Arzt und Behandlungen' => '',
    ];

    /** @var list<array{profile:array<string,mixed>,work:array<string,mixed>,entries:list<array<string,mixed>>}> */
    private array $people;
    private int $year;
    private bool $joint;
    /** @var array<int,array<string,mixed>> */
    private array $kids;
    /** @var list<string> */
    private array $todo = [];

    /** @param array<string,mixed> $data Planning::overview() */
    public function __construct(private readonly array $data)
    {
        $this->people = TaxSheet::people($data);
        $this->year = $data['year'];
        $this->joint = $data['work']['joint'] && count($this->people) === 2;
        $this->kids = array_column(array_filter($data['profiles'], fn ($p) => $p['role'] !== 'parent'), null, 'id');
    }

    /**
     * @return array{joint:bool,todo:list<string>,sections:list<array{title:string,who:?string,note:?string,rows:list<array<string,mixed>>}>}
     *   rows: key (bleibt gleich, für die Haken), label, value (Zahl oder Text), unit (euro in Cent|tage|km|fahrten|text), hint, lines [{name, date, value, note}]
     */
    public function overview(): array
    {
        $this->todo = [];
        $sections = [];
        if ($this->people) {
            $this->openPoints();
            // Gemeinsame Erklärung: beide in einem Durchgang. Getrennt: jeder füllt seine eigene aus.
            foreach ($this->joint ? [$this->people] : array_map(fn ($x) => [$x], $this->people) as $people) {
                $who = count($people) === 1 && count($this->people) > 1 ? $people[0]['profile']['name'] : null;
                $sections[] = $this->about($people, $who);
                foreach ($people as $x) {
                    $sections[] = $this->job($x);
                }
                $entries = $this->merged($people);
                $sections[] = $this->children($entries, $people, $who);
                $sections[] = $this->costs($entries, $people, $who);
            }
        }
        return ['joint' => $this->joint, 'todo' => $this->todo, 'sections' => array_values(array_filter($sections, fn ($s) => $s['rows']))];
    }

    /** Blatt „Taxfix“ im Jahresabschluss. @return list<list<mixed>> */
    public function rows(): array
    {
        $o = $this->overview();
        $rows = [[['v' => "Angaben für Taxfix {$this->year}", 's' => Xlsx::TITLE]],
            [['v' => 'In der Reihenfolge von Taxfix. Pauschalen, Höchstbeträge und Eigenanteil rechnet Taxfix selbst.', 's' => Xlsx::QUIET]]];
        if ($o['todo']) {
            array_push($rows, [], [['v' => 'Noch offen', 's' => Xlsx::HEAD]], ...array_map(fn ($t) => [$t], $o['todo']));
        }
        foreach ($o['sections'] as $s) {
            $title = $s['title'] . ($s['who'] !== null ? " – {$s['who']}" : '');
            array_push($rows, [], array_map(fn ($l) => ['v' => $l, 's' => Xlsx::HEAD], [$title, 'Angabe', 'Wert', 'Einheit', 'Hinweis']));
            if ($s['note'] !== null) {
                $rows[] = [['v' => $s['note'], 's' => Xlsx::QUIET]];
            }
            foreach ($s['rows'] as $r) {
                $rows[] = [null, ['v' => $r['label'], 's' => Xlsx::BOLD], self::cell($r['value'], $r['unit'], true), self::unit($r['unit']), $r['hint']];
                foreach ($r['lines'] as $l) {
                    $rows[] = [$l['date'] === null ? null : self::de($l['date']), '   ' . $l['name'], self::cell($l['value'], $r['unit']), null, $l['note']];
                }
            }
        }
        return $rows;
    }

    // --- Bereiche ----------------------------------------------------------------------

    private function about(array $people, ?string $who): array
    {
        $rows = [];
        if (count($this->people) === 2) {
            $rows[] = self::row('veranlagung', 'Veranlagung', $this->joint ? 'gemeinsam' : 'getrennt', 'text',
                $this->joint ? 'Beide in einer Erklärung; Taxfix fragt nacheinander nach dir und deinem Partner.' : 'Jeder füllt eine eigene Erklärung aus.');
        }
        foreach ($people as $x) {
            $rows[] = self::row("angestellt-{$x['profile']['id']}", "Situation {$x['profile']['name']}", 'angestellt', 'text', 'Damit erscheint bei Taxfix der Bereich „Job“.');
        }
        if ($this->kids) {
            $rows[] = self::row('kinder', 'Kinder', count($this->kids), 'zahl', implode(', ', array_column($this->kids, 'name')));
        }
        return self::section('Über dich', $who, $rows);
    }

    private function job(array $x): array
    {
        $w = $x['work'];
        $s = $w['settings'];
        $pid = $x['profile']['id'];
        $key = fn (string $name) => "job-$pid-$name";
        $rows = [];
        $c = $w['certificate'];
        $gross = $c['gross_cents'] ?? ($s['withheld_cents'] !== null ? $s['wage_cents'] : null);
        $tax = $c['tax_cents'] ?? $s['withheld_cents'];
        $from = $c ? (($c['count'] ?? 1) > 1 ? "Summe aus {$c['count']} Bescheinigungen; bei Taxfix jede einzeln anlegen." : 'laut Lohnsteuerbescheinigung') : 'von Hand eingetragen';
        if ($gross !== null) {
            $rows[] = self::row($key('brutto'), 'Bruttoarbeitslohn (Zeile 3)', $gross, 'euro', "$from. Bescheinigung in Taxfix fotografieren oder hochladen und diesen Wert vergleichen.");
        }
        if ($tax !== null) {
            $rows[] = self::row($key('lohnsteuer'), 'Einbehaltene Lohnsteuer (Zeile 4)', $tax, 'euro', $from);
        }
        if ($w['office_days'] && $s['km']) {
            $rows[] = self::row($key('buerotage'), 'Arbeitsweg: Tage im Büro', $w['office_days'], 'tage',
                'Den Vorschlag von Taxfix damit überschreiben. Feiertage, Urlaub, Krankheit, Homeoffice und Dienstreisen sind schon abgezogen, also dort nicht noch einmal abziehen.');
            $rows[] = self::row($key('km'), 'Arbeitsweg: einfache Entfernung', (int) floor($s['km']), 'km', 'Es zählen nur volle Kilometer.');
            $rows[] = self::row($key('fahrzeug'), 'Arbeitsweg: Verkehrsmittel', $s['own_car'] ? 'Auto' : 'nicht mit eigenem Auto', 'text');
        }
        if ($w['home_days']) {
            $rows[] = self::row($key('homeoffice'), 'Homeoffice-Tage', min(210, $w['home_days']), 'tage',
                '„Homeoffice-Pauschale“ wählen (kein eigenes Arbeitszimmer).' . ($w['home_days'] > 210 ? " Von {$w['home_days']} Tagen zählen höchstens 210." : ''));
        }
        array_push($rows, ...$this->trips($w['trips'], $key));
        $rest = array_filter($x['entries'], fn ($e) => $e['kind'] === 'werbung' && $e['source'] !== 'work' && !$e['skip']);
        foreach (self::group(array_filter($rest, fn ($e) => $e['cents'] !== null), self::JOB, 'Weitere Arbeitskosten') as $label => $list) {
            $rows[] = $this->money($key($label), $label, $list, self::JOB_HINTS[$label] ?? null);
        }
        if ($events = array_filter($rest, fn ($e) => $e['cents'] === null)) {
            $rows[] = $this->visits($key('termine'), 'Berufliche Termine', $events, 'Fahrten zu diesen Terminen lassen sich als Reisekosten angeben, wenn sie noch nicht unter Dienstreisen stehen.');
        }
        $sum = TaxSheet::sum($x['entries'], 'werbung');
        $low = $sum > 0 && $sum <= TaxSimulation::ALLOWANCE * 100;
        return self::section('Job', $x['profile']['name'], $rows, $low
            ? 'Zusammen bisher ' . self::text($sum) . '. Bis 1.230 € setzt das Finanzamt ohnehin den Pauschbetrag an, die Kosten einzutragen bringt dann nichts.' : null);
    }

    private function trips(array $trips, \Closure $key): array
    {
        $trips = array_values(array_filter($trips, fn ($t) => !$t['reimbursed'] && ($t['drive_km'] || $t['meal_cents'] || $t['refund_cents'])));
        $rows = [];
        $sum = function (string $name, string $label, string $field, string $unit, ?string $hint) use ($trips, $key, &$rows): void {
            $list = array_filter($trips, fn ($t) => $t[$field] > 0);
            if ($list) {
                $rows[] = self::row($key($name), $label, array_sum(array_column($list, $field)), $unit, $hint, array_map(fn ($t) => ['name' => $t['place'], 'date' => $t['from'],
                    'value' => $t[$field], 'note' => $t['to'] !== $t['from'] ? 'bis ' . self::de($t['to']) : null], array_values($list)));
            }
        };
        $sum('reise-km', 'Dienstreisen: gefahrene Kilometer', 'drive_km', 'km', 'Hin und zurück, mit eigenem Auto. Unter Reisekosten „anderer Ort (Dienstreise, Kunde)“ wählen, nicht beim Arbeitsweg.');
        $sum('reise-teil', 'Dienstreisen: Tage über 8 Stunden, An- und Abreise', 'meal_part_days', 'tage', 'Verpflegung, 14 € je Tag. Gestelltes Essen bei Taxfix angeben, es kürzt die Pauschale.');
        $sum('reise-voll', 'Dienstreisen: volle Tage (24 Stunden)', 'meal_full_days', 'tage', 'Verpflegung, 28 € je Tag.');
        $sum('reise-erstattet', 'Dienstreisen: vom Arbeitgeber erstattet', 'refund_cents', 'euro', 'Vollständig erstattete Reisen sind schon weggelassen.');
        return $rows;
    }

    private function children(array $entries, array $people, ?string $who): array
    {
        $rows = [];
        $care = array_filter($entries, fn ($e) => $e['kind'] === 'sonder' && $e['cents'] !== null && TaxSimulation::specialRule($e['source'], $e['name'], $e['category']) === 'betreuung');
        $hint = 'Voller Betrag, Taxfix rechnet die 80 % und den Höchstbetrag selbst. Nur Betreuung, kein Essensgeld, und nur Überweisungen.'
            . ($this->joint || count($this->people) < 2 ? '' : ' Hier steht deine Hälfte.');
        foreach ($this->kids + [0 => ['name' => null]] as $kid => $p) {
            $list = [];
            foreach ($care as $e) {
                // Anteil dieses Kindes, bei getrennten Erklärungen je Elternteil die Hälfte; ohne Kind (0) die Anteile der Eltern
                $persons = (array) $e['persons'];
                $cents = 0;
                foreach ($people as $x) {
                    $cents += $kid ? $this->half($persons[$kid] ?? 0, $x['profile']['id']) : ($persons[$x['profile']['id']] ?? 0);
                }
                if ($cents) {
                    $list[] = ['share' => $cents] + $e;
                }
            }
            if ($list) {
                $rows[] = $this->money('betreuung-' . ($who ?? '') . "-$kid", 'Kinderbetreuung' . ($kid ? " {$p['name']}" : ', keinem Kind zugeordnet'), $list, $hint);
            }
        }
        return self::section('Kinder', $who, $rows);
    }

    private function costs(array $entries, array $people, ?string $who): array
    {
        $key = fn (string $name) => 'ausgaben-' . ($who ?? '') . "-$name";
        $of = fn (string $kind) => array_filter($entries, fn ($e) => $e['kind'] === $kind && $e['cents']);   // ohne voll Erstattetes
        $rows = [];
        foreach (self::group(array_filter($of('belastung'), fn ($e) => $e['source'] !== 'event'), self::HEALTH, 'Arzt und Behandlungen') as $label => $list) {
            $rows[] = $this->money($key($label), "Krankheitskosten: $label", $list, 'Nur was ihr selbst bezahlt habt, ohne Erstattung der Krankenkasse. Den Eigenanteil rechnet Taxfix.');
        }
        if ($visits = array_filter($entries, fn ($e) => $e['kind'] === 'belastung' && $e['source'] === 'event')) {
            $rows[] = $this->visits($key('fahrten'), 'Krankheitskosten: Fahrten zum Arzt', $visits,
                'Taxfix fragt je Arzt oder Klinik nach Ziel, Verkehrsmittel, Strecke und Anzahl der Fahrten. Eine Fahrt ist hier ein Termin, also hin und zurück.');
            if ($cents = array_sum(array_column($visits, 'share'))) {
                $rows[] = self::row($key('fahrten-km'), 'Krankheitskosten: gefahrene Kilometer zum Arzt', round($cents / EventTax::KM_CENTS, 1), 'km',
                    'Hin und zurück, zusammen ' . self::text($cents) . ' (0,30 € je km). Taxfix setzt die Pauschale selbst an, also mit diesem Betrag vergleichen und die Fahrten nicht zusätzlich als Betrag eintragen.'
                    . ($who !== null ? ' Bei Terminen der Kinder steht hier deine Hälfte.' : ''));
            }
        }
        $craft = fn (array $e) => preg_match(TaxSimulation::CRAFT, "{$e['name']} {$e['category']}") === 1;
        $labor = 'Nur der Arbeitslohn mit Mehrwertsteuer, kein Material. Nur Rechnungen, die überwiesen wurden.';
        foreach (['Handwerker' => array_filter($of('haushalt'), $craft), 'Haushaltsnahe Dienstleistungen' => array_filter($of('haushalt'), fn ($e) => !$craft($e))] as $label => $list) {
            if ($list) {
                $rows[] = $this->money($key($label), $label, $list, $labor);
            }
        }
        $special = array_filter($of('sonder'), fn ($e) => TaxSimulation::specialRule($e['source'], $e['name'], $e['category']) !== 'betreuung');
        foreach (self::group($special, self::SPECIAL, 'Weitere Sonderausgaben') as $label => $list) {
            $rows[] = $this->money($key($label), $label, $list, self::SPECIAL_HINTS[$label] ?? null);
        }
        if ($events = array_filter($entries, fn ($e) => $e['cents'] === null && in_array($e['kind'], ['sonder', 'haushalt'], true))) {
            $rows[] = $this->visits($key('termine'), 'Weitere Termine', $events, 'Termine mit Haken, ohne Betrag.');
        }
        return self::section('Ausgaben', $who, $rows);
    }

    /** Was vor dem Ausfüllen noch fehlt. */
    private function openPoints(): void
    {
        $current = (int) substr($this->data['today'], 0, 4);
        if ($this->year >= $current) {
            $this->todo[] = "{$this->year} ist noch nicht vorbei: Die Werte ändern sich noch, ausfüllen lohnt sich erst nach Jahresende.";
        }
        foreach ($this->people as $x) {
            ['profile' => ['name' => $name], 'work' => $w] = $x;
            if ($this->year < $current && !$w['certificate']) {
                $this->todo[] = "$name: Lohnsteuerbescheinigung fehlt noch (kommt meist bis Ende Februar vom Arbeitgeber).";
            }
            if (!$w['settings']['km'] && $w['office_days']) {
                $this->todo[] = "$name: Entfernung zum Büro fehlt („Angaben ändern“).";
            }
            if (!$w['settings']['vacation_days']) {
                $this->todo[] = "$name: Urlaubstage stehen auf 0, dadurch sind es zu viele Bürotage („Angaben ändern“).";
            }
        }
        $tax = $this->data['tax'];
        if ($n = count(array_filter($tax, fn ($e) => $e['kind'] === null))) {
            $this->todo[] = $n === 1 ? '1 Eintrag hat noch keine Steuerart und fehlt hier.' : "$n Einträge haben noch keine Steuerart und fehlen hier.";
        }
        if ($n = count(array_filter($tax, fn ($e) => $e['source'] === 'event' && $e['kind'] === 'belastung' && $e['cents'] === null))) {
            $this->todo[] = ($n === 1 ? '1 Arzttermin hat' : "$n Arzttermine haben") . ' keine Kilometer in der Notiz, die Fahrtkosten fehlen dort (einfache Strecke eintragen, z. B. „4 km“).';
        }
        foreach ($tax as $e) {
            if ($e['kind'] === 'haushalt' && $e['part_cents'] === null && in_array($e['source'], ['item', 'expense'], true)) {
                $this->todo[] = "„{$e['name']}“: Arbeitslohn laut Rechnung eintragen (Eintrag unten antippen), bisher steht der ganze Betrag da.";
            }
        }
    }

    // --- Bausteine ---------------------------------------------------------------------

    /** Anteil eines Elternteils an einem Kinderbetrag (Rundung wie TaxSheet::people()). */
    private function half(int $cents, int $pid): int
    {
        $n = count($this->people);
        foreach ($this->people as $i => $x) {
            $part = (int) floor($cents / ($n - $i) + 0.5);
            if ($x['profile']['id'] === $pid) {
                return $part;
            }
            $cents -= $part;
        }
        return 0;
    }

    /** Einträge der Personen einer Erklärung zusammengeführt, share = Summe ihrer Anteile. */
    private function merged(array $people): array
    {
        $out = [];
        foreach ($people as $x) {
            foreach ($x['entries'] as $e) {
                if ($e['source'] === 'work') {
                    continue;
                }
                $id = "{$e['source']}-{$e['id']}";
                $out[$id] = ['share' => ($out[$id]['share'] ?? 0) + $e['share']] + $e;
            }
        }
        return array_values($out);
    }

    /** @param array<string,string> $words Stichworte je Gruppe @return array<string,list<array<string,mixed>>> in der Reihenfolge der Gruppen */
    private static function group(array $entries, array $words, string $rest): array
    {
        $out = array_fill_keys([...array_keys($words), $rest], []);
        foreach ($entries as $e) {
            $label = $rest;
            foreach ([$e['name'], $e['category']] as $text) {
                foreach ($words as $name => $pattern) {
                    if ($pattern !== '' && preg_match("/$pattern/iu", $text)) {
                        $label = $name;
                        break 2;
                    }
                }
            }
            $out[$label][] = $e;
        }
        return array_filter($out);
    }

    private function money(string $key, string $label, array $list, ?string $hint): array
    {
        $lines = array_map(function (array $e): array {
            $note = [];
            if (($e['refund_cents'] ?? 0) > 0) {
                $note[] = 'Rechnung ' . self::text($e['paid_cents'] ?? $e['full_cents']) . ', erstattet ' . self::text($e['refund_cents']);
            } elseif ($e['part_cents'] !== null) {
                $note[] = 'Teil von ' . self::text($e['full_cents']);
            }
            if ($e['share'] !== $e['cents']) {
                $note[] = 'Anteil von ' . self::text($e['cents']);
            }
            return ['name' => $e['name'], 'date' => $e['date'], 'value' => $e['share'], 'note' => implode(' · ', $note) ?: null];
        }, array_values($list));
        return self::row($key, $label, array_sum(array_column($list, 'share')), 'euro', $hint, $lines);
    }

    /** Termine ohne Betrag: Anzahl der Fahrten je Ziel. */
    private function visits(string $key, string $label, array $events, string $hint): array
    {
        $lines = [];
        foreach ($events as $e) {
            $km = $e['driven_km'] ?? null;
            $place = $km === null ? $e['note'] : implode(' · ', array_filter([$e['place'], EventTax::km($km / 2) . ' einfach']));
            $at = mb_strtolower("{$e['name']}|$place");
            $lines[$at] ??= ['name' => $e['name'], 'date' => null, 'value' => 0, 'note' => [], 'place' => $place];
            $lines[$at]['value']++;
            $lines[$at]['note'][] = substr(self::de($e['date']), 0, 6);
        }
        $lines = array_map(fn ($l) => ['name' => $l['name'], 'date' => null, 'value' => $l['value'],
            'note' => implode(' · ', array_filter([$l['place'], 'am ' . implode(', ', $l['note'])]))], array_values($lines));
        return self::row($key, $label, count($events), 'fahrten', $hint, $lines);
    }

    private static function row(string $key, string $label, int|float|string $value, string $unit, ?string $hint = null, array $lines = []): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'unit' => $unit, 'hint' => $hint, 'lines' => $lines];
    }

    private static function section(string $title, ?string $who, array $rows, ?string $note = null): array
    {
        return ['title' => $title, 'who' => $who, 'note' => $note, 'rows' => $rows];
    }

    private static function unit(string $unit): ?string
    {
        return ['tage' => 'Tage', 'km' => 'km', 'fahrten' => 'Fahrten', 'euro' => '€'][$unit] ?? null;
    }

    private static function cell(mixed $value, string $unit, bool $bold = false): mixed
    {
        return $unit === 'euro' ? ['v' => $value / 100, 's' => $bold ? Xlsx::EURO_BOLD : Xlsx::EURO] : $value;
    }

    private static function text(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.') . ' €';
    }

    private static function de(string $day): string
    {
        return (new DateTimeImmutable($day))->format('d.m.Y');
    }
}
