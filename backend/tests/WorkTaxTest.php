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

function test_commute_rates(): void
{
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
    // Ganz erstattet: keine Kosten, die Tage gehen weiter von den Bürotagen ab
    $office = work_of($c, $a)['office_days'];
    $body = ['profile_id' => $a, 'place' => 'Hamburg', 'from' => '2026-12-02', 'to' => '2026-12-06', 'km' => 400];
    $c->patch("/api/planning/trips/$id", [...$body, 'reimbursed' => true]);
    $w = work_of($c, $a);
    same([true, 0, 0, 3, $office], [$w['trips'][0]['reimbursed'], $w['trips'][0]['cents'], $w['trips'][0]['meal_cents'], $w['trip_days'], $w['office_days']]);
    $c->patch("/api/planning/trips/$id", ['profile_id' => $a, 'place' => 'Köln', 'from' => '2026-12-03', 'own_car' => false]);
    same(1400, work_of($c, $a)['trips'][0]['cents'], 'eintägig, Bahn');
    same(200, $c->delete("/api/planning/trips/$id")->status);
    same(404, $c->delete("/api/planning/trips/$id")->status);
    same(400, $c->post('/api/planning/trips', ['profile_id' => $a, 'place' => 'X', 'from' => '2026-12-03', 'to' => '2026-12-01'])->status);
    same(400, $put($ids['children'][0], ['km' => 1])->status);
    same(400, $put($a, ['vacation_days' => -1])->status);
    same(403, client($c->app)->asChild()->put("/api/planning/work/$a/2026", ['km' => 1])->status);
}

function test_trip_over_new_year(): void
{
    [$c, $ids] = planning_setup();
    $a = $ids['parents'][0];
    $c->post('/api/planning/trips', ['profile_id' => $a, 'place' => 'Wien', 'from' => '2026-12-30', 'to' => '2027-01-02', 'km' => 100]);
    same([6000, 1400 + 2800], [work_of($c, $a)['trips'][0]['drive_cents'], work_of($c, $a)['trips'][0]['meal_cents']]);
    same([0, 2800 + 1400], [work_of($c, $a, 2027)['trips'][0]['drive_cents'], work_of($c, $a, 2027)['trips'][0]['meal_cents']]);
}

function test_tax_class_assessment_and_single_entries(): void
{
    [$c, $ids] = planning_setup();
    [$a, $b] = $ids['parents'];
    $work = fn (int $year = 2026) => $c->get("/api/planning?year=$year")->data()['work'];
    same([true, 4, null], [$work()['joint'], $work()['persons'][$a]['settings']['tax_class'], $work()['persons'][$a]['settings']['withheld_cents']]);
    $c->put("/api/planning/work/$a/2026", ['tax_class' => 3, 'withheld_cents' => 987600, 'km' => 12]);
    $c->put("/api/planning/work/$a/2026", ['sick_days' => 2]);
    $s = $work()['persons'][$a]['settings'];
    same([3, 987600, 2, 12.0], [$s['tax_class'], $s['withheld_cents'], $s['sick_days'], (float) $s['km']], 'nicht mitgeschickte Angaben bleiben');
    $s = $work(2027)['persons'][$a]['settings'];
    same([3, null], [$s['tax_class'], $s['withheld_cents']], 'Folgejahr: Klasse ja, einbehaltene Steuer nein');
    $c->put("/api/planning/work/$a/2026", ['withheld_cents' => null]);
    same(null, $work()['persons'][$a]['settings']['withheld_cents']);
    same(400, $c->put("/api/planning/work/$a/2026", ['tax_class' => 7])->status);
    same(200, $c->put('/api/planning/tax-year/2026', ['joint' => false])->status);
    same([true, false, false], [$work(2025)['joint'], $work()['joint'], $work(2027)['joint']]);
    same(400, $c->put('/api/planning/tax-year/2026', [])->status);

    $x = ['profile_id' => $b, 'year' => 2026, 'name' => 'Zinsen Studienkredit', 'kind' => 'werbung', 'amount_cents' => 45678];
    $r = $c->post('/api/planning/tax-extras', $x);
    same(201, $r->status, $r->body);
    $t = tax_entries($c)['Zinsen Studienkredit'];
    same(['manual', 'werbung', 45678, [(string) $b => 45678]], [$t['source'], $t['kind'], $t['cents'], $t['persons']]);
    check(!isset(tax_entries($c, 2027)['Zinsen Studienkredit']), 'nur in diesem Jahr');
    $id = $r->data()['id'];
    same('sonder', $c->patch("/api/planning/tax-extras/$id", ['kind' => 'sonder'] + $x)->data()['kind']);
    same(400, $c->post('/api/planning/tax-extras', ['kind' => 'x'] + $x)->status);
    same(400, $c->post('/api/planning/tax-extras', ['amount_cents' => 0] + $x)->status);
    same(400, $c->post('/api/planning/tax-extras', ['profile_id' => $ids['children'][0]] + $x)->status);
    same(200, $c->delete("/api/planning/tax-extras/$id")->status);
    same(404, $c->delete("/api/planning/tax-extras/$id")->status);
}
