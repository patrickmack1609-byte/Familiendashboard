<?php
declare(strict_types=1);

// Reiter „Gesundheit“ der Budgetplanung: Erstattungen, Versicherung, Behandlungsjahr und Wirkung auf die Steuererklärung.

function health_expense(Client $c, array $more = []): array
{
    static $cats = [];
    $cat = $c->post('/api/budget/categories', ['name' => 'Medizinische Leistungen'])->data()['id']
        ?? array_column($c->get('/api/budget')->data()['categories'], 'id', 'name')['Medizinische Leistungen'];
    return $c->post('/api/budget/expenses', $more + ['category_id' => $cat, 'amount_cents' => 10000, 'description' => 'Zahnarzt', 'spent_on' => '2026-12-05'])->data();
}

function test_health_refund_reduces_tax_burden(): void
{
    [$c, $ids] = planning_setup();
    [$kid] = $ids['children'];
    $e = health_expense($c, ['profile_ids' => [$kid]]);
    $entry = fn () => array_column($c->get('/api/planning?year=2026')->data()['tax'], null, 'name')['Zahnarzt'];
    same([10000, ''], [$entry()['cents'], $entry()['note']]);
    // eingereicht, noch keine Antwort: zählt weiter voll
    same(true, $c->put("/api/planning/health/{$e['id']}", ['submitted' => true])->data()['submitted']);
    same(10000, $entry()['cents']);
    // teilweise erstattet: nur die Differenz ist Belastung
    $r = $c->put("/api/planning/health/{$e['id']}", ['refund_cents' => 7500])->data();
    same([true, 7500], [$r['submitted'], $r['refund_cents']]);
    same([2500, [(string) $kid => 2500], 'Rechnung 100,00 €, von der Versicherung erstattet 75,00 €'], [$entry()['cents'], $entry()['persons'], $entry()['note']]);
    $c->put("/api/planning/health/{$e['id']}", ['refund_cents' => 10000]);
    same([0, 'belastung'], [$entry()['cents'], $entry()['kind']], 'voll erstattet');
    $listed = $c->get('/api/budget/expenses?month=2026-12')->data()[0];
    same([10000, 1, 10000], [$listed['amount_cents'], $listed['health_submitted'], $listed['health_refund_cents']], 'die Ausgabe selbst bleibt');
    // Erstattung wieder weg
    $c->put("/api/planning/health/{$e['id']}", ['refund_cents' => null, 'submitted' => false]);
    same(10000, $entry()['cents']);
}

function test_health_overview_by_treatment_year(): void
{
    [$c, $ids] = planning_setup();
    $e = health_expense($c, ['spent_on' => '2026-01-10']);
    $c->put("/api/planning/health/{$e['id']}", ['treated_on' => '2025-12-20', 'art' => 'vorsorge',
        'positions' => [['date' => '2025-12-20', 'code' => '26', 'text' => 'U8', 'factor' => 2.3, 'cents' => 6033]]]);
    $list = fn (int $y) => $c->get("/api/planning?year=$y")->data()['health']['invoices'];
    same([[], 1], [$list(2026), count($list(2025))], 'Behandlung zählt, nicht die Zahlung');
    $x = $list(2025)[0];
    same(['vorsorge', '2025-12-20', '26', 6033, null], [$x['art'], $x['treated_on'], $x['positions'][0]['code'], $x['positions'][0]['cents'], $x['receipt']]);
    // andere Kategorien kommen nicht vor
    $food = array_column($c->get('/api/budget')->data()['categories'], 'id', 'name')['Lebensmittel'];
    $o = $c->post('/api/budget/expenses', ['category_id' => $food, 'amount_cents' => 500, 'spent_on' => '2025-12-21'])->data();
    same(1, count($list(2025)));
    same(400, $c->put("/api/planning/health/{$o['id']}", ['refund_cents' => 1])->status);
    // Ausgabe gelöscht: Angaben auch
    $c->call('DELETE', "/api/budget/expenses/{$e['id']}");
    same([], $list(2025));
}

