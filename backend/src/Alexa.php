<?php

declare(strict_types=1);

namespace Familie;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Eigener (privater) Alexa-Skill „Familienplaner“:
 *  - „Alexa, sag Familienplaner: morgen gibt es Spaghetti“      → Essensplan
 *  - „Alexa, frag Familienplaner, was es heute zu essen gibt“    → liest den Essensplan vor
 *  - „Alexa, sag Familienplaner: Milch auf die Einkaufsliste“   → Einkaufsliste
 *  - „Alexa, sag Familienplaner: Einkauf starten“               → fragt so lange nach Artikeln, bis „fertig“ kommt
 *    (gedacht für eine Alexa-Routine mit kurzem Satz, z. B. „Alexa, Einkauf“)
 *  - „… hak Milch ab“, „… Badehose auf die Packliste“, „… neue Liste Urlaub“ → Listen (AlexaLists.php)
 *  - „Alexa, frag Familienplaner, was es morgen in der KiTa gibt“ → KiTa-Speiseplan
 *  - „Alexa, frag Familienplaner, was morgen ansteht“            → liest Termine des Familienkalenders vor
 *  - „Alexa, sag Familienplaner: neuer Termin“                   → fragt nach Was/Wann und trägt ein
 *  - „Alexa, sag Familienplaner: Timer 3 Minuten“              → Timer auf dem Küchen-Display
 * Private Kalender liest Alexa nie vor (sie steht in der Küche, alle hören mit).
 * Die Echtheit der Anfrage prüft AlexaVerifier; hier nur die Bedeutung.
 * Sprachmodell (Intents, Beispielsätze): deploy/alexa/skill-de-DE.json
 */
final class Alexa
{
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

    /** Läuft ein Gespräch („öffne Familienplaner“) oder war es ein einzelner Satz? */
    private bool $conversation = false;

    /**
     * @param \Closure(DateTimeImmutable,DateTimeImmutable):list<Event>|null $events Termine des Familienkalenders
     * @param \Closure(DateTimeImmutable,int):array<string,mixed>|null $kita KiTa-Speiseplan ab Tag, Anzahl Tage (Kita::range)
     * @param \Closure(string,DateTimeImmutable,DateTimeImmutable,bool):void|null $addEvent Termin anlegen (mit Mitteilung)
     */
    public function __construct(private PDO $pdo, private DateTimeZone $tz, private DateTimeImmutable $today, private string $skillId,
        private ?\Closure $events = null, private ?\Closure $addEvent = null, private ?Timers $timers = null, private ?\Closure $kita = null)
    {
    }

