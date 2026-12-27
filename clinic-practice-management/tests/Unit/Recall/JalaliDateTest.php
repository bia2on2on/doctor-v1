<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit\Recall;

use ClinicCore\Domain\Recall\JalaliDate;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Jalali date maths for the return reminder (CPMS-20261224-052, box CHECKS:
 * "date math (month ends, Esfand)").
 *
 * Pure arithmetic — no database, no WordPress, no network.
 */
final class JalaliDateTest extends TestCase
{
    public function test_known_new_year_dates_convert_both_ways(): void
    {
        // 1 Farvardin 1403 = 20 March 2024; 1 Farvardin 1404 = 21 March 2025.
        $this->assertSame( '2024-03-20', JalaliDate::parse( '1403/01/01' )->to_gregorian()->format( 'Y-m-d' ) );
        $this->assertSame( '2025-03-21', JalaliDate::parse( '1404/01/01' )->to_gregorian()->format( 'Y-m-d' ) );

        $this->assertSame( '1403/01/01', JalaliDate::from_gregorian( new \DateTimeImmutable( '2024-03-20', new \DateTimeZone( 'UTC' ) ) )->format() );
        $this->assertSame( '1404/01/01', JalaliDate::from_gregorian( new \DateTimeImmutable( '2025-03-21', new \DateTimeZone( 'UTC' ) ) )->format() );
    }

    public function test_round_trip_holds_across_a_whole_year(): void
    {
        $start = new \DateTimeImmutable( '2024-03-20', new \DateTimeZone( 'UTC' ) );
        for ( $i = 0; $i < 400; $i++ ) {
            $day     = $start->modify( '+' . $i . ' days' );
            $jalali  = JalaliDate::from_gregorian( $day );
            $back    = $jalali->to_gregorian();
            $this->assertSame( $day->format( 'Y-m-d' ), $back->format( 'Y-m-d' ), 'round trip failed at ' . $day->format( 'Y-m-d' ) );
        }
    }

    public function test_six_first_months_have_thirty_one_days(): void
    {
        for ( $month = 1; $month <= 6; $month++ ) {
            $this->assertSame( 31, JalaliDate::days_in_month( 1404, $month ), 'month ' . $month );
        }
    }

    public function test_months_seven_to_eleven_have_thirty_days(): void
    {
        for ( $month = 7; $month <= 11; $month++ ) {
            $this->assertSame( 30, JalaliDate::days_in_month( 1404, $month ), 'month ' . $month );
        }
    }

    public function test_esfand_has_twenty_nine_days_in_a_common_year(): void
    {
        $this->assertFalse( JalaliDate::is_leap_year( 1404 ) );
        $this->assertSame( 29, JalaliDate::days_in_month( 1404, 12 ) );

        $this->expectException( InvalidArgumentException::class );
        new JalaliDate( 1404, 12, 30 );
    }

    public function test_esfand_has_thirty_days_in_a_leap_year(): void
    {
        // 1403 is a Jalali leap year: Esfand 1403 has 30 days and 1403/12/30
        // is the day before 1 Farvardin 1404 (21 March 2025).
        $this->assertTrue( JalaliDate::is_leap_year( 1403 ) );
        $this->assertSame( 30, JalaliDate::days_in_month( 1403, 12 ) );

        $last = new JalaliDate( 1403, 12, 30 );
        $this->assertSame( '2025-03-20', $last->to_gregorian()->format( 'Y-m-d' ) );
        $this->assertSame( '2025-03-21', $last->add_days( 1 )->to_gregorian()->format( 'Y-m-d' ) );
        $this->assertSame( '1404/01/01', $last->add_days( 1 )->format() );
    }

    public function test_adding_a_month_clamps_at_the_end_of_a_thirty_day_month(): void
    {
        // Shahrivar has 31 days, Mehr has 30: 1404/06/31 + 1 month = 1404/07/30.
        $this->assertSame( '1404/07/30', JalaliDate::parse( '1404/06/31' )->add_months( 1 )->format() );
    }

    public function test_adding_a_month_clamps_at_the_end_of_esfand_in_a_common_year(): void
    {
        // 1404/11/30 + 1 month would be 1404/12/30, but Esfand 1404 has 29 days.
        $this->assertSame( '1404/12/29', JalaliDate::parse( '1404/11/30' )->add_months( 1 )->format() );
    }

    public function test_adding_a_month_into_a_leap_esfand_keeps_day_thirty(): void
    {
        $this->assertSame( '1403/12/30', JalaliDate::parse( '1403/11/30' )->add_months( 1 )->format() );
    }

    public function test_adding_a_month_rolls_the_year_over_at_esfand(): void
    {
        $this->assertSame( '1405/01/01', JalaliDate::parse( '1404/12/01' )->add_months( 1 )->format() );
        $this->assertSame( '1405/06/15', JalaliDate::parse( '1404/12/15' )->add_months( 6 )->format() );
    }

    public function test_adding_three_and_six_months_crosses_the_year_boundary(): void
    {
        $this->assertSame( '1405/02/10', JalaliDate::parse( '1404/11/10' )->add_months( 3 )->format() );
        $this->assertSame( '1405/05/10', JalaliDate::parse( '1404/11/10' )->add_months( 6 )->format() );
    }

    public function test_weeks_are_seven_days_each(): void
    {
        $this->assertSame( '1404/07/08', JalaliDate::parse( '1404/07/01' )->add_weeks( 1 )->format() );
        $this->assertSame( '1404/07/15', JalaliDate::parse( '1404/07/01' )->add_weeks( 2 )->format() );
    }

    public function test_weeks_cross_a_month_end_correctly(): void
    {
        // Shahrivar has 31 days: 1404/06/28 + 3 days is 1404/06/31, so + 7 days is
        // 1404/07/04 in Mehr, not 1404/07/05.
        $this->assertSame( '1404/07/04', JalaliDate::parse( '1404/06/28' )->add_weeks( 1 )->format() );
        $this->assertSame( '1404/06/31', JalaliDate::parse( '1404/06/28' )->add_days( 3 )->format() );
    }

    public function test_persian_and_arabic_digits_are_accepted_on_input(): void
    {
        $this->assertSame( '1404/07/01', JalaliDate::parse( '۱۴۰۴/۰۷/۰۱' )->format() );
        $this->assertSame( '1404/07/01', JalaliDate::parse( '١٤٠٤/٠٧/٠١' )->format() );
        $this->assertSame( '1404/07/01', JalaliDate::parse( '1404-7-1' )->format() );
    }

    public function test_persian_digits_are_produced_for_the_screen(): void
    {
        $this->assertSame( '۱۴۰۴/۰۷/۰۱', JalaliDate::parse( '1404/07/01' )->format_fa() );
    }

    public function test_an_invalid_date_is_refused_with_a_persian_message(): void
    {
        $this->expectException( InvalidArgumentException::class );
        $this->expectExceptionMessage( 'تاریخ شمسی معتبر نیست' );
        JalaliDate::parse( 'not-a-date' );
    }

    public function test_a_thirty_first_of_mehr_is_refused(): void
    {
        $this->expectException( InvalidArgumentException::class );
        new JalaliDate( 1404, 7, 31 );
    }
}
