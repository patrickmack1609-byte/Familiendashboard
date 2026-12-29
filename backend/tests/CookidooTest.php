<?php
declare(strict_types=1);

// Wochenplan aus Cookidoo: Anmeldung, Übernahme in den Essensplan, eigene Änderungen bleiben.

use Familie\App;

/** Künstliches Cookidoo: $c['plan'] = [Tag => [[id, title], ...]], $c['fail'] = Fehlernummer, $c['calls'] = Aufrufe */
function cookidoo_app(array &$c, Clock $clock): App
{
    $app = new_app($clock);
    $c += ['plan' => [], 'own' => [], 'fail' => 0, 'calls' => [], 'key' => 'A1', 'refresh_ok' => true];
    $app->cookidooHttp = function (string $method, string $url, array $headers, ?array $form) use (&$c): array {
        $c['calls'][] = [$method, $url, $headers, $form];
        $login = 'https://ciam.prod.cookidoo.vorwerk-digital.com';
        if ($url === "$login/.well-known/openid-configuration") {
            return [200, json_encode(['authorization_endpoint' => "$login/authz", 'token_endpoint' => "$login/token"]), ''];
        }
        if (str_starts_with($url, "$login/authz?")) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $c['oauth'] = $q;
            return [302, '', "$login/seite"];
        }
        if ($url === "$login/seite") {
            return [200, '<form><input type="hidden" name="requestId" value="abc-1"></form>', ''];
        }
        if ($url === "$login/login-srv/login") {
            same('abc-1', $form['requestId']);
            if ($form['password'] === 'woanders') {
                return [302, '', 'https://andere.example/seite'];
            }
            return $form['password'] === 'richtig' ? [302, '', "$login/weiter"] : [302, '', "$login/seite"];
        }
        if ($url === "$login/weiter") {
            return [302, '', 'com.vorwerk.cookidoo://code-grant?code=C1&state=' . $c['oauth']['state']];
        }
        if ($url === "$login/token") {
            if ($form['grant_type'] === 'authorization_code') {
                same($c['oauth']['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $form['code_verifier'], true)), '+/', '-_'), '='));
            } elseif (!$c['refresh_ok']) {
                return [400, '{"error":"invalid_grant"}', ''];
            }
            return [200, json_encode(['access_token' => $c['key'], 'refresh_token' => 'R-' . $c['key'], 'expires_in' => 43200]), ''];
        }
        if ($url === 'https://cookidoo.de/planning/.well-known/home') {
            return [200, json_encode(['_links' => ['planning:api-my-week-from-date' =>
                ['href' => 'https://de.web.production-eu.cookidoo.vorwerk-digital.com/planning/{lang}/api/my-week/{dayKey}']]]), ''];
        }
        if (preg_match('#^https://cookidoo\.de/planning/de-DE/api/my-week/(.+)$#', $url, $m)) {
            if (!in_array("Authorization: Bearer {$c['key']}", $headers, true)) {
                return [401, '', ''];
            }
            if ($c['fail']) {
                return [$c['fail'], '', ''];
            }
            $days = [];
            foreach ($c['plan'] as $day => $list) {
                if ($day >= $m[1] && strtotime($day) < strtotime($m[1]) + 7 * 86400 - 7200) {
                    $days[] = ['id' => $day, 'dayKey' => $day, 'title' => $day, 'customerRecipeIds' => $c['own'][$day] ?? [],
                        'recipes' => array_map(fn ($r) => ['id' => $r[0], 'title' => $r[1], 'totalTime' => 1800,
                            'assets' => ['images' => ['square' => 'https://assets.tmecosys.com/image/upload/{transformation}/' . $r[0]]]], $list)];
                }
            }
            return [200, json_encode(['myDays' => $days]), ''];
        }
        if (str_starts_with($url, 'https://cookidoo.de/created-recipes/de-DE/')) {
            return [200, json_encode(['recipeContent' => ['name' => 'Omas Gulasch']]), ''];
        }
        if (str_starts_with($url, 'https://assets.tmecosys.com/')) {
            check(!preg_grep('/^Authorization/', $headers), 'Schlüssel geht nicht an den Bilder-Server');
            return [200, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), ''];
        }
        throw new TestFailure("unerwartete Adresse $url");
    };
    return $app;
}

