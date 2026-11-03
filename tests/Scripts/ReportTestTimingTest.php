<?php

declare(strict_types=1);

use Trellis\Scripts\ReportTestTiming;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/report-test-timing.php';

/** A Pest-shaped JUnit document (root without totals, `file` = `path::name`). */
const TIMING_SAMPLE_XML = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <testsuites>
      <testsuite name="Tests\A\ATest" file="tests\A\ATest.php" tests="2" assertions="3" errors="0" failures="0" skipped="0" time="0.401">
        <testcase name="group A → fast case" file="tests\A\ATest.php::group A → fast case" class="Tests\A\ATest" classname="Tests.A.ATest" assertions="1" time="0.001"/>
        <testcase name="group A → slow case" file="tests\A\ATest.php::group A → slow case" class="Tests\A\ATest" classname="Tests.A.ATest" assertions="2" time="0.4"/>
      </testsuite>
      <testsuite name="Tests\B\BTest" file="tests\B\BTest.php" tests="1" assertions="2" errors="0" failures="0" skipped="0" time="0.7">
        <testcase name="group B → b case" file="tests\B\BTest.php::group B → b case" class="Tests\B\BTest" classname="Tests.B.BTest" assertions="2" time="0.7"/>
      </testsuite>
    </testsuites>
    XML;

describe('parseJUnit', function () {
    test('extracts file suites and individual test cases, summing totals when the root has none', function () {
        $report = ReportTestTiming::parseJUnit(TIMING_SAMPLE_XML);
        $files = array_column($report['suites'], 'file');
        sort($files);
        $slow = array_values(array_filter($report['cases'], fn(array $c): bool => $c['name'] === 'group A → slow case'))[0];
        expect($report['totalTests'])->toBe(3)
            ->and($report['totalSeconds'])->toEqualWithDelta(0.001 + 0.4 + 0.7, 1e-9)
            ->and($report['suites'])->toHaveCount(2)
            ->and($files)->toBe(['tests/A/ATest.php', 'tests/B/BTest.php'])
            ->and($report['cases'])->toHaveCount(3)
            ->and($slow['timeSeconds'])->toEqualWithDelta(0.4, 1e-9)
            ->and($slow['file'])->toBe('tests/A/ATest.php');
    });

    test('prefers root totals when the root element carries them', function () {
        $xml = str_replace('<testsuites>', '<testsuites tests="3" time="1.234567">', TIMING_SAMPLE_XML);
        $report = ReportTestTiming::parseJUnit($xml);
        expect($report['totalTests'])->toBe(3)
            ->and($report['totalSeconds'])->toEqualWithDelta(1.234567, 1e-9);
    });

    test('returns zero totals on an empty document', function () {
        $report = ReportTestTiming::parseJUnit('<testsuites />');
        expect($report['totalTests'])->toBe(0)
            ->and($report['cases'])->toBe([])
            ->and($report['suites'])->toBe([]);
    });

    test('decodes XML entities in attribute values', function () {
        $report = ReportTestTiming::parseJUnit('<testsuites><testcase name="says &quot;hi&quot; &amp; leaves" classname="X" time="0.1" file="t.php"/></testsuites>');
        expect($report['cases'][0]['name'])->toBe('says "hi" & leaves');
    });
});

describe('formatReport', function () {
    test('renders a markdown summary with slowest cases first', function () {
        $md = ReportTestTiming::formatReport(ReportTestTiming::parseJUnit(TIMING_SAMPLE_XML), 2);
        expect($md)->toContain('## Test timing')
            ->toContain('Slowest 2 test files')
            ->toContain('Slowest 2 individual tests')
            ->toContain('**Total:** 1.10s across 3 tests in 2 files.');
        $bIdx = strpos($md, 'b case');
        $sIdx = strpos($md, 'slow case');
        expect($bIdx)->not->toBeFalse()
            ->and($sIdx)->not->toBeFalse()
            ->and($bIdx)->toBeLessThan($sIdx);
    });

    test('escapes pipes in test names so the markdown table stays well-formed', function () {
        $report = ReportTestTiming::parseJUnit('<testsuites><testsuite file="a.php"><testcase name="weird | name" classname="X" time="0.1" file="a.php" /></testsuite></testsuites>');
        expect(ReportTestTiming::formatReport($report, 5))->toContain('weird \\| name');
    });
});

describe('CLI integration', function () {
    test('CLI exits 0 even when the junit artifact is missing', function () {
        $root = TempDir::create('report-test-timing-');
        try {
            $run = ScriptRunner::run('report-test-timing.php', ["{$root}/does-not-exist.xml"], ['GITHUB_STEP_SUMMARY' => '']);
            expect($run['exitCode'])->toBe(0)
                ->and($run['stderr'])->toContain('not found');
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 0, prints the summary and appends it to GITHUB_STEP_SUMMARY', function () {
        $root = TempDir::create('report-test-timing-');
        try {
            TempDir::write($root, ['junit.xml' => TIMING_SAMPLE_XML]);
            $run = ScriptRunner::run('report-test-timing.php', ["{$root}/junit.xml", '--top', '3'], ['GITHUB_STEP_SUMMARY' => "{$root}/summary.md"]);
            expect($run['exitCode'])->toBe(0)
                ->and($run['stdout'])->toContain('Test timing')
                ->and($run['stdout'])->toContain('Slowest 2 test files')
                ->and((string) file_get_contents("{$root}/summary.md"))->toContain('## Test timing');
        } finally {
            TempDir::remove($root);
        }
    });
});
