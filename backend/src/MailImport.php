<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Arbeitstermine per Mail: Patrick oder Anika leiten in Outlook einen Termin
 * „Als iCalendar weiterleiten“ an das Termin-Postfach (z. B. termine@deine-domain.de).
 * Die App holt die Mails per IMAP ab, übernimmt nur Titel und Zeit in den
 * Familienkalender und löscht die Mail danach. Ort, Text, Teilnehmer und Anhänge
 * aus der Firma werden nie gespeichert.
 *
 * Weil Strato Hosting Basic keine Cronjobs hat, läuft der Abruf nach einem normalen
 * Aufruf der App (das Küchen-Display fragt den Kalender ohnehin regelmäßig ab),
 * höchstens alle paar Minuten.
 */
interface Mailbox
{
    /** @return list<string> Kennungen der Mails im Posteingang */
    public function ids(): array;

    /** Größe in Bytes */
    public function size(string $id): int;

    /** Ganze Mail (Kopf und Inhalt) */
    public function fetch(string $id): string;

    /** Zum Löschen markieren; gelöscht wird bei close() */
    public function delete(string $id): void;

    public function close(): void;
}

/**
 * Sicht auf ein gemeinsames App-Postfach, die nur bestimmte Mails zeigt: Der Termin-Abruf sieht nur
 * Mails mit Termin (iCalendar), der Lohn-Abruf nur die übrigen. So löscht keiner die Mails des anderen.
 */
final class FilteredMailbox implements Mailbox, PayslipInbox
{
    /** @var array<string,string> schon gelesene Mails */
    private array $cache = [];

    /**
     * @param \Closure(string):bool $accept bekommt die ganze Mail
     * @param bool $acceptLarge Mails über $maxBytes ungelesen zeigen (true) oder auslassen (false)
     */
    public function __construct(
        private readonly Mailbox|PayslipInbox $inner,
        private readonly \Closure $accept,
        private readonly int $maxBytes,
        private readonly bool $acceptLarge,
    ) {
    }

    /** Mails mit Termin (für den Termin-Abruf) */
    public static function appointments(Mailbox|PayslipInbox $inner): self
    {
        return new self($inner, static fn (string $raw): bool => self::hasCalendar($raw), MailImport::MAX_BYTES, false);
    }

    /** Alle übrigen Mails (für den Lohn-Abruf) */
    public static function payslips(Mailbox|PayslipInbox $inner): self
    {
        return new self($inner, static fn (string $raw): bool => !self::hasCalendar($raw), MailImport::MAX_BYTES, true);
    }

