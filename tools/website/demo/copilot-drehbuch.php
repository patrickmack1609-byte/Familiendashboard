<?php
// Nimmt die Beispiel-Gespräche des Copilots für die Klick-Demo auf (website/demo/app/demo-copilot.js).
//
// Die KI ist hier ein Drehbuch (kein Schlüssel, keine Anfrage an einen KI-Anbieter): Sie ruft dieselben Werkzeuge auf wie die echte KI,
// die App rechnet mit der Demo-Datenbank und baut die Karten zum Bestätigen. Die Antwortsätze stehen unten und nehmen die Zahlen
// aus den Ergebnissen der Werkzeuge. Gespeichert wird bei der Aufnahme nichts (Karten bleiben offen).
//
// Voraussetzung: App mit Copilot (PR 71 oder main danach), Demo-Datenbank nach ergaenzen.py, in config.php ein beliebiger
// Platzhalter unter 'ki' => ['api_schluessel' => '…'] (nur damit der Copilot eingeschaltet ist).
// Aufruf: php copilot-drehbuch.php /pfad/zur/app ../../../website/demo/app/demo-copilot.js

declare(strict_types=1);

[$self, $root, $out] = $argv + [null, null, null];
if (!$root || !$out) {
    fwrite(STDERR, "Aufruf: php copilot-drehbuch.php /pfad/zur/app /pfad/zu/demo-copilot.js\n");
    exit(1);
}
require $root . '/backend/bootstrap.php';
chdir($root);

use Familie\{App, Request};

final class DemoClient
{
    public array $cookies = [];
    public function __construct(public App $app) {}

    public function call(string $method, string $path, ?array $json = null, ?string $raw = null, string $type = 'application/json'): array
    {
        $u = parse_url($path);
        parse_str($u['query'] ?? '', $q);
        $headers = $method === 'GET' ? [] : ['content-type' => $type];
        $r = $this->app->handle(new Request($method, preg_replace('#^/api#', '', $u['path']), $q, $headers, $raw ?? ($json === null ? '' : json_encode($json)), $this->cookies, '127.0.0.1'));
        foreach ($r->cookies as $line) {
            [$pair] = explode(';', $line, 2);
            [$n, $v] = explode('=', $pair, 2);
            if ($v === '') unset($this->cookies[$n]); else $this->cookies[$n] = $v;
        }
        $d = $r->data();
        if ($r->status >= 400) throw new RuntimeException("$method $path: {$r->status} " . json_encode($d, JSON_UNESCAPED_UNICODE));
        return is_array($d) ? $d : [];
    }
}

/** Ersatz für die KI: Runde 0 ruft Werkzeuge auf, danach kommt der Antwortsatz aus den Ergebnissen. */
final class Drehbuch
{
    public array $calls = [];
    /** @var callable(array):string */
    public $answer;
    private int $round = 0;

    public function start(array $calls, callable $answer): void
    {
        [$this->calls, $this->answer, $this->round] = [$calls, $answer, 0];
    }

    public function __invoke(string $url, array $headers, string $body, int $timeout): array
    {
        $b = json_decode($body, true);
        $results = [];
        foreach (end($b['messages'])['content'] as $c) {
            if (($c['type'] ?? '') === 'tool_result') {
                if (!empty($c['is_error'])) throw new RuntimeException('Werkzeug meldet: ' . $c['content']);
                $results[] = json_decode($c['content'], true) ?? $c['content'];
            }
        }
        $content = $this->round++ === 0 && $this->calls
            ? array_map(fn ($x, $i) => ['type' => 'tool_use', 'id' => "t$i", 'name' => $x[0], 'input' => ($x[1] ?? []) ?: new stdClass()], $this->calls, array_keys($this->calls))
            : [['type' => 'text', 'text' => ($this->answer)($results)]];
        $stop = $content[0]['type'] === 'tool_use' ? 'tool_use' : 'end_turn';
        return [200, json_encode(['id' => 'msg', 'model' => 'claude-opus-5-6', 'stop_reason' => $stop, 'content' => $content, 'usage' => ['input_tokens' => 3000, 'output_tokens' => 250]])];
    }
}

