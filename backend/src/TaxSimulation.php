<?php
declare(strict_types=1);

namespace Familie;

/**
 * Dieselbe Rechnung wie public/steuer.js, für das Blatt „Steuererklärung“ im Jahresabschluss (PlanExport.php).
 * Beträge in Euro. Beide Fassungen müssen gleich rechnen: Das prüfen backend/tests/TaxSimulationTest.php und
 * tests/js/steuer.test.mjs mit denselben Fällen (tests/steuer-faelle.json). Neue Jahreswerte immer in beiden eintragen.
 */
final class TaxSimulation
{
    /** Bedeutung der Werte: siehe TAX_YEARS in public/steuer.js */
    private const YEARS = [
        2025 => ['tarif' => [12096, 17443, 68480, 277825, 932.3, 176.64], 'klasse5' => [13785, 34240, 222260], 'rv' => 96600, 'kv' => 66150, 'kind' => 9600, 'kindergeld' => 3060],
        2026 => ['tarif' => [12348, 17799, 69878, 277825, 914.51, 173.1], 'klasse5' => [14071, 34939, 222260], 'rv' => 101400, 'kv' => 69750, 'kind' => 9756, 'kindergeld' => 3108],
    ];
    public const ALLOWANCE = 1230;
    private const SPECIAL = 36;
    /** Handwerker statt haushaltsnaher Dienstleistung (§ 35a EStG); dieselbe Regel in taxInput() in public/planung.js */
    public const CRAFT = '/handwerk|schornstein|kaminkehrer|reparatur|renovier/i';

    /** Jahr, dessen Werte gelten: das nächstliegende bekannte. */
    public static function year(int $year): int
    {
        return max(min($year, max(array_keys(self::YEARS))), min(array_keys(self::YEARS)));
    }

    public static function incomeTax(int $year, float $taxable): float
    {
        [$free, $z2, $z3, $z4, $a, $b] = self::YEARS[self::year($year)]['tarif'];
        $x = max(0, floor($taxable));
        $zone2 = function (float $v) use ($free, $a): float {
            $y = ($v - $free) / 10000;
            return ($a * $y + 1400) * $y;
        };
        $zone3 = function (float $v) use ($z2, $b, $zone2): float {
            $z = ($v - $z2) / 10000;
            return ($b * $z + 2397) * $z + $zone2($z2);
        };
        return match (true) {
            $x <= $free => 0.0,
            $x <= $z2 => floor($zone2($x)),
            $x <= $z3 => floor($zone3($x)),
            default => floor($zone3($z3) + 0.42 * (min($x, $z4) - $z3) + 0.45 * max(0, $x - $z4)),
        };
    }

    private static function insurance(int $year, float $gross): float
    {
        $v = self::YEARS[self::year($year)];
        return 0.093 * min($gross, $v['rv']) + 0.1 * min($gross, $v['kv']);
    }

    public static function wageTax(int $year, float $gross, int $cls, int $kids = 0): float
    {
        $single = $cls === 2 ? 4260 + 240 * max(0, $kids - 1) : 0;
        $x = max(0, $gross - self::insurance($year, $gross) - ($cls === 6 ? 0 : self::ALLOWANCE + self::SPECIAL) - $single);
        if ($cls === 3) {
            return 2 * self::incomeTax($year, $x / 2);
        }
        if ($cls < 5) {
            return self::incomeTax($year, $x);
        }
        [$w1, $w2, $w3] = self::YEARS[self::year($year)]['klasse5'];
        $base = fn (float $v): float => max(2 * (self::incomeTax($year, 1.25 * $v) - self::incomeTax($year, 0.75 * $v)), 0.14 * $v);
        if ($x <= $w1) {
            return floor($base($x));
        }
        $upTo = fn (float $v): float => min($base($v), $base($w1) + 0.42 * ($v - $w1));
        return $x <= $w2 ? floor($upTo($x)) : floor($upTo($w2) + 0.42 * (min($x, $w3) - $w2) + 0.45 * max(0, $x - $w3));
    }

