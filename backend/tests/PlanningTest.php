<?php
declare(strict_types=1);

// Budgetplanung: Aufschlüsselung, Gehalt (erfasst/simuliert), Lebensmittel aus den Ausgaben, Kredite.

use Familie\Planning;

/** @return array{0:Client,1:array<string,int>} Elternteil-Client und Profil-IDs nach Rolle */
function planning_setup(): array
{
    $parent = client()->asParent();
    $ids = ['parents' => [], 'children' => []];
    foreach ($parent->get('/api/profiles')->data() as $p) {
        $ids[$p['role'] === 'parent' ? 'parents' : 'children'][] = (int) $p['id'];
    }
    return [$parent, $ids];
}

function plan_month(Client $c, string $ym): array
{
    $data = $c->get('/api/planning?year=' . substr($ym, 0, 4))->data();
    foreach ($data['months'] as $m) {
        if ($m['month'] === $ym) {
            return $m;
        }
    }
    throw new RuntimeException("Monat $ym fehlt");
}

function test_simulation_like_excel(): void
{
    // =6104*(1+(0,0028*65))*(40/35) = 8245,632
    same(824563, Planning::simulate(610400, 65, 0.28, 40, 35));
    same(866400, Planning::simulate(665000, 50, 0.28, 40, 35));
    same(Planning::equal(1001, [1, 2, 3]), ['1' => 334, '2' => 334, '3' => 333]);
}

function test_split_rules(): void
{
    [$c, $ids] = planning_setup();
    [$a, $b] = $ids['parents'];
    same(201, $c->post('/api/planning/items', ['name' => 'Miete', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 100000])->status);
    $c->post('/api/planning/items', ['name' => 'Leasing', 'category' => 'Auto', 'split' => 'erwachsene', 'amount_cents' => 80000]);
    $c->post('/api/planning/items', ['name' => 'Hausrat', 'category' => 'Versicherung', 'split' => 'erwachsene', 'interval' => 'jahr', 'amount_cents' => 12000]);
    $c->post('/api/planning/items', ['name' => 'Kita', 'category' => 'Kinder', 'split' => 'person', 'amounts' => [$ids['children'][0] => 14400]]);
    $c->post('/api/planning/items', ['name' => 'Kindergeld', 'kind' => 'income', 'category' => 'Einkommen', 'split' => 'person',
        'amounts' => [$ids['children'][0] => 25900, $ids['children'][1] => 25900]]);
    same(400, $c->post('/api/planning/items', ['name' => 'X', 'split' => 'auswahl', 'persons' => []])->status);
    $m = plan_month($c, '2027-01');
    same(25000 + 40000 + 500, $m['persons'][(string) $a]['expense_cents']);
    same(25000 + 14400, $m['persons'][(string) $ids['children'][0]]['expense_cents']);
    same(25900, $m['persons'][(string) $ids['children'][1]]['income_cents']);
    same(100000 + 80000 + 1000 + 14400, $m['expense_cents']);
    same(51800 - $m['expense_cents'], $m['saldo_cents'], 'ohne Gehalt');
    same(100000, $m['categories']['Wohnen']);
    same(403, client()->asChild()->get('/api/planning')->status, 'nur Eltern');
}

function test_salary_entered_or_simulated(): void
{
    [$c, $ids] = planning_setup();
    $p = $ids['parents'][0];
    same(200, $c->put("/api/planning/salaries/$p/2026-11", ['gross_cents' => 1000000, 'net_cents' => 650000])->status);
    same(400, $c->put("/api/planning/salaries/{$ids['children'][0]}/2026-11", ['gross_cents' => 1, 'net_cents' => 1])->status, 'nur Eltern');
    same(201, $c->post('/api/planning/scenarios', ['profile_id' => $p, 'name' => 'Tarifrunde', 'base_cents' => 610400, 'points' => 65,
        'hours' => 40, 'standard_hours' => 35, 'use_in_plan' => true, 'from_month' => '2026-04'])->status);
    $m = plan_month($c, '2026-11');
    same('erfasst', $m['salaries'][(string) $p]['source']);
    same(650000, $m['income_cents']);
    $m = plan_month($c, '2027-02');
    same('simuliert', $m['salaries'][(string) $p]['source']);
    same(824563, $m['salaries'][(string) $p]['gross_cents']);
    same((int) round(824563 * 0.65), $m['salaries'][(string) $p]['net_cents'], 'Netto-Quote aus erfasstem Monat');
    same('leer', plan_month($c, '2026-03')['salaries'][(string) $p]['source'], 'vor Beginn der Simulation');
}

function test_food_comes_from_expenses(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    $food = array_values(array_filter($c->get('/api/budget')->data()['categories'], fn ($x) => $x['name'] === 'Lebensmittel'))[0]['id'];
    $plan = array_fill_keys(array_map('strval', array_merge($ids['parents'], $ids['children'])), 15000);
    $c->post('/api/planning/items', ['name' => 'Lebensmittel', 'category' => 'Lebensmittel', 'split' => 'ausgaben', 'amounts' => $plan, 'expense_categories' => [$food]]);
    $c->post('/api/budget/expenses', ['category_id' => $food, 'amount_cents' => 48000, 'spent_on' => '2026-11-05']);
    $c->post('/api/budget/expenses', ['category_id' => $food, 'amount_cents' => 20000, 'spent_on' => '2026-12-02']);
    $nov = plan_month($c, '2026-11');
    $item = array_values($nov['items'])[0];
    same(48000, $item['total_cents'], 'Vormonat = Ist');
    same(12000, $item['persons'][(string) $ids['parents'][0]], 'nach Plan-Anteilen verteilt');
    same(60000, array_values(plan_month($c, '2026-12')['items'])[0]['total_cents'], 'laufender Monat: mindestens Plan');
    same(60000, array_values(plan_month($c, '2027-03')['items'])[0]['total_cents'], 'Zukunft = Plan');
    same(60000, array_values(plan_month($c, '2026-10')['items'])[0]['total_cents'], 'vor der ersten erfassten Ausgabe = Plan');
    same([(string) $food => 48000], $nov['expenses'], 'Ausgaben je Kategorie im Monat');
    // alle erfassten Ausgaben zählen, egal welche Kategorie; nur ein solcher Posten
    $other = array_values(array_filter($c->get('/api/budget')->data()['categories'], fn ($x) => $x['name'] !== 'Lebensmittel'))[0]['id'];
    $c->post('/api/budget/expenses', ['category_id' => $other, 'amount_cents' => 5000, 'spent_on' => '2026-11-20']);
    same(53000, array_values(plan_month($c, '2026-11')['items'])[0]['total_cents'], 'Lebensmittel + andere Kategorie');
    same(400, $c->post('/api/planning/items', ['name' => 'Konsum', 'category' => 'Konsum', 'split' => 'ausgaben', 'amounts' => $plan])->status);
}

