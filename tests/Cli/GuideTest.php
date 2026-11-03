<?php

declare(strict_types=1);

/*
 * Port of src/cli/guide.test.ts — the CLI half: canonical guide content is
 * shared across core, SDK and CLI without workspace writes; target
 * configuration and project scripts are ignored; help advertises the guide;
 * unknown names and conflicting flags exit 1. (The core-level cases live in
 * tests/Guides/GuidesTest.php.) Every invocation is a real `php bin/trellis`
 * process run inside an empty temp cwd with an empty PATH and HOME pointing
 * at that cwd, so any write or command execution would be observable.
 */

use Trellis\Client\Client;
use Trellis\Guides\GuideError;
use Trellis\Guides\Guides;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->cwd = TempDir::create('trellis-guide-');
});

afterEach(function () {
    TempDir::remove($this->cwd);
});

/** @return array{code: int, stdout: string, stderr: string} */
function invokeGuide(string $cwd, array $args): array
{
    return Cli::spawn($args, [
        'PATH' => '',
        'HOME' => $cwd,
        'USERPROFILE' => $cwd,
        'TRELLIS_DB' => "{$cwd}/unused.db",
    ], $cwd);
}

/** @return list<string> */
function guideEntries(string $dir): array
{
    $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    sort($entries);

    return $entries;
}

describe('guide', function () {
    test('shares canonical content across core, SDK and CLI without workspace writes', function () {
        $expected = Guides::getGuide('cleanup');
        expect(Client::guide('cleanup'))->toEqual($expected);
        foreach ([[], ['--md'], ['--json']] as $flag) {
            $result = invokeGuide($this->cwd, ['guide', 'cleanup', ...$flag]);
            expect($result['code'])->toBe(0)
                ->and($result['stderr'])->toBe('');
            if (in_array('--json', $flag, true)) {
                expect(json_decode($result['stdout'], true))->toEqual($expected);
            } else {
                expect($result['stdout'])->toBe($expected['content']);
            }
        }
        expect(guideEntries($this->cwd))->toBe([]);
    });

    test('ignores target configuration and executable project scripts', function () {
        file_put_contents("{$this->cwd}/trellis.yaml", 'invalid: [');
        file_put_contents("{$this->cwd}/composer.json", '{"scripts":{"test":"php -r \"touch(\'executed\');\""}}');
        $before = guideEntries($this->cwd);
        expect(invokeGuide($this->cwd, ['guide', 'cleanup'])['code'])->toBe(0)
            ->and(guideEntries($this->cwd))->toBe($before);
    });

    test('advertises cleanup in normal help and guide help', function () {
        foreach ([['--help'], ['guide', '--help']] as $args) {
            $result = invokeGuide($this->cwd, $args);
            expect($result['code'])->toBe(0)
                ->and($result['stdout'])->toContain('cleanup');
        }
    });

    test('rejects unknown guides consistently and lists supported names', function () {
        expect(Guides::GUIDE_NAMES)->toBe(['cleanup'])
            ->and(Client::GUIDE_NAMES)->toBe(['cleanup'])
            ->and(fn() => Guides::getGuide('unknown'))->toThrow(GuideError::class)
            ->and(fn() => Client::guide('unknown'))->toThrow(GuideError::class, 'Supported guides: cleanup');
        foreach ([[], ['--json']] as $flag) {
            $result = invokeGuide($this->cwd, ['guide', 'unknown', ...$flag]);
            expect($result['code'])->toBe(1)
                ->and($result['stdout'])->toBe('')
                ->and($result['stderr'])->toContain('Unknown guide')
                ->and($result['stderr'])->toContain('Supported guides: cleanup');
        }
    });

    test('rejects missing guide names and conflicting output flags', function () {
        foreach ([['guide'], ['guide', 'cleanup', '--json', '--md']] as $args) {
            $result = invokeGuide($this->cwd, $args);
            expect($result['code'])->toBe(1)
                ->and($result['stdout'])->toBe('');
        }
    });
});
