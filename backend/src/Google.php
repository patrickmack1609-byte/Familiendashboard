<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Google-Kalender „Familie“: lesen, anlegen, ändern, löschen.
 *
 * Zugang über ein Dienstkonto (Service Account) von Google: Der Kalender wird mit der
 * E-Mail-Adresse des Dienstkontos geteilt („Änderungen an Terminen vornehmen“), der
 * Schlüssel liegt als JSON-Datei in data/ (nicht im Web, nicht im Git). So braucht es
 * keine Anmeldung im Browser und kein Token, das nach einigen Tagen abläuft.
 * Einrichtung: docs/google-kalender.md.
 *
 * Weil der Webspace keine Hintergrunddienste hat, wird beim Aufruf gelesen und für
 * zwei Minuten zwischengespeichert. Ist Google kurz nicht erreichbar, gilt der letzte Stand.
 */
final class GoogleCalendar implements CalendarSource
{
    private const API = 'https://www.googleapis.com/calendar/v3';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const SCOPE = 'https://www.googleapis.com/auth/calendar.events';
    private const CACHE_SECONDS = 120;

    /** @var \Closure(string,string,array<string,string>,string):array{0:int,1:string} */
    private \Closure $http;

    /**
     * @param array<string,int> $people  Vorname (klein) => Profil-ID, für die Zeile „Personen: …“
     * @param (\Closure(string,string,array<string,string>,string):array{0:int,1:string})|null $http  nur für Tests
     */
    public function __construct(
        private readonly string $calendarId,
        private readonly string $keyFile,
        private readonly string $cacheDir,
        private readonly DateTimeZone $tz,
        private readonly array $people,
        ?\Closure $http = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->http = $http ?? self::curl(...);
    }

    // --- Lesen -------------------------------------------------------------------------

