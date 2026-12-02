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
    public const OPTION_PREFIX = 'cpms_';
    public const CRON_HOOK_PREFIX = 'cpms_';

    /** الگوی نامِ کاربرِ ساختهٔ افزونه: `cpms_p_` + ۱۶ نویسهٔ hex. */
    public const PATIENT_LOGIN_PATTERN = '/^cpms_p_[0-9a-f]{16}$/';

    public const PATIENT_EMAIL_SUFFIX = '@patient.cpms.invalid';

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
     * @param callable(string):string $escapeLike
     */
    public static function tableLikePattern( string $physicalPrefix, callable $escapeLike ): string {
        return $escapeLike( $physicalPrefix ) . '%';
    }

    /**
     * الگوی LIKE برای Optionهای افزونه.
     *
     * @param callable(string):string $escapeLike
     */
    public static function optionLikePattern( callable $escapeLike, string $optionPrefix = self::OPTION_PREFIX ): string {
        return $escapeLike( $optionPrefix ) . '%';
    }

    /**
     * الگوهای LIKE برای Transientهای افزونه (خودِ ردیف و ردیف timeout).
     *
     * @param callable(string):string $escapeLike
     *
     * @return list<string>
     */
    public static function transientLikePatterns( callable $escapeLike, string $optionPrefix = self::OPTION_PREFIX ): array {
        return [
            $escapeLike( '_transient_' . $optionPrefix ) . '%',
            $escapeLike( '_transient_timeout_' . $optionPrefix ) . '%',
        ];
    }

    /**
     * نشانگر قابل‌اتکا برای «کاربرِ ساختهٔ افزونه»: نام کاربری با الگوی
     * `cpms_p_` و ایمیلِ همان نام روی دامنهٔ `.invalid`.
     */
    public static function isPluginCreatedLogin( string $login, string $email ): bool {
        if ( preg_match( self::PATIENT_LOGIN_PATTERN, $login ) !== 1 ) {
            return false;
        }

        return $email === $login . self::PATIENT_EMAIL_SUFFIX;
    }

    /**
     * نامِ Optionهای هدف (خودِ cpms_*، Transientِ cpms_* و timeout آن).
     */
    public static function isPluginOptionName( string $name, string $optionPrefix = self::OPTION_PREFIX ): bool {
        if ( $optionPrefix === '' ) {
            return false;
        }

        return str_starts_with( $name, $optionPrefix )
            || str_starts_with( $name, '_transient_' . $optionPrefix )
            || str_starts_with( $name, '_transient_timeout_' . $optionPrefix );
    }
}
