<?php

declare(strict_types=1);

/*
 * The GitHub Actions workflows under .github/workflows (no upstream file:
 * trellis-php supply-chain hardening). Pins every action to a full commit
 * SHA, keeps write tokens away from project code, persists no checkout
 * credentials, and keeps `${{ }}` expressions out of shell scripts.
 */

use Symfony\Component\Yaml\Yaml;

/** @return array<string, array<string, mixed>> every workflow, parsed, by file name */
function workflowDocuments(): array
{
    $docs = [];
    foreach (glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [] as $path) {
        $docs[basename($path)] = Yaml::parseFile($path);
    }
    ksort($docs, SORT_STRING);

    return $docs;
}

/** @return list<array{string, string, array<string, mixed>}> [workflow, job, step] for every step */
function workflowSteps(): array
{
    $steps = [];
    foreach (workflowDocuments() as $name => $doc) {
        foreach ($doc['jobs'] as $jobName => $job) {
            foreach ($job['steps'] ?? [] as $step) {
                $steps[] = [$name, (string) $jobName, $step];
            }
        }
    }

    return $steps;
}

describe('.github/workflows', function () {
    test('pins every action to a full commit SHA with its version as a comment', function () {
        $lines = [];
        foreach (glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [] as $path) {
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^\s*(?:-\s+)?uses:\s*(\S+)(.*)$/', $line, $m) === 1) {
                    $lines[] = [basename($path), $m[1], trim($m[2])];
                }
            }
        }
        expect($lines)->not->toBe([]);
        foreach ($lines as [$file, $uses, $comment]) {
            expect($uses)->toMatch('/^[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}$/', "{$file}: {$uses}")
                ->and($comment)->toMatch('/^# v?\d+\.\d+\.\d+$/', "{$file}: {$uses}");
        }
    });

    test('persists no credentials in any checkout', function () {
        $checkouts = array_filter(workflowSteps(), static fn(array $s): bool => str_starts_with($s[2]['uses'] ?? '', 'actions/checkout@'));
        expect($checkouts)->not->toBe([]);
        foreach ($checkouts as [$file, $job, $step]) {
            expect($step['with']['persist-credentials'] ?? true)->toBeFalse("{$file} {$job}");
        }
    });

    test('keeps ${{ }} expressions out of every run script', function () {
        foreach (workflowSteps() as [$file, $job, $step]) {
            expect(str_contains($step['run'] ?? '', '${{'))->toBeFalse("{$file} {$job}: " . ($step['name'] ?? $step['run'] ?? ''));
        }
    });

    test('gives CI a read-only token and auto-merge none', function () {
        $docs = workflowDocuments();
        expect($docs['ci.yml']['permissions'])->toBe(['contents' => 'read'])
            ->and($docs['auto-merge.yml']['permissions'])->toBe([])
            ->and($docs['update-php-security-data.yml']['permissions'])->toBe(['contents' => 'read']);
    });

    test('runs the release checks read-only and tags in a job that runs no project code', function () {
        $publish = workflowDocuments()['publish.yml'];
        $verify = $publish['jobs']['verify'];
        $release = $publish['jobs']['release'];
        expect($publish['permissions'])->toBe([])
            ->and($verify['permissions'])->toBe(['contents' => 'read'])
            ->and($release['permissions'])->toBe(['contents' => 'write'])
            ->and($release['needs'])->toBe('verify');
        $scripts = implode("\n", array_map(static fn(array $s): string => $s['run'] ?? '', $verify['steps']));
        expect($scripts)->toContain('composer install')->and($scripts)->toContain('composer test');
        foreach ($release['steps'] as $step) {
            $run = $step['run'] ?? '';
            // No PHP, Composer or vendor tool at a command position (a `src/Version.php` argument is text).
            expect(preg_match('/(?:^|[\s;&|(`$])(?:composer|php|vendor\/bin\/\S+)(?:\s|$)/m', $run))->toBe(0, $step['name'] ?? $run)
                ->and(str_starts_with($step['uses'] ?? 'actions/checkout@', 'actions/checkout@'))->toBeTrue();
            $hasToken = isset($step['env']['GH_TOKEN']);
            expect($hasToken)->toBe(in_array($step['name'] ?? '', ['Tag release', 'Create GitHub release'], true), $step['name'] ?? $run);
        }
        expect($release['steps'][1]['run'])->toContain('^[0-9]+\.[0-9]+\.[0-9]+$');
    });

    test('lets Dependabot update the pinned actions', function () {
        $config = Yaml::parseFile(dirname(__DIR__, 2) . '/.github/dependabot.yml');
        expect(array_column($config['updates'], 'package-ecosystem'))->toContain('github-actions');
    });
});
