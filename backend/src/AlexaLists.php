<?php
declare(strict_types=1);

namespace Familie;

/**
 * Listen per Sprache (Einkaufsliste und eigene Listen): befüllen, vorlesen, abhaken, entfernen, neu anlegen.
 * Gesprochene Namen treffen selten genau, darum wird großzügig gesucht. Passt mehreres, fragt Alexa nach,
 * statt das Falsche zu ändern. Ganze Listen löscht Alexa nie, das geht nur in der App.
 */
final class AlexaLists
{
    private const MAX_READ = 20;

    public function __construct(private Lists $lists)
    {
    }

    /** „Milch, Eier und Butter“ auf eine Liste. Ohne Listennamen: Einkaufsliste. */
    public function add(string $items, string $listName): string
    {
        $titles = self::split($items);
        if (!$titles) {
            throw new AlexaQuestion('Was soll auf die Liste?');
        }
        $list = $this->lists->get($this->findList($listName)['id']);
        $added = $already = [];
        foreach ($titles as $title) {
            $same = array_values(array_filter($list['items'], fn ($i) => self::key($i['title']) === self::key($title)));
            if ($same && !$same[0]['done']) {
                $already[] = $title;
                continue;
            }
            // Schon abgehakt auf der Liste: wieder öffnen statt doppelt eintragen
            $same ? $this->lists->updateItem($list['id'], $same[0]['id'], ['done' => false])
                : $this->lists->addItem($list['id'], ['title' => $title], 'Alexa');
            $added[] = $title;
        }
        $where = $list['kind'] === 'shopping' ? 'auf der Einkaufsliste' : "auf der Liste {$list['name']}";
        $text = $added ? Alexa::join($added) . (count($added) > 1 ? ' stehen ' : ' steht ') . "$where." : '';
        if ($already) {
            $text .= ($text ? ' ' : '') . Alexa::join($already) . (count($already) > 1 ? ' waren' : ' war') . ' schon drauf.';
        }
        return $text;
    }

    public function read(string $listName): string
    {
        $list = $this->lists->get($this->findList($listName)['id']);
        $open = array_values(array_filter($list['items'], fn ($i) => !$i['done']));
        $name = self::spokenName($list);
        if (!$open) {
            return "$name: " . ($list['items'] ? 'alles abgehakt.' : 'noch nichts drauf.');
        }
        $names = array_map(fn ($i) => trim("{$i['quantity']} {$i['title']}"), array_slice($open, 0, self::MAX_READ));
        $more = count($open) - count($names);
        return "$name, " . (count($open) === 1 ? 'ein Eintrag' : count($open) . ' Einträge') . ': '
            . ($more ? implode(', ', $names) . " und noch $more weitere." : Alexa::join($names) . '.');
    }

    /** Abhaken oder (bei $delete) ganz entfernen. Ohne Listennamen: erst Einkaufsliste, dann die anderen Listen. */
    public function finish(string $items, string $listName, bool $delete): string
    {
        $titles = self::split($items);
        if (!$titles) {
            throw new AlexaQuestion($delete ? 'Was soll von der Liste weg?' : 'Was soll ich abhaken?');
        }
        $lists = $listName !== '' ? [$this->findList($listName)]
            : array_filter($this->lists->all(), fn ($l) => !$l['template']);   // Einkaufsliste steht vorn
        $done = $missing = [];
        foreach ($titles as $title) {
            $hit = null;
            foreach ($lists as $l) {
                $all = $this->lists->items($l['id'], false);
                $hit = $this->findItem($title, $delete ? $all : array_filter($all, fn ($i) => !$i['done']));
                if ($hit) {
                    break;
                }
            }
            if (!$hit) {
                $missing[] = $title;
                continue;
            }
            $delete ? $this->lists->deleteItem($hit['list_id'], $hit['id']) : $this->lists->updateItem($hit['list_id'], $hit['id'], ['done' => true]);
            $done[] = $hit['title'];
        }
        $text = $done ? 'Okay, ' . Alexa::join($done) . (count($done) > 1 ? ' sind ' : ' ist ') . ($delete ? 'gelöscht.' : 'abgehakt.') : '';
        if ($missing) {
            $text .= ($text ? ' ' : '') . Alexa::join($missing) . ' habe ich ' . ($listName !== '' ? 'dort nicht' : 'auf keiner Liste') . ' gefunden.';
        }
        return $text;
    }

    public function clearDone(string $listName): string
    {
        $list = $this->findList($listName);
        $n = $this->lists->clearDone($list['id']);
        return self::spokenName($list) . ': ' . ($n === 0 ? 'nichts abgehakt, es bleibt alles stehen.'
            : ($n === 1 ? 'ein abgehakter Eintrag entfernt.' : "$n abgehakte Einträge entfernt."));
    }

