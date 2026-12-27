<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ClinicScope;

// phpcs:disable Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- Keep assignments unaligned.
/** Report screen backed by the report service. */
final class ReportsAdminPage {
    public const PAGE_SLUG = 'cpms-reports';

    /**
     * برچسب فارسیِ کلیدهای خروجی گزارش (ستون ردیف، کلید Summary و مقدارهای
     * تفکیکی مثل وضعیت/منبع/قدمت). منبع، کلیدهای ReportService است؛ این نقشه
     * فقط «نمایش» را ترجمه می‌کند و به مقدار سلول‌ها دست نمی‌زند. کلید ناشناخته
     * عیناً همان کلید خام چاپ می‌شود (ceiling: بدون ترجمهٔ ماشینی).
     *
     * @var array<string, string>
     */
    // phpcs:disable WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- نقشهٔ کلید→برچسب؛ هم‌ترازیِ ستونی با کلیدهای فارسی/انگلیسی ناخواناست.
    private const LABELS = [
        // ستون‌های ردیف (row columns)
        'id' => 'شناسه',
        'reference_code' => 'کد رهگیری',
        'date' => 'تاریخ',
        'date_jalali' => 'تاریخ شمسی',
        'time' => 'ساعت',
        'patient_name' => 'نام بیمار',
        'mrn' => 'شماره پرونده',
        'clinician_name' => 'پزشک',
        'status' => 'وضعیت',
        'is_walkin_express' => 'نوبت فوری',
        'cancelled_by' => 'لغوکننده',
        'reason' => 'دلیل',
        'no_show_at' => 'زمان عدم حضور',
        'source' => 'نوع مراجعه',
        'check_in_at' => 'زمان پذیرش',
        'checked_out_at' => 'زمان خروج',
        'visits' => 'تعداد ویزیت',
        'avg_wait_sec' => 'میانگین انتظار (ثانیه)',
        'avg_wait_min' => 'میانگین انتظار (دقیقه)',
        'avg_duration_sec' => 'میانگین مدت ویزیت (ثانیه)',
        'avg_duration_min' => 'میانگین مدت ویزیت (دقیقه)',
        'gross' => 'مبلغ ناخالص',
        'refunded' => 'بازپرداخت',
        'net' => 'مبلغ خالص',
        'payments' => 'تعداد پرداخت',
        'method' => 'روش پرداخت',
        'amount' => 'مبلغ',
        'invoice_number' => 'شماره فاکتور',
        'total' => 'مبلغ کل',
        'paid_amount' => 'مبلغ پرداخت‌شده',
        'balance' => 'مانده',
        'created_at' => 'تاریخ ایجاد',
        'suggested_date' => 'تاریخ پیشنهادی',
        'suggested_date_jalali' => 'تاریخ پیشنهادی شمسی',
        // کلیدهای Summary
        'count' => 'تعداد',
        'by_status' => 'تفکیک وضعیت',
        'by_source' => 'تفکیک نوع مراجعه',
        'avg_sec' => 'میانگین (ثانیه)',
        'avg_min' => 'میانگین (دقیقه)',
        'payment_count' => 'تعداد پرداخت',
        'invoice_count' => 'تعداد فاکتور',
        'total_balance' => 'مجموع مانده',
        'aging' => 'قدمت مطالبات',
        // مقدارهای تفکیکی: وضعیت نوبت
        'pending' => 'در انتظار تأیید',
        'confirmed' => 'تأییدشده',
        'completed' => 'انجام‌شده',
        'no_show' => 'عدم حضور',
        'cancelled_by_patient' => 'لغو توسط بیمار',
        'cancelled_by_staff' => 'لغو توسط مطب',
        'rescheduled' => 'جابه‌جاشده',
        // مقدارهای تفکیکی: وضعیت ویزیت
        'checked_in' => 'ثبت‌شده',
        'waiting' => 'در صف',
        'called' => 'فراخوانده‌شده',
        'in_consultation' => 'در ویزیت',
        'consultation_completed' => 'پایان ویزیت',
        'awaiting_payment' => 'در انتظار پرداخت',
        'paid' => 'پرداخت‌شده',
        'checked_out' => 'خارج‌شده',
        'cancelled' => 'لغوشده',
        'skipped' => 'ردشده',
        // مقدارهای تفکیکی: منبع مراجعه، وضعیت پرداخت/فاکتور، روش پرداخت
        'scheduled' => 'نوبت‌دار',
        'walk_in' => 'حضوری',
        'captured' => 'تأییدشده',
        'voided' => 'باطل‌شده',
        'open' => 'باز',
        'partial' => 'پرداخت جزئی',
        'cash' => 'نقدی',
        'card_to_card' => 'کارت به کارت',
        'card_pos' => 'کارتخوان',
        'online' => 'آنلاین',
        'other' => 'سایر',
        // مقدارهای تفکیکی: قدمت مطالبات (بازه‌های روز)
        'current' => 'تا ۳۰ روز',
        'd30' => '۳۱ تا ۶۰ روز',
        'd60' => '۶۱ تا ۹۰ روز',
        'd90plus' => 'بیش از ۹۰ روز',
    ];
    // phpcs:enable WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
    /**
     * مقدارهای ماشین‌وارِ سلول‌ها — فقط برای نمایشِ روی صفحه؛ مقدارِ ناشناخته
     * عیناً برگردانده می‌شود و هرگز خالی نمی‌شود.
     *
     * @var array<string, string>
     */
    private const VALUE_LABELS = [
        // وضعیت نوبت
        'pending'                => 'در انتظار',
        'confirmed'              => 'تأییدشده',
        'completed'              => 'انجام‌شده',
        'no_show'                => 'عدم حضور',
        'cancelled_by_patient'   => 'لغو توسط بیمار',
        'cancelled_by_staff'     => 'لغو توسط مطب',
        'rescheduled'            => 'جابه‌جاشده',
        // وضعیت ویزیت
        'checked_in'             => 'ثبت‌شده',
        'waiting'                => 'در صف',
        'called'                 => 'فراخوانده‌شده',
        'in_consultation'        => 'در ویزیت',
        'consultation_completed' => 'پایان ویزیت',
        'awaiting_payment'       => 'در انتظار پرداخت',
        'paid'                   => 'پرداخت‌شده',
        'checked_out'            => 'خارج‌شده',
        'cancelled'              => 'لغوشده',
        'skipped'                => 'ردشده',
        // منبع مراجعه
        'scheduled'              => 'نوبت‌دار',
        'walk_in'                => 'حضوری',
        // وضعیت پرداخت
        'captured'               => 'تأییدشده',
        'voided'                 => 'باطل‌شده',
        'refunded'               => 'بازپرداخت‌شده',
        // وضعیت فاکتور
        'open'                   => 'پرداخت‌نشده',
        'partial'                => 'پرداخت جزئی',
        // روش پرداخت
        'cash'                   => 'نقدی',
        'card_to_card'           => 'کارت به کارت',
        'card_pos'               => 'کارتخوان',
        'online'                 => 'آنلاین',
        'other'                  => 'سایر',
        // وضعیت پیگیری
        'booked'                 => 'نوبت ثبت شد',
        'done'                   => 'انجام‌شده',
    ];

