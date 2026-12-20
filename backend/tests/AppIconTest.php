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
