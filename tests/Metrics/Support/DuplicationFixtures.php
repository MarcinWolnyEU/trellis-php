<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use Trellis\Metrics\Duplication;
use Trellis\Metrics\TokenStream;
use Trellis\Syntax\Declarations;
use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\Functions;
use Trellis\Syntax\Parse;
use Trellis\Syntax\Sloc;

/**
 * Port of src/metrics/tests/duplication-fixtures.ts — frozen controls for the
 * native engine; token collection remains production code.
 */
final class DuplicationFixtures
{
    /**
     * PHP peer of trellis-3577's Fallow-spike generator: 24 `if` branches make
     * each copy **229 tokens / 27 code lines**, exactly like upstream's
     * TypeScript copy (`function name(int $x): int {` = 9 tokens, each branch
     * `if ($x === i) return i + 1;` = 9 tokens, `return $x; }` = 4 tokens; the
     * `<?php` line is not code).
     */
    public static function repeatedSource(string $name): string
    {
        $branches = [];
        for ($i = 0; $i < 24; $i++) {
            $branches[] = " if (\$x === {$i}) return " . ($i + 1) . ';';
        }

        return "<?php\nfunction {$name}(int \$x): int {\n" . implode("\n", $branches) . "\n return \$x;\n}\n";
    }

    /** One parsed file, built like the shared inventory builds it (no disk). */
    public static function sourceFile(string $path, string $text, string $sourceSet = 'production'): FileSyntax
    {
        $parsed = Parse::parseSource($path, $text);
        $functions = Functions::collectFunctions($parsed->sourceFile);
        $declarations = Declarations::collectDeclarations($parsed->sourceFile);

        return new FileSyntax(
            path: $path,
            packagePath: '.',
            sourceSet: $sourceSet,
            sourceFile: $parsed->sourceFile,
            functions: $functions['functions'],
            lines: Sloc::countLines($parsed->sourceFile),
            signatureCount: $functions['signatureCount'],
            diagnostics: $parsed->diagnostics,
            namespaces: $declarations['namespaces'],
            symbols: $declarations['symbols'],
        );
    }

    /**
     * `$count` copies of {@see self::repeatedSource()} (`f<i>.php`, `fn<i>`).
     *
     * @return list<TokenStream>
     */
    public static function repeatedStreams(int $count): array
    {
        $streams = [];
        for ($i = 0; $i < $count; $i++) {
            $streams[] = Duplication::collectTokenStream(self::sourceFile("f{$i}.php", self::repeatedSource("fn{$i}")));
        }

        return $streams;
    }

    /**
     * `$copies` parsed copies of {@see self::repeatedSource()} (`<i>.php`).
     *
     * @return list<FileSyntax>
     */
    public static function files(int $copies = 2): array
    {
        $files = [];
        for ($i = 0; $i < $copies; $i++) {
            $files[] = self::sourceFile("{$i}.php", self::repeatedSource("fn{$i}"));
        }

        return $files;
    }

    /**
     * Every token occupies one of exactly `$lines` lines; custom kind arrays
     * isolate match semantics.
     *
     * @param list<int|float> $kinds
     */
    public static function syntheticStream(string $path, array $kinds, int $lines = 3): TokenStream
    {
        $positions = [];
        $count = count($kinds);
        for ($i = 0; $i < $count; $i++) {
            $positions[] = intdiv($i * $lines, $count) + 1;
        }

        return new TokenStream($path, '.', 'production', array_values($kinds), $positions, $positions);
    }
}
