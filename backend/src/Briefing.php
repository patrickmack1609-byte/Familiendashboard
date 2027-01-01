<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Morgen-Briefing: einmal am Tag eine Push-Mitteilung mit den Terminen von heute und allem, was mitzunehmen ist.
 * Jeder Elternteil schaltet es für sich ein und wählt die Uhrzeit. Geprüft wird zusammen mit den Erinnerungen
 * (siehe Reminders), also jede Minute durch das Küchen-Display.
 */
final class Briefing
{
    public const DEFAULT_TIME = '07:00';
    /** So lange wird ein verpasstes Briefing (Küchen-Display aus, Push-Dienst gestört) noch nachgeholt. */
    public const LATE_MINUTES = 180;
    /** Mehr Termine zeigt die Mitteilung nicht einzeln, die App schon. */
    private const MAX_LINES = 8;
    /** Push-Dienste nehmen höchstens 4096 Bytes samt Verschlüsselung und Titel. */
    private const MAX_BODY_BYTES = 2500;

    /** Nette Botschaft für Tage ohne Termine, jeden Tag die nächste. */
    private const FREE_DAY = [
        'Genießt den freien Tag! 💛',
        'Zeit für alles, was euch Freude macht. 🌈',
        'Lasst es euch heute richtig gut gehen! ☕',
        'Ein Tag ganz für euch. Macht es euch schön! 🤗',
        'Heute darf es ruhig mal gemütlich sein. 🧸',
        'Viel Spaß bei allem, was euch spontan einfällt! 🎈',
        'Schön, dass es euch gibt. Habt einen tollen Tag! 🌻',
        'Kein Termin, kein Stress. Atmet mal durch! 🍀',
        'Der perfekte Tag für eine Extrarunde Kuscheln. 🥰',
        'Heute bestimmt ihr das Programm. Viel Freude dabei! ✨',
    ];

    public function __construct(private PDO $pdo, private DateTimeZone $tz)
    {
    }

    /** @return array{enabled:bool,time:string,phones:int} phones = Handys dieses Elternteils mit Mitteilungen */
    public function settings(int $profileId): array
    {
        $stmt = $this->pdo->prepare('SELECT enabled, time FROM briefings WHERE profile_id = ?');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch() ?: ['enabled' => 0, 'time' => self::DEFAULT_TIME];
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM push_subscriptions WHERE profile_id = ?');
        $stmt->execute([$profileId]);
        return ['enabled' => (bool) $row['enabled'], 'time' => $row['time'], 'phones' => (int) $stmt->fetchColumn()];
    }

