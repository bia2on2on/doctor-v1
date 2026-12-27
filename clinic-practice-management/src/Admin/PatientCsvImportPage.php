<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Patients\PatientCsvImportService;
use ClinicCore\Application\Patients\PatientCsvParseException;
use ClinicCore\Application\Patients\PatientCsvParser;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;
use Throwable;

/** Persian staff screen for the patient-only CSV import. */
final class PatientCsvImportPage {

    public const PAGE_SLUG            = 'cpms-patient-csv-import';
    public const PREVIEW_NONCE_ACTION = 'cpms_patient_csv_preview';
    public const COMMIT_NONCE_ACTION  = 'cpms_patient_csv_commit';
    public const CANCEL_NONCE_ACTION  = 'cpms_patient_csv_cancel';
    public const SAMPLE_NONCE_ACTION  = 'cpms_patient_csv_sample';

    private const PREVIEW_ACTION        = 'cpms_patient_csv_preview';
    private const COMMIT_ACTION         = 'cpms_patient_csv_commit';
    private const CANCEL_ACTION         = 'cpms_patient_csv_cancel';
    private const SAMPLE_ACTION         = 'cpms_patient_csv_sample';
    private const FILE_FIELD            = 'patient_csv_file';
    private const NOTICE_PREFIX         = 'cpms_patient_csv_notice_';
    private const REPORT_PREFIX         = 'cpms_patient_csv_report_';
    private const SCOPE_REQUIRED_NOTICE =
        'برای درون‌ریزی، مدیر سامانه باید یک مطب را انتخاب کند؛ تا آن زمان امکان اجرا نیست.';

    public static function register(): void {
        add_action( 'admin_menu', [self::class, 'menu'] );
        add_action( 'admin_post_' . self::PREVIEW_ACTION, [self::class, 'handle_preview'] );
        add_action( 'admin_post_' . self::COMMIT_ACTION, [self::class, 'handle_commit'] );
        add_action( 'admin_post_' . self::CANCEL_ACTION, [self::class, 'handle_cancel'] );
        add_action( 'admin_post_' . self::SAMPLE_ACTION, [self::class, 'handle_sample'] );
    }

