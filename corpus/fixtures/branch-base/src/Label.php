<?php

declare(strict_types=1);

namespace Corpus\BranchGrowth;

final class Label
{
    public static function format(string $letter): string
    {
        return "grade:{$letter}";
    }
}
