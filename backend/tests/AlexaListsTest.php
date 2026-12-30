<?php
declare(strict_types=1);

// Alexa: Listen pflegen, KiTa-Speiseplan, Essensplan einer Woche.

use Familie\Lists;

function alexa_ends(\Familie\Response $r): bool
{
    return json_decode($r->body, true)['response']['shouldEndSession'];
}

function test_alexa_maintains_shopping_list(): void
{
    $app = alexa_app();
    $say = fn (string $i, array $s = []) => speech(alexa_call($app, intent($i, $s)));
    same('Milch, Eier und Butter stehen auf der Einkaufsliste.', $say('ShoppingAddIntent', ['item' => 'milch, eier und butter']));
    same('Brot steht auf der Einkaufsliste. Milch war schon drauf.', $say('ListAddIntent', ['item' => 'brot und milch', 'list' => 'einkaufsliste']));
    same('Einkaufsliste, 4 Einträge: Brot, Eier, Butter und Milch.', $say('ListReadIntent', ['list' => 'einkaufsliste']));
    same('Okay, Milch ist abgehakt.', $say('ListCheckIntent', ['item' => 'milch']));
    same('Okay, Butter ist gelöscht.', $say('ListRemoveIntent', ['item' => 'die butter', 'list' => 'einkaufsliste']));
    same('Kaviar habe ich auf keiner Liste gefunden.', $say('ListCheckIntent', ['item' => 'kaviar']));
    // Abgehaktes kommt wieder auf die Liste, statt doppelt
    same('Milch steht auf der Einkaufsliste.', $say('ShoppingAddIntent', ['item' => 'milch']));
    $lists = new Lists($app->pdo);
    same(3, count($lists->items($lists->shoppingId(), true)));
    $say('ListCheckIntent', ['item' => 'eier']);
    same('Einkaufsliste: ein abgehakter Eintrag entfernt.', $say('ListClearDoneIntent', ['list' => 'einkauf']));
    $say('ShoppingAddIntent', ['item' => 'preiselbeeren']);
    same('Reis habe ich auf keiner Liste gefunden.', $say('ListCheckIntent', ['item' => 'reis']));
    $say('ListRemoveIntent', ['item' => 'preiselbeeren']);
    // Mehrdeutig: nachfragen, nichts ändern
    $say('ShoppingAddIntent', ['item' => 'apfelsaft und apfelmus']);
    $r = alexa_call($app, intent('ListRemoveIntent', ['item' => 'apfel']));
    same(false, alexa_ends($r));
    check(str_starts_with(speech($r), 'Was genau meinst du: '), speech($r));
    same(4, count($lists->items($lists->shoppingId(), true)));
}

function test_alexa_other_lists(): void
{
    $app = alexa_app();
    $say = fn (string $i, array $s = []) => speech(alexa_call($app, intent($i, $s)));
    $r = json_decode(alexa_call($app, intent('ListCreateIntent') + ['dialogState' => 'STARTED'])->body, true);
    same('Dialog.Delegate', $r['response']['directives'][0]['type'], 'Alexa fragt nach dem Namen');
    check(str_starts_with($say('ListCreateIntent', ['name' => 'baumarkt']), 'Okay, die Liste Baumarkt ist angelegt.'));
    same('Die Liste Baumarkt gibt es schon.', $say('ListCreateIntent', ['name' => 'Baumarkt Liste']));
    same('Schrauben steht auf der Liste Baumarkt.', $say('ListAddIntent', ['item' => 'schrauben', 'list' => 'bau markt']));
    same('Liste Baumarkt, ein Eintrag: Schrauben.', $say('ListReadIntent', ['list' => 'baumarkt']));
    same('Okay, Schrauben ist abgehakt.', $say('ListCheckIntent', ['item' => 'schrauben']), 'findet es auch ohne Listennamen');
    same('Liste Baumarkt: alles abgehakt.', $say('ListReadIntent', ['list' => 'baumarkt']));
    check(str_starts_with($say('ListReadIntent', ['list' => 'garage']), 'Eine Liste Garage gibt es nicht.'));
    // Vorlage gleichen Namens wird kopiert, die Vorlage selbst bleibt
    same('Okay, die Liste Packliste Urlaub ist angelegt, mit 7 Einträgen aus der Vorlage.', $say('ListCreateIntent', ['name' => 'packliste urlaub']));
    same('Badehose steht auf der Liste Packliste Urlaub.', $say('ListAddIntent', ['item' => 'badehose', 'list' => 'packliste']));
    $packs = array_values(array_filter((new Lists($app->pdo))->all(), fn ($l) => $l['name'] === 'Packliste Urlaub'));
    same([[false, 8], [true, 7]], array_map(fn ($l) => [$l['template'], $l['total_count']], $packs));
    same('Ihr habt: Einkaufsliste, Liste Baumarkt und Packliste Urlaub mit 8 offenen.', $say('ListsQueryIntent'));
}

function test_alexa_conversation_stays_open(): void
{
    $app = alexa_app();
    same(true, alexa_ends(alexa_call($app, intent('ShoppingAddIntent', ['item' => 'milch']))));
    same(false, alexa_ends(alexa_call($app, intent('ShoppingAddIntent', ['item' => 'eier']), ['new' => false])), 'nach „öffne Familienplaner“');
}

function test_alexa_reads_kita_plan(): void
{
    $app = alexa_app();
    $tz = new DateTimeZone('Europe/Berlin');
    $kids = $app->pdo->query("SELECT id FROM profiles WHERE role = 'child' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $app->pdo->prepare("UPDATE profiles SET name = 'Emma' WHERE id = ?")->execute([$kids[0]]);
    $app->pdo->prepare("UPDATE profiles SET name = 'Mathilda' WHERE id = ?")->execute([$kids[1]]);
    $tomorrow = (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');
    $add = $app->pdo->prepare('INSERT INTO kita_days (profile_id, day, dishes, veggie, note) VALUES (?, ?, ?, ?, ?)');
    $add->execute([$kids[0], $tomorrow, '["Nudeln","Apfel"]', '[]', '']);
    $add->execute([$kids[1], $tomorrow, '[]', '["Linsensuppe"]', '']);
    $say = fn (array $s = []) => speech(alexa_call($app, intent('KitaQueryIntent', $s)));
    same('Morgen in der KiTa. Emma: Nudeln und Apfel. Mathilda: Linsensuppe.', $say(['day' => $tomorrow]));
    same('Morgen in der KiTa. Mathilda: Linsensuppe.', $say(['day' => $tomorrow, 'child' => 'Matilda']), 'ähnlich klingender Name');
    same('Heute in der KiTa. Emma: kein KiTa-Essen eingetragen.', $say(['child' => 'emma']));
    same('Für Gustav kenne ich keinen KiTa-Speiseplan.', $say(['child' => 'gustav']));
}

function test_alexa_reads_meals_of_a_week(): void
{
    $app = alexa_app();
    $day = new DateTimeImmutable('+7 days', new DateTimeZone('Europe/Berlin'));
    speech(alexa_call($app, intent('MealAddIntent', ['meal' => 'pizza', 'day' => $day->format('Y-m-d')])));
    $text = speech(alexa_call($app, intent('MealQueryIntent', ['day' => $day->format('o-\WW')])));
    check(str_ends_with($text, ' Pizza.'), $text);
}