$eur = fn (float $x): string => number_format($x, 2, ',', '.') . ' €';
$eur0 = fn (float $x): string => number_format($x, 0, ',', '.') . ' €';
$days = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
$months = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$dayName = fn (string $iso): string => $days[(int) date('w', strtotime($iso))] . ', ' . (int) substr($iso, 8, 2) . '. ' . $months[(int) substr($iso, 5, 2)];
$who = fn ($f): string => is_array($f) ? implode(' und ', $f) : 'alle';

$config = familie_config();
$app = new App($config);
// Fragen der Kinder von früheren Aufnahmen zählen sonst zum Tageslimit (40)
(new PDO('sqlite:' . $config->dbPath))->exec('DELETE FROM copilot_kid_log');
$ai = new Drehbuch();
$app->copilotHttp = Closure::fromCallable($ai);
$c = new DemoClient($app);
$c->call('POST', '/auth/login', ['password' => 'familie-demo']);
$profiles = $c->call('GET', '/profiles');
$id = fn (string $name): int => (int) array_values(array_filter($profiles, fn ($p) => $p['name'] === $name))[0]['id'];
foreach (['Kathrin', 'Herbert', 'Lena', 'Adrian'] as $n) $id($n);   // bricht ab, wenn die Demo-Familie fehlt

$c->call('POST', '/auth/profile', ['profile_id' => $id('Kathrin'), 'pin' => '1234', 'remember' => true]);
$today = new DateTimeImmutable($c->call('GET', '/meals?days=1')['today']);
$monday = $today->modify('monday next week');
$iso = fn (DateTimeImmutable $d) => $d->format('Y-m-d');
$nextMonth = $today->modify('first day of next month');
$friday2 = $monday->modify('+11 days');   // Freitag übernächste Woche

$cats = $c->call('GET', '/budget/categories');
$cat = fn (string $name): int => (int) array_values(array_filter($cats, fn ($x) => $x['name'] === $name))[0]['id'];
$lists = $c->call('GET', '/lists');
$shopping = (int) array_values(array_filter($lists, fn ($l) => $l['name'] === 'Einkaufsliste'))[0]['id'];
$autokredit = 0;   // ID des Autokredits, aus dem Gespräch über die Schulden
$hautarzt = 0;   // ID der Hautarzt-Rechnung, aus dem Gespräch über Gesundheit

/** Eine Frage der Eltern stellen; liefert die neuen Einträge ab der Frage. */
$ask = function (string $text, array $calls, callable $answer, array $files = []) use ($c, $ai): array {
    $c->call('DELETE', '/copilot');
    $ids = [];
    foreach ($files as [$name, $path, $type]) {
        $ids[] = $c->call('POST', '/copilot/files?name=' . rawurlencode($name), null, file_get_contents($path), $type)['id'];
    }
    $calls = array_map(fn ($x) => [$x[0], json_decode(str_replace(['"#DATEI0#"', '"#DATEI1#"'], array_map('strval', $ids + [0, 0]), json_encode($x[1] ?? [])), true)], $calls);
    $ai->start($calls, $answer);
    $s = $c->call('POST', '/copilot', ['text' => $text, 'files' => $ids]);
    $steps = [];
    for ($i = 0; $s['waiting'] && $i < 10; $i++) {
        $s = $c->call('POST', '/copilot/step');
        $steps = array_values(array_unique([...$steps, ...$s['steps']]));
    }
    if ($s['waiting']) throw new RuntimeException("„{$text}“ wird nicht fertig");
    return ['frage' => $text, 'werkzeug' => $calls[0][0], 'eingabe' => $calls[0][1], 'items' => $s['items'], 'sieht_nach' => array_values(array_unique(array_merge(...array_map(fn ($i) => $i['sources'] ?? [], $s['items']))))];
};

$eltern = [];

// ---------- Nachsehen ----------
$eltern[] = $ask('Wie hoch ist der Schuldenstand aller Kredite zum 01.01.2028?', [['schulden', ['tag' => '2028-01-01']]], function ($r) use ($eur, $eur0, &$autokredit) {
    $d = $r[0];
    $autokredit = (int) array_values(array_filter($d['schulden'], fn ($s) => $s['name'] === 'Autokredit'))[0]['id'];
    $lines = array_map(fn ($s) => "- {$s['name']}: {$eur($s['restschuld_am_stichtag_euro'])} (heute {$eur($s['restschuld_heute_euro'])}, abbezahlt " . date('m/Y', strtotime($s['abbezahlt_am'])) . ')', $d['schulden']);
    $today = array_sum(array_column($d['schulden'], 'restschuld_heute_euro'));
    return "Am 01.01.2028 sind es zusammen **{$eur($d['summe_euro'])}**, also rund {$eur0($today - $d['summe_euro'])} weniger als heute.\n\n" . implode("\n", $lines)
        . "\n\nGerechnet mit den Raten und Zinsen, die jetzt eingetragen sind. Sondertilgungen kommen dazu, sobald ihr sie eintragt.";
});