function test_loan_balance_today_and_item_ends(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    $r = $c->post('/api/planning/loans', ['name' => 'Auto', 'principal_cents' => 1200000, 'rate_percent' => 0, 'start_date' => '2026-01-01',
        'first_payment' => '2026-02-01', 'payment_cents' => 100000]);
    same(201, $r->status, $r->body);
    $loan = $r->data();
    same(100000 * 1, $loan['today_balance_cents'], '11 Raten bezahlt (Feb–Dez)');
    same('2027-01-01', $loan['payoff_date']);
    same(0.9167, $loan['progress']);
    // die Rate steht automatisch in den Fixkosten (Schuldentilgung), ohne Person auf die Eltern
    same(100000, plan_month($c, '2027-01')['expense_cents']);
    $items = $c->get('/api/planning?year=2027')->data()['items'];
    same(1, count($items));
    same(['Rate Auto', 'Schuldentilgung', 'erwachsene', $loan['id']], [$items[0]['name'], $items[0]['category'], $items[0]['split'], $items[0]['loan_id']]);
    same(409, $c->patch('/api/planning/items/' . $items[0]['id'], ['name' => 'x', 'split' => 'alle'])->status, 'Rate nur über den Kredit');
    // Kredit ändern: Rate zieht mit, Person bestimmt die Aufteilung
    $c->patch('/api/planning/loans/' . $loan['id'], ['name' => 'Auto neu', 'principal_cents' => 1200000, 'rate_percent' => 0, 'start_date' => '2026-01-01',
        'first_payment' => '2026-02-01', 'payment_cents' => 100000, 'profile_id' => $ids['parents'][0]]);
    $item = $c->get('/api/planning?year=2027')->data()['items'][0];
    same(['Rate Auto neu', 'person', [(string) $ids['parents'][0] => 100000]], [$item['name'], $item['split'], $item['amounts']]);
    same(100000, plan_month($c, '2027-01')['expense_cents']);
    same(0, plan_month($c, '2027-02')['expense_cents'], 'nach der letzten Rate');

    // Annuität mit Zinsen: Rate aus der Laufzeit, aufgelaufene Zinsen seit der letzten Rate
    $r = $c->post('/api/planning/loans', ['name' => 'Bank', 'principal_cents' => 1000000, 'rate_percent' => 6, 'start_date' => '2026-11-15',
        'first_payment' => '2026-12-01', 'months' => 12]);
    $loan = $r->data();
    same(Planning::annuity(1000000, 6, 12), $loan['payment_cents']);
    same(12, $loan['installments']);
    same('2027-11-01', $loan['planned_end']);
    same(1, $loan['paid_installments']);
    same(1000000 - ($loan['payment_cents'] - 5000), $loan['today_balance_cents']);
    same((int) round($loan['today_balance_cents'] * 0.06 * 9 / 365), $loan['accrued_interest_cents']);
    check($loan['payoff_date'] === '2027-11-01', 'abbezahlt nach 12 Raten: ' . $loan['payoff_date']);
    $never = $c->post('/api/planning/loans', ['name' => 'Ewig', 'principal_cents' => 1000000, 'rate_percent' => 12, 'start_date' => '2026-01-01', 'payment_cents' => 5000])->data();
    same(true, $never['never_ends'], 'Rate deckt die Zinsen nicht');
    same(null, $never['payoff_date']);
    // Kredit löschen: seine Rate verschwindet mit
    same(200, $c->delete('/api/planning/loans/' . $never['id'])->status);
    check(!in_array('Rate Ewig', array_column($c->get('/api/planning?year=2027')->data()['items'], 'name'), true), 'Rate gelöscht');
}

function test_loan_known_balance_and_extra(): void
{
    [$c] = planning_setup();
    $loan = $c->post('/api/planning/loans', ['name' => 'Alt', 'principal_cents' => 3000000, 'rate_percent' => 0, 'start_date' => '2020-01-01',
        'first_payment' => '2020-02-01', 'payment_cents' => 10000, 'known_balance_cents' => 500000, 'known_date' => '2026-06-15',
        'extra' => [['date' => '2026-09-10', 'cents' => 100000]]])->data();
    // 15.06.: 5.000 €, Raten Juli–Dez (6 × 100 €) und 1.000 € Sondertilgung
    same(500000 - 60000 - 100000, $loan['today_balance_cents']);
}

function test_loan_interest_until_first_payment(): void
{
    [$c] = planning_setup();   // heute: 10.12.2026
    $base = ['principal_cents' => 1200000, 'rate_percent' => 5, 'start_date' => '2026-01-01', 'first_payment' => '2027-07-01', 'payment_cents' => 50000];
    // Bildungskredit: bis zur Rückzahlung keine Zinsen
    $free = $c->post('/api/planning/loans', $base + ['name' => 'Bildung'])->data();
    same(1200000, $free['today_with_interest_cents']);
    same(0, $free['grace_interest_cents']);
    // angehakt: Zinsen bis einen Monat vor der ersten Rate werden zugeschlagen
    $cap = $c->post('/api/planning/loans', $base + ['name' => 'Bank', 'capitalize' => true])->data();
    same(true, $cap['capitalize']);
    same((int) round(1200000 * 0.05 * 516 / 365), $cap['grace_interest_cents'], '01.01.2026 bis 01.06.2027');
    same((int) round(1200000 * 0.05 * 343 / 365), $cap['accrued_interest_cents'], 'bis heute aufgelaufen');
    same(1200000, $cap['today_balance_cents']);
    check($cap['interest_total_cents'] > $free['interest_total_cents'], 'mehr Zinsen');
}

