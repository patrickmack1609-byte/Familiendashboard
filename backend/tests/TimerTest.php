<?php
declare(strict_types=1);

// Küchen-Timer: per Alexa stellen, am Küchen-Display abfragen und beenden.

use Familie\Timers;

function test_timer_duration(): void
{
    foreach (['PT3M' => 180, 'PT1H30M' => 5400, 'PT90S' => 90, 'P1D' => 86400, 'PT1H' => 3600] as $iso => $s) {
        same($s, Timers::parse($iso), $iso);
    }
    foreach (['', 'P', 'PT', 'PT0S', '3 Minuten', 'P2W', '?'] as $bad) {
        same(null, Timers::parse($bad), $bad);
    }
    same('3 Minuten', Timers::spoken(180));
    same('eine Stunde und 30 Minuten', Timers::spoken(5400));
    same('eine Stunde, eine Minute und eine Sekunde', Timers::spoken(3661));
}

function test_alexa_sets_timer_for_kitchen(): void
{
    $app = alexa_app();
    $kitchen = (new Client($app))->asKitchen();
    same(['enabled' => true, 'timers' => []], $kitchen->get('/api/timers')->data());
    same('Okay, 3 Minuten auf dem Küchendisplay.', speech(alexa_call($app, intent('TimerSetIntent', ['duration' => 'PT3M']))));
    same('Okay, Nudeln: 9 Minuten auf dem Küchendisplay.', speech(alexa_call($app, intent('TimerSetIntent', ['duration' => 'PT9M', 'label' => 'nudeln']))));
    $timers = $kitchen->get('/api/timers')->data()['timers'];
    same([['', 180], ['Nudeln', 540]], array_map(fn ($t) => [$t['label'], $t['seconds']], $timers));
    check($timers[0]['remaining'] > 170 && $timers[0]['remaining'] <= 180, 'Restzeit');
    check(str_starts_with(speech(alexa_call($app, intent('TimerQueryIntent'))), 'Noch '), 'Abfrage');
    // Mehrere: nachfragen statt raten; mit Namen gezielt
    same(false, json_decode(alexa_call($app, intent('TimerCancelIntent'))->body, true)['response']['shouldEndSession']);
    same('Einen Timer für Pizza gibt es nicht.', speech(alexa_call($app, intent('TimerCancelIntent', ['label' => 'pizza']))));
    same('Okay, der Timer ist aus.', speech(alexa_call($app, intent('TimerCancelIntent', ['label' => 'nudeln']))));
    same(200, $kitchen->delete("/api/timers/{$timers[0]['id']}")->status);
    same([], $kitchen->get('/api/timers')->data()['timers']);
    same('Auf dem Küchendisplay läuft kein Timer.', speech(alexa_call($app, intent('TimerCancelAllIntent'))));
    // Ohne Dauer nachfragen, zu lang ablehnen
    same(false, json_decode(alexa_call($app, intent('TimerSetIntent'))->body, true)['response']['shouldEndSession']);
    same('Ein Timer kann höchstens 24 Stunden laufen.', speech(alexa_call($app, intent('TimerSetIntent', ['duration' => 'P3D']))));
}

function test_ringing_timer_stops_first_and_expires(): void
{
    $app = alexa_app();
    (new Timers($app->pdo, time() - 100))->start(60, 'Eier');      // klingelt seit 40 s
    (new Timers($app->pdo, time()))->start(300, 'Reis');
    same('Okay, der Timer ist aus.', speech(alexa_call($app, intent('TimerCancelIntent'))));
    same(['Reis'], array_column((new Timers($app->pdo, time()))->all(), 'label'));
    same([], (new Timers($app->pdo, time() + 1000))->all(), 'nach 10 Minuten weg');
}

function test_timers_need_kitchen_or_parent(): void
{
    $app = new_app();
    same(401, (new Client($app))->get('/api/timers')->status);
    same(false, (new Client($app))->asKitchen()->get('/api/timers')->data()['enabled'], 'ohne Skill-ID');
}

function test_alexa_model_matches_intents(): void
{
    $model = json_decode((string) file_get_contents(__DIR__ . '/../../deploy/alexa/skill-de-DE.json'), true, 32, JSON_THROW_ON_ERROR)['interactionModel']['languageModel'];
    $code = (string) file_get_contents(__DIR__ . '/../src/Alexa.php');
    $types = array_column($model['types'], 'name');
    $seen = [];
    foreach ($model['intents'] as $i) {
        check(str_starts_with($i['name'], 'AMAZON.') || str_contains($code, "'{$i['name']}' =>"), "{$i['name']} fehlt in Alexa.php");
        $slots = array_column($i['slots'] ?? [], 'type', 'name');
        foreach ($slots as $type) {
            check(str_starts_with($type, 'AMAZON.') || in_array($type, $types, true), "Typ $type fehlt");
        }
        foreach ($i['samples'] as $s) {
            check(!isset($seen[mb_strtolower($s)]), "doppelter Satz: $s");
            $seen[mb_strtolower($s)] = true;
            check(!preg_match('/[0-9.,:!?]/', $s), "unerlaubtes Zeichen: $s");
            preg_match_all('/\{(\w+)\}/', $s, $m);
            check(array_diff($m[1], array_keys($slots)) === [], "unbekannter Slot: $s");
        }
    }
}
