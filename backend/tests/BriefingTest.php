<?php
declare(strict_types=1);

// Morgen-Briefing: je Elternteil ein-/ausschaltbar, Uhrzeit wählbar, Termine von heute mit „Mitnehmen“

/** @return array{Clock,Familie\App,Client} Elternteil mit Handy, 15.12.2026 (Dienstag) 05:00 Uhr */
function briefing_setup(string $phone = 'https://push.example/anika'): array
{
    $clock = new Clock(strtotime('2026-12-15 05:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    $key = fake_phone($c, $phone);
    return [$clock, $app, $c, $key];
}

function briefing_tick(Familie\App $app, Clock $clock, string $at): int
{
    $clock->now = strtotime("$at Europe/Berlin");
    return client($app)->get('/api/reminders/tick')->data()['sent'];
}

function test_briefing_settings_default_off_and_validated(): void
{
    $c = client()->asParent();
    same(['enabled' => false, 'time' => '07:00', 'phones' => 0], $c->get('/api/briefing/settings')->data());
    same(['enabled' => true, 'time' => '06:15', 'phones' => 0], $c->put('/api/briefing/settings', ['enabled' => true, 'time' => '06:15'])->data());
    foreach ([['enabled' => true, 'time' => '24:00'], ['enabled' => true, 'time' => "06:15\n"], ['enabled' => 'ja', 'time' => '06:15'], []] as $bad) {
        same(400, $c->put('/api/briefing/settings', $bad)->status);
    }
}

function test_briefing_only_for_parents(): void
{
    foreach ([client()->asChild(), client()->asKitchen()] as $c) {
        check($c->get('/api/briefing')->status >= 401, 'Briefing');
        check($c->put('/api/briefing/settings', ['enabled' => true, 'time' => '06:15'])->status >= 401, 'Einstellung');
        check($c->post('/api/briefing/send')->status >= 401, 'Senden');
    }
}

function test_briefing_sent_once_a_day_with_bring_list(): void
{
    [$clock, $app, $c, $phone] = briefing_setup();
    $c->post('/api/calendar/events', ['title' => 'Turnen', 'date' => '2026-12-15', 'time' => '15:00', 'end_time' => '16:00',
        'profile_ids' => [$c->profile('child')['id']]]);
    $c->post('/api/calendar/events', ['title' => 'Nur morgen', 'date' => '2026-12-16', 'time' => '10:00']);
    $e = reminder_event($c, 'Turnen');
    $c->put("/api/calendar/{$e['id']}/note", ['bring' => 'Turnschuhe']);
    $c->put('/api/briefing/settings', ['enabled' => true, 'time' => '06:30']);
    $GLOBALS['push_sent'] = [];
    same(0, briefing_tick($app, $clock, '2026-12-15 06:29:59'), 'zu früh');
    same(1, briefing_tick($app, $clock, '2026-12-15 06:30:10'));
    same(0, briefing_tick($app, $clock, '2026-12-15 06:31:10'), 'nur einmal');
    same(1, count($GLOBALS['push_sent']), 'nur an den Elternteil, der es eingeschaltet hat');
    $msg = decrypt_push($phone, $GLOBALS['push_sent'][0]['body']);
    check(str_starts_with($msg['title'], '☀️ Guten Morgen, '), $msg['title']);
    check(str_starts_with($msg['body'], "MITNEHMEN:\n🎒 Turnschuhe (Turnen)\n"), $msg['body']);
    check(str_contains($msg['body'], '15:00–16:00 Turnen · ' . $c->get('/api/profiles')->data()[2]['name']), $msg['body']);
    check(!str_contains($msg['body'], 'Nur morgen'), $msg['body']);
    same('/#briefing', $msg['url']);
    same(1, briefing_tick($app, $clock, '2026-12-16 06:30:10'), 'am nächsten Tag wieder');
}

function test_briefing_late_retry_and_switch_off(): void
{
    [$clock, $app, $c] = briefing_setup();
    $c->put('/api/briefing/settings', ['enabled' => true, 'time' => '06:30']);
    $GLOBALS['push_status'] = 503;
    try {
        same(0, briefing_tick($app, $clock, '2026-12-15 06:30:00'), 'Push-Dienst gestört');
    } finally {
        unset($GLOBALS['push_status']);
    }
    same(1, briefing_tick($app, $clock, '2026-12-15 09:30:00'), 'bis 3 Stunden später nachgeholt');
    same(0, briefing_tick($app, $clock, '2026-12-16 09:31:00'), 'danach nicht mehr');
    client($app)->asParent()->put('/api/briefing/settings', ['enabled' => false, 'time' => '06:30']);
    same(0, briefing_tick($app, $clock, '2026-12-17 06:30:00'), 'ausgeschaltet');
}

function test_briefing_time_already_past_starts_tomorrow(): void
{
    [$clock, $app, $c] = briefing_setup();
    $c->put('/api/briefing/settings', ['enabled' => true, 'time' => '04:30']);
    same(0, briefing_tick($app, $clock, '2026-12-15 05:01:00'));
    same(1, briefing_tick($app, $clock, '2026-12-16 04:30:00'));
}

function test_briefing_view_and_send_now(): void
{
    [, , $c, $phone] = briefing_setup();
    $c->post('/api/calendar/events', ['title' => 'Kinderarzt', 'date' => '2026-12-14', 'extra_days' => 2]);
    $b = $c->get('/api/briefing')->data();
    same('2026-12-15', $b['date']);
    $doc = array_values(array_filter($b['events'], fn ($e) => $e['title'] === 'Kinderarzt'))[0];
    same('ganztags', $doc['time']);
    $GLOBALS['push_sent'] = [];
    same(1, $c->post('/api/briefing/send')->data()['sent']);
    same('briefing', decrypt_push($phone, $GLOBALS['push_sent'][0]['body'])['tag']);
}

function test_briefing_payload_empty_long_and_bring_from_description(): void
{
    $tz = new DateTimeZone('Europe/Berlin');
    $day = new DateTimeImmutable('2026-12-15', $tz);
    $free = Familie\Briefing::payload([], 'Anika', $day)['body'];
    check((bool) preg_match('/^Für heute ist nichts geplant\.\n.{10,}$/u', $free), $free);
    check($free !== Familie\Briefing::payload([], 'Anika', $day->modify('+1 day'))['body'], 'jeden Tag eine andere Botschaft');
    $event = fn (string $title) => new Familie\Event('x', $title, $day->setTime(9, 0), $day->setTime(10, 0), description: "Raum 3\nKarte mitnehmen");
    $briefing = new Familie\Briefing(new_app()->pdo, $tz);
    $items = $briefing->items([$event('Arzt')], [], [], $day);
    same('Karte mitnehmen', $items[0]['bring']);
    $body = Familie\Briefing::payload($briefing->items(array_fill(0, 40, $event(str_repeat('ä', 120))), [], [], $day), 'Anika', $day)['body'];
    check(strlen($body) < 2600 && mb_check_encoding($body, 'UTF-8'), 'passt in eine Push-Mitteilung');
}