function test_extra_income(): void
{
    [$c, $ids] = planning_setup();
    [$a, $b] = $ids['parents'];
    $r = $c->post('/api/planning/extra', ['received_on' => '2026-08-14', 'amount_cents' => 123400, 'description' => 'Steuerrückerstattung']);
    same(201, $r->status, $r->body);
    $c->post('/api/planning/extra', ['received_on' => '2026-08-20', 'amount_cents' => 5000, 'description' => 'Verkauf', 'profile_id' => $b]);
    same(400, $c->post('/api/planning/extra', ['received_on' => '2026-08-20', 'amount_cents' => 0, 'description' => 'X'])->status);
    $m = plan_month($c, '2026-08');
    same(128400, $m['income_cents']);
    same(61700, $m['persons'][(string) $a]['income_cents'], 'ohne Person: gleich auf die Eltern');
    same(61700 + 5000, $m['persons'][(string) $b]['income_cents']);
    same(2, count($m['extras']));
    same(2, count($c->get('/api/planning?year=2026')->data()['extra_income']));
    same(200, $c->patch("/api/planning/extra/{$r->data()['id']}", ['received_on' => '2026-09-01', 'amount_cents' => 100000, 'description' => 'Steuer'])->status);
    same(100000, plan_month($c, '2026-09')['income_cents']);
    same(200, $c->delete("/api/planning/extra/{$r->data()['id']}")->status);
    same(0, plan_month($c, '2026-09')['income_cents']);
}

function plan_item_category(Client $c, string $name): string
{
    return array_column($c->get('/api/planning?year=2026')->data()['items'], 'category', 'name')[$name];
}

function test_categories_rename_add_delete(): void
{
    [$c] = planning_setup();
    $c->post('/api/planning/items', ['name' => 'Haftpflicht', 'category' => 'Versicherung', 'split' => 'alle', 'amount_cents' => 1000]);
    $c->post('/api/planning/items', ['name' => 'Kindergeld', 'kind' => 'income', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 50000]);
    $list = $c->get('/api/planning/categories')->data()['categories'];
    $byName = array_column($list, null, 'name');
    same(1, $byName['Versicherung']['used']);
    check(!isset($byName['Einkommen']), 'Einkommen ist keine Kostenart der Fixkosten');
    same('Einkommen', plan_item_category($c, 'Kindergeld'), 'feste Einnahme');

    // umbenennen: Fixkosten ziehen mit
    same(200, $c->patch('/api/planning/categories/' . $byName['Versicherung']['id'], ['name' => 'Versicherungen'])->status);
    same('Versicherungen', plan_item_category($c, 'Haftpflicht'));
    same(409, $c->patch('/api/planning/categories/' . $byName['Auto']['id'], ['name' => 'wohnen'])->status, 'doppelt');
    same(400, $c->post('/api/planning/categories', ['name' => 'Einkommen'])->status, 'reserviert');

    // ergänzen
    $new = $c->post('/api/planning/categories', ['name' => 'Haustiere']);
    same(201, $new->status);
    check(in_array('Haustiere', $c->get('/api/planning?year=2026')->data()['categories'], true), 'neue Kostenart im Formular');

    // löschen: unbenutzt sofort, benutzt nur mit Ziel
    same(200, $c->delete('/api/planning/categories/' . $new->data()['id'])->status);
    same(400, $c->delete('/api/planning/categories/' . $byName['Versicherung']['id'])->status, 'ohne Ziel');
    $r = $c->delete('/api/planning/categories/' . $byName['Versicherung']['id'] . '?move_to=Divers');
    same(200, $r->status, $r->body);
    same('Divers', plan_item_category($c, 'Haftpflicht'));
    check(!in_array('Versicherungen', $c->get('/api/planning?year=2026')->data()['categories'], true), 'gelöscht');
}

function test_due_date_full_amount_in_debit_month(): void
{
    [$c] = planning_setup();
    // jährlich am 01.11.: voller Betrag im November, sonst nichts
    $r = $c->post('/api/planning/items', ['name' => 'Kfz-Steuer', 'category' => 'Auto', 'split' => 'erwachsene', 'interval' => 'jahr',
        'amount_cents' => 24000, 'due_date' => '01.11.']);
    same(201, $r->status, $r->body);
    same('11-01', $r->data()['due_date']);
    same(24000, plan_month($c, '2026-11')['expense_cents']);
    same(0, plan_month($c, '2026-10')['expense_cents']);
    // vierteljährlich ab 15.02.: Feb, Mai, Aug, Nov (auch über den Jahreswechsel)
    $q = $c->post('/api/planning/items', ['name' => 'Wasser', 'category' => 'Wohnen', 'split' => 'alle', 'interval' => 'quartal',
        'amount_cents' => 9000, 'due_date' => '15.02.'])->data();
    same(9000, plan_month($c, '2026-05')['expense_cents']);
    same(0, plan_month($c, '2026-06')['expense_cents']);
    same(9000 + 24000, plan_month($c, '2026-11')['expense_cents']);
    same(9000, plan_month($c, '2027-02')['expense_cents']);
    // Schalter „monatlich umgelegt“: Abbuchungsdaten übergehen
    $spread = $c->get('/api/planning?year=2026&spread=1')->data();
    same(true, $spread['spread']);
    same(2000 + 3000, $spread['months'][9]['expense_cents'], 'Oktober: 240/12 + 90/3');
    // ohne Datum wie bisher auf die Monate verteilt; monatlich ignoriert das Datum
    $c->patch('/api/planning/items/' . $q['id'], ['name' => 'Wasser', 'category' => 'Wohnen', 'split' => 'alle', 'interval' => 'quartal', 'amount_cents' => 9000]);
    same(3000, plan_month($c, '2026-06')['expense_cents']);
    same(null, $c->post('/api/planning/items', ['name' => 'Miete', 'category' => 'Wohnen', 'amount_cents' => 100, 'due_date' => '01.03.'])->data()['due_date']);
    same(400, $c->post('/api/planning/items', ['name' => 'x', 'category' => 'Wohnen', 'interval' => 'jahr', 'amount_cents' => 100, 'due_date' => '30.02.'])->status);
}

