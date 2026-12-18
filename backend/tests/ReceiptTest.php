<?php
declare(strict_types=1);

// Belege-Archiv: Fotos der Kassenzettel, 10 Jahre aufbewahrt, nur für Eltern.

/** Gespeicherte PDF enthält das Foto unverändert als Bild (DCTDecode) und ist eine gültige PDF. */
function pdf_with_jpeg(string $pdf, string $jpeg): bool
{
    return \Familie\Receipts::isPdf($pdf) && str_contains($pdf, '/Filter /DCTDecode') && str_contains($pdf, "stream\n$jpeg\nendstream")
        && preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $m) === 1 && substr($pdf, (int) $m[1], 4) === 'xref';
}

function png_bytes(): string
{
    $img = imagecreatetruecolor(40, 30);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagepng($img);
    return (string) ob_get_clean();
}

function test_photo_receipt_is_stored_as_pdf(): void
{
    $app = new_app();
    $c = client($app)->asParent();
    [$e, $rec] = expense_with_receipt($c);
    same('application/pdf', $rec['mime']);
    check(str_ends_with($rec['name'], '.pdf'), $rec['name']);
    $pdf = $c->get($rec['image'])->body;
    // Seite in A4-Breite, Höhe nach Seitenverhältnis 60×90
    check(str_contains($pdf, '/MediaBox [0 0 595.28 892.92]'), 'A4-Breite');
    check(str_contains($pdf, '/Width 60 /Height 90'));
    // xref-Einträge zeigen auf die Objekte
    preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $m);
    foreach ($m[1] as $i => $off) {
        same(($i + 1) . ' 0 obj', substr($pdf, (int) $off, strlen(($i + 1) . ' 0 obj')));
    }
    // PNG wird zu JPEG und dann PDF
    $png = $c->upload("/api/budget/expenses/{$e['id']}/receipt", png_bytes(), 'image/png')->data();
    same('application/pdf', $png['mime']);
    $body = $c->get($png['image'])->body;
    check(\Familie\Receipts::isPdf($body) && str_contains($body, '/Width 40 /Height 30'), 'PNG als PDF');
}

function jpeg_bytes(int $w = 60, int $h = 90): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 250, 250, 245));
    ob_start();
    imagejpeg($img, null, 80);
    return (string) ob_get_clean();
}

function expense_with_receipt(Client $c, string $spentOn = '2026-12-09'): array
{
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $e = $c->post('/api/budget/expenses', ['category_id' => $cat, 'amount_cents' => 1237, 'description' => 'REWE', 'spent_on' => $spentOn])->data();
    $r = $c->upload("/api/budget/expenses/{$e['id']}/receipt", jpeg_bytes());
    same(201, $r->status, $r->body);
    return [$e, $r->data()];
}

function test_receipt_upload_view_and_list(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $app = new_app();
    $c = client($app)->asParent();
    [$e, $rec] = expense_with_receipt($c);
    same('REWE', $rec['store']);
    same(1237, $rec['amount_cents']);
    same('2036-12-31', $rec['delete_after'], '10 Jahre ab Ende des Kaufjahres');
    $img = $c->get($rec['image']);
    same(200, $img->status);
    same('application/pdf', $img->headers['Content-Type']);
    check(pdf_with_jpeg($img->body, jpeg_bytes()), 'Foto als PDF');
    $list = $c->get('/api/receipts')->data();
    same([2026], $list['years']);
    same(10, $list['keep_years']);
    same($rec['id'], $list['receipts'][0]['id']);
    same($rec['id'], (int) $c->get('/api/budget/expenses?month=2026-12')->data()[0]['receipt_id'], 'Ausgabe kennt ihren Beleg');
    same($rec['image'], $c->get('/api/budget/expenses?month=2026-12')->data()[0]['receipt_image']);
    // Datei liegt außerhalb von public/
    $file = glob(dirname($app->config->dbPath) . '/belege/2026/*.pdf');
    same(1, count($file));
}

