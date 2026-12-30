<?php
declare(strict_types=1);

// Kontoauszug → Ausgaben: prüfen (schon da? Fixkosten?) und übernehmen, ohne Doppelte.

function statement_rows(): array
{
    return [
        ['date' => '2026-11-03', 'amount_cents' => 4312, 'title' => 'REWE Markt', 'text' => 'Kartenzahlung REWE Markt GmbH', 'key' => '2026-11-03|4312|rewe|0'],
        ['date' => '2026-11-03', 'amount_cents' => 2599, 'title' => 'Spotify', 'text' => 'Lastschrift SPOTIFY AB', 'key' => '2026-11-03|2599|spotify|0'],
        ['date' => '2026-11-05', 'amount_cents' => 1237, 'title' => 'dm-drogerie markt', 'text' => 'Kartenzahlung DM', 'key' => '2026-11-05|1237|dm|0'],
        ['date' => '2026-11-01', 'amount_cents' => 135500, 'title' => 'Hausverwaltung Huber', 'text' => 'Dauerauftrag Wohnung', 'key' => '2026-11-01|135500|huber|0'],
    ];
}

function test_statement_check_marks_known_rows(): void
{
    $c = client()->asParent();
    $cats = $c->get('/api/budget')->data()['categories'];
    $drog = array_values(array_filter($cats, fn ($x) => $x['name'] === 'Drogerie'))[0]['id'];
    // Kassenzettel von dm zwei Tage vor der Buchung
    $c->post('/api/budget/expenses', ['category_id' => $drog, 'amount_cents' => 1237, 'description' => 'dm', 'spent_on' => '2026-11-03']);
    // Früher schon einmal „REWE Markt“ als Freizeit erfasst (nur, um den Vorschlag zu prüfen)
    $frei = array_values(array_filter($cats, fn ($x) => $x['name'] === 'Freizeit'))[0]['id'];
    $c->post('/api/budget/expenses', ['category_id' => $frei, 'amount_cents' => 999, 'description' => 'REWE Markt', 'spent_on' => '2026-10-01']);
    $c->post('/api/planning/items', ['name' => 'Spotify', 'category' => 'Divers', 'split' => 'erwachsene', 'amount_cents' => 2599]);
    $c->post('/api/planning/items', ['name' => 'Miete + NK', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 135500]);

    $r = $c->post('/api/budget/statement/check', ['rows' => statement_rows()]);
    same(200, $r->status, $r->body);
    $rows = $r->data()['rows'];
    same(null, $rows[0]['duplicate']);
    same(null, $rows[0]['fixed']);
    same($frei, $rows[0]['category_id'], 'Kategorie aus früherer Ausgabe');
    same(['name' => 'Spotify', 'by' => 'name', 'sure' => true], $rows[1]['fixed']);
    same('dm', $rows[2]['duplicate']['description'], 'Kassenzettel schon erfasst');
    same(['name' => 'Miete + NK', 'by' => 'betrag', 'sure' => true], $rows[3]['fixed'], 'Miete am Betrag erkannt');
}

function test_card_statement_fixed_costs_need_name_and_amount(): void
{
    $c = client()->asParent();
    $c->post('/api/planning/items', ['name' => 'Amazon Prime', 'category' => 'Divers', 'split' => 'alle', 'amount_cents' => 899]);
    $row = fn (int $cents, string $title) => ['date' => '2026-01-06', 'amount_cents' => $cents, 'title' => $title, 'text' => $title, 'key' => "kk|$title|$cents"];
    $body = ['rows' => [$row(6396, 'Amazon'), $row(899, 'Amazon'), $row(899, 'Eisdiele')]];
    $fixed = fn (array $b) => array_map(fn ($x) => $x['fixed'] ? [$x['fixed']['by'], $x['fixed']['sure']] : null, $c->post('/api/budget/statement/check', $b)->data()['rows']);
    same([null, 'Amazon Prime', null], array_map(fn ($x) => $x['fixed']['name'] ?? null, $c->post('/api/budget/statement/check', $body + ['card' => true])->data()['rows']));
    same([null, ['name', true], ['betrag', true]], $fixed($body), 'Kontoauszug: auch der genaue Betrag allein');
}

