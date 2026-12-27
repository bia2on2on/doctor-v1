<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Application\Patients\PatientService;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Frontend\PatientOtpLogin;
use ClinicCore\Frontend\PatientPortalShell;
use ClinicCore\Frontend\PublicBookingShortcode;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;

/**
 * «نوبت‌های من» — محتوای پورتال بیمار (ADR-0030 / Part 1 + Phase 9 Slices 1–3).
 *
 * Phase 9 Slice 3: مقصد روزانهٔ بیمارِ خالص دیگر wp-admin نیست.
 * ارائهٔ مستقلِ frontend:
 *   `ClinicCore\Frontend\PatientPortalShell`
 *   (WordPress Page + template_include + standalone full-document template).
 *
 * این کلاس مالکِ **محتوای** پورتال می‌ماند (نوبت‌ها، لغو، اعلان‌ها، config/nonce)
 * و از قالبِ standalone یا (legacy) callback منوی wp-admin قابل فراخوانی است.
 *
 *  - فقط داده خودش (Ownership — listMine + cpms_patient_user_links؛ P-5).
 *  - فقط نقشِ بیمارِ خالص (multi-role پزشک/منشی مستثنی).
 *  - Admin Bar برای بیمارِ خالص مخفی؛ هر GET از wp-admin → frontend portal
 *    (از جمله legacy page=cpms-patient — بدون early-return داخل wp-admin).
 *  - POST/AJAX/REST/CLI دست‌نخورده.
 *
 * Phase 9 Slice 1 — لغو نوبت (B4) + Slice 2 — اعلان‌های داخلی (G6/R2b):
 *  بدون تغییر قرارداد محتوا؛ فقط محل ارائه به frontend shell منتقل شد.
 */
final class PatientPortalPage
{
    /** Legacy wp-admin menu slug (no longer the pure-patient home as of Slice 3). */
    private const PAGE_SLUG = 'cpms-patient';

    /** hook suffix صفحهٔ سطح-بالای `cpms-patient` (خروجی add_menu_page). */
    private const HOOK_SUFFIX = 'toplevel_page_cpms-patient';

    /** handle اسکریپتِ اختصاصیِ پورتال بیمار — جدا از `cpms-admin`. */
    private const JS_HANDLE = 'cpms-patient-portal';

    /** namespace REST موجود — همان B4. */
    private const REST_NAMESPACE = 'clinic/v1';

    /** الگوی مسیرِ B4 نسبت به ریشهٔ namespace؛ `{id}` سمت کلاینت جایگزین می‌شود. */
    private const CANCEL_PATH = '/appointments/{id}/cancel';

    /** نشانگرِ کنترلِ لغو (قرارداد UI/Test) — فقط روی ردیف‌های `confirmed`. */
    private const CANCEL_ACTION_ROLE = 'cancel-appointment';

    /** نشانگرِ کنترلِ جابه‌جایی نوبت (B5) — فقط روی ردیف‌های `confirmed`. */
    private const RESCHEDULE_ACTION_ROLE = 'reschedule-appointment';

    /** کلاسِ `<script type="application/json">` حاملِ پیکربندیِ امن. */
    private const CONFIG_CLASS = 'cpms-patient-portal__config';

    /** مسیرِ موجودِ R2b نسبت به ریشهٔ namespace؛ بدنهٔ `{"all":true}` همهٔ اعلان‌های خودِ کاربر را خوانده می‌کند. */
    private const NOTIFICATIONS_READ_PATH = '/notifications/read';

    /** سقفِ ثابتِ ردیف‌های اعلان در یک رندر (همان پیش‌فرضِ `limit` در G6) — کوئری همیشه bounded است. */
    private const NOTIFICATIONS_LIMIT = 50;

    /** نشانگرهای بخش اعلان‌ها (قرارداد UI/Test — Slice 2). */
    private const NOTIFICATIONS_SECTION_ROLE  = 'notifications-section';
    private const NOTIFICATIONS_BADGE_ROLE    = 'notifications-unread-badge';
    private const NOTIFICATIONS_MARK_ALL_ROLE = 'notifications-mark-all-read';
    private const NOTIFICATIONS_ERROR_ROLE    = 'notifications-error';
    private const NOTIFICATION_ROW_ROLE       = 'notification-row';

    public static function register(): void
    {
        // Frontend independent shell (Slice 3) — Page + template_include + standalone template.
        PatientPortalShell::register();

        add_filter('login_redirect', [self::class, 'redirectAfterLogin'], 20, 3);
        add_filter('show_admin_bar', [self::class, 'hideAdminBar'], 20);
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_init', [self::class, 'guardWpAdmin']);
        add_action( 'personal_options_update', [ self::class, 'guard_wp_admin_profile_hooks' ], 1 );
        add_action( 'edit_user_profile_update', [ self::class, 'guard_wp_admin_profile_hooks' ], 1 );
        add_filter( 'rest_pre_dispatch', [ self::class, 'guard_wp_users_rest' ], 10, 3 );
        add_action( 'admin_enqueue_scripts', [self::class, 'enqueue_assets'] );
    }

    // ================= Helpers =================

    /**
     * آیا کاربر «فقط بیمار» است؟ (نقش cpms_patient بدون نقش ستادی CPMS)
     */
    public static function isPatientOnly(int|\WP_User $user): bool
    {
        if (is_int($user)) {
            $user = get_userdata($user);
            if ($user === false) {
                return false;
            }
        }
        $roles = (array) ($user->roles ?? []);
        if ( ! in_array( RolesAndCapabilities::ROLE_PATIENT, $roles, true ) || count( $roles ) !== 1 ) {
            return false;
        }

        return ! in_array( RolesAndCapabilities::ROLE_DOCTOR, $roles, true )
            && ! in_array( RolesAndCapabilities::ROLE_SECRETARY, $roles, true )
            && ! in_array( RolesAndCapabilities::ROLE_ACCOUNTANT, $roles, true )
            && ! in_array( RolesAndCapabilities::ROLE_MANAGER, $roles, true )
            && ! user_can( $user, 'manage_options' )
            && ! self::holds_any_cpms_capability( $user )
            && ! App::patient_access()->is_scoped_staff_actor( (int) $user->ID );
    }

