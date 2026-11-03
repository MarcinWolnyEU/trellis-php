<?php

declare(strict_types=1);

use Trellis\Safeguards\CommandSurfaces;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\SafeguardContext;
use Trellis\Safeguards\Shell;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: CommandSurfaces has no upstream file. The surfaces of a
// command a matcher recognizes: the scripts and CI steps that run it and gate,
// and the ones that run it where it cannot gate.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-surfaces-');
    $this->collect = fn(): array => CommandSurfaces::collect(
        Context::loadSafeguardContext($this->repo),
        static fn(string $command): bool => str_contains($command, 'marker-tool'),
        static fn(array $script, ?array $via): string => $via === null
            ? "script {$script['name']} unreached"
            : "script {$script['name']} via " . implode('>', $via['chain']),
        static fn(string $path, int $line): string => "ci {$path}:{$line}",
    );
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('collect', function () {
    test('returns nothing when no script or CI step matches', function () {
        F::put($this->repo, 'composer.json', F::manifest(['build' => 'echo build']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['echo hi']));
        expect(($this->collect)())->toBe([]);
    });

    test('reports an unreached script as configured at its line', function () {
        F::put($this->repo, 'composer.json', F::manifest(['tool' => 'marker-tool --x']));
        expect(($this->collect)())->toBe([[
            'level' => 'configured',
            'locations' => [['path' => 'composer.json', 'range' => ['start' => ['line' => 4], 'end' => ['line' => 4]]]],
            'notes' => ['script tool unreached'],
            'findings' => [],
        ]]);
    });

    test('reports a CI-reached script as wired with its reach and each matching CI step as wired', function () {
        F::put($this->repo, 'composer.json', F::manifest(['tool' => 'marker-tool', 'ci' => ['@tool']]));
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script:\n    - composer ci\n    - marker-tool --direct\n");
        $surfaces = ($this->collect)();
        expect(array_column($surfaces, 'level'))->toBe(['structurally-wired', 'structurally-wired'])
            ->and($surfaces[0]['notes'])->toBe(['script tool via ci'])
            ->and($surfaces[1]['notes'])->toBe(['ci .gitlab-ci.yml:4'])
            ->and($surfaces[1]['locations'])->toBe([['path' => '.gitlab-ci.yml', 'range' => ['start' => ['line' => 4], 'end' => ['line' => 4]]]]);
    });

    test('leaves out the non-gating surfaces once a gating one is wired', function () {
        $workflows = [[
            'path' => 'ci.yml',
            'commands' => [['text' => 'vendor/bin/phpunit', 'line' => 2]],
            'uses' => [],
            'nonGating' => [['text' => 'vendor/bin/phpunit --y', 'line' => 5, 'why' => 'when: manual']],
        ]];
        $collect = static fn(array $workflows): array => CommandSurfaces::collect(
            new SafeguardContext('/nonexistent', null, $workflows),
            static fn(string $command): bool => Shell::recognizeCheck($command) === 'test',
            static fn(array $script, ?array $via): string => 'script',
            static fn(string $path, int $line): string => "{$path}:{$line}",
            'test',
        );
        expect(array_column($collect($workflows), 'level'))->toBe(['structurally-wired']);
        $workflows[0]['commands'] = [];
        expect(array_column($collect($workflows), 'level'))->toBe(['configured']);
    });
});

describe('nonGating', function () {
    test('lists masked and collected non-gating commands, and never one that gates', function () {
        $workflows = [[
            'path' => '.gitlab-ci.yml',
            'commands' => [['text' => 'vendor/bin/phpunit', 'line' => 2], ['text' => 'vendor/bin/phpunit --x || true', 'line' => 3]],
            'uses' => [],
            'nonGating' => [['text' => 'vendor/bin/phpunit --y', 'line' => 5, 'why' => 'when: manual'], ['text' => 'echo hi', 'line' => 6, 'why' => 'when: manual']],
        ]];
        $ctx = new SafeguardContext('/nonexistent', null, $workflows);
        $matches = static fn(string $command): bool => Shell::recognizeCheck($command) === 'test';
        $surfaces = CommandSurfaces::nonGating($ctx, $matches, 'test');
        expect(array_map(static fn(array $s): int => $s['locations'][0]['range']['start']['line'], $surfaces))->toBe([3, 5])
            ->and($surfaces[1]['notes'])->toBe(['test: .gitlab-ci.yml runs it but it does not gate (when: manual)'])
            ->and($surfaces[0]['level'])->toBe('configured');
    });

    // A matcher that does not look at the mask says yes to a gating command both ways: as it stands is what counts.
    test('leaves a gating command that matches as it stands to the gating surfaces, whatever the matcher says under the mask', function () {
        $workflows = [[
            'path' => 'ci.yml',
            'commands' => [['text' => 'run phpunit', 'line' => 2]],
            'uses' => [],
            'nonGating' => [['text' => 'run phpunit again', 'line' => 5, 'why' => 'allow_failure: true']],
        ]];
        $surfaces = CommandSurfaces::nonGating(new SafeguardContext('/nonexistent', null, $workflows), static fn(string $command): bool => str_contains($command, 'phpunit'), 'test');
        expect(array_map(static fn(array $s): int => $s['locations'][0]['range']['start']['line'], $surfaces))->toBe([5]);
    });
});
