<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use WeakMap;

/**
 * Whether a PHPUnit or Pest run loads a test file (no upstream file; the Pest arch entry of {@see ToolCatalog}).
 *
 * A run without `-c` loads the first of `phpunit.xml`, `phpunit.dist.xml` and `phpunit.xml.dist` at the root that exists
 * (PHPUnit's `XmlConfigurationFileFinder`); `-c path` loads that file, or the first of those names in the directory it
 * names. A file is found by its exact name ({@see ExactPaths}), as on the case-sensitive system of a CI runner. A run with
 * no test filter runs every `<testsuite>`, and a file runs when some suite holds it: a `<file>` that names it, or a
 * `<directory>` at or above it whose `suffix` (default `Test.php`) and `prefix` its name has, with no `<exclude>` of that
 * suite at or above it. Paths are relative to the configuration's directory and compared byte for byte.
 *
 * The XML is read by a small scanner, never parsed or evaluated. Whatever it cannot read never shows that a file runs: a
 * `defaultTestSuite`, a `<groups>` filter, a DOCTYPE, CDATA, an XInclude (PHPUnit 9 resolves them) or an unclosed comment, an element of a suite other than
 * `directory`, `file` and `exclude`, a `phpVersion` condition, a path with a glob, an entity or a parameter, a path that
 * leaves the root, and an `<exclude>` it cannot resolve (the suite may leave the file out). Neither does a configuration
 * whose `<phpunit>` stops the run, or cuts a test short, on a result that passes it ({@see self::STOPS}).
 *
 * {@see self::runs()} reads each configuration once per context, at most {@see self::MAX_CONFIGS} of them and
 * {@see self::MAX_TOTAL_BYTES} bytes in all: a CI command asks for every candidate of every command and every arch file.
 */
final class PhpunitSuites
{
    /** PHPUnit's own search order for a configuration. */
    public const DEFAULTS = ['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'];
    /** The most configurations one context reads ({@see PhpstanIncludes} reads as many); one past it holds nothing. */
    public const MAX_CONFIGS = 16;
    /** The most bytes of configuration one context reads: two at the 1 MiB cap of {@see ConfigText::read()}. */
    public const MAX_TOTAL_BYTES = 2_097_152;
    private const DEFAULT_SUFFIX = 'Test.php';
    private const UNREAD_RE = '~<!DOCTYPE|<!\[CDATA\[|<!ENTITY|XInclude|<[\w.-]+:include\b~i';
    /** The start tag of the root element, an attribute value holding `>` or not. */
    private const ROOT_RE = '~<phpunit(?=[\s/>])((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>~';
    private const ELEMENT_RE = '~<(\w+)\b([^<>]*?)(?:/>|>([^<]*)</\1\s*>)~';
    private const ATTRIBUTE_RE = '~([\w:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~';
    /**
     * The `<phpunit>` attributes (lower case) that stop the run on a result that does not fail it, so the tests after it never
     * run and the run passes, or that abort a test as risky (`enforceTimeLimit`), each with the `failOn…` attributes that make
     * that result fail the run; `failOnAllIssues` makes all of them fail. PHPUnit 12: `TestResult\Facade::shouldStop()`
     * (`stopOnDefect` stops on an error, a failure, a warning or a risky test), `ShellExitCodeCalculator`, and
     * `TestRunner::runTestWithTimeout()`. A stop is on unless its value is `false`; a `failOn…` counts only as `true`.
     */
    private const STOPS = [
        'stoponskipped' => ['failOnSkipped'],
        'stoponrisky' => ['failOnRisky'],
        'stoponincomplete' => ['failOnIncomplete'],
        'stoponwarning' => ['failOnWarning'],
        'stoponnotice' => ['failOnNotice'],
        'stopondeprecation' => ['failOnDeprecation'],
        'stopondefect' => ['failOnWarning', 'failOnRisky'],
        'enforcetimelimit' => ['failOnRisky'],
    ];

    /** @var WeakMap<SafeguardContext, self>|null what each context has read */
    private static ?WeakMap $memo = null;
    /** @var array<string, string|null> the configuration each `-c` value (`"\0"`: none) loads */
    private array $loads = [];
    /** @var array<string, list<list<array{0: string, 1: array<string, string>, 2: string}>|null>|null> the suites of each configuration read */
    private array $suites = [];
    /** @var array<string, bool> whether a configuration holds a file, by configuration and file */
    private array $verdicts = [];
    private int $bytes = 0;

    private function __construct() {}

