<?php
declare(strict_types=1);

// Copilot: Fragen über Werkzeuge, Vorschläge mit Bestätigung, Monatslimit. Die KI ist hier ein Drehbuch.

use Familie\App;
use Familie\CopilotTools;

final class FakeAi
{
    /** @var list<array{0:string,1:array,2:stdClass}> Anfragen: Adresse, Kopfzeilen, Inhalt */
    public array $sent = [];
    /** @param list<array|int> $script Antworten der Reihe nach (Inhaltsblöcke) oder ein Fehler-Status */
    public function __construct(public array $script, public array $usage = ['input_tokens' => 1000, 'output_tokens' => 100])
    {
    }

    public function __invoke(string $url, array $headers, string $body, int $timeout): array
    {
        $this->sent[] = [$url, $headers, json_decode($body)];
        $next = array_shift($this->script) ?? throw new RuntimeException('Drehbuch zu Ende');
        if (is_int($next)) {
            return [$next, '{"type":"error","error":{"type":"x","message":"y"}}'];
        }
        $stop = $next['stop'] ?? (in_array('tool_use', array_column($next, 'type'), true) ? 'tool_use' : 'end_turn');
        unset($next['stop']);
        return [200, json_encode(['id' => 'msg', 'model' => 'claude-sonnet-5-6', 'stop_reason' => $stop, 'content' => array_values($next), 'usage' => $this->usage])];
    }

    public function lastResult(int $i = -1): mixed
    {
        $sent = $i < 0 ? $this->sent[count($this->sent) + $i] : $this->sent[$i];
        $m = $sent[2]->messages;
        return end($m)->content;
    }
}

function ai_text(string $t): array { return ['type' => 'text', 'text' => $t]; }
function ai_tool(string $name, array $in = [], string $id = 't1'): array { return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $in ?: new stdClass()]; }

/** @return array{0:Client,1:App,2:FakeAi} */
function copilot(array $script, array $usage = ['input_tokens' => 1000, 'output_tokens' => 100], ?Clock $clock = null): array
{
    $app = new_app($clock, ['ki' => ['api_schluessel' => 'sk-test']]);
    $ai = new FakeAi($script, $usage);
    $app->copilotHttp = \Closure::fromCallable($ai);
    return [client($app)->asParent(), $app, $ai];
}

/** Fragt und lässt die Schritte laufen, bis die Antwort da ist. */
function ask(Client $c, string $text): array
{
    $s = $c->post('/api/copilot', ['text' => $text]);
    check($s->status === 200, $s->body);
    for ($i = 0; $i < 15 && $s->data()['waiting']; $i++) {
        $s = $c->post('/api/copilot/step');
        check($s->status === 200, $s->body);
    }
    return $s->data();
}

function test_copilot_only_for_parents_and_when_set_up(): void
{
    $c = client()->asParent();
    same(false, $c->get('/api/auth/me')->data()['copilot']);
    same(409, $c->get('/api/copilot')->status);
    [$p, $app] = copilot([]);
    same(true, $p->get('/api/auth/me')->data()['copilot']);
    same(200, $p->get('/api/copilot')->status);
    same(true, $p->post('/api/auth/profile', ['profile_id' => $p->profile('parent')['id'], 'pin' => TEST_PIN])->data()['copilot']);
    same(403, client($app)->asChild()->get('/api/copilot')->status);
    $k = client($app)->asKitchen();
    check($k->get('/api/copilot')->status >= 400, 'Küche ohne PIN');
    $k->post('/api/auth/profile', ['profile_id' => $k->profile('parent')['id'], 'pin' => TEST_PIN]);
    same(403, $k->get('/api/copilot')->status, 'Küche mit PIN');
}

function test_copilot_debt_from_app_calculation(): void
{
    [$c, , $ai] = copilot([
        [['type' => 'thinking', 'thinking' => '', 'signature' => 'abc=='], ai_tool('schulden', ['tag' => '2028-01-01']), ai_tool('fixkosten', [], 't2')],
        [ai_text('Am 01.01.2028 sind es **x €**.')],
    ]);
    $c->post('/api/planning/loans', ['name' => 'Auto', 'principal_cents' => 1200000, 'rate_percent' => 0, 'start_date' => '2026-12-01', 'first_payment' => '2027-01-01', 'payment_cents' => 50000]);
    $c->post('/api/planning/loans', ['name' => 'Haus', 'principal_cents' => 10000000, 'rate_percent' => 3, 'start_date' => '2026-12-01', 'first_payment' => '2027-01-15', 'payment_cents' => 80000]);
    $s = ask($c, 'Wie hoch ist der Schuldenstand aller Kredite zum 01.01.2028?');
    same(['me', 'ai'], array_column($s['items'], 'type'));
    same(['Schulden', 'Fixkosten und feste Einnahmen'], $s['items'][1]['sources']);

    [$url, $headers, $body] = $ai->sent[1];
    same(['https://api.anthropic.com/v1/messages', 'sk-test', 'claude-sonnet-5-6'], [$url, $headers['x-api-key'], $body->model]);
    // Die Antwort der KI geht unverändert zurück, auch Denk-Blöcke und leere Eingaben ({} statt [])
    same('{"type":"thinking","thinking":"","signature":"abc=="}', json_encode($body->messages[1]->content[0]));
    same('{}', json_encode($body->messages[1]->content[2]->input));
    same(['tool_result', 'tool_result'], array_column($ai->lastResult(), 'type'), 'beide Ergebnisse in einer Nachricht');
    $debt = json_decode($ai->lastResult()[0]->content, true);
    // 13 Raten bis einschließlich 01.01.2028: 12.000 − 6.500 €
    same(5500, $debt['schulden'][0]['restschuld_am_stichtag_euro']);
    $haus = 10000000;
    for ($i = 0; $i < 12; $i++) {   // Januar bis Dezember 2027
        $haus -= 80000 - (int) round($haus * 0.03 / 12);
    }
    same([$haus / 100, 5500 + $haus / 100], [$debt['schulden'][1]['restschuld_am_stichtag_euro'], $debt['summe_euro']]);
    same(['', ''], [$debt['schulden'][0]['plan_reicht_nur_bis'] ?? '', $ai->sent[0][2]->messages[0]->content[1]->text === 'Wie hoch ist der Schuldenstand aller Kredite zum 01.01.2028?' ? '' : 'Frage fehlt']);
}

