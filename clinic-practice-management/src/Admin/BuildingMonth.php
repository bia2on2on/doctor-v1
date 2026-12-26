<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class BuildingMonth {
	private const MONTHS = array( 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند' );

	public static function period( string $value ): array {
		$value = str_replace( array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ), range( '0', '9' ), $value );
		if ( ! preg_match( '~^(1[34][0-9]{2})/(0[1-9]|1[0-2])$~D', $value, $parts ) ) {
			throw new InvalidArgumentException( 'ماه شمسی معتبر نیست.' );
		}
		$year  = (int) $parts[1];
		$month = (int) $parts[2];
		$start = static function ( int $y, int $m ): string {
			$date = vsprintf( '%04d-%02d-%02d', Jalali::toGregorian( $y, $m, 1 ) );
			return ( new DateTimeImmutable( $date . ' 00:00:00', new DateTimeZone( 'Asia/Tehran' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		};
		return array( $start( $year, $month ), $start( $year + (int) ( 12 === $month ), 12 === $month ? 1 : $month + 1 ), self::MONTHS[ $month - 1 ] . ' ' . PersianDigits::digits( $year ) );
	}

	public static function chooser(): void {
		$today                = new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Tehran' ) );
		list( $year, $month ) = Jalali::toJalali( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), (int) $today->format( 'j' ) );
		echo '<label>سال شمسی <input name="year" size="5" maxlength="4" required value="' . esc_attr( PersianDigits::digits( $year ) ) . '"></label> <label>ماه شمسی <select name="month">';
		foreach ( self::MONTHS as $i => $name ) {
			echo '<option value="' . esc_attr( sprintf( '%02d', $i + 1 ) ) . '" ' . selected( $month, $i + 1, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></label> ';
	}
}