function test_fixed_cost_trend_with_projection(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    $c->post('/api/planning/items', ['name' => 'Miete', 'category' => 'Wohnen', 'split' => 'erwachsene', 'amount_cents' => 100000]);
    $c->post('/api/planning/items', ['name' => 'Handy alt', 'category' => 'Divers', 'split' => 'erwachsene', 'amount_cents' => 2000, 'to_month' => '2027-03']);
    $c->post('/api/planning/items', ['name' => 'Kfz', 'category' => 'Auto', 'split' => 'erwachsene', 'interval' => 'jahr', 'amount_cents' => 24000, 'due_date' => '01.11.']);
    $c->post('/api/planning/loans', ['name' => 'Auto', 'principal_cents' => 300000, 'rate_percent' => 0, 'start_date' => '2026-09-01',
        'first_payment' => '2026-10-01', 'payment_cents' => 50000]);   // letzte Rate 03/2027
    $food = $c->get('/api/budget')->data()['categories'][0]['id'];
    $plan = array_fill_keys(array_map('strval', $ids['parents']), 10000);
    $c->post('/api/planning/items', ['name' => 'Ausgaben', 'category' => 'Ausgaben', 'split' => 'ausgaben', 'amounts' => $plan]);
    $c->post('/api/budget/expenses', ['category_id' => $food, 'amount_cents' => 30000, 'spent_on' => '2026-10-05']);
    $c->post('/api/budget/expenses', ['category_id' => $food, 'amount_cents' => 50000, 'spent_on' => '2026-11-05']);
    $c->post('/api/budget/expenses', ['category_id' => $food, 'amount_cents' => 1000, 'spent_on' => '2026-12-02']);
    $t = $c->get('/api/planning?year=2026')->data()['trend'];
    same('2026-10', $t['start'], 'ab der ersten erfassten Ausgabe bzw. dem App-Start');
    same(40000, $t['average_variable_cents'], 'Ø Oktober + November');
    $by = array_column($t['months'], null, 'month');
    same('2027-12', array_key_last($by), 'bis Ende nächsten Jahres');
    same([100000 + 2000 + 2000 + 50000, 30000, false], [$by['2026-10']['fixed_cents'], $by['2026-10']['variable_cents'], $by['2026-10']['projected']]);
    same(1000, $by['2026-12']['variable_cents'], 'laufender Monat: erfasst');
    same([100000 + 2000 + 2000 + 50000, 40000, true], [$by['2027-03']['fixed_cents'], $by['2027-03']['variable_cents'], $by['2027-03']['projected']]);
    same(100000 + 2000, $by['2027-04']['fixed_cents'], 'Kredit abbezahlt, Handy ausgelaufen; Kfz monatlich umgelegt');
}

function test_expense_limit_in_settings(): void
{
    [$c] = planning_setup();
    $cat = $c->get('/api/budget')->data()['categories'][0];
    $r = $c->patch('/api/budget/categories/' . $cat['id'], ['monthly_limit_cents' => 12345]);
    same(200, $r->status, $r->body);
    same(12345, (int) $r->data()['monthly_limit_cents']);
    $c->post('/api/budget/expenses', ['category_id' => $cat['id'], 'amount_cents' => 50000, 'spent_on' => date('Y-m-d')]);
    $c->patch('/api/budget/categories/' . $cat['id'], ['monthly_limit_cents' => null]);   // leer = kein Limit
    $row = array_values(array_filter($c->get('/api/budget')->data()['categories'], fn ($x) => $x['id'] === $cat['id']))[0];
    same(0, (int) $row['monthly_limit_cents']);
    same(false, $row['warning'], 'ohne Limit keine Warnung');
    same(400, $c->patch('/api/budget/categories/' . $cat['id'], ['monthly_limit_cents' => -5])->status);
    same(404, $c->patch('/api/budget/categories/99999', ['monthly_limit_cents' => 5])->status);
}

function test_loan_repaid_this_year(): void
{
    [$c] = planning_setup();   // heute: 10.12.2026
    // seit Juli 2025 je 1.000 € Tilgung (0 %): 2026 bisher 12 Raten (Jan–Dez) + 500 € Sondertilgung im März
    $loan = $c->post('/api/planning/loans', ['name' => 'Auto', 'principal_cents' => 5000000, 'rate_percent' => 0, 'start_date' => '2025-06-01',
        'first_payment' => '2025-07-01', 'payment_cents' => 100000, 'extra' => [['date' => '2026-03-15', 'cents' => 50000], ['date' => '2025-09-01', 'cents' => 70000]]])->data();
    same(12 * 100000 + 50000, $loan['repaid_this_year_cents']);
    same(18 * 100000 + 50000 + 70000, $loan['repaid_cents']);
}

