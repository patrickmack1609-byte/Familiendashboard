<?php
declare(strict_types=1);

// Google-Kalender „Familie“: lesen, anlegen, ändern, löschen über ein Dienstkonto.
// Google selbst wird durch einen kleinen Nachbau ersetzt, der prüft, was die App schickt.

use Familie\App;
use Familie\Config;

function google_key(): array
{
    static $key = null;
    if ($key === null) {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $pem);
        $key = ['pem' => $pem, 'public' => openssl_pkey_get_details($res)['key']];
    }
    return $key;
}

/** Nachbau der Google-Schnittstellen: Termine in $GLOBALS['g_events'], Aufrufe in $GLOBALS['g_calls']. */
function google_fake(string $method, string $url, array $headers, string $body): array
{
    $GLOBALS['g_calls'][] = [$method, $url, $body];
    if ($GLOBALS['g_down'] ?? false) {
        return [0, ''];
    }
    if ($url === 'https://oauth2.googleapis.com/token') {
        parse_str($body, $form);
        [$h, $c, $s] = explode('.', $form['assertion']);
        $dec = fn ($x) => base64_decode(strtr($x, '-_', '+/'));
        check(openssl_verify("$h.$c", $dec($s), google_key()['public'], OPENSSL_ALGO_SHA256) === 1, 'JWT richtig signiert');
        $claims = json_decode($dec($c), true);
        same('familie-app@test.iam.gserviceaccount.com', $claims['iss']);
        same('https://www.googleapis.com/auth/calendar.events', $claims['scope']);
        $GLOBALS['g_tokens'] = ($GLOBALS['g_tokens'] ?? 0) + 1;
        return [200, json_encode(['access_token' => 'tok', 'expires_in' => 3599])];
    }
    same('Bearer tok', $headers['Authorization']);
    $prefix = 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode('familie@group.calendar.google.com') . '/events';
    check(str_starts_with($url, $prefix), "Adresse $url");
    $rest = substr($url, strlen($prefix));
    [$path, $query] = array_pad(explode('?', $rest, 2), 2, '');
    parse_str($query, $q);
    $id = $path !== '' ? rawurldecode(substr($path, 1)) : null;
    $events = &$GLOBALS['g_events'];
    if ($method === 'GET' && $id === null) {
        same('true', $q['singleEvents']);
        $items = array_values(array_filter($events, fn ($e) => ($e['end']['dateTime'] ?? $e['end']['date'] . 'T00:00:00+01:00') > $q['timeMin']   // wie Google: timeMin zählt gegen das Ende
            && ($e['start']['dateTime'] ?? $e['start']['date'] . 'T00:00:00+01:00') < $q['timeMax']));
        return [200, json_encode(['items' => $items])];
    }
    if ($method === 'GET') {
        return isset($events[$id]) ? [200, json_encode($events[$id])] : [404, '{}'];
    }
    if ($method === 'POST') {
        $e = json_decode($body, true);
        $e['id'] = 'neu' . (count($events) + 1);
        $e = google_clean($e);
        $events[$e['id']] = $e;
        return [200, json_encode($e)];
    }
    if ($method === 'PATCH') {
        if (!isset($events[$id])) {
            return [404, '{}'];
        }
        $events[$id] = google_clean(array_replace($events[$id], json_decode($body, true)));
        return [200, json_encode($events[$id])];
    }
    if ($method === 'DELETE') {
        $found = false;
        foreach ($events as $k => $e) {
            if ($k === $id || ($e['recurringEventId'] ?? null) === $id) {
                unset($events[$k]);
                $found = true;
            }
        }
        return $found ? [204, ''] : [410, '{}'];
    }
    return [400, '{}'];
}

/** Wie Google: null-Felder fallen weg. */
function google_clean(array $e): array
{
    foreach (['start', 'end'] as $k) {
        $e[$k] = array_filter($e[$k], fn ($v) => $v !== null);
    }
    return $e;
}