    /** Ist die Uhrzeit heute schon vorbei, kommt das erste Briefing morgen. */
    public function save(int $profileId, mixed $enabled, mixed $time, DateTimeImmutable $now): array
    {
        if (!is_bool($enabled)) {
            throw new HttpError(400, 'enabled muss true oder false sein');
        }
        if (!is_string($time) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            throw new HttpError(400, 'time im Format HH:MM');
        }
        $local = $now->setTimezone($this->tz);
        $this->pdo->prepare('INSERT INTO briefings (profile_id, enabled, time, sent_on) VALUES (:p, :e, :t, :s)
            ON CONFLICT(profile_id) DO UPDATE SET enabled = :e, time = :t, sent_on = :s')
            ->execute(['p' => $profileId, 'e' => $enabled ? 1 : 0, 't' => $time,
                's' => $local->format('H:i') >= $time ? $local->format('Y-m-d') : null]);
        return $this->settings($profileId);
    }

    /**
     * Fällige Briefings senden. Kommt eines auf keinem Handy an, wird es bei der nächsten Prüfung erneut versucht.
     * @param callable(int $profileId, string $name): array $payload Mitteilung für diesen Elternteil
     * @param callable(array $payload, int $profileId): int $send Anzahl erreichter Handys
     * @return int Anzahl zugestellter Briefings
     */
    public function sendDue(DateTimeImmutable $now, callable $payload, callable $send): int
    {
        $local = $now->setTimezone($this->tz);
        $today = $local->format('Y-m-d');
        $minute = self::minutes($local->format('H:i'));
        $rows = $this->pdo->prepare("SELECT b.profile_id, b.time, b.sent_on, p.name FROM briefings b JOIN profiles p ON p.id = b.profile_id
            WHERE b.enabled = 1 AND p.role = 'parent' AND b.sent_on IS NOT ?
                AND EXISTS (SELECT 1 FROM push_subscriptions s WHERE s.profile_id = b.profile_id)");
        $rows->execute([$today]);
        $claim = $this->pdo->prepare('UPDATE briefings SET sent_on = :d WHERE profile_id = :p AND enabled = 1 AND sent_on IS NOT :d');
        $release = $this->pdo->prepare('UPDATE briefings SET sent_on = ? WHERE profile_id = ? AND sent_on = ?');
        $sent = 0;
        foreach ($rows->fetchAll() as $row) {
            $late = $minute - self::minutes($row['time']);
            if ($late < 0 || $late > self::LATE_MINUTES) {
                continue;
            }
            $id = (int) $row['profile_id'];
            // Erst vormerken, dann senden: so schickt eine gleichzeitige Anfrage nicht doppelt
            $claim->execute(['d' => $today, 'p' => $id]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $ok = false;
            try {
                $ok = $send($payload($id, $row['name']), $id) > 0;
            } catch (\Throwable $e) {
                error_log('Morgen-Briefing: ' . $e->getMessage());   // z. B. Google-Kalender nicht erreichbar
            }
            if ($ok) {
                $sent++;
            } else {
                $release->execute([$row['sent_on'], $id, $today]);
            }
        }
        return $sent;
    }

    /**
     * Termine von $day für Mitteilung und große Anzeige.
     * @param list<Event> $events @param array<string,array<string,mixed>> $notes event_id => Zusatzinfos @param array<int,string> $names
     * @return list<array{title:string,time:string,location:string,who:list<string>,bring:string,pickup:string,note:string}>
     */
    public function items(array $events, array $notes, array $names, DateTimeImmutable $day): array
    {
        $out = [];
        foreach ($events as $e) {
            $n = $notes[$e->id] ?? [];
            $note = trim((string) ($n['note'] ?? ''));
            $birthday = ($e->meta['kind'] ?? '') === 'birthday';
            $out[] = [
                'title' => $birthday ? '🎂 ' . $e->title . ($e->description !== '' ? " ($e->description)" : '') : $e->title,
                'time' => $e->timeOn($day, $this->tz),
                'location' => $e->location,
                'who' => array_values(array_filter(array_map(fn (int $id) => $names[$id] ?? '', $e->profileIds))),
                'bring' => trim((string) ($n['bring'] ?? '')) ?: self::bringFrom($note . "\n" . $e->description),
                'pickup' => trim((string) ($n['pickup'] ?? '')),
                'note' => $note,
            ];
        }
        return $out;
    }

    /** Ist das Feld „Mitnehmen“ leer, zählen Zeilen wie „Karte mitnehmen“ aus Notiz oder Google-Beschreibung. */
    private static function bringFrom(string $text): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn ($l) => (bool) preg_match('/mitnehm|mitbring/iu', $l));
        return implode(', ', array_unique($lines));
    }

    /** Text für einen Tag ohne Termine. */
    public static function freeDay(DateTimeImmutable $day): string
    {
        return "Für heute ist nichts geplant.\n" . self::FREE_DAY[(int) $day->format('z') % count(self::FREE_DAY)];
    }

    /** Die Mitteilung: Mitnehmen zuerst (steht auch zugeklappt da), dann die Termine. */
    public static function payload(array $items, string $name, DateTimeImmutable $day): array
    {
        $count = count($items);
        $lines = [];
        foreach ($items as $i) {
            if ($i['bring'] !== '') {
                $lines[] = "🎒 {$i['bring']} ({$i['title']})";
            }
        }
        $bring = $lines !== [];
        if ($bring) {
            array_unshift($lines, 'MITNEHMEN:');
        }
        foreach (array_slice($items, 0, self::MAX_LINES) as $i) {
            $lines[] = ($i['time'] === 'ganztags' ? '' : $i['time'] . ' ') . $i['title'] . ($i['who'] ? ' · ' . implode(', ', $i['who']) : '');
        }
        if ($count > self::MAX_LINES) {
            $lines[] = '… und ' . ($count - self::MAX_LINES) . ' weitere';
        }
        $body = $count ? implode("\n", $lines) : self::freeDay($day);
        return [
            'title' => "☀️ Guten Morgen, $name!" . ($count ? ' ' . ($count === 1 ? '1 Termin' : "$count Termine") . ' heute' : ''),
            'body' => strlen($body) > self::MAX_BODY_BYTES ? mb_strcut($body, 0, self::MAX_BODY_BYTES) . '…' : $body,
            'tag' => 'briefing',
            'url' => '/#briefing',
            'require_interaction' => $bring,
        ];
    }

    private static function minutes(string $time): int
    {
        return 60 * (int) substr($time, 0, 2) + (int) substr($time, 3, 2);
    }
}
