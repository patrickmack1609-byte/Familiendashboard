<?php

declare(strict_types=1);

// Homeoffice: je Tag ein Häkchen pro Elternteil

function test_homeoffice_per_day_and_parent(): void
{
    $app = new_app();
    $c = client($app)->asParent();
    $parents = array_values(array_filter($c->get('/api/profiles')->data(), fn ($p) => $p['role'] === 'parent'));
    [$a, $b] = [$parents[0]['id'], $parents[1]['id']];

    same(200, $c->put('/api/homeoffice', ['day' => '2026-12-15', 'profile_id' => $a, 'on' => true])->status);
    same(200, $c->put('/api/homeoffice', ['day' => '2026-12-15', 'profile_id' => $a, 'on' => true])->status, 'doppelt schadet nicht');
    same(200, $c->put('/api/homeoffice', ['day' => '2026-12-17', 'profile_id' => $b, 'on' => true])->status, 'auch für den anderen Elternteil');
    same([['day' => '2026-12-15', 'profile_id' => $a], ['day' => '2026-12-17', 'profile_id' => $b]],
        $c->get('/api/homeoffice?from=2026-12-14&days=7')->data());
    same([], $c->get('/api/homeoffice?from=2026-12-21&days=7')->data());

    // Küche liest und setzt ohne PIN (wie Listen), Kinder lesen nur
    $k = client($app)->asKitchen();
    same(2, count($k->get('/api/homeoffice?from=2026-12-14&days=7')->data()));
    same(200, $k->put('/api/homeoffice', ['day' => '2026-12-15', 'profile_id' => $a, 'on' => false])->status);
    $kid = client($app)->asChild();
    same([['day' => '2026-12-17', 'profile_id' => $b]], $kid->get('/api/homeoffice?from=2026-12-14&days=7')->data());
    same(403, $kid->put('/api/homeoffice', ['day' => '2026-12-15', 'profile_id' => $a, 'on' => true])->status);

    // Regeln
    same(400, $c->put('/api/homeoffice', ['day' => '15.12.2026', 'profile_id' => $a, 'on' => true])->status);
    same(400, $c->put('/api/homeoffice', ['day' => '2026-12-15', 'profile_id' => $c->profile('child')['id'], 'on' => true])->status, 'nur Eltern');
    same(400, $c->get('/api/homeoffice?from=2026-12-14&days=99')->status);
}
