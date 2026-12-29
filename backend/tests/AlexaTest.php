<?php
declare(strict_types=1);

// Alexa-Skill: Echtheitsprüfung (nachgebaute Zertifikatskette) und Essensplan/Einkaufsliste per Sprache.

use Familie\App;
use Familie\AlexaVerifier;
use Familie\Config;

const ALEXA_SKILL = 'amzn1.ask.skill.test-1234';
const ALEXA_CERT_URL = 'https://s3.amazonaws.com/echo.api/echo-api-cert-test.pem';

/** Eigene Stammstelle, Zwischenzertifikat und Alexa-Zertifikat. @return array{dir:string,chain:string,key:OpenSSLAsymmetricKey,other:OpenSSLAsymmetricKey} */
function alexa_pki(string $san = 'echo-api.amazon.com'): array
{
    static $cache = [];
    if (isset($cache[$san])) {
        return $cache[$san];
    }
    $dir = sys_get_temp_dir() . '/fd-alexa-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/o.cnf", "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:true\nkeyUsage=critical,keyCertSign,cRLSign\n"
        . "[leaf]\nbasicConstraints=CA:false\nsubjectAltName=DNS:$san\n");
    $cfg = fn ($ext) => ['config' => "$dir/o.cnf", 'x509_extensions' => $ext, 'digest_alg' => 'sha256'];
    $key = fn () => openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $rk = $key();
    $root = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test Root'], $rk, $cfg('ca')), null, $rk, 30, $cfg('ca'), 1);
    $ik = $key();
    $int = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test Int'], $ik, $cfg('ca')), $root, $rk, 30, $cfg('ca'), 2);
    $lk = $key();
    $leaf = openssl_csr_sign(openssl_csr_new(['commonName' => $san], $lk, $cfg('leaf')), $int, $ik, 30, $cfg('leaf'), 3);
    openssl_x509_export($root, $r);
    openssl_x509_export($int, $i);
    openssl_x509_export($leaf, $l);
    file_put_contents("$dir/root.pem", $r);
    return $cache[$san] = ['dir' => $dir, 'chain' => $l . $i, 'key' => $lk, 'other' => $key()];
}

function alexa_app(?string $chain = null): App
{
    $pki = alexa_pki();
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    $config = Config::fromArray(['db_path' => "$dir/test.db", 'seed_file' => null, 'family_password_hash' => password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]),
        'alexa_skill_id' => ALEXA_SKILL, 'alexa_ca_file' => $pki['dir'] . '/root.pem'], $dir);
    $GLOBALS['alexa_fetched'] = 0;
    // Echte Uhrzeit: das Testzertifikat gilt ab jetzt
    $app = new App($config, static fn () => time(), null, null, function (string $url) use ($pki, $chain) {
        $GLOBALS['alexa_fetched']++;
        same(ALEXA_CERT_URL, $url);
        return $chain ?? $pki['chain'];
    });
    $app->pdo->prepare("UPDATE profiles SET pin_hash = ? WHERE id = (SELECT MIN(id) FROM profiles WHERE role = 'parent')")
        ->execute([password_hash(TEST_PIN, PASSWORD_DEFAULT, ['cost' => 4])]);
    return $app;
}

/** Alexa-Anfrage bauen und (wie Amazon) signieren. */
function alexa_call(App $app, array $request, array $opts = []): \Familie\Response
{
    $body = json_encode([
        'version' => '1.0',
        'session' => ['new' => $opts['new'] ?? true, 'attributes' => $opts['attributes'] ?? [], 'application' => ['applicationId' => $opts['skill'] ?? ALEXA_SKILL]],
        'context' => ['System' => ['application' => ['applicationId' => $opts['skill'] ?? ALEXA_SKILL]]],
        'request' => $request + ['requestId' => 'r1', 'locale' => 'de-DE', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $opts['time'] ?? time())],
    ]);
    $pki = alexa_pki();
    openssl_sign($opts['signed'] ?? $body, $sig, $opts['key'] ?? $pki['key'], OPENSSL_ALGO_SHA256);
    $c = new Client($app);
    return $c->call('POST', '/api/alexa', null, ['Content-Type' => 'application/json; charset=utf-8',
        'SignatureCertChainUrl' => $opts['url'] ?? ALEXA_CERT_URL, 'Signature-256' => base64_encode($sig)], $body);
}

