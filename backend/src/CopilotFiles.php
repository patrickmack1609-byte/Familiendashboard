<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Fotos und PDFs, die ein Elternteil dem Copilot anhängt. Sie liegen in data/copilot/ (nicht im Web, nicht in der Sicherung)
 * und verschwinden mit dem Gespräch, spätestens nach einem Tag. Als Beleg oder Verdienstnachweis abgelegt wird eine eigene Kopie.
 */
final class CopilotFiles
{
    public const MAX_JPEG = 7 * 1024 * 1024;      // beim Anbieter höchstens 10 MB als Base64
    public const MAX_PDF = 10 * 1024 * 1024;
    private const MAX_CHAT = 12 * 1024 * 1024;    // alle Dateien gehen bei jeder Anfrage mit
    private const MAX_FILES = 6;                  // je Frage
    private const KEEP = 86400;

    public function __construct(private readonly PDO $pdo, private readonly string $dir, private readonly int $profileId, private readonly int $now)
    {
    }

    /** @return array{id:int,name:string,pdf:bool} */
    public function add(string $name, string $bytes): array
    {
        $pdf = Receipts::isPdf($bytes);
        if ($pdf ? strlen($bytes) > self::MAX_PDF : strlen($bytes) > self::MAX_JPEG) {
            throw new HttpError(413, $pdf ? 'Die PDF-Datei ist größer als 10 MB' : 'Das Foto ist größer als 7 MB');
        }
        if (!$pdf && (@getimagesizefromstring($bytes)[2] ?? null) !== IMAGETYPE_JPEG) {
            throw new HttpError(415, 'Bitte ein Foto oder eine PDF-Datei');
        }
        $name = trim((string) preg_replace('/[\p{C}<>„“"]+/u', ' ', mb_scrub($name)));
        $name = mb_substr($name !== '' ? $name : ($pdf ? 'Dokument.pdf' : 'Foto'), 0, 100);
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Ordner für Copilot-Dateien lässt sich nicht anlegen');
        }
        $file = bin2hex(random_bytes(16));
        // Erst der Eintrag, dann die Datei: Aufräumen löscht Dateien ohne Eintrag
        $this->pdo->prepare('INSERT INTO copilot_files (profile_id, file, name, pdf, bytes, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->profileId, $file, $name, (int) $pdf, strlen($bytes), $this->now]);
        $id = (int) $this->pdo->lastInsertId();
        if (@file_put_contents($this->dir . '/' . $file, $bytes) !== strlen($bytes)) {
            $this->pdo->prepare('DELETE FROM copilot_files WHERE id = ?')->execute([$id]);
            throw new \RuntimeException('Datei konnte nicht gespeichert werden');
        }
        return ['id' => $id, 'name' => $name, 'pdf' => $pdf];
    }

    /** Hochgeladene Dateien an eine Frage hängen. @return list<array<string,mixed>> */
    public function attach(mixed $ids, int $chatId): array
    {
        $ids = array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));
        if (count($ids) > self::MAX_FILES) {
            throw new HttpError(400, 'Höchstens ' . self::MAX_FILES . ' Dateien auf einmal');
        }
        $rows = [];
        foreach ($ids as $id) {
            $stmt = $this->pdo->prepare('SELECT * FROM copilot_files WHERE id = ? AND profile_id = ? AND chat_id IS NULL');
            $stmt->execute([$id, $this->profileId]);
            $rows[] = $stmt->fetch() ?: throw new HttpError(404, 'Eine Datei ist nicht mehr da. Bitte noch einmal anhängen.');
            $this->pdo->prepare('UPDATE copilot_files SET chat_id = ? WHERE id = ?')->execute([$chatId, $id]);
        }
        $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(bytes), 0) FROM copilot_files WHERE chat_id = ?');
        $stmt->execute([$chatId]);
        if ($rows && (int) $stmt->fetchColumn() > self::MAX_CHAT) {
            throw new HttpError(413, 'Zu viele oder zu große Dateien in diesem Gespräch (zusammen höchstens 12 MB). Bitte ein neues Gespräch beginnen oder weniger anhängen.');
        }
        return $rows;
    }

    /** Eine Datei aus dem laufenden Gespräch dieses Elternteils. @return array{name:string,pdf:bool,bytes:string} */
    public function get(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM copilot_files WHERE id = ? AND profile_id = ? AND chat_id IS NOT NULL');
        $stmt->execute([$id, $this->profileId]);
        $row = $stmt->fetch() ?: throw new HttpError(404, "Es gibt keine Datei $id in diesem Gespräch");
        $bytes = @file_get_contents($this->dir . '/' . $row['file']);
        if ($bytes === false) {
            throw new HttpError(409, 'Eine Datei aus diesem Gespräch ist nicht mehr da. Bitte oben ein neues Gespräch beginnen.');
        }
        return ['name' => $row['name'], 'pdf' => (bool) $row['pdf'], 'bytes' => $bytes];
    }

    /** Block für die Anfrage an die KI; bei jeder Anfrage gleich, damit das Gespräch unverändert bleibt. @return array<string,mixed> */
    public function block(int $id): array
    {
        $f = $this->get($id);
        return ['type' => $f['pdf'] ? 'document' : 'image',
            'source' => ['type' => 'base64', 'media_type' => $f['pdf'] ? 'application/pdf' : 'image/jpeg', 'data' => base64_encode($f['bytes'])]];
    }

    /** Dateien ohne Eintrag löschen (Gespräch weg) und solche, die nie abgeschickt wurden. */
    public static function cleanUp(PDO $pdo, string $dir, int $now): void
    {
        $pdo->prepare('DELETE FROM copilot_files WHERE chat_id IS NULL AND created_at < ?')->execute([$now - self::KEEP]);
        $found = is_dir($dir) ? array_diff(scandir($dir) ?: [], ['.', '..']) : [];
        if ($found) {
            foreach (array_diff($found, $pdo->query('SELECT file FROM copilot_files')->fetchAll(PDO::FETCH_COLUMN)) as $file) {
                @unlink($dir . '/' . $file);
            }
        }
    }
}
