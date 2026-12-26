<?php
declare(strict_types=1);

// Küchen-Display: Familienkalender und Listen ohne Profil, Budget nur kurz nach Eltern-PIN.

function test_kitchen_setup_needs_parent_pin(): void
{
    $c = client()->login();
    $parent = $c->profile('parent');
    $r = $c->post('/api/auth/kitchen', ['profile_id' => $parent['id'], 'pin' => '0000']);
    same(401, $r->status);
    same(403, $c->post('/api/auth/kitchen', ['profile_id' => $c->profile('child')['id']])->status);
    same(false, $c->get('/api/auth/me')->data()['kitchen']);

    $me = client()->asKitchen()->get('/api/auth/me')->data();
    same(true, $me['kitchen']);
    same(null, $me['profile']);
    same(false, $me['parent_unlocked']);
}

function test_kitchen_shows_family_week(): void
{
    $c = client()->asKitchen();
    // Montag der laufenden Woche (Testtag ist Donnerstag, 10.12.2026)
    $r = $c->get('/api/calendar?from=2026-12-07&days=7');
    same(200, $r->status);
    $events = $r->data();
    check($events !== [], 'Termine erwartet');
    same('2026-12-07', substr($events[0]['start'], 0, 10), 'ab Montag');
    foreach ($events as $e) {
        same('familie', $e['calendar'], 'keine privaten Termine an der Küchenwand');
        check(array_key_exists('location', $e) && array_key_exists('bring', $e));
        check($e['start'] < '2026-12-14', 'nur diese Woche');
    }
    same(401, $c->put('/api/calendar/' . rawurlencode($events[0]['id']) . '/note', ['note' => 'x'])->status, 'Notizen nur mit PIN');
}

function test_calendar_from_validation(): void
{
    $c = client()->asParent();
    same(400, $c->get('/api/calendar?from=2026-02-30')->status);
    same(400, $c->get('/api/calendar?from=morgen')->status);
    // Monat und Jahr sind frei wählbar: 10 Jahre vor und zurück (heute: 10.12.2026)
    same(200, $c->get('/api/calendar?from=2036-12-31&days=31')->status);
    same(200, $c->get('/api/calendar?from=2015-12-28&days=31')->status);
    same(400, $c->get('/api/calendar?from=2039-01-01')->status, 'zu weit weg');
}

function test_kitchen_can_fill_lists(): void
{
    $c = client()->asKitchen();
    $item = $c->post('/api/shopping', ['title' => 'Eier'])->data();
    same('Küche', $item['added_by']);
    $lists = $c->get('/api/lists')->data();
    same(201, $c->post("/api/lists/{$lists[1]['id']}/items", ['title' => 'Mütze'])->status);
    same(200, $c->post("/api/lists/{$lists[1]['id']}/reset")->status);
}

function test_kitchen_budget_needs_pin_and_relocks(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $c = client(new_app($clock))->asKitchen();
    same(401, $c->get('/api/budget')->status);

    $parent = $c->profile('parent');
    // "angemeldet bleiben" gibt es am Küchen-Display nicht
    $r = $c->post('/api/auth/profile', ['profile_id' => $parent['id'], 'pin' => TEST_PIN, 'remember' => true]);
    same(200, $r->status);
    $me = $c->get('/api/auth/me')->data();
    same(true, $me['kitchen']);
    same(true, $me['parent_unlocked']);
    same($clock->now + 120, $me['locks_at']);
    same(120, $me['locks_in']);
    same(200, $c->get('/api/budget')->status);
    same('Elternteil 1', $c->post('/api/shopping', ['title' => 'Kaffee'])->data()['added_by']);

    $clock->now += 90;
    same(200, $c->get('/api/budget')->status, 'Nutzung hält offen');
    $clock->now += 121;
    $r = $c->get('/api/budget');
    same(401, $r->status, 'nach 2 Minuten ohne Nutzung gesperrt');
    same('pin_required', $r->data()['code']);
    // Küche funktioniert weiter
    same(200, $c->get('/api/calendar')->status);
    same('Küche', $c->post('/api/shopping', ['title' => 'Tee'])->data()['added_by']);
}

function test_kitchen_lock_returns_to_kitchen(): void
{
    $c = client()->asKitchen();
    $c->post('/api/auth/profile', ['profile_id' => $c->profile('parent')['id'], 'pin' => TEST_PIN]);
    $me = $c->post('/api/auth/lock')->data();
    same(null, $me['profile']);
    same(true, $me['kitchen']);
    same(401, $c->get('/api/budget')->status);
}

function test_kitchen_has_no_child_profiles(): void
{
    $c = client()->asKitchen();
    same(409, $c->post('/api/auth/profile', ['profile_id' => $c->profile('child')['id']])->status);
}

function test_stop_kitchen_needs_pin(): void
{
    $c = client()->asKitchen();
    same(401, $c->delete('/api/auth/kitchen')->status);
    $c->post('/api/auth/profile', ['profile_id' => $c->profile('parent')['id'], 'pin' => TEST_PIN]);
    $me = $c->delete('/api/auth/kitchen')->data();
    same(false, $me['kitchen']);
    same(null, $me['profile']);
    same(401, $c->get('/api/lists')->status);
    same(409, client()->asParent()->delete('/api/auth/kitchen')->status);
}

function test_kitchen_planning_needs_pin_and_relocks(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $c = client(new_app($clock))->asKitchen();
    same(401, $c->get('/api/planning?year=2026')->status, 'Budgetplanung an der Küche nur nach PIN');
    same(401, $c->get('/api/planning/exports')->status);
    $c->post('/api/auth/profile', ['profile_id' => $c->profile('parent')['id'], 'pin' => TEST_PIN]);
    same(200, $c->get('/api/planning?year=2026')->status);
    same(200, $c->get('/api/planning/payslips?year=2026')->status);
    same(200, $c->get('/api/planning/exports')->status);
    $clock->now += 121;
    same(401, $c->get('/api/planning?year=2026')->status, 'nach 2 Minuten gesperrt');
}
