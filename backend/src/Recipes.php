<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Was wir gern kochen: Hauptgerichte aus der Cookidoo-Historie (Thermomix) und dem eigenen Essensplan.
 *
 * Daraus werden
 *  - Favoriten für die Essenswünsche der Kinder (mit Foto des Gerichts, ganz ohne Text) und
 *  - Vorschläge beim Planen der Woche: was lange nicht dran war, was zur Jahreszeit passt,
 *    und ab und zu ein gemerktes Rezept, das wir noch nie gekocht haben.
 *
 * Gezählt wird jeder Tag, an dem ein Rezept auf dem Cookidoo-Plan stand oder gekocht wurde,
 * und jeder Tag im Essensplan der App mit genau diesem Gericht (gleicher Titel).
 */
final class Recipes
{
    /** So beginnt das Bild eines Gerichts mit Foto, z. B. /api/recipes/r781675/photo */
    private const PHOTO_PATH = '#^/api/recipes/(r\d{1,9})/photo$#';
    /** Ab so vielen Malen im letzten Jahr gilt ein Gericht als Lieblingsessen. */
    public const MIN_COOKS = 2;

    public function __construct(private PDO $pdo, private DateTimeImmutable $today)
    {
    }

    /** Bild für Wunsch oder Essensplan: ein Emoji (kurz) oder das Foto eines eingelesenen Rezepts. */
    public static function image(mixed $value): string
    {
        $v = is_string($value) ? trim($value) : '';
        if (preg_match(self::PHOTO_PATH, $v)) {
            return $v;
        }
        return str_starts_with($v, '/') ? '' : mb_substr($v, 0, 16);
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^r\d{1,9}$/', $id);
    }

