<?php
declare(strict_types=1);

// Arbeitstermine aus Outlook: Mail ans Termin-Postfach -> Termin im Familienkalender.

use Familie\App;
use Familie\Config;
use Familie\IcsEvent;
use Familie\ImapMailbox;
use Familie\Mailbox;
use Familie\MailMessage;

const MAIL_PATRICK = 'patrick.mack@firma.example';
const MAIL_ANIKA = 'anika@arbeit.example';

/** Postfach im Speicher statt IMAP. */
final class FakeMailbox implements Mailbox
{
    /** @var array<string,string> */
    public array $mails = [];
    public bool $closed = false;
    public int $opened = 0;

    public function add(string $raw): void
    {
        $this->mails[(string) (count($this->mails) + 100 + random_int(0, 99999))] = $raw;
    }

    public function ids(): array { return array_map('strval', array_keys($this->mails)); }
    public function size(string $id): int { return strlen($this->mails[$id]); }
    public function fetch(string $id): string { return $this->mails[$id]; }
    public function delete(string $id): void { unset($this->mails[$id]); }
    public function close(): void { $this->closed = true; }
}

/** App mit eingerichtetem Termin-Postfach; Patrick = Elternteil 1, Anika = Elternteil 2. */
function mail_app(FakeMailbox $box, ?Clock $clock = null): App
{
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    $config = Config::fromArray([
        'db_path' => "$dir/test.db", 'seed_file' => null,
        'family_password_hash' => password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]),
        'termin_postfach' => [
            'benutzer' => 'termine@familie.example', 'passwort' => 'x', 'abruf_minuten' => 3,
            'absender' => [strtoupper(MAIL_PATRICK) => 'Elternteil 1', MAIL_ANIKA => 'elternteil 2'],
        ],
    ], $dir);
    $GLOBALS['push_sent'] = [];
    $transport = static function (string $url, array $headers, string $body): int {
        $GLOBALS['push_sent'][] = ['url' => $url, 'body' => $body];
        return 201;
    };
    $app = new App($config, $clock ?? new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin')), null, $transport, null,
        mailboxFactory: function (array $cfg) use ($box) {
            same('termine@familie.example', $cfg['benutzer']);
            $box->opened++;
            return $box;
        });
    $app->pdo->prepare("UPDATE profiles SET pin_hash = ? WHERE role = 'parent'")
        ->execute([password_hash(TEST_PIN, PASSWORD_DEFAULT, ['cost' => 4])]);
    return $app;
}

/** So sieht „Als iCalendar weiterleiten“ aus Outlook klassisch aus (gekürzt). */
function outlook_ics(string $summary = 'Messe Frankfurt Aufbau', string $start = '20261215T070000', string $end = '20261215T213000',
    string $uid = '040000008200E00074C5B7101A82E00800000000A0B1', string $extra = ''): string
{
    return "BEGIN:VCALENDAR\r\nPRODID:-//Microsoft Corporation//Outlook 16.0 MIMEDIR//EN\r\nVERSION:2.0\r\nMETHOD:PUBLISH\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:W. Europe Standard Time\r\nBEGIN:STANDARD\r\nDTSTART:16011028T030000\r\n"
        . "RRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
        . "BEGIN:VEVENT\r\nCLASS:PUBLIC\r\nDESCRIPTION:Vertraulich: Kunde Müller\\, Projekt Geheim\\nAgenda folgt\r\n"
        . "DTSTART;TZID=\"W. Europe Standard Time\":$start\r\nDTEND;TZID=\"W. Europe Standard Time\":$end\r\n"
        . "LOCATION:Halle 4\\, Stand 12\r\nORGANIZER;CN=\"Chef\":mailto:chef@firma.example\r\n"
        . "ATTENDEE;CN=Kollegin;RSVP=TRUE:mailto:kollegin@firma.example\r\n"
        . "SUMMARY;LANGUAGE=de-de:$summary\r\nUID:$uid\r\n$extra"
        . "BEGIN:VALARM\r\nTRIGGER:-PT15M\r\nACTION:DISPLAY\r\nDESCRIPTION:Erinnerung\r\nEND:VALARM\r\n"
        . "END:VEVENT\r\nEND:VCALENDAR\r\n";
}

