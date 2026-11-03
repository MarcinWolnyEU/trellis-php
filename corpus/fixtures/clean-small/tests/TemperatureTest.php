<?php

declare(strict_types=1);

namespace Corpus\CleanSmall\Tests;

use Corpus\CleanSmall\Temperature;
use PHPUnit\Framework\TestCase;

final class TemperatureTest extends TestCase
{
    public function testBoilingPointInFahrenheit(): void
    {
        self::assertSame(212.0, Temperature::celsiusToFahrenheit(100));
    }
}