    /** Neue Liste; heißt eine Vorlage so, wird sie mit ihren Einträgen kopiert. */
    public function create(string $name): string
    {
        if ($name === '') {
            throw new AlexaQuestion('Wie soll die Liste heißen?');
        }
        $template = null;
        foreach ($this->lists->all() as $l) {
            if (self::listKey($l['name']) !== self::listKey($name)) {
                continue;
            }
            if (!$l['template']) {
                return "Die Liste {$l['name']} gibt es schon.";
            }
            $template = $l;
        }
        if ($template) {
            $list = $this->lists->create(['from_id' => $template['id']], 'Alexa');
            return "Okay, die Liste {$list['name']} ist angelegt, mit {$list['total_count']} Einträgen aus der Vorlage.";
        }
        $list = $this->lists->create(['name' => $name], 'Alexa');
        return "Okay, die Liste {$list['name']} ist angelegt. Sag zum Beispiel: Handtuch auf die Liste {$list['name']}.";
    }

    public function overview(): string
    {
        $parts = array_map(fn ($l) => self::spokenName($l) . ($l['open_count'] ? " mit {$l['open_count']} offenen" : ''),
            array_values(array_filter($this->lists->all(), fn ($l) => !$l['template'])));
        return 'Ihr habt: ' . Alexa::join($parts) . '.';
    }

    // --- Suchen -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function findList(string $name): array
    {
        $all = $this->lists->all();
        $key = self::listKey($name);
        if ($key === '' || $key === 'einkauf' || $key === 'einkaufs') {
            return $all[0];   // Einkaufsliste
        }
        // Vorlagen nur, wenn keine richtige Liste passt
        foreach ([false, true] as $template) {
            $hits = self::best($key, array_filter($all, fn ($l) => $l['template'] === $template), fn ($l) => self::listKey($l['name']));
            if (count($hits) === 1) {
                return $hits[0];
            }
            if ($hits) {
                throw new AlexaQuestion('Welche Liste meinst du: ' . Alexa::join(array_column($hits, 'name'), 'oder') . '?');
            }
        }
        throw new HttpError(404, "Eine Liste $name gibt es nicht. Sag zum Beispiel: neue Liste $name.");
    }

    /** @param array<array<string,mixed>> $items */
    private function findItem(string $title, array $items): ?array
    {
        $hits = self::best(self::key($title), $items, fn ($i) => self::key($i['title']));
        if (count(array_unique(array_map(fn ($i) => self::key($i['title']), $hits))) > 1) {
            throw new AlexaQuestion('Was genau meinst du: ' . Alexa::join(array_column(array_slice($hits, 0, 4), 'title'), 'oder') . '?');
        }
        return $hits[0] ?? null;
    }

    /** Anfang oder Ende gleich: „Saft“ findet „Apfelsaft“, aber „Reis“ nicht „Preiselbeeren“. */
    private static function partOf(string $a, string $b): bool
    {
        return str_starts_with($a, $b) || str_ends_with($a, $b) || str_starts_with($b, $a) || str_ends_with($b, $a);
    }

    /** Genau gleich, sonst ein Teil davon, sonst ein Buchstabe Unterschied (verhört). @return list<array<string,mixed>> */
    private static function best(string $key, array $rows, callable $name): array
    {
        if ($key === '') {
            return [];
        }
        $long = strlen($key) >= 3;
        foreach ([
            fn (string $n) => $n === $key,
            fn (string $n) => $long && strlen($n) >= 3 && self::partOf($key, $n),
            fn (string $n) => strlen($key) >= 5 && strlen($n) < 200 && strlen($key) < 200 && levenshtein($n, $key) <= 1,
        ] as $fits) {
            $hits = array_values(array_filter($rows, fn ($r) => $fits($name($r))));
            if ($hits) {
                return $hits;
            }
        }
        return [];
    }

    private static function key(string $s): string
    {
        $s = strtr(mb_strtolower($s), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return (string) preg_replace('/[^a-z0-9]+/', '', $s);
    }

    /** „Pack Liste“, „Packliste“ und „Liste Pack“ sind dasselbe */
    private static function listKey(string $s): string
    {
        $key = self::key($s);
        return str_replace('liste', '', $key) ?: $key;
    }

    private static function spokenName(array $list): string
    {
        return $list['kind'] === 'shopping' || str_contains(mb_strtolower($list['name']), 'liste') ? $list['name'] : "Liste {$list['name']}";
    }

    /** @return list<string> */
    private static function split(string $items): array
    {
        $out = [];
        foreach (preg_split('/\s*,\s*|\s+und\s+/iu', trim($items)) ?: [] as $t) {
            $t = trim($t);
            if ($t !== '') {
                $out[] = mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
            }
        }
        return array_values(array_unique($out));
    }
}

/** Alexa braucht noch eine Angabe: Frage stellen und zuhören. */
final class AlexaQuestion extends \RuntimeException
{
}
