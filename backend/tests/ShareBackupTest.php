<?php
declare(strict_types=1);

// Backup auf den Storage Share: hochladen, zurücklesen, Auslagern erst nach der SSD-Kopie.

/** Nextcloud im Kleinen: Dateien im Speicher, die Freigabe erlaubt nur lesen und neu anlegen. */
final class FakeShare
{
    /** @var array<string,string> */
    public array $files = [];
    /** @var array<string,true> */
    public array $folders = ['' => true];
    public bool $down = false;
    public bool $corrupt = false;
    public bool $writable = false;
    public int $requests = 0;

    public function __invoke(string $method, string $url, array $headers, string $body): array
    {
        $this->requests++;
        if ($this->down) {
            return [0, ''];
        }
        same('Basic ' . base64_encode('app-backup:geheim'), $headers['Authorization']);
        $prefix = 'https://nx1.your-storageshare.de/remote.php/dav/files/app-backup/Familiendashboard/';
        check(str_starts_with($url, $prefix), $url);
        $path = rawurldecode(substr($url, strlen($prefix)));
        $parent = str_contains($path, '/') ? dirname($path) : '';
        switch ($method) {
            case 'GET':
                return isset($this->files[$path]) ? [200, $this->files[$path]] : [404, ''];
            case 'MKCOL':
                if (isset($this->folders[$path])) {
                    return [405, ''];
                }
                check(isset($this->folders[$parent]), "Oberordner fehlt: $path");
                $this->folders[$path] = true;
                return [201, ''];
            case 'PUT':
                if (!isset($this->folders[$parent])) {
                    return [409, ''];
                }
                if (isset($this->files[$path]) && !$this->writable) {
                    return [403, ''];
                }
                $this->files[$path] = $this->corrupt ? substr($body, 1) : $body;
                return [201, ''];
            default:
                return [$this->writable ? 204 : 403, ''];
        }
    }
}

/** @return array{0:\Familie\App,1:FakeShare,2:Clock} */
function share_app(string $time = '2026-12-28 03:00:00'): array
{
    $clock = new Clock(strtotime("$time Europe/Berlin"));
    $app = new_app($clock, ['storage_share' => ['adresse' => 'https://nx1.your-storageshare.de/', 'benutzer' => 'app-backup', 'app_passwort' => 'geheim']]);
    $share = new FakeShare();
    $app->shareHttp = $share(...);
    return [$app, $share, $clock];
}

function share_at(Clock $clock, string $time): void
{
    $clock->now = strtotime("$time Europe/Berlin");
}

function test_share_backup_is_off_without_settings(): void
{
    same(null, new_app()->shareBackup());
    // ohne HTTPS ginge das Passwort offen durchs Netz
    same(null, new_app(null, ['storage_share' => ['adresse' => 'http://nx1.your-storageshare.de', 'benutzer' => 'a', 'app_passwort' => 'b']])->shareBackup());
}

function test_share_backup_uploads_everything_at_night(): void
{
    [$app, $share, $clock] = share_app('2026-12-28 02:59:00');
    $c = client($app)->asParent();
    [, $rec] = expense_with_receipt($c);
    same('wartet', $app->shareBackup()->run());
    same([], $share->files);
    share_at($clock, '2026-12-28 03:00:00');
    same('wartet', $app->shareBackup()->run(1, fromHour: 6), 'Ersatz erst morgens');
    // Ohne Zeitbudget: ein Stück nach dem anderen
    same('weiter', $app->shareBackup()->run(0));
    same(['Datenbank/2026/2026-12-28_familiendashboard.db'], array_keys($share->files));
    same('fertig', $app->shareBackup()->run());
    $receipt = 'Belege/2026/' . $rec['name'];
    same(file_get_contents(dirname($app->config->dbPath) . '/belege/2026/' . $rec['name']), $share->files[$receipt]);
    check(count(preg_grep('#^Budgetplanung/.+\.xlsx$#', array_keys($share->files))) >= 1, 'Excel-Abschluss angelegt und gesichert');

    // Die Kopie der Datenbank lässt sich öffnen
    $tmp = tempnam(sys_get_temp_dir(), 'fd');
    file_put_contents($tmp, $share->files['Datenbank/2026/2026-12-28_familiendashboard.db']);
    $db = new PDO("sqlite:$tmp");
    same('ok', $db->query('PRAGMA integrity_check')->fetchColumn());
    same(1, (int) $db->query('SELECT COUNT(*) FROM receipts')->fetchColumn());
    unlink($tmp);

    // Fertig für heute; in der nächsten Nacht nur die Datenbank
    $before = count($share->files);
    same('nichts', $app->shareBackup()->run());
    share_at($clock, '2026-12-29 03:00:00');
    same('fertig', $app->shareBackup()->run());
    same($before + 1, count($share->files));
}

function test_share_backup_never_overwrites(): void
{
    [$app, $share] = share_app();
    [, $rec] = expense_with_receipt(client($app)->asParent());
    $share->folders += ['Belege' => true, 'Belege/2026' => true];
    $share->files["Belege/2026/{$rec['name']}"] = 'alter Inhalt';
    $share->writable = true;   // selbst wenn die Freigabe zu viel erlaubt
    same('fertig', $app->shareBackup()->run());
    same('alter Inhalt', $share->files["Belege/2026/{$rec['name']}"]);
    same(2, count(preg_grep('#^Belege/2026/#', array_keys($share->files))));
    same(2, count($app->shareBackup()->selfTest()), 'Einrichtung meldet zu viele Rechte');
    $share->writable = false;
    share_app_later($app);
    same([], $app->shareBackup()->selfTest());
}

