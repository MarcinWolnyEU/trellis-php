<?php

declare(strict_types=1);

namespace Trellis\Tests\Audit\Fixtures;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use Trellis\Audit\Audit;
use Trellis\Tests\Support\TempDir;

/**
 * Port of src/report/audit-fixtures.ts — render fixtures for the §6.4 metric
 * report (SPEC §12, trellis-a059).
 *
 * Each fixture is a real temporary PHP workspace audited through the one
 * deterministic core ({@see Audit::auditWorkspace()}), so renderers and audit
 * tests always see reports the pipeline actually produces — never
 * hand-shaped lookalikes that could drift from the contract. The five kinds
 * cover the presentation surface:
 *
 * - `clean` — a small healthy composer workspace (index 0, complete);
 * - `sloppy` — hotspots of every ranked kind (complexity, clone group, import
 *   cycle) with a non-zero index;
 * - `mixed-language` — PHP plus non-PHP sources reported as `unsupported`
 *   coverage (never as cleanliness, §3.3);
 * - `incomplete` — a parse failure degrading metrics to `incomplete` with a
 *   `partial` headline (§3.4);
 * - `function-free` — declaration-only source (`*.stub.php`) with
 *   `not-applicable` ratios and an honest zero index (§5.1).
 *
 * PHP seeds: upstream's `package.json` + `src/*.ts` modules become a
 * `composer.json` (name + PSR-4 autoload) + one `final class` per
 * `src/*.php` file; module imports become static calls (runtime edges,
 * conventions §6.5); the colocated `*.test.ts` becomes `tests/*Test.php`; the
 * `.d.ts` declaration becomes an interface in a `*.stub.php` stub; the
 * syntax error is a namespaced `const NOPE = ;`.
 *
 * The audit timestamp is pinned so rendered output is byte-deterministic; the
 * caller owns the temp dir via {@see FixtureReport::$cleanup}.
 */
final class AuditFixtures
{
    /** The fixture repository shapes (see the class docblock). */
    public const FIXTURE_KINDS = ['clean', 'sloppy', 'mixed-language', 'incomplete', 'function-free'];

    /** The pinned audit timestamp — rendered fixtures are byte-deterministic. */
    public const FIXTURE_NOW = '2026-01-01T00:00:00.000Z';

