<?php

declare(strict_types=1);

use Trellis\Safeguards\Context;
use Trellis\Safeguards\PhpunitSuites;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: PhpunitSuites has no upstream file. Which PHPUnit configuration a Pest run loads, and whether one of
// its test suites holds a test file; whatever the scanner does not read never holds it.

/** A PHPUnit configuration whose `<testsuites>` holds `$suites`. */
function phpunitXml(string $suites, string $root = ''): string
{
    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<phpunit bootstrap=\"vendor/autoload.php\"{$root}>\n    <testsuites>\n{$suites}\n    </testsuites>\n</phpunit>\n";
}

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->ctx = fn() => Context::loadSafeguardContext($this->repo);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('configuration', function () {
    test('is the first of phpunit.xml, phpunit.dist.xml and phpunit.xml.dist without -c', function () {
        expect(PhpunitSuites::configuration(($this->ctx)(), null))->toBeNull();
        foreach (['phpunit.xml.dist', 'phpunit.dist.xml', 'phpunit.xml'] as $name) {
            F::put($this->repo, $name, phpunitXml(''));
            expect(PhpunitSuites::configuration(($this->ctx)(), null))->toBe($name);
        }
    });

    test('is the file -c names, or the first default in the directory it names', function () {
        F::put($this->repo, 'ci/phpunit.ci.xml', phpunitXml(''));
        F::put($this->repo, 'ci/phpunit.xml.dist', phpunitXml(''));
        $ctx = ($this->ctx)();
        expect(PhpunitSuites::configuration($ctx, 'ci/phpunit.ci.xml'))->toBe('ci/phpunit.ci.xml')
            ->and(PhpunitSuites::configuration($ctx, './ci/../ci/phpunit.ci.xml'))->toBe('ci/phpunit.ci.xml')
            ->and(PhpunitSuites::configuration($ctx, 'ci'))->toBe('ci/phpunit.xml.dist')
            ->and(PhpunitSuites::configuration($ctx, 'ci/missing.xml'))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, '../phpunit.xml'))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, '/etc/phpunit.xml'))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, '%env%/phpunit.xml'))->toBeNull();
    });

    test('finds a configuration only by its exact name, as a CI runner does', function () {
        F::put($this->repo, 'PHPUnit.xml', phpunitXml(''));
        F::put($this->repo, 'ci/phpunit.xml', phpunitXml(''));
        $ctx = ($this->ctx)();
        expect(PhpunitSuites::configuration($ctx, null))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, 'phpunit.xml'))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, 'PHPUnit.xml'))->toBe('PHPUnit.xml')
            ->and(PhpunitSuites::configuration($ctx, 'CI/phpunit.xml'))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, 'CI'))->toBeNull()
            ->and(PhpunitSuites::configuration($ctx, 'ci'))->toBe('ci/phpunit.xml');
    });
});

