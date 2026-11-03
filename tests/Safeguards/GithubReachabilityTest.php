<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// Which jobs of a GitHub workflow run by themselves: a job that `needs` a job that never runs does not, and a reusable
// workflow gates only when a workflow that runs calls it.
// No upstream test: the reach of a job and of a called workflow is PHP-only (GithubWalker, ReusableWorkflows).

/**
 * The workflows of a repository whose `.github/workflows/` holds `$files`, as an inspection loads them, by path.
 *
 * @param array<string, string> $files the name of a workflow without `.yml` => its YAML
 * @return array<string, array<string, mixed>>
 */
function githubWorkflowsByPath(array $files): array
{
    $repo = TempDir::create('trellis-safeguards-');
    try {
        foreach ($files as $name => $yaml) {
            F::put($repo, ".github/workflows/{$name}.yml", $yaml);
        }

        return array_column(Context::loadWorkflows($repo), null, 'path');
    } finally {
        TempDir::remove($repo);
    }
}

// The walk alone, without the credit grammar in front of it: what a job that cannot run leaves among the commands.
describe('the commands of a job that needs a job that never runs do not gate, by the status model alone', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });
    afterEach(fn() => CreditGrammar::lift(false));

    $workflow = static fn(string $jobs): string => "on: push\njobs:\n{$jobs}";
    $job = static fn(string $id, string $run, string $extra = ''): string => "  {$id}:\n{$extra}    steps:\n      - run: {$run}\n";

    test('sets aside a job that needs a job with if: false, directly or through another job, with the reason', function () use ($workflow, $job) {
        $entry = Entries::of('GitHub Actions', $workflow(
            $job('off', 'vendor/bin/phpunit', "    if: false\n")
            . $job('direct', 'vendor/bin/phpcs', "    needs: off\n")
            . $job('through', 'vendor/bin/phpstan analyse', "    needs: [direct]\n")
            . $job('free', 'composer lint'),
        ));
        expect(Entries::gating($entry))->toBe(['composer lint'])
            ->and(array_keys(Entries::nonGating($entry)))->toBe(['vendor/bin/phpunit', 'vendor/bin/phpcs', 'vendor/bin/phpstan analyse'])
            ->and(Entries::nonGating($entry)['vendor/bin/phpcs'])->toContain('needs a job that never runs');
    });

    test('a cycle of needs ends, and a job that needs a job that runs, or one with continue-on-error, still gates', function () use ($workflow, $job) {
        $entry = Entries::of('GitHub Actions', $workflow(
            $job('a', 'vendor/bin/phpunit', "    needs: b\n") . $job('b', 'vendor/bin/phpcs', "    needs: a\n")
            . $job('soft', 'composer lint', "    continue-on-error: true\n") . $job('after', 'composer test', "    needs: soft\n"),
        ));
        expect(Entries::gating($entry))->toContain('vendor/bin/phpunit', 'vendor/bin/phpcs', 'composer test');
    });
});

// The whole inspection: the level of a check in a job whose needed job has an `if:` the allow-list does not show to be true.
describe('a job that needs a job that is not shown to run', function () {
    $workflow = static fn(string $on, string $if, string $second = ''): string => "on: {$on}\njobs:\n  first:\n    runs-on: ubuntu-latest\n    if: {$if}\n    steps:\n      - run: echo first\n"
        . "  second:\n    runs-on: ubuntu-latest\n    needs: first\n{$second}    steps:\n      - run: %C\n";

    test('is not credited: an if: that is false on every trigger, a constant, a literal', function () use ($workflow) {
        expect(Levels::ofWorkflow($workflow('push', "github.event_name == 'pull_request'")))->toBe('configured')
            ->and(Levels::ofWorkflow($workflow('[push, pull_request]', "github.event_name == 'schedule'")))->toBe('configured')
            ->and(Levels::ofWorkflow($workflow('push', "contains('abc', 'zz')")))->toBe('configured')
            ->and(Levels::ofWorkflow($workflow('push', 'false')))->toBe('configured')
            ->and(Levels::ofWorkflow($workflow('push', '${{ failure() }}')))->toBe('configured')
            ->and(Levels::ofWorkflow($workflow('push', "matrix.php == '8.3'")))->toBe('configured')
            // the event of a caller stands only for a workflow without a trigger of its own; this one has push, where the if: is false
            ->and(Levels::ofWorkflow($workflow('[push, workflow_call]', "github.event_name == 'pull_request'")))->toBe('configured');
    });

    test('is credited when the needed job can run', function () use ($workflow) {
        expect(Levels::ofWorkflow($workflow('[push, pull_request]', "github.event_name == 'pull_request'")))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($workflow('push', "github.ref == 'refs/heads/main'")))->toBe('structurally-wired')
            ->and(Levels::ofWorkflow($workflow('push', 'always()')))->toBe('structurally-wired');
    });

    test('goes on through the jobs that need the job', function () {
        $yaml = "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    if: github.event_name == 'pull_request'\n    steps:\n      - run: echo a\n"
            . "  b:\n    runs-on: ubuntu-latest\n    needs: [a]\n    steps:\n      - run: echo b\n  c:\n    runs-on: ubuntu-latest\n    needs: b\n    steps:\n      - run: %C\n";
        expect(Levels::ofWorkflow($yaml))->toBe('configured');
    });
});

