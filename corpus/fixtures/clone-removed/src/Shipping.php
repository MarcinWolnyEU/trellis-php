<?php

declare(strict_types=1);

namespace Corpus\CloneRemoval;

final class Shipping
{
    public static function cost(float $weightKg, float $distanceKm, bool $express): float
    {
        $base = 4.5;
        $perKg = 0.8;
        $perKm = 0.02;
        $cost = $base + $weightKg * $perKg + $distanceKm * $perKm;
        if ($weightKg > 20) {
            $cost += 6;
        }
        if ($distanceKm > 500) {
            $cost += 12;
        }
        if ($express) {
            $cost = $cost * 1.75;
        }
        if ($cost > 200) {
            $cost = 200;
        }
        $cost = max($cost, $base * 2);
        return round($cost * 100) / 100;
    }
}
