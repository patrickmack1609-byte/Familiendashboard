<?php
declare(strict_types=1);

// Blatt „Steuererklärung“ im Jahresabschluss und Ordner „Steuererklärung“ auf dem Storage Share.

use Familie\Planning;
use Familie\TaxSheet;

/** @return array<string,list<mixed>> Werte der Zeilen, nach der ersten Zelle */
function tax_rows(Familie\App $app, int $year, string $today): array
{
    $day = new DateTimeImmutable($today, new DateTimeZone('Europe/Berlin'));
    $out = [];
    foreach ((new TaxSheet((new Planning($app->pdo, $day))->overview($year), $day))->rows() as $row) {
        $v = array_map(fn ($c) => is_array($c) ? $c['v'] ?? null : $c, $row);
        if (isset($v[0]) && !isset($out[$v[0]])) {
            $out[$v[0]] = $v;
        }
    }
    return $out;
}

function test_year_export_has_tax_sheet_and_share_has_tax_folder(): void
{
    [$app, $share, $clock] = share_app('2027-01-05 03:00:00');
    $app->pdo->exec("INSERT INTO settings (key, value) VALUES ('plan_export_since', '2026-12')");
    $c = client($app)->asParent();
    $people = $c->get('/api/planning?year=2026')->data()['profiles'];
    [$a, $b] = array_column(array_filter($people, fn ($p) => $p['role'] === 'parent'), 'id');
    $kid = array_values(array_filter($people, fn ($p) => $p['role'] !== 'parent'))[0]['id'];
    $c->put("/api/planning/work/$a/2026", ['km' => 20, 'vacation_days' => 30, 'sick_days' => 2, 'tax_class' => 4]);
    $c->put("/api/planning/work/$b/2026", ['weekdays' => [1, 2, 3, 4], 'km' => 3.2]);
    $trip = ['profile_id' => $a, 'place' => 'Hamburg', 'from' => '2026-05-04', 'to' => '2026-05-06', 'km' => 700];
    $c->post('/api/planning/trips', $trip);
    $c->post('/api/planning/trips', ['place' => 'Berlin', 'from' => '2026-06-09', 'to' => '2026-06-09', 'reimbursed' => true] + $trip);
    $c->post('/api/planning/tax-extras', ['profile_id' => $b, 'year' => 2026, 'name' => 'Zinsen Studienkredit', 'kind' => 'werbung', 'amount_cents' => 40000]);
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $kita = $c->post('/api/budget/expenses', ['category_id' => $cat, 'amount_cents' => 10001, 'description' => 'Kita', 'spent_on' => '2026-03-02', 'tax' => true, 'profile_ids' => [$kid]])->data();
    same(201, $c->upload("/api/budget/expenses/{$kita['id']}/receipt", jpeg_bytes())->status);

    $rows = tax_rows($app, 2026, '2027-01-05');
    $w = $c->get('/api/planning?year=2026')->data()['work']['persons'];
    same([$w[$a]['office_days'], $w[$b]['office_days']], array_slice($rows['Bürotage'], 1, 2));
    same([20.0, 3.2], array_map('floatval', array_slice($rows['Entfernung zum Büro (km einfach)'], 1, 2)));
    same(['Hamburg', '04.05.2026', '06.05.2026'], [$rows['Hamburg'][0], $rows['Hamburg'][2], $rows['Hamburg'][3]]);
    same('vollständig', $rows['Berlin'][7]);
    same([50.01, 50.0], [$rows['Kita'][3], tax_share($app, 'Kita', 1)], 'Kinderkosten je zur Hälfte');
    same(400.0, (float) $rows['Zinsen Studienkredit'][3]);
    $werbung = $rows['Werbungskosten'];
    same(round(($w[$a]['commute_cents'] + $w[$a]['home_cents'] + $w[$a]['trips'][0]['cents']) / 100, 2), (float) $werbung[1]);
    same('gemeinsam', $rows['Veranlagung'][3]);
    same('aus Gehältern geschätzt', $rows['Lohnsteuer laut'][1]);

    // Ohne Bestätigung liegt nachts nur der Beleg im Steuerordner, kein Jahresabschluss
    same('fertig', $app->shareBackup()->run());
    $tax = fn () => array_values(preg_grep('#^Steuererklärung/#', array_keys($share->files)));
    same([], array_values(preg_grep('#Jahresabschluss#', array_keys($share->files))));
    same(1, count($tax()));
    // Bestätigt (nur Eltern, nur einmal): in der nächsten Nacht Abschluss mit Blatt und Kopie im Steuerordner
    same(403, client($app)->asChild()->post('/api/planning/exports', ['year' => 2026])->status);
    share_at($clock, '2027-01-05 12:00:00');
    $c = client($app)->asParent();
    same(true, $c->get('/api/planning/exports?year=2026')->data()['year']['open']);
    same(201, $c->post('/api/planning/exports', ['year' => 2026])->status);
    same(409, $c->post('/api/planning/exports', ['year' => 2026])->status);
    share_at($clock, '2027-01-06 03:00:00');
    same('fertig', $app->shareBackup()->run());
    $copy = 'Steuererklärung/2026/2026_Jahresabschluss_Budgetplanung_Stand_2027-01-05.xlsx';
    check(in_array($copy, $tax(), true), implode(', ', $tax()));
    same(1, count(preg_grep('#^Steuererklärung/2026/Belege/.+\.pdf$#', $tax())));
    same($share->files['Budgetplanung/2026/2026_Jahresabschluss_Budgetplanung.xlsx'], $share->files[$copy]);
    $file = tempnam(sys_get_temp_dir(), 'fd');
    file_put_contents($file, $share->files[$copy]);
    $zip = new ZipArchive();
    $zip->open($file);
    preg_match_all('/<sheet name="([^"]+)"/', (string) $zip->getFromName('xl/workbook.xml'), $m);
    $zip->close();
    unlink($file);
    same(['Steuererklärung', 'Taxfix', 'Termine Steuer'], array_slice($m[1], -3));

    // Lohnsteuerbescheinigung nach dem Ablegen: Hinweis, aber neu geschrieben wird erst auf „Neu erstellen“
    share_at($clock, '2027-02-10 12:00:00');
    $c = client($app)->asParent();
    same(201, $c->upload("/api/planning/payslips?profile_id=$a&kind=bescheinigung&month=2026-12&tax_gross_cents=6000000&tax_cents=900000", payslip_pdf('b9'), 'application/pdf')->status);
    same(['Lohnsteuerbescheinigung', 60000.0], [tax_rows($app, 2026, '2027-02-10')['Lohnsteuer laut'][1], (float) tax_rows($app, 2026, '2027-02-10')['Bruttoarbeitslohn (Zeile 3)'][1]]);
    $jahr = fn () => client($app)->asParent()->get('/api/planning/exports?year=2026')->data();
    same(true, $jahr()['year']['changed']);
    share_at($clock, '2027-02-11 03:00:00');
    same('fertig', $app->shareBackup()->run());
    same(1, count(preg_grep('#Jahresabschluss#', $tax())), 'nicht von selbst neu');
    share_at($clock, '2027-02-11 12:00:00');
    $c = client($app)->asParent();
    $id = array_column($jahr()['exports'], 'id', 'kind')['jahr'];
    same(200, $c->post("/api/planning/exports/$id")->status);
    same(false, $jahr()['year']['changed']);
    share_at($clock, '2027-02-12 03:00:00');
    same('fertig', $app->shareBackup()->run());
    check(in_array('Steuererklärung/2026/2026_Jahresabschluss_Budgetplanung_Stand_2027-02-11.xlsx', $tax(), true), implode(', ', $tax()));
    same(1, count(preg_grep('#^Steuererklärung/2026/2026_Lohnsteuerbescheinigung_.+\.pdf$#', $tax())));
}

/** Betrag des n-ten Vorkommens eines Eintrags. */
function tax_share(Familie\App $app, string $name, int $n): float
{
    $day = new DateTimeImmutable('2027-01-05', new DateTimeZone('Europe/Berlin'));
    $rows = array_values(array_filter((new TaxSheet((new Planning($app->pdo, $day))->overview(2026), $day))->rows(), fn ($r) => ($r[0] ?? null) === $name));
    return (float) $rows[$n][3]['v'];
}
