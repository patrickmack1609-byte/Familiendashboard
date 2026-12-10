<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Kalenderquellen.
 *
 * Heute gibt es nur eine Demo-Quelle. Als Nächstes kommt die Anbindung an den
 * gemeinsamen Google-Kalender "Familie" (siehe README, Fahrplan). Weil es auf dem
 * Webspace keine Hintergrunddienste gibt, wird die Quelle beim Aufruf gelesen und
 * für einige Minuten zwischengespeichert.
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
    ) {
    }

    public function concerns(int $profileId): bool
    {
        return $this->profileIds === [] || in_array($profileId, $this->profileIds, true);
    }
}

interface CalendarSource
{
    /** @return list<Event> Termine mit Beginn in [$start, $end), nach Beginn sortiert */
    public function events(DateTimeImmutable $start, DateTimeImmutable $end): array;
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
        $demo = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $d = $day($offset);
            if ((int) $d->format('N') <= 5) {
                $demo[] = new Event('kita-' . $d->format('Y-m-d'), 'Kita', $this->at($d, 8), $this->at($d, 15),
                    location: 'Kita', description: 'Brotdose und Wechselsachen', profileIds: $kid1);
            }
        }
        $demo[] = new Event('schwimmen-' . $today->format('Y-m-d'), 'Schwimmkurs', $this->at($today, 16), $this->at($today, 17),
            location: 'Hallenbad', description: 'Badesachen, Handtuch', profileIds: $kid1);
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
