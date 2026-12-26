<?php

declare(strict_types=1);

// Handy-Widget (Android): Eltern koppeln ein Gerät, das Widget liest mit seinem Schlüssel nur die Woche.

function test_widget_pairing_and_week(): void
{
    $app = new_app();   // „heute“ = Donnerstag, 10.12.2026
    $c = client($app)->asParent();
    $me = $c->profile('parent');
    same(201, $c->post('/api/birthdays', ['name' => 'Oma Gerda', 'day' => 12, 'month' => 12, 'year' => 1956])->status);
    same(200, $c->put('/api/homeoffice', ['day' => '2026-12-11', 'profile_id' => $me['id'], 'on' => true])->status);
    $r = $c->post('/api/calendar/events', ['title' => 'Elternabend', 'date' => '2026-12-14', 'time' => '19:30', 'end_time' => '21:00',
        'location' => 'Kita', 'profile_ids' => [$me['id']]]);
    same(201, $r->status, $r->body);

    $pair = $c->post('/api/widget/tokens', ['name' => 'Pixel']);
    same(201, $pair->status, $pair->body);
    $token = $pair->data()['token'];
    check((bool) preg_match('/^[a-f0-9]{64}$/', $token), 'Schlüssel');
    same([['id' => $pair->data()['id'], 'name' => 'Pixel', 'last_used_at' => null]],
        array_map(fn ($w) => ['id' => $w['id'], 'name' => $w['name'], 'last_used_at' => $w['last_used_at']], $c->get('/api/widget/tokens')->data()));

    // Das Widget hat kein Cookie, nur seinen Schlüssel
    $w = client($app);
    same(401, $w->get('/api/widget/week')->status, 'ohne Schlüssel');
    same(401, $w->get('/api/widget/week', ['X-Widget-Token' => str_repeat('a', 64)])->status, 'falscher Schlüssel');
    $week = $w->get('/api/widget/week', ['X-Widget-Token' => $token]);
    same(200, $week->status, $week->body);
    $data = $week->data();
    same($me['name'], $data['profile']);
    same(7, count($data['days']));
    same(['Heute', 'Morgen', 'Samstag'], array_map(fn ($d) => $d['label'], array_slice($data['days'], 0, 3)));
    same('10.12.', $data['days'][0]['date_label']);
    same([$me['name']], $data['days'][1]['homeoffice'], 'Homeoffice am Freitag');
    same(true, $data['days'][2]['weekend']);
    $bday = array_values(array_filter($data['days'][2]['events'], fn ($e) => $e['birthday']));
    same('Geburtstag Oma Gerda', $bday[0]['title'] ?? null);
    same('ganztags', $bday[0]['time']);
    $evening = array_values(array_filter($data['days'][4]['events'], fn ($e) => $e['title'] === 'Elternabend'));
    same('19:30–21:00', $evening[0]['time'] ?? null, json_encode($data['days'][4]));
    same('Kita', $evening[0]['location']);
    same([$me['name']], $evening[0]['who']);
    check($c->get('/api/widget/tokens')->data()[0]['last_used_at'] !== null, 'zuletzt benutzt');
    same(401, $w->get('/api/calendar?days=7')->status, 'Schlüssel öffnet sonst nichts');

    // Andere Woche (Pfeile im Widget): Montag, 14.12. bis Sonntag, 20.12.
    $next = $w->get('/api/widget/week?from=2026-12-14', ['X-Widget-Token' => $token])->data();
    same('2026-12-14', $next['from']);
    same(['Montag', '14.12.'], [$next['days'][0]['label'], $next['days'][0]['date_label']]);
    check(in_array('Elternabend', array_column($next['days'][0]['events'], 'title'), true), 'Elternabend am Montag');
    same(400, $w->get('/api/widget/week?from=14.12.2026', ['X-Widget-Token' => $token])->status);
    same(400, $w->get('/api/widget/week?from=2029-01-01', ['X-Widget-Token' => $token])->status, 'zu weit weg');

    // Kinder dürfen nicht koppeln, Entfernen sperrt das Widget aus
    same(403, client($app)->asChild()->post('/api/widget/tokens', [])->status);
    same(200, $c->delete('/api/widget/tokens/' . $pair->data()['id'])->status);
    same(401, $w->get('/api/widget/week', ['X-Widget-Token' => $token])->status, 'nach dem Entfernen');
    same(404, $c->delete('/api/widget/tokens/' . $pair->data()['id'])->status);
}

function test_widget_shows_multi_day_events_every_day(): void
{
    $app = new_app();   // „heute“ = Donnerstag, 10.12.2026
    $c = client($app)->asParent();
    $c->post('/api/calendar/events', ['title' => 'Ferien', 'date' => '2026-11-20', 'extra_days' => 21]);   // bis 11.12.
    $c->post('/api/calendar/events', ['title' => 'Messe', 'date' => '2026-12-11', 'time' => '09:00', 'end_time' => '16:00', 'extra_days' => 2]);
    $token = $c->post('/api/widget/tokens', ['name' => 'Pixel'])->data()['token'];
    $days = client($app)->get('/api/widget/week', ['X-Widget-Token' => $token])->data()['days'];
    $times = fn (string $title) => array_map(fn ($d) => array_column($d['events'], 'time', 'title')[$title] ?? null, array_slice($days, 0, 5));
    same(['ganztags', 'ganztags', null, null, null], $times('Ferien'));
    same([null, 'ab 09:00', 'ganztags', 'bis 16:00', null], $times('Messe'));
}
