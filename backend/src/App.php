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
    /** @var callable|null Versand der Push-Nachrichten (Tests ersetzen ihn) */
    private $pushTransport;
    private ?Request $request = null;
    /** @var callable|null Zertifikat laden (Tests) */
    private $alexaFetch = null;
    /** @var \Closure|null Anfragen an Google (Tests ersetzen sie) */
    private ?\Closure $googleHttp = null;
    /** @var (\Closure(): PayslipInbox)|null Lohn-Postfach (Tests ersetzen es) */
    public ?\Closure $payslipInboxFactory = null;
    /** @var callable|null Termin-Postfach öffnen (Tests ersetzen es) */
    private $mailboxFactory = null;
    /** @var \Closure|null Speisepläne laden (Tests ersetzen es) */
    public ?\Closure $kitaHttp = null;
    /** @var \Closure|null Anfragen an Cookidoo (Tests ersetzen sie) */
    public ?\Closure $cookidooHttp = null;
    /** @var \Closure|null Anfragen an den Storage Share (Tests ersetzen sie) */
    public ?\Closure $shareHttp = null;
    /** @var \Closure|null Anfragen an die KI (Tests ersetzen sie) */
    public ?\Closure $copilotHttp = null;

    /** Werte wie in public/calendar.js (CALENDAR_VIEWS, leer = automatisch) und public/ui.js (setTheme) */
    private const DEVICE_SETTINGS = [
        'kalender' => ['', 'list', 'day', 'days', 'weekhours', 'week', 'month', 'monthday', 'compact', 'birthdays'],
        'design' => ['dark', 'light'],
    ];
    private const KID_QUESTIONS_PER_DAY = 40;        // Copilot je Kind, gegen Dauertippen
    private const KID_LOG_SECONDS = 7 * 86400;
    private const MAX_ICS_BYTES = 200_000;
    private const MAX_ICS_EVENTS = 50;
    /** So weit reicht der Kalender vor und zurück: 10 Jahre bis zum Jahresende (YEARS in public/calendar.js) */
    private const CALENDAR_REACH_DAYS = 4100;

    public function __construct(
        public readonly Config $config,
        ?callable $clock = null,
        ?callable $calendarFactory = null,
        ?callable $pushTransport = null,
        ?callable $alexaFetch = null,
        ?callable $googleHttp = null,
        ?callable $mailboxFactory = null,
    ) {
        $this->alexaFetch = $alexaFetch;
        $this->googleHttp = $googleHttp ? \Closure::fromCallable($googleHttp) : null;
        $this->mailboxFactory = $mailboxFactory;
        $this->pushTransport = $pushTransport;
        $this->pdo = Db::connect($config->dbPath);
        Db::init($this->pdo, $config->seedFile);
        $this->tz = new DateTimeZone($config->timezone);
        $this->clock = $clock ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->calendarFactory = $calendarFactory ? \Closure::fromCallable($calendarFactory) : null;
    }

    public function handle(Request $request): Response
    {
        $auth = new Auth($this->pdo, $this->config, $request, ($this->clock)());
        $this->request = $request;
        try {
            // DELETE ohne Inhalt: fremde Seiten können DELETE nie ohne Rückfrage des Browsers (CORS-Preflight) senden,
            // und manche Server (Strato) reichen bei leerem Inhalt den Content-Type nicht weiter.
            if (!in_array($request->method, ['GET', 'HEAD', 'DELETE'], true)
                && !str_starts_with(strtolower($request->header('content-type')), 'application/json')
                && !(preg_match('#^/budget/expenses/\d+/receipt$#', $request->path)
                    && preg_match('#^(image/(jpeg|png|webp)|application/pdf)$#', strtolower(trim(explode(';', $request->header('content-type'))[0]))))
                && !($request->path === '/copilot/files'
                    && in_array(strtolower(trim(explode(';', $request->header('content-type'))[0])), ['image/jpeg', 'application/pdf'], true))
                && !($request->path === '/planning/payslips'
                    && strtolower(trim(explode(';', $request->header('content-type'))[0])) === 'application/pdf')) {
                // Schutz gegen fremde Formulare (CSRF): die App schickt immer JSON, nur Belege, Verdienstnachweise und Anhänge für den Copilot als Bild oder PDF.
                // Beides können fremde Seiten nicht ohne Rückfrage des Browsers (CORS-Preflight) senden.
                throw new HttpError(415, 'Content-Type application/json erwartet');
            }
            if (!in_array($request->path, ['/reminders/tick', '/timers'], true)) {
                $this->checkReminders();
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
            ['GET', '#^/app-icon/(180|192|512)$#', fn ($m) => $this->appIcon($auth, (int) $m[1], (string) ($r->query['k'] ?? ''))],
            ['GET', '#^/app-manifest$#', fn () => $this->appManifest($auth, (string) ($r->query['k'] ?? ''))],
            // Anmeldung
            ['POST', '#^/auth/login$#', fn () => $this->login($r, $auth)],
            ['POST', '#^/auth/logout$#', fn () => $this->logout($auth)],
            ['GET', '#^/auth/me$#', fn () => Response::json(($me = $auth->me()) + ['app_icon_key' => $this->appIconKey()] + $this->forProfile($me['profile'] ?? null))],
            ['PUT', '#^/device-settings$#', fn () => $this->saveDeviceSetting($auth, $r->json())],
            ['POST', '#^/auth/profile$#', fn () => $this->chooseProfile($r, $auth)],
            ['DELETE', '#^/auth/profile$#', fn () => $this->clearProfile($auth)],
            ['POST', '#^/auth/lock$#', fn () => $this->lock($auth)],
            ['POST', '#^/auth/kitchen$#', fn () => $this->startKitchen($r, $auth)],
            ['DELETE', '#^/auth/kitchen$#', fn () => $this->stopKitchen($auth)],
            ['POST', '#^/auth/passkey/register-options$#', fn () => $this->passkeyRegisterOptions($r, $auth)],
            ['POST', '#^/auth/passkey/register$#', fn () => $this->passkeyRegister($r, $auth)],
            ['POST', '#^/auth/passkey/options$#', fn () => $this->passkeyOptions($r, $auth)],
            ['POST', '#^/auth/passkey/login$#', fn () => $this->passkeyLogin($r, $auth)],
            ['GET', '#^/auth/passkeys$#', fn () => Response::json((new Passkeys($this->pdo, $r))->list((int) $auth->requireParent()['id']))],
            ['DELETE', '#^/auth/passkeys/(?<id>\d+)$#', fn (array $a) => $this->passkeyDelete($r, $auth, (int) $a['id'])],
            // Daten
            ['GET', '#^/profiles$#', fn () => $this->listProfiles($auth)],
            ['GET', '#^/profiles/(?<id>\d+)/photo$#', fn (array $a) => $this->profilePhoto($auth, (int) $a['id'])],
            ['GET', '#^/calendar$#', fn () => $this->calendar($r, $auth)],
            ['POST', '#^/calendar/events$#', fn () => $this->addEvent($r, $auth)],
            ['POST', '#^/calendar/ics$#', fn () => $this->readIcs($r, $auth)],
            ['PATCH', '#^/calendar/events/app-(?<id>\d+)$#', fn (array $a) => $this->updateEvent($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/calendar/events/app-(?<id>\d+)$#', fn (array $a) => $this->deleteEvent($auth, (int) $a['id'])],
            ['PATCH', '#^/calendar/events/g-(?<id>[A-Za-z0-9_]{1,1024})$#', fn (array $a) => $this->updateGoogleEvent($r, $auth, $a['id'])],
            ['DELETE', '#^/calendar/events/g-(?<id>[A-Za-z0-9_]{1,1024})$#', fn (array $a) => $this->deleteGoogleEvent($r, $auth, $a['id'])],
            // Handy-Widget (Android): koppeln, gekoppelte Geräte, Wochenübersicht
            ['GET', '#^/widget/tokens$#', fn () => $this->listWidgetTokens($auth)],
            ['POST', '#^/widget/tokens$#', fn () => $this->addWidgetToken($r, $auth)],
            ['DELETE', '#^/widget/tokens/(?<id>\d+)$#', fn (array $a) => $this->deleteWidgetToken($auth, (int) $a['id'])],
            ['GET', '#^/widget/week$#', fn () => $this->widgetWeek($r, $auth)],
            ['GET', '#^/homeoffice$#', fn () => $this->listHomeoffice($r, $auth)],
            ['PUT', '#^/homeoffice$#', fn () => $this->setHomeoffice($r, $auth)],
            ['GET', '#^/birthdays$#', fn () => $this->listBirthdays($auth)],
            ['POST', '#^/birthdays$#', fn () => $this->addBirthday($r, $auth)],
            ['PATCH', '#^/birthdays/(?<id>\d+)$#', fn (array $a) => $this->updateBirthday($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/birthdays/(?<id>\d+)$#', fn (array $a) => $this->deleteBirthday($auth, (int) $a['id'])],
            ['PUT', '#^/calendar/(?<id>[^/]+)/note$#', fn (array $a) => $this->saveEventNote($r, $auth, $a['id'])],
            // Push-Erinnerung vor einem Termin (für den angemeldeten Elternteil)
            ['PUT', '#^/calendar/(?<id>[^/]+)/reminder$#', fn (array $a) => $this->saveReminder($r, $auth, $a['id'])],
            ['GET', '#^/reminders/tick$#', fn () => Response::json(['sent' => $this->checkReminders(true)])],
            // Morgen-Briefing: Termine von heute, Einstellung je Elternteil, sofort aufs eigene Handy schicken
            ['GET', '#^/briefing$#', fn () => $this->showBriefing($auth)],
            ['GET', '#^/briefing/settings$#', fn () => Response::json($this->briefing()->settings((int) $auth->requireParent()['id']))],
            ['PUT', '#^/briefing/settings$#', fn () => $this->saveBriefing($r, $auth)],
            ['POST', '#^/briefing/send$#', fn () => $this->sendBriefing($auth)],
            ['GET', '#^/reminders/(?<id>[^/]+)$#', fn (array $a) => $this->showReminder($auth, rawurldecode($a['id']))],
            // Einkaufsliste (Kurzform für die Liste mit kind "shopping", z. B. für Alexa)
            ['GET', '#^/shopping$#', fn () => $this->listShopping($auth)],
            ['POST', '#^/shopping$#', fn () => $this->addShopping($r, $auth)],
            ['DELETE', '#^/shopping/done$#', fn () => $this->clearDoneShopping($auth)],
            ['PATCH', '#^/shopping/(?<id>\d+)$#', fn (array $a) => $this->updateShopping($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/shopping/(?<id>\d+)$#', fn (array $a) => $this->deleteShopping($auth, (int) $a['id'])],
            // Eigene Listen (Packlisten usw.) und Vorlagen
            ['GET', '#^/lists$#', fn () => $this->withLists($auth, fn (Lists $l) => $l->all())],
            ['POST', '#^/lists$#', fn () => $this->withLists($auth, fn (Lists $l, string $by) => $l->create($r->json(), $by), 201)],
            ['GET', '#^/lists/(?<id>\d+)$#', fn (array $a) => $this->withLists($auth, fn (Lists $l) => $l->get((int) $a['id']))],
            ['PATCH', '#^/lists/(?<id>\d+)$#', fn (array $a) => $this->withLists($auth, fn (Lists $l) => $l->update((int) $a['id'], $r->json()))],
            ['DELETE', '#^/lists/(?<id>\d+)$#', fn (array $a) => $this->withLists($auth, function (Lists $l) use ($a) {
                $l->delete((int) $a['id']);
                return ['deleted' => (int) $a['id']];
            })],
            ['POST', '#^/lists/(?<id>\d+)/reset$#', fn (array $a) => $this->withLists($auth, fn (Lists $l) => $l->reset((int) $a['id']))],
            ['POST', '#^/lists/(?<id>\d+)/items$#', fn (array $a) => $this->withLists($auth,
                fn (Lists $l, string $by) => $l->addItem((int) $a['id'], $r->json(), $by), 201)],
            ['DELETE', '#^/lists/(?<id>\d+)/items/done$#', fn (array $a) => $this->withLists($auth,
                fn (Lists $l) => ['deleted' => $l->clearDone((int) $a['id'])])],
            ['PATCH', '#^/lists/(?<id>\d+)/items/(?<item>\d+)$#', fn (array $a) => $this->withLists($auth,
                fn (Lists $l) => $l->updateItem((int) $a['id'], (int) $a['item'], $r->json()))],
            ['DELETE', '#^/lists/(?<id>\d+)/items/(?<item>\d+)$#', fn (array $a) => $this->withLists($auth, function (Lists $l) use ($a) {
                $l->deleteItem((int) $a['id'], (int) $a['item']);
                return ['deleted' => (int) $a['item']];
            })],
            ['GET', '#^/budget$#', fn () => $this->budgetSummary($r, $auth)],
            ['GET', '#^/budget/expenses$#', fn () => $this->listExpenses($r, $auth)],
            ['POST', '#^/budget/expenses$#', fn () => $this->addExpense($r, $auth)],
            ['POST', '#^/budget/expenses/(?<id>\d+)/receipt$#', fn (array $a) => $this->uploadReceipt($r, $auth, (int) $a['id'])],
            ['GET', '#^/receipts$#', fn () => $this->listReceipts($r, $auth)],
            ['GET', '#^/receipts/(?<id>\d+)/image$#', fn (array $a) => $this->receiptImage($auth, (int) $a['id'])],
            ['DELETE', '#^/receipts/(?<id>\d+)$#', fn (array $a) => $this->deleteReceipt($auth, (int) $a['id'])],
            ['PATCH', '#^/budget/expenses/(?<id>\d+)$#', fn (array $a) => $this->updateExpense($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/budget/expenses/(?<id>\d+)$#', fn (array $a) => $this->deleteExpense($auth, (int) $a['id'])],
            // Kontoauszug (PDF wird im Browser gelesen): Buchungen prüfen, dann als Ausgaben übernehmen
            ['POST', '#^/budget/statement/check$#', fn () => $this->statementCheck($r, $auth)],
            ['POST', '#^/budget/statement/import$#', fn () => $this->statementImport($r, $auth)],
            ['POST', '#^/budget/categories$#', fn () => $this->addCategory($r, $auth)],
            ['GET', '#^/budget/categories$#', fn () => $this->listCategories($auth)],
            ['PATCH', '#^/budget/categories/(?<id>\d+)$#', fn (array $a) => $this->updateCategory($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/budget/categories/(?<id>\d+)$#', fn (array $a) => $this->deleteCategory($r, $auth, (int) $a['id'])],
            // Budgetplanung (nur Eltern): Posten, Gehalt, Simulation, Kredite
            ['GET', '#^/planning$#', fn () => $this->withPlanning($auth, function (Planning $p) use ($r) {
                $this->ensurePlanExports();   // abgeschlossene Monate als Excel ablegen (kein Cron auf Strato Basic)
                $p->spread = ($r->query['spread'] ?? '') === '1';
                return $p->overview($this->year($r));
            })],
            ['GET', '#^/planning/exports$#', fn () => $this->withPlanning($auth, function () use ($r) {
                $year = is_numeric($r->query['year'] ?? null) ? (int) $r->query['year'] : null;
                return ['exports' => $this->planExport()->list($year)] + ($year ? ['year' => $this->planExport()->yearState($year)] : []);
            })],
            // Jahresabschluss: nur auf Bestätigung der Eltern
            ['POST', '#^/planning/exports$#', fn () => $this->withPlanning($auth, fn () => $this->planExport()->confirmYear((int) ($r->json()['year'] ?? 0)), 201)],
            ['POST', '#^/planning/exports/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => $this->planExport()->refresh((int) $a['id']))],
            ['GET', '#^/planning/exports/(?<id>\d+)/file$#', fn (array $a) => $this->planExportFile($auth, (int) $a['id'], false)],
            ['GET', '#^/planning/categories$#', fn () => $this->withPlanning($auth, fn (Planning $p) => ['categories' => $p->categories()])],
            ['POST', '#^/planning/categories$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveCategory($r->json()), 201)],
            ['PATCH', '#^/planning/categories/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $p->saveCategory($r->json(), (int) $a['id']))],
            ['DELETE', '#^/planning/categories/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth,
                fn (Planning $p) => $p->deleteCategory((int) $a['id'], is_string($r->query['move_to'] ?? null) ? $r->query['move_to'] : null))],
            ['PUT', '#^/planning/work/(?<pid>\d+)/(?<year>20\d{2})$#', fn (array $a) => $this->withPlanning($auth,
                fn () => (new WorkTax($this->pdo))->saveSettings((int) $a['pid'], (int) $a['year'], $r->json()))],
            ['PUT', '#^/planning/tax-year/(?<year>20\d{2})$#', fn (array $a) => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->saveJoint((int) $a['year'], $r->json()))],
            ['POST', '#^/planning/tax-extras$#', fn () => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->saveExtra($r->json()), 201)],
            ['PATCH', '#^/planning/tax-extras/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->saveExtra($r->json(), (int) $a['id']))],
            ['DELETE', '#^/planning/tax-extras/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->deleteExtra((int) $a['id']))],
            ['POST', '#^/planning/trips$#', fn () => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->saveTrip($r->json()), 201)],
            ['PATCH', '#^/planning/trips/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->saveTrip($r->json(), (int) $a['id']))],
            ['DELETE', '#^/planning/trips/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => (new WorkTax($this->pdo))->deleteTrip((int) $a['id']))],
            ['PUT', '#^/planning/tax-part$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveTaxPart($r->json()))],
            ['PUT', '#^/planning/health/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => (new Health($this->pdo))->saveInvoice((int) $a['id'], $r->json()))],
            ['PUT', '#^/planning/health/insurance/(?<pid>\d+)/(?<year>20\d{2})$#', fn (array $a) => $this->withPlanning($auth,
                fn () => (new Health($this->pdo))->saveInsurance((int) $a['pid'], (int) $a['year'], $r->json()))],
            ['PUT', '#^/planning/tax$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveTaxKind($r->json()))],
            ['POST', '#^/planning/items$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveItem($r->json()), 201)],
            ['PATCH', '#^/planning/items/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $p->saveItem($r->json(), (int) $a['id']))],
            ['DELETE', '#^/planning/items/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $this->deleted($p, 'plan_items', (int) $a['id']))],
            ['POST', '#^/planning/items/(?<id>\d+)/changes$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $p->saveChange((int) $a['id'], $r->json()), 201)],
            ['DELETE', '#^/planning/items/(?<id>\d+)/changes/(?<cid>\d+)$#', fn (array $a) => $this->withPlanning($auth,
                fn (Planning $p) => $p->deleteChange((int) $a['id'], (int) $a['cid']))],
            ['PUT', '#^/planning/salaries/(?<profile>\d+)/(?<month>\d{4}-\d{2})$#', fn (array $a) => $this->withPlanning($auth,
                fn (Planning $p) => $p->saveSalary((int) $a['profile'], $a['month'], $r->json()))],
            ['DELETE', '#^/planning/salaries/(?<profile>\d+)/(?<month>\d{4}-\d{2})$#', fn (array $a) => $this->withPlanning($auth, function (Planning $p) use ($a) {
                $p->deleteSalary((int) $a['profile'], $a['month']);
                return ['deleted' => $a['month']];
            })],
            ['POST', '#^/planning/scenarios$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveScenario($r->json()), 201)],
            ['PATCH', '#^/planning/scenarios/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $p->saveScenario($r->json(), (int) $a['id']))],
            ['DELETE', '#^/planning/scenarios/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $this->deleted($p, 'salary_scenarios', (int) $a['id']))],
            ['POST', '#^/planning/extra$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveExtra($r->json()), 201)],
            ['PATCH', '#^/planning/extra/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $p->saveExtra($r->json(), (int) $a['id']))],
            ['DELETE', '#^/planning/extra/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $this->deleted($p, 'extra_income', (int) $a['id']))],
            ['GET', '#^/planning/payslips$#', fn () => $this->withPlanning($auth, fn () => $this->listPayslips($r))],
            ['POST', '#^/planning/payslips$#', fn () => $this->withPlanning($auth, fn () => $this->uploadPayslip($r), 201)],
            ['POST', '#^/planning/payslips/mail$#', fn () => $this->withPlanning($auth, fn () => $this->fetchPayslipMail(($r->query['auto'] ?? '') === '1'))],
            ['GET', '#^/planning/payslips/(?<id>\d+)/file$#', fn (array $a) => $this->payslipFile($auth, (int) $a['id'])],
            ['PATCH', '#^/planning/payslips/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn () => $this->payslips()->assign((int) $a['id'], $r->json()))],
            ['DELETE', '#^/planning/payslips/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, function () use ($a) {
                $this->payslips()->delete((int) $a['id']);
                return ['deleted' => (int) $a['id']];
            })],
            ['POST', '#^/planning/loans$#', fn () => $this->withPlanning($auth, fn (Planning $p) => $p->saveLoan($r->json()), 201)],
            ['PATCH', '#^/planning/loans/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $p->saveLoan($r->json(), (int) $a['id']))],
            ['PUT', '#^/planning/loans/(?<id>\d+)/payments/(?<ym>\d{4}-\d{2})$#', fn (array $a) => $this->withPlanning($auth,
                fn (Planning $p) => $p->saveLoanPayment((int) $a['id'], $a['ym'], $r->json()['cents'] ?? null))],
            ['POST', '#^/planning/loans/(?<id>\d+)/balance$#', fn (array $a) => $this->withPlanning($auth,
                fn (Planning $p) => $p->saveLoanBalance((int) $a['id'], $r->json()))],
            ['PUT', '#^/planning/loans/(?<id>\d+)/settled/(?<ym>\d{4}-\d{2})$#', fn (array $a) => $this->withPlanning($auth,
                fn (Planning $p) => $p->saveLoanSettled((int) $a['id'], $a['ym'], (bool) ($r->json()['settled'] ?? false)))],
            ['DELETE', '#^/planning/loans/(?<id>\d+)$#', fn (array $a) => $this->withPlanning($auth, fn (Planning $p) => $this->deleted($p, 'loans', (int) $a['id']))],
            // Was wir einkaufen (aus den Kassenbons): Vorschläge für Einkaufsliste und Kinder-Wünsche
            ['POST', '#^/purchases$#', fn () => $this->importPurchases($r, $auth)],
            ['GET', '#^/purchases/stats$#', fn () => $this->purchaseStats($auth)],
            ['GET', '#^/purchases/suggestions$#', fn () => $this->purchaseSuggestions($auth)],
            ['GET', '#^/purchases/kid-favorites$#', fn () => $this->kidFavorites($auth)],
            // Was wir gern kochen (Cookidoo): Essenswünsche der Kinder und Vorschläge im Essensplan
            ['GET', '#^/recipes$#', fn () => $this->recipeStats($auth)],
            ['GET', '#^/recipes/kid-favorites$#', fn () => $this->recipeKidFavorites($auth)],
            ['GET', '#^/recipes/suggestions$#', fn () => $this->recipeSuggestions($r, $auth)],
            ['GET', '#^/recipes/(?<id>r\d{1,9})/photo$#', fn (array $a) => $this->recipePhoto($auth, $a['id'])],
            // Küchen-Timer: das Display fragt alle paar Sekunden nach (enabled = Alexa ist eingerichtet, sonst fragt es seltener)
            ['GET', '#^/timers$#', function () use ($auth) {
                $auth->requireListAccess();
                return Response::json(['enabled' => $this->config->alexaSkillId !== '', 'timers' => $this->timers()->all()]);
            }],
            ['DELETE', '#^/timers/(?<id>\d+)$#', function (array $a) use ($auth) {
                $auth->requireListAccess();
                $this->timers()->delete((int) $a['id']);
                return Response::json(['ok' => true]);
            }],
            // Copilot (nur Eltern am eigenen Gerät): Gespräch, nächster Schritt, Vorschlag bestätigen, Monatslimit
            ['GET', '#^/copilot$#', fn () => $this->copilot($auth)],
            ['POST', '#^/copilot$#', fn () => $this->copilot($auth, fn (Copilot $c, array $p) => $c->ask((int) $p['id'], $p['name'], $r->json()['text'] ?? null, $r->json()['files'] ?? []))],
            ['POST', '#^/copilot/files$#', function () use ($auth, $r) {
                $file = null;
                $this->copilot($auth, function (Copilot $c, array $p, CopilotFiles $files) use ($r, &$file) { $file = $files->add((string) ($r->query['name'] ?? ''), $r->body); });
                return Response::json($file, 201);
            }],
            ['DELETE', '#^/copilot$#', fn () => $this->copilot($auth, fn (Copilot $c, array $p) => $c->reset((int) $p['id']))],
            ['POST', '#^/copilot/step$#', fn () => $this->copilot($auth, fn (Copilot $c, array $p) => $c->step((int) $p['id']))],
            ['POST', '#^/copilot/actions/(?<id>\d+)$#', fn (array $a) => $this->copilot($auth,
                fn (Copilot $c, array $p) => $c->decide((int) $p['id'], (int) $a['id'], ($r->json()['save'] ?? null) === true))],
            ['PUT', '#^/copilot/limit$#', fn () => $this->copilot($auth, fn (Copilot $c) => $c->setLimit($r->json()['cents'] ?? null))],
            // Copilot am Kindertablet: nur Kalender und Wünsche; Schalter und Nachlesen für die Eltern
            ['POST', '#^/copilot/kind$#', fn () => $this->kidCopilot($auth, fn (Copilot $c, array $p) => $this->askAsKid($c, $p, $r->json()['text'] ?? null))],
            ['GET', '#^/copilot/kind$#', fn () => $this->kidCopilot($auth)],
            ['POST', '#^/copilot/kind/step$#', fn () => $this->kidCopilot($auth, fn (Copilot $c, array $p) => $c->step((int) $p['id']))],
            ['POST', '#^/copilot/kind/actions/(?<id>\d+)$#', fn (array $a) => $this->kidCopilot($auth,
                fn (Copilot $c, array $p) => $c->decide((int) $p['id'], (int) $a['id'], ($r->json()['save'] ?? null) === true))],
            ['GET', '#^/copilot/kinder$#', fn () => $this->kidCopilotSettings($auth)],
            ['PUT', '#^/copilot/kinder$#', fn () => $this->kidCopilotSettings($auth, $r->json()['on'] ?? null, true)],
            // Alexa-Skill (prüft selbst, dass die Anfrage von Amazon kommt)
            ['POST', '#^/alexa$#', fn () => $this->alexa($r)],
            // Arbeitstermine aus Outlook (Termin-Postfach)
            ['GET', '#^/termin-postfach$#', fn () => $this->mailboxStatus($auth)],
            ['POST', '#^/termin-postfach/abrufen$#', fn () => $this->mailboxCheckNow($auth)],
            // Essensplan
            ['GET', '#^/meals$#', fn () => $this->listMeals($r, $auth)],
            ['POST', '#^/meals$#', fn () => Response::json($this->meals()->create($r->json(), $auth->requireListAccess()), 201)],
            ['PATCH', '#^/meals/(?<id>\d+)$#', fn (array $a) => $this->changeMeal($auth, fn (Meals $m) => $m->update((int) $a['id'], $r->json()))],
            ['DELETE', '#^/meals/(?<id>\d+)$#', fn (array $a) => $this->changeMeal($auth, function (Meals $m) use ($a) {
                $m->delete((int) $a['id']);
                return ['deleted' => (int) $a['id']];
            })],
            // KiTa-Speiseplan
            ['GET', '#^/cookidoo$#', fn () => $this->cookidooStatus($auth)],
            ['POST', '#^/cookidoo/sync$#', fn () => $this->cookidooStatus($auth, sync: true)],
            ['GET', '#^/kita$#', fn () => $this->kitaPlan($r, $auth)],
            ['POST', '#^/kita/check$#', fn () => $this->withKita($auth, function (Kita $k) {
                $k->refresh(true);
                return ['children' => $k->sources()];
            })],
            ['PUT', '#^/kita/children/(?<id>\d+)$#', fn (array $a) => $this->saveKitaUrl($r, $auth, (int) $a['id'])],
            ['GET', '#^/kita/files/(?<id>\d+)$#', fn (array $a) => $this->kitaFile($auth, (int) $a['id'])],
            ['POST', '#^/kita/files/(?<id>\d+)/plan$#', fn (array $a) => $this->withKita($auth, fn (Kita $k) => ['days' => $k->savePlan((int) $a['id'], $r->json())])],
            // Wünsche der Kinder
            ['GET', '#^/wishes/settings$#', fn () => $this->wishSettings($auth)],
            ['PATCH', '#^/wishes/settings$#', fn () => $this->saveWishSettings($r, $auth)],
            ['GET', '#^/wishes$#', fn () => $this->listWishes($r, $auth)],
            ['POST', '#^/wishes$#', fn () => $this->addWish($r, $auth)],
            ['PATCH', '#^/wishes/(?<id>\d+)$#', fn (array $a) => $this->decideWish($r, $auth, (int) $a['id'])],
            ['DELETE', '#^/wishes/(?<id>\d+)$#', fn (array $a) => $this->deleteWish($auth, (int) $a['id'])],
            // Push-Mitteilungen aufs Eltern-Handy
            ['GET', '#^/push/key$#', fn () => $this->pushKey($auth)],
            ['POST', '#^/push/subscribe$#', fn () => $this->pushSubscribe($r, $auth)],
            ['POST', '#^/push/unsubscribe$#', fn () => $this->pushUnsubscribe($r, $auth)],
            ['POST', '#^/push/status$#', fn () => $this->pushStatus($r, $auth)],
            ['POST', '#^/push/test$#', fn () => $this->pushTest($auth)],
            // Backup (vom Raspberry Pi abgeholt, siehe deploy/pi-backup.sh)
            ['GET', '#^/admin/backup$#', fn () => $this->backup($auth)],
            ['GET', '#^/admin/receipts$#', fn () => $this->backupReceipts($auth)],
            ['GET', '#^/admin/receipts/(?<id>\d+)$#', fn (array $a) => $this->backupReceiptFile($auth, (int) $a['id'])],
            ['GET', '#^/admin/payslips$#', fn () => $this->backupPayslips($auth)],
            ['GET', '#^/admin/payslips/(?<id>\d+)$#', fn (array $a) => $this->backupPayslipFile($auth, (int) $a['id'])],
            ['GET', '#^/admin/payslip-mail$#', fn () => $this->nightlyPayslipMail($auth)],
            ['POST', '#^/admin/archive$#', fn () => $this->releaseArchived($r, $auth)],
            ['GET', '#^/admin/plan-exports$#', fn () => $this->backupPlanExports($auth)],
            ['GET', '#^/admin/plan-exports/(?<id>\d+)$#', fn (array $a) => $this->planExportFile($auth, (int) $a['id'], true)],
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
        return Response::json(['profile' => $profile, 'parent_unlocked' => $profile['role'] === 'parent'] + $this->forProfile($profile));
    }

    // --- Fingerabdruck/Face ID (Passkeys) ------------------------------------------------

    /** Einrichten nur am eigenen Handy: Eltern mit PIN entsperrt, kein Küchen-Display. */
    private function passkeyParent(Auth $auth): array
    {
        $profile = $auth->requireParent();
        if ($auth->isKitchen()) {
            throw new HttpError(409, 'Am Küchen-Display bleibt die PIN');
        }
        return $profile;
    }

    private function passkeyRegisterOptions(Request $r, Auth $auth): Response
    {
        $profile = $this->passkeyParent($auth);
        return Response::json((new Passkeys($this->pdo, $r))->registerOptions($auth->requireDevice(), $profile));
    }

    private function passkeyRegister(Request $r, Auth $auth): Response
    {
        $profile = $this->passkeyParent($auth);
        return Response::json((new Passkeys($this->pdo, $r))->register($auth->requireDevice(), $profile, $r->json()), 201);
    }

    private function passkeyOptions(Request $r, Auth $auth): Response
    {
        $session = $auth->requireDevice();
        if ((int) $session['kitchen']) {
            throw new HttpError(409, 'Am Küchen-Display bleibt die PIN');
        }
        $profile = $auth->parentProfile((int) ($r->json()['profile_id'] ?? 0));
        return Response::json((new Passkeys($this->pdo, $r))->loginOptions($session, (int) $profile['id']));
    }

    private function passkeyLogin(Request $r, Auth $auth): Response
    {
        $session = $auth->requireDevice();
        $body = $r->json();
        $profile = $auth->parentProfile((int) ($body['profile_id'] ?? 0));
        (new Passkeys($this->pdo, $r))->verify($session, (int) $profile['id'], $body);
        $public = $auth->enterWithPasskey($session, $profile, (bool) ($body['remember'] ?? false));
        return Response::json(['profile' => $public, 'parent_unlocked' => true] + $this->forProfile($public));
    }

    private function passkeyDelete(Request $r, Auth $auth, int $id): Response
    {
        $profile = $auth->requireParent();
        (new Passkeys($this->pdo, $r))->delete((int) $profile['id'], $id);
        return Response::json(['deleted' => $id]);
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

    private function startKitchen(Request $r, Auth $auth): Response
    {
        $body = $r->json();
        if (!isset($body['profile_id']) || !is_numeric($body['profile_id'])) {
            throw new HttpError(400, 'profile_id fehlt');
        }
        $auth->startKitchen((int) $body['profile_id'], (string) ($body['pin'] ?? ''));
        return Response::json($auth->me());
    }

    private function stopKitchen(Auth $auth): Response
    {
        $auth->stopKitchen();
        return Response::json($auth->me());
    }

    // --- Allgemein ------------------------------------------------------------------

    private function listProfiles(Auth $auth): Response
    {
        $auth->requireDevice();
        $rows = $this->rows('SELECT * FROM profiles ORDER BY role DESC, id');
        return Response::json(array_map([Auth::class, 'publicProfile'], $rows));
    }

    /**
     * App-Symbol: angemeldete Geräte bekommen das private Familien-Symbol (data/app-symbol/icon-GRÖSSE.png),
     * alle anderen das allgemeine Haus. Weil Android das Symbol beim Installieren ohne Anmelde-Cookie lädt,
     * bekommen angemeldete Geräte über /auth/me einen geheimen Schlüssel (app_icon_key) für Manifest und Symbol.
     */
    private function appIcon(Auth $auth, int $size, string $key): Response
    {
        $private = $this->appIconFile($size);
        $mine = $private !== null && (($key !== '' && hash_equals((string) $this->appIconKey(), $key)) || $auth->session() !== null);
        $public = dirname(__DIR__, 2) . '/public/icons/' . ($size === 180 ? 'apple-touch-icon.png' : "icon-$size.png");
        $response = new Response(200, (string) file_get_contents($mine ? $private : $public));
        $response->headers['Content-Type'] = 'image/png';
        $response->headers['Cache-Control'] = $mine ? 'private, max-age=86400' : 'no-cache';
        $response->headers['Vary'] = 'Cookie';
        return $response;
    }

    private function appIconFile(int $size): ?string
    {
        $file = dirname($this->config->dbPath) . "/app-symbol/icon-$size.png";
        return is_file($file) ? $file : null;
    }

    /** Geheimer Schlüssel fürs eigene App-Symbol (null, solange keins hinterlegt ist). */
    private function appIconKey(): ?string
    {
        if ($this->appIconFile(512) === null) {
            return null;
        }
        $this->pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('app_icon_key', ?)")->execute([bin2hex(random_bytes(16))]);
        return (string) $this->rows("SELECT value FROM settings WHERE key = 'app_icon_key'")[0]['value'];
    }

    /**
     * Manifest der App. Angemeldete Geräte (Cookie oder gültiger Schlüssel) bekommen Symbol-Adressen mit Schlüssel,
     * damit Android sie beim Installieren und bei späteren Aktualisierungen auch ohne Cookie laden kann.
     */
    private function appManifest(Auth $auth, string $key): Response
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/public/manifest.webmanifest'), true);
        $own = $this->appIconKey();
        $valid = $own !== null && (($key !== '' && hash_equals($own, $key)) || $auth->session() !== null);
        $key = (string) $own;
        if ($valid) {
            foreach ($manifest['icons'] as &$icon) {
                $icon['src'] .= '?k=' . rawurlencode($key);
            }
            unset($icon);
        }
        $response = Response::json($manifest);
        $response->headers['Content-Type'] = 'application/manifest+json';
        $response->headers['Cache-Control'] = 'no-cache';
        $response->headers['Vary'] = 'Cookie';
        return $response;
    }

    /** Profilfoto, nur für angemeldete Geräte (Fotos der Kinder sind nie öffentlich). */
    private function profilePhoto(Auth $auth, int $id): Response
    {
        $auth->requireDevice();
        $row = $this->rows('SELECT photo FROM profiles WHERE id = ?', [$id])[0] ?? null;
        $file = $row && $row['photo'] ? $this->config->photoDir() . '/' . basename((string) $row['photo']) : '';
        if ($file === '' || !is_file($file)) {
            throw new HttpError(404, 'Kein Foto');
        }
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'];
        $type = $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($type === null) {
            throw new HttpError(404, 'Kein Foto');
        }
        $response = new Response(200, (string) file_get_contents($file));
        $response->headers['Content-Type'] = $type;
        $response->headers['Cache-Control'] = 'private, max-age=604800';
        // Ein SVG-Avatar darf nichts nachladen oder ausführen, auch wenn jemand die Adresse direkt öffnet.
        $response->headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; img-src data:";
        return $response;
    }

    // --- Kalender -------------------------------------------------------------------

    private function calendarSource(DateTimeImmutable $today): CalendarSource
    {
        if ($this->calendarFactory) {
            $external = ($this->calendarFactory)($today);
        } elseif ($google = $this->google()) {
            $external = $google;
        } else {
            $ids = fn (string $role) => array_map('intval', array_column(
                $this->rows('SELECT id FROM profiles WHERE role = ? ORDER BY id', [$role]), 'id'));
            $external = new DemoCalendar($this->tz, $ids('child'), $ids('parent'), $today);
        }
        return new MergedCalendar([$external, new AppCalendar($this->pdo, $this->tz)]);
    }

    /** Google-Kalender „Familie“, wenn eingerichtet (Kalender-ID in config.php und Schlüsseldatei vorhanden). */
    private function google(): ?GoogleCalendar
    {
        if ($this->config->googleCalendarId === '' || (!$this->googleHttp && !is_file($this->config->googleKey()))) {
            return null;
        }
        $people = [];
        foreach ($this->rows('SELECT id, name FROM profiles ORDER BY id') as $p) {
            $people[mb_strtolower(trim($p['name']))] = (int) $p['id'];
        }
        return new GoogleCalendar($this->config->googleCalendarId, $this->config->googleKey(),
            dirname($this->config->dbPath) . '/google-cache', $this->tz, $people, $this->googleHttp, $this->clock);
    }

    /** @return list<Event> Geburtstage, Google-/Beispiel- und App-Termine, nach Beginn sortiert */
    private function allEvents(DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $today): array
    {
        $events = array_merge($this->birthdays()->events($from, $to), $this->calendarSource($today)->events($from, $to));
        usort($events, fn (Event $a, Event $b) => $a->start <=> $b->start ?: $b->allDay <=> $a->allDay);
        return $events;
    }

    // --- Handy-Widget ------------------------------------------------------------

    private function listWidgetTokens(Auth $auth): Response
    {
        $profile = $auth->requireParent();
        return Response::json(array_map(fn (array $w) => [
            'id' => (int) $w['id'], 'name' => $w['name'], 'created_at' => (int) $w['created_at'] * 1000,
            'last_used_at' => $w['last_used_at'] === null ? null : (int) $w['last_used_at'] * 1000,
        ], $this->rows('SELECT * FROM widget_tokens WHERE profile_id = ? ORDER BY id', [$profile['id']])));
    }

    /** Neuer Schlüssel für ein Widget; nur in dieser Antwort im Klartext. */
    private function addWidgetToken(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $count = (int) $this->rows('SELECT COUNT(*) AS n FROM widget_tokens WHERE profile_id = ?', [$profile['id']])[0]['n'];
        if ($count >= 10) {
            throw new HttpError(400, 'Höchstens 10 Widgets je Person. Bitte zuerst ein altes entfernen.');
        }
        $name = mb_substr(trim($this->str($r->json()['name'] ?? '')) ?: 'Handy-Widget', 0, 40);
        $token = bin2hex(random_bytes(32));
        $now = ($this->clock)();
        $this->pdo->prepare('INSERT INTO widget_tokens (profile_id, token_hash, name, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$profile['id'], hash('sha256', $token), $name, $now]);
        return Response::json(['id' => (int) $this->pdo->lastInsertId(), 'name' => $name, 'token' => $token, 'created_at' => $now * 1000], 201);
    }

    private function deleteWidgetToken(Auth $auth, int $id): Response
    {
        $profile = $auth->requireParent();
        $stmt = $this->pdo->prepare('DELETE FROM widget_tokens WHERE id = ? AND profile_id = ?');
        $stmt->execute([$id, $profile['id']]);
        if ($stmt->rowCount() === 0) {
            throw new HttpError(404, 'Widget nicht gefunden');
        }
        return Response::json(['deleted' => $id]);
    }

    /**
     * Wochenübersicht fürs Handy-Widget: dieselben Termine wie im Eltern-Kalender,
     * je Tag mit fertigen deutschen Texten (das Widget rechnet nichts selbst).
     */
    private function widgetWeek(Request $r, Auth $auth): Response
    {
        $profile = $auth->widgetProfile();
        $raw = $r->query['days'] ?? '7';
        $days = is_string($raw) && preg_match('/^\d{1,2}$/', $raw) ? max(1, min(14, (int) $raw)) : 7;
        $today = $this->today();
        // from=JJJJ-MM-TT: andere Woche (Pfeile im Widget), sonst ab heute
        $from = $today;
        if (isset($r->query['from']) && $r->query['from'] !== '') {
            $raw = $r->query['from'];
            $parsed = is_string($raw) ? DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $this->tz) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $raw || abs((int) $today->diff($parsed)->format('%r%a')) > 400) {
                throw new HttpError(400, 'from im Format JJJJ-MM-TT, höchstens 400 Tage entfernt');
            }
            $from = $parsed;
        }
        $to = $from->modify("+$days day");
        $events = $this->allEvents($from, $to, $today);
        $names = [];
        foreach ($this->rows('SELECT id, name FROM profiles ORDER BY id') as $p) {
            $names[(int) $p['id']] = $p['name'];
        }
        $ho = [];
        foreach ($this->rows('SELECT day, profile_id FROM homeoffice WHERE day >= ? AND day < ? ORDER BY profile_id',
            [$from->format('Y-m-d'), $to->format('Y-m-d')]) as $x) {
            $ho[$x['day']][] = $names[(int) $x['profile_id']] ?? '';
        }
        $rules = Images::loadRules($this->pdo);
        $weekdays = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $from->modify("+$i day");
            $next = $day->modify('+1 day');
            $key = $day->format('Y-m-d');
            $ahead = (int) $today->diff($day)->format('%r%a');
            $items = [];
            foreach ($events as $e) {
                if (!$e->overlaps($day, $next)) {
                    continue;
                }
                $items[] = [
                    'title' => $e->title,
                    'image' => $e->image ?: Images::imageFor($e->title, $rules),
                    'time' => $e->timeOn($day, $this->tz),
                    'start' => $e->start->format(DATE_ATOM),
                    'all_day' => $e->allDay,
                    'location' => $e->location,
                    'who' => array_values(array_filter(array_map(fn (int $id) => $names[$id] ?? '', $e->profileIds))),
                    'calendar' => $e->calendar,
                    'birthday' => ($e->meta['kind'] ?? '') === 'birthday',
                ];
            }
            $out[] = [
                'date' => $key,
                'label' => $ahead === 0 ? 'Heute' : ($ahead === 1 ? 'Morgen' : $weekdays[(int) $day->format('w')]),
                'date_label' => $day->format('d.m.'),
                'weekend' => (int) $day->format('N') >= 6,
                'homeoffice' => array_values(array_filter($ho[$key] ?? [])),
                'events' => $items,
            ];
        }
        return Response::json(['profile' => $profile['name'], 'today' => $today->format('Y-m-d'), 'from' => $from->format('Y-m-d'),
            'generated_at' => ($this->clock)() * 1000, 'days' => $out]);
    }


    private function calendar(Request $r, Auth $auth): Response
    {
        // Küchen-Display: Familienkalender für alle an der Wand, ohne Profil.
        $kitchen = $auth->isKitchen();
        $profile = $kitchen ? null : $auth->currentProfile();
        $raw = $r->query['days'] ?? '7';
        if (!is_string($raw) || !preg_match('/^-?\d+$/', trim($raw))) {
            throw new HttpError(400, 'days muss eine Zahl sein');
        }
        $days = max(1, min(31, (int) $raw));
        $today = $this->today();
        $from = $today;
        // from=JJJJ-MM-TT: z. B. Montag der angezeigten Woche (Wochenansicht)
        if (isset($r->query['from']) && $r->query['from'] !== '') {
            $raw = $r->query['from'];
            $parsed = is_string($raw) ? DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $this->tz) : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
                throw new HttpError(400, 'from im Format JJJJ-MM-TT');
            }
            if (abs((int) $today->diff($parsed)->format('%r%a')) > self::CALENDAR_REACH_DAYS) {
                throw new HttpError(400, 'from liegt zu weit weg');
            }
            $from = $parsed;
        }
        $to = $from->modify("+$days day");
        $events = $this->allEvents($from, $to, $today);
        $this->reminders()->refresh($events);
        $this->eventTax()->refresh($events);
        $rules = Images::loadRules($this->pdo);

        if ($profile !== null && $profile['role'] === 'child') {
            $out = [];
            foreach ($events as $e) {
                if ($e->concerns((int) $profile['id']) && $e->calendar === 'familie') {
                    // Kinder bekommen nur, was sie ohne Lesen brauchen. Läuft ein Termin schon seit gestern
                    // oder länger, steht er bei „Heute“, ohne die Uhrzeit vom ersten Tag.
                    $sleeps = (int) $today->diff($e->start->setTimezone($this->tz)->setTime(0, 0))->format('%r%a');
                    $kid = [
                        'id' => $e->id, 'title' => $e->title, 'image' => $e->image ?: Images::imageFor($e->title, $rules),
                        'start' => $e->start->format(DATE_ATOM), 'all_day' => $e->allDay || $sleeps < 0,
                        'sleeps' => max(0, $sleeps),
                    ];
                    if (($e->meta['kind'] ?? '') === 'birthday') {
                        $kid['birthday'] = ['name' => $e->meta['name'], 'age' => $e->meta['age']];
                    }
                    $out[] = $kid;
                }
            }
            return Response::json($out);
        }

        $notes = [];
        foreach ($this->rows('SELECT * FROM event_notes') as $n) {
            $notes[$n['event_id']] = $n;
        }
        $tax = $this->eventTax()->ids();
        $mine = $profile !== null ? $this->reminders()->forProfile((int) $profile['id']) : [];
        $out = [];
        foreach ($events as $e) {
            if ($kitchen && $e->calendar !== 'familie') {
                continue;   // private Kalender gehören nicht an die Küchenwand
            }
            $n = $notes[$e->id] ?? [];
            $out[] = [
                'id' => $e->id, 'title' => $e->title, 'image' => $e->image ?: Images::imageFor($e->title, $rules),
                'start' => $e->start->format(DATE_ATOM), 'end' => $e->end->format(DATE_ATOM), 'all_day' => $e->allDay,
                'location' => $e->location, 'description' => $e->description, 'calendar' => $e->calendar,
                'profile_ids' => $e->profileIds, 'editable' => $e->editable, 'recurring' => $e->recurring,
                'birthday' => ($e->meta['kind'] ?? '') === 'birthday'
                    ? ['id' => $e->meta['birthday_id'], 'name' => $e->meta['name'], 'age' => $e->meta['age'], 'year' => $e->meta['year']] : null,
                'note' => $n['note'] ?? '', 'bring' => $n['bring'] ?? '', 'pickup' => $n['pickup'] ?? '',
                'reminder' => $mine[$e->id] ?? null, 'tax' => isset($tax[$e->id]),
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

    // --- Listen und Einkaufsliste ------------------------------------------------------

    /** Prüft den Zugriff (Eltern mit PIN oder Küchen-Display) und gibt das Ergebnis als JSON zurück. */
    private function withLists(Auth $auth, callable $action, int $status = 200): Response
    {
        $by = $auth->requireListAccess();
        return Response::json($action(new Lists($this->pdo), $by), $status);
    }

    private function listShopping(Auth $auth): Response
    {
        return $this->withLists($auth, fn (Lists $l) => $l->items($l->shoppingId(), true));
    }

    private function addShopping(Request $r, Auth $auth): Response
    {
        return $this->withLists($auth, fn (Lists $l, string $by) => $l->addItem($l->shoppingId(), $r->json(), $by), 201);
    }

    private function updateShopping(Request $r, Auth $auth, int $id): Response
    {
        return $this->withLists($auth, fn (Lists $l) => $l->updateItem($l->shoppingId(), $id, $r->json()));
    }

    private function deleteShopping(Auth $auth, int $id): Response
    {
        return $this->withLists($auth, function (Lists $l) use ($id) {
            $l->deleteItem($l->shoppingId(), $id);
            return ['deleted' => $id];
        });
    }

    private function clearDoneShopping(Auth $auth): Response
    {
        return $this->withLists($auth, fn (Lists $l) => ['deleted' => $l->clearDone($l->shoppingId())]);
    }

    // --- Termine aus der App ---------------------------------------------------------

    /**
     * Prüft Titel, Datum (JJJJ-MM-TT), Uhrzeiten (HH:MM, 24 h) und Personen eines Termins.
     * @return array{title:string,start:DateTimeImmutable,end:DateTimeImmutable,time:string,all_day:bool,ids:list<int>,location:string,description:string}
     */
    private function eventInput(array $b): array
    {
        $title = mb_substr($this->str($b['title'] ?? ''), 0, 120);
        if ($title === '') {
            throw new HttpError(400, 'title fehlt');
        }
        $date = $this->str($b['date'] ?? '');
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->tz);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new HttpError(400, 'date im Format JJJJ-MM-TT');
        }
        $time = $this->str($b['time'] ?? '');
        $endTime = $this->str($b['end_time'] ?? '');
        foreach ([$time, $endTime] as $t) {
            if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
                throw new HttpError(400, 'Uhrzeit im Format HH:MM');
            }
        }
        if ($time === '') {
            $start = $day;
            $end = $day->modify('+1 day');
        } else {
            $start = $day->setTime(...array_map('intval', explode(':', $time)));
            $end = $endTime !== '' ? $day->setTime(...array_map('intval', explode(':', $endTime))) : $start->modify('+1 hour');
        }
        // Mehrtägig: extra_days = wie viele Tage nach date der Termin endet
        $extra = filter_var($b['extra_days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 366]]);
        if ($extra === false) {
            throw new HttpError(400, 'Ein Termin kann höchstens 366 Tage dauern (extra_days von 0 bis 366)');
        }
        $end = $end->modify("+$extra day");
        if ($end <= $start) {
            throw new HttpError(400, 'Das Ende muss nach dem Beginn liegen');
        }
        $ids = $b['profile_ids'] ?? [];
        $valid = array_map('intval', array_column($this->rows('SELECT id FROM profiles'), 'id'));
        if (!is_array($ids) || array_diff(array_map('intval', $ids), $valid)) {
            throw new HttpError(400, 'Unbekannte Person in profile_ids');
        }
        return [
            'title' => $title, 'start' => $start, 'end' => $end, 'time' => $time, 'all_day' => $time === '',
            'ids' => array_values(array_map('intval', $ids)),
            'location' => mb_substr($this->str($b['location'] ?? ''), 0, 120),
            'description' => mb_substr($this->str($b['description'] ?? ''), 0, 500),
        ];
    }

    private function eventTax(): EventTax
    {
        return new EventTax($this->pdo, $this->tz);
    }

    /** Haken „Steuererklärung“ speichern; ohne Feld `tax` bleibt er, wie er war (ältere App-Stände). */
    private function saveEventTax(string $eventId, array $body, array $in): void
    {
        $tax = $this->eventTax();
        if (filter_var($body['tax'] ?? $tax->isSet($eventId), FILTER_VALIDATE_BOOLEAN)) {
            $tax->save(new Event($eventId, $in['title'], $in['start'], $in['end'], $in['all_day'], $in['location'], $in['description'], profileIds: $in['ids']));
        } else {
            $tax->forget($eventId);
        }
    }

    private function eventWhen(array $in): string
    {
        $last = $in['all_day'] ? $in['end']->modify('-1 day') : $in['end'];
        $first = $this->germanDay($in['start']);
        if ($last->format('Y-m-d') === $in['start']->format('Y-m-d')) {
            return $in['all_day'] ? $first : "$first, {$in['time']} Uhr";
        }
        return $in['all_day'] ? "$first bis {$this->germanDay($last)}"
            : "$first, {$in['time']} Uhr bis {$this->germanDay($last)}, {$last->format('H:i')} Uhr";
    }

    private function eventResponse(string $id, array $in, int $status = 200): Response
    {
        return Response::json(['id' => $id, 'title' => $in['title'], 'start' => $in['start']->format(DATE_ATOM),
            'end' => $in['end']->format(DATE_ATOM), 'all_day' => $in['all_day'], 'profile_ids' => $in['ids'],
            'location' => $in['location'], 'description' => $in['description'], 'tax' => $this->eventTax()->isSet($id)], $status);
    }

    /**
     * Termin-Datei (.ics, z. B. vom Friseur) lesen, ohne etwas zu speichern. Die App zeigt die Termine
     * ausgefüllt zum Prüfen und legt sie erst beim Speichern über POST /calendar/events an.
     */
    private function readIcs(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        $ics = $r->json()['ics'] ?? null;
        if (!is_string($ics) || strlen($ics) > self::MAX_ICS_BYTES) {
            throw new HttpError(400, 'Die Termin-Datei fehlt oder ist zu groß');
        }
        $found = [];
        $series = [];
        foreach (IcsEvent::parseAll($ics, $this->tz) as $e) {
            if ($e->uid !== '' && isset($series[$e->uid])) {
                continue;   // Ausnahme einer Serie, der Haupttermin steht schon da
            }
            if ($e->recurring) {
                $series[$e->uid] = true;
            }
            $found[] = $e;
        }
        if (!$found) {
            throw new HttpError(422, 'In dieser Datei steht kein Termin');
        }
        usort($found, fn (IcsEvent $a, IcsEvent $b) => $a->start <=> $b->start);
        $found = array_slice($found, 0, self::MAX_ICS_EVENTS);
        $known = $this->knownEvents($found[0]->start, $found[count($found) - 1]->start);
        return Response::json(['events' => array_map(function (IcsEvent $e) use ($known): array {
            $title = mb_substr($e->summary !== '' ? $e->summary : 'Termin', 0, 120);
            $lastDay = $e->allDay ? $e->end->modify('-1 day') : $e->end;
            $note = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/p>/i', ' ', $e->description)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return [
                'title' => $title, 'date' => $e->start->format('Y-m-d'),
                'time' => $e->allDay ? '' : $e->start->format('H:i'), 'end_time' => $e->allDay ? '' : $e->end->format('H:i'),
                'extra_days' => min(366, (int) $e->start->setTime(0, 0)->diff($lastDay->setTime(0, 0))->format('%a')),
                'location' => mb_substr($e->location, 0, 120),
                'note' => mb_substr(trim(preg_replace('/\s+/u', ' ', $note) ?? ''), 0, 500),
                'recurring' => $e->recurring, 'cancelled' => $e->cancelled,
                'exists' => isset($known[$this->eventKey($title, $e->start)]),
            ];
        }, $found)]);
    }

    /** @return array<string,true> schon eingetragene Termine im Zeitraum (Titel und Beginn), damit nichts doppelt landet */
    private function knownEvents(DateTimeImmutable $first, DateTimeImmutable $last): array
    {
        if ($first->diff($last)->days > 400) {
            return [];
        }
        $known = [];
        foreach ($this->calendarSource($this->today())->events($first->setTime(0, 0), $last->setTime(0, 0)->modify('+1 day')) as $e) {
            $known[$this->eventKey($e->title, $e->start)] = true;
        }
        return $known;
    }

    private function eventKey(string $title, DateTimeImmutable $start): string
    {
        return mb_strtolower(trim($title)) . '|' . $start->setTimezone($this->tz)->format('Y-m-d H:i');
    }

    /** Elternteil legt einen Termin an; der andere Elternteil bekommt eine Mitteilung. */
    private function addEvent(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $b = $r->json();
        $in = $this->eventInput($b);
        if ($google = $this->google()) {
            // Neue Termine landen im Google-Kalender „Familie“ und sind so auch auf den Handys zu sehen
            $id = $google->create($in);
        } else {
            $this->pdo->prepare('INSERT INTO app_events (title, image, start_at, end_at, all_day, profile_ids, location, description, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$in['title'], mb_substr($this->str($b['image'] ?? ''), 0, 16), $in['start']->format(DATE_ATOM), $in['end']->format(DATE_ATOM),
                    (int) $in['all_day'], json_encode($in['ids']), $in['location'], $in['description'], $profile['name']]);
            $id = 'app-' . $this->pdo->lastInsertId();
        }
        $this->saveEventTax($id, $b, $in);
        $this->push()->notifyParents([
            'title' => "📅 Neuer Termin von {$profile['name']}",
            'body' => "{$in['title']} · {$this->eventWhen($in)}",
            'url' => '/#kalender', 'tag' => "event-$id",
        ], exceptProfileId: (int) $profile['id']);
        return $this->eventResponse($id, $in, 201);
    }

    /** Elternteil ändert einen in der App angelegten Termin (alle Felder wie beim Anlegen). */
    private function updateEvent(Request $r, Auth $auth, int $id): Response
    {
        $profile = $auth->requireParent();
        if (!$this->rows('SELECT 1 FROM app_events WHERE id = ?', [$id])) {
            throw new HttpError(404, 'Termin nicht gefunden');
        }
        $b = $r->json();
        $in = $this->eventInput($b);
        $this->pdo->prepare('UPDATE app_events SET title = ?, start_at = ?, end_at = ?, all_day = ?, profile_ids = ?, location = ?, description = ?
            WHERE id = ?')
            ->execute([$in['title'], $in['start']->format(DATE_ATOM), $in['end']->format(DATE_ATOM), (int) $in['all_day'],
                json_encode($in['ids']), $in['location'], $in['description'], $id]);
        $this->saveEventTax("app-$id", $b, $in);
        $this->push()->notifyParents([
            'title' => "✏️ Termin geändert von {$profile['name']}",
            'body' => "{$in['title']} · {$this->eventWhen($in)}",
            'url' => '/#kalender', 'tag' => "event-$id",
        ], exceptProfileId: (int) $profile['id']);
        return $this->eventResponse("app-$id", $in);
    }

    /** Elternteil (auch an der Küche nach PIN) ändert einen Termin im Google-Kalender, bei Serien nur dieses eine Mal. */
    private function updateGoogleEvent(Request $r, Auth $auth, string $googleId): Response
    {
        $profile = $auth->requireParent();
        $google = $this->google() ?? throw new HttpError(404, 'Der Google-Kalender ist nicht eingerichtet');
        $b = $r->json();
        $in = $this->eventInput($b);
        $google->update($googleId, $in);
        $this->saveEventTax("g-$googleId", $b, $in);
        $this->push()->notifyParents([
            'title' => "✏️ Termin geändert von {$profile['name']}",
            'body' => "{$in['title']} · {$this->eventWhen($in)}",
            'url' => '/#kalender', 'tag' => "event-g-$googleId",
        ], exceptProfileId: (int) $profile['id']);
        return $this->eventResponse("g-$googleId", $in);
    }

    /** Termin im Google-Kalender löschen; ?serie=1 löscht bei einem Serientermin die ganze Serie. */
    private function deleteGoogleEvent(Request $r, Auth $auth, string $googleId): Response
    {
        $auth->requireParent();
        $google = $this->google() ?? throw new HttpError(404, 'Der Google-Kalender ist nicht eingerichtet');
        $google->delete($googleId, ($r->query['serie'] ?? '') === '1');
        $this->pdo->prepare('DELETE FROM event_notes WHERE event_id = ?')->execute(["g-$googleId"]);
        $this->reminders()->forget("g-$googleId");
        $this->eventTax()->forget("g-$googleId");
        return Response::json(['deleted' => "g-$googleId"]);
    }

    private function deleteEvent(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $stmt = $this->pdo->prepare('DELETE FROM app_events WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Termin nicht gefunden');
        }
        $this->reminders()->forget("app-$id");
        $this->eventTax()->forget("app-$id");
        return Response::json(['deleted' => "app-$id"]);
    }

    // --- Homeoffice je Tag und Elternteil -----------------------------------------------

    /** Lesen: Eltern, Kinder und Küche. ?from=JJJJ-MM-TT&days=N (höchstens 42) */
    private function listHomeoffice(Request $r, Auth $auth): Response
    {
        if (!$auth->isKitchen()) {
            $auth->currentProfile();
        }
        $from = $r->query['from'] ?? '';
        $days = $r->query['days'] ?? '7';
        if (!is_string($from) || !$this->isDate($from)) {
            throw new HttpError(400, 'from im Format JJJJ-MM-TT');
        }
        if (!is_string($days) || !preg_match('/^\d{1,2}$/', $days) || (int) $days < 1 || (int) $days > 42) {
            throw new HttpError(400, 'days zwischen 1 und 42');
        }
        $to = (new DateTimeImmutable($from, $this->tz))->modify('+' . ((int) $days - 1) . ' days')->format('Y-m-d');
        $stmt = $this->pdo->prepare('SELECT day, profile_id FROM homeoffice WHERE day BETWEEN ? AND ? ORDER BY day, profile_id');
        $stmt->execute([$from, $to]);
        return Response::json(array_map(fn (array $x) => ['day' => $x['day'], 'profile_id' => (int) $x['profile_id']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    /** Setzen/Entfernen: Eltern (für beide Elternteile) und das Küchen-Display, wie bei den Listen. */
    private function setHomeoffice(Request $r, Auth $auth): Response
    {
        $by = $auth->requireListAccess();
        $b = $r->json();
        $day = $b['day'] ?? null;
        $pid = filter_var($b['profile_id'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($day) || !$this->isDate($day)) {
            throw new HttpError(400, 'day im Format JJJJ-MM-TT');
        }
        $stmt = $this->pdo->prepare("SELECT id FROM profiles WHERE id = ? AND role = 'parent'");
        $stmt->execute([$pid === false ? 0 : $pid]);
        if (!$stmt->fetch()) {
            throw new HttpError(400, 'Homeoffice nur für Eltern');
        }
        if (!empty($b['on'])) {
            $this->pdo->prepare('INSERT OR IGNORE INTO homeoffice (day, profile_id, set_by) VALUES (?, ?, ?)')->execute([$day, $pid, $by]);
        } else {
            $this->pdo->prepare('DELETE FROM homeoffice WHERE day = ? AND profile_id = ?')->execute([$day, $pid]);
        }
        return Response::json(['day' => $day, 'profile_id' => $pid, 'on' => !empty($b['on'])]);
    }

    private function isDate(string $s): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s, $this->tz);
        return $d !== false && $d->format('Y-m-d') === $s;
    }

    // --- Geburtstage (jedes Jahr, ganze Familie) ----------------------------------------

    private function birthdays(): Birthdays
    {
        return new Birthdays($this->pdo, $this->tz);
    }

    /** Lesen: Eltern und das Küchen-Display (Geburtstagskalender). Ändern nur Eltern. */
    private function listBirthdays(Auth $auth): Response
    {
        if (!$auth->isKitchen()) {
            $auth->requireParent();
        }
        return Response::json($this->birthdays()->all());
    }

    private function addBirthday(Request $r, Auth $auth): Response
    {
        $parent = $auth->requireParent();
        return Response::json($this->birthdays()->create($r->json(), (string) ($parent['name'] ?? 'app')), 201);
    }

    private function updateBirthday(Request $r, Auth $auth, int $id): Response
    {
        $auth->requireParent();
        return Response::json($this->birthdays()->update($id, $r->json()));
    }

    private function deleteBirthday(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $this->birthdays()->delete($id);
        return Response::json(['deleted' => $id]);
    }

    private function germanDay(DateTimeImmutable $d): string
    {
        $days = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        return $days[(int) $d->format('N') - 1] . ' ' . $d->format('d.m.Y');
    }

    // --- Wünsche der Kinder ------------------------------------------------------------

    // --- Alexa ----------------------------------------------------------------------------

    private function alexa(Request $r): Response
    {
        if ($this->config->alexaSkillId === '') {
            throw new HttpError(404, 'Alexa ist nicht eingerichtet');
        }
        $verifier = new AlexaVerifier(dirname($this->config->dbPath) . '/alexa-zertifikate', $this->alexaFetch,
            $this->config->alexaCaFile, ($this->clock)());
        $data = $verifier->verify($r->body, $r->header('signaturecertchainurl'), $r->header('signature-256'));
        $today = $this->today();
        $alexa = new Alexa($this->pdo, $this->tz, $today, $this->config->alexaSkillId,
            fn (DateTimeImmutable $from, DateTimeImmutable $to) => $this->calendarSource($today)->events($from, $to),
            function (string $title, DateTimeImmutable $start, DateTimeImmutable $end, bool $allDay): void {
                // Wie ein Termin aus der App: ganze Familie, beide Eltern bekommen eine Mitteilung
                if ($google = $this->google()) {
                    $id = $google->create(['title' => $title, 'start' => $start, 'end' => $end, 'all_day' => $allDay,
                        'ids' => [], 'location' => '', 'description' => '']);
                } else {
                    $this->pdo->prepare('INSERT INTO app_events (title, start_at, end_at, all_day, profile_ids, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                        ->execute([$title, $start->format(DATE_ATOM), $end->format(DATE_ATOM), (int) $allDay, '[]', 'Alexa']);
                    $id = 'app-' . $this->pdo->lastInsertId();
                }
                $this->push()->notifyParents(['title' => '📅 Neuer Termin über Alexa',
                    'body' => $title . ' · ' . $this->germanDay($start) . ($allDay ? '' : ', ' . $start->format('H:i') . ' Uhr'),
                    'url' => '/#kalender', 'tag' => "event-$id"]);
            }, $this->timers(),
            fn (DateTimeImmutable $from, int $days) => $this->kita()->range($from->format('Y-m-d'), $days, 0));
        return Response::json($alexa->handle($data));
    }

    private function timers(): Timers
    {
        return new Timers($this->pdo, ($this->clock)());
    }

    // --- Termin-Postfach (Arbeitstermine aus Outlook) ---------------------------------------

    /**
     * Nach der Antwort aufrufen (public/api/index.php): holt höchstens alle paar Minuten
     * neue Mails aus dem Termin-Postfach. Ersetzt den Cronjob, den Strato Basic nicht hat.
     */
    public function backgroundTasks(): void
    {
        Copilot::cleanUp($this->pdo, ($this->clock)());
        CopilotFiles::cleanUp($this->pdo, $this->config->copilotDir(), ($this->clock)());
        $this->pdo->prepare('DELETE FROM copilot_kid_log WHERE asked_at < ?')->execute([($this->clock)() - self::KID_LOG_SECONDS]);
        $this->kita()->refresh();   // höchstens alle paar Stunden, sonst sofort fertig
        try {
            $this->cookidoo()->sync();   // ebenso
        } catch (\Throwable $e) {
            error_log('Cookidoo: ' . $e->getMessage());   // Postfach und Backup laufen trotzdem
        }
        $cfg = $this->config->appointmentMailbox;
        if (($cfg['benutzer'] ?? '') === '') {
            return;
        }
        $now = ($this->clock)();
        $every = max(1, (int) ($cfg['abruf_minuten'] ?? 3)) * 60;
        // Nur ein Aufruf gleichzeitig holt ab: Zeitstempel atomar weiterschieben
        $this->pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES ('termin_postfach_faellig', '0')")->execute();
        $stmt = $this->pdo->prepare("UPDATE settings SET value = ? WHERE key = 'termin_postfach_faellig' AND CAST(value AS INTEGER) <= ?");
        $stmt->execute([(string) ($now + $every), $now]);
        if ($stmt->rowCount() === 1) {
            $this->checkMailbox();
        }
    }

    /** Backup auf dem Storage Share: null, wenn nicht eingerichtet */
    public function shareBackup(): ?ShareBackup
    {
        if (!$this->config->storageShare) {
            return null;
        }
        $dirs = ['belege' => $this->config->receiptDir(), 'verdienstnachweise' => $this->config->payslipDir(), 'budgetplanung' => $this->config->planExportDir(),
            'steuer' => $this->config->planExportDir()];
        return new ShareBackup($this->pdo, $this->config->storageShare, $dirs, (new DateTimeImmutable('@' . ($this->clock)()))->setTimezone($this->tz),
            fn () => ['belege' => $this->receipts()->manifest(), 'verdienstnachweise' => $this->payslips()->manifest(), 'budgetplanung' => $this->planExport()->list(),
                // Kopie der Jahresabschlüsse im Steuerordner; ausgelagert wird nur das Original
                'steuer' => array_map(fn ($e) => ['due' => false] + $e, array_values(array_filter($this->planExport()->list(), fn ($e) => $e['kind'] === 'jahr')))],
            function (): void {
                try {
                    $this->fetchPayslipMail(false);
                } catch (\Throwable $e) {
                    error_log('Lohn-Postfach vor dem Backup: ' . $e->getMessage());   // das Backup läuft trotzdem
                }
                $this->ensurePlanExports();
            },
            fn (array $files) => (new Archive($this->pdo, $dirs, $this->today()))->release($files),
            fn (array $payload) => $this->push()->notifyParents($payload),
            $this->shareHttp);
    }

    /** @return array<string,mixed> Ergebnis (wird auch für die Einstellungen gemerkt) */
    private function checkMailbox(): array
    {
        $cfg = $this->config->appointmentMailbox;
        $senders = [];
        foreach ((array) ($cfg['absender'] ?? []) as $address => $name) {
            $senders[strtolower(trim((string) $address))] = (string) $name;
        }
        $import = new MailImport($this->pdo, $this->tz, $senders, function (array $payload, ?int $onlyProfileId): void {
            $this->push()->notifyParents($payload, onlyProfileId: $onlyProfileId);
        });
        $result = ['at' => ($this->clock)(), 'ok' => true];
        try {
            $box = $this->mailboxFactory
                ? ($this->mailboxFactory)($cfg)
                : new ImapMailbox((string) ($cfg['server'] ?? 'imap.strato.de'), (int) ($cfg['port'] ?? 993),
                    (string) $cfg['benutzer'], (string) ($cfg['passwort'] ?? ''), ($cfg['verschluesselung'] ?? 'ssl') !== 'keine');
            if ($this->config->sharedAppMailbox) {
                $box = FilteredMailbox::appointments($box);
            }
            $result += $import->run($box);
        } catch (\Throwable $e) {
            error_log('Termin-Postfach: ' . $e->getMessage());
            $result = ['at' => $result['at'], 'ok' => false, 'error' => $e->getMessage()];
        }
        $this->pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('termin_postfach_ergebnis', ?)")
            ->execute([json_encode($result, JSON_UNESCAPED_UNICODE)]);
        return $result;
    }

    private function mailboxStatus(Auth $auth): Response
    {
        $auth->requireParent();
        $cfg = $this->config->appointmentMailbox;
        $last = $this->rows("SELECT value FROM settings WHERE key = 'termin_postfach_ergebnis'");
        return Response::json([
            'active' => ($cfg['benutzer'] ?? '') !== '',
            'address' => (string) ($cfg['adresse'] ?? $cfg['benutzer'] ?? ''),
            'last' => $last ? json_decode($last[0]['value'], true) : null,
        ]);
    }

    private function mailboxCheckNow(Auth $auth): Response
    {
        $auth->requireParent();
        if (($this->config->appointmentMailbox['benutzer'] ?? '') === '') {
            throw new HttpError(404, 'Termin-Postfach ist nicht eingerichtet');
        }
        return Response::json($this->checkMailbox());
    }

    // --- Essensplan ---------------------------------------------------------------------

    private function meals(): Meals
    {
        return new Meals($this->pdo, $this->tz, $this->today());
    }

    /** Lesen: Küche und jedes Profil (Kinder sehen die Bilder). */
    private function listMeals(Request $r, Auth $auth): Response
    {
        if (!$auth->isKitchen()) {
            $auth->currentProfile();
        }
        $days = $r->query['days'] ?? '7';
        if (!is_string($days) || !preg_match('/^\d{1,2}$/', $days)) {
            throw new HttpError(400, 'days muss eine Zahl sein');
        }
        $from = $r->query['from'] ?? null;
        return Response::json($this->meals()->range(is_string($from) ? $from : null, (int) $days));
    }

    private function changeMeal(Auth $auth, callable $action): Response
    {
        $auth->requireListAccess();
        return Response::json($action($this->meals()));
    }

    // --- Copilot (docs/copilot.md) ----------------------------------------------------------------

    /** Führt $action aus und gibt den Stand des Gesprächs zurück. Nur Eltern, nicht am Küchen-Display. */
    private function copilot(Auth $auth, ?callable $action = null): Response
    {
        $profile = $auth->requireParent();
        if ($auth->isKitchen()) {
            throw new HttpError(403, 'Den Copilot gibt es nur am eigenen Gerät der Eltern');
        }
        if ($this->config->aiKey === '') {
            throw new HttpError(409, 'Der Copilot ist noch nicht eingerichtet (docs/copilot.md)');
        }
        $today = $this->today();
        $files = new CopilotFiles($this->pdo, $this->config->copilotDir(), (int) $profile['id'], ($this->clock)());
        $tools = new CopilotTools(
            $this->pdo,
            $today,
            fn (DateTimeImmutable $from, DateTimeImmutable $to): array => $this->allEvents($from, $to, $today),
            // Speichern über dieselben Wege wie die Oberfläche, mit deren Prüfungen und der Anmeldung dieses Elternteils
            fn (string $method, string $path, array $body): array => $this->route(new Request($method, $path, [], [], (string) json_encode($body)), $auth)->data(),
            fn (array $body): array => $this->eventInput($body),
            $files,
            fn (int $expenseId, string $bytes): array => $this->receipts()->store($expenseId, $bytes, $profile),
            fn (array $body, ?string $pdf, array $photos): array => $this->payslips()->store($body, $pdf, $photos),
        );
        if ($action !== null && str_ends_with($this->request->path, '/step')) {
            ignore_user_abort(true);   // Antwort auch dann speichern, wenn das Handy inzwischen gesperrt ist
            set_time_limit(400);
            @ini_set('memory_limit', '256M');   // Fotos und PDFs gehen als Base64 mit
        }
        $copilot = new Copilot($this->pdo, $tools, $this->config->aiKey, $this->config->aiModel, ($this->clock)(), $this->tz, $files, $this->copilotHttp);
        if ($action !== null) {
            $action($copilot, $profile, $files);
            CopilotFiles::cleanUp($this->pdo, $this->config->copilotDir(), ($this->clock)());   // auch sofort nach „Neues Gespräch“
        }
        return Response::json($copilot->state((int) $profile['id']));
    }

    /** Was die Oberfläche je Person wissen muss. @param array<string,mixed>|null $profile @return array<string,mixed> */
    private function forProfile(?array $profile): array
    {
        $role = $profile['role'] ?? '';
        return ['copilot' => $this->hasCopilot($role)] + ($role === 'parent' ? ['device_settings' => (object) $this->deviceSettings((int) $profile['id'])] : []);
    }

    /** @return array<string,array{value:string,rev:int}> Ansichten, die für ein Elternteil geändert wurden (public/device-settings.js) */
    private function deviceSettings(int $profileId): array
    {
        return json_decode($this->rows('SELECT value FROM settings WHERE key = ?', ["geraet_$profileId"])[0]['value'] ?? '{}', true);
    }

    /** Grundansicht oder Design für ein Elternteil ändern; jedes Gerät übernimmt die Änderung einmal beim nächsten Öffnen. */
    private function saveDeviceSetting(Auth $auth, array $body): Response
    {
        $auth->requireParent();
        $id = (int) (is_scalar($body['profile_id'] ?? null) ? $body['profile_id'] : 0);
        if (!$this->rows("SELECT 1 FROM profiles WHERE id = ? AND role = 'parent'", [$id])) {
            throw new HttpError(400, 'Das geht nur für Eltern');
        }
        [$key, $value] = [$body['key'] ?? null, $body['value'] ?? null];
        if (!is_string($key) || !is_string($value) || !in_array($value, self::DEVICE_SETTINGS[$key] ?? [], true)) {
            throw new HttpError(400, 'Diese Einstellung gibt es nicht');
        }
        $all = $this->deviceSettings($id);
        $all[$key] = ['value' => $value, 'rev' => max([0, ...array_column($all, 'rev')]) + 1];
        $this->pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute(["geraet_$id", json_encode($all)]);
        return Response::json($all);
    }

    /** Copilot anzeigen? Eltern: sobald ein KI-Schlüssel da ist. Kinder: nur, solange die Eltern es nicht ausgeschaltet haben. */
    private function hasCopilot(string $role): bool
    {
        return $this->config->aiKey !== '' && ($role === 'parent' || $role === 'child' && $this->kidCopilotOn());
    }

    private function kidCopilotOn(): bool
    {
        return $this->pdo->query("SELECT value FROM settings WHERE key = 'copilot_kinder'")->fetchColumn() !== '0';
    }

    /** Copilot mit dem Profil eines Kindes: eigene Werkzeuge (CopilotKidTools), keine Dateien, keine Kosten in der Antwort. */
    private function kidCopilot(Auth $auth, ?callable $action = null): Response
    {
        $profile = $auth->isKitchen() ? null : $auth->currentProfile();
        if ($profile === null || $profile['role'] !== 'child' || !$this->hasCopilot('child')) {
            throw new HttpError(403, 'Der Copilot für Kinder ist ausgeschaltet');
        }
        $today = $this->today();
        $id = (int) $profile['id'];
        $tools = new CopilotKidTools($this->pdo, $today, $id, $this->wishes(), fn (DateTimeImmutable $from, DateTimeImmutable $to): array => $this->allEvents($from, $to, $today),
            fn (array $body): array => $this->addWish(new Request('POST', '/wishes', [], [], (string) json_encode($body)), $auth)->data());
        if ($action !== null && str_ends_with($this->request->path, '/step')) {
            ignore_user_abort(true);
            set_time_limit(400);
        }
        $files = new CopilotFiles($this->pdo, $this->config->copilotDir(), $id, ($this->clock)());
        $copilot = new Copilot($this->pdo, $tools, $this->config->aiKey, $this->config->aiModel, ($this->clock)(), $this->tz, $files, $this->copilotHttp);
        if ($action !== null) {
            $action($copilot, $profile);
        }
        $state = $copilot->state($id);
        $last = end($state['items']);
        $answers = array_filter($state['items'], fn ($i) => $i['type'] === 'ai');
        if (!$state['waiting'] && $answers && $last['type'] !== 'me') {
            $this->pdo->prepare('UPDATE copilot_kid_log SET answer = ? WHERE id = (SELECT MAX(id) FROM copilot_kid_log WHERE profile_id = ?)')->execute([end($answers)['text'], $id]);
        }
        return Response::json(array_intersect_key($state, array_flip(['items', 'waiting', 'busy'])));
    }

    /** @param array<string,mixed> $profile */
    private function askAsKid(Copilot $copilot, array $profile, mixed $text): void
    {
        $id = (int) $profile['id'];
        $now = ($this->clock)();
        $text = is_string($text) ? mb_substr(trim($text), 0, 300) : '';
        if ($text === '') {
            throw new HttpError(400, 'Nichts verstanden');
        }
        if (count($this->rows('SELECT 1 FROM copilot_kid_log WHERE profile_id = ? AND asked_at >= ?', [$id, $this->today()->setTime(0, 0)->getTimestamp()])) >= self::KID_QUESTIONS_PER_DAY) {
            throw new HttpError(429, 'Für heute sind alle Fragen aufgebraucht', 'copilot_kid_limit');
        }
        // Kinder beginnen kein „neues Gespräch“: nach einer Pause, vielen Fragen oder einem Abbruch geht es von vorn los
        $state = $copilot->state($id);
        $chat = $this->rows('SELECT used_at FROM copilot_chats WHERE profile_id = ?', [$id])[0] ?? null;
        $asked = count(array_filter($state['items'], fn ($i) => $i['type'] === 'me'));
        if ($chat !== null && !$state['busy'] && ((int) $chat['used_at'] < $now - 600 || $asked >= 10 || $state['waiting'])) {
            $copilot->reset($id);
        }
        $copilot->ask($id, '', $text);
        $this->pdo->prepare('INSERT INTO copilot_kid_log (profile_id, asked_at, question) VALUES (?, ?, ?)')->execute([$id, $now, $text]);
    }

    private function kidCopilotSettings(Auth $auth, mixed $on = null, bool $write = false): Response
    {
        $auth->requireParent();
        if ($write) {
            if (!is_bool($on)) {
                throw new HttpError(400, 'on muss true oder false sein');
            }
            $this->pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('copilot_kinder', ?)")->execute([$on ? '1' : '0']);
        }
        $log = $this->rows('SELECT p.name, l.asked_at, l.question, l.answer FROM copilot_kid_log l JOIN profiles p ON p.id = l.profile_id WHERE l.asked_at >= ? ORDER BY l.id DESC LIMIT 100',
            [($this->clock)() - self::KID_LOG_SECONDS]);
        return Response::json(['on' => $this->kidCopilotOn(), 'log' => array_map(fn ($l) => ['asked_at' => (int) $l['asked_at']] + $l, $log)]);
    }

    // --- Wochenplan aus Cookidoo (docs/cookidoo.md) -----------------------------------------

    public function cookidoo(): Cookidoo
    {
        return new Cookidoo($this->pdo, $this->config->cookidooKeyFile(), $this->config->recipePhotoDir(),
            (new DateTimeImmutable('@' . ($this->clock)()))->setTimezone($this->tz),
            fn (array $payload) => $this->push()->notifyParents($payload), $this->cookidooHttp);
    }

    private function cookidooStatus(Auth $auth, bool $sync = false): Response
    {
        $auth->requireListAccess();
        $cookidoo = $this->cookidoo();
        if ($sync) {
            $cookidoo->sync(manual: true);
        }
        return Response::json($cookidoo->status());
    }

    // --- KiTa-Speiseplan (Eltern und Küche) -------------------------------------------------

    private function kita(): Kita
    {
        return new Kita($this->pdo, dirname($this->config->dbPath) . '/speiseplan', $this->tz, ($this->clock)(), $this->kitaHttp);
    }

    private function withKita(Auth $auth, callable $action): Response
    {
        $auth->requireListAccess();
        return Response::json($action($this->kita()));
    }

    private function kitaPlan(Request $r, Auth $auth): Response
    {
        $q = $r->query;
        foreach (['days', 'parser'] as $key) {
            if (isset($q[$key]) && (!is_string($q[$key]) || !preg_match('/^\d{1,3}$/', $q[$key]))) {
                throw new HttpError(400, "$key muss eine Zahl sein");
            }
        }
        return $this->withKita($auth, function (Kita $k) use ($q) {
            $k->refresh();
            return $k->range(is_string($q['from'] ?? null) ? $q['from'] : null, (int) ($q['days'] ?? 7), (int) ($q['parser'] ?? 0));
        });
    }

    private function saveKitaUrl(Request $r, Auth $auth, int $profileId): Response
    {
        $auth->requireParent();
        $url = $r->json()['url'] ?? '';
        $kita = $this->kita();
        $kita->setUrl($profileId, is_string($url) ? $url : '');
        $kita->refresh();
        return Response::json(['children' => $kita->sources()]);
    }

    private function kitaFile(Auth $auth, int $id): Response
    {
        $auth->requireListAccess();
        $response = new Response(200, $this->kita()->file($id));
        $response->headers['Content-Type'] = 'application/pdf';
        $response->headers['Content-Disposition'] = 'inline; filename="Speiseplan.pdf"';
        $response->headers['Cache-Control'] = 'private, max-age=604800';
        return $response;
    }

    private function wishes(): Wishes
    {
        return new Wishes($this->pdo, $this->tz, $this->today());
    }

    private function listWishes(Request $r, Auth $auth): Response
    {
        if (!$auth->isKitchen()) {
            $profile = $auth->currentProfile();
            if ($profile['role'] === 'child') {
                return Response::json($this->wishes()->forChild((int) $profile['id']));
            }
        } else {
            $auth->requireDevice();
        }
        $status = $r->query['status'] ?? null;
        if ($status !== null && !in_array($status, ['open', 'accepted', 'declined'], true)) {
            throw new HttpError(400, 'status muss open, accepted oder declined sein');
        }
        return Response::json($this->wishes()->all($status));
    }

    /** Kind wünscht sich etwas (am Tablet mit eigenem Profil oder am Küchen-Display mit profile_id). */
    private function addWish(Request $r, Auth $auth): Response
    {
        $body = $r->json();
        if ($auth->isKitchen()) {
            $childId = filter_var($body['profile_id'] ?? null, FILTER_VALIDATE_INT);
            $rows = $childId === false ? [] : $this->rows("SELECT * FROM profiles WHERE id = ? AND role = 'child'", [$childId]);
            if (!$rows) {
                throw new HttpError(400, 'profile_id eines Kindes nötig');
            }
            $child = $rows[0];
        } else {
            $child = $auth->currentProfile();
            if ($child['role'] !== 'child') {
                throw new HttpError(403, 'Wünsche sind für die Kinder');
            }
        }
        [$wish, $new] = $this->wishes()->create((int) $child['id'], $body);
        if ($new) {
            $when = ['heute' => ' · heute', 'morgen' => ' · morgen', 'wochenende' => ' · am Wochenende', 'bald' => ' · bald'][$wish['when']] ?? '';
            $this->push()->notifyParents([
                'title' => "⭐ Wunsch von {$child['name']}",
                'body' => (['shopping' => '🛒 ', 'dream' => '💖 '][$wish['kind']] ?? '📅 ') . "{$wish['image']} {$wish['title']}$when",
                'url' => '/#wuensche', 'tag' => "wish-{$wish['id']}",
            ]);
        }
        return Response::json($wish, $new ? 201 : 200);
    }

    private function decideWish(Request $r, Auth $auth, int $id): Response
    {
        // Eltern-App oder Küchen-Display (dort ohne PIN, solange die Eltern die Abfrage nicht einschalten)
        $by = $this->wishKitchenPin() ? (string) $auth->requireParent()['name'] : $auth->requireListAccess();
        return Response::json($this->wishes()->decide($id, $r->json(), $by));
    }

    /** Fragt das Küchen-Display vor Ja oder Nein nach der Eltern-PIN? Voreinstellung: nein. */
    private function wishKitchenPin(): bool
    {
        return ($this->rows("SELECT value FROM settings WHERE key = 'wish_kitchen_pin'")[0]['value'] ?? '0') === '1';
    }

    private function wishSettings(Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json(['kitchen_pin' => $this->wishKitchenPin()]);
    }

    private function saveWishSettings(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        $pin = $r->json()['kitchen_pin'] ?? null;
        if (!is_bool($pin)) {
            throw new HttpError(400, 'kitchen_pin muss true oder false sein');
        }
        $this->pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('wish_kitchen_pin', ?)")->execute([$pin ? '1' : '0']);
        return $this->wishSettings($auth);
    }

    private function deleteWish(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $this->wishes()->delete($id);
        return Response::json(['deleted' => $id]);
    }

    // --- Push ---------------------------------------------------------------------------

    private function reminders(): Reminders
    {
        return new Reminders($this->pdo, $this->tz);
    }

    /** Erinnerung für den angemeldeten Elternteil: {minutes: Zahl|null, start, all_day, title, location}. */
    private function saveReminder(Request $r, Auth $auth, string $eventId): Response
    {
        $profile = $auth->requireParent();
        $body = $r->json();
        $minutes = $body['minutes'] ?? null;
        if ($minutes !== null && (!is_int($minutes) || $minutes < 0)) {
            throw new HttpError(400, 'minutes muss eine ganze Zahl sein');
        }
        $saved = $this->reminders()->set(rawurldecode($eventId), (int) $profile['id'], $minutes ?: null, $body);
        return Response::json($saved ?? ['event_id' => rawurldecode($eventId), 'minutes' => null]);
    }

    /** Für die große Anzeige nach Antippen der Erinnerung: Termin mit Mitnehmen, Bringen/Holen, Notiz. */
    private function showReminder(Auth $auth, string $eventId): Response
    {
        $profile = $auth->requireParent();
        $row = $this->rows('SELECT r.event_id, r.minutes, r.start_at, r.all_day, r.title, r.location,
                COALESCE(n.bring, \'\') AS bring, COALESCE(n.pickup, \'\') AS pickup, COALESCE(n.note, \'\') AS note
            FROM event_reminders r LEFT JOIN event_notes n ON n.event_id = r.event_id WHERE r.event_id = ? AND r.profile_id = ?',
            [$eventId, (int) $profile['id']]);
        if (!$row) {
            throw new HttpError(404, 'Keine Erinnerung zu diesem Termin');
        }
        $row[0]['all_day'] = (bool) $row[0]['all_day'];
        $row[0]['minutes'] = (int) $row[0]['minutes'];
        return Response::json($row[0]);
    }

    /**
     * Fällige Erinnerungen per Push senden; höchstens einmal pro Minute (Strato Basic hat keinen Cronjob,
     * deshalb bei Anfragen: das Küchen-Display fragt jede Minute, optional der Pi).
     */
    private function checkReminders(bool $force = false): int
    {
        try {
            $now = new DateTimeImmutable('@' . ($this->clock)());
            $last = (int) ($this->rows("SELECT value FROM settings WHERE key = 'reminders_checked'")[0]['value'] ?? 0);
            if (!$force && $now->getTimestamp() - $last < 55) {
                return 0;
            }
            $this->pdo->prepare("INSERT INTO settings (key, value) VALUES ('reminders_checked', ?)
                ON CONFLICT(key) DO UPDATE SET value = excluded.value")->execute([(string) $now->getTimestamp()]);
            $send = fn (array $payload, int $pid) => $this->push()->notifyParents($payload, null, $pid);
            return $this->reminders()->sendDue($now, $send)
                + $this->briefing()->sendDue($now, fn (int $pid, string $name) => Briefing::payload($this->briefingItems(), $name, $this->today()), $send);
        } catch (\Throwable $e) {
            error_log('Erinnerungen: ' . $e->getMessage());
            return 0;
        }
    }

    // --- Morgen-Briefing ------------------------------------------------------------

    private function briefing(): Briefing
    {
        return new Briefing($this->pdo, $this->tz);
    }

    /** @return list<array<string,mixed>> Termine von heute wie im Eltern-Kalender, mit Mitnehmen und Bringen/Holen */
    private function briefingItems(): array
    {
        $today = $this->today();
        $notes = array_column($this->rows('SELECT * FROM event_notes'), null, 'event_id');
        $names = array_column($this->rows('SELECT id, name FROM profiles'), 'name', 'id');
        return $this->briefing()->items($this->allEvents($today, $today->modify('+1 day'), $today), $notes, $names, $today);
    }

    private function showBriefing(Auth $auth): Response
    {
        $profile = $auth->requireParent();
        return Response::json(['name' => $profile['name'], 'date' => $this->today()->format('Y-m-d'), 'events' => $this->briefingItems(),
            'free_day' => Briefing::freeDay($this->today())]);
    }

    private function saveBriefing(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $b = $r->json();
        return Response::json($this->briefing()->save((int) $profile['id'], $b['enabled'] ?? null, $b['time'] ?? null,
            new DateTimeImmutable('@' . ($this->clock)())));
    }

    private function sendBriefing(Auth $auth): Response
    {
        $profile = $auth->requireParent();
        return Response::json(['sent' => $this->push()->notifyParents(
            Briefing::payload($this->briefingItems(), $profile['name'], $this->today()), onlyProfileId: (int) $profile['id'])]);
    }

    private function push(): Push
    {
        $contact = $this->config->pushContact;
        if ($contact === '') {
            $host = preg_replace('/[^A-Za-z0-9.:-]/', '', $this->request?->header('host') ?? '') ?: 'localhost';
            $contact = "https://$host";
        }
        return new Push($this->pdo, $this->config->vapidFile(), $contact, ($this->clock)(), $this->pushTransport);
    }

    private function pushKey(Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json(['public_key' => $this->push()->publicKey()]);
    }

    private function pushSubscribe(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $this->push()->subscribe((int) $profile['id'], $r->json());
        return Response::json(['subscribed' => true]);
    }

    private function pushUnsubscribe(Request $r, Auth $auth): Response
    {
        $auth->requireDevice();
        $this->push()->unsubscribe($this->str($r->json()['endpoint'] ?? ''));
        return Response::json(['subscribed' => false]);
    }

    private function pushStatus(Request $r, Auth $auth): Response
    {
        $auth->requireDevice();
        return Response::json(['subscribed' => $this->push()->isSubscribed($this->str($r->json()['endpoint'] ?? ''))]);
    }

    private function pushTest(Auth $auth): Response
    {
        $profile = $auth->requireParent();
        $sent = $this->push()->notifyParents([
            'title' => '🔔 Mitteilungen sind an', 'body' => 'So sehen Wünsche der Kinder und neue Termine aus.', 'url' => '/', 'tag' => 'test',
        ], onlyProfileId: (int) $profile['id']);
        return Response::json(['sent' => $sent]);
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
            $c['warning'] = $limit > 0 && $c['ratio'] >= 0.8;   // ohne Limit keine Warnung
            $c['tax_default'] = self::taxByDefault($c['name']);
            $c['tax_rx'] = self::taxWithPrescription($c['name']);
            $c['health'] = Health::isCategory($c['name']);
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
        $sql = 'SELECT e.*, c.name AS category, p.name AS created_by_name, rc.id AS receipt_id, rc.file AS receipt_file, rc.mime AS receipt_mime,
             rc.archived_at AS receipt_archived_at, h.submitted AS health_submitted, h.art AS health_art, h.refund_cents AS health_refund_cents FROM expenses e
             JOIN budget_categories c ON c.id = e.category_id LEFT JOIN profiles p ON p.id = e.created_by
             LEFT JOIN receipts rc ON rc.expense_id = e.id LEFT JOIN health_invoices h ON h.expense_id = e.id
             WHERE substr(e.spent_on, 1, 7) = ?';
        $params = [$this->month($r)];
        $category = $r->query['category_id'] ?? '';
        if ($category !== '' && $category !== null) {
            if (filter_var($category, FILTER_VALIDATE_INT) === false) {
                throw new HttpError(400, 'category_id muss eine Zahl sein');
            }
            $sql .= ' AND e.category_id = ?';
            $params[] = (int) $category;
        }
        $list = $this->rows($sql . ' ORDER BY e.spent_on DESC, e.id DESC', $params);
        $other = (new Health($this->pdo))->otherInsured();
        foreach ($list as &$e) {
            $e['profile_ids'] = self::ids($e['profile_ids']);
            $e['health_other'] = array_intersect($e['profile_ids'], $other) !== [];
            $e['receipt_image'] = $e['receipt_id'] ? "/api/receipts/{$e['receipt_id']}/image" : null;
            $e['receipt_name'] = $e['receipt_file'] ? basename($e['receipt_file']) : null;
            $e['receipt_archived'] = $e['receipt_file'] !== null
                && Archive::away(['archived_at' => $e['receipt_archived_at'], 'file' => $e['receipt_file']], $this->config->receiptDir());
            unset($e['receipt_file'], $e['receipt_archived_at']);
        }
        unset($e);
        return Response::json($list);
    }

    private function deleteExpense(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $stmt = $this->pdo->prepare('DELETE FROM expenses WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->rowCount()) {
            throw new HttpError(404, 'Ausgabe nicht gefunden');
        }
        $this->receipts()->detach($id);
        return Response::json(['deleted' => $id]);
    }

    /** @return list<int> */
    private static function ids(string $json): array
    {
        return array_map('intval', json_decode($json, true) ?: []);
    }

    private function expense(int $id): array
    {
        $e = $this->rows('SELECT * FROM expenses WHERE id = ?', [$id])[0];
        $e['profile_ids'] = self::ids($e['profile_ids']);
        return $e;
    }

    /** Kategorien, deren Ausgaben immer zur Steuererklärung gehören (Haken vorbelegt, von Hand abwählbar). */
    public static function taxByDefault(string $category): bool
    {
        return preg_match('/\bmedizinische leistung(en)?\b/iu', $category) === 1 && !self::taxWithPrescription($category);
    }

    /** Arzneimittel: der Haken ist nur mit „auf Rezept“ vorbelegt, ohne Verordnung zählen sie steuerlich nicht (§ 64 EStDV). */
    public static function taxWithPrescription(string $category): bool
    {
        return preg_match('/\barzneimittel\b/iu', $category) === 1;
    }

    /** Prüft die Felder einer Ausgabe. @return array{0:int,1:int,2:string,3:string,4:bool,5:?string} zuletzt „für wen“ als JSON (null = nicht mitgeschickt) */
    private function expenseInput(array $body): array
    {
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
        $category = $this->rows('SELECT name FROM budget_categories WHERE id = ?', [$categoryId])[0] ?? null;
        if (!$category) {
            throw new HttpError(400, 'Unbekannte Kategorie');
        }
        $tax = array_key_exists('tax', $body) ? !empty($body['tax']) : self::taxByDefault($category['name']);
        $spentOn = $this->str($body['spent_on'] ?? '') ?: $this->today()->format('Y-m-d');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $spentOn);
        if ($parsed === false || $parsed->format('Y-m-d') !== $spentOn) {
            throw new HttpError(400, 'spent_on im Format JJJJ-MM-TT');
        }
        $persons = array_key_exists('profile_ids', $body) ? json_encode(Planning::profileIds($this->pdo, $body['profile_ids'])) : null;
        return [$categoryId, $amountCents, mb_substr($this->str($body['description'] ?? ''), 0, 200), $spentOn, $tax, $persons];
    }

    private function addExpense(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        [$categoryId, $amountCents, $description, $spentOn, $tax, $persons] = $this->expenseInput($r->json());
        $this->pdo->prepare('INSERT INTO expenses (category_id, amount_cents, description, spent_on, created_by, tax, profile_ids) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$categoryId, $amountCents, $description, $spentOn, $profile['id'], (int) $tax, $persons ?? '[]']);
        return Response::json($this->expense((int) $this->pdo->lastInsertId()), 201);
    }

    /** Ausgabe nachträglich ändern (alle Felder wie beim Erfassen); ein Beleg dazu wird mitgeführt. */
    private function updateExpense(Request $r, Auth $auth, int $id): Response
    {
        $auth->requireParent();
        if (!$this->rows('SELECT 1 FROM expenses WHERE id = ?', [$id])) {
            throw new HttpError(404, 'Ausgabe nicht gefunden');
        }
        [$categoryId, $amountCents, $description, $spentOn, $tax, $persons] = $this->expenseInput($r->json());
        $this->pdo->prepare('UPDATE expenses SET category_id = ?, amount_cents = ?, description = ?, spent_on = ?, tax = ?, profile_ids = COALESCE(?, profile_ids) WHERE id = ?')
            ->execute([$categoryId, $amountCents, $description, $spentOn, (int) $tax, $persons, $id]);
        $this->receipts()->sync($id);
        return Response::json($this->expense($id));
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

    // --- Budgetplanung --------------------------------------------------------------------

    /** Nur Eltern am eigenen Gerät: am Küchen-Display gibt es keine Budgetplanung. */
    private function withPlanning(Auth $auth, callable $action, int $status = 200): Response
    {
        $auth->requireParent();
        return Response::json($action(new Planning($this->pdo, $this->today())), $status);
    }

    private function deleted(Planning $p, string $table, int $id): array
    {
        $p->delete($table, $id);
        return ['deleted' => $id];
    }

    private function year(Request $r): int
    {
        $year = $r->query['year'] ?? '';
        if ($year === '' || $year === null) {
            return (int) $this->today()->format('Y');
        }
        if (!is_string($year) || !preg_match('/^(19|20)\d{2}$/', $year)) {
            throw new HttpError(400, 'year als Jahreszahl');
        }
        return (int) $year;
    }

    // --- Verdienstnachweise -----------------------------------------------------------

    private function payslips(): Payslips
    {
        return new Payslips($this->pdo, $this->config->payslipDir(), $this->today());
    }

    private function listPayslips(Request $r): array
    {
        $mail = new PayslipMail($this->payslips(), $this->pdo, [], $this->today());
        return ['payslips' => $this->payslips()->list($this->year($r)),
            'mail' => ['configured' => $this->config->payslipMailConfigured(), 'address' => (string) ($this->config->payslipMail['user'] ?? ''),
                'last' => $mail->last()]];
    }

    /** PDF als Rohdaten (Angaben in der Adresse) oder Fotos als JSON {pages: [Base64-JPEG], …}. */
    private function uploadPayslip(Request $r): array
    {
        if (strtolower(trim(explode(';', $r->header('content-type'))[0])) === 'application/pdf') {
            $b = array_intersect_key($r->query, array_flip(['profile_id', 'month', 'kind', 'gross_cents', 'net_cents',
                'tax_gross_cents', 'tax_cents', 'tax_gross_ytd_cents', 'tax_ytd_cents']));
            return $this->payslips()->store($b + ['source' => 'upload'], $r->body);
        }
        $b = $r->json();
        $pages = [];
        foreach ((array) ($b['pages'] ?? []) as $page) {
            $bytes = is_string($page) ? base64_decode(preg_replace('#^data:image/jpeg;base64,#', '', $page), true) : false;
            if ($bytes === false) {
                throw new HttpError(400, 'Foto nicht lesbar');
            }
            $pages[] = $bytes;
        }
        unset($b['pages']);
        return $this->payslips()->store(['source' => 'foto'] + $b, null, $pages);
    }

    /** Lohn-Postfach abrufen; $auto = beim Öffnen der Budgetplanung (höchstens alle 5 Minuten). */
    private function fetchPayslipMail(bool $auto): array
    {
        if (!$this->config->payslipMailConfigured()) {
            return ['configured' => false];
        }
        $mail = new PayslipMail($this->payslips(), $this->pdo, $this->config->payslipSenders(), $this->today());
        if ($auto && !$mail->due()) {
            return ['configured' => true, 'skipped' => true, 'last' => $mail->last()];
        }
        try {
            $inbox = $this->openPayslipInbox();
        } catch (\RuntimeException $e) {
            return ['configured' => true, 'error' => $e->getMessage()];
        }
        return ['configured' => true] + $mail->fetch($inbox);
    }

    private function openPayslipInbox(): PayslipInbox
    {
        if ($this->payslipInboxFactory !== null) {
            $inbox = ($this->payslipInboxFactory)();
        } else {
            $c = $this->config->payslipMail;
            $inbox = new PayslipImap((string) ($c['host'] ?? 'imap.strato.de'), (int) ($c['port'] ?? 993), (string) $c['user'], (string) $c['password']);
        }
        // Gemeinsames App-Postfach: Mails mit Termin bleiben für den Termin-Abruf liegen.
        return $this->config->sharedAppMailbox ? FilteredMailbox::payslips($inbox) : $inbox;
    }

    private function payslipFile(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        [$bytes, $name] = $this->payslips()->file($id);
        $response = new Response(200, $bytes);
        $response->headers['Content-Type'] = 'application/pdf';
        $response->headers['Cache-Control'] = 'private, no-cache';
        $response->headers['Content-Disposition'] = "inline; filename*=UTF-8''" . rawurlencode($name);
        return $response;
    }

    // --- Abschlüsse der Budgetplanung (Excel) ---------------------------------------------

    private function planExport(): PlanExport
    {
        return new PlanExport($this->pdo, $this->config->planExportDir(), $this->today(),
            fn (DateTimeImmutable $from, DateTimeImmutable $to) => $this->calendarSource($this->today())->events($from, $to));
    }

    /** Fehlende Monatsabschlüsse anlegen (Jahresabschlüsse erst auf Bestätigung); ein Fehler hier darf die Budgetplanung nicht blockieren. */
    private function ensurePlanExports(): array
    {
        try {
            return $this->planExport()->ensure();
        } catch (\Throwable $e) {
            error_log('Budgetplanung-Abschluss: ' . $e->getMessage());
            return [];
        }
    }

    private function planExportFile(Auth $auth, int $id, bool $backup): Response
    {
        if ($backup) {
            $auth->requireBackupToken();
        } else {
            $auth->requireParent();
        }
        [$bytes, $name] = $this->planExport()->file($id);
        $response = new Response(200, $bytes);
        $response->headers['Content-Type'] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $response->headers['Cache-Control'] = 'private, no-cache';
        $response->headers['Content-Disposition'] = "attachment; filename*=UTF-8''" . rawurlencode($name);
        return $response;
    }

    /** Der Pi legt nachts fehlende Abschlüsse an und holt die Liste fürs Backup. */
    private function backupPlanExports(Auth $auth): Response
    {
        $auth->requireBackupToken();
        $made = $this->ensurePlanExports();
        return Response::json(['neu' => $made, 'files' => $this->planExport()->list()]);
    }

    private function backupPayslips(Auth $auth): Response
    {
        $auth->requireBackupToken();
        return Response::json($this->payslips()->manifest());
    }

    private function backupPayslipFile(Auth $auth, int $id): Response
    {
        $auth->requireBackupToken();
        $response = new Response(200, $this->payslips()->file($id)[0]);
        $response->headers['Content-Type'] = 'application/pdf';
        return $response;
    }

    /** Der Pi ruft nachts das Lohn-Postfach ab (Strato Basic hat keine Cronjobs). */
    private function nightlyPayslipMail(Auth $auth): Response
    {
        $auth->requireBackupToken();
        $result = $this->fetchPayslipMail(false);
        $result['stored'] = isset($result['stored']) ? count($result['stored']) : 0;   // für das Pi-Protokoll reichen Zahlen
        return Response::json($result);
    }

    // --- Belege-Archiv ------------------------------------------------------------------

    /** Kategorien der Ausgaben mit Limit (0 = kein Limit) und Anzahl Einträge. */
    private function listCategories(Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json($this->rows(
            'SELECT c.id, c.name, c.monthly_limit_cents, (SELECT COUNT(*) FROM expenses e WHERE e.category_id = c.id) AS used
             FROM budget_categories c ORDER BY c.id'));
    }

    /** Umbenennen und/oder Limit ändern; leeres Limit (null) = kein Limit. Belege werden mit umbenannt. */
    private function updateCategory(Request $r, Auth $auth, int $id): Response
    {
        $auth->requireParent();
        if (!$this->rows('SELECT 1 FROM budget_categories WHERE id = ?', [$id])) {
            throw new HttpError(404, 'Kategorie nicht gefunden');
        }
        $body = $r->json();
        if (array_key_exists('monthly_limit_cents', $body)) {
            $limit = $body['monthly_limit_cents'] === null ? 0 : filter_var($body['monthly_limit_cents'], FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 0) {
                throw new HttpError(400, 'Limit muss eine ganze Zahl >= 0 sein');
            }
            $this->pdo->prepare('UPDATE budget_categories SET monthly_limit_cents = ? WHERE id = ?')->execute([$limit, $id]);
        }
        if (array_key_exists('name', $body)) {
            $name = $this->str($body['name']);
            if ($name === '') {
                throw new HttpError(400, 'Name fehlt');
            }
            try {
                $this->pdo->prepare('UPDATE budget_categories SET name = ? WHERE id = ?')->execute([$name, $id]);
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), 'UNIQUE')) {
                    throw new HttpError(409, 'Kategorie gibt es schon');
                }
                throw $e;
            }
            $this->syncCategoryReceipts($id);
        }
        return Response::json($this->rows('SELECT id, name, monthly_limit_cents FROM budget_categories WHERE id = ?', [$id])[0]);
    }

    /** Löschen; mit Einträgen nur mit ?move_to=ID (die Einträge wechseln dorthin, nichts geht verloren). */
    private function deleteCategory(Request $r, Auth $auth, int $id): Response
    {
        $auth->requireParent();
        if (!$this->rows('SELECT 1 FROM budget_categories WHERE id = ?', [$id])) {
            throw new HttpError(404, 'Kategorie nicht gefunden');
        }
        $used = (int) $this->rows('SELECT COUNT(*) AS n FROM expenses WHERE category_id = ?', [$id])[0]['n'];
        if ($used) {
            $to = (int) ($r->query['move_to'] ?? 0);
            if ($to === $id || !$this->rows('SELECT 1 FROM budget_categories WHERE id = ?', [$to])) {
                throw new HttpError(409, "Die Kategorie hat $used Einträge: bitte angeben, wohin sie wechseln");
            }
            $this->pdo->prepare('UPDATE expenses SET category_id = ? WHERE category_id = ?')->execute([$to, $id]);
            $this->syncCategoryReceipts($to);
        }
        $this->pdo->prepare('DELETE FROM budget_categories WHERE id = ?')->execute([$id]);
        return Response::json(['ok' => true, 'moved' => $used]);
    }

    private function syncCategoryReceipts(int $categoryId): void
    {
        foreach ($this->rows('SELECT id FROM expenses WHERE category_id = ?', [$categoryId]) as $e) {
            $this->receipts()->sync((int) $e['id']);
        }
    }

    private function receipts(): Receipts
    {
        return new Receipts($this->pdo, $this->config->receiptDir(), $this->tz, $this->today());
    }

    private function uploadReceipt(Request $r, Auth $auth, int $expenseId): Response
    {
        $profile = $auth->requireParent();
        return Response::json($this->receipts()->store($expenseId, $r->body, $profile), 201);
    }

    // --- Was wir einkaufen -------------------------------------------------------------

    private function statementCheck(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json((new Statements($this->pdo))->check($r->json()));
    }

    private function statementImport(Request $r, Auth $auth): Response
    {
        $profile = $auth->requireParent();
        return Response::json((new Statements($this->pdo))->import($r->json(), (int) $profile['id']), 201);
    }

    private function purchases(): Purchases
    {
        return new Purchases($this->pdo, $this->today());
    }

    private function importPurchases(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        $result = $this->purchases()->import($r->json());
        return Response::json($result, $result['imported'] ? 201 : 200);
    }

    private function purchaseStats(Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json($this->purchases()->stats());
    }

    /** Für die Einkaufsliste: Eltern und Küchen-Display. */
    private function purchaseSuggestions(Auth $auth): Response
    {
        $auth->requireListAccess();
        $lists = new Lists($this->pdo);
        $open = array_column(array_filter($lists->items($lists->shoppingId(), false), fn ($i) => !$i['done']), 'title');
        return Response::json($this->purchases()->suggestions($open));
    }

    /** Für die Wunsch-Auswahl: jedes angemeldete Gerät (Kinder-Tablet, Küche, Eltern). */
    private function kidFavorites(Auth $auth): Response
    {
        $auth->requireDevice();
        return Response::json($this->purchases()->kidFavorites());
    }

    // --- Was wir gern kochen ------------------------------------------------------------

    private function recipes(): Recipes
    {
        return new Recipes($this->pdo, $this->today());
    }

    private function recipeStats(Auth $auth): Response
    {
        $auth->requireParent();
        return Response::json(array_map(function (array $r) {
            unset($r['days'], $r['upcoming']);
            return $r;
        }, $this->recipes()->stats()));
    }

    /** Für die Wunsch-Auswahl „Essen“: jedes angemeldete Gerät. */
    private function recipeKidFavorites(Auth $auth): Response
    {
        $auth->requireDevice();
        return Response::json($this->recipes()->kidFavorites());
    }

    /** Für den Essensplan: Eltern und Küchen-Display. from = Montag der Woche (sonst diese Woche). */
    private function recipeSuggestions(Request $r, Auth $auth): Response
    {
        $auth->requireListAccess();
        $from = $r->query['from'] ?? '';
        if (!is_string($from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = $this->meals()->weekStart();
        }
        return Response::json($this->recipes()->suggestions($from));
    }

    /** Foto eines Gerichts, nur für angemeldete Geräte (die Bilder liegen privat auf dem Server). */
    private function recipePhoto(Auth $auth, string $id): Response
    {
        $auth->requireDevice();
        // Eingelesene Rezepte und Fotos aus dem Cookidoo-Wochenplan (die Nummer ist oben auf r + Ziffern geprüft)
        $name = $this->recipes()->photoFile($id) ?? basename((glob($this->config->recipePhotoDir() . "/$id.*") ?: [''])[0]);
        $file = $name ? $this->config->recipePhotoDir() . '/' . $name : '';
        if ($file === '' || !is_file($file)) {
            throw new HttpError(404, 'Kein Foto');
        }
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $type = $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($type === null) {
            throw new HttpError(404, 'Kein Foto');
        }
        $response = new Response(200, (string) file_get_contents($file));
        $response->headers['Content-Type'] = $type;
        $response->headers['Cache-Control'] = 'private, max-age=604800';
        return $response;
    }

    private function listReceipts(Request $r, Auth $auth): Response
    {
        $auth->requireParent();
        $receipts = $this->receipts();
        $year = $r->query['year'] ?? null;
        return Response::json(['receipts' => $receipts->list(is_string($year) ? $year : null, ($r->query['tax'] ?? '') === '1'), 'years' => $receipts->years(),
            'keep_years' => Receipts::KEEP_YEARS]);
    }

    private function receiptImage(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        [$bytes, $mime, $name] = $this->receipts()->file($id);
        $response = new Response(200, $bytes);
        $response->headers['Content-Type'] = $mime;
        // Kein langes Zwischenspeichern: nach dem Umbenennen soll der neue Dateiname kommen.
        $response->headers['Cache-Control'] = 'private, no-cache';
        $response->headers['Content-Disposition'] = "inline; filename*=UTF-8''" . rawurlencode($name);
        $response->headers['X-Content-Type-Options'] = 'nosniff';
        return $response;
    }

    private function deleteReceipt(Auth $auth, int $id): Response
    {
        $auth->requireParent();
        $this->receipts()->delete($id);
        return Response::json(['deleted' => $id]);
    }

    /** Backup: Liste aller Belege mit Prüfsumme (der Pi holt nur, was ihm fehlt). */
    private function backupReceipts(Auth $auth): Response
    {
        $auth->requireBackupToken();
        return Response::json($this->receipts()->manifest());
    }

    private function backupReceiptFile(Auth $auth, int $id): Response
    {
        $auth->requireBackupToken();
        [$bytes, $mime] = $this->receipts()->file($id);
        $response = new Response(200, $bytes);
        $response->headers['Content-Type'] = $mime;
        return $response;
    }

    /** Der Pi meldet geprüfte Kopien; was älter als 2 Jahre ist, wird hier gelöscht (Archive.php). */
    private function releaseArchived(Request $r, Auth $auth): Response
    {
        $auth->requireBackupToken();
        $archive = new Archive($this->pdo, ['belege' => $this->config->receiptDir(), 'verdienstnachweise' => $this->config->payslipDir(),
            'budgetplanung' => $this->config->planExportDir()], $this->today());
        return Response::json($archive->release($r->json()['files'] ?? null));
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