    public static function hasCalendar(string $raw): bool
    {
        try {
            return MailMessage::parse($raw)->calendars !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    public function ids(): array
    {
        $ids = [];
        foreach ($this->inner->ids() as $id) {
            if ($this->inner->size($id) > $this->maxBytes) {
                if ($this->acceptLarge) {
                    $ids[] = $id;
                }
                continue;
            }
            $raw = $this->inner->fetch($id);
            if (($this->accept)($raw)) {
                $this->cache[$id] = $raw;
                $ids[] = $id;
            }
        }
        return $ids;
    }

    public function size(string $id): int
    {
        return $this->inner->size($id);
    }

    public function fetch(string $id): string
    {
        return $this->cache[$id] ?? $this->inner->fetch($id);
    }

    public function delete(string $id): void
    {
        $this->inner->delete($id);
    }

    public function close(): void
    {
        $this->inner->close();
    }
}

/** Schlanker IMAP-Zugang (ohne PHP-Erweiterung imap, die es ab PHP 8.4 nicht mehr gibt). */
final class ImapMailbox implements Mailbox
{
    /** @var resource */
    private $stream;
    private int $tag = 0;
    /** @var array<string,int> */
    private array $sizes = [];
    private int $exists = 0;

    public function __construct(string $host, int $port, string $user, string $password, bool $tls = true, int $timeout = 15)
    {
        $stream = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $error, $timeout,
            STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
        if ($stream === false) {
            throw new \RuntimeException("Postfach nicht erreichbar ($host:$port): $error");
        }
        stream_set_timeout($stream, $timeout);
        $this->stream = $stream;
        $greeting = $this->line();
        if (!str_starts_with($greeting, '* OK')) {
            throw new \RuntimeException('Unerwartete Begrüßung des Postfachs');
        }
        $this->command('LOGIN ' . $this->quote($user) . ' ' . $this->quote($password), 'Anmeldung am Postfach');
        foreach ($this->command('SELECT INBOX', 'Posteingang öffnen') as [$line]) {
            if (preg_match('/^\* (\d+) EXISTS/', $line, $m)) {
                $this->exists = (int) $m[1];
            }
        }
    }

    public function ids(): array
    {
        $ids = [];
        if ($this->exists === 0) {
            return [];
        }
        foreach ($this->command('UID FETCH 1:* (UID RFC822.SIZE)', 'Posteingang lesen') as [$line]) {
            if (preg_match('/^\* \d+ FETCH \((?=.*\bUID (\d+))(?=.*\bRFC822\.SIZE (\d+))/', $line, $m)) {
                $ids[] = $m[1];
                $this->sizes[$m[1]] = (int) $m[2];
            }
        }
        return $ids;
    }

    public function size(string $id): int
    {
        return $this->sizes[$id] ?? 0;
    }

    public function fetch(string $id): string
    {
        $this->checkId($id);
        foreach ($this->command("UID FETCH $id (BODY.PEEK[])", 'Mail lesen') as [$line, $literals]) {
            if ($literals && preg_match('/^\* \d+ FETCH /', $line)) {
                return $literals[0];
            }
        }
        throw new \RuntimeException('Mail nicht gefunden');
    }

    public function delete(string $id): void
    {
        $this->checkId($id);
        $this->command("UID STORE $id +FLAGS.SILENT (\\Deleted)", 'Mail löschen');
    }

    public function close(): void
    {
        try {
            $this->command('EXPUNGE', 'Aufräumen');
            $this->command('LOGOUT', 'Abmelden');
        } catch (\RuntimeException) {
            // Verbindung ist ohnehin am Ende
        }
        fclose($this->stream);
    }

    private function checkId(string $id): void
    {
        if (!preg_match('/^\d+$/', $id)) {
            throw new \InvalidArgumentException('Ungültige Mail-Kennung');
        }
    }

    private function quote(string $s): string
    {
        if (preg_match('/[\r\n\x00]/', $s)) {
            throw new \InvalidArgumentException('Zugangsdaten mit Zeilenumbruch');
        }
        return '"' . addcslashes($s, '"\\') . '"';
    }

    private function line(): string
    {
        $line = fgets($this->stream);
        if ($line === false) {
            throw new \RuntimeException('Postfach antwortet nicht');
        }
        return rtrim($line, "\r\n");
    }

    /**
     * Befehl schicken und Antwort bis zur Abschlusszeile lesen.
     * @return list<array{0:string,1:list<string>}> Zeilen mit den darin angekündigten Literalen {n}
     */
    private function command(string $cmd, string $what): array
    {
        $tag = 'F' . (++$this->tag);
        fwrite($this->stream, "$tag $cmd\r\n");
        $out = [];
        while (true) {
            $line = $this->line();
            $literals = [];
            while (preg_match('/\{(\d+)\}$/', $line, $m)) {
                $n = (int) $m[1];
                $data = '';
                while (strlen($data) < $n) {
                    $chunk = fread($this->stream, min(65536, $n - strlen($data)));
                    if ($chunk === false || $chunk === '') {
                        throw new \RuntimeException('Postfach-Verbindung abgebrochen');
                    }
                    $data .= $chunk;
                }
                $literals[] = $data;
                $line .= ' ' . $this->line();
            }
            if (str_starts_with($line, "$tag ")) {
                if (!str_starts_with($line, "$tag OK")) {
                    throw new \RuntimeException("$what fehlgeschlagen");   // Antwort nicht ausgeben (könnte Zugangsdaten spiegeln)
                }
                return $out;
            }
            $out[] = [$line, $literals];
        }
    }
}

/** Mail zerlegen: Betreff, Absender und Kalender-Teile (.ics). */
final class MailMessage
{
    /** @param list<string> $calendars */
    private function __construct(
        public readonly string $from,
        public readonly string $subject,
        public readonly array $calendars,
    ) {
    }

    public static function parse(string $raw): self
    {
        [$headers, $body] = self::split($raw);
        $calendars = [];
        self::walk($headers, $body, $calendars, 0);
        $from = '';
        if (preg_match('/<\s*([^<>\s]+@[^<>\s]+)\s*>/', $headers['from'] ?? '', $m)
            || preg_match('/([^\s<>"]+@[^\s<>"]+)/', $headers['from'] ?? '', $m)) {
            $from = strtolower($m[1]);
        }
        return new self($from, self::decodeHeader($headers['subject'] ?? ''), $calendars);
    }

    /** @return array{0:array<string,string>,1:string} Kopfzeilen (klein geschrieben) und Inhalt */
    private static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $pos = str_starts_with($raw, "\n") ? -1 : strpos($raw, "\n\n");   // Teil ohne Kopfzeilen
        $head = $pos === false ? $raw : substr($raw, 0, max(0, $pos));
        $body = $pos === false ? '' : substr($raw, $pos + 2);
        $headers = [];
        foreach (explode("\n", preg_replace('/\n[ \t]+/', ' ', $head)) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $k = strtolower(trim($k));
                $headers[$k] ??= trim($v);   // erste Zeile zählt (Received usw. egal)
            }
        }
        return [$headers, $body];
    }

