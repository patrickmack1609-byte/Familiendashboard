<?php
declare(strict_types=1);

// Einkaufsliste nach dem Weg durch den Markt.

use Familie\Aisles;

function test_aisles_first_and_last(): void
{
    same(0, Aisles::of('Äpfel')['rank']);
    same('Obst & Gemüse', Aisles::of('Äpfel')['name']);
    $frozen = Aisles::of('Pommes');
    same('Tiefkühl', $frozen['name']);
    check($frozen['rank'] > Aisles::of('Dings')['rank'], 'Unbekanntes noch vor Tiefkühl');
    check(Aisles::of('Dings')['rank'] > Aisles::of('Klopapier')['rank'], 'Unbekanntes nach allem Bekannten');
}

function test_aisles_know_our_words(): void
{
    $expected = [
        'Obst & Gemüse' => ['Obst', 'Gemüse', '2 Gurken', 'rote Paprika', 'Weintrauben', 'Wassermelone', 'Eisbergsalat', 'Grüne Bohnen', 'Lauch / Frühlingszwiebeln', 'Salat / Spinat', 'TOMATEN'],
        'Kühlregal' => ['Tortellini', 'Schupfnudeln', 'Maultaschen / Tortellini', 'Pizzateig', 'Tofu / Veggie', 'Kartoffelsalat', 'Eiersalat'],
        'Brot, Backwaren & Eier' => ['Eier', 'Bio-Eier', 'Brot', 'Semmeln', 'Brezen', 'Toastbrotscheiben', 'Käsekuchen', 'Muffins'],
        'Wurst, Fleisch & Fisch' => ['Schweinefleisch', 'Rinderhackfleisch', 'Leberkäse', 'Hähnchenbrust', 'Lachs'],
        'Käse' => ['Käse', 'Bergkäse', 'Käse für die Pizza', 'Camembert / Ofenkäse', 'Grana Padano'],
        'Milchprodukte' => ['Milch', 'H-Milch 3,5 %', 'Butter', 'Joghurt Erdbeere', 'Erdbeer Joghurt', 'Milchreis', 'Crème fraîche'],
        'Frühstück, Kaffee & Tee' => ['Kaffee', 'Kaffee Bohnen', 'Tee', 'Haferflocken / Müsli'],
        'Backzutaten' => ['Mehl', 'Puderzucker'],
        'Nudeln, Reis & Konserven' => ['Nudeln', 'Reis', 'Gemüsebrühe', 'passierte Tomaten', 'Tomatenmark', 'Kichererbsen', 'Sonnenblumenöl', 'Gewürzgurken'],
        'Süßes & Snacks' => ['Butterkekse', 'Milchschokolade', 'Kartoffelchips', 'Nüsse / Nussmix', 'Reiswaffeln / Flips'],
        'Getränke' => ['Apfelsaft', 'Eistee', 'Sprudelwasser', 'Weißbier'],
        'Drogerie & Baby' => ['Windeln', 'Babymilch', 'Zahnpasta', 'Taschentücher / Feuchttücher'],
        'Haushalt' => ['Klopapier', 'Spülmaschinentabs', 'Müllbeutel', 'Backpapier / Folie'],
        'Tiefkühl' => ['Eis', 'Vanilleeis', 'Pizza', 'Tiefkühlpizza', 'TK-Himbeeren', 'Himbeeren (TK)', 'gefrorene Beeren', 'Fischstäbchen', 'Tiefkühlgemüse / Beilagen'],
        'Sonstiges' => ['Bäckerei', 'Geschenk', '???'],
    ];
    foreach ($expected as $aisle => $titles) {
        foreach ($titles as $title) {
            same($aisle, Aisles::of($title)['name'], $title);
        }
    }
}

/** Was die App selbst vorschlägt (aus den Bons), muss einsortiert werden können. */
function test_aisles_know_all_suggested_products(): void
{
    $rules = (new ReflectionClassConstant(Familie\Products::class, 'RULES'))->getValue();
    foreach (array_filter(array_unique(array_column($rules, 1))) as $name) {
        check(Aisles::of($name)['name'] !== 'Sonstiges', "$name hat keine Abteilung");
    }
}

function test_shopping_list_is_sorted_by_aisle(): void
{
    $c = client()->asParent();
    $id = $c->get('/api/lists')->data()[0]['id'];
    $items = [];
    foreach (['Pizza', 'Klopapier', 'Milch', 'Bananen', 'Butter', 'Dings', 'Eier', 'Tortellini', 'Gurke'] as $title) {
        $items[$title] = $c->post("/api/lists/$id/items", ['title' => $title])->data();
    }
    $order = fn () => array_column($c->get("/api/lists/$id")->data()['items'], 'title');
    same(['Gurke', 'Bananen', 'Tortellini', 'Eier', 'Butter', 'Milch', 'Klopapier', 'Dings', 'Pizza'], $order());
    same('Obst & Gemüse', $c->get("/api/lists/$id")->data()['items'][0]['aisle']['name']);

    $c->patch("/api/lists/$id/items/{$items['Gurke']['id']}", ['done' => true]);
    same(['Bananen', 'Tortellini', 'Eier', 'Butter', 'Milch', 'Klopapier', 'Dings', 'Pizza', 'Gurke'], $order(), 'Abgehaktes ganz unten');
}

function test_own_lists_keep_their_order(): void
{
    $c = client()->asParent();
    $id = $c->post('/api/lists', ['name' => 'Grillfest'])->data()['id'];
    foreach (['Pizza', 'Bananen'] as $title) {
        $c->post("/api/lists/$id/items", ['title' => $title]);
    }
    $items = $c->get("/api/lists/$id")->data()['items'];
    same(['Pizza', 'Bananen'], array_column($items, 'title'));
    check(!isset($items[0]['aisle']), 'keine Abteilungen in eigenen Listen');
}
