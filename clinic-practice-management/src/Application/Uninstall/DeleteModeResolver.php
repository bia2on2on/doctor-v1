<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — D1 mode resolution (pure, no I/O).
 *
 * دو حالت حذف (تصمیم مالک):
 *  - `keep` («حذف موقت»، پیش‌فرض): فقط اقلام موقت (Transientها، WP-Cron، مقدار armed).
 *  - `full` («حذف کامل»): اجرای گام‌های پاک‌سازی افزونه.
 *
 * ترتیب تصمیم:
 *  ۱. مقدار armedِ منقضی‌نشده (`cpms_delete_mode_armed`) — لایهٔ راحتیِ دیالوگ.
 *  ۲. تنظیم ماندگار (`cpms_delete_mode`) — مرجع اصلی.
 *  ۳. در غیر این صورت `keep`.
 *
 * فقط رشتهٔ دقیق `full` حالت کامل است؛ هر چیز دیگر (غایب/خراب/قدیمی) `keep`.
 * پرچم قدیمی `cpms_wipe_on_uninstall` هیچ اختیاری برای حذف نمی‌دهد (فقط نامش
 * این‌جا نگه داشته شده تا حذفِ خودکارِ آن در حالت keep مستند باشد).
 *
 * Multisite: بدون کار چندسایتی در این PR، همیشه `keep` (تصمیم صریح و مستند).
 */
final class DeleteModeResolver {
    public const MODE_KEEP = 'keep';
    public const MODE_FULL = 'full';

    /** عمر مقدار armed — ۱۵ دقیقه (ثابت تصمیم مالک). */
    public const ARMED_TTL_SECONDS = 900;

    public const OPTION_SETTING = 'cpms_delete_mode';
    public const OPTION_ARMED   = 'cpms_delete_mode_armed';

    /** پرچم قدیمی؛ دیگر مجوز هیچ حذفی نیست. */
    public const LEGACY_WIPE_OPTION = 'cpms_wipe_on_uninstall';

    /**
     * فقط رشتهٔ دقیق `full` حالت کامل است.
     */
    public static function normalize_setting( mixed $value ): string {
        return $value === self::MODE_FULL ? self::MODE_FULL : self::MODE_KEEP;
    }

    /**
     * @param mixed $armed   مقدار خام Option `cpms_delete_mode_armed`.
     * @param mixed $setting مقدار خام Option `cpms_delete_mode`.
     */
    public static function resolve( mixed $armed, mixed $setting, int $now, bool $multisite ): string {
        if ( $multisite ) {
            return self::MODE_KEEP;
        }

        $armed_mode = self::armed_mode( $armed, $now );
        if ( $armed_mode !== null ) {
            return $armed_mode;
        }

        return self::normalize_setting( $setting );
    }

    /**
     * مقدار armed فقط وقتی معتبر است که مود شناخته‌شده و `expires_at` در آیندهٔ
     * زمانِ صریحِ داده‌شده باشد.
     *
     * @param mixed $armed
     */
    private static function armed_mode( mixed $armed, int $now ): ?string {
        if ( ! is_array( $armed ) ) {
            return null;
        }

        $mode    = $armed['mode'] ?? null;
        $expires = $armed['expires_at'] ?? null;

        if ( ! is_string( $mode ) || ! is_numeric( $expires ) ) {
            return null;
        }

        if ( (int) $expires <= $now ) {
            return null;
        }

        if ( $mode === self::MODE_FULL ) {
            return self::MODE_FULL;
        }

        if ( $mode === self::MODE_KEEP ) {
            return self::MODE_KEEP;
        }

        return null;
    }

    /**
     * ساخت مقدار ذخیره‌شدنی برای Option armed.
     *
     * @return array{mode:string, expires_at:int, user_id:int}
     */
    public static function arm_value( string $mode, int $user_id, int $now ): array {
        return [
            'mode'       => self::normalize_setting( $mode ),
            'expires_at' => $now + self::ARMED_TTL_SECONDS,
            'user_id'    => $user_id,
        ];
    }
}
