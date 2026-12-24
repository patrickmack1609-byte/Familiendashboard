<?php

declare(strict_types=1);

// Geburtstage: jedes Jahr, ganze Familie, mit 🎂 und Alter

function bday_find(array $events, string $name): ?array
{
    foreach ($events as $e) {
        if (($e['birthday']['name'] ?? null) === $name) {
            return $e;
        }
    }
    return null;
}

function test_birthday_yearly_for_whole_family(): void
{
    $app = new_app();
    $c = client($app)->asParent();
    $r = $c->post('/api/birthdays', ['name' => 'Oma Gerda', 'day' => 15, 'month' => 12, 'year' => 1956]);
    same(201, $r->status, $r->body);
    $id = $r->data()['id'];
    same(null, $c->post('/api/birthdays', ['name' => 'Tante Uschi', 'day' => 3, 'month' => 1])->data()['year']);

    $week = $c->get('/api/calendar?from=2026-12-14&days=7')->data();
    $e = bday_find($week, 'Oma Gerda');
    check($e !== null, 'Geburtstag in der Woche');
    same("bday-$id-2026", $e['id']);
    same('Geburtstag Oma Gerda', $e['title']);
    same('🎂', $e['image']);
    same(true, $e['all_day']);
    same([], $e['profile_ids'], 'ganze Familie');
    same(70, $e['birthday']['age']);
    same('2026-12-15', substr($e['start'], 0, 10));
    same($e, $week[array_search($e, $week, true)]);
    check(array_search($e, $week, true) <= 2, 'ganztägig vor den Terminen des Tages');

    // nächstes Jahr wieder, ein Jahr älter; Jahreswechsel im Zeitraum
    $next = $c->get('/api/calendar?from=2027-12-13&days=7')->data();
    same(71, bday_find($next, 'Oma Gerda')['birthday']['age']);
    $jan = $c->get('/api/calendar?from=2026-12-28&days=10')->data();
    $u = bday_find($jan, 'Tante Uschi');
    same('2027-01-03', substr($u['start'], 0, 10));
    same(null, $u['birthday']['age'], 'ohne Geburtsjahr kein Alter');

    // Küche und Kinder sehen ihn auch
    $k = client($app)->asKitchen()->get('/api/calendar?from=2026-12-14&days=7')->data();
    check(bday_find($k, 'Oma Gerda') !== null, 'Küche');
    $kid = client($app)->asChild()->get('/api/calendar?from=2026-12-14&days=7')->data();
    $found = array_values(array_filter($kid, fn ($x) => ($x['birthday']['name'] ?? '') === 'Oma Gerda'));
    same('🎂', $found[0]['image'] ?? null, 'Kinder sehen den Geburtstag');

    // Geburtstagskalender an der Küche: lesen ohne PIN, ändern nur Eltern
    $kitchen = client($app)->asKitchen();
    same(2, count($kitchen->get('/api/birthdays')->data()));
    same(401, $kitchen->post('/api/birthdays', ['name' => 'X', 'day' => 1, 'month' => 1])->status);
    same(403, client($app)->asChild()->get('/api/birthdays')->status);

    // ändern und löschen
    same('Oma Gerda M.', $c->patch("/api/birthdays/$id", ['name' => 'Oma Gerda M.', 'day' => 16, 'month' => 12, 'year' => 1956])->data()['name']);
    same('2026-12-16', substr(bday_find($c->get('/api/calendar?from=2026-12-14&days=7')->data(), 'Oma Gerda M.')['start'], 0, 10));
    same(2, count($c->get('/api/birthdays')->data()));
    same(200, $c->delete("/api/birthdays/$id")->status);
    same(null, bday_find($c->get('/api/calendar?from=2026-12-14&days=7')->data(), 'Oma Gerda M.'));
    same(404, $c->delete("/api/birthdays/$id")->status);
}

function test_birthday_rules(): void
{
    $c = client()->asParent();
    same(400, $c->post('/api/birthdays', ['name' => '', 'day' => 1, 'month' => 1])->status);
    same(400, $c->post('/api/birthdays', ['name' => 'X', 'day' => 31, 'month' => 4])->status);
    same(400, $c->post('/api/birthdays', ['name' => 'X', 'day' => 1, 'month' => 1, 'year' => 2099])->status);
    same(400, $c->post('/api/birthdays', ['name' => 'X', 'day' => 29, 'month' => 2, 'year' => 2023])->status, 'kein 29.02.2023');
    // 29. Februar: in Nicht-Schaltjahren am 28.
    same(201, $c->post('/api/birthdays', ['name' => 'Schaltjahr', 'day' => 29, 'month' => 2, 'year' => 2024])->status);
    $feb = $c->get('/api/calendar?from=2027-02-22&days=7')->data();
    same('2027-02-28', substr(bday_find($feb, 'Schaltjahr')['start'], 0, 10));

    same(403, client()->asChild()->post('/api/birthdays', ['name' => 'Y', 'day' => 1, 'month' => 1])->status, 'Kinder nicht');
    same(401, client()->asKitchen()->post('/api/birthdays', ['name' => 'Y', 'day' => 1, 'month' => 1])->status, 'Küche nur mit PIN');
}