function intent(string $name, array $slots = []): array
{
    $out = [];
    foreach ($slots as $k => $v) {
        $out[$k] = is_array($v) ? ['name' => $k] + $v : ['name' => $k, 'value' => $v];
    }
    return ['type' => 'IntentRequest', 'intent' => ['name' => $name, 'slots' => $out]];
}

function speech(\Familie\Response $r): string
{
    same(200, $r->status, $r->body);
    return json_decode($r->body, true)['response']['outputSpeech']['text'] ?? '';
}

function test_alexa_cert_url_rules(): void
{
    foreach (['https://s3.amazonaws.com/echo.api/echo-api-cert.pem', 'https://s3.amazonaws.com:443/echo.api/echo-api-cert.pem',
        'https://s3.amazonaws.com/echo.api/../echo.api/echo-api-cert.pem', 'HTTPS://s3.Amazonaws.com/echo.api/x.pem'] as $ok) {
        same(true, AlexaVerifier::validCertUrl($ok), $ok);
    }
    foreach (['http://s3.amazonaws.com/echo.api/echo-api-cert.pem', 'https://notamazon.com/echo.api/echo-api-cert.pem',
        'https://s3.amazonaws.com/EcHo.aPi/echo-api-cert.pem', 'https://s3.amazonaws.com/invalid.path/echo-api-cert.pem',
        'https://s3.amazonaws.com:563/echo.api/echo-api-cert.pem', 'https://s3.amazonaws.com/echo.api/../x.pem'] as $bad) {
        same(false, AlexaVerifier::validCertUrl($bad), $bad);
    }
}

function test_alexa_rejects_forged_requests(): void
{
    $app = alexa_app();
    $launch = ['type' => 'LaunchRequest'];
    same(200, alexa_call($app, $launch)->status, 'echte Anfrage');
    same(400, alexa_call($app, $launch, ['key' => alexa_pki()['other']])->status, 'falscher Schlüssel');
    same(400, alexa_call($app, $launch, ['signed' => 'etwas anderes'])->status, 'Inhalt verändert');
    same(400, alexa_call($app, $launch, ['time' => time() - 300])->status, 'zu alt');
    same(400, alexa_call($app, $launch, ['url' => 'https://evil.example/echo.api/c.pem'])->status, 'fremde Zertifikats-Adresse');
    same(400, alexa_call($app, $launch, ['skill' => 'amzn1.ask.skill.fremd'])->status, 'fremder Skill');
    same(1, $GLOBALS['alexa_fetched'], 'Zertifikat wird zwischengespeichert');
    // Zertifikat für einen anderen Namen bzw. ohne vertrauenswürdige Kette
    $wrong = alexa_pki('example.com');
    same(400, alexa_call(alexa_app($wrong['chain']), $launch)->status, 'Zertifikat nicht für echo-api.amazon.com');
    same(400, alexa_call(alexa_app(explode('-----END CERTIFICATE-----', alexa_pki()['chain'])[0] . '-----END CERTIFICATE-----'), $launch)->status,
        'Kette unvollständig');
    // Ohne Skill-ID in der Konfiguration: aus
    same(404, (new Client(new_app()))->call('POST', '/api/alexa', ['request' => []])->status);
}

