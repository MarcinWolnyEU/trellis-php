<?php

declare(strict_types=1);

use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\GithubWorlds;
use Trellis\Safeguards\GreenAtoms;
use Trellis\Safeguards\GreenCondition;
use Trellis\Safeguards\GreenValues;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// The expressions of a GitHub workflow that decide whether a step gates: an `if:` is credited only by the allow-list of
// GreenCondition, a `continue-on-error` is read in the runs the workflow can have, an `env:` value that is an expression is
// evaluated in the run, numbers and the runner are read in the forms of the runner, and a `${{ }}` in a run script may
// hold shell syntax.
// No upstream test: GreenCondition, GreenValues, GreenAtoms and GithubWorlds have no upstream file.

describe('an if: gates only by the exact allow-list', function () {
    // With nothing known about the run, a status function and the status of a job or of a step are read as on a green run. The
    // forms the policy of the repository decides have a table of their own below.
    foreach ([
        'success()', 'always()', "always() && steps.install.outcome == 'success'", "success() && github.event_name != 'pull_request'", "!(github.ref == 'refs/heads/dev')",
        "github.event_name == 'push' || failure()", "\${{ runner.os == 'Windows' }}", "job.status == 'success'", "steps.x.outcome != 'failure'",
    ] as $if) {
        test("gates a step with if: {$if}", function () use ($if) {
            expect(GreenCondition::gates($if))->toBeTrue();
        });
    }

    foreach ([
        'failure()', 'cancelled()', '!success()', "job.status == 'failure'", "steps.x.outcome == 'failure'", "steps.x.conclusion == 'failure'", "steps.x.outcome == 'cancelled'", "steps.x.outcome == 'skipped'",
        '1 == 2', '!true', '0', 'false && true', "contains(fromJSON('[1]'), github.ref)", "failure() || steps.x.outcome == 'failure'", '!(steps.a.outputs.b)', 'always() && failure()',
        "job.status != 'success'",
    ] as $if) {
        test("does not gate a step with if: {$if}", function () use ($if) {
            expect(GreenCondition::gates($if))->toBeFalse();
        });
    }

    test('isFalse() reads the status functions on a green run, with everything else unknown', function () {
        expect(GreenCondition::isFalse('${{ failure() }}'))->toBeTrue()
            ->and(GreenCondition::isFalse('cancelled() && x == 1'))->toBeTrue()
            ->and(GreenCondition::isFalse('!(success() || x)'))->toBeTrue()
            ->and(GreenCondition::isFalse('failure() || x'))->toBeFalse()
            ->and(GreenCondition::isFalse('x ('))->toBeFalse()
            ->and(GreenCondition::isFalse(true))->toBeFalse()
            ->and(GreenCondition::isFalse(str_repeat('failure() && ', 400) . 'x'))->toBeFalse();
    });

    test('what the policy of the repository decides can be either, in the listed forms only', function () {
        $none = [[]];
        foreach ([
            "github.ref == 'refs/heads/main'", "github.ref != 'refs/heads/main'", "github.ref_name == 'main'", "github.ref_type == 'tag'", "startsWith(github.ref, 'refs/tags/')", "!startsWith(github.ref, 'refs/tags/')",
            "contains(github.head_ref, 'release')", "endsWith(github.ref, '/main')", "github.repository == 'acme/app'", "github.repository_owner != 'acme'", "github.actor != 'dependabot[bot]'", 'github.head_ref',
            '!github.base_ref', 'github.event.pull_request.draft == false', "github.event.action != 'closed'", 'github.event.pull_request.head.repo.fork', 'inputs.run', "inputs.level == 'full'", "vars.RUN == 'true'",
            '!vars.SKIP', "github.ref == 'refs/heads/a' || github.ref == 'refs/heads/b'", "always() && github.ref == 'refs/heads/main'", "github.event_name == 'push'",
            // a field of the event against another context, a list of the event, an order on an input; a matrix, an env and a runner the workflow does not write out
            "github.event.pull_request.head.repo.full_name == github.repository", "github.ref == github.event.repository.default_branch", "inputs.php < '7.0'", 'vars.LIMIT >= 2',
            "contains(github.event.pull_request.labels.*.name, 'full')", "!contains(github.event.pull_request.labels.*.name, 'skip')", "matrix.php == '8.3'", "env.RUN == '1'", "runner.os == 'Windows'",
        ] as $if) {
            expect(GreenCondition::gates($if, $none))->toBeTrue($if);
        }
        foreach ([
            // constants, and comparisons nothing is shown about
            "contains('abc', 'zz')", "contains('abc', 'b')", "startsWith('a', 'a')", "github.ref != github.ref", "github.ref == github.ref", 'github.run_number < 0', 'github.run_attempt > 100', "'x' == 'x'", "'x' != 'x'",
            '1 == 1', 'true', 'false', "''", 'null', "github.ref == ''", "github.ref_type == 'banana'", 'github.ref', '!github.ref', '!github.repository', "github.sha == 'x'", "github.workflow == 'ci'",
            "contains(github.ref, '')", "contains('refs/heads/main', github.ref)", "github.ref == github.repository", "format('{0}', github.ref) == 'x'", "fromJSON('true')", "hashFiles('x') != ''",
            "secrets.TOKEN != ''", "steps.x.outputs.run == 'true'", "needs.build.outputs.run == 'true'", "github.ref < 'x'", "runner.os == 'Solaris'", "github.event.a == github.event.a",
            "github.event.a == github.repository && github.event.a != github.repository",
            // a context is read once: two atoms on it may contradict each other
            "github.ref == 'refs/heads/a' && github.ref == 'refs/heads/b'", "github.ref == 'refs/heads/a' && github.ref != 'refs/heads/a'", "!(github.ref == 'refs/heads/a' || github.ref != 'refs/heads/a')",
            "startsWith(github.ref, 'refs/tags/') && startsWith(github.ref, 'refs/heads/')", "inputs.run && !inputs.run", "vars.A == 'x' && vars.a == 'y'",
        ] as $if) {
            expect(GreenCondition::gates($if, $none))->toBeFalse($if);
        }
    });

    test('what the workflow says is evaluated in every run it can have: a trigger, a cell of the matrix, the env, the runner', function () {
        $known = [];
        foreach (['push', 'pull_request'] as $event) {
            foreach (['8.2', 8.3] as $php) {
                foreach ([true, false] as $coverage) {
                    $known[] = ['event' => $event, 'os' => 'Linux', 'env' => ['RUN' => '1', 'EMPTY' => ''], 'matrix' => ['php' => $php, 'coverage' => $coverage, 'os' => 'ubuntu-latest']];
                }
            }
        }
        foreach ([
            "github.event_name == 'push'", "github.event_name != 'push'", "github.event_name == 'pull_request'", "'push' == github.event_name", "matrix.php == '8.2'", "matrix.php == '8.3'", 'matrix.php == 8.3',
            "matrix.php != '8.2'", 'matrix.coverage', '!matrix.coverage', 'matrix.coverage == true', "matrix.coverage != 'x'", "startsWith(matrix.os, 'ubuntu')", "contains(matrix.os, 'LATEST')",
            "endsWith(matrix.os, 'latest')", "env.RUN == '1'", 'env.RUN == 1', 'env.RUN', '!env.EMPTY', "env.EMPTY == ''", "runner.os == 'Linux'", "runner.os != 'Windows'", "RUNNER.OS == 'linux'",
            "success() && matrix.php == '8.3'", "matrix.php == '8.3' && github.event_name == 'push'", "matrix.php == '9.9' || env.RUN == '1'", "!(matrix.php == '9.9')",
            // a key the cell does not have is null, in every run; a number is ordered, a string is not
            '!matrix.unknown', "matrix.unknown == ''", 'matrix.php < 9', 'matrix.php >= 8.3', "matrix.php != '' && matrix.php != null", "matrix.php == '8.2' || matrix.php == '8.3'",
            // an env the workflow does not write out is set at run time, or not: the policy's
            "env.UNSET != '1'", "env.UNSET == 'true'",
        ] as $if) {
            expect(GreenCondition::gates($if, $known))->toBeTrue($if);
        }
        foreach ([
            "github.event_name == 'schedule'", "github.event_name != 'push' && github.event_name != 'pull_request'", "matrix.php == '9.9'", 'matrix.php == 9', "matrix.php != '8.2' && matrix.php != '8.3'",
            "matrix.coverage == 'true'", "matrix.os == 'windows-latest'", "startsWith(matrix.os, 'windows')", "contains(matrix.os, 'mac')", "env.RUN != '1'", "env.RUN == '2'", '!env.RUN', 'env.EMPTY',
            "runner.os == 'Windows'", "runner.os != 'Linux'", "matrix.unknown == 'x'", 'matrix.unknown', "matrix.php == '8.3' && matrix.php == '8.2'",
            "!(matrix.php == '8.2' || matrix.php == '8.3')", "matrix.php == '8.3' && env.RUN != '1'", 'matrix.php > 9', "matrix.php < '9'", "env.UNSET == 'a' && env.UNSET == 'b'",
        ] as $if) {
            expect(GreenCondition::gates($if, $known))->toBeFalse($if);
        }
    });

    test('reads an if: once for all the runs of a workflow: one run in which it holds gates, and a context is read the same in each', function () {
        $worlds = [['event' => 'push'], ['event' => 'pull_request']];
        expect(GreenCondition::gates("github.event_name == 'pull_request'", $worlds))->toBeTrue()
            ->and(GreenCondition::gates("github.event_name == 'zz' && contains(github.ref, 'x')", $worlds))->toBeFalse()
            ->and(GreenCondition::gates("github.ref == 'a' && github.ref == 'b'", $worlds))->toBeFalse()
            ->and(GreenCondition::gates("github.ref == 'a' || github.ref == 'b'", $worlds))->toBeTrue()
            ->and(GreenCondition::gates('(success()', $worlds))->toBeFalse()
            ->and(GreenCondition::gates('always()', $worlds, '${{ github.ref == \'a\' }}'))->toBeTrue()
            ->and(GreenCondition::gates("github.ref == 'a'", $worlds, '${{ github.ref == \'a\' }}'))->toBeFalse()
            ->and(GreenCondition::isFalse('failure() && x'))->toBeTrue()
            ->and(GreenCondition::isFalse('success() && x'))->toBeFalse();
    });

    test('drops a step whose if: is false on a green run: failure(), cancelled() and !success() in any form', function () {
        $gating = static function (string $if): array {
            $yaml = "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpunit\n        if: {$if}\n";

            return array_column(CiConfigs::parseYamlFile('.github/workflows/ci.yml', 'GitHub Actions', $yaml)['entry']['commands'], 'text');
        };
        foreach (['${{ !success() }}', 'failure()', 'cancelled()', '${{ failure() && github.ref == \'refs/heads/main\' }}', 'always() && failure()', '${{ !always() }}', '${{ !(success() || github.event_name == \'push\') }}', '${{ contains(github.ref, "x") && cancelled() }}'] as $if) {
            expect($gating($if))->toBe([], $if);
        }
        foreach (['always()', '${{ !cancelled() }}', '${{ !failure() && !cancelled() }}', "always() && steps.x.outcome == 'success'", 'success()', "github.event_name == 'push'", '${{ !success() || github.event_name == \'push\' }}'] as $if) {
            expect($gating($if))->toBe(['vendor/bin/phpunit'], $if);
        }
    });

    test('reads a step if: in a workflow', function () {
        $level = static fn(string $if): string => Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys(Steps::CHECK, "        if: '" . str_replace("'", "''", $if) . "'\n"));
        expect($level("always() && steps.install.outcome == 'success'"))->toBe('structurally-wired')
            ->and($level("job.status == 'failure'"))->toBe('configured')
            ->and($level("steps.x.outcome == 'failure'"))->toBe('configured')
            ->and($level('1 == 2'))->toBe('configured')
            ->and($level('${{ !true }}'))->toBe('configured')
            ->and($level("github.event_name == 'push'"))->toBe('structurally-wired')
            ->and(Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys(Steps::CHECK)))->toBe('structurally-wired');
    });

    test('a step is credited by what its workflow says', function () {
        $matrix = "    strategy:\n      matrix:\n        php: ['8.2', '8.3']\n        coverage: [true, false]\n        include:\n          - php: '8.4'\n            experimental: true\n";
        foreach (["matrix.php == '8.3'" => 'structurally-wired', "matrix.php == '8.4'" => 'structurally-wired', "matrix.php == '9.9'" => 'configured', 'matrix.coverage' => 'structurally-wired',
            "matrix.coverage == 'true'" => 'configured', "matrix.missing == 'x'" => 'configured', "github.event_name == 'push'" => 'structurally-wired', "github.event_name == 'pull_request'" => 'configured',
            "runner.os == 'Linux'" => 'structurally-wired', "runner.os == 'Windows'" => 'configured', "contains('abc', 'zz')" => 'configured', 'github.ref != github.ref' => 'configured',
            'github.run_number < 0' => 'configured', "github.ref == 'refs/heads/main'" => 'structurally-wired'] as $if => $level) {
            expect(Levels::ofGithubStep('%C', "        if: \${{ {$if} }}\n", $matrix))->toBe($level, $if);
        }
        $excluded = "    strategy:\n      matrix:\n        php: ['8.2', '8.3']\n        exclude:\n          - php: '8.3'\n";
        $dynamic = "    strategy:\n      matrix: \${{ fromJSON(needs.x.outputs.matrix) }}\n";
        $own = "    strategy:\n      matrix:\n        php: ['8.2']\n        include:\n          - php: '8.4'\n            experimental: true\n";
        expect(Levels::ofGithubStep('%C', "        if: matrix.php == '8.3'\n", $excluded))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: matrix.php == '8.2'\n", $excluded))->toBe('structurally-wired')
            // an include that does not agree with a cell is a cell of its own: `experimental` is true with 8.4 only
            ->and(Levels::ofGithubStep('%C', "        if: matrix.experimental && matrix.php == '8.4'\n", $own))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: matrix.experimental && matrix.php == '8.2'\n", $own))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: \${{ !matrix.experimental && matrix.php == '8.2' }}\n", $own))->toBe('structurally-wired')
            // a matrix that is an expression is not evaluated: the policy's
            ->and(Levels::ofGithubStep('%C', "        if: matrix.php == '8.3'\n", $dynamic))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == '1'\n        env:\n          RUN: '1'\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN != '1'\n        env:\n          RUN: '1'\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == '1'\n", "    env:\n      RUN: '1'\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == '1'\n        env:\n          RUN: '0'\n", "    env:\n      RUN: '1'\n"))->toBe('configured')
            // an env that is an expression is the policy's; one that no `env:` sets is empty in every run, unless a script of the workflow writes to $GITHUB_ENV
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == '1'\n", '', "env:\n  RUN: \${{ vars.RUN }}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == '1'\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN != '1'\n"))->toBe('structurally-wired')
            // the `if:` of a job cannot read `env`: the workflow is not valid
            ->and(Levels::ofGithubStep('%C', '', "    if: env.RUN == '1'\n", "env:\n  RUN: '1'\n"))->toBe('configured')
            ->and(Levels::ofGithubStep("%C\necho \"DONE=1\" >> \"\$GITHUB_ENV\"", "        if: env.RUN == '1'\n"))->toBe('structurally-wired');
    });

    test('the if: of a job goes by the same list, without the matrix, the env and the runner', function () {
        $job = static fn(string $if): string => Levels::ofGithubStep('%C', '', "    if: {$if}\n");
        foreach (["github.event_name == 'push'", "github.ref == 'refs/heads/main'", "needs.build.result == 'success'", 'always()', '${{ !cancelled() }}', "github.repository == 'acme/app'",
            "github.event.pull_request.head.repo.full_name != 'x'", "inputs.run != 'false'", "\${{ !failure() && github.event_name != 'schedule' }}", "needs.build.outputs.run == 'true'",
            "needs.changes.outputs.src != 'false'", "\${{ needs.changes.outputs.docs_only != 'true' && github.repository == 'acme/app' }}"] as $if) {
            expect($job($if))->toBe('structurally-wired', $if);
        }
        foreach (["github.event_name == 'pull_request'", "contains('abc', 'zz')", 'github.ref != github.ref', 'github.run_number < 0', "needs.build.result == 'failure'", "steps.x.outputs.run == 'true'",
            "needs.a.outputs.b == 'x' && needs.a.outputs.b == 'y'", "matrix.php == '8.3'", "env.RUN == '1'", "runner.os == 'Linux'", 'failure()', 'false', "github.ref == 'refs/heads/a' && github.ref == 'refs/heads/b'"] as $if) {
            expect($job($if))->toBe('configured', $if);
        }
    });
});

