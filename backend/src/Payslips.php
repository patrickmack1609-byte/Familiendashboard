<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Verdienstnachweise (Gehaltsabrechnungen) und Lohnsteuerbescheinigungen der Eltern als PDF auf dem Server.
 *
 * Drei Wege hinein, alle landen als PDF in data/verdienstnachweise/:
 * - PDF hochladen (Eltern-App, Reiter Einnahmen der Budgetplanung)
 * - Foto des Ausdrucks: die App schickt das JPEG (oder mehrere Seiten), der Server legt es
 *   unverändert (DCTDecode) als PDF-Seiten in A4-Breite ab
 * - Mail mit PDF-Anhang an das Lohn-Postfach (config payslip_mail), nur von freigegebenen Absendern
 *
 * Brutto und Netto liest der Browser aus (PDF.js bzw. Texterkennung, wie bei den Kassenzetteln);
 * der Server speichert nur, was bestätigt oder sicher erkannt wurde, und trägt es als Gehalt ein.
 *
 * Ablage: Name/JJJJ/JJJJ-MM_Verdienstnachweis_Name.pdf; noch nicht zugeordnete Mails in Eingang/.
 * Verdienstnachweise werden nicht automatisch gelöscht (Rente, Elterngeld, Kredite); nach 2 Jahren
 * liegt die Datei aber nur noch auf dem Storage Share (Archive.php).
 */
final class Payslips
{
    public const MAX_PDF_BYTES = 20 * 1024 * 1024;
    public const MAX_PHOTO_BYTES = 8 * 1024 * 1024;
    public const MAX_PAGES = 6;
    public const INBOX = 'Eingang';
    /** Lohnsteuerbescheinigung: Zeile 3 und 4 statt Brutto/Netto, Monat = JJJJ-12 */
    public const CERTIFICATE = 'bescheinigung';
    private const TAX = ['tax_gross_cents', 'tax_cents', 'tax_gross_ytd_cents', 'tax_ytd_cents'];

    public function __construct(private PDO $pdo, private string $dir, private DateTimeImmutable $now)
    {
    }

