<?php

declare(strict_types=1);

namespace ClinicCore\Bootstrap;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Admin\CustomRoleDefinitionsPage;
use ClinicCore\Admin\CpmsActivationRedirect;
use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\CpmsAssets;
use ClinicCore\Admin\Compatibility\WooCommerceAdminAccess;
use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Admin\FinanceDelegationPage;
use ClinicCore\Admin\FirstPracticeSetupPage;
use ClinicCore\Admin\LocationAdminPage;
use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Admin\PatientPortalPage;
use ClinicCore\Admin\PrescriptionPrintPage;
use ClinicCore\Admin\PublicShortcodeAdminPage;
use ClinicCore\Admin\RoleCapabilitiesPage;
use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Admin\StaffManagementPage;
use ClinicCore\Admin\SystemPage;
use ClinicCore\Admin\DoctorDashboardPage;
use ClinicCore\Admin\DoctorHandwritingPage;
use ClinicCore\Admin\SecretaryFinancePage;
use ClinicCore\Admin\SecretaryQueuePage;
use ClinicCore\Admin\SmsSettingsPage;
use ClinicCore\Application\Auth\OtpService;
use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientBindingPromoter;
use ClinicCore\Application\Auth\PatientCredentialGuard;
use ClinicCore\Application\Auth\PatientNidHmac;
use ClinicCore\Application\Auth\PatientRegistrationService;
use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Auth\PatientSessionScope;
use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Application\Booking\BookingService;
use ClinicCore\Application\Booking\ScheduleService;
use ClinicCore\Application\Booking\SlotOpenStateService;
use ClinicCore\Application\Clinic\ClinicProfileService;
use ClinicCore\Application\Clinic\ClinicianPhotoService;
use ClinicCore\Application\Clinical\ClinicalService;
use ClinicCore\Application\Clinical\MedicalFileService;
use ClinicCore\Application\Finance\FinanceDelegationService;
use ClinicCore\Application\Finance\FinanceService;
use ClinicCore\Application\Finance\VisitPricingService;
use ClinicCore\Application\Messaging\StaffMessagingService;
use ClinicCore\Application\Handwriting\HandwritingService;
use ClinicCore\Application\Location\LocationService;
use ClinicCore\Application\Membership\MembershipService;
use ClinicCore\Application\Patients\PatientCsvImportStagingStore;
use ClinicCore\Application\Patients\PatientEnrollmentOptions;
use ClinicCore\Application\Patients\PatientIdentityActivator;
use ClinicCore\Application\Patients\PatientIdentityService;
use ClinicCore\Application\Patients\PatientService;
use ClinicCore\Application\Jobs\ApptReminderHandler;
use ClinicCore\Application\Jobs\BackupRunHandler;
use ClinicCore\Application\Jobs\FollowUpReminderHandler;
use ClinicCore\Application\Jobs\HandwritingGcHandler;
use ClinicCore\Application\Jobs\HoldsExpireHandler;
use ClinicCore\Application\Jobs\IdemCleanupHandler;
use ClinicCore\Application\Jobs\OpLogCleanupHandler;
use ClinicCore\Application\Jobs\JobsDispatcher;
use ClinicCore\Application\Jobs\JobWake;
use ClinicCore\Application\Jobs\LicenseRefreshHandler;
use ClinicCore\Application\Jobs\NotifDispatchHandler;
use ClinicCore\Application\Jobs\OtpCleanupHandler;
use ClinicCore\Application\Jobs\RateLimitCleanupHandler;
use ClinicCore\Application\Jobs\ReportExportHandler;
use ClinicCore\Application\Jobs\SmsSendJobHandler;
use ClinicCore\Application\Jobs\SlotsGenerateHandler;
use ClinicCore\Application\Jobs\VisitsNoShowHandler;
use ClinicCore\Application\Licensing\LicenseService;
use ClinicCore\Application\Notifications\NotificationService;
use ClinicCore\Application\Notifications\SmsService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Application\Reports\ExportClinicDeps;
use ClinicCore\Application\Reports\ExportService;
use ClinicCore\Application\Reports\ReportService;
use ClinicCore\Application\System\CronScheduleRepair;
use ClinicCore\Application\System\QueueDiagnosis;
use ClinicCore\Application\System\SystemHealthService;
use ClinicCore\Application\Update\UpdateService;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Licensing\LicensePolicy;
use ClinicCore\Domain\Licensing\SignedLicenseGate;
use ClinicCore\Application\Management\ManagementPortalService;
use ClinicCore\Frontend\DoctorPortalShell;
use ClinicCore\Frontend\ManagementPortalShell;
use ClinicCore\Frontend\PublicBookingShortcode;
use ClinicCore\Frontend\StaffPortalShell;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Db\DatabaseCompatibilityGate;
use ClinicCore\Infrastructure\Licensing\HttpVendorGateway;
use ClinicCore\Infrastructure\Licensing\VendorGateway;
use ClinicCore\Infrastructure\Logging\CorrelationId;
use ClinicCore\Infrastructure\Profiling\RequestProfiler;
use ClinicCore\Infrastructure\Update\WpUpdateBridge;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Queue\JobQueue;
use ClinicCore\Infrastructure\Repository\AppointmentRepository;
use ClinicCore\Infrastructure\Repository\ClinicalNoteRepository;
use ClinicCore\Infrastructure\Repository\ClinicianRepository;
use ClinicCore\Infrastructure\Repository\ClinicRepository;
use ClinicCore\Infrastructure\Repository\LocationRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\PatientEnrollmentRepository;
use ClinicCore\Infrastructure\Repository\PatientIdentityRepository;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Infrastructure\Repository\FollowUpRepository;
use ClinicCore\Infrastructure\Repository\HandwritingRepository;
use ClinicCore\Infrastructure\Repository\InvoiceRepository;
use ClinicCore\Infrastructure\Repository\LicenseRepository;
use ClinicCore\Infrastructure\Repository\MedicalFileRepository;
use ClinicCore\Infrastructure\Repository\MessageRepository;
use ClinicCore\Infrastructure\Repository\NotificationRepository;
use ClinicCore\Infrastructure\Repository\PaymentRepository;
use ClinicCore\Infrastructure\Repository\RefundRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\PrescriptionRepository;
use ClinicCore\Infrastructure\Repository\RecommendationRepository;
use ClinicCore\Infrastructure\Repository\ScheduleRepository;
use ClinicCore\Infrastructure\Repository\ServiceRepository;
use ClinicCore\Infrastructure\Repository\SlotRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use ClinicCore\Infrastructure\Repository\VisitPricingRepository;
use ClinicCore\Infrastructure\Security\Idempotency;
use ClinicCore\Infrastructure\Security\LoginRateLimiter;
use ClinicCore\Infrastructure\Security\RateLimiter;
use ClinicCore\Infrastructure\Sms\CredentialVault;
use ClinicCore\Infrastructure\Sms\Providers\GenericApiSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\LogSmsProvider;
use ClinicCore\Infrastructure\Sms\SmsProviderInterface;
use ClinicCore\Infrastructure\Sms\SmsProviderRegistry;
use ClinicCore\Infrastructure\Storage\LocalFileStorage;
use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;
use ClinicCore\Infrastructure\Storage\PrivateStorageMigrator;
use ClinicCore\Infrastructure\Storage\PrivateStorageInitializer;
use ClinicCore\Infrastructure\Update\HttpUpdateMetadataGateway;
use ClinicCore\Migrations\MigrationRunner;
use ClinicCore\Rest\BookingController;
use ClinicCore\Rest\ClinicalController;
use ClinicCore\Rest\ClinicianPhotoController;
use ClinicCore\Rest\DoctorPortalController;
use ClinicCore\Rest\FilesController;
use ClinicCore\Rest\FinanceController;
use ClinicCore\Rest\FinancePortalController;
use ClinicCore\Rest\HandwritingController;
use ClinicCore\Rest\HealthController;
use ClinicCore\Rest\MessagingController;
use ClinicCore\Rest\NotificationsController;
use ClinicCore\Rest\OtpController;
use ClinicCore\Rest\PatientController;
use ClinicCore\Rest\QueueController;
use ClinicCore\Rest\ReceptionPortalController;
use ClinicCore\Rest\ReportsController;
use ClinicCore\Rest\RestClinicContext;
use ClinicCore\Rest\ScheduleController;
use ClinicCore\Rest\SmsController;
use ClinicCore\Rest\VisitPricingController;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Settings\Settings;
use ClinicCore\Settings\SettingsFactory;

/**
 * نقطه اتصال افزونه به WordPress + DI سبک (singletonهای lazy).
 *
 * اصول:
 *  - Boot در هر Request سبک است؛ Migration فقط در صورت نیاز (idempotent + Lock ساده).
 *  - Business Logic در Template ممنوع (NFR-MAINT-1).
 */
final class App
{
    /** OD-7 — نشانگر پایان مهاجرت ذخیره‌سازی خصوصی. */
    private const PRIVATE_STORAGE_OPTION = 'cpms_private_storage_migrated';

    private const PRIVATE_STORAGE_DONE = '1';

    /**
     * N1 — throttleِ لاگِ عملیاتیِ «موتورِ پشتیبانی‌نشده» در ensureMigrated():
     * فقط یک ردیفِ OpLog در هر پنجرهٔ ۶ ساعته (الگوی CronScheduleRepair)؛
     * خودِ اعلانِ مدیریتی request-scoped است و به این throttle وابسته نیست.
     */
    private const DB_ENGINE_LOG_THROTTLE = 'cpms_db_engine_unsupported_throttle';

    /** F2 — throttleِ جداگانه برای لاگِ «شواهدِ نسخهٔ دیتابیس ناخوانا/مخدوش است». */
    private const DB_EVIDENCE_LOG_THROTTLE = 'cpms_db_engine_unreadable_throttle';

    private const MIGRATION_FAILURE_LOG_THROTTLE = 'cpms_migration_failure_log_throttle';

    private const MIGRATION_FAILURE_NOTICE = 'cpms_migration_failure_notice';

    private const DB_ENGINE_LOG_WINDOW = 21600;

    private static ?CpmsDb $db = null;

    /**
     * Builder-PID ledger for the DB-bound singletons guarded in this class
     * (LICENSE-FIX-7). A singleton built before pcntl_fork() holds PHP
     * resources whose descriptors are copied into every child and stay
     * unsynchronized there (the mysqlnd socket of the pre-fork `$wpdb` is
     * owned by the parent and by every sibling fork at once). A forked
     * child that issues a query on such a shared descriptor — e.g. the
     * license-gate evidence read on the write path
     * (Integration Phase6ScheduleShiftConcurrencyRedTest::testConcurrent
     * OverlappingCreatesLeaveExactlyOneActiveRow; parent in pcntl_waitpid,
     * child in poll_schedule_timeout, SHOW FULL PROCESSLIST idle) — can
     * interleave frames and park forever with no server-side work. Each
     * slot records the PID that built its singleton; a mismatch rebuilds
     * a private instance for the current process, a match returns the
     * byte-identical singleton.
     *
     * @var array<string, int>
     */
    private static array $singleton_pids = [];

    private static ?OpLogger $op                               = null;
    private static ?AuditLogger $audit                         = null;
    private static ?JobQueue $jobs                             = null;
    private static ?RateLimiter $rate                          = null;
    private static ?LoginRateLimiter $login_rate_limiter       = null;
    private static ?Idempotency $idem                          = null;
    private static ?SettingsFactory $settings_factory          = null;
    private static ?InstallationSettings $installationSettings = null;
    private static ?MigrationRunner $migrations                = null;
    private static ?JobsDispatcher $dispatcher                 = null;
    private static ?SmsProviderRegistry $providers             = null;
    private static ?CredentialVault $vault                     = null;
    private static ?SmsService $sms_service                    = null;
    private static ?LicenseService $licenses                   = null;
    private static ?VendorGateway $gateway                     = null;
    private static ?LicenseGate $license_gate                  = null;
    private static ?VisitService $visit_service                = null;
    private static ?PatientSessionScope $patient_session_scope = null;
    private static bool $booted                                = false;

    private static ?PatientCredentialGuard $patient_credential_guard = null;

    /**
     * N1 — نتیجهٔ پیش‌بررسیِ موتورِ دیتابیس (memoized در هر درخواست؛ موتور
     * سرور وسطِ یک درخواست عوض نمی‌شود). probe تستی این memo را دور می‌زند.
     *
     * @var array{supported: bool, engine: string, version: string, reason: string}|null
     */
    private static ?array $db_compatibility = null;

    /**
     * N1 — seam تستی: جایگزینِ خواندنِ شواهدِ `VERSION()`/`@@version_comment`.
     * فقط برای تست‌ها (@internal)؛ production همیشه null است.
     *
     * @var (\Closure():(array<string, mixed>))|null
     */
    private static ?\Closure $db_compatibility_probe = null;

    /**
     * N1 — نتیجهٔ «موتورِ پشتیبانی‌نشده» که در همین درخواست توسط
     * ensureMigrated() دیده شده است؛ اعلانِ admin_notices فقط همین را
     * نمایش می‌دهد (request-scoped: دقیق و بدونِ کهنگیِ Option ماندگار —
     * اگر میزبان موتور را درست کند، اعلان در همان درخواستِ بعدی غیب می‌شود).
     *
     * @var array<string, mixed>|null
     */
    private static ?array $unsupported_engine = null;

    /**
     * F2 — memo فقط در طولِ همین درخواست برای بررسیِ وجودِ مهاجرتِ در انتظار
     * (هیچ کشِ بین-درخواستی در Option/Transient/Object-Cache نوشته نمی‌شود).
     */
    private static ?bool $pending_migrations_memo = null;

    private static bool $migration_failure_reported = false;


    /**
     * CPMS Classic Admin UX (B) — کشِ **per-Clinic** برای سرویس‌هایی که
     * پیکربندیِ Clinic-local را نگه می‌دارند.
     *
     * کلید: شناسهٔ Clinic (برای `UpdateService`) و `clinic:{id}`/`installation`
     * (برای `SystemHealthService`). هیچ نمونه‌ای بین دو Clinic به اشتراک
     * گذاشته نمی‌شود.
     *
     * @var array<int, UpdateService>
     */
    private static array $update_services = [];

    /**
     * @var array<string, SystemHealthService>
     */
    private static array $health_services = [];