function outlook_mail(string $from, string $subject, string $ics): string
{
    $b = '----=_NextPart_000_0001';
    return "From: \"Mack, Patrick\" <$from>\r\nTo: termine@familie.example\r\nSubject: $subject\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: multipart/mixed;\r\n\tboundary=\"$b\"\r\n\r\n"
        . "This is a multi-part message in MIME format.\r\n\r\n--$b\r\nContent-Type: text/plain; charset=\"utf-8\"\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\nWeitergeleiteter Termin =E2=80=93 bitte nicht speichern\r\n\r\n"
        . "--$b\r\nContent-Type: text/calendar; charset=\"utf-8\"; name=\"Termin.ics\"\r\nContent-Transfer-Encoding: base64\r\n"
        . "Content-Disposition: attachment; filename=\"Termin.ics\"\r\n\r\n" . chunk_split(base64_encode($ics), 76, "\r\n")
        . "\r\n--$b--\r\n";
}

/** @return list<array<string,mixed>> */
function app_events(App $app): array
{
    return $app->pdo->query('SELECT * FROM app_events ORDER BY id')->fetchAll();
}

function test_outlook_ics_times_and_privacy(): void
{
    $tz = new DateTimeZone('Europe/Berlin');
    $events = IcsEvent::parseAll(outlook_ics(), $tz);
    same(1, count($events));
    $e = $events[0];
    same('Messe Frankfurt Aufbau', $e->summary);
    same('2026-12-15T07:00:00+01:00', $e->start->format(DATE_ATOM));
    same('2026-12-15T21:30:00+01:00', $e->end->format(DATE_ATOM));
    same(false, $e->allDay);
    // UTC, ganztägig über mehrere Tage, ohne Ende
    $utc = IcsEvent::parseAll("BEGIN:VEVENT\nDTSTART:20260710T060000Z\nDTEND:20260710T160000Z\nSUMMARY:Sommer\nEND:VEVENT", $tz)[0];
    same('2026-07-10T08:00:00+02:00', $utc->start->format(DATE_ATOM));
    $allDay = IcsEvent::parseAll("BEGIN:VEVENT\nDTSTART;VALUE=DATE:20261216\nDTEND;VALUE=DATE:20261219\nSUMMARY:Dienstreise\nEND:VEVENT", $tz)[0];
    same(true, $allDay->allDay);
    same('2026-12-19T00:00:00+01:00', $allDay->end->format(DATE_ATOM));
    $outlookAllDay = IcsEvent::parseAll("BEGIN:VEVENT\nDTSTART;TZID=\"(UTC+01:00) Amsterdam, Berlin\":20261216T000000\n"
        . "DTEND;TZID=\"(UTC+01:00) Amsterdam, Berlin\":20261217T000000\nX-MICROSOFT-CDO-ALLDAYEVENT:TRUE\nEND:VEVENT", $tz)[0];
    same(true, $outlookAllDay->allDay);
    $noEnd = IcsEvent::parseAll("BEGIN:VEVENT\nDTSTART:20261216T090000\nEND:VEVENT", $tz)[0];
    same('10:00', $noEnd->end->format('H:i'));
    same(true, IcsEvent::parseAll("METHOD:CANCEL\nBEGIN:VEVENT\nDTSTART:20261216T090000\nEND:VEVENT", $tz)[0]->cancelled);
}

function test_mail_parsing_subject_and_sender(): void
{
    $m = MailMessage::parse(outlook_mail('Patrick.Mack@Firma.example', '=?utf-8?Q?WG:_Lange_Schicht_M=C3=BCnchen?=', outlook_ics()));
    same('patrick.mack@firma.example', $m->from);
    same('WG: Lange Schicht München', $m->subject);
    same(1, count($m->calendars));
    // Termin direkt als text/calendar (normales „Weiterleiten“ einer Besprechung, quoted-printable)
    $plain = "From: anika@arbeit.example\nSubject: Weiterleitung\nContent-Type: text/calendar; method=REQUEST\n"
        . "Content-Transfer-Encoding: quoted-printable\n\n" . quoted_printable_encode(outlook_ics('Inventur'));
    same('Inventur', IcsEvent::parseAll(MailMessage::parse($plain)->calendars[0], new DateTimeZone('Europe/Berlin'))[0]->summary);
}