function test_health_insurance_carries_over(): void
{
    [$c, $ids] = planning_setup();
    [$a] = $ids['parents'];
    $ins = fn (int $y) => $c->get("/api/planning?year=$y")->data()['health']['insurance'][(string) $a];
    same(null, $ins(2026));
    $body = ['tariff' => 'mb0', 'bonus_cents' => 80000, 'flat_cents' => 90000, 'letter_on' => '2026-02-18'];
    same(200, $c->put("/api/planning/health/insurance/$a/2026", $body)->status);
    $c->put("/api/planning/health/insurance/$a/2028", ['bonus_cents' => 90000, 'letter_on' => null] + $body);
    same([null, 80000, 80000, 90000], [$ins(2025), $ins(2026)['bonus_cents'], $ins(2027)['bonus_cents'], $ins(2028)['bonus_cents']]);
    same(['2026-02-18', 2026, null], [$ins(2027)['letter_on'], $ins(2027)['year'], $ins(2028)['letter_on']]);
    same(400, $c->put("/api/planning/health/insurance/$a/2026", ['letter_on' => '18.02.2026'] + $body)->status);
    same(400, $c->put("/api/planning/health/insurance/$a/2026", ['tariff' => 'x'])->status);
    same(404, $c->put('/api/planning/health/insurance/999/2026', $body)->status);
}

function test_health_input_is_checked(): void
{
    [$c] = planning_setup();
    $e = health_expense($c);
    $put = fn (array $b) => $c->put("/api/planning/health/{$e['id']}", $b)->status;
    same([400, 400, 400, 400, 400], [$put(['refund_cents' => 10001]), $put(['refund_cents' => -1]), $put(['art' => 'x']), $put(['treated_on' => '2026-13-01']), $put(['positions' => [['text' => 'ohne Betrag']]])]);
    same(404, $c->put('/api/planning/health/9999', ['submitted' => true])->status);
    check(in_array(client()->put("/api/planning/health/{$e['id']}", ['submitted' => true])->status, [401, 403], true), 'nur Eltern');
}

function test_health_other_insurance_marks_expenses(): void
{
    [$c, $ids] = planning_setup();
    [$a, $b] = $ids['parents'];
    $c->put("/api/planning/health/insurance/$a/2025", ['tariff' => 'andere', 'plans' => ['uni-gz', 'vip-komfort']]);
    same(['uni-gz', 'vip-komfort'], $c->get('/api/planning?year=2026')->data()['health']['insurance'][(string) $a]['plans']);
    same(400, $c->put("/api/planning/health/insurance/$a/2025", ['tariff' => 'andere', 'plans' => ['<b>']])->status);
    $c->put("/api/planning/health/insurance/$b/2025", ['tariff' => 'andere']);
    $c->put("/api/planning/health/insurance/$b/2026", ['tariff' => 'mb0', 'bonus_cents' => 1, 'flat_cents' => 1]);
    $e = health_expense($c);
    foreach ([[$a, true], [$b, false]] as [$pid, $want]) {
        $c->patch("/api/budget/expenses/{$e['id']}", ['category_id' => $e['category_id'], 'amount_cents' => 10000, 'description' => 'Brille', 'spent_on' => '2026-12-05', 'tax' => true, 'profile_ids' => [$pid]]);
        $list = array_column($c->get('/api/budget/expenses?month=' . substr($e['spent_on'], 0, 7))->data(), null, 'id');
        same($want, $list[$e['id']]['health_other']);
    }
}

function test_health_share_of_statutory_insurer(): void
{
    [$c] = planning_setup();
    $e = health_expense($c);
    $put = fn (array $b) => $c->put("/api/planning/health/{$e['id']}", $b);
    same([null, 50000, 50000, null], [$put(['submitted' => true])->data()['kasse_cents'], $put(['kasse_cents' => 50000])->data()['kasse_cents'],
        $put(['submitted' => false])->data()['kasse_cents'], $put(['kasse_cents' => null])->data()['kasse_cents']]);
    same(400, $put(['kasse_cents' => -1])->status);
    $put(['kasse_cents' => 700]);
    same([700], array_column($c->get('/api/planning?year=2026')->data()['health']['invoices'], 'kasse_cents'));
}
