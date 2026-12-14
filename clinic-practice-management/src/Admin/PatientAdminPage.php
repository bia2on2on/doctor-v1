<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Patients\PatientCsvExportService;
use ClinicCore\Application\Patients\PatientCsvParser;
use ClinicCore\Application\Patients\PatientService;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Domain\Booking\BookingException;

/**
 * «بیماران» — Patient Management Entry (Operational) — Chunk G.
 *
 * هدف: یک ورود عملیاتیِ حداقلی برای پرسنل مجاز، با استفادهٔ مجدد از backend موجود
 * («بک‌اند مرجع دست‌نخورده می‌ماند» — بدون منطق business تکراری).
 *
 *  - منو/دسترسی کاملاً Capability-محور: `cpms_patient_read` (gold rule — hidden menu ≠ authorize).
 *  - در IA فعلی، «بیماران» به‌عنوان منوی Top-Level نقش‌محور ثبت می‌شود (همان الگوی
 *    «صف امروز»، «امروز پزشک») تا منشی/پزشک/مدیرِ دارای `cpms_patient_read` به آن برسند.
 *    (اگر PO بعداً با Refactor §1.5 همه را زیر «مدیریت مطب» ادغام کند، این entry به آن‌جا می‌رود.)
 *  - جستجو: POST server-side (فرم POST با Nonce → بازرندر)، bounded (SEARCH_LIMIT)؛ از
 *    `PatientService::search()` (searchView = بدون فیلدهای بالینی/خصوصی؛ بدون کد ملی).
 *  - ایجاد: فقط در صورت `cpms_patient_create`؛ POST به admin-post با **Nonce (CSRF)** +
 *    Capability + Sanitize؛ از `PatientService::create()` (audit `PATIENT_CREATED` + اضافهٔ
 *    OpLog/audit با mobile mask؛ بدون ثبت PHI اضافه).
 *  - Page render با `cpms_patient_read` گیت می‌شود؛ WP Administrator صرفاً با `manage_options`
 *    بهmedical patient data دسترسی ندارد.
 *  - بدون raw REST tooling؛ بدون نمایش شناسهٔ capability در UI عادی؛ RTL + Persian-first.
 *
 * پشتیبانی (back-end): search / get / create / update موجود است. «تاریخچه/جزئیات بالینی کامل» و
 * «فهرست همهٔ بیماران بدون query» در این ورود عملیاتی سطح نمی‌شوند (بیش‌ازحدِ ضرورت، و
 * برای جزئیات بالینی ذخیره‌سازیِ عمدی متمایز لازم است — out of scope).
 */
final class PatientAdminPage
{
    public const PAGE_SLUG = 'cpms-patients';

