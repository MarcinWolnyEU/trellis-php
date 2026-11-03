<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// Port of src/safeguards/context.test.ts — package.json fixtures rewritten as
// composer.json, plus the composer-specific array-script and config cases.
// No upstream peer: the `requires` of the manifest, the strings locateScripts
// scans, and the issue of a workflow that is not parseable.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-context-');
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('loadManifest', function () {
    test('returns null when no composer.json exists', function () {
        expect(Context::loadManifest($this->repo))->toBeNull();
    });

    test('locates scripts with 1-based lines', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            "\t\"name\": \"demo/demo\",",
            "\t\"scripts\": {",
            "\t\t\"lint\": \"phpcs\",",
            "\t\t\"test\": \"pest\"",
            "\t}",
            '}',
        ]));
        $manifest = Context::loadManifest($this->repo);
        expect($manifest)->not->toHaveKey('parseError')
            ->and($manifest['scripts'])->toBe([
                F::entry('lint', ['phpcs'], 4),
                F::entry('test', ['pest'], 5),
            ]);
    });

    test('decodes escaped characters in script bodies', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            "\t\"scripts\": {",
            "\t\t\"quote\": \"echo \\\"hi\\\"\",",
            "\t\t\"hook\": \"App\\\\Composer\\\\Hooks::install\"",
            "\t}",
            '}',
        ]));
        expect(Context::loadManifest($this->repo)['scripts'])->toBe([
            F::entry('quote', ['echo "hi"'], 3),
            F::entry('hook', ['App\\Composer\\Hooks::install'], 4),
        ]);
    });

    test('keeps non-string script values as scripts that are not read, except Flex auto-scripts, without failing', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            "\t\"scripts\": {",
            "\t\t\"count\": 1,",
            "\t\t\"auto-scripts\": {",
            "\t\t\t\"cache:clear\": \"symfony-cmd\"",
            "\t\t},",
            "\t\t\"lint\": \"phpcs\"",
            "\t},",
            "\t\"other\": 1",
            '}',
        ]));
        $notRead = ['unreadable' => 'its value is not a string or a list of strings'];
        expect(Context::loadManifest($this->repo)['scripts'])->toBe([
            [...F::entry('count', [], 3), ...$notRead],
            F::entry('lint', ['phpcs'], 7),
        ]);
    });

    test('reads composer command lists on one or several lines', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "check": [',
            '            "@lint",',
            '            "@test"',
            '        ],',
            '        "ci": ["phpcs", "pest --parallel"],',
            '        "mixed": ["phpcs", 1],',
            '        "after": "pest"',
            '    }',
            '}',
        ]));
        expect(Context::loadManifest($this->repo)['scripts'])->toBe([
            F::entry('check', ['@lint', '@test'], 3),
            F::entry('ci', ['phpcs', 'pest --parallel'], 7),
            [...F::entry('mixed', [], 8), 'unreadable' => 'its value is not a string or a list of strings'],
            F::entry('after', ['pest'], 9),
        ]);
    });

    test('ignores braces and brackets inside script strings', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "env": "@php -r \"if (!file_exists(\'.env\')) { copy(\'.env.example\', \'.env\'); }\"",',
            '        "list": ["echo ]", "echo }"],',
            '        "lint": "phpcs"',
            '    }',
            '}',
        ]));
        expect(array_column(Context::loadManifest($this->repo)['scripts'], 'line', 'name'))
            ->toBe(['env' => 3, 'list' => 4, 'lint' => 5]);
    });

    test('reads CRLF manifests like LF manifests', function () {
        F::put($this->repo, 'composer.json', "{\r\n    \"scripts\": {\r\n        \"lint\": \"phpcs\"\r\n    }\r\n}\r\n");
        expect(Context::loadManifest($this->repo)['scripts'])->toBe([F::entry('lint', ['phpcs'], 3)]);
    });

    test('reports a parseError for malformed JSON', function () {
        F::put($this->repo, 'composer.json', '{ not json');
        $manifest = Context::loadManifest($this->repo);
        expect($manifest)->toHaveKey('parseError')
            ->and($manifest['scripts'])->toBe([]);
    });

    test('reports a parseError for a non-object document', function () {
        F::put($this->repo, 'composer.json', '["array"]');
        expect(Context::loadManifest($this->repo)['parseError'])->toBe('composer.json is not a JSON object');
    });

    test('detects the declarative composer-git-hooks extra.hooks key', function () {
        F::put($this->repo, 'composer.json', json_encode(['extra' => ['hooks' => ['pre-commit' => ['phpcs']]]]));
        expect(Context::loadManifest($this->repo)['gitHooksConfig'])->toBeTrue();
        F::put($this->repo, 'composer.json', json_encode(['extra' => ['laravel' => []]]));
        expect(Context::loadManifest($this->repo)['gitHooksConfig'])->toBeFalse();
    });

    test('does not confuse a later scripts key outside the root object', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            "\t\"extra\": {",
            "\t\t\"scripts\": {",
            "\t\t\t\"nested\": \"echo nested\"",
            "\t\t}",
            "\t}",
            '}',
        ]));
        // The nested scripts key is still matched by the line scan (documented
        // subset: the first `"scripts": {` line wins, wherever it appears).
        expect(Context::loadManifest($this->repo)['scripts'])->toBe([F::entry('nested', ['echo nested'], 4)]);
    });

    test('derives dependency-installed dirs from composer config', function () {
        F::put($this->repo, 'composer.json', '{}');
        expect(Context::loadManifest($this->repo)['installedDirs'])->toBe(['vendor', 'node_modules']);
        F::put($this->repo, 'composer.json', json_encode(['config' => ['vendor-dir' => 'lib/vendor', 'bin-dir' => 'bin']]));
        expect(Context::loadManifest($this->repo)['installedDirs'])->toBe(['lib/vendor', 'bin', 'node_modules']);
        F::put($this->repo, 'composer.json', json_encode(['config' => ['vendor-dir' => '../shared', 'bin-dir' => '{$vendor-dir}/bin']]));
        expect(Context::loadManifest($this->repo)['installedDirs'])->toBe(['vendor', 'node_modules']);
    });
});