$eltern[] = $ask('Wofür haben wir diesen Monat am meisten ausgegeben?', [['ausgaben', ['von' => $today->format('Y-m-01'), 'bis' => $iso($today)]]], function ($r) use ($eur, $months, $today) {
    $d = $r[0];
    $cats = $d['je_kategorie_euro'];
    arsort($cats);
    $top = array_slice($cats, 0, 3, true);
    $lines = array_map(fn ($k, $v) => "- $k: {$eur($v)}", array_keys($top), $top);
    return "Im {$months[(int) $today->format('n')]} habt ihr bisher **{$eur($d['summe_euro'])}** in {$d['anzahl']} Einträgen ausgegeben. Am meisten:\n\n" . implode("\n", $lines)
        . "\n\nBei den medizinischen Leistungen stecken die Rechnungen vom Kinderarzt und vom Hautarzt drin. Fixkosten wie Miete zählen hier nicht mit, die stehen in der Budgetplanung.";
});

$eltern[] = $ask('Was steht nächste Woche an?', [['termine', ['von' => $iso($monday), 'bis' => $iso($monday->modify('+6 days'))]]], function ($r) use ($dayName, $who) {
    $by = [];
    $kita = 0;
    foreach ($r[0]['termine'] as $t) {
        if ($t['tag'] < $r[0]['termine'][0]['tag'] || ($t['letzter_tag'] ?? '') !== '' && $t['tag'] < ($r[0]['termine'][1]['tag'] ?? '')) continue;
        if ($t['titel'] === 'Kita') { $kita++; continue; }
        $by[] = "- **{$dayName($t['tag'])}**: {$t['titel']}" . (isset($t['uhrzeit']) ? " um {$t['uhrzeit']} Uhr" : '') . ' (' . $who($t['fuer']) . ')';
    }
    return "Nächste Woche ist einiges los:\n\n" . implode("\n", $by) . "\n\nDazu geht Lena an $kita Tagen von 8 bis 15 Uhr in die Kita. Für den Kindergeburtstag am Montag steht in der Notiz: Geschenk besorgen.";
});

$eltern[] = $ask('Wie sieht die Budgetplanung für ' . $months[(int) $nextMonth->format('n')] . ' aus?', [['budget_monate', ['von' => $nextMonth->format('Y-m'), 'bis' => $nextMonth->format('Y-m')]]], function ($r) use ($eur, $months, $nextMonth) {
    $s = $r[0]['summe'];
    $k = $r[0]['summe_kostenarten_euro'];
    arsort($k);
    $top = array_slice($k, 0, 3, true);
    return "Für den {$months[(int) $nextMonth->format('n')]} plant die App **{$eur($s['einnahmen_euro'])}** Einnahmen und **{$eur($s['ausgaben_euro'])}** Ausgaben. Es bleiben voraussichtlich **{$eur($s['saldo_euro'])}** übrig.\n\nDie größten Posten:\n\n"
        . implode("\n", array_map(fn ($n, $v) => "- $n: {$eur($v)}", array_keys($top), $top));
});

$eltern[] = $ask('Welche Arztrechnungen haben wir dieses Jahr noch nicht eingereicht?', [['gesundheit', ['jahr' => (int) $today->format('Y')]]], function ($r) use ($eur, $who, &$hautarzt) {
    $d = $r[0];
    $hautarzt = (int) array_values(array_filter($d['rechnungen'], fn ($x) => $x['beschreibung'] === 'Hautarzt Rechnung'))[0]['id'];
    $open = array_filter($d['rechnungen'], fn ($x) => !$x['eingereicht']);
    $lines = array_map(fn ($x) => "- {$x['beschreibung']} für {$who($x['fuer'])}: {$eur($x['betrag_euro'])}", $open);
    return 'Noch nicht eingereicht sind ' . count($open) . " Rechnungen über zusammen **{$eur($d['summen_euro']['nicht_eingereicht'])}**:\n\n" . implode("\n", $lines)
        . "\n\nEingereicht und noch ohne Antwort ist die Hautarzt-Rechnung über {$eur($d['summen_euro']['eingereicht_ohne_antwort'])}. Ob sich Einreichen lohnt oder die Beitragsrückerstattung besser ist, rechnet der Bereich „Gesundheit“ je Person.";
});

