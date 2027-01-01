<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Wünsche der Kinder: "Ich wünsche mir Erdbeeren" oder "Ich möchte in den Zoo".
 *
 * Kinder wählen Bildkacheln (sie lesen noch nicht). Eltern nehmen an oder lehnen ab:
 * Ein angenommener Einkaufswunsch landet auf der Einkaufsliste, ein angenommener
 * Terminwunsch wird ein Termin im Familienkalender. Ein Herzenswunsch (dream, z. B. ein Pferd) wird nur beantwortet. Das Kind sieht den Stand als Bild.
 */
final class Wishes
{
    public const WHEN = ['', 'heute', 'morgen', 'wochenende', 'bald'];
    /** So viele offene Wünsche darf ein Kind gleichzeitig haben (gegen Dauertippen). */
    public const MAX_OPEN = 10;

    public function __construct(private readonly PDO $pdo, private readonly DateTimeZone $tz, private readonly DateTimeImmutable $today)
    {
    }

    /** @return list<array<string,mixed>> */
    public function forChild(int $profileId): array
    {
        // Offene und die Antworten der letzten 14 Tage
        return $this->select('WHERE w.profile_id = ? AND (w.status = \'open\' OR w.decided_at >= datetime(\'now\', \'-14 days\'))', [$profileId]);
    }

    /** @return list<array<string,mixed>> */
    public function all(?string $status): array
    {
        if ($status === null) {
            return $this->select("WHERE w.status = 'open' OR w.decided_at >= datetime('now', '-14 days')", []);
        }
        return $this->select('WHERE w.status = ?', [$status]);
    }

