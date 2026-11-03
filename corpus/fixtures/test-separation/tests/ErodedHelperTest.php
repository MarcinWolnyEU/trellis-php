<?php

declare(strict_types=1);

namespace Corpus\TestSeparation\Tests;

use Corpus\TestSeparation\Combine;
use PHPUnit\Framework\TestCase;

final class ErodedHelperTest extends TestCase
{
    public function testCombineAgreesWithTheLegacyClassifier(): void
    {
        self::assertSame(self::classify(7) - 2, Combine::combine(3, 2));
    }

    private static function classify(int $n): int
    {
        $out = 0;
        if ($n < 0) {
            return -1;
        }
        if ($n === 0) {
            $out = 1;
        } elseif ($n < 3) {
            $out = $n * 2;
        }
        switch ($n % 4) {
            case 0:
                $out += 10;
                break;
            case 1:
                $out += 20;
                break;
            default:
                $out -= 1;
        }
        while ($out > 30) {
            $out -= 5;
        }
        for ($i = 0; $i < $n; $i += 1) {
            if ($i % 2 === 0) {
                $out += $i;
            }
        }
        if ($n > 50 && $out < 100) {
            $out += 3;
        }
        return $n > 100 ? $out * 2 : $out;
    }
}