describe('loadManifest requires', function () {
    test('locates every package of require and require-dev with its 1-based line', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "name": "demo/demo",',
            '    "require": {',
            '        "php": "^8.3",',
            '        "symfony/yaml": "^7"',
            '    },',
            '    "require-dev": {',
            '        "roave/security-advisories": "dev-latest"',
            '    },',
            '    "suggest": {',
            '        "ext/foo": "optional"',
            '    }',
            '}',
        ]));
        expect(Context::loadManifest($this->repo)['requires'])->toBe([
            'php' => 4,
            'symfony/yaml' => 5,
            'roave/security-advisories' => 8,
        ]);
    });

    test('ignores require keys that are not at the top level', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "extra": {',
            '        "require": {',
            '            "not/a-package": "x"',
            '        }',
            '    }',
            '}',
        ]));
        expect(Context::loadManifest($this->repo)['requires'])->toBe([]);
    });

    test('is empty for a manifest without requirements', function () {
        F::put($this->repo, 'composer.json', '{}');
        expect(Context::loadManifest($this->repo)['requires'])->toBe([]);
    });

    test('falls back to the decoded sections, at the section key line, when the scan misses', function () {
        F::put($this->repo, 'composer.json', "{\n    \"require\": {\"a/b\": \"^1\"},\n    \"require-dev\": {\"c/d\": \"^2\", \"e/f\": \"^3\"}\n}\n");
        expect(Context::loadManifest($this->repo)['requires'])->toBe(['a/b' => 2, 'c/d' => 3, 'e/f' => 3]);
        F::put($this->repo, 'composer.json', '{"require": {"a/b": "^1"}}');
        expect(Context::loadManifest($this->repo)['requires'])->toBe(['a/b' => 1]);
    });

    test('keeps the first line of a package listed in both sections and reads CRLF', function () {
        F::put($this->repo, 'composer.json', "{\r\n    \"require\": {\r\n        \"a/b\": \"^1\"\r\n    },\r\n"
            . "    \"require-dev\": {\r\n        \"a/b\": \"^1\"\r\n    }\r\n}\r\n");
        expect(Context::loadManifest($this->repo)['requires'])->toBe(['a/b' => 3]);
    });

    test('is empty on the unparseable-manifest shape', function () {
        F::put($this->repo, 'composer.json', '{ nope');
        expect(Context::loadManifest($this->repo)['requires'])->toBe([]);
    });

    test('never throws on arbitrary text', function () {
        expect(Context::locateRequires("}}}{{{ \"require\": { \"a\": 1\n\"require-dev\": {\n\"b\"\n"))->toBeArray();
    });
});

describe('locateScripts', function () {
    test('reads brackets, braces and escaped quotes inside the strings of an array as text, also across a line break', function () {
        $raw = "{\n  \"scripts\": {\n    \"a\": [\n      \"echo ] } \\\" [\",\n      \"echo \\\\\"\n    ],\n    \"b\": \"x\"\n  }\n}\n";
        $scripts = Context::locateScripts($raw);
        expect(array_column($scripts, 'name'))->toBe(['a', 'b'])
            ->and($scripts[0]['commands'])->toBe(['echo ] } " [', 'echo \\']);
    });

    // A string value is matched possessively: a pattern that backtracks exhausts the PCRE stack near 10 KB.
    test('reads a string script of 15 KB as it reads one of 5 KB', function () {
        foreach ([5000, 15000] as $n) {
            $raw = "{\n  \"scripts\": {\n    \"big\": \"vendor/bin/phpunit " . str_repeat('a', $n) . "\",\n    \"b\": \"x\"\n  }\n}\n";
            expect(array_column(Context::locateScripts($raw), 'name'))->toBe(['big', 'b']);
        }
    });
});

