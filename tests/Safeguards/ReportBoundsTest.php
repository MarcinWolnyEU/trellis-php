<?php

declare(strict_types=1);

use Trellis\Contract\Finding;
use Trellis\Safeguards\AgentHooks;
use Trellis\Safeguards\Bounded;
use Trellis\Safeguards\Budgets;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\Inspect;
use Trellis\Tests\Safeguards\Support\ChildInspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: the report stays small whatever a repository holds. A string is cut at 2 KiB, a list at its cap with an exact
// count of what is hidden, the findings by each source and once more together; and a CI command or composer script over a bound of
// the shell reader is unread, never read as if it had been read whole (the bounds themselves are in ShellSegmentsTest).

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
    ConfigText::resetBudget();
});

/** A composer.json whose one script runs `$n` shell scripts that do not exist: `$n` broken references. */
function reportBoundsMissingScripts(int $n): string
{
    return (string) json_encode(['scripts' => ['all' => array_map(static fn(int $i): string => "bash scripts/missing{$i}.sh", range(1, $n))]], JSON_PRETTY_PRINT);
}

/** The Claude settings with `$n` hook commands, each a shell script `scripts/h<i>.sh` that does not exist. */
function reportBoundsAgentHooks(int $n): string
{
    $hooks = array_map(static fn(int $i): array => ['command' => "bash scripts/h{$i}.sh"], range(1, $n));

    return (string) json_encode(['hooks' => ['PreToolUse' => [['hooks' => $hooks]]]]);
}

describe('the size of the report is bounded', function () {
    test('a string over 2 KiB is cut at a character boundary and marked, and a value that is not a string is kept', function () {
        expect(Bounded::text('short'))->toBe('short')
            ->and(strlen(Bounded::text(str_repeat('a', 5000))))->toBeLessThan(2100)
            ->and(Bounded::text(str_repeat('a', 5000)))->toEndWith('[2952 more bytes not shown]');
        $multibyte = Bounded::text(str_repeat("\u{20AC}", 2000));
        expect(mb_check_encoding($multibyte, 'UTF-8'))->toBeTrue()
            ->and(strlen($multibyte))->toBeLessThan(2100)
            ->and(Bounded::bound(['a' => ['b' => str_repeat('x', 3000)], 'n' => 5]))->toHaveKey('n', 5);
    });

    test('a string of exactly 2 KiB is kept whole, and one byte more is cut', function () {
        expect(Bounded::text(str_repeat('a', Bounded::MAX_TEXT)))->toBe(str_repeat('a', Bounded::MAX_TEXT))
            ->and(strlen(Bounded::text(str_repeat('a', Bounded::MAX_TEXT + 1))))->toBeGreaterThan(Bounded::MAX_TEXT);
    });

    test('a note over 2 KiB is cut and marked before the notes are joined', function () {
        $name = str_repeat('n', 5000);
        F::put($this->repo, 'composer.json', F::manifest([$name => 'git config core.hooksPath .githooks']));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['notes'])->toContain('more bytes not shown]')
            ->and(strlen($hook['notes']))->toBeLessThan(Bounded::MAX_TEXT + 200)
            ->and(strlen($hook['notes']))->toBeGreaterThan(Bounded::MAX_TEXT - 200);
    });

    test('facts.source of a short command is unchanged', function () {
        F::put($this->repo, 'composer.json', F::manifest(['check' => 'php scripts/check-coverage.php']));
        $finding = Inspect::inspectSafeguards($this->repo)['findings'][0];
        expect($finding['facts'])->toBe(['reference' => 'scripts/check-coverage.php', 'source' => 'php scripts/check-coverage.php']);
    });

    test('hundreds of unfollowed uses give a capped list in ci-pipeline and a fixed pointer elsewhere', function () {
        $jobs = '';
        for ($i = 0; $i < 300; $i++) {
            $jobs .= "  j{$i}:\n    uses: ./.github/actions/a{$i}\n";
        }
        F::put($this->repo, '.github/workflows/ci.yml', "on: push\njobs:\n{$jobs}");
        $results = F::results($this->repo);
        expect(strlen($results['ci-pipeline']['notes']))->toBeLessThan(2500)
            ->and($results['ci-pipeline']['notes'])->toContain('and 290 more construct(s) are not followed');
        foreach (['test-script', 'lint-script', 'typecheck-script', 'architecture-check', 'duplication-budget'] as $id) {
            expect(strlen($results[$id]['notes']))->toBeLessThan(200, $id)
                ->and($results[$id]['notes'])->toContain('may be reached through CI that was not read or not followed; see ci-pipeline');
        }
    });

    test('190 missing paths in one 1 MiB script give a report of bounded size, encoded in 128M', function () {
        $pad = str_repeat('x', 4800);
        $commands = array_map(static fn(int $i): string => "bash scripts/missing-{$i}.sh {$pad}", range(1, 190));
        $run = ChildInspect::run(static function (string $repo) use ($commands): void {
            file_put_contents($repo . '/composer.json', json_encode(['scripts' => ['all' => $commands]], JSON_UNESCAPED_SLASHES));
        });
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['seconds'])->toBeLessThan(60.0)
            ->and($run['reportBytes'])->toBeLessThan(2_000_000);
    });

    test('an agent-hooks file of 50 long hook commands, just under its 256 KiB cap, gives a report of bounded size', function () {
        $pad = str_repeat('x', 5000);
        $hooks = array_map(static fn(int $i): array => ['command' => "bash scripts/missing-{$i}.sh {$pad}"], range(1, 50));
        F::put($this->repo, '.claude/settings.json', json_encode(['hooks' => ['PreToolUse' => [['hooks' => $hooks]]]]));
        $report = json_encode(Inspect::inspectSafeguards($this->repo), JSON_THROW_ON_ERROR);
        expect(strlen($report))->toBeLessThan(2_000_000)
            ->and($report)->toContain('more bytes not shown');
    });
});

