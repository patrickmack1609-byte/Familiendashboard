<?php
declare(strict_types=1);

// Auslagern: Dateien älter als 2 Jahre liegen nur noch auf dem Homeserver.

function pi_call(Client $pi, string $method, string $path, ?array $json = null): \Familie\Response
{
    return $pi->call($method, $path, $json, ['X-Backup-Token' => TEST_BACKUP_TOKEN, 'Content-Type' => 'application/json']);
}

/** Alles, was die App als „alt genug“ meldet, so wie der Pi es schickt. */
function pi_due(Client $pi): array
{
    $files = [];
    foreach (['belege' => 'receipts', 'verdienstnachweise' => 'payslips', 'budgetplanung' => 'plan-exports'] as $kind => $path) {
        $list = pi_call($pi, 'GET', "/api/admin/$path")->data();
        foreach ($list['files'] ?? ($kind === 'budgetplanung' ? [] : $list) as $f) {
            if ($f['due']) {
                $files[] = ['kind' => $kind, 'id' => $f['id'], 'sha256' => $f['sha256']];
            }
        }
    }
    return $files;
}

function test_receipt_moves_to_homeserver_after_two_years(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    [$e, $rec] = expense_with_receipt($c);   // gekauft am 09.12.2026
    $pi = client($app);
    $file = dirname($app->config->dbPath) . '/belege/2026/' . $rec['name'];
    $sha = hash_file('sha256', $file);

    // Zwei Jahre lang bleibt alles auf Strato, auch wenn der Pi etwas anderes behauptet
    $clock->now = strtotime('2028-12-09 12:00:00 Europe/Berlin');
    same([], pi_due($pi));
    $r = pi_call($pi, 'POST', '/api/admin/archive', ['files' => [['kind' => 'belege', 'id' => $rec['id'], 'sha256' => $sha]]])->data();
    same(0, $r['released']);
    check(is_file($file));

    $clock->now = strtotime('2028-12-10 12:00:00 Europe/Berlin');
    $due = pi_due($pi);
    same(1, count($due));
    // Ohne Schlüssel oder mit falscher Prüfsumme wird nichts gelöscht
    same(403, client($app)->post('/api/admin/archive', ['files' => $due])->status);
    same(0, pi_call($pi, 'POST', '/api/admin/archive', ['files' => [['sha256' => str_repeat('0', 64)] + $due[0]]])->data()['released']);
    check(is_file($file));
    same(1, pi_call($pi, 'POST', '/api/admin/archive', ['files' => $due])->data()['released']);
    check(!is_file($file), 'auf Strato gelöscht');

    // Eintrag und Betrag bleiben, die Datei meldet sich ab
    $c = client($app)->asParent();
    $row = $c->get('/api/receipts')->data()['receipts'][0];
    same([true, 1237], [$row['archived'], $row['amount_cents']]);
    same(410, $c->get($rec['image'])->status);
    $x = $c->get('/api/budget/expenses?month=2026-12')->data()[0];
    same([true, 1237], [$x['receipt_archived'], (int) $x['amount_cents']]);
    $m = pi_call($pi, 'GET', '/api/admin/receipts')->data()[0];
    same([true, false], [$m['archived'], $m['due']]);

    // Ausgabe ändern geht weiter; ein neuer Beleg bekommt nicht den Namen des ausgelagerten
    same(200, $c->patch("/api/budget/expenses/{$e['id']}", ['category_id' => $e['category_id'], 'amount_cents' => 1237, 'description' => 'REWE Markt',
        'spent_on' => '2026-12-09', 'tax' => true])->status);
    [, $new] = expense_with_receipt($c);
    check($new['name'] !== $rec['name'], $new['name']);

    // Backup zurückgespielt: Datei ist wieder da, lässt sich öffnen und wird erneut ausgelagert
    file_put_contents($file, 'x');
    same(200, $c->get($rec['image'])->status);
    check(in_array($rec['id'], array_column(pi_due($pi), 'id'), true));
}

function test_payslips_and_exports_move_to_homeserver(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $app = new_app($clock);
    $c = client($app)->asParent();
    $pid = (int) $c->profile('parent')['id'];
    $slip = $c->upload("/api/planning/payslips?profile_id=$pid&month=2026-11&gross_cents=520000&net_cents=331245", payslip_pdf(), 'application/pdf')->data();
    $open = $c->upload('/api/planning/payslips', payslip_pdf('offen'), 'application/pdf')->data();
    $pi = client($app);
    pi_call($pi, 'GET', '/api/admin/plan-exports');   // legt den Abschluss November 2026 an
    $clock->now = strtotime('2028-11-30 12:00:00 Europe/Berlin');
    same([], pi_due($pi), 'Monatsende zählt');
    $clock->now = strtotime('2028-12-01 12:00:00 Europe/Berlin');
    $due = pi_due($pi);
    same(['verdienstnachweise', 'budgetplanung'], array_column($due, 'kind'), 'ungeprüfter Nachweis bleibt');
    same(2, pi_call($pi, 'POST', '/api/admin/archive', ['files' => $due])->data()['released']);

    $c = client($app)->asParent();
    same(410, $c->get($slip['file'])->status);
    same('neu', $open['status']);
    same(200, $c->get($open['file'])->status);
    // Beträge und Monat lassen sich weiter ändern, auch ohne Datei
    $r = $c->patch("/api/planning/payslips/{$slip['id']}", ['profile_id' => $pid, 'month' => '2026-10', 'gross_cents' => 520000, 'net_cents' => 331200]);
    same(200, $r->status, $r->body);
    same([true, $slip['name']], [$r->data()['archived'], $r->data()['name']]);
    // Abschluss: weg, wird nicht von selbst neu angelegt, „Neu erstellen“ geht
    $find = fn () => array_values(array_filter($c->get('/api/planning/exports?year=2026')->data()['exports'], fn ($e) => $e['period'] === '2026-11'))[0];
    pi_call($pi, 'GET', '/api/admin/plan-exports');
    $e = $find();
    same(true, $e['archived']);
    same(410, $c->get("/api/planning/exports/{$e['id']}/file")->status);
    same(200, $c->post("/api/planning/exports/{$e['id']}")->status);
    same(false, $find()['archived']);
}
