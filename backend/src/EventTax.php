<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Haken „Steuererklärung“ bei Terminen (z. B. Fahrten zum Arzt) für das Blatt im Jahresabschluss.
 * Titel, Zeit, Ort und Personen werden mitgespeichert: So steht der Termin auch dann in der Liste,
 * wenn der Google-Kalender beim Erstellen der Excel-Datei nicht erreichbar ist.
 */
final class EventTax
{
    public function __construct(private readonly PDO $pdo, private readonly DateTimeZone $tz)
    {
    }

    public function isSet(string $eventId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM event_tax WHERE event_id = ?');
        $stmt->execute([$eventId]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string,true> alle Termin-IDs mit Haken */
    public function ids(): array
    {
        return array_fill_keys($this->pdo->query('SELECT event_id FROM event_tax')->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** Haken setzen; ist er schon gesetzt, die Angaben zum Termin nachziehen. */
    public function save(Event $e): void
    {
        $this->pdo->prepare('INSERT INTO event_tax (event_id, title, start_at, end_at, all_day, profile_ids, location)
            VALUES (:id, :t, :s, :e, :a, :p, :l)
            ON CONFLICT(event_id) DO UPDATE SET title = :t, start_at = :s, end_at = :e, all_day = :a, profile_ids = :p, location = :l')
            ->execute(['id' => $e->id, 't' => $e->title, 's' => $e->start->format(DATE_ATOM), 'e' => $e->end->format(DATE_ATOM),
                'a' => (int) $e->allDay, 'p' => json_encode($e->profileIds), 'l' => $e->location]);
    }

    public function forget(string $eventId): void
    {
        $this->pdo->prepare('DELETE FROM event_tax WHERE event_id = ?')->execute([$eventId]);
    }

    /** Im Google-Kalender verschobene oder umbenannte Termine nachziehen. @param list<Event> $events */
    public function refresh(array $events): void
    {
        $ids = $this->ids();
        foreach ($ids ? $events : [] as $e) {
            if (isset($ids[$e->id])) {
                $this->save($e);
            }
        }
    }

    /**
     * Termine mit Haken, die in diesem Jahr beginnen, nach Datum sortiert (Enddatum ganztägiger Termine = letzter Tag).
     * @return list<array{id:string,title:string,start:DateTimeImmutable,last:DateTimeImmutable,all_day:bool,ids:list<int>,location:string,note:string,tax_kind:?string}>
     */
    public function forYear(int $year): array
    {
        $out = [];
        $rows = $this->pdo->query("SELECT t.*, COALESCE(n.note, '') AS note FROM event_tax t LEFT JOIN event_notes n ON n.event_id = t.event_id");
        foreach ($rows->fetchAll() as $r) {
            $start = (new DateTimeImmutable($r['start_at']))->setTimezone($this->tz);
            if ((int) $start->format('Y') !== $year) {
                continue;
            }
            $end = (new DateTimeImmutable($r['end_at']))->setTimezone($this->tz);
            $out[] = ['id' => $r['event_id'], 'title' => $r['title'], 'start' => $start,
                'last' => $r['all_day'] ? $end->modify('-1 day') : $end, 'all_day' => (bool) $r['all_day'],
                'ids' => array_map('intval', json_decode((string) $r['profile_ids'], true) ?: []),
                'location' => $r['location'], 'note' => $r['note'], 'tax_kind' => $r['tax_kind']];
        }
        usort($out, fn ($a, $b) => $a['start'] <=> $b['start'] ?: strcmp($a['title'], $b['title']));
        return $out;
    }
}
