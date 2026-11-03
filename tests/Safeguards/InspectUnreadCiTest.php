<?php

declare(strict_types=1);

use Trellis\Safeguards\CiIssue;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\Inspect;
use Trellis\Safeguards\YamlCost;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Safeguards\Support\Steps;
use Trellis\Tests\Support\TempDir;

// No upstream test: CI that was not read or not followed is named, and a result that found no reference in
// the CI that was read says so instead of claiming there is none; a CI file refused for a limit reads
// `unknown`. End to end through Inspect::inspectSafeguards.

/** The note of a result whose check may run in CI that the inspection did not read or did not follow. */
const UNREAD_CI_NOTE = 'the check may be reached through CI that was not read or not followed; see ci-pipeline';

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('unread and not-followed CI is named, and no reference is claimed absent', function () {
    test('a configured script, budget and tool say that CI was not read, not that no CI references them', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'phpunit', 'arch' => 'deptrac analyse', 'dups' => 'phpcpd src']));
        F::put($this->repo, '.jscpd.json', "{\"threshold\": 2}\n");
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: [composer test\n");
        foreach (['test-script', 'architecture-check', 'duplication-budget'] as $id) {
            $result = ($this->result)($id);
            expect($result['evidence'])->toBe('configured', $id)
                ->and($result['notes'])->toContain(UNREAD_CI_NOTE)
                ->and($result['notes'])->not->toContain('no CI workflow references the script');
        }
    });

    test('a configured script names CI that is not followed', function (string $path, string $content, string $external) {
        F::put($this->repo, 'composer.json', F::manifest(['lint' => 'phpcs']));
        F::put($this->repo, $path, $content);
        $result = ($this->result)('lint-script');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain(UNREAD_CI_NOTE)
            ->and($result['notes'])->not->toContain('no CI workflow references the script')
            ->and($result['notes'])->toContain('no CI file that was read references the script');
        expect(($this->result)('ci-pipeline')['notes'])->toContain("{$path}: {$external} is not followed");
    })->with([
        'a GitLab include' => ['.gitlab-ci.yml', "include:\n  - local: ci/lint.yml\nt:\n  script: echo ok\n", 'include:'],
        'a local composite action' => ['.github/workflows/ci.yml', F::workflowOfSteps("      - uses: ./.github/actions/ci\n"), 'uses: ./.github/actions/ci'],
    ]);

    test('a configured hook config names a scripted Jenkinsfile that was not read', function () {
        F::put($this->repo, 'grumphp.yml', "grumphp:\n  tasks: {}\n");
        F::put($this->repo, 'Jenkinsfile', "node {\n  sh 'vendor/bin/grumphp run'\n}\n");
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('configured')
            ->and($hook['notes'])->toContain(UNREAD_CI_NOTE)
            ->and($hook['notes'])->not->toContain('reference found in scripts or CI')
            ->and($hook['notes'])->toContain('reference found in scripts or the CI that was read');
    });

    test('an over-size CI file and a scripted Jenkinsfile are named by ci-pipeline, and a wired result gets no note', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'phpunit', 'lint' => 'phpcs']));
        F::put($this->repo, '.travis.yml', "script: composer lint\n# " . str_repeat('x', 1048576) . "\n");
        F::put($this->repo, 'Jenkinsfile', "node {\n  sh 'composer test'\n}\n");
        $test = ($this->result)('test-script');
        expect($test['notes'])->toContain(UNREAD_CI_NOTE)
            ->and($test['notes'])->not->toContain('.travis.yml');
        $pipeline = ($this->result)('ci-pipeline')['notes'];
        expect($pipeline)->toContain('.travis.yml: exceeds the 1048576-byte limit; not read; its commands are unverified')
            ->and($pipeline)->toContain('Jenkinsfile: scripted pipeline');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test']));
        expect(($this->result)('test-script')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('test-script')['notes'])->not->toContain('not read or not followed');
    });

    // ci-pipeline names the file itself, and agent-hooks and a repository without a hook config have nothing a CI could run.
    test('every absent result names the unread file, except ci-pipeline, agent-hooks and an absent pre-commit-hook', function () {
        F::put($this->repo, 'Jenkinsfile', "node {\n  sh 'vendor/bin/phpunit'\n}\n");
        foreach (Inspect::SAFEGUARD_IDS as $id) {
            $result = ($this->result)($id);
            if (in_array($id, ['ci-pipeline', 'agent-hooks', 'pre-commit-hook'], true)) {
                expect($result['notes'] ?? '')->not->toContain('not read or not followed', $id)
                    ->and($result['notes'] ?? '')->not->toContain('may be reached through CI', $id);
                continue;
            }
            expect($result['evidence'])->toBe('absent', $id)
                ->and($result['notes'])->toContain(UNREAD_CI_NOTE);
        }
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('absent');
    });

    test('a CI file that does not parse wires nothing, and ci-pipeline says why', function (string $path, string $content) {
        F::put($this->repo, $path, $content);
        $results = F::results($this->repo);
        expect($results['test-script']['evidence'])->toBe('absent')
            ->and($results['test-script']['notes'])->toContain('see ci-pipeline')
            ->and($results['ci-pipeline']['evidence'])->toBe('unknown')
            ->and($results['ci-pipeline']['notes'])->toContain("{$path}: not parseable YAML");
    })->with([
        'a GitHub workflow, after a step that runs a check' => ['.github/workflows/ci.yml', "jobs:\n  a:\n    steps:\n      - run: vendor/bin/phpunit\n      - run: [unclosed\n"],
        'a GitLab file' => ['.gitlab-ci.yml', "t:\n  script: [composer test\n"],
    ]);

    test('the note is absent when every CI file was read', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'phpunit']));
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: echo hi\n");
        expect(($this->result)('test-script')['notes'])->not->toContain('not read');
    });

    test('a wired result carries no note', function () {
        F::put($this->repo, 'composer.json', F::manifest(['lint' => 'phpcs']));
        // a local include that exists is read; a missing one would cost the file its credit
        F::put($this->repo, 'x.yml', "variables:\n  A: \"1\"\n");
        F::put($this->repo, '.gitlab-ci.yml', "include: x.yml\nt:\n  script: composer lint\n");
        $result = ($this->result)('lint-script');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->not->toContain('may be reached through CI');
    });

    test('ci-pipeline at configured does not carry the unread-CI note, though a file has externals', function () {
        F::put($this->repo, '.gitlab-ci.yml', "include: x.yml\nt:\n  script: echo ok\n");
        $pipeline = ($this->result)('ci-pipeline');
        expect($pipeline['evidence'])->toBe('configured')
            ->and($pipeline['notes'])->not->toContain('may be reached through CI')
            ->and($pipeline['notes'])->toContain('.gitlab-ci.yml: include: is not followed');
    });

    test('a local reusable workflow is read, so it is not listed as not followed', function () {
        F::put($this->repo, '.github/workflows/ci.yml', "on: push\njobs:\n  a:\n    uses: ./.github/workflows/lint.yml\n  b:\n    uses: ./.github/actions/setup\n  c:\n    uses: org/repo/.github/workflows/x.yml@main\n");
        F::put($this->repo, '.github/workflows/lint.yml', "on: workflow_call\njobs:\n  l:\n    runs-on: ubuntu-latest\n    steps:\n      - run: vendor/bin/phpcs\n");
        $notes = ($this->result)('ci-pipeline')['notes'];
        expect($notes)->not->toContain('uses: ./.github/workflows/lint.yml is not followed')
            ->and($notes)->toContain('uses: ./.github/actions/setup is not followed')
            ->and($notes)->toContain('uses: org/repo/.github/workflows/x.yml@main is not followed')
            ->and(($this->result)('lint-script')['evidence'])->toBe('structurally-wired');
    });
});

