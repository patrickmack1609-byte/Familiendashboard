<?php
declare(strict_types=1);

// Einstieg für alle Aufrufe unter /api (siehe public/.htaccess).
// Der Ordner backend/ liegt neben public/ und ist von außen nicht erreichbar.

require dirname(__DIR__, 2) . '/backend/bootstrap.php';

try {
    $app = new Familie\App(familie_config());
    $app->handle(Familie\Request::fromGlobals())->send();
} catch (Throwable $e) {
    error_log('Familiendashboard: ' . $e);
    Familie\Response::json(['error' => 'Interner Fehler'], 500)->send();
}