    /**
     * Neuer Nachweis. $b: profile_id, month (JJJJ-MM), gross_cents, net_cents (optional: ohne Beträge bleibt er „neu“),
     * source upload|foto|mail, from_addr, subject. $pdf: fertiges PDF; $photos: JPEG-Seiten.
     * @param list<string> $photos
     */
    public function store(array $b, ?string $pdf = null, array $photos = []): array
    {
        if ($pdf !== null) {
            if (strlen($pdf) > self::MAX_PDF_BYTES) {
                throw new HttpError(413, 'Die PDF-Datei ist größer als 20 MB');
            }
            if (!Receipts::isPdf($pdf)) {
                throw new HttpError(415, 'Das ist keine PDF-Datei');
            }
        } else {
            $pdf = self::photosToPdf($photos);
        }
        $source = in_array($b['source'] ?? '', ['upload', 'foto', 'mail'], true) ? $b['source'] : 'upload';
        $sha = hash('sha256', $pdf);
        $same = $this->row('SELECT * FROM payslips WHERE sha256 = ?', [$sha]);
        if ($same !== null) {
            // Dieselbe Datei noch einmal (z. B. Mail zweimal geschickt): nichts doppelt ablegen
            return $this->get((int) $same['id']) + ['duplicate' => true];
        }
        $profile = $this->profile($b['profile_id'] ?? null);
        $month = self::month($b['month'] ?? null);
        $kind = self::kind($b['kind'] ?? null);
        $relative = $this->write($this->folder($profile, $month), $this->baseName($profile, $month, $kind), $pdf);
        $this->pdo->prepare('INSERT INTO payslips (profile_id, month, kind, file, bytes, sha256, source, status, from_addr, subject, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$profile['id'] ?? null, $month, $kind, $relative, strlen($pdf), $sha, $source, 'neu',
                mb_substr((string) ($b['from_addr'] ?? ''), 0, 200), mb_substr((string) ($b['subject'] ?? ''), 0, 200), $this->now->format(DATE_ATOM)]);
        $id = (int) $this->pdo->lastInsertId();
        try {
            return $this->assign($id, $b, false);
        } catch (HttpError $e) {
            if ($source === 'mail') {
                return $this->get($id);   // Mail: Datei bleibt, Eltern prüfen in der App
            }
            $this->delete($id);
            throw $e;
        }
    }

    /**
     * Person, Monat und Beträge festlegen (Prüfen in der App oder automatisch erkannt).
     * Mit Person, Monat, Brutto und Netto wird das Gehalt des Monats eingetragen und der Nachweis gilt als erfasst;
     * eine Lohnsteuerbescheinigung braucht Person, Jahr, Bruttoarbeitslohn und Lohnsteuer und ändert kein Gehalt.
     * Stehen nur die Lohnsteuer-Felder in $b, werden nur diese nachgetragen.
     */
    public function assign(int $id, array $b, bool $require = true): array
    {
        $r = $this->row('SELECT * FROM payslips WHERE id = ?', [$id]);
        if ($r === null) {
            throw new HttpError(404, 'Verdienstnachweis nicht gefunden');
        }
        $tax = [];
        foreach (self::TAX as $key) {
            $tax[$key] = array_key_exists($key, $b) ? self::cents($b[$key]) : ($r[$key] === null ? null : (int) $r[$key]);
        }
        $saveTax = fn () => $this->pdo->prepare('UPDATE payslips SET tax_gross_cents = ?, tax_cents = ?, tax_gross_ytd_cents = ?, tax_ytd_cents = ? WHERE id = ?')
            ->execute([...array_values($tax), $id]);
        if ($b !== [] && array_diff_key($b, $tax) === []) {
            $saveTax();
            return $this->get($id);
        }
        $kind = self::kind($b['kind'] ?? $r['kind']);
        $certificate = $kind === self::CERTIFICATE;
        $profile = array_key_exists('profile_id', $b) ? $this->profile($b['profile_id']) : $this->profile($r['profile_id']);
        $month = array_key_exists('month', $b) ? self::month($b['month']) : $r['month'];
        if ($certificate && $month !== null) {
            $month = substr($month, 0, 4) . '-12';
        }
        $gross = $certificate ? null : self::cents($b['gross_cents'] ?? null);
        $net = $certificate ? null : self::cents($b['net_cents'] ?? null);
        $complete = $profile !== null && $month !== null
            && ($certificate ? $tax['tax_gross_cents'] !== null && $tax['tax_cents'] !== null : $gross !== null && $net !== null);
        if ($require && !$complete) {
            throw new HttpError(400, $certificate ? 'Person, Jahr, Bruttoarbeitslohn und Lohnsteuer angeben' : 'Person, Monat, Brutto und Netto angeben');
        }
        $this->pdo->beginTransaction();
        try {
            $file = $r['file'];
            // Ausgelagert: die Datei liegt auf dem Storage Share unter ihrem bisherigen Namen
            if (!Archive::away($r, $this->dir) && ((int) ($r['profile_id'] ?? 0) !== (int) ($profile['id'] ?? 0) || $r['month'] !== $month || $r['kind'] !== $kind)) {
                $file = $this->move($r['file'], $this->folder($profile, $month), $this->baseName($profile, $month, $kind));
            }
            $this->pdo->prepare('UPDATE payslips SET profile_id = ?, month = ?, kind = ?, file = ?, gross_cents = COALESCE(?, gross_cents), net_cents = COALESCE(?, net_cents),
                status = ? WHERE id = ?')
                ->execute([$profile['id'] ?? null, $month, $kind, $file, $gross, $net, $complete ? 'erfasst' : $r['status'], $id]);
            $saveTax();
            if ($complete && !$certificate) {
                (new Planning($this->pdo, $this->now))->saveSalary((int) $profile['id'], $month,
                    ['gross_cents' => $gross, 'net_cents' => $net, 'note' => 'aus Verdienstnachweis']);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            if (isset($file) && $file !== $r['file'] && is_file($this->dir . '/' . $file)) {
                rename($this->dir . '/' . $file, $this->dir . '/' . $r['file']);   // Datei zurück, Eintrag ist unverändert
            }
            throw $e;
        }
        return $this->get($id);
    }

    /** Nachweise eines Jahres (nach Abrechnungsmonat) und alle noch nicht erfassten. */
    public function list(int $year): array
    {
        return array_map(fn ($r) => $this->public($r), $this->rows(
            "SELECT * FROM payslips WHERE status = 'neu' OR substr(month, 1, 4) = ? ORDER BY status = 'neu' DESC, month DESC, id DESC", [(string) $year]));
    }

    public function get(int $id): array
    {
        $r = $this->row('SELECT * FROM payslips WHERE id = ?', [$id]);
        if ($r === null) {
            throw new HttpError(404, 'Verdienstnachweis nicht gefunden');
        }
        return $this->public($r);
    }

    /** @return array{0:string,1:string} [Inhalt, Dateiname] */
    public function file(int $id): array
    {
        $r = $this->row('SELECT * FROM payslips WHERE id = ?', [$id]);
        $path = $r ? $this->dir . '/' . $r['file'] : '';
        if ($r !== null && Archive::away($r, $this->dir)) {
            throw new HttpError(410, 'Die Datei ist älter als ' . Archive::YEARS . ' Jahre und liegt nur noch auf dem Storage Share');
        }
        if ($r === null || !is_file($path)) {
            throw new HttpError(404, 'Verdienstnachweis nicht gefunden');
        }
        return [(string) file_get_contents($path), basename($r['file'])];
    }

    /** Nachweis löschen; ein schon eingetragenes Gehalt bleibt stehen. */
    public function delete(int $id): void
    {
        $r = $this->row('SELECT * FROM payslips WHERE id = ?', [$id]);
        if ($r === null) {
            throw new HttpError(404, 'Verdienstnachweis nicht gefunden');
        }
        if (is_file($this->dir . '/' . $r['file'])) {
            unlink($this->dir . '/' . $r['file']);
        }
        $this->pdo->prepare('DELETE FROM payslips WHERE id = ?')->execute([$id]);
    }

    /** Für das Backup auf dem Pi: alle Dateien mit Prüfsumme. */
    public function manifest(): array
    {
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'file' => $r['file'], 'bytes' => (int) $r['bytes'], 'sha256' => $r['sha256']]
            + Archive::flags('verdienstnachweise', $r, $this->dir, $this->now), $this->rows('SELECT * FROM payslips ORDER BY id'));
    }

    /** Eltern-Profil anhand des Namens (für die Absender-Zuordnung der Mails). */
    public function parentByName(string $name): ?array
    {
        foreach ($this->rows("SELECT id, name FROM profiles WHERE role = 'parent'") as $p) {
            if (mb_strtolower(trim($p['name'])) === mb_strtolower(trim($name))) {
                return $p;
            }
        }
        return null;
    }

    // --- Fotos als PDF ----------------------------------------------------------------

    /**
     * JPEG-Fotos als PDF, eine Seite je Foto in A4-Breite. Die JPEGs werden mit /DCTDecode
     * unverändert eingebettet: keine neue Komprimierung, keine Zusatzbibliothek.
     * @param list<string> $jpegs
     */
    public static function photosToPdf(array $jpegs): string
    {
        if ($jpegs === [] || count($jpegs) > self::MAX_PAGES) {
            throw new HttpError(400, 'Ein bis ' . self::MAX_PAGES . ' Fotos schicken');
        }
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
        $kids = [];
        foreach ($jpegs as $jpeg) {
            if (!is_string($jpeg) || $jpeg === '' || strlen($jpeg) > self::MAX_PHOTO_BYTES) {
                throw new HttpError(413, 'Foto fehlt oder ist größer als 8 MB');
            }
            $info = @getimagesizefromstring($jpeg);
            if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1) {
                throw new HttpError(415, 'Bitte das Foto als JPEG schicken');
            }
            [$w, $h] = [(int) $info[0], (int) $info[1]];
            $channels = (int) ($info['channels'] ?? 3);
            $pw = '595.28';                                   // A4-Breite in Punkt
            $ph = number_format(595.28 * $h / $w, 2, '.', '');
            $cs = $channels === 1 ? '/DeviceGray' : ($channels === 4 ? '/DeviceCMYK /Decode [1 0 1 0 1 0 1 0]' : '/DeviceRGB');
            $page = count($objects) + 1;
            $content = "q $pw 0 0 $ph 0 0 cm /Im0 Do Q";
            $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pw $ph] /Resources << /XObject << /Im0 " . ($page + 2) . ' 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
            $objects[] = '<< /Length ' . strlen($content) . " >>\nstream\n$content\nendstream";
            $objects[] = "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode /Length "
                . strlen($jpeg) . " >>\nstream\n" . $jpeg . "\nendstream";
            $kids[] = "$page 0 R";
        }
        $objects[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objects[] = '<< /Title (Verdienstnachweis) /Producer (Familiendashboard) >>';
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $n = count($objects) + 1;
        $pdf .= "xref\n0 $n\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        return $pdf . "trailer\n<< /Size $n /Root 1 0 R /Info " . count($objects) . " 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    // --- intern -------------------------------------------------------------------------

    private function profile(mixed $id): ?array
    {
        if ($id === null || $id === '' || (int) $id === 0) {
            return null;
        }
        $p = $this->row("SELECT id, name FROM profiles WHERE id = ? AND role = 'parent'", [(int) $id]);
        if ($p === null) {
            throw new HttpError(400, 'Verdienstnachweise gibt es nur für Eltern');
        }
        return $p;
    }

    private static function kind(mixed $v): string
    {
        return $v === self::CERTIFICATE ? self::CERTIFICATE : 'nachweis';
    }

    private static function month(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || !preg_match('/^(19|20)\d{2}-(0[1-9]|1[0-2])$/', $v)) {
            throw new HttpError(400, 'Monat im Format JJJJ-MM');
        }
        return $v;
    }

    private static function cents(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $c = filter_var($v, FILTER_VALIDATE_INT);
        if ($c === false || $c < 0 || $c > 100_000_000) {
            throw new HttpError(400, 'Beträge in Cent, nicht negativ');
        }
        return $c;
    }

    private static function safe(string $name): string
    {
        $s = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', $name), '-');
        return $s === '' ? 'Ohne-Name' : $s;
    }

    private function folder(?array $profile, ?string $month): string
    {
        return $profile && $month ? self::safe($profile['name']) . '/' . substr($month, 0, 4) : self::INBOX;
    }

    private function baseName(?array $profile, ?string $month, string $kind): string
    {
        [$when, $what] = $kind === self::CERTIFICATE ? [substr((string) $month, 0, 4), '_Lohnsteuerbescheinigung'] : [$month, '_Verdienstnachweis'];
        return $profile && $month
            ? $when . $what . '_' . self::safe($profile['name'])
            : $this->now->format('Y-m-d') . $what . ($profile ? '_' . self::safe($profile['name']) : '');
    }

    /** Unter dem ersten freien Namen ablegen (Name.pdf, Name_2.pdf, …); 'x' verhindert Überschreiben. */
    private function write(string $folder, string $base, string $bytes): string
    {
        $this->ensureDir($this->dir . '/' . $folder);
        for ($n = 1; $n < 1000; $n++) {
            $relative = $folder . '/' . $base . ($n > 1 ? "_$n" : '') . '.pdf';
            $handle = $this->nameTaken($relative) ? false : @fopen($this->dir . '/' . $relative, 'x');
            if ($handle !== false) {
                $written = fwrite($handle, $bytes);
                fclose($handle);
                if ($written !== strlen($bytes)) {
                    @unlink($this->dir . '/' . $relative);
                    throw new \RuntimeException('Verdienstnachweis konnte nicht gespeichert werden');
                }
                return $relative;
            }
        }
        throw new \RuntimeException('Kein freier Dateiname für den Verdienstnachweis');
    }

    private function move(string $from, string $folder, string $base): string
    {
        $this->ensureDir($this->dir . '/' . $folder);
        for ($n = 1; $n < 1000; $n++) {
            $relative = $folder . '/' . $base . ($n > 1 ? "_$n" : '') . '.pdf';
            if ($relative === $from) {
                return $from;
            }
            if (!file_exists($this->dir . '/' . $relative) && !$this->nameTaken($relative)) {
                if (!rename($this->dir . '/' . $from, $this->dir . '/' . $relative)) {
                    throw new \RuntimeException('Verdienstnachweis konnte nicht verschoben werden');
                }
                return $relative;
            }
        }
        throw new \RuntimeException('Kein freier Dateiname für den Verdienstnachweis');
    }

    /** Auch die Namen ausgelagerter Dateien sind vergeben. */
    private function nameTaken(string $relative): bool
    {
        return $this->row('SELECT id FROM payslips WHERE file = ?', [$relative]) !== null;
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Ordner für Verdienstnachweise fehlt');
        }
    }

    private function public(array $r): array
    {
        $name = $r['profile_id'] ? ($this->row('SELECT name FROM profiles WHERE id = ?', [$r['profile_id']])['name'] ?? null) : null;
        return [
            'id' => (int) $r['id'], 'profile_id' => $r['profile_id'] === null ? null : (int) $r['profile_id'], 'person' => $name,
            'kind' => $r['kind'], 'month' => $r['month'], 'gross_cents' => $r['gross_cents'] === null ? null : (int) $r['gross_cents'],
            'net_cents' => $r['net_cents'] === null ? null : (int) $r['net_cents'], 'status' => $r['status'], 'source' => $r['source'],
            'from_addr' => $r['from_addr'], 'subject' => $r['subject'], 'created_at' => $r['created_at'], 'bytes' => (int) $r['bytes'],
            'folder' => dirname((string) $r['file']), 'name' => basename((string) $r['file']), 'file' => "/api/planning/payslips/{$r['id']}/file",
            'archived' => Archive::away($r, $this->dir),
        ] + array_map(fn ($v) => $v === null ? null : (int) $v, array_intersect_key($r, array_flip(self::TAX)));
    }

    private function row(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

/**
 * Lohn-Postfach abholen: Mails mit PDF-Anhang von freigegebenen Absendern werden als
 * Verdienstnachweis abgelegt und danach aus dem Postfach gelöscht. Mails von anderen
 * Absendern werden ebenfalls gelöscht (das Postfach ist nur dafür da) und gemeldet.
 *
 * Strato Hosting Basic hat keine Cronjobs: abgeholt wird, wenn ein Elternteil die Budgetplanung
 * öffnet (höchstens alle 5 Minuten, Knopf „Postfach jetzt abrufen“ jederzeit) und nachts vom
 * Raspberry Pi über /api/admin/payslip-mail.
 */
final class PayslipMail
{
    public const MAX_MAIL_BYTES = 25 * 1024 * 1024;
    public const AUTO_MINUTES = 5;

    /** @param array<string,string> $senders Absender-Adresse → Name des Elternteils */
    public function __construct(private Payslips $payslips, private PDO $pdo, private array $senders, private DateTimeImmutable $now)
    {
    }

    /** Darf der automatische Abruf wieder laufen? (merkt sich die Zeit) */
    public function due(): bool
    {
        $stmt = $this->pdo->prepare("SELECT value FROM settings WHERE key = 'payslip_mail_checked'");
        $stmt->execute();
        $last = (int) ($stmt->fetchColumn() ?: 0);
        return $this->now->getTimestamp() - $last >= self::AUTO_MINUTES * 60;
    }

    /** @return array{checked_at:string,stored:list<array>,ignored:list<string>,errors:list<string>} */
    public function fetch(PayslipInbox $inbox): array
    {
        $this->remember('payslip_mail_checked', (string) $this->now->getTimestamp());
        $result = ['checked_at' => $this->now->format(DATE_ATOM), 'stored' => [], 'ignored' => [], 'errors' => []];
        try {
            foreach ($inbox->ids() as $id) {
                if ($inbox->size($id) > self::MAX_MAIL_BYTES) {
                    $result['errors'][] = 'Mail größer als 25 MB übersprungen';
                    $inbox->delete($id);
                    continue;
                }
                $mail = PayslipMailParser::parse($inbox->fetch($id));
                $person = $this->senders[$mail['from']] ?? null;
                if ($person === null) {
                    $result['ignored'][] = $mail['from'] !== '' ? $mail['from'] : '(ohne Absender)';
                    $inbox->delete($id);
                    continue;
                }
                $profile = $this->payslips->parentByName($person);
                $certificate = (bool) preg_match('/lohnsteuerbescheinigung/i', $mail['subject']);
                $month = PayslipMailParser::monthFromText($mail['subject'])
                    ?? ($certificate && preg_match('/\b(20\d{2})\b/', $mail['subject'], $m) ? "$m[1]-12" : null);
                if ($mail['pdfs'] === []) {
                    $result['errors'][] = 'Mail „' . $mail['subject'] . '“ hatte keine PDF-Datei im Anhang';
                }
                $ok = true;
                foreach ($mail['pdfs'] as $pdf) {
                    try {
                        $result['stored'][] = $this->payslips->store(['source' => 'mail', 'profile_id' => $profile['id'] ?? null,
                            'month' => $month, 'kind' => $certificate ? Payslips::CERTIFICATE : null, 'from_addr' => $mail['from'], 'subject' => $mail['subject']], $pdf);
                    } catch (HttpError $e) {
                        $result['errors'][] = 'Anhang aus „' . $mail['subject'] . '“: ' . $e->getMessage();
                    } catch (\RuntimeException $e) {
                        $ok = false;   // Platte voll o. Ä.: Mail behalten und beim nächsten Mal erneut versuchen
                        $result['errors'][] = $e->getMessage();
                    }
                }
                if ($ok) {
                    $inbox->delete($id);
                }
            }
        } catch (\RuntimeException $e) {
            $result['errors'][] = $e->getMessage();
        } finally {
            $inbox->close();
        }
        $this->remember('payslip_mail_result', (string) json_encode(['checked_at' => $result['checked_at'], 'stored' => count($result['stored']),
            'ignored' => $result['ignored'], 'errors' => $result['errors']], JSON_UNESCAPED_UNICODE));
        return $result;
    }

    /** Letzter Abruf für die Anzeige in der App. */
    public function last(): ?array
    {
        $stmt = $this->pdo->prepare("SELECT value FROM settings WHERE key = 'payslip_mail_result'");
        $stmt->execute();
        $v = $stmt->fetchColumn();
        return is_string($v) ? json_decode($v, true) : null;
    }

    private function remember(string $key, string $value): void
    {
        $this->pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    }
}

/** Postfach, aus dem die Verdienstnachweise kommen (Tests ersetzen es). */
interface PayslipInbox
{
    /** @return list<string> */
    public function ids(): array;

    public function size(string $id): int;

    public function fetch(string $id): string;

    /** Zum Löschen markieren; gelöscht wird bei close() */
    public function delete(string $id): void;

    public function close(): void;
}

/** Schlanker IMAP-Zugang über TLS (ohne die PHP-Erweiterung imap, die es ab PHP 8.4 nicht mehr gibt). */
final class PayslipImap implements PayslipInbox
{
    /** @var resource */
    private $stream;
    private int $tag = 0;
    private int $exists = 0;
    /** @var array<string,int> */
    private array $sizes = [];

    public function __construct(string $host, int $port, string $user, string $password, int $timeout = 20)
    {
        $stream = @stream_socket_client("ssl://$host:$port", $errno, $error, $timeout, STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]));
        if ($stream === false) {
            throw new \RuntimeException("Lohn-Postfach nicht erreichbar ($host:$port)");
        }
        stream_set_timeout($stream, $timeout);
        $this->stream = $stream;
        if (!str_starts_with($this->line(), '* OK')) {
            throw new \RuntimeException('Unerwartete Antwort des Lohn-Postfachs');
        }
        $this->command('LOGIN ' . $this->quote($user) . ' ' . $this->quote($password), 'Anmeldung am Lohn-Postfach');
        foreach ($this->command('SELECT INBOX', 'Posteingang öffnen') as [$line]) {
            if (preg_match('/^\* (\d+) EXISTS/', $line, $m)) {
                $this->exists = (int) $m[1];
            }
        }
    }

    public function ids(): array
    {
        if ($this->exists === 0) {
            return [];
        }
        $ids = [];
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
        $this->check($id);
        foreach ($this->command("UID FETCH $id (BODY.PEEK[])", 'Mail lesen') as [$line, $literals]) {
            if ($literals && preg_match('/^\* \d+ FETCH /', $line)) {
                return $literals[0];
            }
        }
        throw new \RuntimeException('Mail nicht gefunden');
    }

    public function delete(string $id): void
    {
        $this->check($id);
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

    private function check(string $id): void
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
            throw new \RuntimeException('Lohn-Postfach antwortet nicht');
        }
        return rtrim($line, "\r\n");
    }

    /** @return list<array{0:string,1:list<string>}> Antwortzeilen mit den angekündigten Literalen {n} */
    private function command(string $cmd, string $what): array
    {
        $tag = 'L' . (++$this->tag);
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
                        throw new \RuntimeException('Verbindung zum Lohn-Postfach abgebrochen');
                    }
                    $data .= $chunk;
                }
                $literals[] = $data;
                $line .= ' ' . $this->line();
            }
            if (str_starts_with($line, "$tag ")) {
                if (!str_starts_with($line, "$tag OK")) {
                    throw new \RuntimeException("$what fehlgeschlagen");   // Antwort nicht weitergeben (könnte Zugangsdaten spiegeln)
                }
                return $out;
            }
            $out[] = [$line, $literals];
        }
    }
}

