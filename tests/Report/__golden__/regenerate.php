<?php

declare(strict_types=1);

/*
 * Golden regeneration, step 1 of 2 (docs/parity/report.md §4): serialize the
 * golden catalogue (tests/Report/Fixtures/GoldenCases.php) as the JSON input
 * of upstream's renderers. Reports go through the contract schema's dump(),
 * so empty maps are `{}` exactly as upstream's zod expects.
 *
 *   php tests/Report/__golden__/regenerate.php <cases.json>
 */

use Trellis\Contract\Report;
use Trellis\Support\Json;
use Trellis\Tests\Report\Fixtures\GoldenCases;

require __DIR__ . '/../../../vendor/autoload.php';

if (!isset($argv[1])) {
    fwrite(STDERR, "usage: php tests/Report/__golden__/regenerate.php <cases.json>\n");
    exit(1);
}

$schema = Report::auditReport();
$out = ['audits' => [], 'comparisons' => []];
foreach (GoldenCases::audits() as $name => $case) {
    $out['audits'][] = [
        'name' => $name,
        'report' => $schema->dump($case['report']),
        'options' => Json::object($case['options']),
    ];
}
foreach (GoldenCases::comparisons() as $name => $case) {
    $out['comparisons'][] = [
        'name' => $name,
        'comparison' => $case['comparison'],
        'baseline' => $schema->dump($case['baseline']),
        'current' => $schema->dump($case['current']),
        'options' => Json::object($case['options']),
    ];
}
file_put_contents($argv[1], Json::encode($out));
fwrite(STDOUT, sprintf("wrote %d audit and %d comparison cases\n", count($out['audits']), count($out['comparisons'])));