    /** @param array<string,mixed> $req geprüfte Alexa-Anfrage @return array<string,mixed> Antwort */
    public function handle(array $req): array
    {
        $appId = $req['context']['System']['application']['applicationId'] ?? $req['session']['application']['applicationId'] ?? '';
        if ($this->skillId === '' || !hash_equals($this->skillId, (string) $appId)) {
            throw new HttpError(400, 'Falscher Skill');
        }
        $type = $req['request']['type'] ?? '';
        if ($type === 'SessionEndedRequest') {
            return ['version' => '1.0', 'response' => new \stdClass()];
        }
        if ($type === 'LaunchRequest') {
            return self::say('Hallo! Sag zum Beispiel: Milch auf die Einkaufsliste. Oder frag: was steht heute an?', false);
        }
        if ($type !== 'IntentRequest') {
            return self::say('Das kann ich leider nicht.');
        }
        $intent = $req['request']['intent'] ?? [];
        $slots = $intent['slots'] ?? [];
        // Neuer Termin: fehlende Angaben (Was? Wann?) fragt Alexa selbst nach (Dialog im Sprachmodell)
        if (in_array($intent['name'] ?? '', ['EventAddIntent', 'ListCreateIntent'], true) && ($req['request']['dialogState'] ?? 'COMPLETED') !== 'COMPLETED') {
            return ['version' => '1.0', 'response' => ['directives' => [['type' => 'Dialog.Delegate']], 'shouldEndSession' => false]];
        }
        $lists = new AlexaLists(new Lists($this->pdo));
        $list = self::slotName($slots['list'] ?? []);
        $this->conversation = ($req['session']['new'] ?? true) === false;
        try {
            return match ($intent['name'] ?? '') {
                'MealAddIntent' => $this->addMeal($slots),
                'MealQueryIntent' => $this->queryMeals($slots),
                'ShoppingStartIntent' => self::askItem('Was soll auf die Einkaufsliste?'),
                'ShoppingAddIntent' => ($req['session']['attributes']['einkauf'] ?? false) === true
                    ? $this->shoppingRound($lists, self::slotName($slots['item'] ?? []))
                    : $this->done($lists->add(self::slotName($slots['item'] ?? []), '')),
                'ListAddIntent' => $this->done($lists->add(self::slotName($slots['item'] ?? []), $list)),
                'ListReadIntent' => $this->done($lists->read($list)),
                'ListCheckIntent' => $this->done($lists->finish(self::slotName($slots['item'] ?? []), $list, false)),
                'ListRemoveIntent' => $this->done($lists->finish(self::slotName($slots['item'] ?? []), $list, true)),
                'ListClearDoneIntent' => $this->done($lists->clearDone($list)),
                'ListCreateIntent' => $this->done($lists->create(self::slotName($slots['name'] ?? []))),
                'ListsQueryIntent' => $this->done($lists->overview()),
                'KitaQueryIntent' => $this->queryKita($slots),
                'EventQueryIntent' => $this->queryEvents($slots),
                'EventAddIntent' => $this->addEvent($slots),
                'TimerSetIntent' => $this->startTimer($slots),
                'TimerQueryIntent' => $this->queryTimers(),
                'TimerCancelIntent' => $this->cancelTimer(self::slotName($slots['label'] ?? [])),
                'TimerCancelAllIntent' => $this->cancelTimer('', true),
                'AMAZON.FallbackIntent' => ($req['session']['attributes']['einkauf'] ?? false) === true
                    ? self::askItem('Das habe ich nicht verstanden. Was soll auf die Einkaufsliste?')
                    : self::say('Das habe ich nicht verstanden. Sag zum Beispiel: morgen gibt es Spaghetti.', false),
                'AMAZON.HelpIntent' => self::say('Du kannst Essen eintragen, zum Beispiel: am Samstag zum Mittag Kaiserschmarrn. '
                    . 'Oder fragen: was gibt es morgen zu essen? Termine abfragen: was steht morgen an? '
                    . 'Einen Termin anlegen: neuer Termin Zahnarzt am Dienstag um zehn Uhr. '
                    . 'Etwas auf eine Liste setzen: Milch auf die Einkaufsliste. Oder abhaken: hak Milch ab. '
                    . 'Eine Liste anlegen: neue Liste Urlaub. Oder fragen: was gibt es morgen in der KiTa? '
                    . 'Einen Timer auf dem Küchendisplay stellen: Timer 3 Minuten.', false),
                'AMAZON.StopIntent', 'AMAZON.CancelIntent', 'AMAZON.NoIntent' => self::say('Tschüss!'),
                default => self::say('Das habe ich nicht verstanden. Sag zum Beispiel: morgen gibt es Spaghetti.', false),
            };
        } catch (AlexaQuestion $e) {
            return self::say($e->getMessage() . ' Sag bitte den ganzen Satz noch einmal.', false, $e->getMessage());
        } catch (HttpError $e) {
            return self::say($e->getMessage());
        }
    }

    private function addMeal(array $slots): array
    {
        $title = self::slotName($slots['meal'] ?? []);
        if ($title === '') {
            return self::say('Was soll es geben? Sag zum Beispiel: morgen gibt es Spaghetti.', false);
        }
        $day = $this->day(self::slotValue($slots['day'] ?? []));
        if ($day === null) {
            return self::say('Für welchen Tag? Sag zum Beispiel: Spaghetti für Samstag.', false);
        }
        $slot = self::slotId($slots['slot'] ?? []) ?: 'abend';
        $meal = (new Meals($this->pdo, $this->tz, $this->today))
            ->create(['day' => $day, 'slot' => $slot, 'title' => $title, 'image' => Meals::imageFor($title)], 'Alexa');
        return self::say(sprintf('Okay, %s %s zum %s steht im Essensplan.', $meal['title'], $this->spokenDay($day),
            $slot === 'mittag' ? 'Mittagessen' : 'Abendessen'));
    }