    /** @param array<string,string> $headers @param list<string> $calendars */
    private static function walk(array $headers, string $body, array &$calendars, int $depth): void
    {
        if ($depth > 8) {
            return;
        }
        $type = strtolower($headers['content-type'] ?? 'text/plain');
        $mime = trim(explode(';', $type)[0]);
        if (str_starts_with($mime, 'multipart/')) {
            if (!preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^\s;]+))/i', $headers['content-type'], $m)) {
                return;
            }
            $boundary = $m[1] !== '' ? $m[1] : $m[2];
            $parts = explode("\n--$boundary", "\n" . $body);
            array_shift($parts);   // Text vor dem ersten Teil
            foreach ($parts as $part) {
                if (str_starts_with($part, '--')) {
                    break;   // Ende
                }
                $nl = strpos($part, "\n");   // Rest der Trennzeile überspringen
                [$h, $b] = self::split($nl === false ? '' : substr($part, $nl + 1));
                self::walk($h, $b, $calendars, $depth + 1);
            }
            return;
        }
        if ($mime === 'message/rfc822') {
            [$h, $b] = self::split(self::decodeBody($headers, $body));
            self::walk($h, $b, $calendars, $depth + 1);
            return;
        }
        $name = ($headers['content-disposition'] ?? '') . ' ' . $type;
        if (in_array($mime, ['text/calendar', 'application/ics', 'text/x-vcalendar'], true)
            || preg_match('/name\*?\s*=\s*"?[^";]*\.ics"?/i', $name)) {
            $text = self::decodeBody($headers, $body);
            if (preg_match('/charset\s*=\s*"?([\w-]+)/i', $type, $m) && strtolower($m[1]) !== 'utf-8') {
                $text = (string) @mb_convert_encoding($text, 'UTF-8', $m[1]);
            }
            $calendars[] = $text;
        }
    }

    /** @param array<string,string> $headers */
    private static function decodeBody(array $headers, string $body): string
    {
        return match (strtolower(trim($headers['content-transfer-encoding'] ?? ''))) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    /** Betreff nach RFC 2047 (=?utf-8?Q?...?=) in UTF-8 */
    public static function decodeHeader(string $value): string
    {
        $value = preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);   // Leerraum zwischen kodierten Wörtern fällt weg
        $out = preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', function (array $m): string {
            $bytes = strtoupper($m[2]) === 'B' ? (string) base64_decode($m[3])
                : quoted_printable_decode(str_replace('_', ' ', $m[3]));
            $charset = explode('*', $m[1])[0];
            return strtolower($charset) === 'utf-8' ? $bytes : (string) @mb_convert_encoding($bytes, 'UTF-8', $charset);
        }, $value);
        return trim(mb_scrub((string) $out, 'UTF-8'));
    }
}

