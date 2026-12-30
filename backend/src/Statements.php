<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Kontoauszug (PDF) → Ausgaben.
 *
 * Die PDF wird im Browser gelesen (public/statement.js), hierher kommen nur die erkannten Buchungen.
 * - check():  sagt je Buchung, ob sie schon übernommen wurde, ob es die Ausgabe schon gibt (z. B. als Kassenzettel)
 *             und ob sie zu den Fixkosten der Budgetplanung gehört (Miete, Versicherungen, Kreditraten …).
 *             Dazu ein Vorschlag für die Kategorie aus früheren Ausgaben mit gleichem Namen.
 * - import(): übernimmt die bestätigten Buchungen als Ausgaben (source 'csv' = aus den Kontoumsätzen).
 *             Ein „Nein“ (declined) wird gemerkt und in den nächsten Monaten nicht mehr gefragt.
 *             Jede Buchung hat einen Schlüssel; derselbe Auszug zweimal eingelesen ergibt keine doppelten Ausgaben.
 */
final class Statements
{
    public const MAX_ROWS = 500;
    /** Kartenzahlungen werden oft 1 bis 3 Tage später gebucht als der Kassenzettel datiert. */
    private const SAME_DAYS = 4;
    /** Ein „Nein“ zu einer Lastschrift gilt weiter, solange der Betrag höchstens so viel abweicht. */
    private const DECLINED_OFF = 0.1;
    /** Wörter, die in Namen von Fixkosten zu allgemein sind, um eine Buchung daran zu erkennen. */
    private const GENERIC = ['kredit', 'rate', 'versicherung', 'vertrag', 'kosten', 'beitrag', 'sparen', 'konto', 'abo', 'gebuehr',
        'gebühr', 'monat', 'kinder', 'fahrzeug', 'und', 'oder', 'plus', 'zusatz', 'private', 'familie', 'ausgaben', 'divers'];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string,mixed> $body rows: [{date, amount_cents, title, text, key}], card: true bei Kreditkartenabrechnungen, issuer: Name der Bank
     * @return array{rows: list<array<string,mixed>>}
     */
    public function check(array $body): array
    {
        $rows = $this->rowsOf($body, false);
        if (!$rows) {
            return ['rows' => []];
        }
        $dates = array_column($rows, 'date');
        $from = (new DateTimeImmutable(min($dates)))->modify('-' . self::SAME_DAYS . ' days')->format('Y-m-d');
        $to = (new DateTimeImmutable(max($dates)))->modify('+' . self::SAME_DAYS . ' days')->format('Y-m-d');
        $stmt = $this->pdo->prepare("SELECT id, amount_cents, description, spent_on, source, import_key FROM expenses WHERE spent_on BETWEEN ? AND ?");
        $stmt->execute([$from, $to]);
        $existing = $stmt->fetchAll();
        $keys = [];
        foreach ($existing as $e) {
            if ($e['import_key'] !== null) {
                $keys[$e['import_key']] = true;
            }
        }
        // Schlüssel liegen auch außerhalb des Zeitraums (falls das Datum später geändert wurde)
        $hashes = array_map(fn ($r) => self::hash($r['key']), $rows);
        $in = implode(',', array_fill(0, count($hashes), '?'));
        $known = $this->pdo->prepare("SELECT import_key FROM expenses WHERE import_key IN ($in)");
        $known->execute($hashes);
        foreach ($known->fetchAll(PDO::FETCH_COLUMN) as $k) {
            $keys[$k] = true;
        }
        $fixed = $this->fixedCosts();
        $history = $this->categoryHistory();
        $declined = $this->pdo->query('SELECT * FROM statement_declined')->fetchAll();
        $used = [];   // eine erfasste Ausgabe passt nur zu einer Buchung
        $out = [];
        foreach ($rows as $i => $r) {
            $res = ['index' => $i, 'imported' => isset($keys[$hashes[$i]]), 'duplicate' => null, 'fixed' => null, 'declined' => false, 'category_id' => null];
            if (!$res['imported']) {
                $best = null;
                foreach ($existing as $e) {
                    if ($e['import_key'] !== null || isset($used[$e['id']]) || (int) $e['amount_cents'] !== $r['amount_cents']) {
                        continue;
                    }
                    $days = abs((new DateTimeImmutable($e['spent_on']))->diff(new DateTimeImmutable($r['date']))->days);
                    if ($days <= self::SAME_DAYS && ($best === null || $days < $best[0])) {
                        $best = [$days, $e];
                    }
                }
                if ($best) {
                    $used[$best[1]['id']] = true;
                    $res['duplicate'] = ['id' => (int) $best[1]['id'], 'description' => $best[1]['description'], 'spent_on' => $best[1]['spent_on']];
                }
                $res['declined'] = (bool) array_filter($declined, fn ($d) => $d['import_key'] === $hashes[$i] || self::sameDeclined($d, $r));
                $res['fixed'] = $this->matchFixed($r, $fixed, !empty($body['card']), self::text($body['issuer'] ?? '', 60));
            }
            $res['category_id'] = $history[self::norm($r['title'])] ?? null;
            $out[] = $res;
        }
        return ['rows' => $out];
    }

