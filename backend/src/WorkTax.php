<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Arbeitstage der Eltern für die Steuererklärung: Bürotage = Arbeitstage laut Wochentagen ohne Feiertage (Bayern)
 * minus Homeoffice, Dienstreisen, Urlaub und Krankheit. Daraus Entfernungspauschale, Homeoffice-Pauschale und
 * Reisekosten sowie ein geschätzter Grenzsteuersatz (Splittingtarif). Alles Schätzwerte, keine Steuerberatung.
 */
final class WorkTax
{
    /** Homeoffice-Pauschale je Tag, höchstens so viele Tage (§ 4 Abs. 5 Nr. 6c EStG, seit 2023) */
    private const HOME_CENTS = 600;
    private const HOME_MAX_DAYS = 210;
    /** Höchstbetrag der Entfernungspauschale ohne eigenes Auto */
    private const COMMUTE_MAX_CENTS = 450000;
    /** Dienstreise: je gefahrenem Kilometer; Verpflegung an An-/Abreise- bzw. eintägigen und an vollen Tagen (Inland, § 9 EStG) */
    private const TRIP_KM_CENTS = 30;
    private const MEAL_PART_CENTS = 1400;
    private const MEAL_FULL_CENTS = 2800;
    private const ALLOWANCE_CENTS = 123000;   // Arbeitnehmer-Pauschbetrag

