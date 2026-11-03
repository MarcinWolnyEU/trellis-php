<?php

declare(strict_types=1);

use Trellis\Tests\Metrics\GraphFixtures as G;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-graph-resolve-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});


describe('createGraphResolver symbol-table resolution', function () {
    test('resolves class, function and constant references to their declaring files', function () {
        TempDir::write($this->repo, [
            'composer.json' => G::APP_COMPOSER,
            'src/A.php' => "<?php\nnamespace App;\nfinal class A {}\n",
            'src/B.php' => "<?php\nnamespace App;\ninterface B {}\n",
            'src/helpers.php' => "<?php\nnamespace App;\nfunction helper() {}\nconst LIMIT = 1;\ndefine('GLOBAL_FLAG', true);\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/A.php', G::site('class', 'App\\B')))->toBe(['status' => 'local', 'target' => 'src/B.php'])
            // PHP class and function names are case-insensitive.
            ->and($r->resolve('src/A.php', G::site('class', 'app\\b')))->toBe(['status' => 'local', 'target' => 'src/B.php'])
            ->and($r->resolve('src/A.php', G::site('function', 'App\\HELPER')))->toBe(['status' => 'local', 'target' => 'src/helpers.php'])
            ->and($r->resolve('src/A.php', G::site('const', 'App\\LIMIT')))->toBe(['status' => 'local', 'target' => 'src/helpers.php'])
            // An unqualified constant falls back to the global name declared by define().
            ->and($r->resolve('src/A.php', G::site('const', 'App\\GLOBAL_FLAG', ['fallback' => 'GLOBAL_FLAG'])))
            ->toBe(['status' => 'local', 'target' => 'src/helpers.php']);
        // Constant names are case-sensitive: a differently-cased name is a different constant.
        expect($r->resolve('src/A.php', G::site('const', 'App\\limit')))->toMatchArray(['status' => 'unresolved', 'reason' => 'no-target']);
    });

    test('a reference to a symbol declared in the same file is not an edge', function () {
        TempDir::write($this->repo, [
            'composer.json' => G::APP_COMPOSER,
            'src/Pair.php' => "<?php\nnamespace App;\nfinal class Pair {}\nfunction pair() {}\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/Pair.php', G::site('class', 'App\\Pair')))->toBeNull()
            ->and($r->resolve('src/Pair.php', G::site('function', 'App\\pair')))->toBeNull();
    });

    test('a local-prefix symbol with no declaration is an unresolved local edge, never external', function () {
        TempDir::write($this->repo, ['composer.json' => G::APP_COMPOSER, 'src/A.php' => "<?php\nnamespace App;\nfinal class A {}\n"]);
        $resolution = G::resolver($this->repo)->resolve('src/A.php', G::site('class', 'App\\Missing'));
        expect($resolution)->toBe([
            'status' => 'unresolved',
            'reason' => 'no-target',
            'detail' => "class 'App\\Missing' matches the PSR-4 prefix 'App\\' of composer.json but is declared in no analyzed file",
        ]);
    });

    test('a file including itself records a retained self-edge', function () {
        TempDir::write($this->repo, ['src/Self.php' => "<?php\n"]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/Self.php', G::include(-1, '', '__FILE__')))->toBe(['status' => 'local', 'target' => 'src/Self.php'])
            ->and($r->resolve('src/Self.php', G::include(null, 'Self.php', 'Self.php')))->toBe(['status' => 'local', 'target' => 'src/Self.php'])
            ->and($r->resolve('src/Self.php', G::include(0, '/Self.php', "__DIR__ . '/Self.php'")))->toBe(['status' => 'local', 'target' => 'src/Self.php']);
    });

    test('an include through a directory link never reports whether a file outside the root exists (trellis-php hardening)', function () {
        $outside = TempDir::create('trellis-graph-outside-');
        TempDir::write($outside, ['secret.php' => "<?php\n"]);
        TempDir::write($this->repo, ['src/A.php' => "<?php\n"]);
        $junction = Links::dirOrSkip($outside, $this->repo . '/linked');
        try {
            $r = G::resolver($this->repo);
            expect($r->resolve('src/A.php', G::include(null, '../linked/secret.php', '../linked/secret.php')))
                ->toBe(['status' => 'unresolved', 'reason' => 'no-target', 'detail' => "include path '../linked/secret.php' matched no file"]);
        } finally {
            if ($junction) {
                rmdir($this->repo . '/linked'); // TempDir::remove cannot unlink a junction
            }
            TempDir::remove($outside);
        }
    });

    test('an include landing outside the classified scope is out-of-scope, not local', function () {
        TempDir::write($this->repo, [
            'src/A.php' => "<?php\n",
            'build/compiled.php' => "<?php\n",
            'views/page.phtml' => "<p>hi</p>\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/A.php', G::include(1, '/build/compiled.php', '…')))->toBe(['status' => 'out-of-scope', 'target' => 'build/compiled.php'])
            ->and($r->resolve('src/A.php', G::include(null, '../views/page.phtml', '../views/page.phtml')))
            ->toBe(['status' => 'out-of-scope', 'target' => 'views/page.phtml']);
    });

    test('an undeclared class whose autoload path names an existing out-of-scope file is out-of-scope', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"autoload": {"psr-4": {"Gen\\\\": "dist/"}}}',
            'src/A.php' => "<?php\n",
            'dist/Model.php' => "<?php\nnamespace Gen;\nfinal class Model {}\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/A.php', G::site('class', 'Gen\\Model')))->toBe(['status' => 'out-of-scope', 'target' => 'dist/Model.php'])
            ->and($r->resolve('src/A.php', G::site('class', 'Gen\\Absent')))->toMatchArray(['status' => 'unresolved', 'reason' => 'no-target']);
    });
});

describe('createGraphResolver composer autoload prefixes', function () {
    test('the governing composer.json is the nearest one walking up and its autoload-dev applies', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"autoload": {"psr-4": {"App\\\\": "src/"}}, "autoload-dev": {"psr-4": {"App\\\\Tests\\\\": "tests/"}}}',
            'src/Main.php' => "<?php\n",
            'tests/MainTest.php' => "<?php\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('tests/MainTest.php', G::site('class', 'App\\Tests\\Missing')))->toMatchArray(['status' => 'unresolved'])
            ->and($r->configs())->toBe([['path' => 'composer.json', 'status' => 'parsed']]);
    });

    test('a nested manifest\'s autoload-dev governs only its own subtree', function () {
        TempDir::write($this->repo, [
            'composer.json' => G::APP_COMPOSER,
            'packages/a/composer.json' => '{"name": "acme/a", "autoload-dev": {"psr-4": {"Acme\\\\A\\\\Tests\\\\": "tests/"}}}',
            'packages/a/tests/MainTest.php' => "<?php\n",
            'src/Inner.php' => "<?php\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('packages/a/tests/MainTest.php', G::site('class', 'Acme\\A\\Tests\\Missing')))
            ->toMatchArray(['status' => 'unresolved', 'reason' => 'no-target'])
            // The root file is not governed by packages/a: the same name is external there.
            ->and($r->resolve('src/Inner.php', G::site('class', 'Acme\\A\\Tests\\Missing')))
            ->toBe(['status' => 'external', 'packageName' => 'Acme\\A\\Tests\\Missing']);
    });

    test('an unreadable composer.json is recorded and contributes no prefixes', function () {
        TempDir::write($this->repo, ['composer.json' => '{ not json', 'src/Main.php' => "<?php\n"]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/Main.php', G::site('class', 'App\\Util')))->toBe(['status' => 'external', 'packageName' => 'App\\Util'])
            ->and($r->configs())->toBe([['path' => 'composer.json', 'status' => 'unreadable']]);
    });

    test('PSR-0 prefixes mark local intent for underscore-style class names', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"autoload": {"psr-0": {"Legacy_": "lib/"}}}',
            'lib/Legacy/Thing.php' => "<?php\nclass Legacy_Thing {}\n",
            'src/Main.php' => "<?php\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/Main.php', G::site('class', 'Legacy_Thing')))->toBe(['status' => 'local', 'target' => 'lib/Legacy/Thing.php'])
            ->and($r->resolve('src/Main.php', G::site('class', 'Legacy_Missing')))->toMatchArray(['status' => 'unresolved', 'reason' => 'no-target']);
    });
});

describe('createGraphResolver workspace packages', function () {
    beforeEach(function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"name": "acme/app", "autoload": {"psr-4": {"App\\\\": "src/"}}, '
                . '"repositories": [{"type": "path", "url": "packages/*"}]}',
            'packages/core/composer.json' => '{"name": "acme/core", "autoload": {"psr-4": {"Acme\\\\Core\\\\": "src/"}}}',
            'packages/core/src/Util.php' => "<?php\nnamespace Acme\\Core;\nfinal class Util {}\n",
            'src/App.php' => "<?php\n",
        ]);
    });

    test('resolves a workspace package symbol and treats its prefix as local intent', function () {
        $r = G::resolver($this->repo);
        expect($r->resolve('src/App.php', G::site('class', 'Acme\\Core\\Util')))->toBe(['status' => 'local', 'target' => 'packages/core/src/Util.php']);
        $secret = $r->resolve('src/App.php', G::site('class', 'Acme\\Core\\Secret'));
        expect($secret)->toMatchArray(['status' => 'unresolved', 'reason' => 'no-target'])
            ->and($secret['detail'])->toContain('packages/core/composer.json');
    });
});

describe('createGraphResolver ambiguity', function () {
    test('a class declared in several files resolves only through the autoloader\'s own mapping', function () {
        TempDir::write($this->repo, [
            'fixtures/one/composer.json' => '{"autoload": {"psr-4": {"Demo\\\\": "src/"}}}',
            'fixtures/one/src/Service.php' => "<?php\nnamespace Demo;\nfinal class Service {}\n",
            'fixtures/one/src/Handler.php' => "<?php\n",
            'fixtures/two/composer.json' => '{"autoload": {"psr-4": {"Demo\\\\": "src/"}}}',
            'fixtures/two/src/Service.php' => "<?php\nnamespace Demo;\nfinal class Service {}\n",
            'lib/Dup.php' => "<?php\nnamespace Shared;\nfinal class Dup {}\n",
            'legacy/Dup.php' => "<?php\nnamespace Shared;\nfinal class Dup {}\n",
            'src/X.php' => "<?php\n",
        ]);
        $r = G::resolver($this->repo);
        expect($r->resolve('fixtures/one/src/Handler.php', G::site('class', 'Demo\\Service')))
            ->toBe(['status' => 'local', 'target' => 'fixtures/one/src/Service.php'])
            ->and($r->resolve('src/X.php', G::site('class', 'Shared\\Dup')))->toBe([
                'status' => 'unresolved',
                'reason' => 'ambiguous-symbol',
                'detail' => "class 'Shared\\Dup' is declared in 2 analyzed files: legacy/Dup.php, lib/Dup.php",
            ])
            // Outside both fixtures two manifests map Demo\Service to different files: ambiguous, never guessed.
            ->and($r->resolve('src/X.php', G::site('class', 'Demo\\Service')))->toMatchArray(['status' => 'unresolved', 'reason' => 'ambiguous-symbol']);
    });

    test('workspace manifests that agree on one declaration resolve it from anywhere', function () {
        TempDir::write($this->repo, [
            'composer.json' => '{"repositories": [{"type": "path", "url": "packages/*"}]}',
            'packages/core/composer.json' => '{"autoload": {"psr-4": {"Acme\\\\Core\\\\": "src/"}}}',
            'packages/core/src/Clock.php' => "<?php\nnamespace Acme\\Core;\nfinal class Clock {}\n",
            'tests/fixtures/Clock.php' => "<?php\nnamespace Acme\\Core;\nfinal class Clock {}\n",
            'src/App.php' => "<?php\n",
        ]);
        expect(G::resolver($this->repo)->resolve('src/App.php', G::site('class', 'Acme\\Core\\Clock')))
            ->toBe(['status' => 'local', 'target' => 'packages/core/src/Clock.php']);
    });

    test('a function declared in several files is ambiguous', function () {
        TempDir::write($this->repo, [
            'a.php' => "<?php\nfunction poly() {}\n",
            'b.php' => "<?php\nfunction poly() {}\n",
            'c.php' => "<?php\n",
        ]);
        expect(G::resolver($this->repo)->resolve('c.php', G::site('function', 'App\\poly', ['fallback' => 'poly'])))
            ->toMatchArray(['status' => 'unresolved', 'reason' => 'ambiguous-symbol']);
    });
});

describe('createGraphResolver external classification', function () {
    test('vendor packages and PHP built-ins are external, install-state independent', function () {
        TempDir::write($this->repo, ['composer.json' => G::APP_COMPOSER, 'src/A.php' => "<?php\n"]);
        $without = G::resolver($this->repo);
        $command = G::site('class', 'Symfony\\Component\\Console\\Command\\Command');
        $autoload = G::include(0, '/../vendor/autoload.php', "__DIR__ . '/../vendor/autoload.php'");
        expect($without->resolve('src/A.php', $command))->toBe(['status' => 'external', 'packageName' => 'Symfony\\Component\\Console\\Command\\Command'])
            ->and($without->resolve('src/A.php', G::site('class', 'Exception')))->toBe(['status' => 'external', 'packageName' => 'Exception'])
            ->and($without->resolve('src/A.php', $autoload))->toBe(['status' => 'external', 'packageName' => 'vendor/autoload.php']);
        // An installed vendor/ is never consulted: the same references classify identically.
        TempDir::write($this->repo, [
            'vendor/autoload.php' => "<?php\n",
            'vendor/symfony/console/Command/Command.php' => "<?php\nnamespace Symfony\\Component\\Console\\Command;\nclass Command {}\n",
        ]);
        $with = G::resolver($this->repo);
        expect($with->resolve('src/A.php', $command))->toBe($without->resolve('src/A.php', $command))
            ->and($with->resolve('src/A.php', $autoload))->toBe($without->resolve('src/A.php', $autoload));
    });

    test('a PHP built-in stays external even under an empty fallback prefix', function () {
        TempDir::write($this->repo, ['composer.json' => '{"autoload": {"psr-4": {"": "src/"}}}', 'src/A.php' => "<?php\n"]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/A.php', G::site('class', 'ArrayObject')))->toBe(['status' => 'external', 'packageName' => 'ArrayObject'])
            ->and($r->resolve('src/A.php', G::site('class', 'Missing')))->toMatchArray(['status' => 'unresolved', 'reason' => 'no-target']);
    });

    test('global functions and constants declared nowhere are left to PHP\'s global space', function () {
        TempDir::write($this->repo, ['composer.json' => G::APP_COMPOSER, 'src/A.php' => "<?php\n"]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/A.php', G::site('function', 'App\\strlen', ['fallback' => 'strlen'])))->toBeNull()
            ->and($r->resolve('src/A.php', G::site('function', 'strlen')))->toBeNull()
            ->and($r->resolve('src/A.php', G::site('const', 'App\\PHP_EOL', ['fallback' => 'PHP_EOL'])))->toBeNull()
            ->and($r->resolve('src/A.php', G::site('function', 'undeclared_global')))->toBeNull()
            ->and($r->resolve('src/A.php', G::site('function', 'Vendor\\Lib\\helper')))->toBe(['status' => 'external', 'packageName' => 'Vendor\\Lib\\helper']);
    });

    test('a non-literal include is unresolved with its own reason', function () {
        TempDir::write($this->repo, ['src/A.php' => "<?php\n"]);
        expect(G::resolver($this->repo)->resolve('src/A.php', G::site('include', null)))
            ->toMatchArray(['status' => 'unresolved', 'reason' => 'non-literal-include']);
    });

    test('a missing include is unresolved; one above the root is outside-root', function () {
        TempDir::write($this->repo, ['src/A.php' => "<?php\n"]);
        $r = G::resolver($this->repo);
        expect($r->resolve('src/A.php', G::include(null, 'gone.php', 'gone.php')))->toBe([
            'status' => 'unresolved',
            'reason' => 'no-target',
            'detail' => "include path 'gone.php' matched no file",
        ])->and($r->resolve('src/A.php', G::include(2, '/elsewhere.php', '…')))
            ->toMatchArray(['status' => 'unresolved', 'reason' => 'outside-root']);
    });
});