function test_copilot_saves_only_after_confirmation(): void
{
    $new = ['name' => 'Haftpflicht', 'betrag_euro' => 22.39, 'art' => 'ausgabe', 'kostenart' => 'versicherung', 'rhythmus' => 'monat', 'ab_monat' => '2027-02', 'aufteilung' => 'alle', 'annahmen' => ['Kostenart Versicherung']];
    [$c, , $ai] = copilot([
        [ai_text('Wie soll die Position heißen?')],
        [ai_tool('fixkosten_anlegen', ['kostenart' => 'Quatsch'] + $new)],
        [ai_tool('fixkosten_anlegen', $new, 't2')],
        [ai_text('Bitte prüfen und speichern.')],
        [ai_text('Gern.')],
    ]);
    $s = ask($c, 'Trage eine neue Fixkostenposition ab 01.02.2027 mit monatlicher Zahlung i.H.v. 22,39 EUR ein');
    same('Wie soll die Position heißen?', $s['items'][1]['text']);
    $s = ask($c, 'Haftpflicht');
    same(true, $ai->sent[2][2]->messages[4]->content[0]->is_error, 'unbekannte Kostenart wird nicht angelegt');
    $card = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'));
    same(1, count($card));
    same(['Neue Fixkosten-Position', 'offen'], [$card[0]['title'], $card[0]['status']]);
    same([['Bezeichnung', 'Haftpflicht'], ['Betrag', '22,39 € monatlich'], ['Ab', 'Februar 2027'], ['Bis', 'unbefristet'], ['Kostenart', 'Versicherung'], ['Aufteilung', 'gleich auf alle'], ['Angenommen', 'Kostenart Versicherung']], $card[0]['lines']);
    $names = fn () => array_column($c->get('/api/planning?year=2027')->data()['items'], 'name');
    same([], $names(), 'vor der Bestätigung nichts gespeichert');
    $url = "/api/copilot/actions/{$card[0]['id']}";
    same(200, $c->post($url, ['save' => true])->status);
    same(409, $c->post($url, ['save' => true])->status, 'doppelt getippt');
    same(['Haftpflicht'], $names());
    same([0, 2239], [plan_month($c, '2027-01')['expense_cents'], plan_month($c, '2027-02')['expense_cents']]);
    ask($c, 'Danke');
    check(str_contains($ai->lastResult()[0]->text, 'wurde gespeichert'), 'KI erfährt vom Speichern');
}

function test_copilot_open_proposals_expire_and_belong_to_one_parent(): void
{
    [$c, $app] = copilot([[ai_tool('listeneintraege_anlegen', ['liste_id' => 1, 'eintraege' => [['titel' => 'Milch', 'menge' => '2'], ['titel' => 'Brot']]])], [ai_text('Bitte prüfen.')], [ai_text('Ok.')]]);
    $list = array_column($c->get('/api/lists')->data(), 'id', 'kind')['shopping'];
    same(1, $list);
    $s = ask($c, 'Milch und Brot auf die Liste');
    $id = $s['items'][1]['id'];
    same([['Eintrag', 'Milch (2)'], ['Eintrag', 'Brot']], $s['items'][1]['lines']);
    // anderer Elternteil sieht und bestätigt nichts davon
    $other = array_values(array_filter($c->get('/api/profiles')->data(), fn ($p) => $p['role'] === 'parent'))[1]['id'];
    $app->pdo->prepare('UPDATE profiles SET pin_hash = (SELECT pin_hash FROM profiles WHERE pin_hash IS NOT NULL) WHERE id = ?')->execute([$other]);
    $o = client($app)->login();
    $o->post('/api/auth/profile', ['profile_id' => $other, 'pin' => TEST_PIN]);
    same([], $o->get('/api/copilot')->data()['items']);
    same(404, $o->post("/api/copilot/actions/$id", ['save' => true])->status);
    // neue Frage: der offene Vorschlag verfällt
    $s = ask($c, 'Doch nicht');
    same('verfallen', $s['items'][1]['status']);
    same(409, $c->post("/api/copilot/actions/$id", ['save' => true])->status);
    same([], $c->get('/api/shopping')->data());
    same([], $c->delete('/api/copilot')->data()['items']);
}

