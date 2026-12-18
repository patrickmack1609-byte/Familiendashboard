<?php
declare(strict_types=1);

// Was wir gern kochen (Cookidoo): Kinder-Essenswünsche mit Foto und Vorschläge im Essensplan.

use Familie\Recipes;

/** Testrezepte wie in der privaten rezepte.json (heute ist der 10.12.2026). */
function import_recipes(Familie\App $app): void
{
    $recipes = new Recipes($app->pdo, new DateTimeImmutable('2026-12-10'));
    foreach ([
        // alle 3 Wochen, zuletzt vor 7 Wochen: fällig
        ['id' => 'r781675', 'title' => 'Nudel-Schinken-Gratin', 'kid_title' => 'Nudel-Auflauf', 'image' => '🍝', 'kids' => true,
            'cooked' => ['2026-09-01', '2026-09-22', '2026-10-13', '2026-10-22']],
        // Winteressen, zuletzt vor 2 Tagen
        ['id' => 'r51923', 'title' => 'Kürbiscremesuppe', 'kid_title' => 'Kürbissuppe', 'image' => '🎃', 'kids' => true,
            'cooked' => ['2025-12-01', '2025-12-15', '2026-11-20', '2026-12-08']],
        // Sommer, nicht für Kinder
        ['id' => 'r132404', 'title' => 'Gazpacho Andalusia', 'kid_title' => 'Gazpacho', 'image' => '🍅', 'kids' => false,
            'cooked' => ['2026-06-25', '2026-07-10']],
        // nur einmal gekocht: kein Favorit
        ['id' => 'r47939', 'title' => 'Spaghetti Carbonara', 'kid_title' => 'Spaghetti', 'image' => '🍝', 'kids' => true, 'cooked' => ['2026-12-01']],
        // gemerkt, noch nie gekocht
        ['id' => 'r257989', 'title' => 'Chicken Nuggets', 'kid_title' => 'Chicken Nuggets', 'image' => '🍗', 'kids' => true, 'saved' => true, 'cooked' => []],
    ] as $r) {
        $recipes->import($r);
    }
}

function test_recipe_import_is_repeatable(): void
{
    $app = new_app();
    $recipes = new Recipes($app->pdo, new DateTimeImmutable('2026-12-10'));
    same(2, $recipes->import(['id' => 'r1', 'title' => 'Eintopf', 'cooked' => ['2026-12-01', '2026-12-05']]));
    same(1, $recipes->import(['id' => 'r1', 'title' => 'Eintopf', 'cooked' => ['2026-12-01', '2026-12-05', '2026-12-08']]), 'nur neue Tage');
    try {
        $recipes->import(['id' => '../x', 'title' => 'Böse']);
        same(true, false, 'ungültige id');
    } catch (Familie\HttpError $e) {
        same(400, $e->status);
    }
}

function test_kid_favorites_only_kids_dishes_cooked_often(): void
{
    $app = new_app();
    import_recipes($app);
    $favs = client($app)->asChild()->get('/api/recipes/kid-favorites')->data();
    same(['Nudel-Auflauf', 'Kürbissuppe'], array_column($favs, 1));
    same(['🍝', 'Nudel-Schinken-Gratin'], [$favs[0][0], $favs[0][2]], 'ohne Foto: Emoji, dazu der Rezepttitel');

    $app->pdo->exec("UPDATE recipes SET photo = 'r781675.jpg' WHERE id = 'r781675'");
    same('/api/recipes/r781675/photo', client($app)->asChild()->get('/api/recipes/kid-favorites')->data()[0][0], 'mit Foto');
}

function test_meal_wish_with_photo_lands_in_meal_plan(): void
{
    $app = new_app();
    import_recipes($app);
    $kid = client($app)->asChild();
    $wish = $kid->post('/api/wishes', ['kind' => 'meal', 'title' => 'Nudel-Schinken-Gratin', 'image' => '/api/recipes/r781675/photo', 'when' => 'morgen'])->data();
    same('/api/recipes/r781675/photo', $wish['image']);
    same('⭐', $kid->post('/api/wishes', ['kind' => 'meal', 'title' => 'X', 'image' => '/api/fremd/bild', 'when' => 'bald'])->data()['image'], 'nur eigene Fotos');

    $parent = client($app)->asParent();
    $parent->patch("/api/wishes/{$wish['id']}", ['status' => 'accepted', 'date' => '2026-12-11', 'slot' => 'mittag']);
    $meal = $parent->get('/api/meals?from=2026-12-11&days=1')->data()['meals'][0];
    same(['Nudel-Schinken-Gratin', '/api/recipes/r781675/photo'], [$meal['title'], $meal['image']]);
}

function test_meal_plan_suggestions(): void
{
    $app = new_app();
    import_recipes($app);
    $parent = client($app)->asParent();
    $s = $parent->get('/api/recipes/suggestions?from=2026-12-14')->data();
    $titles = array_column($s['favorites'], 'title');
    same('Nudel-Schinken-Gratin', $titles[0], 'fällig zuerst');
    same(true, $s['favorites'][0]['due']);
    same('Lange nicht gekocht', $s['favorites'][0]['reason']);
    same(false, in_array('Kürbiscremesuppe', $titles, true), 'erst vor 6 Tagen gekocht');
    same(false, in_array('Spaghetti Carbonara', $titles, true), 'nur einmal gekocht');
    same(['Chicken Nuggets'], array_column($s['new'], 'title'));

    // Im Plan der Woche steht schon das Gratin: dann nicht noch einmal vorschlagen
    $parent->post('/api/meals', ['day' => '2026-12-16', 'slot' => 'abend', 'title' => 'Nudel-Schinken-Gratin']);
    same(false, in_array('Nudel-Schinken-Gratin', array_column($parent->get('/api/recipes/suggestions?from=2026-12-14')->data()['favorites'], 'title'), true));

    // Im Sommer passt Gazpacho, die Kürbissuppe ist wieder dabei
    $summer = array_column($parent->get('/api/recipes/suggestions?from=2027-06-28')->data()['favorites'], 'reason', 'title');
    same('Passt zur Jahreszeit', $summer['Gazpacho Andalusia'] ?? null);

    same(200, client($app)->asKitchen()->get('/api/recipes/suggestions')->status, 'auch an der Küche');
    same(403, client($app)->asChild()->get('/api/recipes/suggestions')->status, 'Kinder planen nicht');
}

function test_meal_plan_counts_as_cooking(): void
{
    $app = new_app();
    import_recipes($app);
    $parent = client($app)->asParent();
    // Spaghetti Carbonara war nur einmal da; noch zweimal im Essensplan der App → Lieblingsessen
    $parent->post('/api/meals', ['day' => '2026-12-03', 'slot' => 'abend', 'title' => 'Spaghetti Carbonara']);
    $favs = array_column(client($app)->asChild()->get('/api/recipes/kid-favorites')->data(), 1);
    same(true, in_array('Spaghetti', $favs, true));
}

function test_recipe_photo_only_for_devices(): void
{
    $app = new_app();
    import_recipes($app);
    same(404, client($app)->asChild()->get('/api/recipes/r781675/photo')->status, 'noch kein Foto');
    same(401, client($app)->get('/api/recipes/r781675/photo')->status, 'nicht angemeldet');
}
