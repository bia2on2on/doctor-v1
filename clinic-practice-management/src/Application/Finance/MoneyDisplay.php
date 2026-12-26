<?php

declare(strict_types=1);

namespace ClinicCore\Application\Finance;

/**
 * لایهٔ نمایشِ پول برای تنظیم «واحد نمایش» (067 — بستهٔ B).
 *
 * قرارداد: مبلغِ ذخیره‌شده و payloadهای REST همیشه ریال (IRR) می‌مانند؛
 * فقط صفحه‌ها و اسناد چاپی بر اساس `ui.currency` همان مطب نمایش می‌دهند.
 * ۱ تومان = ۱۰ ریال (تبدیلِ دَهدهیِ دقیق؛ بدونِ گِرد کردنِ زیان‌بار).
 *
 * این کلاس هیچ ورودی/خروجی دیتابیس ندارد؛ خواندنِ `ui.currency` با فراخواننده است.
 */
final class MoneyDisplay {
    public const UNIT_RIAL  = 'rial';
    public const UNIT_TOMAN = 'toman';

    /** هر تومان چند ریال؟ */
    public const RIAL_PER_TOMAN = 10;

    /** نرمال‌سازیِ مقدارِ خامِ Setting؛ هر مقدارِ ناشناخته به ریال برمی‌گردد. */
    public static function normalize_unit( mixed $raw ): string {
        return self::UNIT_TOMAN === (string) $raw ? self::UNIT_TOMAN : self::UNIT_RIAL;
    }

    /** برچسبِ فارسیِ واحد («ریال» / «تومان»). */
    public static function unit_label( string $unit ): string {
        return self::UNIT_TOMAN === self::normalize_unit( $unit ) ? 'تومان' : 'ریال';
    }

    /**
     * ریالِ ذخیره‌شده → مقدارِ قابل نمایش (تومان: تقسیم بر ۱۰، حداکثر یک رقمِ اعشار).
     */
    public static function to_display( int|float|string $rial_amount, string $unit ): int|float {
        $rial = (float) $rial_amount;
        if ( self::UNIT_TOMAN !== self::normalize_unit( $unit ) ) {
            return (int) round( $rial );
        }

        $toman = $rial / self::RIAL_PER_TOMAN;

        return (int) round( $toman * 10 ) / 10;
    }

    /**
     * مقدارِ تایپ‌شده در فرم (واحدِ نمایش) → ریالِ ذخیره‌شده (عدد صحیح).
     */
    public static function from_display( int|float|string $display_amount, string $unit ): int {
        $value = (float) $display_amount;
        if ( self::UNIT_TOMAN === self::normalize_unit( $unit ) ) {
            $value *= self::RIAL_PER_TOMAN;
        }

        return (int) round( $value );
    }
}
