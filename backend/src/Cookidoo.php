<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/** Anmeldung bei Cookidoo ist abgelaufen oder falsch: ohne neue Anmeldung geht es nicht weiter. */
final class CookidooLoginError extends \RuntimeException
{
}

/**
 * Wochenplan aus Cookidoo („Meine Woche“) in den Essensplan übernehmen. Nur lesend: in Cookidoo wird nie etwas geändert.
 *
 * Eine offizielle Schnittstelle gibt es nicht. Der Ablauf (Anmeldung wie die Cookidoo-App, Adresse aus
 * planning/.well-known/home) folgt dem Projekt github.com/miaucl/cookidoo-api und kann jederzeit ausfallen.
 * Die App nennt sich dabei ehrlich „Familiendashboard“; lehnt Cookidoo das ab, wird nichts umgangen, sondern gemeldet.
 *
 * Das Passwort wird nicht gespeichert: backend/bin/cookidoo-anmelden.php tauscht es einmalig gegen Schlüssel,
 * die in data/cookidoo.json liegen (nie im Git, nicht im Web, nicht in der Datenbank).
 */
final class Cookidoo
{
    private const LOGIN = 'https://ciam.prod.cookidoo.vorwerk-digital.com';
    private const SITE = 'https://cookidoo.de';
    private const LANG = 'de-DE';
    private const CLIENT_ID = 'mobile-android';
    private const REDIRECT = 'com.vorwerk.cookidoo://code-grant';
    private const AGENT = 'User-Agent: Familiendashboard (privat)';
    private const MAX_BYTES = 3 * 1024 * 1024;
    /** Diese und die nächsten drei Wochen */
    public const WEEKS = 4;
    private const EVERY = 3 * 3600;
    private const RETRY = 3600;
    /** Cookidoo lehnt ab oder bremst: lange in Ruhe lassen */
    private const RETRY_REFUSED = 12 * 3600;
    private const MANUAL = 60;
    public const BY = 'Cookidoo';
    /** Cookidoo kennt nur Tage, keine Mahlzeiten: neue Gerichte stehen beim Abendessen */
    private const SLOT = 'abend';

    /** @var \Closure(string,string,list<string>,?array<string,string>):array{0:int,1:string,2:string} Status, Inhalt, Weiterleitungsziel */
    private \Closure $http;

    /** @param \Closure(array<string,string>):mixed $notify Mitteilung an die Eltern */
    public function __construct(
        private PDO $pdo,
        private string $keyFile,
        private string $photoDir,
        private DateTimeImmutable $now,
        private \Closure $notify,
        ?\Closure $http = null,
    ) {
        $this->http = $http ?? self::curl();
    }

    // --- Stand --------------------------------------------------------------------------------

    public function active(): bool
    {
        return is_file($this->keyFile);
    }

    /** @return array{active:bool,last_ok:?int,error:string} */
    public function status(): array
    {
        $s = $this->state();
        return ['active' => $this->active(), 'last_ok' => $s['last_ok'] ?? null, 'error' => (string) ($s['error'] ?? '')];
    }

    // --- Anmelden -----------------------------------------------------------------------------

