<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\Hooks;
use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ShellSegments;
use Trellis\Safeguards\ShellWords;
use Trellis\Tests\Safeguards\Support\Recognition;

// No upstream test: ShellSegments / ShellLexer have no upstream file. Pins
// the command-position rule: which words of a command are invocations, what masks them,
// the shell syntax that is not a command, and the bounds of the reading (what a report
// says of a command over a bound is in ReportBoundsTest).
// Wrappers and `-c` bodies are in ShellWrappersTest, the memo in ShellMemoTest.

describe('candidates', function () {
    test('are not produced for arguments, comments or quoted text', function () {
        $none = [
            'echo "Running phpunit"', 'git commit -m "add rector"', 'command -v deptrac', 'chmod +x phpunit.phar',
            'wget -O phpunit.phar https://x', 'mv rector.phar /usr/local/bin/rector', 'cd tools/rector && composer install',
            'composer bin psalm install', '# vendor/bin/phpunit', 'composer install # then vendor/bin/deptrac analyse',
            'echo vendor/bin/phpunit; echo "a && vendor/bin/pest"',
        ];
        expect(Recognition::kinds($none))->toBe(array_fill_keys($none, null));
        foreach (['rector', 'deptrac', 'composer-unused'] as $tool) {
            expect(Recognition::byTool($tool, 'echo vendor/bin/' . $tool))->toBeFalse();
        }
    });

    test('split on separators outside quotes only', function () {
        expect(ShellSegments::candidates('echo "a && b"; vendor/bin/pint'))->toBe(['vendor/bin/pint'])
            ->and(ShellSegments::candidates("vendor/bin/pint | tee log\nvendor/bin/phpcs & wait"))->toBe(['vendor/bin/pint'])
            ->and(ShellSegments::maskedCandidates("vendor/bin/pint | tee log\nvendor/bin/phpcs & wait"))->toContain('vendor/bin/phpcs')
            ->and(ShellSegments::candidates('(cd x && vendor/bin/pint)'))->toContain('vendor/bin/pint')
            ->and(ShellSegments::candidates("vendor/bin/pint \\\n  --test"))->toBe(['vendor/bin/pint    --test'])
            ->and(ShellSegments::candidates('vendor/bin/phpunit 2>&1'))->toBe(['vendor/bin/phpunit 2>&1']);
    });

    test('drop segments that are not gating', function () {
        expect(Shell::recognizeCheck('vendor/bin/phpunit || true'))->toBeNull()
            ->and(Shell::recognizeCheck('vendor/bin/phpunit || :'))->toBeNull()
            ->and(Shell::recognizeCheck('vendor/bin/phpunit || exit 0'))->toBeNull()
            ->and(Shell::recognizeCheck('vendor/bin/phpunit || echo "failed"'))->toBeNull()
            ->and(Shell::recognizeCheck('vendor/bin/phpunit || exit 1'))->toBe('test')
            ->and(Shell::recognizeCheck('vendor/bin/phpunit || vendor/bin/pest'))->toBe('test')
            ->and(Shell::recognizeCheck('rector process --help'))->toBeNull()
            ->and(Recognition::byTool('rector', 'vendor/bin/rector process --help'))->toBeFalse();
    });

    test('only candidates with a tool or hook first word, or a script reference, are kept', function () {
        expect(ShellSegments::analyse('cd x && echo hi && git status && vendor/bin/phpunit && lefthook run && @lint && composer test'))->toBe([
            'gating' => ['vendor/bin/phpunit', 'lefthook run', '@lint', 'composer test'],
            'masked' => [],
        ])
            ->and(ShellSegments::analyse('echo hi; cd x'))->toBe(['gating' => [], 'masked' => []])
            ->and(ShellWords::retains('./vendor/bin/phpunit --x'))->toBeTrue()
            ->and(ShellWords::retains('grumphp.phar run'))->toBeTrue()
            ->and(ShellWords::retains('echo phpunit'))->toBeFalse();
    });
});