function test_receipt_rules(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $app = new_app();
    $c = client($app)->asParent();
    [$e, $rec] = expense_with_receipt($c);
    // Kinder, Küche und fremde Geräte sehen nichts
    same(403, client($app)->asChild()->get($rec['image'])->status);
    same(403, client($app)->asChild()->get('/api/receipts')->status);
    same(401, client($app)->get($rec['image'])->status);
    $kitchen = client($app)->asKitchen();   // ohne Eltern-PIN: erst entsperren
    same(401, $kitchen->get('/api/receipts')->status);
    // Nur Bilder, nicht zu groß, Ausgabe muss es geben
    same(415, $c->upload("/api/budget/expenses/{$e['id']}/receipt", '<?php echo 1;', 'image/jpeg')->status);
    same(413, $c->upload("/api/budget/expenses/{$e['id']}/receipt", '')->status);
    same(404, $c->upload('/api/budget/expenses/999/receipt', jpeg_bytes())->status);
    // Neues Foto ersetzt das alte
    $again = $c->upload("/api/budget/expenses/{$e['id']}/receipt", jpeg_bytes(80, 120))->data();
    same(1, count($c->get('/api/receipts')->data()['receipts']));
    same(1, count(glob(dirname($app->config->dbPath) . '/belege/2026/*')));
    // Ausgabe löschen: Beleg bleibt im Archiv
    $c->delete("/api/budget/expenses/{$e['id']}");
    $left = $c->get('/api/receipts')->data()['receipts'];
    same([$again['id']], array_column($left, 'id'));
    same(null, $left[0]['expense_id']);
    // Beleg löschen: Datei weg
    same(['deleted' => $again['id']], $c->delete("/api/receipts/{$again['id']}")->data());
    same(0, count(glob(dirname($app->config->dbPath) . '/belege/2026/*')));
}

function test_receipts_deleted_after_ten_years(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    [, $old] = expense_with_receipt($c, '2026-01-15');
    $clock->now = strtotime('2036-12-31 12:00:00 Europe/Berlin');
    $c = client($app)->asParent();
    same(1, count($c->get('/api/receipts')->data()['receipts']), 'am letzten Tag noch da');
    $clock->now = strtotime('2037-01-01 12:00:00 Europe/Berlin');
    $c = client($app)->asParent();
    same(0, count($c->get('/api/receipts')->data()['receipts']), 'danach gelöscht');
    same(0, count(glob(dirname($app->config->dbPath) . '/belege/2026/*')));
}

function test_receipt_backup_endpoints(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $app = new_app();
    $c = client($app)->asParent();
    [, $rec] = expense_with_receipt($c);
    $pi = client($app);
    same(403, $pi->get('/api/admin/receipts')->status);
    $list = $pi->call('GET', '/api/admin/receipts', null, ['X-Backup-Token' => TEST_BACKUP_TOKEN])->data();
    same('2026/', substr($list[0]['file'], 0, 5));
    same('2036-12-31', $list[0]['delete_after'], 'Pi kennt die Aufbewahrungsfrist');
    $file = $pi->call('GET', "/api/admin/receipts/{$rec['id']}", null, ['X-Backup-Token' => TEST_BACKUP_TOKEN]);
    check(pdf_with_jpeg($file->body, jpeg_bytes()));
    same(hash('sha256', $file->body), $list[0]['sha256'], 'Prüfsumme passt zur gespeicherten PDF');
}

