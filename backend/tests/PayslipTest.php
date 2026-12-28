<?php
declare(strict_types=1);

// Verdienstnachweise: PDF hochladen, Foto als PDF, Lohn-Postfach, Gehalt eintragen, Backup.

use Familie\PayslipInbox;
use Familie\PayslipMailParser;
use Familie\Payslips;

function payslip_pdf(string $text = 'Verdienstnachweis'): string
{
    return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% $text\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
}

function payslip_jpeg(int $w = 40, int $h = 60): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    ob_start();
    imagejpeg($img, null, 80);
    return (string) ob_get_clean();
}

/** Postfach im Speicher statt IMAP. */
final class FakeInbox implements PayslipInbox
{
    /** @var array<string,string> */
    public array $mails = [];
    /** @var list<string> */
    public array $deleted = [];
    public bool $closed = false;

    public function ids(): array { return array_map('strval', array_keys($this->mails)); }
    public function size(string $id): int { return strlen($this->mails[$id]); }
    public function fetch(string $id): string { return $this->mails[$id]; }
    public function delete(string $id): void { $this->deleted[] = $id; }
    public function close(): void
    {
        $this->closed = true;
        foreach ($this->deleted as $id) {
            unset($this->mails[$id]);
        }
        $this->deleted = [];
    }
}

function payslip_mail(string $from, string $subject, ?string $pdf): string
{
    $mail = "From: Lohnbuchhaltung <$from>\r\nSubject: $subject\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"XYZ\"\r\n\r\n"
        . "--XYZ\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAnbei der Nachweis.\r\n";
    if ($pdf !== null) {
        $mail .= "--XYZ\r\nContent-Type: application/pdf; name=\"Entgelt.pdf\"\r\nContent-Disposition: attachment; filename=\"Entgelt.pdf\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($pdf)) . "\r\n";
    }
    return $mail . "--XYZ--\r\n";
}

function payslip_app(): array
{
    $app = new_app(null, ['payslip_mail' => ['user' => 'lohn@example.org', 'password' => 'x',
        'senders' => ['Elternteil1@Firma.example' => 'Elternteil 1']]]);
    $inbox = new FakeInbox();
    $app->payslipInboxFactory = fn () => $inbox;
    $c = client($app)->asParent();
    $parent = $c->profile('parent');
    return [$app, $c, $inbox, (int) $parent['id']];
}

function test_payslip_pdf_upload_enters_salary(): void
{
    [$app, $c, , $pid] = payslip_app();
    $r = $c->upload("/api/planning/payslips?profile_id=$pid&month=2026-11&gross_cents=520000&net_cents=331245", payslip_pdf(), 'application/pdf');
    same(201, $r->status, $r->body);
    $p = $r->data();
    same('erfasst', $p['status']);
    same('2026-11_Verdienstnachweis_Elternteil-1.pdf', $p['name']);
    same('Elternteil-1/2026', $p['folder']);
    same(payslip_pdf(), $c->get($p['file'])->body, 'Datei unverändert');
    same('application/pdf', $c->get($p['file'])->headers['Content-Type']);
    check(is_file(dirname($app->config->dbPath) . '/verdienstnachweise/Elternteil-1/2026/2026-11_Verdienstnachweis_Elternteil-1.pdf'));
    $salary = (new Familie\Planning($app->pdo, new DateTimeImmutable('2026-12-10')))->salary($pid, '2026-11');
    same('erfasst', $salary['source']);
    same(520000, $salary['gross_cents']);
    same(331245, $salary['net_cents']);
    // gleiche Datei noch einmal: keine Kopie
    $again = $c->upload("/api/planning/payslips?profile_id=$pid&month=2026-11", payslip_pdf(), 'application/pdf')->data();
    same(true, $again['duplicate']);
    same(1, count($c->get('/api/planning/payslips?year=2026')->data()['payslips']));
    // kein PDF, ungültiger Monat
    same(415, $c->upload("/api/planning/payslips?profile_id=$pid", 'kein pdf', 'application/pdf')->status);
    same(400, $c->upload("/api/planning/payslips?profile_id=$pid&month=2026-13&gross_cents=100&net_cents=90", payslip_pdf('b'), 'application/pdf')->status);
    same(1, count(glob(dirname($app->config->dbPath) . '/verdienstnachweise/*/*/*.pdf')), 'abgelehnte Datei nicht liegen gelassen');
}