function cookidoo_clock(): Clock
{
    return new Clock(strtotime('2026-12-29 12:00:00 Europe/Berlin'));   // Dienstag
}

/** @return list<string> "Tag Mahlzeit Titel" */
function cookidoo_meals(Client $c): array
{
    return array_map(fn ($m) => "{$m['day']} {$m['slot']} {$m['title']}", $c->get('/api/meals?from=2026-12-28&days=28')->data()['meals']);
}

function test_cookidoo_login_and_first_sync(): void
{
    $c = ['plan' => ['2026-12-30' => [['r100', 'Käse-Lasagne'], ['r200', 'Salat']], '2027-01-24' => [['r300', 'Suppe']]], 'own' => ['2026-12-30' => ['01OWN']]];
    $clock = cookidoo_clock();
    $app = cookidoo_app($c, $clock);
    $parent = client($app)->asParent(true);
    same(['active' => false, 'last_ok' => null, 'error' => ''], $parent->get('/api/cookidoo')->data());
    $app->backgroundTasks();
    same([], $c['calls'], 'ohne Verbindung keine Anfrage');

    try {
        $app->cookidoo()->login('a@example.org', 'falsch');
        check(false, 'falsches Passwort muss auffallen');
    } catch (Familie\CookidooLoginError) {
    }
    try {
        $app->cookidoo()->login('a@example.org', 'woanders');
        check(false, 'Weiterleitung auf eine fremde Seite muss abbrechen');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'vertippt'), $e->getMessage());
    }
    same([], array_values(array_filter($c['calls'], fn ($x) => str_contains($x[1], 'andere.example'))), 'fremde Seite wird nie aufgerufen');
    check(!$app->cookidoo()->active());
    $app->cookidoo()->login('a@example.org', 'richtig');
    $file = $app->config->cookidooKeyFile();
    same('0600', substr(sprintf('%o', fileperms($file)), -4));
    check(!str_contains((string) file_get_contents($file), 'richtig'), 'Passwort wird nicht gespeichert');

    $app->backgroundTasks();
    same(['2026-12-30 abend Käse-Lasagne', '2026-12-30 abend Salat', '2026-12-30 abend Omas Gulasch', '2027-01-24 abend Suppe'], cookidoo_meals($parent));
    $meals = $parent->get('/api/meals?from=2026-12-28')->data()['meals'];
    same(['/api/recipes/r100/photo', 'Cookidoo', 'r100'], [$meals[0]['image'], $meals[0]['created_by'], $meals[0]['cookidoo_id']]);
    same(null, $meals[2]['cookidoo_id'], 'eigenes Rezept hat keine öffentliche Seite');
    same('image/png', $parent->get('/api/recipes/r100/photo')->headers['Content-Type']);
    same(['active' => true, 'last_ok' => $clock->now, 'error' => ''], $parent->get('/api/cookidoo')->data());
    foreach ($c['calls'] as [$method, $url]) {
        check($method === 'GET' || !str_starts_with($url, 'https://cookidoo.de'), 'in Cookidoo wird nur gelesen');
    }

    // Erst nach drei Stunden wieder, dann ohne Doppelte
    $calls = count($c['calls']);
    $clock->now += 3600;
    $app->backgroundTasks();
    same($calls, count($c['calls']));
    $clock->now += 3 * 3600;
    $app->backgroundTasks();
    check(count($c['calls']) > $calls);
    same(4, count(cookidoo_meals($parent)));
}

