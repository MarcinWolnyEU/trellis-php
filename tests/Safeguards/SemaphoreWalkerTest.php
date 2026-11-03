<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConditions;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\SemaphoreWhen;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// The commands SemaphoreWalker reads from the pipelines under .semaphore/ as gating: jobs and prologues, skipped blocks, the
// pipelines a promotion leads to (by hand or automatically), and what a `when` can be in the runs Semaphore makes. The describe that
// lifts the credit gate pins what the walk gives when the status model alone decides the credit.
// No upstream test: SemaphoreWalker has no upstream file.

/** @return array<string, mixed> the entry read from a .semaphore/semaphore.yml */
function semaphoreEntry(string $yaml): array
{
    return Entries::at('.semaphore/semaphore.yml', 'Semaphore', $yaml);
}

/** @return list<array<string, mixed>> the entries of the Semaphore pipelines of a repository, in the order they are reached */
function semaphoreEntries(string $repo): array
{
    return array_values(array_filter(CiConfigs::load($repo, []), static fn(array $e): bool => $e['provider'] === 'Semaphore'));
}

// every test starts with an unspent YAML budget
beforeEach(fn() => ConfigText::resetBudget());

describe('walk', function () {
    test('reads job commands, the task prologue and the global prologue, not the epilogue', function () {
        $entry = semaphoreEntry(implode("\n", [
            'global_job_config:',
            '  prologue:',
            '    commands:',
            '      - checkout',
            'blocks:',
            '  - name: Test',
            '    task:',
            '      prologue:',
            '        commands:',
            '          - composer install',
            '      jobs:',
            '        - name: unit',
            '          commands:',
            '            - vendor/bin/phpunit',
            '      epilogue:',
            '        always:',
            '          commands:',
            '            - vendor/bin/pest',
            '        commands:',
            '          - vendor/bin/psalm',
        ]));
        expect($entry['commands'])->toBe([
            ['text' => 'checkout', 'line' => 4],
            ['text' => 'composer install', 'line' => 10],
            ['text' => 'vendor/bin/phpunit', 'line' => 14],
        ]);
    });

    test('records commands_file as an external and reads no file for it', function () {
        $entry = semaphoreEntry("blocks:\n  - task:\n      jobs:\n        - commands_file: run.sh\n");
        expect($entry['externals'])->toBe(['commands_file:'])
            ->and($entry['commands'])->toBe([]);
    });
});

describe('walk: skipped blocks and jobs', function () {
    test('a block with a literal skip.when is not read, a conditional skip is', function () {
        // `skip:` is a key of a block, not of a job; a job with it is not read as one that gates
        $entry = semaphoreEntry(implode("\n", [
            'blocks:',
            '  - name: skipped block',
            '    skip:',
            '      when: "true"',
            '    task:',
            '      jobs:',
            '        - commands: [vendor/bin/phpunit]',
            '  - name: conditional',
            '    skip:',
            '      when: "branch = \'main\'"',
            '    task:',
            '      jobs:',
            '        - commands: [vendor/bin/phpcs]',
            '  - name: mixed',
            '    task:',
            '      jobs:',
            '        - skip: {when: "true"}',
            '          commands: [vendor/bin/pest]',
            '        - commands: [vendor/bin/psalm]',
        ]));
        expect(array_column($entry['commands'], 'text'))->toBe(['vendor/bin/phpcs', 'vendor/bin/psalm'])
            ->and(array_column($entry['nonGating'], 'why', 'text')['vendor/bin/pest'])->toBe('the key skip: is not one that is read');
    });
});

