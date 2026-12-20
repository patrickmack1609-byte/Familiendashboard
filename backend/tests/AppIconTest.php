<?php
declare(strict_types=1);

// App-Symbol: Familienfoto nur für angemeldete Geräte, sonst das allgemeine Haus.

function test_app_icon_private_only_for_logged_in_devices(): void
{
    $app = new_app();
    $house = (string) file_get_contents(dirname(__DIR__, 2) . '/public/icons/icon-192.png');
    $guest = client($app);
    $r = $guest->get('/api/app-icon/192');
    same(200, $r->status);
    same('image/png', $r->headers['Content-Type']);
    same($house, $r->body, 'ohne eigenes Symbol: Haus');

    $dir = dirname($app->config->dbPath) . '/app-symbol';
    mkdir($dir, 0700, true);
    file_put_contents("$dir/icon-192.png", 'FAMILIENFOTO');
    same($house, $guest->get('/api/app-icon/192')->body, 'nicht angemeldet: nie das Foto');
    $device = client($app)->asChild();
    $mine = $device->get('/api/app-icon/192');
    same('FAMILIENFOTO', $mine->body);
    check(str_starts_with($mine->headers['Cache-Control'], 'private'));
    same(file_get_contents(dirname(__DIR__, 2) . '/public/icons/icon-512.png'), $device->get('/api/app-icon/512')->body, 'fehlende Größe: Haus');
    same(404, $guest->get('/api/app-icon/64')->status);
}

function test_app_icon_key_for_android_install_without_cookie(): void
{
    $app = new_app();
    $device = client($app)->asChild();
    same(null, $device->get('/api/auth/me')->data()['app_icon_key'], 'ohne eigenes Symbol kein Schlüssel');

    $dir = dirname($app->config->dbPath) . '/app-symbol';
    mkdir($dir, 0700, true);
    foreach ([180, 192, 512] as $s) {
        file_put_contents("$dir/icon-$s.png", "FOTO$s");
    }
    $key = $device->get('/api/auth/me')->data()['app_icon_key'];
    check(is_string($key) && strlen($key) === 32);
    same($key, $device->get('/api/auth/me')->data()['app_icon_key'], 'Schlüssel bleibt gleich');

    $guest = client($app);
    same(401, $guest->get('/api/auth/me')->status);
    same('FOTO512', $guest->get("/api/app-icon/512?k=$key")->body, 'Android lädt ohne Cookie, aber mit Schlüssel');
    same(file_get_contents(dirname(__DIR__, 2) . '/public/icons/icon-512.png'), $guest->get('/api/app-icon/512?k=falsch')->body);

    $manifest = json_decode($guest->get("/api/app-manifest?k=$key")->body, true);
    same("/api/app-icon/192?k=$key", $manifest['icons'][0]['src']);
    same('/', $manifest['start_url'] ?? '/');
    $plain = json_decode($guest->get('/api/app-manifest?k=falsch')->body, true);
    same('/api/app-icon/192', $plain['icons'][0]['src'], 'falscher Schlüssel: allgemeines Manifest');
    $own = json_decode($device->get('/api/app-manifest')->body, true);
    same("/api/app-icon/512?k=$key", $own['icons'][1]['src'], 'angemeldet: Manifest gleich mit Schlüssel');
}
