<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Was die Familie einkauft: Posten der Kassenbons → Vorschläge für die Einkaufsliste
 * und beliebte Sachen für die Wunsch-Auswahl der Kinder.
 *
 * - Bons kommen aus dem Budget (Kassenzettel/PDF wird im Browser gelesen, die Posten hierher geschickt)
 *   oder einmalig per backend/bin/einkaeufe-import.php.
 * - Gespeichert wird nur der Bon-Text der Posten, Menge und Preis. Zuordnung zu Produkten
 *   macht Products::normalize() bei jeder Auswertung neu.
 * - Fällig ist ein Produkt, wenn seit dem letzten Kauf mindestens so viel Zeit vergangen ist
 *   wie üblicherweise zwischen zwei Käufen (Median der Abstände). Was bei vielen Einkäufen hintereinander
 *   fehlte (z. B. Heidelbeeren im Winter), rutscht nach hinten.
 */
final class Purchases
{
    /** Nur Produkte, die in mindestens so vielen Bons vorkommen, werden vorgeschlagen. */
    public const MIN_RECEIPTS = 3;
    public const MAX_LINES = 300;
    /** Bei so vielen Einkäufen hintereinander gefehlt (gemessen an der üblichen Häufigkeit, mindestens 4): gerade nicht gefragt. */
    public const STALE_FACTOR = 3;
    public const STALE_MIN = 4;

    public function __construct(private PDO $pdo, private DateTimeImmutable $today)
    {
    }