    public static function menu(): void {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'درون‌ریزی بیماران',
            'درون‌ریزی بیماران',
            RolesAndCapabilities::PATIENT_CREATE,
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    public static function render(): void {
        self::require_capability();
        $user_id        = (int) get_current_user_id();
        $scope_required = false;
        $clinic_id      = self::resolve_report_clinic_id( $scope_required );

        $report_key = $clinic_id > 0 ? self::report_key( $user_id, $clinic_id ) : null;
        $report     = $report_key !== null ? get_transient( $report_key ) : false;
        if ( $report !== false && $report_key !== null ) {
            delete_transient( $report_key );
            delete_transient( self::notice_key( $user_id ) );
            if ( is_array( $report ) ) {
                try {
                    PatientCsvImportService::from_app()->cleanup_expired();
                } catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort cleanup must not hide a completed report.
                    // Keep the completed import report available if cleanup fails.
                }
                self::render_commit_report( $report );
                return;
            }
        }

        $service      = PatientCsvImportService::from_app();
        $max_bytes_fa = PersianDigits::format_int( PatientCsvParser::MAX_BYTES );
        $max_rows_fa  = PersianDigits::format_int( PatientCsvParser::MAX_ROWS );
        $notice       = get_transient( self::notice_key( $user_id ) );
        if ( $notice !== false ) {
            delete_transient( self::notice_key( $user_id ) );
        }

        $pending = null;
        try {
            App::scope();
            $service->cleanup_expired();
            $pending = $service->pending( $user_id );
        } catch ( ScopeRequiredException ) {
            $scope_required = true;
        } catch ( Throwable ) {
            $notice = 'ذخیره‌سازی امن درون‌ریزی در دسترس نیست. '
                . 'لطفاً دوباره تلاش کنید.';
        }

        ?>
        <div class="wrap cpms-patient-import" dir="rtl">
            <style>
                .cpms-patient-import .cpms-patient-import-table-wrap{
                    max-width:100%;
                    overflow-x:auto;
                    -webkit-overflow-scrolling:touch;
                }
                .cpms-patient-import .cpms-patient-import-table{min-width:680px}
                .cpms-patient-import .cpms-inline-form{display:inline-block}
                .cpms-patient-import .button{min-height:44px;padding:8px 16px}
            </style>
            <h1>درون‌ریزی بیماران</h1>
            <p class="description">فایل خروجی برای ورود دوباره مناسب است.</p>
            <p class="description">
                در Excel، فایل را با گزینهٔ «CSV UTF-8» ذخیره کنید؛
                جداکنندهٔ ویرگول یا نقطه‌ویرگول پذیرفته می‌شود.<br>
                ردیف نخست عنوان ستون‌هاست؛ نام، نام خانوادگی و شماره تماس الزامی‌اند؛
                کد ملی اختیاری است؛ فایل نمونه را از دکمهٔ زیر بگیرید.<br>
                حجم فایل حداکثر <?php echo esc_html( $max_bytes_fa ); ?> بایت و تعداد ردیف‌های
                داده حداکثر <?php echo esc_html( $max_rows_fa ); ?> است؛
                ستون‌های ناشناخته نادیده گرفته می‌شوند.
            </p>
            <?php if ( is_string( $notice ) && $notice !== '' ) : ?>
                <div class="notice notice-error"><p><?php echo esc_html( $notice ); ?></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( self::SAMPLE_NONCE_ACTION ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( self::SAMPLE_ACTION ); ?>">
                <button type="submit" class="button">دریافت پروندهٔ نمونهٔ CSV</button>
            </form>
            <?php if ( $scope_required ) : ?>
                <div class="notice notice-warning">
                    <p>
                        <?php
                        echo esc_html( self::SCOPE_REQUIRED_NOTICE );
                        ?>
                    </p>
                </div>
                <p>
                    <a
                        class="button"
                        href="<?php echo esc_url( admin_url( 'admin.php?page=' . PatientAdminPage::PAGE_SLUG ) ); ?>"
                    >بازگشت به بیماران</a>
                </p>
            <?php else : ?>
                <h2>بارگذاری و پیش‌نمایش</h2>
                <form
                    method="post"
                    enctype="multipart/form-data"
                    action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                >
                    <?php wp_nonce_field( self::PREVIEW_NONCE_ACTION ); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::PREVIEW_ACTION ); ?>">
                    <p>
                        <label for="cpms-patient-csv-file">پروندهٔ CSV</label><br>
                        <input
                            type="file"
                            id="cpms-patient-csv-file"
                            name="<?php echo esc_attr( self::FILE_FIELD ); ?>"
                            accept=".csv,text/csv,text/plain,application/vnd.ms-excel"
                            required
                        >
                    </p>
                    <p>
                        <button type="submit" class="button button-primary">
                            بررسی و پیش‌نمایش
                        </button>
                    </p>
                </form>

                <?php if ( is_array( $pending ) ) : ?>
                    <?php self::render_preview_result( $pending ); ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function handle_preview(): void {
        $user_id = self::require_post( self::PREVIEW_NONCE_ACTION );
        try {
            App::scope();
            $contents = self::uploaded_csv();
            PatientCsvImportService::from_app()->preview( $contents, $user_id );
            self::redirect_to_page();
        } catch ( PatientCsvParseException $exception ) {
            self::set_notice( $user_id, $exception->getMessage() );
            self::redirect_to_page();
        } catch ( ScopeRequiredException ) {
            self::set_notice(
                $user_id,
                self::SCOPE_REQUIRED_NOTICE
            );
            self::redirect_to_page();
        } catch ( Throwable ) {
            self::set_notice(
                $user_id,
                'پیش‌نمایش فایل انجام نشد. قالب و محتوای CSV را بررسی کنید.'
            );
            self::redirect_to_page();
        }
    }

    public static function handle_commit(): void {
        $user_id = self::require_post( self::COMMIT_NONCE_ACTION );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- require_post() validates this action's nonce before request-data reads.
        $token = isset( $_POST['token'] ) && is_string( $_POST['token'] )
            ? sanitize_text_field( wp_unslash( $_POST['token'] ) )
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $clinic_id = 0;
        try {
            $scope = App::scope();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext API.
            $clinic_id = (int) $scope->clinicId;
            $report    = PatientCsvImportService::from_app()->commit( $token, $user_id );
        } catch ( ScopeRequiredException ) {
            self::render_standalone_notice(
                self::SCOPE_REQUIRED_NOTICE
            );
            return;
        } catch ( Throwable ) {
            self::render_standalone_notice(
                'ثبت درون‌ریزی انجام نشد. '
                    . 'لطفاً فایل را دوباره بررسی کنید.'
            );
            return;
        }

        if ( $report === null ) {
            self::render_standalone_notice(
                'این درون‌ریزی قبلاً انجام یا منقضی شده است.'
            );
            return;
        }
        $report_key = self::report_key( $user_id, $clinic_id );
        if ( ! set_transient( $report_key, $report, 120 ) ) {
            self::render_commit_report( $report );
            return;
        }
        self::redirect_to_page();
    }

    public static function handle_cancel(): void {
        $user_id = self::require_post( self::CANCEL_NONCE_ACTION );
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- require_post() validates this action's nonce before request-data reads.
        $token = isset( $_POST['token'] ) && is_string( $_POST['token'] )
            ? sanitize_text_field( wp_unslash( $_POST['token'] ) )
            : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        try {
            $cancelled = PatientCsvImportService::from_app()->cancel( $token, $user_id );
            self::set_notice(
                $user_id,
                $cancelled
                    ? 'پیش‌نمایش لغو شد و دادهٔ موقت پاک شد.'
                    : 'این پیش‌نمایش قبلاً انجام یا منقضی شده است.'
            );
        } catch ( ScopeRequiredException ) {
            self::set_notice(
                $user_id,
                self::SCOPE_REQUIRED_NOTICE
            );
        } catch ( Throwable ) {
            self::set_notice( $user_id, 'لغو پیش‌نمایش انجام نشد.' );
        }
        self::redirect_to_page();
    }

    public static function handle_sample(): void {
        self::require_post( self::SAMPLE_NONCE_ACTION );
        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="patient-import-sample.csv"' );
        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV downloads preserve their original bytes.
        echo PatientCsvImportService::sample_csv();
        exit;
    }

    /** @param array<string, mixed> $preview */
    public static function render_preview_result( array $preview ): void {
        $rows        = is_array( $preview['preview_rows'] ?? null ) ? $preview['preview_rows'] : [];
        $counts      = is_array( $preview['counts'] ?? null ) ? $preview['counts'] : [];
        $ignored     = is_array( $preview['ignored_headers'] ?? null ) ? $preview['ignored_headers'] : [];
        $ready_count = (int) ( $counts['ok'] ?? 0 );
        $token       = is_string( $preview['token'] ?? null ) ? $preview['token'] : '';
        ?>
        <hr>
        <h2>نتیجهٔ پیش‌نمایش</h2>
        <div class="notice notice-info">
            <p>
                در این مرحله هیچ بیماری ثبت نشده است. پیش از ثبت نهایی،
                ردیف‌ها و نتیجه‌ها را بررسی کنید.
            </p>
        </div>
        <p>
            تعداد ردیف‌ها:
            <?php echo esc_html( PersianDigits::format_int( (int) ( $counts['total'] ?? 0 ) ) ); ?>؛
            آماده: <?php echo esc_html( PersianDigits::format_int( $ready_count ) ); ?>؛
            ردشده: <?php echo esc_html( PersianDigits::format_int( (int) ( $counts['rejected'] ?? 0 ) ) ); ?>؛
            تکراری: <?php echo esc_html( PersianDigits::format_int( (int) ( $counts['duplicates'] ?? 0 ) ) ); ?>
        </p>
        <?php if ( is_string( $preview['demo_warning'] ?? null ) && $preview['demo_warning'] !== '' ) : ?>
            <div class="notice notice-warning"><p><?php echo esc_html( $preview['demo_warning'] ); ?></p></div>
        <?php endif; ?>
        <?php if ( $ignored !== [] ) : ?>
            <p class="description">
                ستون‌های نادیده‌گرفته‌شده:
                <?php echo esc_html( implode( '، ', array_map( 'strval', $ignored ) ) ); ?>
            </p>
        <?php endif; ?>
        <div
            class="cpms-patient-import-table-wrap"
            role="region"
            tabindex="0"
            aria-label="جدول پیش‌نمایش"
        >
            <table class="widefat striped cpms-patient-import-table">
                <thead>
                    <tr>
                        <th>ردیف</th>
                        <th>نام و نام خانوادگی</th>
                        <th>کد ملی</th>
                        <th>شماره تماس</th>
                        <th>وضعیت</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ( $rows as $row ) : ?>
                    <?php
                    if ( ! is_array( $row ) ) {
                        continue;
                    }
                    ?>
                    <?php
                    $status      = (string) ( $row['status'] ?? 'rejected' );
                    $status_text = $status === 'rejected'
                        ? 'رد شده: ' . (string) ( $row['reason'] ?? '' )
                        : (
                            $status === 'corrected'
                                ? 'اصلاح‌شده؛ آمادهٔ ثبت'
                                : 'آمادهٔ ثبت'
                        );
                    if ( $status === 'rejected' && ! empty( $row['corrected'] ) ) {
                        $status_text .= ' کد ملی با افزودن صفر در ابتدا اصلاح شد.';
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html( PersianDigits::format_int( (int) ( $row['row_number'] ?? 0 ) ) ); ?></td>
                        <td>
                            <?php
                            echo esc_html(
                                trim(
                                    (string) ( $row['first_name'] ?? '' ) . ' '
                                    . (string) ( $row['last_name'] ?? '' )
                                )
                            );
                            ?>
                        </td>
                        <td dir="ltr"><?php echo esc_html( (string) ( $row['national_id'] ?? '' ) ); ?></td>
                        <td dir="ltr"><?php echo esc_html( (string) ( $row['mobile'] ?? '' ) ); ?></td>
                        <td><?php echo esc_html( $status_text ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="submit">
            <?php if ( $ready_count > 0 && preg_match( '/^[a-f0-9]{64}$/D', $token ) === 1 ) : ?>
                <form
                    class="cpms-inline-form"
                    method="post"
                    action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                >
                    <?php wp_nonce_field( self::COMMIT_NONCE_ACTION ); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::COMMIT_ACTION ); ?>">
                    <input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
                    <button type="submit" class="button button-primary">ثبت نهایی</button>
                </form>
            <?php else : ?>
                <p>ردیف آماده‌ای برای ثبت نهایی وجود ندارد.</p>
            <?php endif; ?>
            <?php if ( preg_match( '/^[a-f0-9]{64}$/D', $token ) === 1 ) : ?>
                <form
                    class="cpms-inline-form"
                    method="post"
                    action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                >
                    <?php wp_nonce_field( self::CANCEL_NONCE_ACTION ); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::CANCEL_ACTION ); ?>">
                    <input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
                    <button type="submit" class="button">لغو پیش‌نمایش</button>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /** @param array<string, mixed> $report */
    public static function render_commit_report( array $report ): void {
        $rows         = is_array( $report['rows'] ?? null ) ? $report['rows'] : [];
        $notice_class = (int) ( $report['rejected_count'] ?? 0 ) > 0
            ? 'notice-warning'
            : 'notice-success';
        ?>
        <div class="wrap cpms-patient-import" dir="rtl">
            <style>
                .cpms-patient-import .cpms-patient-import-table-wrap{
                    max-width:100%;
                    overflow-x:auto;
                    -webkit-overflow-scrolling:touch;
                }
                .cpms-patient-import .cpms-patient-import-table{min-width:620px}
                .cpms-patient-import .button{min-height:44px;padding:8px 16px}
                .cpms-patient-import .cpms-inline-form{display:inline-block}
            </style>
            <h1>گزارش نهایی درون‌ریزی بیماران</h1>
            <div class="notice <?php echo esc_attr( $notice_class ); ?>">
                <p>
                    ثبت‌شده:
                    <?php echo esc_html( PersianDigits::format_int( (int) ( $report['created_count'] ?? 0 ) ) ); ?>؛
                    ردشده:
                    <?php echo esc_html( PersianDigits::format_int( (int) ( $report['rejected_count'] ?? 0 ) ) ); ?>؛
                    تکراری:
                    <?php echo esc_html( PersianDigits::format_int( (int) ( $report['duplicate_count'] ?? 0 ) ) ); ?>؛
                    ردشده به‌دلیل سقف نسخهٔ نمایشی:
                    <?php echo esc_html( PersianDigits::format_int( (int) ( $report['demo_cap_count'] ?? 0 ) ) ); ?>
                </p>
            </div>
            <p>هیچ بیمار موجودی تغییر نکرد.</p>
            <div
                class="cpms-patient-import-table-wrap"
                role="region"
                tabindex="0"
                aria-label="گزارش ردیف‌ها"
            >
                <table class="widefat striped cpms-patient-import-table">
                    <thead>
                        <tr>
                            <th>ردیف</th>
                            <th>نام</th>
                            <th>وضعیت</th>
                            <th>نتیجه</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $rows as $row ) : ?>
                        <?php
                        if ( ! is_array( $row ) ) {
                            continue;
                        }
                        ?>
                        <?php $rejected = (string) ( $row['status'] ?? 'rejected' ) === 'rejected'; ?>
                        <tr>
                            <td><?php echo esc_html( PersianDigits::format_int( (int) ( $row['row_number'] ?? 0 ) ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $row['name'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( $rejected ? 'رد شده' : 'ثبت شد' ); ?></td>
                            <td>
                                <?php
                                echo esc_html(
                                    (string) ( $row['reason'] ?? 'ثبت این ردیف انجام نشد.' )
                                );
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p>
                <a
                    class="button button-primary"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>"
                >بازگشت به درون‌ریزی</a>
            </p>
        </div>
        <?php
    }

    private static function resolve_report_clinic_id( bool &$scope_required ): int {
        try {
            $scope = App::scope();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext API.
            return (int) $scope->clinicId;
        } catch ( ScopeRequiredException ) {
            $scope_required = true;
            return 0;
        } catch ( Throwable ) {
            // Unknown scope is never used to look up a completed report.
            return 0;
        }
    }

    private static function require_capability(): void {
        if ( ! is_user_logged_in() || ! current_user_can( RolesAndCapabilities::PATIENT_CREATE ) ) {
            RefusalNotice::die_with( 'patient_page_refused' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }
    }

    private static function require_post( string $nonce_action ): int {
        self::require_capability();
        check_admin_referer( $nonce_action );

        return (int) get_current_user_id();
    }

    private static function uploaded_csv(): string {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- The action nonce is checked before this upload read; each field is validated below.
        $uploads = $_FILES;
        if ( count( $uploads ) !== 1 || ! array_key_exists( self::FILE_FIELD, $uploads ) ) {
            throw new PatientCsvParseException( 'upload', 'فقط یک پروندهٔ CSV انتخاب کنید.' );
        }
        $file = $uploads[ self::FILE_FIELD ];
        if ( ! is_array( $file )
            || is_array( $file['name'] ?? null )
            || is_array( $file['type'] ?? null )
            || is_array( $file['tmp_name'] ?? null )
            || is_array( $file['error'] ?? null )
            || is_array( $file['size'] ?? null )
        ) {
            throw new PatientCsvParseException( 'upload', 'یک پروندهٔ CSV انتخاب کنید.' );
        }

        $error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
        if ( $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE ) {
            throw new PatientCsvParseException(
                'file_size',
                'حجم فایل از سقف ۱ مگابایت بیشتر است.'
            );
        }
        if ( $error !== UPLOAD_ERR_OK ) {
            throw new PatientCsvParseException(
                'upload',
                'بارگذاری پرونده انجام نشد. دوباره تلاش کنید.'
            );
        }
        $temporary_path = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] )
            ? $file['tmp_name']
            : '';
        if ( $temporary_path === '' || ! is_uploaded_file( $temporary_path ) ) {
            throw new PatientCsvParseException(
                'upload',
                'پروندهٔ بارگذاری‌شده معتبر نیست.'
            );
        }

        $size = @filesize( $temporary_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A validated upload temp may disappear between checks; false is handled below.
        if ( ! is_int( $size ) || $size > \ClinicCore\Application\Patients\PatientCsvParser::MAX_BYTES ) {
            throw new PatientCsvParseException(
                'file_size',
                'حجم فایل از سقف ۱ مگابایت بیشتر است.'
            );
        }
        $name = isset( $file['name'] ) && is_string( $file['name'] )
            ? sanitize_file_name( wp_unslash( $file['name'] ) )
            : '';
        if ( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) !== 'csv' ) {
            throw new PatientCsvParseException( 'extension', 'پسوند پرونده باید csv باشد.' );
        }
        $mime = isset( $file['type'] ) && is_string( $file['type'] )
            ? strtolower( trim( explode( ';', sanitize_text_field( wp_unslash( $file['type'] ) ) )[0] ) )
            : '';
        if ( ! in_array( $mime, ['text/csv', 'text/plain', 'application/vnd.ms-excel'], true ) ) {
            throw new PatientCsvParseException( 'mime', 'نوع پروندهٔ CSV پذیرفته نیست.' );
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the validated local upload temp file; failures are handled below.
        $contents = @file_get_contents( $temporary_path );
        if ( ! is_string( $contents ) ) {
            throw new PatientCsvParseException( 'upload', 'خواندن پروندهٔ CSV ممکن نشد.' );
        }
        if ( strlen( $contents ) > \ClinicCore\Application\Patients\PatientCsvParser::MAX_BYTES ) {
            throw new PatientCsvParseException(
                'file_size',
                'حجم فایل از سقف ۱ مگابایت بیشتر است.'
            );
        }

        return $contents;
    }

    private static function redirect_to_page(): void {
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
        exit;
    }

    private static function set_notice( int $user_id, string $message ): void {
        set_transient( self::notice_key( $user_id ), $message, 120 );
    }

    private static function notice_key( int $user_id ): string {
        return self::NOTICE_PREFIX . $user_id;
    }

    private static function report_key( int $user_id, int $clinic_id ): string {
        return self::REPORT_PREFIX . $user_id . '_' . $clinic_id;
    }

    private static function render_standalone_notice( string $message ): void {
        ?>
        <div class="wrap cpms-patient-import" dir="rtl">
            <h1>درون‌ریزی بیماران</h1>
            <div class="notice notice-error"><p><?php echo esc_html( $message ); ?></p></div>
            <p>
                <a
                    class="button"
                    style="min-height:44px;padding:8px 16px"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>"
                >بازگشت به درون‌ریزی</a>
            </p>
        </div>
        <?php
    }
}
