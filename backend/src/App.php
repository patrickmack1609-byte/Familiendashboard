<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Familiendashboard – Web-API.
 *
 * Läuft als gewöhnliches PHP-Skript auf dem Webspace (Strato Hosting):
 * public/api/index.php nimmt jede Anfrage unter /api entgegen und ruft handle() auf.
 * Die Pfade und Antworten sind dieselben wie in der früheren Python-Version.
 */
final class App
{
    public readonly PDO $pdo;
    private readonly DateTimeZone $tz;
    /** @var \Closure(): int */
    private readonly \Closure $clock;
    /** @var (\Closure(DateTimeImmutable): CalendarSource)|null */
    private readonly ?\Closure $calendarFactory;

    public function __construct(
        public readonly Config $config,
        ?callable $clock = null,
        ?callable $calendarFactory = null,
    ) {
        $this->pdo = Db::connect($config->dbPath);
        Db::init($this->pdo, $config->seedFile);
        $this->tz = new DateTimeZone($config->timezone);
        $this->clock = $clock ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->calendarFactory = $calendarFactory ? \Closure::fromCallable($calendarFactory) : null;
    }

    public function handle(Request $request): Response
    {
        $auth = new Auth($this->pdo, $this->config, $request, ($this->clock)());
        try {
            if (!in_array($request->method, ['GET', 'HEAD'], true)
                && !str_starts_with(strtolower($request->header('content-type')), 'application/json')) {
                // Schutz gegen fremde Formulare (CSRF): die App schickt immer JSON.
                throw new HttpError(415, 'Content-Type application/json erwartet');
            }
            $response = $this->route($request, $auth);
        } catch (HttpError $e) {
            $data = ['error' => $e->getMessage()];
            if ($e->errorCode !== null) {
                $data['code'] = $e->errorCode;
            }
            $response = Response::json($data, $e->status);
        }
        $response->cookies = array_merge($response->cookies, $auth->cookies);
        $response->headers['X-Content-Type-Options'] = 'nosniff';
        return $response;
    }