    /**
     * آیا کاربر دست‌کم یکی از قابلیت‌های بستهٔ CPMS (`ALL_CAPS` — بدون `read`) را دارد؟
     */
    private static function holds_any_cpms_capability( \WP_User $user ): bool {
        foreach ( RolesAndCapabilities::ALL_CAPS as $capability ) {
            if ( user_can( $user, $capability ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Production pure-patient destination — frontend Patient Portal URL
     * (never under /wp-admin/ as of Phase 9 Slice 3).
     *
     * Established public API name `pageUrl` (camelCase) is retained for
     * discovery / login_redirect callers; snake_case alias below.
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established public API `pageUrl` (Slice 0–3 contract).
    public static function pageUrl(): string {
        return self::page_url();
    }

    /** Snake_case alias of pageUrl() for WPCS-conformant call sites. */
    public static function page_url(): string {
        return PatientPortalShell::portal_url();
    }

    // ================= Hooks =================

    /**
     * بعد از Login موفق، بیمارِ خالص به پورتال frontend می‌رود (نه پیشخوان WP).
     */
    public static function redirectAfterLogin(string $redirectTo, string $requested, $user): string
    {
        if ($user instanceof \WP_User && self::isPatientOnly($user)) {
            return self::pageUrl();
        }

        return $redirectTo;
    }

    /**
     * نوار مدیریت وردپرس برای بیمارِ خالص نمایش داده نمی‌شود.
     */
    public static function hideAdminBar(bool $show): bool
    {
        if (is_user_logged_in() && self::isPatientOnly(wp_get_current_user())) {
            return false;
        }

        return $show;
    }

    /**
     * منوی legacy wp-admin — دیگر مقصد روزانه نیست؛ guard همهٔ GETها را به
     * frontend می‌فرستد. ثبت منو برای سازگاری/ردیابی باقی می‌ماند.
     */
    public static function menu(): void
    {
        if (!is_user_logged_in() || !self::isPatientOnly(wp_get_current_user())) {
            return;
        }
        add_menu_page(
            'نوبت‌های من',
            'نوبت‌های من',
            'read',
            self::PAGE_SLUG,
            [self::class, 'render'],
            'dashicons-calendar-alt',
            3
        );
    }

    /**
     * هر GET از wp-admin برای بیمارِ خالص → پورتال frontend
     * (شامل legacy page=cpms-patient — بدون early-return داخل wp-admin).
     * POST/AJAX/REST/CLI دست نمی‌خورند.
     */
    public static function guardWpAdmin(): void
    {
        if (wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST) || wp_doing_cron()) {
            return;
        }
        $raw_action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fail-closed deny on `admin_init` before WordPress core executes `authorize-application.php` (:16-38).
        if ( ( isset( $_GET['newuseremail'] ) || isset( $_GET['dismiss'] ) || 'authorize_application_password' === $raw_action ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fail-closed deny on `admin_init` before WordPress core executes `newuseremail` (:108-120), `dismiss` (:124-129), or `authorize-application.php` (:16-38) on any HTTP method.
            && is_user_logged_in()
            && 'NOT_PATIENT' !== App::patient_access()->patient_target_state( wp_get_current_user() ) ) {
            wp_die( esc_html( PatientAccess::PROOF_FAILED_MESSAGE ), '', [ 'response' => 403 ] );
        }
        $request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
        if ( 'GET' !== $request_method ) {
            return;
        }
        if ( ! is_user_logged_in() ) {
            return;
        }
        $current_user = wp_get_current_user();
        if ( 'NOT_PATIENT' === App::patient_access()->patient_target_state( $current_user ) ) {
            return;
        }
        if ( 1 !== count( (array) ( $current_user->roles ?? [] ) ) ) {
            return;
        }
        wp_safe_redirect(self::pageUrl());
        exit;
    }

    /**
     * Fail-closed guard against pure-patient mutation or enumeration on `/wp/v2/users*`.
     * Preserves read-only `GET /wp/v2/users/me` (`context=view`) for session proof checks.
     */
    public static function guard_wp_users_rest( mixed $result, \WP_REST_Server $server, \WP_REST_Request $request ): mixed {
        unset( $server );

        if ( null !== $result ) {
            return $result;
        }

        $route = (string) $request->get_route();
        if ( 1 !== preg_match( '#^/wp/v2/users(?:/|$)#i', $route ) ) {
            return $result;
        }

        if ( ! is_user_logged_in() || 'NOT_PATIENT' === App::patient_access()->patient_target_state( wp_get_current_user() ) ) {
            return $result;
        }

        $method      = strtoupper( (string) $request->get_method() );
        $raw_context = $request->get_param( 'context' );
        $safe_ctx    = null === $raw_context || ( is_string( $raw_context ) && 'edit' !== strtolower( trim( $raw_context ) ) );
        if ( '/wp/v2/users/me' === rtrim( strtolower( $route ), '/' ) && in_array( $method, [ 'GET', 'HEAD' ], true ) && $safe_ctx ) {
            return $result;
        }

        return new \WP_Error(
            PatientAccess::PROOF_FAILED_CODE,
            PatientAccess::PROOF_FAILED_MESSAGE,
            [ 'status' => 403 ]
        );
    }

    /**
     * Fail-closed block on wp-admin profile updates (`personal_options_update`, `edit_user_profile_update`) for patient targets.
     */
    public static function guard_wp_admin_profile_hooks(): void {
        if ( ! is_user_logged_in() || 'NOT_PATIENT' === App::patient_access()->patient_target_state( wp_get_current_user() ) ) {
            return;
        }

        wp_die( esc_html( PatientAccess::PROOF_FAILED_MESSAGE ), '', [ 'response' => 403 ] );
    }

    /**
     * اسکریپتِ لغو نوبت + دیالوگِ مشترکِ داخل‌صفحه — فقط روی همین صفحه و فقط
     * برای بیمارِ خالص.
     *
     * گیت دوگانه (hook suffix + نقش) یعنی هیچ صفحهٔ مدیریتی دیگری (و هیچ
     * کاربر ستادی‌ای) این فایل‌ها را بار نمی‌کند؛ `cpms-admin` (CpmsAssets) هم
     * دست‌نخورده می‌ماند. handle خودِ پورتال بدون وابستگی می‌ماند (fail-open
     * برای خودِ کنترل، fail-closed برای هر صفحهٔ دیگر — قرارداد موجود G3) و
     * دیالوگِ مشترک با همان handleهای CpmsAssets در <head> انکیو می‌شود تا
     * قبل از اسکریپتِ footerِ پورتال در دسترس باشد.
     */
    public static function enqueue_assets( string $hook_suffix ): void {
        if ( $hook_suffix !== self::HOOK_SUFFIX ) {
            return;
        }
        if ( ! is_user_logged_in() || ! self::isPatientOnly( wp_get_current_user() ) ) {
            return;
        }
        $base = \defined( 'CPMS_PLUGIN_URL' ) && CPMS_PLUGIN_URL !== '' ? rtrim( (string) CPMS_PLUGIN_URL, '/' ) : '';
        if ( $base === '' ) {
            return;
        }
        $version = \defined( 'CPMS_VERSION' ) ? CPMS_VERSION : 'dev';

        // Shared in-page dialog (PR #297 asset) — same handles/URLs as CpmsAssets,
        // so WP de-duplicates when both run on the same page.
        wp_enqueue_script(
            'cpms-ui-text',
            $base . '/assets/js/cpms-ui-text.js',
            [],
            $version,
            false
        );
        wp_enqueue_script(
            'cpms-dialog',
            $base . '/assets/js/cpms-dialog.js',
            [ 'cpms-ui-text' ],
            $version,
            false
        );

        wp_enqueue_script(
            self::JS_HANDLE,
            $base . '/assets/js/cpms-patient-portal.js',
            [],
            $version,
            true
        );
    }

    // ================= Render =================

    public static function render(): void
    {
        if (!is_user_logged_in() || !self::isPatientOnly(wp_get_current_user())) {
            RefusalNotice::die_with( 'patient_page_refused' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        if ( \ClinicCore\Bootstrap\RuntimeSchemaGate::is_blocked() ) {
            echo '<div class="notice notice-warning" data-role="cpms-runtime-unavailable"><p>'
                . esc_html( \ClinicCore\Bootstrap\RuntimeSchemaGate::NEUTRAL_MESSAGE )
                . '</p></div>';

            return;
        }

        $user_id = get_current_user_id();

        $today = gmdate('Y-m-d');

        $rows = App::bookingService()->listMine( $user_id, gmdate( 'Y-m-d', strtotime( '-365 days' ) ), gmdate( 'Y-m-d', strtotime( '+180 days' ) ) );

        $upcoming = [];

        $past = [];
        foreach ((is_array($rows) ? $rows : []) as $row) {
            if (
                (string) $row['date'] >= $today
                && in_array( (string) $row['status'], [ 'pending', 'confirmed' ], true )
            ) {
                $upcoming[] = $row;
            } else {
                $past[] = $row;
            }
        }
        // Package D — تصمیمِ مهلتِ لغو/جابه‌جایی برای ردیف‌های پیش‌رو، از همان
        // منبعِ سرور (BookingService → BookingWindow + تنظیمات Clinic/Location)؛
        // هیچ محاسبهٔ زمانی در این قالب تکرار نمی‌شود و سرور مرجع می‌ماند.
        $change_policy = self::change_policy_for( $upcoming );
        // شماره تماس «تماس با مطب»: پس از resolve شدن رکوردهای linkedِ کاربر
        // (پایین‌تر) از Clinic Profileِ رسمی (cpms_clinics.phone) خوانده می‌شود —
        // نه از کلید legacyِ نصب (`clinic.phone`).
        // اعلان‌های داخلیِ خودِ بیمار — همان G6 (NotificationService::inbox): گیرنده
        // سرور-side از پیوندِ Patientِ کاربرِ جاری حل می‌شود؛ سه کوئریِ bounded (پیوند،
        // فهرست با LIMIT، شمارِ خوانده‌نشده) و هیچ کوئریِ per-notification. بیمارِ
        // بدونِ پیوند در نصب چندکلینیکی ⇒ Scope مبهم ⇒ همان degrade (بخشِ خالی).
        try {
            $inbox = App::notificationService()->inbox( get_current_user_id(), false, self::NOTIFICATIONS_LIMIT );
        } catch ( ScopeRequiredException ) {
            $inbox = [
                'notifications' => [],
                'unread_count'  => 0,
            ];
        }
        $clinic_tz = self::clinic_timezone();

        // Phase 9 Slice 4: Profile data — single my-records fetch (P-5) per page render.
        $profile_records = [];

        $profile_initial = null;

        $login_mobile = '';

        try {
            $profile_records = App::patientService()->linked_records( $user_id );

            if ( ! is_array( $profile_records ) ) {
                $profile_records = [];
            }

            if ( count( $profile_records ) === 1 ) {
                $sole = $profile_records[0];

                $me_full = App::patientService()->me( $user_id, (int) $sole['link_id'] );

                if ( is_array( $me_full ) ) {
                    $me_whitelisted  = self::whitelist_me_for_client( $me_full );
                    $profile_initial = [
                        'record' => $sole,
                        'me'     => $me_whitelisted,
                    ];
                    $login_mobile    = (string) ( $me_full['mobile'] ?? '' );
                }
            } elseif ( count( $profile_records ) > 1 ) {
                try {
                    $me_any = App::patientService()->me( $user_id, (int) $profile_records[0]['link_id'] );

                    if ( is_array( $me_any ) ) {
                        $login_mobile = (string) ( $me_any['mobile'] ?? '' );
                    }
                } catch ( \Throwable $e ) {
                    $login_mobile = '';
                }
            }
        } catch ( \Throwable $e ) {
            $profile_records = [];

            $profile_initial = null;

            $login_mobile = '';
        }

        $enrollment_options = self::enrollment_options( $user_id );
        $booking_clinics    = self::booking_clinics( $user_id, $enrollment_options );
        $has_mobile_proof   = self::has_account_mobile_proof( $user_id );
        try {
            $reg_state = App::patient_access()->registration_completion_state( $user_id );
        } catch ( \Throwable ) {
            $reg_state = [
                'incomplete'      => false,
                'has_valid_proof' => false,
                'clinic_id'       => null,
                'mobile'          => null,
            ];
        }
        $reg_incomplete = (bool) ( $reg_state['incomplete'] ?? false );
        $link_clinics   = ( $has_mobile_proof && ! $reg_incomplete ) ? self::link_record_clinics() : [];

        // اصلاح بین‌فازی: «تماس با مطب» از Clinic Profileِ رسمی (cpms_clinics.phone)
        //ِ Clinicِ resolve‌شده از زمینهٔ قابل‌اعتمادِ پورتال (linked_recordsِ کاربر
        // جاری) خوانده می‌شود. رکوردهای معتبر باید دقیقاً یک Clinicِ متمایز را
        // شناسایی کنند؛ در غیر این صورت (۰ یا چند Clinicِ متمایز)، Clinicِ
        // یافت‌نشده، خطای Query یا phoneِ خالی ⇒ fail-closed و حذف امنِ خط تماس —
        // بدون fallback به کلید legacyِ نصب و بدون حدس‌زدن Clinic.
        $phone = self::contact_phone(
            $profile_records,
            static function ( int $clinic_id ): ?string {
                try {
                    $clinic = App::clinicRepository()->find( $clinic_id );
                } catch ( \Throwable $e ) {
                    return null;
                }
                if ( ! is_array( $clinic ) ) {
                    return null;
                }
                $phone = $clinic['phone'] ?? null;

                return is_string( $phone ) ? $phone : null;
            }
        );

        $html = '<div class="wrap cpms-patient-portal" dir="rtl" style="max-width:860px">';

        if ( $reg_incomplete ) {
            $html .= self::complete_registration_section( $reg_state );
        }
        $html .= self::dashboard_section( $upcoming, $past, $inbox, $reg_incomplete ? [] : $booking_clinics );
        if ( ! $reg_incomplete ) {
            $html .= self::link_record_section( $has_mobile_proof, $link_clinics, $profile_records );
            $html .= self::booking_section( $booking_clinics );
        } else {
            $html .= '<section id="booking"><h2>رزرو نوبت</h2><p>پیش از رزرو، <a href="#complete-registration">ثبت‌نام خود را کامل کنید</a>.</p></section>';
        }
        $html .= '<section class="cpms-pp-section" data-role="appointments-section" id="appointments" aria-labelledby="cpms-pp-appointments-heading">';
        $html .= '<h2 id="cpms-pp-appointments-heading">نوبت‌های من</h2>';
        $html .= '<p class="description">سلام! نوبت‌های ثبت‌شده شما در این صفحه است. تغییرات نوبت با پیامک هم اطلاع داده می‌شود.</p>';
        $html .= '<h2>نوبت‌های پیش‌رو</h2>';
        $html .= '<p class="description">نوبت‌های تأییدشده را می‌توانید تا پیش از مهلتِ تعیین‌شدهٔ مطب همین‌جا جابه‌جا یا لغو کنید.</p>';
        $html .= self::table( $upcoming, 'نوبت پیش‌رویی ندارید.', true, $change_policy );
        $html .= '<div class="notice notice-error inline cpms-patient-portal__error" role="alert" data-role="cancel-error" hidden><p></p></div>';
        $html .= self::reschedule_panel();
        $html .= self::notifications_section( $inbox, $clinic_tz );
        $html .= '<h2>تاریخچه</h2>';
        $html .= self::table( $past, 'تاریخچه‌ای ثبت نشده است.', false );
        $html .= '<div class="card" style="max-width:840px;padding:8px 16px;margin-top:16px"><p>برای تغییر یا لغو نوبت‌هایی که دکمهٔ مربوط را ندارند، با مطب در تماس باشید';

        if ( $phone !== '' ) {
            $html .= ' (تلفن: <b dir="ltr">' . esc_html( $phone ) . '</b>)';
        }

        $html .= '. برای رزرو تازه از <a href="#booking">بخش رزرو نوبت</a> همین پورتال استفاده کنید.</p></div>';
        $html .= '</section>';
        $html .= self::enrollment_section( $enrollment_options );
        $html .= self::profile_section( $profile_records, $profile_initial, $login_mobile );
        $html .= self::visits_section( $profile_records, $user_id );
        $html .= self::prescriptions_section( $profile_records, $user_id );
        $html .= self::files_section( $profile_records, $user_id );
        $html .= self::config_script( $profile_records, $profile_initial, $reg_state );
        $html .= '</div>';

        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup از پیش escape شده
    }


    /** Read-only Visits. Only a sole eligible record is resolved during rendering. */
    private static function visits_section( array $records, int $user_id ): string {
        $html  = '<section class="cpms-pp-section" id="visits" data-role="visits-section" aria-labelledby="cpms-visits-heading">';
        $html .= '<h1 id="cpms-visits-heading">' . esc_html__( 'ویزیت‌های من', 'cpms' ) . '</h1>';
        $html .= '<p data-role="visits-empty-state"' . ( count( $records ) > 0 ? ' hidden' : '' ) . '>' . esc_html__( 'پرونده فعالی به حساب شما متصل نیست.', 'cpms' ) . ' <a href="#enrollment">رفتن به ثبت پرونده</a></p>';
        if ( count( $records ) > 1 ) {
            $html .= '<label for="cpms-visits-record">' . esc_html__( 'پرونده مطب را انتخاب کنید', 'cpms' ) . '</label>';
            $html .= '<select id="cpms-visits-record" data-role="visits-record-select"><option value="">' . esc_html__( 'انتخاب پرونده…', 'cpms' ) . '</option>';
            foreach ( $records as $record ) {
                $html .= '<option value="' . esc_attr( (string) $record['link_id'] ) . '">' . esc_html( $record['clinic_name'] . ' — ' . $record['patient_display_name'] . ' — ' . $record['mrn'] ) . '</option>';
            }
            $html .= '</select>';
        }
        $sole  = count( $records ) === 1 ? $records[0] : null;
        $html .= '<p data-role="visits-context">' . ( $sole ? esc_html( $sole['clinic_name'] . ' — ' . $sole['patient_display_name'] . ' — ' . $sole['mrn'] ) : '' ) . '</p>';
        $html .= '<p role="status" data-role="visits-loading" hidden>' . esc_html__( 'در حال دریافت…', 'cpms' ) . '</p>';
        $error = '';
        $items = '';
        if ( $sole ) {
            try {
                $list = App::clinicalService()->patientVisits( $user_id, null, null, (int) $sole['link_id'] );
                foreach ( $list['visits'] as $visit ) {
                    $date   = PersianDigits::digits( (string) $visit['visit_jalali'] );
                    $items .= '<li><button type="button" class="cpms-pp-btn cpms-pp-btn--ghost"'
                        . ' data-role="visit-open" data-visit-id="' . esc_attr( (string) $visit['id'] ) . '">'
                        . esc_html( $date . ' — ' . $visit['clinician_name'] ) . '</button></li>';
                }
                if ( $items === '' ) {
                    $items = '<li>' . esc_html__( 'ویزیتی ثبت نشده است.', 'cpms' ) . '</li>';
                }
            } catch ( \ClinicCore\Application\Clinical\ClinicalException $exception ) {
                $error = $exception->getMessage();
            }
        }
        $html .= '<p role="alert" data-role="visits-error"' . ( $error === '' ? ' hidden' : '' ) . '>' . esc_html( $error ) . '</p>';
        $html .= '<ul data-role="visits-list">' . $items . '</ul>';
        $html .= '<div data-role="visits-detail" aria-live="polite"></div></section>';
        return $html;
    }

    /** Read-only Prescriptions. Only a sole eligible record is resolved during rendering. */
    private static function prescriptions_section( array $records, int $user_id ): string {
        $html  = '<section class="cpms-pp-section" id="prescriptions" data-role="prescriptions-section" aria-labelledby="cpms-prescriptions-heading">';
        $html .= '<h1 id="cpms-prescriptions-heading">' . esc_html__( 'نسخه‌های من', 'cpms' ) . '</h1>';
        $html .= '<p data-role="prescriptions-empty-state"' . ( count( $records ) > 0 ? ' hidden' : '' ) . '>' . esc_html__( 'پرونده فعالی به حساب شما متصل نیست.', 'cpms' ) . ' <a href="#enrollment">رفتن به ثبت پرونده</a></p>';
        if ( count( $records ) > 1 ) {
            $html .= '<label for="cpms-prescriptions-record">' . esc_html__( 'پرونده مطب را انتخاب کنید', 'cpms' ) . '</label>';
            $html .= '<select id="cpms-prescriptions-record" data-role="prescriptions-record-select"><option value="">' . esc_html__( 'انتخاب پرونده…', 'cpms' ) . '</option>';
            foreach ( $records as $record ) {
                $html .= '<option value="' . esc_attr( (string) $record['link_id'] ) . '">' . esc_html( $record['clinic_name'] . ' — ' . $record['patient_display_name'] . ' — ' . $record['mrn'] ) . '</option>';
            }
            $html .= '</select>';
        }
        $sole  = count( $records ) === 1 ? $records[0] : null;
        $html .= '<p data-role="prescriptions-context">' . ( $sole ? esc_html( $sole['clinic_name'] . ' — ' . $sole['patient_display_name'] . ' — ' . $sole['mrn'] ) : '' ) . '</p>';
        $html .= '<p role="status" data-role="prescriptions-loading" hidden>' . esc_html__( 'در حال دریافت…', 'cpms' ) . '</p>';
        $error = '';
        $items = '';
        if ( $sole ) {
            try {
                $list = App::clinicalService()->patientPrescriptions( $user_id, (int) $sole['link_id'] );
                foreach ( $list['prescriptions'] as $rx ) {
                    $items .= '<li data-role="prescription-item">';
                    $items .= '<div class="cpms-pp-prescription__header">' . esc_html( $rx['prescription_number'] . ' — ' . ( $rx['created_at_jalali'] ?? '' ) ) . '</div>';
                    if ( ! empty( $rx['items'] ) ) {
                        $items .= '<ul class="cpms-pp-prescription__items">';
                        foreach ( $rx['items'] as $med ) {
                            $parts = [];
                            if ( ! empty( $med['generic_name'] ) ) {
                                $parts[] = (string) $med['generic_name'];
                            }
                            if ( ! empty( $med['brand_name'] ) ) {
                                $parts[] = '(' . (string) $med['brand_name'] . ')';
                            }
                            if ( ! empty( $med['strength'] ) ) {
                                $parts[] = (string) $med['strength'];
                            }
                            if ( ! empty( $med['form'] ) ) {
                                $parts[] = (string) $med['form'];
                            }
                            if ( ! empty( $med['dose'] ) ) {
                                $parts[] = (string) $med['dose'];
                            }
                            if ( ! empty( $med['frequency'] ) ) {
                                $parts[] = (string) $med['frequency'];
                            }
                            if ( ! empty( $med['route'] ) ) {
                                $parts[] = (string) $med['route'];
                            }
                            if ( ! empty( $med['duration_days'] ) ) {
                                $parts[] = self::persian_digits( (string) (int) $med['duration_days'] ) . ' روز';
                            }
                            $item_line = implode( ' — ', $parts );
                            if ( ! empty( $med['instructions'] ) ) {
                                $item_line .= ' — دستور: ' . (string) $med['instructions'];
                            }
                            $items .= '<li>' . esc_html( $item_line ) . '</li>';
                        }
                        $items .= '</ul>';
                    }
                    $items .= '</li>';
                }
                if ( $items === '' ) {
                    $items = '<li>' . esc_html__( 'نسخه‌ای ثبت نشده است.', 'cpms' ) . '</li>';
                }
            } catch ( \ClinicCore\Application\Clinical\ClinicalException $exception ) {
                $error = $exception->getMessage();
            }
        }
        $html .= '<p role="alert" data-role="prescriptions-error"' . ( $error === '' ? ' hidden' : '' ) . '>' . esc_html( $error ) . '</p>';
        $html .= '<ul data-role="prescriptions-list">' . $items . '</ul>';
        $html .= '</section>';

        return $html;
    }

    /**
     * Phase 9 Slice 7 — «فایل‌های من» (list + دانلود محافظتی + آپلود بیمار) روی
     * همان بک‌اند موجود C3/C4/E17 و همین پوستهٔ مصوب:
     *   - ۰ رکورد فعال: فقط حالت خالیِ امن (بدون هدف آپلود، بدون ایجاد).
     *   - ۱ رکورد فعال: حل خودکار — فهرستِ سرور-رندرِ فایل‌های patient_visible
     *     + کنترل آپلود + قلاب‌های حالت (بارگذاری/خطا/پیشرفت/موفقیت/خطای آپلود).
     *   - N>1: سلکتور رکورد بدون پیش‌انتخاب؛ تا انتخابِ صریح، نه فهرستِ
     *     Clinic-محور رندر می‌شود نه هدف آپلود (بعد از انتخاب فقط همان رکورد).
     * تاریخ جلالی فقط روی ردیف‌هایی نمایش می‌یابد که مسیر موثقِ
     * `visit_id → Visit → Location → IANA timezone` برقرار باشد؛ آپلودِ بدون
     * ویزیت بدون تاریخ می‌ماند (حذف به‌جای حدس — fail-closed).
     * نمایش فقط از فهرستِ مجاز: نام فایل / حجم / دسته / تاریخ جلالیِ موثق؛
     * شناسهٔ فایل صرفاً به‌عنوان سلکتورِ فنی روی دکمهٔ دانلود سوار است.
     *
     * @param array<int, array<string, mixed>> $records
     */
    private static function files_section( array $records, int $user_id ): string {
        $html  = '<section class="cpms-pp-section" id="files" data-role="files-section" aria-labelledby="cpms-files-heading">';
        $html .= '<h1 id="cpms-files-heading">' . esc_html__( 'فایل‌های من', 'cpms' ) . '</h1>';
        $html .= '<p data-role="files-empty-state"' . ( count( $records ) > 0 ? ' hidden' : '' ) . '>' . esc_html__( 'پرونده فعالی به حساب شما متصل نیست.', 'cpms' ) . ' <a href="#enrollment">رفتن به ثبت پرونده</a></p>';
        if ( count( $records ) > 1 ) {
            $html .= '<label for="cpms-files-record">' . esc_html__( 'پرونده مطب را انتخاب کنید', 'cpms' ) . '</label>';
            $html .= '<select id="cpms-files-record" data-role="files-record-select"><option value="">' . esc_html__( 'انتخاب پرونده…', 'cpms' ) . '</option>';
            foreach ( $records as $record ) {
                $html .= '<option value="' . esc_attr( (string) $record['link_id'] ) . '" data-record-patient="' . esc_attr( (string) ( $record['patient_id'] ?? '' ) ) . '">' . esc_html( $record['clinic_name'] . ' — ' . $record['patient_display_name'] . ' — ' . $record['mrn'] ) . '</option>';
            }
            $html .= '</select>';
        }
        $sole = count( $records ) === 1 ? $records[0] : null;
        if ( $sole ) {
            $html .= '<p data-role="files-context">' . esc_html( $sole['clinic_name'] . ' — ' . $sole['patient_display_name'] . ' — ' . $sole['mrn'] ) . '</p>';
        } else {
            $html .= '<p data-role="files-context" hidden></p>';
        }
        $html .= '<p role="status" data-role="files-loading" hidden>' . esc_html__( 'در حال دریافت…', 'cpms' ) . '</p>';
        $error = '';
        $items = '';
        if ( $sole ) {
            try {
                $files = App::medicalFileService()->patientFiles( $user_id, (int) $sole['patient_id'], (int) $sole['link_id'] );
                foreach ( $files as $file ) {
                    $items .= self::file_item_markup( $file );
                }
                if ( $items === '' ) {
                    $items = '<li>' . esc_html__( 'فایلی ثبت نشده است.', 'cpms' ) . '</li>';
                }
            } catch ( \Throwable $exception ) {
                $error = $exception->getMessage();
                $items = '<li>' . esc_html__( 'فایلی ثبت نشده است.', 'cpms' ) . '</li>';
            }
        }
        $html .= '<p role="alert" data-role="files-error"' . ( $error === '' ? ' hidden' : '' ) . '>' . esc_html( $error ) . '</p>';
        if ( $sole ) {
            $html .= '<ul class="cpms-pp-files__list" data-role="files-list">' . $items . '</ul>';
            $html .= self::files_upload_markup( (int) $sole['patient_id'] );
        }
        $html .= '</section>';

        return $html;
    }

    /**
     * یک ردیف فایل — فقط فهرستِ مجازِ نمایش (نام/تاریخ جلالیِ موثق/حجم/دسته).
     * شناسهٔ فایل صرفاً سلکتورِ فنیِ مسیر stream است و هرگز متنِ مرئی نمی‌شود.
     *
     * @param array<string, mixed> $file
     */
    private static function file_item_markup( array $file ): string {
        $size = (int) ( $file['file_size'] ?? 0 );
		if ( $size >= 1048576 ) {
			$mb_fa      = PersianDigits::format_number( $size / 1048576, 1 );
			$size_label = $mb_fa . ' ' . esc_html__( 'مگابایت', 'cpms' );
		} elseif ( $size >= 1024 ) {
			$kb_fa      = PersianDigits::format_number( $size / 1024, 0 );
			$size_label = $kb_fa . ' ' . esc_html__( 'کیلوبایت', 'cpms' );
		} else {
			$size_label = PersianDigits::format_int( $size ) . ' ' . esc_html__( 'بایت', 'cpms' );
		}
        $categories     = [
            'lab_result' => __( 'نتیجه آزمایش', 'cpms' ),
            'image'      => __( 'تصویر', 'cpms' ),
            'scan'       => __( 'اسکن', 'cpms' ),
            'document'   => __( 'مدارک', 'cpms' ),
            'other'      => __( 'سایر', 'cpms' ),
        ];
        $category_label = (string) ( $categories[ (string) ( $file['category'] ?? '' ) ] ?? $categories['other'] );

        $html  = '<li class="cpms-pp-file" data-role="file-item">';
        $html .= '<span class="cpms-pp-file__name">' . esc_html( (string) ( $file['original_filename'] ?? '' ) ) . '</span>';
        // تاریخ نمایشی فقط وقتی سرور مسیر موثق Location را تأیید کرده باشد.
        if ( isset( $file['created_at_jalali'] ) && is_string( $file['created_at_jalali'] ) && $file['created_at_jalali'] !== '' ) {
            $html .= '<span class="cpms-pp-file__date" dir="ltr">' . esc_html( $file['created_at_jalali'] ) . '</span>';
        }
        $html .= '<span class="cpms-pp-file__meta">' . esc_html( $category_label . ' — ' . $size_label ) . '</span>';
        $html .= '<button type="button" class="cpms-pp-btn cpms-pp-btn--ghost" data-role="file-download" data-file-id="' . (int) ( $file['id'] ?? 0 ) . '">' . esc_html__( 'دریافت فایل', 'cpms' ) . '</button>';
        $html .= '</li>';

        return $html;
    }

    /**
     * کنترل آپلود بیمار (مسیر موجود C3) — ورودی فایل + دکمه + پنج قلابِ حالت.
     * `data-record-patient` فقط برای ساختِ مسیرِ موجودِ `/patients/{patient_id}/files`
     * توسط مرورگر است؛ مجوز با سرور است (لینک پایدار + `link_id`).
     */
    private static function files_upload_markup( int $patient_id ): string {
        $html  = '<div class="cpms-pp-files__upload" data-record-patient="' . esc_attr( (string) $patient_id ) . '">';
        $html .= '<label for="cpms-files-upload-input">' . esc_html__( 'افزودن فایل (PDF / JPG / PNG / WEBP)', 'cpms' ) . '</label>';
        $html .= '<input id="cpms-files-upload-input" type="file" data-role="files-upload-input" accept=".pdf,.jpg,.jpeg,.png,.webp">';
        $html .= '<button type="button" class="cpms-pp-btn cpms-pp-btn--primary" data-role="files-upload-button">' . esc_html__( 'ارسال فایل', 'cpms' ) . '</button>';
        $html .= '<p role="status" data-role="files-upload-progress" hidden>' . esc_html__( 'در حال ارسال فایل…', 'cpms' ) . '</p>';
        $html .= '<div class="notice inline cpms-pp-files__notice cpms-pp-files__notice--success" role="status" data-role="files-upload-success" hidden></div>';
        $html .= '<div class="notice inline cpms-pp-files__notice cpms-pp-files__notice--error" role="alert" data-role="files-upload-error" hidden></div>';
        $html .= '</div>';

        return $html;
    }

    /**
     * پیکربندیِ امنِ runtime برای اسکریپت پورتال — فقط چهار کلید:
     *  - `rest_root`: `rest_url('clinic/v1')` بدون اسلش انتهایی (در Plain permalink
     *    شامل `index.php?rest_route=/clinic/v1` است؛ ترکیب مسیر سمت کلاینت با
     *    همان الگوی `apiUrl()` انجام می‌شود، نه الحاقِ ساده).
     *  - `cancel_path`: الگوی مسیر B4 با `{id}`.
     *  - `notifications_read_path`: مسیرِ موجودِ R2b (POST `{"all":true}`) — Slice 2.
     *  - `nonce`: `wp_rest` — همان مرزِ CSRF که `cancelPermission`/`permission` می‌سنجند.
     * عمداً هیچ clinic_id/patient_id/PHI منتشر نمی‌شود؛ مرجعِ مالکیت و Clinic سرور است.
     * `JSON_HEX_TAG|JSON_HEX_AMP` خروجی را script-safe می‌کند (`</` و `&` escape).
     */
    /**
     * پیکربندیِ امنِ runtime برای اسکریپت پورتال — Slice 1/2/4 keys:
     *  - `rest_root`: `rest_url('clinic/v1')` بدون اسلش انتهایی (در Plain permalink
     *    شامل `index.php?rest_route=/clinic/v1` است؛ ترکیب مسیر سمت کلاینت با
     *    همان الگوی `apiUrl()` انجام می‌شود، نه الحاقِ ساده).
     *  - `cancel_path`: الگوی مسیر B4 با `{id}`.
     *  - `notifications_read_path`: مسیرِ موجودِ R2b (POST `{"all":true}`) — Slice 2.
     *  - `profile_my_records_path`/`profile_me_path`/`my_records_path`/`me_path`: مسیرهای Patient Profile (Slice 4) — نسبی به NS، بدون پیشوند تکراری.
     *  - `files_path`/`files_stream_path`: مسیرهای موجودِ C3/C4 و E17 (Slice 7) — نسبی به NS؛ `{patient_id}`/`{id}` فقط سلکتور شیء.
     *  - `enroll_path`/`login_url`: مسیرِ موجودِ C0a و ورود دوباره؛ هیچ
     *    clinic_id/patient_id یا اختیار مرورگری منتشر نمی‌شود.
     *  - `profile_records`: لینک‌های فعال کاربر (link_id + clinic_name + patient_display_name + mrn + is_primary) — صرفاً برای نمایش در سلکتور؛ clinic_id/patient_id سرور-ساید enforcement.
     *  - `profile_initial`: رکورد + me در حالت تک‌پیوند (N=1) تا فرم بدون درخواست اضافی لود شود.
     *  - `nonce`: `wp_rest` — همان مرزِ CSRF که `cancelPermission`/`permission` می‌سنجند.
     * `JSON_HEX_TAG|JSON_HEX_AMP` خروجی را script-safe می‌کند (`</` و `&` escape).
     *
     * @param array<int, array<string, mixed>> $records
     * @param array<string, mixed>|null        $initial
     * @param array{incomplete: bool, has_valid_proof: bool, clinic_id: int|null, mobile: string|null}|null $reg_state
     */
    private static function config_script( array $records = [], ?array $initial = null, ?array $reg_state = null ): string {
        $profile_records_payload = [];

        if ( is_array( $records ) ) {
            foreach ( $records as $r ) {
                $profile_records_payload[] = [
                    'link_id'              => (int) $r['link_id'],
                    'clinic_name'          => (string) ( $r['clinic_name'] ?? '' ),
                    'patient_display_name' => (string) ( $r['patient_display_name'] ?? '' ),
                    'mrn'                  => (string) ( $r['mrn'] ?? '' ),
                    'is_primary'           => (bool) ( $r['is_primary'] ?? false ),
                ];
            }
        }

        $profile_initial_payload = null;

        if ( is_array( $initial ) && isset( $initial['record'], $initial['me'] ) ) {
            $profile_initial_payload = [
                'record' => [
                    'link_id'              => (int) ( $initial['record']['link_id'] ?? 0 ),
                    'clinic_name'          => (string) ( $initial['record']['clinic_name'] ?? '' ),
                    'patient_display_name' => (string) ( $initial['record']['patient_display_name'] ?? '' ),
                    'mrn'                  => (string) ( $initial['record']['mrn'] ?? '' ),
                    'is_primary'           => (bool) ( $initial['record']['is_primary'] ?? false ),
                ],
                'me'     => $initial['me'],
            ];
        }

        $payload = [
            'rest_root'               => untrailingslashit( rest_url( self::REST_NAMESPACE ) ),
            'cancel_path'             => self::CANCEL_PATH,
            'notifications_read_path' => self::NOTIFICATIONS_READ_PATH,
            'profile_my_records_path' => '/patient/my-records',
            'profile_me_path'         => '/patient/me',
            'visits_path'             => '/visits',
            'visit_detail_path'       => '/visits/{id}',
            'prescriptions_path'      => '/prescriptions',
            // Slice 7 — همان مسیرهای موجودِ C3/C4/E17 (بدون هیچ مسیر جدید)؛
            // `{patient_id}`/`{id}` فقط سلکتورِ شیء هستند — مجوز با سرور است.
            'files_path'              => '/patients/{patient_id}/files',
            'files_stream_path'       => '/files/{id}/stream',
            'my_records_path'         => '/patient/my-records',
            'me_path'                 => '/patient/me',
            // Existing C0a route only; the Clinic selector is re-authorized
            // server-side and no clinic/patient authority is published.
            'enroll_path'             => '/patient/enroll',
            'link_record_path'        => '/patient/link-record',
            'login_url'               => wp_login_url(),
            'profile_records'         => $profile_records_payload,
            'profile_initial'         => $profile_initial_payload,
            'nonce'                   => wp_create_nonce( 'wp_rest' ),
        ];

        if ( is_array( $reg_state ) && ( $reg_state['incomplete'] ?? false ) ) {
            $payload['register_incomplete']      = true;
            $payload['register_has_valid_proof'] = (bool) ( $reg_state['has_valid_proof'] ?? false );
            $payload['register_clinic_id']       = isset( $reg_state['clinic_id'] ) ? (int) $reg_state['clinic_id'] : null;
            $payload['register_mobile']          = (string) ( $reg_state['mobile'] ?? '' );
            $payload['register_path']            = '/patient/register';
            $payload['otp_request_path']         = '/otp/request';
            $payload['otp_verify_path']          = '/otp/verify';
        }

        $json = wp_json_encode(
            $payload,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
        );

        if ( ! is_string( $json ) || $json === '' ) {
            return '';
        }

        return '<script type="application/json" class="' . esc_attr( self::CONFIG_CLASS ) . '">' . $json . '</script>';
    }


    /**
     * بخشِ اعلان‌های داخلی (Slice 2) — سرور-رندر از پاسخِ واقعیِ G6؛ بدون polling.
     * نشانِ خوانده‌نشده و کنترلِ «خواندنِ همه» فقط وقتی شمارِ خوانده‌نشده > ۰ است
     * رندر می‌شوند (در صفر اصلاً وجود ندارند، نه اینکه پنهان یا غیرفعال باشند).
     *
     * @param array<string, mixed> $inbox خروجیِ NotificationService::inbox (notifications + unread_count).
     */
    /**
     * Slice 4: بخش «پروفایل».
     *   - 0 پیوند: empty state امن (بدون فرم، بدون دکمهٔ ایجاد/ارتباط).
     *   - 1 پیوند: auto-select، فرم مستقیم (سلکتور در DOM نمی‌آید).
     *   - N>1 پیوند: سلکتور بدون پیش‌انتخاب؛ فرم تا انتخاب explicit کاربر غیرفعال است.
     *
     * @param array<int, array<string, mixed>> $records
     * @param array<string, mixed>|null        $initial
     */
    private static function profile_section( array $records, ?array $initial, string $login_mobile ): string {
        $count = is_array( $records ) ? count( $records ) : 0;

        $html = '<section class="cpms-pp-section cpms-pp-profile" data-role="profile-section" id="profile" aria-labelledby="cpms-pp-profile-heading">';

        $html .= '<h1 id="cpms-pp-profile-heading">پروفایل</h1>';
        $html .= '<p class="description">اطلاعات پروندهٔ پزشکی شما در این بخش قابل مشاهده و ویرایش است.</p>';

        if ( $count === 0 ) {
            $html .= '<div class="cpms-empty" data-role="profile-empty-state">';
            $html .= '<p><strong>هنوز پرونده‌ای برای شما به این حساب متصل نیست.</strong></p>';
            $html .= '<p>اگر قبلاً نوبت ثبت کرده‌اید و پرونده‌تان را نمی‌بینید، لطفاً با مطب تماس بگیرید.</p>';
            $html .= '</div>';
            $html .= '</section>';

            return $html;
        }

        $is_single_with_initial = ( $count === 1 && is_array( $initial ) );

        $hidden_attr = $is_single_with_initial ? '' : ' hidden';

        $clinic_name = '';

        $mrn_text = '';

        if ( $is_single_with_initial ) {
            $clinic_name = (string) ( $initial['record']['clinic_name'] ?? '' );

            $mrn_raw = (string) ( $initial['record']['mrn'] ?? '' );

            $mrn_text = $mrn_raw !== '' ? 'شمارهٔ پرونده: ' . $mrn_raw : '';
        }

        $html .= '<div class="cpms-pp-profile__context" data-role="profile-context"' . $hidden_attr . '>';
        $html .= '<span class="cpms-pp-profile__context-label">مطب فعال:</span>';
        $html .= '<span class="cpms-pp-profile__context-clinic" data-role="profile-clinic-label">' . esc_html( $clinic_name ) . '</span>';
        $html .= '<span class="cpms-pp-profile__context-sep" aria-hidden="true">·</span>';
        $html .= '<span class="cpms-pp-profile__context-mrn" data-role="profile-mrn">' . esc_html( $mrn_text ) . '</span>';
        $html .= '</div>';

        if ( $count > 1 ) {
            $html .= '<div class="cpms-pp-profile__selector">';
            $html .= '<label for="cpms-pp-record-select">مطب / پرونده:</label>';
            $html .= '<select id="cpms-pp-record-select" data-role="profile-record-select" aria-describedby="cpms-pp-record-select-hint">';
            $html .= '<option value="" selected>' . esc_html( 'یکی از مطب‌های مرتبط را انتخاب کنید…' ) . '</option>';

            foreach ( $records as $r ) {
                $link_id_attr = esc_attr( (string) $r['link_id'] );

                $clinic = (string) ( $r['clinic_name'] ?? '' );

                $display = (string) ( $r['patient_display_name'] ?? '' );
                $display = $display !== '' ? $display : 'بیمار';

                $mrn = (string) ( $r['mrn'] ?? '' );

                $label = $clinic . ' — ' . $display . ' (شمارهٔ پرونده: ' . $mrn . ')';

                $html .= '<option data-role="profile-record-option" data-link-id="' . $link_id_attr . '" value="' . $link_id_attr . '">' . esc_html( $label ) . '</option>';
            }

            $html .= '</select>';
            $html .= '<p id="cpms-pp-record-select-hint" class="description">ویرایش فقط برای پروندهٔ انتخاب‌شده اعمال می‌شود.</p>';
            $html .= '</div>';
        }

        $html .= '<div class="cpms-pp-profile__form-wrap" data-role="profile-form-wrap"';

        if ( $count === 1 && is_array( $initial ) ) {
            $html .= '>';
            $html .= self::profile_form_markup( $initial, $login_mobile );
            $html .= '</div>';
        } else {
            $html .= ' hidden></div>';
        }

        $html .= '</section>';

        return $html;
    }

    /**
     * Whitelist me-payload to ME_EDITABLE (+ mobile for read-only display) so no
     * internal identifiers (id/mrn/clinic_id/...) leak into client config.
     *
     * @param array<string, mixed> $me
     * @return array<string, mixed>
     */
    private static function whitelist_me_for_client( array $me ): array {
        $out = [];

        foreach ( PatientService::ME_EDITABLE as $field ) {
            $out[ $field ] = $me[ $field ] ?? null;
        }

        $out['mobile'] = (string) ( $me['mobile'] ?? '' );

        return $out;
    }

    /**
     * فرمِ ویرایش پرونده (Slice 4) — در N=1 سرور-رندر می‌شود؛ در N>1 همین markup
     * را جاوااسکریپت روی انتخاب explicit سمت کلاینت می‌سازد. فیلدها دقیقاً
     * PatientService::ME_EDITABLE هستند.
     *
     * @param array<string,mixed>|null $initial ['record' => …, 'me' => …]
     */
    private static function profile_form_markup( ?array $initial, string $login_mobile ): string {
        $me = is_array( $initial ) && isset( $initial['me'] ) && is_array( $initial['me'] ) ? $initial['me'] : [];

        $record = is_array( $initial ) && isset( $initial['record'] ) && is_array( $initial['record'] ) ? $initial['record'] : [];

        $link_id = (int) ( $record['link_id'] ?? 0 );

        $fields = [
            'first_name'              => [
                'label'        => 'نام',
                'type'         => 'text',
                'autocomplete' => 'given-name',
            ],
            'last_name'               => [
                'label'        => 'نام خانوادگی',
                'type'         => 'text',
                'autocomplete' => 'family-name',
            ],
            'birth_date'              => [
                'label' => 'تاریخ تولد',
                'type'  => 'date',
                'dir'   => 'ltr',
            ],
            'gender'                  => [
                'label'   => 'جنسیت',
                'type'    => 'select',
                'options' => [
                    ''        => 'انتخاب کنید',
                    'male'    => 'مرد',
                    'female'  => 'زن',
                    'other'   => 'سایر',
                    // مقدارِ پیش‌فرضِ ستون در پایگاه‌داده `unknown` است؛ بدونِ این
                    // گزینه مقدارِ موجود در فرم پیش‌انتخاب نمی‌شد.
                    'unknown' => 'نامشخص',
                ],
            ],
            'address'                 => [
                'label' => 'آدرس',
                'type'  => 'textarea',
                'full'  => true,
            ],
            'phone'                   => [
                'label'        => 'تلفن ثابت',
                'type'         => 'tel',
                'autocomplete' => 'tel',
                'dir'          => 'ltr',
            ],
            'emergency_contact_name'  => [
                'label' => 'نام تماس اضطراری',
                'type'  => 'text',
            ],
            'emergency_contact_phone' => [
                'label' => 'تلفن تماس اضطراری',
                'type'  => 'tel',
                'dir'   => 'ltr',
            ],
        ];

        $html = '<form class="cpms-pp-profile__form" data-role="profile-form" novalidate>';

        $html .= '<input type="hidden" name="link_id" data-role="profile-link-id" value="' . esc_attr( (string) $link_id ) . '">';

        $html .= '<div class="notice inline cpms-pp-profile__notice cpms-pp-profile__notice--success" data-role="profile-success" hidden role="alert"></div>';

        $html .= '<div class="notice inline cpms-pp-profile__notice cpms-pp-profile__notice--error" data-role="profile-error" hidden role="alert"></div>';

        $mobile_hidden = $login_mobile !== '' ? '' : ' hidden';

        $html .= '<div class="cpms-pp-profile__mobile" data-role="profile-mobile-row"' . $mobile_hidden . '>';
        $html .= '<span class="cpms-pp-profile__mobile-label">شماره موبایل ورود</span>';
        $html .= '<div data-role="profile-login-mobile" class="cpms-pp-profile__mobile-value" dir="ltr">' . esc_html( $login_mobile ) . '</div>';
        $html .= '<p class="description">این شماره موبایل هویت ورود شماست و از این بخش قابل تغییر نیست. برای تغییر با مطب تماس بگیرید.</p>';
        $html .= '</div>';
        $html .= '<div class="cpms-pp-profile__grid">';

        foreach ( $fields as $name => $spec ) {
            $full = ! empty( $spec['full'] ) ? ' cpms-pp-field--full' : '';

            $initial_val = array_key_exists( $name, $me ) && $me[ $name ] !== null ? (string) $me[ $name ] : '';

            $html .= '<div class="cpms-pp-field' . esc_attr( $full ) . '">';
            $html .= '<label for="cpms-pp-' . esc_attr( $name ) . '">' . esc_html( $spec['label'] ) . '</label>';

            if ( $spec['type'] === 'select' ) {
                $html .= '<select id="cpms-pp-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" data-field="' . esc_attr( $name ) . '">';

                foreach ( (array) $spec['options'] as $opt_val => $opt_label ) {
                    $selected = (string) $opt_val === $initial_val ? ' selected' : '';

                    $html .= '<option value="' . esc_attr( (string) $opt_val ) . '"' . $selected . '>' . esc_html( (string) $opt_label ) . '</option>';
                }

                $html .= '</select>';
            } elseif ( $spec['type'] === 'textarea' ) {
                $attr_str = '';

                foreach ( [ 'placeholder', 'autocomplete', 'inputmode', 'dir' ] as $attr ) {
                    if ( isset( $spec[ $attr ] ) ) {
                        $attr_str .= ' ' . esc_attr( $attr ) . '="' . esc_attr( (string) $spec[ $attr ] ) . '"';
                    }
                }

                $html .= '<textarea id="cpms-pp-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" data-field="' . esc_attr( $name ) . '" rows="2"' . $attr_str . '>' . esc_textarea( $initial_val ) . '</textarea>';
            } else {
                $attr_str = '';

                foreach ( [ 'placeholder', 'autocomplete', 'inputmode', 'dir' ] as $attr ) {
                    if ( isset( $spec[ $attr ] ) ) {
                        $attr_str .= ' ' . esc_attr( $attr ) . '="' . esc_attr( (string) $spec[ $attr ] ) . '"';
                    }
                }

                $html .= '<input id="cpms-pp-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $spec['type'] ) . '" data-field="' . esc_attr( $name ) . '" value="' . esc_attr( $initial_val ) . '"' . $attr_str . '>';
            }

            $html .= '</div>';
        }

        $html .= '</div>';
        $html .= '<div class="cpms-pp-profile__actions">';
        $html .= '<button type="submit" class="cpms-pp-btn cpms-pp-btn--primary" data-role="profile-save">ذخیرهٔ اطلاعات</button>';
        $html .= '</div>';
        $html .= '</form>';

        return $html;
    }

    /**
     * Booking destinations come only from persisted active subject links or
     * the existing server-authorized enrollment preview. Browser input never
     * chooses or expands this list.
     *
     * @param array{state:string, clinics:list<array{id:int,name:string}>} $enrollment_options
     * @return list<array{id:int,name:string}>
     */
    private static function booking_clinics( int $user_id, array $enrollment_options ): array {
        $by_id = [];
        try {
            $linked = App::patientService()->booking_clinics( $user_id );
        } catch ( \Throwable ) {
            $linked = [];
        }

        foreach ( array_merge( $linked, (array) ( $enrollment_options['clinics'] ?? [] ) ) as $clinic ) {
            if ( ! is_array( $clinic ) ) {
                continue;
            }
            $id = (int) ( $clinic['id'] ?? 0 );
            if ( $id <= 0 ) {
                continue;
            }
            $by_id[ $id ] = [
                'id'   => $id,
                'name' => trim( (string) ( $clinic['name'] ?? '' ) ),
            ];
        }

        $clinics = array_values( $by_id );
        usort(
            $clinics,
            static function ( array $a, array $b ): int {
                $by_name = strcmp( $a['name'], $b['name'] );

                return 0 !== $by_name ? $by_name : ( $a['id'] <=> $b['id'] );
            }
        );

        return $clinics;
    }

    /**
     * Persian RTL landing summary using only already-authorized portal views.
     *
     * @param list<array<string,mixed>> $upcoming
     * @param list<array<string,mixed>> $past
     * @param array<string,mixed>       $inbox
     * @param list<array{id:int,name:string}> $booking_clinics
     */
    private static function dashboard_section( array $upcoming, array $past, array $inbox, array $booking_clinics ): string {
        $unread = max( 0, (int) ( $inbox['unread_count'] ?? 0 ) );
        $next   = $upcoming[0] ?? null;

		$upcoming_fa = PersianDigits::format_int( count( $upcoming ) );
		$past_fa     = PersianDigits::format_int( count( $past ) );
		$unread_fa   = PersianDigits::format_int( $unread );
		$clinics_fa  = PersianDigits::format_int( count( $booking_clinics ) );

        $html  = '<section class="cpms-pp-section cpms-pp-dashboard" data-role="dashboard-section" id="dashboard" aria-labelledby="cpms-pp-dashboard-heading">';
        $html .= '<div class="cpms-pp-dashboard__head"><div><h1 id="cpms-pp-dashboard-heading">داشبورد بیمار</h1>';
        $html .= '<p class="description">خلاصهٔ نوبت‌ها و دسترسی سریع به خدمات پورتال</p></div>';
        $html .= '<a class="cpms-pp-btn cpms-pp-btn--primary" href="#booking">رزرو نوبت تازه</a></div>';
        $html .= '<dl class="cpms-pp-dashboard__stats">';
		$html .= '<div><dt>نوبت پیش‌رو</dt><dd>' . esc_html( $upcoming_fa ) . '</dd></div>';
		$html .= '<div><dt>سوابق نوبت</dt><dd>' . esc_html( $past_fa ) . '</dd></div>';
		$html .= '<div><dt>اعلان خوانده‌نشده</dt><dd>'
			. esc_html( $unread_fa ) . '</dd></div>';
		$html .= '<div><dt>مرکز قابل رزرو</dt><dd>' . esc_html( $clinics_fa ) . '</dd></div>';
		$html .= '</dl>';

		if ( is_array( $next ) ) {
			$next_date  = (string) ( $next['date'] ?? '' );
			$raw_jalali = (string) ( $next['jalali'] ?? Jalali::formatYmd( $next_date ) );
			$jalali     = PersianDigits::digits( $raw_jalali );
			$time       = PersianDigits::digits( (string) ( $next['time'] ?? '' ) );

            $html .= '<article class="cpms-pp-dashboard__next" data-role="next-appointment">';
            $html .= '<div><p class="cpms-pp-dashboard__eyebrow">نزدیک‌ترین نوبت</p>';
            $html .= '<p class="cpms-pp-dashboard__when"><span>' . esc_html( $jalali ) . '</span>، ساعت <span dir="ltr">' . esc_html( $time ) . '</span></p></div>';
            $html .= self::appointment_details( $next );
            $html .= '<a class="cpms-pp-btn cpms-pp-btn--ghost" href="#appointments">مدیریت نوبت</a>';
            $html .= '</article>';
        } else {
            $html .= '<div class="cpms-empty" data-role="dashboard-no-upcoming"><span class="cpms-empty-title">نوبت پیش‌رویی ندارید</span>';
            $html .= '<span class="cpms-empty-desc">برای انتخاب پزشک، محل و زمان مراجعه از رزرو آنلاین استفاده کنید.</span></div>';
        }

        $html .= '<nav class="cpms-pp-dashboard__quick" aria-label="دسترسی سریع">';
        $html .= '<a href="#appointments">نوبت‌ها</a><a href="#visits">ویزیت‌ها</a><a href="#prescriptions">نسخه‌ها</a><a href="#profile">پروفایل</a>';
        $html .= '</nav></section>';

        return $html;
    }

    /**
     * Reuses the complete public-booking Hold→Confirm flow inside the trusted
     * Classic portal; no duplicate form, mock state or new backend contract.
     *
     * @param list<array{id:int,name:string}> $clinics
     */
    private static function booking_section( array $clinics ): string {
        $html  = '<section class="cpms-pp-section cpms-pp-booking" data-role="booking-section" id="booking" aria-labelledby="cpms-pp-booking-heading">';
        $html .= '<h2 id="cpms-pp-booking-heading">رزرو نوبت</h2>';
        $html .= '<p class="description">پزشک، محل مراجعه و زمان را انتخاب کنید. ظرفیت و قوانین رزرو در لحظه از سرور بررسی می‌شود.</p>';
        $html .= '<p class="cpms-pp-booking__privacy">اگر فرد وابسته‌ای به‌طور صریح برای رزرو به حساب شما متصل است، می‌توانید او را انتخاب کنید؛ این انتخاب دسترسی به پروندهٔ بالینی او ایجاد نمی‌کند.</p>';

        if ( $clinics === [] ) {
            $html .= '<div class="cpms-empty" data-role="booking-empty-state"><span class="cpms-empty-title">مرکز قابل رزروی پیدا نشد</span>';
            $html .= '<span class="cpms-empty-desc">ابتدا پروندهٔ مجاز خود را در <a href="#enrollment">بخش ثبت پرونده</a> فعال کنید یا با مرکز درمانی تماس بگیرید.</span></div>';
        } else {
            foreach ( $clinics as $clinic ) {
                $html .= PublicBookingShortcode::render_for_patient_portal( (int) $clinic['id'] );
            }
        }

        return $html . '</section>';
    }

    /**
     * Clear, bounded appointment labels. Values are server-joined display data,
     * escaped here, and never fed back as authorization selectors.
     *
     * @param array<string,mixed> $appointment
     */
    private static function appointment_details( array $appointment ): string {
        $labels = [
            'بیمار'       => trim( (string) ( $appointment['patient_name'] ?? '' ) ),
            'پزشک'        => trim( (string) ( $appointment['clinician_name'] ?? '' ) ),
            'مرکز درمانی' => trim( (string) ( $appointment['clinic_name'] ?? '' ) ),
            'محل مراجعه'  => trim( (string) ( $appointment['location_name'] ?? '' ) ),
            'نشانی'       => trim( (string) ( $appointment['location_address'] ?? '' ) ),
        ];
        $html   = '<dl class="cpms-pp-appointment-details" data-role="appointment-details">';
        foreach ( $labels as $label => $value ) {
            if ( $value === '' ) {
                continue;
            }
            $html .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
        }

        return $html . '</dl>';
    }

    /**
     * Whether the current pure-patient session carries a valid OTP mobile proof
     * for an active/pending `cpms_patient_logins` account row.
     */
    private static function has_account_mobile_proof( int $user_id ): bool {
        if ( $user_id <= 0 ) {
            return false;
        }
        try {
            $login_repo = new PatientLoginRepository( App::db() );
            if ( ! $login_repo->table_exists() ) {
                return false;
            }
            $account = $login_repo->find_account_by_user_id( $user_id );
            if ( ! is_array( $account ) || PatientLoginRepository::STATE_CLOSED === (string) ( $account['state'] ?? '' ) ) {
                return false;
            }
            $mobile = (string) ( $account['mobile'] ?? '' );
            if ( '' === $mobile ) {
                return false;
            }

            return ( new PatientSessionProofStore() )->has_valid_mobile_proof( $user_id, $mobile );
        } catch ( \Throwable ) {
            return false;
        }
    }

    /**
     * Clinics selectable for browser-side `POST /patient/link-record`:
     * publicly consented clinics from `PublicClinicDirectory` first; when none are
     * publicly opted-in and the installation has exactly one active clinic under
     * an active organization, offer that sole clinic (no private multi-clinic
     * disclosure, no `cpms_patient_user_links` leak).
     *
     * @return list<array{id:int, name:string}>
     */
    private static function link_record_clinics(): array {
        $clinics = [];
        try {
            $listed = ( new PublicClinicDirectory() )->listed_clinics();
            foreach ( (array) ( $listed['clinics'] ?? [] ) as $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }
                $id = (int) ( $row['id'] ?? 0 );
                if ( $id > 0 ) {
                    $clinics[] = [
                        'id'   => $id,
                        'name' => trim( (string) ( $row['name'] ?? '' ) ),
                    ];
                }
            }
        } catch ( \Throwable ) {
            $clinics = [];
        }

        if ( [] !== $clinics ) {
            return $clinics;
        }

        try {
            $db   = App::db();
            $rows = $db->fetch_all_strict(
                'SELECT c.id, c.name FROM ' . $db->table( 'cpms_clinics' ) . ' c'
                . ' INNER JOIN ' . $db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
                . " WHERE c.status = 'active' AND o.status = 'active'"
                . ' ORDER BY c.id ASC LIMIT 2'
            );
            if ( 1 === count( $rows ) ) {
                $id = (int) ( $rows[0]['id'] ?? 0 );
                if ( $id > 0 ) {
                    return [
                        [
                            'id'   => $id,
                            'name' => trim( (string) ( $rows[0]['name'] ?? '' ) ),
                        ],
                    ];
                }
            }
        } catch ( \Throwable ) {
            return [];
        }

        return [];
    }

    /**
     * Browser path to `POST /patient/link-record` after OTP account login (P6).
     *
     * Never exposes `national_id`, never accepts NID in query strings, and never
     * pre-selects across multiple clinics.
     *
     * @param list<array{id:int, name:string}> $clinics
     * @param list<array<string, mixed>>       $profile_records
     */
    /**
     * Step 2 registration completion section (`#complete-registration`) for
     * logged-in patients whose Step-1 mobile OTP verification succeeded (`STATE_PENDING`,
     * zero active bindings) but who have not yet submitted profile + National ID (T5).
     *
     * @param array{incomplete: bool, has_valid_proof: bool, clinic_id: int|null, mobile: string|null} $reg_state
     */
    private static function complete_registration_section( array $reg_state ): string {
        $has_proof = (bool) ( $reg_state['has_valid_proof'] ?? false );
        $clinic_id = isset( $reg_state['clinic_id'] ) ? (int) $reg_state['clinic_id'] : 0;
        $mobile    = (string) ( $reg_state['mobile'] ?? '' );

        $clinic_name = '';
        if ( $clinic_id > 0 ) {
            try {
                $clinic      = App::clinicRepository()->find( $clinic_id );
                $clinic_name = is_array( $clinic ) ? trim( (string) ( $clinic['name'] ?? '' ) ) : '';
            } catch ( \Throwable ) {
                $clinic_name = '';
            }
        }

        $clinics = ( $has_proof && $clinic_id > 0 ) ? [] : PatientOtpLogin::eligible_register_clinics();

        $html  = '<section class="cpms-pp-section cpms-pp-complete-registration" id="complete-registration" data-role="complete-registration-section" aria-labelledby="cpms-pp-complete-reg-heading">';
        $html .= '<h2 id="cpms-pp-complete-reg-heading">تکمیل ثبت‌نام بیمار</h2>';
        $html .= '<p class="description">';
        if ( $has_proof && $clinic_id > 0 ) {
            $html .= esc_html( 'تأیید شمارهٔ موبایل شما انجام شده است. برای فعال‌سازی حساب و ثبت پرونده، مشخصات زیر را وارد کنید.' );
        } else {
            $html .= esc_html( 'مهلت تأیید مرحلهٔ اول به پایان رسیده است. ابتدا مرکز درمانی و کد پیامکی را دوباره تأیید کنید و سپس مشخصات خود را ثبت نمایید.' );
        }
        $html .= '</p>';

        $html .= '<form class="cpms-pp-link-record__form" data-role="complete-registration-form" method="post" novalidate>';
        if ( '' !== $mobile ) {
            $html .= '<p class="cpms-pp-complete-registration__mobile">شمارهٔ موبایل تأییدشده: <b dir="ltr">' . esc_html( $mobile ) . '</b></p>';
        }

        if ( $has_proof && $clinic_id > 0 ) {
            if ( '' !== $clinic_name ) {
                $html .= '<p class="cpms-pp-complete-registration__clinic">مرکز درمانی انتخابی: <b>' . esc_html( $clinic_name ) . '</b></p>';
            }
        } else {
            $html .= '<div class="cpms-pp-link-record__field">';
            $html .= '<label for="cpms-pp-complete-reg-clinic">مرکز درمانی</label>';
            $html .= '<select id="cpms-pp-complete-reg-clinic" data-role="complete-reg-clinic" required>';
            if ( count( $clinics ) !== 1 ) {
                $html .= '<option value="">انتخاب مرکز درمانی…</option>';
            }
            foreach ( $clinics as $clinic ) {
                $selected = count( $clinics ) === 1 ? ' selected' : '';
                $html    .= '<option value="' . esc_attr( (string) $clinic['id'] ) . '"' . $selected . '>' . esc_html( (string) $clinic['name'] ) . '</option>';
            }
            $html .= '</select>';
            $html .= '</div>';

            $html .= '<div class="cpms-pp-link-record__actions">';
            $html .= '<button type="button" class="cpms-pp-btn cpms-pp-btn--secondary" data-role="complete-reg-otp-request">دریافت کد تأیید پیامکی</button>';
            $html .= '</div>';

            $html .= '<div data-role="complete-reg-code-step" hidden>';
            $html .= '<div class="cpms-pp-link-record__field">';
            $html .= '<label for="cpms-pp-complete-reg-code">کد ۶ رقمی پیامک‌شده</label>';
            $html .= '<input id="cpms-pp-complete-reg-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" data-role="complete-reg-code">';
            $html .= '</div>';
            $html .= '<div class="cpms-pp-link-record__actions">';
            $html .= '<button type="button" class="cpms-pp-btn cpms-pp-btn--primary" data-role="complete-reg-otp-verify">تأیید کد پیامکی</button>';
            $html .= '</div>';
            $html .= '</div>';
        }

        $details_hidden = ( $has_proof && $clinic_id > 0 ) ? '' : ' hidden';
        $html          .= '<div data-role="complete-reg-details-step"' . $details_hidden . '>';
        $html          .= '<div class="cpms-pp-link-record__field">';
        $html          .= '<label for="cpms-pp-complete-reg-given">نام</label>';
        $html          .= '<input id="cpms-pp-complete-reg-given" type="text" maxlength="120" autocomplete="given-name" data-role="complete-reg-given-name" required>';
        $html          .= '</div>';
        $html          .= '<div class="cpms-pp-link-record__field">';
        $html          .= '<label for="cpms-pp-complete-reg-family">نام خانوادگی</label>';
        $html          .= '<input id="cpms-pp-complete-reg-family" type="text" maxlength="120" autocomplete="family-name" data-role="complete-reg-family-name" required>';
        $html          .= '</div>';
        $html          .= '<div class="cpms-pp-link-record__field">';
        $html          .= '<label for="cpms-pp-complete-reg-nid">کد ملی (۱۰ رقم)</label>';
        $html          .= '<input id="cpms-pp-complete-reg-nid" type="text" inputmode="numeric" maxlength="10" dir="ltr" data-role="complete-reg-national-id" required>';
        $html          .= '</div>';
        $html          .= '<div class="cpms-pp-link-record__field">';
        $html          .= '<label for="cpms-pp-complete-reg-birth">تاریخ تولد</label>';
        $html          .= '<input id="cpms-pp-complete-reg-birth" type="text" inputmode="numeric" maxlength="10" data-cpms-registration-date="1" placeholder="تاریخ تولد" dir="ltr" autocomplete="bday" data-role="complete-reg-birth-date" required>';
        $html          .= '</div>';
        $html          .= '<div class="cpms-pp-link-record__actions">';
        $html          .= '<button type="submit" class="cpms-pp-btn cpms-pp-btn--primary" data-role="complete-reg-submit">تکمیل ثبت‌نام و فعال‌سازی حساب</button>';
        $html          .= '</div>';
        $html          .= '</div>';

        $html .= '<div class="notice inline cpms-pp-link-record__notice cpms-pp-link-record__notice--error" role="alert" data-role="complete-reg-error" hidden><p></p></div>';
        $html .= '<div class="notice inline cpms-pp-link-record__notice cpms-pp-link-record__notice--success" role="status" aria-live="polite" data-role="complete-reg-success" hidden><p></p></div>';
        $html .= '</form>';
        $html .= '</section>';

        return $html;
    }

    private static function link_record_section( bool $has_mobile_proof, array $clinics, array $profile_records ): string {
        if ( ! $has_mobile_proof ) {
            return '';
        }

        $has_records = [] !== $profile_records;
        $heading     = $has_records ? 'اتصال پرونده در مرکز دیگر' : 'تأیید هویت و مشاهدهٔ پرونده';
        $intro       = $has_records
            ? 'اگر در مرکز درمانی دیگری هم پرونده دارید، مرکز و کد ملی خود را برای تأیید در این نشست وارد کنید.'
            : 'ورود پیامکی شما انجام شد. برای دسترسی به پرونده، نوبت‌ها و مدارک پزشکی، مرکز درمانی و کد ملی ۱۰ رقمی خود را در این فرم وارد کنید.';

        $html  = '<section class="cpms-pp-section cpms-pp-link-record" id="link-record" data-role="link-record-section" aria-labelledby="cpms-pp-link-record-heading">';
        $html .= '<h2 id="cpms-pp-link-record-heading">' . esc_html( $heading ) . '</h2>';
        $html .= '<p class="description">' . esc_html( $intro ) . '</p>';

        if ( [] === $clinics ) {
            $html .= '<div class="cpms-empty" data-role="link-record-unavailable">';
            $html .= '<p>برای اتصال پرونده، مرکز درمانی فعالی در این صفحه نمایش داده نشده است؛ لطفاً با پذیرش مرکز تماس بگیرید.</p>';
            $html .= '</div>';
            $html .= '</section>';

            return $html;
        }

        $html .= '<form class="cpms-pp-link-record__form" data-role="link-record-form" method="post" novalidate>';
        $html .= '<div class="cpms-pp-link-record__field">';
        $html .= '<label for="cpms-pp-link-record-clinic">مرکز درمانی</label>';
        $html .= '<select id="cpms-pp-link-record-clinic" data-role="link-record-clinic" required>';
        if ( count( $clinics ) === 1 ) {
            $sole  = $clinics[0];
            $html .= '<option value="' . esc_attr( (string) $sole['id'] ) . '" selected>' . esc_html( $sole['name'] ) . '</option>';
        } else {
            $html .= '<option value="">انتخاب مرکز درمانی…</option>';
            foreach ( $clinics as $clinic ) {
                $html .= '<option value="' . esc_attr( (string) $clinic['id'] ) . '">' . esc_html( $clinic['name'] ) . '</option>';
            }
        }
        $html .= '</select>';
        $html .= '</div>';

        $html .= '<div class="cpms-pp-link-record__field">';
        $html .= '<label for="cpms-pp-link-record-nid">کد ملی</label>';
        $html .= '<input id="cpms-pp-link-record-nid" type="text" inputmode="numeric" autocomplete="off" maxlength="10" dir="ltr" data-role="link-record-national-id" required>';
        $html .= '</div>';

        $html .= '<div class="cpms-pp-link-record__actions">';
        $html .= '<button type="submit" class="cpms-pp-btn cpms-pp-btn--primary" data-role="link-record-submit">تأیید و ورود به پرونده</button>';
        $html .= '</div>';

        $html .= '<div class="notice inline cpms-pp-link-record__notice cpms-pp-link-record__notice--error" role="alert" data-role="link-record-error" hidden><p></p></div>';
        $html .= '<div class="notice inline cpms-pp-link-record__notice cpms-pp-link-record__notice--success" role="status" aria-live="polite" data-role="link-record-success" hidden><p></p></div>';
        $html .= '</form>';
        $html .= '</section>';

        return $html;
    }

    /**
     * Cross-Clinic first-enrollment surface (Classic Patient Portal).
     *
     * The option list is resolved server-side from the authenticated user's
     * explicit Organization identity links. A raw Clinic id is never accepted
     * here, no default Clinic is inferred, and a resolver failure degrades to a
     * safe "unavailable" notice with no clinic names or PHI.
     */
    private static function enrollment_options( int $user_id ): array {
        try {
            if ( \ClinicCore\Application\Auth\PatientAccess::LEVEL_FULL !== App::patient_access()->level( $user_id ) ) {
                return [
                    'state'   => \ClinicCore\Application\Patients\PatientEnrollmentOptions::STATE_UNVERIFIED,
                    'clinics' => [],
                ];
            }

            return App::patient_enrollment_options()->for_user( $user_id );
        } catch ( \Throwable ) {
            return [
                'state'   => \ClinicCore\Application\Patients\PatientEnrollmentOptions::STATE_UNAVAILABLE,
                'clinics' => [],
            ];
        }
    }

    private static function enrollment_section( array $options ): string {
        return PatientEnrollmentSection::render( $options );
    }

    /**
     * بخشِ اعلان‌های داخلی (Slice 2) — سرور-رندر از پاسخِ واقعیِ G6؛ بدون polling.
     */
    private static function notifications_section( array $inbox, \DateTimeZone $tz ): string {
        $rows   = is_array( $inbox['notifications'] ?? null ) ? $inbox['notifications'] : [];
        $unread = (int) ( $inbox['unread_count'] ?? 0 );

        $html = '<section class="cpms-patient-portal__notifications" data-role="' . esc_attr( self::NOTIFICATIONS_SECTION_ROLE ) . '" aria-labelledby="cpms-patient-portal-notifications-title">'
            . '<h2 id="cpms-patient-portal-notifications-title">اعلان‌ها';
		if ( $unread > 0 ) {
			$unread_label = PersianDigits::format_int( $unread ) . ' خوانده‌نشده';
			$html        .= ' <span class="cpms-badge cpms-warn"'
				. ' data-role="' . esc_attr( self::NOTIFICATIONS_BADGE_ROLE ) . '"'
				. ' data-unread-count="' . $unread . '">'
				. esc_html( $unread_label ) . '</span>';
		}
        $html .= '</h2>';

        if ( $rows === [] ) {
            return $html
                . '<div class="cpms-empty"><span class="cpms-empty-icon" aria-hidden="true">🔔</span>'
                . '<span class="cpms-empty-title">هنوز اعلانی ندارید</span>'
                . '<span class="cpms-empty-desc">تغییرات نوبت‌ها و یادآوری‌های مطب همین‌جا نمایش داده می‌شود.</span></div>'
                . '</section>';
        }

        $html .= '<p class="description">آخرین تغییرات نوبت‌ها و یادآوری‌های مطب؛ موارد خوانده‌نشده با نشانِ «جدید» مشخص می‌شوند.</p>';
        if ( $unread > 0 ) {
            $html .= '<p><button type="button" class="button" data-role="' . esc_attr( self::NOTIFICATIONS_MARK_ALL_ROLE ) . '">علامت‌گذاری همه به‌عنوان خوانده‌شده</button></p>';
        }
        $html .= '<div class="notice notice-error inline cpms-patient-portal__error" role="alert" data-role="' . esc_attr( self::NOTIFICATIONS_ERROR_ROLE ) . '" hidden><p></p></div>'
            . '<ul class="cpms-patient-portal__notification-list">';
        foreach ( $rows as $row ) {
            if ( is_array( $row ) ) {
                $html .= self::notification_row( $row, $tz );
            }
        }

        return $html . '</ul></section>';
    }

    /**
     * یک ردیفِ اعلان — عنوان/متن از سرور (esc_html)، وضعیتِ خوانده/نخوانده در
     * `data-read` («0»/«1») و برچسبِ متنی؛ فقط شناسهٔ خودِ اعلان منتشر می‌شود.
     *
     * @param array<string, mixed> $row یک ردیفِ پاسخِ G6 (id/title/body/read_at/created_at).
     */
    private static function notification_row( array $row, \DateTimeZone $tz ): string {
        $is_read = ! empty( $row['read_at'] );

        return '<li class="cpms-patient-portal__notification' . ( $is_read ? ' is-read' : ' is-unread' ) . '"'
            . ' data-role="' . esc_attr( self::NOTIFICATION_ROW_ROLE ) . '"'
            . ' data-notification-id="' . (int) ( $row['id'] ?? 0 ) . '" data-read="' . ( $is_read ? '1' : '0' ) . '">'
            . '<div class="cpms-patient-portal__notification-head">'
            . '<strong>' . esc_html( (string) ( $row['title'] ?? '' ) ) . '</strong>'
            . ( $is_read ? '<span class="cpms-badge">خوانده‌شده</span>' : '<span class="cpms-badge cpms-warn">جدید</span>' )
            . '</div>'
            . '<p>' . esc_html( (string) ( $row['body'] ?? '' ) ) . '</p>'
            . self::notification_time( (string) ( $row['created_at'] ?? '' ), $tz )
            . '</li>';
    }

    /**
     * زمانِ ثبتِ اعلان (UTC در DB) → `<time datetime="ISO-8601">` با برچسبِ جلالی و
     * ساعتِ محلیِ Clinic — همان قالبِ جدول‌های همین صفحه (`1405/07/14` و `HH:MM`, dir=ltr).
     *
     * `cpms_notifications.created_at` از نوع DATETIME(3) است.
     * مقدارِ برگشتی از DB کسرِ ثانیه دارد؛ اول با `.u` و بعد
     * بدونِ کسر parse می‌شود (مثل ClinicalService و MedicalFileService).
     * مقدارِ غیرقابل‌parse همچنان '' برمی‌گرداند (fail-closed).
     */
    private static function notification_time( string $created_at_utc, \DateTimeZone $tz ): string {
        $utc_zone = new \DateTimeZone( 'UTC' );
        $utc      = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $created_at_utc,
            $utc_zone
        );
        if ( $utc === false ) {
            $utc = \DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $created_at_utc,
                $utc_zone
            );
        }
        if ( $utc === false ) {
            return '';
        }
        $local = $utc->setTimezone( $tz );

		$local_label = Jalali::format_display_ymd( $local->format( 'Y-m-d' ) )
			. ' ' . PersianDigits::digits( $local->format( 'H:i' ) );

		return '<time class="description" datetime="' . esc_attr( $utc->format( DATE_ATOM ) ) . '">'
			. '<span dir="ltr">' . esc_html( $local_label ) . '</span></time>';
    }

    /**
     * منطقهٔ زمانیِ نمایش: تنظیمِ Clinicِ محیطی؛ اگر Scope مبهم باشد (بیمار عضو
     * هیچ Clinicی نیست) یا مقدار نامعتبر باشد، منطقهٔ زمانیِ سایت — یک بار در هر رندر.
     */
    private static function clinic_timezone(): \DateTimeZone {
        try {
            return new \DateTimeZone( App::settings()->clinicTimezone() );
        } catch ( \Exception ) {
            return wp_timezone();
        }
    }

    /**
     * شماره تماس «تماس با مطب» در پورتال بیمار — منبعِ canonicalی `cpms_clinics.phone`
     * (Clinic Profileِ رسمی)، resolve‌شده از زمینهٔ قابل‌اعتمادِ پورتال
     * (رکوردهای linkedِ کاربرِ جاری).
     *
     * Fail-closed:
     *  - اگر رکوردهای معتبرِ linked دقیقاً یک Clinicِ متمایز را شناسایی نکنند
     *    (۰ رکورد، شناسهٔ نامعتبر، یا چند Clinicِ متمایز) ⇒ '' — همان degradeِ
     *    موجود (انتخابِ صریحِ Clinic در sectionهای پورتال)؛ هیچ Clinicی ضمنی
     *    انتخاب نمی‌شود (no first-Clinic fallback) و چند لینکِ فعال به یک
     *    Clinicِ مشترک، ابهامِ کاذب ایجاد نمی‌کند.
     *  - Clinicِ یافت‌نشده یا خطای Query ⇒ ''.
     *  - phoneِ canonicalِ خالی ⇒ '' (ارائهٔ خالیِ امنِ موجود).
     *  - بدون fallback به کلید legacyِ نصب (`clinic.phone`).
     *
     * @param list<array<string,mixed>> $profile_records خروجی PatientService::linked_records()
     * @param callable(int):(?string) $canonical_phone clinic_id => phoneِ cpms_clinics (null = موجود نیست/ناموفق)
     */
    public static function contact_phone( array $profile_records, callable $canonical_phone ): string
    {
        // Derive the distinct valid Clinic identities from the trusted linked
        // records. Several active links to the SAME Clinic are ONE Clinic and
        // must not create false ambiguity; zero or multiple DISTINCT Clinics
        // fail closed. The IDs come from the server-side linked-records query
        // — a raw request Clinic ID is never an authorization input.
        $clinic_ids = [];
        foreach ( $profile_records as $record ) {
            if ( ! is_array( $record ) ) {
                continue;
            }
            $clinic_id = (int) ( $record['clinic_id'] ?? 0 );
            if ( $clinic_id > 0 ) {
                $clinic_ids[ $clinic_id ] = true;
            }
        }

        $distinct = array_keys( $clinic_ids );
        if ( count( $distinct ) !== 1 ) {
            return '';
        }

        try {
            $phone = $canonical_phone( (int) $distinct[0] );
        } catch ( \Throwable $e ) {
            return '';
        }

        if ( ! is_string( $phone ) ) {
            return '';
        }

        return trim( $phone );
    }

    /**
     * نصابِ «تماس با مطب» برای ردیفی که مهلتِ سیاستِ مطب یک یا هر دو دکمهٔ آن را
     * پنهان کرده است — همان جملهٔ کارتِ پایینِ صفحه، در قالبِ کوتاهِ ردیف.
     */
    private const CONTACT_CLINIC_NOTE = 'برای تغییر یا لغو این نوبت، با مطب در تماس باشید.';

    /**
     * نگاشتِ id نوبت ⇒ اجازهٔ لغو/جابه‌جایی از همان قاعدهٔ سرور
     * (`BookingService::patient_change_deadlines()`).
     *
     * هر شکست (پیوند غیرفعال، نوبتِ غیرِ `confirmed`، Location/Timezone نامعتبر،
     * خطای DB) ⇒ fail-closed: هر دو دکمه پنهان و یادداشتِ «تماس با مطب» نمایان.
     * سرور همچنان مرجع نهایی است؛ این فقط نمایش است.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, array{cancel: bool, reschedule: bool}>
     */
    private static function change_policy_for( array $rows ): array {
        $policy = [];

        foreach ( $rows as $row ) {
            $id = (int) ( $row['id'] ?? 0 );

            if ( $id <= 0 ) {
                continue;
            }

            $policy[ $id ] = [
                'cancel'     => false,
                'reschedule' => false,
            ];

            if ( 'confirmed' !== (string) ( $row['status'] ?? '' ) ) {
                continue;
            }

            try {
                $decision = App::bookingService()->patient_change_deadlines( get_current_user_id(), $id );
            } catch ( \Throwable $e ) {
                continue;
            }

            $policy[ $id ] = [
                'cancel'     => ! empty( $decision['cancel_allowed'] ),
                'reschedule' => ! empty( $decision['reschedule_allowed'] ),
            ];
        }

        return $policy;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param bool $with_actions ستون «عملیات» فقط برای جدول پیش‌رو؛ دکمه‌ها فقط روی `confirmed`
     *                           و فقط تا پیش از مهلتِ سیاستِ مطب.
     * @param array<int, array{cancel: bool, reschedule: bool}> $change_policy تصمیمِ سرور برای هر ردیف.
     */
    private static function table( array $rows, string $empty_text, bool $with_actions, array $change_policy = [] ): string {
        if ($rows === []) {
            return '<p class="description">' . esc_html( $empty_text ) . '</p>';
        }
        $statuses = [
            'pending' => 'در انتظار تأیید',
            'confirmed' => 'تأییدشده',
            'cancelled_by_patient' => 'لغو توسط بیمار',
            'cancelled_by_staff' => 'لغو توسط مطب',
            'rescheduled' => 'جابه‌جاشده',
            'completed' => 'انجام‌شده',
            'no_show' => 'عدم حضور',
        ];
        // `cpms-table-responsive` + `data-label`: الگوی موجود cpms-admin.css — در
        // viewport باریک (≤782px) هر ردیف کارت می‌شود؛ بدون overflow افقی.
        $html = '<table class="widefat striped cpms-table-responsive" style="max-width:840px"><thead><tr>'
            . '<th>تاریخ</th><th>ساعت</th><th>جزئیات مراجعه</th><th>وضعیت</th><th>کد رهگیری</th>'
            . ( $with_actions ? '<th>عملیات</th>' : '' )
            . '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $status = (string) $r['status'];

			$raw_jalali = (string) ( $r['jalali'] ?? Jalali::formatYmd( (string) $r['date'] ) );
			$jalali     = PersianDigits::digits( $raw_jalali );
			$time       = PersianDigits::digits( (string) $r['time'] );

            $html .= '<tr>'
                . '<td data-label="تاریخ">' . esc_html( $jalali ) . '</td>'
                . '<td data-label="ساعت"><span dir="ltr">' . esc_html( $time ) . '</span></td>'
                . '<td data-label="جزئیات مراجعه">' . self::appointment_details( $r ) . '</td>'
                . '<td data-label="وضعیت">' . esc_html( $statuses[ $status ] ?? $status ) . '</td>'
                . '<td data-label="کد رهگیری"><span dir="ltr">' . esc_html( (string) $r['reference_code'] ) . '</span></td>';
            if ( $with_actions ) {
                $html .= '<td class="cpms-actions-cell" data-label="عملیات">'
                    . self::row_actions( $r, $jalali, $time, $change_policy )
                    . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table>';
    }

    /**
     * دکمه‌های یک ردیف از جدول «نوبت‌های پیش‌رو».
     *
     * قاعده: هر دکمه فقط وقتی رندر می‌شود که تصمیمِ سرور برای همان نوبت مجاز باشد
     * (`change_policy_for`). اگر مهلتِ لغو یا جابه‌جایی گذشته باشد، دکمهٔ مربوط
     * پنهان و یادداشتِ «تماس با مطب» افزوده می‌شود؛ ردیفِ بدونِ تصمیمِ معتبر نیز
     * fail-closed همین رفتار را دارد. سرور همچنان درخواست را رد می‌کند.
     *
     * @param array<string, mixed> $row
     * @param array<int, array{cancel: bool, reschedule: bool}> $change_policy
     */
    private static function row_actions( array $row, string $jalali, string $time, array $change_policy ): string {
        if ( 'confirmed' !== (string) ( $row['status'] ?? '' ) ) {
            return '<span aria-hidden="true">—</span>';
        }

        $id = (int) ( $row['id'] ?? 0 );

        $flags = [
            'cancel'     => false,
            'reschedule' => false,
        ];

        if ( isset( $change_policy[ $id ] ) && is_array( $change_policy[ $id ] ) ) {
            $flags['cancel']     = ! empty( $change_policy[ $id ]['cancel'] );
            $flags['reschedule'] = ! empty( $change_policy[ $id ]['reschedule'] );
        }

        $parts = [];

        if ( $flags['reschedule'] ) {
            $parts[] = self::reschedule_button( $id, $jalali, $time );
        }

        if ( $flags['cancel'] ) {
            $parts[] = self::cancel_button( $id, $jalali, $time );
        }

        $hidden_any = ! $flags['cancel'] || ! $flags['reschedule'];

        if ( $hidden_any ) {
            $parts[] = '<span class="cpms-patient-portal__deadline-note" data-role="change-deadline-note">'
                . esc_html( self::CONTACT_CLINIC_NOTE )
                . '</span>';
        }

        return implode( ' ', $parts );
    }

    /**
     * ارقامِ لاتین → ارقامِ فارسی برای نمایشِ متنِ فارسی (بدون تغییرِ مقدارِ داده).
     */
	private static function persian_digits( string $value ): string {
		return PersianDigits::digits( $value );
	}

    /**
     * پنل تغییر نوبت (B5) — بدون هیچ فیلد اقتدار (clinic_id / patient_id)؛
     * مرجع مالکیت، مهلت جابه‌جایی و اتمیک‌بودن تعویض اسلات، سرور است.
     */
    private static function reschedule_panel(): string {
        return '<div class="cpms-pp-reschedule" data-role="reschedule-panel" aria-labelledby="cpms-pp-reschedule-title" hidden>'
            . '<div class="cpms-pp-reschedule__head">'
            . '<h3 id="cpms-pp-reschedule-title">تغییر زمان نوبت</h3>'
            . '<button type="button" class="cpms-pp-btn cpms-pp-btn--ghost" data-role="reschedule-abort">انصراف</button>'
            . '</div>'
            . '<p class="cpms-pp-reschedule__summary" data-role="reschedule-summary"></p>'
            . '<p class="cpms-pp-reschedule__status" role="status" aria-live="polite" data-role="reschedule-loading" hidden>در حال دریافت نوبت‌های آزاد…</p>'
            . '<div class="notice inline cpms-pp-reschedule__notice cpms-pp-reschedule__notice--error" role="alert" data-role="reschedule-error" hidden></div>'
            . '<div class="notice inline cpms-pp-reschedule__notice cpms-pp-reschedule__notice--success" role="status" aria-live="polite" data-role="reschedule-success" hidden></div>'
            . '<p class="cpms-pp-reschedule__empty" data-role="reschedule-empty" hidden>نوبت آزادی برای جابه‌جایی یافت نشد.</p>'
            . '<div class="cpms-pp-reschedule__picker" data-role="reschedule-picker" hidden>'
            . '<div class="cpms-pp-reschedule__group">'
            . '<span class="cpms-pp-reschedule__label">۱. انتخاب روز (تقویم شمسی):</span>'
            . '<div class="cpms-pp-reschedule__days" data-role="reschedule-days" role="group" aria-label="روزهای دارای نوبت آزاد"></div>'
            . '</div>'
            . '<div class="cpms-pp-reschedule__group">'
            . '<span class="cpms-pp-reschedule__label">۲. انتخاب ساعت آزاد:</span>'
            . '<div class="cpms-pp-reschedule__slots" data-role="reschedule-slots" role="group" aria-label="ساعت‌های آزاد"></div>'
            . '</div>'
            . '<p class="cpms-pp-reschedule__selected" data-role="reschedule-selected" aria-live="polite"></p>'
            . '<div class="cpms-pp-reschedule__actions">'
            . '<button type="button" class="cpms-pp-btn cpms-pp-btn--primary" data-role="reschedule-confirm" disabled>تأیید تغییر نوبت</button>'
            . '</div>'
            . '</div>'
            . '</div>';
    }

    /**
     * دکمهٔ بازکردن پنل تغییر نوبت (B5) — فقط شناسهٔ نوبت را حمل می‌کند.
     */
    private static function reschedule_button( int $appointment_id, string $jalali, string $time ): string {
        $label = 'تغییر نوبت ' . $jalali . ' ساعت ' . $time;

        return '<button type="button" class="button button-small cpms-patient-portal__reschedule"'
            . ' data-role="' . esc_attr( self::RESCHEDULE_ACTION_ROLE ) . '"'
            . ' data-appointment-id="' . $appointment_id . '"'
            . ' aria-label="' . esc_attr( $label ) . '"'
            . '>تغییر نوبت</button>';
    }

    /**
     * دکمهٔ واقعی (`<button type="button">` ⇒ فعال‌سازی با کیبورد) — فقط شناسهٔ نوبت
     * را حمل می‌کند. `data-cpms-confirm`: تأییدِ قابل‌دسترس در
     * `assets/js/cpms-patient-portal.js` (و legacy cpms-admin.js در wp-admin)
     * برای اقدام‌های برگشت‌ناپذیر (UX، نه authorization — مرجع همچنان B4 است).
     */
    private static function cancel_button( int $appointment_id, string $jalali, string $time ): string {
        $label = 'لغو نوبت ' . $jalali . ' ساعت ' . $time;

        return '<button type="button" class="button button-small cpms-patient-portal__cancel"'
            . ' data-role="' . esc_attr( self::CANCEL_ACTION_ROLE ) . '"'
            . ' data-appointment-id="' . $appointment_id . '"'
            . ' aria-label="' . esc_attr( $label ) . '"'
            . ' data-cpms-confirm="' . esc_attr( 'نوبت ' . $jalali . ' ساعت ' . $time . ' لغو شود؟ این کار قابل بازگشت نیست.' ) . '"'
            . '>لغو نوبت</button>';
    }
}
