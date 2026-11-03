<?php

declare(strict_types=1);

namespace Trellis\Tests\Fixtures\Arch\Clean;

/**
 * A class of `tests/ArchCanaryTest.php` (no upstream file) that uses nothing the arch rules forbid: a rule
 * must not flag it.
 */
final class Pure
{
    public function name(): string
    {
        return 'pure';
    }
}