$eltern[] = $ask('Was bekommen wir bei der Steuererklärung ' . $today->format('Y') . ' ungefähr zurück?', [['steuer', ['jahr' => (int) $today->format('Y')]]], function ($r) {
    $find = function (string $start) use ($r): array {
        foreach ($r[0]['blatt'] as $l) if (str_starts_with($l, $start)) return array_map('trim', explode('|', $l));
        throw new RuntimeException("Zeile $start fehlt");
    };
    $back = $find('Rückerstattung')[1];
    $alone = $find('Zum Vergleich getrennt')[1];
    $work = $find('Werbungskosten');
    $special = $find('Außergewöhnliche Belastungen');
    return "Die App schätzt für " . substr($r[0]['blatt'][0], -4) . " eine **Rückerstattung von etwa $back** bei gemeinsamer Veranlagung (getrennt wären es nur $alone).\n\n"
        . "- Werbungskosten: {$work[3]}, vor allem die Fahrten ins Büro\n- Außergewöhnliche Belastungen: {$special[3]} aus Arzt- und Apothekenrechnungen\n\n"
        . 'Offen ist noch ein Eintrag ohne Steuerart: der Beitrag fürs Kinderturnen. Das ist eine Schätzung, keine Steuerberatung.';
});

$eltern[] = $ask('Was gibt es nächste Woche zu essen?', [['essensplan', ['von' => $iso($monday), 'bis' => $iso($monday->modify('+4 days'))]]], function ($r) use ($days) {
    $lines = array_map(fn ($m) => '- ' . $days[(int) date('w', strtotime($m['tag']))] . ": {$m['gericht']}" . ($m['mahlzeit'] === 'mittag' ? ' (mittags)' : ''), $r[0]['essensplan']);
    $kita = array_values(array_filter($r[0]['kita'], fn ($k) => $k['kind'] === 'Lena'))[0] ?? null;
    return "Laut Essensplan gibt es:\n\n" . implode("\n", $lines) . ($kita ? "\n\nIn der Kita bekommt Lena am Montag " . implode(' und ', $kita['gerichte']) . '.' : '');
});

// ---------- Vorbereiten (Karten zum Bestätigen) ----------
$prepare = 'Ich habe es vorbereitet. Bitte prüfen und auf „Speichern“ tippen.';
$eltern[] = $ask('Trage ab ' . $months[(int) $nextMonth->modify('+1 month')->format('n')] . ' Musikschule für Lena mit 38 € im Monat ein', [['fixkosten_anlegen', [
    'name' => 'Musikschule Lena', 'betrag_euro' => 38, 'art' => 'ausgabe', 'kostenart' => 'Kinder', 'rhythmus' => 'monat', 'ab_monat' => $nextMonth->modify('+1 month')->format('Y-m'),
    'aufteilung' => 'auswahl', 'personen' => [$id('Lena')], 'annahmen' => ['Kostenart „Kinder“ angenommen']]]], fn () => $prepare);

$eltern[] = $ask('Wir zahlen am 15. März 2.000 € Sondertilgung auf den Autokredit', [['kredit_aendern', [
    'id' => $autokredit, 'sondertilgung' => ['tag' => $nextMonth->format('Y') . '-03-15', 'betrag_euro' => 2000]]]],
    fn () => 'Auf der Karte siehst du, wie sich Restschuld und Ende des Autokredits damit ändern. ' . $prepare);

$eltern[] = $ask('Trag am Freitag, ' . (int) $friday2->format('j') . '. ' . $months[(int) $friday2->format('n')] . ' um 16 Uhr Friseur für Lena ein', [['termin_anlegen', [
    'titel' => 'Friseur', 'tag' => $iso($friday2), 'uhrzeit' => '16:00', 'ende' => '16:30', 'personen' => [$id('Lena')], 'annahmen' => ['Dauer 30 Minuten angenommen']]]], fn () => $prepare);

