<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Domain\Time\LocalFinanceDay;
use PHPUnit\Framework\TestCase;

/**
 * CPMS-20261224-215 F3 — controlled local-day conversions for finance dates.
 */
final class LocalFinanceDay215Test extends TestCase
{
    private const ZONE = 'Asia/Tehran';

    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone(self::ZONE);
    }

    public function testTehranLocalDayBoundsAreUtcOffsetByThreeHoursThirty(): void
    {
        $this->assertSame(
            ['2026-12-31 20:30:00.000', '2027-01-01 20:30:00.000'],
            LocalFinanceDay::utc_bounds('2027-01-01', $this->zone())
        );
    }

    public function testTehranEarlyHoursBelongToTheSameLocalDay(): void
    {
        $zone = $this->zone();
        $this->assertSame('2026-12-31', LocalFinanceDay::local_date('2026-12-31 20:29:59.999', $zone));
        $this->assertSame('2027-01-01', LocalFinanceDay::local_date('2026-12-31 20:30:00.000', $zone));
        $this->assertSame('2027-01-01', LocalFinanceDay::local_date('2027-01-01 00:00:00.000', $zone));
        $this->assertSame('2027-01-01', LocalFinanceDay::local_date('2027-01-01 00:00:00.001', $zone));
    }

    public function testTodayUsesControlledInstants(): void
    {
        $zone = $this->zone();
        $this->assertSame('2026-12-31', LocalFinanceDay::today($zone, 1798748999)); // 20:29:59 UTC
        $this->assertSame('2027-01-01', LocalFinanceDay::today($zone, 1798749000)); // 20:30 UTC
    }

    public function testZoneFallsBackForMissingOrInvalidIdentifier(): void
    {
        $this->assertSame('Asia/Tehran', LocalFinanceDay::zone('')->getName());
        $this->assertSame('Asia/Tehran', LocalFinanceDay::zone('Not/AZone')->getName());
        $this->assertSame('UTC', LocalFinanceDay::zone('UTC')->getName());
    }
}
