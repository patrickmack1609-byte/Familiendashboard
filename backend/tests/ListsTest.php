<?php
declare(strict_types=1);

// Eigene Listen (Packlisten), Vorlagen und die Einkaufsliste als eine der Listen.

use Familie\App;
use Familie\Config;

/** @return array<string,mixed> */
function list_by_name(Client $c, string $name): array
{
    foreach ($c->get('/api/lists')->data() as $l) {
        if ($l['name'] === $name) {
            return $l;
        }
    }
    throw new TestFailure("Liste $name fehlt");
}

function test_lists_overview(): void
{
    $lists = client()->asParent()->get('/api/lists')->data();
    same('shopping', $lists[0]['kind'], 'Einkaufsliste zuerst');
    same('Einkaufsliste', $lists[0]['name']);
    $templates = array_column(array_filter($lists, fn ($l) => $l['template']), 'name');
    same(['Packliste Urlaub', 'Schwimmtasche'], array_values($templates));
    same(7, list_by_name(client()->asParent(), 'Packliste Urlaub')['open_count']);
}

function test_lists_not_for_children(): void
{
    $c = client()->asChild();
    same(403, $c->get('/api/lists')->status);
    same(403, $c->post('/api/lists', ['name' => 'Heimlich'])->status);
    same(401, client()->login()->get('/api/lists')->status);
}

function test_list_from_template_has_unchecked_copies(): void
{
    $c = client()->asParent();
    $template = list_by_name($c, 'Schwimmtasche');
    $items = $c->get("/api/lists/{$template['id']}")->data()['items'];
    $c->patch("/api/lists/{$template['id']}/items/{$items[0]['id']}", ['done' => true]);

    $r = $c->post('/api/lists', ['from_id' => $template['id'], 'name' => 'Schwimmen Samstag']);
    same(201, $r->status);
    $copy = $r->data();
    same('Schwimmen Samstag', $copy['name']);
    same(false, $copy['template']);
    same('🏊', $copy['icon'], 'Symbol aus der Vorlage');
    same(array_column($items, 'title'), array_column($copy['items'], 'title'), 'gleiche Reihenfolge');
    same([false], array_values(array_unique(array_column($copy['items'], 'done'))));
    same('Elternteil 1', $copy['created_by']);
}

function test_list_crud_and_reset(): void
{
    $c = client()->asParent();
    $list = $c->post('/api/lists', ['name' => 'Kita-Tasche', 'icon' => '🎒'])->data();
    same([], $list['items']);
    $a = $c->post("/api/lists/{$list['id']}/items", ['title' => 'Wechselsachen'])->data();
    $b = $c->post("/api/lists/{$list['id']}/items", ['title' => 'Trinkflasche', 'quantity' => '1'])->data();
    same(400, $c->post("/api/lists/{$list['id']}/items", ['title' => ' '])->status);
    same(true, $c->patch("/api/lists/{$list['id']}/items/{$a['id']}", ['done' => true])->data()['done']);
    same('Brotdose', $c->patch("/api/lists/{$list['id']}/items/{$b['id']}", ['title' => 'Brotdose'])->data()['title']);

    $got = $c->get("/api/lists/{$list['id']}")->data();
    same(['Brotdose', 'Wechselsachen'], array_column($got['items'], 'title'), 'offene zuerst');
    same(1, $got['open_count']);

    $reset = $c->post("/api/lists/{$list['id']}/reset")->data();
    same(2, $reset['open_count']);
    same(['Wechselsachen', 'Brotdose'], array_column($reset['items'], 'title'), 'wieder in Reihenfolge');

    $renamed = $c->patch("/api/lists/{$list['id']}", ['name' => 'Kita', 'template' => true])->data();
    same('Kita', $renamed['name']);
    same(true, $renamed['template']);

    same(['deleted' => $list['id']], $c->delete("/api/lists/{$list['id']}")->data());
    same(404, $c->get("/api/lists/{$list['id']}")->status);
    $count = $c->app->pdo->prepare('SELECT COUNT(*) FROM list_items WHERE list_id = ?');
    $count->execute([$list['id']]);
    same(0, (int) $count->fetchColumn(), 'Einträge mit gelöscht');
}

function test_list_clear_done(): void
{
    $c = client()->asParent();
    $id = list_by_name($c, 'Packliste Urlaub')['id'];
    $items = $c->get("/api/lists/$id")->data()['items'];
    $c->patch("/api/lists/$id/items/{$items[0]['id']}", ['done' => true]);
    same(['deleted' => 1], $c->delete("/api/lists/$id/items/done")->data());
    same(6, $c->get("/api/lists/$id")->data()['total_count']);
}

