<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Belege-Archiv: Fotos von Kassenzetteln und Rechnungen als PDF, 10 Jahre aufbewahrt.
 *
 * - Dateien liegen in data/belege/JJJJ/ bzw. bei Haken „Steuererklärung“ in
 *   data/belege/Steuererklärung/JJJJ/ (Jahr = Kaufdatum), außerhalb von public/, nie direkt im Web.
 *   Ändert sich Haken oder Datum, wird die Datei umsortiert.
 * - Abrufen nur für Eltern über die API.
 * - Aufbewahrung wie bei Steuerunterlagen: bis zum Ende des Kaufjahres plus 10 Jahre,
 *   danach löscht purge() Datei und Eintrag. Ohne Cronjob (Strato Basic) läuft purge()
 *   höchstens einmal am Tag beim Aufrufen der Belege bzw. beim Hochladen.
 * - Fotos (Kassenzettel, Belege, Rechnungen) werden als PDF gespeichert: das JPEG kommt unverändert
 *   (ohne neue Komprimierung) auf eine Seite in A4-Breite. PNG/WebP werden vorher in JPEG umgewandelt.
 * - Dateiname: Datum_Kategorie_Nummer, z. B. 2026-12-09_Lebensmittel_01.pdf (Datum als JJJJ-MM-TT,
 *   damit der Ordner nach Datum sortiert ist). Ändern sich Datum oder Kategorie, wird umbenannt.
 * - Nach 2 Jahren liegt die Datei nur noch auf dem Storage Share, der Eintrag bleibt hier (Archive.php).
 * - Wird die Ausgabe gelöscht, bleibt der Beleg im Archiv (ohne Verknüpfung).
 */
final class Receipts
{
    public const KEEP_YEARS = 10;
    public const TAX_FOLDER = 'Steuererklärung';
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_PDF_BYTES = 20 * 1024 * 1024;
    private const TYPES = [IMAGETYPE_JPEG => ['image/jpeg', 'jpg'], IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_WEBP => ['image/webp', 'webp']];

    public function __construct(private PDO $pdo, private string $dir, private DateTimeZone $tz, private DateTimeImmutable $today)
    {
    }