function test_forwarded_appointment_lands_in_family_calendar(): void
{
    $box = new FakeMailbox();
    $box->add(outlook_mail(MAIL_PATRICK, 'WG: Messe Frankfurt Aufbau', outlook_ics()));
    $app = mail_app($box);
    $parent = client($app)->asParent();
    $phone = fake_phone($parent, 'https://push.example/patrick');

    $app->backgroundTasks();
    same([], $box->mails, 'Mail wird nach dem Lesen gelöscht');
    same(true, $box->closed);
    $rows = app_events($app);
    same(1, count($rows));
    same('Messe Frankfurt Aufbau', $rows[0]['title']);
    same('Outlook', $rows[0]['created_by']);
    same('', $rows[0]['location'], 'kein Ort aus der Firma');
    same('', $rows[0]['description'], 'keine Beschreibung aus der Firma');
    $patrickId = (int) $parent->profile('parent')['id'];
    same([$patrickId], json_decode($rows[0]['profile_ids'], true));

    // Im Kalender (Eltern und Küche) sichtbar, für Kinder nicht (betrifft sie nicht)
    $events = $parent->get('/api/calendar?from=2026-12-14&days=7')->data();
    $work = array_values(array_filter($events, fn ($e) => $e['title'] === 'Messe Frankfurt Aufbau'));
    same('2026-12-15T07:00:00+01:00', $work[0]['start']);
    same('💼', $work[0]['image']);
    same(1, count(array_filter(client($app)->asKitchen()->get('/api/calendar?from=2026-12-14&days=7')->data(),
        fn ($e) => $e['title'] === 'Messe Frankfurt Aufbau')));
    same(0, count(array_filter(client($app)->asChild()->get('/api/calendar?days=14')->data(),
        fn ($e) => $e['title'] === 'Messe Frankfurt Aufbau')));

    // Bestätigung aufs Handy
    same(1, count($GLOBALS['push_sent']));
    $msg = decrypt_push($phone, $GLOBALS['push_sent'][0]['body']);
    same('💼 Arbeitstermin von Elternteil 1', $msg['title']);
    same('Messe Frankfurt Aufbau · Di 15.12.2026, 07:00 – 21:30 Uhr', $msg['body']);

    // Status in den Einstellungen
    $status = $parent->get('/api/termin-postfach')->data();
    same(true, $status['active']);
    same('termine@familie.example', $status['address']);
    same(1, $status['last']['imported']);
}

function test_update_rename_and_cancel(): void
{
    $box = new FakeMailbox();
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $app = mail_app($box, $clock);
    $box->add(outlook_mail(MAIL_ANIKA, 'Inventur', outlook_ics('Inventur', uid: 'ABC')));
    $app->backgroundTasks();
    same(1, count(app_events($app)));

    // Zeit geändert und neutraler Titel im Betreff: derselbe Termin wird aktualisiert
    $clock->now += 10 * 60;
    $box->add(outlook_mail(MAIL_ANIKA, 'WG: Lange arbeiten', outlook_ics('Inventur', '20261215T080000', '20261215T220000', 'ABC')));
    $app->backgroundTasks();
    $rows = app_events($app);
    same(1, count($rows), 'kein doppelter Termin');
    same('Lange arbeiten', $rows[0]['title']);
    same('2026-12-15T22:00:00+01:00', $rows[0]['end_at']);

    // Abgesagt
    $clock->now += 10 * 60;
    $box->add(outlook_mail(MAIL_ANIKA, 'Abgesagt: Inventur', outlook_ics('Inventur', uid: 'ABC')));
    $app->backgroundTasks();
    same([], app_events($app));
}

function test_strangers_and_mails_without_appointment(): void
{
    $box = new FakeMailbox();
    $box->add(outlook_mail('fremd@spam.example', 'Gewinn', outlook_ics('Gewinnspiel')));
    $box->add("From: <" . MAIL_PATRICK . ">\nSubject: nur Text\nContent-Type: text/plain\n\nHallo");
    $box->add(outlook_mail('anika@arbeit.example.evil', 'Fast richtig', outlook_ics('Falsch')));
    $app = mail_app($box);
    $parent = client($app)->asParent();
    $phone = fake_phone($parent, 'https://push.example/patrick');
    $app->backgroundTasks();
    same([], app_events($app));
    same([], $box->mails, 'auch fremde Mails werden gelöscht');
    same(1, count($GLOBALS['push_sent']), 'nur Hinweis an Patrick');
    same('⚠️ Arbeitstermin nicht übernommen', decrypt_push($phone, $GLOBALS['push_sent'][0]['body'])['title']);
    $last = $parent->get('/api/termin-postfach')->data()['last'];
    same(2, $last['ignored']);
    same(1, $last['failed']);
}

