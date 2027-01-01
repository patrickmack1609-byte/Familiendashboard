<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Budgetplanung (nur Eltern): feste Posten mit Aufschlüsselung auf die Personen,
 * Gehalt je Monat (erfasst oder simuliert), Lebensmittel und Konsum aus den Ausgaben
 * und Kredite mit tagesaktuellem Restwert.
 *
 * Alle Beträge in Cent. Ein Jahresbetrag zählt wie in der Excel-Vorlage je Monat zu einem Zwölftel.
 */
final class Planning
{
    public const SPLITS = ['alle', 'erwachsene', 'auswahl', 'person', 'ausgaben'];
    public const INTERVALS = ['monat' => 1, 'quartal' => 3, 'halbjahr' => 6, 'jahr' => 12, 'jahr3' => 36];
    /** Arten von Schulden: Ratenkredit, Kreditkarte, Dispo (bei Karte und Dispo schwankt die Rückzahlung je Monat). */
    public const LOAN_KINDS = ['kredit', 'karte', 'dispo'];
    /** Vorgabe für neue Datenbanken; danach in den Einstellungen änderbar (Tabelle plan_categories). */
    public const CATEGORIES = ['Wohnen', 'Versicherung', 'Vorsorge', 'Schuldentilgung', 'Konsum', 'Lebensmittel', 'Auto',
        'Sparen', 'Pendelkosten', 'Kinder', 'Divers'];
    /** Kostenart der festen Einnahmen (Kindergeld usw.); keine Kostenart der Fixkosten. */
    public const INCOME_CATEGORY = 'Einkommen';
    /** Steuerarten für den Reiter „Steuererklärung“ (Bezeichnungen in public/planung.js). */
    public const TAX_KINDS = ['werbung', 'sonder', 'belastung', 'haushalt'];
    /** Vorschlag der Steuerart nach Stichwort; die erste passende Zeile gewinnt. */
    private const TAX_WORDS = [
        'werbung' => 'pendel|gewerkschaft|ig metall|ver\.di|berufskleidung|arbeitskleidung|berufsverband|berufshaftpflicht|arbeitsmittel|arbeitszimmer|homeoffice'
            . '|fachliteratur|fachbuch|fortbildung|weiterbildung|seminar|bewerbung|dienstreise|rechts?schutz',
        'sonder' => '(?<!hausrat)versicherung|haftpflicht|vorsorge|riester|rürup|rente|spende|kirchensteuer|kinderbetreuung|krippe|kindergarten|kita|tagesmutter|\bhort\b|schulgeld',
        'haushalt' => 'handwerker|haushaltshilfe|putzhilfe|gebäudereinigung|gärtner|schornstein|kaminkehrer|hausmeister',
        'belastung' => 'arznei|medikament|medizin|apotheke|arzt|ärzt|zahn|kiefer|orthop|brille|optiker|hörgerät|therapie|therapeut|physio|krankenhaus|klinik|\bkur\b|\breha',
    ];
    private const OUTLOOK_MONTHS = 60;

    /** @var list<array<string,mixed>>|null */
    private ?array $profiles = null;
    /** @var array<int,array<string,mixed>> berechnete Kredite je id */
    private array $loanCache = [];
    /** @var array<string,array<int,int>> Ausgaben je Monat und Kategorie */
    private array $expenseCache = [];
    /** @var array<string,array<string,array<string,int>>> Ausgaben je Monat, Person und Kategorie */
    private array $personCache = [];
    /** @var array<int,array<string,array<string,mixed>>>|null erfasste Gehälter je Person und Monat */
    private ?array $salaryCache = null;
    /** @var list<array<string,mixed>>|null */
    private ?array $scenarioCache = null;
    /** @var array<string,list<array<string,mixed>>>|null Sondereinnahmen je Monat */
    private ?array $extraCache = null;

    /** true = Abbuchungsdaten übergehen und alle Beträge gleichmäßig auf die Monate umlegen (Schalter „monatlich umgelegt“) */
    public bool $spread = false;

    public function __construct(private readonly PDO $pdo, private readonly DateTimeImmutable $today)
    {
    }

    /** Nach dem Schreiben: gemerkte Gehälter, Simulationen und Sondereinnahmen neu lesen. */
    private function forget(): void
    {
        $this->salaryCache = $this->scenarioCache = $this->extraCache = null;
    }

    // --- Lesen ---------------------------------------------------------------------