describe('walk: promotions', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
        $this->result = fn(string $id): array => F::result($this->repo, $id);
    });

    afterEach(function () {
        TempDir::remove($this->repo);
    });

    test('follows promotions[].pipeline_file structurally, cycle-safe and guarded', function () {
        // files Semaphore accepts (`version`, `agent`, a name for each promotion): a file it refuses promotes nothing
        F::put($this->repo, '.semaphore/semaphore.yml', "promotions:\n  - name: a\n    pipeline_file: deploy.yml\n    auto_promote: {when: true}\n  - name: b\n    pipeline_file: semaphore.yml\n    auto_promote_on: [{result: passed}]\n  - name: c\n    pipeline_file: ../escape.yml\n    auto_promote: {when: true}\n  - name: d\n    pipeline_file: /abs.yml\n    auto_promote: {when: true}\n  - name: e\n    pipeline_file: manual.yml\nblocks:\n  - task:\n      jobs:\n        - commands: [echo root]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        F::put($this->repo, '.semaphore/deploy.yml', "promotions:\n  - name: back\n    pipeline_file: semaphore.yml\n    auto_promote: {when: true}\nblocks:\n  - task:\n      jobs:\n        - commands: [echo deploy]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        F::put($this->repo, 'escape.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [echo escape]\n");
        // promoted by hand: the file is read, and its commands do not gate
        F::put($this->repo, '.semaphore/manual.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [echo manual]\n");
        $entries = semaphoreEntries($this->repo);
        expect(array_column($entries, 'path'))->toBe(['.semaphore/semaphore.yml', '.semaphore/deploy.yml', '.semaphore/manual.yml'])
            ->and(array_column($entries[1]['commands'], 'text'))->toBe(['echo deploy'])
            ->and($entries[2]['commands'])->toBe([])
            ->and(array_column($entries[2]['nonGating'], 'text'))->toBe(['echo manual']);
    });

    test('does not follow a pipeline_file written inside a block scalar', function () {
        F::put($this->repo, '.semaphore/semaphore.yml', "note: |\n  pipeline_file: deploy.yml\nblocks: []\n");
        F::put($this->repo, '.semaphore/deploy.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [echo deploy]\n");
        expect(array_column(CiConfigs::load($this->repo, []), 'path'))->toBe(['.semaphore/semaphore.yml']);
    });

    test('a promotion with auto_promote_on or auto_promote is automatic, a plain one is by hand', function () {
        // the walker is the unit under test: a file Semaphore refuses would promote nothing
        $parsed = CiConfigs::parseYamlFile('.semaphore/semaphore.yml', 'Semaphore', "promotions:\n  - pipeline_file: a.yml\n    auto_promote_on: [{result: passed}]\n  - pipeline_file: b.yml\n    auto_promote: {when: true}\n  - pipeline_file: c.yml\n", refuse: false);
        expect($parsed['follow'])->toBe([['file' => 'a.yml', 'manual' => false], ['file' => 'b.yml', 'manual' => false], ['file' => 'c.yml', 'manual' => true]]);
    });

    test('a check of a pipeline promoted by hand is configured, with the note; one of an automatic promotion is wired', function () {
        // files Semaphore accepts: `version`, `agent`, at least one block; a `when` in Semaphore's own language, a string in single quotes
        F::put($this->repo, '.semaphore/semaphore.yml', "promotions:\n  - name: manual\n    pipeline_file: manual.yml\n  - name: auto\n    pipeline_file: auto.yml\n    auto_promote:\n      when: branch = 'main'\nblocks: [{task: {jobs: [{commands: [echo]}]}}]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        F::put($this->repo, '.semaphore/manual.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpunit]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        F::put($this->repo, '.semaphore/auto.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpcs]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
        $manual = ($this->result)('test-script');
        expect($manual['evidence'])->toBe('configured')
            ->and($manual['notes'])->toContain('(the pipeline is a manual promotion)')
            ->and(($this->result)('lint-script')['evidence'])->toBe('structurally-wired');
    });

    test('a file reached from a manual promotion stays manual, and what it promotes is manual too', function () {
        F::put($this->repo, '.semaphore/semaphore.yml', "promotions:\n  - pipeline_file: m.yml\n");
        F::put($this->repo, '.semaphore/m.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpunit]\npromotions:\n  - pipeline_file: c.yml\n    auto_promote: {when: true}\n");
        F::put($this->repo, '.semaphore/c.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpcs]\n");
        $entries = semaphoreEntries($this->repo);
        expect(array_column($entries, 'path'))->toBe(['.semaphore/semaphore.yml', '.semaphore/m.yml', '.semaphore/c.yml'])
            ->and($entries[1]['commands'])->toBe([])
            ->and($entries[2]['commands'])->toBe([])
            ->and(array_column($entries[2]['nonGating'], 'text'))->toBe(['vendor/bin/phpcs']);
    });

    test('a file promoted both by hand and automatically gates, whatever the order', function () {
        foreach (['manual-first' => "  - name: m\n    pipeline_file: x.yml\n  - name: a\n    pipeline_file: x.yml\n    auto_promote: {when: true}\n", 'auto-first' => "  - name: a\n    pipeline_file: x.yml\n    auto_promote: {when: true}\n  - name: m\n    pipeline_file: x.yml\n"] as $order => $promotions) {
            TempDir::remove($this->repo);
            $this->repo = TempDir::create('trellis-safeguards-');
            // files Semaphore accepts (`version`, `agent`, named promotions): a file it refuses promotes nothing
            F::put($this->repo, '.semaphore/semaphore.yml', "promotions:\n" . $promotions . "version: v1.0\nagent: {machine: {type: e1-standard-2}}\nblocks: [{task: {jobs: [{commands: [echo]}]}}]\n");
            F::put($this->repo, '.semaphore/x.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpunit]\npromotions:\n  - name: y\n    pipeline_file: y.yml\n    auto_promote: {when: true}\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
            F::put($this->repo, '.semaphore/y.yml', "blocks:\n  - task:\n      jobs:\n        - commands: [vendor/bin/phpcs]\nversion: v1.0\nagent: {machine: {type: e1-standard-2}}\n");
            $entries = semaphoreEntries($this->repo);
            expect(array_column($entries[1]['commands'], 'text'))->toBe(['vendor/bin/phpunit'], $order)
                ->and(array_column($entries[2]['commands'], 'text'))->toBe(['vendor/bin/phpcs'], $order);
            expect(($this->result)('test-script')['evidence'])->toBe('structurally-wired', $order);
        }
    });
});

describe('walk: promotions, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a promotion whose auto_promote is false or has when "false" is by hand', function () {
        $forms = [
            'auto_promote: false' => true,
            "auto_promote:\n      when: \"false\"" => true,
            "auto_promote:\n      when: \"branch = 'main'\"" => false,
            'auto_promote_on: [{result: passed}]' => false,
            'name: p' => true,
        ];
        foreach ($forms as $form => $manual) {
            $parsed = CiConfigs::parseYamlFile('.semaphore/semaphore.yml', 'Semaphore', "version: v1.0\npromotions:\n  - pipeline_file: deploy.yml\n    {$form}\n", refuse: false);
            expect($parsed['follow'][0]['manual'])->toBe($manual, $form);
        }
    });
});

describe('when: what a condition can be in the runs Semaphore makes', function () {
    test('a run is for a branch, a tag or a pull request, and =~ never matches the empty text', function () {
        $cases = [
            "tag =~ '.*' and branch = 'main'" => CiConditions::CAN_BE_FALSE,
            "branch =~ '.*' and tag =~ '.*'" => CiConditions::CAN_BE_FALSE,
            "(branch = 'a' or branch = 'b') and tag = 'c'" => CiConditions::CAN_BE_FALSE,
            "branch = 'a' or branch = 'b' and tag = 'c'" => CiConditions::UNREAD,
            "pull_request !~ 'x'" => CiConditions::UNREAD,
            "branch !~ '.*'" => CiConditions::EITHER,
            "branch = 'main' or tag =~ '^v'" => CiConditions::EITHER,
            "'false'" => CiConditions::CAN_BE_FALSE,
            'true' => CiConditions::CAN_BE_TRUE,
            "change_in('/src')" => CiConditions::UNREAD,
            "result = 'passed'" => CiConditions::UNREAD,
            "Branch = 'main'" => CiConditions::UNREAD,
            'branch = "main"' => CiConditions::UNREAD,
            "not branch = 'main'" => CiConditions::UNREAD,
            "branch = ''" => CiConditions::UNREAD,
        ];
        foreach ($cases as $when => $bits) {
            expect(SemaphoreWhen::bits($when))->toBe($bits, $when);
        }
        expect(SemaphoreWhen::bits(false))->toBe(CiConditions::CAN_BE_FALSE)
            ->and(SemaphoreWhen::bits(null))->toBe(CiConditions::UNREAD)
            ->and(SemaphoreWhen::bits(['branch']))->toBe(CiConditions::UNREAD);
    });
});