    private function route(Request $r, Auth $auth): Response
    {
        $m = $r->method === 'HEAD' ? 'GET' : $r->method;
        $p = rtrim($r->path, '/') ?: '/';

        $routes = [
            ['GET', '#^/health$#', fn () => Response::json(['status' => 'ok'])],
            // Anmeldung
            ['POST', '#^/auth/login$#', fn () => $this->login($r, $auth)],
            ['POST', '#^/auth/logout$#', fn () => $this->logout($auth)],
            ['GET', '#^/auth/me$#', fn () => Response::json($auth->me())],
            ['POST', '#^/auth/profile$#', fn () => $this->chooseProfile($r, $auth)],
            ['DELETE', '#^/auth/profile$#', fn () => $this->clearProfile($auth)],
            ['POST', '#^/auth/lock$#', fn () => $this->lock($auth)],
            // Daten
            ['GET', '#^/profiles$#', fn () => $this->listProfiles($auth)],
            ['GET', '#^/calendar$#', fn () => $this->calendar($r, $auth)],
            ['PUT', '#^/calendar/(?<id>[^/]+)/note$#', fn (array $a) => $this->saveEventNote($r, $auth, $a['id'])],
            ['GET', '#^/shopping$#', fn () => $this->listShopping($auth)],
            ['POST', '#^/shopping$#', fn () => $this->addShopping($r, $auth)],
            ['DELETE', '#^/shopping/done$#', fn () => $this->clearDoneShopping($auth)],
            ['PATCH', '#^/shopping/(?<id>\d+)$#', fn (array $a) => $this->updateShopping($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/shopping/(?<id>\d+)$#', fn (array $a) => $this->deleteShopping($auth, (int) $a['id'])],
            ['GET', '#^/budget$#', fn () => $this->budgetSummary($r, $auth)],
            ['GET', '#^/budget/expenses$#', fn () => $this->listExpenses($r, $auth)],
            ['POST', '#^/budget/expenses$#', fn () => $this->addExpense($r, $auth)],
            ['POST', '#^/budget/categories$#', fn () => $this->addCategory($r, $auth)],
            // Backup (vom Raspberry Pi abgeholt, siehe deploy/pi-backup.sh)
            ['GET', '#^/admin/backup$#', fn () => $this->backup($auth)],
        ];

        $pathMatched = false;
        foreach ($routes as [$method, $pattern, $handler]) {
            if (preg_match($pattern, $p, $args)) {
                $pathMatched = true;
                if ($method === $m) {
                    return $handler($args);
                }
            }
        }
        throw $pathMatched ? new HttpError(405, 'Methode nicht erlaubt') : new HttpError(404, 'Nicht gefunden');
    }

    // --- Hilfen -------------------------------------------------------------------

    private function today(): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . ($this->clock)()))->setTimezone($this->tz)->setTime(0, 0);
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function str(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'True' : 'False';
        }
        return is_scalar($v) ? trim((string) $v) : '';
    }

    // --- Anmeldung ------------------------------------------------------------------

    private function login(Request $r, Auth $auth): Response
    {
        $auth->login((string) ($r->json()['password'] ?? ''));
        return Response::json(['profile' => null, 'parent_unlocked' => false]);
    }

    private function logout(Auth $auth): Response
    {
        $auth->logout();
        return Response::json(['ok' => true]);
    }

    private function chooseProfile(Request $r, Auth $auth): Response
    {
        $body = $r->json();
        if (!isset($body['profile_id']) || !is_numeric($body['profile_id'])) {
            throw new HttpError(400, 'profile_id fehlt');
        }
        $profile = $auth->chooseProfile((int) $body['profile_id'], (string) ($body['pin'] ?? ''), (bool) ($body['remember'] ?? false));
        return Response::json(['profile' => $profile, 'parent_unlocked' => $profile['role'] === 'parent']);
    }

    private function clearProfile(Auth $auth): Response
    {
        $auth->clearProfile();
        return Response::json($auth->me());
    }

    private function lock(Auth $auth): Response
    {
        $auth->lock();
        return Response::json($auth->me());
    }

    // --- Allgemein ------------------------------------------------------------------

    private function listProfiles(Auth $auth): Response
    {
        $auth->requireDevice();
        $rows = $this->rows('SELECT * FROM profiles ORDER BY role DESC, id');
        return Response::json(array_map([Auth::class, 'publicProfile'], $rows));
    }

    // --- Kalender -------------------------------------------------------------------

    private function calendarSource(DateTimeImmutable $today): CalendarSource
    {
        if ($this->calendarFactory) {
            return ($this->calendarFactory)($today);
        }
        $ids = fn (string $role) => array_map('intval', array_column(
            $this->rows('SELECT id FROM profiles WHERE role = ? ORDER BY id', [$role]), 'id'));
        return new DemoCalendar($this->tz, $ids('child'), $ids('parent'), $today);
    }

    private function calendar(Request $r, Auth $auth): Response
    {
        $profile = $auth->currentProfile();
        $raw = $r->query['days'] ?? '7';
        if (!is_string($raw) || !preg_match('/^-?\d+$/', trim($raw))) {
            throw new HttpError(400, 'days muss eine Zahl sein');
        }
        $days = max(1, min(31, (int) $raw));
        $today = $this->today();
        $events = $this->calendarSource($today)->events($today, $today->modify("+$days day"));
        $rules = Images::loadRules($this->pdo);

        if ($profile['role'] === 'child') {
            $out = [];
            foreach ($events as $e) {
                if ($e->concerns((int) $profile['id']) && $e->calendar === 'familie') {
                    // Kinder bekommen nur, was sie ohne Lesen brauchen.
                    $out[] = [
                        'id' => $e->id, 'title' => $e->title, 'image' => Images::imageFor($e->title, $rules),
                        'start' => $e->start->format(DATE_ATOM), 'all_day' => $e->allDay,
                        'sleeps' => (int) $today->diff($e->start->setTimezone($this->tz)->setTime(0, 0))->format('%r%a'),
                    ];
                }
            }
            return Response::json($out);
        }

        $notes = [];
        foreach ($this->rows('SELECT * FROM event_notes') as $n) {
            $notes[$n['event_id']] = $n;
        }
        $out = [];
        foreach ($events as $e) {
            $n = $notes[$e->id] ?? [];
            $out[] = [
                'id' => $e->id, 'title' => $e->title, 'image' => Images::imageFor($e->title, $rules),
                'start' => $e->start->format(DATE_ATOM), 'end' => $e->end->format(DATE_ATOM), 'all_day' => $e->allDay,
                'location' => $e->location, 'description' => $e->description, 'calendar' => $e->calendar,
                'profile_ids' => $e->profileIds,
                'note' => $n['note'] ?? '', 'bring' => $n['bring'] ?? '', 'pickup' => $n['pickup'] ?? '',
            ];
        }
        return Response::json($out);
    }

    private function saveEventNote(Request $r, Auth $auth, string $eventId): Response
    {
        $auth->requireParent();
        $body = $r->json();
        $values = [];
        foreach (['note', 'bring', 'pickup'] as $k) {
            $values[$k] = $this->str($body[$k] ?? '');
        }
        $this->pdo->prepare(
            'INSERT INTO event_notes (event_id, note, bring, pickup) VALUES (:id, :note, :bring, :pickup) '
            . 'ON CONFLICT(event_id) DO UPDATE SET note = :note, bring = :bring, pickup = :pickup'
        )->execute(['id' => $eventId] + $values);
        return Response::json(['event_id' => $eventId] + $values);
    }

    // --- Einkaufsliste ----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function shoppingItem(int $id): array
    {
        $rows = $this->rows('SELECT * FROM shopping_items WHERE id = ?', [$id]);
        if (!$rows) {
            throw new HttpError(404, 'Eintrag nicht gefunden');
        }
        $item = $rows[0];
        $item['done'] = (bool) $item['done'];
        return $item;
    }

    private function listShopping(Auth $auth): Response
    {
        $auth->requireParent();
        $items = $this->rows('SELECT * FROM shopping_items ORDER BY done, created_at DESC, id DESC');
        foreach ($items as &$item) {
            $item['done'] = (bool) $item['done'];
        }
        return Response::json($items);
    }

    private function addShopping(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $body = $r->json();
        $title = $this->str($body['title'] ?? '');
        if ($title === '') {
            throw new HttpError(400, 'title fehlt');
        }
        $this->pdo->prepare('INSERT INTO shopping_items (title, quantity, added_by) VALUES (?, ?, ?)')
            ->execute([mb_substr($title, 0, 200), mb_substr($this->str($body['quantity'] ?? ''), 0, 50), $profile['name']]);
        return Response::json($this->shoppingItem((int) $this->pdo->lastInsertId()), 201);
    }

    private function updateShopping(Request $r, Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $this->shoppingItem($id);
        $body = $r->json();
        if (array_key_exists('done', $body)) {
            $done = (int) (bool) $body['done'];
            $this->pdo->prepare("UPDATE shopping_items SET done = ?, done_at = CASE WHEN ? THEN datetime('now') END WHERE id = ?")
                ->execute([$done, $done, $id]);
        }
        foreach (['title', 'quantity'] as $key) {
            if (array_key_exists($key, $body)) {
                $this->pdo->prepare("UPDATE shopping_items SET $key = ? WHERE id = ?")->execute([$this->str($body[$key]), $id]);
            }
        }
        return Response::json($this->shoppingItem($id));
    }

    private function deleteShopping(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $this->shoppingItem($id);
        $this->pdo->prepare('DELETE FROM shopping_items WHERE id = ?')->execute([$id]);
        return Response::json(['deleted' => $id]);
    }

    private function clearDoneShopping(Auth $auth): Response
    {
        $auth->requireParent();
        $n = $this->pdo->exec('DELETE FROM shopping_items WHERE done = 1');
        return Response::json(['deleted' => $n]);
    }

    // --- Budget -------------------------------------------------------------------------

    private function month(Request $r): string
    {
        $month = $r->query['month'] ?? '';
        if ($month === '' || $month === null) {
            return $this->today()->format('Y-m');
        }
        if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new HttpError(400, 'month im Format JJJJ-MM');
        }
        return $month;
    }

    private function budgetSummary(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        $month = $this->month($r);
        $categories = $this->rows(
            'SELECT c.id, c.name, c.monthly_limit_cents, COALESCE(SUM(e.amount_cents), 0) AS spent_cents
             FROM budget_categories c
             LEFT JOIN expenses e ON e.category_id = c.id AND substr(e.spent_on, 1, 7) = ?
             GROUP BY c.id ORDER BY c.name',
            [$month],
        );
        $totalLimit = 0;
        $totalSpent = 0;
        foreach ($categories as &$c) {
            $limit = (int) $c['monthly_limit_cents'];
            $c['spent_cents'] = (int) $c['spent_cents'];
            $c['ratio'] = $limit ? round($c['spent_cents'] / $limit, 3) : 0;
            $c['warning'] = $c['ratio'] >= 0.8;
            $totalLimit += $limit;
            $totalSpent += $c['spent_cents'];
        }
        unset($c);
        return Response::json([
            'month' => $month, 'categories' => $categories,
            'total_limit_cents' => $totalLimit, 'total_spent_cents' => $totalSpent,
        ]);
    }

    private function listExpenses(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json($this->rows(
            'SELECT e.*, c.name AS category FROM expenses e JOIN budget_categories c ON c.id = e.category_id
             WHERE substr(e.spent_on, 1, 7) = ? ORDER BY e.spent_on DESC, e.id DESC',
            [$this->month($r)],
        ));
    }

    private function addExpense(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $body = $r->json();
        $category = $body['category_id'] ?? null;
        $amount = $body['amount_cents'] ?? null;
        if (filter_var($category, FILTER_VALIDATE_INT) === false || filter_var($amount, FILTER_VALIDATE_INT) === false) {
            throw new HttpError(400, 'category_id und amount_cents (ganze Zahl in Cent) nötig');
        }
        $categoryId = (int) $category;
        $amountCents = (int) $amount;
        if ($amountCents === 0) {
            throw new HttpError(400, 'Betrag darf nicht 0 sein');
        }
        if (!$this->rows('SELECT 1 FROM budget_categories WHERE id = ?', [$categoryId])) {
            throw new HttpError(400, 'Unbekannte Kategorie');
        }
        $spentOn = $this->str($body['spent_on'] ?? '') ?: $this->today()->format('Y-m-d');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $spentOn);
        if ($parsed === false || $parsed->format('Y-m-d') !== $spentOn) {
            throw new HttpError(400, 'spent_on im Format JJJJ-MM-TT');
        }
        $this->pdo->prepare('INSERT INTO expenses (category_id, amount_cents, description, spent_on, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$categoryId, $amountCents, mb_substr($this->str($body['description'] ?? ''), 0, 200), $spentOn, $profile['id']]);
        return Response::json($this->rows('SELECT * FROM expenses WHERE id = ?', [(int) $this->pdo->lastInsertId()])[0], 201);
    }

    private function addCategory(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        $body = $r->json();
        $name = $this->str($body['name'] ?? '');
        $limit = filter_var($body['monthly_limit_cents'] ?? 0, FILTER_VALIDATE_INT);
        if ($limit === false) {
            throw new HttpError(400, 'monthly_limit_cents muss eine ganze Zahl sein');
        }
        if ($name === '' || $limit < 0) {
            throw new HttpError(400, 'name und ein Limit >= 0 nötig');
        }
        try {
            $this->pdo->prepare('INSERT INTO budget_categories (name, monthly_limit_cents) VALUES (?, ?)')->execute([$name, $limit]);
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'UNIQUE')) {
                throw new HttpError(409, 'Kategorie gibt es schon');
            }
            throw $e;
        }
        return Response::json(['id' => (int) $this->pdo->lastInsertId(), 'name' => $name, 'monthly_limit_cents' => $limit], 201);
    }

    // --- Backup -----------------------------------------------------------------------

    private function backup(Auth $auth): Response
    {
        $auth->requireBackupToken();
        $file = tempnam(sys_get_temp_dir(), 'fd-backup-');
        @unlink($file);   // VACUUM INTO verlangt eine noch nicht vorhandene Datei
        // Konsistente Kopie der laufenden Datenbank, auch während gerade geschrieben wird.
        $this->pdo->prepare('VACUUM INTO ?')->execute([$file]);
        $response = new Response(200);
        $response->headers['Content-Type'] = 'application/vnd.sqlite3';
        $response->headers['Content-Disposition'] = 'attachment; filename="familiendashboard-' . $this->today()->format('Y-m-d') . '.db"';
        $response->body = (string) file_get_contents($file);
        unlink($file);
        return $response;
    }
}
