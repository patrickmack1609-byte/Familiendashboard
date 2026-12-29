<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Nächtliches Backup auf Hetzner Storage Share (Nextcloud), direkt von Strato aus per WebDAV.
 *
 * Strato Hosting Basic hat keine Cronjobs. Den Anstoß gibt deshalb das Küchen-Display mit seinem minütlichen Aufruf
 * (/api/reminders/tick), ersatzweise die normale Nutzung der App. Jeder Aufruf arbeitet nur ein kleines Stück ab,
 * der nächste macht dort weiter.
 *
 * Ablage im freigegebenen Ordner: Datenbank/JJJJ/, Belege/, Verdienstnachweise/, Budgetplanung/, Steuererklärung/JJJJ/. Jede Datei wird nach
 * dem Hochladen zurückgeladen und mit der Prüfsumme verglichen. Der Zugang soll dort nur lesen und neu anlegen dürfen;
 * die Klasse überschreibt und löscht dort nie etwas: Hat ein Name schon anderen Inhalt, bekommt die neue Datei einen Zusatz.
 *
 * Auslagern nach 2 Jahren (Archive.php): Auf Strato gelöscht wird erst, wenn die Kopie auf dem Storage Share erneut geprüft
 * ist UND danach eine SSD-Kopie gelaufen ist. Die meldet das Laptop-Skript in SSD-Kopie/letzte.txt.
 *
 * Einrichtung: docs/storage-share.md.
 */
final class ShareBackup
{
    private const STATE = 'share_backup';
    private const LOCK = 'share_backup_lock';
    private const LOCK_SECONDS = 300;
    private const RETRY_SECONDS = 900;
    private const WARN_AFTER_SECONDS = 2 * 86400;
    private const RELEASE_PER_NIGHT = 50;
    public const SSD_MARKER = 'SSD-Kopie/letzte.txt';
    private const FOLDERS = ['belege' => 'Belege', 'verdienstnachweise' => 'Verdienstnachweise', 'budgetplanung' => 'Budgetplanung'];

    private const TAX_FOLDER = 'Steuererklärung';

    /** @var \Closure(string,string,array<string,string>,string):array{0:int,1:string} */
    private \Closure $http;
    /** @var array<string,true> Ordner, die in diesem Lauf schon angelegt wurden */
    private array $made = [];

    /**
     * @param array<string,string> $target url, user, password, folder
     * @param array<string,string> $dirs Art → Ordner der Dateien auf Strato
     * @param \Closure():array<string,list<array<string,mixed>>> $manifests Art → Dateiliste (id, file, sha256, archived, due)
     * @param \Closure():void $prepare einmal je Nacht vorher (Lohn-Postfach, Excel-Abschlüsse)
     * @param \Closure(list<array{kind:string,id:int,sha256:string}>):array<string,mixed> $release Dateien auf Strato löschen
     * @param \Closure(array<string,mixed>):void $notify Mitteilung an die Eltern
     */
    public function __construct(
        private PDO $pdo,
        private array $target,
        private array $dirs,
        private DateTimeImmutable $now,
        private \Closure $manifests,
        private \Closure $prepare,
        private \Closure $release,
        private \Closure $notify,
        ?\Closure $http = null,
    ) {
        $this->http = $http ?? self::curl(...);
    }

