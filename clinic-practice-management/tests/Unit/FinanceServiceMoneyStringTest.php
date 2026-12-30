<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Finance\FinanceService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * CPMS-20261224-164 — FinanceService::toMinor string handling: stored
 * DECIMAL(12,2) values (two fraction digits) keep parsing; user-typed
 * three-digit fractions refuse.
 */
final class FinanceServiceMoneyStringTest extends TestCase
{
    public function testStoredScaleTwoStringsKeepParsing(): void
    {
        self::assertSame(300000, $this->to_minor('300000.00'));
        self::assertSame(300, $this->to_minor('300.00'));
        self::assertSame(300, $this->to_minor('300.0'));
        self::assertSame(0, $this->to_minor('0.00'));
    }

    public function testThreeDigitFractionUserStringsRefuse(): void
    {
        foreach (['300.000', '300.0000', '1.250.000', '۳۰۰٫۰۰۰', '300٫000'] as $value) {
            self::assertNull($this->to_minor($value), $value);
        }
    }

    public function testRestRoundTripScalarsKeepParsing(): void
    {
        self::assertSame(300000, $this->to_minor(300000));
        self::assertSame(300, $this->to_minor(300.0));
        self::assertSame(300000, $this->to_minor('300,000'));
        self::assertNull($this->to_minor('1,5'));
    }

    private function to_minor(mixed $value): ?int
    {
        $service = (new ReflectionClass(FinanceService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(FinanceService::class, 'toMinor');
        $method->setAccessible(true);
        $result = $method->invoke($service, $value);
        self::assertTrue(null === $result || is_int($result));

        return is_int($result) ? $result : null;
    }
}
