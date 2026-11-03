<?php

declare(strict_types=1);

namespace Corpus\BranchGrowth;

final class Grade
{
    public static function letter(int $score): string
    {
        if ($score >= 90) {
            return 'A';
        }
        if ($score >= 80) {
            return 'B';
        }
        return 'C';
    }
}