    /**
     * Einen Bon übernehmen.
     * @param array<string,mixed> $body key, bought_on (JJJJ-MM-TT), store, total_cents, lines: [{raw, quantity, price_cents}]
     * @return array{imported:bool,key:string,lines:int}
     */
    public function import(array $body): array
    {
        $date = (string) ($body['bought_on'] ?? '');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new HttpError(400, 'bought_on im Format JJJJ-MM-TT');
        }
        $lines = $body['lines'] ?? null;
        if (!is_array($lines) || $lines === [] || count($lines) > self::MAX_LINES) {
            throw new HttpError(400, 'lines fehlt (1 bis ' . self::MAX_LINES . ' Posten)');
        }
        $store = self::text($body['store'] ?? '', 60);
        $total = (int) ($body['total_cents'] ?? 0);
        $key = self::text($body['key'] ?? '', 120) ?: "$date|$store|$total";
        $clean = [];
        foreach ($lines as $l) {
            $raw = is_array($l) ? self::text($l['raw'] ?? '', 80) : '';
            if ($raw === '') {
                continue;
            }
            $clean[] = [$raw, max(1, min(99, (int) ($l['quantity'] ?? 1))), (int) ($l['price_cents'] ?? 0)];
        }
        if ($clean === []) {
            throw new HttpError(400, 'Keine Posten erkannt');
        }
        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare('INSERT OR IGNORE INTO purchase_receipts (key, bought_on, store, total_cents) VALUES (?, ?, ?, ?)');
            $ins->execute([$key, $date, $store, $total]);
            if ($ins->rowCount() === 0) {
                $this->pdo->rollBack();
                return ['imported' => false, 'key' => $key, 'lines' => 0];   // Bon schon da
            }
            $line = $this->pdo->prepare('INSERT INTO purchases (receipt_key, raw, quantity, price_cents) VALUES (?, ?, ?, ?)');
            foreach ($clean as [$raw, $qty, $cents]) {
                $line->execute([$key, $raw, $qty, $cents]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['imported' => true, 'key' => $key, 'lines' => count($clean)];
    }

    /**
     * Alle Produkte mit Häufigkeit, meistgekaufte zuerst.
     * @return array{receipts:int,products:list<array<string,mixed>>}
     */
    public function stats(): array
    {
        $receipts = (int) $this->pdo->query('SELECT COUNT(*) FROM purchase_receipts')->fetchColumn();
        $rows = $this->pdo->query('SELECT p.raw, p.quantity, p.price_cents, r.key, r.bought_on FROM purchases p
            JOIN purchase_receipts r ON r.key = p.receipt_key ORDER BY r.bought_on, r.key')->fetchAll(PDO::FETCH_ASSOC);
        // Einkäufe der Reihe nach, um zu zählen, wie oft ein Produkt zuletzt gefehlt hat
        $order = array_flip($this->pdo->query('SELECT key FROM purchase_receipts ORDER BY bought_on, key')->fetchAll(PDO::FETCH_COLUMN));
        $by = [];
        foreach ($rows as $row) {
            $product = Products::normalize($row['raw']);
            if ($product === null) {
                continue;
            }
            $p = &$by[$product['name']];
            $p ??= ['name' => $product['name'], 'image' => $product['image'], 'kids' => $product['kids'], 'keys' => [], 'dates' => [],
                'quantity' => 0, 'spent_cents' => 0];
            $p['keys'][$row['key']] = true;
            $p['indexes'][$order[$row['key']]] = $order[$row['key']];
            $p['dates'][$row['bought_on']] = true;
            $p['quantity'] += (int) $row['quantity'];
            $p['spent_cents'] += (int) $row['price_cents'];
            unset($p);
        }
        $products = [];
        foreach ($by as $p) {
            $dates = array_keys($p['dates']);
            $last = end($dates);
            $interval = self::median(array_map(fn ($a, $b) => (int) (new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days,
                array_slice($dates, 0, -1), array_slice($dates, 1)));
            $since = (int) (new DateTimeImmutable($last))->diff($this->today)->format('%r%a');
            // Bei vielen Einkäufen hintereinander nicht dabei (Saison vorbei, kein Bedarf mehr …): nicht mehr als fällig vorschlagen.
            // Gezählt in Einkäufen, nicht in Tagen: sonst wäre nach einem Urlaub alles „vergessen“.
            $indexes = array_values($p['indexes']);
            $missed = $receipts - 1 - end($indexes);
            $stale = $missed > max(self::STALE_MIN, self::STALE_FACTOR * (self::median(self::gaps($indexes)) ?? $receipts));
            $products[] = [
                'name' => $p['name'], 'image' => $p['image'], 'kids' => $p['kids'],
                'receipts' => count($p['keys']), 'share' => $receipts ? round(count($p['keys']) / $receipts, 2) : 0.0,
                'quantity' => $p['quantity'], 'spent_cents' => $p['spent_cents'],
                'last_bought' => $last, 'every_days' => $interval,
                'due' => $interval !== null && $since >= $interval && !$stale, 'stale' => $stale,
            ];
        }
        usort($products, fn ($a, $b) => [$b['receipts'], $b['quantity']] <=> [$a['receipts'], $a['quantity']]);
        return ['receipts' => $receipts, 'products' => $products];
    }

    /**
     * Vorschläge für die Einkaufsliste: oft gekauft, fällige zuerst, ohne was schon offen auf der Liste steht.
     * @param list<string> $onList offene Einträge der Einkaufsliste
     * @return list<array<string,mixed>>
     */
    public function suggestions(array $onList, int $limit = 12): array
    {
        $stats = $this->stats();
        $min = max(self::MIN_RECEIPTS, (int) ceil($stats['receipts'] * 0.15));
        $out = array_filter($stats['products'], fn ($p) => $p['receipts'] >= $min && !self::listed($p['name'], $onList));
        usort($out, fn ($a, $b) => [$b['due'], !$b['stale'], $b['receipts']] <=> [$a['due'], !$a['stale'], $a['receipts']]);
        return array_values(array_slice($out, 0, $limit));
    }

    /** Beliebt bei uns und für Kinder geeignet: kommt nach vorn in die Wunsch-Auswahl. @return list<array{0:string,1:string}> [Bild, Name] */
    public function kidFavorites(int $limit = 9): array
    {
        $out = [];
        foreach ($this->stats()['products'] as $p) {
            if ($p['kids'] && !$p['stale'] && $p['receipts'] >= self::MIN_RECEIPTS) {
                // Für Kinder kurz (wird vorgelesen): „Lyoner / Aufschnitt“ → „Lyoner“
                $out[] = [$p['image'], trim(explode('/', $p['name'])[0])];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** „Schmand / Crème fraîche“ gilt als auf der Liste, wenn dort „Schmand“ steht (und umgekehrt „Milch 3,5 %“ für „Milch“). */
    private static function listed(string $product, array $onList): bool
    {
        $parts = array_map(fn ($s) => mb_strtolower(trim($s)), explode('/', $product));
        foreach ($onList as $item) {
            $item = mb_strtolower(trim($item));
            foreach ($parts as $part) {
                if ($part !== '' && $item !== '' && (str_contains($item, $part) || str_contains($part, $item))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param list<int> $sorted @return list<int> Abstände zwischen den Werten */
    private static function gaps(array $sorted): array
    {
        return array_map(fn ($a, $b) => $b - $a, array_slice($sorted, 0, -1), array_slice($sorted, 1));
    }

    /** Median (gerundet), null bei leerer Liste: der übliche Abstand zwischen zwei Käufen. @param list<int> $values */
    private static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        return (int) round($n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2);
    }

    private static function text(mixed $v, int $max): string
    {
        return is_scalar($v) && !is_bool($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }
}