    public static function register(): void {
        add_action( 'admin_menu', [ self::class, 'menu' ] );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_action( 'admin_post_cpms_report_export', [ self::class, 'export' ] );
        add_action( 'admin_post_cpms_report_download', [ self::class, 'download' ] );
    }

    public static function enqueue(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page identification only.
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( self::PAGE_SLUG !== $page || ! defined( 'CPMS_PLUGIN_URL' ) ) {
            return;
        }
        $base = rtrim( (string) CPMS_PLUGIN_URL, '/' );
        $version = defined( 'CPMS_VERSION' ) ? CPMS_VERSION : 'dev';
        wp_enqueue_style( 'cpms-reports', $base . '/assets/css/cpms-reports.css', [], $version );
        wp_enqueue_script( 'cpms-reports', $base . '/assets/js/cpms-reports.js', [], $version, true );
    }

    public static function menu(): void {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'گزارش‌ها',
            'گزارش‌ها',
            RolesAndCapabilities::REPORT_READ,
            self::PAGE_SLUG,
            [ self::class, 'render' ]
        );
    }

    /** @param list<array<string, mixed>> $catalog Report catalog. */
    public static function render_options( array $catalog, string $selected ): void {
        foreach ( $catalog as $report ) {
            if ( empty( $report['available'] ) ) {
                continue;
            }
            $type = (string) $report['type'];
            echo '<option value="' . esc_attr( $type ) . '"' . selected( $selected, $type, false ) . '>' . esc_html( (string) $report['label'] ) . '</option>';
        }
    }

    /** @return list<array{clinic_id:int, clinic_name:string}> */
    private static function eligible_clinics(): array {
        $actor = (int) get_current_user_id();
        $choices = [];
        foreach ( AdminClinicSelector::choices( $actor, RolesAndCapabilities::REPORT_READ ) as $choice ) {
            if ( null !== AdminClinicSelector::establish( $actor, $choice['clinic_id'], RolesAndCapabilities::REPORT_READ ) ) {
                $choices[] = $choice;
            }
        }
        return $choices;
    }

    /** @param array<string|int, mixed> $source Request selector. */
    private static function selected_scope( array $source ): ?ClinicScope {
        $choices = self::eligible_clinics();
        if ( isset( $source['clinic_id'] ) && ! is_scalar( $source['clinic_id'] ) ) {
            throw new \RuntimeException( 'denied' );
        }
        $requested = AdminClinicSelector::requested_clinic_id( $source );
        if ( [] === $choices || 0 === $requested ) {
            throw new \RuntimeException( 'denied' );
        }
        if ( null === $requested && 1 === count( $choices ) ) {
            $requested = $choices[0]['clinic_id'];
        }
        if ( null === $requested ) {
            return null;
        }
        if ( ! in_array( $requested, array_column( $choices, 'clinic_id' ), true ) ) {
            throw new \RuntimeException( 'denied' );
        }
        $scope = AdminClinicSelector::establish( (int) get_current_user_id(), $requested, RolesAndCapabilities::REPORT_READ );
        if ( null === $scope ) {
            throw new \RuntimeException( 'denied' );
        }
        return $scope;
    }

    public static function render(): void {
        if ( ! current_user_can( RolesAndCapabilities::REPORT_READ ) ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
            return;
        }

        try {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector, verified by the membership service.
            $scope = self::selected_scope( $_GET );
            if ( null === $scope ) {
                echo '<div class="wrap cpms-reports" dir="rtl"><h1>گزارش‌ها</h1>';
                AdminClinicSelector::render_selector( self::PAGE_SLUG, 'cpms_reports_clinic', self::eligible_clinics(), 0, 'درمانگاه' );
                echo '</div>';
                return;
            }
        } catch ( \Throwable $exception ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
            return;
        }
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- domain property.
        $clinic_id = (int) $scope->clinicId;
        $previous = ScopeContext::tryGet();
        try {
            App::replaceExplicitScope( $scope );
            $service = App::reportService();
            $catalog = $service->catalog( (int) get_current_user_id() );
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report form.
            $type = isset( $_GET['report_type'] ) && is_string( $_GET['report_type'] ) ? sanitize_text_field( wp_unslash( $_GET['report_type'] ) ) : '';
            $from = isset( $_GET['from'] ) && is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
            $to = isset( $_GET['to'] ) && is_string( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
            $can_export = self::can_export();
            $exports = [];
            if ( $can_export ) {
                $history = App::exportService()->listFor( (int) get_current_user_id() );
                $exports = is_array( $history['exports'] ?? null ) ? $history['exports'] : [];
            }
            $result = null;
            $error = '';
            if ( '' !== $type ) {
                try {
                    $result = $service->run( (int) get_current_user_id(), $type, '' !== $from ? $from : null, '' !== $to ? $to : null );
                } catch ( \Throwable $exception ) {
                    $error = 'گزارش قابل نمایش نیست. نوع گزارش و بازه را بررسی کنید.';
                }
            }
            ?>
            <div class="wrap cpms-reports" dir="rtl">
                <h1>گزارش‌ها</h1>
                <?php if ( count( self::eligible_clinics() ) > 1 ) : ?>
                    <?php AdminClinicSelector::render_selector( self::PAGE_SLUG, 'cpms_reports_clinic', self::eligible_clinics(), $clinic_id, 'درمانگاه' ); ?>
                <?php endif; ?>
                <form method="get">
                    <input type="hidden" name="clinic_id" value="<?php echo esc_attr( (string) $clinic_id ); ?>">
                    <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
                    <p><label for="cpms-report-type">گزارش</label><br>
                        <select id="cpms-report-type" name="report_type" required>
                            <option value="">انتخاب گزارش</option>
                            <?php self::render_options( $catalog, $type ); ?>
                        </select></p>
                    <p><label for="cpms-report-from">از تاریخ</label><br><input id="cpms-report-from" name="from" type="date" value="<?php echo esc_attr( $from ); ?>"></p>
                    <p><label for="cpms-report-to">تا تاریخ</label><br><input id="cpms-report-to" name="to" type="date" value="<?php echo esc_attr( $to ); ?>"></p>
                    <button class="button button-primary" type="submit">نمایش</button>
                </form>
                <?php if ( '' !== $error ) : ?>
                    <p role="alert"><?php echo esc_html( $error ); ?></p>
                <?php endif; ?>
                <?php if ( is_array( $result ) ) : ?>
                    <h2><?php echo esc_html( (string) $result['label'] ); ?></h2>
                    <p><?php echo esc_html( (string) $result['from_jalali'] . ' — ' . (string) $result['to_jalali'] ); ?></p>
                    <?php if ( $service->supports_print_export( $type ) ) : ?>
                        <button class="button cpms-reports-print" type="button">چاپ</button>
                    <?php endif; ?>
                    <?php self::render_export_control( $can_export && $service->supports_print_export( $type ), $type, (string) $result['from'], (string) $result['to'], $clinic_id ); ?>
                    <?php self::render_table( $result ); ?>
                    <?php if ( ! empty( $result['by_method'] ) && is_array( $result['by_method'] ) ) : ?>
                        <h3>روش‌های پرداخت</h3>
                        <?php self::render_table( [ 'rows' => $result['by_method'] ] ); ?>
                    <?php endif; ?>
                    <?php if ( ! empty( $result['has_more'] ) ) : ?>
                        <p>نتایج بیشتری وجود دارد.</p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ( $can_export ) : ?>
                    <section class="cpms-reports-history"><h2>خروجی‌های آماده</h2>
                        <p>پس از ثبت درخواست، برای مشاهده فایل آماده صفحه را تازه‌سازی کنید.</p>
                        <?php foreach ( $exports as $export ) : ?>
                            <?php if ( is_array( $export ) ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <?php wp_nonce_field( 'cpms_report_download' ); ?>
                                <input type="hidden" name="action" value="cpms_report_download">
                                <input type="hidden" name="clinic_id" value="<?php echo esc_attr( (string) $clinic_id ); ?>">
                                <input type="hidden" name="export_id" value="<?php echo esc_attr( (string) $export['notification_id'] ); ?>">
                                <span><?php echo esc_html( (string) $export['file_name'] ); ?></span>
                                <button type="submit" class="button">دانلود CSV</button>
                            </form>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>
            </div>
            <?php
        } catch ( \Throwable $exception ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        } finally {
            App::replaceExplicitScope( $previous );
        }
    }

    public static function render_export_control( bool $enabled, string $type, string $from, string $to, int $clinic_id = 0 ): void {
        if ( ! $enabled || ! current_user_can( RolesAndCapabilities::EXPORT ) ) {
            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'cpms_report_export' ); ?>
            <input type="hidden" name="action" value="cpms_report_export">
            <input type="hidden" name="clinic_id" value="<?php echo esc_attr( (string) $clinic_id ); ?>">
            <input type="hidden" name="report_type" value="<?php echo esc_attr( $type ); ?>">
            <input type="hidden" name="from" value="<?php echo esc_attr( $from ); ?>">
            <input type="hidden" name="to" value="<?php echo esc_attr( $to ); ?>">
            <button type="submit" class="button">خروجی CSV</button>
        </form>
        <?php
    }

    private static function can_export(): bool {
        if ( ! current_user_can( RolesAndCapabilities::EXPORT ) ) {
            return false;
        }
        try {
            $scope = App::scope();
            App::authorization_service()->authorize( (int) get_current_user_id(), (int) $scope->clinicId, RolesAndCapabilities::EXPORT ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- domain property
            return true;
        } catch ( \Throwable $exception ) {
            return false;
        }
    }

    /** PatientAdminPage::handle_export follows the same admin-post guard. */
    private static function export_guard( string $nonce ): void {
        if ( ! is_user_logged_in() || ! current_user_can( RolesAndCapabilities::REPORT_READ ) || ! current_user_can( RolesAndCapabilities::EXPORT ) ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }
        check_admin_referer( $nonce );
    }

    public static function export(): void {
        self::export_guard( 'cpms_report_export' );
        $previous = ScopeContext::tryGet();
        try {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- export_guard checks the nonce.
            $scope = self::selected_scope( $_POST );
            // phpcs:enable WordPress.Security.NonceVerification.Missing
            if ( null === $scope ) {
                throw new \RuntimeException( 'denied' );
            }
            App::replaceExplicitScope( $scope );
            if ( ! self::can_export() ) {
                throw new \RuntimeException( 'denied' );
            }
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- export_guard verifies the action nonce.
            $type = isset( $_POST['report_type'] ) && is_string( $_POST['report_type'] ) ? sanitize_text_field( wp_unslash( $_POST['report_type'] ) ) : '';
            $from = isset( $_POST['from'] ) && is_string( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
            $to = isset( $_POST['to'] ) && is_string( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing
            $reports = App::reportService();
            if ( ! $reports->isKnownType( $type ) || ! $reports->supports_print_export( $type ) ) {
                throw new \RuntimeException( 'denied' );
            }
            App::exportService()->request( (int) get_current_user_id(), $type, '' !== $from ? $from : null, '' !== $to ? $to : null );
        } catch ( \Throwable $exception ) {
            wp_die( 'درخواست خروجی قابل انجام نیست', '', [ 'response' => 403 ] );
            return;
        } finally {
            App::replaceExplicitScope( $previous );
        }
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- domain property.
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&clinic_id=' . (int) $scope->clinicId ) );
        exit;
    }

    public static function download(): void {
        self::export_guard( 'cpms_report_download' );
        $previous = ScopeContext::tryGet();
        try {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- export_guard checks the nonce.
            $scope = self::selected_scope( $_POST );
            // phpcs:enable WordPress.Security.NonceVerification.Missing
            if ( null === $scope ) {
                throw new \RuntimeException( 'denied' );
            }
            App::replaceExplicitScope( $scope );
            if ( ! self::can_export() ) {
                throw new \RuntimeException( 'denied' );
            }
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- export_guard verifies the action nonce.
            $id = isset( $_POST['export_id'] ) && is_scalar( $_POST['export_id'] ) ? absint( $_POST['export_id'] ) : 0;
            // phpcs:enable WordPress.Security.NonceVerification.Missing
            $file = App::exportService()->download( (int) get_current_user_id(), $id );
        } catch ( \Throwable $exception ) {
            wp_die( 'دریافت خروجی قابل انجام نیست', '', [ 'response' => 403 ] );
            return;
        } finally {
            App::replaceExplicitScope( $previous );
        }
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . rawurlencode( sanitize_file_name( $file['file_name'] ) ) . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        echo $file['content']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV bytes produced by the export service.
        exit;
    }

    private static function value_label( string $value ): string {
        return self::VALUE_LABELS[ $value ] ?? $value;
    }

    /** @param array<string, mixed> $result Report result. */
    private static function render_table( array $result ): void {
        $rows = is_array( $result['rows'] ?? null ) ? $result['rows'] : [];
        $summary = is_array( $result['summary'] ?? null ) ? $result['summary'] : [];
        if ( [] !== $summary ) {
            echo '<div style="overflow-x:auto"><table class="widefat"><tbody>';
            foreach ( $summary as $key => $value ) {
                if ( is_array( $value ) ) {
                    foreach ( $value as $item_key => $item_value ) {
                        if ( is_scalar( $item_value ) || null === $item_value ) {
                            echo '<tr><th scope="row">' . esc_html( ( self::LABELS[ $key ] ?? (string) $key ) . ' — ' . ( self::LABELS[ $item_key ] ?? (string) $item_key ) ) . '</th><td>' . esc_html( (string) $item_value ) . '</td></tr>';
                        }
                    }
                } elseif ( is_scalar( $value ) || null === $value ) {
                    echo '<tr><th scope="row">' . esc_html( self::LABELS[ $key ] ?? (string) $key ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
                }
            }
            echo '</tbody></table></div>';
        }
        if ( [] === $rows || ! is_array( reset( $rows ) ) ) {
            return;
        }
        $columns = array_keys( reset( $rows ) );
        echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
        foreach ( $columns as $column ) {
            echo '<th scope="col">' . esc_html( self::LABELS[ $column ] ?? (string) $column ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            echo '<tr>';
            foreach ( $columns as $column ) {
                $value = $row[ $column ] ?? '';
                $text = is_scalar( $value ) ? (string) $value : '';
                if ( in_array( $column, [ 'status', 'source', 'method' ], true ) ) {
                    $text = self::value_label( $text );
                }
                echo '<td>' . esc_html( $text ) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
