<?php

declare(strict_types=1);

namespace Corpus\IncompleteParse;

final class Ok
{
    public static function next(int $input): int
    {
        return $input + 1;
    }
}
