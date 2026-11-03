<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\Shell;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Recognition;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;

// Port of src/safeguards/shell.test.ts — bun/npm/biome/tsc commands rewritten
// as composer/PHP-tool commands exercising the same rules.
// The ported tests are in extractRunReferences, recognizeCheck, hasCoverageMinimum, isExecutableRunner
// and extractLocalPaths; the other describes (the tool tables, recognizeChecks, command-position
// matching, the `invokes*` predicates, the opaque task runners) have no upstream peer.

beforeEach(fn() => ConfigText::resetBudget());
afterEach(fn() => ConfigText::resetBudget());

describe('extractRunReferences', function () {
    test('recognizes the documented reference forms', function () {
        expect(Shell::extractRunReferences('composer lint'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('composer run check:all'))->toBe(['check:all'])
            ->and(Shell::extractRunReferences('composer run-script test'))->toBe(['test'])
            ->and(Shell::extractRunReferences('@build'))->toBe(['build'])
            ->and(Shell::extractRunReferences('@composer cs-check'))->toBe(['cs-check'])
            ->and(Shell::extractRunReferences('php composer.phar run test:unit'))->toBe(['test:unit']);
    });

    test('collects every reference in a chained command, in order', function () {
        expect(Shell::extractRunReferences('composer lint && composer run typecheck; composer run-script test'))
            ->toBe(['lint', 'typecheck', 'test']);
    });

    test('ignores non-reference invocations', function () {
        expect(Shell::extractRunReferences('vendor/bin/pest'))->toBe([])
            ->and(Shell::extractRunReferences('php scripts/check-all.php'))->toBe([])
            ->and(Shell::extractRunReferences('vendor/bin/phpcs src'))->toBe([]);
    });

    test('never treats composer built-in commands or special @ commands as script references', function () {
        expect(Shell::extractRunReferences('composer install --no-interaction && composer validate --strict'))
            ->toBe([])
            ->and(Shell::extractRunReferences('composer exec phpunit'))->toBe([])
            ->and(Shell::extractRunReferences('@php vendor/bin/phpstan analyse'))->toBe([])
            ->and(Shell::extractRunReferences('@putenv XDEBUG_MODE=coverage'))->toBe([])
            ->and(Shell::extractRunReferences('composer run install'))->toBe(['install']);
    });

    test('recognizes @name only at the start of a composer command', function () {
        expect(Shell::extractRunReferences('@test:unit --filter Foo'))->toBe(['test:unit'])
            ->and(Shell::extractRunReferences('echo @lint'))->toBe([])
            ->and(Shell::extractRunReferences('git log --author=@lint'))->toBe([]);
    });

    test('options before a composer script name are skipped', function () {
        expect(Shell::extractRunReferences('composer run-script --timeout=0 test'))->toBe(['test'])
            ->and(Shell::extractRunReferences('composer --no-interaction test'))->toBe(['test'])
            ->and(Shell::extractRunReferences('composer run --timeout 0 lint'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('composer -d app run-script lint'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('composer --no-interaction install'))->toBe([])
            ->and(Shell::extractRunReferences('composer run-script --timeout=0'))->toBe([]);
    });
});

describe('recognizeCheck', function () {
    test('recognizes lint commands regardless of script naming', function () {
        expect(Shell::recognizeCheck('vendor/bin/php-cs-fixer fix --dry-run --diff'))->toBe('lint')
            ->and(Shell::recognizeCheck('php-cs-fixer check'))->toBe('lint')
            ->and(Shell::recognizeCheck('phpcs --standard=PSR12 src/'))->toBe('lint')
            ->and(Shell::recognizeCheck('./vendor/bin/pint --test'))->toBe('lint')
            ->and(Shell::recognizeCheck('vendor/bin/ecs'))->toBe('lint')
            ->and(Shell::recognizeCheck('ecs check src'))->toBe('lint')
            ->and(Shell::recognizeCheck('parallel-lint --exclude vendor .'))->toBe('lint')
            ->and(Shell::recognizeCheck("find src -name '*.php' -exec php -l {} +"))->toBe('lint')
            // `find … -exec x {} \;` ignores the status of `x`: it runs the lint, but does not gate on it
            ->and(Shell::recognizeCheck("find src -name '*.php' -exec php -l {} \\;"))->toBeNull()
            ->and(Shell::recognizeMaskedChecks("find src -name '*.php' -exec php -l {} \\;"))->toBe(['lint'])
            ->and(Shell::recognizeCheck('@php -l bootstrap/app.php'))->toBe('lint');
    });

    test('recognizes mago as lint only with its lint, format, or fix command', function () {
        expect(Shell::recognizeCheck('mago lint'))->toBe('lint')
            ->and(Shell::recognizeCheck('vendor/bin/mago lint --reporting-format=github'))->toBe('lint')
            ->and(Shell::recognizeCheck('mago format --check'))->toBe('lint')
            ->and(Shell::recognizeCheck('./vendor/bin/mago fmt --dry-run'))->toBe('lint')
            ->and(Shell::recognizeCheck('mago fix && git diff --exit-code'))->toBe('lint')
            ->and(Shell::recognizeCheck('mago guard'))->toBeNull()
            ->and(Shell::recognizeCheck('mago init'))->toBeNull()
            ->and(Shell::recognizeCheck('mago'))->toBeNull()
            ->and(Shell::recognizeCheck('composer require --dev carthage-software/mago'))->toBeNull()
            ->and(Shell::recognizeCheck('composer mago'))->toBeNull();
    });

    test('recognizes mago global options before its subcommand', function () {
        expect(Shell::recognizeCheck('mago --workspace src lint'))->toBe('lint')
            ->and(Shell::recognizeCheck('vendor/bin/mago --config=mago.toml --threads 4 format --check'))->toBe('lint')
            ->and(Shell::recognizeCheck('mago --no-version-check --php-version 8.3 --colors never fmt'))->toBe('lint')
            ->and(Shell::recognizeCheck('mago --allow-unsupported-php-version analyze'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('mago --workspace src guard'))->toBeNull()
            ->and(Shell::recognizeCheck('mago --config fmt.toml init'))->toBeNull();
    });

    test('recognizes php-cs-fixer options before its subcommand only in forms Symfony Console accepts', function () {
        expect(Shell::recognizeCheck('php-cs-fixer -v fix'))->toBe('lint')
            ->and(Shell::recognizeCheck('vendor/bin/php-cs-fixer --config=.php-cs-fixer.dist.php --dry-run check'))->toBe('lint')
            ->and(Shell::recognizeCheck('php-cs-fixer --no-interaction --ansi fix --diff'))->toBe('lint')
            ->and(Shell::recognizeCheck('php-cs-fixer --config .php-cs-fixer.php fix'))->toBeNull()
            ->and(Shell::recognizeCheck('php-cs-fixer --version; fix'))->toBeNull()
            ->and(Shell::recognizeCheck('php-cs-fixer -v list-files'))->toBeNull();
    });

    test('recognizes phpstan as the typecheck peer with its analyse command, named or by default', function () {
        expect(Shell::recognizeCheck('phpstan analyse'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('vendor/bin/phpstan analyse -c phpstan.neon --memory-limit=1G'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('php vendor/bin/phpstan analyze src'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('phpstan clear-result-cache'))->toBeNull()
            ->and(Shell::recognizeCheck('phpstan'))->toBe('typecheck');
    });

    test('recognizes mago as static analysis only with its analyze command', function () {
        expect(Shell::recognizeCheck('mago analyze'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('vendor/bin/mago analyse --reporting-format=github'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('mago lint && mago analyze'))->toBe('lint')
            ->and(Shell::recognizeCheck('mago list-files'))->toBeNull();
    });

    test('recognizes psalm and phan as static analysis', function () {
        expect(Shell::recognizeCheck('vendor/bin/psalm --no-cache'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('tools/psalm.phar --threads=4'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('phan --allow-polyfill-parser'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('psalm-plugin show'))->toBeNull();
    });

    test('recognizes test commands', function () {
        expect(Shell::recognizeCheck('vendor/bin/pest --parallel'))->toBe('test')
            ->and(Shell::recognizeCheck('phpunit --testsuite unit'))->toBe('test')
            ->and(Shell::recognizeCheck('XDEBUG_MODE=coverage ./vendor/bin/paratest -p4'))->toBe('test')
            ->and(Shell::recognizeCheck('vendor/bin/codecept run unit'))->toBe('test')
            ->and(Shell::recognizeCheck('composer exec phpunit'))->toBe('test')
            ->and(Shell::recognizeCheck('vendor/bin/codecept build'))->toBeNull();
    });

    test('ranks test over lint over typecheck within one command', function () {
        expect(Shell::recognizeCheck('phpstan analyse && phpcs && phpunit'))->toBe('test')
            ->and(Shell::recognizeCheck('phpstan analyse && phpcs'))->toBe('lint');
    });

    test('does not confuse a script reference with a check command', function () {
        expect(Shell::recognizeCheck('composer test'))->toBeNull()
            ->and(Shell::recognizeCheck('composer lint'))->toBeNull()
            ->and(Shell::recognizeCheck('composer phpunit'))->toBeNull()
            ->and(Shell::recognizeCheck('composer run phpstan'))->toBeNull()
            ->and(Shell::recognizeCheck('@phpcs'))->toBeNull()
            ->and(Shell::recognizeCheck('php scripts/check-all.php'))->toBeNull();
    });

    test('does not count package names or config files as tool invocations', function () {
        expect(Shell::recognizeCheck('composer require --dev phpunit/phpunit pestphp/pest'))->toBeNull()
            ->and(Shell::recognizeCheck('cp phpunit.xml.dist phpunit.xml'))->toBeNull()
            ->and(Shell::recognizeCheck('rm -rf .phpunit.cache'))->toBeNull()
            ->and(Shell::recognizeCheck('aws ecs update-service'))->toBeNull();
    });
});

describe('recognizeCheck: test tools', function () {
    test('recognizes behat, kahlan, tester, phpspec, infection, artisan test and run-tests.php', function () {
        $accept = [
            'vendor/bin/behat', 'behat --suite=x', 'kahlan', 'vendor/bin/kahlan --config=k.php',
            'vendor/bin/tester tests', 'tools/tester .', 'tester tests -s', 'tester .', 'vendor/bin/phpspec run', 'phpspec run -v',
            'phpspec --no-interaction run', 'vendor/bin/infection --threads=4', 'infection run',
            'infection --threads 4 run', 'php artisan test', 'php artisan test --parallel', './artisan test',
            'php run-tests.php', 'php run-tests.php tests/', 'php vendor/x/run-tests.php',
        ];
        expect(Recognition::kinds($accept))->toBe(array_fill_keys($accept, 'test'));
    });

    test('rejects generic, scaffolding and non-test subcommands', function () {
        $reject = [
            'behat --init', 'behat --definitions', 'phpspec describe App/Foo', 'phpspec',
            'infection configure', 'infection describe', 'infection make:mutator Foo', 'php artisan schedule:test',
            'php artisan make:test FooTest', 'php artisan', 'composer require behat/behat',
            'composer require --dev infection/infection',
        ];
        expect(Recognition::kinds($reject))->toBe(array_fill_keys($reject, null));
    });
});

describe('recognizeCheck: lint tools', function () {
    test('recognizes phpcbf, phpmd, phpmnd, jsonlint, editorconfig-checker and phpcheckstyle', function () {
        $accept = [
            'phpcbf src', 'vendor/bin/phpcbf', 'vendor/bin/phpmd analyze src', 'phpmd src text phpmd.xml',
            'vendor/bin/phpmnd src', 'jsonlint composer.json', 'vendor/bin/jsonlint x.json',
            'vendor/bin/editorconfig-checker', 'editorconfig-checker', 'vendor/bin/ec', 'tools/ec',
            'vendor/bin/phpcheckstyle --src src', 'phpcheckstyle --src src',
        ];
        expect(Recognition::kinds($accept))->toBe(array_fill_keys($accept, 'lint'));
    });

    test('rejects bare ec, lookalikes and phpmd housekeeping commands', function () {
        $reject = ['ec', 'ec2-describe-instances', 'phpmd init', 'phpmd migrate', 'phpmd.xml', 'aws ec2 describe-instances'];
        expect(Recognition::kinds($reject))->toBe(array_fill_keys($reject, null));
    });

    // a bare `ecs` may be another tool (`ecs deploy`, `ecs scale`, `ecs run` are not the coding standard): only its own forms count
    test('bare ecs counts only with an option, a redirect, check or no argument; vendor/bin/ecs counts with any argument', function () {
        $accept = [
            'ecs', 'ecs --fix', 'ecs -v', 'ecs check', 'ecs check src', 'ecs 2>&1', 'ecs &> out.txt',
            'vendor/bin/ecs', 'vendor/bin/ecs check', 'vendor/bin/ecs deploy', './vendor/bin/ecs run', 'vendor/bin/ec src',
        ];
        foreach ($accept as $command) {
            expect(Shell::recognizeChecks($command))->toBe(['lint'], $command);
        }
        foreach (['ecs deploy', 'ecs scale svc 3', 'ecs run task', 'ecs checkout', 'aws ecs update-service', 'echo ecs --fix', 'ec src'] as $command) {
            expect(Shell::recognizeChecks($command))->toBe([], $command);
        }
    });
});

describe('recognizeCheck: static analysis tools', function () {
    test('recognizes exakat project and analyze and artisan code:analyse', function () {
        $accept = ['exakat project -p x', 'php exakat.phar project -p x', 'exakat analyze -p x', 'php artisan code:analyse'];
        expect(Recognition::kinds($accept))->toBe(array_fill_keys($accept, 'typecheck'));
    });

    test('rejects the other exakat tasks', function () {
        $reject = ['exakat init -p x', 'exakat report', 'exakat doctor'];
        expect(Recognition::kinds($reject))->toBe(array_fill_keys($reject, null));
    });

    // `analyse` is the default command of PHPStan (`setDefaultCommand('analyse')` in its `bin/phpstan`)
    test('phpstan runs analyse when it is bare or has options and no command', function () {
        $analyse = [
            'phpstan', './vendor/bin/phpstan', 'vendor/bin/phpstan --no-progress', 'vendor/bin/phpstan --configuration=x',
            'phpstan -c phpstan.neon --level=max 2>&1', 'phpstan -c "a b.neon" --no-progress',
            'vendor/bin/phpstan --configuration="phpstan.${{ matrix.directory }}.neon.dist" --no-progress',
        ];
        foreach ($analyse as $command) {
            expect(Shell::recognizeChecks($command))->toBe(['typecheck'], $command);
        }
        expect(Shell::invokesPhpstanAnalyse('vendor/bin/phpstan --memory-limit=1G'))->toBeTrue();
    });

    test('the other commands of phpstan, and a composer script named phpstan, run no analysis', function () {
        foreach (['worker', 'fixer:worker', 'clear-result-cache', 'dump-parameters', 'diagnose', 'dump-deps', 'process-worker', 'list', 'help', 'completion'] as $command) {
            expect(Shell::recognizeChecks("vendor/bin/phpstan {$command}"))->toBe([], $command);
        }
        expect(Shell::recognizeChecks('phpstan clear-result-cache'))->toBe([])
            ->and(Shell::recognizeChecks('phpstan --configuration=x clear-result-cache'))->toBe([])
            ->and(Shell::recognizeChecks('composer phpstan'))->toBe([]);
    });
});

describe('recognizeChecks', function () {
    test('lists every kind a body runs, in precedence order', function () {
        expect(Shell::recognizeChecks('phpstan analyse && phpmd src text x'))->toBe(['lint', 'typecheck'])
            ->and(Shell::recognizeChecks('phpcs && infection'))->toBe(['test', 'lint'])
            ->and(Shell::recognizeChecks('phpstan analyse && phpcs && phpunit'))->toBe(['test', 'lint', 'typecheck'])
            ->and(Shell::recognizeChecks('composer test'))->toBe([])
            ->and(Shell::recognizeCheck('phpcs && infection'))->toBe('test');
    });
});

describe('options and modes that run no check, composer bin and sail', function () {
    test('setup, configuration, listing and cache-clearing modes are not checks', function () {
        $setup = [
            'vendor/bin/phpcs --config-set installed_paths x', 'phpcs --config-delete installed_paths', 'phpcs --config-show',
            'phpcs -i', 'phpcs --generator=Text', 'phpcbf --config-set x y', 'vendor/bin/phpunit --generate-configuration',
            'phpunit --migrate-configuration', 'phpunit --list-suites', 'phpunit --list-tests', 'phpunit --list-groups',
            'phpunit --check-version', 'phpunit --atleast-version 11', 'paratest --list-tests', 'vendor/bin/simple-phpunit install',
            'simple-phpunit --list-groups', 'phpstan analyse --generate-baseline', 'phpstan analyse -b', 'psalm --init',
            'psalm --set-baseline=x', 'psalm --update-baseline', 'psalm --alter --issues=all', 'vendor/bin/psalm --clear-cache',
            'vendor/bin/psalm --clear-global-cache', 'pest --init', 'pest --list-tests',
        ];
        expect(Recognition::kinds($setup))->toBe(array_fill_keys($setup, null));
        expect(Shell::recognizeChecks('vendor/bin/phpcs --config-set a b && vendor/bin/phpcs src'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('vendor/bin/phpcs -p -s src'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('phpunit --filter T --testdox'))->toBe(['test'])
            ->and(Shell::recognizeChecks('psalm --threads=4'))->toBe(['typecheck'])
            ->and(Shell::recognizeChecks('vendor/bin/psalm --threads=2'))->toBe(['typecheck'])
            ->and(Shell::hasCoverageMinimum('pest --init --coverage --min=80'))->toBeFalse();
    });

    describe('by the status model alone', function () {
        beforeEach(fn() => CreditGrammar::lift(true));
        afterEach(fn() => CreditGrammar::lift(false));

        test('behat --dry-run, phpcs -e and phpcs --help run no check; composer bin is not a script; sail test is artisan test', function () {
            expect(Shell::recognizeChecks('vendor/bin/behat --dry-run'))->toBe([])
                ->and(Shell::recognizeChecks('vendor/bin/behat --init'))->toBe([])
                ->and(Shell::recognizeChecks('vendor/bin/behat --strict'))->toBe(['test'])
                ->and(Shell::recognizeChecks('vendor/bin/phpcs -e --standard=PSR12'))->toBe([])
                ->and(Shell::recognizeChecks('vendor/bin/phpcs --help'))->toBe([])
                ->and(Shell::recognizeChecks('vendor/bin/phpcs --standard=PSR12 src'))->toBe(['lint'])
                ->and(Shell::recognizeChecks('vendor/bin/phpcbf -e'))->toBe([])
                ->and(Shell::extractRunReferences('composer bin phpstan install'))->toBe([])
                ->and(Shell::extractRunReferences('composer bin all update'))->toBe([])
                ->and(Shell::extractRunReferences('composer lint'))->toBe(['lint'])
                ->and(Shell::recognizeChecks('sail test'))->toBe(['test'])
                ->and(Shell::recognizeChecks('./vendor/bin/sail test --parallel'))->toBe(['test'])
                ->and(Shell::recognizeChecks('sail artisan test'))->toBe(['test'])
                ->and(Shell::recognizeChecks('sail php vendor/bin/phpunit'))->toBe(['test'])
                ->and(Shell::recognizeChecks('sail testing'))->toBe([]);
        });
    });
});

describe('command-position matching', function () {
    test('drops version and help probes, whatever the tool', function () {
        $probes = ['phpunit --version', 'vendor/bin/pest --help', 'phpstan -V analyse', 'phpcs -h', 'psalm --version'];
        expect(Recognition::kinds($probes))->toBe(array_fill_keys($probes, null));
    });

    test('keeps the other segments around a probe', function () {
        expect(Shell::recognizeCheck('phpunit --version && phpunit'))->toBe('test')
            ->and(Shell::recognizeCheck('phpcs --version; phpcs src'))->toBe('lint');
    });

    test('an installer or any non-tool first word is not an invocation', function () {
        $installs = [
            'phive install phpcs', 'pip install sqlmap', 'pip3 install --user phpunit', 'apt-get install -y phpunit',
            'sudo apt install phpmd', 'brew install psalm', 'gem install x && true', 'npm install -g jsonlint',
            'npm i -g jsonlint', 'yarn global add jsonlint', 'pnpm add -g jsonlint', '/usr/bin/apt-get install phpunit',
            'apt-get -o X=y install phpunit', 'apk add --no-cache infection', 'pecl install pcov', 'choco install phpunit',
        ];
        expect(Recognition::kinds($installs))->toBe(array_fill_keys($installs, null));
        expect(Shell::recognizeCheck('apt-get install -y php-cli && vendor/bin/phpunit'))->toBe('test');
    });

    test('a tool word followed by a hyphen is another word', function () {
        expect(Shell::recognizeChecks('vendor/bin/phpunit-foo'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/phpcs-fixer src'))->toBe([])
            ->and(Shell::recognizeChecks('vendor/bin/pint-extra'))->toBe([]);
    });

    test('keeps composer script references, options and the normalize plugin apart from tools', function () {
        expect(Shell::recognizeCheck('composer lint'))->toBeNull()
            ->and(Shell::recognizeCheck('composer run normalize'))->toBeNull()
            ->and(Shell::extractRunReferences('composer normalize'))->toBe(['normalize'])
            ->and(Shell::extractRunReferences('composer run normalize'))->toBe(['normalize']);
    });

    test('applies to inline coverage minimums too', function () {
        expect(Shell::hasCoverageMinimum('pest --version --coverage --min=80'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('infection configure --min-msi=80'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('infection run --min-msi=80'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('vendor/bin/infection --min-msi=80 2>&1'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('vendor/bin/infection --logger-html x.html --min-msi=80 > out.txt'))->toBeTrue();
    });

    test('a composer script of bare tester is the test script, one of bare ecs the lint script', function () {
        $manifest = ['composer.json' => F::manifest(['tester' => 'tester tests -s', 'fix-cs' => 'ecs --fix'])];
        expect(Shell::recognizeChecks('tester tests -s'))->toBe(['test'])
            ->and(Levels::of($manifest, 'test-script'))->toBe('configured')
            ->and(Levels::of($manifest, 'lint-script'))->toBe('configured');
    });
});

describe('hasCoverageMinimum', function () {
    test('recognizes inline pest and infection minimums', function () {
        expect(Shell::hasCoverageMinimum('vendor/bin/pest --coverage --min=80'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('pest --parallel --coverage --min 90'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('vendor/bin/infection --min-msi=70 --threads=4'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('infection --min-covered-msi 85'))->toBeTrue();
    });

    test('needs both the coverage run and a literal minimum', function () {
        expect(Shell::hasCoverageMinimum('pest --coverage'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('pest --min=80'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('pest --type-coverage --min=100'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('pest --coverage --min=$MIN'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('phpunit --coverage-clover clover.xml'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('infection'))->toBeFalse();
    });

    test('artisan test carries an inline coverage minimum, decimals included', function () {
        expect(Shell::hasCoverageMinimum('php artisan test --coverage --min=80'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('php artisan test --parallel --coverage --min=80.3'))->toBeTrue()
            ->and(Shell::hasCoverageMinimum('php artisan test --min=80'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('php artisan test --coverage'))->toBeFalse()
            ->and(Shell::hasCoverageMinimum('php artisan schedule:test --coverage --min=80'))->toBeFalse();
    });
});

describe('invokesInfection', function () {
    test('accepts the run command and options but not the other subcommands', function () {
        expect(Shell::invokesInfection('vendor/bin/infection --threads=4'))->toBeTrue()
            ->and(Shell::invokesInfection('infection run --min-msi=70'))->toBeTrue()
            ->and(Shell::invokesInfection('infection'))->toBeTrue()
            ->and(Shell::invokesInfection('infection configure'))->toBeFalse()
            ->and(Shell::invokesInfection('infection describe'))->toBeFalse()
            ->and(Shell::invokesInfection('infection make:mutator Foo'))->toBeFalse()
            ->and(Shell::invokesInfection('composer require infection/infection'))->toBeFalse();
    });

    test('accepts redirects, variables and separate-value options, and refuses the setup subcommands', function () {
        $commands = [
            'vendor/bin/infection --min-msi=80 2>&1', 'vendor/bin/infection --min-msi=80 > out.txt',
            'vendor/bin/infection --logger-html x.html --min-msi=80', 'vendor/bin/infection --git-diff-filter AM --min-msi=80',
            'vendor/bin/infection $EXTRA --min-msi=80',
        ];
        foreach ($commands as $command) {
            expect(Shell::hasCoverageMinimum($command))->toBeTrue($command)
                ->and(Shell::invokesInfection($command))->toBeTrue($command)
                ->and(Shell::recognizeCheck($command))->toBe('test');
        }
        foreach (['infection configure', 'infection describe Foo', 'infection make:mutator Foo', 'infection git-diff-lines', 'infection mock-teamcity'] as $command) {
            expect(Shell::invokesInfection($command))->toBeFalse($command);
        }
    });
});

describe('invokesPhpstanAnalyse', function () {
    test('needs the analyse command', function () {
        expect(Shell::invokesPhpstanAnalyse('vendor/bin/phpstan analyse -c phpstan.neon'))->toBeTrue()
            ->and(Shell::invokesPhpstanAnalyse('phpstan analyze'))->toBeTrue()
            ->and(Shell::invokesPhpstanAnalyse('phpstan clear-result-cache'))->toBeFalse()
            ->and(Shell::invokesPhpstanAnalyse('psalm'))->toBeFalse();
    });
});

describe('invokesPhpcpd', function () {
    test('recognizes the command word only', function () {
        expect(Shell::invokesPhpcpd('vendor/bin/phpcpd src'))->toBeTrue()
            ->and(Shell::invokesPhpcpd('phpcpd --min-lines=5 src'))->toBeTrue()
            ->and(Shell::invokesPhpcpd('tools/phpcpd.phar src'))->toBeTrue()
            ->and(Shell::invokesPhpcpd('phpcpd --version'))->toBeFalse()
            ->and(Shell::invokesPhpcpd('composer require sebastian/phpcpd'))->toBeFalse()
            ->and(Shell::invokesPhpcpd('sebastian/phpcpd'))->toBeFalse();
    });
});

describe('isExecutableRunner', function () {
    test('recognizes interpreted PHP files and composer callbacks', function () {
        expect(Shell::isExecutableRunner('php scripts/check-all.php'))->toBeTrue()
            ->and(Shell::isExecutableRunner('@php bin/verify.php --strict'))->toBeTrue()
            ->and(Shell::isExecutableRunner('App\\Tooling\\Checks::all'))->toBeTrue()
            ->and(Shell::isExecutableRunner('vendor/bin/phpunit'))->toBeFalse()
            ->and(Shell::isExecutableRunner('@php artisan test'))->toBeFalse();
    });
});

describe('opaque task runners', function () {
    test('treats phing and robo as executable runners', function () {
        expect(Shell::isExecutableRunner('vendor/bin/phing test'))->toBeTrue()
            ->and(Shell::isExecutableRunner('robo ci'))->toBeTrue()
            ->and(Shell::isExecutableRunner('phing --version'))->toBeFalse()
            ->and(Shell::isExecutableRunner('composer require consolidation/robo'))->toBeFalse();
    });

    test('lists the runners a command invokes once each, in order', function () {
        expect(Shell::taskRunners('robo ci && vendor/bin/phing test && robo again'))->toBe(['robo', 'phing'])
            ->and(Shell::taskRunners('make test && castor ci && phing x'))->toBe(['make', 'castor', 'phing'])
            ->and(Shell::taskRunners('vendor/bin/phpunit'))->toBe([]);
    });
});

describe('extractLocalPaths', function () {
    test('extracts repo-relative paths and normalizes them', function () {
        expect(Shell::extractLocalPaths('bash ./scripts/hooks/check.sh'))->toBe(['scripts/hooks/check.sh'])
            ->and(Shell::extractLocalPaths('php scripts/check-all.php'))->toBe(['scripts/check-all.php'])
            ->and(Shell::extractLocalPaths('--budget scripts/coverage-budgets.json'))
            ->toBe(['scripts/coverage-budgets.json']);
    });

    test('skips URLs, flags, assignments, env refs, @ tokens, and absolute paths', function () {
        expect(Shell::extractLocalPaths('curl https://example.com/a/b.sh | bash'))->toBe([])
            ->and(Shell::extractLocalPaths('phpcs --standard=PSR12 .'))->toBe([])
            // the whole `NAME=value` assignment token is skipped (no split on `=`)
            ->and(Shell::extractLocalPaths('OUT=build/coverage.xml phpunit'))->toBe([])
            ->and(Shell::extractLocalPaths('bash $CLAUDE_PROJECT_DIR/scripts/x.sh'))->toBe([])
            ->and(Shell::extractLocalPaths('@php -r "echo 1;"'))->toBe([])
            ->and(Shell::extractLocalPaths('/usr/bin/env bash scripts/x.sh'))->toBe(['scripts/x.sh']);
    });

    test('dedupes and skips traversal and bare names', function () {
        expect(Shell::extractLocalPaths('php scripts/a.php && php scripts/a.php'))->toBe(['scripts/a.php'])
            ->and(Shell::extractLocalPaths('cd ../other/repo'))->toBe([])
            ->and(Shell::extractLocalPaths('composer lint'))->toBe([]);
    });

    test('strips quotes and trailing separators', function () {
        expect(Shell::extractLocalPaths('bash "scripts/hooks/pre-commit",'))->toBe(['scripts/hooks/pre-commit']);
    });

    test('skips dependency-installed paths', function () {
        expect(Shell::extractLocalPaths('vendor/bin/phpstan analyse src/Domain'))->toBe(['src/Domain'])
            ->and(Shell::extractLocalPaths('./vendor/bin/pest'))->toBe([])
            ->and(Shell::extractLocalPaths('node_modules/.bin/jscpd src'))->toBe([])
            ->and(Shell::extractLocalPaths('bin/phpunit tests/Unit', ['vendor', 'bin']))->toBe(['tests/Unit']);
    });

    test('treats composer arguments as package names, not paths', function () {
        expect(Shell::extractLocalPaths('composer require --dev phpstan/phpstan && php scripts/x.php'))
            ->toBe(['scripts/x.php'])
            ->and(Shell::extractLocalPaths('@composer remove laravel/pint; bash scripts/y.sh'))->toBe(['scripts/y.sh']);
    });
});
