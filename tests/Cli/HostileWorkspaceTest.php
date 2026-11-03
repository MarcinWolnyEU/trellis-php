<?php

declare(strict_types=1);

/*
 * `trellis audit` over a workspace written to attack the report's readers
 * (no upstream file: trellis-php hardening). The threat is a stranger's pull
 * request audited in CI whose report lands in a log or a PR comment: include
 * specifiers carrying terminal escapes, forged log lines, workflow commands,
 * HTML, links and mentions, and bytes that are not UTF-8.
 */

use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-cli-hostile-');
    TempDir::write($this->dir, [
        'src/a.php' => "<?php\n"
            . 'include "\x1b]0;PWNED\x07\x1b[31mRED\x1b[0m\r\n::error::FORGED\r\nFAKE LINE";' . "\n"
            . 'include "x | <img src=x onerror=alert(1)> @octocat [click](https://evil.example) ![t](https://evil.example/p.png) ``` <!-- hidden";' . "\n"
            . 'include "\xff\xfe bad utf8";' . "\n",
    ]);
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('trellis audit over a hostile workspace', function () {
    test('prints no terminal control and no forged line to the terminal', function () {
        $run = Cli::run(['audit', $this->dir, '--quiet']);
        expect($run['code'])->toBe(0)
            ->and(preg_match('/[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]/', $run['stdout']))->toBe(0)
            ->and(preg_match('/^\s*::/m', $run['stdout']))->toBe(0)
            ->and(preg_match('/^FAKE LINE/m', $run['stdout']))->toBe(0)
            ->and($run['stdout'])->toContain('\x1b]0;PWNED\x07\x1b[31mRED');
    });

    test('renders Markdown with no HTML, link, image, fence or mention', function () {
        $run = Cli::run(['audit', $this->dir, '--md', '--quiet']);
        expect($run['code'])->toBe(0)
            ->and(preg_match('/(?<!\\\\)<(img|!)/', $run['stdout']))->toBe(0)
            ->and($run['stdout'])->not->toContain('](https://')
            ->and($run['stdout'])->not->toContain('```')
            ->and($run['stdout'])->not->toContain('@octocat')
            ->and($run['stdout'])->toContain('\<img src=x onerror=alert\(1\)\>')
            ->and(preg_match('/^\s*::/m', $run['stdout']))->toBe(0);
    });

    test('emits valid JSON for a specifier that is not UTF-8', function () {
        $run = Cli::run(['audit', $this->dir, '--json', '--quiet']);
        expect($run['code'])->toBe(0);
        $report = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $summaries = array_column($report['findings'], 'summary');
        expect(implode("\n", $summaries))->toContain("\u{FFFD}\u{FFFD} bad utf8")
            ->and(implode("\n", $summaries))->toContain("\x1b]0;PWNED"); // JSON keeps the exact value, escaped
    });
});