function test_item_must_belong_to_list(): void
{
    $c = client()->asParent();
    $swim = list_by_name($c, 'Schwimmtasche')['id'];
    $trip = list_by_name($c, 'Packliste Urlaub')['id'];
    $item = $c->get("/api/lists/$swim")->data()['items'][0];
    same(404, $c->patch("/api/lists/$trip/items/{$item['id']}", ['done' => true])->status);
    same(404, $c->delete("/api/shopping/{$item['id']}")->status, 'nicht über die Einkaufsliste');
}

function test_shopping_list_is_protected(): void
{
    $c = client()->asParent();
    $id = $c->get('/api/lists')->data()[0]['id'];
    same(409, $c->delete("/api/lists/$id")->status);
    same(409, $c->patch("/api/lists/$id", ['template' => true])->status);
    same(400, $c->post('/api/lists', ['name' => ''])->status);
    same(404, $c->post('/api/lists', ['from_id' => 999])->status);
}

function test_shopping_endpoints_use_shopping_list(): void
{
    $c = client()->asParent();
    $item = $c->post('/api/shopping', ['title' => 'Äpfel', 'quantity' => '1 kg'])->data();
    $list = $c->get('/api/lists')->data()[0];
    same($list['id'], $item['list_id']);
    same(['Äpfel'], array_column($c->get("/api/lists/{$list['id']}")->data()['items'], 'title'));
    $c->post("/api/lists/{$list['id']}/items", ['title' => 'Brot']);
    same(['Äpfel', 'Brot'], array_column($c->get('/api/shopping')->data(), 'title'), 'Obst vor Brot');
}

function test_renamed_item_moves_to_its_aisle(): void
{
    $c = client()->asParent();
    $id = $c->get('/api/lists')->data()[0]['id'];
    $item = $c->post("/api/lists/$id/items", ['title' => 'Freche'])->data();   // von Alexa falsch verstanden
    same('Sonstiges', $c->get("/api/lists/$id")->data()['items'][0]['aisle']['name']);
    foreach (['Creme fraiche', 'Crème fraîche'] as $title) {
        $changed = $c->patch("/api/lists/$id/items/{$item['id']}", ['title' => $title, 'quantity' => '2 Becher'])->data();
        same([$title, '2 Becher', false], [$changed['title'], $changed['quantity'], $changed['done']]);
        same('Milchprodukte', $c->get("/api/lists/$id")->data()['items'][0]['aisle']['name']);
    }
    same(400, $c->patch("/api/lists/$id/items/{$item['id']}", ['title' => ' '])->status);
}

function test_old_shopping_table_is_migrated(): void
{
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    mkdir($dir);
    $old = new PDO("sqlite:$dir/test.db");
    $old->exec("CREATE TABLE shopping_items (id INTEGER PRIMARY KEY, title TEXT NOT NULL, quantity TEXT NOT NULL DEFAULT '',
        done INTEGER NOT NULL DEFAULT 0, added_by TEXT NOT NULL DEFAULT 'app', created_at TEXT NOT NULL DEFAULT (datetime('now')), done_at TEXT)");
    $old->exec("CREATE TABLE sessions (token_hash TEXT PRIMARY KEY, created_at INTEGER NOT NULL, expires_at INTEGER NOT NULL,
        profile_id INTEGER, parent_until INTEGER, parent_remember INTEGER NOT NULL DEFAULT 0)");
    $old->exec("INSERT INTO shopping_items (title, quantity, done) VALUES ('Milch', '2', 0), ('Butter', '', 1)");
    $old = null;

    $app = new App(Config::fromArray(['db_path' => "$dir/test.db", 'seed_file' => null], $dir));
    $tables = $app->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    check(!in_array('shopping_items', $tables, true), 'alte Tabelle entfernt');
    $rows = $app->pdo->query("SELECT i.title, i.done FROM list_items i JOIN lists l ON l.id = i.list_id WHERE l.kind = 'shopping' ORDER BY i.id")->fetchAll();
    same([['title' => 'Milch', 'done' => 0], ['title' => 'Butter', 'done' => 1]], $rows);
    $columns = array_column($app->pdo->query('PRAGMA table_info(sessions)')->fetchAll(), 'name');
    check(in_array('kitchen', $columns, true), 'Spalte kitchen ergänzt');
}