// The workflows of a repository as an inspection loads them, without the credit grammar in front of the commands.
describe('a local reusable workflow gates only when a workflow that runs calls it', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });
    afterEach(fn() => CreditGrammar::lift(false));

    $callee = "on:\n  workflow_call:\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpunit\n      - uses: shivammathur/setup-php@v2\n";
    $caller = static fn(string $on, string $job = ''): string => "on: {$on}\njobs:\n  call:\n{$job}    uses: ./.github/workflows/callee.yml\n";

    test('called by a push workflow: gating, with no mark of a workflow that runs only when called', function () use ($callee, $caller) {
        $file = githubWorkflowsByPath(['callee' => $callee, 'main' => $caller('push')])['.github/workflows/callee.yml'];
        expect(array_column($file['commands'], 'text'))->toBe(['vendor/bin/phpunit'])
            ->and($file['uses'])->toBe(['shivammathur/setup-php@v2'])
            ->and($file['externals'])->toBe([])
            ->and($file['nonGating'] ?? [])->toBe([]);
    });

    test('called by nobody, by a dispatch-only workflow, by a job with if: false or by a job that needs one: not gating', function () use ($callee, $caller) {
        foreach ([
            'nobody' => ['callee' => $callee],
            'dispatch' => ['callee' => $callee, 'main' => $caller('workflow_dispatch')],
            'if false' => ['callee' => $callee, 'main' => $caller('push', "    if: false\n")],
            'needs' => ['callee' => $callee, 'main' => "on: push\njobs:\n  off:\n    if: false\n    steps: []\n  call:\n    needs: off\n    uses: ./.github/workflows/callee.yml\n"],
        ] as $name => $files) {
            $file = githubWorkflowsByPath($files)['.github/workflows/callee.yml'];
            expect($file['commands'])->toBe([], $name)
                ->and($file['uses'])->toBe([], $name)
                ->and($file['nonGating'][0]['why'] ?? '')->toContain('only when another workflow calls it')
                ->and($file['nonGatingUses'])->toBe(['shivammathur/setup-php@v2'], $name);
        }
    });

    test('a callee with an automatic trigger of its own keeps gating, and a chain is followed', function () use ($callee, $caller) {
        $own = str_replace("on:\n  workflow_call:\n", "on:\n  push:\n  workflow_call:\n", $callee);
        $middle = "on: workflow_call\njobs:\n  m:\n    uses: ./.github/workflows/callee.yml\n";
        $withOwn = githubWorkflowsByPath(['callee' => $own])['.github/workflows/callee.yml'];
        $chain = githubWorkflowsByPath(['callee' => $callee, 'middle' => $middle, 'main' => str_replace('callee.yml', 'middle.yml', $caller('push'))]);
        expect(array_column($withOwn['commands'], 'text'))->toBe(['vendor/bin/phpunit'])
            ->and(array_column($chain['.github/workflows/callee.yml']['commands'], 'text'))->toBe(['vendor/bin/phpunit'])
            ->and(array_column($chain['.github/workflows/middle.yml']['commands'], 'text'))->toBe([]);
    });

    test('two reusable workflows that call each other and nothing else are not gating', function () {
        $a = "on: workflow_call\njobs:\n  a:\n    uses: ./.github/workflows/b.yml\n    steps: []\n";
        $b = str_replace('b.yml', 'a.yml', $a) . "  run:\n    steps:\n      - run: vendor/bin/phpcs\n";
        $workflows = githubWorkflowsByPath(['a' => $a, 'b' => $b]);
        expect($workflows['.github/workflows/b.yml']['commands'])->toBe([])
            ->and($workflows['.github/workflows/b.yml']['nonGating'][0]['text'])->toBe('vendor/bin/phpcs');
    });
});