    /**
     * Bruttoarbeitslohn und Lohnsteuer eines Jahres aus Gehältern und Verdienstnachweisen (projectYear in steuer.js).
     * @param array{year:int,current:bool,months:list<array{gross:float|int,source:string}>,slips:list<array<string,mixed>>,recent:list<float|int>,cls:int,kids:int} $in
     * @return array{gross:float,withheld:float,taxMonths:int,planned:int,months:int}
     */
    public static function projectYear(array $in): array
    {
        ['year' => $year, 'current' => $current, 'months' => $months, 'cls' => $cls] = $in;
        $slips = $in['slips'] ?? [];
        $kids = $in['kids'] ?? 0;
        $slip = array_column($slips, null, 'month');
        $grossOf = fn (array $list): array => array_values(array_map(fn ($m) => $m['gross'], $list));
        $known = array_filter($months, fn ($m) => $m['source'] === 'erfasst' && $m['gross'] > 0);
        $last = $known ? max(array_keys($known)) + 1 : 0;
        $usual = self::median($grossOf($known)) ?: self::median($in['recent'] ?? []);
        $pairs = array_filter($slips, fn ($s) => $s['taxGross'] && $months[$s['month'] - 1]['gross']);
        $ratio = $pairs ? min(1.1, max(0.5, array_sum(array_column($pairs, 'taxGross')) / array_sum(array_map(fn ($s) => $months[$s['month'] - 1]['gross'], $pairs)))) : 1;
        $planned = 0;
        $gross = [];
        foreach ($months as $i => $m) {
            if (isset($slip[$i + 1]['taxGross'])) {
                $gross[$i] = $slip[$i + 1]['taxGross'];
            } elseif ($m['source'] === 'leer' && $current && $i + 1 > $last && $usual) {
                $planned++;
                $gross[$i] = $usual * $ratio;
            } else {
                $planned += $m['source'] === 'simuliert' && $m['gross'] ? 1 : 0;
                $gross[$i] = $m['gross'] * $ratio;
            }
        }
        $cap = 1.3 * ($usual ?: self::median(array_values(array_filter($gross)))) * $ratio;
        $estimate = array_map(function ($g) use ($year, $cap, $cls, $kids): float {
            $base = min($g, $cap) * 12;
            $extra = max(0, $g - $cap);
            $tax = self::wageTax($year, $base, $cls, $kids);
            return $tax / 12 + ($extra ? self::wageTax($year, $base + $extra, $cls, $kids) - $tax : 0);
        }, $gross);
        $sum = fn (array $list, int $to = 12, int $from = 1): float => (float) array_sum(array_slice($list, $from - 1, max(0, $to - $from + 1)));
        $anchors = array_filter($slips, fn ($s) => $s['taxYtd'] !== null && $s['taxGrossYtd'] !== null && $s['taxGrossYtd'] >= 0.8 * $sum($gross, $s['month']));
        usort($anchors, fn ($a, $b) => $b['month'] <=> $a['month']);
        $anchor = $anchors[0] ?? null;
        $start = $anchor['month'] ?? 0;
        $actual = array_map(fn (int $i) => $i + 1 > $start ? $slip[$i + 1]['tax'] ?? null : null, array_keys($gross));
        $paid = fn (int $i): bool => $i + 1 <= $start || $actual[$i] !== null;
        $seen = ($anchor['taxYtd'] ?? 0) + array_sum($actual);
        $seenEstimate = $open = 0.0;
        $taxMonths = 0;
        foreach ($estimate as $i => $e) {
            if ($paid($i)) {
                $seenEstimate += $e;
                $taxMonths++;
            } else {
                $open += $e;
            }
        }
        $total = ($anchor['taxGrossYtd'] ?? 0) + $sum($gross, 12, $start + 1);
        $factor = $seenEstimate > 0 ? min(1.5, max(0.5, $seen / $seenEstimate)) : 1;
        $withGross = count(array_filter($gross));
        $withheld = match (true) {
            $taxMonths > 0 => $seen + $factor * $open,
            $withGross === 12 => self::wageTax($year, $total, $cls, $kids),
            default => $sum($estimate),
        };
        return ['gross' => self::round($total), 'withheld' => self::round($withheld), 'taxMonths' => $taxMonths, 'planned' => $planned, 'months' => $withGross];
    }

    public static function ownShare(float $income, int $kids, bool $joint): float
    {
        $rates = $kids > 2 ? [0.01, 0.01, 0.02] : ($kids ? [0.02, 0.03, 0.04] : ($joint ? [0.04, 0.05, 0.06] : [0.05, 0.06, 0.07]));
        return $rates[0] * min($income, 15340) + $rates[1] * max(0, min($income, 51130) - 15340) + $rates[2] * max(0, $income - 51130);
    }