/** Ein Termin aus einer iCalendar-Datei – nur das, was der Familienkalender braucht. */
final class IcsEvent
{
    public function __construct(
        public readonly string $uid,
        public readonly string $summary,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly bool $allDay,
        public readonly bool $cancelled,
        public readonly bool $recurring,
        // Nur für selbst geöffnete Termin-Dateien; der Mail-Abruf übernimmt beides bewusst nicht
        public readonly string $location = '',
        public readonly string $description = '',
    ) {
    }

    /** Häufige Windows-Zeitzonen-Namen aus Outlook. */
    private const WINDOWS_ZONES = [
        'w. europe standard time' => 'Europe/Berlin',
        'central europe standard time' => 'Europe/Budapest',
        'central european standard time' => 'Europe/Warsaw',
        'romance standard time' => 'Europe/Paris',
        'gmt standard time' => 'Europe/London',
        'greenwich standard time' => 'Atlantic/Reykjavik',
        'gtb standard time' => 'Europe/Bucharest',
        'fle standard time' => 'Europe/Helsinki',
        'e. europe standard time' => 'Europe/Chisinau',
        'russian standard time' => 'Europe/Moscow',
        'turkey standard time' => 'Europe/Istanbul',
        'eastern standard time' => 'America/New_York',
        'central standard time' => 'America/Chicago',
        'mountain standard time' => 'America/Denver',
        'pacific standard time' => 'America/Los_Angeles',
        'china standard time' => 'Asia/Shanghai',
        'tokyo standard time' => 'Asia/Tokyo',
        'india standard time' => 'Asia/Kolkata',
        'utc' => 'UTC',
        'coordinated universal time' => 'UTC',
    ];

    /** @return list<self> alle Termine (VEVENT) der Datei */
    public static function parseAll(string $ics, DateTimeZone $defaultTz): array
    {
        $ics = preg_replace('/\r?\n[ \t]/', '', str_replace("\r\n", "\n", $ics));
        $method = '';
        $events = [];
        $current = null;
        $nested = 0;
        foreach (explode("\n", $ics) as $line) {
            if ($line === '') {
                continue;
            }
            [$name, $params, $value] = self::property($line);
            if ($name === 'BEGIN' && strtoupper($value) === 'VEVENT') {
                $current = [];
                $nested = 0;
                continue;
            }
            if ($current === null) {
                if ($name === 'METHOD') {
                    $method = strtoupper($value);
                }
                continue;
            }
            if ($name === 'BEGIN') {
                $nested++;   // z. B. VALARM im Termin
            } elseif ($name === 'END' && $nested > 0) {
                $nested--;
            } elseif ($name === 'END' && strtoupper($value) === 'VEVENT') {
                $event = self::build($current, $method, $defaultTz);
                if ($event) {
                    $events[] = $event;
                }
                $current = null;
            } elseif ($nested === 0) {
                $current[$name] ??= [$params, $value];
            }
        }
        return $events;
    }

