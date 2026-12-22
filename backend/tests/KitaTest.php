<?php
declare(strict_types=1);

// KiTa-Speiseplan: Link je Kind, PDF holen, gelesene Tage speichern.

/** App mit künstlicher Webseite: Adresse => [Status, Inhalt, Weiterleitung]. */
function kita_app(array &$web, ?Clock $clock = null): Familie\App
{
    $app = new_app($clock);
    $app->kitaHttp = function (string $url) use (&$web): array {
        $web['aufrufe'] = ($web['aufrufe'] ?? 0) + 1;
        return $web[$url] ?? [404, '', ''];
    };
    return $app;
}

function test_kita_link_finds_plan_on_web_page(): void
{
    $viewer = fn (string $file) => 'https://kita.example/viewer/?tnc_pvfw=' . base64_encode("file=https://kita.example/$file&settings=111&lang=de") . '#page=true&zoom=auto';
    // Eingebettet wie auf der Seite eines Caterers; der Kantinenplan heißt dort auch „Speiseplan“
    same(['https://kita.example/1_SpeiseplanKW50.pdf'], Familie\Kita::pdfLinks(
        '<iframe src="' . str_replace('&', '&#038;', $viewer('1_SpeiseplanKW50.pdf')) . '" title="Speiseplan "></iframe>'
        . '<iframe src="' . $viewer('LS_Wochenplan_KW47_Preisextern.pdf') . '" title="Speiseplan Veggie"></iframe>', 'https://kita.example/'));
    same(['https://kita.example/kw50.pdf'], Familie\Kita::pdfLinks('<a href="kw50.pdf">Speiseplan</a>', 'https://kita.example/'));

    $html = '<a class="x" href="' . htmlspecialchars($viewer('1_SpeiseplanKW50-5226.pdf')) . '"><span>Speiseplan KW 50-52</span></a>'
        . '<a href="' . $viewer('Wochenplan_KW47.pdf') . '">Speiseplan Kantinen</a><a href="' . $viewer('Bio.pdf') . '">Bio-Zertifikat</a>'
        . '<a href="/speiseplan/">Speiseplan</a><a href="../dateien/Menue_Kita.pdf">Januar</a>';
    same(['https://kita.example/1_SpeiseplanKW50-5226.pdf', 'https://kita.example/speiseplan/../dateien/Menue_Kita.pdf'],
        Familie\Kita::pdfLinks($html, 'https://kita.example/speiseplan/'));
}

function test_kita_plan_fetch_read_and_show(): void
{
    $clock = new Clock(strtotime('2026-12-21 12:00:00 Europe/Berlin'));
    $web = ['https://kita.example/plan.pdf' => [200, '%PDF-1.7 A', '']];
    $app = kita_app($web, $clock);
    $parent = client($app)->asParent(true);
    $child = $parent->profile('child')['id'];
    same(200, $parent->put("/api/kita/children/$child", ['url' => 'https://kita.example/plan.pdf'])->status);

    $plan = $parent->get('/api/kita?from=2026-12-21&days=7&parser=1')->data();
    same([1], $plan['pending'], 'neue PDF muss gelesen werden');
    same('%PDF-1.7 A', $parent->get('/api/kita/files/1')->body);
    same(1, $web['aufrufe'], 'nicht bei jedem Aufruf holen');

    $days = [['day' => '2026-12-21', 'dishes' => ['Nudeln', ' '], 'veggie' => [], 'note' => ''], ['day' => '2026-12-22', 'dishes' => ['Suppe'], 'veggie' => ['Brot'], 'note' => '']];
    same(['days' => 2], $parent->post('/api/kita/files/1/plan', ['parser' => 1, 'days' => $days])->data());
    $plan = client($app)->asKitchen()->get('/api/kita?from=2026-12-21&days=7&parser=1')->data();
    same([], $plan['pending']);
    same([['Nudeln'], ['Suppe']], array_column($plan['days'], 'dishes'));
    same([1], $parent->get('/api/kita?parser=2')->data()['pending'], 'neuer Leser liest nochmal');

    // Nächste Woche unter derselben Adresse: alte Woche bleibt zum Zurückblättern
    $web['https://kita.example/plan.pdf'] = [200, '%PDF-1.7 B', ''];
    $clock->now += 5 * 3600;
    same([2], $parent->get('/api/kita?parser=1')->data()['pending']);
    $parent->post('/api/kita/files/2/plan', ['parser' => 1, 'days' => [['day' => '2026-12-22', 'dishes' => ['Pizza']], ['day' => '2026-12-28', 'dishes' => ['Reis']]]]);
    // Das erneute Lesen der alten PDF überschreibt den neuen Plan nicht
    $parent->post('/api/kita/files/1/plan', ['parser' => 1, 'days' => $days]);
    same([['Nudeln'], ['Pizza'], ['Reis']], array_column($parent->get('/api/kita?from=2026-12-21&days=14&parser=1')->data()['days'], 'dishes'));
}