describe('holds', function () {
    test('a directory holds the files below it that end in its suffix', function () {
        $default = phpunitXml('<testsuite name="all"><directory>tests</directory></testsuite>');
        expect(PhpunitSuites::holds($default, 'phpunit.xml', 'tests/ArchTest.php'))->toBeTrue()
            ->and(PhpunitSuites::holds($default, 'phpunit.xml', 'tests/Unit/ArchTest.php'))->toBeTrue()
            ->and(PhpunitSuites::holds($default, 'phpunit.xml', 'tests/Arch.php'))->toBeFalse()
            ->and(PhpunitSuites::holds($default, 'phpunit.xml', 'other/ArchTest.php'))->toBeFalse();
        $php = phpunitXml('<testsuite name="all"><directory suffix=".php">./tests/</directory></testsuite>');
        expect(PhpunitSuites::holds($php, 'phpunit.xml', 'tests/Arch.php'))->toBeTrue();
        $prefix = phpunitXml("<testsuite name=\"all\"><directory prefix='Arch' suffix='.php'>.</directory></testsuite>");
        expect(PhpunitSuites::holds($prefix, 'phpunit.xml', 'tests/Arch.php'))->toBeTrue()
            ->and(PhpunitSuites::holds($prefix, 'phpunit.xml', 'tests/Unit.php'))->toBeFalse();
    });

    test('a file element holds that file, and paths are relative to the configuration', function () {
        $file = phpunitXml('<testsuite name="arch"><file>tests/Arch.php</file></testsuite>');
        expect(PhpunitSuites::holds($file, 'phpunit.xml', 'tests/Arch.php'))->toBeTrue()
            ->and(PhpunitSuites::holds($file, 'phpunit.xml', 'tests/ArchTest.php'))->toBeFalse();
        $nested = phpunitXml('<testsuite name="all"><directory>../tests</directory></testsuite>');
        expect(PhpunitSuites::holds($nested, 'ci/phpunit.xml', 'tests/ArchTest.php'))->toBeTrue()
            ->and(PhpunitSuites::holds($nested, 'phpunit.xml', 'tests/ArchTest.php'))->toBeFalse();
    });

    test('an exclude at or above the file leaves it out of its suite only', function () {
        foreach (['tests/ArchTest.php', 'tests', './tests/'] as $exclude) {
            $one = phpunitXml("<testsuite name=\"all\"><directory>tests</directory><exclude>{$exclude}</exclude></testsuite>");
            expect(PhpunitSuites::holds($one, 'phpunit.xml', 'tests/ArchTest.php'))->toBeFalse();
        }
        $two = phpunitXml("<testsuite name=\"unit\"><directory>tests</directory><exclude>tests/ArchTest.php</exclude></testsuite>\n<testsuite name=\"arch\"><file>tests/ArchTest.php</file></testsuite>");
        $other = phpunitXml('<testsuite name="all"><directory>tests</directory><exclude>tests/Unit</exclude></testsuite>');
        expect(PhpunitSuites::holds($two, 'phpunit.xml', 'tests/ArchTest.php'))->toBeTrue()
            ->and(PhpunitSuites::holds($other, 'phpunit.xml', 'tests/ArchTest.php'))->toBeTrue();
    });

    test('a suite or a configuration the scanner does not read holds nothing', function () {
        $suite = '<testsuite name="all"><directory>tests</directory></testsuite>';
        foreach ([
            'a default suite' => phpunitXml($suite, ' defaultTestSuite="unit"'),
            'a groups filter' => phpunitXml($suite) . '<groups><exclude><group>arch</group></exclude></groups>',
            'a glob exclude' => phpunitXml('<testsuite name="all"><directory>tests</directory><exclude>tests/*Test.php</exclude></testsuite>'),
            'an unknown element' => phpunitXml('<testsuite name="all"><directory>tests</directory><extra>x</extra></testsuite>'),
            'a php version' => phpunitXml('<testsuite name="all"><directory phpVersion="9.0" phpVersionOperator=">=">tests</directory></testsuite>'),
            'a glob directory' => phpunitXml('<testsuite name="all"><directory>tes*</directory></testsuite>'),
            'an entity' => phpunitXml('<testsuite name="all"><directory>tests&amp;more</directory></testsuite>'),
            'a doctype' => "<!DOCTYPE phpunit>\n" . phpunitXml($suite),
            'cdata' => phpunitXml('<testsuite name="all"><directory><![CDATA[tests]]></directory></testsuite>'),
            'an unclosed comment' => phpunitXml($suite) . '<!-- open',
            'a commented suite' => phpunitXml("<!-- {$suite} -->"),
            'a self-closing suite' => phpunitXml('<testsuite name="all"/>'),
            'two testsuites blocks' => phpunitXml($suite) . "<testsuites>{$suite}</testsuites>",
            'no testsuites' => "<phpunit>{$suite}</phpunit>",
            'a path outside the root' => phpunitXml('<testsuite name="all"><directory>../tests</directory></testsuite>'),
            'a directory that names the file' => phpunitXml('<testsuite name="all"><directory>tests/ArchTest.php</directory></testsuite>'),
            'an xinclude' => phpunitXml($suite) . '<xi:include xmlns:xi="http://www.w3.org/2001/XInclude" href="groups.xml"/>',
        ] as $case => $xml) {
            expect(PhpunitSuites::holds($xml, 'phpunit.xml', 'tests/ArchTest.php'))->toBeFalse($case);
        }
    });

    test('a root that stops the run, or aborts a test, on a result that passes it holds nothing unless a failOn makes it fail', function () {
        $suite = '<testsuite name="all"><directory>tests</directory></testsuite>';
        $holds = fn(string $root): bool => PhpunitSuites::holds(phpunitXml($suite, $root), 'phpunit.xml', 'tests/ArchTest.php');
        foreach ([
            'stopOnSkipped' => 'failOnSkipped', 'stopOnRisky' => 'failOnRisky', 'stopOnIncomplete' => 'failOnIncomplete',
            'stopOnWarning' => 'failOnWarning', 'stopOnNotice' => 'failOnNotice', 'stopOnDeprecation' => 'failOnDeprecation',
            'stopOnDefect' => 'failOnWarning="true" failOnRisky', 'enforceTimeLimit' => 'failOnRisky',
        ] as $stop => $fail) {
            expect($holds(" {$stop}=\"true\""))->toBeFalse($stop)
                ->and($holds(" {$stop}=\"true\" {$fail}=\"true\""))->toBeTrue($stop)
                ->and($holds(" {$stop}=\"true\" failOnAllIssues=\"true\""))->toBeTrue($stop)
                ->and($holds(" {$stop}=\"false\""))->toBeTrue($stop);
        }
        foreach ([
            ' stopOnDefect="true" failOnWarning="true"', ' stopOnDefect="true" failOnRisky="true"', ' stopOnSkipped="TRUE"',
            ' stopOnSkipped="1"', ' stoponskipped="true"', ' stopOnSkipped="true" failOnSkipped="1"', ' stopOnSkipped="true" failOnRisky="true"',
            ' bootstrap="a>b" stopOnSkipped="true"',
        ] as $root) {
            expect($holds($root))->toBeFalse($root);
        }
        expect($holds(' stopOnFailure="true" stopOnError="true" executionOrder="random"'))->toBeTrue()
            ->and(PhpunitSuites::holds("<phpunit-x>\n<testsuites>{$suite}</testsuites>\n</phpunit-x>", 'phpunit.xml', 'tests/ArchTest.php'))->toBeFalse();
    });
});