    /** Einmalig anmelden (OAuth mit PKCE). Das Passwort geht nur an die Anmeldeseite von Vorwerk und wird nicht gespeichert. */
    public function login(string $email, #[\SensitiveParameter] string $password): void
    {
        $verifier = self::random(48);
        $state = self::random(12);
        $oidc = $this->oidc();
        $url = $oidc['authorization_endpoint'] . '?' . http_build_query([
            'response_type' => 'code', 'client_id' => self::CLIENT_ID, 'redirect_uri' => self::REDIRECT, 'market' => 'de',
            'scope' => 'openid profile email offline offline_access', 'state' => $state,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'ui_locales' => self::LANG,
        ]);
        [$status, $page, $target] = $this->request('GET', $url);
        for ($hop = 0; $hop < 10 && $target !== '' && $status >= 300 && $status < 400; $hop++) {
            [$status, $page, $target] = $this->request('GET', $target);
        }
        self::expect($status, 'Die Anmeldeseite von Cookidoo');
        if (!preg_match('/<input[^>]*name=["\']requestId["\'][^>]*value=["\']([^"\']+)["\']/', $page, $m)
            && !preg_match('/<input[^>]*value=["\']([^"\']+)["\'][^>]*name=["\']requestId["\']/', $page, $m)) {
            throw new \RuntimeException('Die Anmeldeseite von Cookidoo sieht anders aus als erwartet');
        }
        $form = ['requestId' => html_entity_decode($m[1]), 'username' => $email, 'password' => $password];
        [$status, , $target] = $this->request('POST', self::LOGIN . '/login-srv/login', [], $form);
        for ($hop = 0; $hop < 10 && $target !== '' && !str_starts_with($target, self::REDIRECT); $hop++) {
            // Die laufende Anmeldung verlässt den Anmelde-Server nie
            if (!str_starts_with($target, self::LOGIN . '/')) {
                throw new \RuntimeException('Cookidoo hat die Anmeldung nicht angenommen. Meist ist E-Mail oder Passwort vertippt, bitte noch einmal versuchen');
            }
            [$status, , $target] = $this->request('GET', $target);
        }
        if ($status === 403 || $status === 429 || $status >= 500 || $status === 0) {
            self::expect($status, 'Die Anmeldung bei Cookidoo');
        }
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        if (!str_starts_with($target, self::REDIRECT) || !is_string($query['code'] ?? null)) {
            throw new CookidooLoginError('E-Mail oder Passwort stimmt nicht');
        }
        if (($query['state'] ?? '') !== $state) {
            throw new \RuntimeException('Die Antwort von Cookidoo passt nicht zur Anmeldung');
        }
        $this->fetchKeys($oidc['token_endpoint'], ['grant_type' => 'authorization_code', 'code' => $query['code'],
            'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier, 'client_id' => self::CLIENT_ID]);
        $this->saveState(['error' => '', 'refused' => false, 'login' => false]);
    }

    public function logout(): void
    {
        if ($this->active() && !unlink($this->keyFile)) {
            throw new \RuntimeException('data/cookidoo.json lässt sich nicht löschen');
        }
        $this->saveState(['error' => '', 'refused' => false, 'login' => false]);
    }

    /** @return array<string,string> */
    private function oidc(): array
    {
        $doc = $this->json(self::LOGIN . '/.well-known/openid-configuration', 'Die Anmeldung bei Cookidoo');
        foreach (['authorization_endpoint', 'token_endpoint'] as $key) {
            // Passwort und Schlüssel gehen nur an den Anmelde-Server von Vorwerk
            if (!str_starts_with((string) ($doc[$key] ?? ''), self::LOGIN . '/')) {
                throw new \RuntimeException('Die Anmeldung bei Cookidoo hat sich geändert');
            }
        }
        return $doc;
    }

    /** @param array<string,string> $form */
    private function fetchKeys(string $url, #[\SensitiveParameter] array $form, string $oldRefresh = ''): string
    {
        [$status, $body] = $this->request('POST', $url, ['Accept: application/json'], $form);
        if ($status === 400 || $status === 401) {
            throw new CookidooLoginError('Die Anmeldung bei Cookidoo ist abgelaufen');
        }
        self::expect($status, 'Die Anmeldung bei Cookidoo');
        $keys = json_decode($body, true);
        $refresh = $keys['refresh_token'] ?? $oldRefresh;
        if (!is_string($keys['access_token'] ?? null) || !is_string($refresh) || $refresh === '') {
            throw new \RuntimeException('Cookidoo hat bei der Anmeldung unerwartet geantwortet');
        }
        $data = json_encode(['access' => $keys['access_token'], 'refresh' => $refresh,
            'expires' => $this->now->getTimestamp() + (int) ($keys['expires_in'] ?? 43200)], JSON_THROW_ON_ERROR);
        // Erst vollständig schreiben, dann austauschen: der alte Schlüssel gilt nach dem Erneuern oft nicht mehr
        $tmp = $this->keyFile . '.neu';
        @unlink($tmp);
        $old = umask(0077);
        $ok = file_put_contents($tmp, $data) === strlen($data) && rename($tmp, $this->keyFile);
        umask($old);
        if (!$ok) {
            throw new \RuntimeException('Der Zugang zu Cookidoo lässt sich nicht speichern (Ordner data/)');
        }
        return $keys['access_token'];
    }

    private function accessKey(bool $renew = false): string
    {
        $keys = json_decode((string) @file_get_contents($this->keyFile), true);
        if (!is_string($keys['access'] ?? null) || !is_string($keys['refresh'] ?? null)) {
            throw new CookidooLoginError('Die Anmeldung bei Cookidoo fehlt');
        }
        if (!$renew && $this->now->getTimestamp() < (int) ($keys['expires'] ?? 0) - 300) {
            return $keys['access'];
        }
        return $this->fetchKeys($this->oidc()['token_endpoint'],
            ['grant_type' => 'refresh_token', 'refresh_token' => $keys['refresh'], 'client_id' => self::CLIENT_ID], $keys['refresh']);
    }

    // --- Abgleich -----------------------------------------------------------------------------

    /** Abgleichen, wenn es wieder so weit ist (oder gleich mit $manual, höchstens einmal je Minute). true = ist gelaufen */
    public function sync(bool $manual = false): bool
    {
        if (!$this->active()) {
            return false;
        }
        $s = $this->state();
        if (!$manual && ($s['login'] ?? false)) {
            return false;   // wartet auf eine neue Anmeldung
        }
        $wait = $manual ? self::MANUAL : (($s['refused'] ?? false) ? self::RETRY_REFUSED : (($s['error'] ?? '') !== '' ? self::RETRY : self::EVERY));
        // Zeitstempel zuerst weiterschieben, damit nie zwei Geräte gleichzeitig abgleichen
        $now = $this->now->getTimestamp();
        $this->pdo->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('cookidoo_start', '0')");
        $claim = $this->pdo->prepare("UPDATE settings SET value = ? WHERE key = 'cookidoo_start' AND CAST(value AS INTEGER) <= ?");
        $claim->execute([(string) $now, $now - $wait]);
        if ($claim->rowCount() !== 1) {
            return false;
        }
        try {
            try {
                $plan = $this->fetchPlan($this->accessKey());
            } catch (CookidooLoginError) {
                $plan = $this->fetchPlan($this->accessKey(renew: true));   // Schlüssel vorzeitig ungültig: einmal erneuern
            }
            $this->apply($plan);
            $this->saveState(['last_ok' => $now, 'error' => '', 'refused' => false, 'login' => false]);
        } catch (CookidooLoginError $e) {
            $this->saveState(['error' => $e->getMessage(), 'login' => true] + $s);
            if (!($s['login'] ?? false)) {
                ($this->notify)(['title' => '🍽️ Cookidoo neu verbinden', 'body' => $e->getMessage() . '. Der Essensplan wird bis dahin nicht mehr aufgefüllt.',
                    'url' => '/#essen', 'tag' => 'cookidoo']);
            }
        } catch (\RuntimeException $e) {
            error_log('Cookidoo: ' . $e->getMessage());
            $this->saveState(['error' => $e->getMessage(), 'refused' => in_array($e->getCode(), [403, 429], true)] + $s);
        }
        return true;
    }

    /** @return array{from:string,to:string,recipes:array<string,array{day:string,id:string,title:string,photo:string}>} */
    private function fetchPlan(#[\SensitiveParameter] string $key): array
    {
        $auth = ["Authorization: Bearer $key"];
        $links = $this->json(self::SITE . '/planning/.well-known/home', 'Cookidoo')['_links'] ?? null;
        $link = $links['planning:api-my-week-from-date'] ?? null;
        $href = is_array($link) ? (string) ($link['href'] ?? $link[0]['href'] ?? '') : '';
        // Nur der Pfad zählt: der Schlüssel geht immer an cookidoo.de
        $path = preg_replace(['#^https?://[^/]+#', '#\{[?&].*$#', '#\{/#'], ['', '', '/{'], $href);
        $path = str_replace('{lang}', self::LANG, $path);
        if (!str_starts_with($path, '/') || substr_count($path, '{') !== 1 || !str_contains($path, '{dayKey}')) {
            throw new \RuntimeException('Cookidoo hat den Wochenplan umgebaut, die App muss angepasst werden');
        }
        $monday = $this->now->setTime(0, 0)->modify('-' . ((int) $this->now->format('N') - 1) . ' days');
        $recipes = [];
        for ($w = 0; $w < self::WEEKS; $w++) {
            $from = $monday->modify("+$w weeks")->format('Y-m-d');
            $to = $monday->modify("+$w weeks +6 days")->format('Y-m-d');
            $days = $this->json(self::SITE . str_replace('{dayKey}', $from, $path), 'Der Wochenplan in Cookidoo', $auth)['myDays'] ?? null;
            if (!is_array($days)) {
                throw new \RuntimeException('Der Wochenplan in Cookidoo sieht anders aus als erwartet');
            }
            foreach ($days as $d) {
                $day = $d['dayKey'] ?? null;
                if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !is_array($d['recipes'] ?? [])) {
                    throw new \RuntimeException('Der Wochenplan in Cookidoo sieht anders aus als erwartet');
                }
                if ($day < $from || $day > $to) {
                    continue;
                }
                foreach ([...($d['recipes'] ?? []), ...(array) ($d['customerRecipes'] ?? [])] as $r) {
                    $id = $r['id'] ?? null;
                    $title = is_string($r['title'] ?? null) ? mb_substr(trim($r['title']), 0, 80) : '';
                    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || $title === '') {
                        throw new \RuntimeException('Ein Rezept im Wochenplan von Cookidoo ist nicht lesbar');
                    }
                    $images = is_array($r['assets']['images'] ?? null) ? $r['assets']['images'] : [];
                    $photo = $images['square'] ?? $images['portrait'] ?? $images['landscape'] ?? '';
                    $recipes["$day $id"] = ['day' => $day, 'id' => $id, 'title' => $title, 'photo' => is_string($photo) ? $photo : ''];
                }
                // Selbst angelegte Rezepte kommen meist nur als Nummer: den Namen dazu holen
                foreach ((array) ($d['customerRecipeIds'] ?? []) as $id) {
                    if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) && !isset($recipes["$day $id"])) {
                        $recipes["$day $id"] = ['day' => $day, 'id' => $id, 'title' => $this->ownRecipeTitle($id, $auth), 'photo' => ''];
                    }
                }
            }
        }
        return ['from' => $monday->format('Y-m-d'), 'to' => $monday->modify('+' . (self::WEEKS * 7 - 1) . ' days')->format('Y-m-d'), 'recipes' => $recipes];
    }

    /** @var array<string,string> */
    private array $ownTitles = [];

    /** @param list<string> $auth */
    private function ownRecipeTitle(string $id, array $auth): string
    {
        if (!isset($this->ownTitles[$id])) {
            $stmt = $this->pdo->prepare('SELECT title FROM cookidoo_meals WHERE recipe_id = ? LIMIT 1');
            $stmt->execute([$id]);
            $title = $stmt->fetchColumn();
            if ($title === false) {
                [$status, $body] = $this->request('GET', self::SITE . '/created-recipes/' . self::LANG . "/$id",
                    [...$auth, 'Accept: application/vnd.vorwerk.customer-recipe.full+json, application/json']);
                $r = $status === 200 ? json_decode($body, true) : null;
                $title = $r['recipeContent']['name'] ?? $r['recipeContent']['title'] ?? $r['title'] ?? $r['name'] ?? '';
            }
            $title = is_string($title) ? mb_substr(trim($title), 0, 80) : '';
            $this->ownTitles[$id] = $title !== '' ? $title : 'Eigenes Rezept';
        }
        return $this->ownTitles[$id];
    }

    /**
     * Plan übernehmen. Je Tag und Rezept merkt sich cookidoo_meals, was daraus wurde:
     *  - neu in Cookidoo → kommt in den Essensplan
     *  - in Cookidoo auf einen anderen Tag gelegt → wandert mit (samt Notiz, Mahlzeit, eigenem Namen)
     *  - in Cookidoo gelöscht → verschwindet, außer es wurde in der App geändert
     *  - in der App geändert oder gelöscht → bleibt so, der Abgleich fasst es nicht mehr an
     * @param array{from:string,to:string,recipes:array<string,array{day:string,id:string,title:string,photo:string}>} $plan
     */
    private function apply(array $plan): void
    {
        $images = [];
        foreach ($plan['recipes'] as $r) {
            $images[$r['id']] ??= $this->image($r);   // Fotos vor der Transaktion laden
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT c.*, m.day AS meal_day, m.slot, m.title AS meal_title, m.note, m.created_by
                FROM cookidoo_meals c LEFT JOIN meals m ON m.id = c.meal_id WHERE c.day BETWEEN ? AND ?');
            $stmt->execute([$plan['from'], $plan['to']]);
            $known = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $known["{$row['day']} {$row['recipe_id']}"] = $row;
            }
            $new = array_diff_key($plan['recipes'], $known);
            foreach (array_diff_key($known, $plan['recipes']) as $row) {
                if ($row['meal_id'] === null || $row['created_by'] !== self::BY) {
                    continue;   // in der App gelöscht oder schon vorher dort eingetragen
                }
                $target = null;
                foreach ($new as $key => $r) {
                    if ($r['id'] === $row['recipe_id'] && $row['meal_day'] === $row['day']) {
                        $target = $key;
                        break;
                    }
                }
                if ($target !== null) {
                    $this->pdo->prepare('UPDATE meals SET day = ? WHERE id = ?')->execute([$new[$target]['day'], $row['meal_id']]);
                    $this->pdo->prepare('UPDATE cookidoo_meals SET day = ? WHERE day = ? AND recipe_id = ?')
                        ->execute([$new[$target]['day'], $row['day'], $row['recipe_id']]);
                    unset($new[$target]);
                } elseif ($row['meal_day'] === $row['day'] && $row['slot'] === self::SLOT && $row['meal_title'] === $row['title'] && $row['note'] === '') {
                    $this->pdo->prepare('DELETE FROM meals WHERE id = ?')->execute([$row['meal_id']]);
                    $this->pdo->prepare('DELETE FROM cookidoo_meals WHERE day = ? AND recipe_id = ?')->execute([$row['day'], $row['recipe_id']]);
                }
            }
            foreach ($new as $r) {
                // Steht das Gericht an dem Tag schon im Essensplan (z. B. aus einem Kinderwunsch), nicht doppelt eintragen
                $same = $this->pdo->prepare('SELECT id, title FROM meals WHERE day = ? AND id NOT IN (SELECT meal_id FROM cookidoo_meals WHERE meal_id IS NOT NULL)');
                $same->execute([$r['day']]);
                $mealId = null;
                foreach ($same->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    if (mb_strtolower($m['title']) === mb_strtolower($r['title'])) {
                        $mealId = (int) $m['id'];
                        break;
                    }
                }
                if ($mealId === null) {
                    $this->pdo->prepare('INSERT INTO meals (day, slot, title, image, created_by) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$r['day'], self::SLOT, $r['title'], $images[$r['id']], self::BY]);
                    $mealId = (int) $this->pdo->lastInsertId();
                }
                $this->pdo->prepare('INSERT INTO cookidoo_meals (day, recipe_id, title, meal_id) VALUES (?, ?, ?, ?)')
                    ->execute([$r['day'], $r['id'], $r['title'], $mealId]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    // --- Fotos --------------------------------------------------------------------------------

    /** @param array{id:string,title:string,photo:string} $r Foto des Gerichts (einmal geladen, dann vom eigenen Server), sonst ein Emoji */
    private function image(array $r): string
    {
        $emoji = Meals::imageFor($r['title']);
        if (!Recipes::validId($r['id'])) {
            return $emoji;
        }
        $path = "/api/recipes/{$r['id']}/photo";
        if (glob("{$this->photoDir}/{$r['id']}.*")) {
            return $path;
        }
        $url = str_replace('{transformation}', 't_web_shared_recipe_221x240_2x', $r['photo']);
        if (!str_starts_with($url, 'https://assets.tmecosys.com/')) {
            return $emoji;
        }
        [$status, $body] = $this->request('GET', $url);
        $info = $status === 200 ? @getimagesizefromstring($body) : false;
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if ($ext === null || (!is_dir($this->photoDir) && !@mkdir($this->photoDir, 0750, true))
            || @file_put_contents("{$this->photoDir}/{$r['id']}.$ext", $body, LOCK_EX) === false) {
            return $emoji;
        }
        return $path;
    }

    // --- Kleine Helfer ------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function state(): array
    {
        $json = $this->pdo->query("SELECT value FROM settings WHERE key = 'cookidoo_stand'")->fetchColumn();
        $state = is_string($json) ? json_decode($json, true) : null;
        return is_array($state) ? $state : [];
    }

    /** @param array<string,mixed> $changes */
    private function saveState(array $changes): void
    {
        $this->pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('cookidoo_stand', ?)")
            ->execute([json_encode($changes + $this->state(), JSON_UNESCAPED_UNICODE)]);
    }

    /** @param list<string> $headers @return array<string,mixed> */
    private function json(string $url, string $what, array $headers = []): array
    {
        [$status, $body] = $this->request('GET', $url, [...$headers, 'Accept: application/json']);
        if ($status === 401) {
            throw new CookidooLoginError('Die Anmeldung bei Cookidoo ist abgelaufen');
        }
        self::expect($status, $what);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \RuntimeException("$what antwortet anders als erwartet");
        }
        return $data;
    }

    private static function expect(int $status, string $what): void
    {
        if ($status !== 200) {
            throw new \RuntimeException(match (true) {
                $status === 0 => "$what ist gerade nicht erreichbar",
                $status === 403, $status === 429 => "$what lehnt den Zugriff der App ab (Fehler $status)",
                default => "$what ist gerade nicht abrufbar (Fehler $status)",
            }, $status);
        }
    }

    /**
     * @param list<string> $headers
     * @param array<string,string>|null $form
     * @return array{0:int,1:string,2:string}
     */
    private function request(string $method, string $url, array $headers = [], #[\SensitiveParameter] ?array $form = null): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('Cookidoo leitet auf eine unsichere Adresse weiter');
        }
        return ($this->http)($method, $url, [self::AGENT, ...$headers], $form);
    }

    private static function random(int $bytes): string
    {
        return self::base64Url(random_bytes($bytes));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Eine Verbindung für alle Anfragen: die Anmeldung braucht ihre Cookies über mehrere Schritte (nur im Speicher). */
    private static function curl(): \Closure
    {
        $ch = null;
        return static function (string $method, string $url, array $headers, #[\SensitiveParameter] ?array $form) use (&$ch): array {
            $ch ??= curl_init();
            curl_reset($ch);
            $body = '';
            curl_setopt_array($ch, [
                CURLOPT_URL => $url, CURLOPT_HTTPHEADER => $headers, CURLOPT_COOKIEFILE => '', CURLOPT_ENCODING => '',
                CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                    $body .= $chunk;
                    return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
                },
            ]);
            if ($method === 'POST') {
                curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form ?? [])]);
            }
            $ok = curl_exec($ch);
            return [$ok === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL)];
        };
    }
}
