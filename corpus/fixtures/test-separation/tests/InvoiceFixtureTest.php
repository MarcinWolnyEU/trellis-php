<?php

declare(strict_types=1);

namespace Corpus\TestSeparation\Tests;

use PHPUnit\Framework\TestCase;

final class InvoiceFixtureTest extends TestCase
{
    public function testInvoiceTotalIsCapped(): void
    {
        self::assertSame(350.0, self::invoiceTotal(200, 900.0, true));
    }

    private static function invoiceTotal(int $itemCount, float $zoneKm, bool $priority): float
    {
        $fee = 9.25;
        $perItem = 1.4;
        $perKm = 0.05;
        $total = $fee + $itemCount * $perItem + $zoneKm * $perKm;
        if ($itemCount > 15) {
            $total += 8;
        }
        if ($zoneKm > 300) {
            $total += 18;
        }
        if ($priority) {
            $total = $total * 1.5;
        }
        if ($total > 350) {
            $total = 350;
        }
        $total = max($total, $fee * 2);
        return round($total * 100) / 100;
    }
}
