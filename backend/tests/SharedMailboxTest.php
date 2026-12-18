<?php
declare(strict_types=1);

// Ein gemeinsames App-Postfach (config app_postfach) für Arbeitstermine und Verdienstnachweise.

use Familie\App;
use Familie\Config;

function shared_mailbox_app(FakeInbox $inbox): App
{
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    $config = Config::fromArray([
        'db_path' => "$dir/test.db", 'seed_file' => null,
        'family_password_hash' => password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]),
        'backup_token_hash' => hash('sha256', TEST_BACKUP_TOKEN),
        // alte Einträge werden vom gemeinsamen Postfach ersetzt
        'termin_postfach' => ['benutzer' => 'alt@familie.example', 'passwort' => 'x'],
        'app_postfach' => [
            'benutzer' => 'app@familie.example', 'passwort' => 'geheim',
            'absender' => [MAIL_PATRICK => 'Elternteil 1', 'Elternteil1@Firma.example' => 'Elternteil 1'],
        ],
    ], $dir);
    same(true, $config->sharedAppMailbox);
    same('app@familie.example', $config->appointmentMailbox['benutzer']);
    same('app@familie.example', $config->payslipMail['user']);
    same('geheim', $config->payslipMail['password']);
    same(true, $config->payslipMailConfigured());
    $GLOBALS['push_sent'] = [];
    $transport = static fn (string $url, array $headers, string $body): int => 201;
    $app = new App($config, new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin')), null, $transport, null,
        mailboxFactory: function (array $cfg) use ($inbox) {
            same('app@familie.example', $cfg['benutzer']);
            return $inbox;
        });
    $app->payslipInboxFactory = fn () => $inbox;
    $app->pdo->prepare("UPDATE profiles SET pin_hash = ? WHERE role = 'parent'")
        ->execute([password_hash(TEST_PIN, PASSWORD_DEFAULT, ['cost' => 4])]);
    return $app;
}

function test_shared_app_mailbox_keeps_each_others_mails(): void
{
    $inbox = new FakeInbox();
    $app = shared_mailbox_app($inbox);
    $c = client($app)->asParent();
    $inbox->mails[1] = outlook_mail(MAIL_PATRICK, 'WG: Messe Frankfurt Aufbau', outlook_ics());
    $inbox->mails[2] = payslip_mail('elternteil1@firma.example', 'Entgeltabrechnung 11/2026', payslip_pdf('mail'));
    $inbox->mails[3] = payslip_mail('fremd@spam.example', 'Werbung', null);

    // Lohn-Abruf zuerst: lässt die Termin-Mail liegen
    $r = $c->post('/api/planning/payslips/mail')->data();
    same(1, count($r['stored']));
    same(['fremd@spam.example'], $r['ignored']);
    same([1], array_keys($inbox->mails), 'nur die Termin-Mail bleibt');
    same(0, count(app_events($app)));

    // Termin-Abruf: übernimmt den Termin, lässt eine neue Lohn-Mail liegen
    $inbox->mails[4] = payslip_mail('elternteil1@firma.example', 'Dezember 2026', payslip_pdf('dez'));
    $app->backgroundTasks();
    $events = app_events($app);
    same(1, count($events));
    same('Messe Frankfurt Aufbau', $events[0]['title']);
    same([4], array_keys($inbox->mails), 'Lohn-Mail bleibt für den Lohn-Abruf');

    $r = $c->post('/api/planning/payslips/mail')->data();
    same(1, count($r['stored']));
    same([], $inbox->mails);
}
