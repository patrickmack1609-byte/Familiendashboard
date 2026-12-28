<?php
declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use PDO;

/**
 * Alte Dateien nur noch auf dem Storage Share (Hetzner): Belege, Verdienstnachweise und Excel-Abschlüsse
 * bleiben 2 Jahre auf Strato, danach löscht sie die App hier. Beträge, Daten und Listen bleiben in der Datenbank.
 *
 * Welche Dateien weg dürfen, meldet das Backup, nachdem es die Kopien geprüft hat: ShareBackup.php (Storage Share)
 * oder ein eigener Homeserver (POST /admin/archive mit Art, id und Prüfsumme, docs/backup-pi.md). Gelöscht wird nur, was alt genug ist UND dieselbe Prüfsumme hat.
 *
 * Es zählt das Datum des Dokuments: Kaufdatum, Ende des Abrechnungsmonats, Ende des abgeschlossenen Monats oder Jahres.
 */
final class Archive
{
    public const YEARS = 2;
    private const TABLES = ['belege' => 'receipts', 'verdienstnachweise' => 'payslips', 'budgetplanung' => 'plan_exports'];

    /** @param array<string,string> $dirs Art → Ordner der Dateien */
    public function __construct(private PDO $pdo, private array $dirs, private DateTimeImmutable $today)
    {
    }

    /** Liegt die Datei nur noch auf dem Storage Share? (Nach dem Zurückspielen eines Backups ist sie wieder hier.) */
    public static function away(array $row, string $dir): bool
    {
        return ($row['archived_at'] ?? null) !== null && !is_file($dir . '/' . $row['file']);
    }

    /** Darf die Datei von Strato weg? */
    public static function due(string $kind, array $row, string $dir, DateTimeImmutable $today): bool
    {
        if (self::away($row, $dir)) {
            return false;
        }
        $day = match ($kind) {
            'belege' => (string) $row['spent_on'],
            // Noch nicht geprüfte Nachweise braucht die App zum Auslesen
            'verdienstnachweise' => $row['status'] === 'erfasst' && $row['month'] ? self::monthEnd($row['month']) : null,
            'budgetplanung' => strlen($row['period']) === 4 ? $row['period'] . '-12-31' : self::monthEnd($row['period']),
        };
        return $day !== null && $day < $today->modify('-' . self::YEARS . ' years')->format('Y-m-d');
    }

    /** Felder für die Backup-Liste des Pi. @return array{archived:bool,due:bool} */
    public static function flags(string $kind, array $row, string $dir, DateTimeImmutable $today): array
    {
        return ['archived' => self::away($row, $dir), 'due' => self::due($kind, $row, $dir, $today)];
    }

    /**
     * Dateien mit geprüfter Kopie hier löschen.
     * @return array{released:int,bytes:int,skipped:list<string>}
     */
    public function release(mixed $files): array
    {
        if (!is_array($files)) {
            throw new HttpError(400, 'files fehlt');
        }
        $out = ['released' => 0, 'bytes' => 0, 'skipped' => []];
        foreach ($files as $f) {
            $kind = is_array($f) && is_string($f['kind'] ?? null) ? $f['kind'] : '';
            $table = self::TABLES[$kind] ?? throw new HttpError(400, 'Unbekannte Art');
            $id = (int) ($f['id'] ?? 0);
            $stmt = $this->pdo->prepare("SELECT * FROM $table WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $dir = $this->dirs[$kind];
            // Inzwischen geändert (andere Prüfsumme), gelöscht oder noch zu jung: bleibt hier
            if ($row === false || !is_string($f['sha256'] ?? null) || !hash_equals($row['sha256'], $f['sha256'])
                || !self::due($kind, $row, $dir, $this->today)) {
                $out['skipped'][] = "$kind/$id";
                continue;
            }
            // Erst vermerken, dann löschen: bricht es dazwischen ab, ist die Datei noch da und kommt nächste Nacht dran
            $this->pdo->prepare("UPDATE $table SET archived_at = ? WHERE id = ?")->execute([$this->today->format(DATE_ATOM), $id]);
            $path = $dir . '/' . $row['file'];
            if (is_file($path) && !unlink($path)) {
                $out['skipped'][] = "$kind/$id";
                continue;
            }
            $out['released']++;
            $out['bytes'] += (int) $row['bytes'];
        }
        return $out;
    }

    private static function monthEnd(string $month): string
    {
        return (new DateTimeImmutable($month . '-01'))->format('Y-m-t');
    }
}
