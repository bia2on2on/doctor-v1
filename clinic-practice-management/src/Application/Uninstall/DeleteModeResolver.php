<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — D1 mode resolution (pure, no I/O).
 *
 * دو حالت حذف (تصمیم مالک):
 *  - `keep` («حذف موقت»، پیش‌فرض): فقط اقلام موقت (Transientها و WP-Cron).
 *  - `full` («حذف کامل»): اجرای گام‌های پاک‌سازی افزونه.
 *
 * ترتیب تصمیم:
 *  ۱. تنظیم ماندگار (`cpms_delete_mode`) — مرجع اصلی و یگانه (فقط صفحهٔ تنظیمات).
 *  ۲. در غیر این صورت `keep`.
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

    public const OPTION_SETTING = 'cpms_delete_mode';

    /** پرچم قدیمی؛ دیگر مجوز هیچ حذفی نیست. */
    public const LEGACY_WIPE_OPTION = 'cpms_wipe_on_uninstall';

    /**
     * فقط رشتهٔ دقیق `full` حالت کامل است.
     */
    public static function normalize_setting( mixed $value ): string {
        return $value === self::MODE_FULL ? self::MODE_FULL : self::MODE_KEEP;
    }

    /**
     * @param mixed $setting مقدار خام Option `cpms_delete_mode`.
     */
    public static function resolve( mixed $setting, bool $multisite ): string {
        if ( $multisite ) {
            return self::MODE_KEEP;
        }

        return self::normalize_setting( $setting );
    }
}
