<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

// CPMS-20261224-059 (box D)
use ClinicCore\Admin\RefusalNotice;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Clinic\ClinicianPhotoService;
use ClinicCore\Application\Clinicians\ClinicianLinkPolicy;
use ClinicCore\Application\Patients\PatientAccountPolicy;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Clinical\MedicalSpecialtyCatalog;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Domain\Validators\VisibleText;
use ClinicCore\Infrastructure\UserCacheRollback;
use ClinicCore\Infrastructure\Repository\ClinicianRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;

/**
 * صفحه «پزشکان و برنامه» — Setup UI (Part 2 / ADR-0031، ممیزی P1).
 *
 * Phase 3 Slice 6A: مرز wp-admin برای پزشکان/برنامه، Clinic-scoped شده است:
 *   - nonce کماکان چک می‌شود؛
 *   - Clinic هرگز از clinician_id یا clinic_id فرم/URL گرفته نمی‌شود؛
 *   - TrustedClinicEstablisher با تکیه بر عضویت فعال/یکتا زمینه کلینیک معتبر
 *     را برقرار می‌کند (چندعضویتی ⇒ fail-closed)؛
 *   - مجوز اسکوپ‌شدهٔ CONFIG از طریق AuthorizationService::authorize اعمال
 *     می‌شود (مدیر سراسری بدون عضویت پوستهٔ خالی می‌بیند — نه ردیف/فرم؛
 *     deny صریح override می‌کند)؛
 *   * بارگذاری و جهش ردیف پزشک/برنامه فقط از طریق Clinic-predicate متناظر
 *     صورت می‌گیرد تا cross-Clinic mutation ممکن نشود.
 *
 * Multi-Clinic (explicit selection): مدیری که در چند Clinic عضویت فعال و
 * مجوز CONFIG دارد، Clinic را صریحاً از selector انتخاب می‌کند. clinic_id فقط
 * selector است و در render و در هر write دوباره با TrustedClinicEstablisher
 * (عضویت فعال) + AuthorizationService (CONFIG همان Clinic) احراز می‌شود؛ هیچ
 * Clinic اول/تنها/اصلی حدس زده نمی‌شود و همهٔ فرم‌ها و پیوندها Clinic
 * احرازشده را صریحاً حمل می‌کنند. رفتار تک‌عضویتی موجود (عضویت فعالِ یکتای
 * خودِ کاربر — نه Clinic تنهای نصب) حفظ شده و Clinic جاری آشکارا نمایش
 * داده می‌شود.
 *
 * پزشک مشترک بین Clinicها (Phase 4 participation): هویت حرفه‌ای یکتا می‌ماند
 * (u_clinician_user) و پروفایل فقط در Clinic خانه ویرایش می‌شود؛ پزشکی که
 * عضویت فعال در Clinic انتخاب‌شده دارد (همان قاعدهٔ clinician_participates_in که
 * ScheduleService اعمال می‌کند) در همان Clinic برنامهٔ هفتگی و استثنا در
 * Locationهای همان Clinic می‌گیرد. حذف ردیف برنامه/استثنا به Clinic خودِ ردیف
 * (نه Clinic خانهٔ پزشک) مقید است.
 */
final class ClinicianAdminPage
{
    private const NOTICE_KEY = 'cpms_clinic_notice';

    /**
     * Who the notice was written for. The message itself keeps its historical
     * key, but a one-time password is read by the manager who created the
     * account alone, so a notice with a different owner is neither shown nor
     * consumed.
     */
    private const NOTICE_OWNER_KEY = 'cpms_clinic_notice_for';

    /** Clinic احرازشدهٔ render جاری؛ فقط زمینهٔ صریح فرم‌ها و پیوندها. */
    private static int $active_clinic_id = 0;

    /** Clinic احرازشدهٔ write جاری؛ فقط برای حفظ زمینهٔ صریح در redirect. */
    private static int $redirect_clinic_id = 0;

