<?php

declare(strict_types=1);

use Trellis\Guides\Cleanup;
use Trellis\Guides\GuideError;
use Trellis\Guides\Guides;
use Trellis\Tests\Support\TempDir;

/**
 * Port of the core-level behaviour in src/cli/guide.test.ts (SPEC §12). The
 * CLI spawning cases (`trellis guide cleanup [--md|--json]`, help text, exit
 * codes) belong to the CLI package; see docs/parity/standards-guides-scoring.md.
 */
describe('getGuide', function () {
    beforeEach(function () {
        $this->cwd = TempDir::create('trellis-guide-');
        $this->previousCwd = (string) getcwd();
        chdir($this->cwd);
    });

    afterEach(function () {
        chdir($this->previousCwd);
        TempDir::remove($this->cwd);
    });

    test('returns the canonical cleanup content as {name, content} without workspace writes', function () {
        $guide = Guides::getGuide('cleanup');
        expect($guide)->toBe(['name' => 'cleanup', 'content' => Cleanup::CLEANUP_GUIDE])
            ->and(Guides::getGuide('cleanup'))->toBe($guide)
            ->and(array_values(array_diff((array) scandir($this->cwd), ['.', '..'])))->toBe([]);
    });

    test('ignores target configuration and executable project scripts', function () {
        file_put_contents($this->cwd . '/trellis.yaml', 'invalid: [');
        file_put_contents($this->cwd . '/composer.json', '{"scripts":{"test":"touch executed"}}');
        $before = scandir($this->cwd);
        expect(Guides::getGuide('cleanup')['name'])->toBe('cleanup')
            ->and(scandir($this->cwd))->toBe($before);
    });

    test('rejects unknown guides consistently and lists supported names', function () {
        expect(Guides::GUIDE_NAMES)->toBe(['cleanup'])
            ->and(fn() => Guides::getGuide('unknown'))->toThrow(GuideError::class)
            ->and(fn() => Guides::getGuide('unknown'))->toThrow('Unknown guide. Supported guides: cleanup.')
            ->and(fn() => Guides::getGuide(''))->toThrow(GuideError::class)
            ->and(fn() => Guides::getGuide('Cleanup'))->toThrow(GuideError::class);
    });
});

describe('CLEANUP_GUIDE', function () {
    test('keeps the upstream five-step workflow structure', function () {
        preg_match_all('/^## (.+)$/m', Cleanup::CLEANUP_GUIDE, $m);
        expect($m[1])->toBe([
            '1. Read constraints and establish the starting state',
            '2. Choose one bounded improvement',
            '3. Make a coherent change and verify behavior',
            '4. Compare structure and design',
            '5. Repeat deliberately, then stop',
        ])
            ->and(Cleanup::CLEANUP_GUIDE)->toStartWith("# trellis-php cleanup guide\n")
            ->and(Cleanup::CLEANUP_GUIDE)->toEndWith("Use trellis --help to discover the commands available in your installed version.\n");
    });

    test('is adapted to trellis-php and PHP projects', function () {
        $guide = Cleanup::CLEANUP_GUIDE;
        foreach ([
            'trellis audit . --json --out /path/to/artifacts/before.json',
            'trellis audit . --json --out /path/to/artifacts/after.json',
            'trellis compare /path/to/artifacts/before.json /path/to/artifacts/after.json',
            'vendor/bin/trellis',
            'composer test',
            'vendor/bin/phpstan analyse',
            '*Test.php',
        ] as $needle) {
            expect($guide)->toContain($needle);
        }
        foreach (['bun ', 'npm', 'TypeScript', 'package.json', 'node_modules', '.ts'] as $foreign) {
            expect($guide)->not->toContain($foreign);
        }
    });

    test('uses LF line endings only', function () {
        expect(Cleanup::CLEANUP_GUIDE)->not->toContain("\r");
    });
});
