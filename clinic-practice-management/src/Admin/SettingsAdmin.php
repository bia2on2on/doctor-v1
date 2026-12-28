<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

// CPMS-20261224-059 (box D)
use ClinicCore\Admin\RefusalNotice;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Application\System\QueueDiagnosis;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;

/**
 * صفحه «تنظیمات» در wp-admin — هابِ برگه‌دار (عمومی و لاگ / پیامک / کدهای کوتاه)
 * برای cpms_config؛ هر برگه همان مجوزِ صفحهٔ مستقلِ خودش را می‌سنجد.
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
        add_action( 'admin_post_cpms_owned_page', array( PluginOwnedPages::class, 'handle' ) );
        add_action('admin_post_cpms_save_settings', [self::class, 'save']);
        // UNINSTALL-TWO-MODES — بخش «حالت حذف» در همین صفحه و endpointهای آن
        // (admin-post + admin-ajax) با هم ثبت می‌شوند.
        UninstallModeAdmin::register();
    }

    public static function menu(): void
    {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            // برچسبِ زیرمنو همان برچسب رَجیستری است: «تنظیمات» هابِ برگه‌دار است،
            // نه صفحهٔ فنیِ پیشین.
            'تنظیمات',
            'تنظیمات',
            'cpms_config',
            'cpms-settings',
            [self::class, 'render']
        );
    }

    /** برگه‌های هابِ تنظیمات (کلید => برچسب). */
    public const TABS = array(
        'general'    => 'عمومی و لاگ',
        'holidays'   => 'تقویم تعطیلی',   // CPMS-20261224-059 (box F)
        'sms'        => 'پیامک و اعلان‌ها',
        'shortcodes' => 'کدهای کوتاه',
    );

    /** برگهٔ فعال هنگام رندرِ بدنه داخلِ هاب ('' یعنی صفحهٔ مستقلِ قدیمی). */
    private static string $active_tab = '';

    /**
     * هابِ «تنظیمات» روی همان اسلاگِ cpms-settings — یک سرفصل، یک نوارِ برگه.
     *
     * مجوز برابر است با همان مجوزِ صفحهٔ قدیمی (cpms_config) برای ورود، و برای
     * هر برگه همان مجوزی که صفحهٔ قدیمیِ آن برگه می‌سنجید.
     */
    public static function render(): void
    {
        if (!current_user_can('cpms_config')) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        if ( in_array( MenuNavigation::section(), array( 'codes', 'owned' ), true ) ) {
            PluginOwnedPages::render( MenuNavigation::section() );
            return;
        }
        if ( MenuNavigation::settings( MenuNavigation::section() ) ) {
            return;
        }
        $tabs = self::allowed_tabs();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- فقط انتخابِ نمایشیِ برگه؛ هیچ مقداری ذخیره نمی‌شود
        $requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
        if ( ! isset( $tabs[ $requested ] ) ) {
            $requested = (string) array_key_first( $tabs );
        }

        echo '<div class="wrap" dir="rtl">';
        echo '<h1>تنظیمات</h1>';
        echo '<h2 class="nav-tab-wrapper" id="cpms-settings-tabs">';
        foreach ( $tabs as $key => $label ) {
            printf(
                '<a href="%s" class="nav-tab%s">%s</a>',
                esc_url( self::tab_url( (string) $key ) ),
                $key === $requested ? ' nav-tab-active' : '',
                esc_html( $label )
            );
        }
        echo '</h2>';

        self::$active_tab = $requested;
        if ( 'sms' === $requested ) {
            // CPMS-20261224-059 (box A) — the menu item «پیامک» opens THIS tab,
            // so the step-by-step guide belongs here as well as on the
            // dedicated SMS screen.
            self::render_sms_guide();
            SmsSettingsPage::render_body();
        } elseif ( 'holidays' === $requested ) {
            self::render_holidays_tab();
        } elseif ( 'shortcodes' === $requested ) {
            PublicShortcodeAdminPage::render_body();
        } else {
            self::render_body();
        }
        self::$active_tab = '';

        echo '</div>';
    }

    /**
     * برگه‌های مجاز برای کاربر جاری — همان شرطِ صفحه‌های قدیمی.
     *
     * @return array<string, string>
     */
    public static function allowed_tabs(): array {
        $tabs = array( 'general' => self::TABS['general'] );

        // CPMS-20261224-059 (box F) — the Clinic-wide holiday calendar. Same
        // capability the hub itself needs; this tab adds no new permission.
        if ( current_user_can( RolesAndCapabilities::CONFIG ) ) {
            $holiday_choices = AdminClinicSelector::choices( (int) get_current_user_id(), RolesAndCapabilities::CONFIG );
            if ( array() !== $holiday_choices ) {
                $tabs['holidays'] = self::TABS['holidays'];
            }
        }

        if ( current_user_can( RolesAndCapabilities::SMS_CONFIG ) ) {
            $choices = AdminClinicSelector::choices( (int) get_current_user_id(), RolesAndCapabilities::SMS_CONFIG );
            if ( array() !== $choices ) {
                $tabs['sms'] = self::TABS['sms'];
            }
        }

        if ( current_user_can( 'manage_options' ) ) {
            $tabs['shortcodes'] = self::TABS['shortcodes'];
        }

        return $tabs;
    }

    /**
     * CPMS-20261224-059 (box F) — the holiday calendar tab body.
     *
     * The Clinic is taken from the established scope, and stays out of the request.
     */
    private static function render_holidays_tab(): void {
        // CPMS-20261224-059 (box F) — the Clinic comes from the same selector the
        // other tabs of this hub use: an explicit request value that is checked
        // against the membership of this user plus the CONFIG capability. On a
        // site with several Clinics App::scope() throws, so it is not used here.
        $actor_user_id       = (int) get_current_user_id();
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display selector; verified against membership + CONFIG below.
        $clinic_scope        = AdminClinicSelector::establish( $actor_user_id, $requested_clinic_id, RolesAndCapabilities::CONFIG );
        $clinic_id           = null !== $clinic_scope ? (int) $clinic_scope->clinicId : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.

        if ( $clinic_id <= 0 ) {
            AdminClinicSelector::render_selector(
                'cpms-settings',
                'cpms_settings_clinic',
                AdminClinicSelector::choices( $actor_user_id, RolesAndCapabilities::CONFIG ),
                0,
                'مطب'
            );
            RefusalNotice::render_notice( 'no_clinic_selected' );

            return;
        }

        AdminClinicSelector::render_selector(
            'cpms-settings',
            'cpms_settings_clinic',
            AdminClinicSelector::choices( $actor_user_id, RolesAndCapabilities::CONFIG ),
            $clinic_id,
            'مطب'
        );
        ClinicHolidayPage::render( $clinic_id );
    }

    /**
     * CPMS-20261224-059 (box A) — the SMS setup guide on the settings tab that
     * the menu item «پیامک» opens.
     *
     * The Clinic is read through the same selector the tab itself is gated on.
     * When no single Clinic can be established the guide is still shown, because
     * the steps and the error table explain the work without a Clinic.
     */
    private static function render_sms_guide(): void {
        $clinic_id = 0;
        try {
            $actor_user_id       = (int) get_current_user_id();
            $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display selector; verified against membership + SMS_CONFIG below.
            $clinic_scope        = AdminClinicSelector::establish( $actor_user_id, $requested_clinic_id, RolesAndCapabilities::SMS_CONFIG );
            $clinic_id           = null !== $clinic_scope ? (int) $clinic_scope->clinicId : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
        } catch ( \Throwable $e ) {
            $clinic_id = 0;
        }

        SmsSetupGuideView::render_full( $clinic_id );
    }

    /** URL یک برگه در هاب. */
    public static function tab_url( string $tab ): string {
        return add_query_arg(
            array(
                'page' => 'cpms-settings',
                'tab'  => $tab,
            ),
            admin_url( 'admin.php' )
        );
    }

    /**
     * مقصدِ فرم/لینکِ یک بدنه: برگهٔ هاب وقتی داخلِ هاب رندر می‌شود، وگرنه
     * همان صفحهٔ مستقلِ قدیمی (رفتار قبلی بدون تغییر).
     */
    public static function body_page_url( string $legacy_slug, string $tab ): string {
        if ( '' !== self::$active_tab ) {
            return self::tab_url( $tab );
        }

        return add_query_arg( array( 'page' => $legacy_slug ), admin_url( 'admin.php' ) );
    }

    /** اسلاگِ صفحه براى انتخابگرهای Clinic داخلِ بدنه‌ها. */
    public static function body_page_slug( string $legacy_slug ): string {
        return '' !== self::$active_tab ? 'cpms-settings' : $legacy_slug;
    }

    /**
     * فیلدهای پنهانِ اضافی برای انتخابگرهای Clinic داخلِ بدنه‌ها: داخلِ هاب،
     * برگه باید حفظ شود؛ در صفحهٔ مستقل چیزی لازم نیست.
     *
     * @return array<string, string>
     */
    public static function body_extra_hidden( string $tab ): array {
        return '' !== self::$active_tab ? array( 'tab' => $tab ) : array();
    }

    /** برگهٔ فعال ('' هنگام رندرِ صفحهٔ مستقل). */
    public static function active_tab(): string {
        return self::$active_tab;
    }

    /**
     * بدنهٔ برگهٔ «عمومی و لاگ» — بدونِ wrapper و بدونِ سرفصل.
     */
    public static function render_body(): void {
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
        if ( null === $requested_clinic_id ) {
            // کاربرِ تک‌مطبی نباید مطب را خودش انتخاب کند؛ فقط وقتی هیچ مطبی
            // خواسته نشده و دقیقاً یک گزینهٔ مجاز هست. establish دوباره مجوز را می‌سنجد.
            $sole = AdminClinicSelector::sole_choice( $actor_user_id, RolesAndCapabilities::CONFIG );
            if ( null !== $sole ) {
                $requested_clinic_id = $sole;
            }
        }
        $clinic_choices     = AdminClinicSelector::choices( $actor_user_id, RolesAndCapabilities::CONFIG );
        $clinic_scope       = AdminClinicSelector::establish( $actor_user_id, $requested_clinic_id, RolesAndCapabilities::CONFIG );
        $selected_clinic_id = null !== $clinic_scope ? (int) $clinic_scope->clinicId : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
        $settings           = $selected_clinic_id > 0 ? App::settingsFactory()->forClinic( $selected_clinic_id ) : null;
        BuildingPracticeForms::practice( $selected_clinic_id );
        ?>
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
                $last_tick_label = 'هنوز اجرا نشده است';
                if ( $queue['last_tick_at'] ) {
                    $last_tick = (int) $queue['last_tick_at'];
                    try {
                        $tick_date = gmdate( 'Y-m-d', $last_tick );
                        $tick_time = PersianDigits::digits( gmdate( 'H:i:s', $last_tick ) );
                        // CPMS-20261224-059 (box E, audit G2) — the audit found
                        // the label «به وقت جهانی» confusing: the date IS shown in
                        // Jalali, and the note below says which clock the time is on.
                        $last_tick_label = Jalali::format_display_ymd( $tick_date )
                            . ' ساعت ' . $tick_time . ' (ساعت جهانی؛ تاریخ شمسی است)';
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
					<th>مدت نگهداری اعلان‌ها (روز)</th>
					<td><?php echo esc_html( $archive_days_fa ); ?></td>
				</tr>
            </table>

            <h2>تنظیمات مخصوص هر مطب</h2>
            <p class="description">این بخش به‌ازای هر درمانگاه جداست؛ برای دیدنِ آن باید درمانگاه را صریحاً انتخاب کنید. انتخابِ درمانگاه فقط زمینهٔ نمایش است و مجوز نمی‌سازد.</p>
            <?php AdminClinicSelector::render_selector( 'cpms-settings', 'cpms_settings_clinic', $clinic_choices, $selected_clinic_id, 'مطب' ); ?>
            <?php if ( null === $settings ) : ?>
                <?php if ( null !== $requested_clinic_id ) : ?>
                    <div class="notice notice-error inline" data-cpms-clinic-scope="denied"><p>مطب درخواست‌شده معتبر نیست یا عضویت فعال و مجوز CONFIG آن را ندارید؛ هیچ تنظیم مخصوص مطب نمایش داده نشد.</p></div>
                <?php elseif ( [] === $clinic_choices ) : ?>
                    <div class="notice notice-info inline" data-cpms-clinic-scope="unavailable"><p>برای مشاهدهٔ تنظیمات مخصوص مطب، عضویت فعال و مجوز CONFIG در یک مطب لازم است. مدیر وردپرس به‌تنهایی مرجع مطب نیست.</p></div>
                    <?php AdminClinicSelector::render_no_practice_notice(); ?>
                <?php else : ?>
                    <div class="notice notice-info inline" data-cpms-clinic-scope="required"><p>برای مشاهدهٔ تنظیمات مخصوص مطب، مطب را صریحاً از فهرست بالا انتخاب کنید؛ هیچ مطب‌ی به‌طور پیش‌فرض حدس زده نمی‌شود.</p></div>
                <?php endif; ?>
            <?php else : ?>
            <table class="form-table" role="presentation" data-cpms-clinic-settings="<?php echo (int) $selected_clinic_id; ?>">
                <?php
                $display_settings = [
                    'مدت اعتبار رمز یک‌بارمصرف (ثانیه)' => 'otp.ttl_sec',
                    // نمایشِ فقط‌خواندنی؛ save() این صفحه مکانیزمِ ویرایش ندارد.
                    'سقف تلاش رمز یک‌بارمصرف برای هر نشانی اینترنتی در ساعت' => 'otp.ip_hourly_max',
                    'مهلت نگهداری نوبت (ثانیه)'         => 'booking.hold_ttl_sec',
                    'مهلت ارفاقی عدم حضور (دقیقه)'      => 'queue.no_show_grace_minutes',
                    'بازه رزرو (روز)'                   => 'booking.max_future_days',
                    'مدت نگهداری رویدادنگاری (سال)'     => 'retention.audit_years',
                    'مدت نگهداری پرونده (سال)'          => 'retention.record_years',
                ];
                foreach ( $display_settings as $label => $key ) :
                    $value_fa = PersianDigits::digits( (string) $settings->get( $key ) );
                    ?>
                    <tr>
                        <th><?php echo esc_html( $label ); ?></th>
                        <td><?php echo esc_html( $value_fa ); ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr><th>ارائه‌دهندهٔ پیامک</th><td><?php echo esc_html( self::sms_provider_label( (string) $settings->get( 'sms.provider' ) ) ); ?></td></tr>
                <?php
                $quiet_start = (string) $settings->get( 'notif.quiet_hours_start' );
                $quiet_end   = (string) $settings->get( 'notif.quiet_hours_end' );
                $quiet_fa    = PersianDigits::digits( $quiet_start . ' – ' . $quiet_end );
                $report_raw  = (string) $settings->get( 'reports.max_range_days' );
                $report_fa   = PersianDigits::digits( $report_raw );
                ?>
                <tr><th>ساعت‌های توقف ارسال پیامک</th><td><?php echo esc_html( $quiet_fa ); ?></td></tr>
                <tr>
                    <th>سقف بازه گزارش (روز)</th>
                    <td><?php echo esc_html( $report_fa ); ?></td>
                </tr>
            </table>
            <?php endif; ?>
            <?php UninstallModeAdmin::render_section(); ?>
            <p class="description">
                یادآوری: این بخش صرفاً فنی است. دسترسی به اطلاعات سلامت شناسایی‌پذیر و رویدادنگاری نیازمند مجوز صریح
                (cpms_medical_read / cpms_audit_read) روی کاربر خاص است — نه صرفاً نقش مدیر وردپرس.
            </p>
        <?php
    }

    private static function sms_provider_label( string $provider ): string {
        return match ( $provider ) {
            '', 'log' => 'ثبت آزمایشی در گزارش',
            'generic_api' => 'رابط پیامک سفارشی',
            'ippanel' => 'ایران‌پنل',
            'kavenegar' => 'کاوه‌نگار',
            'ghasedak' => 'قاصدک',
            'farazsms' => 'فراز پیامک',
            'melipayamak' => 'ملی‌پیامک',
            'custom_connection' => 'اتصال سفارشی',
            default => $provider,
        };
    }

    public static function save(): void
    {
        // The capability gate answers 403 for a forbidden role; the request
        // gate below stays the generic validation failure.
        // phpcs:ignore WordPress.WP.Capabilities.Unknown -- capability registered by this plugin
        if ( ! current_user_can( 'cpms_config' ) ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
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