describe('continue-on-error is read in the runs the workflow can have', function () {
    test('an expression that is true in every run does not gate, at the step and at the job', function () {
        foreach (['${{ !false }}', '${{ true }}', '${{ 1 }}', "\${{ 'yes' }}", '${{ true || false }}', '${{ !(false && true) }}', '${{ success() }}', '${{ always() }}', '${{ !cancelled() }}', '${{ !failure() }}',
            "\${{ github.event_name == 'push' }}", "\${{ github.event_name != 'pull_request' }}", "\${{ runner.os == 'Linux' }}", "\${{ contains('abc', 'b') }}", '${{ fromJSON(\'true\') }}', '${{ secrets.X }}',
            '${{ steps.x.outputs.y }}', '${{ matrix.missing == null }}', '${{ !matrix.missing }}', '1', '"yes"', '[true]'] as $value) {
            expect(Levels::ofGithubStep('%C', "        continue-on-error: {$value}\n"))->toBe('configured', "step {$value}")
                ->and(Levels::ofGithubStep('%C', '', "    continue-on-error: {$value}\n"))->toBe('configured', "job {$value}");
        }
    });

    test('an expression that can be false in a run gates: a literal, a cell of the matrix, an input, a branch', function () {
        foreach (['false', '${{ false }}', '${{ !true }}', '${{ null }}', "\${{ '' }}", '${{ 0 }}', '${{ failure() }}', '${{ cancelled() }}', "\${{ github.event_name == 'pull_request' }}", "\${{ github.ref == 'refs/heads/main' }}",
            '${{ inputs.experimental }}', '${{ vars.ALLOW_FAILURE == \'1\' }}', '${{ matrix.missing }}', "\${{ github.event_name != 'push' }}"] as $value) {
            expect(Levels::ofGithubStep('%C', "        continue-on-error: {$value}\n"))->toBe('structurally-wired', "step {$value}")
                ->and(Levels::ofGithubStep('%C', '', "    continue-on-error: {$value}\n"))->toBe('structurally-wired', "job {$value}");
        }
    });

    test('the matrix is read cell by cell: one cell in which it is false gates', function () {
        $matrix = static fn(string $values, string $extra = ''): string => "    strategy:\n      matrix:\n        experimental: {$values}\n{$extra}";
        foreach (['step' => ["        continue-on-error: \${{ matrix.experimental }}\n", ''], 'job' => ['', "    continue-on-error: \${{ matrix.experimental }}\n"]] as $level => [$step, $job]) {
            expect(Levels::ofGithubStep('%C', $step, $job . $matrix('[true]')))->toBe('configured', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix('[true, true]')))->toBe('configured', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix("['true']")))->toBe('configured', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix('[1]')))->toBe('configured', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix('[true, false]')))->toBe('structurally-wired', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix('[false]')))->toBe('structurally-wired', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix('[true]', "        include:\n          - experimental: false\n            php: '8.4'\n")))->toBe('structurally-wired', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . $matrix('[true, false]', "        exclude:\n          - experimental: false\n")))->toBe('configured', $level)
                ->and(Levels::ofGithubStep('%C', $step, $job . "    strategy:\n      matrix: \${{ fromJSON(needs.setup.outputs.matrix) }}\n"))->toBe('structurally-wired', $level);
        }
        $php = "    strategy:\n      matrix:\n        php: ['8.3', '8.5']\n";
        expect(Levels::ofGithubStep('%C', "        continue-on-error: \${{ matrix.php == '8.5' }}\n", $php))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        continue-on-error: \${{ matrix.php != '7.4' }}\n", $php))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        continue-on-error: \${{ startsWith(matrix.php, '8.') }}\n", $php))->toBe('configured');
    });

    test('the if: and the continue-on-error are read in the same run', function () {
        $matrix = "    strategy:\n      matrix:\n        php: ['8.3', '8.5']\n";
        expect(Levels::ofGithubStep('%C', "        if: matrix.php == '8.5'\n        continue-on-error: \${{ matrix.php == '8.5' }}\n", $matrix))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: matrix.php == '8.3'\n        continue-on-error: \${{ matrix.php == '8.5' }}\n", $matrix))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: github.ref == 'refs/heads/main'\n        continue-on-error: \${{ github.ref == 'refs/heads/main' }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: github.ref == 'refs/heads/main'\n        continue-on-error: \${{ github.actor == 'dependabot[bot]' }}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: github.event_name == 'push'\n        continue-on-error: \${{ github.event_name == 'push' }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        continue-on-error: \${{ env.ALLOW == '1' }}\n        env:\n          ALLOW: '1'\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        continue-on-error: \${{ env.ALLOW == '1' }}\n        env:\n          ALLOW: '0'\n"))->toBe('structurally-wired');
    });

    test('the continue-on-error of a job reads the matrix, and its if: does not', function () {
        $matrix = "    strategy:\n      matrix:\n        php: ['8.3', '8.5']\n";
        expect(Levels::ofGithubStep('%C', '', "    if: matrix.php == '8.3'\n" . $matrix))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', '', "    if: github.event_name == 'push' || matrix.php == '8.3'\n    continue-on-error: \${{ github.event_name == 'push' }}\n" . $matrix))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', '', "    continue-on-error: \${{ env.X == '1' }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', '', "    continue-on-error: \${{ runner.os == 'Windows' }}\n"))->toBe('configured');
    });

    test('gates() with a continue-on-error: no world, a value that is no expression', function () {
        expect(GreenCondition::gates(null, [[]], null))->toBeTrue()
            ->and(GreenCondition::gates(null, [[]], false))->toBeTrue()
            ->and(GreenCondition::gates(null, [], null))->toBeTrue()
            ->and(GreenCondition::gates(null, [], '${{ false }}'))->toBeFalse()
            ->and(GreenCondition::gates(null, [[]], true))->toBeFalse()
            ->and(GreenCondition::gates(null, [[]], 1))->toBeFalse()
            ->and(GreenCondition::gates(null, [[]], '${{ false }}'))->toBeTrue()
            ->and(GreenCondition::gates(null, [[]], 'false'))->toBeTrue()
            ->and(GreenCondition::gates(null, [[]], '${{ ( }}'))->toBeFalse()
            ->and(GreenCondition::gates('always()', [[]], '${{ true }}'))->toBeFalse()
            ->and(GreenCondition::gates('failure()', [[]], '${{ false }}'))->toBeFalse()
            // a literal alone is read in a continue-on-error only: an `if: true` is not on the allow-list
            ->and(GreenCondition::gates('true', [[]]))->toBeFalse();
    });
});

