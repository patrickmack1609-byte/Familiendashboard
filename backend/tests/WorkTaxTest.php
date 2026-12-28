<?php
declare(strict_types=1);

// Bürotage, Homeoffice, Dienstreisen und Steuerschätzung (WorkTax.php).

use Familie\WorkTax;

function work_of(Client $c, int $pid, int $year = 2026): array
{
    return $c->get("/api/planning?year=$year")->data()['work']['persons'][(string) $pid];
}

function test_bavarian_holidays(): void
{
    $days = array_keys(WorkTax::holidays(2026));
    sort($days);
    same(['2026-01-01', '2026-01-06', '2026-04-03', '2026-04-06', '2026-05-01', '2026-05-14', '2026-05-25', '2026-06-04',
        '2026-08-15', '2026-10-03', '2026-11-01', '2026-12-25', '2026-12-26'], $days);
    check(isset(WorkTax::holidays(2027)['2027-03-26']) && !isset(WorkTax::holidays(2027, false)['2027-08-15']));
}

function test_tax_tariff_and_commute_rates(): void
{
    same([0, 1034, 30864, 115529], [WorkTax::tax(2026, 12348), WorkTax::tax(2026, 17799), WorkTax::tax(2026, 100000), WorkTax::tax(2026, 300000)]);
    same(2508, WorkTax::perOfficeDay(2026, 66), '66 × 0,38');
    same(20 * 30 + 46 * 38, WorkTax::perOfficeDay(2025, 66), 'bis 2025 erste 20 km 0,30');
    same(114, WorkTax::perOfficeDay(2026, 3.2), 'nur volle Kilometer');
}

function test_office_days_without_double_counting(): void
{
    [$c, $ids] = planning_setup();
    [$a, $b] = $ids['parents'];
    // 2026: 261 Tage Mo–Fr, 9 Feiertage davon an Mo–Fr
    $w = work_of($c, $a);
    same([252, 9, 252], [$w['work_days'], $w['holidays'], $w['office_days']]);
    $put = fn (int $p, array $x, int $y = 2026) => $c->put("/api/planning/work/$p/$y", $x);
    same(200, $put($a, ['km' => 66, 'vacation_days' => 30, 'sick_days' => 5, 'extra_home_days' => 10])->status);
    $put($b, ['weekdays' => [1, 2, 3, 4], 'km' => 3.2]);
    // Homeoffice: Di 1.12., Mi 2.12. (Dienstreise), Fr 25.12. (Feiertag), Sa 5.12. (sonst frei)
    foreach (['2026-12-01', '2026-12-02', '2026-12-25', '2026-12-05'] as $day) {
        $c->put('/api/homeoffice', ['day' => $day, 'profile_id' => $a, 'on' => true]);
    }
    // Mi 2.12. bis So 6.12.: 3 Arbeitstage, 1 × 14 + 3 × 28 + 1 × 14, 2 × 400 km × 0,30, davon 50 € erstattet
    $trip = $c->post('/api/planning/trips', ['profile_id' => $a, 'place' => 'Hamburg', 'from' => '2026-12-02', 'to' => '2026-12-06', 'km' => 400, 'refund_cents' => 5000]);
    same(201, $trip->status, $trip->body);
    $w = work_of($c, $a);
    same([1, 11, 0, 3, 3], [$w['home_calendar_days'], $w['home_days'], $w['home_off_days'], $w['home_ignored_days'], $w['trip_days']]);
    same(252 - 1 - 10 - 3 - 30 - 5, $w['office_days']);
    same([203 * 2508, 11 * 600], [$w['commute_cents'], $w['home_cents']]);
    same([24000, 11200, 30200], [$w['trips'][0]['drive_cents'], $w['trips'][0]['meal_cents'], $w['trips'][0]['cents']]);
    $put($a, ['own_car' => false]);
    same(450000, work_of($c, $a)['commute_cents'], 'Höchstbetrag ohne eigenes Auto');
    $w = work_of($c, $b);
    same([203, 203 * 114], [$w['work_days'], $w['commute_cents']], 'Mo–Do ohne Feiertage');

    // Folgejahr: Wochentage und Entfernung gelten weiter, Urlaub beginnt bei 0
    $w = work_of($c, $a, 2027);
    same([66.0, 0], [(float) $w['settings']['km'], $w['settings']['vacation_days']]);

    // Ändern, Löschen, Prüfungen
    $id = $trip->data()['id'];
    $c->patch("/api/planning/trips/$id", ['profile_id' => $a, 'place' => 'Köln', 'from' => '2026-12-03', 'own_car' => false]);
    same(1400, work_of($c, $a)['trips'][0]['cents'], 'eintägig, Bahn');
    same(200, $c->delete("/api/planning/trips/$id")->status);
    same(404, $c->delete("/api/planning/trips/$id")->status);
    same(400, $c->post('/api/planning/trips', ['profile_id' => $a, 'place' => 'X', 'from' => '2026-12-03', 'to' => '2026-12-01'])->status);
    same(400, $put($ids['children'][0], ['km' => 1])->status);
    same(400, $put($a, ['vacation_days' => -1])->status);
    same(403, client($c->app)->asChild()->put("/api/planning/work/$a/2026", ['km' => 1])->status);
}

function test_trip_over_new_year_and_tax_rate(): void
{
    [$c, $ids] = planning_setup();
    $a = $ids['parents'][0];
    $c->post('/api/planning/trips', ['profile_id' => $a, 'place' => 'Wien', 'from' => '2026-12-30', 'to' => '2027-01-02', 'km' => 100]);
    same([6000, 1400 + 2800], [work_of($c, $a)['trips'][0]['drive_cents'], work_of($c, $a)['trips'][0]['meal_cents']]);
    same([0, 2800 + 1400], [work_of($c, $a, 2027)['trips'][0]['drive_cents'], work_of($c, $a, 2027)['trips'][0]['meal_cents']]);

    $rate = fn () => $c->get('/api/planning?year=2026')->data()['work'];
    same([0.0, true], [(float) $rate()['rate_percent'], $rate()['rate_auto']], 'ohne Gehalt keine Steuer');
    for ($m = 1; $m <= 12; $m++) {
        $c->put(sprintf('/api/planning/salaries/%d/2026-%02d', $a, $m), ['gross_cents' => 800000, 'net_cents' => 500000]);
    }
    check($rate()['rate_percent'] >= 28 && $rate()['rate_percent'] <= 33, (string) $rate()['rate_percent']);
    $c->put('/api/planning/tax-rate', ['percent' => 35.5]);
    same([35.5, false], [$rate()['rate_percent'], $rate()['rate_auto']]);
    $c->put('/api/planning/tax-rate', ['percent' => null]);
    same(true, $rate()['rate_auto']);
}