describe('what a result lists is capped: every "and N more" equals what is hidden, and the level still counts every match', function () {
    $cases = [250, 300, 400];

    test('Bounded keeps the first 100 surfaces, counts the rest and keeps the highest dropped level', function () {
        $surfaces = new Bounded();
        for ($i = 0; $i < 150; $i++) {
            $surfaces->add(['level' => 'configured', 'locations' => [['path' => "f{$i}"]], 'notes' => [], 'findings' => []]);
        }
        $surfaces->add(['level' => 'structurally-wired', 'locations' => [['path' => 'wired']], 'notes' => [], 'findings' => []]);
        $all = $surfaces->all();
        expect(count($all))->toBe(Bounded::MAX_SURFACES + 1)
            ->and($surfaces->hasWired())->toBeTrue()
            ->and($all[Bounded::MAX_SURFACES]['level'])->toBe('structurally-wired')
            ->and($all[Bounded::MAX_SURFACES]['hidden'])->toBe(['matches' => 51, 'locations' => 51, 'notes' => 0]);
    });

    test('a wired match after 300 configured ones still wires the safeguard', function () {
        $commands = array_map(static fn(int $i): string => "vendor/bin/phpunit --filter T{$i} || true", range(1, 300));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([...$commands, 'vendor/bin/phpunit --testsuite last']));
        $result = ($this->result)('test-script');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and(count($result['locations']))->toBeLessThanOrEqual(Bounded::MAX_LOCATIONS + 1);
    });

    test('composer scripts over the cap count the locations and the notes that are not listed', function () use ($cases) {
        foreach ($cases as $n) {
            $scripts = [];
            foreach (range(1, $n) as $i) {
                $scripts["t{$i}"] = "vendor/bin/phpunit --filter T{$i}";
            }
            F::put($this->repo, 'composer.json', json_encode(['scripts' => $scripts], JSON_PRETTY_PRINT));
            $result = ($this->result)('test-script');
            expect(count($result['locations']))->toBe(Bounded::MAX_LOCATIONS)
                ->and($result['notes'])->toContain('and ' . ($n - Bounded::MAX_LOCATIONS) . ' more locations are not listed')
                ->and($result['notes'])->toContain('and ' . ($n - Bounded::MAX_NOTES) . ' more notes are not listed');
        }
    });

    test('CI lines that run a check directly, non-gating lines and CI surfaces each count what is not listed', function () use ($cases) {
        foreach ($cases as $n) {
            F::put($this->repo, '.github/workflows/ci.yml', ChildInspect::workflow(array_map(static fn(int $i): string => "vendor/bin/phpunit --filter T{$i}", range(1, $n))));
            $direct = ($this->result)('test-script');
            F::put($this->repo, '.github/workflows/ci.yml', ChildInspect::workflow(array_map(static fn(int $i): string => "vendor/bin/phpunit --filter T{$i} || true", range(1, $n))));
            $masked = ($this->result)('test-script');
            F::put($this->repo, '.github/workflows/ci.yml', ChildInspect::workflow(array_map(static fn(int $i): string => "composer audit;composer validate #{$i}", range(1, $n))));
            $audit = ($this->result)('security-check');
            expect(count($direct['locations']))->toBe(Bounded::MAX_SURFACES)
                ->and($direct['notes'])->toContain('and ' . ($n - Bounded::MAX_SURFACES) . ' more CI lines run it')
                ->and(count($masked['locations']))->toBe(Bounded::MAX_SURFACES)
                ->and($masked['notes'])->toContain('and ' . ($n - Bounded::MAX_SURFACES) . ' more locations are not listed')
                ->and($masked['notes'])->toContain('and ' . ($n - Bounded::MAX_NOTES) . ' more notes are not listed')
                ->and($audit['notes'])->toContain('and ' . ($n - Bounded::MAX_SURFACES) . ' more locations are not listed')
                ->and($audit['notes'])->toContain('and ' . ($n - Bounded::MAX_NOTES) . ' more notes are not listed');
        }
    });

    test('300 non-gating check actions are counted exactly, and the level is computed from all of them', function () {
        foreach (range(1, 300) as $i) {
            F::put($this->repo, ".github/workflows/w{$i}.yml", F::workflowOfSteps("      - uses: php-actions/phpstan@v1\n        continue-on-error: true\n"));
        }
        $result = ($this->result)('typecheck-script');
        expect($result['evidence'])->toBe('configured')
            ->and(count($result['locations']))->toBe(Bounded::MAX_SURFACES)
            ->and($result['notes'])->toContain('and 200 more locations are not listed')
            ->and($result['notes'])->toContain('and 260 more notes are not listed');
        // one gating action after the cap still wires
        F::put($this->repo, '.github/workflows/z.yml', F::workflowOfSteps("      - uses: php-actions/phpstan@v1\n"));
        expect(($this->result)('typecheck-script')['evidence'])->toBe('structurally-wired');
    });

    test('300 workflow files give 300 locations, of which 200 are listed', function () {
        foreach (range(1, 300) as $i) {
            F::put($this->repo, ".github/workflows/w{$i}.yml", ChildInspect::workflow(['vendor/bin/phpunit']));
        }
        $pipeline = ($this->result)('ci-pipeline');
        expect(count($pipeline['locations']))->toBe(Bounded::MAX_LOCATIONS)
            ->and($pipeline['notes'])->toContain('and 100 more locations are not listed');
    });
});