function test_expense_can_be_edited_and_receipt_follows(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $c = client()->asParent();
    [$e, $rec] = expense_with_receipt($c, '2026-12-09');
    $cats = array_column($c->get('/api/budget')->data()['categories'], 'id', 'name');
    $r = $c->patch("/api/budget/expenses/{$e['id']}", ['category_id' => $cats['Drogerie'], 'amount_cents' => 1499,
        'description' => 'dm', 'spent_on' => '2025-12-30']);
    same(200, $r->status, $r->body);
    same(1499, $r->data()['amount_cents']);
    same('2025-12-30', $r->data()['spent_on']);
    $after = $c->get('/api/receipts')->data()['receipts'][0];
    same(['dm', 1499, '2025-12-30', 'Drogerie', '2035-12-31'],
        [$after['store'], $after['amount_cents'], $after['spent_on'], $after['category'], $after['delete_after']]);
    same(400, $c->patch("/api/budget/expenses/{$e['id']}", ['category_id' => $cats['Drogerie'], 'amount_cents' => 0])->status);
    same(400, $c->patch("/api/budget/expenses/{$e['id']}", ['category_id' => 999, 'amount_cents' => 100])->status);
    same(404, $c->patch('/api/budget/expenses/999', ['category_id' => $cats['Drogerie'], 'amount_cents' => 100])->status);
    same(403, client()->asChild()->patch("/api/budget/expenses/{$e['id']}", ['category_id' => 1, 'amount_cents' => 100])->status);
}

function test_tax_receipts_go_to_tax_folder_by_purchase_year(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $app = new_app();
    $root = dirname($app->config->dbPath) . '/belege';
    $c = client($app)->asParent();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    // Mit Haken: Steuererklärung/2025 (Jahr des Kaufdatums, nicht des Hochladens)
    $e = $c->post('/api/budget/expenses', ['category_id' => $cat, 'amount_cents' => 8900, 'description' => 'Brille', 'spent_on' => '2025-11-03', 'tax' => true])->data();
    same(1, (int) $e['tax']);
    $rec = $c->upload("/api/budget/expenses/{$e['id']}/receipt", jpeg_bytes())->data();
    same(true, $rec['tax']);
    same('Steuererklärung/2025', $rec['folder']);
    same(1, count(glob("$root/Steuererklärung/2025/*.pdf")));
    // Haken weg: zurück in 2025/
    $base = ['category_id' => $cat, 'amount_cents' => 8900, 'description' => 'Brille', 'spent_on' => '2025-11-03'];
    $c->patch("/api/budget/expenses/{$e['id']}", $base + ['tax' => false]);
    same(0, count(glob("$root/Steuererklärung/2025/*")));
    same(1, count(glob("$root/2025/*.pdf")));
    // Haken wieder an und Datum in ein anderes Jahr: Steuererklärung/2026
    $c->patch("/api/budget/expenses/{$e['id']}", ['spent_on' => '2026-01-02', 'tax' => true] + $base);
    same(1, count(glob("$root/Steuererklärung/2026/*.pdf")));
    same(0, count(glob("$root/2025/*")));
    $list = $c->get('/api/receipts?tax=1')->data()['receipts'];
    same(['Steuererklärung/2026'], array_column($list, 'folder'));
    check(pdf_with_jpeg($c->get($list[0]['image'])->body, jpeg_bytes()), 'Beleg nach dem Verschieben noch abrufbar');
    // Ohne Haken erscheint er nicht im Filter
    $e2 = $c->post('/api/budget/expenses', ['category_id' => $cat, 'amount_cents' => 500, 'spent_on' => '2026-01-05'])->data();
    $c->upload("/api/budget/expenses/{$e2['id']}/receipt", jpeg_bytes());
    same(1, count($c->get('/api/receipts?tax=1')->data()['receipts']));
    same(2, count($c->get('/api/receipts')->data()['receipts']));
    same(0, (int) $c->get('/api/budget/expenses?month=2026-01')->data()[0]['tax']);
}