$eltern[] = $ask('Setz Milch, Bananen und Windeln auf die Einkaufsliste', [['listeneintraege_anlegen', [
    'liste_id' => $shopping, 'eintraege' => [['titel' => 'Milch', 'menge' => '2 Liter'], ['titel' => 'Bananen'], ['titel' => 'Windeln']], 'annahmen' => ['Bei der Milch 2 Liter angenommen, wie sonst auch']]]], fn () => $prepare);

$eltern[] = $ask('Plane für Freitag Abend Lasagne ein', [['essen_eintragen', ['tag' => $iso($monday->modify('+4 days')), 'mahlzeit' => 'abend', 'gericht' => 'Lasagne']]],
    fn () => 'Am Freitag steht bisher Tacos im Plan, die Lasagne kommt dazu. ' . $prepare);

$eltern[] = $ask('Die Versicherung hat für Kathrins Hautarzt-Rechnung 118,80 € erstattet', [['erstattung_eintragen', ['id' => $hautarzt, 'erstattet_euro' => 118.80]]],
    fn () => 'Damit ist die Rechnung voll erstattet und zählt nicht mehr für die Steuer. ' . $prepare);

$eltern[] = $ask('Stell bei Herbert den Kalender auf die Wochenansicht', [['einstellung_aendern', ['einstellung' => 'kalender_grundansicht', 'wert' => 'woche', 'personen' => [$id('Herbert')]]]],
    fn () => 'Herbert sieht die Woche, sobald er die App das nächste Mal öffnet. Umstellen kann er es danach jederzeit selbst. ' . $prepare);

// ---------- Unterlagen lesen ----------
$eltern[] = $ask('', [['ausgabe_anlegen', ['beschreibung' => 'Bäckerei Sonnenkorn', 'betrag_euro' => 12.40, 'kategorie_id' => $cat('Lebensmittel'), 'tag' => $iso($today), 'beleg_dateien' => ['#DATEI0#']]]],
    fn () => 'Auf dem Kassenzettel stehen Brezen, Brot, Semmeln und Apfelkuchen für zusammen 12,40 €. Das Foto wird beim Speichern als Beleg abgelegt. ' . $prepare,
    [['Foto 1.jpg', __DIR__ . '/copilot-beispiele/kassenzettel.jpg', 'image/jpeg']]);

$eltern[] = $ask('Trag mein Gehalt aus dem Verdienstnachweis ein', [['gehalt_eintragen', ['person_id' => $id('Kathrin'), 'monat' => $today->format('Y-m'), 'brutto_euro' => 7121.67, 'netto_euro' => 4186.35,
    'nachweis_dateien' => ['#DATEI0#'], 'steuerbrutto_euro' => 7121.67, 'lohnsteuer_euro' => 1496.50]]],
    fn () => 'Aus dem Verdienstnachweis: brutto 7.121,67 €, ausgezahlt 4.186,35 €, Lohnsteuer 1.496,50 €. Die PDF wird beim Speichern als Verdienstnachweis abgelegt. ' . $prepare,
    [['Verdienstnachweis Dezember.pdf', __DIR__ . '/copilot-beispiele/verdienstnachweis.pdf', 'application/pdf']]);

$c->call('DELETE', '/copilot');