    private function queryMeals(array $slots): array
    {
        $only = self::slotId($slots['slot'] ?? []);
        [$from, $to, $label] = $this->range(self::slotValue($slots['day'] ?? []) ?: $this->today->format('Y-m-d'));
        if ($from !== null && $from->modify('+1 day') < $to) {
            return $this->queryMealWeek($from, (int) $from->diff($to)->days, $only, $label);
        }
        $day = ($from ?? $this->today)->format('Y-m-d');
        $meals = array_filter((new Meals($this->pdo, $this->tz, $this->today))->range($day, 1)['meals'],
            fn ($m) => $only === '' || $m['slot'] === $only);
        $when = ucfirst($this->spokenDay($day));
        if (!$meals) {
            return self::say("$when steht noch nichts im Essensplan.");
        }
        $parts = [];
        foreach (['mittag' => 'zum Mittagessen', 'abend' => 'zum Abendessen'] as $key => $label) {
            $names = array_column(array_filter($meals, fn ($m) => $m['slot'] === $key), 'title');
            if ($names) {
                $parts[] = $label . ' ' . self::join($names);
            }
        }
        return self::say("$when gibt es " . implode(' und ', $parts) . '.');
    }

    private function queryMealWeek(DateTimeImmutable $from, int $days, string $only, string $label): array
    {
        $byDay = [];
        foreach ((new Meals($this->pdo, $this->tz, $this->today))->range($from->format('Y-m-d'), $days)['meals'] as $m) {
            if ($only === '' || $m['slot'] === $only) {
                $byDay[$m['day']][] = ($only === '' && $m['slot'] === 'mittag' ? 'mittags ' : '') . $m['title'];
            }
        }
        if (!$byDay) {
            return self::say(ucfirst($label) . ' steht noch nichts im Essensplan.');
        }
        ksort($byDay);
        return self::say(implode('. ', array_map(fn ($day, $names) => ucfirst($this->spokenDay($day)) . ' ' . self::join($names),
            array_keys($byDay), $byDay)) . '.');
    }

    /** Was die Kinder in der KiTa essen: ein Tag oder (nur für ein Kind) die ganze Woche. */
    private function queryKita(array $slots): array
    {
        if (!$this->kita) {
            return self::say('Den KiTa-Speiseplan kann ich gerade nicht lesen.');
        }
        $value = self::slotValue($slots['day'] ?? []);
        [$from, $to] = $value === '' ? [$this->today, $this->today->modify('+1 day')] : $this->range($value);
        if ($from === null) {
            return self::say('Für welchen Tag? Frag zum Beispiel: was gibt es morgen in der KiTa?', false);
        }
        $spoken = self::slotName($slots['child'] ?? []);
        $data = ($this->kita)($from, (int) $from->diff($to)->days);
        $children = $spoken === '' ? $data['children'] : self::sameName($spoken, $data['children']);
        if (!$children) {
            return self::say("Für $spoken kenne ich keinen KiTa-Speiseplan.");
        }
        $oneDay = $from->modify('+1 day') >= $to;
        $parts = [];
        foreach ($children as $c) {
            $days = array_values(array_filter($data['days'], fn ($d) => $d['profile_id'] === $c['profile_id']));
            $texts = [];
            foreach ($days as $d) {
                $food = self::join($d['dishes'] ?: $d['veggie']) ?: $d['note'];
                if ($food !== '') {
                    $texts[] = ($oneDay ? '' : $this->spokenDay($d['day']) . ' ') . $food;
                }
            }
            $parts[] = $c['name'] . ': ' . ($texts ? implode('. ', $texts) : 'kein KiTa-Essen eingetragen') . '.';
        }
        return self::say(($oneDay ? ucfirst($this->spokenDay($from->format('Y-m-d'))) . ' in der KiTa. ' : 'In der KiTa. ') . implode(' ', $parts));
    }

