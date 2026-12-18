<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Geburtstage: kehren jedes Jahr wieder und betreffen die ganze Familie.
 * Liegen in der eigenen Datenbank (nicht im Google-Kalender) und erscheinen im Kalender
 * als ganztägige Termine mit 🎂. Ist das Geburtsjahr bekannt, steht das neue Alter dabei.
 * Wer am 29. Februar Geburtstag hat, feiert in anderen Jahren am 28. Februar.
 */
final class Birthdays
{
    public const IMAGE = '🎂';

    public function __construct(private readonly PDO $pdo, private readonly DateTimeZone $tz)
    {
    }

    /** @return list<array{id:int,name:string,day:int,month:int,year:?int}> nach Datum im Jahr */
    public function all(): array
    {
        $rows = $this->pdo->query('SELECT id, name, day, month, year FROM birthdays ORDER BY month, day, name')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn (array $r) => $this->row($r), $rows);
    }

    public function get(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, day, month, year FROM birthdays WHERE id = ?');
        $stmt->execute([$id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            throw new HttpError(404, 'Geburtstag nicht gefunden');
        }
        return $this->row($r);
    }

    public function create(array $in, string $by): array
    {
        [$name, $day, $month, $year] = $this->input($in);
        $this->pdo->prepare('INSERT INTO birthdays (name, day, month, year, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $day, $month, $year, $by]);
        return $this->get((int) $this->pdo->lastInsertId());
    }

    public function update(int $id, array $in): array
    {
        $this->get($id);
        [$name, $day, $month, $year] = $this->input($in);
        $this->pdo->prepare('UPDATE birthdays SET name = ?, day = ?, month = ?, year = ? WHERE id = ?')
            ->execute([$name, $day, $month, $year, $id]);
        return $this->get($id);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM birthdays WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Geburtstag nicht gefunden');
        }
    }

    /** @return list<Event> Geburtstage mit Datum in [$from, $to) */
    public function events(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $out = [];
        $all = $this->all();
        if (!$all) {
            return [];
        }
        $from = $from->setTimezone($this->tz)->setTime(0, 0);
        for ($y = (int) $from->format('Y'); $y <= (int) $to->format('Y'); $y++) {
            foreach ($all as $b) {
                $day = $b['month'] === 2 && $b['day'] === 29 && !checkdate(2, 29, $y) ? 28 : $b['day'];
                $start = (new DateTimeImmutable('now', $this->tz))->setDate($y, $b['month'], $day)->setTime(0, 0);
                if ($start < $from || $start >= $to) {
                    continue;
                }
                $age = $b['year'] !== null ? $y - $b['year'] : null;
                $out[] = new Event(
                    id: "bday-{$b['id']}-$y",
                    title: 'Geburtstag ' . $b['name'],
                    start: $start,
                    end: $start->modify('+1 day'),
                    allDay: true,
                    description: $age !== null && $age > 0 ? "wird $age" : '',
                    image: self::IMAGE,
                    meta: ['kind' => 'birthday', 'birthday_id' => $b['id'], 'name' => $b['name'],
                        'age' => $age !== null && $age > 0 ? $age : null, 'year' => $b['year']],
                );
            }
        }
        return $out;
    }

    private function row(array $r): array
    {
        return ['id' => (int) $r['id'], 'name' => $r['name'], 'day' => (int) $r['day'], 'month' => (int) $r['month'],
            'year' => $r['year'] === null ? null : (int) $r['year']];
    }

    /** @return array{string,int,int,?int} */
    private function input(array $in): array
    {
        $name = is_string($in['name'] ?? null) ? trim($in['name']) : '';
        if ($name === '' || mb_strlen($name) > 80) {
            throw new HttpError(400, 'Bitte einen Namen eingeben (höchstens 80 Zeichen).');
        }
        $day = filter_var($in['day'] ?? null, FILTER_VALIDATE_INT);
        $month = filter_var($in['month'] ?? null, FILTER_VALIDATE_INT);
        if ($day === false || $month === false || !checkdate((int) $month, (int) $day, 2000)) {
            throw new HttpError(400, 'Bitte ein gültiges Datum eingeben.');
        }
        $year = $in['year'] ?? null;
        if ($year !== null && $year !== '') {
            $year = filter_var($year, FILTER_VALIDATE_INT);
            $now = (int) (new DateTimeImmutable('now', $this->tz))->format('Y');
            if ($year === false || $year < 1900 || $year > $now || !checkdate((int) $month, (int) $day, (int) $year)) {
                throw new HttpError(400, 'Das Geburtsjahr passt nicht.');
            }
        } else {
            $year = null;
        }
        return [$name, (int) $day, (int) $month, $year];
    }
}