function test_alexa_adds_and_reads_meals(): void
{
    $app = alexa_app();
    $tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    $text = speech(alexa_call($app, intent('MealAddIntent', ['meal' => 'spaghetti bolognese', 'day' => $tomorrow,
        'slot' => ['value' => 'mittagessen', 'resolutions' => ['resolutionsPerAuthority' => [['status' => ['code' => 'ER_SUCCESS_MATCH'],
            'values' => [['value' => ['name' => 'Mittag', 'id' => 'mittag']]]]]]]])));
    same('Okay, Spaghetti bolognese morgen zum Mittagessen steht im Essensplan.', $text);
    // ohne Tag: heute, ohne Mahlzeit: Abend; Name aus der Liste
    $text = speech(alexa_call($app, intent('MealAddIntent', ['meal' => ['value' => 'kaiserschmarren', 'resolutions' => ['resolutionsPerAuthority' => [
        ['status' => ['code' => 'ER_SUCCESS_MATCH'], 'values' => [['value' => ['name' => 'Kaiserschmarrn', 'id' => 'kaiserschmarrn']]]]]]]])));
    same('Okay, Kaiserschmarrn heute zum Abendessen steht im Essensplan.', $text);
    $plan = (new Client($app))->asParent()->get("/api/meals?from=$tomorrow&days=1")->data()['meals'];
    same([['Spaghetti bolognese', 'mittag', '🍝', 'Alexa']], array_map(fn ($m) => [$m['title'], $m['slot'], $m['image'], $m['created_by']], $plan));
    // Abfragen
    same('Heute gibt es zum Abendessen Kaiserschmarrn.', speech(alexa_call($app, intent('MealQueryIntent'))));
    same('Morgen gibt es zum Mittagessen Spaghetti bolognese.', speech(alexa_call($app, intent('MealQueryIntent', ['day' => $tomorrow]))));
    $later = (new DateTimeImmutable('+20 days', new DateTimeZone('Europe/Berlin')));
    same(true, str_ends_with(speech(alexa_call($app, intent('MealQueryIntent', ['day' => $later->format('Y-m-d')]))), 'steht noch nichts im Essensplan.'));
    // Unklarer Tag (ganze Woche) und fehlendes Gericht: nachfragen
    $r = json_decode(alexa_call($app, intent('MealAddIntent', ['meal' => 'Pizza', 'day' => '2026-W50']))->body, true);
    same(false, $r['response']['shouldEndSession']);
    same(false, json_decode(alexa_call($app, intent('MealAddIntent'))->body, true)['response']['shouldEndSession']);
}

function test_alexa_adds_to_shopping_list(): void
{
    $app = alexa_app();
    same('Milch steht auf der Einkaufsliste.', speech(alexa_call($app, intent('ShoppingAddIntent', ['item' => 'milch']))));
    $items = (new Client($app))->asParent()->get('/api/shopping')->data();
    same(['Milch', 'Alexa'], [$items[0]['title'], $items[0]['added_by']]);
}

function test_alexa_shopping_round(): void
{
    $app = alexa_app();
    $start = json_decode(alexa_call($app, intent('ShoppingStartIntent'))->body, true);
    same(false, $start['response']['shouldEndSession']);
    same(['Dialog.ElicitSlot', 'item', 'ShoppingAddIntent'], [$start['response']['directives'][0]['type'],
        $start['response']['directives'][0]['slotToElicit'], $start['response']['directives'][0]['updatedIntent']['name']]);
    $opts = ['new' => false, 'attributes' => $start['sessionAttributes']];
    $next = json_decode(alexa_call($app, intent('ShoppingAddIntent', ['item' => 'milch und eier']), $opts)->body, true);
    same('Milch und Eier stehen auf der Einkaufsliste. Noch etwas?', $next['response']['outputSpeech']['text']);
    same([false, true], [$next['response']['shouldEndSession'], $next['sessionAttributes']['einkauf']]);
    foreach (['nein', 'nein danke', 'fertig', "das war's", 'das wars'] as $end) {
        same(true, json_decode(alexa_call($app, intent('ShoppingAddIntent', ['item' => $end]), $opts)->body, true)['response']['shouldEndSession'], $end);
    }
    same(true, json_decode(alexa_call($app, intent('AMAZON.FallbackIntent'), $opts)->body, true)['sessionAttributes']['einkauf']);
    same(true, json_decode(alexa_call($app, intent('AMAZON.NoIntent'), $opts)->body, true)['response']['shouldEndSession']);
    $items = (new Client($app))->asParent()->get('/api/shopping')->data();
    same(['Eier', 'Milch'], array_column($items, 'title'));
}

