<?php
declare(strict_types=1);

namespace Familie;

use PDO;

/**
 * Ordnet Terminen ein Bild zu, damit Kinder sie ohne Lesen erkennen.
 *
 * Ein Bild ist entweder ein Emoji oder ein Pfad/URL zu einem Foto
 * (z.B. /bilder/oma.jpg). Eltern können eigene Regeln in der Tabelle
 * image_rules anlegen; diese haben Vorrang vor der Standardliste.
 */
final class Images
{
    public const FALLBACK = '📅';

    /** @var list<array{0:string,1:string}> Stichwort (klein) => Bild */
    public const DEFAULT_RULES = [
        ['geburtstag', '🎂'],
        ['kita', '🏫'],
        ['kindergarten', '🏫'],
        ['schule', '🎒'],
        ['zahnarzt', '🦷'],
        ['arzt', '🩺'],
        ['kinderarzt', '🩺'],
        ['schwimm', '🏊'],
        ['turnen', '🤸'],
        ['ballett', '🩰'],
        ['tanz', '💃'],
        ['fußball', '⚽'],
        ['fussball', '⚽'],
        ['musik', '🎵'],
        ['oma', '👵'],
        ['opa', '👴'],
        ['zoo', '🦁'],
        ['spielplatz', '🛝'],
        ['urlaub', '🏖️'],
        ['ferien', '🏖️'],
        ['einkauf', '🛒'],
        ['frisör', '💇'],
        ['friseur', '💇'],
        ['bibliothek', '📚'],
        ['weihnacht', '🎄'],
        ['ostern', '🐰'],
        ['essen', '🍽️'],
        ['besuch', '🏠'],
    ];

    /** @return list<array{0:string,1:string}> */
    public static function loadRules(PDO $pdo): array
    {
        $custom = [];
        foreach ($pdo->query('SELECT keyword, image FROM image_rules') as $r) {
            $custom[] = [mb_strtolower($r['keyword']), $r['image']];
        }
        return array_merge($custom, self::DEFAULT_RULES);
    }

    /** @param list<array{0:string,1:string}> $rules */
    public static function imageFor(string $title, array $rules): string
    {
        $text = mb_strtolower($title);
        foreach ($rules as [$keyword, $image]) {
            if (str_contains($text, $keyword)) {
                return $image;
            }
        }
        return self::FALLBACK;
    }
}