/** Mail zerlegen: Absender, Betreff und PDF-Anhänge. */
final class PayslipMailParser
{
    /** @return array{from:string,subject:string,pdfs:list<string>} */
    public static function parse(string $raw): array
    {
        [$headers, $body] = self::split($raw);
        $pdfs = [];
        self::walk($headers, $body, $pdfs, 0);
        $from = '';
        if (preg_match('/<\s*([^<>\s]+@[^<>\s]+)\s*>/', $headers['from'] ?? '', $m)
            || preg_match('/([^\s<>"]+@[^\s<>"]+)/', $headers['from'] ?? '', $m)) {
            $from = strtolower($m[1]);
        }
        return ['from' => $from, 'subject' => self::decodeHeader($headers['subject'] ?? ''), 'pdfs' => $pdfs];
    }

    /** Monat aus Betreff oder Dateiname: „11/2026“, „11.2026“, „2026-11“, „November 2026“. */
    public static function monthFromText(string $text): ?string
    {
        $months = ['januar' => 1, 'jänner' => 1, 'februar' => 2, 'märz' => 3, 'maerz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7,
            'august' => 8, 'september' => 9, 'oktober' => 10, 'november' => 11, 'dezember' => 12];
        $t = mb_strtolower($text);
        if (preg_match('/\b(' . implode('|', array_keys($months)) . ')\s+(20\d{2})\b/u', $t, $m)) {
            return sprintf('%s-%02d', $m[2], $months[$m[1]]);
        }
        if (preg_match('/\b(0?[1-9]|1[0-2])\s*[\/.]\s*(20\d{2})\b/', $t, $m)) {
            return sprintf('%s-%02d', $m[2], (int) $m[1]);
        }
        if (preg_match('/\b(20\d{2})-(0[1-9]|1[0-2])\b/', $t, $m)) {
            return "$m[1]-$m[2]";
        }
        return null;
    }