function google_app(?Clock $clock = null): App
{
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    file_put_contents("$dir/google-dienstkonto.json", json_encode([
        'type' => 'service_account', 'client_email' => 'familie-app@test.iam.gserviceaccount.com', 'private_key' => google_key()['pem'],
    ]));
    $config = Config::fromArray(['db_path' => "$dir/test.db", 'seed_file' => null,
        'family_password_hash' => password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]),
        'google_calendar_id' => 'familie@group.calendar.google.com'], $dir);
    $GLOBALS['g_calls'] = [];
    $GLOBALS['g_tokens'] = 0;
    $GLOBALS['g_down'] = false;
    $GLOBALS['g_events'] = [
        'zahn1' => ['id' => 'zahn1', 'summary' => 'Zahnarzt', 'location' => 'Praxis',
            'description' => "Karte mitnehmen\nPersonen: Elternteil 1",
            'start' => ['dateTime' => '2026-12-14T10:00:00+01:00'], 'end' => ['dateTime' => '2026-12-14T10:30:00+01:00']],
        'serie1_20261214T070000Z' => ['id' => 'serie1_20261214T070000Z', 'recurringEventId' => 'serie1', 'summary' => 'Kita',
            'description' => 'Personen: Kind 1', 'start' => ['dateTime' => '2026-12-14T08:00:00+01:00'], 'end' => ['dateTime' => '2026-12-14T15:00:00+01:00']],
        'serie1_20261215T070000Z' => ['id' => 'serie1_20261215T070000Z', 'recurringEventId' => 'serie1', 'summary' => 'Kita',
            'description' => 'Personen: Kind 1', 'start' => ['dateTime' => '2026-12-15T08:00:00+01:00'], 'end' => ['dateTime' => '2026-12-15T15:00:00+01:00']],
        'fest' => ['id' => 'fest', 'summary' => 'Weihnachtsmarkt', 'start' => ['date' => '2026-12-16'], 'end' => ['date' => '2026-12-17']],
    ];
    $app = new App($config, $clock ?? new Clock(strtotime('2026-12-12 12:00:00 Europe/Berlin')), null,
        static fn () => 201, null, 'google_fake');
    $app->pdo->prepare("UPDATE profiles SET pin_hash = ? WHERE id = (SELECT MIN(id) FROM profiles WHERE role = 'parent')")
        ->execute([password_hash(TEST_PIN, PASSWORD_DEFAULT, ['cost' => 4])]);
    return $app;
}

function google_week(Client $c): array
{
    $rows = $c->get('/api/calendar?from=2026-12-14&days=7')->data();
    return array_column($rows, null, 'id');
}

function test_google_events_are_read_with_people_and_series(): void
{
    $c = client(google_app())->asParent();
    $week = google_week($c);
    $zahn = $week['g-zahn1'];
    same('Zahnarzt', $zahn['title']);
    same('Karte mitnehmen', $zahn['description'], 'Zeile „Personen:“ wird zur Zuordnung');
    same([$c->profile('parent')['id']], $zahn['profile_ids']);
    same(true, $zahn['editable']);
    same(false, $zahn['recurring']);
    same(true, $week['g-serie1_20261214T070000Z']['recurring']);
    same(true, $week['g-fest']['all_day']);
    same('2026-12-16', substr($week['g-fest']['start'], 0, 10));
    // Zwischengespeichert: zweiter Aufruf fragt Google nicht erneut, Token nur einmal geholt
    $before = count($GLOBALS['g_calls']);
    google_week($c);
    same($before, count($GLOBALS['g_calls']));
    same(1, $GLOBALS['g_tokens']);
    // Kind sieht seine Kita
    $kid = client(google_app())->asChild()->get('/api/calendar?from=2026-12-14&days=7')->data();
    same(['Kita', 'Kita', 'Weihnachtsmarkt'], array_column($kid, 'title'));
}

