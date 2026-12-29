<?php
declare(strict_types=1);

// Liest die Budgetplanung aus einer JSON-Datei ein (z. B. aus der Excel-Datei übernommen).
//   php backend/bin/budgetplanung-import.php budgetplanung.json [--ersetzen]
// Mit --ersetzen werden vorher alle Posten, Gehälter, Simulationen und Kredite gelöscht.
// Ohne kommen die Einträge dazu (Gehälter desselben Monats werden überschrieben).
// Beträge in Euro, Personen mit ihrem Namen in der App. Beispiel: docs/budgetplanung-beispiel.json
// Die Datei enthält private Finanzdaten: nicht ins Git, nach dem Einlesen vom Server löschen.

use Familie\HttpError;
use Familie\Planning;

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

$file = $argv[1] ?? '';
$data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
if (!is_array($data)) {
    fwrite(STDERR, "Bitte die JSON-Datei angeben:\n  php backend/bin/budgetplanung-import.php budgetplanung.json [--ersetzen]\n");
    exit(1);
}
$config = familie_config();
$pdo = Familie\Db::connect($config->dbPath);
Familie\Db::init($pdo, $config->seedFile);
$planning = new Planning($pdo, new DateTimeImmutable('today', new DateTimeZone($config->timezone)));

$people = array_column($planning->profiles(), 'id', 'name');
$person = function (?string $name) use ($people): ?int {
    if ($name === null || $name === '') {
        return null;
    }
    if (!isset($people[$name])) {
        throw new RuntimeException("Person „{$name}“ gibt es in der App nicht (" . implode(', ', array_keys($people)) . ')');
    }
    return (int) $people[$name];
};
$cents = fn ($euro) => $euro === null || $euro === '' ? null : (int) round((float) $euro * 100);
$categories = array_column($pdo->query('SELECT id, name FROM budget_categories')->fetchAll(), 'id', 'name');