function test_copilot_other_proposals(): void
{
    [$c, $app, $ai] = copilot([]);
    $item = $c->post('/api/planning/items', ['name' => 'Strom', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 9000])->data()['id'];
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $kid = $c->profile('child');
    $c->post('/api/calendar/events', ['title' => 'Zahnarzt', 'date' => '2026-12-15', 'time' => '10:00', 'end_time' => '11:30', 'location' => 'Praxis', 'profile_ids' => [$kid['id']]]);
    $event = 'app-1';
    $ai->script = [
        [ai_tool('fixkosten_betrag_aendern', ['id' => $item, 'ab' => '2027-03-01', 'betrag_euro' => 95], 'a'), ai_tool('fixkosten_aendern', ['id' => $item, 'bis_monat' => '2027-06'], 'b'),
            ai_tool('ausgabe_anlegen', ['beschreibung' => 'Eis', 'betrag_euro' => 4.2, 'kategorie_id' => $cat, 'tag' => '2026-12-09', 'personen' => [$kid['id']]], 'c'),
            ai_tool('termin_anlegen', ['titel' => 'Oma', 'tag' => '2026-12-24', 'letzter_tag' => '2026-12-26'], 'd'), ai_tool('termin_aendern', ['id' => $event, 'bisheriger_tag' => '2026-12-15', 'tag' => '2026-12-16', 'uhrzeit' => '14:00'], 'e'),
            ai_tool('essen_eintragen', ['tag' => '2026-12-11', 'mahlzeit' => 'abend', 'gericht' => 'Pizza'], 'f'), ai_tool('sondereinnahme_anlegen', ['name' => 'Bonus', 'betrag_euro' => 500, 'tag' => '2026-12-20'], 'g')],
        [ai_text('Bitte prüfen.')],
    ];
    $s = ask($c, 'Alles');
    $cards = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'));
    same(7, count($cards), json_encode($ai->lastResult(), JSON_UNESCAPED_UNICODE));
    same([['Bisher', '90,00 €'], ['Neu', '95,00 € monatlich'], ['Gilt ab', 'März 2027']], $cards[0]['lines']);
    same([['Zuletzt im', 'Juni 2027 (bisher unbefristet)']], $cards[1]['lines']);
    same('24.12.2026 bis 26.12.2026, ganztägig', array_column($cards[3]['lines'], 1, 0)['Wann']);
    same('16.12.2026, 14:00 bis 15:30 Uhr (bisher 15.12.2026, 10:00 bis 11:30 Uhr)', array_column($cards[4]['lines'], 1, 0)['Wann']);
    same(1, (int) $app->pdo->query('SELECT COUNT(*) FROM app_events')->fetchColumn());
    foreach ($cards as $card) {
        $r = $c->post("/api/copilot/actions/{$card['id']}", ['save' => true]);
        same(200, $r->status, $card['title'] . $r->body);
    }
    same([9000, 9500, 9500, 0], array_map(fn ($m) => plan_month($c, $m)['expense_cents'], ['2027-02', '2027-03', '2027-06', '2027-07']));
    same([420, [$kid['id']]], [($e = $c->get('/api/budget/expenses?month=2026-12')->data()[0])['amount_cents'], $e['profile_ids']]);
    $moved = array_column($c->get('/api/calendar?from=2026-12-16&days=1')->data(), null, 'title')['Zahnarzt'];
    same(['2026-12-16T14:00:00+01:00', '2026-12-16T15:30:00+01:00', 'Praxis', [$kid['id']]], [$moved['start'], $moved['end'], $moved['location'], $moved['profile_ids']]);
    same('Pizza', $c->get('/api/meals?from=2026-12-11&days=1')->data()['meals'][0]['title']);
    same('Bonus', $c->get('/api/planning?year=2026')->data()['extra_income'][0]['description']);
}

function test_copilot_all_reading_tools_answer(): void
{
    $in = ['schulden' => [], 'budget_monate' => ['von' => '2027-01', 'bis' => '2027-12'], 'fixkosten' => ['suche' => 'miete'], 'gehaelter' => ['jahr' => 2027], 'ausgaben' => ['von' => '2026-12-01', 'bis' => '2026-12-31', 'einzeln' => true],
        'termine' => ['von' => '2026-12-10', 'bis' => '2027-01-10'], 'listen' => ['liste_id' => 1], 'essensplan' => ['von' => '2026-12-10', 'bis' => '2026-12-16'], 'gesundheit' => ['jahr' => 2026, 'positionen' => true],
        'steuer' => ['jahr' => 2026], 'einkaeufe' => ['suche' => 'milch'], 'rechnen' => ['ausdruck' => '(1200.50 - 980) * 2']];
    same(array_keys($in), array_keys(CopilotTools::LABELS));
    same([], array_diff(array_filter(array_column(CopilotTools::definitions(), 'name'), fn ($n) => !CopilotTools::writes($n)), array_keys($in)));
    $calls = [];
    foreach ($in as $name => $args) {
        $calls[] = ai_tool($name, $args, "t_$name");
    }
    [$c, , $ai] = copilot([$calls, [ai_text('Fertig.')]]);
    $c->post('/api/planning/items', ['name' => 'Miete', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 100000]);
    $c->post('/api/planning/items', ['name' => 'Strom', 'category' => 'Wohnen', 'split' => 'alle', 'amount_cents' => 9000]);
    $kid = $c->profile('child');
    $e = health_expense($c, ['profile_ids' => [$kid['id']]]);
    $c->put("/api/planning/health/{$e['id']}", ['submitted' => true, 'refund_cents' => 7500]);
    ask($c, 'Alles ansehen');
    $out = [];
    foreach ($ai->lastResult() as $r) {
        check(!isset($r->is_error), "{$r->tool_use_id}: {$r->content}");
        $out[substr($r->tool_use_id, 2)] = json_decode($r->content, true);
    }
    same([1, 'Miete', 1000], [count($out['fixkosten']['positionen']), $out['fixkosten']['positionen'][0]['name'], $out['fixkosten']['positionen'][0]['betrag_heute_euro']]);
    same(13080, $out['budget_monate']['summe']['ausgaben_euro']);
    same([100, 1, [$kid['name']]], [$out['ausgaben']['summe_euro'], $out['ausgaben']['anzahl'], $out['ausgaben']['eintraege'][0]['fuer']]);
    same([100, 75], [$out['gesundheit']['summen_euro']['rechnungen'], $out['gesundheit']['summen_euro']['erstattet']]);
    check(count($out['steuer']['blatt']) > 10 && $out['termine']['termine'] !== [], 'Steuer und Termine');
    same(441.0, (float) $out['rechnen']['ergebnis']);
}