function test_statement_fixed_costs_per_person_loans_and_card_interest(): void
{
    $c = client()->asParent();
    $pid = array_values(array_filter($c->get('/api/profiles')->data(), fn ($p) => $p['role'] === 'parent'))[0]['id'];
    same(201, $c->post('/api/planning/items', ['name' => 'Handyverträge', 'category' => 'Divers', 'split' => 'person', 'amounts' => [$pid => 1495]])->status);
    $c->post('/api/planning/items', ['name' => 'Abo klein', 'category' => 'Divers', 'split' => 'alle', 'amount_cents' => 1000]);
    same(201, $c->post('/api/planning/loans', ['name' => 'Kreditkarte Musterbank', 'principal_cents' => 370000, 'payment_cents' => 11000, 'rate_percent' => 24.95,
        'start_date' => '2026-01-01', 'first_payment' => '2026-02-01'])->status);
    $c->get('/api/planning');
    $row = fn (int $cents, string $title) => ['date' => '2026-06-03', 'amount_cents' => $cents, 'title' => $title, 'text' => $title, 'key' => "$title|$cents"];
    $fixed = fn (array $rows, array $more = []) => array_column($c->post('/api/budget/statement/check', ['rows' => $rows] + $more)->data()['rows'], 'fixed');
    $giro = $fixed([$row(1495, 'Telekom'), $row(1000, 'Eisdiele')]);
    same(['name' => 'Handyverträge', 'by' => 'betrag', 'sure' => true], $giro[0]);
    same(['name' => 'Abo klein', 'by' => 'betrag', 'sure' => false], $giro[1], 'runder Betrag ist nur ein Hinweis');
    $zins = [$row(6753, 'Sollzinsen Kreditkarte')];
    same(['name' => 'Rate Kreditkarte Musterbank', 'by' => 'zinsen', 'sure' => true], $fixed($zins, ['card' => true, 'issuer' => 'Musterbank'])[0]);
    same(false, $fixed($zins, ['card' => true, 'issuer' => 'Andere'])[0]['sure']);
}

function test_statement_no_is_remembered(): void
{
    $c = client()->asParent();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $row = fn (string $date, int $cents, string $title) => ['date' => $date, 'amount_cents' => $cents, 'title' => $title, 'text' => $title, 'key' => "$date|$cents|$title"];
    $declined = fn (array $rows) => array_column($c->post('/api/budget/statement/check', ['rows' => $rows])->data()['rows'], 'declined');
    $jan = [$row('2026-01-02', 28556, 'Musterleben'), $row('2026-01-07', 1699, 'Amazon')];
    $r = $c->post('/api/budget/statement/import', ['rows' => [], 'declined' => [$jan[0] + ['recurring' => true], $jan[1]]]);
    same(201, $r->status, $r->body);
    same([0, 2], [$r->data()['added'], $r->data()['declined']]);
    same([true, true], $declined($jan), 'dieselbe Datei');
    $feb = [$row('2026-02-02', 29500, 'Musterleben'), $row('2026-02-02', 37187, 'Musterleben'), $row('2026-02-07', 1750, 'Amazon'), $row('2026-02-08', 1699, 'Amazon')];
    same([true, false, false, true], $declined($feb), 'nächster Monat: Lastschrift ungefähr, Einkauf genau');
    // Doch übernommen (mit geändertem Namen): das „Nein“ gilt danach nicht mehr, außer für die alte Buchung selbst
    same(1, $c->post('/api/budget/statement/import', ['rows' => [['category_id' => $cat, 'title' => 'Rente', 'name' => 'Musterleben'] + $feb[0]]])->data()['added']);
    same([false, true], $declined([$row('2026-03-02', 29500, 'Musterleben'), $jan[0]]));
}

