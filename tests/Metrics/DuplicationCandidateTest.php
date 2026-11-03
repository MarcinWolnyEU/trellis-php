<?php

declare(strict_types=1);

use Trellis\Metrics\Duplication;
use Trellis\Metrics\DuplicationCandidate;
use Trellis\Metrics\DuplicationLimitError;
use Trellis\Metrics\DuplicationWork;
use Trellis\Syntax\FileSyntax;
use Trellis\Tests\Metrics\Support\DuplicationAccounting;
use Trellis\Tests\Metrics\Support\DuplicationFixtures as Fixtures;
use Trellis\Tests\Metrics\Support\LegacyDuplication;

describe('bounded duplication candidate', function () {
    test('retains sorted diagnostic provenance for completed partial-parse measurements', function () {
        $input = [Fixtures::sourceFile('z.php', "<?php\n\$z = ;"), Fixtures::sourceFile('a.php', "<?php\n\$a = ;")];
        $result = DuplicationCandidate::measureCandidateScope($input);
        expect($result['exhaustion'])->toBeNull()
            ->and($result['diagnosticFiles'])->toBe(['a.php', 'z.php'])
            ->and($result['totals']['codeLines'])->toBe(2);
    });

    test('matches complete legacy groups and independent code-line unions', function () {
        foreach ([[], Fixtures::files(1), Fixtures::files(2), Fixtures::files(10)] as $input) {
            $actual = DuplicationCandidate::measureCandidateScope($input);
            $reference = DuplicationAccounting::referenceScope($input);
            expect($actual['exhaustion'])->toBeNull()
                ->and($actual['tokenCount'])->toBe($reference['tokenCount'])
                ->and($actual['totals'])->toBe([
                    'codeLines' => $reference['codeLines'],
                    'duplicatedLines' => $reference['duplicatedLines'],
                    'density' => $reference['density'],
                ])
                ->and($actual['groups'])->toBe(
                    LegacyDuplication::detectClones(array_map(Duplication::collectTokenStream(...), $input))['groups'],
                );
        }
    });

    test('keeps comments, blanks and multiline literal classification unchanged', function () {
        $text = Fixtures::repeatedSource('a') . "\n\$value = 'many\ncode\nlines';\n";
        $input = [
            Fixtures::sourceFile('a.php', $text),
            Fixtures::sourceFile('b.php', str_replace(' return $x;', " // comment\n\n return \$x;", $text)),
        ];
        $reference = DuplicationAccounting::referenceScope($input);
        $actual = DuplicationCandidate::measureCandidateScope($input);
        expect($actual['exhaustion'])->toBeNull()
            ->and($actual['totals']['duplicatedLines'])->toBe($reference['duplicatedLines'])
            ->and($actual['totals']['codeLines'])->toBe($reference['codeLines'])
            ->and($actual['groups'])->toBe($reference['groups']);
    });

    test('completes forty copies through collection, finalization and line counting', function () {
        $input = Fixtures::files(40);
        $result = DuplicationCandidate::measureCandidateScope($input);
        expect($result['exhaustion'])->toBeNull()
            ->and($result['groups'])->toHaveCount(1)
            ->and($result['groups'][0]['members'])->toHaveCount(40)
            ->and($result['groups'][0]['tokenCount'])->toBe(229)
            ->and($result['totals'])->toBe(['codeLines' => 1080, 'duplicatedLines' => 1080, 'density' => 1])
            ->and($result)->toBe(DuplicationCandidate::measureCandidateScope($input));
        foreach ($result['work']['phases'] as $count) {
            expect($count)->toBeGreaterThan(0);
        }
    });

    test('returns located incomplete evidence for each phase without unvalidated groups', function () {
        foreach (DuplicationWork::PHASES as $phase) {
            $options = ['phaseLimits' => [$phase => 0]];
            $result = DuplicationCandidate::measureCandidateScope(Fixtures::files(), $options);
            expect($result['exhaustion'])->toBe(['phase' => $phase, 'kind' => 'phase-work', 'limit' => 0])
                ->and($result['groups'])->toBe([])
                ->and($result['totals'])->toBeNull()
                ->and($result)->toBe(DuplicationCandidate::measureCandidateScope(Fixtures::files(), $options));
        }
    });

    test('discards uncommitted groups when the last line-accounting work cannot complete', function () {
        $input = Fixtures::files(2);
        $full = DuplicationCandidate::measureCandidateScope($input);
        $result = DuplicationCandidate::measureCandidateScope($input, [
            'phaseLimits' => ['finalization' => $full['work']['phases']['finalization'] - 1],
        ]);
        expect($result['exhaustion']['phase'])->toBe('finalization')
            ->and($result['groups'])->toBe([])
            ->and($result['totals'])->toBeNull();
        $exact = DuplicationCandidate::measureCandidateScope($input, [
            'phaseLimits' => ['finalization' => $full['work']['phases']['finalization']],
        ]);
        expect($exact['exhaustion'])->toBeNull()
            ->and($exact['groups'])->toBe($full['groups']);
    });

    test('refuses token excess during collection and before combined input allocation', function () {
        $collected = DuplicationCandidate::measureCandidateScope(Fixtures::files(40), ['maxTokens' => 5]);
        expect($collected['exhaustion'])->toBe(['phase' => 'input', 'kind' => 'maxTokens', 'limit' => 5])
            ->and($collected['tokenCount'])->toBe(6)
            ->and($collected['work']['phases']['index'])->toBe(0);
        $oversized = DuplicationCandidate::detectCandidateClones([Fixtures::syntheticStream('a', array_fill(0, 2_000_001, 1))]);
        expect($oversized['exhaustion']['kind'])->toBe('maxTokens')
            ->and($oversized['work']['peakCells'])->toBe(0)
            ->and($oversized['groups'])->toBe([]);
        foreach ([
            fn() => DuplicationCandidate::measureCandidateScope(Fixtures::files(), ['maxStreams' => 1]),
            fn() => DuplicationCandidate::detectCandidateClones(Fixtures::repeatedStreams(2), ['maxStreams' => 1]),
        ] as $run) {
            expect($run()['exhaustion']['kind'])->toBe('maxStreams')
                ->and($run()['work']['peakCells'])->toBe(0);
        }
    });

    test('bounds working allocation, total work and adversarial retained output', function () {
        foreach ([
            [['maxWorkingCells' => 0], 'maxWorkingCells'],
            [['maxMatchWork' => 0], 'maxMatchWork'],
            [['maxGroups' => 0], 'maxGroups'],
            [['maxOccurrences' => 1], 'maxOccurrences'],
        ] as [$options, $kind]) {
            $result = DuplicationCandidate::measureCandidateScope(Fixtures::files(), $options);
            expect($result['exhaustion']['kind'])->toBe($kind)
                ->and($result['groups'])->toBe([])
                ->and($result['totals'])->toBeNull();
        }
        $run = Fixtures::syntheticStream('periodic', array_fill(0, 1200, 1), 50);
        expect(DuplicationCandidate::detectCandidateClones([$run], ['maxOccurrences' => 100])['exhaustion']['kind'])
            ->toBe('maxOccurrences');
    });

    test('honors already-cancelled and mid-operation cancellation', function () {
        expect(DuplicationCandidate::measureCandidateScope(Fixtures::files(), ['isCancelled' => fn() => true])['exhaustion'])
            ->toBe(['phase' => 'input', 'kind' => 'cancelled', 'limit' => 0]);
        $full = DuplicationCandidate::measureCandidateScope(Fixtures::files(40));
        $calls = 0;
        $partial = DuplicationCandidate::measureCandidateScope(Fixtures::files(40), [
            'isCancelled' => function () use (&$calls) {
                return ++$calls > 12;
            },
        ]);
        expect($partial['exhaustion']['kind'])->toBe('cancelled')
            ->and($partial['work']['total'])->toBeLessThan($full['work']['total'])
            ->and($partial['groups'])->toBe([])
            ->and($partial['totals'])->toBeNull();
    });

    test('latches the first failure and propagates unrelated operational errors', function () {
        $work = new DuplicationWork(['maxMatchWork' => 0]);
        $original = null;
        try {
            $work->charge();
        } catch (DuplicationLimitError $error) {
            $original = $error;
        }
        expect($original)->toBeInstanceOf(DuplicationLimitError::class);
        foreach ([
            fn() => $work->charge(),
            fn() => $work->enter('finalization'),
            fn() => $work->stop('maxGroups', 0),
        ] as $operation) {
            try {
                $operation();
                throw new LogicException('Expected latched failure');
            } catch (DuplicationLimitError $error) {
                expect($error)->toBe($original);
            }
        }
        expect(fn() => DuplicationCandidate::measureCandidateScope(Fixtures::files(), [
            'isCancelled' => function () {
                throw new RuntimeException('unexpected failure');
            },
        ]))->toThrow(RuntimeException::class, 'unexpected failure');
        expect(fn() => DuplicationCandidate::detectCandidateClones([Fixtures::syntheticStream('bad', [-1])]))
            ->toThrow(RangeException::class);
    });

    test('rejects mixed source sets before claiming a duplication result', function () {
        $a = Fixtures::sourceFile('a', Fixtures::repeatedSource('a'));
        $b = new FileSyntax('b', $a->packagePath, 'test', $a->sourceFile, $a->functions, $a->lines, $a->signatureCount, $a->diagnostics, $a->namespaces, $a->symbols);
        expect(fn() => DuplicationCandidate::measureCandidateScope([$a, $b]))->toThrow(LogicException::class, 'one source set');
        expect(fn() => DuplicationCandidate::detectCandidateClones([
            Duplication::collectTokenStream($a),
            Duplication::collectTokenStream($b),
        ]))->toThrow(LogicException::class, 'one source set');
    });
});
