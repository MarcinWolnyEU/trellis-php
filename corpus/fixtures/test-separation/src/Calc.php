<?php

declare(strict_types=1);

namespace Corpus\TestSeparation;

final class Calc
{
    public static function add(int $a, int $b): int
    {
        return $a + $b;
    }

    public static function mul(int $a, int $b): int
    {
        return $a * $b;
    }
}