    /** Invalidate request-local lookups before writes, DDL and transaction boundaries. */
    public static function invalidate_before_query( string $sql ): string {
        // Includes direct wpdb calls, core option writes, migrations, restore and rollback.
        // Unknown statements deliberately invalidate rather than risk keeping stale scope.
        if ( ! preg_match( '/^\s*(?:SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $sql ) ) {
            \ClinicCore\Application\Backup\RestoreBarrierStore::flush_memo();
            \ClinicCore\Application\Scope\SystemClinicResolver::flush();
            \ClinicCore\Infrastructure\Repository\MembershipRepository::flush_active_cache();
            \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService::flush_org_cache();
        }
        return $sql;
    }

    public static function boot(): void
    {
        // Phase 17 profiling: request-profile start marker. A memoized no-op unless
        // the server-side `CPMS_PROFILE=1` flag is present (disposable Pilot runner
        // only); deliberately before the idempotence guard so a repeated boot still
        // restarts the profile exactly like a fresh request would.
        RequestProfiler::mark_boot();
        add_filter( 'query', [ self::class, 'invalidate_before_query' ], PHP_INT_MAX );
        \ClinicCore\Application\Backup\RestoreBarrierGate::register();
        // Scope resolution caches are per-request: a long-lived PHP process
        // must not serve one request's Clinic scope to the next.
        add_action( 'shutdown', [ \ClinicCore\Application\Scope\SystemClinicResolver::class, 'flush' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Drop per-request scope caches at request end.
        add_action( 'shutdown', [ \ClinicCore\Infrastructure\Repository\MembershipRepository::class, 'flush_active_cache' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Drop per-request membership cache at request end.
        add_action( 'shutdown', [ \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService::class, 'flush_org_cache' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Drop per-request organization cache at request end.

        // ==================================================================
        // Frontend عمومی (خارج از wp-admin) — Phase 8 Slice 1 / FR-3.5 / UC-01
        // ==================================================================
        // سطح read-only و آنونیمِ «دیدن پزشکان و نوبت‌های آزادِ» یک Clinicِ
        // صریحاً پیکربندی‌شده روی فرانت‌اند وردپرس، با shortcode
        // `[cpms_public_booking clinic_id="N"]`.
        //
        // این ثبت عمداً **پیش از** گاردِ idempotence قرار گرفته است. دلیلش
        // فنی است، نه سلیقه‌ای: `add_shortcode()` در `$GLOBALS['shortcode_tags']`
        // ثبت می‌کند که جزو `$wp_filter` نیست، پس اگر هر بخشی از چرخهٔ زندگیِ
        // وردپرس (یا سوئیت تست) آن را بازنشانی کند، گاردِ `$booted` مانعِ
        // ثبتِ مجدد می‌شد و سطح برای بازدیدکننده از دسترس می‌افتاد. خودِ
        // ثبت idempotent است: `add_shortcode()` همان کلید را بازنویسی می‌کند و
        // `add_action()` با callback/priority یکسان در وردپرس dedupe می‌شود، پس
        // فراخوانیِ چندباره هیچ هوکِ تکراری نمی‌سازد.
        //
        // مرزِ مسئولیت: این تنها نقطهٔ تماسِ Bootstrap با این سطح است. رندرِ
        // markup، انتشارِ قراردادِ runtime و انکیوِ شرطیِ assetها همه داخل
        // `ClinicCore\Frontend\*` است (نه این‌جا)، تا Bootstrap باری از
        // HTML/JS/CSS نگیرد. assetهای این سطح کاملاً از `CpmsAssets` (wp-admin)
        // جداست و هیچ REST endpoint جدیدی ثبت نمی‌کند — فقط از A1/A4 موجودِ
        // عمومی استفاده می‌شود.
        PublicBookingShortcode::register();
        DoctorPortalShell::register();
        // Phase 10 — canonical shared operational Staff Portal container. The
        // legacy Doctor Portal entry above remains a compatibility entry (one-time redirect).
        StaffPortalShell::register();
        // Dedicated (non-wp-admin) Management Portal for Organization Managers and
        // Clinic Managers. Authority is durable Organization/Clinic membership +
        // CPMS capabilities; no WordPress business role is read.
        ManagementPortalShell::register();

        if (self::$booted) {
            return;
        }
        self::$booted = true;

        // N1 — WordPress فایل افزونه را **پیش از** اجرای هوکِ فعال‌سازی، از طریقِ
        // `plugin_sandbox_scrape()` در `activate_plugin()` لود می‌کند (هستهٔ 7.1.3،
        // `wp-admin/includes/plugin.php`) و همان‌جا `WP_SANDBOX_SCRAPING` تعریف
        // می‌شود؛ یعنی این boot() در همان درخواستِ فعال‌سازی، قبل از
        // `App::activate()` اجرا می‌شود. اگر اینجا نقش‌ها ثبت شوند، فعال‌سازیِ
        // ردشده (موتورِ دیتابیسِ پشتیبانی‌نشده) باقی‌ماندهٔ ۵ نقش روی سایت
        // می‌گذارد — دقیقاً همان ردی که N1 باید صفر نگهش دارد. پس در همان
        // includeِ sandbox ثبتِ نقش به `activate()` موکول می‌شود (که در مسیرِ
        // مجاز خودش `RolesAndCapabilities::register()` را صدا می‌زند). هر
        // درخواستِ عادی — از جمله retry حالت بازیابی برای افزونهٔ فعال که
        // نقش‌ها از قبل در Optionها ماندگارند — رفتارِ امروز را نگه می‌دارد.
        if ( ! ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) ) {
            $roles  = wp_roles();
            $use_db = $roles->use_db;
            if ( \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() ) {
                $roles->use_db = false;
            }
            try {
                RolesAndCapabilities::register();
            } finally {
                $roles->use_db = $use_db;
            }
        }

        // Phase 1A — Item 3: محدودسازی نرخ ورود. پیش از این هیچ کنترل
        // Bruteforce ای روی wp-login و احراز هویت REST وجود نداشت.
        self::loginRateLimiter()->register();
        self::patient_session_scope()->register_hooks();
        self::patient_credential_guard()->register_hooks();

        add_filter('rest_request_before_callbacks', [RestClinicContext::class, 'beforeCallbacks'], 10, 3);
        // Phase 11 Slice 6 — the reception cancel route owns its trusted Clinic +
        // operational Location exclusively from the server-side reception scope:
        // raw `clinic_id`/`location_id` request parameters are removed for that
        // ONE route before authority establishment (priority 1 < the binder's
        // 10), so a raw selector can neither create/switch scope nor collide
        // with the trusted header scope. Every other route keeps the established
        // RestClinicContext behaviour unchanged.
        add_filter(
            'rest_request_before_callbacks',
            [ReceptionPortalController::class, 'reception_cancel_ignore_scope_selectors'],
            1,
            3
        );
        // Phase 11 Slice 7 — the same narrow, route-local rule for the reception
        // reschedule route: it derives trusted Clinic + operational Location from
        // the server-side reception scope only, so raw `clinic_id`/`location_id`
        // request parameters are removed for that ONE route before authority
        // establishment. RestClinicContext itself stays untouched.
        add_filter(
            'rest_request_before_callbacks',
            [ReceptionPortalController::class, 'reception_reschedule_ignore_scope_selectors'],
            1,
            3
        );
        // Keep the route-specific denial metadata hook alive across REST server resets in WP tests.
        add_filter(
            'rest_request_before_callbacks',
            [ new DoctorPortalController( new \ClinicCore\Infrastructure\Repository\MembershipRepository( self::db() ) ), 'handwriting_location_denial' ],
            11,
            3
        );
        add_filter('rest_request_after_callbacks', [RestClinicContext::class, 'afterCallbacks'], 10, 3);
        // Early scope-binder denials short-circuit before the route callback;
        // mirror their mandatory audit on the final response (idempotent with
        // the controller-level denial via a per-request marker).
        add_filter(
            'rest_post_dispatch',
            [ new DoctorPortalController( new \ClinicCore\Infrastructure\Repository\MembershipRepository( self::db() ) ), 'handwriting_post_dispatch' ],
            10,
            3
        );

        // Phase 17 profiling (measurement only): request-level bounded markers.
        // Each callback self-guards on the server-side flag, so disarmed requests
        // pay one memoized check and observe zero behavior change. `mark_api_init`
        // runs first (@1) so the init segment includes route registration and the
        // migration check; `attach_profile` runs last (@999) so the dispatch segment
        // includes permission + handler + serialization.
        add_action( 'rest_api_init', [RequestProfiler::class, 'mark_api_init'], 1 );
        add_filter( 'rest_pre_dispatch', [RequestProfiler::class, 'mark_dispatch'], 1, 3 );
        add_filter( 'rest_post_dispatch', [RequestProfiler::class, 'attach_profile'], 999, 3 );

        add_action(
            'rest_api_init',
            static function (): void {
				( new HealthController() )->register_routes();
				( new OtpController( self::otpService() ) )->register_routes();
				( new SmsController( self::smsService() ) )->register_routes();
				( new \ClinicCore\Rest\RecallController( self::recall_service(), self::recall_access() ) )->register_routes();
				( new BookingController( self::bookingService(), self::patient_session_scope() ) )->register_routes();
				( new PatientController( self::patientService(), self::patient_access(), self::patient_binding_promoter(), self::patient_registration_service() ) )->register_routes();
				( new QueueController( self::visitService() ) )->register_routes();
				( new ScheduleController( self::scheduleService() ) )->register_routes();
				( new ClinicalController( self::clinicalService() ) )->register_routes();
				( new FilesController( self::medicalFileService() ) )->register_routes();
				( new ClinicianPhotoController( self::clinician_photo_service() ) )->register_routes();
				// P2-028 — پیش‌نمایشِ نشانِ مطب؛ عمداً عمومی نیست (مجموعهٔ Routeهای Public قفل شده است).
				( new \ClinicCore\Rest\PracticeLogoController( \ClinicCore\Application\Appearance\ClinicLogoService::create() ) )->register_routes();
				( new FinanceController( self::financeService() ) )->register_routes();
				( new HandwritingController( self::handwritingService() ) )->register_routes();
				( new NotificationsController( self::notificationService() ) )->register_routes();
				// Iran V1 — doctor-managed visit pricing.
				// R1 (1.0): staff messaging REST is NOT registered while the line hides
				// the module, so every role (administrator included) gets rest_no_route.
				if ( StaffPortalShell::STAFF_MESSAGING_AVAILABLE ) {
					( new MessagingController( self::staff_messaging_service() ) )->register_routes();
				}
				( new VisitPricingController( self::visit_pricing_service() ) )->register_routes();
				( new ReportsController( self::reportService(), self::exportService() ) )->register_routes();
				( new DoctorPortalController( new \ClinicCore\Infrastructure\Repository\MembershipRepository( self::db() ) ) )->register_routes();
				// Phase 11 Slices 1–5 — Staff Portal reception boundary (stricter contract lives there).
				( new ReceptionPortalController( new \ClinicCore\Infrastructure\Repository\MembershipRepository( self::db() ), new \ClinicCore\Infrastructure\Repository\AppointmentRepository( self::db() ), new \ClinicCore\Infrastructure\Repository\SlotRepository( self::db() ) ) )->register_routes();
				// Phase 12 Slices 1–5 — Staff Portal finance boundary. Slice 3 adds the
				// InvoiceRepository the capture guard needs to load the PERSISTED
				// invoice; Slice 4 adds the paid board + portal checkout, which
				// delegates to self::visitService() (no second checkout engine);
				// Slice 5 adds the PaymentRepository the read-only receipt needs to
				// prove the durable settlement from its captured payment rows, plus
				// the PatientRepository it re-reads through to prove the persisted
				// patient is the Visit's patient inside the trusted Clinic before
				// any display identity is rendered.
				// Every mutation delegates to the existing services unchanged.
				( new FinancePortalController( new MembershipRepository( self::db() ), new VisitRepository( self::db() ), new InvoiceRepository( self::db() ), new PaymentRepository( self::db() ), new PatientRepository( self::db() ) ) )->register_routes();
				// Endpointهای فازهای بعد (F8+) — مطابق API Contract.
			}
        );

        // Cron: اولویت با Cron OS-level (bin/cpms jobs tick) — WP-Cron به‌عنوان Fallback
        self::register_cron_schedules();
        // CPMS Classic Admin UX (E) — ثبتِ idempotentِ رویداد در بارگذاریِ افزونه.
        //
        // این فراخوانی **عمداً** در `boot()` می‌ماند (همان رفتارِ main): قراردادِ
        // fast-wake (`JobFastWakeContractRedTest::testRecurringMinuteTickRemains…`)
        // ثابت می‌کند که پس از بارگذاریِ افزونه رویدادِ دقیقه‌ایِ صف ثبت است.
        // حذفِ آن از boot آن قرارداد را شکست، پس برگردانده شد.
        //
        // هزینه: `ensure_scheduled()` فقط یک خواندنِ Optionِ autoload‌شدهٔ `cron`
        // است و **فقط** وقتی رویداد غایب باشد می‌نویسد؛ بنابراین درخواستِ عمومیِ
        // سالم هیچ نوشتنی در cron انجام نمی‌دهد. هیچ Jobی اجرا نمی‌شود.
        //
        // N1/F1: در طولِ includeِ آزمایشیِ `plugin_sandbox_scrape()` در
        // `activate_plugin()` (پیش از اجرای `App::activate()`) زمان‌بندی انجام
        // نمی‌شود تا فعال‌سازیِ ردشده هیچ رویدادِ `cpms_jobs_tick` روی سایت نگذارد؛
        // مسیرِ فعال‌سازیِ مجاز خودش در `activate()` آن را ثبت می‌کند و هر درخواستِ
        // عادیِ دیگر (غیرِ sandbox) مثل قبل اجرا می‌شود.
        self::ensure_boot_cron();

        // ترمیمِ خودکارِ سمتِ مدیریت (throttle‌شده، حداکثر یک‌بار در ساعت):
        // فقط **شکست** لاگ می‌شود. ثبتِ یک «ترمیمِ موفق» در این مسیرِ خودکار
        // نویز است: روی نصبِ تازه، `admin_init` پیش از کدِ فعال‌سازی اجرا
        // می‌شود، رویداد را می‌سازد و هر سایتِ تازه یک ردیفِ عملیاتیِ
        // «غیرپیش‌فرض» می‌گرفت (که مثلاً پیش‌پروازِ سایتِ یک‌بارمصرف را نقض
        // می‌کند). مشاهده‌پذیریِ حالتِ عادی از صفحهٔ سلامت/صف می‌آید و ثبتِ
        // موفقیت فقط در مسیرِ صریح و کاربر-آغازشدهٔ `admin_post_cpms_cron_repair`
        // انجام می‌شود.
        $cron_self_heal = static function (): void {
            if ( \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() ) {
                return;
            }
            $result = CronScheduleRepair::self_heal_in_admin_result();

            if ( CronScheduleRepair::RESULT_FAILED === $result ) {
                $context = [
                    'hook'       => CronScheduleRepair::HOOK,
                    'recurrence' => CronScheduleRepair::RECURRENCE,
                    'result'     => $result,
                ];
                self::op()->warning( 'CPMS_CRON_SCHEDULE_REPAIR_FAILED', $context );
            }
        };
        add_action( 'admin_init', $cron_self_heal, 20 );

        add_action('cpms_jobs_tick', static function (): void {
            self::runTick(20);
        });

        // Phase 17 — fast wake (autonomous fast-start path). One installation-wide
        // single event, requested by `JobQueue::enqueue()` after the job row is
        // committed. Same `App::runTick()` lock/claim machinery as the recurring
        // trigger; the minute-cadenced `cpms_jobs_tick` above is NOT changed and
        // stays the recovery/fallback trigger on hosts where the spawn cannot run.
        add_action(
            JobWake::HOOK,
            static function (): void {
                self::runTick( self::WAKE_TICK_LIMIT );
            }
        );

        // Migration خودکار و ایمن (idempotent) — هنگام admin_init و rest_api_init
        add_action('admin_init', static function (): void {
            self::ensureMigrated();
        });
        add_action('rest_api_init', static function (): void {
            self::ensureMigrated();
        });

        // N1 — اعلانِ مدیریتیِ «موتورِ دیتابیسِ پشتیبانی‌نشده» وقتی ensureMigrated()
        // مهاجرت را fail-closed رد کرده است (صفحهٔ سلامت سیستم دست‌نخورده می‌ماند).
        add_action( 'admin_notices', [ self::class, 'render_unsupported_engine_notice' ] );
        add_action( 'network_admin_notices', [ self::class, 'render_unsupported_engine_notice' ] );
        add_action( 'admin_notices', [ self::class, 'render_migration_failure_notice' ] );
        add_action( 'network_admin_notices', [ self::class, 'render_migration_failure_notice' ] );
        RuntimeSchemaGate::register();

        // F10 — به‌روزرسانی امن (ADR-0029): فقط slug خودمان؛ کش‌شده؛ بدون شبکه در
        // صفحات عادی. صحت sha256 بسته پیش از نصب (upgrader_pre_download).
        $updateBridge = self::wpUpdateBridge();
        add_filter('pre_set_site_transient_update_plugins', [$updateBridge, 'injectUpdatePlugins']);
        add_filter('plugins_api', [$updateBridge, 'injectPluginInfo'], 10, 3);
        add_filter('upgrader_pre_download', [$updateBridge, 'verifyPackageBeforeInstall'], 10, 4);

        // Correlation helperها (cpms_request_id/cpms_session_id) در فایل اصلی
        // افزونه تعریف می‌شوند — خارج از boot تا در همه Contextها (CLI، Test،
        // درخواست‌های زودهنگام) قطعاً موجود باشند.

        // Coexistence with a third-party wp-admin lock-down policy (WooCommerce):
        // one scoped filter callback, allowlist + existing page capability only.
        WooCommerceAdminAccess::register();

        // Admin UX — منوی Top-Level «مدیریت مطب» + داشبورد + IA (Chunk A)
        CpmsAdminMenu::register();
        CpmsAssets::register(); // Chunk F — assets اسکوپ‌شدهٔ صفحات CPMS (CSS/JS محلی، فقط در صفحات CPMS)
        \ClinicCore\Admin\OrgManagerAssets::register(); // B-3 — stylesheet اختصاصیِ صفحاتِ مدیریت سازمان (بیرونِ allowlistِ CpmsAssets، طبق قرارداد)
        CpmsSetupWizard::register(); // Chunk B — راه‌اندازی گام‌به‌گام (self-service, resumable)
        CpmsActivationRedirect::register(); // Phase 3 — one-shot safe redirect to the wizard on the literal post-activation landing (plugins.php only)
        StaffManagementPage::register(); // Chunk C — کاربران و دسترسی‌ها (staff/user management)
        FirstPracticeSetupPage::register(); // Custom Role Slice 3A — راه‌اندازی اولیهٔ مطب (one-shot first-practice bootstrap)
        \ClinicCore\Admin\OrganizationManagerPage::register(); // ADR-0031 extension — Organization-scoped provisioning
        \ClinicCore\Admin\ClinicManagementPage::register(); // Post-onboarding — Clinic settings & lifecycle (Organization-scoped, history-preserving)
        LocationAdminPage::register(); // Phase 4 — شعبه‌ها (Location master data: create + name/timezone update)

        SettingsAdmin::register();
        \ClinicCore\Admin\PracticeSettingsP2::register(); // P2-028 — ذخیرهٔ «پرونده و فایل‌ها» / «مالی» / «ظاهر» (admin_post + nonce)
        // 067 — بخش «چاپ اسناد»: کلیدهای print.* از DEFAULTS خوانده می‌شوند؛
        // رندر با فرمِ عمومی ClinicSettingsPage و نوشتن با ClinicSettingsService.
        \ClinicCore\Application\Clinic\ClinicSettingsService::register_group(
            'print',
            array(
                'label'       => 'چاپ اسناد',
                'description' => 'اندازهٔ کاغذ و سربرگ و پانوشتِ نسخهٔ چاپی و رسید مالی، برای همین مطب.',
                'fields'      => array(
                    'print.paper'     => array(
                        'label' => 'اندازهٔ کاغذ',
                        'type'  => 'enum',
                        'enum'  => array( 'A4', 'A5' ),
                        'help'  => 'اندازهٔ کاغذِ چاپِ نسخهٔ نوشتاری و رسید مالی.',
                    ),
                    'print.rx_header' => array(
                        'label'      => 'سربرگ نسخهٔ چاپی',
                        'type'       => 'text',
                        'max_length' => 200,
                        'help'       => 'متنِ بالای نسخه؛ خالی بماند سربرگِ اضافه چاپ نمی‌شود.',
                    ),
                    'print.rx_footer' => array(
                        'label'      => 'پانوشت نسخهٔ چاپی',
                        'type'       => 'text',
                        'max_length' => 200,
                        'help'       => 'متنِ زیرِ نسخه، پیش از خطِ ثبتِ رویدادنگاری؛ خالی بماند چاپ نمی‌شود.',
                    ),
                    'print.rc_header' => array(
                        'label'      => 'سربرگ رسید',
                        'type'       => 'text',
                        'max_length' => 200,
                        'help'       => 'متنِ بالای رسیدِ چاپی؛ خالی بماند سربرگِ اضافه چاپ نمی‌شود.',
                    ),
                    'print.rc_footer' => array(
                        'label'      => 'پانوشت رسید',
                        'type'       => 'text',
                        'max_length' => 200,
                        'help'       => 'متنِ زیرِ رسیدِ چاپی؛ خالی بماند چاپ نمی‌شود.',
                    ),
                ),
            )
        );
        \ClinicCore\Admin\ClinicSettingsPage::register(); // P1 — نویسندهٔ مشترک تنظیمات مطب (اطلاعات مطب/نوبت‌دهی) + نقطهٔ توسعهٔ بسته‌های بعدی
        SystemPage::register();
        ClinicianAdminPage::register(); // ADR-0031 / Part 2 — Setup UI پزشک + برنامه هفتگی
        RoleCapabilitiesPage::register(); // ADR-0030 / Part 1 — مدیریت دسترسی نقش‌ها
        FinanceDelegationPage::register(); // 2026-10-15 — واگذاری محدود مالی حساس (Clinic-scoped، قابل بازگردانی، ممیزی‌شده)
        CustomRoleDefinitionsPage::register(); // Custom Role Slice 2 — نقش‌های سفارشی Clinic-local (تعریف/نام/مجوزها)
        PatientPortalPage::register(); // ADR-0030 / Part 1 — مقصد بیمار بعد از OTP
        PrescriptionPrintPage::register(); // ADR-0031 / Part 2 — چاپ نسخه (P12)
        SmsSettingsPage::register();
        \ClinicCore\Admin\P3PracticeSettings::register();
        SecretaryQueuePage::register();
        SecretaryFinancePage::register();
        \ClinicCore\Admin\ReportsAdminPage::register();
        DoctorDashboardPage::register();
        \ClinicCore\Admin\RecallPanel::register();
        // CPMS-20261224-059 (box F) — the Clinic-wide holiday calendar handlers.
        \ClinicCore\Admin\ClinicHolidayPage::register();
        DoctorHandwritingPage::register();
        PatientAdminPage::register(); // Chunk G — Patient Management Entry (operational, capability-driven)
        \ClinicCore\Admin\ClinicReceptionRecoveryPage::register(); // Classic V1 — reception recovery (clinician-location assignment, Persian, Clinic-local)
        PublicShortcodeAdminPage::register(); // Classic shortcode helper (manage_options + authorized Clinic selector)
    }

    private static function ensure_boot_cron(): void {
        if ( ! ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) && ! \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() ) {
            CronScheduleRepair::ensure_scheduled();
        }
    }

    public static function activate( bool $network_wide = false ): void
    {
        // N1 — پیش‌بررسیِ موتورِ دیتابیس باید **اولین** کارِ فعال‌سازی باشد:
        // قبل از ثبتِ نقش‌ها، قبل از مهاجرت‌ها، قبل از هر اثرِ جانبیِ
        // Option/Cron/Storage. روی موتورِ پشتیبانی‌نشده (مثلاً MariaDB 11.8.6)
        // فعال‌سازی با wp_die خوانا رد می‌شود و افزونه غیرفعال می‌ماند — بدونِ
        // هیچ ردی. مهاجرت 0027 همچنان گاردِ دفاع‌عمقیِ خودش را دارد (دست‌نخورده).
        $compatibility = self::database_compatibility();
        if ( (bool) ( $compatibility['supported'] ?? false ) !== true ) {
            self::refuse_activation( $compatibility );

            return;
        }

        RolesAndCapabilities::register();
        self::db(); // lazy init برای migrate
        self::migrations()->migrate();
        self::ensurePrivateStorage();
        // C — راه‌اندازیِ صریحِ ریشه‌های **فعال** (بدونِ وابستگی به legacy و
        // بدونِ ClinicScope). اگر میزبان اجازهٔ ساخت ندهد، خطا ثبت می‌شود و
        // صفحهٔ سلامت آن را مسدودکننده گزارش می‌کند (نه «اختیاری»).
        self::initialize_private_storage( true );

        // فقط زمان‌بندی — هیچ Jobی در activation اجرا نمی‌شود.
        // بازه باید **قبل** از زمان‌بندی ثبت شود، وگرنه `cpms_minute` ناشناخته
        // است و `wp_schedule_event()` شکست می‌خورد (پیش‌تر در `boot()` ثبت
        // می‌شد که در درخواستِ فعال‌سازی هنوز اجرا نشده است).
        self::register_cron_schedules();
        CronScheduleRepair::ensure_scheduled();

        self::op()->info('CPMS_ACTIVATED');
        self::scheduleRecurringJobs();

        // Phase 3 — arm the one-shot, Administrator-only first-run redirect.
        // Side-effect-free beyond a short-lived transient: see
        // CpmsActivationRedirect for every safety gate (network-wide/bulk/
        // CLI/REST/cron activation, no identifiable human admin, etc.).
        CpmsActivationRedirect::flag_activation( $network_wide );
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook('cpms_jobs_tick');
    }

    // ================= N1 — پیش‌بررسیِ موتورِ دیتابیس =================

    /**
     * پیش‌بررسیِ واحدِ موتورِ دیتابیس — هم برای activate()، هم برای
     * ensureMigrated() و هم برای گیتِ زمانِ اجرا (RuntimeSchemaGate).
     * شواهد را یک‌بار در هر درخواست در حافظهٔ همان درخواست نگه می‌دارد
     * (هیچ کشِ بین-درخواستی در Option/Transient/Object-Cache نوشته نمی‌شود)
     * و تصمیم را از {@see DatabaseCompatibilityGate::check()} می‌گیرد؛ یعنی
     * همان مجموعهٔ مجازِ مهاجرت 0027 — نه بازتر، نه بسته‌تر.
     *
     * seam تستی: حتی اگر probe در حافظه باشد، فقط زیرِ زمانِ اجرای واقعیِ تستِ
     * CLI خوانده می‌شود؛ در هر محیطِ تولیدی نادیده گرفته می‌شود.
     *
     * @return array<string, mixed>
     */
    private static function database_compatibility(): array {
        if ( self::$db_compatibility === null ) {
            if ( self::$db_compatibility_probe !== null && self::is_test_seam_runtime_active() ) {
                self::$db_compatibility = (array) ( self::$db_compatibility_probe )();
            } else {
                self::$db_compatibility = self::read_database_compatibility();
            }
        }

        return self::$db_compatibility;
    }

    /**
     * آیا موتورِ دیتابیسِ فعلی در مجموعهٔ مجازِ تأییدشده است؟
     */
    public static function is_database_engine_supported(): bool {
        return (bool) ( self::database_compatibility()['supported'] ?? false ) === true;
    }

    /**
     * تصمیمِ متمرکزِ گیتِ زمانِ اجرا (F2):
     * فقط وقتی `true` برمی‌گرداند که **هم‌زمان** (الف) موتورِ دیتابیس با شواهدِ
     * خوانا خارج از مجموعهٔ مجاز شناسایی شده باشد و (ب) مهاجرتِ اعمال‌نشده واقعاً
     * در انتظار باشد.
     *
     *  - اگر schema از قبل به‌روز باشد: `false` (مسیرهای زمانِ اجرا باز می‌مانند
     *    و فقط اعلانِ مدیریتی ثبت می‌شود).
     *  - اگر شواهدِ نسخه ناخوانا/مخدوش باشد: `false` (زمانِ اجرا مسدود نمی‌شود؛
     *    فقط لاگِ عملیاتیِ throttled ثبت می‌شود؛ فعال‌سازی همچنان fail-closed می‌ماند).
     */
    public static function is_runtime_blocked_by_pending_schema(): bool {
        $compatibility   = self::database_compatibility();
        $evidence_status = self::runtime_evidence_status( $compatibility );

        if ( $evidence_status === DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED ) {
            return false;
        }

        if ( $evidence_status === DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE ) {
            self::report_unreadable_database_evidence( $compatibility );

            return false;
        }

        self::report_unsupported_database_engine( $compatibility );

        return self::has_pending_migrations_memoized();
    }

    private static function has_pending_migrations_memoized(): bool {
        if ( self::$pending_migrations_memo === null ) {
            self::$pending_migrations_memo = self::migrations()->has_pending_migrations();
        }

        return self::$pending_migrations_memo;
    }

    /**
     * استخراجِ وضعیتِ شواهدِ زمانِ اجرا از خروجیِ پیش‌بررسی (سازگار با probeهای ۴کلیدی).
     *
     * @param array<string, mixed> $result خروجیِ database_compatibility().
     */
    private static function runtime_evidence_status( array $result ): string {
        $tagged = $result['runtime_evidence'] ?? null;
        if ( is_string( $tagged ) && in_array(
            $tagged,
            [
                DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED,
                DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED,
                DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE,
            ],
            true
        ) ) {
            return $tagged;
        }

        if ( (bool) ( $result['supported'] ?? false ) === true ) {
            return DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED;
        }

        $engine  = is_string( $result['engine'] ?? null ) ? $result['engine'] : DatabaseCompatibilityGate::ENGINE_UNKNOWN;
        $version = is_string( $result['version'] ?? null ) ? trim( $result['version'] ) : '';
        if ( in_array( $engine, [ DatabaseCompatibilityGate::ENGINE_MARIADB, DatabaseCompatibilityGate::ENGINE_MYSQL ], true )
            && 1 === preg_match( '/\A(?:5\.5\.5-)?\d+\.\d+\.\d+/', $version ) ) {
            return DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED;
        }

        return DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNREADABLE;
    }

    /**
     * خواندنِ واقعیِ شواهد — همان کوئری و همان اعتبارسنجیِ مهاجرت 0027
     * (`SELECT VERSION(), @@version_comment`؛ رشته‌نبودن/نبودِ فیلدها =
     * fail-closed با نتیجهٔ «هویت در دسترس نیست»).
     *
     * @return array{supported: bool, engine: string, version: string, reason: string, runtime_evidence: string}
     */
    private static function read_database_compatibility(): array {
        $server = self::db()->fetchRow( 'SELECT VERSION() AS SERVER_VERSION, @@version_comment AS VERSION_COMMENT' );
        if ( $server === null
            || ! isset( $server['SERVER_VERSION'], $server['VERSION_COMMENT'] )
            || ! is_string( $server['SERVER_VERSION'] )
            || ! is_string( $server['VERSION_COMMENT'] ) ) {
            return DatabaseCompatibilityGate::unavailable_evidence();
        }

        return DatabaseCompatibilityGate::check( $server['SERVER_VERSION'], $server['VERSION_COMMENT'] );
    }

    /**
     * خاتمهٔ فعال‌سازیِ ردشده — پیامِ خوانا با موتور/نسخهٔ شناسایی‌شده و
     * مجموعهٔ پذیرفته‌شده (واژگانِ عینِ مهاجرت 0027) + back link.
     *
     * هستهٔ وردپرس گزینهٔ active_plugins را **بعد از** هوکِ فعال‌سازی می‌نویسد
     * (7.1.3 `activate_plugin()`)، پس wp_die اینجا یعنی افزونه غیرفعال می‌ماند.
     * escape/nl2br اینجا انجام می‌شود تا متنِ ساخت‌یافته در gate خالص بماند.
     *
     * @param array<string, mixed> $result خروجیِ database_compatibility().
     */
    private static function refuse_activation( array $result ): void {
        wp_die(
            nl2br( esc_html( DatabaseCompatibilityGate::activation_refusal_message( $result ) ) ),
            'CPMS — activation refused',
            [ 'back_link' => true ]
        );
    }

    /**
     * پیش‌شرطِ خالصِ مجازبودنِ seamهای `*_for_tests`:
     * ۱. فقط زیرِ `cli` (هیچ درخواستِ وب در تولید اجازه ندارد)؛
     * ۲. فقط وقتی زمانِ اجرای تست واقعاً بارگذاری شده باشد (`PHPUnit\Framework\TestCase`
     *    یا `WP_TESTS_DOMAIN`) — هیچ وابستگی‌ای به `WP_ENVIRONMENT_TYPE` یا `WP_DEBUG` نیست؛
     * ۳. فایلِ فراخوانندهٔ مستقیم (`realpath`) باید واقعاً داخلِ درختِ `tests/` افزونه
     *    باشد (صرفِ جعلِ `namespace ClinicCore\Tests\...` بیرون از `tests/` کافی نیست،
     *    و در بستهٔ تولیدی که پوشهٔ `tests/` ندارد همیشه `false` است)؛ و اگر فراخوانی از
     *    کلاس باشد، فضای نامِ آن هم نمی‌تواند کلاسِ تولیدیِ `ClinicCore\` بیرون از `Tests\` باشد.
     */
    public static function can_use_test_seam_frame(
        string $sapi,
        bool $has_test_runtime,
        ?string $caller_class,
        ?string $caller_file,
        string $tests_root
    ): bool {
        if ( $sapi !== 'cli' || ! $has_test_runtime ) {
            return false;
        }

        if ( $tests_root === '' || ! is_string( $caller_file ) || $caller_file === '' ) {
            return false;
        }

        $resolved_caller = realpath( $caller_file );
        $resolved_root   = realpath( $tests_root );
        if ( ! is_string( $resolved_caller ) || ! is_string( $resolved_root ) ) {
            return false;
        }

        if ( ! str_starts_with( $resolved_caller, rtrim( $resolved_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) {
            return false;
        }

        if ( is_string( $caller_class ) && $caller_class !== ''
            && str_starts_with( $caller_class, 'ClinicCore\\' )
            && ! str_starts_with( $caller_class, 'ClinicCore\\Tests\\' ) ) {
            return false;
        }

        return true;
    }

    private static function is_test_seam_runtime_active(): bool {
        return PHP_SAPI === 'cli'
            && ( class_exists( \PHPUnit\Framework\TestCase::class, false ) || defined( 'WP_TESTS_DOMAIN' ) );
    }

    private static function assert_test_seam_allowed(): void {
        $frames       = ( new \Exception() )->getTrace();
        $caller_file  = isset( $frames[1]['file'] ) && is_string( $frames[1]['file'] ) ? $frames[1]['file'] : null;
        $caller_class = isset( $frames[2]['class'] ) && is_string( $frames[2]['class'] ) ? $frames[2]['class'] : null;
        $tests_root   = dirname( __DIR__, 2 ) . '/tests';

        if ( ! self::can_use_test_seam_frame(
            PHP_SAPI,
            self::is_test_seam_runtime_active(),
            $caller_class,
            $caller_file,
            $tests_root
        ) ) {
            throw new \LogicException( 'CPMS test seams cannot be invoked outside the test suite.' );
        }
    }

    /**
     * @internal فقط برای تست‌ها — جایگزینِ شواهدِ موتورِ دیتابیس (null = مسیرِ واقعی).
     *
     * @param (\Closure():(array<string, mixed>))|null $probe
     */
    public static function set_db_compatibility_probe_for_tests( ?\Closure $probe ): void {
        self::assert_test_seam_allowed();
        self::$db_compatibility_probe  = $probe;
        self::$db_compatibility        = null;
        self::$pending_migrations_memo = null;
    }

    /**
     * @internal فقط برای تست‌ها — بازنشانیِ کلِ وضعیتِ N1/F2 (probe + memo + اعلان
     * + نشانگرهای throttleِ لاگ) تا تست‌ها به هم نشت نکنند.
     */
    public static function reset_database_compatibility_state_for_tests(): void {
        self::assert_test_seam_allowed();
        self::$db_compatibility_probe  = null;
        self::$db_compatibility        = null;
        self::$unsupported_engine      = null;
        self::$pending_migrations_memo = null;
        if ( function_exists( 'delete_transient' ) ) {
            delete_transient( self::DB_ENGINE_LOG_THROTTLE );
            delete_transient( self::DB_EVIDENCE_LOG_THROTTLE );
        }
    }

    /**
     * @internal فقط برای تست‌ها — runner موقت برای آزمون مرز شکست مهاجرت.
     */
    public static function set_migrations_for_tests( ?MigrationRunner $runner ): void {
        self::assert_test_seam_allowed();
        self::$migrations = $runner;
        unset( self::$singleton_pids['migrations'] );
        if ( $runner !== null ) {
            self::singleton_pid_record( 'migrations' );
        }
    }

    /**
     * @internal فقط برای تست‌ها — بازنشانیِ throttle و اعلانِ شکست مهاجرت.
     */
    public static function reset_migration_failure_state_for_tests(): void {
        self::assert_test_seam_allowed();
        self::$migration_failure_reported = false;
        delete_transient( self::MIGRATION_FAILURE_LOG_THROTTLE );
        delete_transient( self::MIGRATION_FAILURE_NOTICE );
    }

    /**
     * گزارشِ «موتورِ پشتیبانی‌نشده» در مسیرِ ensureMigrated()/RuntimeSchemaGate:
     *  - نتیجه را برای اعلانِ admin_notices/network_admin_noticesِ همین درخواست
     *    نگه می‌دارد (بدونِ نوشتنِ Option؛ دقیق و بدون کهنگی)؛
     *  - یک ردیفِ OpLog در هر پنجرهٔ throttle می‌نویسد (CPMS_DB_ENGINE_UNSUPPORTED، بدون هیچ PHI).
     *
     * @param array<string, mixed> $result خروجیِ database_compatibility().
     */
    private static function report_unsupported_database_engine( array $result ): void {
        self::$unsupported_engine = $result;

        if ( function_exists( 'get_transient' ) && false !== get_transient( self::DB_ENGINE_LOG_THROTTLE ) ) {
            return;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::DB_ENGINE_LOG_THROTTLE, 1, self::DB_ENGINE_LOG_WINDOW );
        }

        try {
            self::op()->warning(
                'CPMS_DB_ENGINE_UNSUPPORTED',
                [
                    'engine'  => is_string( $result['engine'] ?? null ) ? $result['engine'] : DatabaseCompatibilityGate::ENGINE_UNKNOWN,
                    'version' => is_string( $result['version'] ?? null ) ? $result['version'] : '',
                ]
            );
        } catch ( \Throwable $e ) {
            // ثبتِ Log عملیاتی هرگز نباید درخواست را بشکند (همان قرارداد OpLogger).
            unset( $e );
        }
    }

    /**
     * گزارشِ throttled وقتی شواهدِ نسخهٔ دیتابیس در زمانِ اجرا ناخوانا/مخدوش است
     * (زمانِ اجرا مسدود نمی‌شود؛ هیچ دادهٔ بیمار/کاربر ثبت نمی‌شود).
     *
     * @param array<string, mixed> $result خروجیِ database_compatibility().
     */
    private static function report_unreadable_database_evidence( array $result ): void {
        if ( function_exists( 'get_transient' ) && false !== get_transient( self::DB_EVIDENCE_LOG_THROTTLE ) ) {
            return;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( self::DB_EVIDENCE_LOG_THROTTLE, 1, self::DB_ENGINE_LOG_WINDOW );
        }

        try {
            self::op()->warning(
                'CPMS_DB_ENGINE_EVIDENCE_UNREADABLE',
                [
                    'reason' => is_string( $result['reason'] ?? null ) ? $result['reason'] : 'unreadable',
                ]
            );
        } catch ( \Throwable $e ) {
            unset( $e );
        }
    }

    /**
     * اعلانِ مدیریتیِ N1 — فقط برای مدیران، فقط وقتی در همین درخواستِ
     * مدیریتی موتورِ پشتیبانی‌نشده دیده شده باشد. صفحهٔ سلامتِ موجود
     * (admin.php?page=cpms-system) دست‌نخورده باقی می‌ماند و مرجعِ کامل است.
     */
    public static function render_unsupported_engine_notice(): void {
        $result = self::$unsupported_engine;
        if ( $result === null ) {
            return;
        }
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $version  = is_string( $result['version'] ?? null ) ? $result['version'] : '';
        $engine   = is_string( $result['engine'] ?? null ) ? $result['engine'] : DatabaseCompatibilityGate::ENGINE_UNKNOWN;
        $detected = $version !== '' ? $version : $engine;

        printf(
            '<div class="notice notice-error"><p><strong>CPMS:</strong> سرور دیتابیس این سایت پشتیبانی نمی‌شود (شناسایی‌شده: %s). مهاجرت‌های جدید تا اصلاحِ سرور اجرا نمی‌شوند و پیامِ خطا از مسیرِ مدیریتی حذف شده است. مجموعهٔ پذیرفته‌شده: %s. جزئیات کامل در <a href="%s">صفحهٔ سلامت سیستم</a>.</p></div>',
            esc_html( $detected ),
            esc_html( DatabaseCompatibilityGate::ACCEPTED_SET_WORDING ),
            esc_url( admin_url( 'admin.php?page=cpms-system' ) )
        );
    }

    /**
     * ثبتِ شکست مهاجرت بدونِ شکستنِ درخواست‌های عادی.
     */
    private static function report_migration_failure( \Throwable $exception ): void {
        try {
            $exception_class = get_class( $exception );
            $notice          = [
                'text'            => 'مهاجرت ناموفق بود؛ سایت با نسخهٔ فعلی ادامه می‌دهد.',
                'exception_class' => $exception_class,
            ];
            set_transient(
                self::MIGRATION_FAILURE_NOTICE,
                $notice,
                defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400
            );

            if ( self::$migration_failure_reported ) {
                return;
            }
            self::$migration_failure_reported = true;

            if ( false !== get_transient( self::MIGRATION_FAILURE_LOG_THROTTLE ) ) {
                return;
            }
            set_transient( self::MIGRATION_FAILURE_LOG_THROTTLE, 1, self::DB_ENGINE_LOG_WINDOW );

            $context = [
                'exception_class' => $exception_class,
            ];

            self::op()->error( 'CPMS_MIGRATION_FAILURE', $context );
        } catch ( \Throwable $reporting_error ) {
            unset( $reporting_error );
        }
    }

    /**
     * اعلان شکست مهاجرت برای مدیران افزونه.
     */
    public static function render_migration_failure_notice(): void {
        $notice = get_transient( self::MIGRATION_FAILURE_NOTICE );
        if ( ! is_array( $notice ) ) {
            return;
        }
        if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $text            = is_string( $notice['text'] ?? null ) ? $notice['text'] : '';
        $exception_class = is_string( $notice['exception_class'] ?? null )
            ? $notice['exception_class']
            : '';
        if ( $text === '' ) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>CPMS:</strong> %s %s</p></div>',
            esc_html( $text ),
            esc_html( $exception_class )
        );
    }


    /**
     * بازهٔ یک‌دقیقه‌ایِ CPMS در `cron_schedules`.
     *
     * @param array<string, array<string, mixed>> $schedules بازه‌های ثبت‌شدهٔ WordPress.
     * @return array<string, array<string, mixed>>
     */
    public static function filter_cron_schedules( array $schedules ): array {
        if ( ! isset( $schedules['cpms_minute'] ) ) {
            $schedules['cpms_minute'] = array(
                'interval' => 60,
                'display'  => 'هر دقیقه (CPMS)',
            );
        }

        return $schedules;
    }

    /**
     * ثبتِ فیلترِ بازه — از `boot()` و `activate()` فراخوانی می‌شود.
     *
     * از `boot()` بیرون کشیده شد تا **فعال‌سازی** هم پیش از اولین
     * `ensure_scheduled()` آن را ثبت کند. بدونِ این، `wp_schedule_event()` در
     * `activate()` بازه را نمی‌شناخت، رویداد ساخته نمی‌شد و اولین بازدیدِ
     * پیشخوان یک «ترمیم»ِ کاذب (`CPMS_CRON_SCHEDULE_REPAIRED`) روی سایتِ تازه
     * ثبت می‌کرد — هم لاگ را آلوده می‌کرد و هم «سایت خالی نیست» را نقض می‌کرد.
     */
    private static function register_cron_schedules(): void {
        // ADR-0016: the queue tick is a 60-second schedule by design (VIP's
        // 15-minute rule does not apply to an on-premise install whose queue is
        // driven by this event). The sniff reports on this `add_filter()` line,
        // so the exception is scoped to exactly this statement.
        // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
        add_filter( 'cron_schedules', array( self::class, 'filter_cron_schedules' ) );
    }

    private static function ensureMigrated(): void
    {
        if ( \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() ) {
            return;
        }
        $lock = 'cpms_migrate_lock';
        if (get_transient($lock)) {
            return;
        }
        set_transient($lock, 1, 30);
        try {
            // N1 — روی موتورِ پشتیبانی‌نشده، migrate() اصلاً صدا زده نمی‌شود:
            // مهاجرتِ 0027 (و هر مهاجرتِ بعدیِ pending) دیگر درخواستِ مدیریتی/
            // REST را با RuntimeException نمی‌کُشد؛ به‌جایش یک OpLogِ throttled و
            // یک اعلانِ مدیریتی ثبت می‌شود. بقیهٔ مسیر (ذخیره‌سازی خصوصی و
            // مسیرِ ارزانِ هر-درخواستی) عیناً مثلِ قبل اجرا می‌شود — هیچ مسیرِ
            // نوشتنِ دیگری عوض نشده است. schemaٔ از-قبل-اعمال‌شده کار می‌کند.
            $compatibility   = self::database_compatibility();
            $evidence_status = self::runtime_evidence_status( $compatibility );
            if ( $evidence_status === DatabaseCompatibilityGate::RUNTIME_EVIDENCE_SUPPORTED ) {
                try {
                    self::migrations()->migrate();
                    self::$pending_migrations_memo = false;
                    delete_transient( self::MIGRATION_FAILURE_NOTICE );
                } catch ( \Throwable $exception ) {
                    self::report_migration_failure( $exception );
                }
            } elseif ( $evidence_status === DatabaseCompatibilityGate::RUNTIME_EVIDENCE_UNSUPPORTED ) {
                self::report_unsupported_database_engine( $compatibility );
                // Skip only schema migrations; private-storage initialization remains
                // identical to main and is still safe/idempotent on this request.
            } else {
                self::report_unreadable_database_evidence( $compatibility );
            }
            self::ensurePrivateStorage();
            // مسیرِ ارزانِ هر-درخواستی: یک خواندنِ Option؛ فقط وقتی امضا عوض
            // شود یا آخرین تلاش ناموفق بوده باشد کارِ واقعی انجام می‌شود.
            self::initialize_private_storage( false );
        } finally {
            delete_transient($lock);
        }
    }

    /**
     * OD-7 — انتقال یک‌بارهٔ فایل‌های بالینی و بکاپ‌ها از ریشهٔ قدیمیِ داخل
     * DocumentRoot به ریشهٔ خصوصی.
     *
     * فراخوانی در هر درخواست ادمین/REST رخ می‌دهد، پس باید در حالت «انجام‌شده»
     * عملاً رایگان باشد: یک خواندن Option و تمام. مهاجرت خودش idempotent است،
     * ولی Option از پیمایش بی‌مورد پوشه هم جلوگیری می‌کند.
     *
     * اگر اپراتور مسیر را صراحتاً با Setting تعیین کرده باشد، دست نمی‌زنیم —
     * تصمیم او بر پیش‌فرض مقدم است.
     *
     * شکست جزئی مسدودکننده نیست: Option فقط وقتی ست می‌شود که هیچ خطایی نمانده
     * باشد، پس درخواست بعدی دوباره تلاش می‌کند و فایل‌های موفق تکرار نمی‌شوند.
     */
    private static function ensurePrivateStorage(): void
    {
        if ((string) get_option(self::PRIVATE_STORAGE_OPTION, '') === self::PRIVATE_STORAGE_DONE) {
            return;
        }

        $migrator = new PrivateStorageMigrator();
        $clean = true;

        $pairs = [];
        // `files.storage_path` یک Settingِ per-Clinic است و این متد در
        // `rest_api_init` هم صدا زده می‌شود — جایی که هنوز هیچ Clinicِ معتبری
        // برقرار نیست. Clinic‌ای ساخته/حدس زده نمی‌شود: وقتی Clinicِ معتبری در
        // دسترس نباشد، کلِ این انتقالِ یک‌باره به درخواستی که دارد (`admin_init`
        // یا درخواستِ RESTِ دارای Scope) موکول می‌شود. انتقال idempotent است و تا
        // وقتی کاملاً تمیز تمام نشود Optionِ «انجام‌شده» ثبت نمی‌شود، پس موکول
        // کردن آن هیچ وضعیتی را بدتر نمی‌کند — فقط دیرتر انجام می‌شود.
        try {
            $filesStoragePath = trim((string) self::settings()->get('files.storage_path', ''));
        } catch (ScopeRequiredException) {
            return;
        }
        if ($filesStoragePath === '') {
            $pairs[] = [LocalFileStorage::legacyBasePath(), LocalFileStorage::defaultBasePath(), 'clinic-files'];
        }
        $backupConfigured = trim(self::installationSettings()->getBackupStoragePath());
        if ($backupConfigured === '') {
            $pairs[] = [ProtectedBackupStore::legacyBasePath(), ProtectedBackupStore::defaultBasePath(), 'cpms-backups'];
        } elseif (PrivateStorageLocation::isInsideWebRoot($backupConfigured)) {
            // OD-9 — ریشهٔ بکاپِ پیکربندی‌شده داخل DocumentRoot است: محتوایش
            // بکاپ legacy داخل webroot است و به ریشهٔ خصوصی منتقل می‌شود
            // (idempotent؛ تأیید sha256 پیش از حذف مبدأ؛ تعارض بدون overwrite).
            // خودِ Setting عمداً تغییر نمی‌کند (تصمیم اپراتور است) — نوشتنِ
            // جدید Fail-Closed می‌ماند تا مسیر اصلاح شود؛ ریشهٔ legacy قدیمی
            // هم (اگر جدا از مسیر پیکربندی‌شده باشد) به همین مقصد می‌رود.
            $pairs[] = [$backupConfigured, ProtectedBackupStore::defaultBasePath(), 'cpms-backups-unsafe-config'];
            if (!self::samePath($backupConfigured, ProtectedBackupStore::legacyBasePath())) {
                $pairs[] = [ProtectedBackupStore::legacyBasePath(), ProtectedBackupStore::defaultBasePath(), 'cpms-backups'];
            }
        }

        foreach ($pairs as [$legacy, $private, $label]) {
            $report = $migrator->migrate($legacy, $private);
            if ($report['moved'] > 0 || $report['already'] > 0 || $report['failed'] > 0 || $report['conflict'] > 0) {
                self::op()->info('CPMS_PRIVATE_STORAGE_MIGRATION', [
                    'area' => $label,
                    'from' => $legacy,
                    'to' => $private,
                    'moved' => $report['moved'],
                    'already' => $report['already'],
                    'conflict' => $report['conflict'],
                    'failed' => $report['failed'],
                    // OpLogger آرایه را با gettype جایگزین می‌کند («array»)؛
                    // متن خطاها به یک رشتهٔ محدود تخت می‌شود تا جزئیات بماند.
                    'errors'   => mb_substr(
                        implode( ' | ', array_slice( $report['errors'], 0, 10 ) ),
                        0,
                        500
                    ),
                ]);
            }
            if ($report['failed'] > 0 || $report['conflict'] > 0) {
                $clean = false;
            }
        }

        if ($clean) {
            update_option(self::PRIVATE_STORAGE_OPTION, self::PRIVATE_STORAGE_DONE, false);
        }
    }

    /**
     * C — راه‌اندازیِ ریشه‌های فعالِ ذخیره‌سازی خصوصی (سطح نصب).
     *
     * - **بدونِ ClinicScope**: `files.storage_path`/`backup.storage_path` فقط
     *   وقتی خوانده می‌شوند که Scopeِ معتبری موجود باشد؛ در غیر این صورت
     *   پیش‌فرض‌های امنِ سطح نصب استفاده می‌شوند. هیچ Clinic‌ای حدس زده نمی‌شود.
     * - **بدونِ وابستگی به legacy**: نبودِ پوشهٔ قدیمی مانع ساختِ ریشهٔ فعال نیست.
     * - `$force=true` (فعال‌سازی یا اقدامِ صریحِ مدیر) کار را همیشه انجام می‌دهد؛
     *   `$force=false` مسیرِ ارزانِ option-guarded است.
     */
    public static function initialize_private_storage( bool $force = false ): array {
        $files_root  = LocalFileStorage::defaultBasePath();
        $backup_root = ProtectedBackupStore::defaultBasePath();

        $settings = self::clinic_settings_or_null();
        if ( null !== $settings ) {
            try {
                $configured_files = trim( (string) $settings->get( 'files.storage_path', '' ) );
                if ( $configured_files !== '' ) {
                    $files_root = $configured_files;
                }
            } catch ( \Throwable $e ) {
                // خواندنِ Setting نباید راه‌اندازی را متوقف کند؛ پیش‌فرضِ امن
                // می‌ماند و خطا فقط ثبت می‌شود (هیچ fallback بی‌صدایی به مسیر
                // عمومی وجود ندارد).
                unset( $e );
                $files_root = LocalFileStorage::defaultBasePath();
            }
        }

        $configured_backups = trim( self::installationSettings()->getBackupStoragePath() );
        if ( $configured_backups !== '' ) {
            // مسیر سفارشیِ داخل webroot توسط خودِ ProtectedBackupStore fail-closed رد
            // می‌شود؛ اینجا جایگزینی انجام نمی‌شود و خطا در نتیجه گزارش می‌گردد.
            $backup_root = $configured_backups;
        }

        $result = $force
            ? PrivateStorageInitializer::initialize( $files_root, $backup_root )
            : PrivateStorageInitializer::ensure_initialized( $files_root, $backup_root );

        if ( ! $result['ok'] && $force ) {
            // Context باید اسکالر باشد: OpLogger مقدارِ آرایه را با gettype
            // جایگزین می‌کند و کد خطای واقعی (مثل CLINIC_STORAGE_NOT_WRITABLE)
            // گم می‌شود؛ حالا به‌ازای هر ریشه کلیدهای تخت ثبت می‌شوند.
            self::op()->warning(
                'CPMS_PRIVATE_STORAGE_INIT_FAILED',
                PrivateStorageInitializer::op_log_context( $result['roots'] )
            );
        }

        return $result;
    }

    /** مقایسهٔ نرمال‌شدهٔ دو مسیر (بدون اثر اسلش انتهایی/ویندوزی). */
    private static function samePath(string $a, string $b): bool
    {
        $norm = static function (string $p): string {
            return rtrim(str_replace('\\', '/', $p), '/');
        };

        return $norm($a) === $norm($b);
    }

    /**
     * ثبت آخرین tick (برای Health Check — ADR-0016).
     *
     * CPMS Classic Admin UX (E) — منبعِ معتبر (authoritative) اکنون
     * **سطح نصب** است (`InstallationSettings`, `autoload=no`). پیش از این،
     * heartbeat فقط به‌صورتِ Settingِ per-Clinic نوشته می‌شد و در نصبِ
     * چند-Clinic `App::settings()` با `CLINIC_SCOPE_REQUIRED` شکست می‌خورد؛
     * در نتیجه صفِ سالم روی نصبِ چند-Clinic همیشه «متوقف» گزارش می‌شد.
     *
     * نوشتنِ قبلیِ per-Clinic به‌صورتِ best-effort حفظ می‌شود تا داده/خواننده‌های
     * موجود (از جمله تحلیلِ راه‌اندازیِ interrupted) بدون تغییر کار کنند؛ اما
     * دیگر شرطِ ثبتِ heartbeat نیست و شکستِ آن هرگز ثبتِ سطح نصب را متوقف نمی‌کند.
     */
    public static function recordTick(): void
    {
        $now = time();

        try {
            self::installationSettings()->set_jobs_last_tick_at( $now );
        } catch ( \Throwable $e ) {
            // بدون وردپرس/درایورِ Option، heartbeat سطح نصب ممکن نیست.
            unset( $e );
        }

        // سازگاریِ عقب‌رو: heartbeat قدیمیِ Clinic حفظ می‌شود (بدون Scope ⇒ رد).
        try {
            self::settings()->set( 'jobs.last_tick_at', $now );
        } catch ( \Throwable $e ) {
            // قبل از Migration / در نصبِ چند-Clinic بدون Scope — بی‌اثر
            unset( $e );
        }
    }

    /**
     * شواهدِ خامِ Queue (heartbeat، شمارنده‌ها، وضعیتِ زمان‌بندی).
     *
     * @return array{
     *     last_tick_at:int,
     *     heartbeat_source:string,
     *     queued:int,
     *     failed:int,
     *     has_activity:bool,
     *     schedule_scheduled:bool|null,
     *     next_scheduled_at:int|null
     * }
     */
    public static function queue_evidence(): array
    {
        $last_tick = self::installationSettings()->get_jobs_last_tick_at();
        $source    = 'installation';

        if ( $last_tick <= 0 ) {
            // سازگاریِ عقب‌رو: heartbeat قدیمیِ Clinic (تنها اگر Scopeِ معتبر
            // موجود باشد). هیچ Clinic‌ای برای این خواندن ساخته/حدس زده نمی‌شود.
            try {
                $legacy = (int) self::settings()->get( 'jobs.last_tick_at', 0 );
            } catch ( ScopeRequiredException ) {
                $legacy = 0;
            } catch ( \Throwable ) {
                $legacy = 0;
            }
            if ( $legacy > 0 ) {
                $last_tick = $legacy;
                $source    = 'legacy_clinic';
            } else {
                $source = 'none';
            }
        }

        $queued   = 0;
        $failed   = 0;
        $activity = false;
        try {
            $counts = self::db()->fetchAll( 'SELECT status, COUNT(*) AS c FROM ' . self::db()->table( 'cpms_jobs' ) . ' GROUP BY status' );
            foreach ( $counts as $row ) {
                $status = (string) $row['status'];
                $count  = (int) $row['c'];
                if ( $status === 'queued' ) {
                    $queued = $count;
                } elseif ( $status === 'failed' ) {
                    $failed = $count;
                }
                $activity = true;
            }
        } catch ( \Throwable ) {
            // جدول هنوز ساخته نشده (نصبِ تازه/قبل از Migration): صفر و بدون فعالیت.
            $queued   = 0;
            $failed   = 0;
            $activity = false;
        }

        return [
            'last_tick_at'       => $last_tick,
            'heartbeat_source'   => $source,
            'queued'             => $queued,
            'failed'             => $failed,
            'has_activity'       => $activity || $queued > 0 || $failed > 0,
            'schedule_scheduled' => CronScheduleRepair::is_scheduled(),
            'next_scheduled_at'  => CronScheduleRepair::next_scheduled_at(),
        ];
    }

    /**
     * تشخیصِ کاملِ Queue/WP-Cron برای UIِ مدیریت و صفحهٔ سلامت.
     *
     * @return array{state:string,severity:string,status:string,label:string,detail:string,guidance:string,repairable:bool}
     */
    public static function queue_diagnosis( int $stale_after_sec = 300 ): array {
        $evidence = self::queue_evidence();
        $extra    = [
            'now'              => time(),
            'stale_after_sec'  => $stale_after_sec,
            'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
        ];

        return QueueDiagnosis::classify( array_merge( $evidence, $extra ) );
    }

    /**
     * Health Queue: آخرین tick، شکست‌ها، و تشخیص Stale (توقف Cron/Queue).
     *
     * قراردادِ خروجی **بدون تغییر** است (نقطهٔ عمومیِ `/clinic/v1/health` از همین
     * آرایه تغذیه می‌شود و کلیدِ جدیدی عمومی نمی‌شود)؛ فقط منبعِ heartbeat از
     * Settingِ per-Clinic به سطح نصب منتقل شده و fallbackِ قبلی حفظ شده است.
     *
     * @return array<string, mixed>
     */
    public static function queueHealth( int $staleAfterSec = 300 ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing published API name/parameter (consumed by Rest/HealthController and existing tests); renaming would break the public contract.
        $evidence  = self::queue_evidence();
        $last_tick = (int) $evidence['last_tick_at'];
        // پارامترِ عمومیِ موجود نامِ تاریخیِ خود را دارد؛ این‌جا به یک متغیرِ
        // snake_case نگاشت می‌شود تا قاعدهٔ نام‌گذاری در بدنه رعایت شود.
        $stale_window = $staleAfterSec; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published parameter name of queueHealth().

        $stale = $last_tick > 0 && ( time() - $last_tick ) > $stale_window;

        return [
            'last_tick_at'    => $last_tick,
            'stale'           => $last_tick === 0 ? true : $stale,
            'stale_after_sec' => $stale_window,
            'queued'          => (int) $evidence['queued'],
            'failed'          => (int) $evidence['failed'],
        ];
    }

    public static function bookingService(): BookingService
    {
        static $booking = null;
        static $deps    = null;
        $current_deps   = [
            self::db(),
            self::settingsFactory(),
            self::licenseGate(),
            self::audit(),
            self::op(),
            self::idem(),
            self::smsService(),
            self::notificationService(),
            self::patient_identity_activator(),
        ];
        if ( $booking === null || $deps !== $current_deps ) {
            $db      = self::db();
            $booking = new BookingService(
                $db,
                new SlotRepository( $db ),
                new AppointmentRepository( $db ),
                new PatientRepository( $db ),
                // Scope-neutral construction: BookingService پیکربندی را در
                // زمانِ هر عملیات و از Clinicِ **معتبرِ همان عملیات** می‌خواند
                // (پزشک/نوبتِ پایدار، یا Scopeِ معتبرِ کارکنان) — نه از یک
                // Clinicِ محیطی که در زمانِ ثبتِ مسیرهای REST حل شده باشد.
                self::settingsFactory(),
                self::licenseGate(),
                self::audit(),
                self::op(),
                self::idem(),
                self::smsService(),
                self::notificationService(),
                new MembershipRepository( $db ),
                self::patient_identity_activator(),
                self::patient_session_scope()
            );
            $deps = $current_deps;
        }

        return $booking;
    }

    /**
     * M-2 visits.no_show — scope-neutral construction.
     *
     * Previously this method called self::settings() (arg 9) and self::notificationService() (arg 7),
     * both of which eagerly resolved ambient Clinic via App::scope() and threw CLINIC_SCOPE_REQUIRED
     * in multi-Clinic no-Scope workers (PHP evaluates args left-to-right, so arg 7 threw before arg 9).
     *
     * Now it is truly scope-neutral:
     * - No App::settings() / App::scope() call at construction time;
     * - NotificationService is resolved per-Clinic via factory from durable row data (visit.clinic_id).
     */
    public static function visitService(): VisitService
    {
        if ( self::$visit_service !== null && self::singleton_pid_matches( 'visit_service' ) ) {
            return self::$visit_service;
        }
        try {
            $db = self::db();
            $op = self::op();
            self::$visit_service = new VisitService(
                $db,
                new VisitRepository($db),
                new AppointmentRepository($db),
                self::settingsFactory(),
                self::audit(),
                self::licenseGate(),
                $op,
                static fn (int $clinicId): NotificationService => new NotificationService(
                    $db,
                    new NotificationRepository($db),
                    new MembershipRepository($db),
                    self::settingsFactory(),
                    // Clinicِ صریحِ مالکِ عملیات — resolver ثابت.
                    static fn (): int => $clinicId,
                    $op
                ),
                new MembershipRepository($db)
            );
        } catch ( \Throwable $exception ) {
            if ( null === self::$visit_service ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'visit_service' );

        return self::$visit_service;
    }

    public static function scheduleService(): ScheduleService
    {
        static $schedule = null;
        static $deps     = null;
        $current_deps    = [ self::db(), self::location_repository(), self::jobs(), self::audit(), self::op() ];
        if ( $schedule === null || $deps !== $current_deps ) {
            $db       = self::db();
            $schedule = new ScheduleService(
                $db,
                new ScheduleRepository( $db ),
                new MembershipRepository( $db ),
                self::location_repository(),
                self::jobs(),
                self::audit(),
                self::op()
            );
            $deps     = $current_deps;
        }

        return $schedule;
    }

    /**
     * C1/C2 — وضعیت باز/بستهٔ ساعت‌های یک روز (پورتال پزشک و پذیرش).
     */
    public static function slot_open_state_service(): SlotOpenStateService {
        $db = self::db();

        return new SlotOpenStateService(
            $db,
            new SlotRepository( $db ),
            new ScheduleRepository( $db ),
            self::location_repository(),
            self::audit()
        );
    }

    /**
     * سرویس بالینی (F5) — E7–E15 + C5–C7.
     */
    public static function clinicianRepository(): ClinicianRepository
    {
        static $repo   = null;
        static $db_ref = null;
        if ( $repo === null || $db_ref !== self::db() ) {
            $db_ref = self::db();
            $repo   = new ClinicianRepository( $db_ref );
        }

        return $repo;
    }

    public static function clinicRepository(): ClinicRepository
    {
        static $repo   = null;
        static $db_ref = null;
        if ( $repo === null || $db_ref !== self::db() ) {
            $db_ref = self::db();
            $repo   = new ClinicRepository( $db_ref );
        }

        return $repo;
    }

    public static function clinic_profile_service(): ClinicProfileService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new ClinicProfileService(
                    self::db(),
                    self::clinicRepository(),
                    self::authorization_service(),
                    self::audit()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * ریپوی canonical شعبه‌ها (cpms_locations) — Phase 4 Location master data.
     */
    public static function location_repository(): LocationRepository {
        static $repo   = null;
        static $db_ref = null;
        if ( $repo === null || $db_ref !== self::db() ) {
            $db_ref = self::db();
            $repo   = new LocationRepository( $db_ref );
        }

        return $repo;
    }

    /**
     * سرویس Location master data — CREATE + UPDATE name/timezone
     * (trusted Clinic + CONFIG scoped + IANA timezone + parity-safe denial).
     */
    public static function location_service(): LocationService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new LocationService(
                    self::db(),
                    self::location_repository(),
                    self::authorization_service(),
                    self::audit()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * Backward-compat alias for `location_service()` — kept for the companion
     * disposable-demo-installer lane, which still calls `App::locationService()`
     * (tools/disposable-demo-installer/includes/class-cpms-demo-platform.php:1035)
     * and cannot be edited in this production-only PR. The alias holds no state:
     * no new static slot, no method-static memo, no singleton_pids ledger entry —
     * it delegates immediately and inherits the callee's fork semantics.
     */
    public static function locationService(): LocationService { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy companion-lane alias; rename pending companion-owned PR
        return self::location_service();
    }

    /**
     * سرویس مدیریت نقش سفارشی (Custom Role Slice 2) — Clinic-local،
     * authority از TrustedClinicEstablisher + AuthorizationService می‌آید.
     */
    public static function custom_role_management_service(): \ClinicCore\Application\Roles\CustomRoleManagementService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new \ClinicCore\Application\Roles\CustomRoleManagementService(
                    new \ClinicCore\Application\Scope\TrustedClinicEstablisher( self::db(), new MembershipRepository( self::db() ) ),
                    self::authorization_service(),
                    new \ClinicCore\Infrastructure\Repository\CustomRoleRepository( self::db() ),
                    self::audit(),
                    self::db()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * سرویس انتساب نقش سفارشی به پرسنل موجود (Custom Role Slice 3B) —
     * membership-only، Clinic-local، bounded-delegation، Auditشده.
     */
    public static function custom_role_assignment_service(): \ClinicCore\Application\Roles\CustomRoleAssignmentService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new \ClinicCore\Application\Roles\CustomRoleAssignmentService(
                    new \ClinicCore\Application\Scope\TrustedClinicEstablisher( self::db(), new MembershipRepository( self::db() ) ),
                    self::authorization_service(),
                    new MembershipRepository( self::db() ),
                    new \ClinicCore\Infrastructure\Repository\CustomRoleRepository( self::db() ),
                    self::audit(),
                    self::db()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * سرویس راه‌اندازی اولیهٔ مطب (Custom Role Slice 3A) — one-shot first-practice
     * bootstrap؛ مجوز نهایی پس از آن فقط از MembershipService/AuthorizationService.
     */
    public static function first_practice_setup_service(): \ClinicCore\Application\Onboarding\FirstPracticeSetupService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new \ClinicCore\Application\Onboarding\FirstPracticeSetupService(
                    self::db(),
                    new MembershipRepository( self::db() ),
                    self::audit()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * سرویس عضویت (Phase 2 — C4 primitives / P2-D1).
     */
    public static function membership_service(): MembershipService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new MembershipService(
                    self::db(),
                    new MembershipRepository( self::db() )
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * سرویس مجوز کلینیک‌محور (Phase 3 Slice 1 — AuthorizationService foundation).
     * Reusable, typed, fail-closed, بدون وابستگی به Scope محیطی.
     */
    public static function authorization_service(): \ClinicCore\Application\Authorization\AuthorizationService
    {
        static $service = null;
        static $db_ref  = null;
        if ( $service === null || $db_ref !== self::db() ) {
            $db_ref  = self::db();
            $service = new \ClinicCore\Application\Authorization\AuthorizationService(
                new MembershipRepository( $db_ref ),
                new \ClinicCore\Infrastructure\Repository\CustomRoleRepository( $db_ref )
            );
        }

        return $service;
    }

    /**
     * سرویس هویت بیمار (Phase 2 — C5 foundation / AD-14).
     */
    public static function patient_identity_service(): PatientIdentityService {
        static $service = null;
        static $deps    = null;
        $current_deps   = [ self::db(), self::audit() ];
        if ( $service === null || $deps !== $current_deps ) {
            $service = new PatientIdentityService(
                self::db(),
                new PatientIdentityRepository( self::db() ),
                self::audit()
            );
            $deps    = $current_deps;
        }

        return $service;
    }

    /**
     * فعال‌سازِ هویتِ سازمانیِ بیمار در مسیرهای ساختِ بیمار (Phase 2 — AD-14).
     *
     * scope-neutral: هیچ Clinic/Settingsِ محیطی در زمانِ ساخت حل نمی‌شود؛
     * Clinic همیشه از عملیاتِ فراخوان می‌آید.
     */
    public static function patient_identity_activator(): PatientIdentityActivator {
        static $activator = null;
        static $deps      = null;
        $current_deps     = [ self::db(), self::patient_identity_service() ];
        if ( $activator === null || $deps !== $current_deps ) {
            $activator = new PatientIdentityActivator(
                new PatientIdentityRepository( self::db() ),
                self::patient_identity_service()
            );
            $deps      = $current_deps;
        }

        return $activator;
    }

    public static function clinicalService(): ClinicalService
    {
        static $clinical = null;
        static $deps     = null;
        $current_deps    = [ self::db(), self::visitService(), self::settingsFactory(), self::audit() ];
        if ( $clinical === null || $deps !== $current_deps ) {
            $db       = self::db();
            $clinical = new ClinicalService(
                $db,
                new VisitRepository( $db ),
                self::visitService(),
                new ClinicalNoteRepository( $db ),
                new PrescriptionRepository( $db ),
                new RecommendationRepository( $db ),
                new FollowUpRepository( $db ),
                // Scope-neutral construction: policy از ردیفِ پایدارِ ویزیت خوانده می‌شود.
                self::settingsFactory(),
                self::audit(),
                new PatientRepository( $db ),
                new MedicalFileRepository( $db )
            );
            $deps = $current_deps;
        }

        return $clinical;
    }

    /**
     * سرویس مالی (F6) — D12–D18 + P3 + G2 (تعرفه‌ها).
     */
    public static function financeService(): FinanceService { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- pre-existing published API name (consumed by FinancePortalController and existing tests); renaming would break the public contract.
        static $finance = null;
        static $deps    = null;
        $current_deps   = [ self::db(), self::visitService(), self::audit(), self::visit_pricing_service() ];
        if ( $finance === null || $deps !== $current_deps ) {
            $db      = self::db();
            $finance = new FinanceService(
                $db,
                new ServiceRepository( $db ),
                new InvoiceRepository( $db ),
                new PaymentRepository( $db ),
                new VisitRepository( $db ),
                self::visitService(),
                new PatientRepository( $db ),
                self::audit(),
                self::visit_pricing_service(),
                new RefundRepository( $db )
            );
            $deps    = $current_deps;
        }

        return $finance;
    }


    /**
     * Iran V1 — تعرفه ویزیت پزشک و اقلام خدمات پیشنویس (بدون موتور صورتحساب دوم).
     */
    public static function visit_pricing_service(): VisitPricingService {
        static $pricing = null;
        static $deps    = null;
        $current_deps   = [ self::db(), self::audit() ];
        if ( $pricing === null || $deps !== $current_deps ) {
            $db      = self::db();
            $pricing = new VisitPricingService(
                $db,
                new VisitPricingRepository( $db ),
                new VisitRepository( $db ),
                new InvoiceRepository( $db ),
                new PaymentRepository( $db ),
                new ClinicianRepository( $db ),
                new MembershipRepository( $db ),
                new PatientRepository( $db ),
                self::audit()
            );
            $deps    = $current_deps;
        }

        return $pricing;
    }

    /**
     * Iran V1 — پیامرسانی داخلی پزشک/پذیرش در همان Clinic مورد اعتماد.
     */
    public static function staff_messaging_service(): StaffMessagingService {
        static $messaging = null;
        static $deps      = null;
        $current_deps     = [ self::db(), self::audit() ];
        if ( $messaging === null || $deps !== $current_deps ) {
            $db        = self::db();
            $messaging = new StaffMessagingService(
                $db,
                new MessageRepository( $db ),
                new MembershipRepository( $db ),
                new VisitRepository( $db ),
                new PatientRepository( $db ),
                new ClinicianRepository( $db ),
                self::audit()
            );
            $deps      = $current_deps;
        }

        return $messaging;
    }

    /**
     * سرویس دست‌خط پزشک (F7) — FR-9.1..9.3 / ADR-0009 / ADR-0014.
     */
    public static function handwritingService(): HandwritingService
    {
        static $handwriting = null;
        static $deps        = null;
        $current_deps       = [ self::db(), self::settingsFactory(), self::audit() ];
        if ( $handwriting === null || $deps !== $current_deps ) {
            $db          = self::db();
            $handwriting = new HandwritingService(
                $db,
                new HandwritingRepository( $db ),
                new VisitRepository( $db ),
                // Phase 2 M-2 (W): سیاستِ per-Clinic از SettingsFactory حل
                // می‌شود — سرویسِ دست‌خط دیگر به Scope محیطی وابسته نیست.
                self::settingsFactory(),
                self::audit(),
                new Idempotency( $db )
            );
            $deps = $current_deps;
        }

        return $handwriting;
    }

    /**
     * سرویس اعلان (F8) — N-1..N-6 (Internal + هم‌راهی SMS پایپ‌لاین موجود).
     */
    public static function notificationService(): NotificationService
    {
        static $notifications = null;
        static $deps          = null;
        $current_deps         = [ self::db(), self::settingsFactory(), self::op() ];
        if ( $notifications === null || $deps !== $current_deps ) {
            $notifications = new NotificationService(
                self::db(),
                new NotificationRepository( self::db() ),
                new MembershipRepository( self::db() ),
                // Scope-neutral construction (الگوی SmsService).
                self::settingsFactory(),
                static fn (): int => self::scope()->clinicId,
                self::op(),
                self::patient_session_scope()
            );
            $deps = $current_deps;
        }

        return $notifications;
    }

    /**
     * Storage محافظت‌شده (خارج webroot) — الگوی medicalFileService:
     * عمداً بدون کش تا Setting files.storage_path تغییرپذیر بماند.
     */
    public static function localFileStorage(): LocalFileStorage
    {
        return new LocalFileStorage(self::fileStoragePath(self::settings()));
    }

    /**
     * سرویس گزارش (F8 — FR-19.2: ۱۲ گزارش، Scope سرور-side).
     */
    public static function reportService(): ReportService
    {
        // Scope-neutral construction (الگوی SmsService).
        return new ReportService(
            self::db(),
            self::settingsFactory(),
            static fn (): int => self::scope()->clinicId,
            self::audit()
        );
    }

    /**
     * سرویس Export گزارش (F8 — FR-19.3: async + CSV + Audit + دانلود محافظت‌شده).
     *
     * **Phase 2 (Slice 1B.1) — Scope-Neutral:** ساختِ این سرویس **هیچ** Clinic‌ای
     * نمی‌خواهد و هیچ خواندنِ Settings/فایل/پیکربندیِ tenant-دار انجام نمی‌دهد.
     * وابستگی‌های Clinic-دار از طریقِ یک کارخانهٔ `\Closure` **به‌صورت lazy** و
     * فقط برای Clinic‌ای حل می‌شوند که یک مرزِ قابلِ اعتماد تعیین کرده است
     * (`ExportService::trustedClinicId()` در REST، یا
     * `clinicIdFromJobPayload()` **به‌همراهِ** `requireClinicMembership()` در Job).
     *
     * این جایگزینِ الگوی حذف‌شدهٔ `bindPayloadClinicScope()` است: پیش‌تر
     * `dispatcher()` مجبور بود `clinic_id` **خامِ** payload را به `ScopeContext`
     * موردِ اعتماد bind کند تا فقط بتواند سرویس را بسازد — یعنی context پیش از
     * مجوز. اکنون اصلاً نیازی به آن bind نیست.
     */
    public static function exportService(): ExportService
    {
        return new ExportService(
            self::db(),
            new NotificationRepository(self::db()),
            new MembershipRepository(self::db()),
            self::jobs(),
            static fn (int $clinicId): ExportClinicDeps => self::exportClinicDeps($clinicId),
            self::audit(),
            self::op(),
            // Phase 3 Slice 4 — مرزِ مجوزِ Clinic-scoped (REST و Job).
            self::authorization_service()
        );
    }

    /**
     * بستهٔ وابستگی‌های Clinic-دارِ Export — **فقط** با شناسهٔ Clinicِ از‌پیش‌تعیین‌شده.
     *
     * `Settings` از `SettingsFactory` با کلیدِ `clinicId` می‌آید (نه از `App::scope()`)،
     * پس این متد هیچ وابستگی‌ای به Scope جاری ندارد و در worker بدونِ کاربر هم
     * درست کار می‌کند.
     */
    public static function exportClinicDeps(int $clinicId): ExportClinicDeps
    {
        $settings = self::settingsFactory()->forClinic($clinicId);

        return new ExportClinicDeps(
            new ReportService(
                self::db(),
                self::settingsFactory(),
                static fn (): int => $clinicId,
                self::audit()
            ),
            new NotificationService(
                self::db(),
                new NotificationRepository(self::db()),
                new MembershipRepository(self::db()),
                self::settingsFactory(),
                static fn (): int => $clinicId,
                self::op()
            ),
            new LocalFileStorage(self::fileStoragePath($settings)),
            $settings
        );
    }

    /**
     * ریشهٔ ذخیره‌سازیِ فایل برای یک `Settings` مشخص — بدونِ اتکا به Scope.
     */
    private static function fileStoragePath(Settings $settings): string
    {
        $configured = trim((string) $settings->get('files.storage_path', ''));

        return $configured !== '' ? $configured : LocalFileStorage::defaultBasePath();
    }

    /**
     * عکسِ پزشک (D10) — مسیرِ ذخیره همان ریشهٔ محافظت‌شدهٔ فایل‌های بالینی است و
     * در زمانِ عملیات از Settingِ per-Clinic حل می‌شود (الگوی medicalFileService).
     */
    public static function clinician_photo_service(): ClinicianPhotoService {
        $storage_resolver = static function ( int $clinic_id ): LocalFileStorage {
            $configured = trim( (string) self::settingsFactory()->forClinic( $clinic_id )->get( 'files.storage_path', '' ) );

            return new LocalFileStorage( $configured !== '' ? $configured : LocalFileStorage::defaultBasePath() );
        };

        return new ClinicianPhotoService( $storage_resolver );
    }

    /**
     * سرویس فایل‌های پزشکی (F5) — E16/E17 + C3/C4.
     *
     * مسیر ذخیره: Setting `files.storage_path` (مطلق، خارج DocumentRoot —
     * توصیه file-storage.md) یا پیش‌فرض `wp-content/clinic-files` با
     * .htaccess deny + index.php خالی.
     */
    /** Own-patient rule for people who work as a doctor. */
    public static function doctor_patient_scope(): \ClinicCore\Application\Authorization\DoctorPatientScope {
        return new \ClinicCore\Application\Authorization\DoctorPatientScope(
            self::db(),
            new \ClinicCore\Infrastructure\Repository\MembershipRepository( self::db() ),
            self::authorization_service()
        );
    }

    public static function medicalFileService(): MedicalFileService
    {
        // عمداً بدون کشِ سرویس: مسیر ذخیره باید در هر عملیات تازه باشد —
        // میخ‌کردنش به Clinic/lحظهٔ bootstrap تغییرِ files.storage_path را
        // بی‌اثر می‌کرد. resolver زیر همان خواندن را در زمانِ عملیات انجام
        // می‌دهد و هم‌زمان ساخت را scope-neutral نگه می‌دارد (الگوی SmsService).
        $storageResolver = static function (int $clinicId): LocalFileStorage {
            $configured = trim((string) self::settingsFactory()->forClinic($clinicId)->get('files.storage_path', ''));

            return new LocalFileStorage($configured !== '' ? $configured : LocalFileStorage::defaultBasePath());
        };

        return new MedicalFileService(
            new MedicalFileRepository(self::db()),
            $storageResolver,
            self::settingsFactory(),
            self::audit(),
            // P2-028 — سقفِ مؤثر و نوع‌های مجازِ همین مطب، از یک منبع.
            new \ClinicCore\Application\Clinical\PracticeFileSettingsService( self::settingsFactory() )
        );
    }

    public static function patientService(): PatientService
    {
        static $patients = null;
        static $deps     = null;
        $current_deps    = [ self::db(), self::licenseGate(), self::audit(), self::op(), self::patient_identity_activator() ];
        if ( $patients === null || $deps !== $current_deps ) {
            $db       = self::db();
            $patients = new PatientService(
                $db,
                new PatientRepository( $db ),
                // وابستگیِ Settings حذف شد: این سرویس هرگز از آن نمی‌خواند و
                // نگه‌داشتنش تنها دلیلِ حل‌کردنِ Clinicِ محیطی در زمانِ ساخت بود.
                self::licenseGate(),
                self::audit(),
                self::op(),
                self::patient_identity_activator()
            );
            $deps = $current_deps;
        }

        return $patients;
    }

    /**
     * Read-only server-side options for patient-self first enrollment.
     *
     * Scope-neutral and presentation-only: it never creates a patient, never
     * grants authority and never accepts a Clinic id. The existing
     * `POST /clinic/v1/patient/enroll` remains the sole authority.
     */
    public static function patient_enrollment_options(): PatientEnrollmentOptions {
        static $options     = null;
        static $options_pid = null;
        if ( $options === null || $options_pid !== (int) getmypid() ) {
            try {
                $options = new PatientEnrollmentOptions(
                    new PatientEnrollmentRepository( self::db() ),
                    self::licenseService()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $options ) {
                    throw $exception;
                }
            }
            $options_pid = (int) getmypid();
        }

        return $options;
    }

    public static function otpService(): OtpService
    {
        static $otp   = null;
        static $deps  = null;
        $current_deps = [
            self::db(),
            self::settingsFactory(),
            self::rate(),
            self::audit(),
            self::op(),
            self::smsService(),
            self::jobs(),
        ];
        if ( $otp === null || $deps !== $current_deps ) {
            $otp = new OtpService(
                self::db(),
                // Scope-neutral construction (الگوی SmsService): پیکربندی در
                // زمانِ عملیات حل می‌شود، نه در زمانِ ثبتِ مسیرهای REST.
                self::settingsFactory(),
                static fn (): int => self::scope()->clinicId,
                self::rate(),
                self::audit(),
                self::op(),
                self::smsService(),
                self::jobs(),
                self::patient_session_scope(),
                new PatientNidHmac()
            );
            $deps = $current_deps;
        }

        return $otp;
    }

    public static function patient_session_scope(): PatientSessionScope {
        if ( null === self::$patient_session_scope || ! self::singleton_pid_matches( 'patient_session_scope' ) ) {
            try {
                self::$patient_session_scope = new PatientSessionScope( self::db() );
            } catch ( \Throwable $exception ) {
                if ( null === self::$patient_session_scope ) {
                    throw $exception;
                }
            }
            self::singleton_pid_record( 'patient_session_scope' );
        }
        self::$patient_session_scope->register_hooks();

        return self::$patient_session_scope;
    }

    /**
     * Resolves the central fail-closed patient access gate.
     */
    public static function patient_access(): PatientAccess {
        static $gate  = null;
        static $deps  = null;
        $current_deps = [ self::db(), self::authorization_service() ];
        if ( null === $gate || $deps !== $current_deps ) {
            $deps        = $current_deps;
            $memberships = new MembershipRepository( $current_deps[0] );
            $gate        = new PatientAccess(
                $current_deps[0],
                new PatientRepository( $current_deps[0] ),
                memberships: $memberships,
                authorization: $current_deps[1],
                logins: new PatientLoginRepository( $current_deps[0] ),
                proofs: new PatientSessionProofStore()
            );
        }

        return $gate;
    }

    /**
     * Resolves the atomic two-factor binding promoter (`cpms_patient_logins`).
     */
    public static function patient_binding_promoter(): PatientBindingPromoter {
        return new PatientBindingPromoter(
            self::db(),
            self::patient_access(),
            new PatientLoginRepository( self::db() ),
            new PatientSessionProofStore(),
            self::otpService(),
            self::rate(),
            new PatientNidHmac(),
            new PatientIdentityRepository( self::db() ),
            self::patient_identity_service(),
            self::patient_identity_activator(),
            self::audit(),
            self::op(),
            static function ( int $clinic_id, string $mobile, int $patient_id ): void {
                $clinic_name = (string) ( self::db()->fetchValue(
                    'SELECT name FROM ' . self::db()->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [ $clinic_id ]
                ) ?? '' );
                if ( '' === trim( $clinic_name ) ) {
                    $clinic_name = 'مرکز درمانی';
                }
                self::smsService()->sendEvent(
                    $clinic_id,
                    \ClinicCore\Domain\Sms\SmsEvents::PATIENT_BINDING_VERIFIED,
                    $mobile,
                    [ 'clinic_name' => $clinic_name ],
                    'patient_binding',
                    $patient_id,
                    false
                );
            }
        );
    }

    /**
     * Resolves the §4.4 initial-credential guard for OTP-only patient accounts.
     */
    public static function patient_credential_guard(): PatientCredentialGuard {
        if ( null === self::$patient_credential_guard ) {
            self::$patient_credential_guard = new PatientCredentialGuard( self::db() );
        }

        return self::$patient_credential_guard;
    }

    /**
     * Resolves the Slice 2 public patient self-registration service.
     */
    public static function patient_registration_service(): PatientRegistrationService {
        return new PatientRegistrationService(
            self::db(),
            new PatientLoginRepository( self::db() ),
            new PatientSessionProofStore(),
            self::patient_session_scope(),
            self::rate(),
            new PatientNidHmac(),
            new PatientIdentityRepository( self::db() ),
            self::patient_identity_service(),
            self::patient_identity_activator(),
            self::audit(),
            self::op(),
            self::licenseGate(),
            static function ( int $clinic_id, string $mobile, int $patient_id ): void {
                $clinic_name = (string) ( self::db()->fetchValue(
                    'SELECT name FROM ' . self::db()->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [ $clinic_id ]
                ) ?? '' );
                if ( '' === trim( $clinic_name ) ) {
                    $clinic_name = 'مرکز درمانی';
                }
                self::smsService()->sendEvent(
                    $clinic_id,
                    \ClinicCore\Domain\Sms\SmsEvents::PATIENT_BINDING_VERIFIED,
                    $mobile,
                    [ 'clinic_name' => $clinic_name ],
                    'patient_binding',
                    $patient_id,
                    false
                );
            },
            self::patient_access()
        );
    }

    /**
     * Registry Providerهای SMS + Adapterهای داخلی + Hook افزونه‌پذیری (ADR-0025).
     */
    public static function providers(): SmsProviderRegistry
    {
        if ( self::$providers !== null && self::singleton_pid_matches( 'providers' ) ) {
            return self::$providers;
        }
        try {
            $registry = new SmsProviderRegistry();
            $registry->register(new LogSmsProvider(self::op()));
            // Phase 2 (§A-3 / RT-6): `sms.generic` **per-Clinic** است. اگر همین‌جا
            // خوانده می‌شد، پیکربندیِ Clinicِ bootstrap برای کلِ فرآیند freeze
            // می‌شد. اکنون یک Closure پاس می‌شود که در **لحظهٔ استفاده** و برای
            // Clinicِ فعالِ همان عملیات حل می‌شود. نتیجهٔ جانبیِ مهم: ساختِ
            // registry دیگر به Scope نیاز ندارد (RT-4).
            $registry->register(new GenericApiSmsProvider(
                static fn (): array => (array) self::settings()->get('sms.generic', [])
            ));
            // CPMS-20261224-052 (box B6): the Iranian panels, each built from its
            // own official documentation. IPPanel (which includes MaxSMS) is
            // registered first because the box asks for it to be built first.
            $http      = new \ClinicCore\Infrastructure\Sms\Http\WpSmsHttpClient();
            $providers = array(
                new \ClinicCore\Infrastructure\Sms\Providers\IppanelSmsProvider( $http ),
                new \ClinicCore\Infrastructure\Sms\Providers\KavenegarSmsProvider( $http ),
                new \ClinicCore\Infrastructure\Sms\Providers\MelipayamakSmsProvider( $http ),
                new \ClinicCore\Infrastructure\Sms\Providers\SmsIrSmsProvider( $http ),
                new \ClinicCore\Infrastructure\Sms\Providers\FarazSmsProvider( $http ),
                new \ClinicCore\Infrastructure\Sms\Providers\GhasedakSmsProvider( $http ),
                new \ClinicCore\Infrastructure\Sms\Providers\CustomConnectionSmsProvider( $http ),
            );
            foreach ( $providers as $cpms_recall_provider ) {
                $registry->register( $cpms_recall_provider );
            }
            if (function_exists('do_action')) {
                do_action('cpms_sms_provider', $registry);
            }
            self::$providers = $registry;
        } catch ( \Throwable $exception ) {
            if ( null === self::$providers ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'providers' );

        return self::$providers;
    }

    public static function vault(): CredentialVault
    {
        if (self::$vault === null) {
            self::$vault = new CredentialVault();
        }

        return self::$vault;
    }

    /**
     * LicenseGate (Seam — ADR-0023): F10 = Gate واقعی (SignedLicenseGate).
     * Business Services تغییر نمی‌کنند؛ وضعیت از state محلیِ امضاشده خوانده
     * می‌شود — **ممنوع:** Network Call به License Server در مسیر Booking
     * (فقط Job refresh شبکه می‌رود).
     *
     * نصب بدون سند معتبر → پنجرهٔ فعال‌سازی (تصمیم کارفرما): نصب تازه
     * ACTIVATION_PENDING (۳۰ روز) / نصب pre-F10 ACTIVATION_GRACE (۳۰ روز)؛
     * پایان پنجره بدون سند → RESTRICTED. حالت توسعه فقط صریح (CPMS_DEV_MODE
     * یا فیلتر cpms_license_dev_mode). ایمنی بیمار هرگز قفل نمی‌شود (§1).
     */
    public static function licenseGate(): LicenseGate
    {
        if ( self::$license_gate !== null && self::singleton_pid_matches( 'licenseGate' ) ) {
            return self::$license_gate;
        }
        try {
            self::$license_gate = new SignedLicenseGate(
                self::licenseService(),
                new \ClinicCore\Infrastructure\Repository\ReturningPatientRepository( self::db() )
            );
        } catch ( \Throwable $exception ) {
            if ( null === self::$license_gate ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'licenseGate' );

        return self::$license_gate;
    }

    /**
     * سرویس لایسنس (F10) — وضعیت محلی + همگام‌سازی با سرور فروشنده (Job).
     */
    public static function licenseService(): LicenseService
    {
        if ( self::$licenses !== null && self::singleton_pid_matches( 'licenses' ) ) {
            return self::$licenses;
        }
        try {
            self::$licenses = new LicenseService(
                new LicenseRepository( self::db() ),
                self::licenseGateway(),
                self::db(),
                new LicensePolicy()
            );
        } catch ( \Throwable $exception ) {
            if ( null === self::$licenses ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'licenses' );

        return self::$licenses;
    }

    public static function licenseGateway(): VendorGateway
    {
        if ( self::$gateway !== null && self::singleton_pid_matches( 'gateway' ) ) {
            return self::$gateway;
        }
        try {
            $server_url = (string) self::settings()->get( 'license.server_url', '' );
        } catch ( \Throwable ) {
            $server_url = ''; // قبل از Migration — غیرفعال (NOT_CONFIGURED)
        }
        self::$gateway = new HttpVendorGateway( [ 'server_url' => $server_url ] );
        self::singleton_pid_record( 'gateway' );

        return self::$gateway;
    }

    public static function smsService(): SmsService
    {
        if ( self::$sms_service !== null && self::singleton_pid_matches( 'sms_service' ) ) {
            return self::$sms_service;
        }
        try {
            // Phase 2 (§5-D / RT-4 / RT-6): این سرویس دیگر یک `Settings`
            // Clinic-مشخص را در لحظهٔ ساخت نمی‌گیرد، بلکه کارخانهٔ per-Clinic +
            // یک resolverِ scope می‌گیرد. پس:
            //  (۱) ساختنش به هیچ Clinic‌ای نیاز ندارد ⇒ مرزِ tick نمی‌افتد؛
            //  (۲) singleton بودنش بی‌خطر است ⇒ Clinicِ bootstrap میخ نمی‌شود.
            self::$sms_service = new SmsService(
                self::db(),
                self::settingsFactory(),
                self::providers(),
                self::vault(),
                self::audit(),
                self::op(),
                self::jobs(),
                static fn (): int => self::scope()->clinicId
            );
        } catch ( \Throwable $exception ) {
            if ( null === self::$sms_service ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'sms_service' );

        return self::$sms_service;
    }

    // ============ DI ============

    /**
     * True when this process recorded ownership of singleton slot $slot.
     * An absent slot, or one recorded by another (fork-parent) process,
     * returns false, which obliges the accessor to rebuild.
     *
     * @param string $slot Ledger key (identical to the class-static name).
     */
    private static function singleton_pid_matches( string $slot ): bool {
        return isset( self::$singleton_pids[ $slot ] ) && self::$singleton_pids[ $slot ] === (int) getmypid();
    }

    /**
     * Record that this process built singleton slot $slot.
     *
     * @param string $slot Ledger key (identical to the class-static name).
     */
    private static function singleton_pid_record( string $slot ): void {
        self::$singleton_pids[ $slot ] = (int) getmypid();
    }

    /**
     * CPMS-20261224-052 — the return reminder (recall).
     *
     * Built on demand and not cached: the service holds no state beyond the
     * database handle, and building it fresh keeps it scope-neutral in the same
     * way SmsService is (see the note at the top of that class).
     */
    public static function recall_service(): \ClinicCore\Application\Recall\RecallService {
        return new \ClinicCore\Application\Recall\RecallService( self::db() );
    }

    /** Who may read and write a return reminder (box B2). */
    public static function recall_access(): \ClinicCore\Application\Recall\RecallAccess {
        return new \ClinicCore\Application\Recall\RecallAccess(
            new \ClinicCore\Infrastructure\Repository\MembershipRepository( self::db() ),
            self::authorization_service(),
            self::doctor_patient_scope()
        );
    }

    /** The job that sends the reminder SMS (box B4). */
    public static function recall_reminder_handler(): \ClinicCore\Application\Jobs\RecallReminderHandler {
        return new \ClinicCore\Application\Jobs\RecallReminderHandler(
            self::db(),
            self::recall_service(),
            self::settingsFactory()
        );
    }

    public static function db(): CpmsDb
    {
        global $wpdb;
        if ( self::$db !== null && self::singleton_pid_matches( 'db' ) ) {
            return self::$db;
        }
        try {
            if ( null === self::$db ) {
                self::$db = new CpmsDb( $wpdb );
            } else {
                // Forked process reusing the inherited pre-fork singleton:
                // give it a private connection (see the ledger docblock
                // above); fall back to the inherited singleton if a fresh
                // one cannot be built, i.e. never worse than before.
                self::$db = self::forked_db_copy( $wpdb ) ?? new CpmsDb( $wpdb );
            }
        } catch ( \Throwable $exception ) {
            if ( null === self::$db ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'db' );

        return self::$db;
    }

    /**
     * Build a private CpmsDb for this process on a fresh connection, the
     * same pattern the Integration fork helpers use for child connections.
     * Returns null when the DB constants are unavailable or the fresh
     * connection cannot be built.
     */
    private static function forked_db_copy( \wpdb $inherited ): ?CpmsDb {
        if ( ! defined( 'DB_HOST' ) || ! defined( 'DB_USER' ) || ! defined( 'DB_NAME' ) ) {
            return null;
        }
        try {
            $fresh = new \wpdb( DB_USER, defined( 'DB_PASSWORD' ) ? DB_PASSWORD : '', DB_NAME, DB_HOST );
            if ( ! method_exists( $fresh, 'set_prefix' ) ) {
                return null;
            }
            $fresh->set_prefix( $inherited->prefix );

            return new CpmsDb( $fresh );
        } catch ( \Throwable ) {
            return null;
        }
    }

    public static function op(): OpLogger
    {
        if ( self::$op !== null && self::singleton_pid_matches( 'op' ) ) {
            return self::$op;
        }
        try {
            self::$op = new OpLogger(self::db());
        } catch ( \Throwable $exception ) {
            if ( null === self::$op ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'op' );

        return self::$op;
    }

    /**
     * 2026-10-15 — واگذاری صریح و محدود مجوزهای مالی حساس توسط مدیر کلینیک
     * (Product Decision: docs/decisions/2026-10-15-financial-authorization-policy.md).
     * از همان ذخیره‌سازی Override عضویت و همان موتور مجوز استفاده می‌کند.
     */
    public static function finance_delegation_service(): FinanceDelegationService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new FinanceDelegationService(
                    self::db(),
                    new MembershipRepository( self::db() ),
                    self::membership_service(),
                    self::audit()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * Dedicated Management Portal orchestration (reads + authorized writes).
     */
    public static function management_portal_service(): ManagementPortalService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new ManagementPortalService(
                    self::organization_clinic_provisioning_service(),
                    self::authorization_service(),
                    new \ClinicCore\Application\Scope\TrustedClinicEstablisher( self::db(), new MembershipRepository( self::db() ) ),
                    new MembershipRepository( self::db() ),
                    new LocationRepository( self::db() ),
                    new ClinicianRepository( self::db() ),
                    new ClinicRepository( self::db() )
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    /**
     * Facility-aware onboarding (hospital network / medical building), same
     * service the admin wizard uses. It authorizes by Organization authority and
     * is transport-agnostic, so the frontend portal can drive it without wp-admin.
     */
    public static function facility_setup_service(): \ClinicCore\Application\Onboarding\FacilitySetupService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            try {
                $service = new \ClinicCore\Application\Onboarding\FacilitySetupService(
                    self::db(),
                    self::organization_clinic_provisioning_service(),
                    self::location_service(),
                    self::location_repository(),
                    self::authorization_service(),
                    self::membership_service(),
                    new MembershipRepository( self::db() ),
                    self::clinicianRepository(),
                    self::scheduleService(),
                    self::settingsFactory(),
                    self::audit()
                );
            } catch ( \Throwable $exception ) {
                if ( null === $service ) {
                    throw $exception;
                }
            }
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    public static function organization_clinic_provisioning_service(): \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService {
        return new \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService( self::db(), self::audit() );
    }

    /**
     * ADR-0032 — the «ساختمان پزشکان» run of the SINGLE setup wizard. A thin
     * orchestrator over facility_setup_service(); it holds no state of its own
     * beyond the per-Clinic run record and grants no authority by existing.
     */
    public static function building_setup_run_service(): \ClinicCore\Application\Onboarding\BuildingSetupRunService {
        static $service     = null;
        static $service_pid = null;
        if ( $service === null || $service_pid !== (int) getmypid() ) {
            $service     = new \ClinicCore\Application\Onboarding\BuildingSetupRunService();
            $service_pid = (int) getmypid();
        }

        return $service;
    }

    public static function audit(): AuditLogger
    {
        if ( self::$audit !== null && self::singleton_pid_matches( 'audit' ) ) {
            return self::$audit;
        }
        try {
            self::$audit = new AuditLogger(self::db(), self::op());
        } catch ( \Throwable $exception ) {
            if ( null === self::$audit ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'audit' );

        return self::$audit;
    }

    public static function jobs(): JobQueue
    {
        if ( self::$jobs !== null && self::singleton_pid_matches( 'jobs' ) ) {
            return self::$jobs;
        }
        try {
            // Phase 17 — the queue persists; the fast wake-up is an advisory hint.
            self::$jobs = new JobQueue( self::db(), self::op(), new JobWake() );
        } catch ( \Throwable $exception ) {
            if ( null === self::$jobs ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'jobs' );

        return self::$jobs;
    }

    public static function loginRateLimiter(): LoginRateLimiter
    {
        if ( self::$login_rate_limiter !== null && self::singleton_pid_matches( 'login_rate_limiter' ) ) {
            return self::$login_rate_limiter;
        }
        try {
            self::$login_rate_limiter = new LoginRateLimiter( self::rate(), self::op() );
        } catch ( \Throwable $exception ) {
            if ( null === self::$login_rate_limiter ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'login_rate_limiter' );

        return self::$login_rate_limiter;
    }

    public static function rate(): RateLimiter
    {
        if ( self::$rate !== null && self::singleton_pid_matches( 'rate' ) ) {
            return self::$rate;
        }
        try {
            self::$rate = new RateLimiter(self::db());
        } catch ( \Throwable $exception ) {
            if ( null === self::$rate ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'rate' );

        return self::$rate;
    }

    public static function idem(): Idempotency
    {
        if ( self::$idem !== null && self::singleton_pid_matches( 'idem' ) ) {
            return self::$idem;
        }
        try {
            self::$idem = new Idempotency(self::db());
        } catch ( \Throwable $exception ) {
            if ( null === self::$idem ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'idem' );

        return self::$idem;
    }

    public static function settings(): Settings
    {
        // F1-4: AuditLogger تزریق می‌شود تا هر تغییر Setting (قبل/بعد + کاربر) Audit شود.
        // Phase 2: Clinic پیش‌فرضِ Settings از Scope حل می‌شود (نه literal 1) —
        // در نصب تک‌کلینیکی همان Clinic تنها؛ در حالت مبهم CLINIC_SCOPE_REQUIRED.
        //
        // Phase 2 (RT-6): عمداً **بدون memo**. این متد در هر فراخوانی از Scopeِ
        // جاری مشتق می‌شود و کشِ واقعی در `SettingsFactory` با کلیدِ `clinicId`
        // است (§5-D-2). پیش از این، نمونهٔ میخ‌شده در `App::$settings` باعث
        // می‌شد Clinicِ bootstrap برای کلِ فرآیندِ PHP پیکربندی بدهد و
        // `A → B → A` در گامِ B همان A را برگرداند. هزینهٔ حذفِ memo یک
        // lookup آرایه‌ای است (نه Query) — `Settings::$cache` هم per-Clinic است.
        return self::settingsFactory()->forClinic(self::scope()->clinicId);
    }

    /**
     * پیکربندیِ Clinic-local **بدونِ الزام به Scope**.
     *
     * برخلاف `settings()` که در نصبِ چند-Clinic بدونِ انتخابِ صریح
     * `CLINIC_SCOPE_REQUIRED` می‌دهد، این متد برای «عملیاتِ سطح نصب» است:
     * اگر Scopeِ معتبری موجود باشد همان پیکربندی برمی‌گردد، وگرنه `null`
     * (بدونِ ساخت/حدسِ Clinic). مصرف‌کننده باید `null` را «پیکربندیِ
     * Clinic-local در این بافت خوانده نمی‌شود» تفسیر کند، نه «پیش‌فرض».
     */
    public static function clinic_settings_or_null(): ?Settings {
        try {
            return self::settings();
        } catch ( ScopeRequiredException ) {
            return null;
        } catch ( \Throwable ) {
            return null;
        }
    }

    /**
     * کارخانهٔ `Settings` per-Clinic (§5-D-2) — نقطهٔ یکتای ساختِ پیکربندی.
     *
     * ساختنش به هیچ Clinic/Scope‌ای نیاز ندارد، پس سرویس‌هایی که آن را نگه
     * می‌دارند scope-neutral می‌مانند و مرزِ tick با `CLINIC_SCOPE_REQUIRED`
     * نمی‌افتد (RT-4).
     */
    public static function settingsFactory(): SettingsFactory
    {
        if ( self::$settings_factory !== null && self::singleton_pid_matches( 'settings_factory' ) ) {
            return self::$settings_factory;
        }
        try {
            self::$settings_factory = new SettingsFactory( self::db(), self::audit() );
        } catch ( \Throwable $exception ) {
            if ( null === self::$settings_factory ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'settings_factory' );

        return self::$settings_factory;
    }

    /**
     * تنظیمات اسکالر سطح نصب (Phase 2) — فعلاً فقط `notif.archive_days`.
     *
     * بدون Clinic/Scope/کاربر؛ خواندن/نوشتن از wp_options با `autoload=no`.
     * کاملاً خنثی نسبت به Scope است، پس singleton بودنش بی‌خطر است (هیچ
     * Clinicِ bootstrapای میخ نمی‌شود).
     */
    public static function installationSettings(): InstallationSettings
    {
        if (self::$installationSettings === null) {
            self::$installationSettings = new InstallationSettings();
        }

        return self::$installationSettings;
    }

    /**
     * Scope فعال درخواست جاری — Phase 2 (ADR-0031).
     *
     * ترتیب: Scope صریحِ درخواست (ScopeContext) → Resolution سیستمی
     * (دقیقاً یک Clinic؛ در غیر این صورت Fail-Closed). هیچ مقدار ثابتی
     * به‌عنوان «کلینیک پیش‌فرض» وجود ندارد (AD-13).
     */
    public static function scope(): ClinicScope
    {
        $explicit = ScopeContext::tryGet();
        if ($explicit !== null) {
            return $explicit;
        }

        return SystemClinicResolver::resolve(self::db());
    }

    /**
     * باطل‌سازی کش‌های Scope (تست‌ها / تغییر دادهٔ Clinic در طول فرآیند).
     */
    public static function resetScope(): void
    {
        ScopeContext::clear();
        SystemClinicResolver::flush();
        // C6 (bug 1 census): cache تنظیمات per-clinic است و با تغییر Scope باید
        // باطل شود. Phase 2: `settings()` دیگر نمونهٔ میخ‌شده ندارد و هر بار از
        // Scope مشتق می‌شود، پس فقط کشِ **داده** لازم است خالی شود.
        Settings::flushCache();
        if ( null !== self::$patient_session_scope ) {
            self::$patient_session_scope->reset_in_process_state();
        }
        \ClinicCore\Application\Auth\PatientAccess::clear_rest_request_verifications();
    }

    /**
     * تعویض Scope صریح بدون flush رزولور سیستمی — مرز REST/Job تو در تو.
     */
    public static function replaceExplicitScope(?ClinicScope $scope): void
    {
        if ($scope instanceof ClinicScope) {
            ScopeContext::set($scope);
        } else {
            ScopeContext::clear();
        }
        Settings::flushCache();
    }

    public static function migrations(): MigrationRunner
    {
        if ( self::$migrations !== null && self::singleton_pid_matches( 'migrations' ) ) {
            return self::$migrations;
        }
        try {
            self::$migrations = new MigrationRunner(
                self::db(),
                self::op(),
                CPMS_PLUGIN_DIR . 'src/Migrations'
            );
        } catch ( \Throwable $exception ) {
            if ( null === self::$migrations ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'migrations' );

        return self::$migrations;
    }

    /**
     * سرویس بکاپ/بازیابی (F10 — spec §22–§25). مقصد = ProtectedBackupStore
     * محلی؛ Remote (S3/SFTP) = V1.1 (Runbook در docs/backup).
     *
     * OD-9 — ریشهٔ فعال بکاپ باید بیرون از DocumentRoot باشد. اگر Setting
     * `backup.storage_path` (یا ثابت CPMS_PRIVATE_STORAGE_DIR) به مسیری داخل
     * webroot اشاره کند، مسیر **عوض نمی‌شود** و مخزن به‌صورت صریح به یک
     * «مبدأ legacy فقط‌خواندنی» تنزل می‌یابد: خواندن برای verification و
     * recovery ادامه دارد، ولی هر نوشتن (بکاپ جدید/حذف) Fail-Closed خطا
     * می‌دهد تا اپراتور مسیر را اصلاح کند. هیچ fallback بی‌صدایی نیست.
     */
    public static function backupService(): BackupService
    {
        // M-2 GREEN: backup.storage_path سطح نصب (InstallationSettings) است،
        // نه Clinic-bound. عمداً بدون کش تا تغییر مسیر بلافاصله اثر کند.
        $installation = self::installationSettings();
        $configured = trim($installation->getBackupStoragePath());
        $base = $configured !== '' ? $configured : ProtectedBackupStore::defaultBasePath();
        $store = PrivateStorageLocation::isInsideWebRoot($base)
            ? ProtectedBackupStore::legacySource($base)
            : ProtectedBackupStore::active($base);

        // Multi-Clinic File Roots (M-2 blocker fix):
        // منبع معتبر ریشه‌های فعال بالینی: cpms_clinics + cpms_settings
        // (files.storage_path per-Clinic). BackupService خودش از DB همهٔ
        // ریشه‌های فعال را می‌آورد و duplicate را یک‌بار جمع می‌کند؛ پس
        // اینجا فقط یک ریشهٔ پیش‌فرضِ امن به‌عنوان fallback/injected
        // برای سازگاری با تست‌های قدیمی می‌دهیم تا Job هرگز
        // CLINIC_SCOPE_REQUIRED نگیرد و تمام فایل‌های فعال پوشش داده شوند.
        $filesBase = PrivateStorageLocation::path('clinic-files');

        return new BackupService(
            self::db(),
            $store,
            new BackupSqlDumper(self::db()),
            $installation,
            self::audit(),
            self::op(),
            $filesBase
        );
    }

    /**
     * سرویس به‌روزرسانی امن (ADR-0029) — بررسی دستی/کش؛ بدون شبکه در
     * صفحات عادی. Entitlement از LicenseService (feature `updates`).
     */
    public static function updateService(): UpdateService
    {
        // Installation-wide update operation must not require an ambient
        // ClinicScope: in a multi-Clinic install no Clinic is inferred.
        $settings = self::clinic_settings_or_null();

        // CPMS Classic Admin UX (B) — نمونهٔ بدونِ Scope هیچ‌گاه memo نمی‌شود؛
        // وگرنه اولین فراخوانیِ سطحِ نصب، نمونهٔ Clinic-محورِ بعدی را می‌گیرد و
        // کانال/بازهٔ ذخیره‌شدهٔ همان Clinic خوانده نمی‌شود.
        if ( null === $settings ) {
            return new UpdateService(
                null,
                self::licenseService(),
                new HttpUpdateMetadataGateway( [ 'server_url' => '' ] )
            );
        }

        // کلیدِ کش = Clinicِ همان Settings. پیش از این یک `static $updates`
        // تک‌متغیره بود: در یک فرآیندِ PHP با چند Clinic (WP-CLI، تست‌ها، یا
        // درخواستی که Scope را عوض می‌کند) نمونهٔ Clinicِ اول برای Clinicِ دوم
        // برگردانده می‌شد — یعنی نشتِ پیکربندیِ بین‌Clinic.
        $key = $settings->clinicId();
        if ( ! isset( self::$update_services[ $key ] )
            || ! self::singleton_pid_matches( 'update_services:' . $key )
        ) {
            try {
                $server_url = (string) $settings->get( 'license.server_url', '' );
            } catch ( \Throwable ) {
                $server_url = '';
            }
            self::$update_services[ $key ] = new UpdateService(
                $settings,
                self::licenseService(),
                new HttpUpdateMetadataGateway( [ 'server_url' => $server_url ] )
            );
            self::singleton_pid_record( 'update_services:' . $key );
        }

        return self::$update_services[ $key ];
    }

    /**
     * پل هوک‌های به‌روزرسانی وردپرس (F10 / ADR-0029) — transient + plugins_api +
     * صحت بسته پیش از نصب. بدون حالت؛ singleton برای یک‌بار ثبت هوک.
     */
    public static function wpUpdateBridge(): WpUpdateBridge
    {
        static $bridge     = null;
        static $bridge_pid = null;
        if ( $bridge === null || $bridge_pid !== (int) getmypid() ) {
            try {
                // Phase 2 (رگرسیون 1f8b36d): سرویس Lazy — App::boot نباید
                // Scope/Settings را resolve کند (نصبِ پیش از Migration / bootstrap
                // تست‌ها). Provider فقط داخل هوک‌ها صدا زده می‌شود و آنجا هم
                // fail-soft است (WpUpdateBridge).
                $bridge = new WpUpdateBridge( static fn (): UpdateService => self::updateService() );
            } catch ( \Throwable $exception ) {
                if ( null === $bridge ) {
                    throw $exception;
                }
            }
            $bridge_pid = (int) getmypid();
        }

        return $bridge;
    }

    /**
     * Health/سازگاری سیستم (F10 — spec §40). بدون PHI.
     */
    public static function system_health_service(): SystemHealthService {
        // Installation-wide health must be readable on a multi-Clinic install
        // with no ambient ClinicScope. Clinic-local settings are passed only
        // when a trusted scope already exists; no Clinic is ever inferred.
        //
        // کلیدِ کش = Clinicِ همان Scope (`null` ⇒ سطح نصب). یک `static` تک‌متغیره
        // نشت می‌داد: نمونه‌ای که با Scopeِ Clinic A ساخته شد، در همان فرآیند
        // برای Clinic B هم برگردانده می‌شد و گزارشِ سلامت پیکربندیِ Clinic اشتباه
        // (مثلاً ریشهٔ فایل یا کانال به‌روزرسانی) را می‌خواند.
        $settings = self::clinic_settings_or_null();
        $key      = null === $settings ? 'installation' : 'clinic:' . $settings->clinicId();

        if ( ! isset( self::$health_services[ $key ] )
            || ! self::singleton_pid_matches( 'health_services:' . $key )
        ) {
            self::$health_services[ $key ] = new SystemHealthService(
                self::db(),
                $settings,
                self::installationSettings(),
                self::licenseService(),
                self::backupService(),
                self::updateService(),
                self::op()
            );
            self::singleton_pid_record( 'health_services:' . $key );
        }

        return self::$health_services[ $key ];
    }

    public static function dispatcher(): JobsDispatcher
    {
        if ( self::$dispatcher !== null && self::singleton_pid_matches( 'dispatcher' ) ) {
            return self::$dispatcher;
        }
        try {
            $queue = self::jobs();
            $db = self::db();
            $op = self::op();
            // Phase 2 (Slice 1B.1 — یافتهٔ بازبینی M-3): enforcementِ طبقه‌بندیِ
            // T/S/W اکنون **پیش‌فرضِ** `JobsDispatcher` است. پس production با
            // همان ساختِ معمولی fail-closed است و نمی‌تواند «تصادفاً» یک
            // dispatcherِ سهل‌گیر بسازد؛ opt-out فقط با درخواستِ صریحِ
            // زیرساختِ عمومیِ تست ممکن است.
            $dispatcher = new JobsDispatcher($queue, $op);

            // Phase 2 (RT-4 / RT-14) — ساختِ Handlerها **lazy** است.
            //
            // پیش از این، همهٔ Handlerها (و با آن‌ها `self::settings()` →
            // `App::scope()`) در همین‌جا و در لحظهٔ **ساختِ dispatcher** حل
            // می‌شدند. در نصبِ چندکلینیکیِ بدونِ کاربر/scope، کلِ tick پیش از هر
            // `claim()` با `CLINIC_SCOPE_REQUIRED` می‌افتاد — fail-closed ولی
            // خشن/سراسری.
            //
            // اکنون ساختِ Handler به داخلِ callableِ ثبت‌شده منتقل شده، یعنی
            // **داخلِ `try/catch` موجودِ هر handler در `JobsDispatcher::tick()`**.
            // نتیجه بدونِ دست زدن به `tick()`:
            //   - ساختِ dispatcher به هیچ Clinic‌ای نیاز ندارد (RT-4)؛
            //   - شکستِ scopeِ **یک** job فقط همان job را `failed` می‌کند و jobهای
            //     بی‌ارتباطِ همان tick اجرا می‌شوند (RT-14).
            //
            // وابستگی‌های واقعاً سطح نصب (db/op/queue/rate/idem/vault/providers)
            // بدون scope ساخته می‌شوند؛ وابستگی‌های Clinic-دار فقط در لحظهٔ اجرای
            // همان job حل می‌شوند.
            $dispatcher
                ->register('holds.expire', static function (array $payload) use ($db): void {
                    (new HoldsExpireHandler($db))($payload);
                })
                ->register('cleanup.otp', static function (array $payload) use ($db): void {
                    (new OtpCleanupHandler($db))($payload);
                })
                ->register('cleanup.rate_limits', static function (array $payload): void {
                    (new RateLimitCleanupHandler(self::rate()))([]);
                })
                ->register('cleanup.idem', static function (array $payload): void {
                    (new IdemCleanupHandler(self::idem()))([]);
                })
                ->register('cleanup.oplog', static function (array $payload) use ($db): void {
                    // S (installation-scoped) — scope-neutral، مثل notif.dispatch:
                    // روزهای retention از InstallationSettings (wp_options) می‌آید؛
                    // هیچ App::scope()/Settingsِ Clinic/کاربر/ScopeContext‌ای لمس نمی‌شود.
                    (new OpLogCleanupHandler($db, self::installationSettings()))($payload);
                    try {
                        ( new PatientCsvImportStagingStore() )->cleanup_expired();
                    } catch ( \Throwable $cleanup_error ) {
                        // Stage cleanup is best-effort; keep log retention independent.
                        unset( $cleanup_error );
                    }
                })
                ->register('slots.generate', static function (array $payload) use ($db, $op): void {
                    (new SlotsGenerateHandler($db, self::settingsFactory(), $op))($payload);
                })
                ->register(
                    'appointment.cancel_notify',
                    static function ( array $payload ): void {
                        self::bookingService()->dispatch_cancellation_notification( (int) ( $payload['appointment_id'] ?? 0 ) );
                    }
                )
                ->register('sms.send', static function (array $payload): void {
                    // T: Clinic از مالکیتِ ردیفِ پیام حل می‌شود (SmsService).
                    (new SmsSendJobHandler(self::smsService()))($payload);
                })
                ->register('visits.no_show', static function (array $payload): void {
                    (new VisitsNoShowHandler(self::visitService(), self::jobs(), self::db(), self::op()))($payload);
                })
                ->register('handwriting.gc', static function (array $payload): void {
                    (new HandwritingGcHandler(self::handwritingService()))($payload);
                })
                ->register('notif.dispatch', static function (array $payload) use ($db): void {
                    // W-sweep scope-neutral: dispatch (queued->sent) + archive
                    // retention both run through NotificationRepository; the
                    // retention window comes from InstallationSettings
                    // (installation-level wp_options) — no App::scope(), no
                    // Clinic Settings, no user/request context.
                    (new NotifDispatchHandler(
                        new NotificationRepository($db),
                        self::installationSettings(),
                        self::exportService()
                    ))($payload);
                })
                ->register('appt.reminder', static function (array $payload) use ($db, $op): void {
                    // W-sweep: each Appointment owns its Clinic/Location. The
                    // handler therefore receives only scope-neutral services and
                    // resolves the per-Clinic NotificationService from persisted
                    // appointment data, never from ambient App::scope().
                    (new ApptReminderHandler(
                        $db,
                        self::smsService(),
                        static fn (int $clinicId): NotificationService => new NotificationService(
                            $db,
                            new NotificationRepository($db),
                            new MembershipRepository($db),
                            self::settingsFactory(),
                            static fn (): int => $clinicId,
                            $op
                        ),
                        self::jobs(),
                        $op
                    ))($payload);
                })
                ->register('fu.reminder', static function (array $payload) use ($db, $op): void {
                    // M-2 fu.reminder — scope-neutral + starvation continuation
                    // Per-Clinic NotificationService is resolved from durable row clinic_id via factory,
                    // matching proven patterns for visits.no_show, appt.reminder, slots.generate.
                    // Continuation uses existing job type fu.reminder and payload_json, no new type.
                    (new FollowUpReminderHandler(
                        $db,
                        self::settingsFactory(),
                        self::smsService(),
                        static fn (int $clinicId): NotificationService => new NotificationService(
                            $db,
                            new NotificationRepository($db),
                            new MembershipRepository($db),
                            self::settingsFactory(),
                            static fn (): int => $clinicId,
                            $op
                        ),
                        $op,
                        self::jobs()
                    ))($payload);
                })
                ->register(
                    'recall.reminder',
                    static function ( array $payload ): void {
                        self::recall_reminder_handler()( $payload );
                    }
                )
                ->register('report.export', static function (array $payload): void {
                    // T: Clinic از `payload_json.clinic_id` — ولی payload یک
                    // «انتخابِ عملیات» است، نه مجوز و نه contextِ موردِ اعتماد.
                    // ساختِ `ExportService` دیگر **هیچ** Clinic‌ای نمی‌خواهد
                    // (scope-neutral)، پس اینجا هیچ scope‌ای از payload bind
                    // نمی‌شود. اعتبارسنجیِ عددی، **مجوزِ عضویتِ فعال** و سپس
                    // حلِ وابستگی‌های Clinic همگی داخل `ExportService::generate()`
                    // و به همان ترتیب انجام می‌شود.
                    (new ReportExportHandler(self::exportService()))($payload);
                })
                ->register('license.refresh', static function (array $payload) use ($op): void {
                    (new LicenseRefreshHandler(self::licenseService(), $op))($payload);
                })
                ->register('backup.run', static function (array $payload) use ($op): void {
                    (new BackupRunHandler(self::backupService(), self::installationSettings(), $op))($payload);
                });

            self::$dispatcher = $dispatcher;
        } catch ( \Throwable $exception ) {
            if ( null === self::$dispatcher ) {
                throw $exception;
            }
        }
        self::singleton_pid_record( 'dispatcher' );

        return self::$dispatcher;
    }

    /**
     * Schedule Jobهای دوره‌ای (بعد از activation) — V1: فوری + یادآوری روزانه.
     */
    /**
     * جاب‌های تکرارشونده — **Idempotent**: اگر نسخه Queued از نوع جاب در صف
     * باشد، نسخه جدید ثبت نمی‌شود (tick هر دقیقه صدا می‌زند).
     *
     * @var array<string, int> type => priority
     */
    /** F1-7 — قفل یکپارچهٔ Tick: WP-Cron و `bin/cpms jobs tick` همان مکانیزم MySQL دارند. */
    public const TICK_LOCK = 'cpms_jobs_tick';

    /**
     * Phase 17 — سقفِ بستهٔ Tick مسیرِ Fast Wake.
     *
     * رویدادِ `cpms_jobs_wake` یک درخواستِ Loopback کوتاه است؛ برای اینکه یک
     * انفجارِ enqueue (مثلاً ۱۰۰ Job) به‌جای انتظار تا Tick دقیقه‌ای در همان
     * مسیرِ Fast شروع شود، همین یک فراخوانی (همان `App::runTick()` با قفلِ
     * موجود) تا این سقف پردازش می‌کند. تریگرِ دوره‌ای دقیقه‌ای دست‌نخورده است
     * (سقفِ خودش = ۲۰).
     */
    public const WAKE_TICK_LIMIT = 200;

    /**
     * Phase 2 (RT-12): عمومی شد تا گارْدِ drift بتواند **بدون Reflection** این
     * منبعِ زمان‌بندی را با registry زمانِ اجرا (`JobsDispatcher::registeredTypes()`)
     * و با `JobScopeRegistry` مقایسه کند. فقط تغییرِ visibility — بدون تغییرِ
     * رفتار.
     *
     * @var array<string, int> type => priority
     */
    public const RECURRING_JOBS = [
        'holds.expire' => 8,
        'slots.generate' => 3,
        // R4 (1.0): no-show is MANUAL-ONLY. The recurring visits.no_show sweep is
        // intentionally NOT scheduled; queued jobs no-op (VisitsNoShowHandler) and
        // the sweep is inert (VisitService::processNoShows). Re-enable here.
        'handwriting.gc' => 2, // ADR-0009 — سیاست نگهداری نسخه‌ها (idempotent هر Tick)
        'notif.dispatch' => 6, // F8 N-2/N-3 — queued→sent + Retention (idempotent هر Tick)
        'appt.reminder' => 4, // F8 FR-20.6 — یادآوری نوبت (Dedupe دو-لایه)
        'fu.reminder' => 4, // F8 — یادآوری Follow-Up (reminder_sent_at)
        // F9 — پاک‌سازی Retention (قبلاً Handlerها ثبت بودند اما زمان‌بندی نمی‌شدند)
        'cleanup.otp' => 1,
        'cleanup.rate_limits' => 1,
        'cleanup.idem' => 1, // Idempotency::cleanup — رشد بی‌کران را می‌بندد
        'cleanup.oplog' => 1, // F1-5 — Retention لاگ عملیاتی (retention.oplog_days؛ پیش‌فرض ۹۰ روز)
        // F10 — refresh مجوز: هر Tick چک می‌شود ولی شبکه فقط در refreshDue
        // (Backoff بر اساس شکست‌های پیاپی) لمس می‌شود — ADR-0023/ADR-0016
        'license.refresh' => 9,
        // F10 — بکاپ دوره‌ای: هر Tick چک می‌شود ولی فقط در صورت
        // backup.enabled + سررسید اجرا می‌شود (spec §22–§24)
        'backup.run' => 1,
    ];

    /**
     * یک چرخه کامل Runner — مسیر واحد برای WP-Cron و `bin/cpms jobs tick`:
     * ثبت Heartbeat + زمان‌بندی مجدد (Idempotent) جاب‌های دوره‌ای + پردازش صف.
     *
     * Regression (Pilot Gate): bin/cpms قبلاً scheduleRecurringJobs را صدا
     * نمی‌زد → در استقرار system-cron (J-4) جاب‌های دوره‌ای فقط یک‌بار
     * (بعد از Activate) اجرا و بعد برای همیشه متوقف می‌شدند (FR-5.5).
     *
     * F1-7 — قفل یکپارچه: قبل از این، GET_LOCK فقط در مسیر CLI بود و WP-Cron
     * بدون قفل Tick می‌کرد → Runnerهای دو SAPI می‌توانستند هم‌زمان اجرا شوند.
     * اکنون قفل در همین متد و روی هر دو مسیر است (تابع GET_LOCK سرور MySQL —
     * مستقل از Transaction/اتصال). Skip → `-1` (پیام CLI با isTickLocked()).
     */
    public static function runTick(int $limit = 20): int
    {
        if ( self::is_runtime_blocked_by_pending_schema() ) {
            return 0;
        }

        $db = self::db();
        $got = $db->fetchValue('SELECT GET_LOCK(%s, 0)', [self::TICK_LOCK]);
        if ((int) $got !== 1) {
            return -1; // Runner دیگری فعال است
        }

        try {
            self::recordTick();
            // جاب‌های تکرارشونده را (Idempotent) دوباره زمان‌بندی کن — بدون
            // این، هر جاب فقط یک‌بار (بعد از Activate) اجرا می‌شد (FR-5.5).
            self::scheduleRecurringJobs();

            return self::dispatcher()->tick($limit);
        } finally {
            $db->query('SELECT RELEASE_LOCK(%s)', [self::TICK_LOCK]);
        }
    }

    /**
     * F1-7 — آیا Tick دیگری (هر SAPI) الان قفل را گرفته؟ برای پیام CLI.
     * داخلِ خودِ Tick هم true برمی‌گرداند (قفل روی اتصالِ خودِ فرآیند است).
     */
    public static function isTickLocked(): bool
    {
        try {
            $free = self::db()->fetchValue('SELECT IS_FREE_LOCK(%s)', [self::TICK_LOCK]);

            return (int) $free !== 1;
        } catch (\Throwable) {
            return false; // قبل از Migration/بدون DB — گزارش «قفل» بی‌معناست
        }
    }

    public static function scheduleRecurringJobs(): void
    {
        if ( self::is_runtime_blocked_by_pending_schema() ) {
            return;
        }

        $queue = self::jobs();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        foreach (self::RECURRING_JOBS as $type => $priority) {
            // Queue-hardening: treat both QUEUED and PROCESSING as active.
            // Prevents duplicate root amplification while a chain is in flight.
            // After chain fully finishes (no queued/processing), fresh root is allowed.
            $alreadyActive = self::db()->fetchValue(
                'SELECT id FROM ' . self::db()->table('cpms_jobs') . ' WHERE type = %s AND status IN (%s, %s) LIMIT 1',
                [$type, \ClinicCore\Infrastructure\Queue\JobQueue::QUEUED, \ClinicCore\Infrastructure\Queue\JobQueue::PROCESSING]
            );
            if ($alreadyActive === null) {
                $queue->enqueue($type, [], $now, priority: $priority);
            }
        }

		// One active root per clinic. Lock the clinic row to serialize activation and tick scheduling.
		$db = self::db();
		foreach ( $db->fetchAll( 'SELECT id FROM ' . $db->table( 'cpms_clinics' ) . " WHERE status = 'active' ORDER BY id" ) as $clinic ) {
			$clinic_id = (int) $clinic['id'];
			$db->transactional(
				static function () use ( $db, $clinic_id, $queue, $now ): void {
					$owner = $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id = %d AND status = %s FOR UPDATE', [ $clinic_id, 'active' ] );
					if ( ! $owner ) {
						return;
					}
					$active = $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_jobs' ) . ' WHERE type = %s AND status IN (%s, %s) AND JSON_EXTRACT(payload_json, %s) = %d LIMIT 1', [ 'recall.reminder', 'queued', 'processing', '$.clinic_id', $clinic_id ] );
					if ( null === $active ) {
						$queue->enqueue( 'recall.reminder', [ 'clinic_id' => $clinic_id ], $now->modify( '+1 minute' ) );
					}
				}
			);
		}

    }
}