    /**
     * Ein Rezept übernehmen oder auffrischen (Einlesen aus der privaten rezepte.json).
     * @param array<string,mixed> $r id, title, kid_title, image, kids, saved, cooked: list<JJJJ-MM-TT>
     * @return int neu gezählte Koch-Tage
     */
    public function import(array $r): int
    {
        $id = (string) ($r['id'] ?? '');
        $title = trim((string) ($r['title'] ?? ''));
        if (!self::validId($id) || $title === '') {
            throw new HttpError(400, 'Rezept braucht id (z. B. r781675) und title');
        }
        $image = self::image($r['image'] ?? '');
        $this->pdo->prepare('INSERT INTO recipes (id, title, kid_title, image, kids, saved) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET title = excluded.title, kid_title = excluded.kid_title, image = excluded.image,
            kids = excluded.kids, saved = excluded.saved')
            ->execute([$id, mb_substr($title, 0, 80), mb_substr(trim((string) ($r['kid_title'] ?? '')), 0, 40),
                ($image === '' || str_starts_with($image, '/')) ? '🍽️' : $image, (int) !empty($r['kids']), (int) !empty($r['saved'])]);
        $new = 0;
        $add = $this->pdo->prepare('INSERT OR IGNORE INTO recipe_cooks (recipe_id, day) VALUES (?, ?)');
        foreach ((array) ($r['cooked'] ?? []) as $day) {
            if (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                $add->execute([$id, $day]);
                $new += $add->rowCount();
            }
        }
        return $new;
    }

    public function setPhoto(string $id, ?string $file): void
    {
        $this->pdo->prepare('UPDATE recipes SET photo = ? WHERE id = ?')->execute([$file, $id]);
    }

    public function photoFile(string $id): ?string
    {
        if (!self::validId($id)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT photo FROM recipes WHERE id = ?');
        $stmt->execute([$id]);
        $photo = $stmt->fetchColumn();
        return is_string($photo) && $photo !== '' ? basename($photo) : null;
    }

    /**
     * Alle Rezepte mit Statistik, beliebteste zuerst.
     * @return list<array<string,mixed>>
     */
    public function stats(): array
    {
        $today = $this->today->format('Y-m-d');
        $yearAgo = $this->today->modify('-365 days')->format('Y-m-d');
        $cooks = [];
        foreach ($this->pdo->query('SELECT recipe_id, day FROM recipe_cooks') as $row) {
            $cooks[$row['recipe_id']][$row['day']] = true;
        }
        // Was im Essensplan der App stand, zählt mit (Titel wie im Rezept, z. B. aus einem Kinderwunsch)
        $planned = [];
        foreach ($this->pdo->query('SELECT day, title FROM meals') as $row) {
            $planned[mb_strtolower(trim($row['title']))][] = $row['day'];
        }
        $out = [];
        foreach ($this->pdo->query('SELECT * FROM recipes') as $r) {
            $days = $cooks[$r['id']] ?? [];
            foreach ($planned[mb_strtolower($r['title'])] ?? [] as $d) {
                $days[$d] = true;
            }
            $days = array_keys($days);
            sort($days);
            // Was schon für die nächsten Tage geplant ist, zählt noch nicht als gekocht
            $past = array_values(array_filter($days, fn ($d) => $d <= $today));
            $upcoming = array_values(array_filter($days, fn ($d) => $d > $today));
            $last = $past ? end($past) : null;
            $gaps = self::gaps(array_map(fn ($d) => (int) ((new DateTimeImmutable($d))->getTimestamp() / 86400), $past));
            $out[] = [
                'id' => $r['id'], 'title' => $r['title'], 'kid_title' => $r['kid_title'] ?: $r['title'],
                'image' => $r['photo'] ? "/api/recipes/{$r['id']}/photo" : $r['image'], 'emoji' => $r['image'],
                'kids' => (bool) $r['kids'], 'saved' => (bool) $r['saved'],
                'cooks' => count($past), 'cooks_year' => count(array_filter($past, fn ($d) => $d >= $yearAgo)),
                'last' => $last, 'days_since' => $last ? self::daysBetween($last, $today) : null,
                'interval' => self::median($gaps), 'days' => $past, 'upcoming' => $upcoming,
            ];
        }
        usort($out, fn ($a, $b) => [$b['cooks_year'], $b['last']] <=> [$a['cooks_year'], $a['last']]);
        return $out;
    }

    /**
     * Für die Essenswünsche der Kinder: was sie mögen und wir oft kochen, mit Foto.
     * @return list<array{0:string,1:string,2:string}> [Bild, kurzer Name zum Vorlesen, Titel des Rezepts]
     */
    public function kidFavorites(int $limit = 12): array
    {
        $out = [];
        $seen = [];
        foreach ($this->stats() as $r) {
            $name = mb_strtolower($r['kid_title']);
            if (!$r['kids'] || $r['cooks_year'] < self::MIN_COOKS || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $out[] = [$r['image'], $r['kid_title'], $r['title']];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Vorschläge für eine Woche im Essensplan.
     * Gerichte, die in dieser Woche oder in den 10 Tagen davor schon dran sind, fallen weg.
     * @return array{favorites:list<array<string,mixed>>,new:list<array<string,mixed>>}
     */
    public function suggestions(string $weekStart, int $limit = 8): array
    {
        $start = new DateTimeImmutable($weekStart);
        $month = (int) $start->modify('+3 days')->format('n');
        $blockFrom = $start->modify('-10 days')->format('Y-m-d');
        $blockTo = $start->modify('+6 days')->format('Y-m-d');
        $stmt = $this->pdo->prepare('SELECT title FROM meals WHERE day BETWEEN ? AND ?');
        $stmt->execute([$blockFrom, $blockTo]);
        $blocked = array_flip(array_map(fn ($t) => mb_strtolower(trim($t)), $stmt->fetchAll(PDO::FETCH_COLUMN)));
        $recentCook = fn (array $r) => array_filter([...$r['days'], ...$r['upcoming']], fn ($d) => $d >= $blockFrom && $d <= $blockTo) !== [];

        $favorites = $new = [];
        foreach ($this->stats() as $r) {
            if (isset($blocked[mb_strtolower($r['title'])]) || $recentCook($r)) {
                continue;
            }
            // Jahreszeit: wie oft im selben Monat (± 1) gekocht, egal in welchem Jahr
            $season = count(array_filter($r['days'], function ($d) use ($month) {
                $diff = abs((int) substr($d, 5, 2) - $month);
                return min($diff, 12 - $diff) <= 1;
            }));
            $due = $r['cooks'] >= 3 && $r['interval'] !== null && $r['days_since'] >= $r['interval'];
            $item = ['id' => $r['id'], 'title' => $r['title'], 'kid_title' => $r['kid_title'], 'image' => $r['image'],
                'emoji' => $r['emoji'], 'kids' => $r['kids'], 'cooks' => $r['cooks_year'], 'last' => $r['last'],
                'due' => $due, 'season' => $season];
            if ($r['cooks_year'] >= self::MIN_COOKS) {
                // Anteil in dieser Jahreszeit: zufällig verteilt wären es etwa 25 %
                $share = $r['cooks'] ? $season / $r['cooks'] : 0;
                $item['score'] = $r['cooks_year'] + 8 * $share + ($due ? 4 : 0) + ($r['kids'] ? 1 : 0);
                $item['reason'] = $due ? 'Lange nicht gekocht'
                    : ($season >= 2 && $share >= 0.5 ? 'Passt zur Jahreszeit' : "Oft gekocht ({$r['cooks_year']}×)");
                $favorites[] = $item;
            } elseif ($r['cooks'] === 0 && $r['saved']) {
                // Gemerkt, aber noch nie gekocht: jede Woche andere, Kinder-Gerichte bevorzugt
                $item['score'] = ($r['kids'] ? 1000 : 0) + crc32($r['id'] . $weekStart) % 1000;
                $item['reason'] = 'Neu ausprobieren';
                $new[] = $item;
            }
        }
        $byScore = fn ($a, $b) => $b['score'] <=> $a['score'];
        usort($favorites, $byScore);
        usort($new, $byScore);
        $strip = function (array $list, int $n) {
            return array_map(function ($i) {
                unset($i['score']);
                return $i;
            }, array_slice($list, 0, $n));
        };
        return ['favorites' => $strip($favorites, $limit), 'new' => $strip($new, 3)];
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days;
    }

    /** @param list<int> $sorted @return list<int> */
    private static function gaps(array $sorted): array
    {
        return array_map(fn ($a, $b) => $b - $a, array_slice($sorted, 0, -1), array_slice($sorted, 1));
    }

    /** @param list<int> $values */
    private static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        return (int) round($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }
}