    /** @return array{0:array<string,string>,1:string} */
    private static function split(string $raw): array
    {
        $raw = str_replace("\r\n", "\n", $raw);
        $pos = str_starts_with($raw, "\n") ? -1 : strpos($raw, "\n\n");
        $head = $pos === false ? $raw : substr($raw, 0, max(0, $pos));
        $body = $pos === false ? '' : substr($raw, $pos + 2);
        $headers = [];
        foreach (explode("\n", (string) preg_replace('/\n[ \t]+/', ' ', $head)) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] ??= trim($v);
            }
        }
        return [$headers, $body];
    }

    /** @param array<string,string> $headers @param list<string> $pdfs */
    private static function walk(array $headers, string $body, array &$pdfs, int $depth): void
    {
        if ($depth > 8) {
            return;
        }
        $type = $headers['content-type'] ?? 'text/plain';
        $mime = strtolower(trim(explode(';', $type)[0]));
        if (str_starts_with($mime, 'multipart/')) {
            if (!preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^\s;]+))/i', $type, $m)) {
                return;
            }
            $boundary = $m[1] !== '' ? $m[1] : $m[2];
            $parts = explode("\n--$boundary", "\n" . $body);
            array_shift($parts);
            foreach ($parts as $part) {
                if (str_starts_with($part, '--')) {
                    break;
                }
                $nl = strpos($part, "\n");
                [$h, $b] = self::split($nl === false ? '' : substr($part, $nl + 1));
                self::walk($h, $b, $pdfs, $depth + 1);
            }
            return;
        }
        if ($mime === 'message/rfc822') {
            [$h, $b] = self::split(self::decodeBody($headers, $body));
            self::walk($h, $b, $pdfs, $depth + 1);
            return;
        }
        $names = ($headers['content-disposition'] ?? '') . ' ' . $type;
        if ($mime === 'application/pdf' || preg_match('/\.pdf\b/i', $names)
            || ($mime === 'application/octet-stream' && str_starts_with(self::decodeBody($headers, substr($body, 0, 64)), '%PDF'))) {
            $data = self::decodeBody($headers, $body);
            if (Receipts::isPdf($data)) {
                $pdfs[] = $data;
            }
        }
    }

    /** @param array<string,string> $headers */
    private static function decodeBody(array $headers, string $body): string
    {
        return match (strtolower(trim($headers['content-transfer-encoding'] ?? ''))) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body)),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    /** RFC 2047 (=?utf-8?Q?...?=) in UTF-8 */
    public static function decodeHeader(string $value): string
    {
        $value = (string) preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
        $out = preg_replace_callback('/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/', function (array $m): string {
            $bytes = strtoupper($m[2]) === 'B' ? (string) base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
            $charset = explode('*', $m[1])[0];
            return strtolower($charset) === 'utf-8' ? $bytes : (string) @mb_convert_encoding($bytes, 'UTF-8', $charset);
        }, $value);
        return trim(mb_scrub((string) $out, 'UTF-8'));
    }
}
