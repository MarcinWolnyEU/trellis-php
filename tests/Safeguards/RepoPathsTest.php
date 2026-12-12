<?php

declare(strict_types=1);

use Trellis\Client\Client;
use Trellis\Contract\Finding;
use Trellis\Contract\Primitives;
use Trellis\Contract\Safeguard;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\Inspect;
use Trellis\Safeguards\RepoPaths;
use Trellis\Safeguards\SafeguardContext;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: a path in the report is a path the contract accepts. A name from a directory listing, or a value from a
// configuration, must never make the report invalid: RepoPaths holds the rule, the listing of the workflows refuses a name that is
// not a path segment, and the whole audit of hostile names and values is run and its report parsed with the contract.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** The names that are hostile to a path: each is one file name on Linux (but not an invalid UTF-8 one on APFS), and some are not a file name on Windows. */
function hostileNames(): array
{
    return [
        'backslash' => 'a\\b.yml', 'newline' => "a\nb.yml", 'tab' => "a\tb.yml", 'quote' => 'a"b.yml', 'dash' => '-x.yml',
        'spaces' => 'a  b .yml', 'non-utf8' => "a\xffb.yml", 'nbsp' => "a\u{00A0}b.yml", 'em space' => "a\u{2003}b.yml",
        'dot dot' => '..yml', 'leading space' => ' x.yml',
    ];
}

describe('what the report accepts as a path', function () {
    beforeEach(fn() => F::put($this->repo, 'src/A.php', "<?php\nfinal class A {}\n"));

    test('valid() is the contract rule, over every shape that matters', function () {
        $paths = [
            '', '/', '/a', 'a', 'a/b', 'a//b', 'a/', '/a/b', 'a/../b', '../a', 'a/..', '.', './a', 'a/./b', 'C:/a', 'C:', 'c:\\a', 'a\\b',
            '.github/workflows/ci.yml', ".github/workflows/a\nb.yml", 'a b/c', "a\u{00A0}b", '-x', 'a:b', '1:a', '..yml', 'a/...',
        ];
        foreach ($paths as $path) {
            expect(RepoPaths::valid($path))->toBe(Primitives::isRepoRelativePath($path), "path " . json_encode($path));
        }
    });

    test('a path that is not UTF-8 is not valid, whatever else it is', function () {
        expect(RepoPaths::valid("a\xffb"))->toBeFalse()->and(Primitives::isRepoRelativePath("a\xffb"))->toBeTrue();
    });

    test('shown() keeps a valid path and falls back to the longest valid directory', function () {
        $shown = [
            'src/A.php' => 'src/A.php', '.github/workflows/x\\y.yml' => '.github/workflows', 'scripts/' => 'scripts', 'a/b//c' => 'a/b',
            "a/b/\xff/c" => 'a/b', 'a/../b' => 'a', 'x\\y' => null, '/etc/x' => null, 'C:\\x' => null, '..' => null, '' => null,
        ];
        foreach ($shown as $path => $expected) {
            expect(RepoPaths::shown($path))->toBe($expected, "path {$path}");
        }
    });

    test('quoted() keeps a newline, a tab and a quote visible and harmless, and cuts a long name', function () {
        expect(RepoPaths::quoted("a\nb\tc\"d"))->toBe('"a\\nb\\tc\\"d"')
            ->and(RepoPaths::quoted("a\xffb"))->toBe('"a\\ufffdb"')
            ->and(mb_check_encoding(RepoPaths::quoted(str_repeat("\u{00E9}", 200)), 'UTF-8'))->toBeTrue()
            ->and(strlen(RepoPaths::quoted(str_repeat('a', 500))))->toBeLessThan(100);
    });

    test('clean() shows an invalid location at its directory, once, with one note, and leaves the rest alone', function () {
        $evidence = [
            'level' => 'unknown',
            'locations' => [
                ['path' => '.github/workflows/a\\b.yml'],
                ['path' => '.github/workflows/c\\d.yml', 'range' => ['start' => ['line' => 3], 'end' => ['line' => 3]]],
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 1], 'end' => ['line' => 1]]],
                ['path' => 'x\\y'],
            ],
            'notes' => ['kept'],
            'findings' => [],
        ];
        $clean = RepoPaths::clean($evidence);
        expect(array_column($clean['locations'], 'path'))->toBe(['.github/workflows', 'src/A.php'])
            ->and($clean['locations'][1])->toHaveKey('range')
            ->and($clean['notes'])->toHaveCount(2)
            ->and($clean['notes'][0])->toBe('kept')
            ->and($clean['notes'][1])->toContain('shown as its directory')->toContain('a\\\\b.yml');
        $same = ['level' => 'configured', 'locations' => [['path' => 'composer.json']], 'notes' => ['n'], 'findings' => []];
        expect(RepoPaths::clean($same))->toBe($same);
    });

    test('finding() moves an invalid path to its directory, or to the manifest, and the range to line 1', function () {
        $finding = ['kind' => 'k', 'path' => 'scripts//x.sh', 'range' => ['start' => ['line' => 9], 'end' => ['line' => 9]], 'summary' => 's'];
        $moved = RepoPaths::finding($finding, 'composer.json');
        expect($moved['path'])->toBe('scripts')->and($moved['range']['start']['line'])->toBe(1);
        expect(RepoPaths::finding(['path' => 'x\y', 'range' => $finding['range']], 'fallback.json')['path'])->toBe('fallback.json');
        expect(RepoPaths::finding($finding + ['extra' => 1], 'composer.json'))->toHaveKey('extra');
        $fine = ['path' => 'a/b', 'range' => $finding['range']];
        expect(RepoPaths::finding($fine, 'composer.json'))->toBe($fine);
    });
});

