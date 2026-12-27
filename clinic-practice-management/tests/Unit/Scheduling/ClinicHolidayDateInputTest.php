<?php
declare( strict_types=1 );

namespace ClinicCore\Tests\Unit\Scheduling;

use ClinicCore\Application\Scheduling\ClinicHolidayCalendar;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * CPMS-20261224-059 (box F) — Jalali input for a holiday date.
 *
 * The box asks for Jalali dates entered on the screen, so this covers the parser
 * that turns what the reader typed into the Gregorian date the table stores:
 * Persian digits, Arabic-Indic digits, separators, and the month-end and Esfand
 * cases the box calls out.
 */
final class ClinicHolidayDateInputTest extends TestCase {

	/** A calendar instance whose database stays untouched by the parser. */
	private function calendar(): ClinicHolidayCalendar {
		$reflection = new \ReflectionClass( ClinicHolidayCalendar::class );

		return $reflection->newInstanceWithoutConstructor();
	}

	/**
	 * @dataProvider jalali_dates
	 */
	public function test_a_typed_jalali_date_becomes_the_stored_gregorian_date( string $typed, string $expected ): void {
		self::assertSame( $expected, $this->calendar()->to_gregorian( $typed ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function jalali_dates(): array {
		return [
			'latin digits'            => [ '1404/01/01', '2025-03-21' ],
			'persian digits'          => [ '۱۴۰۴/۰۱/۰۱', '2025-03-21' ],
			'arabic-indic digits'     => [ '١٤٠٤/٠١/٠١', '2025-03-21' ],
			'dash separator'          => [ '1404-01-01', '2025-03-21' ],
			'dot separator'           => [ '1404.01.01', '2025-03-21' ],
			'Persian digits and dash' => [ '۱۴۰۴-۰۱-۰۱', '2025-03-21' ],
			'with surrounding spaces' => [ '  1404/01/01  ', '2025-03-21' ],
			// Month ends: Shahrivar has 31 days, Mehr has 30.
			'last day of Shahrivar'   => [ '1404/06/31', '2025-09-22' ],
			'last day of Mehr'        => [ '1404/07/30', '2025-10-22' ],
			// Esfand in a common year (1404) has 29 days.
			'Esfand 29 in 1404'       => [ '1404/12/29', '2026-03-20' ],
			// Esfand in a leap year (1403) has 30 days.
			'Esfand 30 in 1403'       => [ '1403/12/30', '2025-03-20' ],
			// 1 Farvardin 1405 falls the day after Esfand 29, 1404.
			'1 Farvardin 1405'        => [ '1405/01/01', '2026-03-21' ],
		];
	}

	/**
	 * @dataProvider refused_dates
	 */
	public function test_an_impossible_jalali_date_is_refused_with_a_persian_message( string $typed, string $needle ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessageMatches( '/' . preg_quote( $needle, '/' ) . '/' );

		$this->calendar()->to_gregorian( $typed );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function refused_dates(): array {
		return [
			'empty'                    => [ '', 'تاریخ را به شکل' ],
			'not three parts'          => [ '1404/01', 'تاریخ را به شکل' ],
			'word instead of a date'   => [ 'فردا', 'تاریخ را به شکل' ],
			'month 13'                 => [ '1404/13/01', 'معتبر نیست' ],
			'month 0'                  => [ '1404/00/01', 'معتبر نیست' ],
			'day 32'                   => [ '1404/01/32', 'معتبر نیست' ],
			'Esfand 30 in common year' => [ '1404/12/30', 'معتبر نیست' ],
			'Mehr 31 does not exist'   => [ '1404/07/31', 'معتبر نیست' ],
		];
	}

	public function test_persian_and_arabic_indic_digits_are_folded_to_latin(): void {
		self::assertSame( '1404/01/01', ClinicHolidayCalendar::latin_digits( '۱۴۰۴/۰۱/۰۱' ) );
		self::assertSame( '1404/01/01', ClinicHolidayCalendar::latin_digits( '١٤٠٤/٠١/٠١' ) );
		self::assertSame( '1404/01/01', ClinicHolidayCalendar::latin_digits( '1404/01/01' ) );
		self::assertSame( 'abc', ClinicHolidayCalendar::latin_digits( 'abc' ) );
	}

	public function test_the_parser_round_trips_every_month_start_of_a_year(): void {
		// Each first-of-month in 1404 must parse and land in the right Gregorian month.
		$calendar = $this->calendar();
		$previous = '';
		for ( $month = 1; $month <= 12; $month++ ) {
			$gregorian = $calendar->to_gregorian( sprintf( '1404/%02d/01', $month ) );
			self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $gregorian );
			self::assertGreaterThan( $previous, $gregorian, 'month ' . $month . ' is after the one before it' );
			$previous = $gregorian;
		}
		self::assertSame( '2025-03-21', $calendar->to_gregorian( '1404/01/01' ) );
		self::assertSame( '2026-02-20', $calendar->to_gregorian( '1404/12/01' ) );
	}
}
