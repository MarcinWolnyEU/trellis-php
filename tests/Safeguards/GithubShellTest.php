<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiCollector;
use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\GithubWalker;
use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ShellModes;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Safeguards\Support\Steps;

// The shell a GitHub step runs in, and what it does to the commands of the step: the template of `shell:` and its flags, the
// words of a shell line (quotes, env), an interpreter that is not a shell, a `shell:` or a `runs-on` that is an expression,
// and the `working-directory`.
// No upstream test: GithubWalker and ShellModes have no upstream file.

/**
 * The gating candidates of the first command of a GitHub workflow, read with the rule for a workflow GitHub refuses.
 *
 * @return list<string>
 */
function githubFirstCandidates(string $yaml): array
{
    $entry = CiConfigs::parseYamlFile('ci.yml', CiConfigs::GITHUB, $yaml)['entry'];

    return ShellSegments::candidates(array_column($entry['commands'], 'text')[0] ?? '');
}

describe('the shell of a step is read from its template, by the rules of the shell', function () {
    test('skips a run whose shell is not a POSIX or Windows shell, the step winning over the job over the workflow', function () {
        $yaml = implode("\n", [
            'defaults:',
            '  run:',
            '    shell: python',
            'jobs:',
            '  a:',
            '    steps:',
            '      - run: print("workflow python")',
            '      - run: vendor/bin/phpunit',
            '        shell: bash',
            '      - run: print("step node")',
            '        shell: node {0}',
            '  b:',
            '    defaults:',
            '      run:',
            '        shell: pwsh',
            '    steps:',
            '      - run: vendor/bin/phpcs',
            '      - run: print("step ruby")',
            '        shell: ruby {0}',
            '      - run: vendor/bin/psalm',
            '        shell: bash -e {0}',
            '      - run: vendor/bin/phan',
            '        shell: cmd',
            '      - run: perl -e 1',
            '        shell: perl {0}',
        ]);
        expect(array_column(Entries::github($yaml)['commands'], 'text'))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs', 'vendor/bin/psalm', 'vendor/bin/phan']);
    });

    test('rejects only known non-shells, so a shell expression still runs as shell', function () {
        $entry = Entries::github(implode("\n", [
            'jobs:',
            '  a:',
            '    steps:',
            '      - run: vendor/bin/phpunit',
            '        shell: ${{ matrix.shell }}',
            '      - run: vendor/bin/pest',
            '        shell: zsh {0}',
            '      - run: print(1)',
            '        shell: python3 {0}',
            '      - run: vendor/bin/phpcs',
            '        shell: ${{ inputs.shell }} {0}',
        ]));
        expect(array_column($entry['commands'], 'text'))->toBe(['vendor/bin/phpunit', 'vendor/bin/pest', 'vendor/bin/phpcs']);
    });

    test('a template that runs nothing, or that the reading does not verify, is not credited', function () {
        foreach (['bash -n {0}', 'bash -en {0}', 'bash -e -o noexec {0}', 'bash -eo noexec {0}', 'bash -s {0}', 'bash -et {0}', 'bash -ec {0}', 'bash -c "true {0}"', 'bash -ei {0}', 'bash -er {0}', 'bash +e {0}',
            'bash -e +e {0}', 'bash -e -- {0}', 'bash -e - {0}', 'bash -e --noprofile {0}', 'bash --posix -e {0}', 'bash --rcfile x -e {0}', 'bash -O extglob -e {0}', 'bash -ev {0}', 'bash -e {0} x', 'bash {0} -e',
            'bash -e', 'bash -e {1}', 'Bash', '/bin/bash', 'sh --noprofile -e {0}', 'sh -noprofile -e {0}', 'sh -n {0}', 'dash -en {0}', 'env -i bash -e {0}', 'env SHELLOPTS=noexec bash -e {0}',
            'env BASH_ENV=x bash -e {0}', 'env PATH=/x bash -e {0}', 'bash -e ${{ matrix.flags }} {0}', 'bash -eo pipefail -o noexec {0}', 'bash -o {0}', 'bash -eoo errexit pipefail {0}'] as $shell) {
            expect(Levels::ofGithubStep('%C', '        shell: ' . json_encode($shell) . "\n"))->toBe('configured', $shell)
                ->and(Levels::ofGithubStep('%C', '', "    defaults:\n      run:\n        shell: " . json_encode($shell) . "\n"))->toBe('configured', "job {$shell}")
                ->and(Levels::ofGithubStep('%C', '', '', "defaults:\n  run:\n    shell: " . json_encode($shell) . "\n"))->toBe('configured', "workflow {$shell}");
        }
    });

    test('a long option with one dash is the long option, not letters: -noprofile has no errexit', function () {
        $after = "%C\necho done";
        expect(Levels::ofGithubStep($after, "        shell: bash -noprofile -norc {0}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep($after, "        shell: bash --noprofile --norc {0}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep($after, "        shell: bash -E {0}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep($after, "        shell: bash -login {0}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep($after, "        shell: bash -noprofile -norc -e {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash -noprofile --norc -eo pipefail {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash -Ee {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash --login -eo pipefail {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash -l -eo pipefail {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash -el {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash -euxo pipefail {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash -eu -o pipefail {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: /usr/bin/env bash -e {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: env FOO=1 bash -e {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: sh -e {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: sh -eu -o errexit {0}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: bash\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep($after, "        shell: sh\n"))->toBe('structurally-wired');
    });

    test('marks a shell line unverified outside the forms that were run, and reads its name in any case', function () {
        $unverified = static fn(string $shell, bool $github = true): bool => (ShellModes::of($shell, $github)[0] & CiCommands::UNVERIFIED) !== 0;
        expect($unverified('bash -n {0}'))->toBeTrue()
            ->and($unverified('bash -e {0}'))->toBeFalse()
            ->and($unverified('bash'))->toBeFalse()
            ->and($unverified('bash --noprofile --norc -eo pipefail {0}'))->toBeFalse()
            ->and($unverified('/bin/bash -eo pipefail', false))->toBeFalse()
            ->and($unverified('/bin/bash --login -eo pipefail', false))->toBeFalse()
            ->and($unverified('/bin/bash', false))->toBeFalse()
            ->and($unverified('/bin/sh', false))->toBeFalse()
            ->and($unverified('/bin/bash -n', false))->toBeTrue()
            ->and($unverified('/bin/bash -eo noexec', false))->toBeTrue()
            ->and($unverified('/bin/sh --login', false))->toBeTrue()
            ->and(ShellModes::of('bash -E {0}', true)[0] & CiCommands::NO_ERREXIT)->toBe(CiCommands::NO_ERREXIT)
            ->and(ShellModes::of('bash -noprofile {0}', true)[0] & CiCommands::NO_ERREXIT)->toBe(CiCommands::NO_ERREXIT)
            ->and(ShellModes::of('BASH -e {0}', true))->toBe([CiCommands::NO_PIPEFAIL, null])
            ->and(ShellModes::of('pwsh', true))->toBe([CiCommands::LAST_ONLY | CiCommands::POWERSHELL, null])
            ->and(ShellModes::of('Python {0}', true)[1])->toContain('`shell: python`');
    });
});

describe('the working-directory of a step', function () {
    test('a directory of the checkout is a cd before the script: a test of a path is no guard after it, a test of a variable still is', function () {
        foreach (['app', './app', 'src/Foo', '"app"', '.'] as $directory) {
            $step = "        working-directory: {$directory}\n";
            expect(Levels::ofGithubStep(Steps::PATH_GUARDED, $step))->toBe('configured', $directory)
                ->and(Levels::ofGithubStep("cd src && %C\necho done", $step))->toBe('configured', $directory)
                ->and(Levels::ofGithubStep(Steps::NAME_GUARDED, $step))->toBe('structurally-wired', $directory)
                ->and(Levels::ofGithubStep('%C', $step))->toBe('structurally-wired', $directory);
        }
    });

    test('any other directory takes every guard away: the check is looked for in a place the reading does not follow', function () {
        foreach (['/tmp', '..', '../other', 'app/..', '~/app', '${{ matrix.dir }}', '${{ github.workspace }}/app', 'a b', '$HOME'] as $directory) {
            $step = "        working-directory: {$directory}\n";
            expect(Levels::ofGithubStep(Steps::PATH_GUARDED, $step))->toBe('configured', $directory)
                ->and(Levels::ofGithubStep(Steps::NAME_GUARDED, $step))->toBe('configured', $directory)
                ->and(Levels::ofGithubStep("if [ -n \"\$SKIP\" ]; then\n  %C\nfi", $step))->toBe('configured', $directory)
                ->and(Levels::ofGithubStep('%C', $step))->toBe('structurally-wired', $directory);
        }
    });

    test('reads the directory of the step, then of the job, then of the workflow', function () {
        $job = "    defaults:\n      run:\n        working-directory: /tmp\n";
        $top = "defaults:\n  run:\n    working-directory: ..\n";
        expect(Levels::ofGithubStep(Steps::NAME_GUARDED, '', $job))->toBe('configured')
            ->and(Levels::ofGithubStep(Steps::NAME_GUARDED, '', '', $top))->toBe('configured')
            ->and(Levels::ofGithubStep(Steps::NAME_GUARDED, "        working-directory: app\n", $job, $top))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep(Steps::PATH_GUARDED, "        working-directory: app\n", $job, $top))->toBe('configured')
            ->and(Levels::ofGithubStep(Steps::PATH_GUARDED))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep(Steps::NAME_GUARDED))->toBe('structurally-wired');
    });
});

// The status model by itself, without the credit grammar in front of it: which commands of a script can fail the step in the shell the
// step runs in. The grammar then narrows what is credited; the two describes above read with it, as an inspection does.
describe('the status model alone: the commands that can fail a step, by its shell', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });
    afterEach(fn() => CreditGrammar::lift(false));

    describe('a shell template', function () {
        $two = "vendor/bin/phpstan analyse\nvendor/bin/phpunit";
        $reads = function (string $shell, string $script, string $needle): ?bool {
            $entry = Entries::of('GitHub Actions', Steps::workflow($script, $shell));
            foreach ($entry['commands'] as $command) {
                foreach (ShellSegments::candidates($command['text']) as $candidate) {
                    if (str_contains($candidate, $needle)) {
                        return true;
                    }
                }
            }

            return false;
        };

        test('the flags decide errexit and pipefail', function () use ($two, $reads) {
            $templates = [
                ['bash {0}', 'phpstan', false], ['bash {0}', 'phpunit', true], ['bash -e {0}', 'phpstan', true],
                ['bash -eo pipefail {0}', 'phpstan', true], ['bash --noprofile --norc -eo pipefail {0}', 'phpstan', true],
                ['sh {0}', 'phpstan', false], ['sh -e {0}', 'phpstan', true], ['/bin/bash -e -o pipefail {0}', 'phpstan', true],
                ['pwsh', 'phpstan', false], ['powershell', 'phpstan', false], ['cmd', 'phpstan', false], ['pwsh -command "& \'{0}\'"', 'phpstan', false],
                ['bash', 'phpstan', true], ['sh', 'phpstan', true], ['${{ matrix.shell }}', 'phpstan', false], ['${{ inputs.shell }}', 'phpstan', false],
            ];
            foreach ($templates as [$shell, $needle, $expected]) {
                expect($reads($shell, $two, $needle))->toBe($expected, $shell);
            }
        });

        test('pipefail: bash -e {0} masks the pipe, -o pipefail keeps it', function () use ($reads) {
            expect($reads('bash -e {0}', 'vendor/bin/phpunit | tee log', 'phpunit'))->toBeFalse()
                ->and($reads('bash -eo pipefail {0}', 'vendor/bin/phpunit | tee log', 'phpunit'))->toBeTrue()
                ->and($reads('bash {0}', 'set -eo pipefail' . "\n" . 'vendor/bin/phpunit | tee log', 'phpunit'))->toBeTrue()
                ->and($reads('bash', 'vendor/bin/phpunit | tee log', 'phpunit'))->toBeTrue()
                ->and($reads('sh', 'vendor/bin/phpunit | tee log', 'phpunit'))->toBeFalse();
        });

        test('a step that names no shell runs in the default shell of its job, then of its workflow', function () {
            $first = static function (string $top, string $job): array {
                $entry = Entries::of('GitHub Actions', "on: push\n{$top}jobs:\n  t:\n{$job}    steps:\n      - run: |\n          vendor/bin/phpstan analyse | tee log\n          vendor/bin/phpunit\n");

                return ShellSegments::candidates(array_column($entry['commands'], 'text')[0]);
            };
            $workflow = static fn(string $shell): string => "defaults:\n  run:\n    shell: {$shell}\n";
            $job = static fn(string $shell): string => "    defaults:\n      run:\n        shell: {$shell}\n";
            // a pipe loses its status under `sh` and under the shell of a step that names none, and keeps it under `bash` (pipefail)
            expect($first($workflow('sh'), ''))->toBe([])
                ->and($first('', ''))->toBe([])
                ->and($first($workflow('bash'), ''))->not->toBe([])
                ->and($first('', $job('bash')))->not->toBe([])
                ->and($first($workflow('sh'), $job('bash')))->not->toBe([]);
        });

        // (the bat and sh steps of a Jenkinsfile are in JenkinsStepsTest)
        test('multi-line pwsh and cmd runs exit with the last command; a Windows runner defaults to pwsh', function () {
            $run = static fn(string $head, string $shell): array => Entries::of('GitHub Actions', "on: push\njobs:\n  a:\n{$head}    steps:\n      - run: |\n          vendor/bin/phpunit\n          vendor/bin/phpcs\n{$shell}");
            $kinds = static fn(array $entry): array => array_map(static fn(string $text): array => Shell::recognizeChecks($text), array_column($entry['commands'], 'text'));
            expect($kinds($run("    runs-on: windows-latest\n", '')))->toBe([[], ['lint']])
                ->and($kinds($run("    runs-on: ubuntu-latest\n", "        shell: pwsh\n")))->toBe([[], ['lint']])
                ->and($kinds($run("    runs-on: ubuntu-latest\n", "        shell: cmd\n")))->toBe([[], ['lint']])
                ->and($kinds($run("    runs-on: [self-hosted, windows]\n", '')))->toBe([[], ['lint']])
                ->and($kinds($run("    runs-on: ubuntu-latest\n", '')))->toBe([['test'], ['lint']]);
        });
    });

    describe('the name of a shell is read the way a shell reads it: quotes, env and its assignments', function () {
        test('quotes around the name and the flags are removed before they are read', function () {
            expect(ShellModes::of("'bash' -e {0}", true))->toBe([CiCommands::NO_PIPEFAIL, null])
                ->and(ShellModes::of('"bash" -eo pipefail {0}', true))->toBe([0, null])
                ->and(ShellModes::of("'bash' {0}", true))->toBe([CiCommands::NO_ERREXIT | CiCommands::NO_PIPEFAIL, null])
                ->and(ShellModes::of("'sh' -e {0}", true)[0])->toBe(CiCommands::NO_PIPEFAIL | CiCommands::POSIX_SH)
                ->and(ShellModes::of('"pwsh" -command "& \'{0}\'"', true)[0])->toBe(CiCommands::LAST_ONLY | CiCommands::POWERSHELL)
                ->and(ShellModes::of("'python' {0}", true)[1])->toContain('which is not a shell')
                ->and(ShellModes::of('"/usr/bin/env" bash {0}', true))->toBe([CiCommands::NO_ERREXIT | CiCommands::NO_PIPEFAIL, null]);
        });

        test('a quoted shell is read in a workflow: its flags decide what is credited', function () {
            $level = static fn(string $script, string $shell): string => Levels::of(['composer.json' => F::manifest(['stan' => 'phpstan analyse']), '.github/workflows/ci.yml' => Steps::workflow($script, $shell)]);
            expect($level('vendor/bin/phpstan analyse', '"\'bash\' -e {0}"'))->toBe('structurally-wired')
                ->and($level("vendor/bin/phpstan analyse\nvendor/bin/phpunit", '"\'bash\' {0}"'))->toBe('configured');
        });

        test('env and its assignments are skipped before the shell is read', function () {
            $bashE = CiCommands::NO_PIPEFAIL;
            $bare = CiCommands::NO_ERREXIT | CiCommands::NO_PIPEFAIL;
            expect(ShellModes::of('env bash -e {0}', true)[0])->toBe($bashE)
                ->and(ShellModes::of('/usr/bin/env bash -e {0}', true)[0])->toBe($bashE)
                ->and(ShellModes::of('env FOO=1 BAR="a b" bash {0}', true)[0])->toBe($bare)
                ->and(ShellModes::of("'/usr/bin/env' 'bash' -e {0}", true)[0])->toBe($bashE)
                ->and(ShellModes::of('env python3 {0}', true)[1])->toContain('which is not a shell')
                ->and(ShellModes::of('env', true)[1])->not->toBeNull();
        });

        test('an option of env is outside the verified forms of a shell line, and only the first 1,024 bytes of the line are read', function () {
            expect(ShellModes::of('env -i bash -eo pipefail {0}', true))->toBe([CiCommands::UNVERIFIED, null])
                ->and(ShellModes::of('env --ignore-environment bash -e {0}', true))->toBe([CiCommands::NO_PIPEFAIL | CiCommands::UNVERIFIED, null])
                ->and(ShellModes::of('bash' . str_repeat(' ', 1100) . '-e {0}', true)[0])->toBe(0)
                ->and(ShellModes::of('bash -e' . str_repeat(' ', 100) . ' {0}', true)[0])->toBe(CiCommands::NO_PIPEFAIL);
        });
    });

    describe('an interpreter that is not a shell', function () {
        test('leaves no command of the step, gating or not, and one external that says why', function () {
            foreach (['python {0}', 'python', 'node {0}', 'ruby {0}', 'perl {0}', 'deno run {0}'] as $shell) {
                $entry = Entries::of('GitHub Actions', Steps::workflow("phpunit = 1\nvendor/bin/phpunit", $shell));
                $word = explode(' ', $shell)[0];
                expect(Entries::gating($entry))->toBe([], $shell)
                    ->and(Entries::nonGating($entry))->toBe([], $shell)
                    ->and($entry['externals'])->toBe([CiCollector::NOT_READ . "a step with `shell: {$word}`, which is not a shell, was not read as commands"], $shell);
            }
        });

        test('leaves the checks of the step absent, with the one note on ci-pipeline', function () {
            $results = Levels::results(['.github/workflows/ci.yml' => Steps::workflow("phpunit = 1\nprint(psalm)", 'python')]);
            $note = $results['ci-pipeline']['notes'];
            expect($results['test-script']['evidence'])->toBe('absent')
                ->and($results['typecheck-script']['evidence'])->toBe('absent')
                ->and($note)->toContain('.github/workflows/ci.yml: a step with `shell: python`, which is not a shell, was not read as commands')
                ->and($note)->not->toContain('is not followed');
        });
    });

    describe('a shell: that is an expression', function () {
        $run = static function (string $shell, string $script, string $matrix = ''): array {
            $body = implode("\n", array_map(static fn(string $line): string => '          ' . $line, explode("\n", $script)));

            return Entries::of('GitHub Actions', "on: push\njobs:\n  t:\n" . ($matrix === '' ? '' : "    strategy:\n      matrix:\n{$matrix}") . "    steps:\n      - shell: {$shell}\n        run: |\n{$body}\n");
        };
        $first = static fn(array $entry): array => ShellSegments::candidates(array_column($entry['commands'], 'text')[0] ?? '');

        test('a matrix of literal shells reads the most permissive shell leg, non-shell legs not counting', function () use ($run, $first) {
            $two = "vendor/bin/phpstan analyse\nvendor/bin/phpunit";
            $expr = '${{ matrix.shell }}';
            expect($first($run($expr, $two, "        shell: [pwsh, bash]\n")))->not->toBe([])
                ->and($first($run($expr, $two, "        shell: [pwsh, 'bash {0}']\n")))->toBe([])
                ->and($first($run($expr, $two, "        shell: [python, 'bash -e {0}']\n")))->not->toBe([])
                ->and($first($run($expr, $two, "        os: [a]\n        include:\n          - shell: bash\n")))->not->toBe([])
                ->and($first($run($expr, $two, '        shell: [\'${{ inputs.s }}\', pwsh]' . "\n")))->toBe([])
                ->and($first($run($expr, 'vendor/bin/phpunit | tee log', "        shell: [sh, 'bash -e {0}']\n")))->toBe([])
                ->and($first($run($expr, 'vendor/bin/phpunit | tee log', "        shell: [sh, bash]\n")))->not->toBe([]);
        });

        test('a matrix whose legs are all not shells is not read', function () use ($run) {
            $entry = $run('${{ matrix.shell }}', 'vendor/bin/phpunit', "        shell: [python, 'node {0}']\n");
            expect($entry['commands'])->toBe([])
                ->and($entry['externals'])->toBe([CiCollector::NOT_READ . 'a step with `shell: python`, which is not a shell, was not read as commands']);
        });

        test('any other expression is the last command only, with no pipefail, and an exit form bash and PowerShell share still counts', function () use ($run, $first) {
            $two = "vendor/bin/phpstan analyse\nvendor/bin/phpunit";
            foreach (['${{ inputs.shell }}', '${{ matrix.shell }}', '${{ matrix.shell }} {0}', '${{ matrix.missing }}', '${{ env.S }}'] as $shell) {
                expect($first($run($shell, $two, "        shell: [bash]\n")) === [])->toBe($shell !== '${{ matrix.shell }}', $shell);
                expect($first($run($shell, $two)))->toBe([], $shell);
                expect($first($run($shell, 'vendor/bin/phpunit | tee log')))->toBe([], $shell);
                expect($first($run($shell, "vendor/bin/phpstan analyse || exit 1\necho done")))->not->toBe([], $shell);
                expect($first($run($shell, "vendor/bin/phpstan analyse\nexit \$?\necho done")))->toBe([], $shell);
                expect($first($run($shell, "set -e\nvendor/bin/phpstan analyse\necho done")))->toBe([], $shell);
            }
        });

        test('a matrix shell is resolved once per job: its legs are charged once whatever the number of steps', function () {
            $workflow = static function (int $steps, bool $matrix): array {
                $run = '';
                for ($i = 0; $i < $steps; $i++) {
                    $run .= '      - run: echo ' . $i . "\n        shell: " . ($matrix ? '${{ matrix.sh }}' : 'bash') . "\n";
                }

                return Yaml::parse("on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    strategy:\n      matrix:\n        sh: [bash, sh]\n    steps:\n{$run}");
            };
            $nodes = static function (int $steps, bool $matrix) use ($workflow): int {
                $budget = new CiBudget();
                GithubWalker::walk($workflow($steps, $matrix), $budget);

                return $budget->spent()['nodes'];
            };
            expect($nodes(40, true) - $nodes(40, false))->toBe($nodes(4, true) - $nodes(4, false));
        });
    });

    describe('runs-on that is an expression', function () {
        $first = static fn(string $runsOn, string $matrix = ''): array => githubFirstCandidates(Steps::workflow("vendor/bin/phpstan analyse\nvendor/bin/phpunit", null, $runsOn, $matrix));

        test('a matrix of literal runners takes the most permissive leg: all Windows is PowerShell, one other runner is bash -e', function () use ($first) {
            $matrixOf = static fn(string $values): string => "        os: [{$values}]\n";
            expect($first('${{ matrix.os }}', $matrixOf('windows-latest, windows-2022')))->toBe([])
                ->and($first('${{ matrix.os }}', $matrixOf('windows-latest, ubuntu-latest')))->not->toBe([])
                ->and($first('${{ matrix.os }}', $matrixOf('ubuntu-latest, macos-latest')))->not->toBe([])
                ->and($first('${{ matrix.os }}', "        os: [windows-latest]\n        include:\n          - os: ubuntu-latest\n"))->not->toBe([])
                ->and($first('${{ matrix.os }}', $matrixOf("windows-latest, '\${{ inputs.runner }}'")))->toBe([])
                ->and($first('${{ matrix.missing }}', $matrixOf('ubuntu-latest')))->toBe([])
                ->and($first('${{ inputs.runner }}'))->toBe([])
                ->and($first('${{ matrix.os }}'))->toBe([]);
        });

        test('a runner that starts with a known system is that system; the labels of a list; a literal one', function () use ($first) {
            expect($first('ubuntu-${{ matrix.v }}'))->not->toBe([])
                ->and($first('macos-${{ matrix.v }}'))->not->toBe([])
                ->and($first('windows-${{ matrix.v }}'))->toBe([])
                ->and($first('[self-hosted, windows]'))->toBe([])
                ->and($first('[self-hosted, linux]'))->not->toBe([])
                ->and($first('${{ github.event.inputs.os }}-latest'))->toBe([])
                ->and($first('ubuntu-latest'))->not->toBe([])
                ->and($first('windows-latest'))->toBe([]);
        });

        test('a runner expression with an exit form that bash and PowerShell share still counts', function () {
            expect(githubFirstCandidates(Steps::workflow("vendor/bin/phpstan analyse || exit 1\necho done", null, '${{ inputs.runner }}')))->not->toBe([])
                ->and(githubFirstCandidates(Steps::workflow("vendor/bin/phpstan analyse\nexit \$?\necho done", null, '${{ inputs.runner }}')))->toBe([]);
        });
    });
});
