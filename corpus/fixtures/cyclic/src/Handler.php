<?php

declare(strict_types=1);

namespace Corpus\CycleIntroduction;

final class Handler
{
    public static function handle(): int
    {
        return Service::run() + 1;
    }
}
