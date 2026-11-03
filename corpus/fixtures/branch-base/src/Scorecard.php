<?php

declare(strict_types=1);

namespace Corpus\BranchGrowth;

final class Scorecard
{
    public static function describe(int $score): string
    {
        return Label::format(Grade::letter($score));
    }
}