function test_payslip_photo_becomes_pdf(): void
{
    if (!function_exists('imagecreatetruecolor')) { return; }
    [$app, $c, , $pid] = payslip_app();
    $pages = [base64_encode(payslip_jpeg()), 'data:image/jpeg;base64,' . base64_encode(payslip_jpeg(50, 70))];
    $r = $c->post('/api/planning/payslips', ['pages' => $pages, 'profile_id' => $pid, 'month' => '2026-12', 'gross_cents' => 300000, 'net_cents' => 210000]);
    same(201, $r->status, $r->body);
    $p = $r->data();
    same('foto', $p['source']);
    same('erfasst', $p['status']);
    $pdf = $c->get($p['file'])->body;
    check(Familie\Receipts::isPdf($pdf), 'als PDF gespeichert');
    check(str_contains($pdf, '/Count 2'), 'zwei Seiten');
    check(str_contains($pdf, payslip_jpeg()), 'JPEG unverändert eingebettet');
    same(400, $c->post('/api/planning/payslips', ['pages' => []])->status);
    same(415, $c->post('/api/planning/payslips', ['pages' => [base64_encode('kein bild')]])->status);
}

function test_payslip_rules(): void
{
    [$app, $c, , $pid] = payslip_app();
    $p = $c->upload("/api/planning/payslips?profile_id=$pid&month=2026-11", payslip_pdf(), 'application/pdf')->data();
    same('neu', $p['status'], 'ohne Beträge noch nicht erfasst');
    same(403, client($app)->asChild()->get($p['file'])->status);
    same(403, client($app)->asChild()->get('/api/planning/payslips')->status);
    same(401, client($app)->get($p['file'])->status);
    check(in_array(client($app)->asKitchen()->get($p['file'])->status, [401, 403], true), 'nicht an der Küche');
    $child = client($app)->asChild()->profile('child');
    same(400, $c->patch("/api/planning/payslips/{$p['id']}", ['profile_id' => $child['id'], 'month' => '2026-11', 'gross_cents' => 1, 'net_cents' => 1])->status);
    // fremde Seiten können kein Formular mit PDF an andere Pfade schicken
    same(415, $c->upload('/api/planning/items', payslip_pdf(), 'application/pdf')->status);
    same(200, $c->delete("/api/planning/payslips/{$p['id']}")->status);
    same(404, $c->get($p['file'])->status);
}

function test_payslip_mail_is_stored_and_assigned(): void
{
    [$app, $c, $inbox, $pid] = payslip_app();
    $inbox->mails[1] = payslip_mail('elternteil1@firma.example', 'Entgeltabrechnung 11/2026', payslip_pdf('mail'));
    $inbox->mails[2] = payslip_mail('fremd@spam.example', 'Rechnung', payslip_pdf('spam'));
    $inbox->mails[3] = payslip_mail('elternteil1@firma.example', 'ohne Anhang', null);
    $r = $c->post('/api/planning/payslips/mail')->data();
    same(1, count($r['stored']));
    same(['fremd@spam.example'], $r['ignored']);
    same(1, count($r['errors']), 'Mail ohne PDF gemeldet');
    same([], $inbox->mails, 'Postfach geleert');
    check($inbox->closed);
    $p = $r['stored'][0];
    same('mail', $p['source']);
    same('neu', $p['status'], 'Beträge liest erst die App');
    same($pid, $p['profile_id'], 'Person über den Absender');
    same('2026-11', $p['month'], 'Monat aus dem Betreff');
    same(payslip_pdf('mail'), $c->get($p['file'])->body);
    // App hat Brutto/Netto gelesen: eintragen
    $done = $c->patch("/api/planning/payslips/{$p['id']}", ['gross_cents' => 500000, 'net_cents' => 320000])->data();
    same('erfasst', $done['status']);
    same('2026-11_Verdienstnachweis_Elternteil-1.pdf', $done['name']);
    // Monat korrigieren: Datei wird umbenannt
    $moved = $c->patch("/api/planning/payslips/{$p['id']}", ['month' => '2026-10', 'gross_cents' => 500000, 'net_cents' => 320000])->data();
    same('2026-10_Verdienstnachweis_Elternteil-1.pdf', $moved['name']);
    same(payslip_pdf('mail'), $c->get($moved['file'])->body);
    same(400, $c->patch("/api/planning/payslips/{$p['id']}", ['gross_cents' => 1])->status, 'erfassen braucht Brutto und Netto');
    // automatischer Abruf höchstens alle 5 Minuten
    $inbox->mails[4] = payslip_mail('elternteil1@firma.example', 'Dezember 2026', payslip_pdf('dez'));
    same(true, $c->post('/api/planning/payslips/mail?auto=1')->data()['skipped'] ?? false);
    same(1, count($inbox->mails));
    $list = $c->get('/api/planning/payslips?year=2026')->data();
    same(true, $list['mail']['configured']);
    same('lohn@example.org', $list['mail']['address']);
    same(['fremd@spam.example'], $list['mail']['last']['ignored']);
}