describe('an env: value that is an expression is evaluated in the run', function () {
    test('an if: over such a value is read with it: it gates only when the value can be what it asks for', function () {
        expect(Levels::ofGithubStep('%C', "        if: env.MODE\n", "    env:\n      MODE: \${{ matrix.php }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == 'yes'\n", "    env:\n      RUN: \${{ 'no' }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: '!(env.SKIP <= true)'\n        env:\n          SKIP: \${{ matrix.php }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.RUN == 'yes'\n", '', "env:\n  RUN: \${{ 'no' }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.EVENT == 'pull_request'\n        env:\n          EVENT: \${{ github.event_name }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.OS == 'Windows'\n        env:\n          OS: \${{ runner.os }}\n"))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.MODE == 'x-'\n        env:\n          MODE: x-\${{ matrix.php }}\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.MODE == 'x-8'\n        env:\n          MODE: x-\${{ matrix.php }}\n"))->toBe('configured');
    });

    test('a value that can be what the if: asks for gates, in the cell where it is', function () {
        $matrix = "    strategy:\n      matrix:\n        php: ['8.3', '8.5']\n        coverage: [true, false]\n";
        expect(Levels::ofGithubStep('%C', "        if: env.PHP == '8.5'\n        env:\n          PHP: \${{ matrix.php }}\n", $matrix))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.PHP == '7.4'\n        env:\n          PHP: \${{ matrix.php }}\n", $matrix))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.COV == 'true'\n        env:\n          COV: \${{ matrix.coverage }}\n", $matrix))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.COV == 'yes'\n        env:\n          COV: \${{ matrix.coverage && 'yes' || 'no' }}\n", $matrix))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.COV == 'maybe'\n        env:\n          COV: \${{ matrix.coverage && 'yes' || 'no' }}\n", $matrix))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: env.LATEST == 'true'\n        env:\n          LATEST: \${{ matrix.php == '8.5' }}\n", $matrix))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: env.LATEST == 'true'\n        env:\n          LATEST: \${{ matrix.php == '9.0' }}\n", $matrix))->toBe('configured');
    });

    test('a value the workflow does not say stays the policy\'s', function () {
        foreach (['${{ vars.MODE }}', '${{ secrets.MODE }}', '${{ github.ref_name }}'] as $value) {
            expect(Levels::ofGithubStep('%C', "        if: env.MODE == 'yes'\n        env:\n          MODE: {$value}\n"))->toBe('structurally-wired', $value);
        }
        // the inputs hold a value only in a run of workflow_dispatch or workflow_call, and the workflow of Levels::ofGithubStep runs on push
        expect(Levels::ofGithubStep('%C', "        if: env.MODE == 'yes'\n        env:\n          MODE: \${{ inputs.mode }}\n"))->toBe('configured')
            // a run by hand gates nothing, so the world of workflow_dispatch, the only one where the input has a value, is not one: configured
            ->and(Levels::ofWorkflow("on: [push, workflow_dispatch]\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: %C\n        if: env.MODE == 'yes'\n        env:\n          MODE: \${{ inputs.mode }}\n"))->toBe('configured');
        // a value that is neither evaluated nor one context of the policy (a call, another env, a step output, a text that does not close)
        // shows nothing: an if: over it is not shown to be true
        foreach (['${{ env.OTHER }}', '${{ steps.x.outputs.mode }}', "\${{ format('{0}', 'yes') }}", '${{ matrix.php'] as $value) {
            expect(Levels::ofGithubStep('%C', "        if: env.MODE == 'yes'\n        env:\n          MODE: {$value}\n"))->toBe('configured', $value);
        }
    });

    test('the text of a value in a world', function () {
        $text = static fn(string $raw, array $world = []): ?string => GreenValues::text($raw, (new GreenAtoms($world + ['matrix' => ['php' => 8.0, 'os' => 'ubuntu-latest', 'on' => true, 'list' => [1]], 'event' => 'push', 'os' => 'Linux']))->value(...));
        expect($text('plain'))->toBe('plain')
            ->and($text("\${{ 'no' }}"))->toBe('no')
            ->and($text("\${{ 'it''s' }}"))->toBe("it's")
            ->and($text('${{ matrix.php }}'))->toBe('8')
            ->and($text('${{ matrix.on }}'))->toBe('true')
            ->and($text('${{ matrix.missing }}'))->toBe('')
            ->and($text('${{ matrix.os }}-${{ matrix.php }}'))->toBe('ubuntu-latest-8')
            ->and($text('${{ github.event_name }}'))->toBe('push')
            ->and($text('${{ runner.os }}'))->toBe('Linux')
            ->and($text('${{ true }}'))->toBe('true')
            ->and($text('${{ null }}'))->toBe('')
            ->and($text('${{ 1.5 }}'))->toBe('1.5')
            ->and($text("\${{ matrix.missing || 'default' }}"))->toBe('default')
            ->and($text("\${{ matrix.os || 'default' }}"))->toBe('ubuntu-latest')
            ->and($text("\${{ matrix.on && 'yes' || 'no' }}"))->toBe('yes')
            ->and($text("\${{ !matrix.on && 'yes' || 'no' }}"))->toBe('no')
            ->and($text("\${{ matrix.php == 8 }}"))->toBe('true')
            ->and($text("\${{ (matrix.php == 9) }}"))->toBe('false')
            ->and($text('${{ success() }}'))->toBe('true')
            ->and($text('${{ failure() }}'))->toBe('false')
            ->and($text('${{ matrix.list }}'))->toBeNull()
            // the inputs are the policy's in a run of workflow_dispatch or workflow_call, and empty in a run of any other event
            ->and($text('${{ inputs.x }}', ['event' => 'workflow_dispatch']))->toBeNull()
            ->and($text("\${{ inputs.x || 'default' }}", ['event' => 'workflow_dispatch']))->toBeNull()
            ->and($text('${{ inputs.x }}'))->toBe('')
            ->and($text("\${{ inputs.x || 'default' }}"))->toBe('default')
            ->and($text('${{ env.X }}'))->toBeNull()
            ->and($text('${{ github.ref }}'))->toBeNull()
            ->and($text('${{ ( }}'))->toBeNull()
            ->and($text('${{ }}'))->toBeNull()
            ->and($text(str_repeat('x', 2000)))->toBeNull();
    });
});