function test_mailbox_checked_at_most_every_few_minutes(): void
{
    $box = new FakeMailbox();
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $app = mail_app($box, $clock);
    $app->backgroundTasks();
    $app->backgroundTasks();
    same(1, $box->opened);
    $clock->now += 2 * 60;
    $app->backgroundTasks();
    same(1, $box->opened);
    $clock->now += 61;
    $app->backgroundTasks();
    same(2, $box->opened);
    // Eltern können sofort abrufen; Kinder nicht
    $parent = client($app)->asParent();
    same(200, $parent->post('/api/termin-postfach/abrufen')->status);
    same(3, $box->opened);
    same(403, client($app)->asChild()->post('/api/termin-postfach/abrufen')->status);
    // Ohne Einrichtung passiert nichts
    $plain = new_app();
    $plain->backgroundTasks();
    same(404, client($plain)->asParent()->post('/api/termin-postfach/abrufen')->status);
    same(false, client($plain)->asParent()->get('/api/termin-postfach')->data()['active']);
}

function test_mailbox_error_is_reported_not_thrown(): void
{
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    $broken = new App(Config::fromArray(['db_path' => "$dir/t.db", 'seed_file' => null,
        'family_password_hash' => password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]),
        'termin_postfach' => ['benutzer' => 'x', 'server' => '127.0.0.1', 'port' => 1, 'verschluesselung' => 'keine']], $dir),
        new Clock(strtotime('2026-12-10 12:00:00')));
    $broken->backgroundTasks();   // darf nicht werfen
    $row = $broken->pdo->query("SELECT value FROM settings WHERE key = 'termin_postfach_ergebnis'")->fetchColumn();
    same(false, json_decode($row, true)['ok']);
}

/** Echter IMAP-Ablauf gegen einen kleinen Test-Server (ohne TLS). */
function test_imap_client_against_fake_server(): void
{
    $mail = outlook_mail(MAIL_PATRICK, 'WG: Messe', outlook_ics());
    $dir = sys_get_temp_dir() . '/fd-imap-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("$dir/mail.eml", $mail);
    $server = proc_open([PHP_BINARY, __DIR__ . '/fake_imap_server.php', "$dir/mail.eml", "$dir/log.txt"],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "$dir/err.txt", 'w']], $pipes);
    $port = (int) trim((string) fgets($pipes[1]));
    check($port > 0, 'Test-Server läuft');
    $box = new ImapMailbox('127.0.0.1', $port, 'termine@familie.example', 'pa"ss\\wort', false, 5);
    same(['7'], $box->ids());
    same(strlen($mail), $box->size('7'));
    same($mail, $box->fetch('7'));
    $box->delete('7');
    $box->close();
    proc_close($server);
    $log = (string) file_get_contents("$dir/log.txt");
    check(str_contains($log, 'LOGIN "termine@familie.example" "pa\\"ss\\\\wort"'), 'Anmeldung: ' . $log);
    check(str_contains($log, 'UID STORE 7 +FLAGS.SILENT (\\Deleted)'), 'gelöscht');
    check(str_contains($log, 'EXPUNGE'), 'aufgeräumt');
}

// --- GroupWise (Anikas Arbeit) -----------------------------------------------------------