    /** @return array{0:string,1:array<string,string>,2:string} */
    private static function property(string $line): array
    {
        // Doppelpunkt außerhalb von Anführungszeichen trennt Name;Parameter von Wert
        $inQuote = false;
        $split = strlen($line);
        for ($i = 0, $n = strlen($line); $i < $n; $i++) {
            if ($line[$i] === '"') {
                $inQuote = !$inQuote;
            } elseif ($line[$i] === ':' && !$inQuote) {
                $split = $i;
                break;
            }
        }
        $head = substr($line, 0, $split);
        $value = (string) substr($line, $split + 1);
        $bits = preg_split('/;(?=(?:[^"]*"[^"]*")*[^"]*$)/', $head);
        $name = strtoupper((string) array_shift($bits));
        $params = [];
        foreach ($bits as $b) {
            if (str_contains($b, '=')) {
                [$k, $v] = explode('=', $b, 2);
                $params[strtoupper($k)] = trim($v, '"');
            }
        }
        return [$name, $params, $value];
    }

    /** @param array<string,array{0:array<string,string>,1:string}> $p */
    private static function build(array $p, string $method, DateTimeZone $tz): ?self
    {
        if (!isset($p['DTSTART'])) {
            return null;
        }
        [$start, $dateOnly] = self::date($p['DTSTART'], $tz);
        if ($start === null) {
            return null;
        }
        $end = isset($p['DTEND']) ? self::date($p['DTEND'], $tz)[0] : null;
        if ($end === null && isset($p['DURATION'])) {
            try {
                $end = $start->add(new \DateInterval(ltrim($p['DURATION'][1], '+')));
            } catch (\Exception) {
                $end = null;
            }
        }
        $outlookAllDay = strtoupper($p['X-MICROSOFT-CDO-ALLDAYEVENT'][1] ?? '') === 'TRUE';
        $allDay = $dateOnly || ($outlookAllDay && $start->format('H:i') === '00:00');
        if ($allDay) {
            $start = $start->setTimezone($tz)->setTime(0, 0);
            $end = $end?->setTimezone($tz)->setTime(0, 0);
        }
        if ($end === null || $end <= $start) {
            $end = $allDay ? $start->modify('+1 day') : $start->modify('+1 hour');
        }
        $summary = self::text($p['SUMMARY'][1] ?? '');
        $cancelled = $method === 'CANCEL' || strtoupper($p['STATUS'][1] ?? '') === 'CANCELLED';
        return new self(trim($p['UID'][1] ?? ''), $summary, $start, $end, $allDay, $cancelled,
            isset($p['RRULE']) || isset($p['RDATE']),
            self::text($p['LOCATION'][1] ?? ''), self::text($p['DESCRIPTION'][1] ?? ''));
    }

    /**
     * @param array{0:array<string,string>,1:string} $prop
     * @return array{0:?DateTimeImmutable,1:bool} Zeitpunkt, nur Datum?
     */
    private static function date(array $prop, DateTimeZone $default): array
    {
        [$params, $value] = $prop;
        $value = trim($value);
        if (preg_match('/^(\d{8})$/', $value, $m) || strtoupper($params['VALUE'] ?? '') === 'DATE') {
            $d = DateTimeImmutable::createFromFormat('!Ymd', substr($value, 0, 8), $default);
            return [$d ?: null, true];
        }
        if (!preg_match('/^(\d{8}T\d{4})(\d{2})?(Z?)$/i', $value, $m)) {
            return [null, false];
        }
        $zone = $m[3] !== '' ? new DateTimeZone('UTC') : self::zone($params['TZID'] ?? '', $default);
        $d = DateTimeImmutable::createFromFormat('!Ymd\THis', $m[1] . ($m[2] !== '' ? $m[2] : '00'), $zone);
        return [$d ? $d->setTimezone($default) : null, false];
    }

    private static function zone(string $tzid, DateTimeZone $default): DateTimeZone
    {
        $tzid = trim($tzid);
        if ($tzid === '') {
            return $default;
        }
        $mapped = self::WINDOWS_ZONES[strtolower($tzid)] ?? null;
        if ($mapped) {
            return new DateTimeZone($mapped);
        }
        if (preg_match('#^[A-Za-z]+/[A-Za-z_]+(?:/[A-Za-z_]+)?$#', $tzid)) {
            try {
                return new DateTimeZone($tzid);
            } catch (\Exception) {
            }
        }
        return $default;   // z. B. „(UTC+01:00) Amsterdam, Berlin, …“: die Familie lebt in derselben Zeitzone
    }