    /** Wie ein Eintrag „Sonderausgaben“ zählt: voll, betreuung (80 %) oder nein. */
    public static function specialRule(string $source, string $name, string $category): string
    {
        return match (true) {
            $source === 'manual', preg_match('/rürup|basisrente|spende|kirchensteuer/iu', $name) === 1 => 'voll',
            preg_match('/kinderbetreuung|krippe|kindergarten|kita|tagesmutter|\bhort\b/iu', "$name $category") === 1 => 'betreuung',
            preg_match('/versicherung|haftpflicht|vorsorge|riester|rente/iu', "$name $category") === 1 => 'nein',
            default => 'voll',
        };
    }

    /**
     * @param list<array<string,mixed>> $people id, gross, cls, withheld, werbung, sonder, betreuung, belastung, haushalt, handwerk
     * @return array{parts:list<array<string,mixed>>,withheld:float,taxable:float,tax:float,refund:float} refund < 0 = Nachzahlung
     */
    public static function simulate(int $year, array $people, int $kids, bool $joint): array
    {
        $people = array_map(function (array $p) use ($year, $kids): array {
            $p += ['werbung' => 0, 'sonder' => 0, 'betreuung' => 0, 'belastung' => 0, 'haushalt' => 0, 'handwerk' => 0];
            $p['withheld'] ??= self::wageTax($year, $p['gross'], $p['cls'], $kids);
            return $p;
        }, $people);
        $together = $joint && count($people) === 2;
        $parts = array_map(function (array $group) use ($year, $kids, $together): array {
            $withheld = array_sum(array_column($group, 'withheld'));
            $r = self::assess($year, $group, $kids, $together);
            return ['ids' => array_column($group, 'id'), 'withheld' => $withheld] + $r + ['refund' => $withheld - $r['tax']];
        }, $together ? [$people] : array_map(fn ($p) => [$p], $people));
        $total = fn (string $k): float => (float) array_sum(array_column($parts, $k));
        return ['parts' => $parts, 'withheld' => $total('withheld'), 'taxable' => $total('taxable'), 'tax' => $total('tax'), 'refund' => $total('refund')];
    }

    /** @return array{taxable:float,tax:float,kidsBetter:bool} */
    private static function assess(int $year, array $people, int $kids, bool $joint): array
    {
        $v = self::YEARS[self::year($year)];
        $sum = fn (string $k): float => (float) array_sum(array_column($people, $k));
        $half = $joint ? 1 : 0.5;
        $income = array_sum(array_map(fn ($p) => max(0, $p['gross'] - max(self::ALLOWANCE, $p['werbung'])), $people));
        $special = $sum('sonder') + min($sum('betreuung') * 0.8, 4800 * $kids * $half);
        $burden = max(0, $sum('belastung') - self::ownShare($income, $kids, $joint));
        $insurance = array_sum(array_map(fn ($p) => self::insurance($year, $p['gross']), $people));
        $taxable = max(0, $income - $insurance - max(self::SPECIAL * count($people), $special) - $burden);
        $tariff = fn (float $x): float => $joint ? 2 * self::incomeTax($year, $x / 2) : self::incomeTax($year, $x);
        $benefit = $v['kindergeld'] * $kids * $half;
        $plain = $tariff($taxable);
        $withKids = $tariff($taxable - $v['kind'] * $kids * $half) + $benefit;
        $credit = min(0.2 * $sum('haushalt'), 4000 * $half) + min(0.2 * $sum('handwerk'), 1200 * $half);
        $kidsBetter = $withKids < $plain;
        $tax = $kidsBetter ? max(0, $withKids - $benefit - $credit) + $benefit : max(0, $plain - $credit);
        return ['taxable' => self::round($taxable), 'tax' => self::round($tax), 'kidsBetter' => $kidsBetter];
    }

    /** @param list<float|int> $list */
    private static function median(array $list): float
    {
        sort($list);
        return $list ? (float) $list[intdiv(count($list) - 1, 2)] : 0.0;
    }

    /** Wie Math.round in JavaScript. */
    private static function round(float $v): float
    {
        return floor($v + 0.5);
    }
}