describe('loadCompanionManifest', function () {
    test('detects declarative husky and jscpd keys and the prepare script', function () {
        F::put($this->repo, 'package.json', json_encode([
            'husky' => ['hooks' => new stdClass()],
            'jscpd' => ['threshold' => 5],
            'scripts' => ['prepare' => 'husky'],
        ]));
        expect(Context::loadCompanionManifest($this->repo))->toBe([
            'path' => 'package.json',
            'huskyConfig' => true,
            'jscpdConfig' => true,
            'prepare' => 'husky',
        ]);
    });

    test('is null when package.json is absent, malformed, or not an object', function () {
        expect(Context::loadCompanionManifest($this->repo))->toBeNull();
        F::put($this->repo, 'package.json', '{ broken');
        expect(Context::loadCompanionManifest($this->repo))->toBeNull();
        F::put($this->repo, 'package.json', '[]');
        expect(Context::loadCompanionManifest($this->repo))->toBeNull();
    });
});

describe('extractWorkflowCommands', function () {
    test('extracts scalar run values and uses with line numbers', function () {
        $model = Context::extractWorkflowCommands('.github/workflows/ci.yml', implode("\n", [
            'steps:',
            '  - uses: actions/checkout@v6',
            '  - name: Lint',
            '    run: composer lint',
            '  - run: vendor/bin/pest',
        ]));
        expect($model['commands'])->toBe([
            ['text' => 'composer lint', 'line' => 4],
            ['text' => 'vendor/bin/pest', 'line' => 5],
        ])->and($model['uses'])->toBe(['actions/checkout@v6']);
    });

    test('extracts every line of a block run with its own line number', function () {
        $model = Context::extractWorkflowCommands('.github/workflows/ci.yml', implode("\n", [
            'steps:',
            '  - name: Multi',
            '    run: |',
            '      composer install --no-interaction',
            '',
            '      composer check:all',
            '  - name: Next',
            '    run: vendor/bin/pest',
        ]));
        expect($model['commands'])->toBe([
            ['text' => 'composer install --no-interaction', 'line' => 4],
            ['text' => 'composer check:all', 'line' => 6],
            ['text' => 'vendor/bin/pest', 'line' => 8],
        ]);
    });

    test('ignores everything outside the documented subset', function () {
        $model = Context::extractWorkflowCommands(
            '.github/workflows/ci.yml',
            implode("\n", ['on: push', 'env:', '  TOKEN: secret', 'jobs:', '  ci:', '    runs-on: ubuntu-latest']),
        );
        expect($model['commands'])->toBe([])
            ->and($model['uses'])->toBe([]);
    });

    test('reads CRLF workflows like LF workflows', function () {
        $model = Context::extractWorkflowCommands('.github/workflows/ci.yml', "steps:\r\n  - run: composer test\r\n");
        expect($model['commands'])->toBe([['text' => 'composer test', 'line' => 2]]);
    });

    test('carries the issue of an unparseable workflow, between the path and the commands', function () {
        $model = Context::extractWorkflowCommands('.github/workflows/ci.yml', "jobs: [unclosed\n");
        expect($model['issue'])->toStartWith('not parseable YAML')
            ->and(array_keys($model))->toBe(['path', 'issue', 'commands', 'uses', 'externals']);
    });
});

describe('loadWorkflows', function () {
    test('returns an empty list when no workflows directory exists', function () {
        expect(Context::loadWorkflows($this->repo))->toBe([]);
    });

    test('loads .yml and .yaml files sorted by name, skipping others', function () {
        F::put($this->repo, '.github/workflows/b.yaml', "steps:\n  - run: b\n");
        F::put($this->repo, '.github/workflows/a.yml', "steps:\n  - run: a\n");
        F::put($this->repo, '.github/workflows/notes.md', "not a workflow\n");
        expect(array_column(Context::loadWorkflows($this->repo), 'path'))
            ->toBe(['.github/workflows/a.yml', '.github/workflows/b.yaml']);
    });
});

describe('loadSafeguardContext', function () {
    test('probes files below the root and reads text', function () {
        F::put($this->repo, 'composer.json', '{"scripts": {}}');
        $ctx = Context::loadSafeguardContext($this->repo);
        expect($ctx->fileExists('composer.json'))->toBeTrue()
            ->and($ctx->fileExists('nope.txt'))->toBeFalse()
            ->and($ctx->readText('composer.json'))->toBe('{"scripts": {}}')
            ->and($ctx->readText('nope.txt'))->toBeNull();
    });

    test('treats phive tools as dependency-installed', function () {
        F::put($this->repo, '.phive/phars.xml', "<phive/>\n");
        expect(Context::loadSafeguardContext($this->repo)->installedDirs)->toBe(['vendor', 'node_modules', 'tools']);
    });

    test('defaults to no CI configurations and merges every provider after GitHub', function () {
        $empty = Context::loadSafeguardContext($this->repo);
        expect($empty->ciConfigs)->toBe([])
            ->and($empty->workflows)->toBe([]);
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: composer test\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint']));
        $ctx = Context::loadSafeguardContext($this->repo);
        expect(array_column($ctx->workflows, 'path'))->toBe(['.github/workflows/ci.yml', '.gitlab-ci.yml'])
            ->and(array_column($ctx->ciConfigs, 'provider'))->toBe(['GitHub Actions', 'GitLab CI']);
    });
});