// Context::unshowableName() is the pure function of the listing: what loadWorkflows() does with a name scandir() returned, on any OS.
describe('workflow file names', function () {
    beforeEach(fn() => F::put($this->repo, 'src/A.php', "<?php\nfinal class A {}\n"));

    test('every hostile name that is not a path segment is not read and stands at the directory', function () {
        foreach (['a\\b.yml', 'x\\y\\z.yaml', '\\.yml', "a\xffb.yml"] as $name) {
            $entry = Context::unshowableName($name);
            expect($entry)->not->toBeNull()
                ->and($entry['path'])->toBe('.github/workflows')
                ->and($entry['issue'])->toStartWith('not read: the file name cannot be shown as a repository path')
                ->and(RepoPaths::valid($entry['path']))->toBeTrue()
                ->and($entry['commands'])->toBe([]);
        }
        foreach (['ci.yml', 'a b.yml', "a\nb.yml", "a\tb.yml", 'a"b.yml', '-x.yml', "a\u{00A0}b.yml", ' x.yml'] as $name) {
            expect(Context::unshowableName($name))->toBeNull($name);
        }
    });

    test('the issue of a name that cannot be shown quotes the name as JSON, its backslash escaped', function () {
        $entry = Context::unshowableName('a\\b.yml');
        expect($entry['issue'])->toContain('"a\\\\b.yml"');
    });
});

// The same name in a real file, through the inspection alone and with the credit gate lifted (the status model is read without the
// grammar over it): the listing refuses the name before a command of the file is read, whatever the gate.
describe('a workflow file with a backslash in its name, by the status model alone', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('a workflow whose file name contains a backslash makes the pipeline unknown, and the report stays valid', function () {
        $name = $this->repo . '/.github/workflows/a\\b.yml';
        mkdir(dirname($name), 0777, true);
        if (DIRECTORY_SEPARATOR === '\\' || @file_put_contents($name, F::workflow(['vendor/bin/phpunit'])) === false) {
            test()->markTestSkipped('a file name with a backslash needs a POSIX file system');
        }
        $ci = ($this->result)('ci-pipeline');
        expect($ci['evidence'])->toBe('unknown')
            ->and($ci['notes'])->toContain('cannot be shown as a repository path');
    });
});

