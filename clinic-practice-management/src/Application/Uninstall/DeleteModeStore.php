<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — خواندن/نوشتن تنظیم حالت حذف و مقدار armed.
 *
 * تنها جایی که این دو Option نوشته می‌شوند؛ خودِ منطق تصمیم در
 * {@see DeleteModeResolver} خالص و بدون I/O است.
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
     * @return array<string, mixed>|null
     */
    public function armed(): ?array {
        $raw = get_option( DeleteModeResolver::OPTION_ARMED, null );

        return is_array( $raw ) ? $raw : null;
    }

    /**
     * @return array{mode:string, expires_at:int, user_id:int}
     */
    public function arm( string $mode, int $user_id, int $now ): array {
        $value = DeleteModeResolver::arm_value( $mode, $user_id, $now );
        update_option( DeleteModeResolver::OPTION_ARMED, $value, false );

        return $value;
    }

    public function clear_armed(): void {
        delete_option( DeleteModeResolver::OPTION_ARMED );
    }

    /**
     * حالت مؤثر برای اجرای حذف — با زمان و وضعیت multisite قابل تزریق.
     */
    public function resolve( int $now = 0, ?bool $multisite = null ): string {
        $moment   = $now > 0 ? $now : time();
        $is_multi = $multisite ?? ( function_exists( 'is_multisite' ) && is_multisite() );

        return DeleteModeResolver::resolve(
            $this->armed(),
            get_option( DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP ),
            $moment,
            $is_multi
        );
    }
}
