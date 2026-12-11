<?php
declare(strict_types=1);

// Kleiner Testlauf ohne Zusatzpakete:  php backend/tests/run.php
// Jede Funktion test_* in den Dateien *Test.php wird mit frischer Datenbank aufgerufen.

require __DIR__ . '/../bootstrap.php';

use Familie\App;
use Familie\Config;
use Familie\Request;
use Familie\Response;

const TEST_PASSWORD = 'unser-familien-passwort';
const TEST_PIN = '4711';
const TEST_BACKUP_TOKEN = 'geheimer-backup-schluessel';

/** Ein Gerät (Browser) mit eigenem Cookie-Speicher. */
final class Client
{
    /** @var array<string,string> */
    public array $cookies = [];
    public string $ip = '203.0.113.5';
    /** @var array<string,string> immer mitgeschickte Kopfzeilen (z. B. Host, User-Agent) */
    public array $headers = [];

    public function __construct(public App $app)
    {
    }

    /** Rohdaten schicken (z. B. ein Foto). */
    public function upload(string $path, string $bytes, string $type = 'image/jpeg'): Response
    {
        return $this->call('POST', $path, null, ['Content-Type' => $type], $bytes);
    }

    public function call(string $method, string $path, ?array $json = null, array $headers = [], ?string $raw = null): Response
    {
        $url = parse_url($path);
        parse_str($url['query'] ?? '', $query);
        $headers = array_change_key_case($headers + $this->headers + ($method === 'GET' ? [] : ['Content-Type' => 'application/json']));
        $request = new Request($method, preg_replace('#^/api#', '', $url['path']), $query, $headers,
            $raw ?? ($json === null ? '' : json_encode($json)), $this->cookies, $this->ip);
        $response = $this->app->handle($request);
        foreach ($response->cookies as $line) {
            [$pair] = explode(';', $line, 2);
            [$name, $value] = explode('=', $pair, 2);
            if ($value === '') {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $value;
            }
        }
        return $response;
    }

    public function get(string $path, array $headers = []): Response { return $this->call('GET', $path, null, $headers); }
    public function post(string $path, ?array $json = null): Response { return $this->call('POST', $path, $json ?? []); }
    public function put(string $path, array $json): Response { return $this->call('PUT', $path, $json); }
    public function patch(string $path, array $json): Response { return $this->call('PATCH', $path, $json); }
    public function delete(string $path): Response { return $this->call('DELETE', $path); }

    public function login(): self
    {
        check($this->post('/api/auth/login', ['password' => TEST_PASSWORD])->status === 200, 'Anmeldung');
        return $this;
    }

    /** @return array<string,mixed> */
    public function profile(string $role): array
    {
        foreach ($this->get('/api/profiles')->data() as $p) {
            if ($p['role'] === $role) {
                return $p;
            }
        }
        throw new RuntimeException("kein Profil $role");
    }

    public function asChild(): self
    {
        $this->login();
        check($this->post('/api/auth/profile', ['profile_id' => $this->profile('child')['id']])->status === 200, 'Kind wählen');
        return $this;
    }

    public function asParent(bool $remember = false): self
    {
        $this->login();
        $r = $this->post('/api/auth/profile', ['profile_id' => $this->profile('parent')['id'], 'pin' => TEST_PIN, 'remember' => $remember]);
        check($r->status === 200, 'Elternteil wählen: ' . $r->body);
        return $this;
    }

    /** Gerät als Küchen-Display einrichten (mit der PIN des ersten Elternteils). */
    public function asKitchen(): self
    {
        $this->login();
        $r = $this->post('/api/auth/kitchen', ['profile_id' => $this->profile('parent')['id'], 'pin' => TEST_PIN]);
        check($r->status === 200, 'Küchen-Display einrichten: ' . $r->body);
        return $this;
    }
}

final class Clock
{
    public function __construct(public int $now)
    {
    }

    public function __invoke(): int
    {
        return $this->now;
    }
}

final class TestFailure extends RuntimeException
{
}

function check(bool $condition, string $what = ''): void
{
    if (!$condition) {
        throw new TestFailure($what ?: 'Bedingung nicht erfüllt');
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new TestFailure(($what ? "$what: " : '') . 'erwartet ' . var_export($expected, true) . ', bekommen ' . var_export($actual, true));
    }
}

/** Frische App mit leerer Datenbank; die erste Elternteil-PIN ist TEST_PIN. */
function new_app(?Clock $clock = null, array $overrides = []): App
{
    $dir = sys_get_temp_dir() . '/fd-test-' . bin2hex(random_bytes(6));
    $config = Config::fromArray($overrides + [
        'db_path' => "$dir/test.db",
        'seed_file' => null,
        'family_password_hash' => password_hash(TEST_PASSWORD, PASSWORD_DEFAULT, ['cost' => 4]),
        'backup_token_hash' => hash('sha256', TEST_BACKUP_TOKEN),
        'secure_cookies' => true,
    ], $dir);
    $GLOBALS['push_sent'] = [];
    $transport = static function (string $url, array $headers, string $body): int {
        $GLOBALS['push_sent'][] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        return $GLOBALS['push_status'] ?? 201;
    };
    $app = new App($config, $clock ?? new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin')), null, $transport);
    $app->pdo->prepare("UPDATE profiles SET pin_hash = ? WHERE id = (SELECT MIN(id) FROM profiles WHERE role = 'parent')")
        ->execute([password_hash(TEST_PIN, PASSWORD_DEFAULT, ['cost' => 4])]);
    return $app;
}

function client(?App $app = null): Client
{
    return new Client($app ?? new_app());
}

// --- Lauf ---------------------------------------------------------------------

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require $file;
}
$tests = array_filter(get_defined_functions()['user'], fn ($f) => str_starts_with($f, 'test_'));
$failed = 0;
foreach ($tests as $test) {
    try {
        $test();
        echo '.';
    } catch (Throwable $e) {
        $failed++;
        echo "\nFEHLER $test: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
echo "\n" . count($tests) . ' Tests, ' . $failed . " fehlgeschlagen\n";
exit($failed ? 1 : 0);