    /** The pinned audit clock (upstream `FIXTURE_NOW`, a `Date`). */
    public static function fixtureNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::FIXTURE_NOW);
    }

    /** Write `$content` to `$relPath` under `$root`, creating parent dirs. */
    public static function put(string $root, string $relPath, string $content): void
    {
        TempDir::write($root, [$relPath => $content]);
    }

    /**
     * A composer manifest naming the package and mapping `Fixture\` to `src/`
     * (and `Fixture\Tests\` to `tests/`).
     */
    public static function composerJson(string $name): string
    {
        return json_encode([
            'name' => $name,
            'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Fixture\\Tests\\' => 'tests/']],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * One PHP file declaring `final class $class` (body `$body`) in
     * `$namespace`, importing `$uses`.
     *
     * @param list<string> $uses fully qualified class names to `use`
     */
    public static function phpClass(string $class, string $body, string $namespace = 'Fixture', array $uses = []): string
    {
        $imports = implode('', array_map(static fn(string $use): string => "use {$use};\n", $uses));
        $imports = $imports === '' ? '' : "{$imports}\n";

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n{$imports}final class {$class}\n{\n{$body}}\n";
    }

    /**
     * An eroded method (CC 12 > threshold 10): a `complexity.hotspot` finding.
     * Its eleven normalized-identical branches also form an in-file clone
     * group (as upstream's tangled function does).
     */
    public static function tangledClass(string $class, string $method = 'tangled'): string
    {
        $branches = '';
        for ($i = 0; $i < 11; $i++) {
            $branches .= "        if (\$n > {$i}) {\n            \$out += {$i};\n        }\n";
        }

        return self::phpClass(
            $class,
            "    public static function {$method}(int \$n): int\n    {\n        \$out = 0;\n{$branches}\n"
                . "        return \$out;\n    }\n",
        );
    }

    /**
     * A clone file: one method of 123 normalized tokens over 32 lines (the
     * whole file after `<?php`, 138 tokens, is the maximal clone) — above the
     * clone minimums (SPEC §5.3) — with cyclomatic complexity 10, below the
     * erosion threshold, so clone fixtures never leak hotspot findings. Two
     * classes with different names normalize to the same token stream.
     * `$peer` appends a `peer()` method calling `$peer::alpha()` — a runtime
     * edge to the other clone (upstream appends an import of the other file).
     */
    public static function cloneClass(string $class, ?string $peer = null): string
    {
        $branches = '';
        for ($i = 0; $i < 9; $i++) {
            $branches .= "        if (\$a > {$i}) {\n            return " . ($i + 1) . ";\n        }\n";
        }
        $peerMethod = $peer === null
            ? ''
            : "\n    public static function peer(): int\n    {\n        return {$peer}::alpha(1, 2);\n    }\n";

        return self::phpClass(
            $class,
            "    public static function alpha(int \$a, int \$b): int\n    {\n        \$s = \$a + \$b;\n"
                . $branches . "\n        return \$s;\n    }\n" . $peerMethod,
        );
    }

    /** A class whose one method calls `$target::$method()` — a runtime edge (conventions §6.5). */
    public static function callerClass(string $class, string $method, string $target, string $targetMethod): string
    {
        return self::phpClass(
            $class,
            "    public static function {$method}(): int\n    {\n        return {$target}::{$targetMethod}();\n    }\n",
        );
    }

    /** Seed the shared clean base: two production classes and one test class. */
    public static function seedCleanBase(string $root, string $name): void
    {
        TempDir::write($root, [
            'composer.json' => self::composerJson($name),
            'src/Alpha.php' => self::phpClass(
                'Alpha',
                "    public static function alpha(int \$input): int\n    {\n        if (\$input > 0) {\n"
                    . "            return \$input * 2;\n        }\n\n        return 0;\n    }\n",
            ),
            'src/Beta.php' => self::callerClass('Beta', 'beta', 'Alpha', 'alpha'),
            'tests/AlphaTest.php' => self::phpClass(
                'AlphaTest',
                "    public function testAlpha(): int\n    {\n        return Alpha::alpha(2);\n    }\n",
                'Fixture\\Tests',
                ['Fixture\\Alpha'],
            ),
        ]);
    }

    /** Seed the fixture repository of `$kind` under `$root`. */
    public static function seedFixtureRepo(string $root, string $kind): void
    {
        switch ($kind) {
            case 'clean':
                self::seedCleanBase($root, 'fixture/clean');

                return;
            case 'sloppy':
                TempDir::write($root, [
                    'composer.json' => self::composerJson('fixture/sloppy'),
                    'src/Tangled.php' => self::tangledClass('Tangled'),
                    'src/CloneA.php' => self::cloneClass('CloneA'),
                    'src/CloneB.php' => self::cloneClass('CloneB'),
                    'src/CycA.php' => self::callerClass('CycA', 'a', 'CycB', 'b'),
                    'src/CycB.php' => self::callerClass('CycB', 'b', 'CycA', 'a'),
                ]);

                return;
            case 'mixed-language':
                self::seedCleanBase($root, 'fixture/mixed-language');
                TempDir::write($root, [
                    'lib/tool.py' => "def tool():\n    return 1\n",
                    'lib/tool.go' => "package main\n\nfunc tool() int {\n\treturn 1\n}\n",
                ]);

                return;
            case 'incomplete':
                TempDir::write($root, [
                    'composer.json' => self::composerJson('fixture/incomplete'),
                    'src/A.php' => self::callerClass('A', 'a', 'B', 'b'),
                    'src/B.php' => self::callerClass('B', 'b', 'A', 'a'),
                    'src/Broken.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture;\n\nconst NOPE = ;\n",
                ]);

                return;
            case 'function-free':
                TempDir::write($root, [
                    'composer.json' => self::composerJson('fixture/function-free'),
                    'src/Value.stub.php' => "<?php\n\nnamespace Fixture;\n\ninterface Value\n{\n"
                        . "    public function value(): int;\n}\n",
                ]);

                return;
        }

        throw new InvalidArgumentException("unknown fixture kind \"{$kind}\"");
    }

    /**
     * Audit a fresh fixture repository of `$kind` through the deterministic
     * core (pinned timestamp; the caller must run {@see FixtureReport::$cleanup}).
     */
    public static function auditFixture(string $kind): FixtureReport
    {
        $root = TempDir::create("trellis-fixture-{$kind}-");
        try {
            self::seedFixtureRepo($root, $kind);
            $report = Audit::auditWorkspace($root, ['now' => self::fixtureNow()]);

            return new FixtureReport($kind, $root, $report, static fn() => TempDir::remove($root));
        } catch (Throwable $error) {
            TempDir::remove($root);

            throw $error;
        }
    }
}
