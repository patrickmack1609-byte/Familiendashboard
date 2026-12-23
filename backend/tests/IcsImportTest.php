<?php
declare(strict_types=1);

// Termin-Dateien (.ics) aus dem Browser oder der Widget-App: nur lesen, gespeichert wird über /calendar/events.

function ics_file(string ...$events): string
{
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"
        . implode('', array_map(fn (string $e) => "BEGIN:VEVENT\r\n" . str_replace("\n", "\r\n", $e) . "\r\nEND:VEVENT\r\n", $events))
        . "END:VCALENDAR\r\n";
}

function test_ics_reads_hairdresser_event_without_saving(): void
{
    $c = client()->asParent();
    $ics = ics_file("UID:1\nDTSTART:20261215T130700Z\nDTEND:20261215T140000Z\nSUMMARY:Friseur\\, Schneiden\n"
        . "LOCATION:Salon Schön\\, Hauptstr. 1\nDESCRIPTION:Bitte <b>pünktlich</b><br>Tel. 123\\nDanke");
    $r = $c->post('/api/calendar/ics', ['ics' => $ics]);
    same(200, $r->status);
    same([['title' => 'Friseur, Schneiden', 'date' => '2026-12-15', 'time' => '14:07', 'end_time' => '15:00', 'extra_days' => 0,
        'location' => 'Salon Schön, Hauptstr. 1', 'note' => 'Bitte pünktlich Tel. 123 Danke',
        'recurring' => false, 'cancelled' => false, 'exists' => false]], $r->data()['events']);
    same([], array_values(array_filter($c->get('/api/calendar?days=7')->data(), fn ($e) => str_starts_with($e['title'], 'Friseur'))));
}

function test_ics_marks_event_that_exists(): void
{
    $c = client()->asParent();
    $ics = ics_file("UID:1\nDTSTART;TZID=Europe/Berlin:20261215T140000\nDURATION:PT45M\nSUMMARY:Friseur");
    $e = $c->post('/api/calendar/ics', ['ics' => $ics])->data()['events'][0];
    same('14:45', $e['end_time']);
    same(201, $c->post('/api/calendar/events', $e)->status);
    same(true, $c->post('/api/calendar/ics', ['ics' => $ics])->data()['events'][0]['exists']);
}

function test_ics_multi_day_keeps_its_end(): void
{
    $c = client()->asParent();
    $events = $c->post('/api/calendar/ics', ['ics' => ics_file(
        "UID:2\nDTSTART;TZID=Europe/Berlin:20261212T220000\nDTEND;TZID=Europe/Berlin:20261213T010000\nSUMMARY:Feier",
        "UID:1\nDTSTART;VALUE=DATE:20261211\nDTEND;VALUE=DATE:20261214\nSUMMARY:Messe")])->data()['events'];
    same(['Messe', 'Feier'], array_column($events, 'title'), 'nach Beginn sortiert');
    same([2, 1], array_column($events, 'extra_days'));
    $ends = array_map(fn (array $e) => $c->post('/api/calendar/events', $e)->data()['end'], $events);
    same(['2026-12-14T00:00:00+01:00', '2026-12-13T01:00:00+01:00'], $ends);
    same(400, $c->post('/api/calendar/events', ['extra_days' => -1] + $events[0])->status);
}

function test_ics_series_and_cancellation(): void
{
    $c = client()->asParent();
    $events = $c->post('/api/calendar/ics', ['ics' => ics_file(
        "UID:1\nDTSTART:20261215T130000Z\nRRULE:FREQ=WEEKLY\nSUMMARY:Kurs",
        "UID:1\nRECURRENCE-ID:20261222T130000Z\nDTSTART:20261222T150000Z\nSUMMARY:Kurs",
        "UID:2\nDTSTART:20261216T130000Z\nSTATUS:CANCELLED\nSUMMARY:Friseur")])->data()['events'];
    same([true, false], array_column($events, 'recurring'));
    same([false, true], array_column($events, 'cancelled'));
}

function test_ics_errors_and_access(): void
{
    $c = client()->asParent();
    same(422, $c->post('/api/calendar/ics', ['ics' => 'unlesbar'])->status);
    same(400, $c->post('/api/calendar/ics', [])->status);
    same(400, $c->post('/api/calendar/ics', ['ics' => str_repeat('x', 200_001)])->status);
    same(403, client()->asChild()->post('/api/calendar/ics', ['ics' => ics_file("DTSTART:20261215T130000Z")])->status);
}