describe('and-or lists and groups: what a final || masks', function () {
    test('a mask applies to the whole group', function () {
        expect(Shell::recognizeChecks('(cd x && vendor/bin/phpunit) || true'))->toBe([])
            ->and(Shell::recognizeChecks('{ vendor/bin/psalm; } || true'))->toBe([])
            ->and(Shell::recognizeChecks('(cd x && vendor/bin/phpunit) || exit 1'))->toBe(['test'])
            ->and(Shell::recognizeChecks('(cd x && vendor/bin/phpunit)'))->toBe(['test']);
    });

    test('a final || mask covers the whole and-or list, pipelines included', function () {
        $masked = [
            'vendor/bin/phpunit && echo ok || echo failed', 'vendor/bin/phpstan analyse | tee x.log || true',
            'vendor/bin/phpunit | tee log || :', 'cd x && vendor/bin/phpunit && vendor/bin/pint --test || exit 0',
            'a || vendor/bin/phpunit || true', '(vendor/bin/phpunit && echo ok) || true',
        ];
        foreach ($masked as $command) {
            expect(Shell::recognizeChecks($command))->toBe([], $command);
        }
    });

    test('only the list it ends is masked, and a gating || stays', function () {
        expect(Shell::recognizeChecks('vendor/bin/phpunit || exit 1'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit | tee log'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit; echo a || true'))->toBe(['test'])
            ->and(Shell::recognizeChecks("vendor/bin/phpunit\necho a || true"))->toBe(['test'])
            ->and(Shell::recognizeChecks('echo a || true; vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || true && echo done'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit & echo a || true'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpunit || vendor/bin/pest'))->toBe(['test']);
    });

    test('an and-or list at any depth is masked in one pass', function () {
        $deep = str_repeat('(', 4000) . 'vendor/bin/phpunit' . str_repeat(')||true', 4000);
        $started = microtime(true);
        expect(Shell::recognizeChecks($deep))->toBe([])
            ->and(microtime(true) - $started)->toBeLessThan(30.0);
    });
});

describe('and-or lists and groups: a command that carries no marks, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a command read alone (no marks) is not judged by its lists: composer scripts and recognizers keep their meaning', function () {
        expect(ShellSegments::candidates('composer lint && composer test'))->toBe(['composer lint', 'composer test'])
            ->and(ShellSegments::candidates('vendor/bin/phpcs && vendor/bin/phpunit; echo done'))->toBe(['vendor/bin/phpcs', 'vendor/bin/phpunit']);
    });
});

