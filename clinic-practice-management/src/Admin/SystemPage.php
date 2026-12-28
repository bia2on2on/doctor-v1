<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

// CPMS-20261224-059 (box D)
use ClinicCore\Admin\RefusalNotice;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\System\CronScheduleRepair;
use ClinicCore\Application\System\QueueDiagnosis;
use ClinicCore\Application\System\SystemHealthService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Backup\BackupVerificationErrorCodes;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Infrastructure\Licensing\LicenseGatewayException;

/**
 * صفحه «CPMS (سیستم)» — F10 (spec §40): وضعیت/فعال‌سازی مجوز، Health/
 * سازگاری، بکاپ (اجرا/فعال‌سازی/حذف/تأیید)، به‌روزرسانی امن و Restore
 * با تأیید صریح. فقط برای دارندگان `cpms_config`.
 *
 * بدون PHI در HTML (ADR-0002)؛ همه‌ی فرم‌ها با Nonce + Capability.
 *
 * Multi-Clinic: بخش‌های سطح نصب (مجوز، بکاپ، Restore و Health) بدون Clinic
 * رندر می‌شوند. تنظیمات به‌روزرسانی در پیکربندی Clinic ذخیره می‌شوند، پس فقط
 * با انتخاب صریح یک Clinic مجاز (عضویت فعال + CONFIG همان Clinic) خوانده/نوشته
 * می‌شوند؛ هیچ Clinic تنها/اولی حدس زده نمی‌شود و ScopeRequiredException به
 * Fatal تبدیل نمی‌شود.
 */
final class SystemPage
{
    private const NOTICE_KEY = 'cpms_sys_notice';

