<?php

declare(strict_types=1);

namespace ClinicCore\Domain\Recall;

use InvalidArgumentException;

/**
 * Jalali (Solar Hijri) date arithmetic for the return reminder.
 *
 * The clinic works in the Jalali calendar, so the recall presets ("1 week",
 * "1 month", "6 months") are added on the Jalali calendar, not by adding
 * Gregorian days. That is what makes "1 month from 31 Shahrivar" land at the
 * end of Mehr rather than in the following month, and what makes Esfand
 * (including a 30-day Esfand in a leap year) behave.
 *
 * The conversion itself is the standard integer algorithm (the same one PHP's
 * ext/calendar does not ship), so no extension beyond plain PHP is needed —
 * the box asks for "No sodium or special PHP extension".
 */
final class JalaliDate {

    public int $year;
    public int $month;
    public int $day;

    public function __construct( int $year, int $month, int $day ) {
        if ( $month < 1 || $month > 12 ) {
            throw new InvalidArgumentException( 'Jalali month out of range' );
        }
        $max = self::days_in_month( $year, $month );
        if ( $day < 1 || $day > $max ) {
            throw new InvalidArgumentException( 'Jalali day out of range' );
        }
        $this->year  = $year;
        $this->month = $month;
        $this->day   = $day;
    }

    public static function from_gregorian( \DateTimeImmutable $date ): self {
        $gy = (int) $date->format( 'Y' );
        $gm = (int) $date->format( 'n' );
        $gd = (int) $date->format( 'j' );

        [$jy, $jm, $jd] = self::gregorian_to_jalali( $gy, $gm, $gd );

        return new self( $jy, $jm, $jd );
    }

    public static function parse( string $jalali ): self {
        $jalali = self::to_latin_digits( trim( $jalali ) );
        if ( preg_match( '#^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$#', $jalali, $m ) !== 1 ) {
            throw new InvalidArgumentException( 'تاریخ شمسی معتبر نیست. نمونهٔ درست: ۱۴۰۵/۰۷/۰۱' );
        }

        return new self( (int) $m[1], (int) $m[2], (int) $m[3] );
    }

    public function to_gregorian(): \DateTimeImmutable {
        [$gy, $gm, $gd] = self::jalali_to_gregorian( $this->year, $this->month, $this->day );

        return new \DateTimeImmutable( sprintf( '%04d-%02d-%02d 00:00:00', $gy, $gm, $gd ), new \DateTimeZone( 'UTC' ) );
    }

    public function format(): string {
        return sprintf( '%04d/%02d/%02d', $this->year, $this->month, $this->day );
    }

    /** Persian digits, for the screen. */
    public function format_fa(): string {
        return self::to_persian_digits( $this->format() );
    }

    /**
     * Add Jalali months, clamping the day to the last day of the target month.
     *
     * "1 month from 31 Shahrivar" is 30 Mehr, because Mehr has 30 days; the day
     * is clamped rather than overflowing into the next month. That is the
     * behaviour the clinic expects and the one the tests pin.
     */
    public function add_months( int $months ): self {
        $total = ( $this->year * 12 ) + ( $this->month - 1 ) + $months;
        $year  = intdiv( $total, 12 );
        $month = $total % 12 + 1;
        $day   = min( $this->day, self::days_in_month( $year, $month ) );

        return new self( $year, $month, $day );
    }