    private static function text(string $v): string
    {
        return trim(str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], [' ', ' ', ',', ';', '\\'], $v));
    }
}

/** Holt Mails aus dem Termin-Postfach und trägt die Termine ein. */
final class MailImport
{
    public const MAX_BYTES = 2_000_000;
    public const MAX_MAILS = 25;

    /** @var \Closure(array<string,mixed>): void */
    private \Closure $notify;

    /**
     * @param array<string,string> $senders Absender-Adresse (klein) => Profilname
     * @param callable(array<string,mixed>, ?int): void $notify Push (Inhalt, nur an Profil oder null = beide Eltern)
     */
    public function __construct(
        private readonly \PDO $pdo,
        private readonly DateTimeZone $tz,
        private readonly array $senders,
        callable $notify,
    ) {
        $this->notify = \Closure::fromCallable($notify);
    }

    /** @return array{imported:int,updated:int,deleted:int,ignored:int,failed:int} */
    public function run(Mailbox $box): array
    {
        $stats = ['imported' => 0, 'updated' => 0, 'deleted' => 0, 'ignored' => 0, 'failed' => 0];
        try {
            foreach (array_slice($box->ids(), 0, self::MAX_MAILS) as $id) {
                if ($box->size($id) > self::MAX_BYTES) {
                    $stats['ignored']++;
                } else {
                    $stats[$this->handle(MailMessage::parse($box->fetch($id)))]++;
                }
                // Jede Mail wird nach dem Lesen gelöscht: es bleibt nichts aus der Firma im Postfach liegen.
                $box->delete($id);
            }
        } finally {
            $box->close();
        }
        return $stats;
    }

