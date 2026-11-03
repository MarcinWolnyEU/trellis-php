<?php

declare(strict_types=1);

namespace Corpus\CloneRemoval;

final class Invoice
{
    public static function total(int $itemCount, float $zoneKm, bool $priority): float
    {
        return Shipping::cost($itemCount, $zoneKm, $priority);
    }
}
