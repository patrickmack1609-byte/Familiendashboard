<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Monats- und Jahresabschluss der Budgetplanung als Excel-Datei auf dem Server (Aufbau wie die Excel-Vorlage:
 * Bezeichnung | je Person | Gesamt | Kostenart | Aufschlüsselung, darunter Summe Einkünfte, Summe Ausgaben, Delta).
 *
 * Strato Basic hat keine Cronjobs: ensure() läuft beim Öffnen der Budgetplanung und nachts vom Pi aus und legt
 * jeden abgeschlossenen Monat einmal ab. Den Jahresabschluss gibt es erst, wenn die Eltern ihn im Reiter Jahr
 * bestätigen (confirmYear()). Ablage: data/budgetplanung/JJJJ/.
 */
final class PlanExport
{
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const MON = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
    private const SPLITS = ['alle' => 'gleich auf alle', 'erwachsene' => 'nur Erwachsene', 'auswahl' => 'gleich auf Auswahl',
        'person' => 'je Person', 'ausgaben' => 'aus den Ausgaben'];
    private const INTERVALS = ['monat' => 'monatlich', 'quartal' => 'vierteljährlich', 'halbjahr' => 'halbjährlich', 'jahr' => 'jährlich'];
    /** so viele abgeschlossene Monate werden höchstens nachgeholt (z. B. nach längerer Pause) */
    private const CATCH_UP = 12;

    /** @param (\Closure(DateTimeImmutable,DateTimeImmutable):list<Event>)|null $calendar aktuelle Termine fürs Blatt „Termine Steuer“ */
    public function __construct(private readonly PDO $pdo, private readonly string $dir, private readonly DateTimeImmutable $today,
        private readonly ?\Closure $calendar = null)
    {
    }

    /**
     * Fehlende Monatsabschlüsse anlegen: jeder abgeschlossene Monat seit dem Start der Funktion.
     * @return list<string> neu angelegte Monate (JJJJ-MM)
     */
    public function ensure(): array
    {
        $last = $this->today->modify('first day of last month')->format('Y-m');
        $since = $this->setting('plan_export_since');
        if ($since === null) {
            $since = $last;   // ab jetzt: der gerade abgeschlossene Monat ist der erste
            $this->setSetting('plan_export_since', $since);
        }
        $first = max($since, (new DateTimeImmutable($last . '-01'))->modify('-' . (self::CATCH_UP - 1) . ' months')->format('Y-m'));
        $done = array_flip(array_column($this->list(), 'period'));
        $made = [];
        for ($ym = $first; $ym <= $last; $ym = (new DateTimeImmutable($ym . '-01'))->modify('+1 month')->format('Y-m')) {
            if (!isset($done[$ym])) {
                $this->month($ym);
                $made[] = $ym;
            }
        }
        return $made;
    }

    /**
     * Jahresabschluss, den die Eltern im Reiter Jahr bestätigt haben. Von selbst legt die App ihn nie ab, weil nach
     * Neujahr noch Lohnsteuerbescheinigungen und Rechnungen nachgetragen werden.
     */
    public function confirmYear(int $year): array
    {
        foreach ($this->list($year) as $e) {
            if ($e['kind'] === 'jahr') {
                throw new HttpError(409, "Der Jahresabschluss $year liegt schon auf dem Server");
            }
        }
        if (!$this->yearOpen($year)) {
            throw new HttpError(400, "Für $year gibt es noch keinen Jahresabschluss");
        }
        return $this->year($year);
    }

    /**
     * Stand des Jahresabschlusses für den Reiter Jahr. open: Jahr ist vorbei, der Abschluss wartet auf die Bestätigung.
     * changed: Seit dem Ablegen hat sich etwas für die Steuererklärung geändert.
     * @return array{open:bool,changed:bool}
     */
    public function yearState(int $year): array
    {
        $export = array_values(array_filter($this->list($year), fn ($e) => $e['kind'] === 'jahr'))[0] ?? null;
        if ($export === null) {
            return ['open' => $this->yearOpen($year), 'changed' => false];
        }
        if ($export['archived']) {
            return ['open' => false, 'changed' => false];
        }
        $sheet = new TaxSheet((new Planning($this->pdo, $this->today))->overview($year), $this->today);
        return ['open' => false, 'changed' => $sheet->signature() !== $this->setting("plan_export_tax_$year")];
    }

