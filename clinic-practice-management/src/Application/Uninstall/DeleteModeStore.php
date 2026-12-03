<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — خواندن/نوشتن تنظیم حالت حذف.
 *
 * تنها جایی که این Option نوشته می‌شود؛ خودِ منطق تصمیم در
 * {@see DeleteModeResolver} خالص و بدون I/O است. انتخاب حالت فقط از صفحهٔ
 * تنظیمات انجام می‌شود (دیالوگ/AJAX arming حذف شده است).
 */
final class DeleteModeStore {
    public function setting(): string {
        return DeleteModeResolver::normalize_setting(
            get_option( DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP )
        );
    }

    /**
     * ذخیرهٔ تنظیم ماندگار (مرجع اصلی). مقدار ناشناخته به `keep` نرمال می‌شود.
     */
    public function save_setting( string $mode ): string {
        $normalized = DeleteModeResolver::normalize_setting( $mode );
        update_option( DeleteModeResolver::OPTION_SETTING, $normalized, false );

        return $normalized;
    }

    /**
     * حالت مؤثر برای اجرای حذف — با زمان و وضعیت multisite قابل تزریق.
     */
    public function resolve( int $now = 0, ?bool $multisite = null ): string {
        $is_multi = $multisite ?? ( function_exists( 'is_multisite' ) && is_multisite() );

        // `$now` فقط برای سازگاری امضا نگه داشته شده؛ لایهٔ armed منقضی‌شدنی
        // وجود ندارد و تصمیم به زمان وابسته نیست.
        return DeleteModeResolver::resolve(
            get_option( DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP ),
            $is_multi
        );
    }
}