    private const NONCE_ACTION          = 'cpms_patient_create';
    private const SEARCH_NONCE_ACTION   = 'cpms_patient_search';
    private const EXPORT_NONCE_ACTION   = 'cpms_patient_csv_export';
    private const EXPORT_ACTION         = 'cpms_patient_csv_export';
    private const NOTICE_KEY            = 'cpms_patient_notice';
    private const SEARCH_LIMIT          = 10;
    private const EDIT_ACTION           = 'cpms_patient_update';
    private const EDIT_NONCE_ACTION     = 'cpms_patient_update';
    private const EDIT_NOTICE_KEY       = 'cpms_patient_update_notice';
    private const EDIT_DRAFT_KEY        = 'cpms_patient_update_draft';
    private const JSON_FIELDS          = [
        'medication_allergies', 'other_allergies', 'chronic_conditions', 'current_medications',
    ];
    private const SCOPE_REQUIRED_NOTICE =
        'برای دریافت خروجی بیماران، مطب مشخصی در دسترس نیست؛ تا آن زمان امکان اجرا نیست.';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cpms_patient_create', [self::class, 'handleCreate']);
        add_action( 'admin_post_' . self::EDIT_ACTION, [ self::class, 'handle_update' ] );
        add_action( 'admin_post_' . self::EXPORT_ACTION, [self::class, 'handle_export'] );
        PatientCsvImportPage::register();
    }

    public static function menu(): void
    {
        // B-1: «بیماران» زیر «مدیریت مطب» ثبت می‌شود. capability صفحه
        // (`cpms_patient_read`) تغییر نکرده و منوی والد هیچ مجوزی منتقل نمی‌کند.
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'بیماران',
            'بیماران',
            RolesAndCapabilities::PATIENT_READ,
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    /** دسترسی به فرم «ایجاد بیمار» — فقط دارندگان `cpms_patient_create`. */
    public static function canCreate(): bool
    {
        return current_user_can(RolesAndCapabilities::PATIENT_CREATE);
    }

    /** دسترسی به فرم «ویرایش بیمار» — همان capability مسیر REST به‌روزرسانی. */
    public static function can_edit(): bool {
        return current_user_can( RolesAndCapabilities::PATIENT_UPDATE );
    }

    public static function render(): void
    {
        if (!current_user_can(RolesAndCapabilities::PATIENT_READ)) {
            wp_die('دسترسی ندارید', 403);
        }

        $notice = get_transient(self::NOTICE_KEY);
        if ( $notice !== false ) {
            delete_transient(self::NOTICE_KEY);
        } else {
            // noticeهای ویرایش کلیدشان user_id است تا برای چند کاربر هم‌زمان
            // قاطی نشوند؛ اگر notice سراسری نباشد، همین را می‌خوانیم.
            $notice = get_transient( self::EDIT_NOTICE_KEY . '_' . (int) get_current_user_id() );
            if ( $notice !== false ) {
                delete_transient( self::EDIT_NOTICE_KEY . '_' . (int) get_current_user_id() );
            }
        }
        $scope_required = false;
        try {
            App::scope();
        } catch ( ScopeRequiredException ) {
            $scope_required = true;
        }

        // B0-PR1: the search term (which may be a patient national ID) is accepted
        // in the POST body, not in the URL/query string, where it would be
        // written to web-server access logs and browser history. A POST without a
        // valid nonce is refused outright (fail closed); the search stays read-only.
        $q = '';
        if ( isset( $_SERVER['REQUEST_METHOD'] ) && sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) === 'POST' ) {
            $nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
            if ( ! wp_verify_nonce( $nonce, self::SEARCH_NONCE_ACTION ) ) {
                wp_die( 'دسترسی ندارید', 403 );
            }
            $q = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
        }
        $results = [];
        $searchError = '';
        $searched = false;
        if ($q !== '') {
            $searched = true;
            if (mb_strlen($q) < 2) {
                $searchError = 'جستجو باید حداقل ۲ کاراکتر باشد.';
            } else {
                try {
                    $results = App::patientService()->search($q, self::SEARCH_LIMIT);
                } catch ( ScopeRequiredException ) {
                    $scope_required = true;
                } catch (BookingException $e) {
                    $searchError = $e->getMessage();
                }
            }
        }

        $canCreate = self::canCreate();
        $max_export_rows_fa = PersianDigits::format_int( PatientCsvParser::MAX_ROWS );
        ?>
        <div class="wrap" dir="rtl">
            <h1>بیماران</h1>
            <p class="description">یافتن سریع بیمار برای عملیات روزانه (نوبت/صف/مالی) و ثبت بیمار جدید توسط پرسنل مجاز.
                این صفحه فقط اطلاعات عملیاتیِ لازم را نشان می‌دهد؛ جزئیات بالینی/تاریخچهٔ درمان از مسیرهای مجاز خودش انجام می‌شود.</p>

            <?php if (is_string($notice) && $notice !== '') : ?>
                <div class="notice <?php echo str_starts_with($notice, 'خطا') ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>
            <?php if ( $scope_required ) : ?>
                <div class="notice notice-warning"><p><?php echo esc_html( self::SCOPE_REQUIRED_NOTICE ); ?></p></div>
            <?php endif; ?>

            <?php
            // «ویرایش» یک بخش از همین صفحه است: لینکِ هر ردیف (یا آدرس مستقیم با
            // patient_id) به همان فرم پیش‌پرشده می‌رسد. دسترسی دوباره با
            // capability و Scope کنترل می‌شود؛ URL فقط انتخاب‌کننده است، نه authority.
            $edit_id = isset( $_GET['patient_id'] ) ? absint( $_GET['patient_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- the selector picks which record to render; loading stays Clinic-scoped
            if ( $edit_id > 0 ) {
                if ( ! self::can_edit() ) {
                    wp_die( 'دسترسی ندارید', 403 );
                }
                self::render_edit_section( $edit_id );
                echo '</div>';
                return;
            }
            ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="cpms-autofocus">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::PAGE_SLUG); ?>">
                <?php wp_nonce_field( self::SEARCH_NONCE_ACTION ); // B0-PR1: body-only search needs the CSRF token. ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="cpms_pat_q">جستجوی بیمار</label></th>
                        <td>
                            <input type="search" id="cpms_pat_q" name="q" class="regular-text"
                                   placeholder="نام، نام خانوادگی، موبایل، کد ملی یا کد پرونده" autocomplete="off">
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <button type="submit" class="button button-primary">جستجو</button>
                    <?php if ($q !== '') : ?><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)); ?>">پاک‌کردن</a><?php endif; ?>
                </p>
            </form>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>">
                <?php wp_nonce_field( self::EXPORT_NONCE_ACTION ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( self::EXPORT_ACTION ); ?>">
                <p class="submit">
                    <button type="submit" class="button" formaction="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        دریافت خروجی CSV بیماران
                    </button>
                </p>
                <p class="description">
                    <?php
                    echo esc_html(
                        sprintf(
                            'اگر تعداد بیماران از %1$s بیشتر است، برای واردکردن دوباره، فایل را به چند فایل با حداکثر %1$s ردیف تقسیم کنید.',
                            $max_export_rows_fa
                        )
                    );
                    ?>
                </p>
            </form>

            <?php if ($searchError !== '') : ?>
                <div class="notice notice-error"><p><?php echo esc_html($searchError); ?></p></div>
            <?php elseif ( $searched && $results === [] && ! $scope_required ) : ?>
                <?php echo CpmsUi::emptyState('🔍', 'بیماری یافت نشد.', 'هیچ بیماری با این مشخصات پیدا نشد. املای نام/موبایل/کد ملی را بررسی کنید یا از «افزودن بیمار» استفاده کنید.', $canCreate ? 'افزودن بیمار' : '', $canCreate ? admin_url('admin.php?page=' . self::PAGE_SLUG . '#cpms-add-patient') : ''); ?>
            <?php elseif ($results !== []) : ?>
				<?php $limit_fa = PersianDigits::format_int( self::SEARCH_LIMIT ); ?>
				<h2>نتایج (تا <?php echo esc_html( $limit_fa ); ?> مورد)</h2>
                <table class="widefat striped" role="presentation">
                    <thead>
                        <tr><th>کد پرونده</th><th>نام و نام خانوادگی</th><th>موبایل</th><th>وضعیت</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $results as $p ) : ?>
                        <tr>
                            <td><?php echo esc_html((string) $p['mrn']); ?></td>
                            <td>
                                <?php echo esc_html( trim( (string) $p['first_name'] . ' ' . (string) $p['last_name'] ) ); ?>
                                <?php if ( self::can_edit() ) : ?>
                                    <br>
                                    <?php
                                    $edit_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&patient_id=' . (int) $p['id'] );
                                    ?>
                                    <a class="button-link" href="<?php echo esc_url( $edit_url ); ?>">ویرایش</a>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html((string) $p['mobile']); ?></td>
                            <td><?php echo $p['status'] === 'active' ? '<span style="color:#00a32a;">فعال</span>' : '<span style="color:#d63638;">' . esc_html((string) $p['status']) . '</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="description">پس از یافتن بیمار، او را از صفحهٔ «صف امروز» برای منشی وارد نوبت/صف کنید.</p>
            <?php elseif ($searched === false) : ?>
                <p class="description">برای شروع، یک نام/موبایل/کد ملی/کد پرونده وارد کنید.</p>
            <?php endif; ?>

            <?php if ($canCreate) : ?>
                <p class="description">
                    <a
                        class="button"
                        style="min-height:44px;padding:8px 16px"
                        href="<?php echo esc_url( admin_url( 'admin.php?page=' . PatientCsvImportPage::PAGE_SLUG ) ); ?>"
                    >درون‌ریزی بیماران از CSV</a>
                </p>
                <hr>
                <h2 id="cpms-add-patient">افزودن بیمار</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="cpms-autofocus">
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <input type="hidden" name="action" value="cpms_patient_create">
                    <table class="form-table" role="presentation">
                        <tr><th><label for="cp_pat_first">نام *</label></th><td><input type="text" id="cp_pat_first" name="first_name" class="regular-text" required></td></tr>
                        <tr><th><label for="cp_pat_last">نام خانوادگی *</label></th><td><input type="text" id="cp_pat_last" name="last_name" class="regular-text" required></td></tr>
                        <tr><th><label for="cp_pat_mobile">موبایل *</label></th><td><input type="tel" id="cp_pat_mobile" name="mobile" class="regular-text" required inputmode="tel" dir="ltr" placeholder="0912xxxxxxx"></td></tr>
                        <tr><th><label for="cp_pat_nid">کد ملی</label></th><td><input type="text" id="cp_pat_nid" name="national_id" class="regular-text" inputmode="numeric" dir="ltr"></td></tr>
                        <tr><th><label for="cp_pat_birth">تاریخ تولد</label></th><td><input type="date" id="cp_pat_birth" name="birth_date" class="regular-text" dir="ltr"></td></tr>
                        <tr><th><label for="cp_pat_gender">جنسیت</label></th>
                            <td><select id="cp_pat_gender" name="gender">
                                <option value=""></option>
                                <option value="unknown">نامشخص</option>
                                <option value="male">مرد</option>
                                <option value="female">زن</option>
                                <option value="other">دیگر</option>
                            </select></td>
                        </tr>
                    </table>
                    <p class="submit"><button type="submit" class="button button-primary">ثبت بیمار</button></p>
                </form>
            <?php else : ?>
                <p class="description">نقش شما تنها مجاز به جستجوی بیمار است؛ برای ثبت بیمار با پرسنل مجاز (منشی) هماهنگ کنید.</p>
            <?php endif; ?>
        </div>
        <?php
    }

    /** Patient CSV export — action nonce, patient-read capability, and scoped authorization. */
    public static function handle_export(): void {
        $user_id = (int) get_current_user_id();
        if ( ! is_user_logged_in() || ! current_user_can( RolesAndCapabilities::PATIENT_READ ) ) {
            wp_die( 'دسترسی ندارید', 403 );
        }
        check_admin_referer( self::EXPORT_NONCE_ACTION );

        try {
            $scope = App::scope();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Scope API.
            $clinic_id = (int) $scope->clinicId;
        } catch ( ScopeRequiredException ) {
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
            exit;
        }
        if ( $clinic_id <= 0 ) {
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
            exit;
        }
        try {
            App::authorization_service()->authorize(
                $user_id,
                $clinic_id,
                RolesAndCapabilities::PATIENT_READ
            );
        } catch ( AuthorizationException ) {
            wp_die( 'دسترسی ندارید', 403 );
        }

        $user = wp_get_current_user();
        App::audit()->log(
            'EXPORT',
            [
                'wp_user_id' => $user_id,
                'role'       => is_string( $user->roles[0] ?? null ) ? $user->roles[0] : 'unknown',
            ],
            'patient_csv',
            null,
            null,
            null,
            null,
            [ 'phase' => 'download' ],
            $clinic_id
        );

        foreach ( PatientCsvExportService::response_headers() as $name => $value ) {
            header( $name . ': ' . $value );
        }
        PatientCsvExportService::from_app()->stream();
        exit;
    }

    /**
     * هندلر ایجاد بیمار — admin_post با Nonce + Capability + Sanitize.
     */
    public static function handleCreate(): void
    {
        if (!is_user_logged_in() || !current_user_can(RolesAndCapabilities::PATIENT_CREATE)) {
            wp_die('دسترسی ندارید', 403);
        }
        check_admin_referer(self::NONCE_ACTION);

        $in = [
            'first_name' => isset($_POST['first_name']) ? sanitize_text_field(wp_unslash($_POST['first_name'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'last_name' => isset($_POST['last_name']) ? sanitize_text_field(wp_unslash($_POST['last_name'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'mobile' => isset($_POST['mobile']) ? sanitize_text_field(wp_unslash($_POST['mobile'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'national_id' => isset($_POST['national_id']) ? sanitize_text_field(wp_unslash($_POST['national_id'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'birth_date' => isset($_POST['birth_date']) ? sanitize_text_field(wp_unslash($_POST['birth_date'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'gender' => isset($_POST['gender']) ? sanitize_key(wp_unslash($_POST['gender'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        ];

        $result = self::createPatient($in, (int) get_current_user_id());
        set_transient(self::NOTICE_KEY, $result['error'] !== ''
            ? 'خطا: ' . $result['error']
            : 'بیمار «' . $result['name'] . '» ثبت شد (کد پرونده: ' . $result['mrn'] . ').',
            60
        );
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG));
        exit;
    }

    /**
     * ایجاد بیمار — خالص و قابل تست (بدون exit/die). فقط مسیر Authorization در
     * handler بررسی می‌شود؛ این متد مثل StaffManagementPage::upsertUser فرض می‌کند
     * Call-site مجاز است و Validation/Data-Access را به PatientService می‌سپارد.
     *
     * @param array<string, mixed> $in
     *
     * @return array{error:string, id:int, name:string, mrn:string}
     */
    public static function createPatient(array $in, int $actorUserId): array
    {
        $fields = array_intersect_key($in, array_flip([
            'first_name', 'last_name', 'mobile', 'national_id', 'birth_date', 'gender',
        ]));

        try {
            $patient = App::patientService()->create($fields, $actorUserId);
        } catch (BookingException $e) {
            return ['error' => $e->getMessage(), 'id' => 0, 'name' => '', 'mrn' => ''];
        }

        return [
            'error' => '',
            'id' => (int) ($patient['id'] ?? 0),
            'name' => trim((string) ($patient['first_name'] ?? '') . ' ' . (string) ($patient['last_name'] ?? '')),
            'mrn' => (string) ($patient['mrn'] ?? ''),
        ];
    }

    /**
     * هندلر «ویرایش بیمار» — admin-post با Nonce + Capability + Scope.
     *
     * هیچ منطق validation/normalisation/audit اینجا نیست: همان PatientService::update
     * که مسیر REST به‌روزرسانی از آن استفاده می‌کند. خطاها پس از redirect با
     * notice خطا و draftِ مقدارهای تایپ‌شده نمایش داده می‌شوند.
     */
    public static function handle_update(): void {
        $user_id = (int) get_current_user_id();
        if ( ! is_user_logged_in() || ! current_user_can( RolesAndCapabilities::PATIENT_UPDATE ) ) {
            wp_die( 'دسترسی ندارید', 403 );
        }
        check_admin_referer( self::EDIT_NONCE_ACTION );

        self::assert_update_access( $user_id );

        $patient_id = isset( $_POST['patient_id'] ) ? absint( $_POST['patient_id'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( $patient_id <= 0 ) {
            wp_die( 'بیمار یافت نشد', 404 );
        }

        try {
            $current = App::patientService()->get( $patient_id );
        } catch ( BookingException $e ) {
            wp_die( 'بیمار یافت نشد', 404 );
        } catch ( ScopeRequiredException $e ) {
            wp_die( 'دسترسی ندارید', 403 );
        }

        $in = array();
        foreach ( self::edit_fields() as $field ) {
            if ( ! array_key_exists( $field, $_POST ) ) {
                continue;
            }
            // حالتِ فیلد از مقدارِ ذخیره‌شده تعیین می‌شود تا نمایش و ذخیره هم‌قرارداد بمانند.
            $in[ $field ] = self::parse_edit_value( $field, wp_unslash( $_POST[ $field ] ), self::is_line_list( $current[ $field ] ?? null ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        }

        try {
            // clear_blank: این فرم تکتکِ فیلدهای ویرایشی را می‌فرستد، پس «خالی» یعنی
            // پاک‌کردنِ صریحِ همان فیلد؛ مسیر رست/پرتال همان قراردادِ قبلی را دارد.
            $updated = App::patientService()->update( $patient_id, $in, $user_id, true );
        } catch ( BookingException $e ) {
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookingException exposes the published error-code API.
            if ( 'CLINIC_NOT_FOUND' === $e->errorCode ) {
                wp_die( 'بیمار یافت نشد', 404 );
            }
            $notice = 'خطا: ' . $e->getMessage();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookingException exposes the published error-code API.
            if ( 'CLINIC_LICENSE_BLOCKED' === $e->errorCode ) {
                $notice = 'خطا: مجوز سامانه به‌روزرسانی این بیمار را نمی‌دهد؛ تغییری ثبت نشد.';
            }
            if ( array_key_exists( 'national_id', $in ) ) {
                // کد ملی هرگز در draft (wp_options) ذخیره و بازنمایش نمی‌شود.
                unset( $in['national_id'] );
            }
            set_transient( self::EDIT_DRAFT_KEY . '_' . $user_id, $in, 60 );
            set_transient( self::EDIT_NOTICE_KEY . '_' . $user_id, $notice, 60 );
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&patient_id=' . $patient_id ) );
            exit;
        }

        $name = trim( (string) ( $updated['first_name'] ?? '' ) . ' ' . (string) ( $updated['last_name'] ?? '' ) );
        set_transient(
            self::EDIT_NOTICE_KEY . '_' . $user_id,
            'بیمار «' . $name . '» به‌روزرسانی شد.',
            60
        );
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&patient_id=' . $patient_id ) );
        exit;
    }

    /**
     * بخش فرم ویرایش روی همان صفحهٔ «بیماران».
     * مقدارها از رکورد فعلی می‌آید؛ در صورت خطای اعتبارسنجی، draftِ
     * کاربر (scoped به همان کاربر) جای مقدار قدیمی را می‌گیرد.
     */
    private static function render_edit_section( int $edit_id ): void {
        self::assert_update_access( (int) get_current_user_id() );

        try {
            $patient = App::patientService()->get( $edit_id );
        } catch ( BookingException $e ) {
            wp_die( 'بیمار یافت نشد', 404 );
        } catch ( ScopeRequiredException $e ) {
            wp_die( 'دسترسی ندارید', 403 );
        }

        $draft_key = self::EDIT_DRAFT_KEY . '_' . (int) get_current_user_id();
        $draft     = get_transient( $draft_key );
        if ( is_array( $draft ) ) {
            delete_transient( $draft_key );
            unset( $draft['national_id'] ); // draftهای پیش از این نسخه هم کد ملی را برنمی‌گردانند.
            $values = array_merge( $patient, $draft );
        } else {
            $values = $patient;
        }
        // وجودِ کد ملی با یک خواندنِ محدود به همان Clinic و فقط به‌صورت بله/خیر.
        $national_id_present = App::patientService()->national_id_present( $edit_id );

        ?>
        <h2>ویرایش بیمار</h2>
        <p class="description">تغییرات این فرم با همان مسیر سرویس ذخیره می‌شود که سایر راه‌های ویرایش بیمار هم از آن استفاده می‌کنند و در گزارش رویدادها ثبت می‌گردد.</p>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cpms-autofocus">
            <?php wp_nonce_field( self::EDIT_NONCE_ACTION ); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr( self::EDIT_ACTION ); ?>">
            <input type="hidden" name="patient_id" value="<?php echo esc_attr( (string) $edit_id ); ?>">
            <table class="form-table" role="presentation">
            <?php foreach ( self::edit_fields() as $field ) : ?>
                <tr>
                    <th><label for="cpms_pe_<?php echo esc_attr( $field ); ?>"><?php echo esc_html( self::edit_field_label( $field ) ); ?></label></th>
                    <td><?php echo self::render_edit_field( $field, $values[ $field ] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- هر فیلد markup خود-escape‌شده برمی‌گرداند (esc_attr/esc_html و selectِ ساخته‌شده با optionهای escaped). ?>
                        <?php echo self::render_edit_hint( $field, $values[ $field ] ?? null, $national_id_present ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- متن ثابت/escape‌شده. ?></td>
                </tr>
            <?php endforeach; ?>
            </table>
            <p class="submit">
                <button type="submit" class="button button-primary">به‌روزرسانی</button>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>">انصراف</a>
            </p>
        </form>
        <?php
    }

    /**
     * همان مرز مجوزی که مسیر REST به‌روزرسانی دارد: Scope فعال + عضویت فعالِ
     * همان Clinic + capability. پیام‌ها یکسان «دسترسی ندارید» می‌مانند.
     */
    private static function assert_update_access( int $user_id ): void {
        try {
            $scope = App::scope();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope exposes the published clinicId property.
            App::authorization_service()->authorize( $user_id, (int) $scope->clinicId, RolesAndCapabilities::PATIENT_UPDATE );
        } catch ( ScopeRequiredException $e ) {
            wp_die( 'دسترسی ندارید', 403 );
        } catch ( AuthorizationException $e ) {
            wp_die( 'دسترسی ندارید', 403 );
        }
    }

    /**
     * نام فیلدها دقیقاً همان فهرستِ STAFF_EDITABLE سرویس است، بدون «status»:
     * آرشیو یک capability جدا (cpms_patient_archive) دارد و این صفحه هیچ
     * دکمهٔ حذف/غیرفعال‌سازی نمی‌آورد.
     *
     * @return list<string>
     */
    private static function edit_fields(): array {
        return array_values( array_diff( PatientService::STAFF_EDITABLE, [ 'status' ] ) );
    }

    /**
     * برچسب‌های فارسی فیلدها؛ همان واژه‌هایی که فرم ایجاد و سایر صفحه‌ها استفاده می‌کنند.
     */
    private static function edit_field_label( string $field ): string {
        return match ( $field ) {
            'first_name' => 'نام',
            'last_name' => 'نام خانوادگی',
            'birth_date' => 'تاریخ تولد',
            'gender' => 'جنسیت',
            'address' => 'نشانی',
            'phone' => 'تلفن ثابت',
            'national_id' => 'کد ملی',
            'emergency_contact_name' => 'نام تماس اضطراری',
            'emergency_contact_phone' => 'تلفن تماس اضطراری',
            'blood_group' => 'گروه خون',
            'medication_allergies' => 'واکنش‌های دارویی',
            'other_allergies' => 'سایر حساسیت‌ها',
            'chronic_conditions' => 'بیماری‌های مزمن',
            'medical_history' => 'تاریخچه پزشکی',
            'surgery_history' => 'تاریخچه جراحی',
            'current_medications' => 'داروهای فعلی',
            default => $field,
        };
    }

    /**
     * یک ردیف فرم را بر اساس نوع فیلد می‌سازد؛ همهٔ مقادیر escape می‌شوند.
     */
    private static function render_edit_field( string $field, mixed $value ): string {
        $element_id = 'cpms_pe_' . $field;
        $text       = is_scalar( $value ) ? (string) $value : '';

        if ( in_array( $field, self::JSON_FIELDS, true ) ) {
            if ( self::is_line_list( $value ) ) {
                // «یک مورد در یک خط» — متنِ فارسی، پس راست‌به‌چپ.
                $lines = is_array( $value ) ? implode( "\n", array_map( 'strval', $value ) ) : '';
                return '<textarea id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" rows="3" maxlength="10000" dir="rtl">' . esc_html( $lines ) . '</textarea>';
            }
            // دادهٔ ساختاریافته (موردِ غیرمتنی) — فقط همین فیلد قالبِ خامِ خودش را نگه می‌دارد.
            $raw = is_string( $value ) ? $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE );

            return '<textarea id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" rows="3" maxlength="10000" dir="ltr">' . esc_html( $raw ) . '</textarea>';
        }

        if ( 'gender' === $field ) {
            $options = array(
                ''        => 'انتخاب کنید',
                'unknown' => 'نامشخص',
                'male'    => 'مرد',
                'female'  => 'زن',
                'other'   => 'سایر',
            );
            $selects = '';
            foreach ( $options as $option_value => $option_label ) {
                $selects .= '<option value="' . esc_attr( $option_value ) . '"' . selected( $text, $option_value, false ) . '>' . esc_html( $option_label ) . '</option>';
            }

            return '<select id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text">' . $selects . '</select>';
        }

        if ( 'birth_date' === $field ) {
            return '<input type="date" id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" dir="ltr" value="' . esc_attr( $text ) . '">';
        }

        if ( 'national_id' === $field ) {
            // مقدارِ ذخیره‌شده هرگز — حتی پرنشده — در HTML نمی‌آید؛ وجودش را راهنمای زیرِ
            // فیلد اعلام می‌کند و خالی‌ماندنِ کادر یعنی «دست نزن».
            return '<input type="text" id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" inputmode="numeric" maxlength="10" dir="ltr" autocomplete="off" value="">';
        }

        if ( in_array( $field, [ 'phone', 'emergency_contact_phone' ], true ) ) {
            return '<input type="tel" id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" inputmode="tel" maxlength="32" dir="ltr" autocomplete="off" value="' . esc_attr( $text ) . '">';
        }

        if ( in_array( $field, [ 'medical_history', 'surgery_history' ], true ) ) {
            return '<textarea id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" rows="4" maxlength="10000" dir="rtl">' . esc_html( $text ) . '</textarea>';
        }

        $max_length = match ( $field ) {
            'blood_group' => 8,
            'emergency_contact_name' => 190,
            'address' => 255,
            default => 120,
        };

        return '<input type="text" id="' . esc_attr( $element_id ) . '" name="' . esc_attr( $field ) . '" class="regular-text" maxlength="' . (string) $max_length . '" autocomplete="off" value="' . esc_attr( $text ) . '">';
    }

    /**
     * راهنمای فارسیِ زیرِ فیلد — بدون هیچ واژهٔ لاتین/شناسه.
     *
     * @param mixed $value مقدارِ همان فیلد پس از ادغام با draft.
     */
    private static function render_edit_hint( string $field, mixed $value, bool $national_id_present ): string {
        if ( in_array( $field, self::JSON_FIELDS, true ) ) {
            return self::is_line_list( $value )
                ? '<p class="description">هر مورد در یک خط.</p>'
                : '<p class="description">ساختار دادهٔ این فیلد پیچیده است؛ فقط در صورت اطمینان تغییر دهید.</p>';
        }
        if ( 'national_id' === $field && $national_id_present ) {
            return '<p class="description">کد ملی ثبت شده است؛ برای تغییر، کد جدید را وارد کنید.</p>';
        }

        return '';
    }

    /**
     * آیا مقدارِ ذخیره‌شدهٔ این فیلد فهرستِ سادهٔ متنی است (یک مورد در هر خط)؟
     * موردِ غیرمتنی (شیء/آرایه) یعنی «قالبِ پیچیده» و آن فیلد ویرایشِ خامِ خودش را نگه می‌دارد.
     *
     * @param mixed $value
     */
    private static function is_line_list( $value ): bool {
        if ( null === $value || '' === $value ) {
            return true; // فیلدِ خالی یا تازه، از همان ابتدا ویرایشِ خطی دارد.
        }
        if ( ! is_array( $value ) ) {
            return false;
        }
        foreach ( $value as $item ) {
            if ( ! is_string( $item ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * مقدارِ ارسالیِ یک فیلد را به شکلِ زیرساختیِ همان فیلد تبدیل می‌کند.
     * فیلدهای بالینی «یک مورد در یک خط»اند: خط‌های خالی حذف و فاصله‌ها trim می‌شوند و
     * نتیجه آرایهٔ رشته‌هاست — همان شکلی که مسیر سرویس/رست می‌نویسد.
     * فیلدی که قالبِ پیچیده دارد همان متنِ خامش را می‌فرستد و اعتبارسنجی در سرویس است.
     *
     * @param mixed $value
     * @return string|list<string>
     */
    private static function parse_edit_value( string $field, $value, bool $line_list = true ) {
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        $text = (string) $value;
        if ( in_array( $field, self::JSON_FIELDS, true ) ) {
            if ( ! $line_list ) {
                return sanitize_textarea_field( $text );
            }
            $lines = array();
            $parts = preg_split( '/\R/u', sanitize_textarea_field( $text ) );
            foreach ( is_array( $parts ) ? $parts : array() as $line ) {
                $line = trim( $line );
                if ( '' !== $line ) {
                    $lines[] = $line;
                }
            }
            // کادرِ کاملاً خالی یعنی «هیچ موردی» → پاک‌کردنِ همان فیلد (NULL)، نه فهرستِ خالی.
            return [] === $lines ? '' : $lines;
        }
        if ( 'gender' === $field ) {
            return sanitize_key( $text );
        }

        return sanitize_text_field( $text );
    }
}
