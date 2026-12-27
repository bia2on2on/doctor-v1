<?php

declare(strict_types=1);

namespace ClinicCore\Domain\Recall;

use InvalidArgumentException;

/**
 * The return choices the doctor and the secretary get (box B1).
 *
 * Six presets, plus a custom Jalali date. Each preset is resolved on the Jalali
 * calendar from the day the recall is recorded, which is what the clinic means
 * by "یک ماه دیگر".
 */
final class RecallPreset {

    public const WEEK_1  = 'w1';
    public const WEEK_2  = 'w2';
    public const MONTH_1 = 'm1';
    public const MONTH_3 = 'm3';
    public const MONTH_6 = 'm6';
    public const CUSTOM  = 'custom';

    public const WEEK_1_LABEL  = '۱ هفته دیگر';
    public const WEEK_2_LABEL  = '۲ هفته دیگر';
    public const MONTH_1_LABEL = '۱ ماه دیگر';
    public const MONTH_3_LABEL = '۳ ماه دیگر';
    public const MONTH_6_LABEL = '۶ ماه دیگر';
    public const CUSTOM_LABEL  = 'تاریخ دلخواه شمسی';

    public static function exists( string $key ): bool {
        return in_array( $key, self::keys(), true );
    }

    /** @return list<string> */
    public static function keys(): array {
        return [ self::WEEK_1, self::WEEK_2, self::MONTH_1, self::MONTH_3, self::MONTH_6, self::CUSTOM ];
    }

    /** @return array<string, string> */
    public static function labels(): array {
        return [
            self::WEEK_1  => self::WEEK_1_LABEL,
            self::WEEK_2  => self::WEEK_2_LABEL,
            self::MONTH_1 => self::MONTH_1_LABEL,
            self::MONTH_3 => self::MONTH_3_LABEL,
            self::MONTH_6 => self::MONTH_6_LABEL,
            self::CUSTOM  => self::CUSTOM_LABEL,
        ];
    }

    public static function label( string $key ): string {
        return self::labels()[ $key ] ?? self::CUSTOM_LABEL;
    }

    /**
     * Resolve a preset against the Jalali day the recall is being recorded.
     *
     * A custom choice must carry its own Jalali date; the preset itself carries no
     * resolve it, so it throws instead of guessing.
     */
    public static function resolve( string $key, JalaliDate $from, ?string $custom_jalali = null ): JalaliDate {
        switch ( $key ) {
            case self::WEEK_1:
                return $from->add_weeks( 1 );
            case self::WEEK_2:
                return $from->add_weeks( 2 );
            case self::MONTH_1:
                return $from->add_months( 1 );
            case self::MONTH_3:
                return $from->add_months( 3 );
            case self::MONTH_6:
                return $from->add_months( 6 );
            case self::CUSTOM:
                if ( $custom_jalali === null || trim( $custom_jalali ) === '' ) {
                    throw new InvalidArgumentException( 'برای تاریخ دلخواه، وارد کردن تاریخ شمسی لازم است.' );
                }

                return JalaliDate::parse( $custom_jalali );
        }

        throw new InvalidArgumentException( 'بازهٔ انتخاب‌شده معتبر نیست.' );
    }
}
