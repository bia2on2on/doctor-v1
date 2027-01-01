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
    /**
     * فهرست نام‌های Option که کدِ production می‌نویسد — منبع: grepِ
     * add_option/update_option در src/ (کلاس‌های همسایه، فقط خوانده‌شده).
     * حذف در حالت کامل فقط از این فهرست (و جدول‌های زیر) انجام می‌شود؛
     * حذف دسته‌جمعی با پیشوند `cpms_` حذف شده است.
     *
     * @var list<string>
     */
    public const KNOWN_OPTION_NAMES = [
        'cpms_notif_archive_days',
        'cpms_retention_oplog_days',
        'cpms_backup_enabled',
        'cpms_backup_interval_hours',
        'cpms_backup_keep_count',
        'cpms_backup_storage_path',
        'cpms_backup_last_run_at',
        'cpms_jobs_last_tick_at',
        'cpms_role_caps_override',
        'cpms_otp_pepper',
        'cpms_nid_hmac_key',
        'cpms_private_storage_state',
        'cpms_private_storage_migrated',
    ];

    /**
     * Optionهای صریحِ فقط-حالتِ «حذف کامل» که در KNOWN_OPTION_NAMES نیستند —
     * حذف فقط با نامِ دقیق (delete_option)، بدون الگو/LIKE. منبع هر نام
     * (فقط خوانده‌شده):
     *  - cpms_restore_barrier: RestoreBarrierStore.php:12 (OPTION)؛ این نام با
     *    SQL مستقیم نوشته می‌شود (:45/:72) و از قلمرو grepِ add_option/update_option
     *    بیرون است.
     *  - cpms_nid_hmac_key_previous: PatientNidHmac.php:24 (OPTION_PREVIOUS_KEY)
     *    — همپوشانیِ چرخشِ کلیدِ NID؛ خواندن در :216.
     *  - cpms_schema_version: نامِ قدیمی؛ uninstall.php پیش از PR #49 (commit
     *    f67cfb5c، خط 20) همین نام را حذف می‌کرد.
     * ردیف‌های Option صفحه‌های پورتال اینجا تکرار نشده‌اند: Executor از کلیدهای
     * page_options (پیش‌فرض، PAGE_OPTIONS بالا) می‌خواند. cpms_delete_mode عمداً
     * در این فهرست نیست — این Option خودِ انتخاب‌کنندهٔ حالت است و گام پایانیِ
     * جداگانهٔ execute_full آن را پس از بازبینی دوبارهٔ حالت و بقیهٔ گام‌ها
     * حذف می‌کند تا نصب دوباره، حالتِ «حذف کامل»ِ ذخیره‌شده را به‌ارث نیاورد.
     *
     * @var list<string>
     */
    public const FULL_MODE_OPTION_NAMES = [
        'cpms_restore_barrier',
        'cpms_nid_hmac_key_previous',
        'cpms_schema_version',
    ];

    /**
     * پسوند نقش‌های سفارشی که plugin_role_definitions ثبت می‌کند (خوانده‌شده از
     * src/Auth/CustomRolePolicy.php و جدول cpms_custom_role_defs؛ Migrationها
     * فقط خوانده می‌شوند).
     */
    public const CUSTOM_ROLE_KEY_PREFIX = 'cpms_custom_';

    /**
     * فهرست جدول‌های خودِ افزونه — نام فیزیکی `{wp_prefix}cpms_{suffix}`؛
     * منبع: src/Migrations/*.php (تنها جایی که در کد CREATE TABLE دارد؛
     * فقط خوانده‌شده). حذفِ حالت کامل فقط نام‌های این فهرست + جدولِ موجود.
     *
     * @var list<string>
     */
    public const KNOWN_TABLE_SUFFIXES = [
        'cpms_appointments', 'cpms_audit_logs', 'cpms_audit_seq', 'cpms_building_finance_consents', 'cpms_building_staff_requests', 'cpms_building_totals_grants', 'cpms_clinic_holidays', 'cpms_clinic_memberships', 'cpms_clinical_note_versions', 'cpms_clinical_notes',
        'cpms_clinician_locations', 'cpms_clinicians', 'cpms_clinics', 'cpms_custom_role_capabilities', 'cpms_custom_role_defs', 'cpms_doctor_consultation_fees',
        'cpms_drug_reference', 'cpms_follow_ups', 'cpms_handwriting_documents', 'cpms_handwriting_page_versions', 'cpms_handwriting_pages', 'cpms_idempotency_keys',
        'cpms_invoice_items', 'cpms_invoices', 'cpms_jobs', 'cpms_license_install', 'cpms_license_state', 'cpms_locations', 'cpms_manager_requests',
        'cpms_medical_attachments', 'cpms_membership_capabilities', 'cpms_membership_locations', 'cpms_message_participants', 'cpms_message_threads', 'cpms_messages',
        'cpms_notifications', 'cpms_ocr_jobs', 'cpms_operational_logs', 'cpms_organization_membership_capabilities', 'cpms_organization_memberships', 'cpms_organizations',
        'cpms_otp_tokens', 'cpms_patient_identities', 'cpms_patient_identity_links', 'cpms_patient_logins', 'cpms_patient_merges', 'cpms_patient_user_links',
        'cpms_patients', 'cpms_payment_adjustments', 'cpms_payments', 'cpms_refunds', 'cpms_prescription_items', 'cpms_prescriptions', 'cpms_rate_limits',
        'cpms_recalls', 'cpms_recommendations', 'cpms_schedule', 'cpms_schedule_exceptions', 'cpms_schedule_slots', 'cpms_schema_migrations', 'cpms_services',
        'cpms_settings', 'cpms_slot_holds', 'cpms_sms_messages', 'cpms_visit_charge_items', 'cpms_visit_consultation_fees', 'cpms_visit_fee_snapshot_failures',
        'cpms_visit_status_history', 'cpms_visits',
    ];
    /**
     * پیشوندِ Optionِ طرحِ تأسیسات — همان ثابتِ FacilitySetupService::OPTION_PREFIX
     * (خط 64) که در :1792 با organization_id ساخته می‌شود، یعنی
     * cpms_facility_setup_plan_{org}. این نام به option_prefixِ
     * پیکربندی‌پذیر وابسته نیست.
     */
    public const FACILITY_SETUP_PLAN_OPTION_PREFIX = 'cpms_facility_setup_plan_';

    /**
     * الگوی نام Option برای حذف: یکی از KNOWN_OPTION_NAMES یا
     * FACILITY_SETUP_PLAN_OPTION_PREFIX به‌اضافهٔ organization_id. نام‌های
     * دیگر حذف نمی‌شوند (B12: حذف دسته‌جمعیِ `cpms_` ممنوع).
     *
     * @param string $name نام Option.
     */
    public static function is_owned_option_name( string $name ): bool {
        return in_array( $name, self::KNOWN_OPTION_NAMES, true )
            || str_starts_with( $name, self::FACILITY_SETUP_PLAN_OPTION_PREFIX );
    }
}
