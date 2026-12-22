<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * KiTa-Speiseplan: was die Kinder mittags in der KiTa essen.
 *
 * Je Kind ist ein Link hinterlegt (Einstellungen), entweder direkt auf eine PDF oder auf die
 * Webseite des Caterers, auf der die PDF verlinkt ist. Der Server holt die PDF alle paar Stunden,
 * gelesen wird sie wie Kontoauszüge und Rechnungen im Browser (PDF.js, public/kita-plan.js), weil
 * der Webspace keinen PDF-Leser hat. Das erste Eltern- oder Küchengerät, das eine neue PDF sieht,
 * schickt die Tage zurück; danach stehen sie für alle in der Datenbank. Alte Wochen bleiben erhalten.
 */
final class Kita
{
    public const MAX_DAYS = 42;
    private const CHECK_SECONDS = 4 * 3600;
    private const RETRY_SECONDS = 1800;
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const KEEP_FILES = 6;

    /** @var \Closure(string):array{0:int,1:string,2:string} Adresse → Status, Inhalt, Weiterleitungsziel */
    private \Closure $http;

    public function __construct(
        private PDO $pdo,
        private string $dir,
        private DateTimeZone $tz,
        private int $now,
        ?\Closure $http = null,
    ) {
        $this->http = $http ?? self::curl(...);
    }

    // --- Lesen -------------------------------------------------------------------------

