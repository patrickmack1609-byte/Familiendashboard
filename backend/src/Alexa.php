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
 * Die Echtheit der Anfrage prüft AlexaVerifier; hier nur die Bedeutung.
 * Sprachmodell (Intents, Beispielsätze): deploy/alexa/skill-de-DE.json
 */
final class Alexa
{
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];

    public function __construct(private PDO $pdo, private DateTimeZone $tz, private DateTimeImmutable $today, private string $skillId)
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
            return self::say('Hallo! Sag zum Beispiel: morgen gibt es Spaghetti. Oder frag: was gibt es heute zu essen?', false);
        }
        if ($type !== 'IntentRequest') {
            return self::say('Das kann ich leider nicht.');
        }
        $intent = $req['request']['intent'] ?? [];
        $slots = $intent['slots'] ?? [];
        try {
            return match ($intent['name'] ?? '') {
                'MealAddIntent' => $this->addMeal($slots),
                'MealQueryIntent' => $this->queryMeals($slots),
                'ShoppingAddIntent' => $this->addShopping($slots),
                'AMAZON.HelpIntent' => self::say('Du kannst Essen eintragen, zum Beispiel: am Samstag zum Mittag Kaiserschmarrn. '
                    . 'Oder fragen: was gibt es morgen zu essen? Oder etwas auf die Einkaufsliste setzen: Milch auf die Einkaufsliste.', false),
                'AMAZON.StopIntent', 'AMAZON.CancelIntent', 'AMAZON.NoIntent' => self::say('Tschüss!'),
                default => self::say('Das habe ich nicht verstanden. Sag zum Beispiel: morgen gibt es Spaghetti.', false),
            };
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
        $day = $this->day(self::slotValue($slots['day'] ?? [])) ?? $this->today->format('Y-m-d');
        $only = self::slotId($slots['slot'] ?? []);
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

    private function addShopping(array $slots): array
    {
        $item = self::slotName($slots['item'] ?? []);
        if ($item === '') {
            return self::say('Was soll auf die Einkaufsliste?', false);
        }
        $lists = new Lists($this->pdo);
        $lists->addItem($lists->shoppingId(), ['title' => $item], 'Alexa');
        return self::say("$item steht auf der Einkaufsliste.");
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

    private static function join(array $names): string
    {
        return count($names) < 2 ? (string) ($names[0] ?? '') : implode(', ', array_slice($names, 0, -1)) . ' und ' . end($names);
    }

    private static function say(string $text, bool $end = true): array
    {
        $response = ['outputSpeech' => ['type' => 'PlainText', 'text' => $text], 'shouldEndSession' => $end];
        if (!$end) {
            $response['reprompt'] = ['outputSpeech' => ['type' => 'PlainText', 'text' => 'Was möchtest du eintragen?']];
        }
        return ['version' => '1.0', 'response' => $response];
    }
}