    /** @return 'imported'|'updated'|'deleted'|'ignored'|'failed' */
    public function handle(MailMessage $mail): string
    {
        $profile = $this->profileFor($mail->from);
        if ($profile === null) {
            error_log('Termin-Postfach: Mail von unbekanntem Absender verworfen');
            return 'ignored';
        }
        $pid = (int) $profile['id'];
        $events = [];
        foreach ($mail->calendars as $ics) {
            array_push($events, ...IcsEvent::parseAll($ics, $this->tz));
        }
        if (!$events) {
            ($this->notify)(['title' => '⚠️ Arbeitstermin nicht übernommen',
                'body' => 'In der Mail war kein Termin. Bitte in Outlook „Weiterleiten → Als iCalendar weiterleiten“ nehmen.',
                'url' => '/#kalender', 'tag' => 'termin-postfach'], $pid);
            return 'failed';
        }
        // Bei Serien kommt der Haupttermin zuerst; Ausnahmen (RECURRENCE-ID) lassen wir weg.
        $e = $events[0];
        [$title, $cancelBySubject] = $this->title($mail->subject, $e->summary);
        $key = hash('sha256', ($e->uid !== '' ? $e->uid : $e->summary . '|' . $e->start->format(DATE_ATOM)) . '|' . $pid);
        $stmt = $this->pdo->prepare('SELECT id FROM app_events WHERE source_key = ?');
        $stmt->execute([$key]);
        $existing = $stmt->fetchColumn();

        if ($e->cancelled || $cancelBySubject) {
            if ($existing === false) {
                return 'ignored';
            }
            $this->pdo->prepare('DELETE FROM app_events WHERE id = ?')->execute([$existing]);
            $this->pdo->prepare('DELETE FROM event_tax WHERE event_id = ?')->execute(["app-$existing"]);
            ($this->notify)(['title' => "🗑️ Arbeitstermin von {$profile['name']} entfernt",
                'body' => "$title · {$this->when($e)}", 'url' => '/#kalender', 'tag' => "event-$existing"], null);
            return 'deleted';
        }

        $values = [$title, '💼', $e->start->format(DATE_ATOM), $e->end->format(DATE_ATOM), (int) $e->allDay, json_encode([$pid])];
        if ($existing !== false) {
            $this->pdo->prepare('UPDATE app_events SET title = ?, image = ?, start_at = ?, end_at = ?, all_day = ?, profile_ids = ? WHERE id = ?')
                ->execute([...$values, $existing]);
            $id = (int) $existing;
        } else {
            // Bewusst ohne Ort und Beschreibung: Firmeninhalte bleiben in Outlook.
            $this->pdo->prepare("INSERT INTO app_events (title, image, start_at, end_at, all_day, profile_ids, created_by, source_key)
                VALUES (?, ?, ?, ?, ?, ?, 'Outlook', ?)")->execute([...$values, $key]);
            $id = (int) $this->pdo->lastInsertId();
        }
        $body = "$title · {$this->when($e)}" . ($e->recurring ? ' (Serie: nur der erste Termin wurde übernommen)' : '');
        ($this->notify)(['title' => ($existing !== false ? '✏️ Arbeitstermin geändert: ' : '💼 Arbeitstermin von ') . $profile['name'],
            'body' => $body, 'url' => '/#kalender', 'tag' => "event-$id"], null);
        return $existing !== false ? 'updated' : 'imported';
    }

    /** @return ?array<string,mixed> */
    private function profileFor(string $from): ?array
    {
        $name = $this->senders[$from] ?? null;
        if ($name === null || $from === '') {
            return null;
        }
        foreach ($this->pdo->query("SELECT id, name FROM profiles WHERE role = 'parent'")->fetchAll() as $p) {
            if (mb_strtolower($p['name']) === mb_strtolower($name)) {
                return $p;
            }
        }
        error_log("Termin-Postfach: kein Elternprofil mit dem Namen aus config.php gefunden");
        return null;
    }

    /**
     * Titel = Betreff der Mail ohne „WG:“ usw. So lässt sich vor dem Senden ein neutraler Titel
     * eintragen (z. B. „Lange Schicht“). Beginnt der Betreff mit „Abgesagt:“ oder „Löschen:“,
     * wird der Termin wieder entfernt.
     * @return array{0:string,1:bool}
     */
    private function title(string $subject, string $summary): array
    {
        $prefix = '/^\s*(?:(?:WG|FW|FWD|AW|RE|Wtr|Weitergeleitet|Antw)\s*:\s*)+/iu';
        $s = preg_replace($prefix, '', $subject);
        $cancel = false;
        if (preg_match('/^\s*(?:Abgesagt|Absage|Zurückgezogen|Löschen|Loeschen|Canceled|Cancelled|Retracted)\s*:\s*/iu', $s, $m)) {
            $cancel = true;
            $s = preg_replace($prefix, '', substr($s, strlen($m[0])));
        }
        $title = trim($s) !== '' ? trim($s) : (trim($summary) !== '' ? trim($summary) : 'Arbeit');
        return [mb_substr($title, 0, 120), $cancel];
    }

    private function when(IcsEvent $e): string
    {
        $days = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
        $day = fn (DateTimeImmutable $d) => $days[(int) $d->format('N') - 1] . ' ' . $d->format('d.m.Y');
        $s = $e->start->setTimezone($this->tz);
        $end = $e->end->setTimezone($this->tz);
        if ($e->allDay) {
            $last = $end->modify('-1 day');
            return $day($s) . ($last->format('Y-m-d') !== $s->format('Y-m-d') ? ' bis ' . $day($last) : '') . ', ganztägig';
        }
        return $day($s) . ', ' . $s->format('H:i') . ' – '
            . ($end->format('Y-m-d') !== $s->format('Y-m-d') ? $day($end) . ', ' : '') . $end->format('H:i') . ' Uhr';
    }
}
