<?php
declare(strict_types=1);

// Haken „Steuererklärung“ bei Terminen und das Blatt „Termine Steuer“ im Jahresabschluss.

use Familie\PlanExport;

/** Jahresabschluss 2026 am 03.01.2027 schreiben, Inhalt des Blattes „Termine Steuer“ als XML. */
function tax_sheet(Familie\App $app, ?Closure $calendar = null): string
{
    $dir = sys_get_temp_dir() . '/fd-tax-' . bin2hex(random_bytes(6));
    $today = new DateTimeImmutable('2027-01-03', new DateTimeZone('Europe/Berlin'));
    $file = (new PlanExport($app->pdo, $dir, $today, $calendar))->year(2026)['file'];
    $zip = new ZipArchive();
    check($zip->open("$dir/$file") === true, 'öffnet als ZIP');
    preg_match_all('/<sheet name="([^"]+)"/', (string) $zip->getFromName('xl/workbook.xml'), $m);
    same('Termine Steuer', end($m[1]), 'letztes Blatt');
    $xml = (string) $zip->getFromName('xl/worksheets/sheet' . count($m[1]) . '.xml');
    $zip->close();
    return $xml;
}

function test_tax_events_in_year_export(): void
{
    $c = client()->asParent();
    $kid = $c->profile('child');
    check(str_contains(tax_sheet($c->app), 'Kein Termin mit Haken'), 'leeres Blatt mit Erklärung');

    $add = fn (array $b) => $c->post('/api/calendar/events', $b)->data();
    $late = $add(['title' => 'Orthopäde', 'date' => '2026-12-14', 'time' => '09:00', 'end_time' => '10:15', 'location' => 'Praxis Süd',
        'profile_ids' => [$kid['id']], 'tax' => true]);
    same(true, $late['tax']);
    $c->put("/api/calendar/{$late['id']}/note", ['note' => '24 km hin und zurück']);
    $add(['title' => 'Kur', 'date' => '2026-03-02', 'extra_days' => 4, 'tax' => true]);
    $add(['title' => 'Kino', 'date' => '2026-12-15', 'time' => '18:00']);
    $add(['title' => 'Arzt im neuen Jahr', 'date' => '2027-01-11', 'time' => '08:00', 'tax' => true]);

    $xml = tax_sheet($c->app);
    foreach (['14.12.2026', '09:00–10:15', 'Orthopäde', 'Praxis Süd', $kid['name'], '24 km hin und zurück', '<v>7.2</v>',
        '02.03.2026', '06.03.2026', 'ganztägig', 'Ganze Familie', '2 Termine mit Haken'] as $text) {
        check(str_contains($xml, $text), "fehlt: $text");
    }
    check(strpos($xml, 'Kur') < strpos($xml, 'Orthopäde'), 'nach Datum sortiert');
    check(!str_contains($xml, 'Kino') && !str_contains($xml, 'neuen Jahr'), 'nur Haken und nur dieses Jahr');

    // Im Kalender steht der Haken; ohne Feld tax bleibt er, mit false geht er weg
    $find = fn () => array_column($c->get('/api/calendar?from=2026-12-14&days=2')->data(), 'tax', 'title');
    same([true, false], [$find()['Orthopäde'], $find()['Kino']]);
    $body = ['title' => 'Orthopäde Nachsorge', 'date' => '2026-12-14', 'time' => '09:00'];
    same(true, $c->patch("/api/calendar/events/{$late['id']}", $body)->data()['tax'], 'Haken bleibt');
    check(str_contains(tax_sheet($c->app), 'Orthopäde Nachsorge'), 'neuer Titel in der Liste');
    same(false, $c->patch("/api/calendar/events/{$late['id']}", $body + ['tax' => false])->data()['tax']);
    check(!str_contains(tax_sheet($c->app), 'Orthopäde'), 'ohne Haken nicht mehr in der Liste');

    // Gelöscht: die freie Nummer darf den Haken nicht an den nächsten Termin vererben
    $x = $add(['title' => 'Zahnarzt', 'date' => '2026-12-16', 'tax' => true]);
    $c->delete("/api/calendar/events/{$x['id']}");
    same(false, $add(['title' => 'Backen', 'date' => '2026-12-16'])['tax']);
}

function test_tax_flag_on_google_events(): void
{
    $app = google_app();
    $c = client($app)->asParent();
    $r = $c->patch('/api/calendar/events/g-zahn1', ['title' => 'Zahnarzt', 'date' => '2026-12-14', 'time' => '10:00', 'end_time' => '10:30',
        'location' => 'Praxis', 'profile_ids' => [], 'tax' => true]);
    same(true, $r->data()['tax'], $r->body);
    same(true, google_week($c)['g-zahn1']['tax']);
    $child = client($app)->asChild()->get('/api/calendar?from=2026-12-14&days=1')->data();
    check($child && !array_key_exists('tax', $child[0]), 'Kinder sehen nichts von der Steuer');

    // Direkt bei Google verschoben: der Jahresabschluss holt den aktuellen Stand
    $GLOBALS['g_events']['zahn1']['start']['dateTime'] = '2026-12-15T11:00:00+01:00';
    $GLOBALS['g_events']['zahn1']['end']['dateTime'] = '2026-12-15T11:45:00+01:00';
    $source = function ($from, $to) use ($app) {
        $m = new ReflectionMethod($app, 'calendarSource');
        return $m->invoke($app, $from)->events($from, $to);
    };
    $xml = tax_sheet($app, $source);
    check(str_contains($xml, '15.12.2026') && str_contains($xml, '11:00–11:45'), 'verschobener Termin');
    check(!str_contains($xml, 'nicht mehr im Kalender'), 'kein Hinweis');

    // Google nicht erreichbar: gespeicherte Angaben statt leerer Liste
    $xml = tax_sheet($app, fn () => throw new Familie\HttpError(502, 'Google aus'));
    check(str_contains($xml, 'Zahnarzt') && !str_contains($xml, 'nicht mehr im Kalender'), 'gespeicherter Stand');

    // Bei Google gelöscht: bleibt mit Hinweis stehen
    check(str_contains(tax_sheet($app, fn () => []), 'nicht mehr im Kalender'), 'Hinweis');
}

function test_driven_km_from_note(): void
{
    foreach (['4km' => 8.0, '4 km' => 8.0, 'Überweisung, 12,5 Kilometer' => 25.0, '4 km einfach' => 8.0, '24 km hin und zurück' => 24.0, 'gesamt 9 km' => 9.0,
        'Hin- und Rückfahrt 10 km' => 10.0, '' => null, 'Versichertenkarte' => null, '0 km' => null, '30 km/h Zone' => null, '1.200 km' => null] as $text => $km) {
        same($km, Familie\EventTax::drivenKm($text), $text);
    }
}

function test_km_from_google_description_and_only_for_health(): void
{
    $c = client()->asParent();
    $add = fn (array $b) => $c->post('/api/calendar/events', $b + ['date' => '2026-12-14', 'tax' => true])->data();
    $add(['title' => 'Zahnarzt', 'description' => 'Praxis 5 km']);
    $work = $add(['title' => 'Seminar']);
    $c->put("/api/calendar/{$work['id']}/note", ['note' => '50 km']);
    $tax = array_column($c->get('/api/planning?year=2026')->data()['tax'], 'cents', 'name');
    same(['Zahnarzt' => 300, 'Seminar' => null], ['Zahnarzt' => $tax['Zahnarzt'], 'Seminar' => $tax['Seminar']]);
}
