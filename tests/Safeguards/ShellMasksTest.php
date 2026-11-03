<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\MaskReason;
use Trellis\Safeguards\SetOptions;
use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ShellLexer;
use Trellis\Safeguards\ShellMarks;
use Trellis\Safeguards\ShellMasks;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: masks, the commands a script runs but cannot fail on (`ShellMasks`), the grammar of `set` (`SetOptions`) and the
// reason each mask is reported with (`MaskReason`). Every describe but the one of the masked view lifts the credit gate and reads the
// status model alone; the masked view of `Shell` is read with the gate on.

/** @return array<string, true> why each segment of `$line` is masked, read with `$flags` */
function maskReasons(string $line, int $flags): array
{
    $reasons = [];
    ShellMasks::of(ShellLexer::segments($line), true, null, $flags, $reasons);

    return $reasons;
}

// the YAML budget is the one of the process: a test that parses a CI file itself starts with a whole one
beforeEach(fn() => ConfigText::resetBudget());

describe('masks: what a script cannot fail on', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a || true && b and a || echo x && exit 0 mask a; a || true | b does not', function () {
        expect(Shell::recognizeChecks('vendor/bin/phpunit || true && echo done'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || echo x && exit 0'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || true || echo b'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || true | cat'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit && vendor/bin/phpcs || true && echo done'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || true && vendor/bin/phpcs'))->toBe(['lint']);
    });

    test('a command in the background and a negated command can not fail the script', function () {
        expect(Shell::recognizeChecks('vendor/bin/phpunit &'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpcs && vendor/bin/phpunit & wait'))->toBe([])
            ->and(Shell::recognizeChecks('! vendor/bin/phpunit'))->toBe([])
            ->and(Shell::recognizeChecks('! vendor/bin/phpunit && vendor/bin/phpcs'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit; vendor/bin/phpcs &'))->toBe(['test']);
    });

    test('after set +e only the last command counts, until set -e', function () {
        expect(Shell::recognizeChecks('set +e; vendor/bin/phpunit; echo done'))->toBe([])
            ->and(Shell::recognizeChecks('set +e; vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('set +e; vendor/bin/phpunit; set -e; vendor/bin/phpcs; echo'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('set +o errexit; vendor/bin/phpunit; echo done'))->toBe([])
            ->and(Shell::recognizeChecks('set -eo pipefail; vendor/bin/phpunit; echo done'))->toBe(['test']);
    });

    test('a pipe marked as run without pipefail keeps only its last command, unless the line sets pipefail or the pipe ends in cs2pr', function () {
        $none = ShellSegments::NO_PIPEFAIL;
        expect(Shell::recognizeChecks('vendor/bin/phpunit | tee log'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit | tee log' . $none))->toBe([])
            ->and(Shell::recognizeChecks('tee < in | vendor/bin/phpunit' . $none))->toBe(['test'])
            ->and(Shell::recognizeChecks('set -o pipefail; vendor/bin/phpunit | tee log' . $none))->toBe(['test'])
            ->and(Shell::recognizeChecks('set -eo pipefail; set +o pipefail; vendor/bin/phpunit | tee log' . $none))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpcs -q --report=checkstyle | cs2pr' . $none))->toBe(['lint'])
            ->and(Shell::recognizeChecks('vendor/bin/phpcs -q --report=checkstyle | ./vendor/bin/cs2pr --colorize' . $none))->toBe(['lint'])
            ->and(Shell::recognizeChecks('vendor/bin/phpcs -q --report=checkstyle | cs2pr2' . $none))->toBe([]);
    });

    test('CiCommands marks the commands of a value: pipes, set +e, and the last command only', function () {
        $none = ShellSegments::NO_PIPEFAIL;
        $ignored = ShellSegments::IGNORED;
        expect(array_column(CiCommands::logical("vendor/bin/phpunit | tee log\ncomposer lint", null, CiCommands::NO_PIPEFAIL), 'text'))->toBe(['vendor/bin/phpunit | tee log' . $none, 'composer lint'])
            ->and(array_column(CiCommands::logical("set -o pipefail\nvendor/bin/phpunit | tee log", null, CiCommands::NO_PIPEFAIL), 'text'))->toBe(['set -o pipefail', 'vendor/bin/phpunit | tee log'])
            ->and(array_column(CiCommands::logical("set +e\nvendor/bin/phpunit\nvendor/bin/phpcs"), 'text'))->toBe(['set +e', 'vendor/bin/phpunit' . $ignored, 'vendor/bin/phpcs'])
            ->and(array_column(CiCommands::logical("vendor/bin/phpunit\nvendor/bin/phpcs", null, CiCommands::LAST_ONLY), 'text'))->toBe(['vendor/bin/phpunit' . ShellMarks::NOT_LAST, 'vendor/bin/phpcs'])
            ->and(array_column(CiCommands::logical("a\nb"), 'text'))->toBe(['a', 'b']);
    });

    test('Travis, Semaphore and Jenkins sh have no pipefail; GitHub shell: sh and no shell (bash -e) neither; shell: bash has', function () {
        $pipe = 'vendor/bin/phpunit | tee log';
        $travis = Entries::of('Travis CI', "script:\n  - {$pipe}\n  - set -o pipefail; {$pipe}\n");
        $semaphore = CiConfigs::parseYamlFile('.semaphore/semaphore.yml', 'Semaphore', "version: v1.0\nblocks:\n  - task:\n      jobs:\n        - commands:\n            - {$pipe}\n", refuse: false)['entry'];
        $github = static fn(string $shell): array => Entries::of('GitHub Actions', "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - run: {$pipe}\n{$shell}");
        $jenkins = CiConfigs::jenkinsSteps("pipeline {\n agent any\n stages { stage('a') { steps {\n sh '{$pipe}'\n } } }\n}\n");
        $kinds = static fn(array $commands): array => array_map(static fn(string $text): array => Shell::recognizeChecks($text), array_column($commands, 'text'));
        expect($kinds($travis['commands']))->toBe([[], ['test']])
            ->and($kinds($semaphore['commands']))->toBe([[]])
            ->and($kinds($github("        shell: sh\n")['commands']))->toBe([[]])
            ->and($kinds($github("        shell: bash\n")['commands']))->toBe([['test']])
            ->and($kinds($github('')['commands']))->toBe([[]])
            ->and($kinds($jenkins['commands']))->toBe([[]]);
    });
});

describe('the masked view of Shell: the checks a command runs where it cannot fail', function () {
    test('Shell exposes the masked check kinds next to the gating ones', function () {
        expect(Shell::recognizeMaskedChecks('vendor/bin/phpunit || true'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || true'))->toBe([])
            ->and(Shell::recognizeMaskedChecks('vendor/bin/phpunit'))->toBe([])
            ->and(Shell::recognizeMaskedChecks('vendor/bin/phpunit && vendor/bin/phpcs || true'))->toBe(['test', 'lint'])
            ->and(Shell::recognizeMaskedChecks('vendor/bin/phpstan analyse | tee x.log || exit 0'))->toBe(['typecheck'])
            ->and(Shell::recognizeMaskedChecks('sh -c "vendor/bin/pest || true"'))->toBe(['test'])
            ->and(Shell::recognizeMaskedChecks('bash -c "vendor/bin/pest" || true'))->toBe(['test'])
            ->and(Shell::recognizeMaskedChecks('su -c "vendor/bin/pest"'))->toBe([])
            ->and(Shell::recognizeMaskedChecks('a; vendor/bin/phpunit || true; vendor/bin/phpcs'))->toBe(['test'])
            ->and(Shell::recognizeChecks('a; vendor/bin/phpunit || true; vendor/bin/phpcs'))->toBe(['lint']);
    });

    test('the view is restored after underMask, also when it throws', function () {
        try {
            Shell::underMask(static function (): never {
                throw new RuntimeException('x');
            });
        } catch (RuntimeException) {
        }
        expect(Shell::recognizeChecks('vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::underMask(static fn(): array => Shell::recognizeChecks('vendor/bin/phpunit')))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit'))->toBe(['test']);
    });
});

describe('the grammar of set', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('errexit and pipefail, in any order of -letters, +letters, -o name and +o name', function () {
        $cases = [
            ['set -e', 'errexit', true], ['set +e', 'errexit', false], ['set -euo pipefail', 'errexit', true], ['set -euo pipefail', 'pipefail', true],
            ['set -euxo pipefail', 'pipefail', true], ['set -eo pipefail', 'errexit', true], ['set -e -o pipefail', 'pipefail', true],
            ['set -e -o pipefail', 'errexit', true], ['set -o errexit -o pipefail', 'errexit', true], ['set -o errexit -o pipefail', 'pipefail', true],
            ['set -o pipefail -e', 'errexit', true], ['set -o pipefail -e', 'pipefail', true], ['set +o pipefail', 'pipefail', false],
            ['set +o errexit', 'errexit', false], ['set +eo pipefail', 'errexit', false], ['set +eo pipefail', 'pipefail', false],
            ['set -e +e', 'errexit', false], ['set +e -e', 'errexit', true], ['set -o pipefail +o pipefail', 'pipefail', false],
            ['set -o pipefail', 'errexit', null], ['set -e', 'pipefail', null], ['set -u', 'errexit', null], ['set -x', 'pipefail', null],
            ['set -o', 'pipefail', null], ['set -- a b', 'errexit', null], ['set -- -e', 'errexit', null], ['set +e  # comment', 'errexit', false],
            ['echo set -e', 'errexit', null], ['a && set +e', 'errexit', false], ['set -e; set +e', 'errexit', false],
            ['set -e; phpunit', 'errexit', true], ['setx -e', 'errexit', null], ['set', 'errexit', null],
        ];
        foreach ($cases as [$text, $option, $expected]) {
            expect(ShellMasks::option($text, $option))->toBe($expected, "{$text} / {$option}");
        }
    });

    test('a set of the value turns the options for the commands after it, in every form', function () {
        expect(Steps::gates("set -o pipefail\nphpunit | tee log", CiCommands::NO_PIPEFAIL, 'phpunit'))->toBeTrue()
            ->and(Steps::gates("set -euo pipefail\nphpunit | tee log", CiCommands::NO_PIPEFAIL, 'phpunit'))->toBeTrue()
            ->and(Steps::gates("set -e -o pipefail\nphpunit | tee log", CiCommands::NO_PIPEFAIL, 'phpunit'))->toBeTrue()
            ->and(Steps::gates("set -eo pipefail\nset +o pipefail\nphpunit | tee log", 0, 'phpunit'))->toBeFalse()
            ->and(Steps::gates("set +o errexit\nphpunit\necho x", 0, 'phpunit'))->toBeFalse()
            ->and(Steps::gates("set +e -o pipefail\nphpunit\necho x", 0, 'phpunit'))->toBeFalse()
            ->and(Steps::gates("set +e\nset -e\nphpunit\necho x", 0, 'phpunit'))->toBeTrue();
    });
});

describe('set turns an option on only at the top level, off anywhere', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('SetOptions: the effect of each set segment of a line', function () {
        $effects = static fn(string $line, bool $nested = false): array => array_values(SetOptions::effects(ShellLexer::segments($line), $nested));
        expect($effects('set -e'))->toBe([['pipefail' => null, 'errexit' => true]])
            ->and($effects('set -e', true))->toBe([['pipefail' => null, 'errexit' => null]])
            ->and($effects('set +e', true))->toBe([['pipefail' => null, 'errexit' => false]])
            ->and($effects('( set -o pipefail )'))->toBe([['pipefail' => null, 'errexit' => null]])
            ->and($effects('a && set -e'))->toBe([['pipefail' => null, 'errexit' => null]])
            ->and($effects('a && set +e'))->toBe([['pipefail' => null, 'errexit' => false]])
            ->and($effects('set -e | cat'))->toBe([['pipefail' => null, 'errexit' => null]])
            ->and($effects('set -e; set +o pipefail'))->toBe([['pipefail' => null, 'errexit' => true], ['pipefail' => false, 'errexit' => null]])
            ->and($effects('if x; then set -e; fi'))->toBe([['pipefail' => null, 'errexit' => null]])
            ->and(SetOptions::option('set -eo pipefail', 'pipefail'))->toBeTrue()
            ->and(SetOptions::option('echo set -e', 'errexit'))->toBeNull();
    });

    test('a set at the top level counts, before the command it protects', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("set -o pipefail\n{$c} | tee log"))->toBeTrue()
            ->and(Steps::wiredIn("set -eo pipefail\n{$c} | tee log"))->toBeTrue()
            ->and(Steps::wiredIn("set -o pipefail && true\n{$c} | tee log"))->toBeTrue()
            ->and(Steps::wiredIn("set -o pipefail; true\n{$c} | tee log"))->toBeTrue()
            ->and(Steps::wiredIn("{$c} | tee log\nset -o pipefail"))->toBeFalse()
            ->and(Steps::wiredIn("set -e\n{$c}\necho done", 'travis'))->toBeTrue()
            ->and(Steps::wiredIn("{$c}\nset -e\necho done", 'travis'))->toBeFalse();
    });

    test('a set that turns pipefail or errexit on inside a group, a function, a branch, a pipeline or behind && does not count', function () {
        $c = Steps::CHECK;
        foreach ([
            "( set -o pipefail; echo x )\n{$c} | tee log", "setup() { set -o pipefail; }\n{$c} | tee log", "case x in x) set -o pipefail;; esac\n{$c} | tee log",
            "set -o pipefail | cat\n{$c} | tee log", "set -o pipefail &\n{$c} | tee log", "{ set -o pipefail; } | cat\n{$c} | tee log",
            "true && set -o pipefail\n{$c} | tee log", "if true; then set -o pipefail; fi\n{$c} | tee log", "{ set -o pipefail; }\n{$c} | tee log",
            "for i in 1; do set -o pipefail; done\n{$c} | tee log",
        ] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script);
        }
        foreach (["( set -e; echo setup )\n{$c}\necho done", "true || ( echo x; set -e )\n{$c}\necho done", "strict() { set -e; }\n{$c}\necho done"] as $script) {
            expect(Steps::wiredIn($script, 'travis'))->toBeFalse($script);
        }
    });

    test('a set that turns an option off counts wherever it is written', function () {
        $c = Steps::CHECK;
        foreach (["( set +e )\n{$c}\necho done", "true && set +e\n{$c}\necho done", "if true; then set +e; fi\n{$c}\necho done", "f2() { set +e; }\nf2\n{$c}\necho done", "case x in x) set +e;; esac\n{$c}\necho done", "set +e | cat\n{$c}\necho done"] as $script) {
            expect(Steps::wiredIn($script))->toBeFalse($script);
        }
        expect(Steps::wiredIn("( set +o pipefail )\n{$c} | tee log", 'bash'))->toBeFalse();
    });

    test('a `set +e` inside a line turns errexit off for the rest of the script, so the last statement of the line is lost too', function () {
        $c = Steps::CHECK;
        expect(Steps::wiredIn("set +e; {$c}\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("echo x; set +e; {$c}\necho done"))->toBeFalse()
            ->and(Steps::wiredIn("set +e; {$c}"))->toBeTrue()
            ->and(Steps::wiredIn("{$c}; set +e\necho done"))->toBeTrue()
            ->and(Steps::wiredIn("set +e; {$c} || exit 1\necho done"))->toBeTrue()
            ->and(Steps::wiredIn("set +e; set -e; {$c}\necho done"))->toBeTrue();
    });
});

describe('every mask has its own reason', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('the reasons of a command, from its marks and its segments', function () {
        $set = CiCommands::logical("set +e\nphpunit\necho x", null, 0)[1]['text'];
        $last = CiCommands::logical("phpunit\necho x", null, CiCommands::LAST_ONLY)[0]['text'];
        expect(MaskReason::reasons($set))->toBe(['ignored'])
            ->and(MaskReason::reasons($last))->toBe(['notlast'])
            ->and(MaskReason::reasons('a | b' . ShellMarks::NO_PIPEFAIL))->toBe(['pipe'])
            ->and(MaskReason::reasons('a | b || true'))->toBe(['noop'])
            ->and(MaskReason::reasons('a & b'))->toBe(['background'])
            ->and(MaskReason::reasons('phpunit'))->toBe([])
            ->and(MaskReason::phrase('phpunit'))->toBe('where its failure is discarded');
    });

    test('an explicit exit is no reason for a mask in a list, and a missing one is', function () {
        $check = Steps::CHECK;
        expect(maskReasons("{$check} || exit 1", ShellMarks::FLAG_MID))->toBe([])
            ->and(maskReasons("{ {$check}; } || exit 1", ShellMarks::FLAG_MID))->toBe([])
            ->and(maskReasons("{$check} || cleanup", ShellMarks::FLAG_MID))->toBe(['andor' => true])
            ->and(maskReasons("{ {$check}; } && echo ok", ShellMarks::FLAG_MID))->toBe(['andor' => true]);
    });

    test('a list whose failure branch only prints says so, not "a masking `|| true`"', function () {
        $audit = fn(string $line): string => MaskReason::phrase(CiCommands::logical($line, null, CiCommands::NO_PIPEFAIL)[0]['text']);
        expect($audit('composer audit && echo ok || echo warn'))->toContain('`check && … || echo …` list')
            ->and($audit('composer audit && echo ok || echo warn'))->not->toContain('masking')
            ->and($audit('composer audit || echo warn'))->toContain('only prints')
            ->and($audit('composer audit || true'))->toContain('masking `|| true`')
            ->and($audit('true || composer audit'))->toContain('never runs');
    });

    test('the reason says the function, not a masking `|| true`', function () {
        $marked = CiCommands::logical("f() { vendor/bin/phpstan analyse; }\nf || true", null, CiCommands::NO_PIPEFAIL);
        expect(MaskReason::phrase($marked[0]['text']))->toContain('body of a function')
            ->and(MaskReason::phrase($marked[0]['text']))->not->toContain('masking `|| true`');
    });

    test('the reason of a line after an unreachable one says that it never runs', function () {
        $logical = CiCommands::logical("exit 0\n" . Steps::CHECK, null, 0);
        expect(MaskReason::phrase($logical[1]['text']))->toContain('never runs');
    });
});

describe('the notes of a result say why its checks do not gate', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    // the note of `test-script` for a workflow of one step
    $reason = static fn(string $script, ?string $shell = null): string => Levels::result(['.github/workflows/ci.yml' => Steps::workflow($script, $shell)], 'test-script')['notes'] ?? '';

    test('set +e, the last command only, a pipe without pipefail, the background, a negation, and || true', function () use ($reason) {
        $set = $reason("set +e\nvendor/bin/phpunit\necho done");
        $last = $reason("vendor/bin/phpunit\nWrite-Output done", 'pwsh');
        $pipe = $reason('vendor/bin/phpunit | tee log');
        $background = $reason('vendor/bin/phpunit &');
        $negated = $reason('! vendor/bin/phpunit');
        $true = $reason('vendor/bin/phpunit || true');
        expect($set)->toContain('after `set +e`')->not->toContain('masking')
            ->and($last)->toContain('before the last command of a step whose shell goes on after a failure')->not->toContain('masking')
            ->and($pipe)->toContain('in a pipe without `pipefail`')->not->toContain('masking')
            ->and($background)->toContain('in the background')->not->toContain('masking')
            ->and($negated)->toContain('negated by `!`')->not->toContain('masking')
            ->and($true)->toContain('behind a masking `|| true`')
            ->and($reason("set +e\nvendor/bin/phpunit | tee log\nvendor/bin/phpcs"))->toContain('after `set +e`');
    });

    test('the ci-pipeline note says the same, and names non-gating steps only when there are some', function () {
        $note = Levels::result(['.github/workflows/ci.yml' => Steps::workflow("set +e\nvendor/bin/phpunit\necho done")], 'ci-pipeline')['notes'];
        expect($note)->toContain('its checks run after `set +e`')->not->toContain('masking')->not->toContain('non-gating steps');
        $nonGating = ['.github/workflows/ci.yml' => "on: push\njobs:\n  t:\n    continue-on-error: true\n    steps:\n      - run: vendor/bin/phpunit\n"];
        expect(Levels::result($nonGating, 'ci-pipeline')['notes'])->toContain('its checks run in non-gating steps, so they do not gate')->not->toContain('masking');
    });

    test('the note for the background says a wait is not followed', function () {
        $result = Levels::result(['.github/workflows/ci.yml' => Steps::workflow("vendor/bin/phpstan analyse &\nwait \$!")], 'typecheck-script');
        expect($result['evidence'])->toBe('configured')->and($result['notes'])->toContain('a later `wait $!` that would return its status is not followed');
    });
});