function test_payslip_mail_not_configured_and_nightly(): void
{
    $app = new_app();
    $c = client($app)->asParent();
    same(['configured' => false], $c->post('/api/planning/payslips/mail')->data());
    same(false, $c->get('/api/planning/payslips')->data()['mail']['configured']);
    [$app, $c, $inbox, $pid] = payslip_app();
    $inbox->mails[7] = payslip_mail('elternteil1@firma.example', 'Abrechnung', payslip_pdf('nacht'));
    $pi = client($app);
    same(403, $pi->get('/api/admin/payslip-mail', ['X-Backup-Token' => 'falsch'])->status);
    $r = $pi->get('/api/admin/payslip-mail', ['X-Backup-Token' => TEST_BACKUP_TOKEN])->data();
    same(1, $r['stored']);
    $list = $pi->get('/api/admin/payslips', ['X-Backup-Token' => TEST_BACKUP_TOKEN])->data();
    same(1, count($list));
    same('Eingang', dirname($list[0]['file']), 'ohne Monat erst im Eingang');
    same(hash('sha256', payslip_pdf('nacht')), $list[0]['sha256']);
    same(payslip_pdf('nacht'), $pi->get('/api/admin/payslips/' . $list[0]['id'], ['X-Backup-Token' => TEST_BACKUP_TOKEN])->body);
}

function test_payslip_mail_parser(): void
{
    $raw = "From: =?utf-8?Q?M=C3=BCller?= <A@B.example>\nSubject: =?utf-8?B?" . base64_encode('Verdienstnachweis März 2026') . "?=\n"
        . "Content-Type: application/pdf; name=x.pdf\nContent-Transfer-Encoding: base64\n\n" . base64_encode(payslip_pdf());
    $m = PayslipMailParser::parse($raw);
    same('a@b.example', $m['from']);
    same('Verdienstnachweis März 2026', $m['subject']);
    same([payslip_pdf()], $m['pdfs']);
    same('2026-03', PayslipMailParser::monthFromText($m['subject']));
    same('2026-11', PayslipMailParser::monthFromText('Abrechnung 11.2026'));
    same('2026-01', PayslipMailParser::monthFromText('Lohn 2026-01'));
    same(null, PayslipMailParser::monthFromText('Hallo'));
    if (function_exists('imagecreatetruecolor')) {
        check(Familie\Receipts::isPdf(Payslips::photosToPdf([payslip_jpeg()])));
    }
}

