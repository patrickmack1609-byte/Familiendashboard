<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;

/**
 * Blatt „Steuererklärung“ im Jahresabschluss: alles aus dem gleichnamigen Reiter der Budgetplanung je Person
 * (Summen, Arbeitstage, Lohnsteuer und Simulation, Dienstreisen, alle Einträge). Zuordnung wie taxPeople() und
 * taxInput() in public/planung.js: Kinderkosten gehen je zur Hälfte an die Eltern.
 */
final class TaxSheet
{
    private const KINDS = ['werbung' => 'Werbungskosten', 'sonder' => 'Sonderausgaben', 'belastung' => 'Außergewöhnliche Belastungen',
        'haushalt' => 'Haushaltsnahe Leistungen'];
    private const SOURCES = ['item' => 'Fixkosten', 'expense' => 'Ausgabe', 'manual' => 'von Hand eingetragen', 'event' => 'Termin', 'work' => 'Arbeitstage'];
    private const CLASSES = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI'];
    private const WAGES = ['bescheinigung' => 'Lohnsteuerbescheinigung', 'hand' => 'von Hand eingetragen', 'hochrechnung' => 'Hochrechnung', 'schaetzung' => 'aus Gehältern geschätzt'];
    private const WEEKDAYS = [1 => 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    public const WIDTHS = [44, 25, 25, 17, 28, 20, 20, 16, 16, 44];

    /** @var list<array{profile:array<string,mixed>,work:array<string,mixed>,entries:list<array<string,mixed>>}> */
    private array $people;

    /** @param array<string,mixed> $data Planning::overview() */
    public function __construct(private readonly array $data, private readonly DateTimeImmutable $today)
    {
        $this->people = self::people($data);
    }

    /** Ändert sich, sobald sich eine Zahl oder ein Eintrag des Blattes ändert (nicht mit dem Stand-Datum). */
    public function signature(): string
    {
        return hash('sha256', (string) json_encode(array_slice($this->rows(), 2)));
    }

    /** @return list<list<mixed>> */
    public function rows(): array
    {
        $year = $this->data['year'];
        $rows = [[['v' => "Steuererklärung $year", 's' => Xlsx::TITLE]],
            [['v' => 'Stand ' . $this->today->format('d.m.Y') . ', Schätzung der App, keine Steuerberatung. Kinderkosten je zur Hälfte bei den Eltern.', 's' => Xlsx::QUIET]]];
        if (!$this->people) {
            return $rows;
        }
        $this->sums($rows);
        $this->days($rows);
        $this->simulation($rows);
        $this->trips($rows);
        $this->entries($rows);
        return $rows;
    }

    // --- Abschnitte --------------------------------------------------------------------

    private function sums(array &$rows): void
    {
        $this->head($rows, 'Summen je Steuerart', 'Hinweis');
        foreach (self::KINDS as $kind => $label) {
            $this->euros($rows, $label, array_map(fn ($x) => self::sum($x['entries'], $kind), $this->people), $kind === 'werbung' ? 'wirken erst über 1.230 € je Person' : null);
        }
        $open = count(array_unique(array_merge(...array_map(fn ($x) => array_map(fn ($e) => "{$e['source']}-{$e['id']}",
            array_values(array_filter($x['entries'], fn ($e) => $e['kind'] === null))), $this->people))));
        if ($open) {
            $rows[] = [['v' => "$open " . ($open === 1 ? 'Eintrag hat' : 'Einträge haben') . ' noch keine Steuerart und zählen nicht mit.', 's' => Xlsx::QUIET]];
        }
    }

    private function days(array &$rows): void
    {
        $this->head($rows, 'Arbeitstage', 'Hinweis', total: false);
        $line = function (string $label, callable $value, ?string $note = null, int $style = Xlsx::TEXT) use (&$rows): void {
            $rows[] = [$style === Xlsx::BOLD ? ['v' => $label, 's' => $style] : $label, ...array_map(fn ($x) => ['v' => $value($x['work'], $x['work']['settings']), 's' => $style], $this->people), null, $note];
        };
        $line('Wochentage', fn ($w, $s) => implode(', ', array_map(fn ($d) => self::WEEKDAYS[$d], $s['weekdays'])));
        $line('Arbeitstage ohne Feiertage', fn ($w) => $w['work_days'], 'Feiertage in Bayern');
        $line('Feiertage an Arbeitstagen', fn ($w) => $w['holidays'], 'schon abgezogen');
        $line('− Homeoffice laut Kalender', fn ($w) => $w['home_calendar_days'] - $w['home_off_days']);
        $line('− Homeoffice, nicht im Kalender', fn ($w, $s) => $s['extra_home_days']);
        $line('− Dienstreisen', fn ($w) => $w['trip_days']);
        $line('− Urlaub', fn ($w, $s) => $s['vacation_days']);
        $line('− Krank', fn ($w, $s) => $s['sick_days']);
        $line('Bürotage', fn ($w) => $w['office_days'], null, Xlsx::BOLD);
        $line('Homeoffice-Tage für die Pauschale', fn ($w) => $w['home_days'], 'auch an sonst freien Wochentagen; höchstens 210 zählen');
        $line('Entfernung zum Büro (km einfach)', fn ($w, $s) => $s['km'], 'es zählen volle Kilometer');
        $this->euros($rows, 'Fahrten ins Büro', array_map(fn ($x) => $x['work']['commute_cents'], $this->people));
        $this->euros($rows, 'Homeoffice-Pauschale', array_map(fn ($x) => $x['work']['home_cents'], $this->people));
        $this->euros($rows, 'Dienstreisen', array_map(fn ($x) => array_sum(array_column($x['work']['trips'], 'cents')), $this->people));
    }

    private function simulation(array &$rows): void
    {
        $year = $this->data['year'];
        $input = $this->input();
        $kids = count(array_filter($this->data['profiles'], fn ($p) => $p['role'] !== 'parent'));
        $joint = $this->data['work']['joint'];
        $sim = TaxSimulation::simulate($year, $input, $kids, $joint);
        $this->head($rows, 'Lohnsteuer und Simulation', 'Hinweis');
        $rows[] = ['Steuerklasse', ...array_map(fn ($p) => self::CLASSES[$p['cls']], $input)];
        $rows[] = ['Lohnsteuer laut', ...array_map(fn ($p) => self::WAGES[$p['from']], $input)];
        $euro = function (string $label, array $values) use (&$rows): void {
            $this->euros($rows, $label, array_map(fn ($v) => $v * 100, $values));
        };
        $euro('Bruttoarbeitslohn (Zeile 3)', array_column($input, 'gross'));
        $euro('Einbehaltene Lohnsteuer (Zeile 4)', array_column($input, 'withheld'));
        $together = count($sim['parts']) < count($input);
        $rows[] = ['Veranlagung', ...array_fill(0, count($input), null), count($input) === 2 ? ($joint ? 'gemeinsam' : 'getrennt') : 'einzeln'];
        foreach (['taxable' => 'Zu versteuerndes Einkommen', 'tax' => 'Einkommensteuer im Jahr', 'refund' => 'Rückerstattung (minus = Nachzahlung)'] as $key => $label) {
            if ($together) {
                $rows[] = [['v' => $label, 's' => $key === 'refund' ? Xlsx::BOLD : Xlsx::TEXT], ...array_fill(0, count($input), null),
                    ['v' => $sim[$key], 's' => $key === 'refund' ? Xlsx::EURO_BOLD : Xlsx::EURO]];
            } else {
                $euro($label, array_column($sim['parts'], $key));
            }
        }
        if (count($input) === 2) {
            $other = TaxSimulation::simulate($year, $input, $kids, !$joint);
            $rows[] = ['Zum Vergleich ' . ($joint ? 'getrennt' : 'gemeinsam') . ' veranlagt', null, null, ['v' => $other['refund'], 's' => Xlsx::EURO]];
        }
        if (TaxSimulation::year($year) !== $year) {
            $rows[] = [['v' => "Vorläufig mit den Steuerwerten von " . TaxSimulation::year($year) . ' gerechnet.', 's' => Xlsx::QUIET]];
        }
    }

    private function trips(array &$rows): void
    {
        $this->columns($rows, ['Dienstreisen', 'Person', 'Von', 'Bis', 'Entfernung einfach (km)', 'Fahrt', 'Verpflegung', 'Erstattet', 'Zählt', 'Hinweis']);
        $a = count($rows) + 1;
        foreach ($this->people as $x) {
            foreach ($x['work']['trips'] as $t) {
                $rows[] = [$t['place'], $x['profile']['name'], self::de($t['from']), self::de($t['to']), $t['km'], self::euro($t['drive_cents']), self::euro($t['meal_cents']),
                    $t['reimbursed'] ? 'vollständig' : self::euro($t['refund_cents']), self::euro($t['cents']),
                    $t['reimbursed'] ? 'vom Arbeitgeber erstattet, zählt nicht' : ($t['own_car'] ? null : 'nicht mit eigenem Auto')];
            }
        }
        $this->total($rows, $a, 8, 'keine Dienstreisen');
    }

    private function entries(array &$rows): void
    {
        $this->columns($rows, ['Alle Einträge', 'Person', 'Datum', 'Betrag', 'Steuerart', 'Herkunft', 'Kategorie', null, null, 'Hinweis']);
        $a = count($rows) + 1;
        foreach ($this->people as $x) {
            foreach ([...array_keys(self::KINDS), null] as $kind) {
                foreach ($x['entries'] as $e) {
                    if ($e['kind'] !== $kind) {
                        continue;
                    }
                    $hint = match (true) {
                        !empty($e['skip']) => 'zählt nicht, mit der Entfernungspauschale abgegolten',
                        $kind === 'sonder' && TaxSimulation::specialRule($e['source'], $e['name'], $e['category']) === 'nein' => 'in der Simulation nicht gezählt',
                        default => null,
                    };
                    $rows[] = [$e['name'], $x['profile']['name'], $e['date'] ? self::de($e['date']) : null, $e['cents'] === null ? null : self::euro($e['share']),
                        self::KINDS[$kind] ?? 'noch zuordnen', self::SOURCES[$e['source']], $e['category'], null, null, implode(' · ', array_filter([$hint, $e['note']]))];
                }
            }
        }
        if (count($rows) < $a) {
            $rows[] = ['keine Einträge'];
        }
    }

    // --- Zuordnung wie in der App --------------------------------------------------------

    /**
     * Einträge je Elternteil; share = Anteil in Cent, Kinderkosten je zur Hälfte.
     * @param array<string,mixed> $data Planning::overview()
     * @return list<array{profile:array<string,mixed>,work:array<string,mixed>,entries:list<array<string,mixed>>}>
     */
    public static function people(array $data): array
    {
        $parents = array_values(array_filter($data['profiles'], fn ($p) => $p['role'] === 'parent'));
        $ids = array_column($parents, 'id');
        $people = array_map(fn ($p) => ['profile' => $p, 'work' => $data['work']['persons'][(string) $p['id']], 'entries' => []], $parents);
        foreach ($people ? $data['tax'] : [] as $e) {
            $shares = [];
            foreach ((array) $e['persons'] as $pid => $cents) {
                if (in_array((int) $pid, $ids, true)) {
                    $shares[(int) $pid] = ($shares[(int) $pid] ?? 0) + $cents;
                    continue;
                }
                $rest = $cents;
                foreach ($ids as $i => $id) {
                    $part = (int) floor($rest / (count($ids) - $i) + 0.5);
                    $shares[$id] = ($shares[$id] ?? 0) + $part;
                    $rest -= $part;
                }
            }
            foreach ($people as &$x) {
                if (isset($shares[$x['profile']['id']])) {
                    // Die Entfernungspauschale gilt die Fahrten zur Arbeit ab
                    $skip = $x['work']['commute_cents'] && $e['kind'] === 'werbung' && $e['source'] !== 'event' && preg_match('/pendel/i', "{$e['name']} {$e['category']}");
                    $x['entries'][] = ['share' => $shares[$x['profile']['id']], 'skip' => (bool) $skip] + $e;
                }
            }
            unset($x);
        }
        foreach ($people as &$x) {
            array_push($x['entries'], ...self::workEntries($x['work']));
        }
        return $people;
    }

    private static function workEntries(array $w): array
    {
        $line = fn (string $name, int $cents, string $note) => ['source' => 'work', 'id' => $name, 'name' => $name, 'category' => '', 'kind' => 'werbung',
            'date' => null, 'cents' => $cents, 'share' => $cents, 'note' => $note];
        $days = fn (int $n) => $n . ($n === 1 ? ' Tag' : ' Tage');
        $out = [$line('Fahrten ins Büro', $w['commute_cents'], $days($w['office_days']) . ', ' . (int) $w['settings']['km'] . ' km einfach'),
            $line('Homeoffice-Pauschale', $w['home_cents'], $days($w['home_days']) . ', 6 € je Tag')];
        foreach ($w['trips'] as $t) {
            $out[] = $line("Dienstreise {$t['place']}", $t['cents'], self::de($t['from']) . ($t['to'] !== $t['from'] ? ' bis ' . self::de($t['to']) : ''));
        }
        return array_values(array_filter($out, fn ($e) => $e['cents'] > 0));
    }

    /** Eingaben der Simulation je Person in Euro. @return list<array<string,mixed>> */
    private function input(): array
    {
        $kids = count(array_filter($this->data['profiles'], fn ($p) => $p['role'] !== 'parent'));
        return array_map(function (array $x) use ($kids): array {
            $p = ['id' => $x['profile']['id'], 'cls' => $x['work']['settings']['tax_class'], 'werbung' => self::sum($x['entries'], 'werbung') / 100,
                'belastung' => self::sum($x['entries'], 'belastung') / 100, 'sonder' => 0, 'betreuung' => 0, 'haushalt' => 0, 'handwerk' => 0] + $this->wage($x, $kids);
            foreach ($x['entries'] as $e) {
                if ($e['kind'] === 'sonder' && ($rule = TaxSimulation::specialRule($e['source'], $e['name'], $e['category'])) !== 'nein') {
                    $p[$rule === 'voll' ? 'sonder' : 'betreuung'] += $e['share'] / 100;
                } elseif ($e['kind'] === 'haushalt') {
                    $p[preg_match(TaxSimulation::CRAFT, "{$e['name']} {$e['category']}") ? 'handwerk' : 'haushalt'] += $e['share'] / 100;
                }
            }
            return $p;
        }, $this->people);
    }

    /** Wie wageInput() in public/planung.js. @return array{gross:float,withheld:float,from:string} */
    private function wage(array $x, int $kids): array
    {
        $work = $x['work'];
        if ($work['certificate']) {
            return ['gross' => $work['certificate']['gross_cents'] / 100, 'withheld' => $work['certificate']['tax_cents'] / 100, 'from' => 'bescheinigung'];
        }
        $eur = fn (?int $c) => $c === null ? null : $c / 100;
        $s = $work['settings'];
        $year = $this->data['year'];
        $running = $year >= (int) $this->today->format('Y');
        $p = TaxSimulation::projectYear(['year' => $year, 'current' => $running, 'cls' => $s['tax_class'], 'kids' => $kids, 'recent' => array_map($eur, $work['recent_gross_cents']),
            'months' => array_map(fn ($m) => ['gross' => $m['gross_cents'] / 100, 'source' => $m['source']], $this->data['salaries'][(string) $x['profile']['id']]),
            'slips' => array_map(fn ($r) => ['month' => (int) substr($r['month'], 5), 'taxGross' => $eur($r['tax_gross_cents']), 'tax' => $eur($r['tax_cents']),
                'taxGrossYtd' => $eur($r['tax_gross_ytd_cents']), 'taxYtd' => $eur($r['tax_ytd_cents'])], $work['slips'])]);
        if (!$running && $s['withheld_cents'] !== null) {
            return ['gross' => $eur($s['wage_cents']) ?? $p['gross'], 'withheld' => $eur($s['withheld_cents']), 'from' => 'hand'];
        }
        return ['gross' => $p['gross'], 'withheld' => $p['withheld'], 'from' => $running ? 'hochrechnung' : 'schaetzung'];
    }

    // --- Zellen --------------------------------------------------------------------------

    public static function sum(array $entries, string $kind): int
    {
        return array_sum(array_map(fn ($e) => $e['kind'] === $kind && empty($e['skip']) ? $e['share'] : 0, $entries));
    }

    private function head(array &$rows, string $title, string $note, bool $total = true): void
    {
        $this->columns($rows, [$title, ...array_map(fn ($x) => $x['profile']['name'], $this->people), $total ? 'Gesamt' : null, $note]);
    }

    /** @param list<?string> $labels */
    private function columns(array &$rows, array $labels): void
    {
        $rows[] = [];
        $rows[] = array_map(fn ($l) => ['v' => $l, 's' => Xlsx::HEAD], $labels);
    }

    /** Zeile mit einem Betrag je Person (Cent) und Summe. */
    private function euros(array &$rows, string $label, array $cents, ?string $note = null): void
    {
        $r = count($rows) + 1;
        $rows[] = [$label, ...array_map(self::euro(...), $cents),
            ['v' => array_sum($cents) / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(B$r:" . Xlsx::col(count($cents)) . "$r)"], $note];
    }

    private function total(array &$rows, int $first, int $col, string $empty): void
    {
        $last = count($rows);
        if ($last < $first) {
            $rows[] = [$empty];
            return;
        }
        $c = Xlsx::col($col);
        $rows[] = [['v' => 'Summe', 's' => Xlsx::BOLD], ...array_fill(0, $col - 1, null),
            ['v' => array_sum(array_map(fn ($r) => $r[$col]['v'], array_slice($rows, $first - 1))), 's' => Xlsx::EURO_BOLD, 'f' => "SUM($c$first:$c$last)"]];
    }

    private static function euro(int|float $cents): array
    {
        return ['v' => $cents / 100, 's' => Xlsx::EURO];
    }

    private static function de(string $day): string
    {
        return (new DateTimeImmutable($day))->format('d.m.Y');
    }
}