    /** Vergangenes Jahr seit dem Start der Abschlüsse. */
    private function yearOpen(int $year): bool
    {
        $since = $this->setting('plan_export_since');
        return $since !== null && $year >= (int) substr($since, 0, 4) && $year < (int) $this->today->format('Y');
    }

    /** @return list<array{id:int,period:string,kind:string,file:string,bytes:int,sha256:string,created_at:string,archived:bool,due:bool}> */
    public function list(?int $year = null): array
    {
        $sql = 'SELECT * FROM plan_exports' . ($year ? ' WHERE substr(period, 1, 4) = ?' : '') . ' ORDER BY period DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($year ? [(string) $year] : []);
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'period' => $r['period'], 'kind' => strlen($r['period']) === 4 ? 'jahr' : 'monat',
            'file' => $r['file'], 'bytes' => (int) $r['bytes'], 'sha256' => $r['sha256'], 'created_at' => $r['created_at']]
            + Archive::flags('budgetplanung', $r, $this->dir, $this->today), $stmt->fetchAll());
    }

    /** @return array{0:string,1:string} Inhalt und Dateiname */
    public function file(int $id): array
    {
        foreach ($this->list() as $e) {
            if ($e['id'] === $id) {
                $path = $this->dir . '/' . $e['file'];
                if ($e['archived']) {
                    throw new HttpError(410, 'Die Datei ist älter als ' . Archive::YEARS . ' Jahre und liegt nur noch auf dem Storage Share');
                }
                if (!is_file($path)) {
                    throw new HttpError(404, 'Datei fehlt auf dem Server');
                }
                return [(string) file_get_contents($path), basename($e['file'])];
            }
        }
        throw new HttpError(404, 'Abschluss nicht gefunden');
    }

    /** Einen Abschluss mit dem heutigen Stand neu schreiben (z. B. nach nachträglichen Änderungen). */
    public function refresh(int $id): array
    {
        foreach ($this->list() as $e) {
            if ($e['id'] === $id) {
                return strlen($e['period']) === 4 ? $this->year((int) $e['period']) : $this->month($e['period']);
            }
        }
        throw new HttpError(404, 'Abschluss nicht gefunden');
    }

    /** Monatsabschluss JJJJ-MM anlegen (oder neu schreiben). */
    public function month(string $ym): array
    {
        $planning = new Planning($this->pdo, $this->today);
        $data = $planning->overview((int) substr($ym, 0, 4));
        $m = null;
        foreach ($data['months'] as $x) {
            if ($x['month'] === $ym) {
                $m = $x;
            }
        }
        if ($m === null) {
            throw new HttpError(404, 'Monat nicht gefunden');
        }
        $label = self::MONTHS[(int) substr($ym, 5) - 1] . ' ' . substr($ym, 0, 4);
        $x = new Xlsx();
        $x->sheet('Budgetplanung', $this->table("Budgetplanung $label", $data, [$m], 1), $this->widths($data), 3);
        $x->sheet('Kostenarten', $this->categories("Kostenarten $label", [$m], [$label]), [26, 16, 16]);
        $x->sheet('Ausgaben', $this->expenses("Erfasste Ausgaben $label", $data, [$m], 1), [26, 16, 16, 12]);
        $x->sheet('Gehalt', $this->salaries("Gehalt $label", $data, [$m], [$label]), [14, 16, 16, 16]);
        $x->sheet('Kredite', $this->loans("Kredite am " . (new DateTimeImmutable($ym . '-01'))->format('t.m.Y'), $planning, $data,
            (new DateTimeImmutable($ym . '-01'))->format('Y-m-t'), [$m]), [30, 14, 14, 18, 16]);
        return $this->store($ym, substr($ym, 0, 4) . "/{$ym}_Budgetplanung.xlsx", $x);
    }

    /** Jahresabschluss JJJJ anlegen (oder neu schreiben). */
    public function year(int $year): array
    {
        $known = $this->calendarIds($year);   // zuerst: zieht geänderte Termine nach
        $planning = new Planning($this->pdo, $this->today);
        $data = $planning->overview($year);
        $ms = $data['months'];
        $x = new Xlsx();
        $x->sheet('Jahr', $this->table("Jahresabschluss $year", $data, $ms, 12), $this->widths($data), 3);
        $x->sheet('Monate', $this->monthly("Fixkosten und Einnahmen je Monat $year", $data), array_merge([30], array_fill(1, 13, 12), [16]), 3);
        $x->sheet('Kostenarten', $this->categories("Kostenarten je Monat $year", $ms, self::MON), array_merge([22], array_fill(1, 13, 12)), 3);
        $x->sheet('Ausgaben', $this->expenses("Erfasste Ausgaben $year", $data, $ms, 12), [26, 16, 16, 12]);
        $x->sheet('Gehalt', $this->salaries("Gehalt je Monat $year", $data, $ms, self::MON), [14, 16, 16, 16]);
        $x->sheet('Kredite', $this->loans("Kredite am 31.12.$year", $planning, $data, "$year-12-31", $ms), [30, 14, 14, 18, 16]);
        $tax = new TaxSheet($data, $this->today);
        $x->sheet('Steuererklärung', $tax->rows(), TaxSheet::WIDTHS);
        $taxfix = new Taxfix($data);
        $x->sheet('Taxfix', $taxfix->rows(), Taxfix::WIDTHS);
        $x->sheet('Termine Steuer', $this->taxEvents("Termine für die Steuererklärung $year", $year, $data, $known), [14, 14, 16, 34, 24, 32, 40, 20, 14, 30], 3);
        $out = $this->store((string) $year, "$year/{$year}_Jahresabschluss_Budgetplanung.xlsx", $x);
        $this->setSetting("plan_export_tax_$year", $tax->signature());
        return $out;
    }

    // --- Blätter -----------------------------------------------------------------------

    /** Wie die Excel-Vorlage: eine Zeile je Gehalt, Sondereinnahme und Posten, Spalten je Person. */
    private function table(string $title, array $data, array $months, int $n): array
    {
        $people = $data['profiles'];
        $pc = count($people);
        $total = Xlsx::col($pc + 1);
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]],
            [['v' => $n === 1 ? 'Werte des Monats, Stand ' . $this->today->format('d.m.Y') : 'Summe der zwölf Monate, Stand ' . $this->today->format('d.m.Y'), 's' => Xlsx::QUIET]],
            array_merge([['v' => 'Bezeichnung', 's' => Xlsx::HEAD]], array_map(fn ($p) => ['v' => $p['name'], 's' => Xlsx::HEAD], $people),
                [['v' => 'Gesamt', 's' => Xlsx::HEAD], ['v' => 'Kostenart', 's' => Xlsx::HEAD], ['v' => 'Aufschlüsselung', 's' => Xlsx::HEAD],
                    ['v' => 'Rhythmus', 's' => Xlsx::HEAD]])];
        $line = function (string $name, array $perPerson, string $cat, string $split, string $rhythm) use (&$rows, $people, $total) {
            $r = count($rows) + 1;
            $row = [$name];
            $sum = 0;
            foreach ($people as $p) {
                $c = $perPerson[(string) $p['id']] ?? 0;
                $sum += $c;
                $row[] = $c ? ['v' => $c / 100, 's' => Xlsx::EURO] : null;
            }
            $row[] = ['v' => $sum / 100, 's' => Xlsx::EURO, 'f' => "SUM(B$r:" . Xlsx::col(count($people)) . "$r)"];
            array_push($row, $cat, $split, $rhythm);
            $rows[] = $row;
        };
        $sumOf = function (callable $pick) use ($months): array {
            $out = [];
            foreach ($months as $m) {
                foreach ($pick($m) as $pid => $c) {
                    $out[(string) $pid] = ($out[(string) $pid] ?? 0) + $c;
                }
            }
            return $out;
        };
        $incomeStart = count($rows) + 1;
        // Gehälter (netto)
        foreach ($people as $p) {
            if ($p['role'] !== 'parent') {
                continue;
            }
            $per = $sumOf(fn ($m) => isset($m['salaries'][(string) $p['id']]) ? [(string) $p['id'] => $m['salaries'][(string) $p['id']]['net_cents']] : []);
            $src = array_unique(array_map(fn ($m) => $m['salaries'][(string) $p['id']]['source'] ?? '', $months));
            $line("Gehalt {$p['name']} (netto)", $per, 'Einkommen', implode(' / ', array_filter($src)), 'monatlich');
        }
        // Sondereinnahmen
        foreach ($months as $m) {
            foreach ($m['extras'] ?? [] as $e) {
                $line($e['description'] !== '' ? $e['description'] : 'Sondereinnahme', $e['persons'], 'Sondereinnahme',
                    'am ' . (new DateTimeImmutable($e['received_on']))->format('d.m.Y'), 'einmalig');
            }
        }
        $items = $data['items'];
        $value = fn (array $it) => $sumOf(fn ($m) => $m['items'][(string) $it['id']]['persons'] ?? []);
        foreach ($items as $it) {
            if ($it['kind'] === 'income' && array_sum($value($it))) {
                $line($it['name'], $value($it), 'Einkommen', self::SPLITS[$it['split']] ?? $it['split'], $this->rhythm($it));
            }
        }
        $incomeEnd = count($rows);
        $expenseStart = $incomeEnd + 1;
        $order = array_flip(array_column((new Planning($this->pdo, $this->today))->categories(), 'name'));
        $expense = array_values(array_filter($items, fn ($it) => $it['kind'] !== 'income' && array_sum($value($it))));
        usort($expense, fn ($a, $b) => [$order[$a['category']] ?? 999, $a['sort'], $a['id']] <=> [$order[$b['category']] ?? 999, $b['sort'], $b['id']]);
        foreach ($expense as $it) {
            $line($it['name'], $value($it), $it['category'], self::SPLITS[$it['split']] ?? $it['split'], $this->rhythm($it));
        }
        $expenseEnd = count($rows);
        $rows[] = [];
        // Summen wie in der Vorlage (mit Formeln)
        $sums = [];
        foreach (['Summe Einkünfte' => [$incomeStart, $incomeEnd], 'Summe Ausgaben' => [$expenseStart, $expenseEnd]] as $label => [$a, $b]) {
            $r = count($rows) + 1;
            $row = [['v' => $label, 's' => Xlsx::BOLD]];
            for ($c = 1; $c <= $pc + 1; $c++) {
                $col = Xlsx::col($c);
                $v = 0;
                for ($i = $a; $i <= $b; $i++) {
                    $cell = $rows[$i - 1][$c] ?? null;
                    $v += is_array($cell) ? (float) $cell['v'] : 0;
                }
                $row[] = ['v' => round($v, 2), 's' => Xlsx::EURO_BOLD, 'f' => $b >= $a ? "SUM($col$a:$col$b)" : '0'];
            }
            $rows[] = $row;
            $sums[] = $r;
        }
        $r = count($rows) + 1;
        $row = [['v' => 'Delta', 's' => Xlsx::BOLD]];
        for ($c = 1; $c <= $pc + 1; $c++) {
            $col = Xlsx::col($c);
            $row[] = ['v' => round($rows[$sums[0] - 1][$c]['v'] - $rows[$sums[1] - 1][$c]['v'], 2), 's' => Xlsx::EURO_BOLD, 'f' => "$col{$sums[0]}-$col{$sums[1]}"];
        }
        $rows[] = $row;
        unset($total);
        return $rows;
    }

    /** Jahr: jede Zeile (Gehalt, Posten) mit den zwölf Monaten und der Summe. */
    private function monthly(string $title, array $data): array
    {
        $ms = $data['months'];
        $head = array_merge([['v' => 'Bezeichnung', 's' => Xlsx::HEAD]], array_map(fn ($l) => ['v' => $l, 's' => Xlsx::HEAD], self::MON),
            [['v' => 'Summe', 's' => Xlsx::HEAD], ['v' => 'Kostenart', 's' => Xlsx::HEAD]]);
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]], [['v' => 'Gesamtbetrag aller Personen je Monat', 's' => Xlsx::QUIET]], $head];
        $line = function (string $name, array $values, string $cat, int $style = Xlsx::EURO) use (&$rows) {
            $r = count($rows) + 1;
            $row = [$style === Xlsx::EURO_BOLD ? ['v' => $name, 's' => Xlsx::BOLD] : $name];
            foreach ($values as $v) {
                $row[] = ['v' => $v / 100, 's' => $style];
            }
            $row[] = ['v' => array_sum($values) / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(B$r:M$r)"];
            $row[] = $cat;
            $rows[] = $row;
        };
        foreach ($data['profiles'] as $p) {
            if ($p['role'] === 'parent') {
                $line("Gehalt {$p['name']} (netto)", array_map(fn ($m) => $m['salaries'][(string) $p['id']]['net_cents'] ?? 0, $ms), 'Einkommen');
            }
        }
        $line('Sondereinnahmen', array_map(fn ($m) => array_sum(array_map(fn ($e) => $e['amount_cents'], $m['extras'] ?? [])), $ms), 'Sondereinnahme');
        foreach (['income', 'expense'] as $kind) {
            foreach ($data['items'] as $it) {
                if (($it['kind'] === 'income') !== ($kind === 'income')) {
                    continue;
                }
                $vals = array_map(fn ($m) => $m['items'][(string) $it['id']]['total_cents'] ?? 0, $ms);
                if (array_sum($vals)) {
                    $line($it['name'], $vals, $kind === 'income' ? 'Einkommen' : $it['category']);
                }
            }
        }
        $rows[] = [];
        $line('Einnahmen', array_map(fn ($m) => $m['income_cents'], $ms), '', Xlsx::EURO_BOLD);
        $line('Ausgaben', array_map(fn ($m) => $m['expense_cents'], $ms), '', Xlsx::EURO_BOLD);
        $line('Saldo', array_map(fn ($m) => $m['saldo_cents'], $ms), '', Xlsx::EURO_BOLD);
        return $rows;
    }

    /** Kostenarten: Spalten = Monate (oder ein Monat), Zeilen = Kostenarten, Anteil am Netto. */
    private function categories(string $title, array $months, array $labels): array
    {
        $cats = [];
        foreach ($months as $m) {
            foreach ($m['categories'] as $k => $v) {
                $cats[$k] = ($cats[$k] ?? 0) + $v;
            }
        }
        arsort($cats);
        $income = array_sum(array_column($months, 'income_cents'));
        $multi = count($months) > 1;
        $head = [['v' => 'Kostenart', 's' => Xlsx::HEAD]];
        foreach ($multi ? $labels : ['Betrag'] as $l) {
            $head[] = ['v' => $l, 's' => Xlsx::HEAD];
        }
        if ($multi) {
            $head[] = ['v' => 'Summe', 's' => Xlsx::HEAD];
        }
        $head[] = ['v' => 'Anteil am Netto', 's' => Xlsx::HEAD];
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]], [], $head];
        $last = Xlsx::col(count($months));
        foreach ($cats as $k => $v) {
            if (!$v) {
                continue;
            }
            $r = count($rows) + 1;
            $row = [$k];
            foreach ($months as $m) {
                $row[] = ['v' => ($m['categories'][$k] ?? 0) / 100, 's' => Xlsx::EURO];
            }
            if ($multi) {
                $row[] = ['v' => $v / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(B$r:$last$r)"];
            }
            $row[] = ['v' => $income ? round($v / $income, 4) : 0, 's' => Xlsx::PERCENT];
            $rows[] = $row;
        }
        return $rows;
    }

    /** In „Ausgaben“ erfasste Kategorien: Ist gegen Limit. */
    private function expenses(string $title, array $data, array $months, int $n): array
    {
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]], [],
            [['v' => 'Kategorie', 's' => Xlsx::HEAD], ['v' => 'Ist', 's' => Xlsx::HEAD], ['v' => $n === 1 ? 'Limit' : 'Limit im Jahr', 's' => Xlsx::HEAD],
                ['v' => 'Anteil', 's' => Xlsx::HEAD]]];
        foreach ($data['expense_categories'] as $c) {
            $v = 0;
            foreach ($months as $m) {
                $v += $m['expenses'][(string) $c['id']] ?? $m['expenses'][$c['id']] ?? 0;
            }
            $limit = ((int) ($c['monthly_limit_cents'] ?? 0)) * $n;
            $rows[] = [$c['name'], ['v' => $v / 100, 's' => Xlsx::EURO], $limit ? ['v' => $limit / 100, 's' => Xlsx::EURO] : null,
                $limit ? ['v' => round($v / $limit, 4), 's' => Xlsx::PERCENT] : null];
        }
        return $rows;
    }

    private function salaries(string $title, array $data, array $months, array $labels): array
    {
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]], []];
        foreach ($data['profiles'] as $p) {
            if ($p['role'] !== 'parent') {
                continue;
            }
            $rows[] = [['v' => $p['name'], 's' => Xlsx::BOLD]];
            $rows[] = [['v' => 'Monat', 's' => Xlsx::HEAD], ['v' => 'Brutto', 's' => Xlsx::HEAD], ['v' => 'Netto', 's' => Xlsx::HEAD], ['v' => 'Quelle', 's' => Xlsx::HEAD]];
            $a = count($rows) + 1;
            foreach ($months as $i => $m) {
                $s = $m['salaries'][(string) $p['id']] ?? ['gross_cents' => 0, 'net_cents' => 0, 'source' => ''];
                $rows[] = [$labels[$i] ?? $m['month'], ['v' => $s['gross_cents'] / 100, 's' => Xlsx::EURO], ['v' => $s['net_cents'] / 100, 's' => Xlsx::EURO], $s['source']];
            }
            $b = count($rows);
            if ($b > $a) {
                $rows[] = [['v' => 'Summe', 's' => Xlsx::BOLD],
                    ['v' => array_sum(array_map(fn ($m) => $m['salaries'][(string) $p['id']]['gross_cents'] ?? 0, $months)) / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(B$a:B$b)"],
                    ['v' => array_sum(array_map(fn ($m) => $m['salaries'][(string) $p['id']]['net_cents'] ?? 0, $months)) / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(C$a:C$b)"]];
            }
            $rows[] = [];
        }
        return $rows;
    }

    private function loans(string $title, Planning $planning, array $data, string $date, array $months): array
    {
        $names = array_column($data['profiles'], 'name', 'id');
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]], [['v' => 'Restschuld laut Tilgungsplan, ohne laufende Zinsen', 's' => Xlsx::QUIET]],
            [['v' => 'Kredit', 's' => Xlsx::HEAD], ['v' => 'Person', 's' => Xlsx::HEAD], ['v' => 'Rate', 's' => Xlsx::HEAD],
                ['v' => 'Restschuld', 's' => Xlsx::HEAD], ['v' => 'abbezahlt', 's' => Xlsx::HEAD]]];
        $a = count($rows) + 1;
        $sum = 0;
        foreach ($data['loans'] as $l) {
            $b = $planning->balanceAt($l, $date);
            $sum += $b;
            $rows[] = [$l['name'], $l['profile_id'] ? ($names[$l['profile_id']] ?? '') : 'gemeinsam', ['v' => $l['payment_cents'] / 100, 's' => Xlsx::EURO],
                ['v' => $b / 100, 's' => Xlsx::EURO], $l['payoff_date'] ? (new DateTimeImmutable($l['payoff_date']))->format('d.m.Y') : 'nie (Rate zu klein)'];
        }
        $z = count($rows);
        if ($z >= $a) {
            $rows[] = [['v' => 'Summe', 's' => Xlsx::BOLD], null, null, ['v' => $sum / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(D$a:D$z)"]];
        }
        $paid = array_sum(array_map(fn ($m) => $m['categories']['Schuldentilgung'] ?? 0, $months));
        $rows[] = [];
        $rows[] = [count($months) > 1 ? 'Raten im Jahr' : 'Raten im Monat', null, ['v' => $paid / 100, 's' => Xlsx::EURO]];
        return $rows;
    }

    /** Gemerkte Steuer-Termine nachziehen. @return array<string,true>|null Termine, die jetzt im Kalender stehen; null = nicht abrufbar */
    private function calendarIds(int $year): ?array
    {
        $tax = new EventTax($this->pdo, $this->today->getTimezone());
        if ($this->calendar && $tax->forYear($year)) {
            try {
                $from = $this->today->setDate($year, 1, 1)->setTime(0, 0);
                $events = ($this->calendar)($from, $from->modify('+1 year'));
                $tax->refresh($events);
                return array_fill_keys(array_map(fn (Event $e) => $e->id, $events), true);
            } catch (HttpError $e) {
                error_log('Jahresabschluss: Kalender nicht erreichbar, nehme die gespeicherten Termine: ' . $e->getMessage());
            }
        }
        return null;
    }

    /** Termine mit Haken „Steuererklärung“ (z. B. Fahrten zum Arzt), untereinander nach Datum. @param array<string,true>|null $known */
    private function taxEvents(string $title, int $year, array $data, ?array $known): array
    {
        $names = array_column($data['profiles'], 'name', 'id');
        $list = (new EventTax($this->pdo, $this->today->getTimezone()))->forYear($year);
        $rows = [[['v' => $title, 's' => Xlsx::TITLE]],
            [['v' => $list ? (count($list) === 1 ? '1 Termin' : count($list) . ' Termine') . ' mit Haken „Steuererklärung“, Stand ' . $this->today->format('d.m.Y')
                : 'Kein Termin mit Haken „Steuererklärung“, Stand ' . $this->today->format('d.m.Y'), 's' => Xlsx::QUIET]],
            array_map(fn ($h) => ['v' => $h, 's' => Xlsx::HEAD], ['Datum', 'Bis', 'Uhrzeit', 'Termin', 'Für', 'Ort', 'Notiz', 'Gefahrene km', 'Fahrtkosten', 'Hinweis'])];
        foreach ($list as $t) {
            $day = $t['start']->format('d.m.Y');
            $last = $t['last']->format('d.m.Y');
            $who = array_filter(array_map(fn (int $id) => $names[$id] ?? null, $t['ids']));
            $rows[] = [$day, $last !== $day ? $last : null, $t['all_day'] ? 'ganztägig' : $t['start']->format('H:i') . '–' . $t['last']->format('H:i'),
                $t['title'], $who ? implode(', ', $who) : 'Ganze Familie', $t['location'], $t['note'],
                $t['driven_km'], $t['drive_cents'] === null ? null : ['v' => $t['drive_cents'] / 100, 's' => Xlsx::EURO],
                $known !== null && !isset($known[$t['id']]) ? 'nicht mehr im Kalender' : null];
        }
        if ($km = array_sum(array_column($list, 'driven_km'))) {
            $z = count($rows);
            $rows[] = [['v' => 'Fahrten zum Arzt', 's' => Xlsx::BOLD], null, null, null, null, null, ['v' => 'hin und zurück, 0,30 € je km', 's' => Xlsx::QUIET], ['v' => $km, 's' => Xlsx::BOLD],
                ['v' => array_sum(array_column($list, 'drive_cents')) / 100, 's' => Xlsx::EURO_BOLD, 'f' => "SUM(I4:I$z)"]];
        }
        return $rows;
    }

    // --- Hilfen ------------------------------------------------------------------------

    private function rhythm(array $it): string
    {
        $r = self::INTERVALS[$it['interval']] ?? $it['interval'];
        if (!empty($it['due_date'])) {
            $r .= ' ab ' . substr($it['due_date'], 3, 2) . '.' . substr($it['due_date'], 0, 2) . '.';
        }
        return $r;
    }

    private function widths(array $data): array
    {
        $w = [32];
        foreach ($data['profiles'] as $_) {
            $w[] = 13;
        }
        return array_merge($w, [14, 18, 22, 20]);
    }

    private function store(string $period, string $rel, Xlsx $x): array
    {
        $path = $this->dir . '/' . $rel;
        $x->save($path);
        $bytes = (int) filesize($path);
        $sha = hash_file('sha256', $path);
        $this->pdo->prepare('INSERT INTO plan_exports (period, file, bytes, sha256, created_at) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(period) DO UPDATE SET file = excluded.file, bytes = excluded.bytes, sha256 = excluded.sha256, created_at = excluded.created_at, archived_at = NULL')
            ->execute([$period, $rel, $bytes, $sha, $this->today->format('Y-m-d H:i:s')]);
        foreach ($this->list() as $e) {
            if ($e['period'] === $period) {
                return $e;
            }
        }
        throw new \RuntimeException('Abschluss nicht gespeichert');
    }

    private function setting(string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function setSetting(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }
}
