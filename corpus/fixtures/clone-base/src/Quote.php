<?php

declare(strict_types=1);

namespace Corpus\CloneRemoval;

final class Quote
{
    public static function quote(float $weightKg, float $distanceKm): float
    {
        return Shipping::cost($weightKg, $distanceKm, false) + Invoice::total(3, $distanceKm, false);
    }
}
