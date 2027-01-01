<?php
declare(strict_types=1);

// Lädt die Klassen und die Einstellungen. Wird von public/api/index.php,
// den Hilfsskripten in backend/bin und den Tests eingebunden.

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit("Familiendashboard braucht PHP 8.1 oder neuer (im Strato-Kundenbereich unter PHP-Version einstellen).\n");
}

foreach (['Http', 'Config', 'Db', 'Images', 'Calendar', 'Birthdays', 'Reminders', 'Briefing', 'EventTax', 'Google', 'Auth', 'Aisles', 'Lists', 'Wishes', 'Push', 'Passkeys', 'Archive', 'ShareBackup', 'Receipts', 'Products', 'Purchases', 'Statements', 'Recipes', 'Meals', 'Cookidoo', 'Kita', 'WorkTax', 'Health', 'Planning', 'Xlsx', 'TaxSimulation', 'TaxSheet', 'Taxfix', 'PlanExport', 'Payslips', 'MailImport', 'AlexaVerifier', 'Timers', 'AlexaLists', 'Alexa', 'CopilotFiles', 'CopilotToolset', 'CopilotTools', 'CopilotKidTools', 'Copilot', 'App'] as $file) {
    require_once __DIR__ . "/src/$file.php";
}

/** Projektordner (enthält backend/, public/, config.php und data/). */
function familie_root(): string
{
    return dirname(__DIR__);
}

function familie_config(): Familie\Config
{
    $root = familie_root();
    $file = getenv('FD_CONFIG') ?: $root . '/config.php';
    $values = is_file($file) ? require $file : [];
    return Familie\Config::fromArray(is_array($values) ? $values : [], $root);
}