    /** Whether a run that names the configuration `$named` (`null`: none) runs the test file `$file`. */
    public static function runs(SafeguardContext $ctx, ?string $named, string $file): bool
    {
        // (the Pest arch review: a 1 MiB configuration was read and scanned again for every command and arch file, 121 s for 2,000 steps)
        return self::readBy($ctx)->memoRuns($ctx, $named, $file);
    }

    /** What `$ctx` has read so far (dropped with the context). */
    private static function readBy(SafeguardContext $ctx): self
    {
        self::$memo ??= new WeakMap();

        return self::$memo[$ctx] ??= new self();
    }

    /** {@see self::runs()} over what this context has already read. */
    private function memoRuns(SafeguardContext $ctx, ?string $named, string $file): bool
    {
        $key = $named ?? "\0";
        if (!array_key_exists($key, $this->loads)) {
            $this->loads[$key] = self::configuration($ctx, $named);
        }
        $config = $this->loads[$key];
        if ($config === null) {
            return false;
        }

        return $this->verdicts[$config . "\0" . $file] ??= self::suitesHold($this->suitesOf($ctx, $config), $config, $file);
    }

    /** The configuration a run loads: the file `-c` names (or the defaults in the directory it names), else the first default. */
    public static function configuration(SafeguardContext $ctx, ?string $named): ?string
    {
        $directory = '';
        if ($named !== null) {
            $path = self::path('phpunit.xml', $named);
            if ($path === null || $ctx->escapes($path)) {
                return null;
            }
            if ($path !== '' && ExactPaths::isFile($ctx, $path)) {
                return $path;
            }
            $directory = $path === '' ? '' : $path . '/';
        }
        foreach (self::DEFAULTS as $default) {
            if (ExactPaths::isFile($ctx, $directory . $default)) {
                return $ctx->escapes($directory . $default) ? null : $directory . $default;
            }
        }

        return null;
    }

    /** Whether the configuration text `$text` at `$config` holds `$file` in one of its suites. */
    public static function holds(string $text, string $config, string $file): bool
    {
        return self::suitesHold(self::suites($text), $config, $file);
    }

    /**
     * The suites of `$config`, read once; `null` past {@see self::MAX_CONFIGS} or {@see self::MAX_TOTAL_BYTES}.
     *
     * @return list<list<array{0: string, 1: array<string, string>, 2: string}>|null>|null
     */
    private function suitesOf(SafeguardContext $ctx, string $config): ?array
    {
        if (!array_key_exists($config, $this->suites)) {
            $text = count($this->suites) < self::MAX_CONFIGS ? $ctx->readText($config) : null;
            $this->bytes += strlen($text ?? '');
            $this->suites[$config] = $text === null || $this->bytes > self::MAX_TOTAL_BYTES ? null : self::suites($text);
        }

        return $this->suites[$config];
    }

