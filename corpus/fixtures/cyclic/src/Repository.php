<?php

declare(strict_types=1);

namespace Corpus\CycleIntroduction;

final class Repository
{
    public static function fetch(): int
    {
        return Store::read() + 1;
    }
}