    /**
     * @param array<string,mixed> $body rows: [{date, amount_cents, title, name?, key, category_id, tax?, profile_ids?}] (name = Name wie im Auszug),
     *                                 declined: [{date, amount_cents, title, key, recurring?}] = „Nein“, auch ohne rows
     * @return array{added:int, skipped:int, ids: list<int>, declined:int}
     */
    public function import(array $body, int $profileId): array
    {
        $rows = $this->rowsOf($body, true);
        $declined = isset($body['declined']) ? $this->rowsOf(['rows' => $body['declined']], false) : [];
        if (!$rows && !$declined) {
            throw new HttpError(400, 'Keine Buchungen ausgewählt');
        }
        $cats = $this->pdo->query('SELECT id, name FROM budget_categories')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as $r) {
            if (!isset($cats[$r['category_id']])) {
                throw new HttpError(400, 'Unbekannte Kategorie bei „' . $r['title'] . '“');
            }
        }
        $insert = $this->pdo->prepare("INSERT OR IGNORE INTO expenses (category_id, amount_cents, description, spent_on, source, created_by, tax, import_key, profile_ids)
            VALUES (?, ?, ?, ?, 'csv', ?, ?, ?, ?)");
        $added = 0;
        $ids = [];
        $this->pdo->beginTransaction();
        try {
            $remember = $this->pdo->prepare('INSERT OR REPLACE INTO statement_declined (import_key, name, amount_cents, recurring) VALUES (?, ?, ?, ?)');
            foreach ($declined as $r) {
                $remember->execute([self::hash($r['key']), self::norm($r['title']), $r['amount_cents'], (int) $r['recurring']]);
            }
            // Ein „Ja“ hebt das frühere „Nein“ zum selben Empfänger auf
            $before = $rows ? $this->pdo->query("SELECT * FROM statement_declined WHERE name <> ''")->fetchAll() : [];
            foreach ($rows as $r) {
                foreach ($before as $d) {
                    if (self::sameDeclined($d, ['title' => $r['name']] + $r)) {
                        $this->pdo->prepare("UPDATE statement_declined SET name = '' WHERE import_key = ?")->execute([$d['import_key']]);
                    }
                }
                $this->pdo->prepare('DELETE FROM statement_declined WHERE import_key = ?')->execute([self::hash($r['key'])]);
                $tax = $r['tax'] ?? App::taxByDefault($cats[$r['category_id']]);
                $insert->execute([$r['category_id'], $r['amount_cents'], $r['title'], $r['date'], $profileId, (int) $tax, self::hash($r['key']), json_encode($r['profile_ids'])]);
                if ($insert->rowCount()) {
                    $added++;
                    $ids[] = (int) $this->pdo->lastInsertId();
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return ['added' => $added, 'skipped' => count($rows) - $added, 'ids' => $ids, 'declined' => count($declined)];
    }

    /** Gilt ein gemerktes „Nein“ auch für diese Buchung? Gleicher Empfänger und gleicher Betrag, bei Lastschriften ungefähr. */
    private static function sameDeclined(array $d, array $r): bool
    {
        $off = (int) $d['recurring'] ? self::DECLINED_OFF * (int) $d['amount_cents'] : 0;
        return $d['name'] !== '' && $d['name'] === self::norm($r['title']) && abs((int) $d['amount_cents'] - $r['amount_cents']) <= $off;
    }

    /** @return list<array{date:string,amount_cents:int,title:string,name:string,recurring:bool,text:string,key:string,category_id:?int,tax:?bool}> */
    private function rowsOf(array $body, bool $withCategory): array
    {
        $rows = $body['rows'] ?? null;
        if (!is_array($rows) || count($rows) > self::MAX_ROWS) {
            throw new HttpError(400, 'rows fehlt (höchstens ' . self::MAX_ROWS . ' Buchungen)');
        }
        $out = [];
        foreach (array_values($rows) as $n => $r) {
            if (!is_array($r)) {
                throw new HttpError(400, "Buchung $n ist kein Objekt");
            }
            $date = (string) ($r['date'] ?? '');
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($d === false || $d->format('Y-m-d') !== $date) {
                throw new HttpError(400, "Buchung $n: date im Format JJJJ-MM-TT");
            }
            $amount = filter_var($r['amount_cents'] ?? null, FILTER_VALIDATE_INT);
            if ($amount === false || $amount <= 0) {
                throw new HttpError(400, "Buchung $n: amount_cents muss eine positive ganze Zahl sein");
            }
            $key = self::text($r['key'] ?? '', 400);
            if ($key === '') {
                throw new HttpError(400, "Buchung $n: key fehlt");
            }
            $category = null;
            if ($withCategory) {
                $category = filter_var($r['category_id'] ?? null, FILTER_VALIDATE_INT);
                if ($category === false) {
                    throw new HttpError(400, "Buchung $n: category_id fehlt");
                }
            }
            $title = self::text($r['title'] ?? '', 200) ?: 'Kontoumsatz';
            $out[] = ['date' => $date, 'amount_cents' => $amount, 'title' => $title, 'name' => self::text($r['name'] ?? '', 200) ?: $title, 'recurring' => !empty($r['recurring']),
                'text' => self::text($r['text'] ?? '', 600), 'key' => $key, 'category_id' => $category, 'tax' => isset($r['tax']) ? (bool) $r['tax'] : null,
                'profile_ids' => $withCategory ? Planning::profileIds($this->pdo, $r['profile_ids'] ?? []) : []];
        }
        return $out;
    }

    /** Fixkosten (Ausgaben-Posten der Budgetplanung außer „Ausgaben“) mit Suchwörtern und Beträgen. */
    private function fixedCosts(): array
    {
        $tables = $this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('plan_items', 'plan_item_changes')")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('plan_items', $tables, true)) {
            return [];
        }
        $changes = [];
        if (in_array('plan_item_changes', $tables, true)) {
            foreach ($this->pdo->query('SELECT item_id, amount_cents, amounts FROM plan_item_changes') as $c) {
                $changes[(int) $c['item_id']] = array_merge($changes[(int) $c['item_id']] ?? [], self::totals((int) $c['amount_cents'], (string) $c['amounts']));
            }
        }
        $out = [];
        foreach ($this->pdo->query("SELECT * FROM plan_items WHERE kind = 'expense' AND split <> 'ausgaben'") as $it) {
            $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', self::fold($it['name'])) ?: [],
                fn ($w) => mb_strlen($w) >= 4 && !in_array($w, self::GENERIC, true)));
            $amounts = array_merge(self::totals((int) $it['amount_cents'], (string) $it['amounts']), $changes[(int) $it['id']] ?? []);
            $out[] = ['name' => $it['name'], 'words' => $words, 'amounts' => array_values(array_filter($amounts)), 'loan' => ($it['loan_id'] ?? null) !== null];
        }
        return $out;
    }

