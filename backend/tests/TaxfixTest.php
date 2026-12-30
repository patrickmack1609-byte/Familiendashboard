<?php
declare(strict_types=1);

// Liste „Für Taxfix“ (Taxfix.php) und „Davon zählt für die Steuer“.

function taxfix_rows(Client $c, int $year = 2026): array
{
    $out = [];
    foreach ($c->get("/api/planning?year=$year")->data()['taxfix']['sections'] as $s) {
        foreach ($s['rows'] as $r) {
            $out[$s['title'] . ($s['who'] !== null ? "/{$s['who']}" : '')][$r['label']] = $r;
        }
    }
    return $out;
}

function test_taxfix_list(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    [$a, $b] = $ids['parents'];
    [$k1, $k2] = $ids['children'];
    $names = array_column($c->get('/api/profiles')->data(), 'name', 'id');
    $c->put("/api/planning/work/$a/2026", ['km' => 66.4, 'vacation_days' => 30, 'extra_home_days' => 20]);
    $trip = ['profile_id' => $a, 'place' => 'Hamburg', 'from' => '2026-05-04', 'to' => '2026-05-06', 'km' => 400, 'refund_cents' => 5000];
    $c->post('/api/planning/trips', $trip);
    $c->post('/api/planning/trips', ['place' => 'Berlin', 'from' => '2026-06-09', 'to' => '2026-06-09', 'reimbursed' => true] + $trip);
    $c->post('/api/planning/tax-extras', ['profile_id' => $a, 'year' => 2026, 'name' => 'Zinsen Studienkredit', 'kind' => 'werbung', 'amount_cents' => 40000]);
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $spend = fn (array $x) => $c->post('/api/budget/expenses', $x + ['category_id' => $cat, 'spent_on' => '2026-11-05', 'tax' => true])->data();
    $spend(['amount_cents' => 10001, 'description' => 'Kita', 'profile_ids' => [$k1]]);
    $spend(['amount_cents' => 5000, 'description' => 'Tagesmutter', 'profile_ids' => [$k1, $k2]]);
    $craft = $spend(['amount_cents' => 100001, 'description' => 'Handwerker Bad']);
    $spend(['amount_cents' => 3000, 'description' => 'Spende Tierheim']);
    $spend(['amount_cents' => 80000, 'description' => 'Irgendwas']);
    foreach (['2026-11-14', '2026-11-20'] as $day) {
        $c->post('/api/calendar/events', ['title' => 'Kinderarzt', 'date' => $day, 'time' => '09:00', 'profile_ids' => [$k1], 'tax' => true]);
    }

    $t = taxfix_rows($c);
    $job = $t["Job/{$names[$a]}"];
    $w = $c->get('/api/planning?year=2026')->data()['work']['persons'][$a];
    same([$w['office_days'], 66, 20], array_map(fn ($l) => $job[$l]['value'], ['Arbeitsweg: Tage im Büro', 'Arbeitsweg: einfache Entfernung', 'Homeoffice-Tage']));
    same([800.0, 2, 1, 5000], array_map(fn ($l) => $job["Dienstreisen: $l"]['value'], ['gefahrene Kilometer', 'Tage über 8 Stunden, An- und Abreise', 'volle Tage (24 Stunden)', 'vom Arbeitgeber erstattet']));
    same(40000, $job['Zinsen für den Studienkredit']['value']);
    same([12501, 2500], [$t['Kinder']["Kinderbetreuung {$names[$k1]}"]['value'], $t['Kinder']["Kinderbetreuung {$names[$k2]}"]['value']], 'gemeinsam: voller Betrag je Kind');
    same([100001, 3000], [$t['Ausgaben']['Handwerker']['value'], $t['Ausgaben']['Spenden und Mitgliedsbeiträge']['value']]);
    $visits = $t['Ausgaben']['Krankheitskosten: Fahrten zum Arzt'];
    same([2, 1, 'am 14.11., 20.11.'], [$visits['value'], count($visits['lines']), $visits['lines'][0]['note']]);
    $todo = implode("\n", $c->get('/api/planning?year=2026')->data()['taxfix']['todo']);
    foreach (['noch nicht vorbei', "{$names[$b]}: Entfernung", '1 Eintrag hat', '„Handwerker Bad“: Arbeitslohn'] as $text) {
        check(str_contains($todo, $text), "$text fehlt in: $todo");
    }

    check(str_contains($todo, '2 Arzttermine haben keine Kilometer'), $todo);

    // Kilometer in der Notiz: einfache Strecke, gezählt hin und zurück; ein Kindertermin geht je zur Hälfte an die Eltern
    $events = array_values(array_filter($c->get('/api/planning?year=2026')->data()['tax'], fn ($e) => $e['source'] === 'event'));
    foreach (['4km', 'Rezept mitnehmen, 4 km'] as $i => $note) {
        $c->put("/api/calendar/{$events[$i]['id']}/note", ['note' => $note]);
    }
    $data = $c->get('/api/planning?year=2026')->data();
    same([240, 240], array_column(array_filter($data['tax'], fn ($e) => $e['source'] === 'event'), 'cents'));
    $rows = taxfix_rows($c)['Ausgaben'];
    same([2, 1, '4 km einfach · am 14.11., 20.11.'], [$rows['Krankheitskosten: Fahrten zum Arzt']['value'], count($rows['Krankheitskosten: Fahrten zum Arzt']['lines']),
        $rows['Krankheitskosten: Fahrten zum Arzt']['lines'][0]['note']]);
    same(16, (int) $rows['Krankheitskosten: gefahrene Kilometer zum Arzt']['value']);
    check(!isset($rows['Krankheitskosten: Arzt und Behandlungen']), 'Fahrten nicht zusätzlich als Betrag');
    check(!str_contains(implode("\n", $data['taxfix']['todo']), 'Arzttermin'), 'Kilometer sind da');
    same([240, 240], array_map(fn ($x) => Familie\TaxSheet::sum($x['entries'], 'belastung'), Familie\TaxSheet::people(json_decode(json_encode($data), true))));

    // Nur der Arbeitslohn zählt, überall
    $part = fn (array $x) => $c->put('/api/planning/tax-part', $x + ['source' => 'expense', 'id' => $craft['id'], 'year' => 2026])->status;
    same([400, 400, 404, 200], [$part(['part_cents' => -1]), $part(['part_cents' => 'x']), $part(['id' => 9999, 'part_cents' => 1]), $part(['part_cents' => 60001])]);
    $data = $c->get('/api/planning?year=2026')->data();
    $e = array_column($data['tax'], null, 'name')['Handwerker Bad'];
    same([60001, 100001, 60001, [(string) $a => 30001, (string) $b => 30000]], [$e['cents'], $e['full_cents'], $e['part_cents'], $e['persons']]);
    same(60001, taxfix_rows($c)['Ausgaben']['Handwerker']['value']);
    check(!str_contains(implode("\n", $data['taxfix']['todo']), 'Handwerker Bad'), 'Arbeitslohn ist geklärt');
    $part(['part_cents' => null]);
    same(100001, taxfix_rows($c)['Ausgaben']['Handwerker']['value']);

    // Getrennt: jeder seine eigene Erklärung, zusammen wieder alles
    $c->put('/api/planning/tax-year/2026', ['joint' => false]);
    $t = taxfix_rows($c);
    $kita = fn (int $p) => $t["Kinder/{$names[$p]}"]["Kinderbetreuung {$names[$k1]}"]['value'];
    same([12501, 100001], [$kita($a) + $kita($b), $t["Ausgaben/{$names[$a]}"]['Handwerker']['value'] + $t["Ausgaben/{$names[$b]}"]['Handwerker']['value']]);
}

function test_tax_part_of_fixed_costs_is_per_year(): void
{
    [$c] = planning_setup();
    $id = $c->post('/api/planning/items', ['name' => 'Haushaltshilfe', 'category' => 'Divers', 'split' => 'erwachsene', 'amount_cents' => 10000, 'tax' => true])->data()['id'];
    $c->put('/api/planning/tax-part', ['source' => 'item', 'id' => $id, 'year' => 2026, 'part_cents' => 90000]);
    $cents = fn (int $y) => tax_entries($c, $y)['Haushaltshilfe']['cents'];
    same([90000, 120000], [$cents(2026), $cents(2027)]);
    $c->put('/api/planning/tax-part', ['source' => 'item', 'id' => $id, 'year' => 2026, 'part_cents' => null]);
    same(120000, $cents(2026));
}