try {
    $pdo->beginTransaction();
    if (in_array('--ersetzen', $argv, true)) {
        $pdo->exec('DELETE FROM plan_item_changes; DELETE FROM plan_items; DELETE FROM salaries; DELETE FROM salary_scenarios; DELETE FROM loans; DELETE FROM extra_income;');
    }
    $loanIds = [];
    foreach ($data['kredite'] ?? [] as $k) {
        $loan = $planning->saveLoan([
            'name' => $k['name'], 'profile_id' => $person($k['person'] ?? null), 'principal_cents' => $cents($k['summe']),
            'rate_percent' => $k['zins'] ?? 0, 'start_date' => $k['auszahlung'], 'first_payment' => $k['erste_rate'] ?? null,
            'payment_cents' => $cents($k['rate'] ?? null), 'months' => $k['raten'] ?? $k['laufzeit_monate'] ?? null,
            'known_balance_cents' => $cents($k['stand'] ?? null), 'known_date' => $k['stand_am'] ?? null,
            'extra' => array_map(fn ($x) => ['date' => $x['datum'], 'cents' => $cents($x['betrag'])], $k['sondertilgungen'] ?? []),
            'capitalize' => $k['zinsen_zuschlagen'] ?? false,
            'note' => $k['notiz'] ?? '',
            // Art: kredit (Standard), karte oder dispo; Rahmen in Euro
            'kind' => $k['art'] ?? 'kredit', 'limit_cents' => $cents($k['rahmen'] ?? null),
            // Zinsänderungen (KfW): [{datum, zins, stand}] – ab dem Tag neuer Zins, „stand“ = Restschuld laut Bank (optional)
            'rate_changes' => array_map(fn ($x) => ['date' => $x['datum'], 'rate_percent' => $x['zins'] ?? null,
                'balance_cents' => $cents($x['stand'] ?? null)], $k['zinsaenderungen'] ?? []),
        ]);
        // Rückzahlungen je Monat (Karte/Dispo): {"JJJJ-MM": Betrag}
        foreach ($k['rueckzahlungen'] ?? [] as $ym => $euro) {
            $loan = $planning->saveLoanPayment($loan['id'], (string) $ym, $cents($euro));
        }
        $loanIds[$k['name']] = $loan['id'];
    }
    $used = [];
    foreach ($data['posten'] ?? [] as $p) {
        if (is_array($p['ausgaben_kategorien'] ?? null)) {
            $used = array_merge($used, $p['ausgaben_kategorien']);
        }
    }
    foreach ($data['posten'] ?? [] as $p) {
        if (isset($p['kredit'])) {
            // Raten legt die App aus den Krediten selbst an (Schuldentilgung); nur prüfen, dass es den Kredit gibt
            $loanIds[$p['kredit']] ?? throw new RuntimeException("Kredit „{$p['kredit']}“ fehlt");
            continue;
        }
        $amounts = [];
        foreach ($p['je_person'] ?? [] as $name => $euro) {
            $amounts[$person($name)] = $cents($euro);
        }
        $cats = $p['ausgaben_kategorien'] ?? [];
        // "rest" = alle Kategorien der Ausgaben, die kein anderer Posten nimmt (z. B. Konsum)
        $catNames = $cats === 'rest' ? array_diff(array_keys($categories), $used) : $cats;
        $item = $planning->saveItem([
            'name' => $p['name'], 'kind' => ($p['art'] ?? 'ausgabe') === 'einnahme' ? 'income' : 'expense',
            'category' => $p['kostenart'] ?? 'Divers', 'split' => $p['aufschluesselung'] ?? 'alle', 'interval' => $p['rhythmus'] ?? 'monat',
            'amount_cents' => $cents($p['betrag'] ?? 0), 'amounts' => $amounts,
            'persons' => array_map($person, $p['personen'] ?? []),
            'expense_categories' => array_values(array_filter(array_map(fn ($n) => $categories[$n] ?? null, $catNames))),
            'from_month' => $p['ab'] ?? null, 'to_month' => $p['bis'] ?? null, 'note' => $p['notiz'] ?? '', 'due_date' => $p['abbuchung'] ?? null,
            'tax' => $p['steuer'] ?? false,
        ]);
        // Betragsänderungen: [{"ab": "01.03.2027", "betrag": 25.5}] oder mit "je_person"
        foreach ($p['aenderungen'] ?? [] as $ch) {
            $d = DateTimeImmutable::createFromFormat('!d.m.Y', (string) $ch['ab']);
            $changeAmounts = [];
            foreach ($ch['je_person'] ?? [] as $name => $euro) {
                $changeAmounts[$person($name)] = $cents($euro);
            }
            $planning->saveChange($item['id'], ['valid_from' => $d ? $d->format('Y-m-d') : $ch['ab'], 'amount_cents' => $cents($ch['betrag'] ?? 0), 'amounts' => $changeAmounts]);
        }
    }
    foreach ($data['simulationen'] ?? [] as $s) {
        $planning->saveScenario([
            'profile_id' => $person($s['person']), 'name' => $s['name'], 'base_cents' => $cents($s['grundentgelt']),
            'points' => $s['punkte'] ?? 0, 'percent_per_point' => $s['prozent_je_punkt'] ?? 0.28, 'hours' => $s['stunden'] ?? 35,
            'standard_hours' => $s['tarifstunden'] ?? 35, 'from_month' => $s['ab'] ?? null, 'use_in_plan' => $s['in_planung'] ?? false,
            'net_ratio' => $s['netto_anteil'] ?? null,
        ]);
    }
    foreach ($data['sondereinnahmen'] ?? [] as $x) {
        $planning->saveExtra(['received_on' => $x['datum'], 'amount_cents' => $cents($x['betrag']), 'description' => $x['bezeichnung'],
            'profile_id' => $person($x['person'] ?? null)]);
    }
    foreach ($data['gehalt'] ?? [] as $g) {
        $planning->saveSalary($person($g['person']), $g['monat'], ['gross_cents' => $cents($g['brutto']), 'net_cents' => $cents($g['netto']), 'note' => $g['notiz'] ?? '']);
    }
    $pdo->commit();
} catch (HttpError | RuntimeException $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Nicht eingelesen: ' . $e->getMessage() . "\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Eingelesen: %d Posten, %d Kredite, %d Simulationen, %d Gehalts-Monate.\n",
    count($data['posten'] ?? []), count($data['kredite'] ?? []), count($data['simulationen'] ?? []), count($data['gehalt'] ?? [])));
