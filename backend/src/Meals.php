<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Essensplan: je Tag Mittag- und Abendessen.
 *
 * Lesen dürfen alle (Kinder sehen die Bilder, die Küche den Plan an der Wand),
 * eintragen und ändern Eltern mit PIN und das Küchen-Display.
 * Angenommene Essenswünsche der Kinder landen hier (mit dem Namen des Kindes).
 */
final class Meals
{
    public const SLOTS = ['mittag', 'abend'];
    public const MAX_DAYS = 42;
    /** Bilder zu Gerichten (wie MEAL_CHOICES in public/meals.js, plus ein paar Varianten) */
    private const IMAGES = [
        'spaghetti' => '🍝', 'nudel' => '🍝', 'pasta' => '🍝', 'lasagne' => '🍝', 'pizza' => '🍕', 'pfannkuchen' => '🥞', 'fisch' => '🐟',
        'schnitzel' => '🥩', 'kaiserschmarrn' => '🍮', 'pommes' => '🍟', 'burger' => '🍔', 'suppe' => '🥣', 'eintopf' => '🥣', 'reis' => '🍚',
        'kartoffel' => '🥔', 'würst' => '🌭', 'brezn' => '🥨', 'breze' => '🥨', 'hähnchen' => '🍗', 'hendl' => '🍗', 'salat' => '🥗',
        'wrap' => '🌯', 'maultasche' => '🥟', 'knödel' => '🧆', 'spätzle' => '🧀', 'spatzn' => '🧀', 'käse' => '🧀', 'brot' => '🍞', 'ei' => '🍳',
    ];

    public function __construct(private PDO $pdo, private DateTimeZone $tz, private DateTimeImmutable $today)
    {
    }

    /** Passendes Bild zum Gericht (z. B. „Spaghetti Bolognese“ → 🍝), sonst Teller. */
    public static function imageFor(string $title): string
    {
        $t = mb_strtolower($title);
        foreach (self::IMAGES as $word => $image) {
            if ($word === 'ei' ? preg_match('/\bei(er)?\b/u', $t) : str_contains($t, $word)) {
                return $image;
            }
        }
        return '🍽️';
    }

    /** Montag der Woche, in der $today liegt. */
    public function weekStart(): string
    {
        $d = $this->today->setTime(0, 0);
        return $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
    }

    /** @return array{from:string,to:string,today:string,meals:list<array<string,mixed>>} */
    public function range(?string $from, int $days): array
    {
        $from = ($from === null || $from === '') ? $this->weekStart() : $this->date($from, 'from');
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new HttpError(400, 'days zwischen 1 und ' . self::MAX_DAYS);
        }
        $to = (new DateTimeImmutable($from, $this->tz))->modify('+' . ($days - 1) . ' days')->format('Y-m-d');
        return ['from' => $from, 'to' => $to, 'today' => $this->today->format('Y-m-d'),
            'meals' => $this->select('WHERE m.day BETWEEN ? AND ?', [$from, $to])];
    }

    /** @param array<string,mixed> $body day, slot, title, image, note */
    public function create(array $body, string $by, ?int $wishId = null, ?int $wishedBy = null): array
    {
        [$day, $slot, $title, $image, $note] = $this->input($body);
        $this->pdo->prepare('INSERT INTO meals (day, slot, title, image, note, wish_id, wished_by, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$day, $slot, $title, $image, $note, $wishId, $wishedBy, $by]);
        return $this->get((int) $this->pdo->lastInsertId());
    }

    /** @param array<string,mixed> $body Felder wie bei create, fehlende bleiben */
    public function update(int $id, array $body): array
    {
        $old = $this->get($id);
        [$day, $slot, $title, $image, $note] = $this->input($body + ['day' => $old['day'], 'slot' => $old['slot'],
            'title' => $old['title'], 'image' => $old['image'], 'note' => $old['note']]);
        $this->pdo->prepare('UPDATE meals SET day = ?, slot = ?, title = ?, image = ?, note = ? WHERE id = ?')
            ->execute([$day, $slot, $title, $image, $note, $id]);
        return $this->get($id);
    }

    public function delete(int $id): void
    {
        $this->get($id);
        $this->pdo->prepare('DELETE FROM meals WHERE id = ?')->execute([$id]);
    }

    public function get(int $id): array
    {
        $rows = $this->select('WHERE m.id = ?', [$id]);
        if (!$rows) {
            throw new HttpError(404, 'Essen nicht gefunden');
        }
        return $rows[0];
    }

    /** @return array{0:string,1:string,2:string,3:string,4:string} */
    private function input(array $body): array
    {
        $day = $this->date((string) ($body['day'] ?? ''), 'day');
        $slot = $body['slot'] ?? 'abend';
        if (!in_array($slot, self::SLOTS, true)) {
            throw new HttpError(400, 'slot muss mittag oder abend sein');
        }
        $title = self::text($body['title'] ?? '', 80);
        if ($title === '') {
            throw new HttpError(400, 'Was gibt es? (title fehlt)');
        }
        return [$day, $slot, $title, Recipes::image($body['image'] ?? '') ?: '🍽️', self::text($body['note'] ?? '', 200)];
    }

    private function date(string $value, string $field): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->tz);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            throw new HttpError(400, "$field im Format JJJJ-MM-TT");
        }
        return $value;
    }

    /** @return list<array<string,mixed>> */
    private function select(string $where, array $params): array
    {
        $stmt = $this->pdo->prepare("SELECT m.*, p.name AS wished_by_name, c.recipe_id, c.title AS cookidoo_title FROM meals m
            LEFT JOIN profiles p ON p.id = m.wished_by LEFT JOIN cookidoo_meals c ON c.meal_id = m.id $where
            ORDER BY m.day, m.slot = 'abend', m.id");
        $stmt->execute($params);
        return array_map(fn (array $m) => [
            'id' => (int) $m['id'], 'day' => $m['day'], 'slot' => $m['slot'], 'title' => $m['title'], 'image' => $m['image'],
            'note' => $m['note'], 'wish_id' => $m['wish_id'] === null ? null : (int) $m['wish_id'],
            'wished_by' => $m['wished_by'] === null ? null : (int) $m['wished_by'], 'wished_by_name' => $m['wished_by_name'],
            'created_by' => $m['created_by'],
            // Aus Cookidoo, solange noch dasselbe Gericht dasteht (cookidoo_id: Rezeptseite)
            'from_cookidoo' => $m['cookidoo_title'] !== null && $m['title'] === $m['cookidoo_title'],
            'cookidoo_id' => $m['recipe_id'] !== null && Recipes::validId($m['recipe_id']) && $m['title'] === $m['cookidoo_title'] ? $m['recipe_id'] : null,
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function text(mixed $v, int $max): string
    {
        return is_scalar($v) && !is_bool($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }
}