function test_google_event_edit_and_delete(): void
{
    $c = client(google_app())->asParent();
    google_week($c);
    $body = ['title' => 'Zahnarzt Kontrolle', 'date' => '2026-12-14', 'time' => '11:00', 'end_time' => '11:45',
        'location' => 'Praxis Dr. Huber', 'description' => 'Karte mitnehmen', 'profile_ids' => [$c->profile('parent')['id'], $c->profile('child')['id']]];
    $r = $c->patch('/api/calendar/events/g-zahn1', $body);
    same(200, $r->status, $r->body);
    $g = $GLOBALS['g_events']['zahn1'];
    same('Zahnarzt Kontrolle', $g['summary']);
    same('2026-12-14T11:00:00+01:00', $g['start']['dateTime']);
    same('Europe/Berlin', $g['start']['timeZone']);
    same("Karte mitnehmen\nPersonen: Elternteil 1, Kind 1", $g['description']);
    // Neu gelesen, nicht aus dem Zwischenspeicher
    same('Zahnarzt Kontrolle', google_week($c)['g-zahn1']['title']);
    // Ganztägig machen: Datum statt Uhrzeit
    $c->patch('/api/calendar/events/g-zahn1', ['time' => '', 'end_time' => ''] + $body);
    same(['date' => '2026-12-14'], $GLOBALS['g_events']['zahn1']['start']);
    same(['date' => '2026-12-15'], $GLOBALS['g_events']['zahn1']['end']);
    // Mehrtägig: Google bekommt den Tag nach dem letzten; steht auch in einer Woche, die erst danach beginnt
    $c->patch('/api/calendar/events/g-zahn1', ['date' => '2026-12-12', 'extra_days' => 3, 'time' => '', 'end_time' => ''] + $body);
    same([['date' => '2026-12-12'], ['date' => '2026-12-16']], [$GLOBALS['g_events']['zahn1']['start'], $GLOBALS['g_events']['zahn1']['end']]);
    check(isset(google_week($c)['g-zahn1']), 'läuft in die Woche hinein');
    // Löschen, Notiz dazu verschwindet mit
    $c->put('/api/calendar/g-zahn1/note', ['note' => 'x', 'bring' => '', 'pickup' => '']);
    same(['deleted' => 'g-zahn1'], $c->delete('/api/calendar/events/g-zahn1')->data());
    same(false, isset($GLOBALS['g_events']['zahn1']));
    same(false, isset(google_week($c)['g-zahn1']));
    same(404, $c->delete('/api/calendar/events/g-zahn1')->status, 'schon weg');
    // Serie: nur dieser Termin, dann die ganze Serie
    $c->delete('/api/calendar/events/g-serie1_20261214T070000Z');
    same(['serie1_20261215T070000Z'], array_values(array_filter(array_keys($GLOBALS['g_events']), fn ($k) => str_starts_with($k, 'serie1'))));
    $c->delete('/api/calendar/events/g-serie1_20261215T070000Z?serie=1');
    same([], array_values(array_filter(array_keys($GLOBALS['g_events']), fn ($k) => str_starts_with($k, 'serie1'))));
}

function test_new_events_go_to_google_and_rules(): void
{
    $app = google_app();
    $c = client($app)->asParent();
    $r = $c->post('/api/calendar/events', ['title' => 'Elternabend', 'date' => '2026-12-17', 'time' => '19:30', 'profile_ids' => []]);
    same(201, $r->status, $r->body);
    $id = $r->data()['id'];
    check(str_starts_with($id, 'g-'), 'im Google-Kalender angelegt');
    same('Elternabend', google_week($c)[$id]['title']);
    same(0, (int) $app->pdo->query('SELECT COUNT(*) FROM app_events')->fetchColumn());
    // Kinder und gesperrte Küche dürfen nicht ändern
    same(403, client($app)->asChild()->delete('/api/calendar/events/g-fest')->status);
    $kitchen = client($app)->asKitchen();
    same(401, $kitchen->delete('/api/calendar/events/g-fest')->status);
    // Küche nach Eltern-PIN: löschen geht
    $kitchen->post('/api/auth/profile', ['profile_id' => $kitchen->profile('parent')['id'], 'pin' => TEST_PIN]);
    same(200, $kitchen->delete('/api/calendar/events/g-fest')->status);
    same(404, $c->patch('/api/calendar/events/g-a.b', ['title' => 'x', 'date' => '2026-12-14'])->status, 'nur gültige Google-IDs');
}

function test_google_down_shows_last_known_events(): void
{
    $clock = new Clock(strtotime('2026-12-12 12:00:00 Europe/Berlin'));
    $c = client(google_app($clock))->asParent();
    same(4, count(google_week($c)));
    $clock->now += 200;   // Zwischenspeicher (2 Minuten) abgelaufen
    $GLOBALS['g_down'] = true;
    same(4, count(google_week($c)), 'letzter Stand statt Fehler');
    $r = $c->delete('/api/calendar/events/g-fest');
    same(502, $r->status);
    check(str_contains($r->data()['error'], 'Google-Kalender'), $r->body);
}
