<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Gesundheitskosten: Angaben zur Krankenversicherung je Person und Jahr sowie je Arzt- oder Apothekenrechnung
 * (= Ausgabe in einer Gesundheits-Kategorie) eingereicht/erstattet, Behandlungsdatum und gelesene Positionen.
 * Ob Einreichen oder Rückerstattung besser ist, rechnet public/gesundheit-regeln.js.
 */
final class Health
{
    /** Arten einer Rechnung; ohne Eintrag schlägt die App eine vor (gesundheit-regeln.js). */
    private const ARTS = ['behandlung', 'rezept', 'zahnersatz', 'vorsorge', 'ohne'];
    private const MAX_POSITIONS = 200;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function isCategory(string $name): bool
    {
        return preg_match('/arzneimittel|medizinische leistung|gesundheit|arzt|ärzt|apotheke/iu', $name) === 1;
    }

    /** @return array{insurance:array<string,?array<string,mixed>>,invoices:list<array<string,mixed>>} Rechnungen nach Behandlungsjahr, ohne Behandlungsdatum nach Kaufdatum */
    public function overview(int $year): array
    {
        $insurance = [];
        foreach ($this->pdo->query('SELECT id FROM profiles')->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $insurance[(string) $pid] = $this->insurance((int) $pid, $year);
        }
        $stmt = $this->pdo->prepare('SELECT e.*, c.name AS category, h.treated_on, h.art, h.submitted, h.refund_cents, h.kasse_cents, h.positions,
                r.id AS receipt_id, r.mime AS receipt_mime, r.file AS receipt_file, r.archived_at AS receipt_archived_at
            FROM expenses e JOIN budget_categories c ON c.id = e.category_id
            LEFT JOIN health_invoices h ON h.expense_id = e.id LEFT JOIN receipts r ON r.expense_id = e.id
            WHERE substr(COALESCE(h.treated_on, e.spent_on), 1, 4) = ? ORDER BY COALESCE(h.treated_on, e.spent_on) DESC, e.id DESC');
        $stmt->execute([sprintf('%04d', $year)]);
        $invoices = [];
        foreach ($stmt->fetchAll() as $e) {
            if (!self::isCategory($e['category'])) {
                continue;
            }
            $invoices[] = ['id' => (int) $e['id'], 'category_id' => (int) $e['category_id'], 'category' => $e['category'],
                'description' => $e['description'], 'cents' => (int) $e['amount_cents'], 'spent_on' => $e['spent_on'], 'tax' => (bool) $e['tax'],
                'profile_ids' => array_map('intval', json_decode((string) $e['profile_ids'], true) ?: []),
                'treated_on' => $e['treated_on'], 'art' => $e['art'], 'submitted' => (bool) $e['submitted'],
                'refund_cents' => $e['refund_cents'] === null ? null : (int) $e['refund_cents'],
                'kasse_cents' => $e['kasse_cents'] === null ? null : (int) $e['kasse_cents'],
                'positions' => json_decode((string) ($e['positions'] ?? '[]'), true) ?: [],
                'receipt' => $e['receipt_id'] !== null && $e['receipt_archived_at'] === null
                    ? ['url' => "/api/receipts/{$e['receipt_id']}/image", 'name' => basename((string) $e['receipt_file']), 'mime' => $e['receipt_mime']] : null];
        }
        return ['insurance' => $insurance, 'invoices' => $invoices];
    }

    /** @return list<int> Personen, die derzeit nicht im ARAG-Tarif sind (gesetzlich, Zusatzversicherung) */
    public function otherInsured(): array
    {
        return array_map('intval', $this->pdo->query("SELECT i.profile_id FROM health_insurance i WHERE i.tariff = 'andere'
            AND i.year = (SELECT MAX(year) FROM health_insurance WHERE profile_id = i.profile_id)")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Angaben des Jahres, sonst die letzten davor (Beitrag gilt weiter, bis ein neuer eingetragen ist). */
    private function insurance(int $pid, int $year): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM health_insurance WHERE profile_id = ? AND year <= ? ORDER BY year DESC LIMIT 1');
        $stmt->execute([$pid, $year]);
        $r = $stmt->fetch();
        return $r ? ['year' => (int) $r['year'], 'tariff' => $r['tariff'], 'flat_cents' => (int) $r['flat_cents'], 'letter_on' => $r['letter_on'], 'plans' => json_decode((string) ($r['plans'] ?? '[]'), true) ?: [],
            // Eintrag aus dem ersten Stand des Reiters: Monatsbeitrag mal Anzahl
            'bonus_cents' => (int) $r['bonus_cents'] ?: (int) round(($r['monthly_cents'] ?? 0) * ($r['months'] ?? 0))] : null;
    }

    public function saveInsurance(int $pid, int $year, array $b): array
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM profiles WHERE id = ?');
        $stmt->execute([$pid]);
        if (!$stmt->fetchColumn()) {
            throw new HttpError(404, 'Person nicht gefunden');
        }
        $tariff = $b['tariff'] ?? null;
        if (!in_array($tariff, ['mb0', 'andere'], true)) {
            throw new HttpError(400, 'tariff: mb0 oder andere');
        }
        $letter = ($b['letter_on'] ?? null) ?: null;
        if ($letter !== null && !self::isDate($letter)) {
            throw new HttpError(400, 'letter_on: JJJJ-MM-TT');
        }
        $plans = $b['plans'] ?? [];
        if (!is_array($plans) || count($plans) > 10 || array_filter($plans, fn ($p) => !is_string($p) || !preg_match('/^[a-z0-9-]{2,30}$/', $p))) {
            throw new HttpError(400, 'plans: Liste von Tarifkürzeln');
        }
        $this->pdo->prepare('INSERT INTO health_insurance (profile_id, year, tariff, bonus_cents, flat_cents, letter_on, plans) VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(profile_id, year) DO UPDATE SET tariff = excluded.tariff, bonus_cents = excluded.bonus_cents,
                flat_cents = excluded.flat_cents, letter_on = excluded.letter_on, plans = excluded.plans')
            ->execute([$pid, $year, $tariff, self::cents($b['bonus_cents'] ?? 0), self::cents($b['flat_cents'] ?? 0), $letter, json_encode(array_values(array_unique($plans)))]);
        return (array) $this->insurance($pid, $year);
    }

    /** Nur mitgeschickte Felder ändern: art, treated_on, submitted, refund_cents (null = noch keine Erstattung), positions. */
    public function saveInvoice(int $id, array $b): array
    {
        $stmt = $this->pdo->prepare('SELECT e.amount_cents, c.name AS category, h.* FROM expenses e JOIN budget_categories c ON c.id = e.category_id
            LEFT JOIN health_invoices h ON h.expense_id = e.id WHERE e.id = ?');
        $stmt->execute([$id]);
        $old = $stmt->fetch();
        if (!$old) {
            throw new HttpError(404, 'Ausgabe nicht gefunden');
        }
        if (!self::isCategory($old['category'])) {
            throw new HttpError(400, 'Nur für Arzneimittel und medizinische Leistungen');
        }
        $art = array_key_exists('art', $b) ? ($b['art'] ?: null) : $old['art'];
        if ($art !== null && !in_array($art, self::ARTS, true)) {
            throw new HttpError(400, 'Unbekannte Art der Rechnung');
        }
        $treated = array_key_exists('treated_on', $b) ? ($b['treated_on'] ?: null) : $old['treated_on'];
        if ($treated !== null && !self::isDate($treated)) {
            throw new HttpError(400, 'treated_on im Format JJJJ-MM-TT');
        }
        $refund = array_key_exists('refund_cents', $b) ? $b['refund_cents'] : $old['refund_cents'];
        if ($refund !== null) {
            $refund = self::cents($refund);
            if ($refund > max(0, (int) $old['amount_cents'])) {
                throw new HttpError(400, 'Die Erstattung kann nicht höher sein als die Rechnung');
            }
        }
        $kasse = array_key_exists('kasse_cents', $b) ? $b['kasse_cents'] : $old['kasse_cents'];
        $kasse = $kasse === null ? null : self::cents($kasse);
        // Was erstattet (oder abgelehnt) wurde, war auch eingereicht
        $submitted = $refund !== null || filter_var($b['submitted'] ?? $old['submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $positions = array_key_exists('positions', $b) ? json_encode(self::positions($b['positions']), JSON_UNESCAPED_UNICODE) : ($old['positions'] ?? '[]');
        $this->pdo->prepare('INSERT INTO health_invoices (expense_id, treated_on, art, submitted, refund_cents, positions, kasse_cents) VALUES (?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(expense_id) DO UPDATE SET treated_on = excluded.treated_on, art = excluded.art, submitted = excluded.submitted,
                refund_cents = excluded.refund_cents, positions = excluded.positions, kasse_cents = excluded.kasse_cents')
            ->execute([$id, $treated, $art, (int) $submitted, $refund, $positions, $kasse]);
        return ['id' => $id, 'treated_on' => $treated, 'art' => $art, 'submitted' => $submitted, 'refund_cents' => $refund,
            'kasse_cents' => $kasse, 'positions' => json_decode($positions, true)];
    }

    /** @return list<array{date:?string,code:string,text:string,factor:?float,cents:int}> */
    private static function positions(mixed $list): array
    {
        if (!is_array($list) || count($list) > self::MAX_POSITIONS) {
            throw new HttpError(400, 'positions als Liste mit höchstens ' . self::MAX_POSITIONS . ' Einträgen');
        }
        $text = fn (mixed $v, int $max): string => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
        $out = [];
        foreach ($list as $p) {
            if (!is_array($p) || filter_var($p['cents'] ?? null, FILTER_VALIDATE_INT) === false) {
                throw new HttpError(400, 'Jede Position braucht cents (ganze Zahl)');
            }
            $out[] = ['date' => self::isDate($p['date'] ?? null) ? $p['date'] : null, 'code' => $text($p['code'] ?? '', 12),
                'text' => $text($p['text'] ?? '', 200), 'factor' => is_numeric($p['factor'] ?? null) ? (float) $p['factor'] : null, 'cents' => (int) $p['cents']];
        }
        return $out;
    }

    private static function cents(mixed $v): int
    {
        if (filter_var($v, FILTER_VALIDATE_INT) === false || (int) $v < 0) {
            throw new HttpError(400, 'Beträge als ganze Zahl in Cent, nicht negativ');
        }
        return (int) $v;
    }

    private static function isDate(mixed $v): bool
    {
        $d = is_string($v) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        return $d !== false && $d->format('Y-m-d') === $v;
    }
}