describe('findings are capped by their source and once more together, with one summary that counts the rest', function () {
    test('the composer scripts list the cap and one summary that counts the rest', function () {
        F::put($this->repo, 'composer.json', reportBoundsMissingScripts(250));
        $findings = Budgets::findBrokenScriptReferences(Context::loadSafeguardContext($this->repo));
        expect(count($findings))->toBe(Bounded::MAX_FINDINGS + 1)
            ->and(end($findings)['summary'])->toBe('and 50 more broken references are not listed');
    });

    test('the agent hooks list the cap and one summary that counts the rest', function () {
        F::put($this->repo, '.claude/settings.json', reportBoundsAgentHooks(250));
        $evidence = AgentHooks::inspectAgentHooks(Context::loadSafeguardContext($this->repo));
        expect(count($evidence['findings']))->toBe(Bounded::MAX_FINDINGS + 1)
            ->and(end($evidence['findings'])['summary'])->toBe('and 50 more broken references are not listed');
    });

    test('the inspection of one script with more references than the cap lists the cap and counts the rest', function () {
        foreach ([250, 400] as $n) {
            F::put($this->repo, 'composer.json', reportBoundsMissingScripts($n));
            $findings = Inspect::inspectSafeguards($this->repo)['findings'];
            expect(count($findings))->toBe(Bounded::MAX_FINDINGS + 1)
                ->and(end($findings)['summary'])->toBe('and ' . ($n - Bounded::MAX_FINDINGS) . ' more broken references are not listed');
        }
    });

    test('3000 scripts with one broken reference each are capped at 200 findings and a summary, valid against the contract', function () {
        $scripts = [];
        for ($i = 0; $i < 3000; $i++) {
            $scripts["s{$i}"] = "bash scripts/missing-{$i}.sh";
        }
        F::put($this->repo, 'composer.json', F::manifest($scripts));
        $findings = Inspect::inspectSafeguards($this->repo)['findings'];
        $summary = array_values(array_filter($findings, static fn(array $f): bool => str_contains($f['summary'], 'more broken references')));
        expect(count($findings))->toBeLessThanOrEqual(Bounded::MAX_FINDINGS + 1)
            ->and($summary)->toHaveCount(1)
            ->and(fn() => Finding::finding()->parse($summary[0]))->not->toThrow(Throwable::class);
    });

    test('findings of several sources are capped together, with one summary that counts them all', function () {
        F::put($this->repo, '.claude/settings.json', reportBoundsAgentHooks(150));
        F::put($this->repo, 'composer.json', reportBoundsMissingScripts(150));
        $findings = Inspect::inspectSafeguards($this->repo)['findings'];
        $summaries = array_filter($findings, static fn(array $f): bool => isset($f['facts']['notListed']));
        expect(count($findings))->toBe(Bounded::MAX_FINDINGS + 1)
            ->and($summaries)->toHaveCount(1)
            ->and(end($findings)['summary'])->toBe('and 100 more broken references are not listed');
    });

    test('the note of the agent hooks counts every broken reference, not the findings listed', function () {
        F::put($this->repo, '.claude/settings.json', reportBoundsAgentHooks(250));
        F::put($this->repo, 'scripts/h1.sh', '#');
        expect(($this->result)('agent-hooks')['notes'])->toContain('1 hook command(s) verified; 249 broken reference(s)');
    });
});