function test_tax_certificate(): void
{
    [$app, $c, $inbox, $pid] = payslip_app();
    $wages = fn (int $year) => $c->get("/api/planning?year=$year")->data()['work']['persons'][(string) $pid];
    $q = "/api/planning/payslips?profile_id=$pid&kind=bescheinigung";
    same(201, $c->upload("$q&month=2025-12&tax_gross_cents=6000000&tax_cents=900000", payslip_pdf('b1'), 'application/pdf')->status);
    $list = $c->get('/api/planning/payslips?year=2025')->data()['payslips'];
    same(['bescheinigung', 'erfasst', '2025_Lohnsteuerbescheinigung_Elternteil-1.pdf', 'Elternteil-1/2025', 900000],
        [$list[0]['kind'], $list[0]['status'], $list[0]['name'], $list[0]['folder'], $list[0]['tax_cents']]);
    same(0, (int) $app->pdo->query('SELECT COUNT(*) FROM salaries')->fetchColumn(), 'kein Gehalt eingetragen');
    same(['gross_cents' => 6000000, 'tax_cents' => 900000, 'count' => 1], $wages(2025)['certificate']);
    same(null, $wages(2026)['certificate']);
    // Zweiter Arbeitgeber im selben Jahr: addiert
    $c->upload("$q&month=2025-06&tax_gross_cents=1000000&tax_cents=50000", payslip_pdf('b2'), 'application/pdf');
    same(['gross_cents' => 7000000, 'tax_cents' => 950000, 'count' => 2], $wages(2025)['certificate']);
    // Per Mail: Art und Jahr aus dem Betreff, Beträge liest die App
    $inbox->mails[1] = payslip_mail('elternteil1@firma.example', 'Lohnsteuerbescheinigung 2024', payslip_pdf('b3'));
    $p = $c->post('/api/planning/payslips/mail')->data()['stored'][0];
    same(['bescheinigung', '2024-12', 'neu'], [$p['kind'], $p['month'], $p['status']]);
    same(400, $c->patch("/api/planning/payslips/{$p['id']}", ['profile_id' => $pid, 'tax_gross_cents' => 100])->status);
    same('erfasst', $c->patch("/api/planning/payslips/{$p['id']}", ['profile_id' => $pid, 'tax_gross_cents' => 5000000, 'tax_cents' => 700000])->data()['status']);
    same(700000, $wages(2024)['certificate']['tax_cents']);
    // Falsch erkannt: zurück zum Verdienstnachweis, die Datei wird umbenannt
    $back = $c->patch("/api/planning/payslips/{$p['id']}", ['kind' => 'nachweis', 'month' => '2024-11', 'gross_cents' => 500000, 'net_cents' => 320000])->data();
    same('2024-11_Verdienstnachweis_Elternteil-1.pdf', $back['name']);
}

function test_payslip_wage_tax(): void
{
    [$app, $c, , $pid] = payslip_app();
    $slip = fn (int $year = 2026) => $c->get("/api/planning?year=$year")->data()['work']['persons'][(string) $pid];
    $p = $c->upload("/api/planning/payslips?profile_id=$pid&month=2026-11&gross_cents=520000&net_cents=331245", payslip_pdf(), 'application/pdf')->data();
    same(null, $slip()['slips'][0]['tax_cents']);
    // Nachgelesen: nur die Lohnsteuer kommt dazu, Gehalt und Datei bleiben
    $c->patch("/api/planning/payslips/{$p['id']}", ['tax_gross_cents' => 510000, 'tax_cents' => 81233, 'tax_gross_ytd_cents' => null, 'tax_ytd_cents' => null]);
    $s = $slip()['slips'][0];
    same(['2026-11', 520000, 510000, 81233, null], [$s['month'], $s['gross_cents'], $s['tax_gross_cents'], $s['tax_cents'], $s['tax_ytd_cents']]);
    same('erfasst', $c->get('/api/planning/payslips?year=2026')->data()['payslips'][0]['status']);
    same([520000], $slip(2027)['recent_gross_cents']);
    same(400, $c->patch("/api/planning/payslips/{$p['id']}", ['tax_cents' => -1])->status);
    // Von Hand: Zeile 3 und 4 je Jahr
    $c->put("/api/planning/work/$pid/2025", ['wage_cents' => 6000000, 'withheld_cents' => 900000]);
    same([6000000, 900000], [$slip(2025)['settings']['wage_cents'], $slip(2025)['settings']['withheld_cents']]);
    same(null, $slip()['settings']['withheld_cents'], 'gilt nur für das Jahr');
}
