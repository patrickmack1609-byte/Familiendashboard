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
        return [200, json_encode(['id' => 'msg', 'model' => 'claude-opus-5-6', 'stop_reason' => $stop, 'content' => array_values($next), 'usage' => $this->usage])];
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
    same(['https://api.anthropic.com/v1/messages', 'sk-test', 'claude-opus-5-6'], [$url, $headers['x-api-key'], $body->model]);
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
    // 1000·4 + 2000·5 + 10000·0,2 + 500·20 = 26.000 Millionstel Dollar = 2,6 Cent
    same(2.6, ask($c, 'Hallo')['spent_cents']);
    same(400, $c->put('/api/copilot/limit', ['cents' => -1])->status);
    same(2, $c->put('/api/copilot/limit', ['cents' => 2])->data()['limit_cents']);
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