function test_copilot_calculator(): void
{
    same([14.0, -6.0, 2.5, 7.0], array_map([CopilotTools::class, 'calculate'], ['2+3*4', '-(2+4)', '10/4', '10-2-1']));
    foreach (['1/0', '2+', '(1', 'phpinfo()', '1..2', ''] as $bad) {
        try {
            CopilotTools::calculate($bad);
        } catch (Familie\HttpError) {
            continue;
        }
        throw new TestFailure("„{$bad}“ müsste abgelehnt werden");
    }
}

function test_copilot_monthly_limit_and_costs(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    [$c, , $ai] = copilot([[ai_text('Eins')], [ai_text('Zwei')]], ['input_tokens' => 1000, 'cache_creation_input_tokens' => 2000, 'cache_read_input_tokens' => 10000, 'output_tokens' => 500], $clock);
    // Sonnet 5.6: 1000·2 + 2000·2,5 + 10000·0,1 + 500·10 = 13.000 Millionstel Dollar = 1,3 Cent
    same(1.3, ask($c, 'Hallo')['spent_cents']);
    same(400, $c->put('/api/copilot/limit', ['cents' => -1])->status);
    same(1, $c->put('/api/copilot/limit', ['cents' => 1])->data()['limit_cents']);
    $r = $c->post('/api/copilot', ['text' => 'Noch was']);
    same([429, 'copilot_limit', 1], [$r->status, $r->data()['code'], count($ai->sent)]);
    $clock->now = strtotime('2027-01-01 12:00:00 Europe/Berlin');   // neuer Monat
    $c->asParent();
    $s = ask($c, 'Und jetzt');
    same(['Und jetzt', 'Zwei'], array_column($s['items'], 'text'), 'altes Gespräch nach einem Tag gelöscht');
}

function test_copilot_errors_keep_the_question(): void
{
    [$c, $app, $ai] = copilot([529, 529, 401, ['stop' => 'max_tokens', ai_tool('essen_eintragen', ['tag' => '2026-12-11', 'mahlzeit' => 'abend', 'gericht' => 'Piz'])], ['stop' => 'refusal'], [ai_text('Da.')]]);
    same(200, $c->post('/api/copilot', ['text' => 'Hallo'])->status);
    same([503, 502, 502, 422], array_map(fn () => $c->post('/api/copilot/step')->status, range(1, 4)));
    same(0, (int) $app->pdo->query('SELECT COUNT(*) FROM copilot_actions')->fetchColumn(), 'abgeschnittene Antwort legt nichts an');
    $s = $c->post('/api/copilot/step')->data();
    same([['Hallo', 'Da.'], false, false], [array_column($s['items'], 'text'), $s['waiting'], $s['busy']]);
    // läuft schon eine Anfrage, startet keine zweite
    $app->pdo->exec("UPDATE copilot_chats SET busy_until = 99999999999");
    same(['copilot_busy', 6], [$c->post('/api/copilot/step')->data()['code'], count($ai->sent)]);
}