describe('numbers in the forms of the runner, and the runner of a list or a matrix', function () {
    test('a string of the matrix that is a number in another form is not decided by a comparison with a number', function () {
        $matrix = static fn(string $value): string => "    strategy:\n      matrix:\n        v: [{$value}]\n";
        foreach (["'1e3'", "'+1000'", "'1000.'", "'0x3E8'", "'0o1750'", "' 1e3 '"] as $value) {
            expect(Levels::ofGithubStep('%C', "        if: matrix.v != 1000\n", $matrix($value)))->toBe('configured', $value)
                ->and(Levels::ofGithubStep('%C', "        if: matrix.v == 1000\n", $matrix($value)))->toBe('configured', $value);
        }
        expect(Levels::ofGithubStep('%C', "        if: matrix.v != 1000\n", $matrix("'1000'")))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', "        if: matrix.v == 1000\n", $matrix("'1000'")))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: matrix.v != 1000\n", $matrix("'abc'")))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        if: matrix.v != '1000'\n", $matrix("'1e3'")))->toBe('structurally-wired');
    });

    test('runner.os is read from a list of labels and from a cell of the matrix', function () {
        $if = static fn(string $os): string => "        if: runner.os == '{$os}'\n";
        $job = static fn(string $runsOn, string $extra = ''): string => "on: push\njobs:\n  t:\n    runs-on: {$runsOn}\n{$extra}    steps:\n      - run: %C\n";
        $matrix = "    strategy:\n      matrix:\n        os: [ubuntu-latest, ubuntu-22.04]\n";
        expect(Levels::ofWorkflow($job('[ubuntu-latest]') . $if('Windows')))->toBe('configured')
            ->and(Levels::ofWorkflow($job('[ubuntu-latest]') . $if('Linux')))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($job('[self-hosted, linux]') . $if('Windows')))->toBe('configured')
            ->and(Levels::ofWorkflow($job('[self-hosted, linux]') . $if('Linux')))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($job('[self-hosted, gpu]') . $if('Windows')))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($job('${{ matrix.os }}', $matrix) . $if('Windows')))->toBe('configured')
            ->and(Levels::ofWorkflow($job('${{ matrix.os }}', $matrix) . $if('Linux')))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($job('${{ matrix.os }}', "    strategy:\n      matrix:\n        os: [ubuntu-latest, windows-latest]\n") . "        shell: bash\n" . $if('Windows')))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($job('${{ inputs.runner }}') . $if('Windows')))->toBe('structurally-wired');
    });

    test('the worlds carry the values that are expressions, and the late runner', function () {
        $budget = new CiBudget(new CiFiles(sys_get_temp_dir()));
        $job = ['runs-on' => '${{ matrix.os }}', 'strategy' => ['matrix' => ['os' => ['ubuntu-latest', 'windows-latest']]]];
        $worlds = GithubWorlds::of($job, ['A' => '1', 'B' => '${{ matrix.os }}', 'C' => ['x']], ['push'], GithubWorlds::cells($job, $budget), true);
        expect(array_column($worlds, 'late'))->toBe(['Linux', 'Windows'])
            ->and(array_column($worlds, 'os'))->toBe([null, null])
            ->and($worlds[0]['env'])->toBe(['A' => '1'])
            ->and($worlds[0]['exprs'])->toBe(['b' => '${{ matrix.os }}'])
            ->and($worlds[0]['open'])->toBe(['b', 'c']);
    });
});