    /**
     * کد ردِ سندِ قدیمی‌تر از سند جاری (LICENSE-RENEW-1). فقط برای مسیرِ
     * چسباندنِ صفحهٔ «CPMS (سیستم)» استفاده می‌شود و متنِ فارسیِ اختصاصی دارد.
     */
    private const LICENSE_DOCUMENT_OLDER_CODE = 'CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cpms_license_activate', [self::class, 'licenseActivate']);
        add_action('admin_post_cpms_license_offline', [self::class, 'licenseOffline']);
        add_action('admin_post_cpms_backup_save', [self::class, 'backupSave']);
        add_action('admin_post_cpms_backup_run', [self::class, 'backupRun']);
        add_action('admin_post_cpms_backup_delete', [self::class, 'backupDelete']);
        add_action('admin_post_cpms_backup_verify', [self::class, 'backupVerify']);
        add_action('admin_post_cpms_restore_apply', [self::class, 'restoreApply']);
        add_action('admin_post_cpms_restore_preflight', [self::class, 'restorePreflight']);
        add_action('admin_post_cpms_update_check', [self::class, 'updateCheck']);
        add_action('admin_post_cpms_update_settings', [self::class, 'updateSettings']);
        // CPMS Classic Admin UX (E) — ترمیمِ مجاز و Nonceدارِ زمان‌بندیِ صف.
        add_action( 'admin_post_cpms_cron_repair', [ self::class, 'cron_repair' ] );
        // C — راه‌اندازی/بررسیِ مجاز و Nonceدارِ ریشه‌های ذخیره‌سازی خصوصی.
        // این همان کنترلی است که متنِ بخشِ سلامت به آن ارجاع می‌دهد؛ پیش از این
        // هیچ کنترلی وجود نداشت و راهنما به دکمه‌ای اشاره می‌کرد که نبود.
        add_action( 'admin_post_cpms_storage_init', [ self::class, 'storage_init' ] );
    }

    public static function menu(): void
    {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'سلامت سیستم',
            'سلامت سیستم',
            'cpms_config',
            'cpms-system',
            [self::class, 'render']
        );
    }

    /** Avoid self-initializing health and license probes during recovery. */
    private static function render_restore_status(): void {
        echo '<div class="wrap"><h1>وضعیت بازیابی</h1><p>دسترسی به سامانه در زمان بازیابی محدود است.</p>';
        try {
            $backup_count = count( App::backupService()->listBackups() );
            echo '<p>تعداد پشتیبان‌ها: ' . esc_html( (string) $backup_count ) . '</p>';
        } catch ( \Throwable ) {
            echo '<p>خواندن فهرست پشتیبان‌ها ممکن نیست.</p>';
        }
        echo '</div>';
    }

    public static function render( $health_override = null ): void
    {
        if (!current_user_can('cpms_config')) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }
        if ( \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() ) {
            self::render_restore_status();
            return;
        }
        // فیکس گزارش نصب واقعی (D1): صفحهٔ وضعیت باید آخرین نقطهٔ قابل‌رؤیت
        // باشد — شکست هر سرویس وابسته (مثل ساخت پوشهٔ بکاپ روی میزبانِ
        // غیرقابل‌نوشتن) نباید کل صفحه را به Critical Error بکشاند؛ هر بخش
        // مستقلاً خطای خودش را نشان می‌دهد و بقیه صفحه رندر می‌شود.
        /** @var array<string, mixed>|null $lic */
        $lic = null;
        /** @var array{checks: list<array{key:string,label:string,status:string,detail:string}>, host: array{status:string, issues:list<string>}}|null $health */
        $health = null;
        /** @var list<array<string, mixed>> $backups */
        $backups = [];
        $licError = null;
        $health_error = null;
        // Multi-Clinic: a health probe that needs Clinic configuration is a scope
        // requirement, not a page failure; it gets its own informational notice.
        $health_scope_required = false;
        $backupsError = null;
        try {
            $lic = App::licenseService()->statusMeta();
        } catch (\Throwable $e) {
            $licError = $e->getMessage();
        }
        if ( is_array( $health_override ) ) {
            $health = $health_override;
        } else {
            try {
                $health = App::system_health_service()->run( true );
            } catch ( ScopeRequiredException ) {
                // Multi-Clinic install: some health probes read Clinic configuration.
                // No Clinic is inferred; the rest of the page stays available.
                $health_scope_required = true;
            } catch ( \Throwable $e ) {
                $health_error = $e->getMessage();
            }
        }
        try {
            $backups = App::backupService()->listBackups();
        } catch (\Throwable $e) {
            $backupsError = $e->getMessage();
        }
        // Update channel/interval are persisted per Clinic: explicit authorized
        // Clinic only. App::settings() would throw CLINIC_SCOPE_REQUIRED here.
        $actor_user_id       = (int) get_current_user_id();
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display selector; verified against membership + CONFIG
        $clinic_choices      = AdminClinicSelector::choices( $actor_user_id, RolesAndCapabilities::CONFIG );
        $clinic_scope        = AdminClinicSelector::establish( $actor_user_id, $requested_clinic_id, RolesAndCapabilities::CONFIG );
        $selected_clinic_id  = null !== $clinic_scope ? (int) $clinic_scope->clinicId : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
        $settings            = $selected_clinic_id > 0 ? App::settingsFactory()->forClinic( $selected_clinic_id ) : null;

        $installationSettings = App::installationSettings();

        // CPMS Classic Admin UX (E) — تشخیصِ کاملِ Queue/WP-Cron (سطح نصب،
        // مستقل از Clinic). هیچ Jobی این‌جا اجرا نمی‌شود.
        $queue_diagnosis = null;
        try {
            $queue_diagnosis = App::queue_diagnosis( 300 );
        } catch ( \Throwable $e ) {
            $queue_diagnosis = null;
        }

        $titles = array( 'status' => 'وضعیت فعلی', 'backup' => 'پشتیبان‌گیری', 'update' => 'به‌روزرسانی', 'license' => 'مجوز' );
        $part   = MenuNavigation::section();
        $part   = isset( $titles[ $part ] ) ? $part : '';
        $notice = get_transient(self::NOTICE_KEY);
        if ($notice !== false) {
            delete_transient(self::NOTICE_KEY);
        }

        // CPMS Classic Admin UX (G) — چهار گروهِ متمایز: مسدودکننده، هشدارِ
        // قابل‌اقدام، پیکربندیِ اختیاری، سالم. هیچ ردیفی حذف نمی‌شود.
        $health_groups = is_array( $health ) ? SystemHealthService::group_checks( $health['checks'] ) : [];

        // CPMS Classic Admin UX (E) — کلاسِ اعلانِ وضعیتِ صف بر پایهٔ شدت.
        $queue_notice_class = match ( is_array( $queue_diagnosis ) ? (string) $queue_diagnosis['severity'] : '' ) {
            QueueDiagnosis::SEVERITY_OK      => 'notice-success',
            QueueDiagnosis::SEVERITY_INFO    => 'notice-info',
            QueueDiagnosis::SEVERITY_WARNING => 'notice-warning',
            default                          => 'notice-error',
        };
        ?>
        <div class="wrap" dir="rtl">
            <h1><?php echo esc_html( $titles[ $part ] ?? 'سلامت سیستم' ); ?></h1>
            <?php if ( '' !== $part ) : ?>
                <p><?php echo esc_html( MenuNavigation::DESCRIPTIONS[ $part ] ); ?></p>
            <?php endif; ?>
            <?php if (is_string($notice) && $notice !== '') : ?>
                <div class="notice notice-info is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <?php if ( '' === $part || 'status' === $part ) : ?>
            <h2>سازگاری میزبان</h2>
                <?php if ( $health_scope_required ) : ?>
                <div class="notice notice-info inline" data-cpms-health-scope="required"><p>بخشی از بررسی‌های سلامت به پیکربندی مطب وابسته است و در نصب چند-مطب بدون مطب صریح اجرا نمی‌شود؛ هیچ مطب پیش‌فرضی حدس زده نشد. بخش‌های سطح نصب (مجوز، بکاپ، بازیابی) در دسترس می‌مانند.</p></div>
            <?php elseif ( $health_error !== null || $health === null ) : ?>
                <div class="notice notice-error inline"><p>⛔ بخش سلامت با خطا مواجه شد (به‌جای Critical Error صفحه فقط این بخش را نشان نمی‌دهد):
                    <code><?php echo esc_html( $health_error ); ?></code></p></div>
            <?php else : ?>
            <p>وضعیت پشتیبانی میزبان:
                <strong>
                <?php
                echo esc_html(match ($health['host']['status']) {
                    SystemHealthService::HOST_SUPPORTED => '✅ ' . SystemHealthService::USER_STATUS_READY,
                    SystemHealthService::HOST_SUPPORTED_WITH_WARNINGS => '⚠️ ' . SystemHealthService::USER_STATUS_NEEDS_SETUP,
                    default => '⛔ ' . SystemHealthService::USER_STATUS_CRITICAL,
                });
                ?>
                </strong>
                <?php if ($health['host']['issues'] !== []) : ?>
                    <br><code><?php echo esc_html(implode(' | ', $health['host']['issues'])); ?></code>
                <?php endif; ?>
            </p>
                <?php self::render_health_groups( $health_groups ); ?>
                <?php P3SystemRetention::render(); ?>

                <?php if ( [] === $health_groups['blockers'] && [] === $health_groups['warnings'] ) : ?>
                    <p class="description">✅ هیچ مسدودکننده یا هشدار قابل‌اقدامی وجود ندارد.</p>
                <?php endif; ?>

                <?php self::render_storage_init_control(); ?>

                <?php self::render_healthy_table( $health_groups['healthy'] ); ?>

                <h2>صف و زمان‌بندی وردپرس</h2>
                <?php self::render_queue_section( $queue_diagnosis, $queue_notice_class ); ?>
                <?php self::render_reception_check( $selected_clinic_id ); ?>
            <?php endif; ?>

            <?php endif; ?>
            <?php if ( '' === $part || 'license' === $part ) : ?>
            <h2>مجوز</h2>
            <?php if ($licError !== null || $lic === null) : ?>
                <div class="notice notice-error inline"><p>⛔ وضعیت مجوز قابل خواندن نیست:
                    <code><?php echo esc_html((string) $licError); ?></code></p></div>
            <?php else : ?>
            <table class="form-table" role="presentation">
                <tr><th>وضعیت</th><td><strong><?php echo esc_html(self::licenseLabel($lic['status'])); ?></strong>
                    <?php echo esc_html($lic['reason'] !== '' ? ' (' . $lic['reason'] . ')' : ''); ?></td></tr>
                <tr><th>نصب</th><td dir="ltr"><?php echo esc_html((string) $lic['install_id_masked']); ?></td></tr>
                <tr><th>شناسه مجوز</th><td dir="ltr"><?php echo esc_html((string) $lic['license_id']); ?></td></tr>
                <?php if (($lic['activation_window_type'] ?? null) !== null && ($lic['configured'] ?? true) === false) : ?>
                    <?php
                    $window_label = 'migration' === $lic['activation_window_type']
                        ? 'مهاجرت (۳۰ روز)' : 'نصب تازه (۳۰ روز)';
                    ?>
                    <tr>
                        <th>پنجرهٔ فعال‌سازی</th>
                        <td><?php echo esc_html( $window_label ); ?></td>
                    </tr>
                <?php endif; ?>
                <?php if ($lic['expires_at'] !== null) : ?>
                    <?php
                    $expiry_utc = gmdate( 'Y-m-d H:i:s', (int) $lic['expires_at'] );
                    $expiry_fa  = CpmsUi::jalali_date_time( $expiry_utc, 'UTC' );
                    ?>
                    <tr>
                        <th>انقضا/مهلت (به وقت جهانی)</th>
                        <td>
                            <?php echo esc_html( $expiry_fa ); ?>
                            <small>به وقت محلی: <?php echo esc_html( CpmsUi::jalali_date_time( $expiry_utc ) ); ?></small>
                        </td>
                    </tr>
                <?php endif; ?>
                <?php
                $refresh_label = '—';
                if ( null !== $lic['last_refresh_error'] && '' !== $lic['last_refresh_error'] ) {
                    $refresh_label = 'خطا: ' . $lic['last_refresh_error'];
                } elseif ( null !== $lic['verified_at'] ) {
                    $refresh_label = 'آخرین تأیید: '
                        . CpmsUi::jalali_date_time( (string) $lic['verified_at'], 'UTC' );
                }
                ?>
                <tr>
                    <th>بازبینی مجوز</th>
                    <td><?php echo esc_html( $refresh_label ); ?></td>
                </tr>
            </table>
                <?php self::render_install_id_field( (string) ( $lic['install_id'] ?? '' ) ); ?>
                <?php
                // وضعیتِ خوانا: جملهٔ اعتبار (فقط ACTIVE/EXPIRING) و جملهٔ تمدید
                // (هر وضعیتِ خوانا با سندِ ذخیره‌شده) هر دو بالای فرم‌ها چاپ می‌شوند.
                $licence_notes = [];
                if (
                    in_array( $lic['status'], [ LicenseStatus::ACTIVE, LicenseStatus::EXPIRING ], true )
                    && ! empty( $lic['configured'] )
                ) {
                    $licence_notes[] = 'سند مجوز معتبر است. بازبینی دوره‌ای خودکار است؛ عدم دسترسی شبکه به‌معنای نامعتبر بودن نیست.';
                }
                if ( ! empty( $lic['configured'] ) ) {
                    $licence_notes[] = 'تمدید یا جایگزینی سند: سند تازه‌تر را در کادرهای زیر بچسبانید؛ سند با تاریخ صدور قدیمی‌تر پذیرفته نمی‌شود.';
                }
                foreach ( $licence_notes as $licence_note ) {
                    echo '<p class="description">' . esc_html( $licence_note ) . '</p>';
                }
                ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('cpms_license_activate'); ?>
                    <input type="hidden" name="action" value="cpms_license_activate">
                    <label>کلید مجوز:
                        <input type="text" name="license_key" required autocomplete="off" style="direction:ltr"></label>
                    <button class="button button-primary">فعال‌سازی (سرور)</button>
                </form>
                <details><summary>فعال‌سازی آفلاین/دستی (سند امضاشده)</summary>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('cpms_license_offline'); ?>
                        <input type="hidden" name="action" value="cpms_license_offline">
                        <p><textarea name="payload_json" rows="6" cols="80" placeholder='{"product":"cpms", …}' required style="direction:ltr"></textarea></p>
                        <p>
                            <input type="text" name="signature_b64" size="100"
                                placeholder="امضا (base64)" required style="direction:ltr">
                        </p>
                        <button class="button">فعال‌سازی با سند</button>
                    </form>
                </details>
            <?php endif; ?>

            <?php endif; ?>
            <?php if ( '' === $part || 'backup' === $part ) : ?>
            <h2>نسخه‌های پشتیبان</h2>
            <?php if ($backupsError !== null) : ?>
                <div class="notice notice-error inline"><p>⛔ فهرست بکاپ‌ها قابل خواندن نیست (مثلاً پوشهٔ قابل‌نوشتن نیست):
                    <code><?php echo esc_html($backupsError); ?></code></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:10px">
                <?php wp_nonce_field('cpms_backup_save'); ?>
                <input type="hidden" name="action" value="cpms_backup_save">
                <label><input type="checkbox" name="enabled" value="1" <?php checked($installationSettings->getBackupEnabled()); ?>> بکاپ دوره‌ای</label>
                &nbsp; برنامهٔ بکاپ:
                <?php $backup_interval_hours = App::installationSettings()->getBackupIntervalHours(); ?>
                <select name="interval_hours">
                    <option value="24" <?php selected( $backup_interval_hours, 24 ); ?>>روزانه</option>
                    <option value="168" <?php selected( $backup_interval_hours, 168 ); ?>>هفتگی</option>
                    <option value="720" <?php selected( $backup_interval_hours, 720 ); ?>>ماهانه (هر ۳۰ روز)</option>
                    <?php if ( ! in_array( $backup_interval_hours, array( 24, 168, 720 ), true ) ) : ?>
                        <option value="<?php echo esc_attr( (string) $backup_interval_hours ); ?>" selected="selected"><?php echo esc_html( sprintf( 'سفارشی: %d ساعت', $backup_interval_hours ) ); ?></option>
                    <?php endif; ?>
                </select>
                <p class="description">روزانه: هر ۲۴ ساعت؛ هفتگی: هر ۱۶۸ ساعت؛ ماهانه: هر ۷۲۰ ساعت (۳۰ روز).</p>
                &nbsp; نگهداری (نسخه):
                <input type="number" name="keep_count" min="1" max="365" value="<?php echo esc_attr((string) $installationSettings->getBackupKeepCount()); ?>" size="4">
                <button class="button">ذخیره تنظیمات</button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:10px">
                <?php wp_nonce_field('cpms_backup_run'); ?>
                <input type="hidden" name="action" value="cpms_backup_run">
                <button class="button button-primary">اجرای بکاپ دستی</button>
            </form>
            <table class="widefat striped">
                <thead><tr><th>ID</th><th>زمان (UTC)</th><th>جدول‌ها/ردیف‌ها</th><th>فایل‌ها</th><th>یکپارچگی</th><th></th></tr></thead>
                <tbody>
                <?php if ($backups === []) : ?>
                    <tr><td colspan="6"><?php echo CpmsUi::emptyState( '🗄', 'هنوز بکاپی ساخته نشده', 'در صورت فعال بودن بکاپ دوره‌ای، پشتیبان‌گیری خودکار انجام می‌شود. برای بکاپ دستی از فرم بالای فهرست استفاده کنید.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CpmsUi escapes its structured HTML. ?></td></tr>
                <?php endif; ?>
                <?php foreach ($backups as $b) : ?>
                    <tr>
                        <td dir="ltr"><?php echo esc_html((string) $b['backup_id']); ?></td>
                        <td>
                            <?php
                            $backup_raw  = (string) $b['created_at'];
                            $backup_time = CpmsUi::jalali_date_time( $backup_raw, 'UTC' );
                            echo esc_html( $backup_time );
                            ?>
                        </td>
                        <td>
                            <?php
                            $backup_counts = PersianDigits::digits( (string) $b['tables'] ) . '/'
                                . PersianDigits::digits( (string) $b['rows'] );
                            echo esc_html( $backup_counts );
                            ?>
                        </td>
                        <td>
                            <?php
                            $files_fa = PersianDigits::digits( (string) $b['storage_files'] );
                            echo esc_html( $files_fa );
                            ?>
                        </td>
                        <td><?php echo esc_html((string) $b['integrity']); ?></td>
                        <td>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
                                <?php wp_nonce_field('cpms_backup_verify'); ?>
                                <input type="hidden" name="action" value="cpms_backup_verify">
                                <input type="hidden" name="backup_id" value="<?php echo esc_attr((string) $b['backup_id']); ?>">
                                <button class="button button-small">تأیید کامل</button>
                            </form>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" data-cpms-confirm="حذف این بکاپ؟">
                                <?php wp_nonce_field('cpms_backup_delete'); ?>
                                <input type="hidden" name="action" value="cpms_backup_delete">
                                <input type="hidden" name="backup_id" value="<?php echo esc_attr((string) $b['backup_id']); ?>">
                                <button class="button button-small">حذف</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2>بازیابی داده‌ها؛ ابتدا بررسی و تهیهٔ نسخهٔ ایمنی</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="max-width:720px">
                <?php wp_nonce_field('cpms_restore_preflight'); ?>
                <input type="hidden" name="action" value="cpms_restore_preflight">
                <p>۱) ابتدا <strong>بررسی پیش از بازیابی</strong> را اجرا کنید تا ببینید دقیقاً چه چیزی (جدول‌ها، ردیف‌ها، فایل‌ها، یکپارچگی) بازگردانی می‌شود و آیا امن است:</p>
                <p><label>شناسهٔ نسخه: <input type="text" name="backup_id" required dir="ltr"></label>
                <button class="button">🔍 بررسی پیش از بازیابی</button></p>
            </form>
            <div class="notice notice-warning inline" style="max-width:720px">
                <p><strong>⛔ هشدار:</strong> بازیابی، جدول‌های افزونه را از بکاپ بازمی‌گرداند و دادهٔ فعلی آن‌ها را جایگزین می‌کند (فایل‌های پیوست هم در صورت وجود در بکاپ). <strong>هستهٔ وردپرس تغییر نمی‌کند.</strong> قبل از اعمال، یک <strong>نسخهٔ ایمنی</strong> خودکار ساخته می‌شود.</p>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                    data-cpms-confirm="بازیابی، دادهٔ فعلی جدول‌های افزونه را جایگزین می‌کند و ابتدا نسخهٔ ایمنی ساخته می‌شود. آیا مطمئن هستید؟">
                <?php wp_nonce_field('cpms_restore_apply'); ?>
                <input type="hidden" name="action" value="cpms_restore_apply">
                <p><label>شناسهٔ نسخه: <input type="text" name="backup_id" required dir="ltr"></label></p>
                <p><label><input type="checkbox" name="ack" value="1" required> می‌پذیرم که دادهٔ فعلی جدول‌های افزونه جایگزین می‌شود و توضیح هشدار بالا را خوانده‌ام.</label></p>
                <p><label>برای تأیید، عبارت <code>RESTORE</code> را تایپ کنید: <input type="text" name="confirm_text" required autocomplete="off"></label></p>
                <button class="button button-secondary">بازیابی</button>
            </form>

            <?php endif; ?>
            <?php if ( '' === $part || 'update' === $part ) : ?>
            <h2>بررسی نسخهٔ تازه</h2>
            <p class="description">کانال و بازهٔ بررسی به‌روزرسانی در پیکربندی مطب ذخیره می‌شود؛ برای خواندن یا تغییر آن مطب را صریحاً انتخاب کنید.</p>
                <?php AdminClinicSelector::render_selector( 'cpms-system', 'cpms_system_clinic', $clinic_choices, $selected_clinic_id, 'مطب', $part ? array( 'section' => $part ) : array() ); ?>
                <?php if ( null === $settings ) : ?>
                    <?php if ( null !== $requested_clinic_id ) : ?>
                    <div class="notice notice-error inline" data-cpms-clinic-scope="denied"><p>مطب درخواست‌شده معتبر نیست یا عضویت فعال و مجوز پیکربندی آن را ندارید؛ هیچ تنظیم مخصوص مطب نمایش داده نشد.</p></div>
                <?php elseif ( [] === $clinic_choices ) : ?>
                    <div class="notice notice-info inline" data-cpms-clinic-scope="unavailable"><p>برای تنظیمات مخصوص مطب، عضویت فعال و مجوز پیکربندی در یک مطب لازم است. مدیر وردپرس به‌تنهایی مرجع مطب نیست.</p></div>
                <?php else : ?>
                    <div class="notice notice-info inline" data-cpms-clinic-scope="required"><p>برای تنظیمات مخصوص مطب، مطب را صریحاً از فهرست بالا انتخاب کنید؛ هیچ مطب‌ی به‌طور پیش‌فرض حدس زده نمی‌شود.</p></div>
                <?php endif; ?>
            <?php else : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:10px">
                <?php wp_nonce_field('cpms_update_settings'); ?>
                <input type="hidden" name="action" value="cpms_update_settings">
                <input type="hidden" name="clinic_id" value="<?php echo (int) $selected_clinic_id; ?>" data-cpms-clinic-settings="<?php echo (int) $selected_clinic_id; ?>">
                <label>مسیر دریافت نسخه:
                    <select name="channel">
                        <option value="stable" <?php selected( (string) $settings->get( 'update.channel' ), 'stable' ); ?>>پایدار</option>
                        <option value="beta" <?php selected( (string) $settings->get( 'update.channel' ), 'beta' ); ?>>آزمایشی</option>
                    </select></label>
                &nbsp; بررسی هر (ساعت):
                <input type="number" name="interval_hours" min="1" max="168" value="<?php echo esc_attr((string) $settings->get('update.check_interval_hours')); ?>">
                <button class="button">ذخیره</button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('cpms_update_check'); ?>
                <input type="hidden" name="action" value="cpms_update_check">
                <input type="hidden" name="clinic_id" value="<?php echo (int) $selected_clinic_id; ?>">
                <button class="button">بررسی به‌روزرسانی (شبکه)</button>
            </form>
            <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    // ================= handlers =================

    public static function licenseActivate(): void
    {
        self::guard('cpms_license_activate');
        $key = trim( (string) wp_unslash( $_POST['license_key'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() verified the nonce; the licence gateway must receive the key as typed.
        if ($key === '') {
            self::notify( 'کلید مجوز خالی است' );
        }
        try {
            $meta = App::licenseService()->activateWithKey($key);
            self::notify('فعال‌سازی موفق — وضعیت: ' . (string) $meta['status'], true);
        } catch (LicenseGatewayException $e) {
            self::notify('فعال‌سازی ناموفق: ' . $e->apiCode() . ' — ' . $e->getMessage());
        }
    }

    public static function licenseOffline(): void
    {
        self::guard('cpms_license_offline');
        try {
            // نگهبانِ ضدِ عقب‌گرد فقط برای همین مسیرِ چسباندن: سندِ ورودی اول
            // تأیید می‌شود، سپس سندِ جاریِ تأییدشده مقایسه می‌شود. مسیرهای
            // فعال‌سازیِ سرور و refresh دست‌نخورده‌اند.
            $meta = App::licenseService()->activateWithPastedDocument(
                (string) wp_unslash( $_POST['payload_json'] ?? '' ), // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() verified the nonce; the document is verified by its Ed25519 signature.
                trim((string) ($_POST['signature_b64'] ?? ''))
            );
            self::notify('فعال‌سازی با سند موفق — وضعیت: ' . (string) $meta['status'], true);
        } catch (LicenseGatewayException $e) {
            if ( self::LICENSE_DOCUMENT_OLDER_CODE === $e->apiCode() ) {
                self::notify(
                    'سند چسبانده‌شده از سند فعلی قدیمی‌تر است (تاریخ صدور کمتر). سند تازه‌تر را بچسبانید.'
                );
            } else {
                self::notify( 'سند نامعتبر: ' . $e->apiCode() . ' — ' . $e->getMessage() );
            }
        }
    }

    public static function backupSave(): void
    {
        self::guard('cpms_backup_save');
        $s = App::installationSettings();
        // M-2 GREEN: سطح نصب — بدون Clinic/Scope، با validation 1..720 / 1..365
        $s->setBackupEnabled(isset($_POST['enabled']));
        $s->setBackupIntervalHours( max( 1, min( 720, (int) ( $_POST['interval_hours'] ?? 24 ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by guard() before this read.
        $s->setBackupKeepCount(max(1, min(365, (int) ($_POST['keep_count'] ?? 14))));
        self::notify('تنظیمات بکاپ ذخیره شد', true);
    }

    public static function backupRun(): void
    {
        self::guard('cpms_backup_run');
        try {
            $meta = App::backupService()->createBackup('manual-admin');
            self::notify('بکاپ ساخته شد: ' . (string) $meta['backup_id'], true);
        } catch (\Throwable $e) {
            self::notify('بکاپ ناموفق: ' . $e->getMessage());
        }
    }

    public static function backupDelete(): void
    {
        self::guard('cpms_backup_delete');
        try {
            App::backupService()->deleteBackup(trim((string) ($_POST['backup_id'] ?? '')));
            self::notify('بکاپ حذف شد', true);
        } catch (\Throwable $e) {
            self::notify('حذف ناموفق: ' . $e->getMessage());
        }
    }

    public static function backupVerify(): void
    {
        self::guard('cpms_backup_verify');
        $id = trim((string) ($_POST['backup_id'] ?? ''));
        try {
            $verification = App::backupService()->verifyBackup( $id );
        } catch ( \Throwable ) {
            self::notify(
                'تأیید بکاپ ناموفق است. [' . BackupVerificationErrorCodes::VERIFICATION_FAILED . '] جزئیات فنی حذف شده‌اند.'
            );

            return;
        }

        $ok       = (bool) ( $verification['ok'] ?? false );
        $errors   = BackupVerificationErrorCodes::safe_error_categories( (array) ( $verification['errors'] ?? array() ) );
        $warnings = BackupVerificationErrorCodes::safe_warning_categories( (array) ( $verification['warnings'] ?? array() ) );
        if ( ! $ok && $errors === array() ) {
            $errors = array( BackupVerificationErrorCodes::VERIFICATION_FAILED );
        }
        $categories = $ok ? $warnings : $errors;
        $message    = 'تأیید بکاپ: ' . ( $ok ? 'سالم ✅' : 'ناسالم ⛔' );
        if ( $categories !== array() ) {
            $message .= ' [' . implode( '; ', $categories ) . ']';
        }
        if ( ! $ok ) {
            $message .= ' جزئیات فنی حذف شده‌اند.';
        }

        self::notify( $message, $ok );
    }

    public static function restoreApply(): void
    {
        self::guard('cpms_restore_apply');
        $id = trim((string) ($_POST['backup_id'] ?? ''));
        $confirm = trim((string) ($_POST['confirm_text'] ?? ''));
        if (empty($_POST['ack'])) {
            self::notify( 'باید تیک «تأیید هشدار» را بزنید — بازیابی انجام نشد' );
        }
        if ($confirm !== 'RESTORE') {
            self::notify( 'عبارت تأیید اشتباه است — بازیابی انجام نشد' );
        }
        try {
            $pre = App::backupService()->restoreApply($id, true);
            self::notify( 'بازیابی انجام شد (backup ' . $id . ') — روی نصب خالی Safety Backup ساخته نمی‌شود', true );
        } catch (\Throwable $e) {
            self::notify(
                'بازیابی ناموفق. اگر مانع بازیابی فعال مانده است، فرمان `bin/cpms restore teardown` را اجرا کنید و پیش از تلاش دوباره وضعیت پایگاه‌داده را بررسی کنید: ' . $e->getMessage()
            );
        }
    }

    /**
     * Chunk E — preflight بازیابی: پیش از هر اقدام مخرب، دقیقاً نشان می‌دهد چه چیزی
     * بازگردانی می‌شود (جدول/ردیف/فایل) و آیا امن است (یکپارچگی + دیتابیس). بدون تغییر داده.
     */
    public static function restorePreflight(): void
    {
        self::guard('cpms_restore_preflight');
        $id = trim((string) ($_POST['backup_id'] ?? ''));
        try {
            $p = App::backupService()->restorePreflight($id);
            $msg = 'بررسی پیش از بازیابی ' . $id . ': جدول‌ها=' . $p['tables'] . '، ردیف‌ها=' . $p['rows'] . '، فایل‌ها=' . $p['storage_files'] .
                ' — یکپارچگی ' . ($p['integrity_ok'] ? 'سالم ✅' : 'ناسالم ⛔') . '، دیتابیس ' . ($p['db_reachable'] ? 'برقرار ✅' : 'ناموجود ⛔') .
                '، ایمن برای بازیابی=' . ($p['restore_safe'] ? 'بله ✅' : 'خیر ⛔');
            self::notify($msg, (bool) $p['restore_safe']);
        } catch (\Throwable $e) {
            self::notify( 'بررسی پیش از بازیابی ناموفق: ' . $e->getMessage() );
        }
    }

    /**
     * C — راه‌اندازیِ دستی و مجازِ ریشه‌های ذخیره‌سازی خصوصی.
     *
     * امنیت: `cpms_config` + Nonce (`cpms_storage_init`) از طریق `guard()`.
     * سطحِ نصب است و ClinicScope لازم ندارد (هیچ Clinic‌ای حدس زده نمی‌شود).
     * مسیرها با همان قواعدِ فعال‌سازی بررسی می‌شوند: بیرون از پوشهٔ عمومی وب
     * (realpath ⇒ symlink/`..`)، ساخت با 0750، نوشتنِ گاردها و **تأییدِ
     * خواندنِ دوبارهٔ** آن‌ها. هیچ پوشهٔ موجودی پاک/جابه‌جا و هیچ مسیری
     * خودکار عوض نمی‌شود و هیچ `chmod 777`ای اجرا نمی‌شود.
     */
    public static function storage_init(): void {
        self::guard( 'cpms_storage_init' );

        $result = App::initialize_private_storage( true );

        $lines = [];
        foreach ( $result['roots'] as $key => $root ) {
            $label = 'files' === $key ? 'فایل‌های پزشکی' : 'بکاپ';
            if ( $root['ok'] ) {
                $lines[] = $label . ' ✅ ' . ( $root['created'] ? 'ساخته شد: ' : 'از قبل آماده بود: ' ) . $root['path'];
            } else {
                $lines[] = $label . ' ⛔ ' . ( $root['path'] !== '' ? $root['path'] . ' — ' : '' ) . $root['error'];
            }
        }

        self::notify( implode( ' | ', $lines ), (bool) $result['ok'] );
    }

    /**
     * CPMS Classic Admin UX (E) — ترمیمِ دستیِ زمان‌بندیِ صف.
     *
     * امنیت: `cpms_config` + Nonce (`cpms_cron_repair`). هیچ Jobی اجرا نمی‌شود؛
     * فقط رویدادِ تکرارشوندهٔ WP-Cron در صورتِ نبود بازساخته می‌شود. هیچ فایل یا
     * زمان‌بندِ میزبان تغییر نمی‌کند.
     */
    public static function cron_repair(): void {
        self::guard( 'cpms_cron_repair' );

        $was_scheduled = CronScheduleRepair::is_scheduled();
        $repaired      = CronScheduleRepair::ensure_scheduled();

        if ( $repaired ) {
            $context = [
                'hook'   => CronScheduleRepair::HOOK,
                'source' => 'manual-admin',
            ];
            App::op()->info( 'CPMS_CRON_SCHEDULE_REPAIRED', $context );
            self::notify( 'زمان‌بندی صف بازسازی شد. هیچ Jobی همین حالا اجرا نشد؛ اولین اجرا با اولین ترافیک/WP-Cron انجام می‌شود.', true );

            return;
        }

        if ( true === $was_scheduled ) {
            self::notify( 'زمان‌بندی صف از قبل موجود بود؛ تغییری لازم نبود.', true );

            return;
        }

        if ( null === $was_scheduled ) {
            self::notify( 'WP-Cron در این محیط قابل‌دسترسی نیست، بنابراین ترمیم خودکار زمان‌بندی انجام نشد. این محدودیت میزبان است، نه نتیجهٔ ترمیم.' );

            return;
        }

        self::notify( 'ترمیم زمان‌بندی موفق نبود: WP-Cron رویداد را نپذیرفت. این محدودیت میزبان است؛ طبق ADR-0016 یک System Cron با `DISABLE_WP_CRON` تنظیم کنید. هیچ تغییری در فایل‌های میزبان انجام نشد.' );
    }

    public static function updateCheck(): void
    {
        self::guard('cpms_update_check');
        $scope = self::authorized_clinic_for_write();
        if ( null === $scope ) {
            self::notify( 'مطب را صریحاً انتخاب کنید؛ مطب درخواست‌شده معتبر نیست یا مجوز پیکربندی آن را ندارید. هیچ بررسی‌ای انجام نشد.' );
            return;
        }
        // Bind only the verified explicit Clinic, so App::settings() and the
        // UpdateService resolve it instead of guessing a Clinic.
        App::replaceExplicitScope( $scope );
        $channel = (string) App::settings()->get('update.channel', 'stable');
        $r = App::updateService()->checkForUpdates(true, $channel);
        if (($r['available'] ?? false) === true) {
            self::notify('نسخه جدید موجود: ' . (string) $r['version'] . ' — از صفحه به‌روزرسانی وردپرس نصب کنید', true);
        } else {
            self::notify('نسخه جدیدی موجود نیست / ' . (string) ($r['reason'] ?? '') . ' — به‌روزرسانی امن (ADR-0029)');
        }
    }

    public static function updateSettings(): void
    {
        self::guard('cpms_update_settings');
        $scope = self::authorized_clinic_for_write();
        if ( null === $scope ) {
            self::notify( 'مطب را صریحاً انتخاب کنید؛ مطب درخواست‌شده معتبر نیست یا مجوز پیکربندی آن را ندارید. هیچ تنظیمی ذخیره نشد.' );
            return;
        }
        App::replaceExplicitScope( $scope );
        $channel = (string) ($_POST['channel'] ?? 'stable');
        $s = App::settings();
        try {
            // One atomic transition with a controlled, sanitized failure:
            // a settings write failure must not surface as a raw error
            // (or as a false success notice after a partial write).
            $s->set_many(
                [
                    'update.channel'              => in_array( $channel, [ 'stable', 'beta' ], true ) ? $channel : 'stable',
                    'update.check_interval_hours' => max( 1, min( 168, (int) ( $_POST['interval_hours'] ?? 24 ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by guard() before every caller
                ]
            );
        } catch ( \RuntimeException ) {
            self::notify( 'ذخیرهٔ تنظیمات به‌روزرسانی انجام نشد؛ لطفاً دوباره تلاش کنید.' );
            return;
        }
        self::notify('تنظیمات به‌روزرسانی ذخیره شد', true);
    }


    /**
     * CPMS Classic Admin UX (G) — چهار گروهِ متمایزِ سلامت (بدونِ حذفِ هیچ ردیف).
     *
     * @return array<string, array{title:string, notice:string, explain:string}>
     */
    private static function health_sections(): array {
        return [
            'blockers' => [
                'title'   => '⛔ مسدودکننده‌ها',
                'notice'  => 'notice-error',
                'explain' => 'این موارد باید پیش از استفادهٔ عملیاتی رفع شوند.',
            ],
            'warnings' => [
                'title'   => '⚠️ هشدارهای قابل‌اقدام',
                'notice'  => 'notice-warning',
                'explain' => 'افزونه کار می‌کند، اما این موارد باید بررسی شوند.',
            ],
            'optional' => [
                'title'   => '➖ پیکربندی اختیاری',
                'notice'  => 'notice-info',
                'explain' => 'برای این موارد پیکربندی انجام نشده است؛ «نبود» به‌خودی‌خود خطا نیست.',
            ],
        ];
    }

    /**
     * C — کنترلِ مجازِ راه‌اندازی/بررسیِ ریشه‌های ذخیره‌سازی خصوصی.
     *
     * چرا در گروهِ Health و نه در تنظیمات: نبودِ ریشهٔ ذخیره‌سازی یک
     * **مسدودکنندهٔ** بالینی است، نه یک پیکربندیِ اختیاری؛ اقدامِ اصلاحی باید
     * کنارِ همان ردیف باشد. فرم فقط با `cpms_config` + Nonce اجرا می‌شود
     * (`storage_init()` → `guard()`).
     */
    private static function render_storage_init_control(): void {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:10px 0">';
        wp_nonce_field( 'cpms_storage_init' );
        echo '<input type="hidden" name="action" value="cpms_storage_init">';
        echo '<button class="button">راه‌اندازی ریشهٔ ذخیره‌سازی (ساخت پوشه و گاردها)</button> ';
        echo '<span class="description">مسیرهای بیرون از پوشهٔ عمومی وب ساخته/بررسی می‌شوند؛ هیچ فایل موجودی پاک یا جابه‌جا نمی‌شود.</span>';
        echo '</form>';
    }

    /**
     * @param array<string, list<array{key:string,label:string,status:string,detail:string}>> $health_groups
     */
    private static function render_health_groups( array $health_groups ): void {
        foreach ( self::health_sections() as $group_key => $section ) {
            $checks = $health_groups[ $group_key ] ?? [];
            if ( [] === $checks ) {
                continue;
            }

            $count_fa = PersianDigits::digits( count( $checks ) );
            echo '<h3>' . esc_html( $section['title'] ) . ' (' . esc_html( $count_fa ) . ')</h3>';
            echo '<p class="description">' . esc_html( $section['explain'] ) . '</p>';

            foreach ( $checks as $check ) {
                self::render_health_item( $check, $section['notice'] );
            }
        }
    }

    /**
     * @param array{key:string,label:string,status:string,detail:string} $check
     */
    private static function render_health_item( array $check, string $notice ): void {
        $key    = (string) $check['key'];
        $status = (string) $check['status'];
        $detail = (string) $check['detail'];
        $badge  = self::statusBadge( $status, $key, $detail );
        $guide  = self::guide( $key, $status, $detail );

        echo '<div class="notice ' . esc_attr( $notice ) . ' inline cpms-health-item" style="max-width:100%">';
        echo '<p><strong>' . esc_html( $badge ) . ' ' . esc_html( (string) $check['label'] ) . '</strong></p>';
        echo '<p>🔎 <strong>چی:</strong> ' . esc_html( $guide['what'] ) . '</p>';
        echo '<p>⚡ <strong>اثر:</strong> ' . esc_html( $guide['impact'] ) . '</p>';
        echo '<p>🛠 <strong>چه کنم:</strong> ' . esc_html( $guide['action'] ) . '</p>';
        echo '<details><summary style="cursor:pointer">جزئیات فنی</summary>';
        echo '<pre class="cpms-diag" dir="ltr">' . esc_html( $detail ) . '</pre>';
        echo '</details>';
        echo '</div>';
    }

    /**
     * @param list<array{key:string,label:string,status:string,detail:string}> $checks
     */
    private static function render_healthy_table( array $checks ): void {
        $count_fa = PersianDigits::digits( count( $checks ) );
        echo '<h3>✅ بررسی‌های سالم (' . esc_html( $count_fa ) . ')</h3>';
        echo '<table class="widefat striped cpms-health-table">';
        echo '<thead><tr><th>بررسی</th><th>وضعیت</th><th>جزئیات</th></tr></thead>';
        echo '<tbody>';
        foreach ( $checks as $check ) {
            echo '<tr>';
            echo '<td>' . esc_html( (string) $check['label'] ) . '</td>';
            echo '<td>' . esc_html( self::statusBadge( (string) $check['status'], (string) $check['key'], (string) $check['detail'] ) ) . '</td>';
            echo '<td class="cpms-wrap-cell">' . esc_html( (string) $check['detail'] ) . '</td>';
            echo '</tr>';
        }
        if ( [] === $checks ) {
            echo '<tr><td colspan="3">هیچ بررسی سالمی وجود ندارد.</td></tr>';
        }
        echo '</tbody>';
        echo '</table>';
    }

    /**
     * CPMS Classic Admin UX (E) — بخشِ «Queue و WP-Cron».
     *
     * هیچ Jobی این‌جا اجرا نمی‌شود؛ تنها اقدامِ ممکن، بازساختنِ idempotentِ رویدادِ
     * زمان‌بندی با Nonce و مجوزِ `cpms_config` است.
     *
     * @param int $selected_clinic_id
     */
    private static function render_reception_check( int $selected_clinic_id ): void {
        if ( $selected_clinic_id <= 0 ) {
            return;
        }
        try {
            $count = (int) ( App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinician_locations' ) . ' WHERE clinician_id IN (SELECT id FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d)', [ $selected_clinic_id ] ) ?? 0 );
        } catch ( \Throwable ) {
            return;
        }
        if ( $count > 0 ) {
            return;
        }
        // No assignments — reception selector will be empty (reported single-practice failure).
        echo '<div class="notice notice-warning inline" style="max-width:100%"><p>⚠️ <strong>پذیرش — بدون انتساب پزشک به محل:</strong> برای این درمانگاه هیچ انتسابِ پزشک↔محل ثبت نشده — انتخاب‌گرِ «پزشک» در پذیرش خالی خواهد بود. برای بازیابیِ مجاز به <a href="' . esc_url( admin_url( 'admin.php?page=cpms-reception-recovery&clinic_id=' . $selected_clinic_id ) ) . '">بازیابی پذیرش — انتساب پزشک به محل</a> بروید (با ثبت سابقه در همان مطب).</p></div>';
    }

    private static function render_queue_section( ?array $queue_diagnosis, string $notice_class ): void {
        if ( null === $queue_diagnosis ) {
            echo '<div class="notice notice-error inline"><p>⛔ وضعیت صف خوانده نشد؛ بقیهٔ صفحه مستقل از این بخش کار می‌کند.</p></div>';

            return;
        }

        $state = (string) $queue_diagnosis['state'];

        echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline cpms-queue-state" style="max-width:100%" data-cpms-queue-state="' . esc_attr( $state ) . '">';
        echo '<p><strong>' . esc_html( (string) $queue_diagnosis['label'] ) . '</strong></p>';
        echo '<p>' . esc_html( (string) $queue_diagnosis['detail'] ) . '</p>';
        echo '<p>🛠 <strong>چه کنم:</strong> ' . esc_html( (string) $queue_diagnosis['guidance'] ) . '</p>';
        echo '</div>';
        echo '<p class="description">' . esc_html( CronScheduleRepair::scheduler_explanation() ) . '</p>';

        if ( ! (bool) $queue_diagnosis['repairable'] ) {
            return;
        }

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:12px">';
        wp_nonce_field( 'cpms_cron_repair' );
        echo '<input type="hidden" name="action" value="cpms_cron_repair">';
        echo '<button class="button button-primary">ترمیم زمان‌بندی صف</button>';
        echo '<span class="description">فقط رویدادِ زمان‌بندیِ WP-Cron بازساخته می‌شود؛ هیچ Jobی همین حالا اجرا نمی‌شود.</span>';
        echo '</form>';
    }

    // ================= helpers =================

    /**
     * Explicit Clinic for Clinic-scoped System writes. The posted clinic_id is
     * only a selector, verified against active membership + CONFIG; it is never
     * inferred from the installation's sole/first Clinic.
     */
    private static function authorized_clinic_for_write(): ?ClinicScope {
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by guard() before every caller

        return AdminClinicSelector::establish( (int) get_current_user_id(), $requested_clinic_id, RolesAndCapabilities::CONFIG );
    }

    private static function guard(string $action): void
    {
        if (!current_user_can('cpms_config') || !isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], $action)) {
            wp_die('اعتبارسنجی ناموفق');
        }
    }

    private static function notify(string $message, bool $success = false): void
    {
        set_transient(self::NOTICE_KEY, ($success ? '✅ ' : '⛔ ') . $message, 60);
        wp_safe_redirect(admin_url('admin.php?page=cpms-system'));
        exit;
    }

    /**
     * راهنمای انسانیشدهٔ هر fault برای Health — «چه»، «اثر»، «چه کنم». خالص و قابل
     * تست (بدون WP/DB). برای کلید/وضعیت ناشناختهٔ عمومی برمی‌گرداند تا صفحه هیچ‌وقت
     * خالی نماند.
     *
     * @return array{what:string, impact:string, action:string}
     */
    public static function guide( string $key, string $status, string $detail = '' ): array
    {
        if ( $key === 'db.mysql_version' ) {
            $maria = SystemHealthService::is_maria_db_compatibility_detail( $detail );

            if ( $maria ) {
                // ادعا فقط بر پایهٔ وضعیتِ واقعیِ ردیف — نه متنِ فارسی.
                if ( $status === SystemHealthService::FAIL ) {
                    // سه حالتِ واقعیِ FAIL را از هم جدا می‌کنیم: کهنه‌تر از مرز،
                    // آزموده‌نشده، و نسخهٔ ناخوانا. متنِ یکسان برای هر سه،
                    // اقدامِ درست را پنهان می‌کرد.
                    if ( str_contains( $detail, 'mariadb:unknown_version' ) ) {
                        return [
                            'what'   => 'سرور MariaDB شناسایی شد اما شمارهٔ نسخهٔ آن قابل‌خواندن/تشخیص نیست.',
                            'impact' => 'دروازهٔ مهاجرت/فعال‌سازی (migration 0027) نسخهٔ ناشناخته را Fail-Closed رد می‌کند، پس فعال‌سازی/به‌روزرسانی روی این سرور شکست می‌خورد. دادهٔ موجود حذف نمی‌شود.',
                            'action' => 'نسخهٔ دقیق MariaDB را از پنل هاست/`SELECT VERSION()` بگیرید و میزبان را به نسخهٔ آزموده‌شدهٔ MariaDB ' . SystemHealthService::MARIADB_TESTED_VERSION . ' یا سریِ ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ' منتقل کنید؛ پیش از هر تغییر بکاپ بگیرید.',
                        ];
                    }

                    if ( str_contains( $detail, 'mariadb:unverified' ) ) {
                        return [
                            'what'   => 'این نسخهٔ MariaDB در CI این افزونه آزموده نشده است.',
                            'impact' => 'دروازهٔ مهاجرت/فعال‌سازی (migration 0027) این نسخه را Fail-Closed رد می‌کند، پس فعال‌سازی/به‌روزرسانی روی این سرور شکست می‌خورد. دادهٔ موجود حذف نمی‌شود.',
                            'action' => 'MariaDB را به نسخهٔ آزموده‌شدهٔ MariaDB ' . SystemHealthService::MARIADB_TESTED_VERSION . ' یا سریِ مرزِ ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ' (وصلهٔ آزموده‌شده: ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY_TESTED_PATCH . ') منتقل کنید؛ پیش از هر تغییر یک بکاپ کامل بگیرید.',
                        ];
                    }

                    return [
                        'what'   => 'نسخهٔ MariaDB این سرور کهنه‌تر از مرزِ سازگاریِ مستندشده (' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ') است.',
                        'impact' => 'این نسخه در CI این افزونه آزموده نشده و پشتیبانی نمی‌شود؛ ممکن است بخشی از عملیات دیتابیس رفتار متفاوت یا خطا داشته باشد. دسترسی به داده به‌صورت خودکار محدود نمی‌شود.',
                        'action' => 'MariaDB را به سریِ ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ' (وصلهٔ آزموده‌شده: ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY_TESTED_PATCH . ') یا نسخهٔ آزموده‌شدهٔ MariaDB ' . SystemHealthService::MARIADB_TESTED_VERSION . ' ارتقا دهید؛ پیش از هر تغییر یک بکاپ کامل بگیرید.',
                    ];
                }

                if ( $status === SystemHealthService::WARNING ) {
                    return [
                        'what'   => 'سرور MariaDB شناسایی شد، اما این نسخهٔ مشخص در CI این افزونه آزموده نشده است.',
                        'impact' => 'افزونه احتمالاً کار می‌کند، اما سازگاریِ کامل برای این نسخه تأیید/ادعا نمی‌شود. این وضعیت دسترسی به داده را محدود نمی‌کند.',
                        'action' => 'اگر امکان دارد از نسخهٔ آزموده‌شدهٔ MariaDB ' . SystemHealthService::MARIADB_TESTED_VERSION . ' یا سریِ مرزِ ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ' استفاده کنید؛ پیش از هر تغییر بکاپ بگیرید. MariaDB به‌عنوان MySQL ' . SystemHealthService::MIN_MYSQL_VERSION . ' سنجیده نمی‌شود.',
                    ];
                }

                if ( $status === SystemHealthService::UNKNOWN ) {
                    return [
                        'what'   => 'سرور MariaDB شناسایی شد اما شمارهٔ نسخهٔ آن قابل‌خواندن/تشخیص نیست.',
                        'impact' => 'تأییدِ سازگاری ممکن نیست (fail-closed)؛ این وضعیت دسترسی به داده را محدود نمی‌کند.',
                        'action' => 'با میزبان/پشتیبانی هماهنگ کنید تا نسخهٔ سرور MariaDB خوانا شود، یا آن را به نسخهٔ آزموده‌شدهٔ MariaDB ' . SystemHealthService::MARIADB_TESTED_VERSION . ' / سریِ ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ' ارتقا دهید. پیش از هر تغییر بکاپ بگیرید.',
                    ];
                }

                return [
                    'what'   => 'سرور MariaDB در محدودهٔ سازگاریِ مستند و آزموده‌شدهٔ این افزونه است.',
                    'impact' => 'نیازی به اقدام نیست.',
                    'action' => 'بدون اقدام.',
                ];
            }

            if ( $status === SystemHealthService::FAIL ) {
                return [
                    'what'   => 'نسخهٔ سرور MySQL این سایت کمتر از کفِ اعلام‌شده (8.0) است.',
                    'impact' => 'عملیات‌های وابسته به MySQL 8 ممکن است شکست بخورند یا پشتیبانی نشوند.',
                    'action' => 'MySQL را به 8.0 یا بالاتر ارتقا دهید یا از MariaDB ' . SystemHealthService::MARIADB_TESTED_VERSION . '/سریِ ' . SystemHealthService::MARIADB_COMPAT_BOUNDARY . ' که آزموده شده‌اند استفاده کنید؛ پیش از تغییر بکاپ بگیرید.',
                ];
            }

            return [
                'what'   => 'موتورِ سرور دیتابیس قابل شناسایی نیست یا نسخهٔ آن خوانده نشد.',
                'impact' => 'تأییدِ سازگاری ممکن نیست؛ برخی عملیات ممکن است پشتیبانی نشوند. دسترسی به داده محدود نمی‌شود.',
                'action' => 'نسخهٔ سرور دیتابیس را بررسی کنید (SELECT VERSION()) و در صورت نیاز با پشتیبانی تماس بگیرید. پیش از هر تغییر بکاپ کامل بگیرید.',
            ];
        }

        $ok = in_array($status, [SystemHealthService::PASS], true);
        $entries = [
            'wp.version'           => [
                'what'   => 'نسخهٔ وردپرس این سایت کهنه‌تر از کهن‌ترین نسخهٔ پشتیبانی‌شده است، پس روی نسخه‌ای اجرا می‌شود که دیگر آزمایش و پشتیبانی نمی‌شود.',
                'impact' => 'ممکن است خطاها/هشدارهای PHP، ناسازگاری با افزونه‌های دیگر یا حفره‌های امنیتی حل‌نشدهٔ خودِ وردپرس روی سایت باقی بماند. این وضعیت دسترسی به داده را محدود نمی‌کند: پرونده‌های بیماران، نوبت‌ها، سوابق مالی، خروجی‌ها و بکاپ/بازیابی مثل قبل در دسترس‌اند.',
                'action' => 'ابتدا یک بکاپ کامل بگیرید، سپس وردپرس را به آخرین نسخهٔ پایدار به‌روز کنید (پیشخوان → «به‌روزرسانی‌ها» → «به‌روزرسانی خودکار» یا دستی). اگر پیشخوان در دسترس نیست، از پنل هاست یا WP-CLI با دستور «wp core update» استفاده کنید. تا پیش از ارتقا هیچ بخشی از افزونه قفل نمی‌شود و هیچ داده‌ای حذف یا پنهان نمی‌گردد.',
            ],
            'php.version' => [
                'what' => 'نسخهٔ PHP میزبان کمتر از حداقل مجاز (8.1) است.',
                'impact' => 'کل افزونه و رزرو/امنیت ممکن است پایدار اجرا نشود و امضای اسناد (sodium) دچار مشکل شود.',
                'action' => 'با هاست خود هماهنگ کنید و PHP را به 8.1 یا بالاتر ارتقا دهید.',
            ],
            'php.sodium' => [
                'what'   => 'تابعِ تأیید امضای اسناد نه از ext/sodium و نه از نسخهٔ داخلی وردپرس در دسترس نیست.',
                'impact' => 'تأیید امضای اسناد مجوز و انتشار ممکن نیست (fail-closed) — ممکن است فعال‌سازی مجوز مسدود شود.',
                'action' => 'اگر ext/sodium قابل فعال‌سازی است آن را فعال کنید؛ وگرنه هستهٔ وردپرس را به نسخه‌ای به‌روز کنید که نسخهٔ داخلی (sodium_compat) را همراه دارد.',
            ],
            'php.memory' => [
                'what' => 'محدودیت حافظهٔ PHP (memory_limit) کمتر از ۱۲۸M است.',
                'impact' => 'عملیات سنگین (بکاپ/Restore، گزارش، تولید Slot) ممکن است با OOM قطع شود.',
                'action' => 'memory_limit را به حداقل ۱۲۸M و در صورت امکان ۲۵۶M افزایش دهید.',
            ],
            'db.reachable' => [
                'what' => 'اتصال به دیتابیس برقرار نیست.',
                'impact' => 'هیچ‌کدام از داده‌های کلینیک (نوبت، پزشک، بیمار) در دسترس نخواهد بود؛ افزونه عملاً از کار می‌افتد.',
                'action' => 'مشخصات اتصال به دیتابیس را در wp-config.php بررسی و ارتباط پایگاه داده را برقرار کنید.',
            ],
            'db.migrated' => [
                'what' => 'ساختار جداول (Migration) با نسخهٔ مورد انتظار مطابقت ندارد (به‌روز نشده/ناقص).',
                'impact' => 'جداول/ستون‌های لازم ممکن است غایب باشند و عملیات با خطای «جدول یافت نشد» شکست بخورد.',
                'action' => 'به‌روزرسانی افزونه را نصب و اجرا کنید تا Migration‌ها تکمیل شوند؛ در صورت ادامه مشکل با پشتیبانی تماس بگیرید.',
            ],
            'db.tables' => [
                'what' => 'هیچ جدولی از جداول cpms_* یافت نشد.',
                'impact' => 'داده‌ها هنوز ساخته/مهاجرت نشده‌اند؛ افزونه عملیاتی نیست.',
                'action' => 'راه‌اندازی (Wizard) را کامل کنید یا Migration را از سطح افزونه اجرا کنید.',
            ],
            'cron.jobs' => [
                'what'   => 'اجرای صف/WP-Cron نیازمند توجه است (رویدادِ زمان‌بندیِ غایب، اجرای کهنه یا Jobهای شکست‌خورده).',
                'impact' => 'یادآوری‌ها، تولید برنامه‌ها و رویدادهای زمان‌بندی‌شده ممکن است به تأخیر بیفتند یا اجرا نشوند. تاریخچهٔ داده حذف نمی‌شود.',
                'action' => 'در بخش «Queue و WP-Cron» همین صفحه وضعیت دقیق را ببینید؛ اگر رویدادِ زمان‌بندی غایب است دکمهٔ «ترمیم زمان‌بندی صف» را بزنید (هیچ Jobی فوراً اجرا نمی‌شود). برای اجرای قطعی و مستقل از ترافیک، System Cron را با DISABLE_WP_CRON تنظیم کنید (ADR-0016).',
            ],
            'storage.files' => [
                'what'   => 'ریشهٔ فعالِ ذخیرهٔ فایل‌های پزشکی وجود ندارد، داخل DocumentRoot است، یا برای وب‌سرور قابل‌نوشتن نیست. این یک نیازِ بالینیِ الزامی است، نه یک پیکربندیِ اختیاری.',
                'impact' => 'آپلود/دریافت فایل‌های پزشکی و دست‌خط شکست می‌خورد.',
                'action' => 'دکمهٔ «راه‌اندازی ریشهٔ ذخیره‌سازی» را در همین صفحه بزنید (پوشه و گاردها ساخته و بررسی می‌شوند). اگر میزبان اجازهٔ ساخت نداد، والدِ پوشه را برای وب‌سرور قابل‌نوشتن کنید یا ثابت CPMS_PRIVATE_STORAGE_DIR را به مسیری بیرون از پوشهٔ عمومی وب تنظیم کنید؛ هرگز پوشهٔ عمومی wp-content را به‌عنوان جایگزین استفاده نکنید.',
            ],
            'storage.backups' => [
                'what'   => 'ریشهٔ فعالِ ذخیرهٔ بکاپ وجود ندارد، داخل DocumentRoot است، یا برای وب‌سرور قابل‌نوشتن نیست. این الزامی است، نه اختیاری.',
                'impact' => 'ساخت/بازیابی بکاپ ممکن نیست (ریسک از دست رفتن داده در خرابی).',
                'action' => 'دکمهٔ «راه‌اندازی ریشهٔ ذخیره‌سازی» را بزنید؛ اگر شکست خورد، مسیر `backup.storage_path` را به مسیری بیرون از پوشهٔ عمومی وب با مجوز نوشتن برای وب‌سرور اصلاح کنید.',
            ],
            'storage.private.root' => [
                'what'   => 'پوشهٔ خصوصی پرونده‌ها و بکاپ‌ها از اینترنت بسته نیست، یا بررسیِ بسته‌بودن انجام نشد. اگر این پوشه داخل پوشهٔ عمومی سایت باشد، پروندهٔ بیماران با یک نشانی قابل دانلود است.',
                'impact' => 'با باز بودنِ پوشه، هر کسی که نشانی فایل را داشته باشد می‌تواند آن را دانلود کند؛ نامِ تصادفی فایل جلوی دانلود را نمی‌گیرد.',
                'action' => 'پوشهٔ خصوصی را بیرون از پوشهٔ عمومی سایت (مثلاً کنار public_html) ببرید و در wp-config.php خط define( \'CPMS_PRIVATE_STORAGE_DIR\', \'/مسیر/دقیق\' ); را بگذارید؛ بعد همین صفحه را باز کنید تا بررسی تکرار شود. دادهٔ موجود جابه‌جا نمی‌شود.',
            ],
            'license.state' => [
                'what' => 'وضعیت مجوز فعال/معتبر نیست.',
                'impact' => 'ممکن است دسترسی به بخش‌های محافظت‌شده (رزرو، نوبت، پرونده) محدود یا مجوز نیاز به تمدید داشته باشد.',
                'action' => 'مجوز را از بخش «مجوز» فعال/تمدید کنید؛ در صورت قطع سرور، از فعال‌سازی آفلاین/سند استفاده کنید.',
            ],
            'license.gateway' => [
                'what' => 'سرور مجوز پیکربندی نشده است.',
                'impact' => 'فعال‌سازی/تأیید آنلاین ممکن نیست (فعال‌سازی آفلاین هنوز ممکن است).',
                'action' => 'در صورت نیاز به فعال‌سازی آنلاین، آدرس سرور مجوز را تنظیم کنید؛ در غیر این صورت از سند آفلاین استفاده کنید.',
            ],
            'backup.enabled' => [
                'what' => 'بکاپ دوره‌ای غیرفعال است یا آخرین اجرا قدیمی است.',
                'impact' => 'در صورت خرابی/حمله، بازیابی اطلاعات با ریسک از دست رفتن داده همراه است.',
                'action' => 'بکاپ دوره‌ای را از بخش «بکاپ» فعال کنید و «اجرای دستی» را انجام دهید تا چرخهٔ سالم برقرار شود.',
            ],
            'update.entitlement' => [
                'what' => 'سند مجوز، ویژگی به‌روزرسانی امن (updates) را نمی‌دهد.',
                'impact' => 'نسخه‌های امن جدید را نمی‌توانید نصب کنید (ریسک امنیتی).',
                'action' => 'مجوز را با نسخهٔ دارای پوشش به‌روزرسانی تمدید/ارتقا دهید.',
            ],
            'https.active' => [
                'what' => 'سایت روی HTTPS اجرا نمی‌شود.',
                'impact' => 'ارتباط مرورگر/API در تولید رمزنگاری نمی‌شود (مخصوصاً برای داده‌های پزشکی حساس).',
                'action' => 'SSL/TLS را روی دامنه فعال کنید و سایت را روی HTTPS بیاورید.',
            ],
        ];
        $entry = $entries[$key] ?? [
            'what'   => 'بررسی با وضعیت «' . SystemHealthService::user_facing_status( $status ) . '» بازگشت.',
            'impact' => 'این مورد در عملکرد کلینیک ممکن است مؤثر باشد.',
            'action' => 'جزئیات فنی را بررسی و در صورت نیاز با پشتیبانی تماس بگیرید.',
        ];

        return $ok ? [
            'what' => 'سالم است.',
            'impact' => 'نیازی به اقدام نیست.',
            'action' => 'بدون اقدام.',
        ] : $entry;
    }

    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
    private static function statusBadge( string $status, string $key = '', string $detail = '' ): string
    {
        // CPMS Classic Admin UX (D) — بدونِ استثنای MariaDB: نشانِ هر ردیف دقیقاً
        // همان وضعیتِ طبقه‌بندی‌شده است (مدرکِ نامشخص ⇒ «بحرانی»، نه «نیازمند تنظیم»).
        unset( $key, $detail );

        return match ( $status ) {
            'pass', SystemHealthService::PASS => '✅ ' . SystemHealthService::USER_STATUS_READY,
            'fail', SystemHealthService::FAIL => '⛔ ' . SystemHealthService::USER_STATUS_CRITICAL,
            'unknown', SystemHealthService::UNKNOWN => '❔ ' . SystemHealthService::USER_STATUS_CRITICAL,
            default => '⚠️ ' . SystemHealthService::USER_STATUS_NEEDS_SETUP,
        };
    }

    /**
     * شناسهٔ کامل نصب برای سند آفلاین — فقط وقتی مقدار دارد چاپ می‌شود.
     * فیلد متنیِ فقط‌خواندنی با مقدارِ escape‌شده تا کاربر بتواند آن را لمس
     * و کپی کند. بدون اسکریپت.
     */
    private static function render_install_id_field( string $install_id ): void {
        if ( '' === $install_id ) {
            return;
        }

        echo '<p class="cpms-install-id"><label for="cpms-install-id-full">شناسهٔ کامل نصب (برای سند آفلاین):</label><br>'
            . '<input type="text" id="cpms-install-id-full" readonly dir="ltr" autocomplete="off" size="34"'
            . ' value="' . esc_attr( $install_id ) . '"></p>';
    }

    private static function licenseLabel(string $status): string
    {
        return match ($status) {
            LicenseStatus::ACTIVE => '✅ فعال',
            LicenseStatus::EXPIRING => '⚠️ نزدیک انقضا',
            LicenseStatus::GRACE => '⚠️ مهلت تمدید',
            LicenseStatus::RESTRICTED => '⛔ محدود',
            LicenseStatus::ACTIVATION_PENDING => '⏳ پنجرهٔ فعال‌سازی ۳۰ روزه',
            LicenseStatus::ACTIVATION_GRACE => '⏳ مهلت مهاجرت ۳۰ روزه',
            LicenseStatus::DEVELOPMENT => '🧪 حالت توسعه/تست',
            LicenseStatus::NOT_CONFIGURED => '➖ پیکربندی نشده',
            LicenseStatus::UNREACHABLE => '📡 سرور مجوز در دسترس نیست',
            LicenseStatus::INVALID => '⛔ سند نامعتبر',
            LicenseStatus::SUSPENDED => '⛔ تعلیق‌شده',
            LicenseStatus::REVOKED => '⛔ ابطال‌شده',
            LicenseStatus::THROTTLED => '⏱ تحت محدودیت',
            default => '❔ نامشخص',
        };
    }
}