function test_copilot_loans_salaries_refunds(): void
{
    [$c, , $ai] = copilot([]);
    $parent = $c->profile('parent')['id'];
    $kid = $c->profile('child');
    $house = $c->post('/api/planning/loans', ['name' => 'Haus', 'principal_cents' => 1000000, 'rate_percent' => 0, 'start_date' => '2026-06-01', 'first_payment' => '2026-07-01', 'payment_cents' => 10000, 'note' => 'Bank A',
        'extra' => [['date' => '2026-08-01', 'cents' => 5000]]])->data()['id'];
    $dispo = $c->post('/api/planning/loans', ['name' => 'Dispo', 'kind' => 'dispo', 'principal_cents' => 50000, 'rate_percent' => 0, 'start_date' => '2026-11-01'])->data()['id'];
    $bill = health_expense($c, ['profile_ids' => [$kid['id']]])['id'];
    $c->put("/api/planning/salaries/$parent/2026-11", ['gross_cents' => 400000, 'net_cents' => 250000, 'note' => 'alt']);
    $ai->script = [[
        ai_tool('kredit_anlegen', ['name' => 'Auto', 'art' => 'kredit', 'summe_euro' => 12000, 'zins_prozent' => 0, 'ausgezahlt_am' => '2026-12-01', 'erste_rate_am' => '2027-01-15', 'laufzeit_monate' => 48], 'a'),
        ai_tool('kredit_aendern', ['id' => $house, 'sondertilgung' => ['tag' => '2027-02-01', 'betrag_euro' => 1000], 'zinsaenderung' => ['ab' => '2027-03-01', 'zins_prozent' => 1.25]], 'b'),
        ai_tool('kredit_rueckzahlung_eintragen', ['id' => $dispo, 'monat' => '2026-12', 'betrag_euro' => 200], 'c'),
        ai_tool('gehalt_eintragen', ['person_id' => $parent, 'monat' => '2026-11', 'bis_monat' => '2026-12', 'brutto_euro' => 4100, 'netto_euro' => 2600.5], 'd'),
        ai_tool('erstattung_eintragen', ['id' => $bill, 'erstattet_euro' => 75], 'e'),
        // abgelehnt: fehlende Angaben, Kind ohne Gehalt, zu hohe Erstattung, unbekannter Kredit
        ai_tool('gehalt_eintragen', ['person_id' => $parent, 'monat' => '2027-01', 'netto_euro' => 2600], 'x1'),
        ai_tool('gehalt_eintragen', ['person_id' => $kid['id'], 'monat' => '2027-01', 'brutto_euro' => 1, 'netto_euro' => 1], 'x2'),
        ai_tool('erstattung_eintragen', ['id' => $bill, 'erstattet_euro' => 101], 'x3'),
        ai_tool('kredit_aendern', ['id' => 999, 'monatsrate_euro' => 5], 'x4'),
        ai_tool('kredit_anlegen', ['name' => 'Ohne Rate', 'art' => 'kredit', 'summe_euro' => 1, 'zins_prozent' => 0, 'ausgezahlt_am' => '2026-12-01'], 'x5'),
    ], [ai_text('Bitte prüfen.')]];
    $s = ask($c, 'Alles eintragen');
    $errors = array_filter($ai->lastResult(), fn ($r) => isset($r->is_error));
    same(['x1', 'x2', 'x3', 'x4', 'x5'], array_values(array_map(fn ($r) => $r->tool_use_id, $errors)), json_encode($ai->lastResult(), JSON_UNESCAPED_UNICODE));
    $cards = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'));
    $line = fn (int $i) => array_column($cards[$i]['lines'], 1, 0);
    same(['250,00 €', '48', '15.12.2030'], [$line(0)['Monatsrate'], $line(0)['Anzahl Raten'], $line(0)['Abbezahlt am']]);
    same(['1.000,00 € am 01.02.2027', '1,25 % ab 01.03.2027 (heute 0 %)', '9.350,00 € (unverändert)'], [$line(1)['Sondertilgung'], $line(1)['Neuer Zins'], $line(1)['Restschuld heute']]);
    same('300,00 € (bisher 500,00 €)', $line(2)['Restschuld heute']);
    same(['November 2026 bis Dezember 2026', '4.000,00 € brutto, 2.500,00 € netto'], [$line(3)['Monat'], $line(3)['November 2026 bisher']]);
    same(['100,00 €', '75,00 €', 'ja', $kid['name']], [$line(4)['Rechnungsbetrag'], $line(4)['Erstattet'], $line(4)['Eingereicht'], $line(4)['Für']]);
    $loans = fn () => array_column($c->get('/api/planning?year=2027')->data()['loans'], null, 'name');
    same([2, 50000], [count($loans()), $loans()['Dispo']['today_balance_cents']], 'Probelauf speichert nichts');
    foreach ($cards as $card) {
        $r = $c->post("/api/copilot/actions/{$card['id']}", ['save' => true]);
        same(200, $r->status, $card['title'] . $r->body);
    }
    $l = $loans();
    same([3, 25000, 30000], [count($l), $l['Auto']['payment_cents'], $l['Dispo']['today_balance_cents']]);
    same([2, 1.25, 10000, 'Bank A', 935000], [count($l['Haus']['extra']), $l['Haus']['rate_changes'][0]['rate_percent'], $l['Haus']['payment_cents'], $l['Haus']['note'], $l['Haus']['today_balance_cents']], 'Übriges bleibt');
    $ai->script = [[ai_tool('gehaelter', ['jahr' => 2026]), ai_tool('gesundheit', ['jahr' => 2026], 't2'), ai_tool('kredit_rueckzahlung_eintragen', ['id' => $dispo, 'monat' => '2026-12', 'ausgeglichen' => true], 't3'),
        ai_tool('kredit_aendern', ['id' => $house, 'monatsrate_euro' => 200], 't4')], [ai_text('Ok.')]];
    $s = ask($c, 'Und?');
    $pay = json_decode($ai->lastResult()[0]->content, true)['gehaelter'][0]['monate'];
    same([[4100, 2600.5], [4100, 2600.5]], array_map(fn ($m) => [$m['brutto_euro'], $m['netto_euro']], array_slice($pay, 10)));
    same(75, json_decode($ai->lastResult()[1]->content, true)['rechnungen'][0]['erstattet_euro']);
    $last = array_slice(array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action')), -2);
    same('0,00 € (bisher 300,00 €)', array_column($last[0]['lines'], 1, 0)['Restschuld heute']);
    same('8.750,00 € (bisher 9.350,00 €)', array_column($last[1]['lines'], 1, 0)['Restschuld heute'], 'rückwirkende Folge steht auf der Karte');
    foreach ($last as $card) {
        same(200, $c->post("/api/copilot/actions/{$card['id']}", ['save' => true])->status);
    }
    same([0, 875000], [$loans()['Dispo']['today_balance_cents'], $loans()['Haus']['today_balance_cents']]);
}

function test_copilot_files_photo_and_pdf(): void
{
    [$c, $app, $ai] = copilot([]);
    $dir = $app->config->copilotDir();
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $jpeg = jpeg_bytes();
    $pdf = "%PDF-1.4\nLohn\n%%EOF";
    $photo = $c->upload('/api/copilot/files?name=Bon', $jpeg)->data();
    same(['Bon', false], [$photo['name'], $photo['pdf']]);
    $slip = $c->upload('/api/copilot/files?name=Lohn.pdf', $pdf, 'application/pdf')->data();
    same([415, 415], [$c->upload('/api/copilot/files', 'kein Bild')->status, $c->upload('/api/copilot/files', '<svg/>', 'image/svg+xml')->status]);
    same(403, client($app)->asChild()->upload('/api/copilot/files', $jpeg)->status);
    $parent = $c->profile('parent')['id'];
    $ai->script = [[
        ai_tool('ausgabe_anlegen', ['beschreibung' => 'Rewe', 'betrag_euro' => 12.34, 'kategorie_id' => $cat, 'tag' => '2026-12-09', 'beleg_dateien' => [$photo['id']]], 'a'),
        ai_tool('gehalt_eintragen', ['person_id' => $parent, 'monat' => '2026-11', 'brutto_euro' => 4000, 'netto_euro' => 2500, 'lohnsteuer_euro' => 500, 'nachweis_dateien' => [$slip['id']]], 'b'),
        ai_tool('ausgabe_anlegen', ['beschreibung' => 'X', 'betrag_euro' => 1, 'kategorie_id' => $cat, 'tag' => '2026-12-09', 'beleg_dateien' => [999]], 'c'),
    ], [ai_text('Bitte prüfen.')]];
    $s = $c->post('/api/copilot', ['text' => '', 'files' => [$photo['id'], $slip['id']]]);
    same([['Bon', false], ['Lohn.pdf', true]], array_map('array_values', $s->data()['items'][0]['files']));
    $c->post('/api/copilot/step');
    $s = $c->post('/api/copilot/step')->data();
    foreach ([0, 1] as $i) {   // bei jeder Anfrage unverändert dabei
        $sent = $ai->sent[$i][2]->messages[0]->content;
        same(["Datei {$photo['id']}: „Bon“", 'image', 'image/jpeg', $jpeg], [$sent[1]->text, $sent[2]->type, $sent[2]->source->media_type, base64_decode($sent[2]->source->data)]);
        same(['document', 'application/pdf', $pdf], [$sent[4]->type, $sent[4]->source->media_type, base64_decode($sent[4]->source->data)]);
    }
    same([false, false, true], array_map(fn ($r) => isset($r->is_error), $ai->lastResult()));
    $cards = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'));
    same('Bon wird abgelegt', array_column($cards[0]['lines'], 1, 0)['Beleg']);
    same([0, 0], [count($c->get('/api/receipts')->data()['receipts']), count($c->get('/api/planning/payslips?year=2026')->data()['payslips'])], 'Probelauf legt nichts ab');
    foreach ($cards as $card) {
        $r = $c->post("/api/copilot/actions/{$card['id']}", ['save' => true]);
        same(200, $r->status, $r->body);
    }
    $receipts = $c->get('/api/receipts')->data()['receipts'];
    same(1, count($receipts));
    check(pdf_with_jpeg($c->get("/api/receipts/{$receipts[0]['id']}/image")->body, $jpeg), 'Foto liegt als Beleg');
    $slips = $c->get('/api/planning/payslips?year=2026')->data()['payslips'];
    same([1, '2026-11', 'erfasst', 50000], [count($slips), $slips[0]['month'], $slips[0]['status'], $slips[0]['tax_cents']]);
    same(250000, (int) $app->pdo->query("SELECT net_cents FROM salaries WHERE month = '2026-11'")->fetchColumn());
    // Datei gehört zum Gespräch: nicht noch einmal anhängen, mit dem Gespräch weg, Belege bleiben
    same(404, $c->post('/api/copilot', ['text' => 'nochmal', 'files' => [$photo['id']]])->status);
    same(2, count(glob("$dir/*")));
    $c->delete('/api/copilot');
    same([], glob("$dir/*"));
    same(200, $c->get("/api/receipts/{$receipts[0]['id']}/image")->status);
}

function test_copilot_receipt_failure_saves_nothing(): void
{
    [$c, $app, $ai] = copilot([]);
    $cat = $c->get('/api/budget')->data()['categories'][0]['id'];
    $photo = $c->upload('/api/copilot/files?name=Bon', jpeg_bytes())->data()['id'];
    $ai->script = [[ai_tool('ausgabe_anlegen', ['beschreibung' => 'Rewe', 'betrag_euro' => 5, 'kategorie_id' => $cat, 'tag' => '2026-12-09', 'beleg_dateien' => [$photo]])], [ai_text('Ok.')]];
    $c->post('/api/copilot', ['text' => 'Bon', 'files' => [$photo]]);
    $c->post('/api/copilot/step');
    $id = $c->post('/api/copilot/step')->data()['items'][1]['id'];
    file_put_contents($app->config->receiptDir(), 'im Weg');   // Ordner lässt sich nicht anlegen
    same(500, @$c->post("/api/copilot/actions/$id", ['save' => true])->status);
    same([], $c->get('/api/budget/expenses?month=2026-12')->data());
    unlink($app->config->receiptDir());
    same(200, $c->post("/api/copilot/actions/$id", ['save' => true])->status, 'zweiter Versuch klappt');
    same(1, count($c->get('/api/budget/expenses?month=2026-12')->data()));
}

/** @return array{0:Client,1:App,2:FakeAi,3:Client} Kind, App, KI, Elternteil */
function kid_copilot(array $script, ?Clock $clock = null): array
{
    [$parent, $app, $ai] = copilot($script, clock: $clock);
    same(200, $parent->put('/api/copilot/kinder', ['on' => true])->status);
    return [client($app)->asChild(), $app, $ai, $parent];
}

function test_copilot_kid_switch_and_limits_of_access(): void
{
    [$parent, $app] = copilot([]);
    $kid = client($app)->asChild();
    same([true, []], array_values($parent->get('/api/copilot/kinder')->data()));
    $parent->put('/api/copilot/kinder', ['on' => false]);
    same([false, 403], [$kid->get('/api/auth/me')->data()['copilot'], $kid->post('/api/copilot/kind', ['text' => 'Hallo'])->status], 'von den Eltern ausgeschaltet');
    same(403, $kid->put('/api/copilot/kinder', ['on' => true])->status);
    $parent->put('/api/copilot/kinder', ['on' => true]);
    same(true, $kid->get('/api/auth/me')->data()['copilot']);
    same(200, $kid->get('/api/copilot/kind')->status);
    same([403, 403, 403, 403], [$kid->get('/api/copilot')->status, $kid->post('/api/copilot', ['text' => 'x'])->status, $kid->post('/api/copilot/step')->status, $kid->put('/api/copilot/limit', ['cents' => 1])->status]);
    same(403, $kid->upload('/api/copilot/files', jpeg_bytes())->status);
    same(403, $parent->get('/api/copilot/kind')->status);
    same(403, client($app)->asKitchen()->get('/api/copilot/kind')->status);
}

function test_copilot_kid_calendar_and_wish(): void
{
    [$kid, $app, $ai, $parent] = kid_copilot([]);
    $id = $kid->profile('child')['id'];
    $mum = $kid->profile('parent')['id'];
    $parent->post('/api/calendar/events', ['title' => 'Turnen', 'date' => '2026-12-12', 'time' => '15:15', 'location' => 'Geheime Halle', 'description' => 'Notiz', 'profile_ids' => [$id]]);
    $parent->post('/api/calendar/events', ['title' => 'Steuerberater', 'date' => '2026-12-12', 'time' => '09:00', 'profile_ids' => [$mum]]);
    $ai->script = [
        [ai_tool('kalender', ['von' => '2026-12-12', 'bis' => '2026-12-12']), ai_tool('schulden', [], 't2'), ai_tool('fixkosten_anlegen', ['name' => 'x'], 't3')],
        [ai_text('🤸 Übermorgen ist Turnen.')],
        [ai_tool('wunsch', ['art' => 'essen', 'titel' => 'Pizza', 'bild' => '🍕', 'wann' => 'heute'])],
        [ai_text('🍕 Soll ich den Wunsch abschicken?')],
        [ai_tool('wunsch', ['art' => 'essen', 'titel' => 'Pizza', 'bild' => '🍕', 'wann' => 'heute'])],
        [ai_text('⏳ Den Wunsch gibt es schon.')],
    ];
    $talk = function (string $text) use ($kid): array {
        $s = $kid->post('/api/copilot/kind', ['text' => $text]);
        check($s->status === 200, $s->body);
        while ($s->data()['waiting']) {
            $s = $kid->post('/api/copilot/kind/step');
            check($s->status === 200, $s->body);
        }
        return $s->data();
    };
    $s = $talk('Was mache ich übermorgen?');
    same(['items', 'waiting', 'busy'], array_keys($s), 'keine Kosten fürs Kind');
    $body = $ai->sent[0][2];
    same([['kalender', 'wunsch'], 'low'], [array_column($body->tools, 'name'), $body->output_config->effort]);
    check(!str_contains(json_encode($body, JSON_UNESCAPED_UNICODE), $kid->profile('child')['name']), 'Name des Kindes geht nicht mit');
    [$cal, $debt, $fix] = $ai->sent[1][2]->messages[2]->content;
    same([['titel' => 'Turnen', 'wann' => 'übermorgen', 'uhrzeit' => 'um viertel vier am Nachmittag']],
        array_values(array_filter(json_decode($cal->content, true)['termine'], fn ($t) => in_array($t['titel'], ['Turnen', 'Steuerberater'], true))));
    same([true, true], [$debt->is_error, $fix->is_error], 'Werkzeuge der Eltern gibt es nicht');
    // Wunsch: erst nach dem Haken unterwegs
    $s = $talk('Ich will Pizza');
    $card = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'))[0];
    same(['Pizza', [['Bild', '🍕'], ['Wann', 'heute']], 'offen'], [$card['title'], $card['lines'], $card['status']]);
    same([], $kid->get('/api/wishes')->data());
    same(200, $kid->post("/api/copilot/kind/actions/{$card['id']}", ['save' => true])->status);
    $w = $parent->get('/api/wishes')->data();
    same([1, 'Pizza', 'meal', '🍕', 'heute', $id], [count($w), $w[0]['title'], $w[0]['kind'], $w[0]['image'], $w[0]['when'], $w[0]['profile_id']]);
    $talk('Ich will Pizza');
    same(true, $ai->lastResult()[0]->is_error, 'nicht doppelt');
    $log = $parent->get('/api/copilot/kinder')->data()['log'];
    same(['Ich will Pizza', 'Ich will Pizza', 'Was mache ich übermorgen?'], array_column($log, 'question'));
    same('🤸 Übermorgen ist Turnen.', $log[2]['answer']);
}

function test_copilot_kid_starts_over_and_daily_limit(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    [$kid, , $ai] = kid_copilot(array_fill(0, 50, [ai_text('👋 Hallo.')]), $clock);
    $say = function () use ($kid): int { $r = $kid->post('/api/copilot/kind', ['text' => 'Hallo']); if ($r->status === 200) { $kid->post('/api/copilot/kind/step'); } return $r->status; };
    $say(); $say();
    same(3, count($ai->sent[1][2]->messages));
    $clock->now += 700;
    $say();
    same(1, count($ai->sent[2][2]->messages), 'nach einer Pause von vorn');
    for ($i = 3; $i < 40; $i++) { same(200, $say()); }
    same([429, 40], [$say(), count($ai->sent)]);
    $clock->now += 86400;
    same(200, $say());
}

function test_copilot_kid_dream_wish(): void
{
    [$kid, , , $parent] = kid_copilot([[ai_tool('wunsch', ['art' => 'herzenswunsch', 'titel' => 'ein Pferd', 'bild' => '🐴', 'wann' => 'heute'])], [ai_text('🐴 Soll ich das abschicken?')]]);
    $kid->post('/api/copilot/kind', ['text' => 'Ich wünsche mir ein Pferd']);
    $kid->post('/api/copilot/kind/step');
    $s = $kid->post('/api/copilot/kind/step')->data();
    $card = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'))[0];
    same(200, $kid->post("/api/copilot/kind/actions/{$card['id']}", ['save' => true])->status);
    $w = $parent->get('/api/wishes')->data()[0];
    same(['dream', 'ein Pferd', '', null], [$w['kind'], $w['title'], $w['when'], $w['suggested_date']]);
    $before = [$parent->get('/api/lists')->data(), $parent->get('/api/calendar?days=30')->data()];
    same('accepted', $parent->patch("/api/wishes/{$w['id']}", ['status' => 'accepted'])->data()['status']);
    same($before, [$parent->get('/api/lists')->data(), $parent->get('/api/calendar?days=30')->data()], 'nichts wird eingetragen');
}

function test_copilot_changes_settings_after_confirmation(): void
{
    [$c, $app, $ai] = copilot([]);
    [$mum, $dad] = array_values(array_filter($c->get('/api/profiles')->data(), fn ($p) => $p['role'] === 'parent'));
    $kid = $c->profile('child');
    $ai->script = [
        [ai_tool('einstellung_aendern', ['einstellung' => 'kalender_grundansicht', 'wert' => 'monat', 'personen' => [$dad['id'], $mum['id']]]),
            ai_tool('einstellung_aendern', ['einstellung' => 'kueche_pin_bei_wuenschen', 'wert' => 'an'], 't2'),
            ai_tool('einstellung_aendern', ['einstellung' => 'design', 'wert' => 'hell', 'personen' => [$kid['id']]], 't3'),
            ai_tool('einstellung_aendern', ['einstellung' => 'design', 'wert' => 'hell'], 't4'),
            ai_tool('einstellung_aendern', ['einstellung' => 'copilot_limit_cents', 'wert' => '99999'], 't5')],
        [ai_text('Bitte bestätigen.')],
    ];
    $s = ask($c, 'Stell die Grundansicht auf Monat');
    $cards = array_values(array_filter($s['items'], fn ($i) => $i['type'] === 'action'));
    same([2, [false, false, true, true, true]], [count($cards), array_map(fn ($r) => $r->is_error ?? false, $ai->lastResult())]);
    same([['Einstellung', 'Grundansicht des Kalenders'], ['Neu', 'Monat'], ['Für', "{$dad['name']}, {$mum['name']}"]], array_slice($cards[0]['lines'], 0, 3));
    same([], (array) $c->get('/api/auth/me')->data()['device_settings'], 'vor dem Bestätigen nichts');
    foreach ($cards as $card) {
        same(200, $c->post("/api/copilot/actions/{$card['id']}", ['save' => true])->status);
    }
    same(['kalender' => ['value' => 'month', 'rev' => 1]], $c->get('/api/auth/me')->data()['device_settings']);
    same(true, $c->get('/api/wishes/settings')->data()['kitchen_pin']);
    same(['kalender' => ['value' => 'month', 'rev' => 1], 'design' => ['value' => 'light', 'rev' => 2]], $c->put('/api/device-settings', ['profile_id' => $mum['id'], 'key' => 'design', 'value' => 'light'])->data());
    same(400, $c->put('/api/device-settings', ['profile_id' => $mum['id'], 'key' => 'kalender', 'value' => 'quatsch'])->status);
    same(403, client($app)->asChild()->put('/api/device-settings', ['profile_id' => $mum['id'], 'key' => 'design', 'value' => 'light'])->status);
}