describe('a CI file refused for a limit reads unknown, not absent, by the status model alone', function () {
    // The credit gate is lifted: the status model under it reads these scripts alone, and its limits are what refuse them.
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('40 KB of ( … ) in ten lines: the whole inspection reads the file unknown, fast, with the reason', function () {
        $body = implode("\n", [
            'set +e', ...array_fill(0, 10, str_repeat('( ', 1000)), 'vendor/bin/phpstan analyse || exit 1', ...array_fill(0, 10, str_repeat(') ', 1000)), 'echo done',
        ]);
        F::put($this->repo, '.github/workflows/ci.yml', Steps::workflow($body));
        $start = microtime(true);
        $ci = ($this->result)('ci-pipeline');
        expect(microtime(true) - $start)->toBeLessThan(30.0)
            ->and($ci['evidence'])->toBe('unknown')
            ->and($ci['notes'])->toContain('a script nests compound commands deeper than 256 levels');
    });

    test('a script nested 300 compounds deep makes an id that did not find its check unknown, not absent', function () {
        $body = str_repeat("(\n", 300) . Steps::CHECK . "\n" . str_repeat(")\n", 300) . 'echo done';
        F::put($this->repo, '.github/workflows/ci.yml', Steps::workflow($body));
        $levels = array_column(Inspect::inspectSafeguards($this->repo)['results'], 'evidence', 'id');
        expect($levels['ci-pipeline'])->toBe('unknown')
            ->and($levels['typecheck-script'])->toBe('unknown')
            ->and($levels['agent-hooks'])->toBe('absent');
    });

    test('a GitLab file the YAML budget refuses leaves the checks unknown, not absent', function () {
        F::put($this->repo, '.gitlab-ci.yml', "a:\n  script:\n" . str_repeat("    - echo hello world filler filler filler filler\n", 12_000));
        $levels = array_column(Inspect::inspectSafeguards($this->repo)['results'], 'evidence', 'id');
        expect($levels['typecheck-script'])->toBe('unknown')
            ->and($levels['test-script'])->toBe('unknown');
    });

    test('every message a producer builds is classified as a limit, and the others are not', function () {
        foreach ([CiIssue::overSize(1024), CiIssue::TOO_LARGE . 'x', CiIssue::COMMAND_BUDGET . '1', CiIssue::BYTE_BUDGET . '1-byte budget', 'not parseable YAML: ' . YamlCost::TOO_COMPLEX, CiIssue::COMMAND_PREFIX . 'is over 16384 bytes; not read'] as $issue) {
            expect(CiIssue::isLimit($issue))->toBeTrue($issue);
        }
        foreach (['not parseable YAML: several YAML documents', 'scripted pipeline: arbitrary Groovy is not read', 'not read: the file is not valid UTF-8, which a CI service refuses'] as $issue) {
            expect(CiIssue::isLimit($issue))->toBeFalse($issue);
        }
    });
});