    /** Foto zu einer Ausgabe speichern (ersetzt ein früheres Foto dieser Ausgabe). */
    public function store(int $expenseId, string $bytes, array $profile): array
    {
        $expense = $this->row('SELECT e.*, c.name AS category FROM expenses e JOIN budget_categories c ON c.id = e.category_id WHERE e.id = ?', [$expenseId]);
        if ($expense === null) {
            throw new HttpError(404, 'Ausgabe nicht gefunden');
        }
        if (self::isPdf($bytes)) {
            if (strlen($bytes) > self::MAX_PDF_BYTES) {
                throw new HttpError(413, 'Die PDF-Datei ist größer als 20 MB');
            }
            [$mime, $ext] = ['application/pdf', 'pdf'];
        } else {
            if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
                throw new HttpError(413, 'Foto fehlt oder ist größer als 8 MB');
            }
            $info = @getimagesizefromstring($bytes);
            if ($info === false || !isset(self::TYPES[$info[2]])) {
                throw new HttpError(415, 'Bitte ein Foto (JPEG, PNG, WebP) oder eine PDF-Datei');
            }
            if ($info[2] !== IMAGETYPE_JPEG) {
                $bytes = self::toJpeg($bytes);
                $info = getimagesizefromstring($bytes);
            }
            $bytes = self::jpegToPdf($bytes, (int) $info[0], (int) $info[1], (int) ($info['channels'] ?? 3), $expense);
            [$mime, $ext] = ['application/pdf', 'pdf'];
        }
        $folder = self::folder($expense);
        $this->ensureDir($this->dir . '/' . $folder);
        // Nächste freie Nummer; 'x' legt die Datei nur an, wenn es sie noch nicht gibt (zwei gleichzeitige Uploads).
        for ($n = 1; ; $n++) {
            $relative = $folder . '/' . self::baseName($expense, $n) . '.' . $ext;
            $handle = $this->nameTaken($relative) ? false : @fopen($this->dir . '/' . $relative, 'x');
            if ($handle !== false) {
                break;
            }
            if ($n > 999) {
                throw new \RuntimeException('Keine freie Nummer für den Beleg');
            }
        }
        $path = $this->dir . '/' . $relative;
        $written = fwrite($handle, $bytes);
        fclose($handle);
        if ($written !== strlen($bytes)) {
            @unlink($path);
            throw new \RuntimeException('Beleg konnte nicht gespeichert werden');
        }
        $old = $this->row('SELECT * FROM receipts WHERE expense_id = ?', [$expenseId]);
        $this->pdo->beginTransaction();
        try {
            if ($old !== null) {
                $this->pdo->prepare('DELETE FROM receipts WHERE id = ?')->execute([$old['id']]);
            }
            $this->pdo->prepare('INSERT INTO receipts (expense_id, file, mime, bytes, sha256, store, amount_cents, spent_on, category, tax, created_by, created_at, delete_after)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$expenseId, $relative, $mime, strlen($bytes), hash('sha256', $bytes), $expense['description'], $expense['amount_cents'],
                    $expense['spent_on'], $expense['category'], (int) $expense['tax'], $profile['name'], $this->today->format(DATE_ATOM),
                    self::deleteAfter((string) $expense['spent_on'])]);
            $id = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            @unlink($path);
            throw $e;
        }
        if ($old !== null && is_file($this->dir . '/' . $old['file'])) {
            unlink($this->dir . '/' . $old['file']);   // altes Foto erst nach erfolgreichem Speichern weg
        }
        $this->purge();
        return $this->public($this->row('SELECT * FROM receipts WHERE id = ?', [$id]));
    }

    /**
     * Ein JPEG als einseitiges PDF (A4-Breite, Höhe nach Seitenverhältnis). Das JPEG wird mit /DCTDecode
     * eingebettet, also Byte für Byte wie fotografiert, ohne Qualitätsverlust und ohne Zusatzbibliothek.
     */
    public static function jpegToPdf(string $jpeg, int $w, int $h, int $channels = 3, array $expense = []): string
    {
        if ($w < 1 || $h < 1) {
            throw new HttpError(415, 'Das Foto ist leer');
        }
        $pw = 595.28;                         // A4-Breite in Punkt
        $ph = round($pw * $h / $w, 2);
        $pwS = number_format($pw, 2, '.', '');
        $phS = number_format($ph, 2, '.', '');
        $cs = $channels === 1 ? '/DeviceGray' : ($channels === 4 ? '/DeviceCMYK /Decode [1 0 1 0 1 0 1 0]' : '/DeviceRGB');
        // Titel als UTF-16 (Umlaute in Kategorie/Geschäft)
        $text = 'Beleg' . ($expense ? ' ' . trim(($expense['spent_on'] ?? '') . ' ' . ($expense['category'] ?? '') . ' ' . ($expense['description'] ?? '')) : '');
        $title = '<' . bin2hex("\xFE\xFF" . mb_convert_encoding(mb_substr($text, 0, 120), 'UTF-16BE', 'UTF-8')) . '>';
        $content = "q $pwS 0 0 $phS 0 0 cm /Im0 Do Q";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pwS $phS] /Resources << /XObject << /Im0 5 0 R >> >> /Contents 4 0 R >>",
            '<< /Length ' . strlen($content) . " >>\nstream\n$content\nendstream",
            "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode /Length "
                . strlen($jpeg) . " >>\nstream\n" . $jpeg . "\nendstream",
            "<< /Title $title /Producer (Familiendashboard) >>",
        ];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R /Info 6 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $pdf;
    }

    /** PNG/WebP in JPEG umwandeln (GD); ohne GD wird abgelehnt. */
    private static function toJpeg(string $bytes): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new HttpError(415, 'Bitte das Foto als JPEG hochladen');
        }
        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            throw new HttpError(415, 'Das Foto lässt sich nicht lesen');
        }
        // Transparenz auf Weiß legen
        $bg = imagecreatetruecolor(imagesx($img), imagesy($img));
        imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
        imagecopy($bg, $img, 0, 0, 0, 0, imagesx($img), imagesy($img));
        ob_start();
        imagejpeg($bg, null, 90);
        return (string) ob_get_clean();
    }

    /** PDF erkennt man am Anfang „%PDF-“ (höchstens nach ein paar Bytes Vorspann) und am Ende „%%EOF“. */
    public static function isPdf(string $bytes): bool
    {
        $start = strpos(substr($bytes, 0, 1024), '%PDF-');
        return $start !== false && str_contains(substr($bytes, -2048), '%%EOF');
    }

    /** Ordner (relativ) für eine Ausgabe: JJJJ oder Steuererklärung/JJJJ, Jahr = Kaufdatum. */
    public static function folder(array $expense): string
    {
        $year = substr((string) $expense['spent_on'], 0, 4);
        return (int) ($expense['tax'] ?? 0) ? self::TAX_FOLDER . '/' . $year : $year;
    }

    /** Datum_Kategorie_Nummer ohne Endung, z. B. 2026-12-09_Lebensmittel_01. */
    public static function baseName(array $expense, int $n): string
    {
        return sprintf('%s_%02d', self::prefix($expense), $n);
    }

    /** Datum_Kategorie; Sonderzeichen der Kategorie werden zu „-“ (Umlaute bleiben). */
    private static function prefix(array $expense): string
    {
        $category = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', (string) $expense['category']), '-');
        return $expense['spent_on'] . '_' . ($category === '' ? 'Ohne-Kategorie' : $category);
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Ordner für Belege fehlt');
        }
    }

    /** Letzter Tag der Aufbewahrung: 31.12. des Kaufjahres + 10 Jahre. */
    public static function deleteAfter(string $spentOn): string
    {
        return ((int) substr($spentOn, 0, 4) + self::KEEP_YEARS) . '-12-31';
    }

    public function list(?string $year = null, bool $taxOnly = false): array
    {
        $this->purgeDaily();
        $sql = 'SELECT * FROM receipts WHERE 1';
        $params = [];
        if ($taxOnly) {
            $sql .= ' AND tax = 1';
        }
        if ($year !== null && $year !== '') {
            if (!preg_match('/^\d{4}$/', $year)) {
                throw new HttpError(400, 'year im Format JJJJ');
            }
            $sql .= ' AND substr(spent_on, 1, 4) = ?';
            $params[] = $year;
        }
        return array_map(fn ($r) => $this->public($r), $this->rows($sql . ' ORDER BY spent_on DESC, id DESC', $params));
    }

    /** Jahre mit Belegen (für die Auswahl), neueste zuerst. */
    public function years(): array
    {
        return array_map('intval', array_column($this->rows('SELECT DISTINCT substr(spent_on, 1, 4) AS y FROM receipts ORDER BY y DESC'), 'y'));
    }

    /** @return array{0:string,1:string,2:string} [Dateiinhalt, MIME-Typ, Dateiname] */
    public function file(int $id): array
    {
        $r = $this->row('SELECT * FROM receipts WHERE id = ?', [$id]);
        $path = $r ? $this->dir . '/' . $r['file'] : '';
        if ($r !== null && Archive::away($r, $this->dir)) {
            throw new HttpError(410, 'Die Datei ist älter als ' . Archive::YEARS . ' Jahre und liegt nur noch auf dem Storage Share');
        }
        if ($r === null || !is_file($path)) {
            throw new HttpError(404, 'Beleg nicht gefunden');
        }
        return [(string) file_get_contents($path), $r['mime'], basename($r['file'])];
    }

    public function delete(int $id): void
    {
        $r = $this->row('SELECT * FROM receipts WHERE id = ?', [$id]);
        if ($r === null) {
            throw new HttpError(404, 'Beleg nicht gefunden');
        }
        $this->remove($r);
    }

    /** Ausgabe geändert: Angaben am Beleg nachziehen (auch die Aufbewahrungsfrist). */
    public function sync(int $expenseId): void
    {
        $e = $this->row('SELECT e.*, c.name AS category FROM expenses e JOIN budget_categories c ON c.id = e.category_id WHERE e.id = ?', [$expenseId]);
        if ($e === null) {
            return;
        }
        $r = $this->row('SELECT * FROM receipts WHERE expense_id = ?', [$expenseId]);
        if ($r === null) {
            return;
        }
        // Umsortieren bzw. umbenennen, wenn sich Haken „Steuererklärung“, Datum oder Kategorie geändert haben
        $file = $r['file'];
        $folder = self::folder($e);
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $current = basename($file, '.' . $ext);
        $stillFits = dirname($file) === $folder && preg_replace('/_\d+$/', '', $current) === self::prefix($e);
        if (!$stillFits && is_file($this->dir . '/' . $file)) {
            $this->ensureDir($this->dir . '/' . $folder);
            for ($n = 1; file_exists($this->dir . '/' . ($target = $folder . '/' . self::baseName($e, $n) . '.' . $ext)) || $this->nameTaken($target); $n++) {
            }
            if (!rename($this->dir . '/' . $file, $this->dir . '/' . $target)) {
                throw new \RuntimeException('Beleg konnte nicht verschoben werden');
            }
            $file = $target;
        }
        $this->pdo->prepare('UPDATE receipts SET store = ?, amount_cents = ?, spent_on = ?, category = ?, tax = ?, file = ?, delete_after = ? WHERE id = ?')
            ->execute([$e['description'], $e['amount_cents'], $e['spent_on'], $e['category'], (int) $e['tax'], $file,
                self::deleteAfter((string) $e['spent_on']), $r['id']]);
    }

    /** Ausgabe gelöscht: Beleg bleibt, Verknüpfung fällt weg. */
    public function detach(int $expenseId): void
    {
        $this->pdo->prepare('UPDATE receipts SET expense_id = NULL WHERE expense_id = ?')->execute([$expenseId]);
    }

    /** Abgelaufene Belege löschen. @return int Anzahl */
    public function purge(): int
    {
        $old = $this->rows('SELECT * FROM receipts WHERE delete_after < ?', [$this->today->format('Y-m-d')]);
        foreach ($old as $r) {
            $this->remove($r);
        }
        $this->pdo->prepare("INSERT INTO settings (key, value) VALUES ('receipts_purged', ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value")
            ->execute([$this->today->format('Y-m-d')]);
        return count($old);
    }

    private function purgeDaily(): void
    {
        $last = $this->row("SELECT value FROM settings WHERE key = 'receipts_purged'")['value'] ?? '';
        if ($last !== $this->today->format('Y-m-d')) {
            $this->purge();
        }
    }

    /** Für das Backup: alle Belege mit Prüfsumme. */
    public function manifest(): array
    {
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'file' => $r['file'], 'bytes' => (int) $r['bytes'], 'sha256' => $r['sha256'],
            'delete_after' => $r['delete_after']] + Archive::flags('belege', $r, $this->dir, $this->today),
            $this->rows('SELECT * FROM receipts ORDER BY id'));
    }

    /** Gehört der Name schon einem Beleg? Auch ausgelagerte zählen, sonst gäbe es den Namen auf dem Storage Share doppelt. */
    private function nameTaken(string $relative): bool
    {
        return $this->row('SELECT id FROM receipts WHERE file = ?', [$relative]) !== null;
    }

    private function remove(array $r): void
    {
        $path = $this->dir . '/' . $r['file'];
        if (is_file($path)) {
            unlink($path);
        }
        $this->pdo->prepare('DELETE FROM receipts WHERE id = ?')->execute([$r['id']]);
    }

    private function public(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'expense_id' => $r['expense_id'] === null ? null : (int) $r['expense_id'],
            'store' => $r['store'], 'amount_cents' => (int) $r['amount_cents'], 'spent_on' => $r['spent_on'],
            'category' => $r['category'], 'created_by' => $r['created_by'], 'bytes' => (int) $r['bytes'],
            'tax' => (bool) $r['tax'], 'folder' => dirname((string) $r['file']), 'name' => basename((string) $r['file']),
            'delete_after' => $r['delete_after'], 'image' => "/api/receipts/{$r['id']}/image", 'mime' => $r['mime'],
            'archived' => Archive::away($r, $this->dir),
        ];
    }

    private function row(string $sql, array $params = []): ?array
    {
        return $this->rows($sql, $params)[0] ?? null;
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