function test_amount_change_valid_from_date(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    // Zahnzusatzversicherung: bis Ende Februar 20 €, ab 01.03.2027 25 €
    $it = $c->post('/api/planning/items', ['name' => 'Zahnzusatz', 'category' => 'Versicherungen', 'split' => 'erwachsene', 'amount_cents' => 2000])->data();
    $r = $c->post('/api/planning/items/' . $it['id'] . '/changes', ['valid_from' => '2027-03-01', 'amount_cents' => 2500]);
    same(201, $r->status, $r->body);
    same('2027-03-01', $r->data()['valid_from']);
    same(2000, plan_month($c, '2027-02')['expense_cents']);
    same(2500, plan_month($c, '2027-03')['expense_cents']);
    same(2500, plan_month($c, '2027-12')['expense_cents']);
    same(2000, plan_month($c, '2026-12')['expense_cents'], 'laufendes Jahr unverändert');
    $items = $c->get('/api/planning?year=2027')->data()['items'];
    same([['2027-03-01', 2500]], array_map(fn ($x) => [$x['valid_from'], $x['amount_cents']], $items[0]['changes']));
    // zweite Änderung, gleiches Datum ersetzt
    $c->post('/api/planning/items/' . $it['id'] . '/changes', ['valid_from' => '2027-07-01', 'amount_cents' => 3000]);
    $again = $c->post('/api/planning/items/' . $it['id'] . '/changes', ['valid_from' => '2027-03-01', 'amount_cents' => 2600])->data();
    same($r->data()['id'], $again['id']);
    same(2600, plan_month($c, '2027-06')['expense_cents']);
    same(3000, plan_month($c, '2027-07')['expense_cents']);
    // Ändern des Postens lässt die Änderungen stehen; der Grundbetrag gilt bis zur ersten Änderung
    $c->patch('/api/planning/items/' . $it['id'], ['name' => 'Zahnzusatz', 'category' => 'Versicherungen', 'split' => 'erwachsene', 'amount_cents' => 1900]);
    same(1900, plan_month($c, '2027-02')['expense_cents']);
    same(3000, plan_month($c, '2027-08')['expense_cents']);
    // je Person
    $p = $ids['parents'][0];
    $pp = $c->post('/api/planning/items', ['name' => 'Handy', 'category' => 'Divers', 'split' => 'person', 'amounts' => [$p => 1000]])->data();
    $c->post('/api/planning/items/' . $pp['id'] . '/changes', ['valid_from' => '2027-05-15', 'amounts' => [$p => 1500]]);
    same(1000, plan_month($c, '2027-04')['items'][(string) $pp['id']]['persons'][(string) $p]);
    same(1500, plan_month($c, '2027-05')['items'][(string) $pp['id']]['persons'][(string) $p]);
    // Fehler und Löschen
    same(400, $c->post('/api/planning/items/' . $it['id'] . '/changes', ['valid_from' => '31.02.2027', 'amount_cents' => 1])->status);
    same(400, $c->post('/api/planning/items/' . $it['id'] . '/changes', ['amount_cents' => 1])->status);
    same(404, $c->post('/api/planning/items/99999/changes', ['valid_from' => '2027-01-01'])->status);
    same(200, $c->delete('/api/planning/items/' . $it['id'] . '/changes/' . $again['id'])->status);
    same(1900 + 1500, plan_month($c, '2027-06')['expense_cents'], 'wieder Grundbetrag, plus Handy');
    same(200, $c->delete('/api/planning/items/' . $it['id'])->status);
    $items = $c->get('/api/planning?year=2027')->data()['items'];
    same([[$pp['id'], 1]], array_map(fn ($x) => [$x['id'], count($x['changes'])], $items));
}

