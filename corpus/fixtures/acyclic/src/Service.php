<?php

declare(strict_types=1);

namespace Corpus\CycleIntroduction;

final class Service
{
    public static function run(): int
    {
        return Repository::fetch() + 1;
    }
}