    /** @return array<string,mixed> day, db_done, done, last_ok, error, next_try, since, warned */
    public function state(): array
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([self::STATE]);
        $state = json_decode((string) $stmt->fetchColumn(), true);
        return is_array($state) ? $state : [];
    }

    /**
     * Ein Stück weitermachen. $seconds: danach keine neue Datei mehr anfangen. $fromHour: erst ab dieser Uhrzeit. $force: sofort.
     * @return string aus|nichts|wartet|besetzt|weiter|fertig|fehler
     */
    public function run(int $seconds = 15, int $fromHour = 3, bool $force = false): string
    {
        $state = $this->state();
        $now = $this->now->getTimestamp();
        if (!isset($state['since'])) {
            $state['since'] = $now;
            $this->save($state);
        }
        $this->warn($state);
        $today = $this->now->format('Y-m-d');
        if (($state['done'] ?? '') === $today) {
            return 'nichts';
        }
        if (!$force && ((int) $this->now->format('G') < $fromHour || ($state['next_try'] ?? 0) > $now)) {
            return 'wartet';
        }
        if (!$this->lock($now)) {
            return 'besetzt';
        }
        $until = microtime(true) + $seconds;
        try {
            $state = $this->state();   // ein anderer Aufruf kann inzwischen weitergekommen sein
            if (($state['done'] ?? '') === $today) {
                return 'nichts';
            }
            if (($state['day'] ?? '') !== $today) {
                ($this->prepare)();
                $this->uploadDatabase($today);
                $state = ['day' => $today] + $state;
                $this->save($state);
            }
            $lists = ($this->manifests)();
            $broken = [];
            foreach ($lists as $kind => $items) {
                foreach ($items as $item) {
                    if ($item['archived'] || $this->copy($kind, $item) !== null) {
                        continue;
                    }
                    if (microtime(true) >= $until) {
                        return 'weiter';
                    }
                    if (!$this->uploadFile($kind, $item)) {
                        $broken[] = $item['file'];
                    }
                }
            }
            $this->releaseOld($lists);
            if ($broken) {   // alles andere ist gesichert, gemeldet wird es trotzdem
                throw new \RuntimeException('Datei auf Strato fehlt oder ist beschädigt: ' . implode(', ', $broken));
            }
            $this->save(['done' => $today, 'last_ok' => $now, 'error' => null, 'next_try' => 0, 'warned' => 0] + $state);
            return 'fertig';
        } catch (\RuntimeException $e) {
            error_log('Backup Storage Share: ' . $e->getMessage());
            $this->save(['error' => $e->getMessage(), 'next_try' => $now + self::RETRY_SECONDS] + $this->state());
            return 'fehler';
        } finally {
            $this->pdo->prepare('DELETE FROM settings WHERE key = ?')->execute([self::LOCK]);
        }
    }

    /** Einrichtung prüfen: hochladen, zurücklesen und nachsehen, ob Überschreiben und Löschen verboten sind. @return list<string> Fehler */
    public function selfTest(): array
    {
        $rel = 'Datenbank/Test/' . $this->now->format('Y-m-d_His') . '_test.txt';
        $this->store($rel, 'Test der Verbindung vom Familiendashboard');
        $errors = [];
        if ($this->request('PUT', $rel, 'überschrieben')[0] < 300) {
            $errors[] = 'Die App darf auf dem Storage Share Dateien überschreiben (Freigabe: „Bearbeiten“ ausschalten).';
        }
        if ($this->request('DELETE', $rel)[0] < 300) {
            $errors[] = 'Die App darf auf dem Storage Share Dateien löschen (Freigabe: „Löschen“ ausschalten).';
        }
        return $errors;
    }

    // --- Hochladen ---------------------------------------------------------------------

    private function uploadDatabase(string $today): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fd-share-');
        @unlink($file);   // VACUUM INTO verlangt eine noch nicht vorhandene Datei
        try {
            $this->pdo->prepare('VACUUM INTO ?')->execute([$file]);
            $bytes = (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
        if ($bytes === '') {
            throw new \RuntimeException('Kopie der Datenbank ist leer');
        }
        $this->store('Datenbank/' . substr($today, 0, 4) . "/{$today}_familiendashboard.db", $bytes);
    }

    /** @param array<string,mixed> $item @return bool false: Datei auf Strato fehlt oder passt nicht zur Prüfsumme */
    private function uploadFile(string $kind, array $item): bool
    {
        $path = $this->dirs[$kind] . '/' . $item['file'];
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || hash('sha256', $bytes) !== $item['sha256']) {
            return false;
        }
        $stored = $this->store(self::remotePath($kind, $item), $bytes);
        $this->pdo->prepare('INSERT OR REPLACE INTO share_files (kind, file, sha256, path, verified_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$kind, $item['file'], $item['sha256'], $stored, $this->now->getTimestamp()]);
        return true;
    }

    /**
     * Platz auf dem Storage Share. Für die Steuer liegt alles eines Jahres zusammen: Steuererklärung/JJJJ/ mit Belegen,
     * Lohnsteuerbescheinigungen und einer Kopie des Jahresabschlusses (Art „steuer“) je Stand.
     */
    private static function remotePath(string $kind, array $item): string
    {
        $file = $item['file'];
        if ($kind === 'steuer') {
            return self::TAX_FOLDER . '/' . preg_replace('/\.xlsx$/', '_Stand_' . substr($item['created_at'], 0, 10) . '.xlsx', $file);
        }
        if ($kind === 'belege' && preg_match('#^' . Receipts::TAX_FOLDER . '/(\d{4})/(.+)$#', $file, $m)) {
            return self::TAX_FOLDER . "/$m[1]/Belege/$m[2]";
        }
        if ($kind === 'verdienstnachweise' && preg_match('#/(\d{4})/(\d{4}_Lohnsteuerbescheinigung_.+)$#', $file, $m)) {
            return self::TAX_FOLDER . "/$m[1]/$m[2]";
        }
        return self::FOLDERS[$kind] . '/' . $file;
    }

    /** Neue Datei ablegen und zurücklesen. Vorhandenes bleibt unangetastet. @return string Pfad auf dem Storage Share */
    private function store(string $rel, string $bytes): string
    {
        $sha = hash('sha256', $bytes);
        [$status, $body] = $this->request('GET', $rel);
        if ($status === 200 && hash('sha256', $body) !== $sha) {
            $rel = preg_replace('/(\.[A-Za-z0-9]+)?$/', '_' . substr($sha, 0, 8) . '$1', $rel, 1);
            [$status, $body] = $this->request('GET', $rel);
        }
        if ($status === 200 && hash('sha256', $body) === $sha) {
            return $rel;   // liegt schon dort, z. B. nach einem abgebrochenen Lauf
        }
        if ($status !== 404) {
            throw new \RuntimeException($this->explain('Nachsehen', $rel, $status));
        }
        $this->makeFolders(dirname($rel));
        [$status] = $this->request('PUT', $rel, $bytes);
        if ($status !== 201 && $status !== 204) {
            throw new \RuntimeException($this->explain('Hochladen', $rel, $status));
        }
        [$status, $body] = $this->request('GET', $rel);
        if ($status !== 200 || hash('sha256', $body) !== $sha) {
            throw new \RuntimeException("Kopie auf dem Storage Share stimmt nicht: $rel (HTTP $status)");
        }
        return $rel;
    }

    private function makeFolders(string $folder): void
    {
        $path = '';
        foreach (explode('/', $folder) as $part) {
            $path = ltrim("$path/$part", '/');
            if (isset($this->made[$path])) {
                continue;
            }
            [$status] = $this->request('MKCOL', $path);
            if ($status !== 201 && $status !== 405) {   // 405 = gibt es schon
                throw new \RuntimeException($this->explain('Ordner anlegen', $path, $status));
            }
            $this->made[$path] = true;
        }
    }

    // --- Auslagern ---------------------------------------------------------------------

    /** @param array<string,list<array<string,mixed>>> $lists */
    private function releaseOld(array $lists): void
    {
        $due = [];
        foreach ($lists as $kind => $items) {
            foreach ($items as $item) {
                if ($item['due']) {
                    $due[] = [$kind, $item];
                }
            }
        }
        if (!$due || ($ssd = $this->lastSsdCopy()) === null) {
            return;
        }
        $ready = [];
        foreach ($due as [$kind, $item]) {
            $copy = $this->copy($kind, $item);
            if ($copy === null || (int) $copy['verified_at'] >= $ssd) {
                continue;   // noch nicht auf der SSD
            }
            [$status, $body] = $this->request('GET', $copy['path']);
            if ($status === 200 && hash('sha256', $body) === $item['sha256']) {
                $ready[] = ['kind' => $kind, 'id' => (int) $item['id'], 'sha256' => $item['sha256']];
            } elseif ($status === 200 || $status === 404) {
                // Kopie ist weg oder verändert: vergessen, die nächste Nacht lädt sie neu hoch
                $this->pdo->prepare('DELETE FROM share_files WHERE kind = ? AND file = ? AND sha256 = ?')
                    ->execute([$kind, $item['file'], $item['sha256']]);
                error_log("Backup Storage Share: Kopie fehlt oder ist verändert, wird neu hochgeladen: {$copy['path']}");
            } else {
                throw new \RuntimeException($this->explain('Prüfen', $copy['path'], $status));
            }
            if (count($ready) >= self::RELEASE_PER_NIGHT) {
                break;
            }
        }
        if ($ready) {
            ($this->release)($ready);
        }
    }

    /** Beginn der letzten vollständig geprüften SSD-Kopie (schreibt das Laptop-Skript), sonst null. */
    private function lastSsdCopy(): ?int
    {
        [$status, $body] = $this->request('GET', self::SSD_MARKER);
        if ($status !== 200 || !preg_match('/\b\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/', $body, $m)) {
            return null;
        }
        $time = strtotime($m[0]);
        return $time !== false && $time <= $this->now->getTimestamp() ? $time : null;
    }

    /** @param array<string,mixed> $item @return array<string,mixed>|null geprüfte Kopie auf dem Storage Share */
    private function copy(string $kind, array $item): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM share_files WHERE kind = ? AND file = ? AND sha256 = ?');
        $stmt->execute([$kind, $item['file'], $item['sha256']]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // --- Zustand und Warnung -------------------------------------------------------------

    /** @param array<string,mixed> $state */
    private function save(array $state): void
    {
        $this->pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')
            ->execute([self::STATE, json_encode($state, JSON_UNESCAPED_UNICODE)]);
    }

    private function lock(int $now): bool
    {
        $this->pdo->prepare("INSERT OR IGNORE INTO settings (key, value) VALUES (?, '0')")->execute([self::LOCK]);
        $stmt = $this->pdo->prepare('UPDATE settings SET value = ? WHERE key = ? AND CAST(value AS INTEGER) <= ?');
        $stmt->execute([(string) ($now + self::LOCK_SECONDS), self::LOCK, $now]);
        return $stmt->rowCount() === 1;
    }

    /** Seit 2 Tagen kein vollständiges Backup: Eltern höchstens einmal am Tag Bescheid geben, nicht nachts. */
    private function warn(array &$state): void
    {
        $now = $this->now->getTimestamp();
        $hour = (int) $this->now->format('G');
        if ($now - (int) ($state['last_ok'] ?? $state['since']) < self::WARN_AFTER_SECONDS
            || $now - (int) ($state['warned'] ?? 0) < 86400 || $hour < 8 || $hour >= 21) {
            return;
        }
        $state['warned'] = $now;
        $this->save($state);
        $last = isset($state['last_ok']) ? 'Letztes Backup: ' . $this->now->setTimestamp((int) $state['last_ok'])->format('d.m.Y') . '.' : 'Es gab noch kein Backup.';
        ($this->notify)(['title' => '⚠️ Backup der App läuft nicht', 'body' => $last . (($state['error'] ?? null) ? " Grund: {$state['error']}" : ''), 'url' => '/']);
    }

    // --- WebDAV ----------------------------------------------------------------------------

    /** @return array{0:int,1:string} */
    private function request(string $method, string $rel, string $body = ''): array
    {
        $base = rtrim($this->target['url'], '/') . '/remote.php/dav/files/' . rawurlencode($this->target['user']);
        $path = implode('/', array_map('rawurlencode', explode('/', trim($this->target['folder'], '/') . '/' . $rel)));
        return ($this->http)($method, "$base/$path", [
            'Authorization' => 'Basic ' . base64_encode($this->target['user'] . ':' . $this->target['password']),
            'Content-Type' => 'application/octet-stream',
        ], $body);
    }

    private function explain(string $what, string $rel, int $status): string
    {
        return "$what fehlgeschlagen ($rel): " . match ($status) {
            0 => 'Storage Share nicht erreichbar',
            401 => 'Benutzer oder App-Passwort falsch',
            403 => 'keine Berechtigung in der Freigabe',
            404, 409 => 'Ordner „' . $this->target['folder'] . '“ ist nicht für die App freigegeben',
            507 => 'Speicher ist voll',
            default => "HTTP $status",
        };
    }

    /** @param array<string,string> $headers @return array{0:int,1:string} */
    private static function curl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 90,
            CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => "$k: $v", array_keys($headers), $headers),
        ] + ($method === 'PUT' ? [CURLOPT_POSTFIELDS => $body] : []));
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $answer === false ? [0, ''] : [$status, (string) $answer];
    }
}