function test_month_and_year_exports_as_excel(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    $c->post('/api/planning/items', ['name' => 'Miete', 'category' => 'Wohnen', 'split' => 'erwachsene', 'amount_cents' => 100000]);
    $c->put('/api/planning/salaries/' . $ids['parents'][0] . '/2026-11', ['gross_cents' => 500000, 'net_cents' => 320000]);
    // Öffnen der Budgetplanung legt den abgeschlossenen Monat (November) als Excel ab
    $c->get('/api/planning?year=2026');
    $list = $c->get('/api/planning/exports?year=2026')->data()['exports'];
    same(['2026-11'], array_column($list, 'period'));
    same('2026/2026-11_Budgetplanung.xlsx', $list[0]['file']);
    $file = $c->get('/api/planning/exports/' . $list[0]['id'] . '/file');
    same(200, $file->status);
    same('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $file->headers['Content-Type']);
    same("PK\x03\x04", substr($file->body, 0, 4), 'ZIP/XLSX');
    $tmp = tempnam(sys_get_temp_dir(), 'xl');
    file_put_contents($tmp, $file->body);
    $zip = new ZipArchive();
    check($zip->open($tmp) === true, 'öffnet als ZIP');
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    check(str_contains($sheet, 'Budgetplanung November 2026') && str_contains($sheet, 'Summe Ausgaben') && str_contains($sheet, '<f>SUM(B4:'), 'Aufbau wie die Vorlage');
    check(str_contains($sheet, '<v>3200</v>') && str_contains($sheet, 'Miete'), 'Gehalt und Posten');
    same(5, substr_count((string) $zip->getFromName('xl/workbook.xml'), '<sheet '), 'fünf Blätter');
    $zip->close();
    unlink($tmp);
    // zweites Öffnen legt nichts doppelt an; neu schreiben geht
    $c->get('/api/planning?year=2026');
    same(1, count($c->get('/api/planning/exports')->data()['exports']));
    same(200, $c->post('/api/planning/exports/' . $list[0]['id'])->status);
    // Das laufende Jahr lässt sich nicht abschließen
    same(['open' => false, 'changed' => false], $c->get('/api/planning/exports?year=2026')->data()['year']);
    same(400, $c->post('/api/planning/exports', ['year' => 2026])->status);
    // Januar: der Monat kommt von selbst, der Jahresabschluss erst nach Bestätigung
    $dir = sys_get_temp_dir() . '/fd-export-' . getmypid();
    $e = new Familie\PlanExport($c->app->pdo, $dir, new DateTimeImmutable('2027-01-03'));
    same(['2026-12'], $e->ensure());
    $file = "$dir/2026/2026_Jahresabschluss_Budgetplanung.xlsx";
    check(!is_file($file), 'nicht von selbst');
    same([true, false, false], [$e->yearState(2026)['open'], $e->yearState(2025)['open'], $e->yearState(2027)['open']]);
    $e->confirmYear(2026);
    check(is_file($file), 'Jahresabschluss');
    same(['open' => false, 'changed' => false], $e->yearState(2026));
    same([], $e->ensure());
}

function test_loan_rate_change_with_balance(): void
{
    [$c] = planning_setup();   // heute: 10.12.2026
    // KfW: Zins ändert sich, Patrick trägt neuen Zins + Restschuld laut Bank ab einem Tag ein; Rate bleibt, Laufzeit offen
    $loan = $c->post('/api/planning/loans', ['name' => 'KfW', 'principal_cents' => 2000000, 'rate_percent' => 6, 'start_date' => '2020-01-01',
        'first_payment' => '2020-02-01', 'payment_cents' => 30000,
        'rate_changes' => [['date' => '2026-10-01', 'rate_percent' => 3, 'balance_cents' => 1000000], ['date' => '2027-04-01', 'rate_percent' => 1.2]]])->data();
    same(2, count($loan['rate_changes']));
    same(3.0, (float) $loan['rate_now_percent']);
    // 01.10.: 10.000 € (vor der Oktober-Rate) → Okt, Nov, Dez je 300 € Rate bei 3 % (25 € Zinsen im ersten Monat)
    $b = 1000000;
    foreach ([1, 2, 3] as $_) { $b -= 30000 - (int) round($b * 0.03 / 12); }
    same($b, $loan['today_balance_cents']);
    same((int) round($b * 0.03 * 9 / 365), $loan['accrued_interest_cents'], 'Zinsen seit 01.12. mit 3 %');
    // ab April 2027 1,2 %: weniger Zinsen, schneller fertig als mit 3 %
    $flat = $c->post('/api/planning/loans', ['name' => 'KfW 3', 'principal_cents' => 2000000, 'rate_percent' => 6, 'start_date' => '2020-01-01',
        'first_payment' => '2020-02-01', 'payment_cents' => 30000, 'rate_changes' => [['date' => '2026-10-01', 'rate_percent' => 3, 'balance_cents' => 1000000]]])->data();
    check($loan['payoff_date'] <= $flat['payoff_date'] && $loan['interest_total_cents'] < $flat['interest_total_cents'], 'Zinssenkung wirkt');
    same(null, $loan['installments']);
}

function test_credit_card_monthly_repayment(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    $card = $c->post('/api/planning/loans', ['name' => 'Karte', 'kind' => 'karte', 'profile_id' => $ids['parents'][0], 'principal_cents' => 600000,
        'limit_cents' => 800000, 'rate_percent' => 0, 'start_date' => '2026-10-15', 'first_payment' => '2026-11-01', 'payment_cents' => 15500, 'months' => 12, 'capitalize' => true]);
    same(201, $card->status, $card->body);
    $card = $card->data();
    same(['karte', 800000, null, false], [$card['kind'], $card['limit_cents'], $card['installments'], $card['capitalize']]);
    same(600000 - 2 * 15500, $card['today_balance_cents'], 'Nov + Dez mit Richtwert');
    // Dezember tatsächlich 400 € zurückgezahlt: Restschuld und Fixkosten (Schuldentilgung) im Dezember ziehen mit
    $r = $c->put('/api/planning/loans/' . $card['id'] . '/payments/2026-12', ['cents' => 40000]);
    same(200, $r->status, $r->body);
    same(600000 - 15500 - 40000, $r->data()['today_balance_cents']);
    same(40000, plan_month($c, '2026-12')['categories']['Schuldentilgung']);
    same(15500, plan_month($c, '2027-01')['categories']['Schuldentilgung'], 'Zukunft: Richtwert');
    // Eintrag wieder entfernen
    same(600000 - 2 * 15500, $c->put('/api/planning/loans/' . $card['id'] . '/payments/2026-12', ['cents' => null])->data()['today_balance_cents']);
    // Dispo ohne Rückzahlung: offen, kein Fehler
    $dispo = $c->post('/api/planning/loans', ['name' => 'Dispo', 'kind' => 'dispo', 'principal_cents' => 50000, 'rate_percent' => 10, 'start_date' => '2026-12-01', 'payment_cents' => 0]);
    same(201, $dispo->status, $dispo->body);
    same(true, $dispo->data()['never_ends']);
    same(400, $c->post('/api/planning/loans', ['name' => 'X', 'principal_cents' => 50000, 'rate_percent' => 10, 'start_date' => '2026-12-01', 'payment_cents' => 0])->status, 'Kredit braucht Rate');
}

function test_revolving_settled_jumps_to_zero(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    // Dispo: Stand 1.500 € am 01.12., erste Rückzahlung erst im Januar, Richtwert 0 €
    $d = $c->post('/api/planning/loans', ['name' => 'Dispo', 'kind' => 'dispo', 'profile_id' => $ids['parents'][0], 'principal_cents' => 150000,
        'limit_cents' => 150000, 'rate_percent' => 9.9, 'start_date' => '2026-12-01', 'payment_cents' => 0])->data();
    check($d['today_with_interest_cents'] > 150000, 'Zinsen laufen');
    same(0, plan_month($c, '2026-12')['categories']['Schuldentilgung'] ?? 0, 'vor dem Ausgleich keine Tilgung im Dezember');
    $r = $c->put('/api/planning/loans/' . $d['id'] . '/settled/2026-12', ['settled' => true]);
    same(200, $r->status, $r->body);
    $s = $r->data();
    same(['2026-12' => '2026-12-10'], $s['settled']);
    same([0, 0, 0], [$s['today_balance_cents'], $s['today_with_interest_cents'], $s['accrued_interest_cents']], 'sofort 0');
    $paid = 150000 + (int) round(150000 * 0.099 * 9 / 365);
    same($paid, $s['settled_cents']['2026-12'], 'Restschuld + Zinsen seit 01.12.');
    same(150000, $s['repaid_this_year_cents']);
    same(false, $s['never_ends']);
    same($paid, plan_month($c, '2026-12')['categories']['Schuldentilgung'], 'Fixkosten Dezember');
    same(0, plan_month($c, '2027-01')['categories']['Schuldentilgung'] ?? 0, 'danach nichts mehr');
    $data = $c->get('/api/planning?year=2026')->data();
    same(0, $data['outlook'][0]['debt_cents'], 'Analysen: Schulden Dezember 0');
    // Haken weg, dafür Teilrückzahlung 500 € im Dezember: zählt sofort (ab heute), nicht erst zur Rate im Januar
    $c->put('/api/planning/loans/' . $d['id'] . '/settled/2026-12', ['settled' => false]);
    $interest = (int) round(150000 * 0.099 * 9 / 365);
    $p = $c->put('/api/planning/loans/' . $d['id'] . '/payments/2026-12', ['cents' => 50000])->data();
    same(150000 + $interest - 50000, $p['today_balance_cents'], 'Teilrückzahlung sofort');
    same(0, $p['accrued_interest_cents']);
    same(50000, plan_month($c, '2026-12')['categories']['Schuldentilgung']);
    same(150000 + $interest - 50000, $c->get('/api/planning?year=2026')->data()['outlook'][0]['debt_cents']);
    // und dann doch ganz ausgeglichen: Dezember = Teilbetrag + Rest
    $s = $c->put('/api/planning/loans/' . $d['id'] . '/settled/2026-12', ['settled' => true])->data();
    same(0, $s['today_balance_cents']);
    same(150000 + $interest, $s['settled_cents']['2026-12']);
    same(150000 + $interest, plan_month($c, '2026-12')['categories']['Schuldentilgung']);
    $c->put('/api/planning/loans/' . $d['id'] . '/settled/2026-12', ['settled' => false]);
    // Rückzahlung = angezeigte Restschuld von gestern (ohne die Zinsen seitdem): trotzdem 0, keine Cent-Reste
    $p = $c->put('/api/planning/loans/' . $d['id'] . '/payments/2026-12', ['cents' => 150000 + $interest - 41])->data();
    same([0, 0], [$p['today_balance_cents'], $p['today_with_interest_cents']], 'ganze Restschuld zurück = ausgeglichen');
    // wieder in den Dispo gerutscht: neuer Stand heute, zählt nach der Rückzahlung von heute
    $n = $c->post('/api/planning/loans/' . $d['id'] . '/balance', ['balance_cents' => 30000]);
    same(200, $n->status, $n->body);
    same(30000, $n->data()['today_balance_cents'], 'neuer Stand zählt');
    same(30000, $c->get('/api/planning?year=2026')->data()['outlook'][0]['debt_cents']);
    same(400, $c->post('/api/planning/loans/' . $d['id'] . '/balance', ['balance_cents' => -5])->status);
    $c->put('/api/planning/loans/' . $d['id'] . '/payments/2026-12', ['cents' => null]);
    // Zukunft geht nicht, Kredit geht nicht
    same(400, $c->put('/api/planning/loans/' . $d['id'] . '/settled/2027-01', ['settled' => true])->status);
    $k = $c->post('/api/planning/loans', ['name' => 'K', 'principal_cents' => 100000, 'rate_percent' => 3, 'start_date' => '2026-01-01', 'payment_cents' => 10000])->data();
    same(400, $c->put('/api/planning/loans/' . $k['id'] . '/settled/2026-12', ['settled' => true])->status);
    // Haken wieder weg: alte Restschuld
    same(30000, $c->put('/api/planning/loans/' . $d['id'] . '/settled/2026-12', ['settled' => false])->data()['today_balance_cents'], 'neuer Stand bleibt');
    // Karte: im November ausgeglichen (Monatsende), im Dezember wieder genutzt (neuer Stand laut Bank) → zählt ab da wieder
    $card = $c->post('/api/planning/loans', ['name' => 'Karte', 'kind' => 'karte', 'principal_cents' => 60000, 'rate_percent' => 0,
        'start_date' => '2026-10-15', 'first_payment' => '2026-11-01', 'payment_cents' => 10000,
        'rate_changes' => [['date' => '2026-12-05', 'balance_cents' => 30000]]])->data();
    $card = $c->put('/api/planning/loans/' . $card['id'] . '/settled/2026-11', ['settled' => true])->data();
    same('2026-11-30', $card['settled']['2026-11']);
    same(60000, $card['settled_cents']['2026-11'], 'Rate 100 € am 01.11. + Ausgleich 500 €');
    same(30000, $card['today_balance_cents'], 'neuer Stand 05.12. zählt wieder (Dezember-Rate am 01.12. lag davor, da war sie 0)');
    same('2027-03-01', $card['payoff_date'], 'danach wieder mit Richtwert getilgt');
}

function test_item_every_three_years(): void
{
    [$c, $ids] = planning_setup();
    same(400, $c->post('/api/planning/items', ['name' => 'Jagd', 'kind' => 'expense', 'category' => 'Versicherung', 'split' => 'person', 'interval' => 'jahr3',
        'amounts' => [(string) $ids['parents'][0] => 13000], 'due_date' => '29.04.'])->status, 'ohne Jahr');
    $r = $c->post('/api/planning/items', ['name' => 'Jagd', 'kind' => 'expense', 'category' => 'Versicherung', 'split' => 'person', 'interval' => 'jahr3',
        'amounts' => [(string) $ids['parents'][0] => 13000], 'due_date' => '29.04.2025']);
    same(201, $r->status, $r->body);
    same('2025-04-29', $r->data()['due_date']);
    $id = (string) $r->data()['id'];
    same(13000, plan_month($c, '2028-04')['items'][$id]['total_cents'] ?? null, 'alle 3 Jahre im April');
    same(null, plan_month($c, '2026-04')['items'][$id] ?? null, '2026 nicht');
    same(null, plan_month($c, '2027-04')['items'][$id] ?? null, '2027 nicht');
}

function test_loan_known_balance_before_first_payment(): void
{
    [$c] = planning_setup();   // heute: 10.12.2026
    // Bildungskredit mit Zuschlag, Stand laut Bank vor der ersten Rate: heute = Stand + Zinsen seit dem Stand
    $l = $c->post('/api/planning/loans', ['name' => 'Bildung', 'principal_cents' => 720000, 'rate_percent' => 4, 'start_date' => '2024-06-11',
        'first_payment' => '2028-05-01', 'payment_cents' => 12000, 'capitalize' => true,
        'rate_changes' => [['date' => '2026-12-01', 'balance_cents' => 720000]]])->data();
    same(720000, $l['today_balance_cents']);
    same((int) round(720000 * 0.04 * 9 / 365), $l['accrued_interest_cents']);
    check($l['interest_total_cents'] > 0, 'Zinsen bis zur ersten Rate kommen im Plan dazu');
}

function test_expenses_per_person(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    [$a, $b] = $ids['parents'];
    [$k1, $k2] = $ids['children'];
    $cats = array_column($c->get('/api/budget')->data()['categories'], 'id');
    $add = fn (array $x) => $c->post('/api/budget/expenses', $x + ['category_id' => $cats[0]]);
    $plan = [(string) $a => 30000, (string) $b => 10000];
    $c->post('/api/planning/items', ['name' => 'Ausgaben', 'category' => 'Konsum', 'split' => 'ausgaben', 'amounts' => $plan]);
    $c->post('/api/planning/items', ['name' => 'Miete', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 100000]);
    $r = $add(['amount_cents' => 1001, 'spent_on' => '2026-11-03', 'profile_ids' => [$a, $k1]]);
    same(201, $r->status, $r->body);
    same([$a, $k1], $r->data()['profile_ids']);
    $add(['amount_cents' => 5000, 'spent_on' => '2026-11-04', 'category_id' => $cats[1], 'profile_ids' => [$k2]]);
    $add(['amount_cents' => -301, 'spent_on' => '2026-11-05', 'category_id' => $cats[1], 'profile_ids' => [$a, $b]]);   // Erstattung
    $add(['amount_cents' => 4000, 'spent_on' => '2026-11-06']);   // ohne Haken = ganze Familie
    same(400, $add(['amount_cents' => 100, 'profile_ids' => [999]])->status);
    same(400, $add(['amount_cents' => 100, 'profile_ids' => 'alle'])->status);

    $m = plan_month($c, '2026-11');
    same(501, $m['expense_persons'][(string) $a][(string) $cats[0]]);
    same(500, $m['expense_persons'][(string) $k1][(string) $cats[0]]);
    same(5000, $m['expense_persons'][(string) $k2][(string) $cats[1]]);
    same(4000, $m['expense_persons']['family'][(string) $cats[0]]);
    same(9700, array_sum(array_map('array_sum', $m['expense_persons'])), 'jeder Cent genau einmal, auch bei Erstattungen');
    // Kosten: Fixkosten + erfasste Ausgaben; ohne Haken im Verhältnis des Plans (3:1)
    same(['fixed_cents' => 25000, 'variable_cents' => 501 - 151 + 3000], $m['cost_persons'][(string) $a]);
    same(['fixed_cents' => 25000, 'variable_cents' => -150 + 1000], $m['cost_persons'][(string) $b]);
    same(['fixed_cents' => 25000, 'variable_cents' => 5000], $m['cost_persons'][(string) $k2]);
    same(109700, $m['expense_cents']);
    same(30000, $m['persons'][(string) $k2]['expense_cents'], 'Monatstabelle rechnet mit derselben Zuordnung');

    // laufender Monat: Tabelle mindestens Plan, die Kosten in den Analysen nur Erfasstes
    $add(['amount_cents' => 20000, 'spent_on' => '2026-12-02', 'profile_ids' => [$a]]);
    $dec = plan_month($c, '2026-12');
    same(['fixed_cents' => 25000, 'variable_cents' => 20000], $dec['cost_persons'][(string) $a]);
    same(0, $dec['cost_persons'][(string) $b]['variable_cents']);
    same(140000, $dec['expense_cents']);
    same(55000, $dec['persons'][(string) $a]['expense_cents'], 'auf den Plan aufgefüllt, nicht obendrauf');
    // Zukunft: Plan
    same(30000, plan_month($c, '2027-03')['cost_persons'][(string) $a]['variable_cents']);
}

function test_expense_persons_editable(): void
{
    [$c, $ids] = planning_setup();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $e = $c->post('/api/budget/expenses', ['category_id' => $cat, 'amount_cents' => 100, 'spent_on' => '2026-11-03', 'profile_ids' => $ids['children']])->data();
    // ohne profile_ids (alte App-Fassung im Browser) bleibt die Zuordnung stehen
    $r = $c->patch('/api/budget/expenses/' . $e['id'], ['category_id' => $cat, 'amount_cents' => 200, 'spent_on' => '2026-11-03']);
    same($ids['children'], $r->data()['profile_ids']);
    $c->patch('/api/budget/expenses/' . $e['id'], ['category_id' => $cat, 'amount_cents' => 200, 'spent_on' => '2026-11-03', 'profile_ids' => []]);
    same([], $c->get('/api/budget/expenses?month=2026-11')->data()[0]['profile_ids']);
    // Kontoauszug
    $row = ['date' => '2026-11-03', 'amount_cents' => 300, 'title' => 'X', 'key' => 'k1', 'category_id' => $cat, 'profile_ids' => [$ids['parents'][0]]];
    same(201, $c->post('/api/budget/statement/import', ['rows' => [$row]])->status);
    same([$ids['parents'][0]], $c->get('/api/budget/expenses?month=2026-11')->data()[0]['profile_ids']);
    // ohne Posten „alle erfassten Ausgaben“ erscheinen die Ausgaben trotzdem in den Kosten je Person
    same(350, plan_month($c, '2026-11')['cost_persons'][(string) $ids['parents'][0]]['variable_cents']);
}

function test_overview_does_not_write_when_nothing_changed(): void
{
    // Jeder Schreibvorgang wartet auf die Festplatte des Servers: reines Ansehen darf nichts schreiben
    $app = new_app();
    $c = client($app)->asParent();
    $c->post('/api/planning/loans', ['name' => 'Auto', 'principal_cents' => 1200000, 'rate_percent' => 0, 'start_date' => '2026-01-01', 'payment_cents' => 10000]);
    $c->post('/api/planning/loans', ['name' => 'Bad', 'principal_cents' => 500000, 'rate_percent' => 3, 'start_date' => '2026-01-01', 'payment_cents' => 7000,
        'profile_id' => (int) $c->get('/api/profiles')->data()[0]['id']]);
    $planning = new Planning($app->pdo, new DateTimeImmutable('2026-12-10'));
    $first = $planning->overview(2026);
    $changes = fn () => (int) $app->pdo->query('SELECT total_changes()')->fetchColumn();
    $before = $changes();
    same($first, (new Planning($app->pdo, new DateTimeImmutable('2026-12-10')))->overview(2026));
    same($before, $changes());
}

function test_json_is_compressed_when_browser_accepts(): void
{
    $data = ['text' => str_repeat('Budget ', 1000)];
    $zipped = Familie\Response::json($data)->compress('gzip, deflate, br');
    same('gzip', $zipped->headers['Content-Encoding']);
    same($data, json_decode((string) gzdecode($zipped->body), true));
    foreach (['', 'br', 'gzip;q=0'] as $accept) {
        same($data, Familie\Response::json($data)->compress($accept)->data());
    }
    same(false, isset(Familie\Response::json(['ok' => true])->compress('gzip')->headers['Content-Encoding']));
}
