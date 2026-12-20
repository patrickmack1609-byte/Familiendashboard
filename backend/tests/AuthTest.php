<?php
declare(strict_types=1);

// Anmeldung: Familien-Passwort je Gerät, Eltern-PIN, Sperre, Bremse gegen Raten, Backup.

function test_wrong_password_is_rejected(): void
{
    $c = client();
    $r = $c->post('/api/auth/login', ['password' => 'falsch']);
    same(401, $r->status);
    same([], $c->cookies);
}

function test_login_sets_secure_cookie(): void
{
    $c = client();
    $r = $c->post('/api/auth/login', ['password' => TEST_PASSWORD]);
    same(200, $r->status);
    $cookie = $r->cookies[0];
    foreach (['HttpOnly', 'Secure', 'SameSite=Strict'] as $flag) {
        check(str_contains($cookie, $flag), "Cookie ohne $flag");
    }
}

function test_password_guessing_is_throttled(): void
{
    $c = client();
    for ($i = 0; $i < 10; $i++) {
        same(401, $c->post('/api/auth/login', ['password' => "rate$i"])->status);
    }
    same(429, $c->post('/api/auth/login', ['password' => TEST_PASSWORD])->status, 'auch das richtige Passwort wird gebremst');
    $other = new Client($c->app);
    $other->ip = '198.51.100.7';
    same(200, $other->post('/api/auth/login', ['password' => TEST_PASSWORD])->status, 'andere Adresse nicht betroffen');
}

function test_logout_ends_device_session(): void
{
    $c = client()->login();
    $token = $c->cookies['fd_session'];
    $c->post('/api/auth/logout');
    $c->cookies['fd_session'] = $token;   // alter Cookie gilt nicht mehr
    same(401, $c->get('/api/profiles')->status);
}

function test_child_needs_no_pin(): void
{
    $c = client()->asChild();
    $me = $c->get('/api/auth/me')->data();
    same('child', $me['profile']['role']);
    same(false, $me['parent_unlocked']);
}

function test_parent_needs_correct_pin(): void
{
    $c = client()->login();
    $id = $c->profile('parent')['id'];
    $r = $c->post('/api/auth/profile', ['profile_id' => $id, 'pin' => '0000']);
    same(401, $r->status);
    same('pin_required', $r->data()['code']);
    same(200, $c->post('/api/auth/profile', ['profile_id' => $id, 'pin' => TEST_PIN])->status);
    same(true, $c->get('/api/auth/me')->data()['parent_unlocked']);
}

function test_parent_without_pin_setup_cannot_unlock(): void
{
    $c = client()->login();
    $second = array_values(array_filter($c->get('/api/profiles')->data(), fn ($p) => $p['role'] === 'parent'))[1];
    same(409, $c->post('/api/auth/profile', ['profile_id' => $second['id'], 'pin' => ''])->status);
}

function test_pin_guessing_is_throttled(): void
{
    $c = client()->login();
    $id = $c->profile('parent')['id'];
    for ($i = 0; $i < 5; $i++) {
        same(401, $c->post('/api/auth/profile', ['profile_id' => $id, 'pin' => "000$i"])->status);
    }
    same(429, $c->post('/api/auth/profile', ['profile_id' => $id, 'pin' => TEST_PIN])->status);
}

function test_parent_view_locks_after_idle_time(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $c = client(new_app($clock))->asParent();
    $clock->now += 9 * 60;
    same(200, $c->get('/api/shopping')->status, 'nach 9 Minuten noch offen');
    $clock->now += 9 * 60;
    same(200, $c->get('/api/shopping')->status, 'Nutzung verlängert die Sperrzeit');
    $clock->now += 11 * 60;
    $r = $c->get('/api/shopping');
    same(401, $r->status);
    same('pin_required', $r->data()['code']);
}

function test_parent_remember_stays_unlocked(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $c = client(new_app($clock))->asParent(remember: true);
    $clock->now += 30 * 86400;
    same(200, $c->get('/api/shopping')->status);
}

function test_lock_requires_pin_again(): void
{
    $c = client()->asParent(remember: true);
    $me = $c->post('/api/auth/lock')->data();
    same('parent', $me['profile']['role']);
    same(false, $me['parent_unlocked']);
    same(401, $c->get('/api/budget')->status);
}

function test_switch_profile(): void
{
    $c = client()->asParent();
    same(null, $c->delete('/api/auth/profile')->data()['profile']);
    same(401, $c->get('/api/shopping')->status);
}

function test_device_session_expires(): void
{
    $clock = new Clock(strtotime('2026-12-10 12:00:00 Europe/Berlin'));
    $c = client(new_app($clock))->login();
    $clock->now += 366 * 86400;
    same(401, $c->get('/api/profiles')->status);
}

function test_writes_need_json_content_type(): void
{
    $c = client()->asParent();
    $r = $c->call('POST', '/api/shopping', ['title' => 'Milch'], ['Content-Type' => 'application/x-www-form-urlencoded']);
    same(415, $r->status);
}

function test_delete_without_content_type(): void
{
    // Strato reicht bei DELETE ohne Inhalt keinen Content-Type weiter.
    $c = client()->asParent();
    $id = $c->post('/api/shopping', ['title' => 'Milch'])->data()['id'];
    same(200, $c->call('DELETE', "/api/shopping/$id", null, ['Content-Type' => ''])->status);
}

function test_backup_needs_token(): void
{
    $c = client();
    same(403, $c->get('/api/admin/backup')->status);
    same(403, $c->get('/api/admin/backup', ['X-Backup-Token' => 'falsch'])->status);
}

function test_backup_returns_sqlite_copy(): void
{
    $app = new_app();
    client($app)->asParent()->post('/api/shopping', ['title' => 'Brot']);
    $r = client($app)->get('/api/admin/backup', ['X-Backup-Token' => TEST_BACKUP_TOKEN]);
    same(200, $r->status);
    check(str_starts_with($r->body, "SQLite format 3\0"), 'keine SQLite-Datei');
    $file = tempnam(sys_get_temp_dir(), 'fd-check-');
    file_put_contents($file, $r->body);
    $copy = new PDO("sqlite:$file");
    same('Brot', $copy->query('SELECT title FROM list_items WHERE title = \'Brot\'')->fetchColumn());
    unlink($file);
}
