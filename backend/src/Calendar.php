<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Kalenderquellen.
 *
 * Google-Kalender „Familie“ (Google.php, wenn eingerichtet), sonst Beispieltermine,
 * dazu die in der App entstandenen Termine (z. B. angenommene Wünsche).
 */
final class Event
{
    /** @param list<int> $profileIds leer = ganze Familie */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly bool $allDay = false,
        public readonly string $location = '',
        public readonly string $description = '',
        public readonly string $calendar = 'familie',   // "familie" oder "privat"
        public readonly array $profileIds = [],
        public readonly string $image = '',   // leer = Bild aus dem Titel (Images)
        public readonly bool $recurring = false,   // Teil einer Serie (Google)
        public readonly bool $editable = false,    // in der App ganz änderbar und löschbar (App- und Google-Termine)
        public readonly array $meta = [],          // Zusatzangaben, z. B. Geburtstag: kind, birthday_id, name, age
    ) {
    }

    /** Findet der Termin (auch teilweise) in [$from, $to) statt? */
    public function overlaps(DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        return $this->start < $to && ($this->start >= $from || $this->end > $from);
    }

    /** Uhrzeit für die Anzeige an einem Tag; mehrtägig mit Uhrzeit: am ersten Tag „ab“, am letzten „bis“, dazwischen ganztags. */
    public function timeOn(DateTimeImmutable $day, DateTimeZone $tz): string
    {
        $next = $day->modify('+1 day');
        $start = $this->start->setTimezone($tz);
        $end = $this->end->setTimezone($tz);
        return match (true) {
            $this->allDay || ($start < $day && $end >= $next) => 'ganztags',
            $start < $day => 'bis ' . $end->format('H:i'),
            $end > $next => 'ab ' . $start->format('H:i'),
            default => $start->format('H:i') . '–' . $end->format('H:i'),
        };
    }

    public function concerns(int $profileId): bool
    {
        return $this->profileIds === [] || in_array($profileId, $this->profileIds, true);
    }
}

interface CalendarSource
{
    /** @return list<Event> Termine, die [$start, $end) berühren (auch schon laufende mehrtägige), nach Beginn sortiert */
    public function events(DateTimeImmutable $start, DateTimeImmutable $end): array;
}

/**
 * Termine, die in der App selbst entstehen (z. B. angenommene Terminwünsche der Kinder).
 * Liegen in der eigenen Datenbank; später zusätzlich in den Google-Kalender übertragbar.
 */
final class AppCalendar implements CalendarSource
{
    public function __construct(private readonly \PDO $pdo, private readonly DateTimeZone $tz)
    {
    }

    public function events(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        // Wenige Einträge: alle lesen und hier genau filtern (Zeitzonen-sicher)
        $out = [];
        foreach ($this->pdo->query('SELECT * FROM app_events')->fetchAll() as $row) {
            $e = new Event('app-' . $row['id'], $row['title'], (new DateTimeImmutable($row['start_at']))->setTimezone($this->tz),
                (new DateTimeImmutable($row['end_at']))->setTimezone($this->tz), (bool) $row['all_day'],
                $row['location'], $row['description'], 'familie',
                array_map('intval', json_decode((string) $row['profile_ids'], true) ?: []), $row['image'], editable: true);
            if ($e->overlaps($start, $end)) {
                $out[] = $e;
            }
        }
        return $out;
    }
}

/** Mehrere Quellen zu einem Kalender zusammenführen. */
final class MergedCalendar implements CalendarSource
{
    /** @param list<CalendarSource> $sources */
    public function __construct(private readonly array $sources)
    {
    }

    public function events(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $all = [];
        foreach ($this->sources as $source) {
            array_push($all, ...$source->events($start, $end));
        }
        usort($all, fn (Event $a, Event $b) => $a->start <=> $b->start);
        return $all;
    }
}

/** Beispieltermine rund um den heutigen Tag, damit die Oberfläche etwas zeigt. */
final class DemoCalendar implements CalendarSource
{
    /** @param list<int> $childIds @param list<int> $parentIds */
    public function __construct(
        private readonly DateTimeZone $tz,
        private readonly array $childIds,
        private readonly array $parentIds,
        private readonly DateTimeImmutable $today,
    ) {
    }

    private function at(DateTimeImmutable $day, int $hour, int $minute = 0): DateTimeImmutable
    {
        return $day->setTimezone($this->tz)->setTime($hour, $minute);
    }

    public function events(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $today = $this->today->setTime(0, 0);
        $day = fn (int $offset) => $today->modify("+$offset day");
        $kid1 = array_slice($this->childIds, 0, 1);
        $parent1 = array_slice($this->parentIds, 0, 1);
        $kid2 = array_slice($this->childIds, 1, 1);
        $demo = [];
        // Wiederkehrende Termine für jeden Tag im gefragten Zeitraum (z. B. ganze Woche ab Montag)
        for ($d = $start->setTimezone($this->tz)->setTime(0, 0); $d < $end; $d = $d->modify('+1 day')) {
            $weekday = (int) $d->format('N');
            if ($weekday <= 5) {
                $demo[] = new Event('kita-' . $d->format('Y-m-d'), 'Kita', $this->at($d, 8), $this->at($d, 15),
                    location: 'Kita', description: 'Brotdose und Wechselsachen', profileIds: $kid1);
            }
            if ($weekday === (int) $today->format('N')) {
                $demo[] = new Event('schwimmen-' . $d->format('Y-m-d'), 'Schwimmkurs', $this->at($d, 16), $this->at($d, 17),
                    location: 'Hallenbad', description: 'Badesachen, Handtuch', profileIds: $kid1);
            }
            if ($weekday === 2) {
                $demo[] = new Event('krabbel-' . $d->format('Y-m-d'), 'Krabbelgruppe', $this->at($d, 9, 30), $this->at($d, 11),
                    location: 'Familienzentrum', profileIds: $kid2);
            }
            if ($weekday === 6) {
                $demo[] = new Event('markt-' . $d->format('Y-m-d'), 'Wochenmarkt', $this->at($d, 9), $this->at($d, 10),
                    location: 'Marktplatz', description: 'Obst und Eier');
            }
        }
        $demo[] = new Event('oma-' . $day(1)->format('Y-m-d'), 'Besuch bei Oma', $this->at($day(1), 15), $this->at($day(1), 18),
            location: 'Bei Oma', description: 'Kuchen mitbringen');
        $demo[] = new Event('zahnarzt-' . $day(2)->format('Y-m-d'), 'Zahnarzt', $this->at($day(2), 10), $this->at($day(2), 10, 30),
            location: 'Praxis', calendar: 'privat', profileIds: $parent1);
        $demo[] = new Event('geburtstag-' . $day(4)->format('Y-m-d'), 'Kindergeburtstag', $this->at($day(4), 14), $this->at($day(4), 17),
            description: 'Geschenk besorgen');

        $demo = array_values(array_filter($demo, fn (Event $e) => $e->start >= $start && $e->start < $end));
        usort($demo, fn (Event $a, Event $b) => $a->start <=> $b->start);
        return $demo;
    }
}
