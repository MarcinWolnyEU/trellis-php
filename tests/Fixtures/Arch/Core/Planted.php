<?php

declare(strict_types=1);

namespace Trellis\Tests\Fixtures\Arch\Core;

use PDO;
use Symfony\Component\Console\Output\NullOutput;
use Trellis\Tests\Fixtures\Arch\Surface\Entry;

/**
 * The planted violation of `tests/ArchCanaryTest.php` (no upstream file): a "core" class that uses a
 * "surface" class, a vendor namespace and an extension class, which the arch rules forbid.
 */
final class Planted
{
    public function surface(): string
    {
        return Entry::NAME;
    }

    public function vendor(): NullOutput
    {
        return new NullOutput();
    }

    public function extension(): bool
    {
        return class_exists(PDO::class);
    }
}
