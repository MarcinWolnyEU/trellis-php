<?php

declare(strict_types=1);

use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: a composer script that is not read (a value that is no string or list of strings, a command over the
// invocation cap, the command budget spent) keeps its name and line, makes the kinds that nothing wires unknown instead of
// absent, and is named in their notes.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
    $this->levels = fn(): array => array_map(
        fn(string $id): string => ($this->result)($id)['evidence'],
        ['lint' => 'lint-script', 'typecheck' => 'typecheck-script', 'test' => 'test-script'],
    );
    // one command of 70 invocations: more than a command is read with
    $this->tooManyInvocations = implode(' && ', array_map(static fn(int $i): string => "vendor/bin/phpunit --g{$i}", range(1, 70)));
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
    ConfigText::resetBudget();
});

describe('a script that is not read makes the kinds that are not wired unknown', function () {
    test('a script that is not a string or a list of strings keeps its name and line and has no commands', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "stan": ["phpstan", 1],',
            '        "obj": {"a": "b"},',
            '        "lint": "phpcs"',
            '    }',
            '}',
        ]));

        expect(Context::loadManifest($this->repo)['scripts'])->toBe([
            [...F::entry('stan', [], 3), 'unreadable' => 'its value is not a string or a list of strings'],
            [...F::entry('obj', [], 4), 'unreadable' => 'its value is not a string or a list of strings'],
            F::entry('lint', ['phpcs'], 5),
        ]);
    });

    test('CI runs composer stan and the script is not a string: only the kinds that are not wired become unknown', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "lint": "phpcs",',
            '        "test": "vendor/bin/phpunit",',
            '        "stan": ["phpstan analyse", 1]',
            '    }',
            '}',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint', 'composer test', 'composer stan']));

        expect(($this->levels)())->toBe(['lint' => 'structurally-wired', 'typecheck' => 'unknown', 'test' => 'structurally-wired'])
            ->and(($this->result)('typecheck-script')['notes'])->toBe(
                "composer.json script 'stan' is not read (its value is not a string or a list of strings); it may be the typecheck check",
            )
            ->and(($this->result)('typecheck-script')['locations'])->toBe([['path' => 'composer.json', 'range' => ['start' => ['line' => 5], 'end' => ['line' => 5]]]]);
    });

    test('a manifest whose scripts are all read reads absent for a kind that no script runs', function () {
        F::put($this->repo, 'composer.json', F::manifest(['lint' => 'phpcs', 'test' => 'vendor/bin/phpunit']));

        expect(($this->levels)()['typecheck'])->toBe('absent');
    });

    test('the auto-scripts object of Symfony Flex is data, not an unread script: a Symfony project does not read unknown for it', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "auto-scripts": {',
            '            "cache:clear": "symfony-cmd",',
            '            "assets:install %PUBLIC_DIR%": "symfony-cmd"',
            '        },',
            '        "post-install-cmd": ["@auto-scripts"],',
            '        "lint": "phpcs"',
            '    }',
            '}',
        ]));

        expect(array_column(Context::loadManifest($this->repo)['scripts'], 'name'))->toBe(['post-install-cmd', 'lint'])
            ->and(($this->levels)()['typecheck'])->toBe('absent');
    });

    test('an over-cap command makes only that script unread: the scripts CI runs stay wired', function () {
        F::put($this->repo, 'composer.json', F::manifest(['big' => $this->tooManyInvocations, 'lint' => 'phpcs', 'test' => 'vendor/bin/phpunit']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint', 'composer test']));

        expect(($this->levels)())->toBe(['lint' => 'structurally-wired', 'typecheck' => 'unknown', 'test' => 'structurally-wired'])
            ->and(($this->result)('typecheck-script')['notes'])->toBe(
                "composer.json script 'big' is not read (a command has too many invocations or is too complex; not read); it may be the typecheck check",
            );
        $loaded = Context::loadManifest($this->repo);
        expect($loaded['parseError'] ?? null)->toBeNull()
            ->and(array_column($loaded['scripts'], 'name'))->toBe(['big', 'lint', 'test'])
            ->and($loaded['scripts'][0]['commands'])->toBe([]);
    });

    test('a reference to a script that is not read is a dead end and never wires', function () {
        F::put($this->repo, 'composer.json', F::manifest(['bad' => $this->tooManyInvocations, 'test' => '@bad']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test']));

        expect(($this->result)('test-script')['evidence'])->toBe('unknown')
            ->and(($this->result)('test-script')['notes'])->toContain(
                "composer.json script 'bad' is not read (a command has too many invocations or is too complex; not read); it may be the test check",
            );
    });

    test('a repeated key is read as its last value: a good first script does not stand for one that is not read', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "test": "vendor/bin/phpunit",',
            '        "test": 1',
            '    }',
            '}',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test']));

        expect(($this->levels)()['test'])->toBe('unknown')
            ->and(array_column(Context::loadManifest($this->repo)['scripts'], 'line'))->toBe([4]);
    });

    test('a repeated key whose last value is read is that value', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "scripts": {',
            '        "test": 1,',
            '        "test": "vendor/bin/phpunit"',
            '    }',
            '}',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test']));

        expect(($this->levels)()['test'])->toBe('structurally-wired');
    });

    test('a script name of 10 KB is cut in the notes at a character boundary, and the value is never shown', function () {
        $name = str_repeat('é', 5000);
        F::put($this->repo, 'composer.json', "{\n    \"scripts\": {\n        \"{$name}\": [\"secret-token-body\", 1]\n    }\n}\n");

        $notes = ($this->result)('lint-script')['notes'];
        expect(strlen($notes))->toBeLessThan(260)
            ->and(mb_check_encoding($notes, 'UTF-8'))->toBeTrue()
            ->and($notes)->toStartWith("composer.json script '" . str_repeat('é', 40) . "' is not read")
            ->and($notes)->not->toContain('secret-token-body');
    });

    test('at most 20 unread scripts are named, and the rest are counted', function () {
        $scripts = [];
        for ($i = 1; $i <= 25; $i++) {
            $scripts[] = "        \"s{$i}\": 1" . ($i < 25 ? ',' : '');
        }
        F::put($this->repo, 'composer.json', "{\n    \"scripts\": {\n" . implode("\n", $scripts) . "\n    }\n}\n");

        $result = ($this->result)('test-script');
        expect($result['evidence'])->toBe('unknown')
            ->and(substr_count($result['notes'], 'is not read'))->toBe(20)
            ->and($result['notes'])->toEndWith('; and 5 more unread scripts')
            ->and($result['locations'])->toHaveCount(20);
    });
});

describe('a spent script budget unreads the scripts after it and nothing else', function () {
    // The scripts are charged to the command budget of the CI files, script by script: one the budget refuses costs nothing.
    test('the script past the budget is unread and named: the manifest loads, and the scripts before it keep their commands', function () {
        $scripts = [];
        for ($i = 0; $i < CiFiles::MAX_COMMANDS + 1; $i++) {
            $scripts["s{$i}"] = "echo {$i}";
        }
        F::put($this->repo, 'composer.json', F::manifest($scripts));

        // read alone against a budget of its own, and as the context of an inspection holds it
        foreach ([Context::loadManifest($this->repo, new CiFiles()), Context::loadSafeguardContext($this->repo)->manifest] as $loaded) {
            expect($loaded['parseError'] ?? null)->toBeNull()
                ->and(count($loaded['scripts']))->toBe(CiFiles::MAX_COMMANDS + 1)
                ->and($loaded['scripts'][0]['commands'])->toBe(['echo 0'])
                ->and($loaded['scripts'][CiFiles::MAX_COMMANDS]['commands'])->toBe([])
                ->and($loaded['scripts'][CiFiles::MAX_COMMANDS]['unreadable'])->toContain('the commands of the CI files and composer scripts of this repository exceed the budget of 8000 commands');
        }
        $result = ($this->result)('test-script');
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('exceed the budget of 8000 commands');
    });

    test('a single list script of more commands than the budget is not read, and the note says so', function () {
        $lines = array_map(static fn(int $i): string => "      \"echo {$i}\"", range(1, 9000));
        F::put($this->repo, 'composer.json', "{\n  \"scripts\": {\n    \"all\": [\n" . implode(",\n", $lines) . "\n    ]\n  }\n}\n");
        expect(($this->result)('test-script')['notes'])->toContain('budget of 8000 commands');
    });
});