describe('a ${{ }} expression of a run script may hold shell syntax', function () {
    $level = static fn(string $script, string $job): string => Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys($script, '', $job));
    $matrix = static fn(string $values): string => "    strategy:\n      matrix:\n        flags: {$values}\n";

    test('credits an expression that is a matrix value with no character the shell reads, and a context of a fixed shape', function () use ($level, $matrix) {
        expect($level(Steps::CHECK . ' ${{ matrix.flags }}', $matrix("['--level=5', '--no-progress']")))->toBe('structurally-wired')
            ->and($level(Steps::CHECK . ' ${{ matrix.flags }}', $matrix('[1, 2]')))->toBe('structurally-wired')
            ->and($level(Steps::CHECK . ' ${{ github.workspace }}/src', ''))->toBe('structurally-wired')
            ->and($level(Steps::CHECK . ' ${{ runner.temp }}', ''))->toBe('structurally-wired')
            ->and($level(Steps::CHECK . ' ${{ github.sha }}', ''))->toBe('structurally-wired');
    });

    test('leaves a script configured when an expression may be shell syntax', function () use ($level, $matrix) {
        foreach (["['|| true']", "['--level=5', '&& true']", "['; exit 0']", "['> /dev/null']", "['a b']", "['\$(true)']", "['#']", "[['x']]"] as $values) {
            expect($level(Steps::CHECK . ' ${{ matrix.flags }}', $matrix($values)))->toBe('configured', $values);
        }
        foreach (['github.ref_name', 'github.head_ref', 'github.event.pull_request.title', 'inputs.x', 'secrets.X', 'vars.X', 'env.OPTS', 'matrix.missing', "format('{0}', github.sha)"] as $expression) {
            expect($level(Steps::CHECK . ' ${{ ' . $expression . ' }}', ''))->toBe('configured', $expression);
        }
    });

    test('reads an env expression from the step, the job or the workflow', function () {
        $step = Steps::workflowWithKeys(Steps::CHECK . ' ${{ env.OPTS }}', "        env:\n          OPTS: '--level=5'\n");
        $bad = Steps::workflowWithKeys(Steps::CHECK . ' ${{ env.OPTS }}', "        env:\n          OPTS: '|| true'\n");
        expect(Levels::ofFile('.github/workflows/ci.yml', $step))->toBe('structurally-wired')
            ->and(Levels::ofFile('.github/workflows/ci.yml', $bad))->toBe('configured');
    });
});