describe('the whole audit, parsed with the contract', function () {
    beforeEach(fn() => F::put($this->repo, 'src/A.php', "<?php\nfinal class A {}\n"));

    /** Writes one workflow named `$name`; false when the file system refuses the name. */
    $write = function (string $repo, string $name): bool {
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('~[\\\\/:*?"<>|\x00-\x1f]~', $name) === 1) {
            return false; // Windows refuses these in a name: nothing to write, and no warning to record
        }
        $dir = $repo . '/.github/workflows';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        return @file_put_contents($dir . '/' . $name, F::workflow(['vendor/bin/phpunit', 'vendor/bin/phpstan analyse'])) !== false;
    };

    test('a hostile workflow file name, each in its own repository, leaves the report valid', function () use ($write) {
        $made = [];
        foreach (hostileNames() as $label => $name) {
            TempDir::remove($this->repo . '/.github');
            if (!$write($this->repo, $name)) {
                continue;
            }
            $made[] = $label;
            $result = Client::audit($this->repo);
            $safeguards = $result['report']['safeguards'];
            foreach ($safeguards as $safeguard) {
                Safeguard::safeguardResult()->parse($safeguard);
                foreach ($safeguard['locations'] as $location) {
                    expect(Primitives::isRepoRelativePath($location['path']))->toBeTrue("{$label}: {$location['path']}");
                }
            }
            $ci = F::byId($safeguards)['ci-pipeline'];
            // on Windows a backslash is a separator (never a name) and a byte that is not UTF-8 is mapped by the code page
            if ($label === 'backslash' || ($label === 'non-utf8' && DIRECTORY_SEPARATOR === '/')) {
                expect($ci['evidence'])->toBe('unknown')
                    ->and($ci['notes'])->toContain($label === 'backslash' ? 'cannot be shown as a repository path' : 'is not valid UTF-8');
            }
        }
        // A POSIX file system accepts every name but an invalid UTF-8 one on APFS; Windows refuses the separators, the quote, the control characters
        if (DIRECTORY_SEPARATOR === '/') {
            $expected = array_keys(hostileNames());
            if (!TempDir::holdsInvalidUtf8Names()) {
                $expected = array_values(array_diff($expected, ['non-utf8']));
            }
            expect($made)->toBe($expected);
        } else {
            expect($made)->toContain('spaces')->toContain('dash')->toContain('nbsp')->toContain('em space');
        }
    });

    test('all of the hostile names at once, in one directory, leave the report valid', function () use ($write) {
        $made = 0;
        foreach (hostileNames() as $name) {
            $made += $write($this->repo, $name) ? 1 : 0;
        }
        expect($made)->toBeGreaterThan(3);
        $result = Client::audit($this->repo);
        foreach ($result['report']['safeguards'] as $safeguard) {
            Safeguard::safeguardResult()->parse($safeguard);
        }
        expect(F::byId($result['report']['safeguards'])['ci-pipeline']['locations'])->not->toBe([]);
    });

    test('a value from a configuration that is not a path leaves the report valid: a script, a hooks path, an agent hook, a GitLab include', function () {
        $values = ['scripts//x.sh', './/x.sh', 'scripts/x.sh/', 'scripts\\x.sh', 'a/./b.sh', '..//x.sh', 'a/../b.sh'];
        foreach ($values as $value) {
            TempDir::remove($this->repo . '/.claude');
            F::put($this->repo, 'composer.json', F::manifest([
                'test' => "bash {$value}", 'lint' => $value, 'post-install-cmd' => "git config core.hooksPath {$value}",
            ]));
            F::put($this->repo, '.claude/settings.json', (string) json_encode(
                ['hooks' => ['PostToolUse' => [['hooks' => [['type' => 'command', 'command' => "bash {$value}"]]]]]],
                JSON_UNESCAPED_SLASHES,
            ));
            F::put($this->repo, '.gitlab-ci.yml', "include:\n  - local: " . json_encode($value) . "\ntest:\n  script:\n    - vendor/bin/phpunit {$value}\n");
            $result = Client::audit($this->repo);
            foreach ($result['report']['safeguards'] as $safeguard) {
                Safeguard::safeguardResult()->parse($safeguard);
            }
            foreach ($result['report']['findings'] as $finding) {
                if (isset($finding['path'])) {
                    expect(Primitives::isRepoRelativePath($finding['path']))->toBeTrue($value);
                }
            }
        }
    });
});

// RepoPaths::clean() and RepoPaths::finding() are a second line of defence that no file of a repository reaches: the context that
// holds an invalid path is built by hand and read through Inspect::inspectContext().
describe('the choke point: whatever a context holds, the results and the findings show paths the contract accepts', function () {
    beforeEach(fn() => F::put($this->repo, 'src/A.php', "<?php\nfinal class A {}\n"));

    test('a workflow and a CI file at a path with a backslash are shown at their directory, in every result', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        $base = Context::loadSafeguardContext($this->repo);
        $path = '.github/workflows/a\b.yml';
        $ctx = new SafeguardContext(
            $base->root,
            $base->manifest,
            [['path' => $path, 'commands' => [['text' => 'vendor/bin/phpunit', 'line' => 3], ['text' => 'vendor/bin/phpstan analyse', 'line' => 4]], 'uses' => []]],
            $base->companion,
            $base->installedDirs,
            [['path' => $path, 'provider' => 'GitHub Actions', 'externals' => []]],
        );
        $inspection = Inspect::inspectContext($ctx);
        $paths = [];
        foreach ($inspection['results'] as $result) {
            Safeguard::safeguardResult()->parse($result);
            foreach ($result['locations'] as $location) {
                $paths[$location['path']] = true;
            }
        }
        expect(array_keys($paths))->toContain('.github/workflows')->not->toContain($path)
            ->and(F::byId($inspection['results'])['ci-pipeline']['notes'])->toContain('shown as its directory');
    });

    test('a broken reference found at a manifest path the contract refuses is reported at composer.json, at line 1', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'bash scripts/missing.sh']));
        $base = Context::loadSafeguardContext($this->repo);
        $ctx = new SafeguardContext(
            $base->root,
            ['path' => 'a\composer.json', 'scripts' => [F::entry('test', ['bash scripts/missing.sh'], 3)]] + (array) $base->manifest,
            [],
            $base->companion,
            $base->installedDirs,
            [],
        );
        $findings = Inspect::inspectContext($ctx)['findings'];
        expect($findings)->not->toBe([]);
        foreach ($findings as $finding) {
            Finding::finding()->parse($finding);
            expect($finding['path'])->toBe('composer.json')->and($finding['range']['start']['line'])->toBe(1);
        }
    });
});
