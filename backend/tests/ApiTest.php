<?php
declare(strict_types=1);

// Dieselben Fälle wie in der früheren Python-Version, dazu die Anmeldung.

use Familie\Images;

function test_health(): void
{
    same(['status' => 'ok'], client()->get('/api/health')->data());
}

function test_profiles_need_device_login(): void
{
    $r = client()->get('/api/profiles');
    same(401, $r->status);
    same('login_required', $r->data()['code']);
}

function test_profiles_seeded(): void
{
    $roles = array_column(client()->login()->get('/api/profiles')->data(), 'role');
    sort($roles);
    same(['child', 'child', 'parent', 'parent'], $roles);
}

function test_profiles_hide_pin_hash(): void
{
    foreach (client()->login()->get('/api/profiles')->data() as $p) {
        same(['id', 'name', 'role', 'avatar', 'color', 'photo'], array_keys($p));
    }
}

function test_calendar_needs_profile(): void
{
    same(401, client()->get('/api/calendar')->status);
    $r = client()->login()->get('/api/calendar');
    same(401, $r->status);
    same('profile_required', $r->data()['code']);
}

function test_child_calendar_is_reduced(): void
{
    $events = client()->asChild()->get('/api/calendar')->data();
    check($events !== [], 'Demo-Kalender sollte Termine liefern');
    foreach ($events as $e) {
        same(['id', 'title', 'image', 'start', 'all_day', 'sleeps'], array_keys($e));
        check($e['sleeps'] >= 0);
    }
}

function test_child_does_not_see_private_events(): void
{
    $titles = array_column(client()->asChild()->get('/api/calendar')->data(), 'title');
    check(!in_array('Zahnarzt', $titles, true));
}

function test_child_sleeps_counts_days(): void
{
    $events = client()->asChild()->get('/api/calendar')->data();
    $first = array_values(array_filter($events, fn ($e) => $e['title'] === 'Kindergeburtstag'))[0];
    same(4, $first['sleeps']);
    same('2026-12-14T14:00:00+01:00', $first['start']);
}

function test_parent_calendar_has_details_and_notes(): void
{
    $c = client()->asParent();
    $target = $c->get('/api/calendar')->data()[0];
    check(array_key_exists('location', $target) && array_key_exists('description', $target));
    $r = $c->put('/api/calendar/' . rawurlencode($target['id']) . '/note', ['bring' => 'Turnbeutel', 'pickup' => 'Elternteil 2']);
    same(200, $r->status);
    foreach ($c->get('/api/calendar')->data() as $e) {
        if ($e['id'] === $target['id']) {
            same('Turnbeutel', $e['bring']);
            same('Elternteil 2', $e['pickup']);
        }
    }
}

function test_shopping_is_parent_only(): void
{
    same(403, client()->asChild()->get('/api/shopping')->status);
}

function test_shopping_flow(): void
{
    $c = client()->asParent();
    $item = $c->post('/api/shopping', ['title' => 'Milch', 'quantity' => '2'])->data();
    same('Milch', $item['title']);
    same(false, $item['done']);
    same('Elternteil 1', $item['added_by']);
    same(true, $c->patch("/api/shopping/{$item['id']}", ['done' => true])->data()['done']);
    same(['deleted' => 1], $c->delete('/api/shopping/done')->data());
    same([], $c->get('/api/shopping')->data());
}

function test_shopping_rejects_empty_title(): void
{
    same(400, client()->asParent()->post('/api/shopping', ['title' => '  '])->status);
}

function test_shopping_unknown_item(): void
{
    same(404, client()->asParent()->delete('/api/shopping/999')->status);
}

function test_budget_summary_and_warning(): void
{
    $c = client()->asParent();
    $find = fn () => array_values(array_filter($c->get('/api/budget?month=2026-12')->data()['categories'], fn ($x) => $x['name'] === 'Drogerie'))[0];
    $cat = $find();   // Limit 80 €
    $r = $c->post('/api/budget/expenses', ['category_id' => $cat['id'], 'amount_cents' => 6500, 'spent_on' => '2026-12-03']);
    same(201, $r->status);
    $cat = $find();
    same(6500, $cat['spent_cents']);
    same(true, $cat['warning']);
    same(0, $c->get('/api/budget?month=2027-01')->data()['total_spent_cents']);
    same(1, count($c->get('/api/budget/expenses?month=2026-12')->data()));
}

function test_budget_entries_per_category_and_delete(): void
{
    $c = client()->asParent();
    $cats = array_column($c->get('/api/budget?month=2026-12')->data()['categories'], 'id', 'name');
    $c->post('/api/budget/expenses', ['category_id' => $cats['Drogerie'], 'amount_cents' => 450, 'description' => 'Zahnpasta', 'spent_on' => '2026-12-02']);
    $c->post('/api/budget/expenses', ['category_id' => $cats['Drogerie'], 'amount_cents' => 1299, 'description' => 'Windeln', 'spent_on' => '2026-12-05']);
    $c->post('/api/budget/expenses', ['category_id' => $cats['Freizeit'], 'amount_cents' => 2000, 'spent_on' => '2026-12-04']);
    $c->post('/api/budget/expenses', ['category_id' => $cats['Drogerie'], 'amount_cents' => 300, 'spent_on' => '2026-11-30']);
    $list = $c->get("/api/budget/expenses?month=2026-12&category_id={$cats['Drogerie']}")->data();
    same(['Windeln', 'Zahnpasta'], array_column($list, 'description'), 'nur Drogerie im Dezember, neueste zuerst');
    same($c->profile('parent')['name'], $list[0]['created_by_name']);
    same(400, $c->get('/api/budget/expenses?category_id=abc')->status);
    same(['deleted' => (int) $list[0]['id']], $c->delete("/api/budget/expenses/{$list[0]['id']}")->data());
    same(404, $c->delete("/api/budget/expenses/{$list[0]['id']}")->status);
    same(1, count($c->get("/api/budget/expenses?month=2026-12&category_id={$cats['Drogerie']}")->data()));
    same(403, client()->asChild()->get('/api/budget/expenses')->status);
}

