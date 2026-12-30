<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Listen der Eltern: die Einkaufsliste und eigene Listen (z. B. Packlisten).
 *
 * Schreiben dürfen Eltern mit PIN und das Küchen-Display, Kinder nicht.
 * Eine Liste kann Vorlage sein: Aus ihr entsteht per Kopie eine neue Liste,
 * und "Haken zurücksetzen" macht eine benutzte Packliste wieder bereit.
 */
final class Lists
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function shoppingId(): int
    {
        return Db::ensureShoppingList($this->pdo);
    }

    // --- Listen -----------------------------------------------------------------

    /** @return list<array<string,mixed>> Übersicht, Einkaufsliste zuerst, dann Listen, dann Vorlagen */
    public function all(): array
    {
        $rows = $this->rows(
            "SELECT l.*, COUNT(i.id) AS total_count, COALESCE(SUM(i.done = 0), 0) AS open_count
             FROM lists l LEFT JOIN list_items i ON i.list_id = l.id
             GROUP BY l.id
             ORDER BY l.kind = 'shopping' DESC, l.is_template, l.name COLLATE NOCASE, l.id"
        );
        return array_map([$this, 'publicList'], $rows);
    }

    /** @return array<string,mixed> Liste mit Einträgen */
    public function get(int $id): array
    {
        $list = $this->find($id);
        $list['items'] = $this->items($id, $list['kind'] === 'shopping');
        $list['total_count'] = count($list['items']);
        $list['open_count'] = count(array_filter($list['items'], fn ($i) => !$i['done']));
        return $list;
    }

    /**
     * Neue Liste, leer oder als Kopie einer anderen (z. B. aus einer Vorlage).
     * Kopierte Einträge sind immer unabgehakt.
     *
     * @param array<string,mixed> $body name, icon, template, from_id
     * @return array<string,mixed>
     */
    public function create(array $body, string $by): array
    {
        $source = null;
        if (isset($body['from_id'])) {
            if (filter_var($body['from_id'], FILTER_VALIDATE_INT) === false) {
                throw new HttpError(400, 'from_id muss eine Zahl sein');
            }
            $source = $this->find((int) $body['from_id']);
        }
        $name = self::text($body['name'] ?? '', 80) ?: ($source['name'] ?? '');
        if ($name === '') {
            throw new HttpError(400, 'name fehlt');
        }
        $icon = self::text($body['icon'] ?? '', 16) ?: ($source['icon'] ?? '📝');
        $this->pdo->beginTransaction();
        $this->pdo->prepare('INSERT INTO lists (name, icon, is_template, created_by) VALUES (?, ?, ?, ?)')
            ->execute([$name, $icon, (int) (bool) ($body['template'] ?? false), $by]);
        $id = (int) $this->pdo->lastInsertId();
        if ($source !== null) {
            $this->pdo->prepare('INSERT INTO list_items (list_id, title, quantity, added_by)
                SELECT ?, title, quantity, added_by FROM list_items WHERE list_id = ? ORDER BY id')
                ->execute([$id, $source['id']]);
        }
        $this->pdo->commit();
        return $this->get($id);
    }

    /** @param array<string,mixed> $body name, icon, template @return array<string,mixed> */
    public function update(int $id, array $body): array
    {
        $list = $this->find($id);
        if (array_key_exists('name', $body)) {
            $name = self::text($body['name'], 80);
            if ($name === '') {
                throw new HttpError(400, 'name darf nicht leer sein');
            }
            $this->pdo->prepare('UPDATE lists SET name = ? WHERE id = ?')->execute([$name, $id]);
        }
        if (array_key_exists('icon', $body)) {
            $this->pdo->prepare('UPDATE lists SET icon = ? WHERE id = ?')->execute([self::text($body['icon'], 16) ?: '📝', $id]);
        }
        if (array_key_exists('template', $body)) {
            if ($list['kind'] === 'shopping' && $body['template']) {
                throw new HttpError(409, 'Die Einkaufsliste kann keine Vorlage sein');
            }
            $this->pdo->prepare('UPDATE lists SET is_template = ? WHERE id = ?')->execute([(int) (bool) $body['template'], $id]);
        }
        return $this->get($id);
    }

    public function delete(int $id): void
    {
        if ($this->find($id)['kind'] === 'shopping') {
            throw new HttpError(409, 'Die Einkaufsliste kann nicht gelöscht werden');
        }
        $this->pdo->prepare('DELETE FROM lists WHERE id = ?')->execute([$id]);
    }

    /** Alle Haken entfernen (Packliste für die nächste Reise bereit machen). */
    public function reset(int $id): array
    {
        $this->find($id);
        $this->pdo->prepare('UPDATE list_items SET done = 0, done_at = NULL WHERE list_id = ?')->execute([$id]);
        return $this->get($id);
    }

    // --- Einträge ---------------------------------------------------------------

    /** @param array<string,mixed> $body title, quantity @return array<string,mixed> */
    public function addItem(int $listId, array $body, string $by): array
    {
        $this->find($listId);
        $title = self::text($body['title'] ?? '', 200);
        if ($title === '') {
            throw new HttpError(400, 'title fehlt');
        }
        $this->pdo->prepare('INSERT INTO list_items (list_id, title, quantity, added_by) VALUES (?, ?, ?, ?)')
            ->execute([$listId, $title, self::text($body['quantity'] ?? '', 50), $by]);
        return $this->item($listId, (int) $this->pdo->lastInsertId());
    }

    /** @param array<string,mixed> $body done, title, quantity @return array<string,mixed> */
    public function updateItem(int $listId, int $itemId, array $body): array
    {
        $this->item($listId, $itemId);
        if (array_key_exists('done', $body)) {
            $done = (int) (bool) $body['done'];
            $this->pdo->prepare("UPDATE list_items SET done = ?, done_at = CASE WHEN ? THEN datetime('now') END WHERE id = ?")
                ->execute([$done, $done, $itemId]);
        }
        if (array_key_exists('title', $body)) {
            $title = self::text($body['title'], 200);
            if ($title === '') {
                throw new HttpError(400, 'title darf nicht leer sein');
            }
            $this->pdo->prepare('UPDATE list_items SET title = ? WHERE id = ?')->execute([$title, $itemId]);
        }
        if (array_key_exists('quantity', $body)) {
            $this->pdo->prepare('UPDATE list_items SET quantity = ? WHERE id = ?')->execute([self::text($body['quantity'], 50), $itemId]);
        }
        return $this->item($listId, $itemId);
    }

    public function deleteItem(int $listId, int $itemId): void
    {
        $this->item($listId, $itemId);
        $this->pdo->prepare('DELETE FROM list_items WHERE id = ?')->execute([$itemId]);
    }

    /** Erledigte Einträge entfernen. @return int Anzahl */
    public function clearDone(int $listId): int
    {
        $this->find($listId);
        $stmt = $this->pdo->prepare('DELETE FROM list_items WHERE list_id = ? AND done = 1');
        $stmt->execute([$listId]);
        return $stmt->rowCount();
    }

    /** @return list<array<string,mixed>> offene zuerst; Einkaufsliste: nach dem Weg durch den Markt (Aisles), sonst in Reihenfolge */
    public function items(int $listId, bool $shopping): array
    {
        $order = $shopping ? 'created_at DESC, id DESC' : 'id';
        $rows = $this->rows("SELECT * FROM list_items WHERE list_id = ? ORDER BY done, $order", [$listId]);
        $items = array_map([self::class, 'publicItem'], $rows);
        if ($shopping) {
            foreach ($items as &$item) {
                $item['aisle'] = Aisles::of($item['title']);
            }
            unset($item);
            // Innerhalb einer Abteilung bleibt es bei „neueste oben“ (usort lässt Gleiches in Reihenfolge)
            usort($items, fn ($a, $b) => [$a['done'], $a['done'] ? 0 : $a['aisle']['rank']] <=> [$b['done'], $b['done'] ? 0 : $b['aisle']['rank']]);
        }
        return $items;
    }

    /** @return array<string,mixed> */
    public function item(int $listId, int $itemId): array
    {
        $rows = $this->rows('SELECT * FROM list_items WHERE id = ? AND list_id = ?', [$itemId, $listId]);
        if (!$rows) {
            throw new HttpError(404, 'Eintrag nicht gefunden');
        }
        return self::publicItem($rows[0]);
    }

    // --- Hilfen -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function find(int $id): array
    {
        $rows = $this->rows('SELECT * FROM lists WHERE id = ?', [$id]);
        if (!$rows) {
            throw new HttpError(404, 'Liste nicht gefunden');
        }
        return $this->publicList($rows[0]);
    }

    /** @param array<string,mixed> $l @return array<string,mixed> */
    private function publicList(array $l): array
    {
        $out = [
            'id' => (int) $l['id'], 'name' => $l['name'], 'icon' => $l['icon'], 'kind' => $l['kind'],
            'template' => (bool) $l['is_template'], 'created_by' => $l['created_by'],
        ];
        if (isset($l['total_count'])) {
            $out['total_count'] = (int) $l['total_count'];
            $out['open_count'] = (int) $l['open_count'];
        }
        return $out;
    }

    /** @param array<string,mixed> $i @return array<string,mixed> */
    private static function publicItem(array $i): array
    {
        return [
            'id' => (int) $i['id'], 'list_id' => (int) $i['list_id'], 'title' => $i['title'], 'quantity' => $i['quantity'],
            'done' => (bool) $i['done'], 'added_by' => $i['added_by'], 'created_at' => $i['created_at'], 'done_at' => $i['done_at'],
        ];
    }

    private static function text(mixed $v, int $max): string
    {
        return is_scalar($v) && !is_bool($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
