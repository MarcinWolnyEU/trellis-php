<?php

declare(strict_types=1);

use Trellis\Scripts\CheckCiParity;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/check-ci-parity.php';

describe('check-ci-parity', function () {
    test('extractComposerRunTargets picks up composer script invocations only', function () {
        expect(CheckCiParity::extractComposerRunTargets('composer lint'))->toBe(['lint'])
            ->and(CheckCiParity::extractComposerRunTargets('composer lint && composer analyse'))->toBe(['lint', 'analyse'])
            ->and(CheckCiParity::extractComposerRunTargets('composer run-script check:coverage'))->toBe(['check:coverage'])
            ->and(CheckCiParity::extractComposerRunTargets('composer run check:size'))->toBe(['check:size'])
            // Multi-line shell still works.
            ->and(CheckCiParity::extractComposerRunTargets("set -euo pipefail\ncomposer lint\ncomposer analyse\n"))->toBe(['lint', 'analyse'])
            // Composer built-in commands are not script names (the peer of upstream's file invocations).
            ->and(CheckCiParity::extractComposerRunTargets('composer install --no-interaction --prefer-dist'))->toBe([])
            ->and(CheckCiParity::extractComposerRunTargets('composer validate --strict'))->toBe([])
            ->and(CheckCiParity::extractComposerRunTargets('php scripts/check-all.php'))->toBe([]);
    });

    test('computeReachable seeds from the gate manifest and walks transitively', function () {
        $scripts = [
            'check:all' => ['@php scripts/check-all.php'],
            'verify' => ['@check:all'],
            'lint' => ['php-cs-fixer check'],
            'check:coverage' => ['@php scripts/check-coverage.php'],
            'check:size' => ['@check:size:inner'],
            'check:size:inner' => ['echo leaf'],
            'check:debt' => ['composer run-script check:debt:inner'],
            'check:debt:inner' => ['echo leaf'],
            'unrelated' => ['@lint'],
        ];
        $reachable = CheckCiParity::computeReachable($scripts, ['lint', 'check:coverage', 'check:size', 'check:debt']);
        expect($reachable)->toHaveKeys(['lint', 'check:size:inner', 'check:debt:inner', 'check:all', 'verify'])
            ->not->toHaveKey('unrelated');
    });

    test('extractCiInvocations parses a synthetic workflow', function () {
        $dir = TempDir::create('ci-parity-');
        try {
            TempDir::write($dir, ['ci.yml' => implode("\n", [
                'name: Synthetic',
                'on: [push]',
                'jobs:',
                '  ci:',
                '    runs-on: ubuntu-latest',
                '    steps:',
                '      - uses: actions/checkout@v6',
                '      - run: composer install',
                '      - run: composer lint && composer analyse',
                '      - name: tests',
                '        run: |',
                '          composer test:ci',
                '',
            ])]);
            $invocations = CheckCiParity::extractCiInvocations($dir . '/ci.yml', $dir);
            $scripts = array_column($invocations, 'script');
            sort($scripts);
            expect($scripts)->toBe(['analyse', 'lint', 'test:ci'])
                ->and($invocations[0]['workflow'])->toBe('ci.yml')
                ->and($invocations[0]['job'])->toBe('ci')
                ->and($invocations[0]['step'])->toBe(2);
        } finally {
            TempDir::remove($dir);
        }
    });

    test('listCiWorkflows returns only ci*.yml, tolerating a missing dir', function () {
        expect(CheckCiParity::listCiWorkflows('/nonexistent/workflows'))->toBe([]);
        $dir = TempDir::create('ci-parity-wf-');
        try {
            TempDir::write($dir, ['ci.yml' => 'jobs: {}', 'ci-postgres.yml' => 'jobs: {}', 'release.yml' => 'jobs: {}']);
            $found = array_map(basename(...), CheckCiParity::listCiWorkflows($dir));
            expect($found)->toBe(['ci-postgres.yml', 'ci.yml']);
        } finally {
            TempDir::remove($dir);
        }
    });

    test('loadParityConfig tolerates a missing config file', function () {
        expect(CheckCiParity::loadParityConfig('/nonexistent/ci-parity-config.json'))->toBe(['aliases' => [], 'ciOnly' => []]);
    });

    test('evaluateParity flags drift and honors aliases + ciOnly', function () {
        $inv = fn(string $script): array => ['workflow' => 'ci.yml', 'job' => 'ci', 'step' => 0, 'script' => $script];
        $reachable = ['check:all' => true, 'lint' => true, 'check:coverage' => true];
        $config = [
            'aliases' => ['check:coverage:ci' => 'check:coverage', 'lint:special' => 'lint:missing'],
            'ciOnly' => ['report:test-timing'],
        ];
        // Reachable directly, via alias, or allowlisted CI-only — passes.
        expect(CheckCiParity::evaluateParity([$inv('lint')], $reachable, $config))->toBe([])
            ->and(CheckCiParity::evaluateParity([$inv('check:coverage:ci')], $reachable, $config))->toBe([])
            ->and(CheckCiParity::evaluateParity([$inv('report:test-timing')], $reachable, $config))->toBe([]);
        // Unreachable — drift.
        $drift = CheckCiParity::evaluateParity([$inv('test:ci')], $reachable, $config);
        expect($drift)->toHaveCount(1)
            ->and($drift[0]['reason'])->toContain('not reachable');
        // Aliased to something itself unreachable — drift with the aliased reason.
        $aliasDrift = CheckCiParity::evaluateParity([$inv('lint:special')], $reachable, $config);
        expect($aliasDrift)->toHaveCount(1)
            ->and($aliasDrift[0]['canonical'])->toBe('lint:missing')
            ->and($aliasDrift[0]['reason'])->toContain('aliased to');
    });

    test('the repo CI workflows are in parity with check:all', function () {
        $result = CheckCiParity::checkParity();
        expect($result['failures'])->toBe([])
            ->and(array_column($result['invocations'], 'script'))->toContain('check:all');
    });

    test('scripts/ci-parity-config.json is well-formed', function () {
        $config = CheckCiParity::loadParityConfig();
        expect($config['aliases'])->toBe(['test:ci' => 'check:coverage'])
            ->and($config['ciOnly'])->toBe(['report:test-timing', 'report:quality-metrics']);
    });
});