    /** Vorname wie gehört („Frida“, „Valerie“): gleich, sonst höchstens zwei Buchstaben daneben. */
    private static function sameName(string $spoken, array $children): array
    {
        // „Emmas“ (Genitiv) zählt auch
        $dist = fn (array $c) => min(levenshtein(mb_strtolower($c['name']), mb_strtolower($spoken)),
            levenshtein(mb_strtolower($c['name']) . 's', mb_strtolower($spoken)));
        usort($children, fn ($a, $b) => $dist($a) <=> $dist($b));
        return $children && $dist($children[0]) <= (mb_strlen($spoken) >= 5 ? 2 : 1) ? [$children[0]] : [];
    }

    /** Termine eines Tages, Wochenendes oder einer Woche; ohne Angabe die nächsten sieben Tage. */
    private function queryEvents(array $slots): array
    {
        if (!$this->events) {
            return self::say('Den Kalender kann ich gerade nicht lesen.');
        }
        $value = self::slotValue($slots['day'] ?? []);
        [$from, $to, $label] = $this->range($value);
        if ($from === null) {
            return self::say('Für welchen Tag? Frag zum Beispiel: was steht morgen an?', false);
        }
        $events = array_values(array_filter(($this->events)($from, $to), fn (Event $e) => $e->calendar === 'familie'));
        usort($events, fn (Event $a, Event $b) => [$a->start, !$a->allDay] <=> [$b->start, !$b->allDay]);
        if (!$events) {
            return self::say(ucfirst($label) . ' steht nichts im Familienkalender.');
        }
        $multiDay = $from->modify('+1 day') < $to;
        $parts = [];
        foreach (array_slice($events, 0, 8) as $e) {
            // Läuft schon (mehrtägig): erster abgefragter Tag, ohne Uhrzeit
            $running = $e->start < $from;
            $start = ($running ? $from : $e->start)->setTimezone($this->tz);
            $noTime = $e->allDay || $running;
            $when = $multiDay ? $this->spokenDay($start->format('Y-m-d')) . ($noTime ? '' : ' ') : '';
            $when .= $noTime ? '' : self::spokenTime($start->format('H:i'));
            $parts[] = trim("$when " . $e->title);
        }
        $more = count($events) > 8 ? ' Und noch ' . (count($events) - 8) . ' weitere.' : '';
        $intro = count($events) === 1 ? 'steht ein Termin an' : 'stehen ' . count($events) . ' Termine an';
        return self::say(ucfirst($label) . " $intro: " . implode('. ', $parts) . ".$more");
    }

    private function addEvent(array $slots): array
    {
        if (!$this->addEvent) {
            return self::say('Termine kann ich gerade nicht eintragen.');
        }
        $title = self::slotName($slots['title'] ?? []);
        $date = self::slotValue($slots['date'] ?? []);
        if ($title === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return self::say('Sag zum Beispiel: neuer Termin Zahnarzt am Dienstag um zehn Uhr.', false);
        }
        $day = new DateTimeImmutable($date, $this->tz);
        $time = self::clock(self::slotValue($slots['time'] ?? []));
        if ($time === null) {
            ($this->addEvent)($title, $day, $day->modify('+1 day'), true);
        } else {
            [$h, $m] = array_map('intval', explode(':', $time));
            $start = $day->setTime($h, $m);
            ($this->addEvent)($title, $start, $start->modify('+1 hour'), false);
        }
        return self::say(sprintf('Okay, %s %s%s steht im Familienkalender.', $title, $this->spokenDay($date),
            $time === null ? '' : ' ' . self::spokenTime($time)));
    }