    public function openCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM wishes WHERE status = 'open'")->fetchColumn();
    }

    /**
     * @param array<string,mixed> $body kind, title, image, when
     * @return array{0: array<string,mixed>, 1: bool} Wunsch und ob er neu ist
     */
    public function create(int $profileId, array $body): array
    {
        $kind = $body['kind'] ?? '';
        if (!in_array($kind, ['shopping', 'event', 'meal', 'dream'], true)) {
            throw new HttpError(400, 'kind muss shopping, event, meal oder dream sein');
        }
        $title = self::text($body['title'] ?? '', 80);
        if ($title === '') {
            throw new HttpError(400, 'title fehlt');
        }
        $when = in_array($kind, ['event', 'meal'], true) ? (string) ($body['when'] ?? '') : '';
        if (!in_array($when, self::WHEN, true)) {
            throw new HttpError(400, 'when muss heute, morgen, wochenende oder bald sein');
        }
        // Gleicher Wunsch noch offen? Dann nicht doppelt.
        $same = $this->select("WHERE w.profile_id = ? AND w.status = 'open' AND w.kind = ? AND w.title = ?", [$profileId, $kind, $title]);
        if ($same) {
            return [$same[0], false];
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM wishes WHERE profile_id = ? AND status = 'open'");
        $stmt->execute([$profileId]);
        if ((int) $stmt->fetchColumn() >= self::MAX_OPEN) {
            throw new HttpError(429, 'Erst auf die Antwort zu den anderen Wünschen warten', 'too_many_wishes');
        }
        $this->pdo->prepare('INSERT INTO wishes (profile_id, kind, title, image, wish_when) VALUES (?, ?, ?, ?, ?)')
            ->execute([$profileId, $kind, $title, Recipes::image($body['image'] ?? '') ?: '⭐', $when]);
        return [$this->get((int) $this->pdo->lastInsertId()), true];
    }

    /**
     * Eltern entscheiden. Angenommen: Einkauf -> Einkaufsliste, Unternehmung -> Kalender, Essen -> Essensplan, Herzenswunsch -> nichts eintragen.
     * @param array<string,mixed> $body status, date (JJJJ-MM-TT), time (HH:MM, Unternehmung), slot (mittag/abend, Essen), answer
     * @return array<string,mixed>
     */
    public function decide(int $id, array $body, string $by): array
    {
        $wish = $this->get($id);
        $status = $body['status'] ?? '';
        if (!in_array($status, ['accepted', 'declined'], true)) {
            throw new HttpError(400, 'status muss accepted oder declined sein');
        }
        if ($wish['status'] !== 'open') {
            throw new HttpError(409, 'Über diesen Wunsch wurde schon entschieden');
        }
        $this->pdo->beginTransaction();
        if ($status === 'accepted' && $wish['kind'] === 'shopping') {
            $lists = new Lists($this->pdo);
            $lists->addItem($lists->shoppingId(), ['title' => $wish['title']], "Wunsch von {$wish['profile_name']}");
        }
        if ($status === 'accepted' && $wish['kind'] === 'event') {
            $this->addEvent($wish, $body, $by);
        }
        if ($status === 'accepted' && $wish['kind'] === 'meal') {
            $day = (string) ($body['date'] ?? '') ?: ($wish['suggested_date'] ?? '');
            if ($day === '') {
                $this->pdo->rollBack();
                throw new HttpError(400, 'Für diesen Wunsch bitte ein Datum (date, JJJJ-MM-TT) angeben');
            }
            try {
                (new Meals($this->pdo, $this->tz, $this->today))->create(['day' => $day, 'slot' => $body['slot'] ?? 'abend',
                    'title' => $wish['title'], 'image' => $wish['image'], 'note' => "Wunsch von {$wish['profile_name']}"], $by, $wish['id'], $wish['profile_id']);
            } catch (\Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }
        $this->pdo->prepare("UPDATE wishes SET status = ?, answer = ?, decided_by = ?, decided_at = datetime('now') WHERE id = ?")
            ->execute([$status, self::text($body['answer'] ?? '', 200), $by, $id]);
        $this->pdo->commit();
        return $this->get($id);
    }

    public function delete(int $id): void
    {
        $this->get($id);
        $this->pdo->prepare('DELETE FROM wishes WHERE id = ?')->execute([$id]);
    }

    /** @return array<string,mixed> */
    public function get(int $id): array
    {
        $rows = $this->select('WHERE w.id = ?', [$id]);
        if (!$rows) {
            throw new HttpError(404, 'Wunsch nicht gefunden');
        }
        return $rows[0];
    }

    /** Vorschlag fürs Datum aus "heute / morgen / Wochenende". */
    public function suggestedDate(string $when): ?string
    {
        return match ($when) {
            'heute' => $this->today->format('Y-m-d'),
            'morgen' => $this->today->modify('+1 day')->format('Y-m-d'),
            'wochenende' => ((int) $this->today->format('N') >= 6 ? $this->today : $this->today->modify('next saturday'))->format('Y-m-d'),
            default => null,
        };
    }

    // --- Hilfen -----------------------------------------------------------------

    /** @param array<string,mixed> $wish @param array<string,mixed> $body */
    private function addEvent(array $wish, array $body, string $by): void
    {
        $date = (string) ($body['date'] ?? '') ?: ($wish['suggested_date'] ?? '');
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->tz);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            $this->pdo->rollBack();
            throw new HttpError(400, 'Für diesen Wunsch bitte ein Datum (date, JJJJ-MM-TT) angeben');
        }
        $time = (string) ($body['time'] ?? '');
        if ($time !== '') {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $this->pdo->rollBack();
                throw new HttpError(400, 'time im Format HH:MM');
            }
            [$hh, $mm] = array_map('intval', explode(':', $time));
            $start = $day->setTime($hh, $mm);
            $end = $start->modify('+2 hours');
        } else {
            $start = $day;
            $end = $day->modify('+1 day');
        }
        $this->pdo->prepare('INSERT INTO app_events (title, image, start_at, end_at, all_day, profile_ids, description, created_by, wish_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$wish['title'], $wish['image'], $start->format(DATE_ATOM), $end->format(DATE_ATOM), (int) ($time === ''),
                json_encode([(int) $wish['profile_id']]), "Wunsch von {$wish['profile_name']}", $by, $wish['id']]);
    }

    /** @return list<array<string,mixed>> */
    private function select(string $where, array $params): array
    {
        $stmt = $this->pdo->prepare("SELECT w.*, p.name AS profile_name FROM wishes w JOIN profiles p ON p.id = w.profile_id $where
            ORDER BY w.status = 'open' DESC, w.created_at DESC, w.id DESC");
        $stmt->execute($params);
        return array_map(fn (array $w) => [
            'id' => (int) $w['id'], 'profile_id' => (int) $w['profile_id'], 'profile_name' => $w['profile_name'],
            'kind' => $w['kind'], 'title' => $w['title'], 'image' => $w['image'], 'when' => $w['wish_when'],
            'suggested_date' => $this->suggestedDate($w['wish_when']),
            'status' => $w['status'], 'answer' => $w['answer'], 'decided_by' => $w['decided_by'],
            'decided_at' => $w['decided_at'], 'created_at' => $w['created_at'],
        ], $stmt->fetchAll());
    }

    private static function text(mixed $v, int $max): string
    {
        return is_scalar($v) && !is_bool($v) ? mb_substr(trim((string) $v), 0, $max) : '';
    }
}