function test_receipt_file_name_is_date_category_number(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    $app = new_app();
    $root = dirname($app->config->dbPath) . '/belege';
    $c = client($app)->asParent();
    $cats = array_column($c->get('/api/budget')->data()['categories'], 'id', 'name');
    $c->post('/api/budget/categories', ['name' => 'Haus & Garten', 'monthly_limit_cents' => 1000]);
    $cats = array_column($c->get('/api/budget')->data()['categories'], 'id', 'name');
    [$e1, $r1] = expense_with_receipt($c, '2026-12-09');
    same('2026-12-09_Drogerie_01.pdf', $r1['name']);
    // Gleicher Tag, gleiche Kategorie: nächste Nummer
    [, $r2] = expense_with_receipt($c, '2026-12-09');
    same('2026-12-09_Drogerie_02.pdf', $r2['name']);
    same(true, is_file("$root/2026/2026-12-09_Drogerie_02.pdf"));
    // Ausgabe zeigt den Namen
    $rows = $c->get('/api/budget/expenses?month=2026-12')->data();
    same(['2026-12-09_Drogerie_02.pdf', '2026-12-09_Drogerie_01.pdf'], array_column($rows, 'receipt_name'));
    // Bild kommt mit Dateinamen
    same("inline; filename*=UTF-8''2026-12-09_Drogerie_01.pdf", $c->get($r1['image'])->headers['Content-Disposition']);
    // Kategorie ändern: umbenennen, Sonderzeichen werden „-“
    $base = ['amount_cents' => 1237, 'description' => 'REWE', 'spent_on' => '2026-12-09'];
    $c->patch("/api/budget/expenses/{$e1['id']}", ['category_id' => $cats['Haus & Garten']] + $base);
    same(true, is_file("$root/2026/2026-12-09_Haus-Garten_01.pdf"));
    same(false, is_file("$root/2026/2026-12-09_Drogerie_01.pdf"));
    // Nur Betrag ändern: Name bleibt
    $c->patch("/api/budget/expenses/{$e1['id']}", ['category_id' => $cats['Haus & Garten'], 'amount_cents' => 999] + $base);
    same(true, is_file("$root/2026/2026-12-09_Haus-Garten_01.pdf"));
    // Datum ändern
    $c->patch("/api/budget/expenses/{$e1['id']}", ['category_id' => $cats['Haus & Garten'], 'spent_on' => '2026-12-10'] + $base);
    same(['2026-12-10_Haus-Garten_01.pdf'], array_map('basename', glob("$root/2026/2026-12-10_*")));
    check(pdf_with_jpeg($c->get($r1['image'])->body, jpeg_bytes()));
}

function pdf_bytes(): string
{
    return "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
}

function test_pdf_invoice_as_receipt(): void
{
    $app = new_app();
    $root = dirname($app->config->dbPath) . '/belege';
    $c = client($app)->asParent();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $e = $c->post('/api/budget/expenses', ['category_id' => $cat, 'amount_cents' => 8999, 'description' => 'Elektro Meier', 'spent_on' => '2026-11-30', 'tax' => true])->data();
    $r = $c->upload("/api/budget/expenses/{$e['id']}/receipt", pdf_bytes(), 'application/pdf');
    same(201, $r->status, $r->body);
    $rec = $r->data();
    same('2026-11-30_Drogerie_01.pdf', $rec['name']);
    same('application/pdf', $rec['mime']);
    same(true, is_file("$root/Steuererklärung/2026/2026-11-30_Drogerie_01.pdf"), 'Steuer-Ordner nach Kaufjahr');
    $file = $c->get($rec['image']);
    same('application/pdf', $file->headers['Content-Type']);
    same("inline; filename*=UTF-8''2026-11-30_Drogerie_01.pdf", $file->headers['Content-Disposition']);
    same(pdf_bytes(), $file->body);
    same('application/pdf', $c->get('/api/budget/expenses?month=2026-11')->data()[0]['receipt_mime']);
    // Haken weg: PDF wandert in den Jahresordner
    $c->patch("/api/budget/expenses/{$e['id']}", ['category_id' => $cat, 'amount_cents' => 8999, 'description' => 'Elektro Meier', 'spent_on' => '2026-11-30', 'tax' => false]);
    same(true, is_file("$root/2026/2026-11-30_Drogerie_01.pdf"));
    // Gefälschte PDF (kein Ende) und PDF mit falschem Typ-Kopf
    same(415, $c->upload("/api/budget/expenses/{$e['id']}/receipt", "%PDF-1.4\n<script>", 'application/pdf')->status);
    same(415, $c->upload("/api/budget/expenses/{$e['id']}/receipt", pdf_bytes(), 'text/html')->status);
}
