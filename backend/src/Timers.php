<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Küchen-Timer (per Alexa gestellt, läuft auf dem Küchen-Display ab).
 * Gespeichert ist nur, wann er endet. Das Display fragt alle paar Sekunden nach und zählt selbst herunter.
 */
final class Timers
{
    public const MAX_SECONDS = 86400;
    private const MAX_TIMERS = 6;
    /** So lange bleibt „fertig“ am Display stehen, wenn es niemand antippt */
    private const KEEP_DONE_SECONDS = 600;

    public function __construct(private PDO $pdo, private int $now)
    {
    }

    /** @return list<array{id:int,label:string,seconds:int,remaining:int}> der nächste zuerst; remaining <= 0 = abgelaufen */
    public function all(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, label, seconds, ends_at FROM timers WHERE ends_at > ? ORDER BY ends_at, id');
        $stmt->execute([$this->now - self::KEEP_DONE_SECONDS]);
        // Restzeit statt Uhrzeit: die Uhr des Displays muss dafür nicht stimmen
        return array_map(fn (array $t) => ['id' => (int) $t['id'], 'label' => $t['label'], 'seconds' => (int) $t['seconds'],
            'remaining' => (int) $t['ends_at'] - $this->now], $stmt->fetchAll());
    }

    public function start(int $seconds, string $label = ''): void
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new HttpError(400, 'Ein Timer kann höchstens 24 Stunden laufen.');
        }
        $this->pdo->prepare('DELETE FROM timers WHERE ends_at <= ?')->execute([$this->now - self::KEEP_DONE_SECONDS]);
        if (count(array_filter($this->all(), fn ($t) => $t['remaining'] > 0)) >= self::MAX_TIMERS) {
            throw new HttpError(400, 'Es laufen schon ' . self::MAX_TIMERS . ' Timer, mehr passen nicht auf das Display.');
        }
        $this->pdo->prepare('INSERT INTO timers (label, seconds, ends_at) VALUES (?, ?, ?)')
            ->execute([mb_substr(trim($label), 0, 40), $seconds, $this->now + $seconds]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM timers WHERE id = ?')->execute([$id]);
    }

    /** ISO-Dauer von Alexa (PT3M, PT1H30M, PT90S) → Sekunden; null, wenn unverständlich oder leer. */
    public static function parse(string $iso): ?int
    {
        if (!preg_match('/^P(?:(\d{1,3})D)?(?:T(?:(\d{1,4})H)?(?:(\d{1,5})M)?(?:(\d{1,6})S)?)?$/', $iso, $m)) {
            return null;
        }
        $m += [1 => '', 2 => '', 3 => '', 4 => ''];
        return ((int) $m[1] * 86400 + (int) $m[2] * 3600 + (int) $m[3] * 60 + (int) $m[4]) ?: null;
    }

    /** 180 → „3 Minuten“, 5400 → „eine Stunde und 30 Minuten“ */
    public static function spoken(int $seconds): string
    {
        $parts = [];
        foreach ([[intdiv($seconds, 3600), 'Stunde'], [intdiv($seconds % 3600, 60), 'Minute'], [$seconds % 60, 'Sekunde']] as [$n, $unit]) {
            if ($n > 0) {
                $parts[] = $n === 1 ? "eine $unit" : "$n {$unit}n";
            }
        }
        $last = array_pop($parts) ?? '0 Sekunden';
        return $parts ? implode(', ', $parts) . ' und ' . $last : $last;
    }
}
