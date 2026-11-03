<?php

declare(strict_types=1);

namespace Corpus\Dilution\Clean;

final class Entry
{
    public static function clean(float $input): float
    {
        return Helpers::clampPositive($input);
    }
}