    /** Weeks and days are plain day arithmetic on the Gregorian timeline. */
    public function add_days( int $days ): self {
        return self::from_gregorian( $this->to_gregorian()->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' ) );
    }

    public function add_weeks( int $weeks ): self {
        return $this->add_days( $weeks * 7 );
    }

    /**
     * 1 when the Jalali year is a leap year (Esfand has 30 days).
     *
     * Decided by measuring the year rather than by a modular rule: the year is
     * 366 days long exactly when the distance from 1 Farvardin of this year to
     * 1 Farvardin of the next is 366 days. That stays correct for the whole
     * range the integer conversion covers, without a lookup table and without
     * depending on where in the Gregorian year Esfand 30 happens to fall.
     */
    public static function is_leap_year( int $jy ): bool {
        $start = self::jalali_to_gregorian( $jy, 1, 1 );
        $next  = self::jalali_to_gregorian( $jy + 1, 1, 1 );

        $from = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $start[0], $start[1], $start[2] ), new \DateTimeZone( 'UTC' ) );
        $to   = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $next[0], $next[1], $next[2] ), new \DateTimeZone( 'UTC' ) );

        return (int) $from->diff( $to )->days === 366;
    }

    public static function days_in_month( int $jy, int $jm ): int {
        if ( $jm <= 6 ) {
            return 31;
        }
        if ( $jm <= 11 ) {
            return 30;
        }

        return self::is_leap_year( $jy ) ? 30 : 29;
    }

    public static function to_latin_digits( string $value ): string {
        $fa = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ];
        $ar = [ '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ];

        return str_replace( array_merge( $fa, $ar ), array_merge( range( '0', '9' ), range( '0', '9' ) ), $value );
    }

    public static function to_persian_digits( string $value ): string {
        return str_replace( range( '0', '9' ), [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ], $value );
    }

    /** @return array{0:int,1:int,2:int} */
    private static function gregorian_to_jalali( int $gy, int $gm, int $gd ): array {
        $g_d_m = [ 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 ];
        $jy    = $gy <= 1600 ? 0 : 979;
        $gy   -= $gy <= 1600 ? 621 : 1600;
        $gy2   = $gm > 2 ? $gy + 1 : $gy;
        $days  = ( 365 * $gy ) + intdiv( $gy2 + 3, 4 ) - intdiv( $gy2 + 99, 100 )
            + intdiv( $gy2 + 399, 400 ) - 80 + $gd + $g_d_m[ $gm - 1 ];
        $jy   += 33 * intdiv( $days, 12053 );
        $days %= 12053;
        $jy   += 4 * intdiv( $days, 1461 );
        $days %= 1461;
        if ( $days > 365 ) {
            $jy  += intdiv( $days - 1, 365 );
            $days = ( $days - 1 ) % 365; // phpcs:ignore Squiz.Operators.IncrementDecrementUsage.Found -- the modulo on the same statement is the point; a bare -- would change the arithmetic.
        }
        if ( $days < 186 ) {
            $jm = 1 + intdiv( $days, 31 );
            $jd = 1 + ( $days % 31 );
        } else {
            $jm = 7 + intdiv( $days - 186, 30 );
            $jd = 1 + ( ( $days - 186 ) % 30 );
        }

        return [ $jy, $jm, $jd ];
    }

    /** @return array{0:int,1:int,2:int} */
    private static function jalali_to_gregorian( int $jy, int $jm, int $jd ): array {
        $gy    = $jy <= 979 ? 621 : 1600;
        $jy   -= $jy <= 979 ? 0 : 979;
        $days  = ( 365 * $jy ) + intdiv( $jy, 33 ) * 8 + intdiv( ( $jy % 33 ) + 3, 4 )
            + 78 + $jd + ( $jm < 7 ? ( $jm - 1 ) * 31 : ( ( $jm - 7 ) * 30 ) + 186 );
        $gy   += 400 * intdiv( $days, 146097 );
        $days %= 146097;
        if ( $days > 36524 ) {
            ++$gy;
            $days -= 36524;
            $gy   += 4 * intdiv( $days, 1461 );
            $days %= 1461;
            if ( $days > 365 ) {
                --$days;
            }
        }
        $gy   += 4 * intdiv( $days, 1461 );
        $days %= 1461;
        if ( $days > 365 ) {
            $gy  += intdiv( $days - 1, 365 );
            $days = ( $days - 1 ) % 365; // phpcs:ignore Squiz.Operators.IncrementDecrementUsage.Found -- the modulo on the same statement is the point; a bare -- would change the arithmetic.
        }
        $gd     = $days + 1;
        $leap   = ( $gy % 4 === 0 && $gy % 100 !== 0 ) || ( $gy % 400 === 0 );
        $months = [ 0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
        $gm     = 0;
        while ( $gm < 13 && $gd > $months[ $gm ] ) {
            $gd -= $months[ $gm ];
            ++$gm;
        }

        return [ $gy, $gm, $gd ];
    }
}