/** Eine Sekunde weiter, damit die Testdatei einen neuen Namen bekommt. */
function share_app_later(\Familie\App $app): void
{
    $clock = (new ReflectionProperty($app, 'clock'))->getValue($app);
    $clock = (new ReflectionFunction($clock))->getClosureThis();
    $clock->now++;
}

function test_share_backup_failure_retries_and_warns(): void
{
    [$app, $share, $clock] = share_app();
    [, $rec] = expense_with_receipt($c = client($app)->asParent());
    $p256 = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]))['ec'];
    $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    same(200, $c->post('/api/push/subscribe', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/x',
        'keys' => ['p256dh' => $b64("\x04" . str_pad($p256['x'], 32, "\0", STR_PAD_LEFT) . str_pad($p256['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => $b64(random_bytes(16))]])->status);
    $share->down = true;
    same('fehler', $app->shareBackup()->run());
    check(str_contains($app->shareBackup()->state()['error'], 'nicht erreichbar'));
    $n = $share->requests;
    share_at($clock, '2026-12-28 03:10:00');
    same('wartet', $app->shareBackup()->run(), 'nicht jede Minute');
    same($n, $share->requests);
    // Beschädigte Kopie zählt nicht
    $share->down = false;
    $share->corrupt = true;
    share_at($clock, '2026-12-28 03:20:00');
    same('fehler', $app->shareBackup()->run());
    same([], $GLOBALS['push_sent']);
    share_at($clock, '2026-12-30 03:20:00');
    $app->shareBackup()->run();
    same([], $GLOBALS['push_sent'], 'nicht nachts');
    share_at($clock, '2026-12-30 08:00:00');
    $app->shareBackup()->run();
    $app->shareBackup()->run();
    same(1, count($GLOBALS['push_sent']), 'einmal am Tag');
    $share->corrupt = false;
    share_at($clock, '2026-12-30 09:00:00');
    same('fertig', $app->shareBackup()->run());
    same(null, $app->shareBackup()->state()['error']);

    // Fehlt eine Datei auf Strato, wird der Rest trotzdem gesichert und der Fehler gemeldet
    $c = client($app)->asParent();   // Anmeldung ist inzwischen abgelaufen
    [, $second] = expense_with_receipt($c, '2026-12-08');
    [, $third] = expense_with_receipt($c, '2026-12-07');
    unlink(dirname($app->config->dbPath) . '/belege/2026/' . $second['name']);
    share_at($clock, '2026-12-31 03:00:00');
    same('fehler', $app->shareBackup()->run());
    check(isset($share->files['Belege/2026/' . $third['name']]));
    check(str_contains($app->shareBackup()->state()['error'], $second['name']));
}

function test_old_files_leave_strato_only_after_ssd_copy(): void
{
    [$app, $share, $clock] = share_app('2028-12-20 03:00:00');
    [, $rec] = expense_with_receipt(client($app)->asParent());   // gekauft am 09.12.2026
    $file = dirname($app->config->dbPath) . '/belege/2026/' . $rec['name'];
    same('fertig', $app->shareBackup()->run());
    check(is_file($file), 'noch keine SSD-Kopie');

    // SSD-Kopie von vor dem Hochladen oder aus der Zukunft zählt nicht
    foreach (['2028-12-19T10:00:00Z', '2030-01-01T10:00:00Z', 'kaputt'] as $i => $text) {
        $share->files['SSD-Kopie/letzte.txt'] = $text;
        share_at($clock, '2028-12-2' . ($i + 1) . ' 03:00:00');
        same('fertig', $app->shareBackup()->run());
        check(is_file($file), $text);
    }
    // Kopie auf dem Storage Share inzwischen verändert: nicht löschen, neu hochladen
    $share->files['SSD-Kopie/letzte.txt'] = "2028-12-24T10:00:00Z\n";
    $path = 'Belege/2026/' . $rec['name'];
    $good = $share->files[$path];
    $share->files[$path] = 'verschlüsselt';
    share_at($clock, '2028-12-25 03:00:00');
    same('fertig', $app->shareBackup()->run());
    check(is_file($file));
    share_at($clock, '2028-12-26 03:00:00');
    same('fertig', $app->shareBackup()->run());
    check(is_file($file), 'neue Kopie ist noch nicht auf der SSD');
    same(2, count(array_filter($share->files, fn ($b, $p) => str_starts_with($p, 'Belege/'), ARRAY_FILTER_USE_BOTH)));

    $share->files['SSD-Kopie/letzte.txt'] = "2028-12-26T10:00:00Z\n";
    share_at($clock, '2028-12-27 03:00:00');
    same('fertig', $app->shareBackup()->run());
    check(!is_file($file), 'jetzt ausgelagert');
    check(in_array($good, $share->files, true), 'Kopie bleibt');
    $row = client($app)->asParent()->get('/api/receipts')->data()['receipts'][0];
    same([true, 1237], [$row['archived'], $row['amount_cents']]);
}