    /** Beträge, die auf dem Konto stehen können: zusammen und je Person (z. B. zwei Handyverträge). @return list<int> */
    private static function totals(int $cents, string $amounts): array
    {
        $per = json_decode($amounts, true);
        if (!is_array($per) || !$per) {
            return [$cents];
        }
        $per = array_map('intval', array_values($per));
        return array_values(array_unique([(int) array_sum($per), ...$per]));
    }

    /**
     * Fixkosten-Posten, zu dem die Buchung gehört: Name kommt im Text vor, sonst gleicher Betrag.
     * sure: Name und ungefährer Betrag (±30 %, bei Amazon genau, sonst gälte dort jeder kleine Einkauf als „Amazon Prime“) oder der genaue
     * Betrag passen; ein runder Betrag unter 300 € allein ist Zufall und nur ein Hinweis.
     * Sollzinsen der Kreditkarte stecken in der Rate, wenn die Karte unter „Kredite“ steht (by: zinsen).
     * Kreditkarte: nur Name und Betrag zusammen, denn runde Beträge kommen dort zu oft vor.
     * @return array{name:string,by:string,sure:bool}|null
     */
    private function matchFixed(array $r, array $fixed, bool $card = false, string $issuer = ''): ?array
    {
        $text = self::fold($r['title'] . ' ' . $r['text']);
        $maybe = null;
        if ($card && preg_match('/^sollzins/u', $text)) {
            foreach ($fixed as $f) {
                if ($f['loan'] && preg_match('/kreditkarte|credit ?card|mastercard|visa/', self::fold($f['name']))) {
                    $same = $issuer !== '' && str_contains(self::fold($f['name']), self::fold($issuer));
                    if ($same || $maybe === null) {
                        $maybe = ['name' => $f['name'], 'by' => 'zinsen', 'sure' => $same];
                    }
                    if ($same) {
                        break;
                    }
                }
            }
            return $maybe;
        }
        $off = str_contains($text, 'amazon') ? 0 : 0.3;
        foreach ($fixed as $f) {
            $near = (bool) array_filter($f['amounts'], fn ($a) => abs($a - $r['amount_cents']) <= $off * $a);
            foreach ($f['words'] as $w) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '/u', $text)) {
                    if ($near) {
                        return ['name' => $f['name'], 'by' => 'name', 'sure' => true];
                    }
                    if ($off > 0) {
                        $maybe ??= ['name' => $f['name'], 'by' => 'name', 'sure' => false];
                    }
                }
            }
        }
        if ($card) {
            return null;
        }
        foreach ($fixed as $f) {
            if (in_array($r['amount_cents'], $f['amounts'], true)) {
                return ['name' => $f['name'], 'by' => 'betrag', 'sure' => $r['amount_cents'] % 100 !== 0 || $r['amount_cents'] >= 30000];
            }
        }
        return $maybe;
    }

    /** Kategorie, die zuletzt für eine Ausgabe mit diesem Namen gewählt wurde. @return array<string,int> */
    private function categoryHistory(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT description, category_id FROM expenses ORDER BY spent_on, id') as $e) {
            $k = self::norm((string) $e['description']);
            if ($k !== '') {
                $out[$k] = (int) $e['category_id'];
            }
        }
        return $out;
    }

    private static function fold(string $s): string
    {
        return strtr(mb_strtolower($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    }

    private static function norm(string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', self::fold($s)) ?? '';
    }

    private static function hash(string $key): string
    {
        return 'ka:' . substr(hash('sha256', $key), 0, 32);
    }

    private static function text(mixed $v, int $max): string
    {
        return is_string($v) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $v) ?? ''), 0, $max) : '';
    }
}