    public function events(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $key = $start->format('U') . '-' . $end->format('U');
        $cacheFile = $this->cacheDir . '/termine-' . hash('sha256', $this->calendarId . $key) . '.json';
        $cached = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && $cached['at'] > $this->now() - self::CACHE_SECONDS) {
            $items = $cached['items'];
        } else {
            try {
                $items = [];
                $page = null;
                do {
                    $data = $this->request('GET', '/events', [
                        'singleEvents' => 'true', 'orderBy' => 'startTime', 'maxResults' => '2500',
                        'timeMin' => $start->format(DATE_RFC3339), 'timeMax' => $end->format(DATE_RFC3339),
                        'timeZone' => $this->tz->getName(),
                    ] + ($page ? ['pageToken' => $page] : []));
                    array_push($items, ...($data['items'] ?? []));
                    $page = $data['nextPageToken'] ?? null;
                } while ($page);
                $this->writeCache($cacheFile, ['at' => $this->now(), 'items' => $items]);
            } catch (HttpError $err) {
                if (!is_array($cached)) {
                    throw $err;
                }
                error_log('Google-Kalender nicht erreichbar, zeige letzten Stand: ' . $err->getMessage());
                $items = $cached['items'];
            }
        }
        $out = [];
        foreach ($items as $item) {
            $e = $this->toEvent($item);
            if ($e && $e->start >= $start && $e->start < $end) {
                $out[] = $e;
            }
        }
        usort($out, fn (Event $a, Event $b) => $a->start <=> $b->start);
        return $out;
    }

    /** @param array<string,mixed> $g */
    private function toEvent(array $g): ?Event
    {
        if (($g['status'] ?? '') === 'cancelled' || !isset($g['id'], $g['start'])) {
            return null;
        }
        $allDay = isset($g['start']['date']);
        $start = $allDay ? new DateTimeImmutable($g['start']['date'], $this->tz) : (new DateTimeImmutable($g['start']['dateTime']))->setTimezone($this->tz);
        $end = $allDay ? new DateTimeImmutable($g['end']['date'] ?? $g['start']['date'], $this->tz)
            : (new DateTimeImmutable($g['end']['dateTime'] ?? $g['start']['dateTime']))->setTimezone($this->tz);
        [$description, $ids] = $this->splitPeople((string) ($g['description'] ?? ''));
        return new Event('g-' . $g['id'], (string) ($g['summary'] ?? '(ohne Titel)'), $start, $end, $allDay,
            (string) ($g['location'] ?? ''), $description, 'familie', $ids, '',
            recurring: isset($g['recurringEventId']), editable: true);
    }

    /**
     * Die Zeile „Personen: Frieda, Valeria“ in der Beschreibung sagt, wen ein Termin betrifft
     * (so wurden die Termine aus Klender übernommen). Ohne die Zeile: ganze Familie.
     * @return array{0:string,1:list<int>}
     */
    private function splitPeople(string $description): array
    {
        $ids = [];
        $text = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $description)));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $kept = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (preg_match('/^\s*Personen\s*:\s*(.+)$/iu', $line, $m)) {
                foreach (preg_split('/\s*(?:,|;|\bund\b|&)\s*/iu', trim($m[1])) ?: [] as $name) {
                    $id = $this->people[mb_strtolower(trim($name))] ?? null;
                    if ($id !== null && !in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
                continue;
            }
            $kept[] = $line;
        }
        // Alle genannt = ganze Familie
        if ($ids && count($ids) === count(array_unique($this->people))) {
            $ids = [];
        }
        return [trim(implode("\n", $kept)), $ids];
    }

    // --- Schreiben ---------------------------------------------------------------------

    /**
     * @param array{title:string,start:DateTimeImmutable,end:DateTimeImmutable,all_day:bool,ids:list<int>,location:string,description:string} $in
     * @return string Termin-ID der App („g-…“)
     */
    public function create(array $in): string
    {
        $g = $this->request('POST', '/events', [], $this->body($in, false));
        $this->forget();
        return 'g-' . $g['id'];
    }

    /** Nur diesen Termin ändern (bei einer Serie: nur dieses eine Mal). */
    public function update(string $googleId, array $in): void
    {
        $this->request('PATCH', '/events/' . rawurlencode($googleId), [], $this->body($in, true));
        $this->forget();
    }

    /** Löschen; $series = bei einem Serientermin die ganze Serie. */
    public function delete(string $googleId, bool $series = false): void
    {
        if ($series) {
            $g = $this->request('GET', '/events/' . rawurlencode($googleId));
            $googleId = (string) ($g['recurringEventId'] ?? $googleId);
        }
        $this->request('DELETE', '/events/' . rawurlencode($googleId));
        $this->forget();
    }

    /**
     * @param bool $patch  beim Ändern das jeweils andere Feld (date/dateTime) ausdrücklich leeren,
     *                     sonst bliebe aus ganztägig + Uhrzeit ein ungültiger Termin
     * @return array<string,mixed>
     */
    private function body(array $in, bool $patch): array
    {
        $names = array_flip($this->people);
        $people = array_values(array_filter(array_map(fn (int $id) => isset($names[$id]) ? self::nice($names[$id]) : null, $in['ids'])));
        $description = trim($in['description'] . ($people ? "\nPersonen: " . implode(', ', $people) : ''));
        $zone = $this->tz->getName();
        $when = $in['all_day']
            ? ['start' => ['date' => $in['start']->format('Y-m-d'), 'dateTime' => null],
               'end' => ['date' => $in['end']->format('Y-m-d'), 'dateTime' => null]]
            : ['start' => ['dateTime' => $in['start']->format(DATE_RFC3339), 'timeZone' => $zone, 'date' => null],
               'end' => ['dateTime' => $in['end']->format(DATE_RFC3339), 'timeZone' => $zone, 'date' => null]];
        if (!$patch) {
            $when = array_map(fn (array $w) => array_filter($w, fn ($v) => $v !== null), $when);
        }
        return ['summary' => $in['title'], 'location' => $in['location'], 'description' => $description] + $when;
    }

    private static function nice(string $name): string
    {
        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    // --- Verbindung --------------------------------------------------------------------

    /**
     * @param array<string,string> $query
     * @param array<string,mixed>|null $json
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $json = null): array
    {
        $url = self::API . '/calendars/' . rawurlencode($this->calendarId) . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Authorization' => 'Bearer ' . $this->token(), 'Accept' => 'application/json'];
        $body = '';
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        [$status, $answer] = ($this->http)($method, $url, $headers, $body);
        if ($status === 404 || $status === 410) {
            throw new HttpError(404, 'Termin im Google-Kalender nicht gefunden (schon gelöscht?)');
        }
        if ($status === 403) {
            throw new HttpError(502, 'Google-Kalender: keine Berechtigung. Ist der Kalender mit dem Dienstkonto geteilt („Änderungen an Terminen vornehmen“)?');
        }
        if ($status < 200 || $status >= 300) {
            throw new HttpError(502, "Google-Kalender nicht erreichbar (Fehler $status)");
        }
        return $answer === '' ? [] : (array) json_decode($answer, true);
    }

    /** Zugangsschlüssel für eine Stunde: signierte Anfrage (JWT) des Dienstkontos. */
    private function token(): string
    {
        $file = $this->cacheDir . '/token.json';
        $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['exp'] ?? 0) > $this->now() + 60) {
            return (string) $cached['token'];
        }
        $key = is_file($this->keyFile) ? json_decode((string) file_get_contents($this->keyFile), true) : null;
        if (!is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
            throw new HttpError(502, 'Google-Kalender: Schlüsseldatei des Dienstkontos fehlt oder ist ungültig');
        }
        $now = $this->now();
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64((string) json_encode([
            'iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600,
        ]));
        if (!openssl_sign($unsigned, $signature, (string) $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new HttpError(502, 'Google-Kalender: Schlüssel des Dienstkontos lässt sich nicht verwenden');
        }
        [$status, $answer] = ($this->http)('POST', self::TOKEN_URL, ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . $b64($signature)]));
        $data = json_decode($answer, true);
        if ($status !== 200 || !is_array($data) || empty($data['access_token'])) {
            throw new HttpError(502, "Google-Kalender: Anmeldung des Dienstkontos fehlgeschlagen (Fehler $status)");
        }
        $this->writeCache($file, ['token' => $data['access_token'], 'exp' => $now + (int) ($data['expires_in'] ?? 3600)]);
        return (string) $data['access_token'];
    }

    /** Nach einer Änderung sofort neu lesen. */
    private function forget(): void
    {
        foreach (glob($this->cacheDir . '/termine-*.json') ?: [] as $f) {
            @unlink($f);
        }
    }

    private function writeCache(string $file, array $data): void
    {
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0700, true);
        }
        file_put_contents($file . '.tmp', json_encode($data));
        rename($file . '.tmp', $file);
    }

    private function now(): int
    {
        return $this->clock ? (int) ($this->clock)() : time();
    }

    /** @return array{0:int,1:string} */
    private static function curl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => "$k: $v", array_keys($headers), $headers),
        ] + ($body !== '' || in_array($method, ['POST', 'PATCH'], true) ? [CURLOPT_POSTFIELDS => $body] : []));
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$answer === false ? 0 : $status, $answer === false ? '' : (string) $answer];
    }
}