    /** نام روزها — 0=شنبه … 6=جمعه (قرارداد ScheduleService). */
    private const DAYS = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cpms_clinician_save', [self::class, 'saveClinician']);
        add_action('admin_post_cpms_clinician_toggle', [self::class, 'toggleClinician']);
        add_action('admin_post_cpms_schedule_save', [self::class, 'saveSchedules']);
        add_action('admin_post_cpms_schedule_delete', [self::class, 'deleteSchedule']);
        add_action('admin_post_cpms_exception_create', [self::class, 'createException']);
        add_action('admin_post_cpms_exception_delete', [self::class, 'deleteException']);
    }

    public static function menu(): void
    {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'پزشکان و برنامه کاری',
            'پزشکان و برنامه کاری',
            RolesAndCapabilities::CONFIG,
            'cpms-clinicians',
            [self::class, 'render']
        );
    }

    // ================= Render =================

    public static function render(): void
    {
        $actorUserId = (int) get_current_user_id();
        if ($actorUserId <= 0 || !current_user_can(RolesAndCapabilities::CONFIG)) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        // Phase 3 Slice 6A: render نیز باید در Clinic-scoped معتبر کار کند؛
        // در غیر این صورت (مثلاً ادمین سراسری بدون عضویت یا چندعضویتی) به‌جای
        // افشای فهرست دیگر Clinicها، پیام دسترسی نشان می‌دهیم.
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; verified against membership + CONFIG
        $clinic_choices      = AdminClinicSelector::choices( (int) get_current_user_id(), RolesAndCapabilities::CONFIG );
        if ( null !== $requested_clinic_id ) {
            // Explicit selector: verified for this actor; never a fallback.
            $scope = AdminClinicSelector::establish( (int) get_current_user_id(), $requested_clinic_id, RolesAndCapabilities::CONFIG );
            if ( null === $scope ) {
                self::render_clinic_selection_shell( $clinic_choices, true );
                return;
            }
        } else {
            // Existing single-membership behavior: the actor's own unique active
            // membership (never the installation's sole/first Clinic). More than
            // one membership fails closed to the explicit selector below.
            $scope = self::tryEstablishAuthorizedScope( (int) get_current_user_id(), RolesAndCapabilities::CONFIG );
        }
        if ($scope === null) {
            if ( [] !== $clinic_choices ) {
                self::render_clinic_selection_shell( $clinic_choices, false );
                return;
            }
            // Fail-closed render (الگوی StaffManagementPage): پوستهٔ مدیریتی بدون
            // هیچ ردیف پزشک/برنامه و بدون فرم mutation. مسیرهای write در
            // admin_post همچنان wp_die(403) سخت می‌گیرند.
            self::renderScopeRequiredShell();
            return;
        }
        App::replaceExplicitScope($scope);
        self::$active_clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.

        $notice       = get_transient( self::NOTICE_KEY );
        $notice_owner = get_transient( self::NOTICE_OWNER_KEY );
        if ( $notice_owner !== false && (int) $notice_owner !== (int) get_current_user_id() ) {
            // Written for another manager: leave it in place and show nothing.
            $notice = false;
        } elseif ( $notice !== false ) {
            delete_transient( self::NOTICE_KEY );
            delete_transient( self::NOTICE_OWNER_KEY );
        }

        $repo      = App::clinicianRepository();
        $clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
        $selected  = self::schedule_target( self::requested_clinician_id(), $scope );
        ?>
<div class="wrap" dir="rtl">
    <h1>پزشکان و برنامه هفتگی</h1>
    <?php if (is_string($notice) && $notice !== '') : ?>
        <div class="notice <?php echo str_starts_with($notice, 'خطا') ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
    <?php endif; ?>
    <p class="description" data-cpms-active-clinic="<?php echo (int) self::$active_clinic_id; ?>">مطب جاری: <strong><?php echo esc_html( self::clinic_label( $clinic_choices, self::$active_clinic_id ) ); ?></strong> — پزشکان، برنامهٔ هفتگی و استثناها فقط برای همین مطب و Locationهای همین مطب نمایش و ذخیره می‌شوند.</p>
        <?php if ( count( $clinic_choices ) > 1 ) : ?>
            <?php AdminClinicSelector::render_selector( 'cpms-clinicians', 'cpms_clinicians_clinic', $clinic_choices, self::$active_clinic_id, 'تغییر مطب' ); ?>
        <?php endif; ?>

    <?php if ($selected === null) : ?>
            <?php self::renderList( $repo, $clinic_id ); ?>
    <?php else : ?>
        <?php self::render_clinician( $repo, $selected, $clinic_id ); ?>
    <?php endif; ?>
</div>
        <?php
    }

    /**
     * Explicit Clinic selection shell: no clinician/schedule row and no mutation
     * form until an authorized Clinic is chosen. Choices are limited to Clinics
     * with an active membership AND scoped CONFIG for the actor.
     *
     * @param list<array{clinic_id:int, clinic_name:string}> $choices
     */
    private static function render_clinic_selection_shell( array $choices, bool $rejected ): void {
        ?>
<div class="wrap" dir="rtl">
    <h1>پزشکان و برنامه هفتگی</h1>
        <?php if ( $rejected ) : ?>
    <div class="notice notice-error" data-cpms-clinic-scope="denied"><p>مطب درخواست‌شده معتبر نیست یا عضویت فعال و مجوز مدیریت پزشکان آن را ندارید؛ هیچ داده‌ای نمایش داده نشد.</p></div>
        <?php else : ?>
    <div class="notice notice-info" data-cpms-clinic-scope="required"><p>بیش از یک عضویت فعال دارید. برای مدیریت پزشکان و برنامهٔ کاری، مطب را صریحاً از مطب‌هایی که مجوز مدیریت آن‌ها را دارید انتخاب کنید؛ هیچ مطب‌ی به‌طور پیش‌فرض حدس زده نمی‌شود.</p></div>
        <?php endif; ?>
        <?php AdminClinicSelector::render_selector( 'cpms-clinicians', 'cpms_clinicians_clinic', $choices, 0, 'مطب' ); ?>
</div>
        <?php
    }

    /**
     * @param list<array{clinic_id:int, clinic_name:string}> $choices
     */
    private static function clinic_label( array $choices, int $clinic_id ): string {
        foreach ( $choices as $choice ) {
            if ( (int) $choice['clinic_id'] === $clinic_id ) {
                return (string) $choice['clinic_name'];
            }
        }

        return 'مطب #' . $clinic_id;
    }

    /**
     * Clinician whose schedule/exceptions may be managed in the verified Clinic:
     * a HOME-Clinic row (any status, unchanged behavior) or an ACTIVE professional
     * participating through an ACTIVE durable membership in that Clinic
     * (MembershipRepository::clinician_participates_in — the ScheduleService
     * rule). Profile writes (save/toggle) stay home-Clinic only.
     *
     * @return array<string, mixed>|null
     */
    private static function schedule_target( int $clinician_id, ClinicScope $scope ): ?array {
        $clinic_id = self::scope_clinic_id( $scope );
        if ( $clinician_id <= 0 || $clinic_id <= 0 ) {
            return null;
        }
        $home = App::clinicianRepository()->findForClinic( $clinician_id, $clinic_id );
        if ( null !== $home ) {
            return $home;
        }
        if ( ! ( new MembershipRepository( App::db() ) )->clinician_participates_in( $clinician_id, $clinic_id ) ) {
            return null;
        }

        return App::clinicianRepository()->find( $clinician_id );
    }

    private static function scope_clinic_id( ClinicScope $scope ): int {
        return (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
    }

    /**
     * @param array<string, mixed> $clinician
     */
    private static function is_home_clinician( array $clinician ): bool {
        return self::$active_clinic_id > 0 && (int) ( $clinician['clinic_id'] ?? 0 ) === self::$active_clinic_id;
    }

    private static function requested_clinician_id(): int {
        if ( ! isset( $_GET['clinician_id'] ) || ! is_scalar( $_GET['clinician_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; row loading is Clinic-scoped
            return 0;
        }

        return absint( wp_unslash( (string) $_GET['clinician_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; row loading is Clinic-scoped
    }

    /**
     * Professionals participating in the selected Clinic (home Clinic elsewhere).
     * Only Clinic-local data is shown; no home-Clinic identity is disclosed.
     */
    private static function render_participants( ClinicianRepository $repo ): void {
        $rows = $repo->list_participating_in_clinic( self::$active_clinic_id );
        if ( [] === $rows ) {
            return;
        }
        ?>
    <h2>پزشکان مشارکت‌کننده (عضو همین مطب)</h2>
    <p class="description">این پزشکان پروفایل حرفه‌ای خود را در مطب خانه دارند و با عضویت فعال در همین مطب مشارکت می‌کنند. برنامهٔ هفتگی و استثناهای آن‌ها در Locationهای همین مطب از این‌جا مدیریت می‌شود؛ پروفایل فقط در مطب خانه ویرایش می‌شود.</p>
    <table class="widefat striped cpms-table-responsive" data-cpms-participants="<?php echo (int) self::$active_clinic_id; ?>" style="max-width:900px">
        <thead><tr><th>نام</th><th>تخصص</th><th>روزهای برنامه در این مطب</th><th>عملیات</th></tr></thead>
        <tbody>
        <?php foreach ( $rows as $row ) : ?>
            <tr>
                <td data-label="نام"><?php echo esc_html( (string) $row['full_name'] ); ?></td>
                <td data-label="تخصص"><?php echo esc_html( (string) ( $row['specialty'] ?? '' ) ); ?></td>
				<td data-label="روزهای برنامه">
					<?php echo esc_html( PersianDigits::format_int( (int) $row['schedule_days'] ) ); ?> روز
				</td>
                <td class="cpms-actions-cell" data-label="عملیات"><a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-clinicians&clinician_id=' . (int) $row['id'] . '&clinic_id=' . self::$active_clinic_id ) ); ?>">مدیریت برنامه در این مطب</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
        <?php
    }

    /**
     * پوستهٔ fail-closed برای persona بدون زمینهٔ Clinic معتبر (ادمینِ نصب بدون
     * عضویت، چندعضویتیِ مبهم، یا بدون مجوز scoped CONFIG) — الگوی یکسان با
     * StaffManagementPage: HTTP 200 اما بدون هیچ داده/فرم Clinic.
     */
    private static function renderScopeRequiredShell(): void
    {
        ?>
<div class="wrap" dir="rtl">
    <h1>پزشکان و برنامه هفتگی</h1>
    <div class="notice notice-error"><p>برای مدیریت پزشکان و برنامه کاری، عضویت فعال و مجوز مبتنی بر مطب در یک مطب لازم است.</p></div>
    <p class="description">مدیر سراسری وردپرس مرجع نصب است، نه مرجع مطب؛ تا زمانی که عضویت فعالِ یک مطب را نداشته باشید، فهرست پزشکان و عملیات برنامه کاری در دسترس نیست.</p>
</div>
        <?php
    }

    private static function renderList(ClinicianRepository $repo, int $clinicId): void
    {
        $rows = $repo->listAll($clinicId);
        $users = self::wp_users( $clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- parameter name predates this change.
        ?>
    <h2 class="title">پزشکان</h2>
    <table class="widefat striped cpms-table-responsive" style="max-width:1000px">
        <thead><tr><th>عکس</th><th>نام</th><th>تخصص</th><th>اتاق</th><th>کاربر متصل</th><th>روزهای برنامه</th><th>وضعیت</th><th></th></tr></thead>
        <tbody>
        <?php if ($rows === []) : ?>
            <tr><td colspan="8">
                <?php echo wp_kses_post( CpmsUi::emptyState( '🩺', 'هنوز پزشکی ثبت نشده', 'برای شروع، اولین پزشک را با فرم پایین اضافه کنید — یا می‌توانید هم‌زمان حساب ورود او را با نقش «پزشک» بسازید.', 'افزودن اولین پزشک', admin_url( 'admin.php?page=cpms-clinicians' ) ) ); ?>
            </td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r) : ?>
            <tr>
                <td data-label="عکس"><?php echo wp_kses_post( self::photo_avatar( (int) self::$active_clinic_id, $r ) ); ?></td>
                <td data-label="نام"><strong><?php echo esc_html((string) $r['full_name']); ?></strong></td>
                <td data-label="تخصص"><?php echo esc_html((string) ($r['specialty'] ?? '')); ?></td>
                <td data-label="اتاق"><?php echo esc_html((string) ($r['room'] ?? '')); ?></td>
                <td data-label="کاربر متصل"><span class="ltr"><?php echo esc_html((string) ($r['wp_user_login'] ?? '—')); ?></span></td>
				<td data-label="روزهای برنامه">
					<?php echo esc_html( PersianDigits::format_int( (int) $r['schedule_days'] ) ); ?> روز
				</td>
                <td data-label="وضعیت"><?php echo (int) $r['is_active'] === 1 ? '<span class="cpms-badge cpms-ok">فعال</span>' : '<span class="cpms-badge cpms-danger">غیرفعال</span>'; ?></td>
                <td class="cpms-actions-cell" data-label="عملیات"><a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-clinicians&clinician_id=' . (int) $r['id'] . '&clinic_id=' . self::$active_clinic_id ) ); ?>">مدیریت برنامه</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <h2 class="title" style="margin-top:20px">افزودن پزشک</h2>
        <?php self::render_participants( $repo ); ?>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="max-width:640px">
        <?php wp_nonce_field('cpms_clinician_save'); ?>
        <input type="hidden" name="action" value="cpms_clinician_save">
        <input type="hidden" name="clinic_id" value="<?php echo (int) self::$active_clinic_id; ?>">
        <table class="form-table" role="presentation">
            <tr><th>نام پزشک *</th><td><input type="text" name="full_name" required class="regular-text"></td></tr>
            <!-- Searchable offline specialty catalogue + validated "Other / سایر";
                the authority is saveClinician() on the server, never this control. -->
            <tr><th>تخصص</th><td><?php SpecialtySelectorField::render( '', 'cpms-clinician-new-spec' ); ?></td></tr>
            <tr><th>اتاق</th><td><input type="text" name="room" class="regular-text"></td></tr>
            <tr><th>عکس پزشک</th><td>
                <input type="file" name="cpms_photo" accept="image/jpeg,image/png,image/webp">
                <p class="description"><?php echo esc_html( self::photo_help_text() ); ?></p>
            </td></tr>
            <tr><th>کاربر وردپرس</th><td>
                <label><input type="checkbox" name="create_account" value="1" id="cpms-create-account"> ایجاد حساب کاربری جدید (نقش: پزشک) — بدون نیاز به صفحهٔ جداگانهٔ «کاربران»</label>
                <div id="cpms-account-fields" style="display:none; margin-top:8px">
                    <p><label>نام کاربری * <input type="text" name="account_username" class="regular-text" autocomplete="off"></label></p>
                    <p><label>ایمیل * <input type="email" name="account_email" class="regular-text" autocomplete="off"></label></p>
                    <p><label>رمز عبور <input type="password" name="account_password" class="regular-text" autocomplete="new-password"></label>
                        <span class="description">خالی بگذارید تا رمز قوی تصادفی ساخته و یک‌بار نمایش داده شود (هرگز plaintext ذخیره نمی‌شود).</span></p>
                </div>
                <select name="wp_user_id">
                    <option value="0">— بدون اتصال —</option>
                    <?php foreach ($users as $u) : ?>
                        <option value="<?php echo (int) $u['id']; ?>"><?php echo esc_html($u['label']); ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="description">یا یک پزشک موجود را انتخاب کنید. فقط اتصال ۱:۱ به «امروز پزشک» و صف خودش دسترسی می‌دهد.</p>
            </td></tr>
            <tr><th>مکان‌ها *</th><td>
                <?php $new_clinician_locations = self::clinic_active_locations( (int) self::$active_clinic_id ); ?>
                <?php if ( $new_clinician_locations === [] ) : ?>
                    <span class="description">این مطب Location فعال ندارد.</span>
                <?php else : ?>
                    <?php foreach ( $new_clinician_locations as $new_location_id => $new_location_name ) : ?>
                        <label style="display:block">
                            <input type="checkbox" name="location_ids[]" value="<?php echo (int) $new_location_id; ?>" <?php checked( count( $new_clinician_locations ) === 1 ); ?>>
                            <?php echo esc_html( $new_location_name ); ?>
                        </label>
                    <?php endforeach; ?>
                    <p class="description">هر پزشک فقط در Locationهای تیک‌خورده برای پذیرش و نوبت‌دهی در دسترس است.</p>
                <?php endif; ?>
            </td></tr>
        </table>
        <p><button type="submit" class="button button-primary">ثبت پزشک</button></p>
    </form>
    <script>
        (function(){
            var c = document.getElementById('cpms-create-account');
            var box = document.getElementById('cpms-account-fields');
            if (!c || !box) { return; }
            c.addEventListener('change', function(){ box.style.display = c.checked ? 'block' : 'none'; });
        })();
    </script>
        <?php
    }

    /**
     * Phase 6 Slice 3: $clinicId فقط از Scope معتبرِ برقرارشدهٔ render می‌آید
     * (هرگز از فرم/URL) — محل‌های انتخاب‌شوندهٔ جدول فقط Locationهای همین
     * Clinic معتبرند و اعتبارسنجی نهایی همچنان سمت سرور (ScheduleService) است.
     *
     * @param array<string, mixed> $clinician
     */
    private static function render_clinician( ClinicianRepository $repo, array $clinician, int $clinic_id ): void {
        $cid = (int) $clinician['id'];
        $scheduleService = App::scheduleService();
        $schedules = $scheduleService->list($cid);
        /*
         * Phase 6 Slice 3: جدول برنامه حالا ماتریس (روز × محل) است — هر ردیف
         * به یک Location مشخصِ همین Clinic گره خورده. Location ردیفِ موجود
         * ناپایدار است (update ردیف را جابه‌جا نمی‌کند) و Location ردیفِ جدید
         * همان ردیفی است که اپراتور پر می‌کند. هر Clinic حداقل یک Location
         * اصلی دارد (Migration 0011)؛ فهرست خالی ⇒ هیچ ردیف قابل ثبت نیست
         * (fail-closed — با قراردادِ جدیدی که Location صریح می‌خواهد سازگار است).
         */
        $locations = App::location_repository()->listForClinic( $clinic_id );
        /*
         * Phase 6 Slice 6: نام Locationها برای نمایش در فهرست استثناها (همهٔ
         * Locationهای همین Clinic معتبر — FK ردیف را تضمین می‌کند) و مجموعهٔ
         * انتخاب‌های معتبرِ فرم استثنا: صریحاً «همهٔ محل‌ها» با مقدار تهی (NULL؛
         * قرارداد Migration 0015) و فقط Locationهای فعالِ همین Clinic. Location
         * غیرفعال یا بیگانه هرگز گزینه نمی‌شود (نوشتنِ آن در Service fail-closed
         * است). این‌ها فقط از Scope مورد اعتماد خوانده می‌شوند، نه از درخواست.
         */
        $locationNames = [];
        $selectableLocations = [];
        foreach ($locations as $loc) {
            $locId = (int) $loc['id'];
            $locationNames[$locId] = (string) $loc['name'];
            if ((int) ($loc['is_active'] ?? 0) === 1) {
                $selectableLocations[$locId] = (string) $loc['name'];
            }
        }
        $byDayLocation = [];
        foreach ($schedules as $s) {
            $byDayLocation[(int) $s['day_of_week']][(int) $s['location_id']][] = $s;
        }

        $users      = self::wp_users( $clinic_id, (int) ( $clinician['wp_user_id'] ?? 0 ) );
        $exceptions = $scheduleService->listExceptions($cid, gmdate('Y-m-d'), gmdate('Y-m-d', strtotime('+120 days')));
        ?>
    <a href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-clinicians&clinic_id=' . self::$active_clinic_id ) ); ?>">← بازگشت به فهرست</a>
    <h1><?php echo esc_html((string) $clinician['full_name']); ?>
        <span class="description"><?php echo esc_html((string) ($clinician['specialty'] ?? '')); ?></span>
    </h1>

        <?php if ( self::is_home_clinician( $clinician ) ) : ?>
    <h2 class="title">پروفایل</h2>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="max-width:720px">
        <?php wp_nonce_field('cpms_clinician_save'); ?>
        <input type="hidden" name="action" value="cpms_clinician_save">
        <input type="hidden" name="clinic_id" value="<?php echo (int) self::$active_clinic_id; ?>">
        <input type="hidden" name="clinician_id" value="<?php echo $cid; ?>">
        <table class="form-table" role="presentation">
            <tr><th>نام پزشک *</th><td><input type="text" name="full_name" required value="<?php echo esc_attr((string) $clinician['full_name']); ?>" class="regular-text"></td></tr>
            <!-- Re-displays exactly what is stored: a canonical label re-selects,
                a user-defined label re-opens "Other / سایر" with its text preserved. -->
            <tr><th>تخصص</th><td><?php SpecialtySelectorField::render( (string) ( $clinician['specialty'] ?? '' ), 'cpms-clinician-edit-spec' ); ?></td></tr>
            <tr><th>اتاق</th><td><input type="text" name="room" value="<?php echo esc_attr((string) ($clinician['room'] ?? '')); ?>" class="regular-text"></td></tr>
            <tr><th>عکس پزشک</th><td>
                <div class="cpms-photo-field">
                    <div class="cpms-photo-field__preview"><?php echo wp_kses_post( self::photo_avatar( $clinic_id, $clinician, 'lg' ) ); ?></div>
                    <div class="cpms-photo-field__controls">
                        <input type="file" name="cpms_photo" id="cpms-photo-input" accept="image/jpeg,image/png,image/webp">
                        <p class="description"><?php echo esc_html( self::photo_help_text() ); ?></p>
                        <?php if ( trim( (string) ( $clinician['photo_key'] ?? '' ) ) !== '' ) : ?>
                            <label><input type="checkbox" name="cpms_photo_remove" value="1"> حذف عکس فعلی</label>
                            <p class="description">با تیک زدن این گزینه و ذخیره، عکس این پزشک برداشته می‌شود و فایلش از پوشهٔ محافظت‌شده حذف می‌گردد.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </td></tr>
            <tr><th>کاربر وردپرس</th><td>
                <select name="wp_user_id">
                    <option value="0">— بدون اتصال —</option>
                    <?php foreach ($users as $u) : ?>
                        <option value="<?php echo (int) $u['id']; ?>" <?php selected((int) ($clinician['wp_user_id'] ?? 0), (int) $u['id']); ?>><?php echo esc_html($u['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </td></tr>
            <tr><th>مکان‌ها *</th><td>
                <?php $linked_locations = App::membership_service()->clinician_location_ids( $cid ); ?>
                <?php if ( $selectableLocations === [] ) : // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing template variable of this screen; renamed only in new code. ?>
                    <span class="description">این مطب Location فعال ندارد.</span>
                <?php else : ?>
                    <?php foreach ( $selectableLocations as $location_id => $location_name ) : // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing template variable of this screen; renamed only in new code. ?>
                        <label style="display:block">
                            <input type="checkbox" name="location_ids[]" value="<?php echo (int) $location_id; ?>" <?php checked( in_array( (int) $location_id, $linked_locations, true ) ); ?>>
                            <?php echo esc_html( $location_name ); ?>
                        </label>
                    <?php endforeach; ?>
                    <p class="description">ذخیرهٔ این فرم مجموعهٔ Locationهای پزشک را با همین تیک‌ها جایگزین می‌کند.</p>
                <?php endif; ?>
            </td></tr>
        </table>
        <p>
            <button type="submit" class="button button-primary">ذخیره پروفایل</button>
            <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cpms_clinician_toggle&clinician_id=' . $cid . '&clinic_id=' . self::$active_clinic_id ), 'cpms_clinician_toggle_' . $cid ) ); ?>"
                data-cpms-confirm="<?php echo (int) $clinician['is_active'] === 1 ? 'غیرفعال‌سازی' : 'فعال‌سازی'; ?> این پزشک؟ تاریخچهٔ او حذف نمی‌شود.">
                <?php echo (int) $clinician['is_active'] === 1 ? '⛔ غیرفعال‌سازی' : '✅ فعال‌سازی'; ?>
            </a>
        </p>
    </form>
        <?php else : ?>
    <div class="notice notice-info inline" data-cpms-participant-clinician="<?php echo (int) $cid; ?>"><p>این پزشک با عضویت فعال در همین مطب مشارکت می‌کند و پروفایل حرفه‌ای‌اش در مطب خانه نگهداری می‌شود. این‌جا فقط برنامهٔ هفتگی و استثناهای او در Locationهای همین مطب مدیریت می‌شود.</p></div>
        <?php endif; ?>

    <h2 class="title">برنامه هفتگی (ساعت‌ها به وقت مطب)</h2>
    <?php if ((int) $clinician['is_active'] === 1) : $impact = App::scheduleService()->impact($cid); ?>
        <div class="notice notice-info inline" style="max-width:1150px">
            <p><strong>تأثیر تغییر برنامه (پیش‌نمایش):</strong>
				<?php
				$empty_fa    = PersianDigits::format_int( (int) $impact['future_empty_slots'] );
				$reserved_fa = PersianDigits::format_int( (int) $impact['future_reserved_slots'] );
				?>
				با ذخیرهٔ هر تغییر،
				<strong><?php echo esc_html( $empty_fa ); ?></strong> اسلات خالی آینده
				حذف و بازتولید می‌شود (بازتولید خودکار)؛ و
				<strong><?php echo esc_html( $reserved_fa ); ?></strong>
                اسلات دارای رزرو/Hold <strong>هرگز حذف نمی‌شوند</strong> (امانت داده حفظ می‌شود).
            </p>
        </div>
    <?php endif; ?>
    <p class="description">پس از ذخیره، Slotهای رزرو خودکار بازتولید می‌شوند (Job slots.generate). برای حذف یک روز از دکمه «حذف» همان ردیف استفاده کنید.</p>
    <?php if ($locations === []) : ?>
        <div class="notice notice-error"><p>این مطب هنوز Location ندارد — تا وقتی Location ثبت شود، برنامه‌ای قابل ثبت نیست (برنامه باید به یک Location صریح گره بخورد).</p></div>
    <?php else : ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('cpms_schedule_save'); ?>
        <input type="hidden" name="action" value="cpms_schedule_save">
        <input type="hidden" name="clinic_id" value="<?php echo (int) self::$active_clinic_id; ?>">
        <input type="hidden" name="clinician_id" value="<?php echo $cid; ?>">
        <table class="widefat striped cpms-table-responsive" style="max-width:1300px">
            <thead><tr><th>روز</th><th>محل</th><th>شروع</th><th>پایان</th><th>وقفه از</th><th>وقفه تا</th><th>مدت نوبت (دقیقه)</th><th>ظرفیت هر Slot</th><th>فعال</th><th></th></tr></thead>
            <tbody>
            <?php foreach (self::DAYS as $day => $dayLabel) : ?>
                <?php foreach ($locations as $loc) : $locId = (int) $loc['id']; $cellRows = $byDayLocation[$day][$locId] ?? []; ?>
                    <?php $cellRows[] = null; ?>
                    <?php foreach ($cellRows as $rowIndex => $s) : $token = $s === null ? 'new-' . $day . '-' . $locId : 'row-' . (int) $s['id']; ?>
                <tr>
                    <td data-label="روز"><strong><?php echo esc_html($dayLabel); ?></strong></td>
                    <td data-label="محل"><?php echo esc_html((string) $loc['name']); ?><?php if ((int) $loc['is_active'] !== 1) : ?><span class="cpms-badge cpms-danger">غیرفعال</span><?php endif; ?><?php if ($s !== null) : ?><span class="description">(ثابت — برای جابه‌جایی، ردیف را حذف و در Location دیگر بسازید)</span><?php else : ?><span class="description">(شیفت جدید)</span><?php endif; ?></td>
                    <td data-label="شروع"><input type="hidden" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][schedule_id]" value="<?php echo $s === null ? '' : (int) $s['id']; ?>"><input type="time" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][start_time]" value="<?php echo esc_attr((string) ($s['start_time'] ?? '09:00')); ?>" required></td>
                    <td data-label="پایان"><input type="time" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][end_time]" value="<?php echo esc_attr((string) ($s['end_time'] ?? '13:00')); ?>" required></td>
                    <td data-label="وقفه از"><input type="time" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][break_start]" value="<?php echo esc_attr((string) ($s['break_start'] ?? '')); ?>"></td>
                    <td data-label="وقفه تا"><input type="time" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][break_end]" value="<?php echo esc_attr((string) ($s['break_end'] ?? '')); ?>"></td>
                    <td data-label="مدت نوبت (دقیقه)"><input type="number" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][appointment_duration_min]" min="5" max="240" value="<?php echo esc_attr((string) ($s['appointment_duration_min'] ?? '20')); ?>" style="width:80px"></td>
                    <td data-label="ظرفیت هر Slot"><input type="number" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][slot_capacity]" min="1" max="50" value="<?php echo esc_attr((string) ($s['slot_capacity'] ?? '1')); ?>" style="width:70px"></td>
                    <td data-label="فعال"><input type="checkbox" name="sched[<?php echo $day; ?>][<?php echo $locId; ?>][<?php echo esc_attr($token); ?>][is_active]" value="1" <?php checked($s === null || !empty($s['is_active'])); ?>></td>
                    <td class="cpms-actions-cell" data-label="عملیات"><button type="submit" name="sched_submit" value="<?php echo $day; ?>:<?php echo $locId; ?>:<?php echo esc_attr($token); ?>" class="button button-small"><?php echo $s === null ? 'افزودن شیفت' : 'ذخیره شیفت'; ?></button><?php if ($s !== null) : ?><button type="button" class="button button-small" data-cpms-schedule-delete="<?php echo (int) $s['id']; ?>" data-cpms-confirm="حذف برنامه این شیفت؟" style="color:#b32d2e">حذف</button><?php endif; ?></td>
                </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </form>
    <?php endif; ?>
    <form id="cpms-sched-del" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('cpms_schedule_delete'); ?>
        <input type="hidden" name="action" value="cpms_schedule_delete">
        <input type="hidden" name="clinic_id" value="<?php echo (int) self::$active_clinic_id; ?>">
        <input type="hidden" name="clinician_id" value="<?php echo $cid; ?>">
        <input type="hidden" name="schedule_id" value="">
    </form>

    <h2 class="title" style="margin-top:18px">استثناها (تعطیلی / مرخصی / بستن / باز کردن)</h2>
    <?php if ($exceptions !== []) : ?>
        <table class="widefat striped" style="max-width:800px">
            <thead><tr><th>تاریخ</th><th>محل</th><th>نوع</th><th>ساعت</th><th>علت</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($exceptions as $e) : ?>
                <?php
                // Phase 6 Slice 6: نمایش Locationِ هر استثنا — «همهٔ محل‌ها» برای
                // NULL (قرارداد 0015) و نام Location برای استثنای گره‌خورده.
                $excLocationId = $e['location_id'] === null ? 0 : (int) $e['location_id'];
                $excLocationName = $excLocationId > 0 ? ($locationNames[$excLocationId] ?? '#' . $excLocationId) : '';
                ?>
                <tr>
					<td>
						<?php echo esc_html( Jalali::format_display_ymd( (string) $e['date'] ) ); ?>
					</td>
                    <td><?php echo $excLocationId > 0 ? esc_html($excLocationName) : esc_html__('همهٔ محل‌ها', 'cpms'); ?></td>
                    <td><?php echo esc_html(self::exceptionTypeLabel((string) $e['type'])); ?></td>
					<td dir="ltr">
						<?php
						$start_fa = PersianDigits::digits( (string) ( $e['start_time'] ?? '—' ) );
						$end_fa   = PersianDigits::digits( (string) ( $e['end_time'] ?? '—' ) );
						echo esc_html( $start_fa . ' تا ' . $end_fa );
						?>
					</td>
                    <td><?php echo esc_html((string) ($e['reason'] ?? '')); ?></td>
                    <td>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-cpms-confirm="حذف این استثنا؟">
                            <?php wp_nonce_field('cpms_exception_delete'); ?>
                            <input type="hidden" name="action" value="cpms_exception_delete">
                            <input type="hidden" name="clinic_id" value="<?php echo (int) self::$active_clinic_id; ?>">
                            <input type="hidden" name="clinician_id" value="<?php echo $cid; ?>">
                            <input type="hidden" name="exception_id" value="<?php echo (int) $e['id']; ?>">
                            <button type="submit" class="button-link" style="color:#b32d2e">حذف</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else : ?>
        <p class="description">استثنایی برای ۱۲۰ روز آینده ثبت نشده است.</p>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:10px">
        <?php wp_nonce_field('cpms_exception_create'); ?>
        <input type="hidden" name="action" value="cpms_exception_create">
        <input type="hidden" name="clinic_id" value="<?php echo (int) self::$active_clinic_id; ?>">
        <input type="hidden" name="clinician_id" value="<?php echo $cid; ?>">
        <label for="cpms-exception-date">تاریخ:</label> <input type="date" id="cpms-exception-date" name="date" required>
        <label>نوع:
            <select name="type">
                <option value="holiday">تعطیل رسمی</option>
                <option value="leave">مرخصی پزشک</option>
                <option value="blocked">بستن ساعت خاص (زیر)</option>
                <option value="open_override">باز کردن استثنایی (زیر)</option>
            </select>
        </label>
        <label>از ساعت: <input type="time" name="start_time"></label>
        <label>تا ساعت: <input type="time" name="end_time"></label>
        <label>علت: <input type="text" name="reason" class="regular-text"></label>
        <label>محل:
            <select name="location_id">
                <option value=""><?php echo esc_html__('همهٔ محل‌ها', 'cpms'); ?></option>
                <?php foreach ($selectableLocations as $selLocId => $selLocName) : ?>
                    <option value="<?php echo esc_attr((string) $selLocId); ?>"><?php echo esc_html($selLocName); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="submit" class="button">افزودن استثنا</button>
    </form>
    <p class="description">برای «تعطیل/مرخصی» ساعت‌ها لازم نیست؛ برای «بستن/باز کردن» بازه ساعت الزامی است.</p>
        <?php
    }

    // ================= Handlers =================

    /**
     * Active Locations of the trusted Clinic, keyed by Location id — the value
     * set the clinician form may post.
     *
     * @return array<int, string>
     */
    private static function clinic_active_locations( int $clinic_id ): array {
        $spots = [];
        foreach ( App::location_repository()->listForClinic( $clinic_id ) as $row ) {
            if ( (int) ( $row['is_active'] ?? 0 ) === 1 ) {
                $spots[ (int) $row['id'] ] = (string) $row['name'];
            }
        }

        return $spots;
    }

    /**
     * Ticked Locations of the submitted form (ids only, de-duplicated).
     *
     * @return list<int>
     */
    private static function submitted_location_ids(): array {
        $raw = $_POST['location_ids'] ?? []; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce + clinic scope verified in authorizeAdminWrite() before this helper runs.
        if ( ! is_array( $raw ) ) {
            return [];
        }
        $ids = [];
        foreach ( $raw as $value ) {
            if ( ! is_scalar( $value ) ) {
                continue;
            }
            $location_id = absint( wp_unslash( (string) $value ) );
            if ( $location_id > 0 && ! in_array( $location_id, $ids, true ) ) {
                $ids[] = $location_id;
            }
        }

        return $ids;
    }

    /**
     * Persist the Location links of one clinician profile.
     *
     * MembershipService::assign_clinician_locations() replaces the set inside its
     * own transaction and re-validates each Location against the clinician's
     * durable Clinic membership. A profile without a linked WordPress account has
     * no membership row, so the repository replace is used there; both paths run
     * inside the caller's transaction.
     *
     * @param list<int> $location_ids
     * @return bool Whether the stored set differs from the submitted one.
     */
    private static function sync_clinician_locations( int $clinician_id, array $location_ids ): bool {
        $memberships = new MembershipRepository( App::db() );
        $current     = $memberships->clinician_location_ids( $clinician_id );
        sort( $current );
        $submitted = $location_ids;
        sort( $submitted );
        if ( $current === $submitted ) {
            return false;
        }

        $wp_user_id = $memberships->clinician_wp_user_id( $clinician_id );
        if ( $wp_user_id !== null && $wp_user_id > 0 && $location_ids !== [] ) {
            App::membership_service()->assign_clinician_locations( $clinician_id, $location_ids, null );

            return true;
        }
        $memberships->replace_clinician_locations( $clinician_id, $location_ids, null );

        return true;
    }

    public static function saveClinician(): void
    {
        $scope = self::authorizeAdminWrite( 'cpms_clinician_save' );

        if ( self::settings_writes_blocked() ) {
            wp_die( esc_html( self::LICENSE_BLOCKED_MESSAGE ), 503 );
        }
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- published scope API.
        $clinic_id = (int) $scope->clinicId;

        $repo = App::clinicianRepository();
        $fields = self::clinicianFields();
        $id = isset($_POST['clinician_id']) ? absint($_POST['clinician_id']) : 0;
        $generated = '';
        /*
         * FIX 2 — the doctor-to-Location link. A clinician profile is only usable
         * for reception and booking at the Locations it is linked to, so the form
         * posts a checklist of the ACTIVE Locations of this Clinic and the server
         * validates it before the first write: an id of another Clinic or of an
         * inactive Location is a rejected request, and a Clinic that has active
         * Locations needs at least one tick.
         */
        $active_locations = self::clinic_active_locations( $clinic_id );
        $location_ids     = self::submitted_location_ids();
        foreach ( $location_ids as $location_id ) {
            if ( ! isset( $active_locations[ $location_id ] ) ) {
                self::backWithError( $id, 'مکان انتخاب‌شده معتبر نیست.' );
            }
        }
        if ( $active_locations !== [] && $location_ids === [] ) {
            self::backWithError( $id, 'حداقل یک مکان برای پزشک انتخاب کنید.' );
        }
        // قاعدهٔ واحدِ نامِ خوانا (همانِ مسیرهای بیمار): دو مسیرِ create/update از
        // همین‌جا رد می‌شوند — نامِ فقط-نامرئی یا بلندتر از سقفِ ستون (VARCHAR 190)
        // بدونِ کوتاه‌سازیِ بی‌صدا برمی‌گردد؛ «خطای» همیشه بدونِ نوشتن است.
        if ( ! VisibleText::has_visible_content( (string) ( $fields['full_name'] ?? '' ) ) ) {
            self::backWithError( $id, 'خطا: نام پزشک نمی‌تواند فقط نویسهٔ نامرئی یا فاصله باشد.' );
        }
        if ( mb_strlen( (string) ( $fields['full_name'] ?? '' ) ) > 190 ) {
            self::backWithError( $id, 'خطا: نام پزشک نمی‌تواند بیش از ۱۹۰ نویسه باشد.' );
        }
        // Descriptor of any WordPress account provisioned inside the boundary;
        // read by the post-rollback catch for targeted cache invalidation.
        $provisioned = null;

        /*
         * D10 — عکسِ پزشک. دو کلید جدا نگه داشته می‌شوند تا مرزِ تراکنش تمیز
         * بماند: فایلِ تازه پیش از نوشتنِ ردیف روی دیسک است (کلید در DB می‌نشیند)
         * و فایلِ قدیمی فقط پس از موفقیتِ همان تراکنش حذف می‌شود. اگر مرز
         * برگردد، فایلِ تازه در catch پاک می‌شود و فایلِ قدیمی دست‌نخورده می‌ماند.
         */
        $photo_new_key      = '';
        $photo_obsolete_key = '';

        // Specialty is resolved server-side from the offline catalogue: a canonical
        // label collapses to the catalogue value, "Other / سایر" persists the validated
        // manual label, and an unusable/ambiguous payload is rejected before any write.
        // JavaScript filtering is never trusted (VARCHAR(190) column stays safe).
        try {
            $fields['specialty'] = MedicalSpecialtyCatalog::resolve_submitted(
                isset( $_POST['specialty'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['specialty'] ) ) : null, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in authorizeAdminWrite()
                null
            );
        } catch ( \InvalidArgumentException $e ) {
            self::backWithError( $id, 'خطا: ' . $e->getMessage() );
        }

        try {
            if ( $id > 0 ) {
                $current = $repo->findForClinic( $id, $clinic_id );
                if ( $current === null ) {
                    self::backWithError( $id, 'خطا: پزشک در این مطب یافت نشد.' );
                }
                // B0-PR2-G7 — a patient/mixed/unknown account is never linked to a
                // clinician profile from the staff screen (neutral message).
                if ( (int) ( $fields['wp_user_id'] ?? 0 ) > 0
                    && PatientAccountPolicy::is_patient_account( (int) $fields['wp_user_id'] ) ) {
                    self::backWithError( $id, 'خطا: تغییر وضعیت پزشک مجاز نیست.' );
                }
                // F2 (access review 011) — a manager account may link a profile to
                // itself only while that profile belongs to no other account and
                // carries no visit: the first link of an unused profile. A profile
                // that already has an account, or a record, keeps its owner, so a
                // manager does not inherit another doctor's notes and files, and an
                // unlink-then-relink is refused on the same condition.
                $link_target = (int) ( $fields['wp_user_id'] ?? 0 );
                // CPMS-20261224-141 — shared link-target guard: own account
                // and an unchanged link pass; another person's administrator
                // account or a user outside this Clinic is refused here
                // (the F2 profile-state rule below keeps its own meaning).
                $link_refusal = ClinicianLinkPolicy::refusal_for( $clinic_id, $link_target, get_current_user_id(), (int) ( $current['wp_user_id'] ?? 0 ) );
                if ( null !== $link_refusal ) {
                    self::backWithError( $id, $link_refusal );
                }
                if ( $link_target > 0 && self::links_manager_account( $clinic_id, $link_target ) ) {
                    $link_owner = (int) ( $current['wp_user_id'] ?? 0 );
                    if ( $link_owner !== $link_target
                        && ( $link_owner > 0 || $repo->has_clinical_records( $id ) ) ) {
                        self::backWithError( $id, 'خطا: این پروفایل پزشک قبلاً به حساب دیگری متصل است.' );
                    }
                }
                $photo = self::prepare_photo( $clinic_id );
                if ( $photo['status'] === 'rejected' ) {
                    self::backWithError( $id, (string) $photo['error'] );
                }
                if ( $photo['status'] === 'stored' ) {
                    $fields['photo_key'] = (string) $photo['key'];
                    $photo_new_key       = (string) $photo['key'];
                    $photo_obsolete_key  = trim( (string) ( $current['photo_key'] ?? '' ) );
                } elseif ( $photo['status'] === 'removed' ) {
                    $fields['photo_key'] = null;
                    $photo_obsolete_key  = trim( (string) ( $current['photo_key'] ?? '' ) );
                }
                // D6 audit atomicity: the profile UPDATE and its mandatory audit
                // share one boundary; a failed audit INSERT rolls the update back
                // (fail closed). A zero-row change keeps the legacy behavior: no
                // audit event and the same operator-facing error.
                $affected_rows = App::db()->transactional(
                    function () use ( $id, $clinic_id, $fields, $repo, $location_ids, $current ): int {
                        $rows          = $repo->updateForClinic( $id, $clinic_id, $fields, true );
                        $links_changed = self::sync_clinician_locations( $id, $location_ids );
                        if ( $rows < 1 && ! $links_changed ) {
                            return 0;
                        }
                        // R1 — a Location-only edit changes rows in the link table, not
                        // in the profile row: `$rows` alone would report the committed
                        // edit as a failure (the operator saw the error notice after the
                        // link set had already been replaced). The boundary reports the
                        // write that happened; 0 stays reserved for "nothing changed".
                        App::audit()->log(
                            'CLINICIAN_UPDATED',
                            [ 'wp_user_id' => get_current_user_id(), 'role' => 'clinic_admin' ],
                            'clinician',
                            $id,
                            null,
                            null,
                            [
                                'fields' => array_keys( $fields ),
                                // F2 — the event keeps both identities of the link, so a
                                // later review can tell whose account the profile pointed
                                // at before the write and whose it points at now.
                                'link'   => [
                                    'old_wp_user_id' => (int) ( $current['wp_user_id'] ?? 0 ),
                                    'new_wp_user_id' => (int) ( $fields['wp_user_id'] ?? 0 ),
                                ],
                            ],
                            [],
                            $clinic_id
                        );

                        return max( $rows, $links_changed ? 1 : 0 );
                    }
                );
                if ( $affected_rows < 1 ) {
                    // Structured signal: the terminating redirect happens in the
                    // outer catch, after the boundary rolls back.
                    self::redirectSignal( $id, 'خطا: به‌روزرسانی پزشک انجام نشد.' );
                }
                if ( $photo_obsolete_key !== '' ) {
                    App::clinician_photo_service()->delete_key( $clinic_id, $photo_obsolete_key );
                }
                self::back( $id, 'پروفایل پزشک ذخیره شد.' );
            }

            if ( trim( (string) ( $fields['full_name'] ?? '' ) ) === '' ) {
                self::backWithError( 0, 'خطا: نام پزشک الزامی است.' );
            }

            // D6 audit atomicity: the (optional) WordPress account, its membership
            // and the clinician row plus the mandatory audit all share one boundary.
            // StaffManagementPage::upsertUser() runs on a nested SAVEPOINT inside it,
            // so a failed CLINICIAN_CREATED audit rolls the freshly created account
            // back too — no orphan account / clinician row can survive without audit.
            // B0-PR2-G7 — same boundary for a CREATE that links an existing account.
            if ( (int) ( $fields['wp_user_id'] ?? 0 ) > 0
                && PatientAccountPolicy::is_patient_account( (int) $fields['wp_user_id'] ) ) {
                self::backWithError( 0, 'خطا: تغییر وضعیت پزشک مجاز نیست.' );
            }

            // CPMS-20261224-141 — shared link-target guard for a posted
            // account id. A provisioned account is created fresh by
            // upsertUser() inside the boundary and reaches the profile
            // only through that path, so the posted-id guard runs when
            // no account is being provisioned.
            if ( empty( $_POST['create_account'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in authorizeAdminWrite().
                $link_refusal = ClinicianLinkPolicy::refusal_for( $clinic_id, (int) ( $fields['wp_user_id'] ?? 0 ), get_current_user_id() );
                if ( null !== $link_refusal ) {
                    self::backWithError( 0, $link_refusal );
                }
            }

            $photo = self::prepare_photo( $clinic_id );
            if ( $photo['status'] === 'rejected' ) {
                self::backWithError( 0, (string) $photo['error'] );
            }
            if ( $photo['status'] === 'stored' ) {
                $fields['photo_key'] = (string) $photo['key'];
                $photo_new_key       = (string) $photo['key'];
            }

            $created         = App::db()->transactional(
                function () use ( $fields, $generated, $clinic_id, $repo, $location_ids, &$provisioned ) {
                    $account_created = self::maybeCreateDoctorAccount( $fields, $generated, $clinic_id );
                    if ( ( $account_created['error'] ?? '' ) !== '' ) {
                        // upsertUser() already rolled its own boundary back;
                        // signal without terminating inside this open closure.
                        self::redirectSignal( 0, 'خطا: ' . $account_created['error'] );
                    }
                    if ( ! empty( $account_created['wp_user_id'] ) ) {
                        $fields['wp_user_id'] = (int) $account_created['wp_user_id'];
                        // Track the provisioned identity so the outer catch can
                        // evict its WP cache keys if THIS boundary rolls back
                        // after the nested SAVEPOINT was released.
                        $provisioned = [
                            'id'    => (int) $account_created['wp_user_id'],
                            'login' => (string) ( $account_created['login'] ?? '' ),
                            'email' => (string) ( $account_created['email'] ?? '' ),
                        ];
                    }

                    if ( $fields['wp_user_id'] !== null && $repo->isUserLinked( (int) $fields['wp_user_id'] ) ) {
                        self::redirectSignal(
                            0,
                            'خطا: این کاربر وردپرس قبلاً به پزشک دیگری متصل است (پیوند باید ۱:۱ باشد).'
                        );
                    }
                    $new_id = $repo->create( $clinic_id, $fields );
                    self::sync_clinician_locations( $new_id, $location_ids );
                    App::audit()->log(
                        'CLINICIAN_CREATED',
                        [ 'wp_user_id' => get_current_user_id(), 'role' => 'clinic_admin' ],
                        'clinician',
                        $new_id,
                        null,
                        null,
                        [ 'full_name' => (string) $fields['full_name'] ],
                        [],
                        $clinic_id
                    );

                    return [ 'new_id' => $new_id, 'account' => $account_created ];
                }
            );
            $new_id          = (int) $created['new_id'];
            $account_created = $created['account'];
            $message         = 'پزشک ثبت شد — حالا برنامه هفتگی او را تنظیم کنید.';
            if ( ( $account_created['generated'] ?? '' ) !== '' ) {
                $message .= ' رمز یک‌بارهٔ حساب: ' . $account_created['generated'];
                $message .= ' (فقط همین حالا نمایش داده می‌شود — آن را به پزشک بدهید.)';
            }
            self::back( $new_id, $message );
        } catch ( ClinicianRedirectException $e ) {
            // A closure refused after the boundary rolled back. If a WordPress
            // account had been provisioned on the released SAVEPOINT, evict its
            // stale cache keys before the terminating redirect (outside the tx).
            if ( $photo_new_key !== '' ) {
                App::clinician_photo_service()->delete_key( $clinic_id, $photo_new_key );
            }
            if ( $provisioned !== null ) {
                UserCacheRollback::invalidate( [ $provisioned ] );
            }
            self::backWithError( $e->clinicianId(), $e->getMessage() );
        } catch ( \RuntimeException $e ) {
            // Any other failure: the boundary already rolled back; same cache
            // hygiene for a provisioned account, then the operator notice.
            if ( $photo_new_key !== '' ) {
                App::clinician_photo_service()->delete_key( $clinic_id, $photo_new_key );
            }
            if ( $provisioned !== null ) {
                UserCacheRollback::invalidate( [ $provisioned ] );
            }
            self::backWithError($id, 'خطا: ' . $e->getMessage());
        }
    }

    public static function toggleClinician(): void
    {
        // Nonce الگو شامل clinician_id است (cpms_clinician_toggle_{id}).
        $cid = isset($_GET['clinician_id']) ? absint($_GET['clinician_id']) : 0;
        $scope = self::authorizeAdminWrite( 'cpms_clinician_toggle_' . $cid );

        if ( self::settings_writes_blocked() ) {
            wp_die( esc_html( self::LICENSE_BLOCKED_MESSAGE ), 503 );
        }
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- published scope API.
        $clinic_id = (int) $scope->clinicId;

        $repo = App::clinicianRepository();
        $current = $repo->findForClinic( $cid, $clinic_id );
        if ( $current === null ) {
            self::backWithError( 0, 'خطا: پزشک در این مطب یافت نشد.' );
        }
        $new_state = (int) $current['is_active'] === 1 ? 0 : 1;
        // B0-PR2-G7 — reactivating a profile linked to a patient/mixed/unknown
        // account would hand that account a clinician identity; deactivation stays
        // allowed (revocation).
        if ( 1 === $new_state && (int) ( $current['wp_user_id'] ?? 0 ) > 0
            && PatientAccountPolicy::is_patient_account( (int) $current['wp_user_id'] ) ) {
            self::backWithError( 0, 'خطا: تغییر وضعیت پزشک مجاز نیست.' );
        }
        // D6 audit atomicity: status write and mandatory audit commit/roll back together.
        // D7: nothing terminating may run inside the closure — a zero-row write
        // raises a structured signal and the redirect happens after rollback.
        try {
            App::db()->transactional(
                function () use ( $repo, $cid, $clinic_id, $current, $new_state ) {
                    $affected_rows = $repo->updateForClinic( $cid, $clinic_id, [ 'is_active' => $new_state ] );
                    if ( $affected_rows < 1 ) {
                        self::redirectSignal( $cid, 'خطا: تغییر وضعیت پزشک انجام نشد.' );
                    }
                    App::audit()->log(
                        'CLINICIAN_STATUS_CHANGED',
                        [ 'wp_user_id' => get_current_user_id(), 'role' => 'clinic_admin' ],
                        'clinician',
                        $cid,
                        null,
                        [ 'is_active' => (int) $current['is_active'] ],
                        [ 'is_active' => $new_state ],
                        [],
                        $clinic_id
                    );
                }
            );
        } catch ( ClinicianRedirectException $e ) {
            // Boundary rolled back; terminate only now, outside the transaction.
            self::backWithError( $e->clinicianId(), $e->getMessage() );
        } catch ( \Throwable $e ) {
            self::backWithError( $cid, 'خطا: ' . $e->getMessage() );
        }
        self::back( $cid, $new_state === 1 ? 'پزشک فعال شد.' : 'پزشک غیرفعال شد (داده‌ها حفظ شد — حذف فیزیکی ممنوع).' );
    }

    /**
     * ذخیره برنامه روز/روزها — فقط ردیفی که دکمه‌اش زده شده اعمال می‌شود.
     */
    public static function saveSchedules(): void
    {
        $scope = self::authorizeAdminWrite('cpms_schedule_save');

        if ( self::settings_writes_blocked() ) {
            wp_die( esc_html( self::LICENSE_BLOCKED_MESSAGE ), 503 );
        }
        $clinicId = (int) $scope->clinicId;
        $userId = (int) get_current_user_id();

        $cid = isset($_POST['clinician_id']) ? absint($_POST['clinician_id']) : 0;
        $repo = App::clinicianRepository();
        if ( null === self::schedule_target( $cid, $scope ) ) {
            self::backWithError( $cid, 'خطا: پزشک در این مطب یافت نشد.' );
        }

        /*
         * Phase 6 Slice 3: مقدار دکمهٔ ارسالِ ردیف «روز:محل» است (مثلاً 3:17) —
         * Location ردیفِ جدید همان ردیفی است که اپراتور پر می‌کند و Location
         * ردیفِ موجود پایدار است (ردیف را جابه‌جا نمی‌کند). هر دو در برابر
         * Clinic معتبرِ Scope در ScheduleService اعتبارسنجی می‌شوند — UI فقط
         * انتخاب می‌دهد و مرز امنیتی نیست.
         */
        $rawSubmit = $_POST['sched_submit'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $submitValue = is_scalar($rawSubmit) ? (string) wp_unslash($rawSubmit) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $all = isset($_POST['sched']) && is_array($_POST['sched']) ? wp_unslash($_POST['sched']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $legacyCellEncoding = false;
        if (preg_match('/^([0-6]):([1-9][0-9]{0,18}):([A-Za-z0-9_-]+)$/', $submitValue, $m) === 1) {
            $day = (int) $m[1];
            $locationId = (int) $m[2];
            $token = $m[3];
            $row = $all[$day][$locationId][$token] ?? null;
        } elseif (preg_match('/^([0-6]):([1-9][0-9]{0,18})$/', $submitValue, $m) === 1) {
            // Compatibility for the pre-identity create payload; it has no row
            // selector and therefore can only take the create path.
            $day = (int) $m[1];
            $locationId = (int) $m[2];
            $token = '';
            $row = $all[$day][$locationId] ?? null;
            $legacyCellEncoding = true;
        } else {
            $row = null;
            $day = 0;
            $locationId = 0;
            $token = '';
        }
        if (!is_array($row)) {
            self::backWithError($cid, 'خطا: ردیف برنامه ناقص است.');
        }
        $submittedId = $legacyCellEncoding ? 0 : absint($row['schedule_id'] ?? 0);

        $fields = [
            'clinician_id' => $cid,
            'day_of_week' => $day,
            'location_id' => $locationId,
            'start_time' => (string) ($row['start_time'] ?? ''),
            'end_time' => (string) ($row['end_time'] ?? ''),
            'appointment_duration_min' => max(5, min(240, (int) ($row['appointment_duration_min'] ?? 20))),
            'slot_capacity' => max(1, min(50, (int) ($row['slot_capacity'] ?? 1))),
            'is_active' => !empty($row['is_active']),
        ];
        foreach (['break_start', 'break_end'] as $k) {
            $v = trim((string) ($row[$k] ?? ''));
            if ($v !== '') {
                $fields[$k] = $v;
            }
        }

        try {
            App::replaceExplicitScope($scope);

            $impact = App::scheduleService()->impact($cid);
            $impactNote = sprintf(
                ' — بازتولید %d اسلات خالی آینده؛ %d اسلات رزرو/Hold حفظ شد.',
                (int) $impact['future_empty_slots'],
                (int) $impact['future_reserved_slots']
            );

            /*
             * Phase 6 Slice 3: جست‌وجوی ردیف موجود دقیقاً در محدودهٔ
             * (Clinic معتبر + Location + پزشک + روز) است — همان دامنهٔ قرارداد
             * یکتایی (0014). Location از همان ردیف فرم می‌آید (پایدار) و Clinic
             * از Scope معتبرِ handler؛ هیچ‌کدام از payload آزاد نیست.
             * update() عمداً Location را تغییر نمی‌دهد (ردیف جابه‌جا نمی‌شود).
             */
            $service = App::scheduleService();
            $existing = null;
            if ($submittedId > 0) {
                // The form id is only a selector. The trusted Clinic, clinician, day,
                // and Location predicates are authoritative and must all match.
                $existing = App::db()->fetchRow(
                    'SELECT s.id FROM ' . App::db()->table('cpms_schedule') . ' s '
                    . 'WHERE s.id = %d AND s.clinician_id = %d AND s.clinic_id = %d '
                    . 'AND s.day_of_week = %d AND s.location_id = %d LIMIT 1',
                    [$submittedId, $cid, $clinicId, $day, $locationId]
                );
                if ($existing === null) {
                    self::backWithError( $cid, 'خطا: ردیف برنامه در این مطب و سلول انتخاب‌شده یافت نشد.' );
                }
            }
            if ($existing !== null) {
                $service->update($userId, (int) $existing['id'], $fields);
                self::back($cid, 'برنامه روز ذخیره شد — Slotها بازتولید می‌شوند.' . $impactNote);
            }
            $service->create($userId, $fields);
            self::back($cid, 'روز به برنامه اضافه شد — Slotها بازتولید می‌شوند.' . $impactNote);
        } catch (BookingException $e) {
            self::backWithError($cid, 'خطا: ' . $e->getMessage());
        } finally {
            App::resetScope();
        }
    }

    public static function deleteSchedule(): void
    {
        $scope = self::authorizeAdminWrite('cpms_schedule_delete');

        if ( self::settings_writes_blocked() ) {
            wp_die( esc_html( self::LICENSE_BLOCKED_MESSAGE ), 503 );
        }
        $clinicId = (int) $scope->clinicId;

        $cid = isset($_POST['clinician_id']) ? absint($_POST['clinician_id']) : 0;
        $id = isset($_POST['schedule_id']) ? absint($_POST['schedule_id']) : 0;

        $repo = App::clinicianRepository();
        if ( null === self::schedule_target( $cid, $scope ) ) {
            self::backWithError( $cid, 'خطا: پزشک در این مطب یافت نشد.' );
        }
        // اطمینان: schedule هم متعلق به همان Clinic باشد.
        // The row's own Clinic and clinician are authoritative (a participant's
        // rows belong to the participating Clinic, not to the home Clinic).
        $schedRow = App::db()->fetchRow(
            'SELECT s.id FROM ' . App::db()->table('cpms_schedule') . ' s '
            . ' WHERE s.id = %d AND s.clinic_id = %d AND s.clinician_id = %d LIMIT 1',
            [ $id, self::scope_clinic_id( $scope ), $cid ]
        );
        if ($schedRow === null) {
            self::backWithError( $cid, 'خطا: برنامه روز در این مطب یافت نشد.' );
        }

        try {
            App::replaceExplicitScope($scope);
            App::scheduleService()->delete((int) get_current_user_id(), $id);
            self::back($cid, 'برنامه روز حذف شد.');
        } catch (BookingException $e) {
            self::backWithError($cid, 'خطا: ' . $e->getMessage());
        } finally {
            App::resetScope();
        }
    }

    public static function createException(): void
    {
        $scope = self::authorizeAdminWrite('cpms_exception_create');

        if ( self::settings_writes_blocked() ) {
            wp_die( esc_html( self::LICENSE_BLOCKED_MESSAGE ), 503 );
        }
        $clinicId = (int) $scope->clinicId;

        $cid = isset($_POST['clinician_id']) ? absint($_POST['clinician_id']) : 0;
        $date = (string) ($_POST['date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            self::backWithError($cid, 'خطا: تاریخ نامعتبر است.');
        }
        $type = (string) ($_POST['type'] ?? '');
        if (!in_array($type, ['holiday', 'leave', 'blocked', 'open_override'], true)) {
            self::backWithError($cid, 'خطا: نوع استثنا نامعتبر است.');
        }
        if ( null === self::schedule_target( $cid, $scope ) ) {
            self::backWithError( $cid, 'خطا: پزشک در این مطب یافت نشد.' );
        }

        $fields = ['clinician_id' => $cid, 'date' => $date, 'type' => $type];
        foreach (['start_time', 'end_time', 'reason'] as $k) {
            $v = sanitize_text_field((string) ($_POST[$k] ?? ''));
            if ($v !== '') {
                $fields[$k] = $v;
            }
        }
        /*
         * Phase 6 Slice 6: دامنهٔ مکانیِ اختیاری — مقدار تهی/غایب یعنی «همهٔ
         * محل‌ها» (NULL؛ قرارداد 0015). اعتبارسنجیِ واقعی/فعال/مالکیت Clinic و
         * پاریتِ not-found در Service انجام می‌شود؛ اینجا فقط مقدار خامِ selector
         * منتقل می‌شود تا هیچ تغییر شکلیِ بی‌جای شناسه رخ ندهد.
         */
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce در authorizeAdminWrite تأیید شده است
        $rawLocationId = $_POST['location_id'] ?? '';
        $rawLocationId = is_scalar($rawLocationId) ? (string) wp_unslash($rawLocationId) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ($rawLocationId !== '') {
            $fields['location_id'] = absint($rawLocationId);
        }

        try {
            App::replaceExplicitScope($scope);
            App::scheduleService()->createException((int) get_current_user_id(), $fields);
            self::back($cid, 'استثنا ثبت شد.');
        } catch (BookingException $e) {
            self::backWithError($cid, 'خطا: ' . $e->getMessage());
        } finally {
            App::resetScope();
        }
    }

    public static function deleteException(): void
    {
        $scope = self::authorizeAdminWrite('cpms_exception_delete');

        if ( self::settings_writes_blocked() ) {
            wp_die( esc_html( self::LICENSE_BLOCKED_MESSAGE ), 503 );
        }
        $clinicId = (int) $scope->clinicId;

        $cid = isset($_POST['clinician_id']) ? absint($_POST['clinician_id']) : 0;
        $id = isset($_POST['exception_id']) ? absint($_POST['exception_id']) : 0;
        if ( null === self::schedule_target( $cid, $scope ) ) {
            self::backWithError( $cid, 'خطا: پزشک در این مطب یافت نشد.' );
        }
        $excRow = App::db()->fetchRow(
            'SELECT e.id FROM ' . App::db()->table('cpms_schedule_exceptions') . ' e '
            . ' WHERE e.id = %d AND e.clinic_id = %d AND e.clinician_id = %d LIMIT 1',
            [ $id, self::scope_clinic_id( $scope ), $cid ]
        );
        if ($excRow === null) {
            self::backWithError( $cid, 'خطا: استثنا در این مطب یافت نشد.' );
        }

        try {
            App::replaceExplicitScope($scope);
            App::scheduleService()->deleteException((int) get_current_user_id(), $id);
            self::back($cid, 'استثنا حذف شد.');
        } catch (BookingException $e) {
            self::backWithError($cid, 'خطا: ' . $e->getMessage());
        } finally {
            App::resetScope();
        }
    }

    // ================= Helpers =================

    private static function guard(string $nonceAction): void
    {
        if (!is_user_logged_in()) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }
        // cap سراسری به‌عنوان لایهٔ اول؛ لایهٔ دوم (scoped) در authorizeAdminWrite.
        if (!current_user_can(RolesAndCapabilities::CONFIG)) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }
        check_admin_referer($nonceAction);
    }

    /**
     * برقراری Clinic مورد اعتماد برای handlerهای نوشتن.
     *
     *  - nonce/global cap از طریق guard()
     *  - TrustedClinicEstablisher با clinicId=null یعنی «عضویت فعال یکتا»
     *  - AuthorizationService::authorize(actor, clinicId, CONFIG)
     *
     * هیچ clinic_id از POST/GET پذیرفته نمی‌شود. چندعضویتی ⇒ fail-closed.
     */
    private const LICENSE_BLOCKED_MESSAGE = 'مجوز سامانه اجازهٔ این تغییر را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.';

    /** Three-stage license (design §7.3 staff/settings row, final 2026-11-17). */
    private static function settings_writes_blocked(): bool {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
        if ( $decision->allowed ) {
            return false;
        }
        \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );

        return true;
    }

    private static function authorizeAdminWrite(string $nonceAction): ClinicScope
    {
        self::guard($nonceAction);
        $actorUserId = (int) get_current_user_id();
        self::$redirect_clinic_id = 0;
        // Explicit Clinic selector (forms post it; the toggle link carries it in
        // the query string). Re-verified here: active membership + CONFIG.
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard()
        if ( null === $requested_clinic_id ) {
            $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified in guard()
        }
        if ( null !== $requested_clinic_id ) {
            $explicit_scope = AdminClinicSelector::establish( (int) get_current_user_id(), $requested_clinic_id, RolesAndCapabilities::CONFIG );
            if ( null === $explicit_scope ) {
                self::backWithError( 0, 'خطا: مطب انتخاب‌شده معتبر نیست یا عضویت فعال و مجوز مدیریت پزشکان آن را ندارید؛ هیچ تغییری ذخیره نشد.' );
            }
            self::$redirect_clinic_id = (int) $explicit_scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.

            return $explicit_scope;
        }
        try {
            $establisher = new TrustedClinicEstablisher(App::db(), new MembershipRepository(App::db()));
            $scope = $establisher->establish($actorUserId, null);
        } catch (ScopeRequiredException $e) {
            unset($e);
            self::backWithError(0, 'خطا: عملیات نیازمند عضویت فعال در دقیقاً یک کلینیک است.');
        }
        try {
            App::authorization_service()->authorize($actorUserId, (int) $scope->clinicId, RolesAndCapabilities::CONFIG);
        } catch (AuthorizationException $e) {
            unset($e);
            self::backWithError( 0, 'خطا: دسترسی لازم برای ویرایش پزشکان در این مطب را ندارید.' );
        }

        return $scope;
    }

    /**
     * آیا کاربر جاری می‌تواند صفحهٔ Clinic-scoped پزشکان را ببیند؟
     *
     * این فقط برای پنهان/نمایش‌دادن لینک‌های راهنماست؛ خود مقصد render و
     * همهٔ عملیات همچنان مجوز و عضویت را دوباره بررسی می‌کنند.
     */
    public static function can_current_user_access_page(): bool {
        $actor_user_id = (int) get_current_user_id();
        if ( $actor_user_id <= 0 || ! current_user_can( RolesAndCapabilities::CONFIG ) ) {
            return false;
        }

        try {
            // Read-only selector, revalidated against membership and CONFIG below.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET );
            if ( null !== $requested_clinic_id ) {
                // Match render()'s explicit-selector contract: a multi-Clinic
                // actor need not have one unique implicit membership when the
                // requested Clinic is explicitly authorized. Do not mutate the
                // existing scope, and fail closed unless it already matches.
                $selected_scope = AdminClinicSelector::establish(
                    $actor_user_id,
                    $requested_clinic_id,
                    RolesAndCapabilities::CONFIG
                );
                if ( null === $selected_scope ) {
                    return false;
                }
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope exposes the published domain property.
                $selected_clinic_id = (int) $selected_scope->clinicId;
                // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope exposes the published domain property.
                $bound_clinic_id = (int) App::scope()->clinicId;

                return $bound_clinic_id === $selected_clinic_id
                    && App::settings()->clinicId() === $selected_clinic_id;
            }

            return self::tryEstablishAuthorizedScope( $actor_user_id, RolesAndCapabilities::CONFIG ) !== null;
        } catch ( \Throwable ) {
            return false;
        }
    }

    /**
     * نسخهٔ بدون خروج برای render (برمی‌گرداند null به‌جای back/wp_die).
     */
    private static function tryEstablishAuthorizedScope(int $actorUserId, string $permission): ?ClinicScope
    {
        if ($actorUserId <= 0) {
            return null;
        }
        try {
            $establisher = new TrustedClinicEstablisher(App::db(), new MembershipRepository(App::db()));
            $scope = $establisher->establish($actorUserId, null);
            App::authorization_service()->authorize($actorUserId, (int) $scope->clinicId, $permission);

            return $scope;
        } catch (ScopeRequiredException|AuthorizationException) {
            return null;
        }
    }

    /**
     * متنِ راهنمای محدودیت‌های عکس — یک منبع برای هر دو فرم (ایجاد و ویرایش).
     */
    private static function photo_help_text(): string {
        return 'فقط JPEG، PNG یا WebP — حجم حداکثر ۲ مگابایت و ابعاد بین ۱۰۰ تا ۴۰۰۰ پیکسل. '
            . 'نوع فایل از محتوای آن تشخیص داده می‌شود، نه از پسوند یا نوع اعلام‌شدهٔ مرورگر.';
    }

    /**
     * نشانِ عکسِ پزشک: عکسِ گرد یا دایرهٔ حرفِ اول.
     *
     * عکس از مسیرِ عمومیِ فقط-خواندنی می‌آید (same-origin، بدونِ توکن). آن مسیر
     * برای پزشکِ غیرفعال ۴۰۴ می‌دهد، پس برای پزشکِ غیرفعال همان دایرهٔ حرف
     * نمایش داده می‌شود و تصویرِ شکسته ساخته نمی‌شود؛ خودِ عکس ذخیره‌شده باقی
     * می‌ماند و با فعال‌سازی دوباره دیده می‌شود.
     *
     * @param array<string, mixed> $clinician ردیفِ پزشک (id, full_name, photo_key, is_active)
     */
    private static function photo_avatar( int $clinic_id, array $clinician, string $size = 'sm' ): string {
        $id      = (int) ( $clinician['id'] ?? 0 );
        $name    = (string) ( $clinician['full_name'] ?? '' );
        $has_key = trim( (string) ( $clinician['photo_key'] ?? '' ) ) !== '';
        $active  = (int) ( $clinician['is_active'] ?? 0 ) === 1;
        $class   = 'cpms-photo cpms-photo--' . ( $size === 'lg' ? 'lg' : 'sm' );

        if ( $has_key && $active && $id > 0 && $clinic_id > 0 ) {
            $px = $size === 'lg' ? 96 : 40;

            return sprintf(
                '<span class="%1$s"><img class="cpms-photo__img" src="%2$s" alt="%3$s" width="%4$d" height="%4$d" loading="lazy" decoding="async"></span>',
                esc_attr( $class ),
                esc_url( ClinicianPhotoService::photo_url( $clinic_id, $id ) ),
                esc_attr( 'عکس ' . $name ),
                $px
            );
        }

        return sprintf(
            '<span class="%1$s cpms-photo--letter" aria-hidden="true">%2$s</span>',
            esc_attr( $class ),
            esc_html( ClinicianPhotoService::initial( $name ) )
        );
    }

    /**
     * قصدِ عکس از فرمِ ارسال‌شده: نگه‌داشتن، جایگزینی یا برداشتن.
     *
     * تنها مسیرِ نوشتن روی دیسک همین‌جاست و پیش از هر نوشتنِ ردیف اجرا می‌شود؛
     * اعتبارسنجیِ محتوا در `ClinicianPhotoService` است (غیرفعال بودنِ فایل = پیامِ
     * فارسی و بدونِ هیچ نوشتنی).
     *
     * @return array{status: string, key: string, error: string} status: keep|stored|removed|rejected
     */
    /**
     * F2 (access review 011) — the manager test used by the edit path: an ACTIVE
     * cpms_manager membership in this Clinic. Such an account also holds the
     * doctor preset once a profile is linked to it, which is why the link is the
     * guarded step.
     */
    private static function links_manager_account( int $clinic_id, int $wp_user_id ): bool {
        if ( $clinic_id <= 0 || $wp_user_id <= 0 ) {
            return false;
        }

        $membership = App::membership_service()->active_membership_for( $clinic_id, $wp_user_id );

        return null !== $membership
            && RolesAndCapabilities::ROLE_MANAGER === (string) ( $membership['role_key'] ?? '' );
    }

    private static function prepare_photo( int $clinic_id ): array {
        // nonce در authorizeAdminWrite() پیش از این متد بررسی شده است.
        $remove = ! empty( $_POST['cpms_photo_remove'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in authorizeAdminWrite().
        $file   = $_FILES['cpms_photo'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in authorizeAdminWrite().

        if ( ! is_array( $file ) ) {
            return [ 'status' => $remove ? 'removed' : 'keep', 'key' => '', 'error' => '' ];
        }

        $result = App::clinician_photo_service()->store_upload( $clinic_id, $file );
        if ( $result['status'] === 'rejected' ) {
            return [ 'status' => 'rejected', 'key' => '', 'error' => 'خطا: ' . (string) $result['error'] ];
        }
        if ( $result['status'] === 'stored' ) {
            return [ 'status' => 'stored', 'key' => (string) $result['key'], 'error' => '' ];
        }

        return [ 'status' => $remove ? 'removed' : 'keep', 'key' => '', 'error' => '' ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function clinicianFields(): array
    {
        $fields = [
            'full_name' => sanitize_text_field((string) ($_POST['full_name'] ?? '')),
            'specialty' => sanitize_text_field((string) ($_POST['specialty'] ?? '')),
            'room' => sanitize_text_field((string) ($_POST['room'] ?? '')),
        ];
        $wpUserId = (int) ($_POST['wp_user_id'] ?? 0);
        $fields['wp_user_id'] = $wpUserId > 0 ? $wpUserId : null;
        if ($fields['specialty'] === '') {
            $fields['specialty'] = null;
        }
        if ($fields['room'] === '') {
            $fields['room'] = null;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{error?: string, wp_user_id?: int, generated?: string}
     */
    private static function maybeCreateDoctorAccount(array &$fields, string &$generated, int $clinicId): array
    {
        if (empty($_POST['create_account'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return [];
        }
        $in = [
            'mode' => 'create',
            'clinic_id' => $clinicId,
            'username' => isset($_POST['account_username']) ? sanitize_user(wp_unslash($_POST['account_username']), true) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'display_name' => (string) ($fields['full_name'] ?? ''),
            'email' => isset($_POST['account_email']) ? sanitize_email(wp_unslash($_POST['account_email'])) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'role' => RolesAndCapabilities::ROLE_DOCTOR,
            'password' => (string) wp_unslash($_POST['account_password'] ?? ''), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        ];
        $result = StaffManagementPage::upsertUser($in, (int) get_current_user_id());
        if (($result['error'] ?? '') !== '') {
            return ['error' => $result['error']];
        }
        $generated = (string) ($result['generated'] ?? '');

        // Include the exact login/email so a post-rollback cache invalidation
        // can evict the userlogins/useremail keys, not just the id groups.
        return [
            'wp_user_id' => (int) ( $result['user_id'] ?? 0 ),
            'generated'  => $generated,
            'login'      => (string) $in['username'],
            'email'      => (string) $in['email'],
        ];
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    private static function wp_users( int $clinic_id, int $current_owner_wp_user_id = 0 ): array
    {
        $out = [];
        $eligible_ids = ClinicianLinkPolicy::eligible_user_ids( $clinic_id, get_current_user_id(), $current_owner_wp_user_id );
        if ( $eligible_ids === [] ) {
            return $out;
        }
        $users = get_users( [ 'include' => $eligible_ids, 'number' => 500, 'orderby' => 'display_name' ] );
        foreach ($users as $u) {
            $label = ( $u->display_name !== '' ? $u->display_name : $u->user_login ) . ' (' . $u->user_login . ')';
            $out[] = ['id' => (int) $u->ID, 'label' => $label];
        }

        return $out;
    }

    private static function exceptionTypeLabel(string $type): string
    {
        return match ($type) {
            'holiday' => 'تعطیل رسمی',
            'leave' => 'مرخصی پزشک',
            'blocked' => 'بستن ساعت',
            'open_override' => 'باز کردن استثنایی',
            default => $type,
        };
    }

    private static function back(int $clinicianId, string $message): never
    {
        self::redirect($clinicianId, $message);
    }

    private static function backWithError(int $clinicianId, string $message): never
    {
        self::redirect($clinicianId, $message);
    }

    private static function redirect(int $clinicianId, string $message): never
    {
        set_transient( self::NOTICE_KEY, $message, 90 );
        set_transient( self::NOTICE_OWNER_KEY, (int) get_current_user_id(), 90 );
        $url = admin_url('admin.php?page=cpms-clinicians');
        if ($clinicianId > 0) {
            $url .= '&clinician_id=' . $clinicianId;
        }
        if ( self::$redirect_clinic_id > 0 ) {
            $url .= '&clinic_id=' . self::$redirect_clinic_id;
        }
        wp_safe_redirect($url);
        exit;
    }

    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.Classes.OpeningBraceSameLine.BraceOnNewLine,Generic.Files.OneObjectStructurePerFile.MultipleFound -- established PSR-style in this file: the structured redirect signal and its co-located exception reuse camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    /**
     * Non-terminating redirect signal safe to raise inside a transaction
     * closure: it carries the operator notice across the boundary instead of
     * executing wp_safe_redirect()/exit while the transaction is open.
     */
    private static function redirectSignal( int $clinicianId, string $message ): never
    {
        throw new ClinicianRedirectException( $clinicianId, $message );
    }
}

/**
 * Structured operator redirect produced inside a transaction closure. The
 * handler catches it only AFTER CpmsDb has completed the rollback, then
 * performs the terminating wp_safe_redirect()/exit outside the boundary.
 */
final class ClinicianRedirectException extends \RuntimeException
{
    public function __construct(
        private readonly int $clinicianId,
        string $message
    ) {
        parent::__construct( $message );
    }

    public function clinicianId(): int
    {
        return $this->clinicianId;
    }
}
// phpcs:enable