    private function startTimer(array $slots): array
    {
        $seconds = Timers::parse(self::slotValue($slots['duration'] ?? []));
        if ($seconds === null) {
            return self::say('Wie lange soll der Timer laufen?', false, 'Sag zum Beispiel: 3 Minuten.');
        }
        $label = self::slotName($slots['label'] ?? []);
        $this->timers->start($seconds, $label);
        return self::say(($label === '' ? 'Okay, ' : "Okay, $label: ") . Timers::spoken($seconds) . ' auf dem Küchendisplay.');
    }

    private function queryTimers(): array
    {
        $running = array_values(array_filter($this->timers->all(), fn ($t) => $t['remaining'] > 0));
        if (!$running) {
            return self::say('Auf dem Küchendisplay läuft kein Timer.');
        }
        return self::say('Noch ' . implode('. ', array_map(
            fn ($t) => ($t['label'] === '' ? '' : "{$t['label']}: ") . Timers::spoken($t['remaining']), $running)) . '.');
    }

    /** Ohne Namen: erst, was gerade klingelt, sonst der einzige laufende. Bei mehreren fragt Alexa nach. */
    private function cancelTimer(string $label, bool $all = false): array
    {
        $timers = $this->timers->all();
        if ($label !== '') {
            $hit = array_filter($timers, fn ($t) => mb_strtolower($t['label']) === mb_strtolower($label));
            if (!$hit) {
                return self::say("Einen Timer für $label gibt es nicht.");
            }
        } elseif ($all) {
            $hit = $timers;
        } else {
            $hit = array_filter($timers, fn ($t) => $t['remaining'] <= 0) ?: $timers;
            if (count($hit) > 1 && reset($hit)['remaining'] > 0) {
                $names = array_map(fn ($t) => $t['label'] ?: 'noch ' . Timers::spoken($t['remaining']), $hit);
                return self::say('Es laufen ' . count($hit) . ' Timer: ' . self::join($names) . '. Sag zum Beispiel: alle Timer stoppen.', false,
                    'Sag: alle Timer stoppen. Oder tippe am Display auf den Timer.');
            }
        }
        if (!$hit) {
            return self::say('Auf dem Küchendisplay läuft kein Timer.');
        }
        foreach ($hit as $t) {
            $this->timers->delete($t['id']);
        }
        return self::say(count($hit) === 1 ? 'Okay, der Timer ist aus.' : 'Okay, alle Timer sind aus.');
    }

    /** @return array{0:?DateTimeImmutable,1:?DateTimeImmutable,2:string} [von, bis (exklusiv), „heute“/„am Wochenende“/…] */
    private function range(string $value): array
    {
        if ($value === '') {
            return [$this->today, $this->today->modify('+7 days'), 'in den nächsten sieben Tagen'];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $d = new DateTimeImmutable($value, $this->tz);
            return [$d, $d->modify('+1 day'), $this->spokenDay($value)];
        }
        if (preg_match('/^(\d{4})-W(\d{2})(-WE)?$/', $value, $m)) {
            $start = $this->today->setISODate((int) $m[1], (int) $m[2], isset($m[3]) ? 6 : 1);
            $label = isset($m[3]) ? 'am Wochenende' : ($start <= $this->today ? 'diese Woche' : 'in der Woche ab ' . $this->spokenDay($start->format('Y-m-d')));
            $from = max($start, $this->today);
            return [$from, $start->modify(isset($m[3]) ? '+2 days' : '+7 days'), $label];
        }
        return [null, null, ''];
    }

