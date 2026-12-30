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
    same(['name' => 'Spotify', 'by' => 'name'], $rows[1]['fixed']);
    same('dm', $rows[2]['duplicate']['description'], 'Kassenzettel schon erfasst');
    same(['name' => 'Miete + NK', 'by' => 'betrag'], $rows[3]['fixed'], 'Miete am Betrag erkannt');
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
