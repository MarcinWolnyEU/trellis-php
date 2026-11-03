<?php

declare(strict_types=1);

use Trellis\Contract\Finding;
use Trellis\Contract\Report;
use Trellis\Contract\Version;
use Trellis\Metrics\Analyze;
use Trellis\Support\Json;
use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Functions;
use Trellis\Syntax\Parse;
use Trellis\Syntax\SyntaxInventory;
use Trellis\Tests\Audit\Fixtures\AuditFixtures;

/** Eleven `if` returns: CC 12 for the enclosing function. */
function metricsCoreHotBody(): string
{
    return implode("\n", array_map(static fn(int $i): string => "if (\$n === {$i}) return {$i};", range(0, 10)));
}

/** A one-file in-memory inventory over `$text` (no discovery, the real syntax layer). */
function metricsCoreInventory(string $text, string $sourceSet = 'production'): SyntaxInventory
{
    $parsed = Parse::parseSource('a.php', $text);
    $functions = Functions::collectFunctions($parsed->sourceFile);
    $file = new FileSyntax(
        path: 'a.php',
        packagePath: '.',
        sourceSet: $sourceSet,
        sourceFile: $parsed->sourceFile,
        functions: $functions['functions'],
        lines: ['total' => 13, 'code' => 13, 'commentOnly' => 0, 'blank' => 0],
        signatureCount: $functions['signatureCount'],
        diagnostics: [],
        namespaces: [''],
        symbols: [],
    );

    return new SyntaxInventory(
        root: '/fixture',
        compilerVersion: 'test',
        parserVersion: 'test',
        phpVersion: 'test',
        files: [$file],
        functionCount: count($functions['functions']),
        diagnostics: [],
        completeness: 'complete',
    );
}

describe('hotspot identity emission', function () {
    test('carries file source set and identity while retaining every hotspot and raw metric', function () {
        $source = static fn(string $name): string => "<?php function {$name}(\$n) {\n" . metricsCoreHotBody() . "\n}";
        $result = Analyze::analyzeComplexity(metricsCoreInventory($source('alpha')));
        expect($result['findings'][0]['identity'])->toBe([
            'version' => '1.0.0',
            'state' => 'identified',
            'scopes' => [],
            'function' => ['kind' => 'function-declaration', 'name' => 'alpha', 'member' => 'none'],
            'sourceSet' => 'production',
        ])
            ->and($result['functions'][0]['identity'])->toBe($result['findings'][0]['identity']);

        // Renaming the function changes identity only, never a raw metric.
        $changed = Analyze::analyzeComplexity(metricsCoreInventory($source('beta')));
        expect($changed['metrics'])->toBe($result['metrics'])
            ->and($changed['findings'][0]['identity']['function']['name'])->toBe('beta');

        $asTest = Analyze::analyzeComplexity(metricsCoreInventory($source('alpha'), 'test'));
        expect($asTest['findings'][0]['identity'])->toMatchArray(['state' => 'identified', 'sourceSet' => 'test']);
    });

    test('carries scoped identity for methods inside a namespace', function () {
        $text = "<?php namespace App\\Http;\nfinal class Router {\n\tpublic static function dispatch(\$n) {\n"
            . metricsCoreHotBody() . "\n\t}\n}\n";
        $result = Analyze::analyzeComplexity(metricsCoreInventory($text));
        expect($result['findings'][0]['identity'])->toBe([
            'version' => '1.0.0',
            'state' => 'identified',
            'scopes' => [
                ['kind' => 'namespace', 'name' => 'App\\Http', 'member' => 'none'],
                ['kind' => 'class', 'name' => 'Router', 'member' => 'none'],
            ],
            'function' => ['kind' => 'method', 'name' => 'dispatch', 'member' => 'static'],
            'sourceSet' => 'production',
        ]);
    });

    test('marks a hotspot ambiguous when its duplicate is below the hotspot threshold', function () {
        $result = Analyze::analyzeComplexity(metricsCoreInventory(
            "<?php function alpha(\$n) {\n" . metricsCoreHotBody() . "\n} function alpha() {}",
        ));
        expect($result['functions'])->toHaveCount(2)
            ->and($result['findings'])->toHaveCount(1)
            // Ambiguous identities carry no source set (upstream adds it to identified ones only).
            ->and($result['findings'][0]['identity'])->toBe([
                'version' => '1.0.0',
                'state' => 'ambiguous',
                'reason' => 'duplicate',
            ]);
    });

    test('round-trips modern findings and rejects missing, malformed or unknown identity', function () {
        // The real core's report of the sloppy render fixture (upstream:
        // `auditFixture("sloppy")`).
        $fixture = AuditFixtures::auditFixture('sloppy');
        try {
            $report = $fixture->report;
        } finally {
            ($fixture->cleanup)();
        }
        expect($report['schemaVersion'])->toBe(Version::SCHEMA_VERSION)
            ->and(Version::SCHEMA_VERSION)->toBe('1.2.0')
            ->and(Report::auditReport()->parse(Json::decode(Json::encode($report))))->toEqual($report);

        $index = array_search('complexity.hotspot', array_column($report['findings'], 'kind'), true);
        expect($index)->toBeInt();
        $hotspot = $report['findings'][$index];
        // The static method `Fixture\Tangled::tangled` is identified under its scopes.
        expect($hotspot['identity'])->toBe([
            'version' => '1.0.0',
            'state' => 'identified',
            'sourceSet' => 'production',
            'scopes' => [
                ['kind' => 'namespace', 'name' => 'Fixture', 'member' => 'none'],
                ['kind' => 'class', 'name' => 'Tangled', 'member' => 'none'],
            ],
            'function' => ['kind' => 'method', 'name' => 'tangled', 'member' => 'static'],
        ]);

        $invalidIdentities = [
            'missing' => null,
            'unknown version' => [...$hotspot['identity'], 'version' => '99.0.0'],
            'malformed' => ['state' => 'identified'],
        ];
        foreach ($invalidIdentities as $label => $identity) {
            $invalid = $report;
            if ($identity === null) {
                unset($invalid['findings'][$index]['identity']);
            } else {
                $invalid['findings'][$index]['identity'] = $identity;
                expect(Finding::finding()->safeParse($invalid['findings'][$index])->success)->toBeFalse($label);
            }
            expect(Report::auditReport()->safeParse($invalid)->success)->toBeFalse($label);
        }
    });
});
