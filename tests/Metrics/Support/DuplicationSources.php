<?php

declare(strict_types=1);

namespace Trellis\Tests\Metrics\Support;

use Trellis\Discovery\Inventory as DiscoveryInventory;
use Trellis\Metrics\AnalyzeDuplication;
use Trellis\Syntax\Inventory as SyntaxInventoryBuilder;
use Trellis\Syntax\SyntaxInventory;

/**
 * PHP peers of the TypeScript source fixtures of upstream
 * `duplication.test.ts` / `analyze-duplication.test.ts`, plus the
 * discover → parse → analyze helpers those suites share.
 */
final class DuplicationSources
{
    /**
     * 103 normalized tokens over 13 lines (2–14 after `<?php`) — above the
     * 100-token + 3-line minimum — with cyclomatic complexity 10, below the
     * erosion threshold, so clone fixtures never leak hotspot findings.
     */
    public const CLONE_FN = "<?php\n"
        . "function alpha(int \$a, int \$b): int {\n" // 2
        . "\t\$s = \$a + \$b;\n" // 3
        . "\tif (\$a > 0) return 1;\n" // 4
        . "\tif (\$a > 1) return 2;\n" // 5
        . "\tif (\$a > 2) return 3;\n" // 6
        . "\tif (\$a > 3) return 4;\n" // 7
        . "\tif (\$a > 4) return 5;\n" // 8
        . "\tif (\$a > 5) return 6;\n" // 9
        . "\tif (\$a > 6) return 7;\n" // 10
        . "\tif (\$a > 7) return 8;\n" // 11
        . "\tif (\$a > 8) return 9;\n" // 12
        . "\treturn \$s;\n" // 13
        . "}\n"; // 14

    /** The same structure with every identifier and literal renamed (type-2 clone). */
    public const RENAMED_FN = "<?php\n"
        . "function beta(int \$x, int \$y): int {\n"
        . "\t\$total = \$x + \$y;\n"
        . "\tif (\$x > 10) return 7;\n"
        . "\tif (\$x > 20) return 8;\n"
        . "\tif (\$x > 30) return 9;\n"
        . "\tif (\$x > 40) return 10;\n"
        . "\tif (\$x > 50) return 11;\n"
        . "\tif (\$x > 60) return 12;\n"
        . "\tif (\$x > 70) return 13;\n"
        . "\tif (\$x > 80) return 14;\n"
        . "\tif (\$x > 90) return 15;\n"
        . "\treturn \$total;\n"
        . "}\n";

    /** A ~30-token shared idiom — below the 100-token minimum. */
    public const SHORT_IDIOM = "<?php\n"
        . "\$ok = \$value !== null && is_string(\$value) && strlen(\$value) > 0 && strlen(\$value) < 100;\n";

    /** Structurally distinct region X: 7 lines, 56 tokens. */
    public const REGION_X = "\$xa = 1 + 2 + 3;\n"
        . "\$xb = \$xa * 3 * 2;\n"
        . "\$xc = \$xb - \$xa - 1;\n"
        . "\$xd = \$xc / 2 / 1;\n"
        . "\$xe = \$xd + \$xa + 1;\n"
        . "\$xf = \$xe * \$xa * 2;\n"
        . "\$xg = \$xf - \$xd - 3;\n";

    /** Structurally distinct region Y: 8 lines, 48 tokens. */
    public const REGION_Y = "function pick(bool \$flag): int {\n"
        . "\tif (\$flag) return 1;\n"
        . "\tif (!\$flag) return 0;\n"
        . "\t\$step = \$flag ? 1 : 0;\n"
        . "\t\$next = \$step + 1;\n"
        . "\t\$last = \$next - 1;\n"
        . "\treturn \$last;\n"
        . "}\n";

    /** Structurally distinct region Z: 5 lines, 56 tokens. */
    public const REGION_Z = "\$list = [1, 2, 3];\n"
        . "\$doubled = array_map(fn (\$n) => \$n * 2 + 1, \$list);\n"
        . "\$first = \$doubled[0] ?? 0;\n"
        . "\$total = \$first + count(\$doubled);\n"
        . "\$label = 'total:' . \$total;\n";

    /** Discover and parse `$repo` (the shared inventory). */
    public static function inventory(string $repo): SyntaxInventory
    {
        return SyntaxInventoryBuilder::buildSyntaxInventory(DiscoveryInventory::discoverSourceInventory($repo));
    }

    /**
     * Discover, parse and analyze duplication for `$repo`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function analyze(string $repo, array $options = []): array
    {
        return AnalyzeDuplication::analyzeDuplication(self::inventory($repo), $options);
    }

    /**
     * Compact `path:start-end` member descriptors of a group, for assertions.
     *
     * @param array{members: list<array{path: string, range: array{start: array{line: int}, end: array{line: int}}}>} $group
     * @return list<string>
     */
    public static function memberSpans(array $group): array
    {
        return array_map(
            static fn(array $member): string => "{$member['path']}:{$member['range']['start']['line']}-{$member['range']['end']['line']}",
            $group['members'],
        );
    }

    /**
     * Index metrics by id.
     *
     * @param list<array<string, mixed>> $metrics
     * @return array<string, array<string, mixed>>
     */
    public static function byId(array $metrics): array
    {
        $byId = [];
        foreach ($metrics as $metric) {
            $byId[$metric['id']] = $metric;
        }

        return $byId;
    }
}
