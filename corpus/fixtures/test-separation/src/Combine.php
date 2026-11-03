<?php

declare(strict_types=1);

namespace Corpus\TestSeparation;

final class Combine
{
    public static function combine(int $a, int $b): int
    {
        return Calc::add($a, Calc::mul($a, $b));
    }
}
