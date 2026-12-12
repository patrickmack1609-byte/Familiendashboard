<?php
declare(strict_types=1);

// Was wir einkaufen: Kassenbon-Posten → Vorschläge für Einkaufsliste und Kinder-Wünsche.

use Familie\Products;

/** Bon mit Posten wie auf dem REWE-Bon. */
function bon(string $date, array $raws, string $key = ''): array
{
    return ['bought_on' => $date, 'store' => 'REWE', 'total_cents' => 1000, 'key' => $key ?: "$date|1|10,00",
        'lines' => array_map(fn ($r) => ['raw' => $r, 'quantity' => 1, 'price_cents' => 100], $raws)];
}

function test_products_from_receipt_text(): void
{
    same('Milch', Products::normalize('H-MILCH 3,5%')['name']);
    same('Bärlauch-Käse', Products::normalize('BAERL. SCHEIBEN')['name']);
    same('Fruchtchips', Products::normalize('ERDBEERCHIPS BIO')['name']);
    same('Chips', Products::normalize('LAYS RED PAPRIKA')['name'], 'nicht Paprika');
    same('Reiswaffeln / Flips', Products::normalize('REISWAFFEL APFEL')['name'], 'nicht Äpfel');
    same('Paprika', Products::normalize('PAPRIKA ORANGE')['name'], 'nicht Mandarinen');
    same(null, Products::normalize('PFAND 0,15 EUR'));
    same(true, Products::normalize('SALAMISTICKS BIO')['kids']);
    same('Bio Chia Samen', Products::normalize('BIO CHIA SAMEN')['name'], 'unbekannt: lesbar gemacht');
}

function test_import_counts_each_receipt_once(): void
{
    $app = new_app();
    $parent = client($app)->asParent();
    same(201, $parent->post('/api/purchases', bon('2026-11-02', ['H-MILCH 3,5%', 'BANANE BIO']))->status);
    same(200, $parent->post('/api/purchases', bon('2026-11-02', ['H-MILCH 3,5%', 'BANANE BIO']))->status, 'derselbe Bon');
    same(400, $parent->post('/api/purchases', bon('2026-13-01', ['X']))->status);
    same(1, $parent->get('/api/purchases/stats')->data()['receipts']);
    same(403, client($app)->asChild()->post('/api/purchases', bon('2026-11-03', ['BUTTER']))->status, 'nur Eltern');
}

function test_suggestions_due_first_and_skip_items_on_list(): void
{
    $app = new_app();   // heute: 10.12.2026
    $parent = client($app)->asParent();
    // Milch jede Woche, zuletzt vor 2 Tagen (nicht fällig); Bananen alle 7 Tage, zuletzt vor 10 Tagen (fällig)
    foreach (['2026-11-11', '2026-11-18', '2026-11-25', '2026-11-30'] as $i => $d) {
        $parent->post('/api/purchases', bon($d, ['H-MILCH 3,5%', 'BANANE BIO', 'SALAMISTICKS BIO'], "b$i"));
    }
    foreach (['2026-12-02', '2026-12-08'] as $i => $d) {
        $parent->post('/api/purchases', bon($d, ['H-MILCH 1,5%'], "m$i"));
    }
    $s = $parent->get('/api/purchases/suggestions')->data();
    same('Bananen', $s[0]['name'], 'fällig zuerst');
    same(true, $s[0]['due']);
    $milk = array_values(array_filter($s, fn ($p) => $p['name'] === 'Milch'))[0];
    same(false, $milk['due']);
    same(6, $milk['receipts']);

    $parent->post('/api/shopping', ['title' => 'Bananen (bio)']);
    same(false, in_array('Bananen', array_column($parent->get('/api/purchases/suggestions')->data(), 'name'), true), 'steht schon auf der Liste');
    same(200, client($app)->asKitchen()->get('/api/purchases/suggestions')->status, 'auch an der Küche');
}

function test_kid_favorites_only_kid_products(): void
{
    $app = new_app();
    $parent = client($app)->asParent();
    foreach (range(1, 3) as $i) {
        $parent->post('/api/purchases', bon("2026-11-0$i", ['SALAMISTICKS BIO', 'SPUELMITTEL ALOE', 'HEIDELBEERE PR.'], "k$i"));
    }
    $fav = client($app)->asChild()->get('/api/purchases/kid-favorites')->data();
    same([['🥓', 'Salamisticks'], ['🫐', 'Heidelbeeren']], $fav);
}

function test_long_missing_products_are_not_due(): void
{
    $app = new_app();   // heute: 10.12.2026
    $parent = client($app)->asParent();
    // Heidelbeeren nur im Sommer, danach 6 Einkäufe ohne: nicht mehr fällig, kommen hinter Milch
    foreach (['2026-07-01', '2026-07-08', '2026-07-15'] as $i => $d) {
        $parent->post('/api/purchases', bon($d, ['HEIDELBEERE PR.', 'H-MILCH 3,5%'], "s$i"));
    }
    foreach (['2026-10-01', '2026-10-08', '2026-10-15', '2026-10-22', '2026-10-29', '2026-11-05'] as $i => $d) {
        $parent->post('/api/purchases', bon($d, ['H-MILCH 3,5%'], "w$i"));
    }
    $s = $parent->get('/api/purchases/suggestions')->data();
    same(['Milch', 'Heidelbeeren'], array_column($s, 'name'));
    same(true, $s[1]['stale']);
    same(false, $s[1]['due']);
    same([], client($app)->asChild()->get('/api/purchases/kid-favorites')->data(), 'Heidelbeeren gerade nicht gefragt, Milch nicht für Kinder');
}