function test_budget_validation(): void
{
    $c = client()->asParent();
    same(400, $c->get('/api/budget?month=2026-13')->status);
    same(400, $c->post('/api/budget/expenses', ['category_id' => 1, 'amount_cents' => 0])->status);
    same(400, $c->post('/api/budget/expenses', ['category_id' => 1, 'amount_cents' => '12,50'])->status);
    same(400, $c->post('/api/budget/expenses', ['category_id' => 1, 'amount_cents' => 100, 'spent_on' => '2026-02-30'])->status);
    same(201, $c->post('/api/budget/categories', ['name' => 'Urlaub', 'monthly_limit_cents' => 20000])->status);
    same(409, $c->post('/api/budget/categories', ['name' => 'Urlaub', 'monthly_limit_cents' => 1])->status);
}

function test_budget_is_parent_only(): void
{
    same(403, client()->asChild()->get('/api/budget')->status);
}

function test_image_rules(): void
{
    same('🏫', Images::imageFor('Kita Sommerfest', Images::DEFAULT_RULES));
    same('📅', Images::imageFor('Etwas ganz anderes', Images::DEFAULT_RULES));
}

function test_unknown_route(): void
{
    $c = client();
    same(404, $c->get('/api/gibtsnicht')->status);
    same(405, $c->call('PUT', '/api/health', [])->status);
}

function test_profile_photo_only_for_logged_in_devices(): void
{
    $app = new_app();
    $dir = $app->config->photoDir();
    mkdir($dir, 0700, true);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    file_put_contents("$dir/kind.png", $png);
    $app->pdo->exec("UPDATE profiles SET photo = 'kind.png' WHERE role = 'child'");

    $c = client($app)->login();
    $url = $c->profile('child')['photo'];
    check(is_string($url) && str_starts_with($url, '/api/profiles/'), 'Foto-Adresse');
    $r = $c->get($url);
    same(200, $r->status);
    same('image/png', $r->headers['Content-Type']);
    same($png, $r->body);
    same(401, client($app)->get($url)->status, 'ohne Anmeldung kein Foto');
    same(null, $c->profile('parent')['photo']);
    same(404, $c->get('/api/profiles/' . $c->profile('parent')['id'] . '/photo')->status);

    // Gezeichneter Avatar als SVG, mit strenger Inhaltsrichtlinie
    file_put_contents("$dir/avatar.svg", '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 2"><circle cx="1" cy="1" r="1"/></svg>');
    $app->pdo->exec("UPDATE profiles SET photo = 'avatar.svg' WHERE role = 'parent'");
    $r = $c->get($c->profile('parent')['photo']);
    same('image/svg+xml', $r->headers['Content-Type']);
    check(str_contains($r->headers['Content-Security-Policy'], "default-src 'none'"), 'CSP für SVG');
}

function test_budget_categories_edit_limit_rename_delete(): void
{
    $c = client()->asParent();
    $cats = array_column($c->get('/api/budget/categories')->data(), null, 'name');
    $dro = $cats['Drogerie']['id'];
    $frei = $cats['Freizeit']['id'];
    $c->post('/api/budget/expenses', ['category_id' => $dro, 'amount_cents' => 450, 'spent_on' => '2026-12-02']);
    same(1, (int) array_column($c->get('/api/budget/categories')->data(), 'used', 'name')['Drogerie']);
    // Limit ändern und entfernen (null = kein Limit): ohne Limit keine Warnung
    same(9000, $c->patch("/api/budget/categories/$dro", ['monthly_limit_cents' => 9000])->data()['monthly_limit_cents']);
    same(0, $c->patch("/api/budget/categories/$dro", ['monthly_limit_cents' => null])->data()['monthly_limit_cents']);
    $sum = array_column($c->get('/api/budget?month=2026-12')->data()['categories'], null, 'name')['Drogerie'];
    same([0, false], [$sum['monthly_limit_cents'], $sum['warning']]);
    same(400, $c->patch("/api/budget/categories/$dro", ['monthly_limit_cents' => -5])->status);
    // Umbenennen, doppelte Namen abgelehnt
    same('Drogerie & Bad', $c->patch("/api/budget/categories/$dro", ['name' => 'Drogerie & Bad'])->data()['name']);
    same(409, $c->patch("/api/budget/categories/$dro", ['name' => 'Freizeit'])->status);
    // Löschen mit Einträgen nur mit Ziel; die Einträge bleiben erhalten
    same(409, $c->delete("/api/budget/categories/$dro")->status);
    same(['ok' => true, 'moved' => 1], $c->delete("/api/budget/categories/$dro?move_to=$frei")->data());
    same(1, count($c->get("/api/budget/expenses?month=2026-12&category_id=$frei")->data()));
    $leer = $c->post('/api/budget/categories', ['name' => 'Leer', 'monthly_limit_cents' => 0])->data()['id'];
    same(['ok' => true, 'moved' => 0], $c->delete("/api/budget/categories/$leer")->data());
    same(404, $c->delete("/api/budget/categories/$leer")->status);
    same(403, client()->asChild()->get('/api/budget/categories')->status);
}
