<?php
declare(strict_types=1);

namespace Familie;

/** Was der Copilot in einem Gespräch darf: Eltern (CopilotTools) oder Kinder (CopilotKidTools). */
interface CopilotToolset
{
    /** Anweisungen an die KI */
    public static function system(): string;

    /** Wie gründlich die KI überlegt (low = schneller) */
    public static function effort(): string;

    /** @return list<array<string,mixed>> Werkzeuge für die KI */
    public static function definitions(): array;

    /** @return array<string,string> Werkzeug → woher die Daten kommen, für die Anzeige */
    public static function labels(): array;

    /** Verändert das Werkzeug etwas (braucht also die Bestätigung)? */
    public static function writes(string $name): bool;

    /** Angaben, die in der ersten Frage eines Gesprächs stehen */
    public function facts(string $me): string;

    /** @return array<string,mixed> */
    public function read(string $name, array $in): array;

    /** Prüfen ohne zu speichern. @return array{title:string,lines:list<array{0:string,1:string}>} */
    public function preview(string $name, array $in): array;

    public function save(string $name, array $in): void;
}
