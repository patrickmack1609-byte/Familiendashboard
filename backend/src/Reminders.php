<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Push-Erinnerungen vor Terminen, je Elternteil mit eigener Vorlaufzeit.
 * Strato Basic hat keinen Cronjob: geprüft wird bei Anfragen an die App (höchstens einmal pro Minute),
 * das Küchen-Display fragt dafür jede Minute an; optional ruft der Pi /api/reminders/tick auf.
 * Ganztägige Termine zählen ab 07:00 Uhr an ihrem Tag.
 */
final class Reminders
{
    public const ALL_DAY_HOUR = 7;
    public const MAX_MINUTES = 60 * 24 * 14;   // höchstens zwei Wochen vorher

    public function __construct(private PDO $pdo, private DateTimeZone $tz)
    {
    }

    /** Erinnerung setzen (Minuten vorher) oder mit null entfernen. */
    public function set(string $eventId, int $profileId, ?int $minutes, array $event = []): ?array
    {
        if ($minutes === null || $minutes <= 0) {
            $this->pdo->prepare('DELETE FROM event_reminders WHERE event_id = ? AND profile_id = ?')->execute([$eventId, $profileId]);
            return null;
        }
        if ($minutes > self::MAX_MINUTES) {
            throw new HttpError(400, 'Höchstens zwei Wochen vorher');
        }
        $start = $this->parseStart($event['start'] ?? '');
        $this->pdo->prepare(
            'INSERT INTO event_reminders (event_id, profile_id, minutes, start_at, all_day, title, location, sent_at)
             VALUES (:id, :p, :m, :s, :a, :t, :l, NULL)
             ON CONFLICT(event_id, profile_id) DO UPDATE SET minutes = :m, start_at = :s, all_day = :a, title = :t, location = :l, sent_at = NULL'
        )->execute(['id' => $eventId, 'p' => $profileId, 'm' => $minutes, 's' => $start->format(DATE_ATOM),
            'a' => !empty($event['all_day']) ? 1 : 0, 't' => mb_substr((string) ($event['title'] ?? ''), 0, 200),
            'l' => mb_substr((string) ($event['location'] ?? ''), 0, 200)]);
        return ['event_id' => $eventId, 'minutes' => $minutes];
    }

