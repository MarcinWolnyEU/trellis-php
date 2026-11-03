<?php

declare(strict_types=1);

use Trellis\Scripts\ValidateAgentsMd;
use Trellis\Tests\Scripts\Support\ScriptRunner;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/validate-agents-md.php';

/** @param array<string, string> $scripts */
function writeComposerJson(string $root, array $scripts): void
{
    file_put_contents("{$root}/composer.json", json_encode(['scripts' => (object) $scripts]));
}

describe('extraction helpers', function () {
    test('extractFencedBashBlocks captures bash/sh/shell fences and ignores others', function () {
        $md = implode("\n", ['prose', '```bash', 'composer test', '```', '```sh', 'echo hi', '```', '```php', '$x = 1;', '```']);
        $blocks = ValidateAgentsMd::extractFencedBashBlocks($md);
        expect($blocks)->toHaveCount(2)
            ->and($blocks[0])->toContain('composer test')
            ->and($blocks[1])->toContain('echo hi');
    });

    test('stripShellComments removes inline # comments', function () {
        $stripped = ValidateAgentsMd::stripShellComments('composer test  # also runs `composer lint`');
        expect($stripped)->toContain('composer test')->not->toContain('composer lint');
    });

    test('extractComposerScripts captures colon-namespaced and hyphenated names, skipping built-ins', function () {
        $scripts = ValidateAgentsMd::extractComposerScripts([
            "composer lint && composer check:all && composer run-script validate:agents-md\ncomposer install\ncomposer run check:size",
        ]);
        expect($scripts)->toBe(['lint', 'check:all', 'validate:agents-md', 'check:size']);
    });

    test('extractBacktickedPaths skips non-path tokens', function () {
        $md = 'see `src/Audit/Audit.php` and `composer.json`, package `@os-eco/burrow`, '
            . 'placeholder `src/Runs/...`, URL `https://example.com/foo.md`, '
            . 'bare ext `.php`, glob `src/**/*.php`, code `foo()`, config `phpstan.neon.dist`';
        $paths = ValidateAgentsMd::extractBacktickedPaths($md);
        expect($paths)->toBe(['src/Audit/Audit.php', 'composer.json', 'phpstan.neon.dist']);
    });
});

describe('validate — synthetic pass', function () {
    test('returns no failures when scripts and paths resolve', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, ['lint' => 'php-cs-fixer check', 'test' => 'pest']);
            TempDir::write($root, [
                'src/Index.php' => "<?php\n",
                'AGENTS.md' => implode("\n", ['# AGENTS', '', '```bash', 'composer lint', 'composer test', '```', '', 'see `src/Index.php` and `composer.json`', '']),
            ]);
            $result = ValidateAgentsMd::validate(['repoRoot' => $root]);
            expect($result['failures'])->toBe([])
                ->and($result['checkedScripts'])->toBe(['lint', 'test'])
                ->and($result['checkedPaths'])->toContain('src/Index.php');
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('validate — synthetic violation', function () {
    test('flags a composer reference to a script not in composer.json', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, ['lint' => 'php-cs-fixer check']);
            TempDir::write($root, ['AGENTS.md' => "```bash\ncomposer does-not-exist\n```\n"]);
            $failures = ValidateAgentsMd::validate(['repoRoot' => $root])['failures'];
            expect($failures)->toHaveCount(1)
                ->and($failures[0]['kind'])->toBe('missing-script')
                ->and($failures[0]['detail'])->toContain('does-not-exist');
        } finally {
            TempDir::remove($root);
        }
    });

    test('flags a backticked path that does not exist on disk', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, []);
            TempDir::write($root, ['AGENTS.md' => "see `src/Gone.php` for details\n"]);
            $failures = ValidateAgentsMd::validate(['repoRoot' => $root])['failures'];
            expect($failures)->toHaveCount(1)
                ->and($failures[0]['kind'])->toBe('missing-path')
                ->and($failures[0]['detail'])->toContain('src/Gone.php');
        } finally {
            TempDir::remove($root);
        }
    });

    test('known-missing allowlist silences a missing-path failure', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, []);
            TempDir::write($root, ['AGENTS.md' => "see `build/self-audit.json` for the artifact\n"]);
            expect(ValidateAgentsMd::validate(['repoRoot' => $root, 'knownMissingPaths' => ['build/self-audit.json']])['failures'])->toBe([]);
        } finally {
            TempDir::remove($root);
        }
    });

    test('flags a missing AGENTS.md target file', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, []);
            $failures = ValidateAgentsMd::validate(['repoRoot' => $root])['failures'];
            expect($failures)->toHaveCount(1)
                ->and($failures[0]['kind'])->toBe('missing-doc');
        } finally {
            TempDir::remove($root);
        }
    });

    test('flags BOTH a broken script AND a broken path in a single run', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, ['lint' => 'php-cs-fixer check']);
            TempDir::write($root, ['AGENTS.md' => implode("\n", ['```bash', 'composer nonexistent', '```', '', 'refer to `src/Missing.php`', ''])]);
            $kinds = array_column(ValidateAgentsMd::validate(['repoRoot' => $root])['failures'], 'kind');
            sort($kinds);
            expect($kinds)->toBe(['missing-path', 'missing-script']);
        } finally {
            TempDir::remove($root);
        }
    });
});

describe('CLI integration', function () {
    test('CLI exits 0 on a passing fixture', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, ['lint' => 'php-cs-fixer check']);
            TempDir::write($root, ['src/Index.php' => "<?php\n", 'AGENTS.md' => "```bash\ncomposer lint\n```\n\nsee `src/Index.php`\n"]);
            $run = ScriptRunner::run('validate-agents-md.php', ['--repo-root', $root, '--target', 'AGENTS.md']);
            expect($run['exitCode'])->toBe(0)
                ->and($run['stdout'])->toContain('AGENTS.md validation passed');
        } finally {
            TempDir::remove($root);
        }
    });

    test('CLI exits 1 when a referenced script is missing', function () {
        $root = TempDir::create('validate-agents-md-');
        try {
            writeComposerJson($root, []);
            TempDir::write($root, ['AGENTS.md' => "```bash\ncomposer nope\n```\n"]);
            $run = ScriptRunner::run('validate-agents-md.php', ['--repo-root', $root, '--target', 'AGENTS.md']);
            expect($run['exitCode'])->toBe(1)
                ->and($run['stderr'])->toContain('[missing-script]');
        } finally {
            TempDir::remove($root);
        }
    });
});