    /**
     * Einkommensteuertarif § 32a EStG: [Grundfreibetrag, Ende Zone 2, Ende Zone 3, Ende Zone 4, a (Zone 2), a (Zone 3)].
     * Für neue Jahre hier ergänzen; ohne Eintrag gilt das letzte bekannte Jahr.
     */
    private const TARIFF = [
        2025 => [12096, 17443, 68480, 277825, 932.30, 176.64],
        2026 => [12348, 17799, 69878, 277825, 914.51, 173.10],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<int> $parents
     * @param array<int,int> $gross Brutto je Elternteil im Jahr (Cent)
     */
    public function overview(int $year, array $parents, array $gross): array
    {
        $manual = $this->pdo->query("SELECT value FROM settings WHERE key = 'tax_rate_percent'")->fetchColumn();
        $estimate = $this->marginalRate($year, array_sum(array_map(fn ($c) => self::taxable(intdiv($c, 100)), $gross)));
        $persons = [];
        foreach ($parents as $pid) {
            $persons[(string) $pid] = $this->person($year, $pid);
        }
        return ['year' => $year, 'allowance_cents' => self::ALLOWANCE_CENTS, 'rates_year' => max(min($year, max(array_keys(self::TARIFF))), min(array_keys(self::TARIFF))),
            'rate_percent' => $manual !== false ? (float) $manual : $estimate, 'rate_auto' => $manual === false, 'persons' => $persons];
    }

    private function person(int $year, int $pid): array
    {
        $s = $this->settings($year, $pid);
        $holidays = self::holidays($year, $s['assumption_day']);
        $trips = $this->trips($year, $pid);
        $tripDays = [];
        foreach ($trips as $t) {
            $tripDays += $t['days'];
        }
        $stmt = $this->pdo->prepare('SELECT day FROM homeoffice WHERE profile_id = ? AND substr(day, 1, 4) = ?');
        $stmt->execute([$pid, (string) $year]);
        $home = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
        $work = $homeWork = $tripWork = 0;
        for ($d = new DateTimeImmutable("$year-01-01"); (int) $d->format('Y') === $year; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            if (!in_array((int) $d->format('N'), $s['weekdays'], true) || isset($holidays[$day])) {
                continue;
            }
            $work++;
            if (isset($tripDays[$day])) {
                $tripWork++;
            } elseif (isset($home[$day])) {
                $homeWork++;
            }
        }
        // Homeoffice an einem sonst freien Wochentag zählt für die Pauschale, macht aber keinen Bürotag weniger.
        // An Feiertagen und auf Dienstreise zählt der Schalter nicht (kein Tag doppelt).
        $homeCalendar = count(array_diff_key($home, $tripDays, $holidays));
        $homeDays = $homeCalendar + $s['extra_home_days'];
        $office = max(0, $work - $homeWork - $s['extra_home_days'] - $tripWork - $s['vacation_days'] - $s['sick_days']);
        $commute = $office * self::perOfficeDay($year, $s['km']);
        return ['settings' => $s, 'work_days' => $work, 'holidays' => count(array_filter(array_keys($holidays),
                fn ($d) => in_array((int) (new DateTimeImmutable($d))->format('N'), $s['weekdays'], true))),
            'home_calendar_days' => $homeCalendar, 'home_days' => $homeDays, 'home_off_days' => $homeCalendar - $homeWork, 'home_ignored_days' => count($home) - $homeCalendar, 'trip_days' => $tripWork, 'office_days' => $office,
            'commute_cents' => $s['own_car'] ? $commute : min(self::COMMUTE_MAX_CENTS, $commute),
            'home_cents' => min(self::HOME_MAX_DAYS, $homeDays) * self::HOME_CENTS,
            'trips' => array_map(fn ($t) => array_diff_key($t, ['days' => 1]), $trips)];
    }

    /** Entfernungspauschale für einen Bürotag; es zählen nur volle Kilometer der einfachen Strecke. */
    public static function perOfficeDay(int $year, float $km): int
    {
        $km = (int) floor($km);
        return $year >= 2026 ? $km * 38 : min(20, $km) * 30 + max(0, $km - 20) * 38;
    }

    /** Gesetzliche Feiertage in Bayern (Mariä Himmelfahrt nur in überwiegend katholischen Gemeinden). @return array<string,true> */
    public static function holidays(int $year, bool $assumptionDay = true): array
    {
        // Ostersonntag nach Gauß/Butcher (ohne PHP-Erweiterung „calendar“)
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;
        $easter = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, intdiv($n, 31), $n % 31 + 1));
        $days = array_map(fn ($md) => "$year-$md", ['01-01', '01-06', '05-01', '10-03', '11-01', '12-25', '12-26']);
        foreach ([-2, 1, 39, 50, 60] as $offset) {   // Karfreitag, Ostermontag, Christi Himmelfahrt, Pfingstmontag, Fronleichnam
            $days[] = $easter->modify(sprintf('%+d days', $offset))->format('Y-m-d');
        }
        if ($assumptionDay) {
            $days[] = "$year-08-15";
        }
        return array_fill_keys($days, true);
    }

    /** Einkommensteuer nach Grundtarif, volle Euro. */
    public static function tax(int $year, int $x): int
    {
        [$free, $z2, $z3, $z4, $a, $b] = self::TARIFF[max(min($year, max(array_keys(self::TARIFF))), min(array_keys(self::TARIFF)))];
        $y = ($x - $free) / 10000;
        $z = ($x - $z2) / 10000;
        $atZ2 = ($a * ($z2 - $free) / 10000 + 1400) * ($z2 - $free) / 10000;
        $atZ3 = ($b * ($z3 - $z2) / 10000 + 2397) * ($z3 - $z2) / 10000 + $atZ2;
        return (int) floor(match (true) {
            $x <= $free => 0,
            $x <= $z2 => ($a * $y + 1400) * $y,
            $x <= $z3 => ($b * $z + 2397) * $z + $atZ2,
            $x <= $z4 => 0.42 * ($x - $z3) + $atZ3,
            default => 0.45 * ($x - $z4) + 0.42 * ($z4 - $z3) + $atZ3,
        });
    }

    /** Grenzsteuersatz (Prozent, ganze Zahl) bei Zusammenveranlagung. */
    public function marginalRate(int $year, int $taxable): float
    {
        $per = fn (int $x): int => 2 * self::tax($year, intdiv(max(0, $x), 2));
        return round(($per($taxable) - $per($taxable - 2000)) / 2000 * 100);
    }

    /** Grobe Schätzung des zu versteuernden Einkommens: Brutto ohne Pauschbetrag, Renten- (9,3 %) und Kranken-/Pflegebeiträge (10 %). */
    private static function taxable(int $gross): int
    {
        return (int) max(0, $gross - 1230 - 0.093 * min($gross, 101400) - 0.10 * min($gross, 69750));
    }

    // --- Angaben je Person und Jahr ----------------------------------------------------

    /** Ohne Eintrag für das Jahr gelten Wochentage und Entfernung des letzten Jahres davor weiter, Urlaub und Krankheit sind 0. */
    private function settings(int $year, int $pid): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM work_years WHERE profile_id = ? AND year <= ? ORDER BY year DESC LIMIT 1');
        $stmt->execute([$pid, $year]);
        $r = $stmt->fetch() ?: ['year' => 0, 'weekdays' => '[1,2,3,4,5]', 'km' => 0, 'own_car' => 1, 'assumption_day' => 1];
        $same = (int) $r['year'] === $year;
        return ['weekdays' => array_map('intval', json_decode($r['weekdays'], true) ?: []), 'km' => (float) $r['km'], 'own_car' => (bool) $r['own_car'],
            'assumption_day' => (bool) $r['assumption_day'], 'vacation_days' => $same ? (int) $r['vacation_days'] : 0,
            'sick_days' => $same ? (int) $r['sick_days'] : 0, 'extra_home_days' => $same ? (int) $r['extra_home_days'] : 0];
    }

    public function saveSettings(int $pid, int $year, array $b): array
    {
        $this->requireParent($pid);
        $old = $this->settings($year, $pid);
        $days = $b['weekdays'] ?? $old['weekdays'];
        if (!is_array($days) || array_filter($days, fn ($d) => !in_array($d, [1, 2, 3, 4, 5, 6, 7], true))) {
            throw new HttpError(400, 'weekdays: Liste aus 1 (Montag) bis 7 (Sonntag)');
        }
        $days = array_values(array_unique($days));
        sort($days);
        $count = function (string $key) use ($b, $old): int {
            $v = filter_var($b[$key] ?? $old[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 366]]);
            return $v !== false ? $v : throw new HttpError(400, 'Tage bitte als ganze Zahl von 0 bis 366');
        };
        $this->pdo->prepare('INSERT INTO work_years (profile_id, year, weekdays, km, own_car, assumption_day, vacation_days, sick_days, extra_home_days)
            VALUES (:p, :y, :w, :k, :c, :a, :v, :s, :h) ON CONFLICT (profile_id, year) DO UPDATE SET weekdays = :w, km = :k, own_car = :c,
            assumption_day = :a, vacation_days = :v, sick_days = :s, extra_home_days = :h')
            ->execute(['p' => $pid, 'y' => $year, 'w' => json_encode($days), 'k' => self::km($b['km'] ?? $old['km']),
                'c' => (int) (bool) ($b['own_car'] ?? $old['own_car']), 'a' => (int) (bool) ($b['assumption_day'] ?? $old['assumption_day']),
                'v' => $count('vacation_days'), 's' => $count('sick_days'), 'h' => $count('extra_home_days')]);
        return $this->person($year, $pid);
    }

    /** Eigener Grenzsteuersatz in Prozent; leer = Schätzung der App. */
    public function saveRate(mixed $percent): array
    {
        if ($percent === null || $percent === '') {
            $this->pdo->exec("DELETE FROM settings WHERE key = 'tax_rate_percent'");
            return ['rate_percent' => null];
        }
        $v = filter_var($percent, FILTER_VALIDATE_FLOAT);
        if ($v === false || $v < 0 || $v > 60) {
            throw new HttpError(400, 'Steuersatz zwischen 0 und 60 Prozent');
        }
        $this->pdo->prepare("INSERT INTO settings (key, value) VALUES ('tax_rate_percent', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([(string) $v]);
        return ['rate_percent' => $v];
    }

    // --- Dienstreisen ------------------------------------------------------------------

    /** Dienstreisen, die in das Jahr reichen; Fahrtkosten und Erstattung zählen im Jahr des Beginns. */
    private function trips(int $year, int $pid): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM business_trips WHERE profile_id = ? AND from_day <= ? AND to_day >= ? ORDER BY from_day, id');
        $stmt->execute([$pid, "$year-12-31", "$year-01-01"]);
        $mealDone = [];   // zwei Reisen am selben Tag: Verpflegung nur einmal
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $days = [];
            $meals = 0;
            for ($d = new DateTimeImmutable($r['from_day']); ($day = $d->format('Y-m-d')) <= $r['to_day']; $d = $d->modify('+1 day')) {
                if ((int) $d->format('Y') !== $year) {
                    continue;
                }
                $days[$day] = true;
                if ($r['meals'] && !isset($mealDone[$day])) {
                    $mealDone[$day] = true;
                    $meals += $day === $r['from_day'] || $day === $r['to_day'] ? self::MEAL_PART_CENTS : self::MEAL_FULL_CENTS;
                }
            }
            $first = (int) substr($r['from_day'], 0, 4) === $year;
            $drive = $first && $r['own_car'] ? (int) round(2 * $r['km'] * self::TRIP_KM_CENTS) : 0;
            $refund = $first ? (int) $r['refund_cents'] : 0;
            $out[] = $this->tripOut($r) + ['days' => $days, 'drive_cents' => $drive, 'meal_cents' => $meals,
                'cents' => max(0, $drive + $meals - $refund)];
        }
        return $out;
    }

    private function tripOut(array $r): array
    {
        return ['id' => (int) $r['id'], 'profile_id' => (int) $r['profile_id'], 'place' => $r['place'], 'from' => $r['from_day'], 'to' => $r['to_day'],
            'km' => (float) $r['km'], 'own_car' => (bool) $r['own_car'], 'meals' => (bool) $r['meals'], 'refund_cents' => (int) $r['refund_cents']];
    }

    public function saveTrip(array $b, ?int $id = null): array
    {
        $pid = (int) ($b['profile_id'] ?? 0);
        $this->requireParent($pid);
        $place = mb_substr(trim((string) ($b['place'] ?? '')), 0, 120);
        $from = self::day($b['from'] ?? null);
        $to = self::day(($b['to'] ?? null) ?: $from);
        if ($place === '' || $from === null || $to === null) {
            throw new HttpError(400, 'Ort und Datum von/bis nötig');
        }
        if ($to < $from || Planning::days($from, $to) > 366) {
            throw new HttpError(400, '„bis“ muss nach „von“ liegen (höchstens ein Jahr)');
        }
        $refund = filter_var($b['refund_cents'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($refund === false) {
            throw new HttpError(400, 'Erstattung in Cent, nicht negativ');
        }
        $values = [$pid, $place, $from, $to, self::km($b['km'] ?? 0), (int) (bool) ($b['own_car'] ?? true), (int) (bool) ($b['meals'] ?? true), $refund];
        if ($id === null) {
            $this->pdo->prepare('INSERT INTO business_trips (profile_id, place, from_day, to_day, km, own_car, meals, refund_cents) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute($values);
            $id = (int) $this->pdo->lastInsertId();
        } else {
            $stmt = $this->pdo->prepare('UPDATE business_trips SET profile_id = ?, place = ?, from_day = ?, to_day = ?, km = ?, own_car = ?, meals = ?, refund_cents = ? WHERE id = ?');
            $stmt->execute([...$values, $id]);
            if (!$stmt->rowCount()) {
                throw new HttpError(404, 'Dienstreise nicht gefunden');
            }
        }
        $stmt = $this->pdo->prepare('SELECT * FROM business_trips WHERE id = ?');
        $stmt->execute([$id]);
        return $this->tripOut($stmt->fetch());
    }

    public function deleteTrip(int $id): array
    {
        $stmt = $this->pdo->prepare('DELETE FROM business_trips WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Dienstreise nicht gefunden');
        }
        return ['deleted' => $id];
    }

    // --- Prüfen ------------------------------------------------------------------------

    private static function km(mixed $v): float
    {
        $v = filter_var($v, FILTER_VALIDATE_FLOAT);
        return $v !== false && $v >= 0 && $v <= 20000 ? $v : throw new HttpError(400, 'Entfernung in Kilometern (0 bis 20.000)');
    }

    private static function day(mixed $v): ?string
    {
        $d = is_string($v) ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        return $d && $d->format('Y-m-d') === $v ? $v : null;
    }

    private function requireParent(int $pid): void
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM profiles WHERE id = ? AND role = 'parent'");
        $stmt->execute([$pid]);
        if (!$stmt->fetchColumn()) {
            throw new HttpError(400, 'Arbeitstage und Dienstreisen gibt es nur für Eltern');
        }
    }
}
