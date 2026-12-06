<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Application\System\QueueDiagnosis;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;

/**
 * صفحه «CPMS (فنی و لاگ)» در wp-admin — فقط برای cpms_config (فنی).
 *
 * هیچ داده پزشکی اینجا نمایش داده نمی‌شود (ADR-0002).
 * V1: وضعیت + تنظیمات کلیدی؛ فرم کامل تنظیمات در F2+.
 *
 * Multi-Clinic: اطلاعات سطح نصب (نسخه، Schema، جداول، صف، Retention اعلان‌ها)
 * بدون Clinic نمایش داده می‌شود. تنظیمات Clinic-specific فقط پس از انتخاب
 * صریح یک Clinic مجاز (عضویت فعال + CONFIG همان Clinic) خوانده می‌شود؛ هیچ
 * Clinic تنها/اولی حدس زده نمی‌شود و App::settings() (که در نصب چند-Clinic
 * CLINIC_SCOPE_REQUIRED می‌دهد) این‌جا صدا زده نمی‌شود.
 */
final class SettingsAdmin
{
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cpms_save_settings', [self::class, 'save']);
        // UNINSTALL-TWO-MODES — بخش «حالت حذف» در همین صفحه و endpointهای آن
        // (admin-post + admin-ajax) با هم ثبت می‌شوند.
        UninstallModeAdmin::register();
    }

    public static function menu(): void
    {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'فنی و لاگ',
            'فنی و لاگ',
            'cpms_config',
            'cpms-settings',
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        if (!current_user_can('cpms_config')) {
            wp_die('دسترسی ندارید');
        }
        $version = App::migrations()->currentVersion();
        $tables = self::tableCount();
        $queue = App::queueHealth();
        // CPMS Classic Admin UX (E) — وضعیتِ دقیقِ صف: نصبِ تازه/رویدادِ غایب/
        // اجرای کهنه/Job شکست‌خورده از هم تفکیک می‌شوند.
        $queue_diagnosis = null;
        try {
            $queue_diagnosis = App::queue_diagnosis();
        } catch ( \Throwable ) {
            $queue_diagnosis = null;
        }
        global $wpdb;
        $failedRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, type, last_error, created_at FROM ' . $wpdb->prefix . 'cpms_jobs WHERE status = %s ORDER BY id DESC LIMIT 5', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'failed'
            ),
            ARRAY_A
        );

        // Clinic-specific configuration requires an explicit, authorized Clinic.
        $actor_user_id       = (int) get_current_user_id();
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display selector; verified against membership + CONFIG
        $clinic_choices      = AdminClinicSelector::choices( $actor_user_id, RolesAndCapabilities::CONFIG );
        $clinic_scope        = AdminClinicSelector::establish( $actor_user_id, $requested_clinic_id, RolesAndCapabilities::CONFIG );
        $selected_clinic_id  = null !== $clinic_scope ? (int) $clinic_scope->clinicId : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
        $settings            = $selected_clinic_id > 0 ? App::settingsFactory()->forClinic( $selected_clinic_id ) : null;
        ?>
        <div class="wrap" dir="rtl">
            <h1>CPMS — وضعیت فنی</h1>
            <?php if ( null !== $queue_diagnosis && 'healthy' !== (string) $queue_diagnosis['state'] ) : ?>
                <div class="notice <?php echo esc_attr( QueueDiagnosis::severity_is_blocking( (string) $queue_diagnosis['severity'] ) ? 'notice-error' : 'notice-warning' ); ?> cpms-queue-state" data-cpms-queue-state="<?php echo esc_attr( (string) $queue_diagnosis['state'] ); ?>">
                    <p><strong><?php echo esc_html( (string) $queue_diagnosis['label'] ); ?></strong></p>
                    <p><?php echo esc_html( (string) $queue_diagnosis['detail'] ); ?></p>
                    <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-system' ) ); ?>">جزئیات و ترمیم در «سلامت سیستم»</a></p>
                </div>
            <?php endif; ?>
            <?php if ($failedRows !== []) : ?>
                <h2>کارهای ناموفق اخیر</h2>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>شناسه</th><th>نوع</th><th>خطا</th>
                            <th>زمان ایجاد</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($failedRows as $job) : ?>
                        <tr>
                            <td><?php echo esc_html((string) $job['id']); ?></td>
                            <td><?php echo esc_html((string) $job['type']); ?></td>
                            <td><?php echo esc_html((string) $job['last_error']); ?></td>
                            <td><?php echo esc_html( CpmsUi::jalali_date_time( (string) $job['created_at'] ) ); ?></td>
                            <td><code>bin/cpms jobs retry <?php echo esc_html((string) $job['id']); ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <h2>اطلاعات و تنظیمات سطح نصب</h2>
            <p class="description">این مقادیر به هیچ درمانگاهی وابسته نیستند و در نصبِ چند‌درمانگاهی هم بدونِ انتخابِ درمانگاه خوانده می‌شوند.</p>
            <table class="form-table" role="presentation">
                <?php
                $last_tick_label = 'هرگز';
                if ( $queue['last_tick_at'] ) {
                    $last_tick = (int) $queue['last_tick_at'];
                    try {
                        $tick_date       = gmdate( 'Y-m-d', $last_tick );
                        $tick_time       = PersianDigits::digits( gmdate( 'H:i:s', $last_tick ) );
                        $last_tick_label = Jalali::format_display_ymd( $tick_date )
                            . ' ' . $tick_time . ' به وقت جهانی';
                    } catch ( \DomainException ) {
                        $last_tick_label = '—';
                    }
                }
                $plugin_version    = defined( 'CPMS_VERSION' ) ? CPMS_VERSION : 'dev';
                $plugin_version_fa = PersianDigits::digits( $plugin_version );
                $schema_version_fa = PersianDigits::digits( (string) $version );
                ?>
                <tr>
                    <th>آخرین اجرای صف</th>
                    <td><?php echo esc_html( $last_tick_label ); ?></td>
                </tr>
				<?php $failed_fa = PersianDigits::format_int( (int) $queue['failed'] ); ?>
				<tr><th>کارهای ناموفق</th><td><?php echo esc_html( $failed_fa ); ?></td></tr>
                <tr>
                    <th>نسخه افزونه</th>
                    <td><?php echo esc_html( $plugin_version_fa ); ?></td>
                </tr>
                <tr>
                    <th>نسخه ساختار</th>
                    <td><?php echo esc_html( $schema_version_fa ); ?></td>
                </tr>
				<?php
				$tables_fa       = PersianDigits::digits( (int) $tables );
				$archive_days    = App::installationSettings()->getNotifArchiveDays();
				$archive_days_fa = PersianDigits::format_int( $archive_days );
				?>
				<tr><th>تعداد جداول cpms_</th><td><?php echo esc_html( $tables_fa ); ?></td></tr>
				<tr>
					<th>Retention اعلان‌ها (روز)</th>
					<td><?php echo esc_html( $archive_days_fa ); ?></td>
				</tr>
            </table>

            <h2>تنظیمات درمانگاه‌محور (Clinic-local)</h2>
            <p class="description">این بخش به‌ازای هر درمانگاه جداست؛ برای دیدنِ آن باید درمانگاه را صریحاً انتخاب کنید. انتخابِ درمانگاه فقط زمینهٔ نمایش است و مجوز نمی‌سازد.</p>
            <?php AdminClinicSelector::render_selector( 'cpms-settings', 'cpms_settings_clinic', $clinic_choices, $selected_clinic_id, 'Clinic' ); ?>
            <?php if ( null === $settings ) : ?>
                <?php if ( null !== $requested_clinic_id ) : ?>
                    <div class="notice notice-error inline" data-cpms-clinic-scope="denied"><p>Clinic درخواست‌شده معتبر نیست یا عضویت فعال و مجوز CONFIG آن را ندارید؛ هیچ تنظیم Clinic-specific نمایش داده نشد.</p></div>
                <?php elseif ( [] === $clinic_choices ) : ?>
                    <div class="notice notice-info inline" data-cpms-clinic-scope="unavailable"><p>برای مشاهدهٔ تنظیمات Clinic-specific، عضویت فعال و مجوز CONFIG در یک Clinic لازم است. مدیر وردپرس به‌تنهایی مرجع Clinic نیست.</p></div>
                <?php else : ?>
                    <div class="notice notice-info inline" data-cpms-clinic-scope="required"><p>برای مشاهدهٔ تنظیمات Clinic-specific، Clinic را صریحاً از فهرست بالا انتخاب کنید؛ هیچ Clinic پیش‌فرضی حدس زده نمی‌شود.</p></div>
                <?php endif; ?>
            <?php else : ?>
            <table class="form-table" role="presentation" data-cpms-clinic-settings="<?php echo (int) $selected_clinic_id; ?>">
                <?php
                $display_settings = [
                    'OTP TTL (ثانیه)'        => 'otp.ttl_sec',
                    // نمایشِ فقط‌خواندنی؛ save() این صفحه مکانیزمِ ویرایش ندارد.
                    'سقف OTP هر IP (ساعت)'   => 'otp.ip_hourly_max',
                    'Hold نوبت (ثانیه)'      => 'booking.hold_ttl_sec',
                    'Grace No-Show (دقیقه)'  => 'queue.no_show_grace_minutes',
                    'بازه رزرو (روز)'        => 'booking.max_future_days',
                    'Retention Audit (سال)'  => 'retention.audit_years',
                    'Retention پرونده (سال)' => 'retention.record_years',
                ];
                foreach ( $display_settings as $label => $key ) :
                    $value_fa = PersianDigits::digits( (string) $settings->get( $key ) );
                    ?>
                    <tr>
                        <th><?php echo esc_html( $label ); ?></th>
                        <td><?php echo esc_html( $value_fa ); ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr><th>SMS Provider</th><td><?php echo esc_html((string) $settings->get('sms.provider')); ?></td></tr>
                <?php
                $quiet_start = (string) $settings->get( 'notif.quiet_hours_start' );
                $quiet_end   = (string) $settings->get( 'notif.quiet_hours_end' );
                $quiet_fa    = PersianDigits::digits( $quiet_start . ' – ' . $quiet_end );
                $report_raw  = (string) $settings->get( 'reports.max_range_days' );
                $report_fa   = PersianDigits::digits( $report_raw );
                ?>
                <tr><th>SMS Quiet Hours</th><td><?php echo esc_html( $quiet_fa ); ?></td></tr>
                <tr>
                    <th>سقف بازه گزارش (روز)</th>
                    <td><?php echo esc_html( $report_fa ); ?></td>
                </tr>
            </table>
            <?php endif; ?>
            <?php UninstallModeAdmin::render_section(); ?>
            <p class="description">
                یادآوری: این بخش صرفاً فنی است. دسترسی به PHI/Audit نیازمند Capability صریح
                (cpms_medical_read / cpms_audit_read) روی کاربر خاص است — نه صرفاً نقش مدیر وردپرس.
            </p>
        </div>
        <?php
    }

    public static function save(): void
    {
        // The capability gate answers 403 for a forbidden role; the request
        // gate below stays the generic validation failure.
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- capability registered by this plugin
        if ( ! current_user_can( 'cpms_config' ) ) {
            wp_die( esc_html__( 'دسترسی ندارید', 'cpms' ), '', [ 'response' => 403 ] );
        }
        if (!current_user_can('cpms_config') || !isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'cpms_save_settings')) {
            wp_die('اعتبارسنجی ناموفق');
        }
        // فرم ویدیویی در F2+ — در اینجا فقط Hook آماده است.
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=cpms-settings'));
        exit;
    }

    private static function tableCount(): int
    {
        global $wpdb;

        // فیکس گزارش نصب واقعی (D2): جداول واقعی `{prefix}cpms_*` هستند
        // (CpmsDb::table) — الگوی بدون prefix همیشه 0 برمی‌گرداند.
        // همان الگوی SystemHealthService::run (dbPrefix + 'cpms_%').
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s",
            $wpdb->prefix . 'cpms_%'
        ));
    }
}