    /** Alles für die Ansicht eines Jahres. */
    public function overview(int $year): array
    {
        $this->syncLoanItems();
        $this->mergeExpenseItems();
        $items = $this->items();
        $loans = array_map(fn ($l) => $this->loanState($l), $this->loanRows());
        foreach ($loans as $l) {
            $this->loanCache[$l['id']] = $l;
        }
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[] = $this->month(sprintf('%04d-%02d', $year, $m), $items);
        }
        $outlook = [];
        $start = $this->today->modify('first day of this month');
        for ($i = 0; $i < self::OUTLOOK_MONTHS; $i++) {
            $ym = $start->modify("+$i month")->format('Y-m');
            $mm = $this->month($ym, $items);
            $debt = 0;
            foreach ($loans as $l) {
                $debt += $this->balanceAt($l, $ym . '-28');
            }
            $outlook[] = ['month' => $ym, 'income_cents' => $mm['income_cents'], 'expense_cents' => $mm['expense_cents'],
                'saldo_cents' => $mm['saldo_cents'], 'debt_cents' => $debt,
                'loan_rates_cents' => $mm['categories']['Schuldentilgung'] ?? 0];
        }
        $scenarios = $this->scenarios();
        $salaryMonths = [];
        foreach ($this->parents() as $p) {
            $list = [];
            for ($m = 1; $m <= 12; $m++) {
                $list[] = $this->salary((int) $p['id'], sprintf('%04d-%02d', $year, $m));
            }
            $salaryMonths[(string) $p['id']] = $list;
        }
        $data = [
            'today' => $this->today->format('Y-m-d'),
            'year' => $year,
            'spread' => $this->spread,
            'profiles' => $this->profiles(),
            'categories' => array_column($this->categories(), 'name'),
            'expense_categories' => array_map(fn ($c) => $c + ['health' => Health::isCategory($c['name']), 'tax_default' => App::taxByDefault($c['name']), 'tax_rx' => App::taxWithPrescription($c['name'])],
                $this->pdo->query('SELECT id, name, monthly_limit_cents FROM budget_categories ORDER BY name')->fetchAll()),
            'items' => $items,
            'scenarios' => $scenarios,
            'salaries' => $salaryMonths,
            'net_ratio' => array_combine(array_map(fn ($p) => (string) $p['id'], $this->parents()),
                array_map(fn ($p) => $this->netRatio((int) $p['id']), $this->parents())),
            'months' => $months,
            'extra_income' => $this->extraIncome($year),
            'loans' => $loans,
            'outlook' => $outlook,
            'trend' => $this->trend($items, $loans),
            'tax' => $this->taxEntries($year, $items),
            'health' => (new Health($this->pdo))->overview($year),
            'work' => (new WorkTax($this->pdo))->overview($year, array_map(fn ($p) => (int) $p['id'], $this->parents())),
        ];
        return $data + ['taxfix' => (new Taxfix($data))->overview()];
    }

    /**
     * Entwicklung der Fixkosten je Monat ab Start der App bis in die Zukunft (Analysen).
     * Fixkosten = alle festen Ausgaben außer dem Posten „alle erfassten Ausgaben“, monatlich umgelegt (ohne Abbuchungs-Spitzen).
     * Vergangenheit: Plan der Posten + erfasste Ausgaben. Zukunft (projected): Posten mit Laufzeiten, Kredit-Enden und
     * Betragsänderungen; die variablen Ausgaben als Mittelwert der bisher abgeschlossenen Monate.
     * Ende: das spätere aus Ende des nächsten Jahres und der letzten Kreditrate (höchstens 15 Jahre ab Start).
     */
    public function trend(array $items, array $loans): array
    {
        $current = $this->today->format('Y-m');
        $start = $this->setting('plan_start');
        if ($start === null) {
            $start = $current;
            $this->pdo->prepare("INSERT INTO settings (key, value) VALUES ('plan_start', ?) ON CONFLICT(key) DO NOTHING")->execute([$start]);
        }
        $start = min($start, $this->firstExpenseMonth() === '9999-12' ? $start : $this->firstExpenseMonth(), $current);
        $end = ((int) $this->today->format('Y') + 1) . '-12';
        foreach ($loans as $l) {
            if (!empty($l['payoff_date'])) {
                $end = max($end, substr($l['payoff_date'], 0, 7));
            }
        }
        $end = min($end, (new DateTimeImmutable($start . '-01'))->modify('+15 years -1 month')->format('Y-m'));
        $variableItem = null;
        foreach ($items as $it) {
            if ($it['split'] === 'ausgaben') {
                $variableItem = $it;
            }
        }
        // Mittelwert der erfassten Ausgaben aller abgeschlossenen Monate seit dem Start (ohne den laufenden Monat)
        $done = [];
        for ($ym = $start; $ym < $current; $ym = self::nextMonth($ym)) {
            if ($ym >= $this->firstExpenseMonth()) {
                $done[] = $this->expenses($ym);
            }
        }
        $avg = $done ? (int) round(array_sum($done) / count($done)) : null;
        $spread = $this->spread;
        $this->spread = true;
        $rows = [];
        for ($ym = $start; $ym <= $end; $ym = self::nextMonth($ym)) {
            $m = $this->month($ym, $items);
            $fixed = 0;
            foreach ($items as $it) {
                if ($it['kind'] === 'expense' && $it['split'] !== 'ausgaben') {
                    $fixed += $m['items'][(string) $it['id']]['total_cents'] ?? 0;
                }
            }
            $projected = $ym > $current;
            if (!$projected && $ym >= $this->firstExpenseMonth()) {
                $variable = $this->expenses($ym);
            } elseif ($projected && $avg !== null) {
                $variable = $avg;
            } else {   // noch keine erfassten Ausgaben: der Plan des Postens
                $variable = $variableItem ? ($m['items'][(string) $variableItem['id']]['total_cents'] ?? 0) : 0;
            }
            $rows[] = ['month' => $ym, 'fixed_cents' => $fixed, 'variable_cents' => $variable, 'projected' => $projected];
        }
        $this->spread = $spread;
        return ['start' => $start, 'current' => $current, 'average_variable_cents' => $avg, 'average_months' => count($done), 'months' => $rows];
    }

    /** Vorgeschlagene Steuerart nach Bezeichnung, dann Kategorie; null = bitte zuordnen. */
    public static function guessTaxKind(string $name, string $category = ''): ?string
    {
        foreach ([$name, $category] as $text) {
            foreach (self::TAX_WORDS as $kind => $words) {
                if (preg_match("/$words/iu", $text)) {
                    return $kind;
                }
            }
        }
        return null;
    }

    /**
     * Alles mit Haken „Steuererklärung“ in einem Jahr: erfasste Ausgaben, Fixkosten (Abbuchungen des Jahres, auch noch
     * kommende = planned_cents) und Termine (Betrag nur bei Fahrten zum Arzt
     * mit Kilometern in der Notiz). persons: Anteil je Person; ohne „Für“ gleich auf die Eltern.
     * @return list<array<string,mixed>>
     */
    public function taxEntries(int $year, array $items): array
    {
        $parents = array_map(fn ($p) => (int) $p['id'], $this->parents());
        $known = array_map(fn ($p) => (int) $p['id'], $this->profiles());
        $who = fn (array $ids): array => array_values(array_intersect($ids, $known)) ?: $parents;
        $entry = fn (string $source, int|string $id, string $name, string $category, ?string $kind, array $more): array => [
            'source' => $source, 'id' => $id, 'name' => $name, 'category' => $category,
            'kind' => $kind ?? self::guessTaxKind($name, $category), 'kind_auto' => $kind === null] + $more;
        $out = [];
        $spread = $this->spread;
        $this->spread = false;   // für die Steuer zählt, wann abgebucht wird
        foreach ($items as $item) {
            if (!$item['tax'] || $item['kind'] !== 'expense' || $item['split'] === 'ausgaben' || $item['loan_id'] !== null) {
                continue;
            }
            $persons = [];
            $planned = 0;
            for ($m = 1; $m <= 12; $m++) {
                $ym = sprintf('%04d-%02d', $year, $m);
                $now = self::effective($item, $ym);
                if (!$this->active($now, $ym)) {
                    continue;
                }
                foreach ($this->distribute($now) as $pid => $cents) {
                    $persons[$pid] = ($persons[$pid] ?? 0) + $cents;
                    $planned += $ym > $this->today->format('Y-m') ? $cents : 0;
                }
            }
            if (array_filter($persons)) {
                $out[] = $entry('item', $item['id'], $item['name'], $item['category'], $item['tax_kind'], ['date' => null, 'interval' => $item['interval'],
                    'note' => $item['note'], 'cents' => array_sum($persons), 'planned_cents' => $planned, 'persons' => $persons,
                    'part_cents' => (json_decode((string) $item['tax_parts'], true) ?: [])[$year] ?? null]);
            }
        }
        $this->spread = $spread;
        $stmt = $this->pdo->prepare('SELECT e.*, c.name AS category, h.refund_cents FROM expenses e JOIN budget_categories c ON c.id = e.category_id
            LEFT JOIN health_invoices h ON h.expense_id = e.id WHERE e.tax = 1 AND substr(e.spent_on, 1, 4) = ? ORDER BY e.spent_on, e.id');
        $stmt->execute([sprintf('%04d', $year)]);
        foreach ($stmt->fetchAll() as $e) {
            // Was die Krankenversicherung erstattet, ist keine eigene Belastung: nur die Differenz zählt
            $paid = (int) $e['amount_cents'];
            $refund = Health::isCategory($e['category']) ? min(max(0, $paid), (int) $e['refund_cents']) : 0;
            $euro = fn (int $c): string => number_format($c / 100, 2, ',', '.') . ' €';
            $out[] = $entry('expense', (int) $e['id'], $e['description'] !== '' ? $e['description'] : $e['category'], $e['category'], $e['tax_kind'],
                ['date' => $e['spent_on'], 'note' => $refund ? "Rechnung {$euro($paid)}, von der Versicherung erstattet {$euro($refund)}" : '',
                    'cents' => $paid - $refund, 'paid_cents' => $paid, 'refund_cents' => $refund, 'health' => Health::isCategory($e['category']), 'planned_cents' => 0,
                    'persons' => self::equal($paid - $refund, $who(array_map('intval', json_decode((string) $e['profile_ids'], true) ?: []))),
                    'part_cents' => $e['tax_part_cents'] === null ? null : (int) $e['tax_part_cents']]);
        }
        foreach ((new WorkTax($this->pdo))->extras($year) as $x) {
            $out[] = $entry('manual', (int) $x['id'], $x['name'], '', $x['kind'], ['date' => null, 'note' => '', 'cents' => (int) $x['amount_cents'],
                'planned_cents' => 0, 'persons' => [(string) $x['profile_id'] => (int) $x['amount_cents']]]);
        }
        foreach ((new EventTax($this->pdo, $this->today->getTimezone()))->forYear($year) as $e) {
            $out[] = $entry('event', $e['id'], $e['title'], '', $e['tax_kind'],
                ['date' => $e['start']->format('Y-m-d'), 'planned_cents' => 0, 'cents' => $e['drive_cents'], 'driven_km' => $e['driven_km'], 'place' => $e['location'],
                    'note' => implode(' · ', array_filter([$e['location'], $e['note'], $e['driven_km'] === null ? '' : EventTax::km($e['driven_km']) . ' hin und zurück × 0,30 €'])),
                    'persons' => self::equal($e['drive_cents'] ?? 0, $who($e['ids']))]);
        }
        return array_map(fn ($e) => ['persons' => (object) $e['persons']] + $e, array_map(self::taxPart(...), $out));
    }

    /** Zählt nur ein Teil (z. B. der Arbeitslohn einer Handwerkerrechnung), Betrag und Anteile darauf verkleinern; full_cents = ganzer Betrag. */
    private static function taxPart(array $e): array
    {
        $full = $e['cents'];
        $part = $e['part_cents'] ?? null;
        if ($part !== null && $full > 0) {
            $part = $rest = min($part, $full);
            $total = array_sum($e['persons']);
            foreach ($e['persons'] as $pid => $cents) {
                $share = $total ? (int) round($rest * $cents / $total) : 0;
                $e['persons'][$pid] = $share;
                $rest -= $share;
                $total -= $cents;
            }
            $e['planned_cents'] = (int) round($e['planned_cents'] * $part / $full);
            $e['cents'] = $part;
        }
        return ['full_cents' => $full, 'part_cents' => $part] + $e;
    }

    /** „Davon zählt für die Steuer“: Betrag einer Ausgabe oder (je Jahr) eines Fixkosten-Postens; leer = alles. */
    public function saveTaxPart(array $b): array
    {
        $cents = $b['part_cents'] ?? null;
        $year = filter_var($b['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2099]]);
        $id = filter_var($b['id'] ?? null, FILTER_VALIDATE_INT);
        if (($cents !== null && (!is_int($cents) || $cents < 0)) || $year === false || $id === false) {
            throw new HttpError(400, 'part_cents (Cent oder leer), year und id nötig');
        }
        $table = match ($b['source'] ?? null) {
            'item' => 'plan_items',
            'expense' => 'expenses',
            default => throw new HttpError(400, 'source: item oder expense'),
        };
        $stmt = $this->pdo->prepare("SELECT * FROM $table WHERE id = ? AND tax = 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch() ?: throw new HttpError(404, 'Eintrag mit Haken „Steuererklärung“ nicht gefunden');
        if ($table === 'expenses') {
            $this->pdo->prepare('UPDATE expenses SET tax_part_cents = ? WHERE id = ?')->execute([$cents, $id]);
        } else {
            $parts = array_filter([$year => $cents] + (json_decode((string) $row['tax_parts'], true) ?: []), fn ($c) => $c !== null);
            $this->pdo->prepare('UPDATE plan_items SET tax_parts = ? WHERE id = ?')->execute([$parts ? json_encode((object) $parts) : null, $id]);
        }
        return ['source' => $b['source'], 'id' => $id, 'year' => $year, 'part_cents' => $cents];
    }

    /** Steuerart eines Eintrags von Hand wählen; kind leer = wieder der Vorschlag der App. */
    public function saveTaxKind(array $b): array
    {
        $kind = ($b['kind'] ?? null) ?: null;
        if ($kind !== null && !in_array($kind, self::TAX_KINDS, true)) {
            throw new HttpError(400, 'Unbekannte Steuerart');
        }
        $sql = match ($b['source'] ?? null) {
            'item' => 'UPDATE plan_items SET tax_kind = ? WHERE id = ? AND tax = 1',
            'expense' => 'UPDATE expenses SET tax_kind = ? WHERE id = ? AND tax = 1',
            'event' => 'UPDATE event_tax SET tax_kind = ? WHERE event_id = ?',
            default => throw new HttpError(400, 'source: item, expense oder event'),
        };
        $id = is_scalar($b['id'] ?? null) ? (string) $b['id'] : '';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$kind, $id]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Eintrag mit Haken „Steuererklärung“ nicht gefunden');
        }
        return ['source' => $b['source'], 'id' => $b['id'], 'kind' => $kind];
    }

    private static function nextMonth(string $ym): string
    {
        return (new DateTimeImmutable($ym . '-01'))->modify('+1 month')->format('Y-m');
    }

    private function setting(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** @return list<array<string,mixed>> */
    public function items(): array
    {
        $rows = $this->pdo->query('SELECT * FROM plan_items ORDER BY kind DESC, sort, id')->fetchAll();
        $changes = [];
        foreach ($this->pdo->query('SELECT * FROM plan_item_changes ORDER BY valid_from, id')->fetchAll() as $c) {
            $changes[(int) $c['item_id']][] = $this->changeOut($c);
        }
        return array_map(fn ($r) => ['changes' => $changes[(int) $r['id']] ?? []] + $this->itemOut($r), $rows);
    }

    private function changeOut(array $c): array
    {
        return ['id' => (int) $c['id'], 'item_id' => (int) $c['item_id'], 'valid_from' => $c['valid_from'], 'amount_cents' => (int) $c['amount_cents'],
            'amounts' => array_map('intval', json_decode((string) $c['amounts'], true) ?: [])];
    }

    /** Betrag, der in diesem Monat gilt: die letzte Änderung, deren Monat erreicht ist; davor der ursprüngliche Betrag. */
    public static function effective(array $item, string $ym): array
    {
        foreach ($item['changes'] ?? [] as $c) {
            if (substr($c['valid_from'], 0, 7) > $ym) {
                break;
            }
            $item['amount_cents'] = $c['amount_cents'];
            $item['amounts'] = $c['amounts'];
        }
        return $item;
    }

    /** Rate eines Schulden-Postens: eingetragene Rückzahlung des Monats, sonst die Monatsrate (Richtwert). */
    private function loanPayment(array $item, string $ym): array
    {
        $loan = $this->loan((int) $item['loan_id']);
        // ausgeglichen: alles, was in dem Monat tatsächlich zurückgezahlt wurde (Rate + Ausgleich)
        $pay = isset($loan['settled'][$ym]) ? ($loan['settled_cents'][$ym] ?? 0) : ($loan['payments'][$ym] ?? null);
        if ($pay === null) {
            return $item;
        }
        if ($item['split'] === 'person') {
            $item['amounts'] = array_map(fn () => (int) $pay, $item['amounts']) ?: [];
        } else {
            $item['amount_cents'] = (int) $pay;
        }
        return $item;
    }

    private function itemOut(array $r): array
    {
        $r['id'] = (int) $r['id'];
        $r['amount_cents'] = (int) $r['amount_cents'];
        $r['amounts'] = array_map('intval', json_decode((string) $r['amounts'], true) ?: []);
        $r['persons'] = array_map('intval', json_decode((string) $r['persons'], true) ?: []);
        $r['expense_categories'] = array_map('intval', json_decode((string) $r['expense_categories'], true) ?: []);
        $r['loan_id'] = $r['loan_id'] !== null ? (int) $r['loan_id'] : null;
        $r['sort'] = (int) $r['sort'];
        $r['due_date'] = $r['due_date'] ?? null;
        $r['tax'] = (bool) $r['tax'];
        return $r;
    }

    // --- Monatsrechnung ------------------------------------------------------------

    /**
     * Ein Monat: Einnahmen und Ausgaben je Person, je Kostenart und je Posten.
     * @param list<array<string,mixed>> $items
     */
    public function month(string $ym, array $items): array
    {
        $persons = [];
        foreach ($this->profiles() as $p) {
            $persons[(string) $p['id']] = ['income_cents' => 0, 'expense_cents' => 0];
        }
        $categories = [];
        $values = [];
        $book = function (string $kind, string $category, array $perPerson) use (&$persons, &$categories): int {
            $total = 0;
            foreach ($perPerson as $pid => $cents) {
                if (!isset($persons[(string) $pid])) {
                    continue;
                }
                $persons[(string) $pid][$kind === 'income' ? 'income_cents' : 'expense_cents'] += $cents;
                $total += $cents;
            }
            if ($kind === 'expense') {
                $categories[$category] = ($categories[$category] ?? 0) + $total;
            }
            return $total;
        };
        // Gehälter der Eltern
        $salaries = [];
        foreach ($this->parents() as $p) {
            $s = $this->salary((int) $p['id'], $ym);
            $salaries[(string) $p['id']] = $s;
            $book('income', 'Einkommen', [(string) $p['id'] => $s['net_cents']]);
        }
        // Sondereinnahmen des Monats
        $extras = [];
        foreach ($this->extrasIn($ym) as $x) {
            $x = $this->extraOut($x);
            $x['persons'] = $x['profile_id'] !== null ? [(string) $x['profile_id'] => $x['amount_cents']]
                : self::equal($x['amount_cents'], array_map(fn ($p) => (int) $p['id'], $this->parents()));
            $book('income', 'Einkommen', $x['persons']);
            $extras[] = $x;
        }
        $current = $this->today->format('Y-m');
        // Kosten je Person für die Analysen: Fixkosten und erfasste Ausgaben (hier auch im laufenden Monat nur das Erfasste, nicht der Plan)
        $costs = array_map(fn () => ['fixed_cents' => 0, 'variable_cents' => 0], $persons);
        $hasVariable = false;
        foreach ($items as $item) {
            $item = self::effective($item, $ym);
            if ($item['loan_id'] !== null) {
                $item = $this->loanPayment($item, $ym);
            }
            if (!$this->active($item, $ym)) {
                continue;
            }
            $actual = $spent = null;
            $plan = $this->distribute($item);
            // Ist-Werte gibt es ab dem ersten Monat mit erfassten Ausgaben; davor zählt der Plan.
            if ($item['split'] === 'ausgaben' && $ym <= $current && $ym >= $this->firstExpenseMonth()) {
                $actual = $this->expenses($ym);   // alle in „Ausgaben“ erfassten Beträge, ohne Kategorien zu trennen
                $perPerson = $spent = $this->expensesByPerson($ym, $plan);
                // laufender Monat: mindestens der Plan, bis der Monat vorbei ist; der Rest geht an die, die ihren Plan noch nicht erreicht haben
                $rest = $ym === $current ? array_sum($plan) - $actual : 0;
                if ($rest > 0) {
                    $open = [];
                    foreach ($plan as $pid => $cents) {
                        $open[$pid] = max(0, $cents - ($spent[$pid] ?? 0));
                    }
                    foreach ($this->shareLike($rest, $open) as $pid => $cents) {
                        $perPerson[$pid] = ($perPerson[$pid] ?? 0) + $cents;
                    }
                }
            } else {
                $perPerson = $plan;
            }
            $total = $book($item['kind'], $item['category'], $perPerson);
            if ($item['kind'] === 'expense') {
                $isVariable = $item['split'] === 'ausgaben';
                foreach ($isVariable ? $spent ?? $perPerson : $perPerson as $pid => $cents) {
                    if (isset($costs[(string) $pid])) {
                        $costs[(string) $pid][$isVariable ? 'variable_cents' : 'fixed_cents'] += $cents;
                    }
                }
                $hasVariable = $hasVariable || $isVariable;
            }
            $values[(string) $item['id']] = ['total_cents' => $total, 'persons' => $perPerson]
                + ($actual !== null ? ['actual_cents' => $actual, 'plan_cents' => array_sum($plan)] : []);
        }
        if (!$hasVariable) {   // kein Posten nimmt die erfassten Ausgaben: hier trotzdem zeigen
            foreach ($this->expensesByPerson($ym, []) as $pid => $cents) {
                $costs[(string) $pid]['variable_cents'] = $cents;
            }
        }
        $income = array_sum(array_column($persons, 'income_cents'));
        $expense = array_sum(array_column($persons, 'expense_cents'));
        arsort($categories);
        return [
            'month' => $ym,
            'past' => $ym < $current,
            'income_cents' => $income,
            'expense_cents' => $expense,
            'saldo_cents' => $income - $expense,
            'persons' => $persons,
            'categories' => $categories,
            'items' => $values,
            'salaries' => $salaries,
            'extras' => $extras,
            // erfasste Ausgaben je Kategorie aus „Ausgaben“ (Ist, auch wenn kein Posten sie nutzt)
            'expenses' => $this->expenseMap($ym),
            // dasselbe je Person („für wen“): Person => Kategorie => Cent; 'family' = nichts angehakt
            'expense_persons' => $this->expensePersons($ym),
            'cost_persons' => $costs,
        ];
    }

    /**
     * Wird ein Posten mit Rhythmus und Abbuchungsdatum (MM-TT, bei „alle 3 Jahre“ JJJJ-MM-TT) in diesem Monat abgebucht?
     * Der Rhythmus läuft ab dem Datum weiter.
     */
    public static function dueIn(string $interval, string $due, string $ym): bool
    {
        $n = self::INTERVALS[$interval] ?? 1;
        $diff = (int) substr($ym, 5, 2) - (int) substr($due, -5, 2);
        if (strlen($due) === 10) {
            $diff += ((int) substr($ym, 0, 4) - (int) substr($due, 0, 4)) * 12;
        }
        return (($diff % $n) + $n) % $n === 0;
    }

    /** Gilt der Posten in diesem Monat? Ein Kredit-Posten endet, wenn der Kredit abbezahlt ist. */
    private function active(array $item, string $ym): bool
    {
        if ($item['from_month'] && $ym < $item['from_month']) {
            return false;
        }
        if ($item['to_month'] && $ym > $item['to_month']) {
            return false;
        }
        if (!empty($item['due_date']) && !$this->spread && !self::dueIn($item['interval'], $item['due_date'], $ym)) {
            return false;
        }
        if ($item['loan_id'] !== null) {
            $loan = $this->loan((int) $item['loan_id']);
            if ($loan !== null) {
                if (isset($loan['settled'][$ym]) || ($loan['kind'] !== 'kredit' && isset($loan['payments'][$ym]))) {
                    return true;   // Karte/Dispo: in dem Monat zurückgezahlt oder ausgeglichen: zählt als Schuldentilgung
                }
                if ($loan['payoff_date'] !== null && $ym > substr($loan['payoff_date'], 0, 7)) {
                    return false;
                }
                if ($ym < substr($loan['first_payment'], 0, 7)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Plan je Person und Monat. @return array<string,int> */
    public function distribute(array $item): array
    {
        // mit Abbuchungsdatum: voller Betrag im Monat der Abbuchung (active() lässt nur diese Monate durch)
        $div = !empty($item['due_date']) && !$this->spread ? 1 : (self::INTERVALS[$item['interval']] ?? 1);
        if (in_array($item['split'], ['person', 'ausgaben'], true)) {
            $out = [];
            foreach ($item['amounts'] as $pid => $cents) {
                if ($cents) {
                    $out[(string) $pid] = (int) round($cents / $div);
                }
            }
            return $out;
        }
        $ids = match ($item['split']) {
            'erwachsene' => array_map(fn ($p) => (int) $p['id'], $this->parents()),
            'auswahl' => $item['persons'],
            default => array_map(fn ($p) => (int) $p['id'], $this->profiles()),
        };
        return self::equal((int) round($item['amount_cents'] / $div), $ids);
    }

    /** Betrag gleich verteilen; der Rest-Cent geht an die ersten. @return array<string,int> */
    public static function equal(int $cents, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if (!$ids) {
            return [];
        }
        if ($cents < 0) {   // Erstattung
            return array_map(fn ($c) => -$c, self::equal(-$cents, $ids));
        }
        $n = count($ids);
        $base = intdiv($cents, $n);
        $rest = $cents - $base * $n;
        $out = [];
        foreach ($ids as $i => $id) {
            $out[(string) $id] = $base + ($i < $rest ? 1 : 0);
        }
        return $out;
    }

    /** Ist-Betrag im Verhältnis des Plans auf die Personen verteilen (ohne Plan: gleich auf alle). */
    private function shareLike(int $cents, array $plan): array
    {
        $sum = array_sum($plan);
        if ($sum <= 0) {
            return self::equal($cents, array_map(fn ($p) => (int) $p['id'], $this->profiles()));
        }
        $out = [];
        $given = 0;
        $keys = array_keys($plan);
        foreach ($keys as $i => $pid) {
            $share = $i === count($keys) - 1 ? $cents - $given : (int) round($cents * $plan[$pid] / $sum);
            $out[(string) $pid] = $share;
            $given += $share;
        }
        return $out;
    }

    private ?string $firstExpense = null;

    /** Erster Monat mit erfassten Ausgaben (ohne Ausgaben: '9999-12', also immer Plan). */
    private function firstExpenseMonth(): string
    {
        return $this->firstExpense ??= (string) ($this->pdo->query('SELECT substr(MIN(spent_on), 1, 7) FROM expenses')->fetchColumn() ?: '9999-12');
    }

    /** Erfasste Ausgaben eines Monats je Kategorie. @return array<string,int> */
    public function expenseMap(string $ym): array
    {
        $this->expenses($ym, []);
        $out = [];
        foreach ($this->expenseCache[$ym] as $id => $cents) {
            $out[(string) $id] = (int) $cents;
        }
        return $out;
    }

    /** „Für wen“ prüfen: Liste bekannter Personen. @return list<int> */
    public static function profileIds(PDO $pdo, mixed $ids): array
    {
        $valid = array_map('intval', $pdo->query('SELECT id FROM profiles')->fetchAll(PDO::FETCH_COLUMN));
        $ids = is_array($ids) ? array_values(array_unique(array_map(fn ($i) => (int) filter_var($i, FILTER_VALIDATE_INT), $ids))) : null;
        if ($ids === null || array_diff($ids, $valid)) {
            throw new HttpError(400, 'Unbekannte Person in profile_ids');
        }
        return $ids;
    }

    /**
     * Erfasste Ausgaben eines Monats je Person und Kategorie. Mehrere angehakte Personen teilen sich eine Ausgabe
     * gleichmäßig; ohne Haken steht sie unter 'family'.
     * @return array<string,array<string,int>>
     */
    private function expensePersons(string $ym): array
    {
        if (isset($this->personCache[$ym])) {
            return $this->personCache[$ym];
        }
        $known = array_map(fn ($p) => (int) $p['id'], $this->profiles());
        $out = [];
        foreach ($this->expenseRows($ym) as $r) {
            $ids = array_values(array_intersect(array_map('intval', json_decode((string) $r['profile_ids'], true) ?: []), $known));
            foreach ($ids ? self::equal((int) $r['s'], $ids) : ['family' => (int) $r['s']] as $pid => $cents) {
                $out[$pid][(string) $r['category_id']] = ($out[$pid][(string) $r['category_id']] ?? 0) + $cents;
            }
        }
        return $this->personCache[$ym] = $out;
    }

    /** Erfasste Ausgaben je Person; Ausgaben ohne Haken verteilen sich im Verhältnis des Plans. @return array<string,int> */
    private function expensesByPerson(string $ym, array $plan): array
    {
        $sums = array_map('array_sum', $this->expensePersons($ym));
        $out = $this->shareLike($sums['family'] ?? 0, $plan);
        unset($sums['family']);
        foreach ($sums as $pid => $cents) {
            $out[$pid] = ($out[$pid] ?? 0) + $cents;
        }
        return $out;
    }

    /** @var array<string,list<array<string,mixed>>>|null */
    private ?array $expenseRows = null;

    /** Summen je Kategorie und „für wen“; alle Monate mit einer einzigen Abfrage. @return list<array<string,mixed>> */
    private function expenseRows(string $ym): array
    {
        if ($this->expenseRows === null) {
            $this->expenseRows = [];
            foreach ($this->pdo->query('SELECT substr(spent_on, 1, 7) AS ym, category_id, profile_ids, SUM(amount_cents) AS s FROM expenses
                GROUP BY 1, 2, 3 ORDER BY 1, 2, 3')->fetchAll() as $r) {
                $this->expenseRows[$r['ym']][] = $r;
            }
        }
        return $this->expenseRows[$ym] ?? [];
    }

    /** Summe der erfassten Ausgaben im Monat; ohne Kategorien = alle. */
    public function expenses(string $ym, ?array $categoryIds = null): int
    {
        if (!isset($this->expenseCache[$ym])) {
            $sums = [];
            foreach ($this->expenseRows($ym) as $r) {
                $sums[(int) $r['category_id']] = ($sums[(int) $r['category_id']] ?? 0) + (int) $r['s'];
            }
            $this->expenseCache[$ym] = $sums;
        }
        if ($categoryIds === null) {
            return array_sum($this->expenseCache[$ym]);
        }
        $sum = 0;
        foreach ($categoryIds as $id) {
            $sum += $this->expenseCache[$ym][$id] ?? 0;
        }
        return $sum;
    }

    // --- Sondereinnahmen ------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    public function extraIncome(int $year): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM extra_income WHERE substr(received_on, 1, 4) = ? ORDER BY received_on DESC, id DESC');
        $stmt->execute([sprintf('%04d', $year)]);
        return array_map(fn ($x) => $this->extraOut($x), $stmt->fetchAll());
    }

    /** Sondereinnahmen eines Monats (Zeilen aus der Datenbank). @return list<array<string,mixed>> */
    private function extrasIn(string $ym): array
    {
        if ($this->extraCache === null) {
            $this->extraCache = [];
            foreach ($this->pdo->query('SELECT * FROM extra_income ORDER BY received_on, id')->fetchAll() as $x) {
                $this->extraCache[substr($x['received_on'], 0, 7)][] = $x;
            }
        }
        return $this->extraCache[$ym] ?? [];
    }

    private function extraOut(array $x): array
    {
        return ['id' => (int) $x['id'], 'received_on' => $x['received_on'], 'amount_cents' => (int) $x['amount_cents'],
            'description' => $x['description'], 'profile_id' => $x['profile_id'] !== null ? (int) $x['profile_id'] : null];
    }

    public function saveExtra(array $b, ?int $id = null): array
    {
        $date = $this->date($b['received_on'] ?? null);
        $amount = filter_var($b['amount_cents'] ?? null, FILTER_VALIDATE_INT);
        $description = mb_substr(trim((string) ($b['description'] ?? '')), 0, 120);
        if ($date === null || $amount === false || $amount === null || $amount <= 0 || $description === '') {
            throw new HttpError(400, 'Datum, Betrag und Bezeichnung nötig');
        }
        $profile = isset($b['profile_id']) && $b['profile_id'] !== '' && $b['profile_id'] !== null ? (int) $b['profile_id'] : null;
        if ($profile !== null && !in_array($profile, array_map(fn ($p) => (int) $p['id'], $this->profiles()), true)) {
            throw new HttpError(400, 'Unbekannte Person');
        }
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO extra_income (received_on, amount_cents, description, profile_id) VALUES (?, ?, ?, ?)')
                ->execute([$date, $amount, $description, $profile]);
            $id = (int) $this->pdo->lastInsertId();
        } else {
            if (!$this->exists('extra_income', $id)) {
                throw new HttpError(404, 'Sondereinnahme nicht gefunden');
            }
            $this->pdo->prepare('UPDATE extra_income SET received_on = ?, amount_cents = ?, description = ?, profile_id = ? WHERE id = ?')
                ->execute([$date, $amount, $description, $profile, $id]);
        }
        $this->forget();
        $stmt = $this->pdo->prepare('SELECT * FROM extra_income WHERE id = ?');
        $stmt->execute([$id]);
        return $this->extraOut($stmt->fetch());
    }

    // --- Gehalt ----------------------------------------------------------------------

    /** Gehalt eines Monats: erfasst, sonst aus der Simulation (Netto über die Netto-Quote geschätzt). */
    public function salary(int $profileId, string $ym): array
    {
        if ($this->salaryCache === null) {
            $this->salaryCache = [];
            foreach ($this->pdo->query('SELECT * FROM salaries')->fetchAll() as $r) {
                $this->salaryCache[(int) $r['profile_id']][$r['month']] = $r;
            }
        }
        $row = $this->salaryCache[$profileId][$ym] ?? null;
        if ($row) {
            return ['month' => $ym, 'gross_cents' => (int) $row['gross_cents'], 'net_cents' => (int) $row['net_cents'],
                'note' => $row['note'], 'source' => 'erfasst'];
        }
        $scenario = $this->planScenario($profileId, $ym);
        if ($scenario === null) {
            return ['month' => $ym, 'gross_cents' => 0, 'net_cents' => 0, 'note' => '', 'source' => 'leer'];
        }
        return ['month' => $ym, 'gross_cents' => $scenario['gross_cents'], 'net_cents' => $scenario['net_cents'],
            'note' => $scenario['name'], 'source' => 'simuliert'];
    }

    /** Die für die Planung gültige Simulation: die jüngste mit „in Planung“, die schon begonnen hat. */
    private function planScenario(int $profileId, string $ym): ?array
    {
        $best = null;
        foreach ($this->scenarios() as $s) {
            if ($s['profile_id'] !== $profileId || !$s['use_in_plan']) {
                continue;
            }
            $from = $s['from_month'] ?? '0000-00';
            if ($from <= $ym && ($best === null || $from > ($best['from_month'] ?? '0000-00'))) {
                $best = $s;
            }
        }
        return $best;
    }

    /** @return list<array<string,mixed>> */
    public function scenarios(): array
    {
        return $this->scenarioCache ??= $this->readScenarios();
    }

    /** @return list<array<string,mixed>> */
    private function readScenarios(): array
    {
        $rows = $this->pdo->query('SELECT * FROM salary_scenarios ORDER BY profile_id, from_month, id')->fetchAll();
        return array_map(function ($s) {
            $s['id'] = (int) $s['id'];
            $s['profile_id'] = (int) $s['profile_id'];
            $s['base_cents'] = (int) $s['base_cents'];
            $s['use_in_plan'] = (bool) $s['use_in_plan'];
            $s['gross_cents'] = self::simulate($s['base_cents'], (float) $s['points'], (float) $s['percent_per_point'],
                (float) $s['hours'], (float) $s['standard_hours']);
            $ratio = $s['net_ratio'] !== null ? (float) $s['net_ratio'] : $this->netRatio($s['profile_id']);
            $s['net_cents'] = (int) round($s['gross_cents'] * $ratio);
            $s['ratio_used'] = round($ratio, 4);
            return $s;
        }, $rows);
    }

    /** Wie in der Excel-Vorlage: Grundentgelt × (1 + Punkte × Prozent je Punkt) × Wochenstunden / Tarifstunden. */
    public static function simulate(int $baseCents, float $points, float $percentPerPoint, float $hours, float $standardHours): int
    {
        if ($standardHours <= 0) {
            return $baseCents;
        }
        return (int) round($baseCents * (1 + $points * $percentPerPoint / 100) * ($hours / $standardHours));
    }

    /** Netto-Anteil aus den letzten 12 erfassten Monaten (Summe netto / Summe brutto), sonst 0,7. */
    public function netRatio(int $profileId): float
    {
        $stmt = $this->pdo->prepare('SELECT SUM(net_cents) AS n, SUM(gross_cents) AS g FROM
            (SELECT net_cents, gross_cents FROM salaries WHERE profile_id = ? AND gross_cents > 0 AND net_cents > 0 ORDER BY month DESC LIMIT 12)');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch();
        return $row && (int) $row['g'] > 0 ? round((int) $row['n'] / (int) $row['g'], 4) : 0.7;
    }

    // --- Kredite ---------------------------------------------------------------------

    /** Alle Schulden mit vollständigem Tilgungsplan (für balanceAt an einem beliebigen Tag); gleicht vorher die Raten in den Fixkosten an. */
    public function loans(): array
    {
        $this->syncLoanItems();
        return array_map(fn ($l) => $this->loanState($l, true), $this->loanRows());
    }

    /** @return list<array<string,mixed>> */
    private function loanRows(): array
    {
        return $this->pdo->query('SELECT * FROM loans ORDER BY id')->fetchAll();
    }

    /**
     * Schuldentilgung kommt aus den Krediten: je Kredit genau ein Fixkosten-Posten „Rate …“ mit der Monatsrate,
     * auf die Person des Kredits (ohne Person: auf die Eltern). Fehlende werden ergänzt, bestehende angeglichen.
     */
    /**
     * Früher konnten mehrere Posten „aus den Ausgaben“ je eigene Kategorien nehmen (Lebensmittel, Konsum).
     * Jetzt zählen alle erfassten Ausgaben in einem Posten „Ausgaben“: ältere Posten werden zusammengelegt (Plan-Beträge addiert).
     */
    public function mergeExpenseItems(): void
    {
        $rows = $this->pdo->query("SELECT * FROM plan_items WHERE split = 'ausgaben' ORDER BY sort, id")->fetchAll();
        if (count($rows) < 2) {
            if ($rows && $rows[0]['expense_categories'] !== '[]') {
                $this->pdo->prepare("UPDATE plan_items SET expense_categories = '[]' WHERE id = ?")->execute([$rows[0]['id']]);
            }
            return;
        }
        $amounts = [];
        foreach ($rows as $r) {
            foreach (json_decode((string) $r['amounts'], true) ?: [] as $pid => $c) {
                $amounts[(string) $pid] = ($amounts[(string) $pid] ?? 0) + (int) $c;
            }
        }
        $keep = (int) $rows[0]['id'];
        $this->pdo->prepare("UPDATE plan_items SET name = 'Ausgaben', category = ?, amounts = ?, expense_categories = '[]',
            note = 'Alle in „Ausgaben“ erfassten Beträge; Plan je Person' WHERE id = ?")
            ->execute([$this->ensureCategory('Ausgaben'), json_encode($amounts ?: new \stdClass()), $keep]);
        foreach (array_slice($rows, 1) as $r) {
            $this->pdo->prepare('DELETE FROM plan_item_changes WHERE item_id = ?')->execute([$r['id']]);
            $this->pdo->prepare('DELETE FROM plan_items WHERE id = ?')->execute([$r['id']]);
        }
    }

    public function syncLoanItems(): void
    {
        $loans = $this->loanRows();
        if (!$loans) {
            return;
        }
        $items = [];
        foreach ($this->pdo->query('SELECT * FROM plan_items WHERE loan_id IS NOT NULL ORDER BY id')->fetchAll() as $row) {
            $items[(int) $row['loan_id']] ??= $row;
        }
        $category = null;
        foreach ($loans as $l) {
            $pid = $l['profile_id'] !== null ? (int) $l['profile_id'] : null;
            $split = $pid !== null ? 'person' : 'erwachsene';
            $amounts = $pid !== null ? json_encode([(string) $pid => (int) $l['payment_cents']]) : '{}';
            $amount = $pid !== null ? 0 : (int) $l['payment_cents'];
            $name = mb_substr('Rate ' . $l['name'], 0, 120);
            $have = $items[(int) $l['id']] ?? null;
            if ($have !== null) {
                // Nur schreiben, wenn sich etwas geändert hat: jeder Schreibvorgang wartet auf die Festplatte des Servers
                if ($have['name'] === $name && $have['kind'] === 'expense' && $have['split'] === $split && $have['interval'] === 'monat'
                    && (int) $have['amount_cents'] === $amount && $have['amounts'] === $amounts && $have['persons'] === '[]'
                    && $have['expense_categories'] === '[]' && $have['from_month'] === null && $have['to_month'] === null) {
                    continue;
                }
                $this->pdo->prepare("UPDATE plan_items SET name = ?, kind = 'expense', split = ?, interval = 'monat', amount_cents = ?, amounts = ?,
                    persons = '[]', expense_categories = '[]', from_month = NULL, to_month = NULL WHERE id = ?")
                    ->execute([$name, $split, $amount, $amounts, (int) $have['id']]);
                continue;
            }
            $category ??= $this->ensureCategory('Schuldentilgung');
            $sort = (int) $this->pdo->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM plan_items')->fetchColumn();
            $this->pdo->prepare("INSERT INTO plan_items (name, kind, category, split, interval, amount_cents, amounts, persons, expense_categories,
                loan_id, note, sort) VALUES (?, 'expense', ?, ?, 'monat', ?, ?, '[]', '[]', ?, '', ?)")
                ->execute([$name, $category, $split, $amount, $amounts, (int) $l['id'], $sort]);
        }
    }

    private function loan(int $id): ?array
    {
        if (!array_key_exists($id, $this->loanCache)) {
            $stmt = $this->pdo->prepare('SELECT * FROM loans WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            $this->loanCache[$id] = $row ? $this->loanState($row) : null;
        }
        return $this->loanCache[$id];
    }

    /**
     * Tilgungsplan und Stand heute.
     * Zinsen monatlich (Sollzins / 12 auf die Restschuld), Rate am Tag der ersten Rate jeden Monat.
     * Sondertilgungen mindern die Restschuld an ihrem Tag. Ist ein Stand laut Bank angegeben,
     * wird ab diesem Tag von dort weitergerechnet.
     */
    public function loanState(array $l, bool $full = false): array
    {
        $l['id'] = (int) $l['id'];
        $l['profile_id'] = $l['profile_id'] !== null ? (int) $l['profile_id'] : null;
        $l['principal_cents'] = (int) $l['principal_cents'];
        $l['payment_cents'] = (int) $l['payment_cents'];
        $l['installments'] = $l['installments'] !== null ? (int) $l['installments'] : null;
        $l['capitalize'] = (bool) ($l['capitalize'] ?? false);
        $l['rate_percent'] = (float) $l['rate_percent'];
        $l['known_balance_cents'] = $l['known_balance_cents'] !== null ? (int) $l['known_balance_cents'] : null;
        $l['extra'] = json_decode((string) $l['extra'], true) ?: [];
        $l['kind'] = in_array($l['kind'] ?? 'kredit', self::LOAN_KINDS, true) ? ($l['kind'] ?? 'kredit') : 'kredit';
        $l['limit_cents'] = isset($l['limit_cents']) && $l['limit_cents'] !== null ? (int) $l['limit_cents'] : null;
        $l['payments'] = array_map('intval', (is_array($l['payments'] ?? null) ? $l['payments'] : json_decode((string) ($l['payments'] ?? '{}'), true)) ?: []);
        ksort($l['payments']);
        $revolving = $l['kind'] !== 'kredit';
        // Karte/Dispo „ausgeglichen“: {JJJJ-MM: Tag}, an dem Tag springt die Restschuld auf 0
        $settled = is_array($l['settled'] ?? null) ? $l['settled'] : json_decode((string) ($l['settled'] ?? '{}'), true);
        $l['settled'] = [];
        foreach ($revolving && is_array($settled) ? $settled : [] as $ym => $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) && (string) $d >= $l['start_date']) {
                $l['settled'][(string) $ym] = (string) $d;
            }
        }
        ksort($l['settled']);
        $l['settled_cents'] = [];
        // Stände laut Bank / Zinsänderungen: ab dem Tag gilt der neue Zins, und (falls angegeben) die Restschuld laut Bank
        $rawChanges = $l['rate_changes'] ?? '[]';
        $l['rate_changes'] = [];
        foreach ((is_array($rawChanges) ? $rawChanges : json_decode((string) $rawChanges, true)) ?: [] as $c) {
            $l['rate_changes'][] = ['date' => (string) $c['date'],
                'rate_percent' => isset($c['rate_percent']) && $c['rate_percent'] !== null ? (float) $c['rate_percent'] : null,
                'balance_cents' => isset($c['balance_cents']) && $c['balance_cents'] !== null ? (int) $c['balance_cents'] : null];
        }
        $checkpoints = $l['rate_changes'];
        if ($l['known_balance_cents'] !== null && $l['known_date']) {
            $checkpoints[] = ['date' => $l['known_date'], 'rate_percent' => null, 'balance_cents' => $l['known_balance_cents']];
        }
        usort($checkpoints, fn ($a, $b) => strcmp($a['date'], $b['date']));
        // Stände und Ausgleiche gemeinsam nach Datum abarbeiten (bei gleichem Tag erst der Stand, dann der Ausgleich)
        $events = $checkpoints;
        // Karte/Dispo: Rückzahlungen bis zum laufenden Monat zählen sofort – laufender Monat ab heute,
        // frühere Monate am Tag der Rate (ohne Rate in dem Monat: am Monatsende)
        $nowYm = $this->today->format('Y-m');
        $paidEarly = [];
        $paidOn = json_decode((string) ($l['paid_on'] ?? '{}'), true) ?: [];   // Tag, an dem die Rückzahlung eingetragen wurde
        unset($l['paid_on']);
        if ($revolving) {
            $first = new DateTimeImmutable($l['first_payment']);
            foreach ($l['payments'] as $ym => $cents) {
                $ym = (string) $ym;
                if ($ym > $nowYm) {
                    continue;
                }
                $monthEnd = (new DateTimeImmutable($ym . '-01'))->format('Y-m-t');
                $offset = ((int) substr($ym, 0, 4) - (int) $first->format('Y')) * 12 + (int) substr($ym, 5) - (int) $first->format('n');
                $d = $paidOn[$ym] ?? null;
                $d = $d !== null && substr($d, 0, 7) === $ym ? $d : null;
                $d ??= $ym === $nowYm ? $this->today->format('Y-m-d') : ($offset >= 0 ? $this->monthDay($first, (int) $first->format('d'), $offset) : $monthEnd);
                $d = max($d, $l['start_date']);
                if (substr($d, 0, 7) !== $ym) {
                    continue;   // Monat liegt vor dem Stand
                }
                $paidEarly[$ym] = true;
                $events[] = ['date' => $d, 'rate_percent' => null, 'balance_cents' => null, 'pay' => (int) $cents];
            }
        }
        foreach ($l['settled'] as $d) {
            $events[] = ['date' => $d, 'rate_percent' => null, 'balance_cents' => null, 'settle' => true];
        }
        // gleicher Tag: erst Rückzahlung, dann Ausgleich, dann ein neuer Stand (z. B. wieder in den Dispo gerutscht)
        $order = fn ($e) => isset($e['pay']) ? 0 : (isset($e['settle']) ? 1 : 2);
        usort($events, fn ($a, $b) => strcmp($a['date'], $b['date']) ?: $order($a) - $order($b));
        $rate = $l['rate_percent'] / 100;
        $extras = [];
        foreach ($l['extra'] as $x) {
            $extras[] = ['date' => (string) $x['date'], 'cents' => (int) $x['cents']];
        }
        usort($extras, fn ($a, $b) => strcmp($a['date'], $b['date']));

        $balance = $l['principal_cents'];
        $date = new DateTimeImmutable($l['first_payment']);
        $day = (int) $date->format('d');
        $cpIdx = 0;
        $points = [['date' => $l['start_date'], 'balance_cents' => $balance, 'interest_cents' => 0, 'principal_cents' => 0]];
        $interestPaid = 0;
        $paid = 0;
        $todayStr = $this->today->format('Y-m-d');
        $last = ['date' => $l['start_date'], 'balance' => $balance];
        $lastBeforeToday = $last;
        $payoff = null;
        $neverEnds = false;
        $interestToday = 0;
        $paidToday = 0;
        $extraIdx = 0;
        // Zeit zwischen Auszahlung und einem Monat vor der ersten Rate: zinsfrei (z. B. Bildungskredit)
        // oder, wenn angehakt, Zinsen dieser Zeit werden der Restschuld zugeschlagen.
        $graceEnd = max($l['start_date'], $this->monthDay($date, $day, -1));
        $l['grace_interest_cents'] = 0;
        if ($l['capitalize'] && $rate > 0 && $graceEnd > $l['start_date']) {
            $grace = (int) round($balance * $rate * self::days($l['start_date'], $graceEnd) / 365);
            $l['grace_interest_cents'] = $grace;
            if ($graceEnd <= $todayStr) {
                $balance += $grace;
                $interestPaid += $grace;
                $interestToday += $grace;
                $points[] = ['date' => $graceEnd, 'balance_cents' => $balance, 'interest_cents' => $interestPaid, 'principal_cents' => 0];
                $last = $lastBeforeToday = ['date' => $graceEnd, 'balance' => $balance];
            } else {
                // noch nicht zugeschlagen: im Plan schon berücksichtigen, heute zählen die aufgelaufenen Zinsen
                $balance += $grace;
                $interestPaid += $grace;
                $points[] = ['date' => $graceEnd, 'balance_cents' => $balance, 'interest_cents' => $interestPaid, 'principal_cents' => 0];
                $last = ['date' => $graceEnd, 'balance' => $balance];
            }
        }
        $yearStart = $this->today->format('Y') . '-01-01';
        $paidYear = 0;   // Tilgung (Raten-Anteil + Sondertilgungen) seit 1. Januar bis heute
        $monthPaid = [];   // je Monat tatsächlich zurückgezahlt (Raten + Ausgleich), für ausgeglichene Monate
        for ($i = 0; $i < 1200 && ($balance > 0 || $cpIdx < count($events)); $i++) {
            $due = $this->monthDay($date, $day, $i);
            // Sondertilgungen vor dieser Rate
            while ($extraIdx < count($extras) && $extras[$extraIdx]['date'] <= $due) {
                $balance = max(0, $balance - $extras[$extraIdx]['cents']);
                $paid += $extras[$extraIdx]['cents'];
                if ($extras[$extraIdx]['date'] <= $todayStr) {
                    $paidToday += $extras[$extraIdx]['cents'];
                    if ($extras[$extraIdx]['date'] >= $yearStart) {
                        $paidYear += $extras[$extraIdx]['cents'];
                    }
                }
                $extraIdx++;
            }
            while ($cpIdx < count($events) && $events[$cpIdx]['date'] <= $due) {
                $cp = $events[$cpIdx++];
                if (isset($cp['pay'])) {
                    // Rückzahlung (auch Teilbetrag): Zinsen seit der letzten Buchung dazu, Betrag ab
                    $from = !$l['capitalize'] && $last['date'] < $graceEnd ? $graceEnd : $last['date'];
                    $interest = $balance > 0 ? (int) round($balance * $rate * max(0, self::days($from, $cp['date'])) / 365) : 0;
                    $pay = min($cp['pay'], $balance + $interest);
                    if ($balance > 0 && $cp['pay'] >= $balance) {
                        // mindestens die Restschuld zurückgezahlt: ausgeglichen, die paar Cent Zinsen seitdem sind damit erledigt
                        $interest = min($interest, $cp['pay'] - $balance);
                        $pay = $balance + $interest;
                    }
                    $principal = $pay - $interest;
                    $ym = substr($cp['date'], 0, 7);
                    $monthPaid[$ym] = ($monthPaid[$ym] ?? 0) + $pay;
                    $balance -= $principal;
                    $interestPaid += $interest;
                    $paid += $principal;
                    if ($cp['date'] <= $todayStr) {
                        $interestToday += $interest;
                        $paidToday += $principal;
                        if ($cp['date'] >= $yearStart) {
                            $paidYear += $principal;
                        }
                    }
                    $points[] = ['date' => $cp['date'], 'balance_cents' => $balance, 'interest_cents' => $interestPaid, 'principal_cents' => $paid];
                    $last = ['date' => max($cp['date'], $last['date']), 'balance' => $balance, 'event' => true];
                    if ($cp['date'] <= $todayStr && $cp['date'] >= $lastBeforeToday['date']) {
                        $lastBeforeToday = ['date' => $cp['date'], 'balance' => $balance];
                    }
                    if ($balance <= 0) {
                        $payoff = $cp['date'];
                    }
                    continue;
                }
                if (!empty($cp['settle'])) {
                    // ausgeglichen: Restschuld + Zinsen seit der letzten Rate auf einmal zurück
                    $from = !$l['capitalize'] && $last['date'] < $graceEnd ? $graceEnd : $last['date'];
                    $interest = $balance > 0 ? (int) round($balance * $rate * max(0, self::days($from, $cp['date'])) / 365) : 0;
                    $ym = substr($cp['date'], 0, 7);
                    $monthPaid[$ym] = ($monthPaid[$ym] ?? 0) + $balance + $interest;
                    $interestPaid += $interest;
                    $paid += $balance;
                    if ($cp['date'] <= $todayStr) {
                        $interestToday += $interest;
                        $paidToday += $balance;
                        if ($cp['date'] >= $yearStart) {
                            $paidYear += $balance;
                        }
                    }
                    $balance = 0;
                    $points[] = ['date' => $cp['date'], 'balance_cents' => 0, 'interest_cents' => $interestPaid, 'principal_cents' => $paid];
                    $last = ['date' => max($cp['date'], $last['date']), 'balance' => 0, 'event' => true];
                    if ($cp['date'] <= $todayStr && $cp['date'] >= $lastBeforeToday['date']) {
                        $lastBeforeToday = ['date' => $cp['date'], 'balance' => 0];
                    }
                    $payoff = $cp['date'];
                    continue;
                }
                if ($cp['rate_percent'] !== null) {
                    $rate = $cp['rate_percent'] / 100;
                }
                if ($cp['balance_cents'] !== null) {
                    $balance = $cp['balance_cents'];
                    $points[] = ['date' => $cp['date'], 'balance_cents' => $balance, 'interest_cents' => $interestPaid, 'principal_cents' => $paid];
                    if ($cp['date'] <= $todayStr && $cp['date'] >= $lastBeforeToday['date']) {
                        $lastBeforeToday = ['date' => $cp['date'], 'balance' => $balance];
                    }
                    // Stand vor der ersten Rate: die Zinsen bis dahin kommen (wenn angehakt) noch dazu
                    if ($l['capitalize'] && $cp['date'] < $graceEnd) {
                        $grace = (int) round($balance * $rate * self::days($cp['date'], $graceEnd) / 365);
                        $balance += $grace;
                        $interestPaid += $grace;
                        $points[] = ['date' => $graceEnd, 'balance_cents' => $balance, 'interest_cents' => $interestPaid, 'principal_cents' => $paid];
                    }
                    $last = ['date' => max($cp['date'], $last['date']), 'balance' => $balance];
                }
            }
            if ($balance <= 0) {
                if ($cpIdx < count($events)) {
                    continue;   // später gibt es noch einen Stand (z. B. Dispo nach dem Ausgleich wieder genutzt)
                }
                break;
            }
            $payoff = null;
            if ($revolving && !empty($last['event'])) {
                // seit einer Rückzahlung zwischendurch: Zinsen taggenau
                $from = !$l['capitalize'] && $last['date'] < $graceEnd ? $graceEnd : $last['date'];
                $interest = (int) round($balance * $rate * max(0, self::days($from, $due)) / 365);
            } else {
                $interest = (int) round($balance * $rate / 12);
            }
            // Monat mit eingetragener Rückzahlung (Karte/Dispo, bis heute): die ist schon gebucht, hier nur die Zinsen
            $pay = isset($paidEarly[substr($due, 0, 7)]) ? 0 : min($l['payments'][substr($due, 0, 7)] ?? $l['payment_cents'], $balance + $interest);
            if (!isset($paidEarly[substr($due, 0, 7)]) && $pay <= $interest && $balance > 0 && !($revolving && $due <= $todayStr)) {
                $neverEnds = true;   // Karte/Dispo: Rückzahlung offen; Kredit: Rate deckt die Zinsen nicht
                break;
            }
            $balance -= $pay - $interest;
            $monthPaid[substr($due, 0, 7)] = ($monthPaid[substr($due, 0, 7)] ?? 0) + $pay;
            $interestPaid += $interest;
            $paid += $pay - $interest;
            if ($due <= $todayStr) {
                $interestToday += $interest;
                $paidToday += $pay - $interest;
                if ($due >= $yearStart) {
                    $paidYear += $pay - $interest;
                }
            }
            $points[] = ['date' => $due, 'balance_cents' => $balance, 'interest_cents' => $interestPaid, 'principal_cents' => $paid];
            $last = ['date' => $due, 'balance' => $balance];
            if ($due <= $todayStr) {
                $lastBeforeToday = $last;
            }
            if ($balance <= 0) {
                $payoff = $due;
            }
        }
        usort($points, fn ($a, $b) => strcmp($a['date'], $b['date']));
        // Stand heute: Restschuld nach der letzten fälligen Rate, dazu die seitdem aufgelaufenen Zinsen (Tage / 365)
        $rateNow = $l['rate_percent'] / 100;
        foreach ($checkpoints as $cp) {
            if ($cp['date'] > $todayStr) {
                break;
            }
            if ($cp['rate_percent'] !== null) {
                $rateNow = $cp['rate_percent'] / 100;
            }
            if ($cp['balance_cents'] !== null && $lastBeforeToday['date'] < $cp['date']) {
                $lastBeforeToday = ['date' => $cp['date'], 'balance' => $cp['balance_cents']];
            }
        }
        $l['rate_now_percent'] = round($rateNow * 100, 4);
        $todayBalance = $todayStr < $l['start_date'] ? 0 : $lastBeforeToday['balance'];
        if ($l['capitalize'] && $todayStr < $graceEnd) {
            // Zinsen laufen seit der Auszahlung auf – oder seit dem letzten Stand laut Bank
            $lastBeforeToday = ['date' => $l['start_date'], 'balance' => $l['principal_cents']];
            foreach ($events as $cp) {
                if ($cp['date'] <= $todayStr && ($cp['balance_cents'] !== null || !empty($cp['settle']))) {
                    $lastBeforeToday = ['date' => $cp['date'], 'balance' => $cp['balance_cents'] ?? 0];
                }
            }
            $todayBalance = $todayStr < $l['start_date'] ? 0 : $lastBeforeToday['balance'];
        }
        // ohne Zuschlag: bis einen Monat vor der ersten Rate fallen keine Zinsen an
        $from = !$l['capitalize'] && $lastBeforeToday['date'] < $graceEnd ? $graceEnd : $lastBeforeToday['date'];
        $days = max(0, self::days($from, $todayStr));
        $accrued = $todayBalance > 0 ? (int) round($todayBalance * $rateNow * $days / 365) : 0;
        $start = max(array_column($points, 'balance_cents'));
        foreach ($l['settled'] as $ym => $_) {
            $l['settled_cents'][$ym] = $monthPaid[$ym] ?? 0;
        }
        $l['schedule'] = $full ? $points : $this->thin($points);
        $l['today_balance_cents'] = $todayBalance;
        $l['today_with_interest_cents'] = $todayBalance + $accrued;
        $l['accrued_interest_cents'] = $accrued;
        $l['repaid_cents'] = max(0, $start - $todayBalance);
        $l['repaid_this_year_cents'] = $paidYear;
        $l['progress'] = $start > 0 ? round(1 - $todayBalance / $start, 4) : 1.0;
        $l['interest_paid_cents'] = $interestToday;
        $l['interest_total_cents'] = $interestPaid;
        $l['interest_left_cents'] = $interestPaid - $interestToday;
        $l['payoff_date'] = $neverEnds ? null : ($payoff ?? $last['date']);
        $l['never_ends'] = $neverEnds;
        $l['months_left'] = $l['payoff_date'] && $l['payoff_date'] > $todayStr
            ? (int) round(self::days($todayStr, $l['payoff_date']) / 30.4375) : 0;
        $l['daily_interest_cents'] = (int) round($todayBalance * $rateNow / 365);
        // Raten bis heute und letzte Rate laut Vertrag (erste Rate + Anzahl Raten − 1)
        $l['paid_installments'] = 0;
        for ($i = 0; $i < 1200 && $this->monthDay($date, $day, $i) <= $todayStr; $i++) {
            $l['paid_installments']++;
        }
        $l['paid_installments'] = min($l['paid_installments'], count($points) - 1);
        $l['planned_end'] = $l['installments'] ? $this->monthDay($date, $day, $l['installments'] - 1) : null;
        return $l;
    }

    /** Tage zwischen zwei Daten JJJJ-MM-TT (ohne Zeitzone, also ohne Sommerzeit-Fehler). */
    public static function days(string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');
        return (int) round(((new DateTimeImmutable($to, $utc))->getTimestamp() - (new DateTimeImmutable($from, $utc))->getTimestamp()) / 86400);
    }

    /** Restschuld (ohne laufende Zinsen) an einem Tag aus dem Tilgungsplan. */
    public function balanceAt(array $loan, string $date): int
    {
        if ($date < $loan['start_date']) {
            return 0;
        }
        $balance = $loan['principal_cents'];
        foreach ($loan['schedule'] as $p) {
            if ($p['date'] > $date) {
                break;
            }
            $balance = $p['balance_cents'];
        }
        return $balance;
    }

    /** Tag $day im Monat $i nach $first (am Monatsende gekürzt, z. B. 31. → 30.). */
    private function monthDay(DateTimeImmutable $first, int $day, int $i): string
    {
        $m = $first->modify('first day of this month')->modify(sprintf('%+d month', $i));
        return $m->format('Y-m-') . sprintf('%02d', min($day, (int) $m->format('t')));
    }

    /** Für die Grafik reicht ein Punkt je Monat; sehr lange Pläne werden ausgedünnt. */
    private function thin(array $points): array
    {
        if (count($points) <= 400) {
            return $points;
        }
        $step = (int) ceil(count($points) / 400);
        $out = [];
        foreach ($points as $i => $p) {
            if ($i % $step === 0 || $i === count($points) - 1) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** Monatsrate für eine Annuität aus Summe, Zins und Laufzeit in Monaten. */
    public static function annuity(int $principalCents, float $ratePercent, int $months): int
    {
        if ($months <= 0) {
            return $principalCents;
        }
        $q = $ratePercent / 100 / 12;
        if ($q == 0.0) {
            return (int) ceil($principalCents / $months);
        }
        return (int) ceil($principalCents * $q / (1 - (1 + $q) ** -$months));
    }

    // --- Schreiben -------------------------------------------------------------------

    public function saveItem(array $b, ?int $id = null): array
    {
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new HttpError(400, 'Bezeichnung nötig (höchstens 120 Zeichen)');
        }
        $kind = ($b['kind'] ?? 'expense') === 'income' ? 'income' : 'expense';
        $split = (string) ($b['split'] ?? 'alle');
        $interval = (string) ($b['interval'] ?? 'monat');
        if (!in_array($split, self::SPLITS, true) || !isset(self::INTERVALS[$interval])) {
            throw new HttpError(400, 'Unbekannte Aufschlüsselung oder unbekannter Rhythmus');
        }
        $category = trim((string) ($b['category'] ?? 'Divers')) ?: 'Divers';
        if ($kind === 'income') {
            $category = self::INCOME_CATEGORY;
        } elseif (mb_strlen($category) > 60) {
            throw new HttpError(400, 'Kostenart zu lang (höchstens 60 Zeichen)');
        } else {
            $category = $this->ensureCategory($category);
        }
        $ids = array_map(fn ($p) => (int) $p['id'], $this->profiles());
        $amounts = [];
        foreach ((array) ($b['amounts'] ?? []) as $pid => $cents) {
            if (in_array((int) $pid, $ids, true) && (int) $cents !== 0) {
                $amounts[(string) (int) $pid] = (int) $cents;
            }
        }
        $persons = array_values(array_intersect(array_map('intval', (array) ($b['persons'] ?? [])), $ids));
        $cats = array_map('intval', (array) ($b['expense_categories'] ?? []));
        if ($id !== null) {
            $stmt = $this->pdo->prepare('SELECT loan_id FROM plan_items WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->fetchColumn()) {
                throw new HttpError(409, 'Diese Rate kommt aus dem Reiter „Kredite“ und wird dort geändert');
            }
        }
        $loan = null;   // Kredit-Raten legt die App selbst an (syncLoanItems)
        if ($split === 'auswahl' && !$persons) {
            throw new HttpError(400, 'Bitte mindestens eine Person wählen');
        }
        if ($split === 'ausgaben') {
            // ein einziger Posten nimmt alle erfassten Ausgaben (die Kategorien zeigt die Übersicht „Erfasste Ausgaben“)
            $cats = [];
            $stmt = $this->pdo->prepare("SELECT name FROM plan_items WHERE split = 'ausgaben' AND id != ? LIMIT 1");
            $stmt->execute([$id ?? 0]);
            if (($other = $stmt->fetchColumn()) !== false) {
                throw new HttpError(400, "Die erfassten Ausgaben zählen schon im Posten „{$other}“");
            }
        }
        $from = $this->ym($b['from_month'] ?? null);
        $to = $this->ym($b['to_month'] ?? null);
        $due = $interval === 'monat' ? null : self::dueDate($b['due_date'] ?? null);
        if ($due !== null && $interval === 'jahr3' && strlen($due) !== 10) {
            throw new HttpError(400, 'Bei „alle 3 Jahre“ bitte das Abbuchungsdatum mit Jahr angeben (TT.MM.JJJJ)');
        }
        if ($due !== null && $interval !== 'jahr3') {
            $due = substr($due, -5);   // sonst reicht Tag und Monat
        }
        // Haken „Steuererklärung“; ohne Feld `tax` bleibt er, wie er war (ältere App-Stände)
        $old = $this->pdo->prepare('SELECT tax, tax_kind FROM plan_items WHERE id = ?');
        $old->execute([$id ?? 0]);
        $old = $old->fetch() ?: ['tax' => 0, 'tax_kind' => null];
        $tax = $kind === 'expense' && $split !== 'ausgaben' && filter_var($b['tax'] ?? $old['tax'], FILTER_VALIDATE_BOOLEAN);
        $taxKind = array_key_exists('tax_kind', $b) ? ($b['tax_kind'] ?: null) : $old['tax_kind'];
        if ($taxKind !== null && !in_array($taxKind, self::TAX_KINDS, true)) {
            throw new HttpError(400, 'Unbekannte Steuerart');
        }
        $values = [$name, $kind, $category, $split, $interval, (int) ($b['amount_cents'] ?? 0), json_encode($amounts ?: new \stdClass()),
            json_encode($persons), json_encode($cats), $loan, $from, $to, mb_substr(trim((string) ($b['note'] ?? '')), 0, 300), $due, (int) $tax, $taxKind];
        if ($id === null) {
            $sort = (int) $this->pdo->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM plan_items')->fetchColumn();
            $this->pdo->prepare('INSERT INTO plan_items (name, kind, category, split, interval, amount_cents, amounts, persons, expense_categories,
                loan_id, from_month, to_month, note, due_date, tax, tax_kind, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$values, $sort]);
            $id = (int) $this->pdo->lastInsertId();
        } else {
            $stmt = $this->pdo->prepare('UPDATE plan_items SET name = ?, kind = ?, category = ?, split = ?, interval = ?, amount_cents = ?, amounts = ?,
                persons = ?, expense_categories = ?, loan_id = ?, from_month = ?, to_month = ?, note = ?, due_date = ?, tax = ?, tax_kind = ? WHERE id = ?');
            $stmt->execute([...$values, $id]);
            if (!$stmt->rowCount() && !$this->exists('plan_items', $id)) {
                throw new HttpError(404, 'Posten nicht gefunden');
            }
        }
        $stmt = $this->pdo->prepare('SELECT * FROM plan_items WHERE id = ?');
        $stmt->execute([$id]);
        return $this->itemOut($stmt->fetch());
    }

    /** Betragsänderung „wirksam ab“ anlegen; ein zweiter Eintrag mit demselben Datum ersetzt den ersten. */
    public function saveChange(int $itemId, array $b): array
    {
        $stmt = $this->pdo->prepare('SELECT loan_id FROM plan_items WHERE id = ?');
        $stmt->execute([$itemId]);
        $loanId = $stmt->fetchColumn();
        if ($loanId === false) {
            throw new HttpError(404, 'Posten nicht gefunden');
        }
        if ($loanId) {
            throw new HttpError(409, 'Diese Rate kommt aus dem Reiter „Kredite“ und wird dort geändert');
        }
        $from = $this->date($b['valid_from'] ?? null) ?? throw new HttpError(400, 'Bitte das Datum „Änderung wirksam ab“ angeben (TT.MM.JJJJ)');
        $ids = array_map(fn ($p) => (int) $p['id'], $this->profiles());
        $amounts = [];
        foreach ((array) ($b['amounts'] ?? []) as $pid => $cents) {
            if (in_array((int) $pid, $ids, true) && (int) $cents !== 0) {
                $amounts[(string) (int) $pid] = (int) $cents;
            }
        }
        $cents = (int) ($b['amount_cents'] ?? 0);
        if ($cents < 0 || min([0, ...array_values($amounts)]) < 0) {
            throw new HttpError(400, 'Beträge dürfen nicht negativ sein');
        }
        $this->pdo->prepare('INSERT INTO plan_item_changes (item_id, valid_from, amount_cents, amounts) VALUES (?, ?, ?, ?)
            ON CONFLICT (item_id, valid_from) DO UPDATE SET amount_cents = excluded.amount_cents, amounts = excluded.amounts')
            ->execute([$itemId, $from, $cents, json_encode($amounts ?: new \stdClass())]);
        $stmt = $this->pdo->prepare('SELECT * FROM plan_item_changes WHERE item_id = ? AND valid_from = ?');
        $stmt->execute([$itemId, $from]);
        return $this->changeOut($stmt->fetch());
    }

    public function deleteChange(int $itemId, int $id): array
    {
        $stmt = $this->pdo->prepare('DELETE FROM plan_item_changes WHERE id = ? AND item_id = ?');
        $stmt->execute([$id, $itemId]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Änderung nicht gefunden');
        }
        return ['deleted' => $id];
    }

    /** Abbuchungsdatum „TT.MM.“ oder „MM-TT“ → „MM-TT“; leer → null. */
    public static function dueDate(mixed $raw): ?string
    {
        $t = trim((string) ($raw ?? ''));
        if ($t === '') {
            return null;
        }
        $year = null;
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $t, $m) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m2)) {
            [$day, $month, $year] = isset($m2) && $m2 ? [(int) $m2[3], (int) $m2[2], (int) $m2[1]] : [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})\.(\d{1,2})\.?$/', $t, $m)) {
            [$day, $month] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{2})-(\d{2})$/', $t, $m)) {
            [$month, $day] = [(int) $m[1], (int) $m[2]];
        } else {
            throw new HttpError(400, 'Abbuchungsdatum bitte als TT.MM. angeben');
        }
        $max = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$month - 1] ?? 0;
        if ($day < 1 || $day > $max) {
            throw new HttpError(400, 'Abbuchungsdatum gibt es nicht');
        }
        return ($year !== null ? sprintf('%04d-', $year) : '') . sprintf('%02d-%02d', $month, $day);
    }

    // --- Kostenarten ------------------------------------------------------------------

    /**
     * Kostenarten der Fixkosten mit Anzahl der Fixkosten je Art. Beim ersten Aufruf mit der Vorgabe
     * und den Kostenarten bestehender Fixkosten gefüllt.
     * @return list<array{id:int,name:string,used:int}>
     */
    public function categories(): array
    {
        if (!(int) $this->pdo->query('SELECT COUNT(*) FROM plan_categories')->fetchColumn()) {
            $names = self::CATEGORIES;
            $stmt = $this->pdo->prepare("SELECT DISTINCT category FROM plan_items WHERE kind = 'expense' ORDER BY sort, id");
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
                if (!in_array(mb_strtolower($n), array_map('mb_strtolower', $names), true)) {
                    $names[] = $n;
                }
            }
            $ins = $this->pdo->prepare('INSERT OR IGNORE INTO plan_categories (name, sort) VALUES (?, ?)');
            foreach ($names as $i => $n) {
                $ins->execute([$n, $i + 1]);
            }
        }
        $rows = $this->pdo->query("SELECT c.id, c.name, (SELECT COUNT(*) FROM plan_items i WHERE i.kind = 'expense' AND i.category = c.name COLLATE NOCASE) AS used
            FROM plan_categories c ORDER BY c.sort, c.id")->fetchAll();
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'used' => (int) $r['used']], $rows);
    }

    /** Neue Kostenart anlegen oder umbenennen; beim Umbenennen ziehen die Fixkosten mit. */
    public function saveCategory(array $b, ?int $id = null): array
    {
        $name = $this->categoryName($b['name'] ?? '');
        $this->categories();
        $same = $this->pdo->prepare('SELECT id FROM plan_categories WHERE name = ? COLLATE NOCASE');
        $same->execute([$name]);
        $other = $same->fetchColumn();
        if ($other !== false && (int) $other !== $id) {
            throw new HttpError(409, "Die Kostenart „{$name}“ gibt es schon");
        }
        if ($id === null) {
            $sort = (int) $this->pdo->query('SELECT COALESCE(MAX(sort), 0) + 1 FROM plan_categories')->fetchColumn();
            $this->pdo->prepare('INSERT INTO plan_categories (name, sort) VALUES (?, ?)')->execute([$name, $sort]);
            $id = (int) $this->pdo->lastInsertId();
        } else {
            $old = $this->category($id);
            $this->pdo->beginTransaction();
            $this->pdo->prepare('UPDATE plan_categories SET name = ? WHERE id = ?')->execute([$name, $id]);
            $this->pdo->prepare("UPDATE plan_items SET category = ? WHERE kind = 'expense' AND category = ? COLLATE NOCASE")->execute([$name, $old]);
            $this->pdo->commit();
        }
        foreach ($this->categories() as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        throw new HttpError(404, 'Kostenart nicht gefunden');
    }

    /** Kostenart löschen; ihre Fixkosten wandern zu move_to (nötig, wenn noch Fixkosten dazugehören). */
    public function deleteCategory(int $id, ?string $moveTo): array
    {
        $old = $this->category($id);
        $list = $this->categories();
        if (count($list) <= 1) {
            throw new HttpError(400, 'Mindestens eine Kostenart muss bleiben');
        }
        $used = 0;
        foreach ($list as $c) {
            if ($c['id'] === $id) {
                $used = $c['used'];
            }
        }
        $target = null;
        if ($used) {
            foreach ($list as $c) {
                if ($c['id'] !== $id && mb_strtolower($c['name']) === mb_strtolower(trim((string) $moveTo))) {
                    $target = $c['name'];
                }
            }
            if ($target === null) {
                throw new HttpError(400, "Zu „{$old}“ gehören noch {$used} Fixkosten: bitte angeben, zu welcher Kostenart sie wechseln");
            }
        }
        $this->pdo->beginTransaction();
        if ($target !== null) {
            $this->pdo->prepare("UPDATE plan_items SET category = ? WHERE kind = 'expense' AND category = ? COLLATE NOCASE")->execute([$target, $old]);
        }
        $this->pdo->prepare('DELETE FROM plan_categories WHERE id = ?')->execute([$id]);
        $this->pdo->commit();
        return ['deleted' => $id, 'moved' => $used, 'to' => $target];
    }

    private function category(int $id): string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM plan_categories WHERE id = ?');
        $stmt->execute([$id]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            throw new HttpError(404, 'Kostenart nicht gefunden');
        }
        return (string) $name;
    }

    private function categoryName(mixed $raw): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $raw) ?? '');
        if ($name === '' || mb_strlen($name) > 60) {
            throw new HttpError(400, 'Name der Kostenart nötig (höchstens 60 Zeichen)');
        }
        if (mb_strtolower($name) === mb_strtolower(self::INCOME_CATEGORY)) {
            throw new HttpError(400, "„" . self::INCOME_CATEGORY . "“ ist für feste Einnahmen reserviert");
        }
        return $name;
    }

    /** Kostenart eines Fixkosten-Postens: bekannte in ihrer Schreibweise, unbekannte (z. B. beim Import) neu anlegen. */
    private function ensureCategory(string $name): string
    {
        foreach ($this->categories() as $c) {
            if (mb_strtolower($c['name']) === mb_strtolower($name)) {
                return $c['name'];
            }
        }
        return $this->saveCategory(['name' => $name])['name'];
    }

    public function saveSalary(int $profileId, string $ym, array $b): array
    {
        $this->requireParentProfile($profileId);
        $month = $this->ym($ym);
        $gross = filter_var($b['gross_cents'] ?? 0, FILTER_VALIDATE_INT);
        $net = filter_var($b['net_cents'] ?? 0, FILTER_VALIDATE_INT);
        if ($month === null || $gross === false || $net === false || $gross < 0 || $net < 0) {
            throw new HttpError(400, 'Monat JJJJ-MM und Brutto/Netto in Cent nötig');
        }
        $this->pdo->prepare('INSERT INTO salaries (profile_id, month, gross_cents, net_cents, note) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (profile_id, month) DO UPDATE SET gross_cents = excluded.gross_cents, net_cents = excluded.net_cents, note = excluded.note')
            ->execute([$profileId, $month, $gross, $net, mb_substr(trim((string) ($b['note'] ?? '')), 0, 200)]);
        $this->forget();
        return $this->salary($profileId, $month);
    }

    public function deleteSalary(int $profileId, string $ym): void
    {
        $this->pdo->prepare('DELETE FROM salaries WHERE profile_id = ? AND month = ?')->execute([$profileId, $ym]);
        $this->forget();
    }

    public function saveScenario(array $b, ?int $id = null): array
    {
        $profileId = (int) ($b['profile_id'] ?? 0);
        $this->requireParentProfile($profileId);
        $name = trim((string) ($b['name'] ?? ''));
        $base = filter_var($b['base_cents'] ?? null, FILTER_VALIDATE_INT);
        if ($name === '' || $base === false || $base <= 0) {
            throw new HttpError(400, 'Name und Grundentgelt nötig');
        }
        $num = fn ($k, $d) => is_numeric($b[$k] ?? null) ? (float) $b[$k] : $d;
        $ratio = is_numeric($b['net_ratio'] ?? null) && (float) $b['net_ratio'] > 0 && (float) $b['net_ratio'] <= 1 ? (float) $b['net_ratio'] : null;
        $values = [$profileId, mb_substr($name, 0, 80), $base, $num('points', 0), $num('percent_per_point', 0.28), $num('hours', 35),
            max(1, $num('standard_hours', 35)), $this->ym($b['from_month'] ?? null), (int) !empty($b['use_in_plan']), $ratio];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO salary_scenarios (profile_id, name, base_cents, points, percent_per_point, hours, standard_hours,
                from_month, use_in_plan, net_ratio) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute($values);
            $id = (int) $this->pdo->lastInsertId();
        } else {
            if (!$this->exists('salary_scenarios', $id)) {
                throw new HttpError(404, 'Simulation nicht gefunden');
            }
            $this->pdo->prepare('UPDATE salary_scenarios SET profile_id = ?, name = ?, base_cents = ?, points = ?, percent_per_point = ?, hours = ?,
                standard_hours = ?, from_month = ?, use_in_plan = ?, net_ratio = ? WHERE id = ?')->execute([...$values, $id]);
        }
        $this->forget();
        foreach ($this->scenarios() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        throw new HttpError(500, 'Simulation verschwunden');
    }

    public function saveLoan(array $b, ?int $id = null): array
    {
        $name = trim((string) ($b['name'] ?? ''));
        $principal = filter_var($b['principal_cents'] ?? null, FILTER_VALIDATE_INT);
        $rate = is_numeric($b['rate_percent'] ?? null) ? (float) $b['rate_percent'] : null;
        $start = $this->date($b['start_date'] ?? null);
        $first = $this->date($b['first_payment'] ?? null) ?? ($start ? (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d') : null);
        if ($name === '' || $principal === false || $principal <= 0 || $rate === null || $rate < 0 || $rate > 30 || $start === null) {
            throw new HttpError(400, 'Name, ursprüngliche Summe, Zinssatz (0–30 %) und Auszahlungsdatum nötig');
        }
        $payment = filter_var($b['payment_cents'] ?? null, FILTER_VALIDATE_INT);
        $months = filter_var($b['months'] ?? null, FILTER_VALIDATE_INT);
        $months = $months === false || $months === null || $months <= 0 ? null : $months;
        $kind = in_array($b['kind'] ?? 'kredit', self::LOAN_KINDS, true) ? ($b['kind'] ?? 'kredit') : 'kredit';
        $revolving = $kind !== 'kredit';
        if ($revolving) {
            $months = null;   // Karte/Dispo: keine feste Laufzeit, die Rückzahlung trägt ihr je Monat ein
            $payment = $payment === false || $payment === null || $payment < 0 ? 0 : $payment;
        }
        if (!$revolving && ($payment === false || $payment === null || $payment <= 0) && $months !== null) {
            $payment = self::annuity($principal, $rate, $months);   // Rate aus der Laufzeit
        }
        if (!$revolving && ($payment === false || $payment === null || $payment <= 0)) {
            throw new HttpError(400, 'Monatsrate oder Laufzeit in Monaten nötig');
        }
        $limit = filter_var($b['limit_cents'] ?? null, FILTER_VALIDATE_INT);
        $limit = $limit === false || $limit === null || $limit <= 0 ? null : $limit;
        $changes = [];
        foreach ((array) ($b['rate_changes'] ?? []) as $c) {
            $d = $this->date($c['date'] ?? null);
            $cr = is_numeric($c['rate_percent'] ?? null) ? (float) $c['rate_percent'] : null;
            $cb = filter_var($c['balance_cents'] ?? null, FILTER_VALIDATE_INT);
            $cb = $cb === false || $cb === null || $cb < 0 ? null : $cb;
            if ($d === null || ($cr === null && $cb === null)) {
                continue;
            }
            if ($cr !== null && ($cr < 0 || $cr > 30)) {
                throw new HttpError(400, 'Zinssatz bitte zwischen 0 und 30 %');
            }
            $changes[$d] = ['date' => $d, 'rate_percent' => $cr, 'balance_cents' => $cb];
        }
        ksort($changes);
        $changes = array_values($changes);
        $knownBalance = filter_var($b['known_balance_cents'] ?? null, FILTER_VALIDATE_INT);
        $knownDate = $this->date($b['known_date'] ?? null);
        if ($knownBalance === false || $knownDate === null) {
            $knownBalance = null;
            $knownDate = null;
        }
        $extra = [];
        foreach ((array) ($b['extra'] ?? []) as $x) {
            $d = $this->date($x['date'] ?? null);
            $c = filter_var($x['cents'] ?? null, FILTER_VALIDATE_INT);
            if ($d !== null && $c !== false && $c > 0) {
                $extra[] = ['date' => $d, 'cents' => $c];
            }
        }
        $profile = isset($b['profile_id']) && $b['profile_id'] !== '' && $b['profile_id'] !== null ? (int) $b['profile_id'] : null;
        if ($profile !== null && !in_array($profile, array_map(fn ($p) => (int) $p['id'], $this->profiles()), true)) {
            throw new HttpError(400, 'Unbekannte Person');
        }
        $values = [mb_substr($name, 0, 80), $profile, $principal, $rate, $start, $first, $payment, $months, (int) (!$revolving && !empty($b['capitalize'])), $knownBalance, $knownDate,
            json_encode($extra), mb_substr(trim((string) ($b['note'] ?? '')), 0, 300), $kind, $limit, json_encode($changes)];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO loans (name, profile_id, principal_cents, rate_percent, start_date, first_payment, payment_cents,
                installments, capitalize, known_balance_cents, known_date, extra, note, kind, limit_cents, rate_changes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute($values);
            $id = (int) $this->pdo->lastInsertId();
        } else {
            if (!$this->exists('loans', $id)) {
                throw new HttpError(404, 'Kredit nicht gefunden');
            }
            $this->pdo->prepare('UPDATE loans SET name = ?, profile_id = ?, principal_cents = ?, rate_percent = ?, start_date = ?, first_payment = ?,
                payment_cents = ?, installments = ?, capitalize = ?, known_balance_cents = ?, known_date = ?, extra = ? , note = ?, kind = ?, limit_cents = ?,
                rate_changes = ? WHERE id = ?')->execute([...$values, $id]);
        }
        unset($this->loanCache[$id]);
        $this->syncLoanItems();
        return $this->loan($id);
    }

    /**
     * Karte/Dispo in einem Monat (JJJJ-MM, höchstens der laufende) als ausgeglichen markieren oder den Haken entfernen.
     * Laufender Monat: ab heute 0 €; frühere Monate: am Monatsende.
     */
    public function saveLoanSettled(int $id, string $ym, bool $on): array
    {
        $stmt = $this->pdo->prepare('SELECT kind, settled FROM loans WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpError(404, 'Kredit nicht gefunden');
        }
        if (($row['kind'] ?? 'kredit') === 'kredit') {
            throw new HttpError(400, 'Ausgleichen geht nur bei Kreditkarte und Dispo');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new HttpError(400, 'Monat bitte als JJJJ-MM');
        }
        $now = $this->today->format('Y-m');
        if ($ym > $now) {
            throw new HttpError(400, 'Ausgleichen geht nur für diesen oder frühere Monate');
        }
        $settled = json_decode((string) ($row['settled'] ?? '{}'), true) ?: [];
        if ($on) {
            $settled[$ym] = $ym === $now ? $this->today->format('Y-m-d') : (new DateTimeImmutable($ym . '-01'))->format('Y-m-t');
        } else {
            unset($settled[$ym]);
        }
        ksort($settled);
        $this->pdo->prepare('UPDATE loans SET settled = ? WHERE id = ?')->execute([json_encode($settled ?: new \stdClass()), $id]);
        unset($this->loanCache[$id]);
        return $this->loan($id);
    }

    /** Neuer Stand laut Konto (z. B. nach dem Ausgleich wieder im Dispo): ab dem Tag zählt diese Restschuld. */
    public function saveLoanBalance(int $id, array $b): array
    {
        $stmt = $this->pdo->prepare('SELECT rate_changes FROM loans WHERE id = ?');
        $stmt->execute([$id]);
        $raw = $stmt->fetchColumn();
        if ($raw === false) {
            throw new HttpError(404, 'Kredit nicht gefunden');
        }
        $date = $this->date($b['date'] ?? null) ?? $this->today->format('Y-m-d');
        $cents = filter_var($b['balance_cents'] ?? null, FILTER_VALIDATE_INT);
        if ($cents === false || $cents === null || $cents < 0) {
            throw new HttpError(400, 'Betrag ungültig');
        }
        $changes = [];
        foreach (json_decode((string) $raw, true) ?: [] as $c) {
            $changes[(string) $c['date']] = $c;
        }
        $changes[$date] = ['date' => $date, 'rate_percent' => $changes[$date]['rate_percent'] ?? null, 'balance_cents' => $cents];
        ksort($changes);
        $this->pdo->prepare('UPDATE loans SET rate_changes = ? WHERE id = ?')->execute([json_encode(array_values($changes)), $id]);
        unset($this->loanCache[$id]);
        return $this->loan($id);
    }

    /** Rückzahlung eines Monats (JJJJ-MM) eintragen; null/leer entfernt sie wieder (dann gilt die Monatsrate). */
    public function saveLoanPayment(int $id, string $ym, mixed $cents): array
    {
        $row = $this->pdo->prepare('SELECT payments, paid_on FROM loans WHERE id = ?');
        $row->execute([$id]);
        $found = $row->fetch();
        $raw = $found ? $found['payments'] : false;
        $paidOn = $found ? (json_decode((string) ($found['paid_on'] ?? '{}'), true) ?: []) : [];
        if ($raw === false) {
            throw new HttpError(404, 'Kredit nicht gefunden');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $ym)) {
            throw new HttpError(400, 'Monat bitte als JJJJ-MM');
        }
        $payments = json_decode((string) ($raw ?? '{}'), true) ?: [];
        $c = filter_var($cents, FILTER_VALIDATE_INT);
        if ($cents === null || $cents === '' ) {
            unset($payments[$ym], $paidOn[$ym]);
        } elseif ($c === false || $c < 0) {
            throw new HttpError(400, 'Betrag ungültig');
        } else {
            $payments[$ym] = $c;
            // laufender Monat: zählt ab dem Tag des Eintrags (ein späterer neuer Stand kommt danach)
            if ($ym === $this->today->format('Y-m')) {
                $paidOn[$ym] = $this->today->format('Y-m-d');
            } else {
                unset($paidOn[$ym]);
            }
        }
        ksort($payments);
        $this->pdo->prepare('UPDATE loans SET payments = ?, paid_on = ? WHERE id = ?')
            ->execute([json_encode($payments ?: new \stdClass()), json_encode($paidOn ?: new \stdClass()), $id]);
        unset($this->loanCache[$id]);
        return $this->loan($id);
    }

    public function delete(string $table, int $id): void
    {
        if (!in_array($table, ['plan_items', 'salary_scenarios', 'loans', 'extra_income'], true)) {
            throw new \InvalidArgumentException($table);
        }
        if ($table === 'loans') {
            $this->pdo->prepare('DELETE FROM plan_items WHERE loan_id = ?')->execute([$id]);   // die Rate geht mit
        } elseif ($table === 'plan_items' && $this->pdo->query('SELECT loan_id FROM plan_items WHERE id = ' . $id)->fetchColumn()) {
            throw new HttpError(409, 'Diese Rate kommt aus dem Reiter „Kredite“: dort den Kredit löschen');
        }
        if ($table === 'plan_items') {
            $this->pdo->prepare('DELETE FROM plan_item_changes WHERE item_id = ?')->execute([$id]);
        } elseif ($table === 'loans') {
            $this->pdo->prepare('DELETE FROM plan_item_changes WHERE item_id NOT IN (SELECT id FROM plan_items)')->execute();
        }
        $stmt = $this->pdo->prepare("DELETE FROM $table WHERE id = ?");
        $stmt->execute([$id]);
        $this->forget();
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Nicht gefunden');
        }
    }

    // --- Hilfen ----------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    public function profiles(): array
    {
        return $this->profiles ??= array_map(fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'role' => $p['role'], 'color' => $p['color']],
            $this->pdo->query('SELECT id, name, role, color FROM profiles ORDER BY role DESC, id')->fetchAll());
    }

    /** @return list<array<string,mixed>> */
    private function parents(): array
    {
        return array_values(array_filter($this->profiles(), fn ($p) => $p['role'] === 'parent'));
    }

    private function requireParentProfile(int $id): void
    {
        if (!in_array($id, array_map(fn ($p) => (int) $p['id'], $this->parents()), true)) {
            throw new HttpError(400, 'Gehalt gibt es nur für Eltern');
        }
    }

    private function exists(string $table, int $id): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM $table WHERE id = ?");
        $stmt->execute([$id]);
        return (bool) $stmt->fetchColumn();
    }

    private function ym(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v)) {
            throw new HttpError(400, 'Monat im Format JJJJ-MM');
        }
        return $v;
    }

    private function date(mixed $v): ?string
    {
        if (!is_string($v) || $v === '') {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new HttpError(400, 'Datum im Format JJJJ-MM-TT');
        }
        return $v;
    }
}