    /** @return array<string,int> event_id => Minuten für dieses Profil */
    public function forProfile(int $profileId): array
    {
        $stmt = $this->pdo->prepare('SELECT event_id, minutes FROM event_reminders WHERE profile_id = ?');
        $stmt->execute([$profileId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Termine wurden verschoben oder umbenannt: gespeicherte Angaben nachziehen (neu verschoben = neu erinnern). @param list<Event> $events */
    public function refresh(array $events): void
    {
        $ids = $this->pdo->query('SELECT DISTINCT event_id FROM event_reminders')->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            return;
        }
        $ids = array_flip($ids);
        $stmt = $this->pdo->prepare('UPDATE event_reminders SET start_at = :s, all_day = :a, title = :t, location = :l,
            sent_at = CASE WHEN start_at = :s THEN sent_at ELSE NULL END WHERE event_id = :id');
        foreach ($events as $e) {
            if (isset($ids[$e->id])) {
                $stmt->execute(['s' => $e->start->format(DATE_ATOM), 'a' => $e->allDay ? 1 : 0, 't' => $e->title, 'l' => $e->location, 'id' => $e->id]);
            }
        }
    }

    public function forget(string $eventId): void
    {
        $this->pdo->prepare('DELETE FROM event_reminders WHERE event_id = ?')->execute([$eventId]);
    }

    /** Wann erinnert wird: Beginn (ganztägig 07:00) minus Vorlaufzeit. */
    public function remindAt(array $row): DateTimeImmutable
    {
        $start = new DateTimeImmutable($row['start_at']);
        if ($row['all_day']) {
            $start = $start->setTimezone($this->tz)->setTime(self::ALL_DAY_HOUR, 0);
        }
        return $start->modify('-' . (int) $row['minutes'] . ' minutes');
    }

    /**
     * Fällige Erinnerungen senden. Verpasste (z. B. weil niemand die App offen hatte) werden noch bis zum
     * Beginn nachgeholt, danach nicht mehr. Kommt eine Erinnerung auf keinem Handy an (Push-Dienst gestört,
     * Mitteilungen aus), bleibt sie offen und wird bei der nächsten Prüfung erneut versucht.
     * @param callable(array $payload, int $profileId): int $send Anzahl erreichter Handys
     * @return int Anzahl zugestellter Erinnerungen
     */
    public function sendDue(DateTimeImmutable $now, callable $send): int
    {
        $rows = $this->pdo->query("SELECT r.*, COALESCE(n.bring, '') AS bring FROM event_reminders r
            LEFT JOIN event_notes n ON n.event_id = r.event_id WHERE r.sent_at IS NULL")->fetchAll();
        $sent = 0;
        $mark = $this->pdo->prepare('UPDATE event_reminders SET sent_at = ? WHERE event_id = ? AND profile_id = ?');
        foreach ($rows as $row) {
            $start = new DateTimeImmutable($row['start_at']);
            $begin = $row['all_day'] ? $start->setTimezone($this->tz)->setTime(23, 59) : $start;
            if ($now < $this->remindAt($row) || $now > $begin) {
                continue;
            }
            $mark->execute([$now->format(DATE_ATOM), $row['event_id'], $row['profile_id']]);
            // Erst vormerken, dann senden: so schickt eine gleichzeitige Anfrage nicht doppelt
            if ($send(self::payload($row, $now, $this->tz), (int) $row['profile_id']) > 0) {
                $sent++;
            } else {
                $mark->execute([null, $row['event_id'], $row['profile_id']]);
            }
        }
        return $sent;
    }

    /** Was die Erinnerung zeigt: Mitnehmen zuerst und groß, dann Uhrzeit und Ort. */
    public static function payload(array $row, DateTimeImmutable $now, DateTimeZone $tz): array
    {
        $start = (new DateTimeImmutable($row['start_at']))->setTimezone($tz);
        $title = trim((string) $row['title']) ?: 'Termin';
        $when = $row['all_day'] ? self::dayWord($start, $now, $tz) . ' (ganztägig)' : self::relative($start, $now, $tz);
        $bring = trim((string) $row['bring']);
        $details = $row['all_day'] ? '' : $start->format('H:i') . ' Uhr';
        if (trim((string) $row['location']) !== '') {
            $details = trim("$details · {$row['location']}", ' ·');
        }
        return [
            'title' => ($bring !== '' ? '🎒 ' : '⏰ ') . "$title $when",
            'body' => $bring !== '' ? "MITNEHMEN: $bring" . ($details !== '' ? "\n$details" : '') : $details,
            'tag' => 'erinnerung-' . $row['event_id'],
            'url' => '/#erinnerung=' . rawurlencode($row['event_id']),
            'require_interaction' => $bring !== '',
        ];
    }

    private static function relative(DateTimeImmutable $start, DateTimeImmutable $now, DateTimeZone $tz): string
    {
        $min = (int) round(($start->getTimestamp() - $now->getTimestamp()) / 60);
        if ($min <= 1) {
            return 'beginnt jetzt';
        }
        if ($min < 60) {
            return "in $min Min";
        }
        if ($min < 180 && $min % 60 === 0) {
            return 'in ' . intdiv($min, 60) . ' Std';
        }
        return self::dayWord($start, $now, $tz) . ' um ' . $start->format('H:i');
    }

    private static function dayWord(DateTimeImmutable $start, DateTimeImmutable $now, DateTimeZone $tz): string
    {
        $days = (int) $now->setTimezone($tz)->setTime(0, 0)->diff($start->setTimezone($tz)->setTime(0, 0))->format('%r%a');
        return match ($days) {
            0 => 'heute',
            1 => 'morgen',
            2 => 'übermorgen',
            default => 'am ' . $start->format('d.m.'),
        };
    }

    private function parseStart(mixed $raw): DateTimeImmutable
    {
        if (!is_string($raw) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?([+-]\d{2}:\d{2}|Z)$/', $raw)) {
            throw new HttpError(400, 'start im Format JJJJ-MM-TTThh:mm+01:00 nötig');
        }
        return new DateTimeImmutable($raw);
    }
}
