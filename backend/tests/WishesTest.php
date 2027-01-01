<?php
declare(strict_types=1);

// Wünsche der Kinder, Termine aus der App und Push-Mitteilungen.

use Familie\Push;

function test_child_wishes_shopping_and_parent_accepts(): void
{
    $app = new_app();
    $kid = client($app)->asChild();
    $r = $kid->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Erdbeeren', 'image' => '🍓']);
    same(201, $r->status);
    $wish = $r->data();
    same('open', $wish['status']);
    same(200, $kid->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Erdbeeren', 'image' => '🍓'])->status, 'nicht doppelt');
    same(1, count($kid->get('/api/wishes')->data()));

    $parent = client($app)->asParent();
    same([$wish['id']], array_column($parent->get('/api/wishes?status=open')->data(), 'id'));
    $done = $parent->patch("/api/wishes/{$wish['id']}", ['status' => 'accepted'])->data();
    same('accepted', $done['status']);
    same('Elternteil 1', $done['decided_by']);
    $item = $parent->get('/api/shopping')->data()[0];
    same('Erdbeeren', $item['title']);
    same('Wunsch von Kind 1', $item['added_by']);
    same(409, $parent->patch("/api/wishes/{$wish['id']}", ['status' => 'declined'])->status, 'schon entschieden');
    same('accepted', $kid->get('/api/wishes')->data()[0]['status'], 'Kind sieht die Antwort');
}

function test_event_wish_becomes_calendar_event(): void
{
    $app = new_app();   // Donnerstag, 10.12.2026
    $kid = client($app)->asChild();
    $wish = $kid->post('/api/wishes', ['kind' => 'event', 'title' => 'Zoo', 'image' => '🦁', 'when' => 'wochenende'])->data();
    same('2026-12-12', $wish['suggested_date'], 'nächster Samstag');
    $parent = client($app)->asParent();
    $done = $parent->patch("/api/wishes/{$wish['id']}", ['status' => 'accepted', 'time' => '10:00'])->data();
    same('accepted', $done['status']);
    $zoo = array_values(array_filter($kid->get('/api/calendar')->data(), fn ($e) => $e['title'] === 'Zoo'));
    same(1, count($zoo), 'Kind sieht den Termin');
    same('🦁', $zoo[0]['image']);
    same('2026-12-12T10:00:00+01:00', $zoo[0]['start']);
    same(2, $zoo[0]['sleeps']);

    $soon = $kid->post('/api/wishes', ['kind' => 'event', 'title' => 'Kino', 'when' => 'bald'])->data();
    same(null, $soon['suggested_date']);
    same(400, $parent->patch("/api/wishes/{$soon['id']}", ['status' => 'accepted'])->status, 'Datum nötig');
    same('open', $parent->get('/api/wishes?status=open')->data()[0]['status'], 'bleibt offen');
    same(200, $parent->patch("/api/wishes/{$soon['id']}", ['status' => 'accepted', 'date' => '2026-12-20'])->status);
}

function test_wish_rules(): void
{
    $app = new_app();
    $kid = client($app)->asChild();
    same(400, $kid->post('/api/wishes', ['kind' => 'pony', 'title' => 'Pony'])->status);
    same(400, $kid->post('/api/wishes', ['kind' => 'event', 'title' => 'Zoo', 'when' => 'gestern'])->status);
    for ($i = 0; $i < 10; $i++) {
        $kid->post('/api/wishes', ['kind' => 'shopping', 'title' => "Sache $i"]);
    }
    same(429, $kid->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Noch was'])->status, 'höchstens 10 offene');
    same(403, $kid->patch('/api/wishes/1', ['status' => 'accepted'])->status, 'Kinder entscheiden nicht');
    same(403, client($app)->asParent()->post('/api/wishes', ['kind' => 'shopping', 'title' => 'X'])->status);
    $declined = client($app)->asParent()->patch('/api/wishes/1', ['status' => 'declined', 'answer' => 'Diesmal nicht'])->data();
    same('declined', $declined['status']);
}

function test_kitchen_wish_for_a_child(): void
{
    $app = new_app();
    $kitchen = client($app)->asKitchen();
    $child = $kitchen->profile('child');
    same(400, $kitchen->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Eis'])->status, 'Kind nötig');
    same(400, $kitchen->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Eis', 'profile_id' => $kitchen->profile('parent')['id']])->status);
    $r = $kitchen->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Eis', 'image' => '🍦', 'profile_id' => $child['id']]);
    same(201, $r->status);
    same(1, count($kitchen->get('/api/wishes?status=open')->data()));
    // Antworten geht am Küchen-Display ohne PIN
    $done = $kitchen->patch("/api/wishes/{$r->data()['id']}", ['status' => 'accepted']);
    same(200, $done->status, $done->body);
    same(['accepted', 'Küche'], [$done->data()['status'], $done->data()['decided_by']]);
    same('Eis', $kitchen->get('/api/shopping')->data()[0]['title']);
    $no = $kitchen->post('/api/wishes', ['kind' => 'event', 'title' => 'Kino', 'when' => 'bald', 'profile_id' => $child['id']])->data();
    same('declined', $kitchen->patch("/api/wishes/{$no['id']}", ['status' => 'declined'])->data()['status']);
    same(401, $kitchen->call('DELETE', "/api/wishes/{$no['id']}")->status, 'Löschen weiter nur mit PIN');
    same(401, client($app)->patch("/api/wishes/{$no['id']}", ['status' => 'declined'])->status, 'nicht ohne Anmeldung');
}

function test_kitchen_pin_for_wishes_can_be_switched_on(): void
{
    $app = new_app();
    $parent = client($app)->asParent();
    $kitchen = client($app)->asKitchen();
    same(false, $parent->get('/api/wishes/settings')->data()['kitchen_pin'], 'anfangs aus');
    same(401, $kitchen->patch('/api/wishes/settings', ['kitchen_pin' => false])->status);
    same(403, client($app)->asChild()->patch('/api/wishes/settings', ['kitchen_pin' => false])->status);
    same(400, $parent->patch('/api/wishes/settings', ['kitchen_pin' => 'ja'])->status);
    same(true, $parent->patch('/api/wishes/settings', ['kitchen_pin' => true])->data()['kitchen_pin']);

    $wish = $kitchen->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Eis', 'profile_id' => $kitchen->profile('child')['id']])->data();
    same(401, $kitchen->patch("/api/wishes/{$wish['id']}", ['status' => 'accepted'])->status, 'jetzt mit PIN');
    same(200, $kitchen->post('/api/auth/profile', ['profile_id' => $kitchen->profile('parent')['id'], 'pin' => TEST_PIN])->status);
    same('Elternteil 1', $kitchen->patch("/api/wishes/{$wish['id']}", ['status' => 'accepted'])->data()['decided_by']);

    same(false, $parent->patch('/api/wishes/settings', ['kitchen_pin' => false])->data()['kitchen_pin']);
}

function test_parent_adds_event_and_can_delete(): void
{
    $app = new_app();
    $c = client($app)->asParent();
    $kid = $c->profile('child');
    $r = $c->post('/api/calendar/events', ['title' => 'Laternenumzug', 'date' => '2026-12-11', 'time' => '17:00', 'end_time' => '18:30',
        'profile_ids' => [$kid['id']], 'location' => 'Kita']);
    same(201, $r->status);
    $id = $r->data()['id'];
    $e = array_values(array_filter($c->get('/api/calendar')->data(), fn ($e) => $e['id'] === $id))[0];
    same('2026-12-11T17:00:00+01:00', $e['start']);
    same('2026-12-11T18:30:00+01:00', $e['end']);
    same([$kid['id']], $e['profile_ids']);
    same('Kita', $e['location']);
    same(201, $c->post('/api/calendar/events', ['title' => 'Ferien', 'date' => '2026-12-21'])->status, 'ganztägig');
    same(400, $c->post('/api/calendar/events', ['title' => 'X', 'date' => '2026-12-11', 'time' => '18:00', 'end_time' => '17:00'])->status);
    same(400, $c->post('/api/calendar/events', ['title' => 'X', 'date' => '11.12.2026'])->status);
    same(400, $c->post('/api/calendar/events', ['title' => 'X', 'date' => '2026-12-11', 'profile_ids' => [999]])->status);
    same(403, client($app)->asChild()->post('/api/calendar/events', ['title' => 'X', 'date' => '2026-12-11'])->status);
    // Bearbeiten: alle Felder neu, ganztägig wird zu Uhrzeit und umgekehrt
    $r = $c->patch("/api/calendar/events/$id", ['title' => 'Laternenumzug Kita', 'date' => '2026-12-12', 'time' => '',
        'profile_ids' => [], 'location' => 'Marktplatz']);
    same(200, $r->status, $r->body);
    $e = array_values(array_filter($c->get('/api/calendar')->data(), fn ($e) => $e['id'] === $id))[0];
    same('Laternenumzug Kita', $e['title']);
    same(true, $e['all_day']);
    same('2026-12-12T00:00:00+01:00', $e['start']);
    same([], $e['profile_ids']);
    same('Marktplatz', $e['location']);
    same(400, $c->patch("/api/calendar/events/$id", ['title' => '', 'date' => '2026-12-12'])->status);
    same(400, $c->patch("/api/calendar/events/$id", ['title' => 'X', 'date' => '2026-12-12', 'time' => '25:00'])->status);
    same(404, $c->patch('/api/calendar/events/app-999', ['title' => 'X', 'date' => '2026-12-12'])->status);
    same(403, client($app)->asChild()->patch("/api/calendar/events/$id", ['title' => 'X', 'date' => '2026-12-12'])->status);
    same(['deleted' => $id], $c->delete("/api/calendar/events/$id")->data());
    same(404, $c->delete("/api/calendar/events/$id")->status);
}

function test_multi_day_events(): void
{
    $app = new_app();   // „heute“ = Donnerstag, 10.12.2026
    $c = client($app)->asParent();
    $find = fn (string $q, ?Client $who = null) => array_values(array_filter(($who ?? $c)->get("/api/calendar?$q")->data(), fn ($e) => $e['title'] === 'Urlaub'));
    $r = $c->post('/api/calendar/events', ['title' => 'Urlaub', 'date' => '2026-12-08', 'extra_days' => 5]);
    same(201, $r->status, $r->body);
    $id = $r->data()['id'];
    // Steht an jedem Tag im Kalender, auch wenn der gezeigte Zeitraum erst mittendrin beginnt
    $e = $find('from=2026-12-13&days=1')[0];
    same(['2026-12-08T00:00:00+01:00', '2026-12-14T00:00:00+01:00', true], [$e['start'], $e['end'], $e['all_day']]);
    same([], $find('from=2026-12-14&days=7'), 'Tag danach');
    same([], $find('from=2026-12-07&days=1'), 'Tag davor');
    // Kinder: läuft schon = „Heute“
    $kid = $find('days=7', client($app)->asChild())[0];
    same([0, true], [$kid['sleeps'], $kid['all_day']]);
    // Mit Uhrzeiten über die Zeitumstellung (28.03.2027)
    $body = ['title' => 'Urlaub', 'date' => '2027-03-27', 'time' => '18:00', 'end_time' => '12:00', 'extra_days' => 6];
    $r = $c->patch("/api/calendar/events/$id", $body);
    same(200, $r->status, $r->body);
    same(['2027-03-27T18:00:00+01:00', '2027-04-02T12:00:00+02:00'], [$r->data()['start'], $r->data()['end']]);
    same(1, count($find('from=2027-04-02&days=1')));
    same([], $find('from=2027-04-03&days=1'));
    same(400, $c->patch("/api/calendar/events/$id", ['extra_days' => 0] + $body)->status, 'Ende vor Beginn');
    same(400, $c->patch("/api/calendar/events/$id", ['extra_days' => 367] + $body)->status, 'zu lang');
}

// --- Push -----------------------------------------------------------------------

/** Ein "Handy": Schlüsselpaar wie im Browser, plus Abo beim Server. */
function fake_phone(Client $parent, string $endpoint): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $auth = random_bytes(16);
    $r = $parent->post('/api/push/subscribe', ['endpoint' => $endpoint,
        'keys' => ['p256dh' => Push::b64u(Push::rawPublic($key)), 'auth' => Push::b64u($auth)]]);
    same(200, $r->status, 'Abo: ' . $r->body);
    return ['key' => $key, 'auth' => $auth, 'endpoint' => $endpoint];
}

/** Entschlüsselt eine Push-Nachricht so, wie es der Browser tut (RFC 8291). */
function decrypt_push(array $phone, string $body): array
{
    $salt = substr($body, 0, 16);
    $idlen = ord($body[20]);
    $asPublic = substr($body, 21, $idlen);
    $data = substr($body, 21 + $idlen);
    $uaPublic = Push::rawPublic($phone['key']);
    $shared = openssl_pkey_derive(Push::publicKeyFromRaw($asPublic), $phone['key'], 32);
    $hkdf = fn ($salt, $ikm, $info, $len) => substr(hash_hmac('sha256', $info . "\x01", hash_hmac('sha256', $ikm, $salt, true), true), 0, $len);
    $ikm = $hkdf($phone['auth'], $shared, "WebPush: info\0" . $uaPublic . $asPublic, 32);
    $cek = $hkdf($salt, $ikm, "Content-Encoding: aes128gcm\0", 16);
    $nonce = $hkdf($salt, $ikm, "Content-Encoding: nonce\0", 12);
    $plain = openssl_decrypt(substr($data, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($data, -16));
    check($plain !== false, 'Entschlüsselung');
    same("\x02", substr($plain, -1), 'Ende-Markierung');
    return json_decode(substr($plain, 0, -1), true);
}

function verify_vapid(string $authorization, string $endpoint): void
{
    check((bool) preg_match('/^vapid t=([^,]+), k=(\S+)$/', $authorization, $m), 'VAPID-Kopfzeile');
    [$h, $c, $sig] = explode('.', $m[1]);
    $claims = json_decode(Push::b64d($c), true);
    same('https://push.example', $claims['aud']);
    $raw = Push::b64d($sig);
    $int = fn ($b) => (ord(ltrim($b, "\0")[0] ?? "\0") > 127 ? "\0" : '') . ltrim($b, "\0");
    $r = $int(substr($raw, 0, 32));
    $s = $int(substr($raw, 32));
    $der = "\x30" . chr(4 + strlen($r) + strlen($s)) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
    same(1, openssl_verify("$h.$c", $der, Push::publicKeyFromRaw(Push::b64d($m[2])), OPENSSL_ALGO_SHA256), 'Signatur');
}

function test_push_on_wish_reaches_parent_phone(): void
{
    $app = new_app();
    $parent = client($app)->asParent();
    $key = $parent->get('/api/push/key')->data()['public_key'];
    same(65, strlen(Push::b64d($key)));
    $phone = fake_phone($parent, 'https://push.example/send/abc');
    same(true, $parent->post('/api/push/status', ['endpoint' => $phone['endpoint']])->data()['subscribed']);

    client($app)->asChild()->post('/api/wishes', ['kind' => 'event', 'title' => 'Zoo', 'image' => '🦁', 'when' => 'wochenende']);
    same(1, count($GLOBALS['push_sent']));
    $sent = $GLOBALS['push_sent'][0];
    same($phone['endpoint'], $sent['url']);
    same('aes128gcm', $sent['headers']['Content-Encoding']);
    verify_vapid($sent['headers']['Authorization'], $phone['endpoint']);
    $msg = decrypt_push($phone, $sent['body']);
    same('⭐ Wunsch von Kind 1', $msg['title']);
    same('📅 🦁 Zoo · am Wochenende', $msg['body']);
    same('/#wuensche', $msg['url']);
    same($key, $parent->get('/api/push/key')->data()['public_key'], 'Schlüssel bleibt gleich');
}

function test_push_new_event_goes_to_other_parent_only(): void
{
    $app = new_app();
    $app->pdo->exec("UPDATE profiles SET pin_hash = (SELECT pin_hash FROM profiles WHERE id = 1) WHERE role = 'parent'");
    $one = client($app)->asParent();   // Elternteil 1
    fake_phone($one, 'https://push.example/eins');
    $two = client($app)->login();
    $other = array_values(array_filter($two->get('/api/profiles')->data(), fn ($p) => $p['name'] === 'Elternteil 2'))[0];
    same(200, $two->post('/api/auth/profile', ['profile_id' => $other['id'], 'pin' => TEST_PIN])->status);
    $phoneTwo = fake_phone($two, 'https://push.example/zwei');

    $one->post('/api/calendar/events', ['title' => 'Elternabend', 'date' => '2026-12-15', 'time' => '19:30']);
    same(['https://push.example/zwei'], array_column($GLOBALS['push_sent'], 'url'), 'nur der andere Elternteil');
    $msg = decrypt_push($phoneTwo, $GLOBALS['push_sent'][0]['body']);
    same('📅 Neuer Termin von Elternteil 1', $msg['title']);
    same('Elternabend · Di 15.12.2026, 19:30 Uhr', $msg['body']);

    $id = array_values(array_filter($one->get('/api/calendar?from=2026-12-14')->data(), fn ($e) => $e['title'] === 'Elternabend'))[0]['id'];
    $GLOBALS['push_sent'] = [];
    $one->patch("/api/calendar/events/$id", ['title' => 'Elternabend', 'date' => '2026-12-16', 'time' => '20:00']);
    same(['https://push.example/zwei'], array_column($GLOBALS['push_sent'], 'url'), 'Änderung an den anderen Elternteil');
    $msg = decrypt_push($phoneTwo, $GLOBALS['push_sent'][0]['body']);
    same('✏️ Termin geändert von Elternteil 1', $msg['title']);
    same('Elternabend · Mi 16.12.2026, 20:00 Uhr', $msg['body']);
}

function test_push_drops_expired_subscription(): void
{
    $app = new_app();
    $parent = client($app)->asParent();
    $phone = fake_phone($parent, 'https://push.example/alt');
    $GLOBALS['push_status'] = 410;
    try {
        client($app)->asChild()->post('/api/wishes', ['kind' => 'shopping', 'title' => 'Eis']);
    } finally {
        unset($GLOBALS['push_status']);
    }
    same(false, $parent->post('/api/push/status', ['endpoint' => $phone['endpoint']])->data()['subscribed']);
}

function test_push_subscription_validation(): void
{
    $c = client()->asParent();
    same(400, $c->post('/api/push/subscribe', ['endpoint' => 'http://unsicher/', 'keys' => ['p256dh' => 'x', 'auth' => 'y']])->status);
    same(403, client()->asChild()->get('/api/push/key')->status);
}

function test_push_encryption_matches_rfc8291_example(): void
{
    // Testvektor aus RFC 8291, Anhang A
    $d = fn ($s) => Push::b64d($s);
    $asPub = $d('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
    $der = hex2bin('30770201010420') . $d('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw')
        . hex2bin('a00a06082a8648ce3d030107a144034200') . $asPub;
    $as = openssl_pkey_get_private("-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n");
    $body = Push::encrypt('When I grow up, I want to be a watermelon',
        $d('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
        $d('BTBZMqHH6r4Tts7J_aSIgg'), $as, $d('DGv6ra1nlYgDCS1FRnbzlw'));
    same('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
        Push::b64u($body));
}

function test_meal_wish_lands_in_meal_plan(): void
{
    $app = new_app();   // Donnerstag, 10.12.2026
    $kid = client($app)->asChild();
    $wish = $kid->post('/api/wishes', ['kind' => 'meal', 'title' => 'Spaghetti', 'image' => '🍝', 'when' => 'morgen']);
    same(201, $wish->status, $wish->body);
    $wish = $wish->data();
    same('meal', $wish['kind']);
    same('2026-12-11', $wish['suggested_date']);
    $parent = client($app)->asParent();
    same(200, $parent->patch("/api/wishes/{$wish['id']}", ['status' => 'accepted', 'slot' => 'mittag'])->status);
    same([], array_values(array_filter($kid->get('/api/calendar')->data(), fn ($e) => str_contains($e['title'], 'Spaghetti'))), 'nicht im Kalender');
    $plan = $kid->get('/api/meals')->data();
    same('2026-12-07', $plan['from'], 'Montag dieser Woche');
    same(1, count($plan['meals']));
    $m = $plan['meals'][0];
    same(['2026-12-11', 'mittag', 'Spaghetti', '🍝', $wish['profile_id'], $wish['id']],
        [$m['day'], $m['slot'], $m['title'], $m['image'], $m['wished_by'], $m['wish_id']]);
    same($wish['profile_name'], $m['wished_by_name']);
    // "irgendwann" braucht ein Datum; falscher slot wird abgelehnt und der Wunsch bleibt offen
    $soon = $kid->post('/api/wishes', ['kind' => 'meal', 'title' => 'Pizza', 'image' => '🍕', 'when' => 'bald'])->data();
    same(400, $parent->patch("/api/wishes/{$soon['id']}", ['status' => 'accepted'])->status);
    same(400, $parent->patch("/api/wishes/{$soon['id']}", ['status' => 'accepted', 'date' => '2026-12-14', 'slot' => 'nachts'])->status);
    same('open', $parent->get("/api/wishes?status=open")->data()[0]['status']);
    same(200, $parent->patch("/api/wishes/{$soon['id']}", ['status' => 'accepted', 'date' => '2026-12-14'])->status);
    $next = $parent->get('/api/meals?from=2026-12-14&days=7')->data()['meals'];
    same([['Pizza', 'abend']], array_map(fn ($x) => [$x['title'], $x['slot']], $next), 'ohne Angabe: Abendessen');
}

function test_meal_plan_rules(): void
{
    $app = new_app();
    $parent = client($app)->asParent();
    $r = $parent->post('/api/meals', ['day' => '2026-12-10', 'slot' => 'abend', 'title' => 'Kässpatzn', 'image' => '🧀', 'note' => 'Oma kommt']);
    same(201, $r->status, $r->body);
    $id = $r->data()['id'];
    same('Elternteil 1', $r->data()['created_by']);
    same(400, $parent->post('/api/meals', ['day' => '10.12.2026', 'slot' => 'abend', 'title' => 'x'])->status);
    same(400, $parent->post('/api/meals', ['day' => '2026-12-10', 'slot' => 'abend', 'title' => ''])->status);
    same(400, $parent->get('/api/meals?days=99')->status);
    $u = $parent->patch("/api/meals/$id", ['slot' => 'mittag', 'day' => '2026-12-11']);
    same(['2026-12-11', 'mittag', 'Kässpatzn', 'Oma kommt'], [$u->data()['day'], $u->data()['slot'], $u->data()['title'], $u->data()['note']]);
    // Kinder lesen, schreiben nicht
    $kid = client($app)->asChild();
    same(1, count($kid->get('/api/meals')->data()['meals']));
    same(403, $kid->post('/api/meals', ['day' => '2026-12-10', 'title' => 'Eis'])->status);
    same(403, $kid->call('DELETE', "/api/meals/$id")->status);
    same(401, client($app)->get('/api/meals')->status);
    same(404, $parent->call('DELETE', '/api/meals/999')->status);
    same(200, $parent->call('DELETE', "/api/meals/$id")->status);
    same([], $parent->get('/api/meals')->data()['meals']);
    // Küchen-Display: lesen und eintragen ohne PIN
    $k = client($app)->asKitchen();
    same(201, $k->post('/api/meals', ['day' => '2026-12-12', 'slot' => 'mittag', 'title' => 'Suppe'])->status);
    same('Küche', $k->get('/api/meals')->data()['meals'][0]['created_by']);
}

function test_old_wishes_table_learns_meal(): void
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("CREATE TABLE profiles (id INTEGER PRIMARY KEY, name TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE wishes (id INTEGER PRIMARY KEY, profile_id INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
        kind TEXT NOT NULL CHECK (kind IN ('shopping', 'event')), title TEXT NOT NULL, image TEXT NOT NULL DEFAULT '⭐',
        wish_when TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', answer TEXT NOT NULL DEFAULT '',
        decided_by TEXT, decided_at TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $pdo->exec("CREATE TABLE app_events (id INTEGER PRIMARY KEY, wish_id INTEGER REFERENCES wishes(id) ON DELETE SET NULL)");
    $pdo->exec("INSERT INTO profiles (id, name) VALUES (1, 'Kind')");
    $pdo->exec("INSERT INTO wishes (id, profile_id, kind, title) VALUES (7, 1, 'event', 'Zoo')");
    $pdo->exec('INSERT INTO app_events (id, wish_id) VALUES (1, 7)');
    $m = new ReflectionMethod(Familie\Db::class, 'migrate');
    $m->invoke(null, $pdo);
    $pdo->exec("INSERT INTO wishes (profile_id, kind, title) VALUES (1, 'meal', 'Pizza')");
    same('Zoo', $pdo->query('SELECT title FROM wishes WHERE id = 7')->fetchColumn(), 'alte Wünsche bleiben');
    same(true, str_contains((string) $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'app_events'")->fetchColumn(), 'REFERENCES wishes(id)'),
        'Verweis zeigt weiter auf wishes');
    same(7, (int) $pdo->query('SELECT wish_id FROM app_events')->fetchColumn());
}

function test_wishes_table_learns_dream_after_earlier_rebuild(): void
{
    // Stand auf dem Server: Tabelle wurde schon einmal umgebaut und heißt im Schema deshalb "wishes" (mit Anführungszeichen)
    $file = tempnam(sys_get_temp_dir(), 'fd-wuensche');
    $pdo = Familie\Db::connect($file);
    Familie\Db::init($pdo);
    $sql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'wishes'")->fetchColumn();
    $pdo->exec('PRAGMA foreign_keys = OFF');
    $pdo->exec(str_replace([", 'dream'", 'CREATE TABLE wishes'], ['', 'CREATE TABLE wishes_neu'], $sql));
    $pdo->exec('DROP TABLE wishes');
    $pdo->exec('ALTER TABLE wishes_neu RENAME TO wishes');
    $pdo->exec("INSERT INTO profiles (id, name, role) VALUES (901, 'Kind', 'child')");
    $pdo->exec("INSERT INTO wishes (id, profile_id, kind, title) VALUES (7, 901, 'meal', 'Pizza')");
    same(true, str_contains((string) $pdo->query("SELECT sql FROM sqlite_master WHERE name = 'wishes'")->fetchColumn(), 'CREATE TABLE "wishes"'));
    $pdo = null;
    $pdo = Familie\Db::connect($file);
    Familie\Db::init($pdo);
    $pdo->exec("INSERT INTO wishes (profile_id, kind, title) VALUES (901, 'dream', 'Pferd')");
    same(['Pizza', 'Pferd'], $pdo->query('SELECT title FROM wishes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    same(1, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'idx_wishes_status'")->fetchColumn());
    $pdo = null;
    array_map(unlink(...), glob("$file*"));
}
