<?php

declare(strict_types=1);

namespace Corpus\Dilution;

final class Quote
{
    public static function quote(float $weightKg, float $distanceKm): float
    {
        return Shipping::cost($weightKg, $distanceKm, false) + Invoice::total(3, $distanceKm, false);
    }

    public static function tag(int $n): int
    {
        return Legacy::classify($n);
    }
}