function test_kita_errors_keep_last_plan(): void
{
    $clock = new Clock(strtotime('2026-12-21 12:00:00 Europe/Berlin'));
    $web = ['https://kita.example/plan.pdf' => [200, '%PDF-1.7 A', '']];
    $app = kita_app($web, $clock);
    $parent = client($app)->asParent(true);
    $child = $parent->profile('child')['id'];
    $parent->put("/api/kita/children/$child", ['url' => 'https://kita.example/plan.pdf']);
    $parent->post('/api/kita/files/1/plan', ['parser' => 1, 'days' => [['day' => '2026-12-21', 'dishes' => ['Nudeln']]]]);
    $web['https://kita.example/plan.pdf'] = [500, '', ''];
    $answer = $parent->post('/api/kita/check')->data();
    check(str_contains($answer['children'][0]['error'], '500'), 'Fehler wird angezeigt');
    same(1, count($parent->get('/api/kita?from=2026-12-21')->data()['days']), 'letzter Plan bleibt');

    // Neue PDF, die sich nicht lesen lässt
    $web['https://kita.example/plan.pdf'] = [200, '%PDF-1.7 C', ''];
    $parent->post('/api/kita/check');
    $parent->post('/api/kita/files/2/plan', ['parser' => 1, 'days' => []]);
    $plan = $parent->get('/api/kita?from=2026-12-21&parser=1')->data();
    same([[], 1], [$plan['pending'], count($plan['days'])]);
    check($plan['children'][0]['error'] !== '', 'Hinweis, dass die PDF nicht lesbar war');
}

function test_kita_access_and_link_rules(): void
{
    $web = [];
    $app = kita_app($web);
    $parent = client($app)->asParent();
    $child = $parent->profile('child')['id'];
    foreach (['http://kita.example/a.pdf', 'file:///etc/passwd', 'https://kita.example:8443/a.pdf', 'https://a:b@kita.example/a.pdf', 'quatsch'] as $url) {
        same(400, $parent->put("/api/kita/children/$child", ['url' => $url])->status, $url);
    }
    same(404, $parent->put('/api/kita/children/' . $parent->profile('parent')['id'], ['url' => 'https://kita.example/a.pdf'])->status, 'nur Kinder');
    // Weiterleitung auf eine unverschlüsselte Adresse wird nicht verfolgt
    $web['https://kita.example/a.pdf'] = [302, '', 'http://127.0.0.1/geheim'];
    $answer = $parent->put("/api/kita/children/$child", ['url' => 'https://kita.example/a.pdf'])->data();
    check($answer['children'][0]['error'] !== '' && $web['aufrufe'] === 1, 'Weiterleitung abgelehnt');

    same(403, client($app)->asChild()->get('/api/kita')->status, 'Kinder nicht');
    same(401, client($app)->get('/api/kita')->status);
    check(client($app)->asKitchen()->put("/api/kita/children/$child", ['url' => ''])->status >= 400, 'Küche ändert keinen Link');
    // Link entfernen: Kind ohne Speiseplan
    same('', $parent->put("/api/kita/children/$child", ['url' => ''])->data()['children'][0]['url']);
}
