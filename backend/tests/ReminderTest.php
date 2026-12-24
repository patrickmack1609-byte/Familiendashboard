<?php
declare(strict_types=1);

// Push-Erinnerungen vor Terminen (je Elternteil, eigene Vorlaufzeit, „Mitnehmen“ groß in der Mitteilung)

function reminder_event(Client $c, string $title): array
{
    return array_values(array_filter($c->get('/api/calendar?from=2026-12-14')->data(), fn ($e) => $e['title'] === $title))[0];
}

function test_reminder_set_shows_in_calendar_and_clears(): void
{
    $c = client()->asParent();
    $c->post('/api/calendar/events', ['title' => 'Kinderarzt', 'date' => '2026-12-15', 'time' => '09:30']);
    $e = reminder_event($c, 'Kinderarzt');
    same(null, $e['reminder']);
    $r = $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 45, 'start' => $e['start'], 'all_day' => false, 'title' => 'Kinderarzt']);
    same(200, $r->status);
    same(45, reminder_event($c, 'Kinderarzt')['reminder']);
    $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => null]);
    same(null, reminder_event($c, 'Kinderarzt')['reminder']);
    same(400, $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 'bald'])->status);
}

function test_reminder_only_for_parents(): void
{
    $c = client()->asChild();
    same(403, $c->put('/api/calendar/app-1/reminder', ['minutes' => 10, 'start' => '2026-12-15T09:00:00+01:00'])->status);
}

function test_reminder_push_with_bring_at_due_time(): void
{
    $clock = new Clock(strtotime('2026-12-15 07:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    $phone = fake_phone($c, 'https://push.example/handy');
    $c->post('/api/calendar/events', ['title' => 'Musikschule', 'date' => '2026-12-15', 'time' => '15:00']);
    $e = reminder_event($c, 'Musikschule');
    $c->put("/api/calendar/{$e['id']}/note", ['bring' => 'Notenheft', 'note' => '', 'pickup' => '']);
    $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 30, 'start' => $e['start'], 'all_day' => false,
        'title' => 'Musikschule', 'location' => 'Musikschule Nord']);

    $GLOBALS['push_sent'] = [];
    $clock->now = strtotime('2026-12-15 14:20:00 Europe/Berlin');
    same(0, $c->get('/api/reminders/tick')->data()['sent'], 'zu früh');
    $clock->now = strtotime('2026-12-15 14:31:00 Europe/Berlin');
    same(1, client($app)->get('/api/reminders/tick')->data()['sent'], 'auch ohne Anmeldung (Küche/Pi)');
    same(1, count($GLOBALS['push_sent']));
    $msg = decrypt_push($phone, $GLOBALS['push_sent'][0]['body']);
    same('🎒 Musikschule in 29 Min', $msg['title']);
    check(str_starts_with($msg['body'], "MITNEHMEN: Notenheft\n15:00 Uhr · Musikschule Nord"), $msg['body']);
    same(true, $msg['require_interaction']);
    check(str_contains($msg['url'], 'erinnerung='), $msg['url']);
    same(0, $c->get('/api/reminders/tick')->data()['sent'], 'nur einmal');

    // große Anzeige nach Antippen (Eltern-Sitzung ist nach der Wartezeit abgelaufen)
    $c = client($app)->asParent();
    $big = $c->get('/api/reminders/' . rawurlencode($e['id']))->data();
    same('Notenheft', $big['bring']);
    same('Musikschule Nord', $big['location']);
}

function test_reminder_resent_when_event_moves(): void
{
    $clock = new Clock(strtotime('2026-12-15 08:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    fake_phone($c, 'https://push.example/turnen');
    $c->post('/api/calendar/events', ['title' => 'Turnen', 'date' => '2026-12-15', 'time' => '09:00']);
    $e = reminder_event($c, 'Turnen');
    $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 120, 'start' => $e['start'], 'all_day' => false, 'title' => 'Turnen']);
    same(1, $c->get('/api/reminders/tick')->data()['sent']);
    $id = $e['id'];
    $c->patch("/api/calendar/events/$id", ['title' => 'Turnen', 'date' => '2026-12-16', 'time' => '09:00']);
    reminder_event($c, 'Turnen');   // Kalender abrufen gleicht die Erinnerungen ab
    $clock->now = strtotime('2026-12-16 07:30:00 Europe/Berlin');
    same(1, $c->get('/api/reminders/tick')->data()['sent'], 'nach Verschieben erneut');
}

function test_reminder_all_day_from_seven(): void
{
    $clock = new Clock(strtotime('2026-12-15 06:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    fake_phone($c, 'https://push.example/wandertag');
    $c->post('/api/calendar/events', ['title' => 'Wandertag', 'date' => '2026-12-16']);
    $e = reminder_event($c, 'Wandertag');
    $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 1440, 'start' => $e['start'], 'all_day' => true, 'title' => 'Wandertag']);
    same(0, $c->get('/api/reminders/tick')->data()['sent']);
    $clock->now = strtotime('2026-12-15 07:01:00 Europe/Berlin');
    same(1, $c->get('/api/reminders/tick')->data()['sent'], 'Vortag ab 07:00');
}

function test_reminder_deleted_with_event(): void
{
    $c = client()->asParent();
    $c->post('/api/calendar/events', ['title' => 'Elterngespräch', 'date' => '2026-12-15', 'time' => '16:00']);
    $e = reminder_event($c, 'Elterngespräch');
    $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 15, 'start' => $e['start'], 'all_day' => false, 'title' => 'x']);
    $c->delete('/api/calendar/events/' . $e['id']);
    same(404, $c->get('/api/reminders/' . rawurlencode($e['id']))->status);
}

function test_reminder_retried_until_a_phone_got_it(): void
{
    $clock = new Clock(strtotime('2026-12-15 08:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    $c->post('/api/calendar/events', ['title' => 'Zahnarzt', 'date' => '2026-12-15', 'time' => '09:00']);
    $e = reminder_event($c, 'Zahnarzt');
    $c->put("/api/calendar/{$e['id']}/reminder", ['minutes' => 60, 'start' => $e['start'], 'all_day' => false, 'title' => 'Zahnarzt']);
    same(0, $c->get('/api/reminders/tick')->data()['sent'], 'noch kein Handy angemeldet');

    fake_phone($c, 'https://push.example/zahnarzt');
    $GLOBALS['push_status'] = 503;
    try {
        same(0, $c->get('/api/reminders/tick')->data()['sent'], 'Push-Dienst gestört');
    } finally {
        unset($GLOBALS['push_status']);
    }
    same(1, $c->get('/api/reminders/tick')->data()['sent'], 'danach zugestellt');
    same(0, $c->get('/api/reminders/tick')->data()['sent'], 'nur einmal');
}