/** iCalendar, wie GroupWise (über den Internet-Agenten GWIA) es nach außen schickt: Zeiten in UTC. */
function groupwise_ics(string $method = 'REQUEST', string $start = '20261216T060000Z', string $end = '20261216T200000Z'): string
{
    return "BEGIN:VCALENDAR\r\nMETHOD:$method\r\nPRODID:-//Novell Inc//Groupwise 18.4.1\r\nVERSION:2.0\r\n"
        . "BEGIN:VEVENT\r\nSTATUS:" . ($method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED') . "\r\n"
        . "DTSTART:$start\r\nDTEND:$end\r\nSUMMARY:Stadtratssitzung\r\nLOCATION:Rathaus\\, Sitzungssaal\r\n"
        . "DESCRIPTION:Tagesordnung siehe Anlage\r\nUID:20261210T101500Z_5E6B4A00D8F1\r\n"
        . "ORGANIZER;CN=\"Anika Mack\":MAILTO:" . MAIL_ANIKA . "\r\n"
        . "ATTENDEE;CN=\"termine\";PARTSTAT=NEEDS-ACTION;RSVP=TRUE:MAILTO:termine@familie.example\r\n"
        . "END:VEVENT\r\nEND:VCALENDAR\r\n";
}

/** Einladung mit dem Termin-Postfach als Empfänger: multipart/alternative mit Text, HTML und Kalender. */
function groupwise_invite(string $subject, string $ics): string
{
    $b = 'Part1A2B3C4D';
    return "From: \"Anika Mack\" <" . strtoupper(MAIL_ANIKA) . ">\r\nTo: termine@familie.example\r\nSubject: $subject\r\n"
        . "X-Mailer: GroupWise 18.4.1\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"=__$b\"\r\n\r\n"
        . "--=__$b\r\nContent-Type: text/plain; charset=US-ASCII\r\n\r\nStadtratssitzung\r\n"
        . "--=__$b\r\nContent-Type: text/html; charset=US-ASCII\r\n\r\n<p>Stadtratssitzung</p>\r\n"
        . "--=__$b\r\nContent-Type: text/calendar; method=" . (str_contains($ics, 'METHOD:CANCEL') ? 'CANCEL' : 'REQUEST') . "; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n$ics\r\n--=__$b--\r\n";
}

function test_groupwise_invitation_update_and_retract(): void
{
    $box = new FakeMailbox();
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $app = mail_app($box, $clock);
    $box->add(groupwise_invite('Stadtratssitzung', groupwise_ics()));
    $app->backgroundTasks();
    $rows = app_events($app);
    same(1, count($rows));
    same('Stadtratssitzung', $rows[0]['title']);
    same('2026-12-16T07:00:00+01:00', $rows[0]['start_at'], 'UTC aus GroupWise in deutscher Zeit');
    same('2026-12-16T21:00:00+01:00', $rows[0]['end_at']);
    same('', $rows[0]['location']);
    $anikaId = (int) $app->pdo->query("SELECT id FROM profiles WHERE name = 'Elternteil 2'")->fetchColumn();
    same([$anikaId], json_decode($rows[0]['profile_ids'], true), 'Termin gehört Anika');

    // Verschoben: GroupWise schickt dieselbe UID erneut
    $clock->now += 600;
    $box->add(groupwise_invite('Stadtratssitzung', groupwise_ics('REQUEST', '20261216T070000Z', '20261216T210000Z')));
    $app->backgroundTasks();
    $rows = app_events($app);
    same(1, count($rows));
    same('2026-12-16T22:00:00+01:00', $rows[0]['end_at']);

    // Zurückgezogen: GroupWise schickt METHOD:CANCEL mit „Abgesagt“ bzw. „Retracted“ im Betreff
    $clock->now += 600;
    $box->add(groupwise_invite('Zurückgezogen: Stadtratssitzung', groupwise_ics('CANCEL')));
    $app->backgroundTasks();
    same([], app_events($app));
}

function test_groupwise_forward_with_item_attached(): void
{
    // „Weiterleiten“ in GroupWise hängt den Termin als eigene Nachricht an (message/rfc822)
    $inner = groupwise_invite('Stadtratssitzung', groupwise_ics());
    $mail = "From: Anika Mack <" . MAIL_ANIKA . ">\r\nSubject: Fwd: Stadtratssitzung\r\nMIME-Version: 1.0\r\n"
        . "Content-Type: multipart/mixed; boundary=\"=__Outer\"\r\n\r\n--=__Outer\r\nContent-Type: text/plain\r\n\r\n\r\n"
        . "--=__Outer\r\nContent-Type: message/rfc822\r\n\r\n$inner\r\n--=__Outer--\r\n";
    $box = new FakeMailbox();
    $box->add($mail);
    $app = mail_app($box);
    $app->backgroundTasks();
    $rows = app_events($app);
    same(1, count($rows));
    same('Stadtratssitzung', $rows[0]['title']);
}
