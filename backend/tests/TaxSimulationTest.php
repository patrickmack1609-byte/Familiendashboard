<?php
declare(strict_types=1);

// Server (TaxSimulation.php) und Browser (public/steuer.js) rechnen die Steuer gleich: gemeinsame Fälle aus tests/steuer-faelle.json.

use Familie\TaxSimulation;

function tax_close(mixed $want, mixed $got, string $what): void
{
    if (is_array($want)) {
        foreach ($want as $k => $v) {
            tax_close($v, $got[$k] ?? null, "$what/$k");
        }
    } elseif (is_int($want) || is_float($want)) {
        check(is_numeric($got) && abs($want - $got) < 0.01, "$what: soll $want, ist " . json_encode($got));
    } else {
        same($want, $got, $what);
    }
}

function test_tax_simulation_matches_browser(): void
{
    $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/tests/steuer-faelle.json'), true);
    foreach (['incomeTax', 'wageTax', 'ownShare', 'specialRule'] as $fn) {
        foreach ($cases[$fn] as $i => [$args, $want]) {
            tax_close($want, TaxSimulation::$fn(...$args), "$fn $i");
        }
    }
    foreach ($cases['projectYear'] as $i => [$in, $want]) {
        tax_close($want, TaxSimulation::projectYear($in), "projectYear $i");
    }
    foreach ($cases['simulate'] as $i => [$in, $want]) {
        tax_close($want, TaxSimulation::simulate($in['year'], $in['people'], $in['kids'], $in['joint']), "simulate $i");
    }
    check(count($cases['projectYear']) >= 50 && count($cases['simulate']) >= 50);
}