describe('shell syntax that is not a command', function () {
    test('a case pattern is not a command, on its own line or after ;;, and the body of an arm is one', function () {
        $none = [
            'phpunit) make unit ;;', 'psalm|phan) make types ;;', "case \$x in\n  phpunit) make unit ;;\n  psalm|phan) make types ;;\nesac",
            'case $x in a) echo ;; phpunit) make unit ;; esac',
        ];
        expect(Recognition::kinds($none))->toBe(array_fill_keys($none, null));
        expect(Shell::recognizeChecks("case \$x in\n  a) vendor/bin/phpunit ;;\nesac"))->toBe(['test'])
            ->and(Shell::recognizeChecks('case $x in a) echo ;; b) vendor/bin/phpunit ;; esac'))->toBe(['test'])
            ->and(Shell::recognizeChecks('case $x in a) vendor/bin/phpunit ;; b) echo || true ;; esac'))->toBe(['test']);
    });

    test('a function definition header is not a command', function () {
        $none = ['phpunit() {', 'function phpunit {', 'function phpunit() {', 'function phpunit { echo hi; }', 'phpunit() { echo hi; }'];
        expect(Recognition::kinds($none))->toBe(array_fill_keys($none, null));
        expect(Shell::recognizeChecks('vendor/bin/phpunit tests()'))->toBe(['test']);
    });

    test('a variable as the first word is an interpreter only before a path, not before a bare tool word', function () {
        expect(Shell::recognizeChecks('$ECHO phpunit'))->toBe([])
            ->and(Shell::recognizeChecks('$ECHO vendor/bin/phpunit'))->toBe(['test']);
    });

    test('command substitution is opaque', function () {
        $none = ['`vendor/bin/phpunit`', '$(vendor/bin/phpunit)', 'echo $(vendor/bin/phpunit)', 'FOO=$(vendor/bin/phpunit) bar', 'PHPUNIT=`which phpunit`'];
        expect(Recognition::kinds($none))->toBe(array_fill_keys($none, null));
        expect(Shell::recognizeChecks('"$(pwd)/vendor/bin/phpunit"'))->toBe(['test'])
            ->and(Shell::recognizeChecks('$(pwd)/vendor/bin/phpunit --testdox'))->toBe(['test']);
    });

    test('an array assignment is not a command', function () {
        $none = ['TOOLS=(phpunit psalm)', 'TOOLS=(vendor/bin/phpunit vendor/bin/psalm) && echo $TOOLS'];
        expect(Recognition::kinds($none))->toBe(array_fill_keys($none, null));
    });

    test('a comment at a word start ends the command, # inside a word does not', function () {
        expect(Shell::recognizeChecks('echo x # ; vendor/bin/phpunit'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/pest #; vendor/bin/phpcs'))->toBe(['test'])
            ->and(Shell::recognizeChecks('echo a#b; vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks("echo x\n# vendor/bin/phpunit\nvendor/bin/phpcs"))->toBe(['lint']);
    });
});

describe('script references and hook runners at the command position', function () {
    test('references in text, comments and masked commands are not references', function () {
        $none = [
            'echo "::error::please run composer fix locally"', 'composer install # then composer lint', 'composer test || true',
            'composer test --help', 'apt-get install -y composer git',
        ];
        foreach ($none as $command) {
            expect(Shell::extractRunReferences($command))->toBe([], $command);
        }
        expect(Shell::extractRunReferences('composer lint && composer run-script test; @build'))->toBe(['lint', 'test']);
    });

    test('@name names a script only at the very start of the command', function () {
        expect(Shell::extractRunReferences('@lint && @test'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('@lint ; @test'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('composer lint && @test'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('echo a && @test'))->toBe([])
            ->and(Shell::extractRunReferences('echo start && @test'))->toBe([])
            ->and(Shell::extractRunReferences('@test'))->toBe(['test'])
            ->and(Shell::extractRunReferences('@test --filter x && composer lint'))->toBe(['test', 'lint']);
    });

    test('a masked @name is not a reference', function () {
        expect(Shell::underMask(static fn(): array => Shell::extractRunReferences('@test || true')))->toBe([])
            ->and(Shell::underMask(static fn(): array => Shell::extractRunReferences('composer test || true')))->toBe(['test'])
            ->and(Shell::extractRunReferences('composer test || true'))->toBe([]);
    });

    test('runsHooks reads a hook runner only where a command would run', function () {
        expect(Hooks::runsHooks('echo pre-commit run'))->toBeFalse()
            ->and(Hooks::runsHooks('git commit -m "lefthook run"'))->toBeFalse()
            ->and(Hooks::runsHooks('grumphp git:init'))->toBeFalse()
            ->and(Hooks::runsHooks('pre-commit run --all-files'))->toBeTrue()
            ->and(Hooks::runsHooks('npx lefthook run pre-commit'))->toBeTrue()
            ->and(Hooks::runsHooks('vendor/bin/grumphp run'))->toBeTrue();
    });
});

describe('path forms', function () {
    test('accept ./, an absolute path, variable, home and expression prefixes, and simple-phpunit', function () {
        $forms = [
            './phpunit', './phpunit.phar', '/usr/local/bin/phpunit', '$CI_PROJECT_DIR/vendor/bin/phpunit',
            '${CI_PROJECT_DIR}/vendor/bin/phpunit', '~/.composer/vendor/bin/phpunit', '${{ github.workspace }}/vendor/bin/phpunit',
            'vendor/bin/simple-phpunit', './vendor/bin/simple-phpunit --colors',
        ];
        expect(Recognition::kinds($forms))->toBe(array_fill_keys($forms, 'test'));
    });

    test('accept Windows separators, launcher extensions, variables and shells', function () {
        $forms = [
            'vendor\bin\phpunit', '.\vendor\bin\phpunit', 'vendor\bin\phpunit.exe', 'vendor/bin/phpunit.bat', 'vendor/bin/phpunit.cmd',
            '%CD%/vendor/bin/phpunit', '$env:X\vendor\bin\phpunit', '& vendor\bin\phpunit', 'call vendor\bin\phpunit.bat',
            'cmd /c vendor\bin\phpunit', 'cmd.exe /c vendor\bin\phpunit', 'powershell -Command "vendor\bin\phpunit"',
            'pwsh -c "vendor\bin\phpunit"', 'powershell.exe -NoProfile -Command vendor\bin\phpunit',
        ];
        expect(Recognition::kinds($forms))->toBe(array_fill_keys($forms, 'test'));
    });

    test('keep requiring a bin/ or tools/ directory, or ./, before a tool word', function () {
        expect(Recognition::byTool('rector', 'build/rector'))->toBeFalse()
            ->and(Recognition::byTool('rector', 'my-rector'))->toBeFalse()
            ->and(Recognition::byTool('rector', 'tools/rector'))->toBeTrue()
            ->and(Recognition::byTool('rector', './rector'))->toBeTrue()
            ->and(Recognition::byTool('rector', 'rector'))->toBeTrue();
    });

    test('a tool word is read under any vendor path, and php -l after skipped options', function () {
        expect(Shell::recognizeChecks('php vendor/phpunit/phpunit/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('vendor/friendsofphp/php-cs-fixer/php-cs-fixer fix'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('php vendor/squizlabs/php_codesniffer/bin/phpcs src'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('php -d display_errors=1 -l a.php'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('php -n -ddisplay_errors=1 --syntax-check a.php'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('build/vendorless/phpunit'))->toBe([]);
    });
});

describe('negative subcommand lists', function () {
    test('rector, deptrac and composer-unused accept redirects, paths and separate-value options', function () {
        expect(Recognition::byTool('rector', 'vendor/bin/rector src --dry-run'))->toBeTrue()
            ->and(Recognition::byTool('rector', 'vendor/bin/rector --dry-run 2>&1'))->toBeTrue()
            ->and(Recognition::byTool('rector', 'rector detect-node'))->toBeFalse()
            ->and(Recognition::byTool('rector', 'rector completion bash'))->toBeFalse()
            ->and(Recognition::byTool('deptrac', 'vendor/bin/deptrac 2>&1'))->toBeTrue()
            ->and(Recognition::byTool('deptrac', 'vendor/bin/deptrac --config-file deptrac.yaml'))->toBeTrue()
            ->and(Recognition::byTool('deptrac', 'deptrac changed-files'))->toBeFalse()
            ->and(Recognition::byTool('deptrac', 'deptrac help'))->toBeFalse()
            ->and(Recognition::byTool('composer-unused', 'vendor/bin/composer-unused composer.json'))->toBeTrue()
            ->and(Recognition::byTool('composer-unused', 'composer-unused list'))->toBeFalse()
            ->and(Recognition::byTool('composer-unused', 'composer-unused help'))->toBeFalse();
    });
});

describe('the bounds of a command', function () {
    // every test starts and ends with an unspent YAML budget: none reads YAML, and the reset keeps the describe independent of what ran before
    beforeEach(fn() => ConfigText::resetBudget());
    afterEach(fn() => ConfigText::resetBudget());

    // `$runs` test runs in a group whose status is discarded
    $masked = static fn(int $runs): string => '(' . implode('; ', array_map(static fn(int $i): string => "vendor/bin/phpunit --g{$i}", range(1, $runs))) . ') || true';

    test('a command is read up to 16 KiB and 1,024 words, and not beyond', function () {
        $atBytes = 'vendor/bin/phpunit ' . str_repeat('x', ShellWords::MAX_COMMAND_BYTES - 19);
        $atWords = 'vendor/bin/phpunit ' . implode(' ', array_fill(0, ShellWords::MAX_COMMAND_WORDS - 1, 'a'));
        expect(strlen($atBytes))->toBe(ShellWords::MAX_COMMAND_BYTES)
            ->and(ShellWords::exceedsCaps($atBytes))->toBeFalse()
            ->and(ShellWords::exceedsCaps($atBytes . 'x'))->toBeTrue()
            ->and(ShellWords::exceedsCaps($atWords))->toBeFalse()
            ->and(ShellWords::exceedsCaps($atWords . ' a'))->toBeTrue()
            ->and(Shell::recognizeChecks($atBytes))->toBe(['test'])
            ->and(Shell::recognizeChecks($atWords))->toBe(['test'])
            ->and(Shell::recognizeChecks($atBytes . 'x'))->toBe([])
            ->and(Shell::recognizeChecks($atWords . ' a'))->toBe([])
            ->and(ShellWords::exceedsCaps(str_repeat(' ', 3000) . 'vendor/bin/phpunit'))->toBeFalse();
    });

    test('a command over 16 KiB recognizes nothing', function () {
        $padding = str_repeat('x', ShellWords::MAX_COMMAND_BYTES);
        expect(Shell::recognizeChecks('vendor/bin/phpunit ' . $padding))->toBe([])
            ->and(Shell::extractRunReferences('composer lint ' . $padding))->toBe([])
            ->and(Shell::hasCoverageMinimum('vendor/bin/pest --coverage --min=80 ' . $padding))->toBeFalse()
            ->and(Shell::recognizeChecks('vendor/bin/phpunit ' . substr($padding, 0, 1000)))->toBe(['test']);
        expect(Shell::recognizeChecks('vendor/bin/phpunit' . str_repeat(' ', ShellWords::MAX_COMMAND_BYTES - 19)))->toBe(['test']);
    });

    test('a command keeps up to 64 invocations; with more it has none, and says so', function () {
        $of = static fn(int $n): string => implode(' && ', array_map(static fn(int $i): string => "vendor/bin/phpunit --g$i", range(1, $n)));
        expect(count(ShellSegments::analyse($of(64))['gating']))->toBe(64)
            ->and(ShellSegments::overflows($of(64)))->toBeFalse()
            ->and(ShellSegments::analyse($of(65)))->toBe(['gating' => [], 'masked' => []])
            ->and(ShellSegments::overflows($of(65)))->toBeTrue()
            ->and(Shell::unreadable($of(65)))->toBe('has too many invocations or is too complex')
            ->and(Shell::unreadable($of(64)))->toBeNull()
            ->and(Shell::unreadable(str_repeat('x', ShellWords::MAX_COMMAND_BYTES + 1)))->toBe('is over 16384 bytes or 1024 words')
            ->and(Shell::recognizeChecks($of(65) . ' && vendor/bin/phpcs'))->toBe([]);
    });

    test('a command over a bound overflows, is read as nothing and says why; one under it does not overflow', function (string $over, string $under) {
        expect(ShellSegments::overflows($over))->toBeTrue()
            ->and(ShellSegments::analyse($over))->toBe(['gating' => [], 'masked' => []])
            ->and(Shell::unreadable($over))->toBe('has too many invocations or is too complex')
            ->and(ShellSegments::overflows($under))->toBeFalse();
    })->with([
        'more than 64 invocations in a group whose status is discarded' => [$masked(70), $masked(60)],
        'more than 256 candidates, all the same one: unread, not one candidate' => [implode(' && ', array_fill(0, 300, 'vendor/bin/phpunit')), implode(' && ', array_fill(0, 200, 'vendor/bin/phpunit'))],
        // a lone prefix word is work and no candidate, so the candidate cap is not what stops these
        'more than 400 segments of work, none a candidate: unread, not empty' => [implode('; ', array_fill(0, 401, 'sudo')), implode('; ', array_fill(0, 400, 'sudo'))],
    ]);

    test('a command that takes more work than one command may is unread, not read as having no check', function () {
        $find = 'find . ' . str_repeat('-exec find . ', 300) . '-exec vendor/bin/phpunit {} \;';
        $gather = implode(' ; ', array_map(static fn(int $i): string => "(sh -c 'vendor/bin/phpunit --g{$i}')", range(1, 130)));
        foreach ([$find, $gather] as $command) {
            expect(ShellSegments::overflows($command))->toBeTrue()
                ->and(Shell::unreadable($command))->toBe('has too many invocations or is too complex');
        }
    });

    test('find reads up to 8 -exec actions and no more', function () {
        $execs = static fn(int $n, string $last): string => 'find . -name x ' . str_repeat('-exec echo {} + ', $n) . "-exec {$last} {} +";
        expect(Shell::recognizeChecks($execs(7, 'vendor/bin/phpunit')))->toBe(['test'])
            ->and(Shell::recognizeChecks($execs(8, 'vendor/bin/phpunit')))->toBe([]);
    });

    test('shell -c bodies are read three levels deep', function () {
        expect(Shell::recognizeChecks("sh -c 'vendor/bin/phpunit'"))->toBe(['test'])
            ->and(Shell::recognizeChecks('sh -c "sh -c \'vendor/bin/phpunit\'"'))->toBe(['test'])
            ->and(Shell::recognizeChecks('sh -c "sh -c \"sh -c \'vendor/bin/phpunit\'\""'))->toBe(['test'])
            ->and(Shell::recognizeChecks('sh -c "sh -c \"sh -c \\\"sh -c \'vendor/bin/phpunit\'\\\"\""'))->toBe([]);
    });

    test('wrappers nest four deep: the fifth is not unwrapped', function () {
        expect(Shell::recognizeChecks('php php php php vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('docker run i composer exec -- php php php vendor/bin/phpunit'))->toBe([]);
    });
});