function test_alexa_creates_and_reads_events(): void
{
    $app = alexa_app();
    $tz = new DateTimeZone('Europe/Berlin');
    $day = (new DateTimeImmutable('+3 days', $tz))->format('Y-m-d');
    // Dialog noch nicht fertig: Alexa fragt selbst nach (Delegate)
    $r = json_decode(alexa_call($app, intent('EventAddIntent', ['title' => 'zahnarzt']) + ['dialogState' => 'STARTED'])->body, true);
    same('Dialog.Delegate', $r['response']['directives'][0]['type']);
    // Mit Uhrzeit (Tag in 3 Tagen)
    $text = speech(alexa_call($app, intent('EventAddIntent', ['title' => 'zahnarzt', 'date' => $day, 'time' => '10:30']) + ['dialogState' => 'COMPLETED']));
    same(true, str_starts_with($text, 'Okay, Zahnarzt am ') && str_ends_with($text, ' um 10 Uhr 30 steht im Familienkalender.'), $text);
    // Ohne Uhrzeit: ganztägig
    speech(alexa_call($app, intent('EventAddIntent', ['title' => 'Oma Geburtstag', 'date' => $day])));
    $parent = (new Client($app))->asParent();
    $mine = array_values(array_filter($parent->get("/api/calendar?from=$day&days=1")->data(), fn ($e) => str_starts_with($e['id'], 'app-')));
    same([['Oma Geburtstag', true], ['Zahnarzt', false]], array_map(fn ($e) => [$e['title'], $e['all_day']], $mine));
    $zahn = array_values(array_filter($mine, fn ($e) => $e['title'] === 'Zahnarzt'))[0];
    same("{$day}T10:30:00", substr($zahn['start'], 0, 19));
    same("{$day}T11:30:00", substr($zahn['end'], 0, 19), 'eine Stunde');
    same([], $zahn['profile_ids'], 'ganze Familie');
    // Abfragen: der Tag nennt beide Termine, ganztägige zuerst
    $text = speech(alexa_call($app, intent('EventQueryIntent', ['day' => $day])));
    same(true, (bool) preg_match('/Oma Geburtstag\..*um 10 Uhr 30 Zahnarzt/', $text), $text);
    // ohne Tag: nächste sieben Tage, mit Tagesangabe
    $text = speech(alexa_call($app, intent('EventQueryIntent')));
    // Wie viele Demo-Termine davor liegen, hängt vom Wochentag ab: ab 9 Terminen nennt Alexa nur die ersten 8.
    same(true, (bool) preg_match('/^In den nächsten sieben Tagen stehen (\d+) Termine an: /', $text, $m), $text);
    $count = (int) $m[1];
    same(true, $count >= 2, $text);
    if ($count > 8) {
        same(true, str_ends_with($text, ' Und noch ' . ($count - 8) . ' weitere.'), $text);
        same(8, substr_count(explode(': ', $text, 2)[1], '. '), $text);   // genau 8 genannt
    }
    $listed = str_contains($text, 'um 10 Uhr 30 Zahnarzt');
    same(true, $listed || $count > 8, $text);
    // leerer Tag weit weg
    for ($i = 30; $i < 60; $i++) {   // ein Tag ohne Demo-Termine
        $far = (new DateTimeImmutable("+$i days", $tz))->format('Y-m-d');
        if (!array_filter($parent->get("/api/calendar?from=$far&days=1")->data(), fn ($e) => $e['calendar'] === 'familie')) {
            same(true, str_ends_with(speech(alexa_call($app, intent('EventQueryIntent', ['day' => $far]))), 'steht nichts im Familienkalender.'), 'leerer Tag');
            break;
        }
    }
    // Unvollständig ohne Dialog: Hinweis statt Fehler
    same(false, json_decode(alexa_call($app, intent('EventAddIntent', ['title' => 'Kino']))->body, true)['response']['shouldEndSession']);
}

function test_alexa_never_reads_private_events(): void
{
    $app = alexa_app();
    $text = speech(alexa_call($app, intent('EventQueryIntent')));
    $private = array_filter((new Client($app))->asParent()->get('/api/calendar?days=7')->data(), fn ($e) => $e['calendar'] === 'privat');
    same(true, count($private) > 0, 'Demo-Kalender hat private Termine');
    foreach ($private as $e) {
        same(false, str_contains($text, $e['title']), "privat: {$e['title']}");
    }
}