// ---------- Kinder-Ansicht (Lena) ----------
$c->call('POST', '/auth/profile', ['profile_id' => $id('Lena')]);
$kid = function (string $text, array $calls, callable $answer) use ($c, $ai): array {
    $ai->start($calls, $answer);
    $s = $c->call('POST', '/copilot/kind', ['text' => $text]);
    for ($i = 0; $s['waiting'] && $i < 10; $i++) $s = $c->call('POST', '/copilot/kind/step');
    if ($s['waiting']) throw new RuntimeException("„{$text}“ wird nicht fertig");
    $from = max(array_keys(array_filter($s['items'], fn ($i) => $i['type'] === 'me')));
    return ['frage' => $text, 'werkzeug' => $calls[0][0] ?? null, 'eingabe' => $calls[0][1] ?? null, 'items' => array_slice($s['items'], $from)];
};
$kinder = [];
$kinder[] = $kid('Was machen wir morgen?', [['kalender', ['von' => $iso($today->modify('+1 day')), 'bis' => $iso($today->modify('+1 day'))]]], function ($r) {
    $t = $r[0]['termine'][0] ?? throw new RuntimeException('Lena hat morgen keinen Termin');
    return "⛷️🏔️ Morgen fahrt ihr alle zusammen in den {$t['titel']}. Den ganzen Tag!";
});
$kinder[] = $kid('Wann ist wieder Schwimmkurs?', [['kalender', ['von' => $iso($today), 'bis' => $iso($today->modify('+30 days')), 'suche' => 'Schwimm']]], function ($r) {
    $t = $r[0]['termine'][0];
    return "🏊‍♀️💦 Dein Schwimmkurs ist {$t['wann']}, {$t['uhrzeit']}. Pack schon mal deine Badesachen!";
});
$kinder[] = $kid('Ich wünsche mir ein Pferd', [['wunsch', ['art' => 'herzenswunsch', 'titel' => 'ein Pferd', 'bild' => '🐴']]], fn () => '🐴 Ein Pferd! Soll ich den Wunsch an Mama und Papa schicken?');
$kinder[] = $kid('Ich will mal wieder Kaiserschmarrn essen', [['wunsch', ['art' => 'essen', 'titel' => 'Kaiserschmarrn', 'bild' => '🥞', 'wann' => 'bald']]], fn () => '🥞 Lecker! Soll ich das an Mama und Papa schicken?');
$kinder[] = $kid('Bist du ein Mensch?', [], fn () => '🤖💡 Nein, ich bin ein Computer-Programm. Ich kann dir deinen Kalender vorlesen und deine Wünsche an Mama und Papa schicken.');
$kinder[] = $kid('Erzähl mir einen Witz', [], fn () => '🙂📅 Dabei kann ich dir nicht helfen. Ich kenne deinen Kalender und schicke Wünsche an Mama und Papa. Frag doch Mama oder Papa nach einem Witz!');

// Nichts davon bleibt in der Demo-Datenbank: offene Karten verfallen, Gespräche löschen
$c->call('POST', '/auth/profile', ['profile_id' => $id('Kathrin'), 'pin' => '1234', 'remember' => true]);
$c->call('DELETE', '/copilot');

// Woran die Demo eine frei getippte oder gesprochene Frage erkennt (reguläre Ausdrücke, klein geschrieben)
$keys = ['schulden' => 'schuld|kredit|restschuld|tilg', 'ausgaben' => 'ausgegeben|ausgaben|wofür', 'termine' => 'termin|steht.*an|nächste woche|vorhaben|kalender',
    'budget_monate' => 'budget|übrig|einnahmen|planung', 'gesundheit' => 'arzt|eingereicht|einreich|gesundheit|versicherung zahlt', 'steuer' => 'steuer|finanzamt|zurück',
    'essensplan' => 'essen|kochen|gericht|speiseplan', 'fixkosten_anlegen' => 'fixkosten|musikschule|vertrag|im monat', 'kredit_aendern' => 'sondertilgung',
    'termin_anlegen' => 'trag.*(friseur|uhr)|friseur|termin ein', 'listeneintraege_anlegen' => 'einkaufsliste|liste|milch|kaufen', 'essen_eintragen' => 'lasagne|plane|essensplan ein',
    'erstattung_eintragen' => 'erstattet|erstattung', 'einstellung_aendern' => 'ansicht|einstell|dunkel|hell|design', 'ausgabe_anlegen' => 'kassenzettel|bon|beleg', 'gehalt_eintragen' => 'gehalt|verdienst|lohn'];
foreach ($eltern as &$g) $g['stichworte'] = $keys[$g['werkzeug']];
unset($g);
$json = json_encode(['eltern' => $eltern, 'kinder' => $kinder], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
$json = str_replace(['dem Handy', 'Handy'], ['dem Smartphone', 'Smartphone'], $json);   // die Webseite schreibt immer „Smartphone“
foreach (['Patrick', 'Anika', 'Frieda', 'Valeria', 'Mack', 'ARAG', 'Barmer', 'Bayerische', 'uniVersa', 'Taxfix', 'Handy'] as $bad) {
    if (stripos($json, $bad) !== false) throw new RuntimeException("„{$bad}“ steht in den Gesprächen");
}
file_put_contents($out, "// Aufgenommen mit tools/website/demo/copilot-drehbuch.php: Antworten der App auf die Demo-Daten, die KI ist ein Drehbuch.\nwindow.DEMO_COPILOT = $json;\n");
printf("Copilot: %d Gespräche Eltern, %d Kinder → %s\n", count($eltern), count($kinder), $out);