    /** AMAZON.TIME → HH:MM; „morgens/nachmittags/abends/nachts“ als feste Uhrzeit; nichts = ganztägig. */
    private static function clock(string $value): ?string
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value)) {
            return $value;
        }
        return ['MO' => '09:00', 'AF' => '15:00', 'EV' => '18:00', 'NI' => '20:00'][$value] ?? null;
    }

    /** 08:00 → „um 8 Uhr“, 16:30 → „um 16 Uhr 30“ */
    private static function spokenTime(string $hhmm): string
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return $m === 0 ? "um $h Uhr" : "um $h Uhr $m";
    }

    /** AMAZON.DATE → JJJJ-MM-TT. Ohne Angabe: heute; Wochenende: Samstag; Woche/Monat: unklar (null). */
    private function day(string $value): ?string
    {
        if ($value === '') {
            return $this->today->format('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }
        if (preg_match('/^(\d{4})-W(\d{2})-WE$/', $value, $m)) {
            return $this->today->setISODate((int) $m[1], (int) $m[2], 6)->format('Y-m-d');
        }
        return null;
    }

    /** heute, morgen, am Samstag (bis 6 Tage), sonst am 24. Dezember */
    private function spokenDay(string $day): string
    {
        $d = new DateTimeImmutable($day, $this->tz);
        $diff = (int) $this->today->diff($d)->format('%r%a');
        return match (true) {
            $diff === 0 => 'heute',
            $diff === 1 => 'morgen',
            $diff > 1 && $diff < 7 => 'am ' . self::WEEKDAYS[(int) $d->format('w')],
            default => sprintf('am %d. %s', (int) $d->format('j'), self::MONTHS[(int) $d->format('n') - 1]),
        };
    }

    private static function slotValue(array $slot): string
    {
        return trim((string) ($slot['value'] ?? ''));
    }

    /** Gesprochener Wert, bei Treffer in der Liste dessen Schreibweise; erster Buchstabe groß. */
    private static function slotName(array $slot): string
    {
        $match = self::match($slot);
        $text = $match['name'] ?? self::slotValue($slot);
        return mb_substr(mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1), 0, 80);
    }

    private static function slotId(array $slot): string
    {
        $match = self::match($slot);
        return (string) ($match['id'] ?? '');
    }

    private static function match(array $slot): ?array
    {
        foreach ($slot['resolutions']['resolutionsPerAuthority'] ?? [] as $auth) {
            if (($auth['status']['code'] ?? '') === 'ER_SUCCESS_MATCH') {
                return $auth['values'][0]['value'] ?? null;
            }
        }
        return null;
    }

    public static function join(array $names, string $word = 'und'): string
    {
        return count($names) < 2 ? (string) ($names[0] ?? '') : implode(', ', array_slice($names, 0, -1)) . " $word " . end($names);
    }

    /** Fertig. Wurde der Skill mit „öffne Familienplaner“ gestartet, hört Alexa weiter zu (mehrere Sachen nacheinander). */
    private function done(string $text): array
    {
        return self::say($text, !$this->conversation, 'Noch etwas?');
    }

    /** Einkaufsrunde: eintragen und gleich weiterfragen. „Nein“/„fertig“ kann Alexa auch als Artikel verstehen. */
    private function shoppingRound(AlexaLists $lists, string $items): array
    {
        if (preg_match('/^(nein|nee|nichts|nix|fertig|stopp?|ende|das ?war.?s|das war alles|das ist alles)( (danke|mehr|schon|fertig))*$/iu', $items)) {
            return self::say('Okay, tschüss!');
        }
        return self::askItem($items === '' ? 'Was soll auf die Einkaufsliste?' : $lists->add($items, '') . ' Noch etwas?');
    }

    /** Nachfragen, sodass die Antwort nur aus dem Artikel bestehen darf („Milch und Eier“). */
    private static function askItem(string $text): array
    {
        $out = self::say($text, false, 'Noch etwas für die Einkaufsliste? Sonst sag: fertig.');
        $out['sessionAttributes'] = ['einkauf' => true];
        $out['response']['directives'] = [['type' => 'Dialog.ElicitSlot', 'slotToElicit' => 'item', 'updatedIntent' => [
            'name' => 'ShoppingAddIntent', 'confirmationStatus' => 'NONE',
            'slots' => ['item' => ['name' => 'item', 'confirmationStatus' => 'NONE']],
        ]]];
        return $out;
    }

    private static function say(string $text, bool $end = true, string $reprompt = 'Was möchtest du eintragen?'): array
    {
        $response = ['outputSpeech' => ['type' => 'PlainText', 'text' => $text], 'shouldEndSession' => $end];
        if (!$end) {
            $response['reprompt'] = ['outputSpeech' => ['type' => 'PlainText', 'text' => $reprompt]];
        }
        return ['version' => '1.0', 'response' => $response];
    }
}
