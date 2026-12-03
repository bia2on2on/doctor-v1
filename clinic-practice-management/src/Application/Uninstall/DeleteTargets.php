<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — فهرست‌های «چه چیزی ساختهٔ افزونه است».
 *
 * همهٔ الگوها این‌جا متمرکزند تا اجراکننده (Executor) و تست‌ها یک منبع داشته
 * باشند. اسلاگ‌ها و نام Optionهای صفحه‌های پورتال از ثابت‌های عمومیِ خودِ
 * Shellها گرفته شده‌اند (خوانده‌شده، کپی‌شده) تا uninstall بدون بوت‌استرپِ
 * افزونه به آن‌ها وابسته نباشد.
 */
final class DeleteTargets {
    public const OPTION_PREFIX    = 'cpms_';
    public const CRON_HOOK_PREFIX = 'cpms_';

    /** الگوی نامِ کاربرِ ساختهٔ افزونه: `cpms_p_` + ۱۶ نویسهٔ hex. */
    public const PATIENT_LOGIN_PATTERN = '/^cpms_p_[0-9a-f]{16}$/';

    public const PATIENT_EMAIL_SUFFIX = '@patient.cpms.invalid';

    /**
     * متای پستی که پوسته‌های پورتال فقط وقتی خودشان صفحه را می‌سازند می‌نویسند
     * (مقدار '1'، از طریق meta_input). حذف در حالت کامل فقط صفحه‌ای را برمی‌دارد
     * که این نشان را داشته باشد و شناسه‌اش در Option صفحه ثبت شده باشد.
     * پوسته‌ها رشتهٔ ثابت را می‌نویسند (بدون وابستگی بارگذاری کلاس)؛ این ثابت
     * منبع اجراکننده و تست‌هاست.
     */
    public const PAGE_CREATED_META = 'cpms_created_page';

    /**
     * Option صفحهٔ پورتال => اسلاگ همان صفحه.
     *
     * منبع: PatientPortalShell::PAGE_OPTION/PAGE_SLUG، StaffPortalShell،
     * ManagementPortalShell و DoctorPortalShell (ثابت‌های عمومی).
     *
     * @var array<string, string>
     */
    public const PAGE_OPTIONS = [
        'cpms_patient_portal_page_id'    => 'cpms-patient-portal',
        'cpms_staff_portal_page_id'      => 'cpms-staff-portal',
        'cpms_management_portal_page_id' => 'cpms-management-portal',
        'cpms_doctor_portal_page_id'     => 'cpms-doctor-portal',
    ];

    /**
     * الگوی LIKE برای جدول‌های دقیقِ افزونه — زیرخط باید escape شود (PR #34).
     *
     * @param callable(string):string $escape_like
     */
    public static function table_like_pattern( string $physical_prefix, callable $escape_like ): string {
        return $escape_like( $physical_prefix ) . '%';
    }

    /**
     * الگوی LIKE برای Optionهای افزونه.
     *
     * @param callable(string):string $escape_like
     */
    public static function option_like_pattern( callable $escape_like, string $option_prefix = self::OPTION_PREFIX ): string {
        return $escape_like( $option_prefix ) . '%';
    }

    /**
     * الگوهای LIKE برای Transientهای افزونه (خودِ ردیف و ردیف timeout).
     *
     * @param callable(string):string $escape_like
     *
     * @return list<string>
     */
    public static function transient_like_patterns( callable $escape_like, string $option_prefix = self::OPTION_PREFIX ): array {
        return [
            $escape_like( '_transient_' . $option_prefix ) . '%',
            $escape_like( '_transient_timeout_' . $option_prefix ) . '%',
        ];
    }

    /**
     * الگویِ نامزد برای «کاربرِ احتمالاً-ساختهٔ-افزونه»: نام کاربری با الگوی
     * `cpms_p_` و ایمیلِ همان نام روی دامنهٔ `.invalid`. F4: این الگو به‌تنهایی
     * منشأ (provenance) نیست و حذف را مجاز نمی‌کند؛ منشأ، ردیف پیوندِ ثبت‌شده
     * توسط خودِ افزونه است ({@see UninstallExecutor::user_has_recorded_provenance}).
     */
    public static function is_plugin_created_login( string $login, string $email ): bool {
        if ( preg_match( self::PATIENT_LOGIN_PATTERN, $login ) !== 1 ) {
            return false;
        }

        return $email === $login . self::PATIENT_EMAIL_SUFFIX;
    }

    /**
     * نامِ Optionهای هدف (خودِ cpms_*، Transientِ cpms_* و timeout آن).
     */
    public static function is_plugin_option_name( string $name, string $option_prefix = self::OPTION_PREFIX ): bool {
        if ( $option_prefix === '' ) {
            return false;
        }

        return str_starts_with( $name, $option_prefix )
            || str_starts_with( $name, '_transient_' . $option_prefix )
            || str_starts_with( $name, '_transient_timeout_' . $option_prefix );
    }
}
