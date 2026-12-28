<?php
declare(strict_types=1);

// Einstieg für alle Aufrufe unter /api (siehe public/.htaccess).
// Der Ordner backend/ liegt neben public/ und ist von außen nicht erreichbar.

require dirname(__DIR__, 2) . '/backend/bootstrap.php';

try {
    $app = new Familie\App(familie_config());
    $request = Familie\Request::fromGlobals();
    $app->handle($request)->compress($request->header('accept-encoding'))->send();
    // Danach (ohne die Antwort aufzuhalten, wo der Server das kann): Termin-Postfach abholen.
    // Nur bei Kalender-Abrufen, die das Küchen-Display ohnehin regelmäßig macht.
    if ($request->method === 'GET' && str_starts_with($request->path, '/calendar')) {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $app->backgroundTasks();
        // Ersatz, falls das Küchen-Display aus ist: nur ein kurzes Stück, damit niemand auf die Antwort wartet
        $app->shareBackup()?->run(1, fromHour: 6);
    }
    // Nächtliches Backup auf den Storage Share: das Küchen-Display fragt jede Minute nach (docs/storage-share.md)
    if ($request->method === 'GET' && $request->path === '/reminders/tick') {
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $app->shareBackup()?->run(15);
    }
} catch (Throwable $e) {
    error_log('Familiendashboard: ' . $e);
    Familie\Response::json(['error' => 'Interner Fehler'], 500)->send();
}
