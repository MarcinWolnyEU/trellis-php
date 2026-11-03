<?php

declare(strict_types=1);

namespace Corpus\CleanSmall;

final class Convert
{
    public static function freezingPointFahrenheit(): float
    {
        return Temperature::celsiusToFahrenheit(0);
    }
}