    /** @return array<string,mixed> Kinder mit Link, Tage im Zeitraum und PDFs, die noch gelesen werden müssen */
    public function range(?string $from, int $days, int $parser): array
    {
        $today = (new DateTimeImmutable('@' . $this->now))->setTimezone($this->tz);
        $from = ($from === null || $from === '') ? $today->modify('-' . ((int) $today->format('N') - 1) . ' days')->format('Y-m-d') : self::date($from);
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new HttpError(400, 'days zwischen 1 und ' . self::MAX_DAYS);
        }
        $to = (new DateTimeImmutable($from, $this->tz))->modify('+' . ($days - 1) . ' days')->format('Y-m-d');
        return [
            'from' => $from, 'to' => $to, 'today' => $today->format('Y-m-d'),
            'children' => $this->sources(),
            'days' => array_map(static fn (array $d) => [
                'profile_id' => (int) $d['profile_id'], 'day' => $d['day'], 'dishes' => json_decode($d['dishes'], true),
                'veggie' => json_decode($d['veggie'], true), 'note' => $d['note'], 'file_id' => $d['file_id'] === null ? null : (int) $d['file_id'],
            ], $this->rows('SELECT * FROM kita_days WHERE day BETWEEN ? AND ? ORDER BY day, profile_id', [$from, $to])),
            'pending' => array_map('intval', array_column(
                $this->rows('SELECT id FROM kita_files WHERE parser < ? ORDER BY id', [$parser]), 'id')),
        ];
    }

    /** @return list<array<string,mixed>> Kinder; url leer = kein Speiseplan hinterlegt */
    public function sources(): array
    {
        return array_map(static fn (array $s) => [
            'profile_id' => (int) $s['id'], 'name' => $s['name'], 'url' => $s['url'] ?? '',
            'checked_at' => $s['checked_at'] === null ? null : (int) $s['checked_at'], 'error' => $s['error'] ?? '',
        ], $this->rows("SELECT p.id, p.name, s.url, s.checked_at, s.error FROM profiles p LEFT JOIN kita_sources s ON s.profile_id = p.id
            WHERE p.role = 'child' ORDER BY p.id"));
    }

    public function file(int $id): string
    {
        $row = $this->fileRow($id);
        $path = $this->path($row['sha256']);
        if (!is_file($path)) {
            throw new HttpError(404, 'PDF nicht gefunden');
        }
        return (string) file_get_contents($path);
    }

    // --- Einstellen ------------------------------------------------------------------------

    public function setUrl(int $profileId, string $url): void
    {
        $url = trim($url);
        if (!$this->rows("SELECT 1 FROM profiles WHERE id = ? AND role = 'child'", [$profileId])) {
            throw new HttpError(404, 'Kind nicht gefunden');
        }
        $old = $this->rows('SELECT url FROM kita_sources WHERE profile_id = ?', [$profileId])[0]['url'] ?? '';
        if ($url === $old) {
            return;
        }
        if ($url !== '') {
            self::checkUrl($url);
        }
        // Neuer Link = andere KiTa oder anderer Caterer: ab heute gilt nur noch der neue Plan
        $today = (new DateTimeImmutable('@' . $this->now))->setTimezone($this->tz)->format('Y-m-d');
        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM kita_days WHERE profile_id = ? AND day >= ?')->execute([$profileId, $today]);
        $this->pdo->prepare('DELETE FROM kita_sources WHERE profile_id = ?')->execute([$profileId]);
        $this->pdo->prepare('UPDATE kita_days SET file_id = NULL WHERE profile_id = ?')->execute([$profileId]);
        $this->pdo->prepare('DELETE FROM kita_files WHERE profile_id = ?')->execute([$profileId]);
        if ($url !== '') {
            $this->pdo->prepare('INSERT INTO kita_sources (profile_id, url) VALUES (?, ?)')->execute([$profileId, $url]);
        }
        $this->pdo->commit();
        $this->removeUnusedFiles();
    }

    // --- PDFs holen ------------------------------------------------------------------------

    /** Neue Speisepläne holen, wenn der letzte Versuch lange genug her ist (oder sofort mit $force). */
    public function refresh(bool $force = false): void
    {
        foreach ($this->rows('SELECT * FROM kita_sources') as $s) {
            $wait = $s['error'] !== '' ? self::RETRY_SECONDS : self::CHECK_SECONDS;
            if (!$force && $s['checked_at'] !== null && (int) $s['checked_at'] > $this->now - $wait) {
                continue;
            }
            // Zeitstempel zuerst weiterschieben, damit nicht zwei Geräte gleichzeitig holen
            $claim = $this->pdo->prepare('UPDATE kita_sources SET checked_at = ? WHERE profile_id = ? AND url = ? AND checked_at IS ?');
            $claim->execute([$this->now, $s['profile_id'], $s['url'], $s['checked_at']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $error = '';
            try {
                foreach ($this->download($s['url']) as $url => $pdf) {
                    $this->store((int) $s['profile_id'], $url, $pdf);
                }
            } catch (HttpError $e) {
                $error = $e->getMessage();
                error_log('KiTa-Speiseplan: ' . $error);
            }
            $this->pdo->prepare('UPDATE kita_sources SET error = ? WHERE profile_id = ? AND url = ?')->execute([$error, $s['profile_id'], $s['url']]);
        }
    }

    /** @return array<string,string> Adresse => PDF-Inhalt */
    private function download(string $url): array
    {
        $body = $this->fetch($url);
        if (str_starts_with(ltrim(substr($body, 0, 1024)), '%PDF')) {
            return [$url => $body];
        }
        $links = self::pdfLinks($body, $url);
        if (!$links) {
            throw new HttpError(502, 'Auf der Webseite ist kein Speiseplan als PDF verlinkt');
        }
        $out = [];
        foreach ($links as $link) {
            $pdf = $this->fetch($link);
            if (str_starts_with(ltrim(substr($pdf, 0, 1024)), '%PDF')) {
                $out[$link] = $pdf;
            }
        }
        if (!$out) {
            throw new HttpError(502, 'Der verlinkte Speiseplan ist keine PDF');
        }
        return $out;
    }

    /**
     * Speiseplan-PDFs auf einer Webseite: verlinkt oder eingebettet (iframe/embed/object), auch über einen
     * PDF-Betrachter, der die Adresse Base64-kodiert mitgibt (WordPress „TNC PDF Viewer“: tnc_pvfw=…).
     * Zuerst zählt der Dateiname, nur wenn keiner passt die Beschriftung. Pläne für Kantinen (mit Preisen),
     * Zertifikate usw. fallen weg.
     * @return list<string> höchstens vier, in der Reihenfolge der Seite
     */
    public static function pdfLinks(string $html, string $base): array
    {
        $attr = static fn (string $tag, string $name): string => preg_match('#\s' . $name . '\s*=\s*(["\'])(.*?)\1#is', $tag, $m)
            ? trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
        preg_match_all('#<a\b[^>]*>(?:(?!</a>).)*</a>|<(?:iframe|embed|object)\b[^>]*>#is', $html, $all);
        $byName = $byLabel = [];
        foreach ($all[0] as $element) {
            $tag = substr($element, 0, (int) strpos($element, '>') + 1);
            $href = $attr($tag, 'href') ?: $attr($tag, 'src') ?: $attr($tag, 'data');
            parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
            if (is_string($query['tnc_pvfw'] ?? null)) {
                parse_str((string) base64_decode(strtr($query['tnc_pvfw'], ' ', '+')), $inner);
                $href = is_string($inner['file'] ?? null) ? $inner['file'] : '';
            }
            $path = (string) parse_url($href, PHP_URL_PATH);
            if (!preg_match('/\.pdf$/i', $path)) {
                continue;
            }
            $name = rawurldecode(basename($path));
            $label = html_entity_decode(strip_tags($element), ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' ' . $attr($tag, 'title');
            $plan = '/speise|men(ü|ue|u)|essensplan/iu';
            if (preg_match('/kantine|preis|bewertung|zertifikat|kennzeichnung|allergen/iu', "$name $label")) {
                continue;
            }
            if (preg_match($plan, $name)) {
                $byName[] = self::absolute($href, $base);
            } elseif (preg_match($plan, $label)) {
                $byLabel[] = self::absolute($href, $base);
            }
        }
        return array_slice(array_values(array_unique($byName ?: $byLabel)), 0, 4);
    }

    private static function absolute(string $href, string $base): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $b = parse_url($base);
        $root = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        return match (true) {
            str_starts_with($href, '//') => $b['scheme'] . ':' . $href,
            str_starts_with($href, '/') => $root . $href,
            default => $root . preg_replace('#[^/]*$#', '', $b['path'] ?? '/') . $href,
        };
    }

    private function fetch(string $url): string
    {
        for ($hop = 0; $hop < 4; $hop++) {
            self::checkUrl($url);
            [$status, $body, $location] = ($this->http)($url);
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = self::absolute($location, $url);
                continue;
            }
            if ($status !== 200) {
                throw new HttpError(502, $status ? "Der Speiseplan ist gerade nicht abrufbar (Fehler $status)" : 'Die Webseite mit dem Speiseplan ist gerade nicht erreichbar');
            }
            if (strlen($body) > self::MAX_BYTES) {
                throw new HttpError(502, 'Die Speiseplan-Datei ist zu groß');
            }
            return $body;
        }
        throw new HttpError(502, 'Der Speiseplan-Link leitet zu oft weiter');
    }

    private static function checkUrl(string $url): void
    {
        $p = parse_url($url);
        if (!is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') === '' || isset($p['user']) || isset($p['port']) || strlen($url) > 500) {
            throw new HttpError(400, 'Bitte einen vollständigen Link eintragen, der mit https:// beginnt');
        }
    }

    /** @return array{0:int,1:string,2:string} */
    private static function curl(string $url): array
    {
        // Nur Adressen im öffentlichen Internet, und genau die geprüfte Adresse benutzen
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return [0, '', ''];
        }
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => ["$host:443:$ip"], CURLOPT_USERAGENT => 'Mozilla/5.0 (Familiendashboard)', CURLOPT_ENCODING => '',
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                $body .= $chunk;
                return strlen($body) > self::MAX_BYTES + 1 ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        return [$ok === false && strlen($body) <= self::MAX_BYTES ? 0 : $status, $body, $location];
    }

    private function store(int $profileId, string $url, string $pdf): void
    {
        $sha = hash('sha256', $pdf);
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new HttpError(500, 'Ordner für Speisepläne kann nicht angelegt werden');
        }
        if (!is_file($this->path($sha))) {
            file_put_contents($this->path($sha), $pdf, LOCK_EX);
        }
        $this->pdo->prepare('INSERT OR IGNORE INTO kita_files (profile_id, sha256, url, fetched_at) VALUES (?, ?, ?, ?)')
            ->execute([$profileId, $sha, $url, $this->now]);
        // Nur die letzten PDFs aufheben; die gelesenen Tage bleiben
        $old = array_column($this->rows('SELECT id FROM kita_files WHERE profile_id = ? ORDER BY id DESC LIMIT -1 OFFSET ' . self::KEEP_FILES, [$profileId]), 'id');
        foreach ($old as $id) {
            $this->pdo->prepare('UPDATE kita_days SET file_id = NULL WHERE file_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM kita_files WHERE id = ?')->execute([$id]);
        }
        $this->removeUnusedFiles();
    }

    private function removeUnusedFiles(): void
    {
        $used = array_column($this->rows('SELECT sha256 FROM kita_files'), 'sha256');
        foreach (glob($this->dir . '/*.pdf') ?: [] as $file) {
            if (!in_array(basename($file, '.pdf'), $used, true)) {
                @unlink($file);
            }
        }
    }

    // --- Gelesene Tage speichern --------------------------------------------------------------

    /** @param array<string,mixed> $body parser (Version), days: [{day, dishes, veggie, note}] */
    public function savePlan(int $fileId, array $body): int
    {
        $file = $this->fileRow($fileId);
        $parser = $body['parser'] ?? null;
        $list = $body['days'] ?? null;
        if (!is_int($parser) || $parser < 1 || !is_array($list) || count($list) > 70) {
            throw new HttpError(400, 'parser und days erwartet');
        }
        $days = [];
        foreach ($list as $d) {
            $day = self::date(is_array($d) ? (string) ($d['day'] ?? '') : '');
            $dishes = self::texts($d['dishes'] ?? []);
            $veggie = self::texts($d['veggie'] ?? []);
            $note = mb_substr(trim(is_string($d['note'] ?? null) ? $d['note'] : ''), 0, 200);
            if ($dishes || $veggie || $note !== '') {
                $days[$day] = [$dishes, $veggie, $note];
            }
        }
        $this->pdo->beginTransaction();
        if ($days) {
            // Ein neuerer Plan ersetzt den älteren für seinen Zeitraum; ein älterer überschreibt nie einen neueren
            $this->pdo->prepare('DELETE FROM kita_days WHERE profile_id = ? AND day BETWEEN ? AND ? AND (file_id IS NULL OR file_id <= ?)')
                ->execute([$file['profile_id'], min(array_keys($days)), max(array_keys($days)), $fileId]);
            $insert = $this->pdo->prepare('INSERT OR IGNORE INTO kita_days (profile_id, day, dishes, veggie, note, file_id) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($days as $day => [$dishes, $veggie, $note]) {
                $insert->execute([$file['profile_id'], $day, json_encode($dishes, JSON_UNESCAPED_UNICODE), json_encode($veggie, JSON_UNESCAPED_UNICODE), $note, $fileId]);
            }
        }
        $this->pdo->prepare('UPDATE kita_files SET parser = ? WHERE id = ?')->execute([$parser, $fileId]);
        $this->pdo->prepare('UPDATE kita_sources SET error = ? WHERE profile_id = ?')
            ->execute([$days ? '' : 'Der neue Speiseplan ließ sich nicht automatisch lesen', $file['profile_id']]);
        $this->pdo->commit();
        return count($days);
    }

    /** @return list<string> */
    private static function texts(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? array_slice($v, 0, 12) : [] as $t) {
            $t = is_string($t) ? mb_substr(trim($t), 0, 200) : '';
            if ($t !== '') {
                $out[] = $t;
            }
        }
        return $out;
    }

    private static function date(string $value): string
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            throw new HttpError(400, 'Datum im Format JJJJ-MM-TT');
        }
        return $value;
    }

    /** @return array<string,mixed> */
    private function fileRow(int $id): array
    {
        return $this->rows('SELECT * FROM kita_files WHERE id = ?', [$id])[0] ?? throw new HttpError(404, 'Speiseplan nicht gefunden');
    }

    private function path(string $sha): string
    {
        return $this->dir . '/' . $sha . '.pdf';
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
