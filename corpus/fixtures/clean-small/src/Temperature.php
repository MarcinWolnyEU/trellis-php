<?php

declare(strict_types=1);

namespace Corpus\CleanSmall;

final class Temperature
{
    public static function celsiusToFahrenheit(float $celsius): float
    {
        return $celsius * 1.8 + 32;
    }

    public static function fahrenheitToCelsius(float $fahrenheit): float
    {
        return ($fahrenheit - 32) / 1.8;
    }
}
