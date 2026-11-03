<?php

declare(strict_types=1);

namespace Trellis\Tests\Support;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The one rule form of `tests/ArchTest.php` (no upstream file; trellis-php's own architecture gate).
 *
 * {@see self::forbid()} is a Pest arch `expect($subject)->not->toUse($targets)` with **one subject
 * namespace per expectation**, after a check that every namespace it names has a PHP file below its
 * Composer autoload directory. `tests/ArchCanaryTest.php` plants violations under `tests/Fixtures/Arch/`
 * and shows that this form flags them, and that three other spellings pass with them in place: an array
 * of subjects, `->ignoring()` of the forbidden targets, and a target with no autoload directory
 * (`docs/parity/tooling.md`, "Gate tools").
 */
final class ArchRules
{
    private const SRC = __DIR__ . '/../../src';

    /**
     * The modules of `src/`: each directory as its namespace and each root class (`Trellis\Version`),
     * sorted. Read from the tree, so a new module is covered without editing the rules.
     *
     * @return list<string>
     */
    public static function modules(): array
    {
        $modules = [];
        foreach (scandir(self::SRC) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir(self::SRC . '/' . $entry)) {
                $modules[] = 'Trellis\\' . $entry;
            } elseif (str_ends_with($entry, '.php')) {
                $modules[] = 'Trellis\\' . substr($entry, 0, -4);
            }
        }
        usort($modules, strcmp(...));

        return $modules;
    }

    /**
     * Every module but the given ones (`Trellis\X`).
     *
     * @return list<string>
     */
    public static function except(string ...$excluded): array
    {
        return array_values(array_filter(self::modules(), static fn(string $module): bool => !in_array($module, $excluded, true)));
    }

    /**
     * The core: every module but the CLI and the SDK (CLAUDE.md, "Architecture").
     *
     * @return list<string>
     */
    public static function core(): array
    {
        return self::except('Trellis\Cli', 'Trellis\Client');
    }

    /**
     * Fails when a class of `$subject` uses a class of any of `$targets`, or when a namespace named has
     * no PHP file (a rule over it would pass without checking anything).
     *
     * @param list<string> $targets
     */
    public static function forbid(string $subject, array $targets): void
    {
        foreach ([$subject, ...$targets] as $namespace) {
            Assert::assertNotSame([], self::files($namespace), "{$namespace} has no PHP file below its autoload directory, so a rule over it checks nothing");
        }
        $rule = expect($subject)->not->toUse($targets);
        // a Pest arch expectation is evaluated when it is destroyed
        unset($rule);
    }

    /**
     * The PHP files below the Composer PSR-4 directories of `$namespace` (or the file of a class), sorted.
     *
     * @return list<string>
     */
    public static function files(string $namespace): array
    {
        $files = [];
        foreach (self::loader()->getPrefixesPsr4() as $prefix => $directories) {
            if (!str_starts_with($namespace . '\\', $prefix)) {
                continue;
            }
            $rest = str_replace('\\', '/', substr($namespace, strlen($prefix)));
            foreach ($directories as $directory) {
                $path = rtrim($directory . '/' . $rest, '/');
                if (is_dir($path)) {
                    array_push($files, ...self::phpFiles($path));
                } elseif (is_file($path . '.php')) {
                    $files[] = $path . '.php';
                }
            }
        }
        usort($files, strcmp(...));

        return $files;
    }

    /** @return list<string> */
    private static function phpFiles(string $directory): array
    {
        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private static function loader(): ClassLoader
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        Assert::assertInstanceOf(ClassLoader::class, $loader, 'no Composer class loader is registered');

        return $loader;
    }
}
