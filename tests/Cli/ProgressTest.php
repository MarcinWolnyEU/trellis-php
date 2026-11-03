<?php

declare(strict_types=1);

/*
 * Port of src/cli/progress.test.ts — the CLI progress reporter for the
 * deterministic audit core's bounded events (SPEC §12, trellis-9a88). A
 * non-verbose TTY rewrites a single status line in place (`\r`) tracking the
 * current phase + analyzer progress; `--verbose` switches to a durable
 * line-per-event log (any stream) with per-analyzer detail; `--quiet` (and a
 * non-verbose non-TTY) stays silent. A captured `write` sink keeps these
 * tests stream-free.
 */

use Trellis\Cli\Progress;

/** @return array{lines: ArrayObject<int, string>, reporter: ?Trellis\Cli\ProgressReporter} */
function captureProgress(array $opts): array
{
    $lines = new ArrayObject();
    $reporter = Progress::createProgressReporter([...$opts, 'write' => static function (string $line) use ($lines): void {
        $lines[] = $line;
    }]);

    return ['lines' => $lines, 'reporter' => $reporter];
}

describe('createProgressReporter', function () {
    test('returns null when --quiet, even on a TTY', function () {
        expect(Progress::createProgressReporter(['quiet' => true, 'isTTY' => true]))->toBeNull();
    });

    test('returns null for a non-TTY run without --verbose (no CI noise)', function () {
        expect(Progress::createProgressReporter(['isTTY' => false]))->toBeNull();
    });

    test('rewrites one in-place status line tracking phase + progress on a TTY', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['isTTY' => true]);
        $reporter->onProgress(['type' => 'phase', 'phase' => 'discover']);
        $reporter->onProgress(['type' => 'source-discovered', 'files' => 12, 'packages' => 1, 'excluded' => 0, 'unsupported' => 0]);
        $reporter->onProgress(['type' => 'phase', 'phase' => 'measure']);
        $reporter->onProgress(['type' => 'analyzer', 'id' => 'complexity', 'index' => 0, 'total' => 4]);
        // Every line rewrites in place (\r) and clears to EOL, never a newline.
        foreach ($lines as $line) {
            expect(str_starts_with($line, "\r"))->toBeTrue()
                ->and($line)->not->toContain("\n");
        }
        expect($lines[0])->toContain('discovering sources')
            ->and($lines[count($lines) - 1])->toContain('measuring (1/4)');
    });

    test('finish clears the status line so the report prints clean', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['isTTY' => true]);
        $reporter->onProgress(['type' => 'phase', 'phase' => 'score']);
        $reporter->finish();
        expect($lines[count($lines) - 1])->toBe("\r\x1b[K");
    });

    test('finish is a no-op before any event is rendered', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['isTTY' => true]);
        $reporter->finish();
        expect($lines)->toHaveCount(0);
    });

    test('--verbose logs durable per-analyzer lines and finish does not clear', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['verbose' => true, 'isTTY' => true]);
        $reporter->onProgress(['type' => 'analyzer', 'id' => 'duplication', 'index' => 1, 'total' => 4]);
        $reporter->finish();
        $text = implode('', $lines->getArrayCopy());
        expect($text)->toContain('[2/4] duplication')
            ->and($text)->not->toContain("\r");
    });

    test('--verbose forces rendering even on a non-TTY run and shows phase lines', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['verbose' => true, 'isTTY' => false]);
        expect($reporter)->not->toBeNull();
        $reporter->onProgress(['type' => 'phase', 'phase' => 'measure']);
        expect(implode('', $lines->getArrayCopy()))->toContain('measuring');
    });

    test('--verbose labels every pipeline phase', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['verbose' => true, 'isTTY' => false]);
        foreach (Trellis\Audit\Progress::PHASES as $phase) {
            $reporter->onProgress(['type' => 'phase', 'phase' => $phase]);
        }
        $text = implode('', $lines->getArrayCopy());
        foreach ([
            'loading configuration',
            'discovering sources',
            'parsing',
            'measuring',
            'inspecting safeguards',
            'scoring',
            'assembling report',
        ] as $label) {
            expect($text)->toContain($label);
        }
    });

    test('--verbose narrates the pipeline milestones', function () {
        ['lines' => $lines, 'reporter' => $reporter] = captureProgress(['verbose' => true, 'isTTY' => false]);
        $reporter->onProgress(['type' => 'source-discovered', 'files' => 3, 'packages' => 1, 'excluded' => 0, 'unsupported' => 0]);
        $reporter->onProgress(['type' => 'syntax-built', 'files' => 3, 'functions' => 7, 'diagnostics' => 0]);
        $reporter->onProgress(['type' => 'measured', 'metrics' => 20, 'findings' => 2]);
        $reporter->onProgress(['type' => 'safeguards-inspected', 'results' => 4, 'findings' => 0]);
        $reporter->onProgress(['type' => 'scored', 'index' => 12, 'partial' => false]);
        $text = implode('', $lines->getArrayCopy());
        expect($text)->toContain('discovered 3 file(s) in 1 package(s)')
            ->and($text)->toContain('parsed 3 file(s) · 7 function(s)')
            ->and($text)->toContain('measured 20 metric(s) · 2 finding(s)')
            ->and($text)->toContain('inspected 4 safeguard(s)')
            ->and($text)->toContain('sloppiness index 12/100');
    });

    test('renders the real audit event stream on a TTY (in-process CLI)', function () {
        $dir = Trellis\Tests\Support\TempDir::create('trellis-cli-progress-');
        try {
            Trellis\Tests\Audit\Fixtures\AuditFixtures::seedFixtureRepo($dir, 'clean');
            $run = Trellis\Tests\Cli\Support\Cli::run(['audit', $dir, '--json'], [], null, true);
            expect($run['code'])->toBe(0)
                ->and($run['stderr'])->toContain("\rtrellis: ")
                ->and($run['stderr'])->toEndWith("\r\x1b[K")
                ->and(json_decode($run['stdout'], true))->toBeArray();
        } finally {
            Trellis\Tests\Support\TempDir::remove($dir);
        }
    });
});