describe('runs', function () {
    test('reads the configuration a run loads from the repository', function () {
        F::put($this->repo, 'phpunit.xml.dist', phpunitXml('<testsuite name="all"><directory>tests</directory></testsuite>'));
        expect(PhpunitSuites::runs(($this->ctx)(), null, 'tests/ArchTest.php'))->toBeTrue();
        F::put($this->repo, 'phpunit.xml', phpunitXml('<testsuite name="unit"><directory>tests/Unit</directory></testsuite>'));
        expect(PhpunitSuites::runs(($this->ctx)(), null, 'tests/ArchTest.php'))->toBeFalse()
            ->and(PhpunitSuites::runs(($this->ctx)(), 'phpunit.xml.dist', 'tests/ArchTest.php'))->toBeTrue();
    });

    test('reads each configuration once per context, and at most MAX_CONFIGS of them', function () {
        $suite = phpunitXml('<testsuite name="all"><directory>tests</directory></testsuite>');
        F::put($this->repo, 'phpunit.xml', $suite);
        $ctx = ($this->ctx)();
        expect(PhpunitSuites::runs($ctx, null, 'tests/ArchTest.php'))->toBeTrue();
        F::put($this->repo, 'phpunit.xml', phpunitXml(''));
        expect(PhpunitSuites::runs($ctx, null, 'tests/ArchTest.php'))->toBeTrue()
            ->and(PhpunitSuites::runs($ctx, './phpunit.xml', 'tests/ArchTest.php'))->toBeTrue()
            ->and(PhpunitSuites::runs(($this->ctx)(), null, 'tests/ArchTest.php'))->toBeFalse();
        for ($i = 0; $i <= PhpunitSuites::MAX_CONFIGS; $i++) {
            F::put($this->repo, "ci/{$i}.xml", str_replace('>tests<', '>../tests<', $suite));
        }
        $ctx = ($this->ctx)();
        for ($i = 0; $i < PhpunitSuites::MAX_CONFIGS; $i++) {
            expect(PhpunitSuites::runs($ctx, "ci/{$i}.xml", 'tests/ArchTest.php'))->toBeTrue();
        }
        expect(PhpunitSuites::runs($ctx, 'ci/' . PhpunitSuites::MAX_CONFIGS . '.xml', 'tests/ArchTest.php'))->toBeFalse()
            ->and(PhpunitSuites::runs(($this->ctx)(), 'ci/' . PhpunitSuites::MAX_CONFIGS . '.xml', 'tests/ArchTest.php'))->toBeTrue();
    });
});
