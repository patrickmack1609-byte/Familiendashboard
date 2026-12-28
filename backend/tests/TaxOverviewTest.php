<?php
declare(strict_types=1);

// Reiter „Steuererklärung“ der Budgetplanung: Ausgaben, Fixkosten und Termine mit Haken, Steuerart und Anteil je Person.

use Familie\Planning;

/** @return array<string,array<string,mixed>> Einträge nach Name */
function tax_entries(Client $c, int $year = 2026): array
{
    return array_column($c->get("/api/planning?year=$year")->data()['tax'], null, 'name');
}

function test_tax_kind_suggestions(): void
{
    foreach (['Pendelkosten' => 'werbung', 'IG Metall' => 'werbung', 'Berufsunfähigkeitsversicherung' => 'sonder', 'Zahnzusatzversicherung' => 'sonder',
        'Riester-Rente' => 'sonder', 'Zahnarzt' => 'belastung', 'Schornsteinfeger' => 'haushalt', 'Spotify' => null, 'Hausratversicherung' => null] as $name => $kind) {
        same($kind, Planning::guessTaxKind($name), $name);
    }
    same('belastung', Planning::guessTaxKind('dm', 'Arzneimittel'), 'nach Kategorie');
}

function test_tax_overview_collects_all_sources(): void
{
    [$c, $ids] = planning_setup();   // heute: 10.12.2026
    [$a, $b] = $ids['parents'];
    $kid = $ids['children'][0];
    $item = fn (array $x) => $c->post('/api/planning/items', $x + ['category' => 'Divers', 'split' => 'erwachsene'])->data();
    $pendel = $item(['name' => 'Pendelkosten', 'split' => 'person', 'amounts' => [$a => 10000], 'tax' => true]);
    $item(['name' => 'Haftpflicht', 'interval' => 'jahr', 'due_date' => '01.11.', 'amount_cents' => 6001, 'tax' => true]);
    $item(['name' => 'Miete', 'amount_cents' => 100000]);
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $spend = fn (array $x) => $c->post('/api/budget/expenses', $x + ['category_id' => $cat, 'spent_on' => '2026-12-05'])->data();
    $spend(['amount_cents' => 3000, 'description' => 'Hustensaft Apotheke', 'tax' => true, 'profile_ids' => [$kid]]);
    $laptop = $spend(['amount_cents' => 80000, 'description' => 'Laptop', 'tax' => true]);
    $spend(['amount_cents' => 999, 'description' => 'Eis', 'tax' => false]);
    $spend(['amount_cents' => 500, 'description' => 'Fachbuch', 'tax' => true, 'spent_on' => '2025-05-05']);
    $event = $c->post('/api/calendar/events', ['title' => 'Kinderarzt', 'date' => '2026-12-14', 'time' => '09:00', 'profile_ids' => [$kid], 'tax' => true])->data();

    $t = tax_entries($c);
    $names = array_keys($t);
    sort($names);
    same(['Haftpflicht', 'Hustensaft Apotheke', 'Kinderarzt', 'Laptop', 'Pendelkosten'], $names);
    same([120000, 0, 'werbung', true], [$t['Pendelkosten']['cents'], $t['Pendelkosten']['planned_cents'], $t['Pendelkosten']['kind'], $t['Pendelkosten']['kind_auto']]);
    same([(string) $a => 3001, (string) $b => 3000], $t['Haftpflicht']['persons'], 'Abbuchung im November, auf die Eltern');
    same([(string) $kid => 3000], $t['Hustensaft Apotheke']['persons']);
    same([(string) $a => 40000, (string) $b => 40000], $t['Laptop']['persons'], 'ohne „Für“ gleich auf die Eltern');
    same([null, 'belastung', [(string) $kid => 0]], [$t['Kinderarzt']['cents'], $t['Kinderarzt']['kind'], $t['Kinderarzt']['persons']]);
    same(null, $t['Laptop']['kind'], 'bitte zuordnen');
    same(['Fachbuch', 'Pendelkosten'], array_values(array_intersect(['Fachbuch', 'Pendelkosten', 'Laptop'], array_keys(tax_entries($c, 2025)))));
    same(120000, tax_entries($c, 2027)['Pendelkosten']['planned_cents'], 'nächstes Jahr ist alles geplant');
    // „Monatlich umgelegt“ ändert die Steuerbeträge nicht
    same(6001, array_column($c->get('/api/planning?year=2026&spread=1')->data()['tax'], 'cents', 'name')['Haftpflicht']);

    // Steuerart von Hand, danach wieder der Vorschlag
    $kind = fn (array $x) => $c->put('/api/planning/tax', $x)->status;
    same(200, $kind(['source' => 'expense', 'id' => $laptop['id'], 'kind' => 'werbung']));
    same(200, $kind(['source' => 'event', 'id' => $event['id'], 'kind' => 'werbung']));
    same(200, $kind(['source' => 'item', 'id' => $pendel['id'], 'kind' => 'sonder']));
    $t = tax_entries($c);
    same(['werbung', 'werbung', 'sonder'], [$t['Laptop']['kind'], $t['Kinderarzt']['kind'], $t['Pendelkosten']['kind']]);
    same(false, $t['Laptop']['kind_auto']);
    same(200, $kind(['source' => 'item', 'id' => $pendel['id'], 'kind' => null]));
    same('werbung', tax_entries($c)['Pendelkosten']['kind']);
    same(400, $kind(['source' => 'item', 'id' => $pendel['id'], 'kind' => 'quatsch']));
    same(400, $kind(['source' => 'profiles', 'id' => 1, 'kind' => 'werbung']));
    same(404, $kind(['source' => 'expense', 'id' => 9999, 'kind' => 'werbung']));

    // Ältere App ohne Feld tax: Haken bleibt; mit false verschwindet der Posten
    $body = ['name' => 'Pendelkosten', 'category' => 'Divers', 'split' => 'person', 'amounts' => [$a => 5000]];
    same(true, $c->patch("/api/planning/items/{$pendel['id']}", $body)->data()['tax']);
    $c->patch("/api/planning/items/{$pendel['id']}", $body + ['tax' => false]);
    check(!isset(tax_entries($c)['Pendelkosten']), 'ohne Haken nicht in der Liste');
    // Einnahmen und der Posten der erfassten Ausgaben bekommen keinen Haken (sonst doppelt)
    same(false, $item(['name' => 'Alle Ausgaben', 'split' => 'ausgaben', 'tax' => true])['tax']);
    same(false, $item(['name' => 'Kindergeld', 'kind' => 'income', 'tax' => true])['tax']);
}

function test_tax_columns_added_to_old_database(): void
{
    $pdo = Familie\Db::connect(':memory:');
    Familie\Db::init($pdo);
    $pdo->exec("INSERT INTO plan_items (name) VALUES ('Miete')");
    foreach (['plan_items' => ['tax', 'tax_kind'], 'expenses' => ['tax_kind'], 'event_tax' => ['tax_kind']] as $t => $cols) {
        foreach ($cols as $col) {
            $pdo->exec("ALTER TABLE $t DROP COLUMN $col");
        }
    }
    Familie\Db::init($pdo);
    same(['Miete', 0, null], array_values($pdo->query('SELECT name, tax, tax_kind FROM plan_items')->fetch()));
    $pdo->query('SELECT tax_kind FROM expenses');
    $pdo->query('SELECT tax_kind FROM event_tax');
}