function test_cookidoo_changes_in_app_win(): void
{
    $c = ['plan' => ['2026-12-28' => [['r1', 'Alt']], '2026-12-30' => [['r2', 'Lasagne']], '2026-12-31' => [['r3', 'Raclette']],
        '2027-01-01' => [['r4', 'Suppe']], '2027-01-02' => [['r5', 'Pizza']]]];
    $clock = cookidoo_clock();
    $app = cookidoo_app($c, $clock);
    $parent = client($app)->asParent(true);
    $parent->post('/api/meals', ['day' => '2027-01-02', 'slot' => 'mittag', 'title' => 'pizza', 'note' => 'Wunsch']);
    $parent->post('/api/meals', ['day' => '2026-12-29', 'slot' => 'abend', 'title' => 'Reste']);
    $app->cookidoo()->login('a@example.org', 'richtig');
    $sync = function () use ($clock, $parent) {
        $clock->now += 61;
        same(200, $parent->post('/api/cookidoo/sync')->status);
        return cookidoo_meals($parent);
    };
    same(['2026-12-28 abend Alt', '2026-12-29 abend Reste', '2026-12-30 abend Lasagne', '2026-12-31 abend Raclette', '2027-01-01 abend Suppe',
        '2027-01-02 mittag pizza'], $sync(), 'schon eingetragenes Gericht nicht doppelt');

    $id = array_column($parent->get('/api/meals?from=2026-12-28')->data()['meals'], 'id', 'title');
    $parent->patch("/api/meals/{$id['Lasagne']}", ['title' => 'Essen bei Oma', 'image' => '🍽️']);
    $parent->patch("/api/meals/{$id['Raclette']}", ['slot' => 'mittag', 'note' => 'Gäste']);
    $parent->call('DELETE', "/api/meals/{$id['Suppe']}");
    same(['Alt', 'Raclette'], array_column(array_filter($parent->get('/api/meals?from=2026-12-28')->data()['meals'], fn ($m) => $m['from_cookidoo']), 'title'));
    $mine = ['2026-12-28 abend Alt', '2026-12-29 abend Reste', '2026-12-30 abend Essen bei Oma', '2026-12-31 mittag Raclette', '2027-01-02 mittag pizza'];
    same($mine, $sync(), 'Überschriebenes, Verschobenes und Gelöschtes bleibt');

    // In Cookidoo gelöscht: Unberührtes verschwindet, Geändertes und selbst Eingetragenes bleibt
    $c['plan'] = [];
    same(array_slice($mine, 1), $sync());
    // Taucht alles wieder auf, entstehen keine Doppelten neben den eigenen Änderungen
    $c['plan'] = ['2026-12-30' => [['r2', 'Lasagne']], '2027-01-01' => [['r4', 'Suppe']], '2027-01-02' => [['r5', 'Pizza']]];
    same(array_slice($mine, 1), $sync());

    // In Cookidoo auf einen anderen Tag gelegt: wandert mit der eigenen Notiz mit
    $c['plan']['2027-01-03'] = [['r3', 'Raclette']];
    same([...array_slice($mine, 1, 2), '2027-01-02 mittag pizza', '2027-01-03 mittag Raclette'], $sync());
}

function test_cookidoo_errors_keep_plan(): void
{
    $c = ['plan' => ['2026-12-30' => [['r2', 'Lasagne']]]];
    $clock = cookidoo_clock();
    $app = cookidoo_app($c, $clock);
    $parent = client($app)->asParent(true);
    $app->cookidoo()->login('a@example.org', 'richtig');
    $app->backgroundTasks();
    $first = $clock->now;

    $c['fail'] = 403;
    $clock->now += 3 * 3600;
    $app->backgroundTasks();
    $s = $parent->get('/api/cookidoo')->data();
    check(str_contains($s['error'], '403') && $s['last_ok'] === $first, 'Fehler steht da, letzter guter Stand bleibt');
    same(1, count(cookidoo_meals($parent)));
    $calls = count($c['calls']);
    $clock->now += 11 * 3600;
    $app->backgroundTasks();
    same($calls, count($c['calls']), 'abgelehnt: lange in Ruhe lassen');

    // Schlüssel vorzeitig ungültig: einmal erneuern genügt
    $c['fail'] = 0;
    $c['key'] = 'A2';
    $clock->now += 3600;
    $app->backgroundTasks();
    same('', $parent->get('/api/cookidoo')->data()['error']);

    // Erneuern geht nicht mehr: melden und auf neue Anmeldung warten
    $c['refresh_ok'] = false;
    $clock->now += 13 * 3600;
    $app->backgroundTasks();
    check(str_contains($parent->get('/api/cookidoo')->data()['error'], 'abgelaufen'));
    $calls = count($c['calls']);
    $clock->now += 48 * 3600;
    $app->backgroundTasks();
    same($calls, count($c['calls']), 'ohne neue Anmeldung keine weiteren Versuche');
    same(1, count(cookidoo_meals($parent)), 'Essensplan bleibt');
    $app->cookidoo()->login('a@example.org', 'richtig');
    same('', $parent->get('/api/cookidoo')->data()['error']);
    same(403, client($app)->asChild()->post('/api/cookidoo/sync')->status);
}