function test_statement_import_once(): void
{
    $c = client()->asParent();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $rows = array_map(fn ($r) => $r + ['category_id' => $cat], array_slice(statement_rows(), 0, 2));
    $r = $c->post('/api/budget/statement/import', ['rows' => $rows]);
    same(201, $r->status, $r->body);
    same(2, $r->data()['added']);
    // Derselbe Auszug noch einmal: nichts doppelt
    $again = $c->post('/api/budget/statement/import', ['rows' => $rows])->data();
    same(0, $again['added']);
    same(2, $again['skipped']);
    $check = $c->post('/api/budget/statement/check', ['rows' => statement_rows()])->data()['rows'];
    same([true, true, false, false], array_column($check, 'imported'));
    // Eine übernommene Buchung gilt nicht als „Kassenzettel schon erfasst“ für andere
    same(null, $check[2]['duplicate']);
    $list = $c->get('/api/budget/expenses?month=2026-11')->data();
    same(2, count($list));
    same('csv', $list[0]['source']);
    $names = array_column($list, 'description');
    sort($names);
    same(['REWE Markt', 'Spotify'], $names);
}

function test_statement_rules(): void
{
    $c = client()->asParent();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    same(400, $c->post('/api/budget/statement/import', ['rows' => []])->status);
    same(400, $c->post('/api/budget/statement/import', ['rows' => [['date' => '03.11.2026', 'amount_cents' => 100, 'key' => 'a', 'category_id' => $cat]]])->status);
    same(400, $c->post('/api/budget/statement/import', ['rows' => [['date' => '2026-11-03', 'amount_cents' => -100, 'key' => 'a', 'category_id' => $cat]]])->status);
    same(400, $c->post('/api/budget/statement/import', ['rows' => [['date' => '2026-11-03', 'amount_cents' => 100, 'key' => 'a', 'category_id' => 9999]]])->status);
    same(400, $c->post('/api/budget/statement/import', ['rows' => [['date' => '2026-11-03', 'amount_cents' => 100, 'key' => '', 'category_id' => $cat]]])->status);
    // Kinder und Gäste dürfen nicht
    same(403, client()->asChild()->post('/api/budget/statement/check', ['rows' => statement_rows()])->status);
}

function test_medical_categories_are_tax_relevant_by_default(): void
{
    $c = client()->asParent();
    foreach (['Arzneimittel', 'medizinische Leistungen'] as $name) {
        same(201, $c->post('/api/budget/categories', ['name' => $name])->status);
    }
    $cats = array_column($c->get('/api/budget')->data()['categories'], null, 'name');
    same(['medizinische Leistungen'], array_keys(array_filter($cats, fn ($x) => $x['tax_default'])));
    same(['Arzneimittel'], array_keys(array_filter($cats, fn ($x) => $x['tax_rx'])), 'nur mit Rezept');
    $tax = fn (string $cat, array $more = []) => (int) $c->post('/api/budget/expenses', ['category_id' => $cats[$cat]['id'], 'amount_cents' => 100] + $more)->data()['tax'];
    same([0, 1, 0], [$tax('Arzneimittel'), $tax('medizinische Leistungen'), $tax('Drogerie')]);
    // Abgewählt bleibt abgewählt, andere Kategorien weiter nur mit Haken
    same([1, 0, 1], [$tax('Arzneimittel', ['tax' => true]), $tax('medizinische Leistungen', ['tax' => false]), $tax('Drogerie', ['tax' => true])]);
    // Kontoauszug: ohne Angabe wie die Kategorie, abgewählt ohne
    $rows = array_slice(statement_rows(), 0, 3);
    $rows[0] += ['category_id' => $cats['medizinische Leistungen']['id']];
    $rows[1] += ['category_id' => $cats['Arzneimittel']['id'], 'tax' => false];
    $rows[2] += ['category_id' => $cats['Drogerie']['id']];
    same(3, $c->post('/api/budget/statement/import', ['rows' => $rows])->data()['added']);
    $byName = array_column($c->get('/api/budget/expenses?month=2026-11')->data(), 'tax', 'description');
    same([1, 0, 0], array_map(fn ($r) => (int) $byName[$r['title']], $rows));
}