describe('a command with too many invocations or too much work is unread, whatever it found', function () {
    // one command either way: `$artisan` commands and a test run in a chain, or `$runs` test runs in a group whose status is discarded
    $steps = static fn(int $artisan): string => implode(' && ', [...array_map(static fn(int $i): string => "php artisan cmd{$i}", range(1, $artisan)), 'vendor/bin/phpunit']);
    $masked = static fn(int $runs): string => '(' . implode('; ', array_map(static fn(int $i): string => "vendor/bin/phpunit --g{$i}", range(1, $runs))) . ') || true';

    test('nine artisan steps and a phpunit run are wired, as is a command with 60 invocations', function () use ($steps) {
        foreach ([9, 60] as $artisan) {
            F::put($this->repo, '.github/workflows/ci.yml', F::workflow([$steps($artisan)]));
            F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
            expect(($this->result)('test-script')['evidence'])->toBe('structurally-wired');
        }
    });

    test('a CI command with more than 64 invocations makes the pipeline unknown, with a note', function () use ($steps) {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([$steps(70)]));
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        $pipeline = ($this->result)('ci-pipeline');
        expect($pipeline['evidence'])->toBe('unknown')
            ->and($pipeline['notes'])->toContain('.github/workflows/ci.yml')
            ->and($pipeline['notes'])->toContain('has too many invocations or is too complex; not read')
            ->and(($this->result)('test-script')['evidence'])->not->toBe('structurally-wired');
    });

    test('a composer script with such a command is not read, makes the check unknown and is named', function (array $scripts) {
        F::put($this->repo, 'composer.json', F::manifest($scripts));
        $result = ($this->result)('test-script');
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain("composer.json script 'big' is not read (a command has too many invocations or is too complex; not read); it may be the test check");
    })->with([
        '70 commands and a check in a chain, beside a test script' => [['big' => $steps(70), 'test' => 'vendor/bin/phpunit']],
        '70 checks in a group whose status is discarded' => [['big' => $masked(70)]],
    ]);
});