    /**
     * @param list<list<array{0: string, 1: array<string, string>, 2: string}>|null>|null $suites
     */
    private static function suitesHold(?array $suites, string $config, string $file): bool
    {
        foreach ($suites ?? [] as $elements) {
            if ($elements !== null && self::elementsHold($elements, $config, $file)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The elements of each `<testsuite>` (`null` for a suite the scanner does not read), or `null` when the configuration
     * holds nothing: it has what the scanner does not read, a `defaultTestSuite`, a `<groups>` filter or a stop, or not one
     * `<testsuites>`.
     *
     * @return list<list<array{0: string, 1: array<string, string>, 2: string}>|null>|null
     */
    private static function suites(string $text): ?array
    {
        $xml = self::stripped($text);
        if ($xml === null || preg_match(self::ROOT_RE, $xml, $root) !== 1 || self::rootFilters(self::attributes($root[1])) || preg_match('~<groups\b~', $xml) !== 0) {
            return null;
        }
        if (preg_match_all('~<testsuites\b[^>]*>(.*?)</testsuites\s*>~s', $xml, $blocks) !== 1) {
            return null;
        }
        if (preg_match_all('~<testsuite\b[^>]*?(?:/>|>(.*?)</testsuite\s*>)~s', $blocks[1][0], $found) === false) {
            return null;
        }

        return array_map(self::elements(...), $found[1]);
    }

    /**
     * Whether the `<phpunit>` attributes leave tests out of a run: a `defaultTestSuite`, or a stop of {@see self::STOPS}
     * that no `failOn…` turns into a failure. Names are matched in any case here (more stops), and exactly for a `failOn…`.
     *
     * @param array<string, string> $attributes
     */
    private static function rootFilters(array $attributes): bool
    {
        $lower = array_change_key_case($attributes);
        foreach (self::STOPS as $stop => $fails) {
            if (strtolower($lower[$stop] ?? 'false') !== 'false' && !self::failsOn($attributes, ['failOnAllIssues']) && !self::failsOn($attributes, $fails)) {
                return true;
            }
        }

        return isset($lower['defaulttestsuite']);
    }

    /**
     * Whether every one of `$names` is set to `true`.
     *
     * @param array<string, string> $attributes
     * @param list<string> $names
     */
    private static function failsOn(array $attributes, array $names): bool
    {
        foreach ($names as $name) {
            if (strtolower($attributes[$name] ?? '') !== 'true') {
                return false;
            }
        }

        return true;
    }

    /** The text with its comments taken out, or `null` when it holds what the scanner does not read. */
    private static function stripped(string $text): ?string
    {
        if (preg_match(self::UNREAD_RE, $text) !== 0) {
            return null;
        }
        $plain = preg_replace('~<!--.*?-->~s', '', $text);

        return $plain === null || str_contains($plain, '<!--') ? null : $plain;
    }

    /**
     * The elements of one suite, as `[name, attributes, text]`, or `null` when it holds anything else.
     *
     * @return list<array{0: string, 1: array<string, string>, 2: string}>|null
     */
    private static function elements(string $suite): ?array
    {
        if (preg_match_all(self::ELEMENT_RE, $suite, $found, PREG_SET_ORDER) === false) {
            return null;
        }
        $rest = preg_replace(self::ELEMENT_RE, '', $suite);
        if ($rest === null || trim($rest) !== '') {
            return null;
        }

        return array_map(static fn(array $element): array => [$element[1], self::attributes($element[2]), trim($element[3] ?? '')], $found);
    }

    /**
     * @param list<array{0: string, 1: array<string, string>, 2: string}> $elements
     */
    private static function elementsHold(array $elements, string $config, string $file): bool
    {
        $included = false;
        foreach ($elements as [$name, $attributes, $text]) {
            $verdict = self::elementVerdict($name, $attributes, $config, $text, $file);
            if ($verdict === false) {
                return false;
            }
            $included = $included || $verdict === true;
        }

        return $included;
    }

    /**
     * What one element of a suite says of `$file`: `true` it holds it, `false` it leaves it out or is not read (the suite
     * does not hold it), `null` it says nothing about it.
     *
     * @param array<string, string> $attributes
     */
    private static function elementVerdict(string $name, array $attributes, string $config, string $text, string $file): ?bool
    {
        $path = self::path($config, $text);

        return match ($name) {
            'exclude' => $path !== null && !self::under($file, $path) ? null : false,
            'directory', 'file' => $path === null || isset($attributes['phpVersion']) || isset($attributes['phpVersionOperator'])
                ? null
                : self::includes($name === 'file', $attributes, $path, $file),
            default => false,
        };
    }

    /**
     * `true` when a `<file>` (`$exact`) or `<directory>` element at `$path` holds `$file`, else `null`.
     *
     * @param array<string, string> $attributes
     */
    private static function includes(bool $exact, array $attributes, string $path, string $file): ?bool
    {
        $base = basename($file);
        // a directory holds the files below it, never one it names (PHPUnit scans `<directory>tests/ArchTest.php</directory>` as a directory)
        $held = $exact
            ? $path === $file
            : ($path === '' || str_starts_with($file, $path . '/'))
                && str_ends_with($base, $attributes['suffix'] ?? self::DEFAULT_SUFFIX) && str_starts_with($base, $attributes['prefix'] ?? '');

        return $held ? true : null;
    }

    /** @return array<string, string> */
    private static function attributes(string $text): array
    {
        $attributes = [];
        if (preg_match_all(self::ATTRIBUTE_RE, $text, $found, PREG_SET_ORDER) > 0) {
            foreach ($found as $one) {
                $attributes[$one[1]] = ($one[2] ?? '') . ($one[3] ?? '');
            }
        }

        return $attributes;
    }

    /** Whether `$file` is `$path` or below it (`''` is the root). */
    private static function under(string $file, string $path): bool
    {
        return $path === '' || $file === $path || str_starts_with($file, $path . '/');
    }

    /**
     * The repository path of `$name` written in `$file` (`''`: the root), or `null` when it is empty, has a glob, an entity,
     * a parameter or a backslash, is absolute or leaves the root.
     */
    private static function path(string $file, string $name): ?string
    {
        if ($name === '' || preg_match('~[*?\[\]{}&$]~', $name) === 1) {
            return null;
        }
        if (preg_match('~^\.?/?$~', $name) === 1) {
            return dirname($file) === '.' ? '' : dirname($file);
        }

        return PhpstanIncludes::resolve($file, $name);
    }
}
