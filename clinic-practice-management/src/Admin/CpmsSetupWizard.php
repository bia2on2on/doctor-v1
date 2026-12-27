<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

// CPMS-20261224-059 (box D)
use ClinicCore\Admin\RefusalNotice;

use ClinicCore\Application\Clinic\ClinicProfileException;
use ClinicCore\Application\Location\LocationException;
use ClinicCore\Application\Onboarding\FacilitySetupService;
use ClinicCore\Application\Onboarding\FacilityTypeCatalog;
use ClinicCore\Application\Patients\PatientAccountPolicy;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Clinical\MedicalSpecialtyCatalog;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Domain\Geography\IranProvinceCityCatalog;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\UserCacheRollback;
use ClinicCore\Settings\Settings;

/**
 * «راه‌اندازی گام‌به‌گام» (Setup Wizard) — خود-سرویس و قابلیت ادامه.
 *
 * طراحی این صفحه (Chunk B) دقیقاً برای «مدیر غیرفنی» است: بدون SQL / phpMyAdmin /
 * REST / CLI — نصب → «راه‌اندازی» → پیکربندی کلینیک → کاربران و نقش‌ها →
 * پزشکان → برنامه کاری → SMS (اختیاری) → بکاپ → Health → شروع عملیات.
 *
 * قواعد سخت‌گیرانه (هم‌راستا با مشخصات فاز و سابقه security):
 *  - هیچ منطق business جدیدی ساخته نمی‌شود؛ فقط Orchestration + Persist روی
 *    Settings موجود + ارجاع به صفحات از قبل موجود (پزشک/برنامه، نقش‌ها، SMS،
 *    بکاپ، Health) — بدون duplicate logic.
 *  - هر گام به‌صورت Atomic + resumable ذخیره می‌شود؛ «مرحلهٔ جاری» در
 *    `setup.current_step` ثبت می‌شود تا محو نشود.
 *  - اعتبارسنجی: Nonce (CSRF) + Capability + Sanitize + bounded → سرور.
 *  - هیچ دادهٔ PHI اینجا نمایش داده نمی‌شود (ADR-0002).
 *  - گام پایانی فقط وقتی «READY FOR CLINIC OPERATION» می‌شود که پیش‌نیازهای
 *    الزامی برآورده شده باشند؛ در غیر این صورت راهنما می‌دهد (نه خطای خام).
 *
 * Phase4 — Clinic Profile Canonicalization:
 *  - منبع canonical برای name/address/phone: cpms_clinics
 *  - setup.clinic.* دیگر second writable canonical نیست (تاریخی حذف نمی‌شود)
 *  - save_clinic از مسیر canonical یکسان با سرویس ClinicProfileService استفاده می‌کند
 *  - timezone از این گام حذف شد — حقیقت عملیاتی از Location است، بدون sync
 */
final class CpmsSetupWizard
{
    public const PAGE_SLUG = 'cpms-wizard';

    /** کلید مقصد نهایی (همان کلید مورداستفادهٔ داشبورد/اکشن‌لینک/onboarding). */
    public const COMPLETE_KEY = 'setup.completed';

    private const NOTICE_KEY = 'cpms_wizard_notice';

    /**
     * The one-time password of an account created from the wizard is kept for
     * the acting manager alone: a site-wide notice would hand the plain
     * password to whoever opens the page first.
     */
    private const PASSWORD_NOTICE_PREFIX = 'cpms_wizard_password_';

    /** Owner of the wizard notice, so a notice written for one manager is not shown to another. */
    private const NOTICE_OWNER_KEY = 'cpms_wizard_notice_for';

    /** Days of the Persian week, 0 = Saturday (the value the schedule service stores). */
    private const WEEK_DAYS = [ 0 => 'شنبه', 1 => 'یکشنبه', 2 => 'دوشنبه', 3 => 'سه‌شنبه', 4 => 'چهارشنبه', 5 => 'پنجشنبه', 6 => 'جمعه' ];

    /**
     * @return list<array{id:string,title:string,icon:string,required:bool}>
     */
    public static function steps(): array
    {
        return [
            ['id' => 'facility', 'title' => 'نوع مرکز', 'icon' => 'dashicons-building', 'required' => true],
            ['id' => 'welcome', 'title' => 'خوش‌آمدید', 'icon' => 'dashicons-heart', 'required' => true],
            ['id' => 'clinic', 'title' => 'اطلاعات کلینیک', 'icon' => 'dashicons-building', 'required' => true],
            ['id' => 'booking', 'title' => 'تنظیم رزرو نوبت', 'icon' => 'dashicons-calendar-alt', 'required' => true],
            ['id' => 'users', 'title' => 'کاربران و نقش‌ها', 'icon' => 'dashicons-admin-users', 'required' => true],
            ['id' => 'doctors', 'title' => 'پزشکان', 'icon' => 'dashicons-stethoscope', 'required' => true],
            ['id' => 'schedules', 'title' => 'برنامه کاری', 'icon' => 'dashicons-backup', 'required' => true],
            ['id' => 'locations', 'title' => 'مکان‌ها', 'icon' => 'dashicons-location', 'required' => true],
            ['id' => 'sms', 'title' => 'پیامک (اختیاری)', 'icon' => 'dashicons-email-alt', 'required' => false],
            ['id' => 'backup', 'title' => 'پشتیبان‌گیری', 'icon' => 'dashicons-cloud-saved', 'required' => false],
            ['id' => 'license', 'title' => 'مجوز', 'icon' => 'dashicons-yes-alt', 'required' => false],
            ['id' => 'health', 'title' => 'سلامت سیستم', 'icon' => 'dashicons-health', 'required' => true],
            ['id' => 'review', 'title' => 'بازبینی', 'icon' => 'dashicons-visibility', 'required' => true],
            ['id' => 'finish', 'title' => 'شروع عملیات', 'icon' => 'dashicons-universal-access-alt', 'required' => true],
        ];
    }

    /**
     * ADR-0032 — the two steps that exist ONLY inside the medical-building flow of
     * this wizard. They are deliberately NOT part of steps(): an install running a
     * مطب or a درمانگاه must keep exactly the step registry it had before, so
     * active_steps() adds these two only when FacilityTypeCatalog::flow_step_ids()
     * asks for them (the medical_building flow).
     *
     * @return list<array{id:string,title:string,icon:string,required:bool}>
     */
    public static function building_steps(): array {
        return [
            ['id' => 'building', 'title' => 'ساختمان پزشکان', 'icon' => 'dashicons-admin-multisite', 'required' => true],
            ['id' => 'practices', 'title' => 'مطب‌ها', 'icon' => 'dashicons-groups', 'required' => true],
        ];
    }

    /**
     * The step ids this wizard can handle: the legacy registry plus the two
     * medical-building steps. Used where a step id is validated or looked up;
     * steps() itself stays the untouched legacy registry.
     *
     * @return list<array{id:string,title:string,icon:string,required:bool}>
     */
    private static function step_registry(): array {
        return array_merge( self::steps(), self::building_steps() );
    }

    /**
     * Clinic bound by bind_requested_clinic() for this request (0 = none). It is
     * honored only while the live ScopeContext still holds that same Clinic, so a
     * stale value can never widen has_clinic_local_config().
     */
    private static int $explicit_clinic_id = 0;

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_cpms_wizard_save', [self::class, 'save']);
        add_action('admin_post_cpms_wizard_restart', [self::class, 'restart']);
        add_action( 'admin_post_cpms_wizard_facility', [self::class, 'save_facility_selection'] );
    }

    public static function menu(): void
    {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'راه‌اندازی',
            'راه‌اندازی',
            RolesAndCapabilities::CONFIG,
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    // ================= Render =================

    public static function render(): void
    {
        // Request-bound selector state must never survive into a rejected or
        // selector-free render in a long-lived test/worker process.
        self::$explicit_clinic_id = 0;

        if (!current_user_can(RolesAndCapabilities::CONFIG)) {
            RefusalNotice::die_with( 'no_clinic_membership' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        // A present but malformed selector is never treated as an absent
        // selector, including during the pre-bootstrap onboarding branch.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector shape check; no Clinic data is read or changed.
        if ( self::requested_clinic_selector_is_malformed( $_GET ) ) {
            self::render_clinic_choice( true );
            return;
        }

        // A notice written for one manager is shown to that manager alone; the
        // owner is written next to the message (owner-less legacy notices stay
        // visible as they were).
        $notice       = get_transient( self::NOTICE_KEY );
        $notice_owner = get_transient( self::NOTICE_OWNER_KEY );
        if ( $notice_owner !== false && (int) $notice_owner !== (int) get_current_user_id() ) {
            $notice = false;
        } elseif ( $notice !== false ) {
            delete_transient( self::NOTICE_KEY );
            delete_transient( self::NOTICE_OWNER_KEY );
        }

        // Single visible onboarding journey: an eligible first run (fresh
        // bootstrap, strictly-eligible interrupted-setup recovery, or a
        // blocked interrupted setup) is handled by the embedded
        // first-practice panel, reusing FirstPracticeSetupService. This is
        // checked before any Clinic-scoped Settings access because the
        // actor has zero memberships in that state. Rendering only.
        if ( current_user_can( 'manage_options' ) && self::onboarding_panel_applies() ) {
            // One journey: the type cards stay on the first-run screen, the
            // saved choice is the checked card after a reload, and the
            // first-practice bootstrap panel stays embedded below it (the
            // existing browser acceptance requires the embedded form).
            self::render_facility_first_screen();
            if ( self::selected_facility_type() !== '' ) {
                self::render_flow_summary();
            }
            FirstPracticeSetupPage::render();
            return;
        }

        // Multi-Clinic: an explicit clinic_id is only a selector, verified for this
        // actor (active membership + CONFIG). A rejected selector shows nothing.
        if ( ! self::bind_requested_clinic( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; verified against membership + CONFIG
            self::render_clinic_choice( true );
            return;
        }

        try {
            $settings = App::settings();
        } catch ( \Throwable ) {
            // Scope ambiguity and any other failure to establish the Clinic
            // must leave ordinary wizard settings and forms undisclosed.
            $guidance = CpmsAdminMenu::ambiguous_clinic_guidance();
            echo '<div class="wrap" dir="rtl">';
            echo '<h1>' . esc_html( FacilityTypeCatalog::wizard_heading( self::selected_facility_type() ) ) . '</h1>';
            echo '<div class="notice notice-warning" data-cpms-scope-required="1"><p>';
            echo esc_html( $guidance );
            echo '</p></div>';
            self::render_clinic_choice( false );
            echo '</div>';
            return;
        }
        if ( ! self::has_clinic_local_config( (int) get_current_user_id(), $settings->clinicId() ) ) {
            echo '<div class="wrap" dir="rtl"><h1>راه‌اندازی</h1>';
            echo '<div class="notice notice-error" data-cpms-wizard-access="denied"><p>';
            echo esc_html( 'دسترسی ندارید. برای مشاهده و ویرایش راه‌اندازی، عضویت فعال و مجوز پیکربندی در همین مطب لازم است.' );
            echo '</p></div></div>';
            return;
        }
        $steps = self::active_steps();
        $index = self::current_step_index( $steps );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selector; values are restricted to registered steps.
        if ( isset( $_GET['step'] ) && is_string( $_GET['step'] ) ) {
            $requested_step = sanitize_key( wp_unslash( $_GET['step'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, registry-whitelisted navigation value.
            if ( in_array( $requested_step, array_column( $steps, 'id' ), true ) ) {
                $index = self::step_index_by_id( $requested_step, $steps );
            }
        }
        $step = $steps[ $index ];
        // Truthful completion state: the historical setup.completed flag is
        // preserved in storage, but the banner/indicator only claims
        // completion when the CURRENT flow supports provisioning and every
        // CURRENT required step is verifiably complete.
        $is_complete = self::current_flow_is_complete( $settings );

        // GET is strictly read-only: rendering must never persist settings
        // or audit rows (a former setup.started_at write here is what made
        // migration 0026's conservative backfill consume the first-setup
        // marker for merely-viewed, zero-membership installations).
        ?>
        <?php $shell_profile = self::current_facility_profile(); ?>
        <div class="wrap" dir="rtl">
			<?php
			$wizard_h1 = FacilityTypeCatalog::wizard_heading( self::selected_facility_type() )
				. ' — ' . (string) $step['title']
				. ' (قدم ' . PersianDigits::format_int( $index + 1 )
				. ' از ' . PersianDigits::format_int( count( $steps ) ) . ')';
			?>
			<h1><?php echo esc_html( $wizard_h1 ); ?></h1>
            <?php self::render_active_clinic_banner(); ?>
            <p class="description">
                این راهنما به شما کمک می‌کند بدون نیاز به دانش فنی، <?php echo esc_html( $shell_profile['unit'] ); ?> را راه بیندازید.
                پیشرفت شما ذخیره می‌شود و هر زمان می‌توانید ادامه دهید.
            </p>

            <?php if (is_string($notice) && $notice !== '') : ?>
                <div class="notice <?php echo str_starts_with($notice, 'خطا') ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <?php if ( $is_complete ) : ?>
                <div class="notice notice-success"><p>✅ راه‌اندازی تکمیل شده است — <?php echo esc_html( $shell_profile['unit'] ); ?> برای شروع عملیات آماده است.</p></div>
            <?php endif; ?>

            <?php if ( CpmsAdminMenu::is_first_practice_setup_pending() ) : ?>
                <div class="notice notice-info">
                    <p>
                        <strong>راه‌اندازی اولین مطب:</strong>
                        پیش از ویرایش مشخصات کلینیک در این ویزارد، ابتدا هویت مطب اولیه و عضویت مدیریتی خود را در صفحهٔ اختصاصی تأیید کنید.
                        <a class="button button-primary" data-cpms-first-practice-link="1" href="<?php echo esc_url( admin_url( 'admin.php?page=' . FirstPracticeSetupPage::PAGE_SLUG ) ); ?>">راه‌اندازی مطب من</a>
                    </p>
                </div>
            <?php endif; ?>

            <nav aria-label="گام‌های راه‌اندازی" style="display:flex;gap:8px;flex-wrap:wrap;margin:16px 0;max-width:100%;">
                <?php foreach ($steps as $i => $s) : ?>
                    <?php
                    $current    = $i === $index;
                    $done       = self::step_is_complete( $s['id'], $settings );
                    $icon_class = $current ? 'dashicons-star-filled' : ( $done ? 'dashicons-yes' : 'dashicons-marker' );
                    $icon_style = $current ? 'background:#2271b1;color:#fff;padding:2px 8px;border-radius:3px;' : ( $done ? 'color:#00a32a;' : 'color:#787c82;' );
                    ?>
                    <a
                        data-cpms-wizard-step="<?php echo esc_attr( $s['id'] ); ?>"
                        href="<?php echo esc_url( self::step_url( $s['id'] ) ); ?>"
                        aria-current="<?php echo $current ? 'step' : 'false'; ?>"
                        class="dashicons-before <?php echo esc_attr( $icon_class ); ?>"
                        style="display:inline-block;text-decoration:none;box-sizing:border-box;max-width:100%;padding:6px 8px;min-height:36px;line-height:1.8;<?php echo esc_attr( $icon_style ); ?>">
						<?php
						$pill_label = PersianDigits::format_int( $i + 1 ) . '. ' . $s['title']
							. ( $s['required'] ? ' (الزامی)' : ' (اختیاری)' );
						echo esc_html( $pill_label );
						?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php self::render_flow_summary(); ?>
            <?php self::renderStep($step, $settings); ?>
        </div>
        <?php
    }

    // ================= Getters / helpers =================

    /**
     * Index of the stored current step within the given step snapshot.
     * The snapshot is passed in (never recomputed) so one render always
     * resolves indexes against the exact list it displays — a transient
     * Settings read difference between two computations can otherwise
     * point an index at a different step than the one requested.
     *
     * @param list<array{id:string,title:string,icon:string,required:bool}> $steps
     */
    private static function current_step_index( array $steps ): int {
        $settings = App::settings();
        $store    = (string) ( $settings->get( 'setup.current_step', 'welcome' ) ?? 'welcome' );
        foreach ( $steps as $i => $s ) {
            if ($s['id'] === $store) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * Index of a step id within the given step snapshot (see
     * current_step_index() for why the list is never recomputed here).
     *
     * @param list<array{id:string,title:string,icon:string,required:bool}> $steps
     */
    private static function step_index_by_id( string $id, array $steps ): int {
        foreach ( $steps as $i => $s ) {
            if ($s['id'] === $id) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * URL یک گام فقط از registry گام‌های ویزارد ساخته می‌شود.
     */
    private static function step_url( string $step_id ): string {
        // Validated against the FULL registry, so the two medical-building steps
        // (ADR-0032) get a real step link. A legacy مطب or درمانگاه flow does not
        // produces those ids, so its links are byte-identical to before.
        if ( ! in_array( $step_id, array_column( self::step_registry(), 'id' ), true ) ) {
            return self::with_explicit_clinic( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
        }

        return self::with_explicit_clinic(
            add_query_arg(
                [ 'page' => self::PAGE_SLUG, 'step' => $step_id ],
                admin_url( 'admin.php' )
            )
        );
    }

    private static function set_current_step( Settings $settings, string $id ): void
    {
        if ( self::license_settings_write_blocked() ) {
            return;
        }
        $actor_user_id = (int) get_current_user_id();
        if ( ! self::has_clinic_local_config( $actor_user_id, $settings->clinicId() ) ) {
            return;
        }

        $settings->set( 'setup.current_step', $id, $actor_user_id );
    }

    /**
     * گام بعدی (یا همان گام اگر آخرین باشد).
     */
    private static function nextStepId(string $id): string
    {
        $steps = self::active_steps();
        $found = false;
        foreach ($steps as $s) {
            if ($found) {
                return $s['id'];
            }
            if ($s['id'] === $id) {
                $found = true;
            }
        }

        return $id;
    }

    // ================= Step renderers =================

    private static function renderStep(array $step, Settings $settings): void
    {
        switch ($step['id']) {
            case 'facility':
                self::render_facility( $settings );
                break;
            case 'welcome':
                self::renderWelcome();
                break;
            case 'clinic':
                self::renderClinic($settings);
                break;
            case 'booking':
                self::renderBooking($settings);
                break;
            case 'users':
                self::renderUsers();
                break;
            case 'doctors':
                self::renderDoctors();
                break;
            case 'schedules':
                self::renderSchedules();
                break;
            case 'locations':
                self::render_locations();
                break;
            case 'building':
                self::render_building( $settings );
                break;
            case 'practices':
                self::render_practices( $settings );
                break;
            case 'sms':
                self::renderSms($settings);
                break;
            case 'backup':
                self::renderBackup();
                break;
            case 'license':
                self::renderLicense();
                break;
            case 'health':
                self::renderHealth();
                break;
            case 'review':
                self::render_review( $settings );
                break;
            case 'finish':
                self::renderFinish($settings);
                break;
            default:
                self::renderWelcome();
        }
    }

    private static function open_step_form( string $step_id, string $extra_notice = '' ): void {
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'cpms_wizard_save', '_wpnonce' ); ?>
            <input type="hidden" name="action" value="cpms_wizard_save">
            <input type="hidden" name="step" value="<?php echo esc_attr( $step_id ); ?>">
            <?php self::render_explicit_clinic_field(); ?>
            <?php echo $extra_notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML از کد داخل همین کلاس ساخته می‌شود ?>
        <?php
    }

    private static function submit_step_form( string $step_id, string $submit_label ): void {
        ?>
            <p class="submit">
                <button type="submit" class="button button-primary button-large"><?php echo esc_html( $submit_label ); ?></button>
                <?php if ( $step_id !== 'finish' ) : ?>
                    <a class="button" href="<?php echo esc_url( self::step_url( 'review' ) ); ?>">پرش به بازبینی</a>
                <?php endif; ?>
            </p>
        <?php
    }

    private static function close_step_form(): void {
        ?>
        </form>
        <?php
    }

    private static function form_tag( string $step_id, string $submit_label, string $extra_notice = '' ): void {
        self::open_step_form( $step_id, $extra_notice );
        self::submit_step_form( $step_id, $submit_label );
        self::close_step_form();
    }

    private static function renderWelcome(): void
    {
        ?>
        <div class="card">
            <h2>چه کاری انجام می‌شود؟</h2>
			<?php $steps_total_fa = PersianDigits::format_int( count( self::steps() ) ); ?>
			<p>
				این راهنما در <?php echo esc_html( $steps_total_fa ); ?> گام به شما کمک می‌کند
				مطب را به‌صورت امن راه‌اندازی کنید؛ از اطلاعات کلینیک و رزرو
				تا بررسی سلامت و شروع عملیات.
			</p>
            <p>همهٔ مراحل ذخیره می‌شوند؛ اگر وسط کار خارج شوید، از همان‌جا ادامه می‌دهید.</p>
            <p><strong>توجه:</strong> این صفحه هیچ دادهٔ پزشکی/حساس بیمار را نمایش یا ذخیره نمی‌کند.</p>
        </div>
        <?php
        self::form_tag( 'welcome', 'شروع' );
    }

    private static function renderClinic(Settings $settings): void
    {
        if ( CpmsAdminMenu::is_first_practice_setup_pending() ) {
            ?>
            <div class="card">
                <h2>مشخصات کلینیک — نیازمند راه‌اندازی اولین مطب</h2>
                <p>در نصب تازه، پیش از ویرایش مشخصات کلینیک باید هویت مطب اولیه را تأیید کنید تا عضویت مدیریتی شما در کلینیک به صورت رسمی ثبت شود.</p>
                <p>
                    <a class="button button-primary" data-cpms-first-practice-link="1" href="<?php echo esc_url( admin_url( 'admin.php?page=' . FirstPracticeSetupPage::PAGE_SLUG ) ); ?>">رفتن به «راه‌اندازی مطب من»</a>
                </p>
            </div>
            <?php
            return;
        }

        if ( ! ClinicianAdminPage::can_current_user_access_page() ) {
            ?>
            <div class="notice notice-warning">
                <p>برای ذخیرهٔ مشخصات کلینیک، عضویت فعال در همین مطب و مجوز پیکربندی لازم است. به همین دلیل فرم ویرایش نمایش داده نمی‌شود.</p>
            </div>
            <?php
            return;
        }

        // Canonical source: cpms_clinics — no longer setup.clinic.* as second writable canonical.
        // Historical setup.clinic.* rows are not deleted, but we do not read them for display as primary;
        // we show canonical values. Fallback to old settings only if canonical unavailable (e.g. pre-migration).
        $canonical = null;
        try {
            $scope = ScopeContext::tryGet() ?? App::scope();
            $canonical = App::clinicRepository()->find((int) $scope->clinicId);
        } catch ( \Throwable ) {
            $canonical = null;
        }

        $practice_specialty = (string) ( $settings->get( 'practice.specialty', '' ) ?? '' );

        if (is_array($canonical)) {
            $name = (string) ($canonical['name'] ?? '');
            $address = (string) ($canonical['address'] ?? '');
            $phone = (string) ($canonical['phone'] ?? '');
        } else {
            // Fallback for edge cases (e.g. tests without DB) — keep old keys read-only, not writable.
            $name = (string) ($settings->get('setup.clinic.name', '') ?? '');
            $address = (string) ($settings->get('setup.clinic.address', '') ?? '');
            $phone = (string) ($settings->get('setup.clinic.phone', '') ?? '');
        }

        ?>
        <?php self::open_step_form( 'clinic' ); ?>
        <?php $facility_profile = self::current_facility_profile(); ?>
        <div class="card">
            <h2>مشخصات <?php echo esc_html( $facility_profile['unit'] ); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="cname"><?php echo esc_html( $facility_profile['name_label'] ); ?></label></th>
                    <td><input type="text" id="cname" name="clinic_name" class="regular-text" required value="<?php echo esc_attr($name); ?>"></td>
                </tr>
                <tr>
                    <th><label for="cpms_practice_specialty">تخصص <?php echo esc_html( $facility_profile['unit'] ); ?></label></th>
                    <td>
                        <?php SpecialtySelectorField::render( $practice_specialty, 'cpms_practice', 'practice_specialty' ); ?>
                        <p class="description">تخصص اصلی <?php echo esc_html( $facility_profile['unit'] ); ?>؛ همین مقدار در گام بعد برای <?php echo esc_html( $facility_profile['clinician'] ); ?> پیشنهاد می‌شود و بعداً قابل تغییر است.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="caddr">آدرس</label></th>
                    <td><?php AddressSelectorField::render( $address, 'caddr', 'address_province', 'address_city', 'caddr' ); ?><input type="text" id="caddr" name="clinic_address" class="regular-text" value="<?php echo esc_attr( $address ); ?>"></td>
                </tr>
                <tr>
                    <th><label for="cphone">تلفن</label></th>
                    <td><input type="text" id="cphone" name="clinic_phone" class="regular-text" value="<?php echo esc_attr($phone); ?>"></td>
                </tr>
            </table>
            <p class="description">این اطلاعات فقط برای شناسایی <?php echo esc_html( $facility_profile['unit'] ); ?> است و هیچ دادهٔ پزشکی در آن نیست. ساعت کاری <?php echo esc_html( $facility_profile['unit'] ); ?> از برنامهٔ کاری <?php echo esc_html( $facility_profile['clinicians'] ); ?> مشخص می‌شود و اینجا ویرایش نمی‌شود.</p>
            <?php self::submit_step_form( 'clinic', 'ذخیره و ادامه' ); ?>
        </div>
        <?php
        self::close_step_form();
    }

    private static function renderBooking(Settings $settings): void
    {
        if ( ! ClinicianAdminPage::can_current_user_access_page() ) {
            ?>
            <div class="notice notice-warning">
                <p>برای ذخیرهٔ تنظیمات رزرو، عضویت فعال در همین مطب و مجوز پیکربندی لازم است. به همین دلیل فرم ویرایش نمایش داده نمی‌شود.</p>
            </div>
            <?php
            return;
        }

        $duration = (int) $settings->get('booking.duration_default_min', 20);
        $capacity = (int) $settings->get('booking.slot_capacity_default', 1);
        $lead = (int) $settings->get('booking.min_lead_hours', 2);
        $future = (int) $settings->get('booking.max_future_days', 60);
        $cancel = (int) $settings->get('booking.cancel_deadline_hours', 24);
        ?>
        <?php self::open_step_form( 'booking' ); ?>
        <div class="card">
            <h2>تنظیم پیش‌فرض رزرو</h2>
            <table class="form-table" role="presentation">
                <tr><th><label for="b1">مدت هر نوبت (دقیقه)</label></th><td><input type="number" id="b1" name="duration" min="5" max="240" required value="<?php echo esc_attr( (string) $duration ); ?>"></td></tr>
                <tr><th><label for="b2">ظرفیت هر زمان‌بازه</label></th><td><input type="number" id="b2" name="capacity" min="1" max="20" required value="<?php echo esc_attr( (string) $capacity ); ?>"></td></tr>
                <tr><th><label for="b3">حداقل فاصلهٔ رزرو (ساعت)</label></th><td><input type="number" id="b3" name="lead" min="1" max="72" required value="<?php echo esc_attr( (string) $lead ); ?>"></td></tr>
                <tr><th><label for="b4">سقف رزرو آینده (روز)</label></th><td><input type="number" id="b4" name="future" min="1" max="365" required value="<?php echo esc_attr( (string) $future ); ?>"></td></tr>
                <tr><th><label for="b5">مهلت لغو (ساعت)</label></th><td><input type="number" id="b5" name="cancel" min="0" max="168" required value="<?php echo esc_attr( (string) $cancel ); ?>"></td></tr>
            </table>
            <p class="description">پس از ذخیره، همین مقادیر به‌عنوان پیش‌فرض در رزرو نوبت استفاده می‌شوند.</p>
            <?php self::submit_step_form( 'booking', 'ذخیره و ادامه' ); ?>
        </div>
        <?php
        self::close_step_form();
    }

    private static function renderUsers(): void
    {
        $roles = [
            'administrator',
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_PATIENT,
        ];
        $users = count(get_users(['fields' => 'ID', 'role__in' => $roles])); // phpcs:ignore
        ?>
        <div class="card">
            <h2>کاربران و نقش‌ها</h2>
            <p class="description" data-cpms-users-step-optional="1">این گام اختیاری است: هیچ کاربر جدیدی اینجا ساخته نمی‌شود و راه‌اندازی بدون آن متوقف نمی‌شود؛ پرسنل پذیرش و مالی را هر زمان که نیاز داشتید اضافه کنید.</p>
            <p>کاربران، نقش‌ها، مجوزهای پیش‌فرض و مجوزهای پیشرفته را می‌توانید از صفحهٔ «کاربران و دسترسی‌ها» مدیریت کنید.</p>
			<?php $users_fa = PersianDigits::format_int( $users ); ?>
			<p>
				تعداد کاربران دارای نقش‌های CPMS/ادمین:
				<strong><?php echo esc_html( $users_fa ); ?></strong>
			</p>
            <ul>
                <li><strong>نقش‌های پیش‌فرض:</strong> مدیر درمانگاه (cpms_config)، منشی، پزشک، بیمار.</li>
                <li>مجوزهای پیش‌فرض انسانی و قابل‌فهم هستند؛ مجوزهای پیشرفته به‌صورت جمع‌شده و با توضیح فارسی است.</li>
                <li>ایجاد/مدیریت پرسنل از صفحهٔ «کاربران و دسترسی‌ها» انجام می‌شود؛ نقش administrator قابل انتساب نیست (جلوگیری از ارتقاء غیرمجاز).</li>
                <li>هیچ تغییر مجوزی بدون ثبت در Audit انجام نمی‌شود.</li>
            </ul>
            <p>
                <a class="button" href="<?php echo esc_url( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-staff' ) ) ); ?>">رفتن به «کاربران و دسترسی‌ها»</a>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=cpms-roles')); ?>">مجوزهای پیشرفته</a>
            </p>
        </div>
        <?php
        self::form_tag( 'users', 'ادامه' );
    }

    private static function renderDoctors(): void
    {
        $count                 = count( App::clinicianRepository()->listAll( App::scope()->clinicId, false ) );
        $can_manage_clinicians = ClinicianAdminPage::can_current_user_access_page();
        $facility_profile      = self::current_facility_profile();
        ?>
        <div class="card">
            <h2><?php echo esc_html( $facility_profile['clinicians'] ); ?></h2>
            <p><?php echo esc_html( $facility_profile['clinicians'] ); ?> را اضافه و به کاربر و برنامهٔ کاری متصل کنید. افزودن <?php echo esc_html( $facility_profile['clinician'] ); ?> بدون حذف تاریخچه انجام می‌شود.</p>
			<?php $active_clinicians_fa = PersianDigits::format_int( $count ); ?>
			<p>
				تعداد <?php echo esc_html( $facility_profile['clinicians'] ); ?> فعال:
				<strong><?php echo esc_html( $active_clinicians_fa ); ?></strong>
			</p>
            <?php if ( $can_manage_clinicians ) : ?>
                <p><a class="button" data-cpms-wizard-action="clinicians" href="<?php echo esc_url( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-clinicians' ) ) ); ?>">رفتن به «پزشکان و برنامه کاری»</a></p>
            <?php endif; ?>
        </div>
        <?php self::open_step_form( 'doctors' ); ?>
        <?php
        $min_clinicians           = self::flow_min_clinicians();
        $is_multi_doctor          = $min_clinicians >= 2;
        $doctor_specialty_prefill = (string) ( App::settings()->get( 'practice.specialty', '' ) ?? '' );
        $doctor_locations         = self::active_locations_in_order( (int) App::scope()->clinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
        $intended_display         = max( $min_clinicians, self::intended_clinicians( App::settings() ) );
        ?>
        <div class="card">
            <h2><?php echo esc_html( $facility_profile['clinician'] ); ?> اول</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="cpms_doctor_name">نام و نام خانوادگی <?php echo esc_html( $facility_profile['clinician'] ); ?></label></th>
                    <td><input type="text" id="cpms_doctor_name" name="doctor_name" class="regular-text" maxlength="190" autocomplete="off"></td>
                </tr>
                <tr>
                    <th><label for="cpms_doctor_specialty">تخصص <?php echo esc_html( $facility_profile['clinician'] ); ?></label></th>
                    <td>
                        <?php SpecialtySelectorField::render( $doctor_specialty_prefill, 'cpms_doctor', 'doctor_specialty' ); ?>
                        <p class="description">از تخصص <?php echo esc_html( $facility_profile['unit'] ); ?> پیشنهاد شده است؛ اگر تخصص این <?php echo esc_html( $facility_profile['clinician'] ); ?> چیز دیگری است عوضش کنید.</p>
                    </td>
                </tr>
            </table>
            <?php if ( count( $doctor_locations ) > 1 ) : ?>
                <fieldset>
                    <legend>این <?php echo esc_html( $facility_profile['clinician'] ); ?> در کدام مکان‌ها بیماران را می‌بیند؟</legend>
                    <?php foreach ( $doctor_locations as $location ) : ?>
                        <label style="display:block;padding:8px;min-height:44px;box-sizing:border-box;">
                            <input type="checkbox" name="doctor_location_ids[]" value="<?php echo esc_attr( (string) ( $location['id'] ?? 0 ) ); ?>" <?php checked( (int) ( $location['is_primary'] ?? 0 ) === 1 ); ?>>
                            <?php echo esc_html( (string) ( $location['name'] ?? '' ) ); ?><?php echo (int) ( $location['is_primary'] ?? 0 ) === 1 ? ' (اصلی)' : ''; ?>
                        </label>
                    <?php endforeach; ?>
                    <p class="description">دست‌کم یک مکان را انتخاب کنید؛ انتخاب پیش‌فرض مکان اصلی است.</p>
                </fieldset>
            <?php endif; ?>
            <p class="description">با ثبت نام، <?php echo esc_html( $facility_profile['clinician'] ); ?> در همین <?php echo esc_html( $facility_profile['unit'] ); ?> ساخته می‌شود؛ حساب ورود به سیستم در همین فرم ساخته نمی‌شود و از «کاربران و نقش‌ها» پیوند می‌خورد.</p>
            <p>
                <label for="cpms_intended_clinicians">تعداد <?php echo esc_html( $facility_profile['clinicians'] ); ?> موردنظر</label>
                <input type="number" id="cpms_intended_clinicians" name="intended_clinicians" min="<?php echo esc_attr( (string) $min_clinicians ); ?>" max="200" style="max-width:100%;" value="<?php echo esc_attr( (string) $intended_display ); ?>">
            </p>
            <p class="description">
                این گام فقط وقتی کامل است که دست‌کم به همین تعداد <?php echo esc_html( $facility_profile['clinician'] ); ?> فعال واقعاً ثبت شده باشد؛ اعلام عدد به‌تنهایی کافی نیست.
                <?php if ( $is_multi_doctor ) : ?>
                    برای جریان‌های چندارائه‌دهنده (درمانگاه چندپزشکه و شبکهٔ سرپایی بیمارستان)، مقدار موردنظر باید دست‌کم ۲ باشد (اعتبارسنجی سمت سرور).
                <?php endif; ?>
            </p>
            <?php self::submit_step_form( 'doctors', 'ذخیره و ادامه' ); ?>
        </div>
        <?php
        self::close_step_form();
        self::render_doctor_accounts_panel();
    }

    /**
     * Pack 4 — the login account of a doctor who is already registered without
     * one. Each doctor gets its own small form, so nothing is nested inside the
     * doctors form and the step still works without JavaScript.
     */
    private static function render_doctor_accounts_panel(): void {
        $clinic_profile  = self::current_facility_profile();
        $clinic_id       = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
        $clinicians      = App::clinicianRepository()->listAll( $clinic_id, false );
        $password_notice = self::take_password_notice();
        ?>
        <div class="card">
            <h2>حساب ورود <?php echo esc_html( $clinic_profile['clinician'] ); ?></h2>
            <?php if ( $password_notice !== '' ) : ?>
                <div class="notice notice-success inline" data-cpms-wizard-password="1"><p><?php echo esc_html( $password_notice ); ?></p></div>
            <?php endif; ?>
            <?php if ( $clinicians === [] ) : ?>
                <p>هنوز <?php echo esc_html( $clinic_profile['clinician'] ); ?>ای ثبت نشده است؛ ابتدا نام او را در فرم بالا ثبت کنید.</p>
            <?php else : ?>
                <?php foreach ( $clinicians as $clinician ) : ?>
                    <?php
                    $clinician_id   = (int) ( $clinician['id'] ?? 0 );
                    $linked_user_id = (int) ( $clinician['wp_user_id'] ?? 0 );
                    $doctor_name    = (string) ( $clinician['full_name'] ?? '' );
                    $login_name     = (string) ( $clinician['wp_user_login'] ?? '' );
                    ?>
                    <div class="cpms-doctor-account" style="border:1px solid #dcdcde;border-radius:6px;padding:10px;margin:10px 0;">
                        <p><strong><?php echo esc_html( $doctor_name ); ?></strong>
                            <?php if ( $linked_user_id > 0 ) : ?>
                                — حساب ورود: <code><?php echo esc_html( $login_name !== '' ? $login_name : '#' . $linked_user_id ); ?></code>
                            <?php else : ?>
                                — بدون حساب ورود
                            <?php endif; ?>
                        </p>
                        <?php if ( $linked_user_id <= 0 ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:6px 0;">
                                <?php wp_nonce_field( 'cpms_wizard_save', '_wpnonce' ); ?>
                                <input type="hidden" name="action" value="cpms_wizard_save">
                                <input type="hidden" name="step" value="doctors">
                                <input type="hidden" name="wizard_doctor_action" value="self">
                                <input type="hidden" name="clinician_id" value="<?php echo esc_attr( (string) $clinician_id ); ?>">
                                <?php self::render_explicit_clinic_field(); ?>
                                <button type="submit" class="button" name="cpms_doctor_self" value="1">این پزشک خودم هستم</button>
                            </form>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:6px 0;">
                                <?php wp_nonce_field( 'cpms_wizard_save', '_wpnonce' ); ?>
                                <input type="hidden" name="action" value="cpms_wizard_save">
                                <input type="hidden" name="step" value="doctors">
                                <input type="hidden" name="wizard_doctor_action" value="account">
                                <input type="hidden" name="clinician_id" value="<?php echo esc_attr( (string) $clinician_id ); ?>">
                                <?php self::render_explicit_clinic_field(); ?>
                                <fieldset>
                                    <legend>ساخت حساب ورود برای <?php echo esc_html( $doctor_name ); ?></legend>
                                    <p>
                                        <label for="cpms_account_username_<?php echo esc_attr( (string) $clinician_id ); ?>">نام کاربری</label>
                                        <input type="text" id="cpms_account_username_<?php echo esc_attr( (string) $clinician_id ); ?>" name="account_username" class="regular-text" autocomplete="off" dir="ltr">
                                    </p>
                                    <p>
                                        <label for="cpms_account_display_<?php echo esc_attr( (string) $clinician_id ); ?>">نام نمایشی</label>
                                        <input type="text" id="cpms_account_display_<?php echo esc_attr( (string) $clinician_id ); ?>" name="account_display_name" class="regular-text" value="<?php echo esc_attr( $doctor_name ); ?>">
                                    </p>
                                    <p>
                                        <label for="cpms_account_email_<?php echo esc_attr( (string) $clinician_id ); ?>">ایمیل</label>
                                        <input type="email" id="cpms_account_email_<?php echo esc_attr( (string) $clinician_id ); ?>" name="account_email" class="regular-text" autocomplete="off" dir="ltr">
                                    </p>
                                    <p class="description">رمز یک‌باره پس از ساخت به شما نشان داده می‌شود؛ همان را به <?php echo esc_html( $clinic_profile['clinician'] ); ?> بدهید.</p>
                                </fieldset>
                                <button type="submit" class="button button-primary" name="cpms_doctor_account" value="1">ساخت حساب ورود</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function renderSchedules(): void
    {
        $schedule_profile      = self::current_facility_profile();
        $clinic_id             = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
        $clinicians            = App::clinicianRepository()->listAll( $clinic_id, false );
        $locations             = self::active_locations_in_order( $clinic_id );
        $can_manage_clinicians = ClinicianAdminPage::can_current_user_access_page();
        $rows                  = 6;
        ?>
        <div class="card">
            <h2>برنامه کاری هفتگی</h2>
            <p>برنامهٔ هفتگی هر <?php echo esc_html( $schedule_profile['clinician'] ); ?> را برای هر مکان و هر روز (شنبه تا جمعه) همین‌جا وارد کنید. چند شیفت در یک روز مجاز است؛ هر شیفت مدت نوبت و ظرفیت خودش را دارد. اصلاح و حذف شیفت‌های ثبت‌شده و استثناها (تعطیلی/مرخصی) در صفحهٔ «پزشکان و برنامه کاری» است.</p>
            <?php if ( $can_manage_clinicians ) : ?>
                <p><a class="button" data-cpms-wizard-action="clinicians" href="<?php echo esc_url( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-clinicians' ) ) ); ?>">رفتن به تنظیم برنامه</a></p>
            <?php endif; ?>
        </div>
        <?php if ( $clinicians === [] || $locations === [] ) : ?>
            <div class="notice notice-warning inline"><p>برای ثبت برنامه، دست‌کم یک <?php echo esc_html( $schedule_profile['clinician'] ); ?> فعال و یک مکان فعال لازم است.</p></div>
            <?php
            self::form_tag( 'schedules', 'ادامه' );

            return;
        endif;

        $saved = [];
        foreach ( $clinicians as $clinician ) {
            $clinician_id = (int) ( $clinician['id'] ?? 0 );
            try {
                $previous_scope = ScopeContext::tryGet();
                ScopeContext::set( ClinicScope::forClinic( $clinic_id ) );
                try {
                    $saved[ $clinician_id ] = App::scheduleService()->list( $clinician_id );
                } finally {
                    if ( $previous_scope === null ) {
                        ScopeContext::clear();
                    } else {
                        ScopeContext::set( $previous_scope );
                    }
                }
            } catch ( \Throwable ) {
                $saved[ $clinician_id ] = [];
            }
        }
        $location_names = [];
        foreach ( $locations as $location ) {
            $location_names[ (int) ( $location['id'] ?? 0 ) ] = (string) ( $location['name'] ?? '' );
        }
        ?>
        <div class="card">
            <h2>شیفت‌های ثبت‌شده</h2>
            <?php
            $has_saved = false;
            foreach ( $saved as $clinician_id => $shifts ) {
                if ( $shifts !== [] ) {
                    $has_saved = true;
                }
            }
            ?>
            <?php if ( ! $has_saved ) : ?>
                <p>هنوز شیفتی ثبت نشده است.</p>
            <?php else : ?>
                <table class="widefat striped" data-cpms-wizard-saved-shifts="1"><thead><tr>
                    <th><?php echo esc_html( $schedule_profile['clinician'] ); ?></th><th>روز</th><th>مکان</th><th>شروع</th><th>پایان</th><th>مدت نوبت (دقیقه)</th><th>ظرفیت</th>
                </tr></thead><tbody>
                <?php foreach ( $clinicians as $clinician ) : ?>
                    <?php $clinician_id = (int) ( $clinician['id'] ?? 0 ); ?>
                    <?php foreach ( $saved[ $clinician_id ] ?? [] as $shift ) : ?>
                        <tr>
                            <td><?php echo esc_html( (string) ( $clinician['full_name'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( self::WEEK_DAYS[ (int) ( $shift['day_of_week'] ?? 0 ) ] ?? '' ); ?></td>
                            <td><?php echo esc_html( $location_names[ (int) ( $shift['location_id'] ?? 0 ) ] ?? '' ); ?></td>
                            <td><?php echo esc_html( (string) ( $shift['start_time'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( (string) ( $shift['end_time'] ?? '' ) ); ?></td>
                            <td><?php echo esc_html( PersianDigits::format_int( (int) ( $shift['appointment_duration_min'] ?? 0 ) ) ); ?></td>
                            <td><?php echo esc_html( PersianDigits::format_int( (int) ( $shift['slot_capacity'] ?? 0 ) ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
        </div>
        <?php
        self::open_step_form( 'schedules' );
        ?>
        <input type="hidden" name="wizard_shift_action" value="schedule_save">
        <div class="card">
            <h2>افزودن شیفت هفتگی</h2>
            <p class="description">ردیف‌های خالی نادیده گرفته می‌شوند. مدت نوبت پیش‌فرض ۲۰ دقیقه و ظرفیت پیش‌فرض یک بیمار است.</p>
            <!-- select size: the day, the doctor and the place are chosen on the server; nothing here needs JavaScript. -->
            <table class="widefat striped"><thead><tr>
                <th><?php echo esc_html( $schedule_profile['clinician'] ); ?></th><th>مکان</th><th>روز</th><th>شروع</th><th>پایان</th><th>مدت نوبت (دقیقه)</th><th>ظرفیت</th>
            </tr></thead><tbody>
            <?php for ( $i = 0; $i < $rows; $i++ ) : ?>
                <tr>
                    <td>
                        <select name="shifts[<?php echo (int) $i; ?>][clinician_id]" aria-label="<?php echo esc_attr( $schedule_profile['clinician'] ); ?>">
                            <?php foreach ( $clinicians as $clinician ) : ?>
                                <option value="<?php echo esc_attr( (string) (int) ( $clinician['id'] ?? 0 ) ); ?>"><?php echo esc_html( (string) ( $clinician['full_name'] ?? '' ) ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td>
                        <select name="shifts[<?php echo (int) $i; ?>][location_id]" aria-label="مکان">
                            <?php foreach ( $locations as $location ) : ?>
                                <option value="<?php echo esc_attr( (string) (int) ( $location['id'] ?? 0 ) ); ?>"><?php echo esc_html( (string) ( $location['name'] ?? '' ) ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td>
                        <select name="shifts[<?php echo (int) $i; ?>][day_of_week]" aria-label="روز">
                            <?php foreach ( self::WEEK_DAYS as $day_value => $day_label ) : ?>
                                <option value="<?php echo esc_attr( (string) $day_value ); ?>"><?php echo esc_html( $day_label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td><input type="time" name="shifts[<?php echo (int) $i; ?>][start_time]" value="" aria-label="ساعت شروع" dir="ltr"></td>
                    <td><input type="time" name="shifts[<?php echo (int) $i; ?>][end_time]" value="" aria-label="ساعت پایان" dir="ltr"></td>
                    <td><input type="number" name="shifts[<?php echo (int) $i; ?>][appointment_duration_min]" min="5" max="240" step="5" value="20" aria-label="مدت نوبت" style="max-width:8em;" dir="ltr"></td>
                    <td><input type="number" name="shifts[<?php echo (int) $i; ?>][slot_capacity]" min="1" max="50" step="1" value="1" aria-label="ظرفیت" style="max-width:6em;" dir="ltr"></td>
                </tr>
            <?php endfor; ?>
            </tbody></table>
            <?php self::submit_step_form( 'schedules', 'ذخیرهٔ شیفت‌ها' ); ?>
        </div>
        <?php
        self::close_step_form();
        ?>
        <div class="card">
            <p class="description">پس از ثبت شیفت‌های هفته، با دکمهٔ زیر به گام بعد بروید.</p>
        </div>
        <?php
        self::form_tag( 'schedules', 'ادامه' );
    }

    private static function renderSms(Settings $settings): void
    {
        if ( ! ClinicianAdminPage::can_current_user_access_page() ) {
            ?>
            <div class="notice notice-warning">
                <p>برای ذخیرهٔ تنظیمات پیامک، عضویت فعال در همین مطب و مجوز پیکربندی لازم است. به همین دلیل فرم ویرایش نمایش داده نمی‌شود.</p>
            </div>
            <?php
            return;
        }

        $provider = (string) ($settings->get('sms.provider', '') ?? '');
        $sender = (string) ($settings->get('sms.sender', '') ?? '');
        ?>
        <div class="card">
            <h2>پیامک (اختیاری)</h2>
            <p>برای ارسال اعلان/یادآوری به بیماران (OTP، نوبت، و…) پیامک را پیکربندی کنید. این گام اختیاری است.</p>
            <p>ارائه‌دهندهٔ فعلی: <strong><?php echo esc_html($provider !== '' ? $provider : 'لایهٔ لاگ (پیکربندی نشده)'); ?></strong> — فرستنده: <strong><?php echo esc_html($sender !== '' ? $sender : '—'); ?></strong></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('cpms_wizard_save', '_wpnonce'); ?>
                <input type="hidden" name="action" value="cpms_wizard_save">
                <input type="hidden" name="step" value="sms">
                <?php self::render_explicit_clinic_field(); ?>
                <label>ارائه‌دهندهٔ پیامک: <input type="text" name="sms_provider" value="<?php echo esc_attr($provider); ?>" placeholder="generic_api"></label>
                <label>فرستنده: <input type="text" name="sms_sender" value="<?php echo esc_attr($sender); ?>"></label>
                <p class="submit"><button type="submit" class="button button-primary">ذخیره و ادامه</button></p>
            </form>
            <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=cpms-sms')); ?>">تنظیمات کامل پیامک</a></p>
        </div>
        <?php
    }

    private static function renderBackup(): void
    {
        $backupEnabled = App::installationSettings()->getBackupEnabled();
        ?>
        <div class="card">
            <h2>پشتیبان‌گیری (اختیاری)</h2>
            <p>پشتیبان‌گیری خودکار از پایگاه‌داده (بدون دادهٔ پزشکی خام در شبکهٔ عمومی) از صفحهٔ «فنی و سلامت» فعال می‌شود.</p>
            <p>وضعیت فعلی: <strong><?php echo $backupEnabled ? 'فعال' : 'غیرفعال'; ?></strong></p>
            <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=cpms-settings')); ?>">رفتن به تنظیمات بکاپ</a></p>
        </div>
        <?php
        self::form_tag( 'backup', 'ادامه' );
    }

    private static function renderLicense(): void
    {
        $state = App::licenseService()->currentState();
        $status = (string) ($state['status'] ?? 'unknown');
        ?>
        <div class="card">
            <h2>مجوز (اختیاری)</h2>
            <p>فعال‌سازی/وضعیت مجوز از صفحهٔ سلامت سیستم قابل مشاهده و مدیریت است.</p>
            <p>وضعیت مجوز: <strong><?php echo esc_html($status); ?></strong></p>
            <p><a class="button" data-cpms-wizard-action="system" href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-system' ) ); ?>">رفتن به سلامت/مجوز</a></p>
        </div>
        <?php
        self::form_tag( 'license', 'ادامه' );
    }

    private static function renderHealth(): void
    {
        $result = App::system_health_service()->run();
        $checks = $result['checks'] ?? [];
        ?>
        <div class="card">
            <h2>بررسی سلامت پیش‌نیازها</h2>
            <p style="color:#787c82;">این بررسی، سلامت میزبان (PHP، دیتابیس، Schema، Cron، Storage، License) را نشان می‌دهد.</p>
            <table class="widefat striped" role="presentation">
                <thead><tr><th>نوع</th><th>وضعیت</th><th>جزئیات</th></tr></thead>
                <tbody>
                <?php foreach ($checks as $c) : ?>
                    <tr>
                        <td><?php echo esc_html((string) ($c['label'] ?? $c['key'] ?? '')); ?></td>
                        <td>
                            <?php
                            $st = (string) ($c['status'] ?? '');
                            $cls = $st === 'pass' ? '#00a32a' : ($st === 'warning' ? '#b26b00' : '#d63638');
                            echo '<span style="color:' . esc_attr($cls) . ';font-weight:600;">' . esc_html($st) . '</span>';
                            ?>
                        </td>
                        <td><?php echo esc_html((string) ($c['detail'] ?? '')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description">در صورت وجود وضعیت «fail»، پیش از شروع عملیات آن را برطرف کنید؛ می‌توانید بعداً به این صفحه برگردید.</p>
            <p><a class="button" data-cpms-wizard-action="system" href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-system' ) ); ?>">بازکردن جزئیات و ابزارهای سیستم</a></p>
        </div>
        <?php
        if ( self::current_flow() === 'hospital_network' ) :
            ?>
            <?php self::open_step_form( 'health' ); ?>
            <div class="card" data-cpms-hospital-outpatient-scope="1">
                <h2>محدودهٔ پشتیبانی بیمارستان — فقط سرپایی</h2>
                <div class="notice notice-warning inline" data-cpms-inpatient-unsupported="1">
                    <p>بخش بستری و سامانهٔ جامع بیمارستانی (HIS) پشتیبانی نمی‌شود؛ این راه‌اندازی فقط درمانگاه‌ها و فرایندهای سرپایی را پوشش می‌دهد و هیچ ماژول بستری ساخته نمی‌شود.</p>
                </div>
                <p>
                    <label for="cpms_outpatient_only_ack" style="display:block;padding:10px;min-height:44px;box-sizing:border-box;">
                        <input type="checkbox" id="cpms_outpatient_only_ack" name="outpatient_only_ack" value="1" <?php checked( (bool) App::settings()->get( 'setup.outpatient_only_ack', false ) ); ?>>
                        تأیید می‌کنم این مرکز را فقط برای فرایندهای سرپایی راه‌اندازی می‌کنم و می‌دانم بخش بستری و HIS پشتیبانی نمی‌شود.
                    </label>
                </p>
                <?php self::submit_step_form( 'health', 'ذخیره و ادامه' ); ?>
            </div>
            <?php
            self::close_step_form();
        else :
            self::form_tag( 'health', 'ادامه' );
        endif;
    }

    /**
     * Health-step save. For the hospital flow the step is conditional: it
     * requires an explicit outpatient-only acknowledgment (persisted as a
     * Clinic-scoped configuration key). For every other flow the health step
     * stays informational exactly as before. Never destructive: an existing
     * acknowledgment is preserved; no tenant row is touched.
     *
     * @param array<string, mixed> $post
     *
     * @return string '' = ok
     */
    public static function save_health( Settings $settings, array $post, int $updated_by ): string {
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        // Defense in depth: same Clinic-local CONFIG gate as every other
        // wizard write, before any flow or payload inspection.
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        if ( self::current_flow() !== 'hospital_network' ) {
            return '';
        }
        // Fresh-acknowledgment semantics: EVERY submission must carry the
        // affirmative check on the current POST; a previously stored true
        // flag is never a substitute (it is additionally reset whenever the
        // type/structure selection changes or progress is restarted). A
        // rejected submission never destroys the stored historical value.
        if ( ! isset( $post['outpatient_only_ack'] ) || (string) $post['outpatient_only_ack'] !== '1' ) {
            return 'برای جریان بیمارستان، ثبت این گام فقط با تأیید صریح و تازهٔ «فقط فرایندهای سرپایی» در همین فرم ممکن است؛ بخش بستری و HIS پشتیبانی نمی‌شود.';
        }
        $settings->set( 'setup.outpatient_only_ack', true, $updated_by );

        return '';
    }

    private static function canonical_clinic_name( Settings $settings ): string {
        try {
            $scope = ScopeContext::tryGet() ?? App::scope();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext exposes the public domain property as clinicId.
            $row = App::clinicRepository()->find( (int) $scope->clinicId );
            if ( is_array( $row ) ) {
                // An empty canonical value is a real blocker; never mask it with stale settings.
                return trim( (string) ( $row['name'] ?? '' ) );
            }
        } catch ( \Throwable ) {
            // Fallback is limited to legacy installs where the canonical row is unavailable.
            return trim( (string) ( $settings->get( 'setup.clinic.name', '' ) ?? '' ) );
        }

        return trim( (string) ( $settings->get( 'setup.clinic.name', '' ) ?? '' ) );
    }

    private static function render_prerequisite_links( string $clinic_name, int $doctor_count ): void {
        $clinic_missing     = trim( $clinic_name ) === '';
        $clinicians_missing = $doctor_count === 0;
        if ( ! $clinic_missing && ! $clinicians_missing ) {
            return;
        }

        $can_manage_scoped_clinic = ClinicianAdminPage::can_current_user_access_page();
        $first_practice_pending   = CpmsAdminMenu::is_first_practice_setup_pending();
        $profile                  = self::current_facility_profile();
        ?>
        <ul class="cpms-wizard-prerequisite-actions">
            <?php if ( $clinic_missing ) : ?>
                <li>
                    اطلاعات <?php echo esc_html( $profile['unit'] ); ?> ثبت نشده است.
                    <?php if ( $can_manage_scoped_clinic ) : ?>
                        <a data-cpms-wizard-action="clinic" href="<?php echo esc_url( self::step_url( 'clinic' ) ); ?>">اصلاح مشخصات <?php echo esc_html( $profile['unit'] ); ?></a>
                    <?php elseif ( $first_practice_pending ) : ?>
                        <a data-cpms-first-practice-link="1" href="<?php echo esc_url( admin_url( 'admin.php?page=' . FirstPracticeSetupPage::PAGE_SLUG ) ); ?>">راه‌اندازی اولین مطب</a>
                    <?php else : ?>
                        <span>برای اصلاح، عضویت فعال در <?php echo esc_html( $profile['unit'] ); ?> و مجوز پیکربندی لازم است.</span>
                    <?php endif; ?>
                </li>
            <?php endif; ?>
            <?php if ( $clinicians_missing ) : ?>
                <li>
                    <?php echo esc_html( $profile['clinician'] ); ?> فعالی ثبت نشده است.
                    <?php if ( $can_manage_scoped_clinic ) : ?>
                        <a data-cpms-wizard-action="clinicians" href="<?php echo esc_url( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-clinicians' ) ) ); ?>">افزودن/مدیریت <?php echo esc_html( $profile['clinicians'] ); ?></a>
                    <?php elseif ( $first_practice_pending ) : ?>
                        <a data-cpms-first-practice-link="1" href="<?php echo esc_url( admin_url( 'admin.php?page=' . FirstPracticeSetupPage::PAGE_SLUG ) ); ?>">ابتدا اولین مطب را راه‌اندازی کنید</a>
                    <?php else : ?>
                        <span>برای مدیریت <?php echo esc_html( $profile['clinicians'] ); ?>، عضویت فعال در <?php echo esc_html( $profile['unit'] ); ?> و مجوز پیکربندی لازم است.</span>
                    <?php endif; ?>
                </li>
            <?php endif; ?>
        </ul>
        <?php
    }

    private static function render_review( Settings $settings ): void {
        $clinic_name      = self::canonical_clinic_name( $settings );
        $doctor_count     = count( App::clinicianRepository()->listAll( App::scope()->clinicId, false ) );
        $facility_profile = self::current_facility_profile();

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ID
		$active_clinic_id = (int) App::scope()->clinicId;
		$active_locs      = array_filter(
			App::location_repository()->listForClinic( $active_clinic_id ),
			static fn ( $loc ) => 1 === (int) ( $loc['is_active'] ?? 0 )
		);
		$doctors_fa       = PersianDigits::format_int( $doctor_count );
		$intended_num     = self::intended_clinicians( $settings );
		$intended_fa      = PersianDigits::format_int( $intended_num );
		$locs_fa          = PersianDigits::format_int( count( $active_locs ) );
		$dur_min          = (int) $settings->get( 'booking.duration_default_min', 20 );
		$duration_fa      = PersianDigits::format_int( $dur_min );
        ?>
        <?php if ( self::current_flow() === 'medical_building' && FacilityTypeCatalog::flow_supports_provisioning( self::current_flow() ) ) : ?>
            <div class="notice notice-info inline" data-cpms-building-handoff="1" style="margin-bottom:12px;">
                <p>
                    <strong>ساختمان پزشکی با چند مطب مستقل:</strong>
                    ساختمان پزشکان در همین ویزارد راه‌اندازی می‌شود: نام ساختمان پزشکان و مدیر صریح آن در گام «ساختمان پزشکان»، و هر مطب با نام، تخصص و مدیر صریح خودش در گام «مطب‌ها».
                    هر مطب یک درمانگاه مستقل با مرز دادهٔ جداگانه است، تا فعال‌سازی نهایی پذیرش نوبت ندارد، و مدیر ساختمان پزشکان به‌خودیِ خود مدیر هیچ مطبی نمی‌شود.
                    تکمیل راه‌اندازی تنها زمانی ثبت می‌شود که ساختمان پزشکان و دست‌کم یک مطبِ دارای مدیر صریح واقعاً ثبت شده باشند.
                </p>
                <p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-organizations' ) ); ?>">رفتن به «مدیریت ساختمان پزشکان و درمانگاه‌ها»</a></p>
            </div>
        <?php elseif ( self::current_flow() === 'medical_building' ) : ?>
            <div class="notice notice-info inline" data-cpms-building-handoff="1" style="margin-bottom:12px;">
                <p>
                    <strong>ساختمان پزشکی با چند مطب مستقل:</strong>
                    این ویزارد فقط همین کلینیکِ دارای محدودهٔ صریح و مجاز را پیکربندی می‌کند و درمانگاه مستقلِ جدید نمی‌سازد؛ ایجاد هر کلینیک جدید فقط با اختیار مدیر ساختمان پزشکان و انتخاب صریح ساختمان پزشکان در «ساختمان‌های پزشکان → مدیریت ساختمان پزشکان و درمانگاه‌ها» انجام می‌شود.
                </p>
                <p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-organizations' ) ); ?>">رفتن به «مدیریت ساختمان پزشکان و درمانگاه‌ها»</a></p>
            </div>
        <?php endif; ?>
        <div class="card">
            <h2>بازبینی پیش از شروع</h2>
            <table class="form-table" role="presentation">
                <tr><th><?php echo esc_html( $facility_profile['name_label'] ); ?></th><td><?php echo esc_html( $clinic_name !== '' ? $clinic_name : '—' ); ?></td></tr>
				<tr>
					<th><?php echo esc_html( $facility_profile['clinicians'] ); ?> فعال</th>
					<td><?php echo esc_html( $doctors_fa ); ?></td>
				</tr>
				<tr>
					<th>
						تعداد <?php echo esc_html( $facility_profile['clinicians'] ); ?> موردنظر
					</th>
					<td><?php echo esc_html( $intended_fa ); ?></td>
				</tr>
				<tr>
					<th>مکان‌های فعال</th>
					<td><?php echo esc_html( $locs_fa ); ?></td>
				</tr>
				<tr>
					<th>مدت پیش‌فرض نوبت (دقیقه)</th>
					<td><?php echo esc_html( $duration_fa ); ?></td>
				</tr>
                <tr><th>گام‌های الزامیِ باقی‌مانده</th><td>
                <?php
                $missing_steps = self::missing_required_steps( $settings );
                echo esc_html( $missing_steps === [] ? 'هیچ‌کدام' : implode( '، ', $missing_steps ) );
                ?>
                </td></tr>
                <tr><th>دسترسی مدیریت</th><td>cpms_config (مدیر)</td></tr>
            </table>
            <p>برای تکمیل، اطلاعات <?php echo esc_html( $facility_profile['unit'] ); ?> و دست‌کم یک <?php echo esc_html( $facility_profile['clinician'] ); ?> فعال لازم است.</p>
            <?php self::render_prerequisite_links( $clinic_name, $doctor_count ); ?>
        </div>
        <?php
        self::form_tag( 'review', 'ذخیره و ادامه' );
    }

    private static function renderFinish(Settings $settings): void
    {
        $clinic_name         = self::canonical_clinic_name( $settings );
        $doctor_count        = count( App::clinicianRepository()->listAll( App::scope()->clinicId, false ) );
        $facility_type       = self::selected_facility_type();
        $facility_chosen     = self::facility_selected( $settings );
        $facility_type_valid = $facility_type !== '';
        $supports_flow       = $facility_type_valid && FacilityTypeCatalog::flow_supports_provisioning( self::current_flow() );
        $missing_now         = $facility_chosen && $facility_type_valid ? self::missing_required_steps( $settings ) : [];
        try {
            $stored_completed = (bool) $settings->get( self::COMPLETE_KEY, false );
        } catch ( \Throwable ) {
            $stored_completed = false; // An unreadable historical marker cannot establish readiness.
        }
        // Same invariant as the header banner and step indicator: the stored
        // historical flag is preserved, but the card only claims readiness
        // when the CURRENT flow genuinely satisfies it.
        $ready      = $facility_chosen
            ? ( $facility_type_valid && $supports_flow && $missing_now === [] )
            : ( $clinic_name !== '' && $doctor_count > 0 );
        $stale_note = '';
        if ( $stored_completed ) {
            $stale_note = $supports_flow
                ? ' تکمیل راه‌اندازی تاریخی (از جریان پیشین) در سوابق باقی مانده، اما نشانهٔ آمادگی جریان فعلی نیست؛ هیچ دادهٔ مستأجر یا تاریخچه‌ای حذف نشده است.'
                : ' تکمیل راه‌اندازی تاریخی (از جریان پیشین) در سوابق باقی مانده و هیچ دادهٔ مستأجر یا تاریخچه‌ای حذف نشده است.';
        }
        $unverified_stale = $stored_completed ? ' تکمیل تاریخی در سوابق باقی مانده، اما نشانهٔ آمادگی فعلی نیست.' : '';
        $finish_profile   = self::current_facility_profile();
        ?>
        <div class="card" data-cpms-finish-ready="<?php echo $ready ? '1' : '0'; ?>">
            <h2>شروع عملیات <?php echo esc_html( $finish_profile['unit'] ); ?></h2>
            <?php if ( $ready ) : ?>
                <p>🎉 همهٔ پیش‌نیازهای الزامی برآورده شده‌اند. با فشردن دکمهٔ بالا، راه‌اندازی تکمیل و وضعیت «آمادهٔ شروع عملیات» ثبت می‌شود.</p>
            <?php elseif ( $facility_chosen && ! $facility_type_valid ) : ?>
                <p style="color:#b26b00;" data-cpms-facility-config-unverified="1" data-cpms-stale-completion="<?php echo $stored_completed ? '1' : '0'; ?>">⚠️ تنظیم نوع مرکز ذخیره‌شده قابل تأیید نیست؛ آمادگی جریان فعلی اعلام نمی‌شود. لطفاً تنظیم را بررسی و دوباره ذخیره کنید.<?php echo esc_html( $unverified_stale ); ?></p>
            <?php elseif ( $facility_chosen && ! $supports_flow ) : ?>
                <p style="color:#b26b00;" data-cpms-stale-completion="<?php echo $stored_completed ? '1' : '0'; ?>">⚠️ این جریان در این ویزارد پشتیبانی نمی‌شود؛ ایجاد درمانگاه مستقل فقط با اختیار صریح مدیر ساختمان پزشکان انجام می‌شود.<?php echo esc_html( $stale_note ); ?></p>
            <?php elseif ( $facility_chosen && $missing_now !== [] ) : ?>
                <p style="color:#b26b00;" data-cpms-stale-completion="<?php echo $stored_completed ? '1' : '0'; ?>">⚠️ پیش‌نیازهای الزامی جریان فعلی برآورده نشده است: <?php echo esc_html( implode( '، ', $missing_now ) ); ?>.<?php echo esc_html( $stale_note ); ?></p>
                <?php self::render_prerequisite_links( $clinic_name, $doctor_count ); ?>
            <?php else : ?>
                <p style="color:#b26b00;">⚠️ هنوز همهٔ پیش‌نیازهای الزامی (اطلاعات <?php echo esc_html( $finish_profile['unit'] ); ?> + یک <?php echo esc_html( $finish_profile['clinician'] ); ?> فعال) برآورده نشده است.</p>
                <?php self::render_prerequisite_links( $clinic_name, $doctor_count ); ?>
            <?php endif; ?>
        </div>
        <?php
        // CPMS-20261224-059 (box A) — the finish step says plainly when the SMS
        // pattern codes are missing: login codes and reminders are not sent until
        // the codes are entered, and the link goes to the guide.
        $cpms_finish_clinic = 0;
        try {
            $cpms_finish_clinic = (int) App::scope()->clinicId;
        } catch ( \Throwable $e ) {
            $cpms_finish_clinic = 0;
        }
        SmsSetupGuideView::render_missing_warning( $cpms_finish_clinic, 'wizard' );
        self::form_tag( 'finish', 'تکمیل راه‌اندازی' );
        self::render_restart_form();
    }

    private static function render_restart_form(): void {
        ?>
        <div class="card">
            <h2>بازنشانی پیشرفت راه‌اندازی</h2>
            <p>این کار فقط مرحلهٔ راه‌اندازی را از ابتدا آغاز می‌کند. هیچ دادهٔ کلینیک، کاربر، عضویت، پزشک، بیمار، نوبت یا سابقهٔ بالینی حذف یا تغییر نمی‌کند.</p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'cpms_wizard_restart', '_wpnonce' ); ?>
                <input type="hidden" name="action" value="cpms_wizard_restart">
                <?php self::render_explicit_clinic_field(); ?>
                <p class="submit">
                    <button type="submit" class="button">شروع دوباره — فقط بازنشانی پیشرفت</button>
                </p>
            </form>
        </div>
        <?php
    }


    // ================= Facility-type onboarding (presentation only) =================

    public static function selected_facility_type(): string {
        if ( self::explicit_clinic_bound() > 0 ) {
            try {
                $stored = (string) ( App::settings()->get( 'setup.facility_type', '' ) ?? '' );
                // An explicitly selected Clinic is canonical; it never borrows
                // another Clinic's user-meta, including when no choice is saved.
                return FacilityTypeCatalog::is_valid( $stored ) ? $stored : '';
            } catch ( \Throwable ) {
                // An explicitly selected Clinic with unavailable Settings fails closed.
                return '';
            }
        }

        $uid = (int) get_current_user_id();
        if ( $uid > 0 ) {
            $v = (string) get_user_meta( $uid, 'cpms_onboarding_facility_type', true );
            if ( FacilityTypeCatalog::is_valid( $v ) ) {
                return $v;
            }
        }

        // Legacy and separate first-practice presentation fallback.
        try {
            $stored = (string) ( App::settings()->get( 'setup.facility_type', '' ) ?? '' );
            if ( FacilityTypeCatalog::is_valid( $stored ) ) {
                return $stored;
            }
        } catch ( \Throwable ) {
            $stored = ''; // Without Clinic-scoped Settings, no value is selected.
        }

        return '';
    }

    private static function selected_structure(): string {
        if ( self::explicit_clinic_bound() > 0 ) {
            try {
                $settings        = App::settings();
                $stored_facility = (string) ( $settings->get( 'setup.facility_type', '' ) ?? '' );
                if ( ! FacilityTypeCatalog::is_valid( $stored_facility ) ) {
                    return '';
                }
                $stored = (string) ( $settings->get( 'setup.facility_structure', '' ) ?? '' );
                // An empty structure means "match the Clinic's type"; it
                // cannot borrow an override from another Clinic's metadata.
                return isset( FacilityTypeCatalog::structures()[ $stored ] ) ? $stored : '';
            } catch ( \Throwable ) {
                // An explicitly selected Clinic with unavailable Settings fails closed.
                return '';
            }
        }

        $uid = (int) get_current_user_id();
        if ( $uid > 0 ) {
            $v = (string) get_user_meta( $uid, 'cpms_onboarding_structure', true );
            if ( isset( FacilityTypeCatalog::structures()[ $v ] ) ) {
                return $v;
            }
        }

        // Legacy and separate first-practice presentation fallback.
        try {
            $stored = (string) ( App::settings()->get( 'setup.facility_structure', '' ) ?? '' );
            if ( isset( FacilityTypeCatalog::structures()[ $stored ] ) ) {
                return $stored;
            }
        } catch ( \Throwable ) {
            $stored = ''; // Without Clinic-scoped Settings, no value is selected.
        }

        return '';
    }

    /**
     * Adaptive Persian presentation profile for the current selection;
     * generic legacy wording when nothing is selected. Presentation only.
     *
     * @return array{unit:string,clinician:string,clinicians:string,name_label:string}
     */
    private static function current_facility_profile(): array {
        return FacilityTypeCatalog::type_profile( self::selected_facility_type() );
    }

    /**
     * «ساختمان پزشکان» تنها راه رسیدن به نوع other است: فهرست «انواع دیگر» نوع
     * other را نشان نمی‌دهد، پس هر ارسالِ other از همان کارت می‌آید و ساختارش
     * medical_building است. مرورگرِ بدون JavaScript مقدار select را عوض نمی‌کند،
     * بنابراین همین قاعده سمت سرور اعمال می‌شود تا مقدار ذخیره‌شده با کارت یکی باشد.
     */
    private static function normalize_facility_structure( string $facility, string $structure ): string {
        if ( $facility === 'other' && $structure === '' ) {
            return 'medical_building';
        }

        return $structure;
    }

    /**
     * Pre-claim the choice lives in user meta only (no setup.* write). After the
     * first claim it is copied into that Clinic's configuration, so the wizard
     * continues with the next step instead of asking the type again.
     */
    public static function persist_first_claim_selection( int $clinic_id, int $updated_by ): bool {
        if ( $clinic_id <= 0 || $updated_by <= 0 ) {
            return false;
        }
        $facility = (string) get_user_meta( $updated_by, 'cpms_onboarding_facility_type', true );
        if ( ! FacilityTypeCatalog::is_valid( $facility ) ) {
            return false;
        }
        $structure = (string) get_user_meta( $updated_by, 'cpms_onboarding_structure', true );
        if ( $structure !== '' && ! isset( FacilityTypeCatalog::structures()[ $structure ] ) ) {
            $structure = '';
        }
        if ( $structure !== '' && ! FacilityTypeCatalog::structure_is_compatible( $facility, $structure ) ) {
            $structure = '';
        }
        $structure = self::normalize_facility_structure( $facility, $structure );
        try {
            App::settingsFactory()->forClinic( $clinic_id )->set_many(
                [
                    'setup.facility_type'      => $facility,
                    'setup.facility_structure' => $structure,
                ],
                $updated_by
            );
        } catch ( \Throwable ) {
            // The claim itself stays committed; the wizard then shows the
            // facility step once instead of continuing.
            return false;
        }

        return true;
    }

    /**
     * Where the wizard continues after the first claim: the step after the
     * facility question in the flow the claim just fixed.
     */
    public static function first_claim_redirect_url(): string {
        return self::step_url( self::nextStepId( 'facility' ) );
    }

    /**
     * Whether a facility selection is in effect or a Clinic-scoped row exists.
     * Only a successfully absent row keeps the legacy completion semantics;
     * invalid or unreadable configuration must not open that fallback.
     */
    private static function facility_selected( Settings $settings ): bool {
        if ( self::selected_facility_type() !== '' ) {
            return true;
        }

        try {
            // A row that is present but invalid is not legacy absence. If the
            // presence read itself fails, do not open the legacy completion path.
            return $settings->has_stored( 'setup.facility_type' );
        } catch ( \Throwable ) {
            return true;
        }
    }

    /**
     * Truthful current-flow completion for display (banner, finish-step
     * indicator, finish card): stored flag AND — when a facility selection
     * exists — the current flow supports provisioning and every current
     * required step is verifiably complete. The stored flag itself is never
     * erased here; evolution keeps tenant and settings history intact.
     */
    private static function current_flow_is_complete( Settings $settings ): bool {
        try {
            if ( ! (bool) $settings->get( self::COMPLETE_KEY, false ) ) {
                return false;
            }
            if ( ! self::facility_selected( $settings ) ) {
                return true;
            }
            if ( self::selected_facility_type() === '' ) {
                return false;
            }

            return FacilityTypeCatalog::flow_supports_provisioning( self::current_flow() )
                && self::missing_required_steps( $settings ) === [];
        } catch ( \Throwable ) {
            // An unreadable completion or facility setting is never readiness evidence.
            return false;
        }
    }

    /**
     * Minimum real clinicians for the CURRENT flow: multi-provider flows
     * (multi-doctor clinic and the hospital outpatient network) need at
     * least 2; the dedicated doctor practice needs 1. No other clinical
     * requirement is invented.
     */
    private static function flow_min_clinicians(): int {
        return in_array( self::current_flow(), [ 'multi_doctor_clinic', 'hospital_network' ], true ) ? 2 : 1;
    }

    private static function current_flow(): string {
        return FacilityTypeCatalog::resolve_flow( self::selected_facility_type(), self::selected_structure() );
    }

    /**
     * Wizard steps actually shown for the selected facility flow.
     * Without any facility selection the full legacy registry is shown.
     *
     * @return list<array{id:string,title:string,icon:string,required:bool}>
     */
    public static function active_steps(): array {
        if ( self::selected_facility_type() === '' ) {
            return self::steps();
        }
        $facility = self::selected_facility_type();
        $flow     = self::current_flow();
        $ids      = FacilityTypeCatalog::flow_step_ids( $flow );
        $required = FacilityTypeCatalog::flow_required_step_ids( $flow );
        $by_id    = [];
        foreach ( self::step_registry() as $step ) {
            $by_id[ $step['id'] ] = $step;
        }
        $active = [];
        foreach ( $ids as $id ) {
            if ( isset( $by_id[ $id ] ) ) {
                // Facility-aware nav/heading wording (single source of truth:
                // FacilityTypeCatalog::step_title()) — e.g. "اطلاعات مرکز درمانی"
                // for a hospital instead of the generic "اطلاعات کلینیک", or
                // "دندانپزشکان" instead of "پزشکان" for a dental clinic. Other
                // step ids keep their generic title.
                $step             = $by_id[ $id ];
                $step['required'] = in_array( $id, $required, true );
                $step['title']    = FacilityTypeCatalog::step_title( $facility, $id, $step['title'] );
                $active[]         = $step;
            }
        }

        return $active !== [] ? $active : self::steps();
    }

    public static function intended_clinicians( Settings $settings ): int {
        return max( 0, (int) ( $settings->get( 'setup.intended_clinicians', 0 ) ?? 0 ) );
    }

    /**
     * @return list<string>
     */
    public static function completed_step_ids( Settings $settings ): array {
        $raw = (string) ( $settings->get( 'setup.completed_steps', '' ) ?? '' );
        $ids = array_filter( array_map( 'trim', explode( ',', $raw ) ) );

        return array_values( array_intersect( $ids, array_column( self::step_registry(), 'id' ) ) );
    }

    public static function mark_step_completed( Settings $settings, string $step_id, int $updated_by ): void {
        if ( self::license_settings_write_blocked() ) {
            return;
        }
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return;
        }
        if ( ! in_array( $step_id, array_column( self::step_registry(), 'id' ), true ) ) {
            return;
        }
        // Read-modify-write: the merged list must be computed from a
        // verified snapshot. After a failed soft read, get() returns an
        // unverified empty default, and writing the merge after recovery
        // would silently drop previously completed steps.
        $settings->require_verified_snapshot();
        $ids = self::completed_step_ids( $settings );
        if ( ! in_array( $step_id, $ids, true ) ) {
            $ids[] = $step_id;
        }
        $settings->set( 'setup.completed_steps', implode( ',', $ids ), $updated_by );
    }

    /**
     * Completion is verified against actually saved configuration
     * (canonical Clinic name, real Locations, real clinicians/schedules),
     * never against a numeric declaration alone.
     */
    public static function step_is_complete( string $step_id, Settings $settings ): bool {
        try {
            switch ( $step_id ) {
                case 'facility':
                    return self::selected_facility_type() !== '' || FacilityTypeCatalog::is_valid( (string) ( $settings->get( 'setup.facility_type', '' ) ?? '' ) );
                case 'clinic':
                    return self::canonical_clinic_name( $settings ) !== '';
                case 'locations':
                    $clinic_id = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
                    foreach ( App::location_repository()->listForClinic( $clinic_id ) as $loc ) {
                        if ( (int) ( $loc['is_active'] ?? 0 ) === 1 && trim( (string) ( $loc['timezone'] ?? '' ) ) !== '' ) {
                            return true;
                        }
                    }

                    return false;
                case 'doctors':
                    $clinic_id = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
                    $actual    = count( App::clinicianRepository()->listAll( $clinic_id, false ) );
                    $intended  = self::intended_clinicians( $settings );
                    $flow_min  = self::flow_min_clinicians();
                    if ( $intended <= 0 ) {
                        $intended = $flow_min;
                    } elseif ( self::facility_selected( $settings ) ) {
                        // A stale intended count from a previous single-provider
                        // flow must not understate the current multi-provider
                        // flow's requirement (displayed min and validation agree).
                        $intended = max( $intended, $flow_min );
                    }

                    return $actual >= $intended;
                case 'schedules':
                    $clinic_id = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
                    foreach ( App::clinicianRepository()->listAll( $clinic_id, false ) as $clinician ) {
                        if ( (int) ( $clinician['schedule_days'] ?? 0 ) > 0 ) {
                            return true;
                        }
                    }

                    return false;
                case 'health':
                    if ( self::current_flow() === 'hospital_network' ) {
                        return (bool) $settings->get( 'setup.outpatient_only_ack', false );
                    }

                    return in_array( $step_id, self::completed_step_ids( $settings ), true );
                case 'building':
                    // Verified from the database and the run record, not from a
                    // declared number: a building name AND an explicitly designated
                    // building manager.
                    $building_summary = self::building_run_summary( $settings );
                    if ( null === $building_summary ) {
                        return false;
                    }

                    return '' !== (string) $building_summary['building_name']
                        && (int) $building_summary['building_manager_user_id'] > 0;
                case 'practices':
                    // At least one real practice Clinic, each with its own active
                    // explicitly designated manager.
                    $practice_summary = self::building_run_summary( $settings );
                    if ( null === $practice_summary || [] === $practice_summary['practices'] ) {
                        return false;
                    }
                    foreach ( $practice_summary['practices'] as $practice ) {
                        if ( [] === (array) $practice['manager_user_ids'] ) {
                            return false;
                        }
                    }

                    return true;
                case 'review':
                    return self::missing_required_steps( $settings ) === [];
                case 'finish':
                    return self::current_flow_is_complete( $settings );
                default:
                    return in_array( $step_id, self::completed_step_ids( $settings ), true );
            }
        } catch ( \Throwable ) {
            return false;
        }
    }

    /**
     * Required steps (excluding facility/review/finish) not yet verified complete.
     *
     * @return list<string> Persian step titles
     */
    public static function missing_required_steps( Settings $settings ): array {
        $required = FacilityTypeCatalog::flow_required_step_ids( self::current_flow() );
        $titles   = [];
        // Facility-aware titles (active_steps() already resolves them via
        // FacilityTypeCatalog::step_title()); self::steps() stays the
        // fallback source for any id active_steps() does not currently list.
        foreach ( self::active_steps() as $step ) {
            $titles[ $step['id'] ] = $step['title'];
        }
        foreach ( self::step_registry() as $step ) {
            if ( ! isset( $titles[ $step['id'] ] ) ) {
                $titles[ $step['id'] ] = $step['title'];
            }
        }
        $missing = [];
        foreach ( $required as $id ) {
            if ( $id === 'facility' || $id === 'review' ) {
                continue;
            }
            if ( ! self::step_is_complete( $id, $settings ) ) {
                $missing[] = $titles[ $id ] ?? $id;
            }
        }

        return $missing;
    }

    /**
     * Save the intended clinician count for the doctors step.
     * Multi-doctor flows require at least two; completion is later
     * verified against actually registered active clinicians.
     *
     * @param array<string, mixed> $post
     */
    public static function save_doctors( Settings $settings, array $post, int $updated_by ): string {
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        // Defense in depth: the same Clinic-local CONFIG gate every other
        // wizard write enforces, even when this method is called directly.
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $flow_min   = self::flow_min_clinicians();
        $clinicians = self::current_facility_profile()['clinicians'];
        $raw        = $post['intended_clinicians'] ?? null;
        $intended   = 0;
        if ( $raw === null || ! is_scalar( $raw ) || trim( (string) $raw ) === '' ) {
            if ( $flow_min >= 2 ) {
                return 'تعداد ' . $clinicians . ' موردنظر را مشخص کنید.';
            }
            $intended = 1;
        } else {
            $intended = (int) $raw;
            if ( $intended < 1 || $intended > 200 ) {
                return 'تعداد ' . $clinicians . ' باید بین ۱ تا ۲۰۰ باشد.';
            }
            if ( $intended < $flow_min ) {
                return self::current_flow() === 'hospital_network'
                    ? 'بیمارستان (فقط محدودهٔ سرپایی) یک جریان چندارائه‌دهنده است: تعداد ' . $clinicians . ' موردنظر باید دست‌کم ۲ باشد.'
                    : 'برای درمانگاه چندپزشکه، تعداد ' . $clinicians . ' موردنظر باید دست‌کم ۲ باشد.';
            }
        }

        $doctor_name = trim( (string) ( $post['doctor_name'] ?? '' ) );
        if ( $doctor_name === '' ) {
            $settings->set( 'setup.intended_clinicians', $intended, $updated_by );

            return '';
        }
        if ( mb_strlen( $doctor_name ) > 190 ) {
            return 'نام ' . self::current_facility_profile()['clinician'] . ' حداکثر ۱۹۰ کاراکتر است.';
        }
        $doctor_specialty = trim( (string) ( $post['doctor_specialty'] ?? '' ) );
        if ( $doctor_specialty === '' ) {
            $doctor_specialty = (string) ( $settings->get( 'practice.specialty', '' ) ?? '' );
        }
        $raw_location_ids    = $post['doctor_location_ids'] ?? [];
        $doctor_location_ids = [];
        if ( is_array( $raw_location_ids ) ) {
            foreach ( $raw_location_ids as $candidate ) {
                if ( is_scalar( $candidate ) && (int) $candidate > 0 ) {
                    $doctor_location_ids[] = (int) $candidate;
                }
            }
        }

        // The clinician row and the intended count are one transition: a refusal
        // or a failure rolls back whatever part of the step already ran, so a
        // half-saved doctors step is not reported as saved.
        try {
            App::db()->transactional(
                function () use ( $updated_by, $settings, $doctor_name, $doctor_specialty, $intended, $doctor_location_ids ): void {
                    $result = App::management_portal_service()->register_clinician(
                        $updated_by,
                        $settings->clinicId(),
                        $doctor_name,
                        $doctor_specialty,
                        0,
                        $doctor_location_ids
                    );
                    if ( ! (bool) ( $result['ok'] ?? false ) ) {
                        throw new \RuntimeException( (string) ( $result['message'] ?? '' ) );
                    }
                    $settings->set( 'setup.intended_clinicians', $intended, $updated_by );
                }
            );
        } catch ( \Throwable $e ) {
            $message = trim( $e->getMessage() );

            return $message !== ''
                ? $message
                : 'ثبت ' . self::current_facility_profile()['clinician'] . ' انجام نشد؛ هیچ تغییری ثبت نشد.';
        }

        return '';
    }

    /** Pre-bootstrap first screen: facility question only; POST-only, nonce + manage_options, user-meta presentation state (no Clinic write). */
    public static function save_facility_selection(): void {
        if ( ! current_user_can( 'manage_options' )
            || ! isset( $_POST['_wpnonce'] )
            || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'cpms_wizard_facility' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        ) {
            wp_die( 'اعتبارسنجی ناموفق', 403 );
        }
        $facility = isset( $_POST['facility_type'] ) ? sanitize_key( wp_unslash( $_POST['facility_type'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! FacilityTypeCatalog::is_valid( $facility ) ) {
            wp_die( 'نوع مرکز نامعتبر است', 400 );
        }
        $structure = isset( $_POST['structure'] ) ? sanitize_key( wp_unslash( $_POST['structure'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( $structure !== '' && ! isset( FacilityTypeCatalog::structures()[ $structure ] ) ) {
            wp_die( 'ساختار نامعتبر است', 400 );
        }
        $structure = self::normalize_facility_structure( $facility, $structure );
        if ( ! FacilityTypeCatalog::structure_is_compatible( $facility, $structure ) ) {
            wp_die( esc_html( FacilityTypeCatalog::structure_incompatibility_message( $facility, $structure ) ), 400 );
        }
        $uid = (int) get_current_user_id();
        update_user_meta( $uid, 'cpms_onboarding_facility_type', $facility );
        update_user_meta( $uid, 'cpms_onboarding_structure', $structure );
        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
        exit;
    }

    private static function render_facility_first_screen(): void {
        ?>
        <div class="wrap" dir="rtl">
            <h1>راه‌اندازی</h1>
            <?php self::render_facility_picker_form( admin_url( 'admin-post.php' ), 'cpms_wizard_facility', 'cpms_wizard_facility', 'ادامه' ); ?>
        </div>
        <?php
    }

    private static function render_facility_picker_form( string $action_url, string $action, string $nonce_action, string $submit ): void {
        // Compatibility policy (single source of truth: FacilityTypeCatalog)
        // is enforced in the UI and again by server validation. Without JS
        // the incompatible options stay disabled for the current selection;
        // the server never trusts the submitted combination.
        $picker_type    = self::selected_facility_type();
        $structure_keys = array_keys( FacilityTypeCatalog::structures() );
        $policy         = [];
        foreach ( array_merge( [ '' ], array_column( FacilityTypeCatalog::all(), 'id' ) ) as $tid ) {
            $blocked = [];
            foreach ( $structure_keys as $sk ) {
                if ( ! FacilityTypeCatalog::structure_is_compatible( $tid, $sk ) ) {
                    $blocked[] = $sk;
                }
            }
            if ( $blocked !== [] ) {
                $policy[ $tid ] = $blocked;
            }
        }
        ?>
        <div class="card" style="max-width:900px;">
            <h2>چه نوع مرکز یا مجموعه درمانی می‌خواهید راه‌اندازی کنید؟</h2>
            <p class="description">نوع مرکز فقط شیوهٔ نمایش و پیکربندی راه‌اندازی را مشخص می‌کند و به‌تنهایی هیچ مجوزی ایجاد نمی‌کند. نام واقعی مرکز با مرز داخلی مجموعه یکسان نیست.</p>
            <form method="post" action="<?php echo esc_url( $action_url ); ?>">
                <?php wp_nonce_field( $nonce_action, '_wpnonce' ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
                <?php
                if ( $action === 'cpms_wizard_save' ) {
                    echo '<input type="hidden" name="step" value="facility">';
                    self::render_explicit_clinic_field();
                }
                ?>
                <fieldset>
                    <legend class="screen-reader-text">چه نوع مرکز یا مجموعه درمانی می‌خواهید راه‌اندازی کنید؟</legend>
                    <div class="cpms-cards cpms-facility-cards">
                        <?php foreach ( self::primary_facility_choices() as $primary ) : ?>
                            <?php
                            $primary_selected = self::selected_facility_type() === $primary['facility_type']
                                && self::selected_structure() === $primary['structure'];
                            $primary_type     = FacilityTypeCatalog::find( $primary['facility_type'] );
                            ?>
                            <label class="cpms-card cpms-facility-card" data-cpms-facility-card="<?php echo esc_attr( $primary['key'] ); ?>" data-cpms-facility-type="<?php echo esc_attr( $primary['facility_type'] ); ?>" data-cpms-facility-structure="<?php echo esc_attr( $primary['structure'] ); ?>">
                                <input type="radio" name="facility_type" value="<?php echo esc_attr( $primary['facility_type'] ); ?>" required <?php checked( $primary_selected ); ?>>
                                <span class="cpms-facility-card-title"><?php echo esc_html( $primary['title'] ); ?></span>
                                <span class="screen-reader-text cpms-facility-card-label"><?php echo esc_html( $primary_type !== null ? $primary_type['label'] : '' ); ?></span>
                                <span class="cpms-facility-card-hint"><?php echo esc_html( $primary['hint'] ); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <details class="cpms-facility-more">
                        <summary>انواع دیگر</summary>
                        <?php foreach ( self::secondary_facility_types() as $t ) : ?>
                            <label style="display:block;padding:10px;border:1px solid #dcdcde;margin:6px 0;min-height:44px;box-sizing:border-box;">
                                <input type="radio" name="facility_type" value="<?php echo esc_attr( $t['id'] ); ?>" required <?php checked( self::selected_facility_type(), $t['id'] ); ?>>
                                <?php echo esc_html( $t['label'] ); ?>
                            </label>
                        <?php endforeach; ?>
                    </details>
                </fieldset>
                <p><label for="cpms_structure">ساختار مجموعه</label>
                <select id="cpms_structure" name="structure" style="max-width:100%;" data-cpms-structure-policy="<?php echo esc_attr( (string) wp_json_encode( $policy ) ); ?>">
                    <option value="">متناسب با نوع مرکز</option>
                    <?php foreach ( FacilityTypeCatalog::structures() as $k => $label ) : ?>
                        <option value="<?php echo esc_attr( $k ); ?>" <?php selected( self::selected_structure(), $k ); ?> <?php disabled( ! FacilityTypeCatalog::structure_is_compatible( $picker_type, $k ) ); ?>><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                </select></p>
                <p class="description">ساختار باید با نوع مرکز سازگار باشد: بیمارستان فقط با ساختار «بیمارستان یا شبکهٔ درمانی» (یا «متناسب با نوع مرکز») راه‌اندازی می‌شود تا گام سلامت و تأیید «فقط سرپایی» هرگز حذف نشود؛ ساختار «بیمارستان یا شبکهٔ درمانی» نیز فقط برای نوع بیمارستان قابل انتخاب است. اعتبارسنجی سمت سرور مستقل از این فرم انجام می‌شود.</p>
                <p class="submit"><button type="submit" class="button button-primary button-large"><?php echo esc_html( $submit ); ?></button></p>
            </form>
        </div>
        <script>
        (function () {
            var sel = document.getElementById('cpms_structure');
            if (!sel || !sel.getAttribute('data-cpms-structure-policy')) { return; }
            var policy = JSON.parse(sel.getAttribute('data-cpms-structure-policy'));
            function applyPolicy() {
                var checked = document.querySelector('input[name="facility_type"]:checked');
                var blocked = checked ? (policy[checked.value] || []) : (policy[''] || []);
                Array.prototype.forEach.call(sel.options, function (opt) {
                    if (opt.value === '') { opt.disabled = false; return; }
                    opt.disabled = blocked.indexOf(opt.value) !== -1;
                });
                var current = sel.options[sel.selectedIndex];
                if (current && current.disabled) { sel.value = ''; }
                Array.prototype.forEach.call(document.querySelectorAll('.cpms-facility-card'), function (card) {
                    card.classList.toggle('is-selected', !!card.querySelector('input[name="facility_type"]:checked'));
                });
            }
            Array.prototype.forEach.call(document.querySelectorAll('input[name="facility_type"]'), function (radio) {
                radio.addEventListener('change', function () {
                    var card = radio.closest('.cpms-facility-card');
                    if (card) {
                        // کارتِ اصلی ساختارِ خودش را انتخاب می‌کند (ساختمان پزشکان = medical_building).
                        sel.value = card.getAttribute('data-cpms-facility-structure') || '';
                    } else {
                        // انتخاب از «انواع دیگر» ساختار را به «متناسب با نوع مرکز» برمی‌گرداند.
                        sel.value = '';
                    }
                    applyPolicy();
                });
            });
            applyPolicy();
        }());
        </script>
        <?php
    }

    /**
     * سه انتخابِ نخستِ ویزارد: مطب، درمانگاه، ساختمان پزشکان.
     *
     * Presentation only: این فهرست نه مجوز می‌دهد و نه مرز مجموعه را عوض می‌کند.
     * نگاشت به کاتالوگ: مطب = doctor_practice، درمانگاه = general_clinic،
     * ساختمان پزشکان = other با ساختار medical_building (تنها ساختاری که جریان
     * ساختمان پزشکان را فعال می‌کند).
     *
     * @return list<array{key:string,title:string,hint:string,facility_type:string,structure:string}>
     */
    private static function primary_facility_choices(): array {
        return [
            [
                'key'           => 'practice',
                'title'         => 'مطب',
                'hint'          => 'اگر خودتان — تنها یا با یک همکار — بیماران را در مطب ویزیت می‌کنید.',
                'facility_type' => 'doctor_practice',
                'structure'     => '',
            ],
            [
                'key'           => 'clinic',
                'title'         => 'درمانگاه',
                'hint'          => 'اگر چند پزشک در یک درمانگاه مشترک ویزیت می‌کنند و پذیرش و منشی دارید.',
                'facility_type' => 'general_clinic',
                'structure'     => '',
            ],
            [
                'key'           => 'building',
                'title'         => 'ساختمان پزشکان',
                'hint'          => 'اگر چند مطب مستقل در یک ساختمان کار می‌کنند و هر مطب مدیریت خودش را دارد.',
                'facility_type' => 'other',
                'structure'     => 'medical_building',
            ],
        ];
    }

    /**
     * باقیِ انواع کاتالوگ برای بخش «انواع دیگر»؛ همان ۱۲ رادیوی قبلی بدون تکرار.
     *
     * @return list<array{id:string,label:string,flow:string}>
     */
    private static function secondary_facility_types(): array {
        $primary_ids = array_column( self::primary_facility_choices(), 'facility_type' );
        $rest        = [];
        foreach ( FacilityTypeCatalog::all() as $type ) {
            if ( in_array( $type['id'], $primary_ids, true ) ) {
                continue;
            }
            $rest[] = $type;
        }

        return $rest;
    }

    private static function render_flow_summary(): void {
        $facility = self::selected_facility_type();
        if ( $facility === '' ) {
            return;
        }
        $flow = self::current_flow();
        $type = FacilityTypeCatalog::find( $facility );
        ?>
        <div class="card" data-cpms-onboarding-flow="<?php echo esc_attr( $flow ); ?>" style="max-width:900px;">
            <h2><?php echo esc_html( $type['label'] ?? '' ); ?></h2>
            <ol>
                <?php
                foreach ( FacilityTypeCatalog::flow_steps( $flow ) as $st ) {
                    echo '<li>' . esc_html( $st ) . '</li>';
                }
                ?>
            </ol>
            <?php
            $guidance = FacilityTypeCatalog::type_profile( $facility )['guidance'];
            if ( $guidance !== '' ) :
                ?>
                <p class="description" data-cpms-facility-guidance="<?php echo esc_attr( $facility ); ?>"><?php echo esc_html( $guidance ); ?></p>
            <?php endif; ?>
            <?php if ( $flow === 'hospital_network' ) : ?>
                <div class="notice notice-warning inline" data-cpms-inpatient-unsupported="1"><p>بخش بستری و سامانهٔ جامع بیمارستانی پشتیبانی نمی‌شود؛ این راه‌اندازی فقط درمانگاه‌ها و فرایندهای سرپایی را پوشش می‌دهد.</p></div>
            <?php endif; ?>
            <?php if ( $flow === 'medical_building' && FacilityTypeCatalog::flow_supports_provisioning( $flow ) ) : ?>
                <div class="notice notice-info inline" data-cpms-building-provisioning-open="1"><p>ساختمان پزشکان در همین ویزارد راه‌اندازی می‌شود. در گام‌های بعد نام ساختمان پزشکان و مدیر آن را ثبت می‌کنید، سپس هر مطب را با نام، تخصص و مدیر خودش می‌سازید. اختیار این کار با مدیر وردپرسی است که همین راه‌اندازی را اجرا می‌کند و عضویت فعال و مجوز پیکربندی همین مطب را دارد؛ مدیر ساختمان پزشکان و مدیر هر مطب صریحاً تعیین می‌شوند و هیچ‌کدام دسترسی بالینی، مالی یا پروندهٔ بیمار نمی‌گیرند. هر مطب یک درمانگاه مستقل با مرز دادهٔ جداگانه است و تا فعال‌سازی نهایی پذیرش نوبت ندارد. فهرست و چرخهٔ عمر ساختمان‌های پزشکان و درمانگاه‌ها: <a href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-organizations' ) ); ?>">مدیریت ساختمان پزشکان و درمانگاه‌ها</a>.</p></div>
            <?php elseif ( $flow === 'medical_building' ) : ?>
                <div class="notice notice-info inline" data-cpms-multi-clinic-blocked="1"><p>ایجاد درمانگاه مستقل فقط با عضویت صریح مدیر ساختمان پزشکان و در محدودهٔ همان ساختمان پزشکان مجاز است؛ این اختیار دسترسی بالینی یا مالی ایجاد نمی‌کند. ایجاد درمانگاه: <a href="<?php echo esc_url( admin_url( 'admin.php?page=cpms-organizations' ) ); ?>">مدیریت ساختمان پزشکان و درمانگاه‌ها</a>.</p></div>
            <?php endif; ?>
            <?php if ( in_array( $flow, FacilitySetupService::FLOWS, true ) ) : ?>
                <div class="notice notice-info inline" data-cpms-org-facility-journey="1"><p>راه‌اندازی چنددرمانگاهیِ ساختمان پزشکان (ساختمان‌ها، درمانگاه‌ها، مدیر هر درمانگاه، اتاق‌ها، پزشکان، برنامهٔ هفتگی، سیاست رزرو، بازبینی و فعال‌سازی) با اختیار صریح مدیر ساختمان پزشکان انجام می‌شود: <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . FacilitySetupPage::PAGE ) ); ?>">راه‌اندازی مرکز چنددرمانگاهی</a></p></div>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_facility( Settings $settings ): void {
        // The stored Clinic-scoped choice is only read here; GET never writes.
        $stored = (string) ( $settings->get( 'setup.facility_type', '' ) ?? '' );
        if ( FacilityTypeCatalog::is_valid( $stored ) && self::selected_facility_type() === '' ) {
            echo '<p class="description" data-cpms-stored-facility="' . esc_attr( $stored ) . '"></p>';
        }
        self::render_facility_picker_form( admin_url( 'admin-post.php' ), 'cpms_wizard_save', 'cpms_wizard_save', 'ذخیره و ادامه' );
        // The picker posts hidden action cpms_wizard_save only when used inside the wizard step:
        ?>
        <p class="description">پس از انتخاب، گام‌های راه‌اندازی متناسب با نوع مرکز نمایش داده می‌شوند و پیشرفت ذخیره‌شده قابل ادامه است.</p>
        <?php
    }

    public static function save_facility( Settings $settings, array $post, int $updated_by ): string {
        // Defense in depth: the same Clinic-local CONFIG gate every other
        // wizard write enforces (the pre-bootstrap entry point is the
        // separate manage_options + nonce handler save_facility_selection).
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $facility = isset( $post['facility_type'] ) && is_string( $post['facility_type'] ) ? sanitize_key( $post['facility_type'] ) : '';
        if ( ! FacilityTypeCatalog::is_valid( $facility ) ) {
            return 'نوع مرکز نامعتبر است.';
        }
        $structure = isset( $post['structure'] ) && is_string( $post['structure'] ) ? sanitize_key( $post['structure'] ) : '';
        if ( $structure !== '' && ! isset( FacilityTypeCatalog::structures()[ $structure ] ) ) {
            return 'ساختار مجموعه نامعتبر است.';
        }
        $structure = self::normalize_facility_structure( $facility, $structure );
        // Compatibility policy (same source of truth as the picker UI):
        // a hospital can never be downgraded to a flow that would skip the
        // outpatient-only disclosure/health step/acknowledgment, and the
        // hospital-network structure is reserved for the hospital type.
        if ( ! FacilityTypeCatalog::structure_is_compatible( $facility, $structure ) ) {
            return FacilityTypeCatalog::structure_incompatibility_message( $facility, $structure );
        }
        // The previous selection decides the acknowledgment reset below, so
        // it must come from a verified snapshot — never from unverified
        // defaults after a failed read.
        $settings->require_verified_snapshot();
        $prev_type      = (string) ( $settings->get( 'setup.facility_type', '' ) ?? '' );
        $prev_structure = (string) ( $settings->get( 'setup.facility_structure', '' ) ?? '' );
        // Safe configuration evolution: the selection may be revisited at
        // any time (including after completion — the established acceptance
        // journey evolves a finished practice setup into a multi-doctor
        // clinic). Evolution writes ONLY Clinic-scoped presentation/config
        // keys and this admin's user-meta; tenant rows (Clinic/Location/
        // Membership/Clinician) are never touched, completion markers are
        // never silently deleted, and invalid input never writes anything.
        // One atomic transition: the new selection and the acknowledgment
        // reset commit together or not at all, so a failure between writes
        // can never leave a new facility selection governed by the previous
        // selection's (possibly hospital) acknowledgment.
        $facility_writes = [
            'setup.facility_type'      => $facility,
            'setup.facility_structure' => $structure,
        ];
        if ( $prev_type !== $facility || $prev_structure !== $structure ) {
            // Stale-acknowledgment prevention: the outpatient-only
            // acknowledgment is bound to the concrete type/structure
            // selection; on any change it must be freshly re-affirmed.
            // Config-scope only — clinical, financial and tenant history
            // are preserved untouched.
            $facility_writes['setup.outpatient_only_ack'] = false;
        }
        $settings->set_many( $facility_writes, $updated_by );
        if ( $updated_by > 0 ) {
            update_user_meta( $updated_by, 'cpms_onboarding_facility_type', $facility );
            update_user_meta( $updated_by, 'cpms_onboarding_structure', $structure );
        }
        return '';
    }

    /** بیشترین تعداد مکانی که این گام می‌سازد؛ بیش از آن از صفحهٔ مکان‌ها مدیریت می‌شود. */
    private const MAX_WIZARD_LOCATIONS = 5;

    /**
     * مکان‌های همین مرکز، اصلی اول. فقط مکان‌های فعال شمرده می‌شوند تا شمارهٔ
     * جایگاه‌ها با آنچه کاربر می‌بیند یکی باشد.
     *
     * @return list<array<string, mixed>>
     */
    private static function active_locations_in_order( int $clinic_id ): array {
        $active = [];
        foreach ( App::location_repository()->listForClinic( $clinic_id ) as $location ) {
            if ( (int) ( $location['is_active'] ?? 0 ) === 1 ) {
                $active[] = $location;
            }
        }
        usort(
            $active,
            static function ( array $a, array $b ): int {
                $primary = (int) ( $b['is_primary'] ?? 0 ) <=> (int) ( $a['is_primary'] ?? 0 );
                if ( $primary !== 0 ) {
                    return $primary;
                }

                return (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 );
            }
        );

        return $active;
    }

    private static function render_locations(): void {
        $can = ClinicianAdminPage::can_current_user_access_page();
        ?>
        <div class="card">
            <h2>مکان‌ها</h2>
            <p>چند مکان دارید؟ تعداد را بنویسید و نام هر مکان را همین‌جا وارد کنید. مکان اصلی فقط نامش تغییر می‌کند و فعال می‌ماند.</p>
            <?php if ( $can ) : ?>
                <p><a class="button" href="<?php echo esc_url( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-locations' ) ) ); ?>">مدیریت کامل مکان‌ها، آدرس و منطقهٔ زمانی</a></p>
            <?php else : ?>
                <div class="notice notice-warning inline"><p>برای ثبت مکان‌ها، عضویت فعال در همین مرکز و مجوز پیکربندی لازم است؛ فرم بدون مجوز نمایش داده نمی‌شود.</p></div>
            <?php endif; ?>
        </div>
        <?php
        if ( ! $can ) {
            // The step keeps a way forward: the save is refused server-side, and
            // the manager passes the step instead of meeting a dead end.
            self::form_tag( 'locations', 'ادامه' );
            return;
        }
        ?>
        <?php
        $clinic_id = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
        $existing  = self::active_locations_in_order( $clinic_id );
        $count     = max( 1, min( self::MAX_WIZARD_LOCATIONS, count( $existing ) ) );
        $timezone  = self::clinic_timezone_for_new_locations( $existing );
        self::open_step_form( 'locations' );
        ?>
        <div class="card">
            <p>
                <label for="cpms_locations_count">تعداد مکان‌ها</label>
                <input type="number" id="cpms_locations_count" name="locations_count" min="1" max="<?php echo esc_attr( (string) self::MAX_WIZARD_LOCATIONS ); ?>" value="<?php echo esc_attr( (string) $count ); ?>" style="max-width:100%;">
            </p>
            <p class="description">تا <?php echo esc_html( PersianDigits::format_int( self::MAX_WIZARD_LOCATIONS ) ); ?> مکان از همین‌جا ساخته می‌شود؛ برای بیشتر از آن از صفحهٔ مکان‌ها استفاده کنید. مکان‌های تازه با منطقهٔ زمانی «<?php echo esc_html( $timezone ); ?>» ساخته می‌شوند و آدرس و تلفن آن‌ها بعداً در صفحهٔ مکان‌ها کامل می‌شود.</p>
            <?php for ( $slot = 1; $slot <= self::MAX_WIZARD_LOCATIONS; $slot++ ) : ?>
                <?php $current = $existing[ $slot - 1 ] ?? null; ?>
                <p>
                    <label for="cpms_location_name_<?php echo esc_attr( (string) $slot ); ?>">
                        نام مکان <?php echo esc_html( PersianDigits::format_int( $slot ) ); ?><?php echo $slot === 1 ? ' (اصلی)' : ''; ?>
                    </label>
                    <input type="text" id="cpms_location_name_<?php echo esc_attr( (string) $slot ); ?>" name="location_name[<?php echo esc_attr( (string) $slot ); ?>]" class="regular-text" maxlength="190" value="<?php echo esc_attr( (string) ( $current['name'] ?? '' ) ); ?>">
                </p>
            <?php endfor; ?>
            <p class="description">فقط مکان‌های ۱ تا «تعداد مکان‌ها» ذخیره می‌شوند و نام‌های خالی نادیده گرفته می‌شوند؛ ذخیرهٔ دوباره با همین تعداد، مکان تکراری نمی‌سازد.</p>
            <?php self::submit_step_form( 'locations', 'ذخیره و ادامه' ); ?>
        </div>
        <?php
        self::close_step_form();
    }

    /**
     * منطقهٔ زمانی مکان‌های تازه: همان منطقهٔ مکان اصلی، و اگر نبود منطقهٔ زمانی
     * همین مرکز. انتخاب صریح در صفحهٔ مکان‌ها می‌ماند.
     *
     * @param list<array<string, mixed>> $existing
     */
    private static function clinic_timezone_for_new_locations( array $existing ): string {
        foreach ( $existing as $location ) {
            $tz = (string) ( $location['timezone'] ?? '' );
            if ( $tz !== '' && in_array( $tz, timezone_identifiers_list(), true ) ) {
                return $tz;
            }
        }
        try {
            $tz = App::settings()->clinicTimezone();
            if ( in_array( $tz, timezone_identifiers_list(), true ) ) {
                return $tz;
            }
        } catch ( \Throwable ) {
            // بدون پیکربندی خواندنی، منطقهٔ زمانی پیش‌فرض پایین به کار می‌رود.
            $tz = '';
        }

        return 'Asia/Tehran';
    }

    /**
     * ذخیرهٔ گام مکان‌ها: جایگاه‌ها به ترتیب به مکان‌های موجود نگاشت می‌شوند
     * (تغییر نام) و مقدار اضافه با LocationService::createLocation ساخته می‌شود.
     * همهٔ نوشتن‌ها یک تراکنش‌اند؛ خطا هیچ‌کدام را باقی نمی‌گذارد.
     *
     * @param array<string, mixed> $post
     */
    public static function save_locations( Settings $settings, array $post, int $updated_by ): string {
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $raw_count = $post['locations_count'] ?? null;
        if ( ! is_scalar( $raw_count ) || trim( (string) $raw_count ) === '' ) {
            return 'تعداد مکان‌ها را مشخص کنید.';
        }
        $count = (int) $raw_count;
        if ( $count < 1 || $count > self::MAX_WIZARD_LOCATIONS ) {
            return 'تعداد مکان‌ها باید بین ۱ تا ' . PersianDigits::format_int( self::MAX_WIZARD_LOCATIONS ) . ' باشد.';
        }
        $raw_names = $post['location_name'] ?? [];
        if ( ! is_array( $raw_names ) ) {
            return 'نام مکان‌ها نامعتبر است.';
        }
        $wanted = [];
        for ( $slot = 1; $slot <= $count; $slot++ ) {
            $name = isset( $raw_names[ $slot ] ) && is_scalar( $raw_names[ $slot ] ) ? trim( (string) $raw_names[ $slot ] ) : '';
            if ( $name === '' ) {
                return 'نام مکان ' . PersianDigits::format_int( $slot ) . ' الزامی است.';
            }
            if ( mb_strlen( $name ) > 190 ) {
                return 'نام مکان ' . PersianDigits::format_int( $slot ) . ' حداکثر ۱۹۰ کاراکتر است.';
            }
            $wanted[ $slot ] = $name;
        }

        try {
            $scope     = ScopeContext::tryGet() ?? App::scope();
            $clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
        } catch ( \Throwable ) {
            return 'زمینهٔ مرکز معتبر یافت نشد.';
        }
        if ( $clinic_id <= 0 ) {
            return 'زمینهٔ مرکز نامعتبر است.';
        }

        $existing = self::active_locations_in_order( $clinic_id );
        $timezone = self::clinic_timezone_for_new_locations( $existing );

        try {
            App::db()->transactional(
                static function () use ( $wanted, $existing, $clinic_id, $updated_by, $timezone ): void {
                    $next_suffix = count( $existing ) + 1;
                    foreach ( $wanted as $slot => $name ) {
                        $current = $existing[ $slot - 1 ] ?? null;
                        if ( $current !== null ) {
                            App::location_service()->rename_location_name( $updated_by, $clinic_id, (int) ( $current['id'] ?? 0 ), $name );
                            continue;
                        }
                        $slug = 'place-' . $next_suffix;
                        while ( App::location_repository()->findBySlug( $clinic_id, $slug ) !== null ) {
                            $next_suffix++;
                            $slug = 'place-' . $next_suffix;
                        }
                        $next_suffix++;
                        App::location_service()->createLocation(
                            $updated_by,
                            $clinic_id,
                            [
                                'name'     => $name,
                                'slug'     => $slug,
                                'timezone' => $timezone,
                            ]
                        );
                    }
                }
            );
        } catch ( LocationException $e ) {
            $fields = $e->getData()['fields'] ?? [];
            if ( is_array( $fields ) && $fields !== [] ) {
                $first = reset( $fields );

                return is_string( $first ) ? $first : 'ذخیرهٔ مکان‌ها انجام نشد.';
            }

            return $e->getMessage() !== '' ? $e->getMessage() : 'ذخیرهٔ مکان‌ها انجام نشد.';
        } catch ( \Throwable ) {
            return 'ذخیرهٔ مکان‌ها انجام نشد؛ هیچ تغییری ثبت نشد.';
        }

        return '';
    }

    // ================= Save / actions =================

    /**
     * Pack 4 — the login account of a doctor who is already registered.
     *
     * Two actions, both linking the EXISTING clinician row without adding a
     * second one: «این پزشک خودم هستم» links the acting manager (the id is read
     * on the server, not from the form) and writes no role or membership,
     * and «ساخت حساب ورود» creates one cpms_doctor account through the same
     * account path the doctors page uses and links it. A repeat submit changes
     * nothing; a refusal leaves the row it refused untouched.
     *
     * @return string empty string on success, a Persian message otherwise
     */
    public static function save_doctor_account( Settings $settings, array $post, int $updated_by ): string { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ساخت حساب ورود در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $action = isset( $post['wizard_doctor_action'] ) && is_scalar( $post['wizard_doctor_action'] ) ? (string) $post['wizard_doctor_action'] : '';
        if ( ! in_array( $action, [ 'self', 'account' ], true ) ) {
            return 'نوع درخواست حساب ورود نامعتبر است.';
        }
        $clinician_id = isset( $post['clinician_id'] ) && is_scalar( $post['clinician_id'] ) ? (int) $post['clinician_id'] : 0;
        if ( $clinician_id <= 0 ) {
            return 'این مورد برای حساب ورود معتبر نیست.';
        }
        $clinic_id = (int) $settings->clinicId();
        $label     = self::current_facility_profile()['clinician'];
        $clinician = App::clinicianRepository()->findForClinic( $clinician_id, $clinic_id );
        if ( $clinician === null ) {
            return 'این ' . $label . ' در همین مطب یافت نشد.';
        }
        if ( (int) ( $clinician['is_active'] ?? 0 ) !== 1 ) {
            return 'این ' . $label . ' غیرفعال است؛ حساب ورود برای ردیف غیرفعال ساخته نمی‌شود.';
        }
        $linked_user_id = (int) ( $clinician['wp_user_id'] ?? 0 );

        if ( $action === 'self' ) {
            if ( $linked_user_id > 0 ) {
                return $linked_user_id === $updated_by ? '' : 'این ' . $label . ' قبلاً به حساب دیگری متصل است.';
            }
            if ( $updated_by <= 0 || PatientAccountPolicy::is_patient_account( $updated_by ) ) {
                return 'حساب کاربری شما برای این پیوند قابل استفاده نیست.';
            }
            try {
                App::db()->transactional(
                    static function () use ( $clinician_id, $clinic_id, $updated_by ): void {
                        App::clinicianRepository()->updateForClinic( $clinician_id, $clinic_id, [ 'wp_user_id' => $updated_by ], true );
                        App::audit()->log(
                            'CLINICIAN_UPDATED',
                            [
                                'wp_user_id' => $updated_by,
                                'role'       => 'clinic_admin',
                            ],
                            'clinician',
                            $clinician_id,
                            null,
                            null,
                            [
                                'op'         => 'clinician_self_link',
                                'wp_user_id' => $updated_by,
                            ],
                            [],
                            $clinic_id
                        );
                    }
                );
            } catch ( \Throwable ) {
                return 'پیوند حساب انجام نشد؛ هیچ تغییری ثبت نشد.';
            }

            return '';
        }

        if ( $linked_user_id > 0 ) {
            return 'این ' . $label . ' قبلاً حساب ورود دارد.';
        }
        $username = isset( $post['account_username'] ) && is_scalar( $post['account_username'] ) ? sanitize_user( (string) $post['account_username'], true ) : '';
        if ( $username === '' || ! validate_username( $username ) ) {
            return 'نام کاربری معتبر الزامی است (حروف، اعداد، _ و -).';
        }
        $display_name = isset( $post['account_display_name'] ) && is_scalar( $post['account_display_name'] ) ? trim( (string) $post['account_display_name'] ) : '';
        if ( $display_name === '' ) {
            $display_name = trim( (string) ( $clinician['full_name'] ?? '' ) );
        }
        if ( $display_name === '' ) {
            return 'نام نمایشی الزامی است.';
        }
        $email = isset( $post['account_email'] ) && is_scalar( $post['account_email'] ) ? sanitize_email( (string) $post['account_email'] ) : '';
        if ( $email === '' || ! is_email( $email ) ) {
            return 'ایمیل معتبر الزامی است.';
        }
        if ( get_user_by( 'login', $username ) instanceof \WP_User ) {
            return 'این نام کاربری قبلاً استفاده شده است.';
        }
        if ( get_user_by( 'email', $email ) instanceof \WP_User ) {
            return 'این ایمیل قبلاً برای حساب دیگری استفاده شده است.';
        }

        $generated   = '';
        $provisioned = null;
        try {
            App::db()->transactional(
                static function () use ( $clinic_id, $clinician_id, $updated_by, $username, $display_name, $email, &$generated, &$provisioned ): void {
                    $created = StaffManagementPage::upsertUser(
                        [
                            'mode'         => 'create',
                            'clinic_id'    => $clinic_id,
                            'username'     => $username,
                            'display_name' => $display_name,
                            'email'        => $email,
                            'role'         => RolesAndCapabilities::ROLE_DOCTOR,
                            'password'     => '',
                        ],
                        $updated_by
                    );
                    if ( (string) ( $created['error'] ?? '' ) !== '' ) {
                        throw new \RuntimeException( (string) $created['error'] );
                    }
                    $user_id = (int) ( $created['user_id'] ?? 0 );
                    if ( $user_id <= 0 ) {
                        throw new \RuntimeException( 'ساخت حساب ورود انجام نشد؛ هیچ تغییری ثبت نشد.' );
                    }
                    $generated   = (string) ( $created['generated'] ?? '' );
                    $provisioned = [
                        'id'    => $user_id,
                        'login' => $username,
                        'email' => $email,
                    ];
                    try {
                        App::clinicianRepository()->updateForClinic( $clinician_id, $clinic_id, [ 'wp_user_id' => $user_id ], true );
                    } catch ( \RuntimeException ) {
                        throw new \RuntimeException( 'این کاربر وردپرس قبلاً به پزشک دیگری متصل است؛ هیچ حسابی ساخته نشد.' );
                    }
                    App::audit()->log(
                        'CLINICIAN_UPDATED',
                        [
                            'wp_user_id' => $updated_by,
                            'role'       => 'clinic_admin',
                        ],
                        'clinician',
                        $clinician_id,
                        null,
                        null,
                        [
                            'op'         => 'clinician_account_link',
                            'wp_user_id' => $user_id,
                        ],
                        [],
                        $clinic_id
                    );
                }
            );
        } catch ( \RuntimeException $e ) {
            if ( is_array( $provisioned ) ) {
                UserCacheRollback::invalidate( [ $provisioned ] );
            }
            $message = trim( $e->getMessage() );

            return $message !== '' ? $message : 'ساخت حساب ورود انجام نشد؛ هیچ تغییری ثبت نشد.';
        } catch ( \Throwable ) {
            if ( is_array( $provisioned ) ) {
                UserCacheRollback::invalidate( [ $provisioned ] );
            }

            return 'ساخت حساب ورود انجام نشد؛ هیچ تغییری ثبت نشد.';
        }

        if ( $generated !== '' ) {
            set_transient(
                self::PASSWORD_NOTICE_PREFIX . $updated_by,
                'حساب ورود ساخته و به همین ' . $label . ' متصل شد. رمز یک‌بارهٔ حساب: ' . $generated
                . ' (این رمز فقط همین حالا و فقط برای شما نمایش داده می‌شود — آن را به ' . $label . ' بدهید.)',
                90
            );
        }

        return '';
    }

    /** The one-time password written by save_doctor_account() for the acting manager, then removed. */
    public static function take_password_notice(): string {
        $user_id = (int) get_current_user_id();
        if ( $user_id <= 0 ) {
            return '';
        }
        $message = get_transient( self::PASSWORD_NOTICE_PREFIX . $user_id );
        if ( $message === false ) {
            return '';
        }
        delete_transient( self::PASSWORD_NOTICE_PREFIX . $user_id );

        return is_string( $message ) ? $message : '';
    }

    /**
     * Pack 4 — the weekly schedule of one or more doctors, entered inside the
     * wizard: doctor, Location, day (0 = Saturday), start, end, visit duration
     * and slot capacity. The whole submit runs in one transaction, so a refused
     * shift leaves no half week.
     *
     * @return string empty string on success, a Persian message otherwise
     */
    public static function save_schedules( Settings $settings, array $post, int $updated_by ): string { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیرهٔ برنامه در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $raw = $post['shifts'] ?? [];
        if ( ! is_array( $raw ) ) {
            return 'فهرست شیفت‌ها نامعتبر است.';
        }
        $clinic_id    = (int) $settings->clinicId();
        $label        = self::current_facility_profile()['clinician'];
        $active_by_id = [];
        foreach ( self::active_locations_in_order( $clinic_id ) as $location ) {
            $active_by_id[ (int) ( $location['id'] ?? 0 ) ] = (string) ( $location['name'] ?? '' );
        }

        $shifts = [];
        $row_no = 0;
        foreach ( $raw as $row ) {
            ++$row_no;
            if ( ! is_array( $row ) ) {
                continue;
            }
            $clinician_id = isset( $row['clinician_id'] ) && is_scalar( $row['clinician_id'] ) ? (int) $row['clinician_id'] : 0;
            $location_id  = isset( $row['location_id'] ) && is_scalar( $row['location_id'] ) ? (int) $row['location_id'] : 0;
            $start        = isset( $row['start_time'] ) && is_scalar( $row['start_time'] ) ? trim( (string) $row['start_time'] ) : '';
            $end          = isset( $row['end_time'] ) && is_scalar( $row['end_time'] ) ? trim( (string) $row['end_time'] ) : '';
            // The day, the doctor and the place arrive from <select> elements,
            // so they carry a value even in a row the manager left alone. A row
            // nobody typed a time into is not a shift.
            if ( $start === '' && $end === '' ) {
                continue;
            }
            $row_fa = PersianDigits::format_int( $row_no );
            if ( $start === '' || $end === '' ) {
                return 'شیفت ' . $row_fa . ': ساعت شروع و پایان را کامل بنویسید.';
            }
            if ( $clinician_id <= 0 ) {
                return 'شیفت ' . $row_fa . ': ' . $label . ' را انتخاب کنید.';
            }
            if ( App::clinicianRepository()->findForClinic( $clinician_id, $clinic_id ) === null ) {
                return 'شیفت ' . $row_fa . ': این ' . $label . ' در همین مطب یافت نشد.';
            }
            if ( ! isset( $active_by_id[ $location_id ] ) ) {
                return 'شیفت ' . $row_fa . ': مکان انتخاب‌شده فعال نیست.';
            }
            $day_raw = isset( $row['day_of_week'] ) && is_scalar( $row['day_of_week'] ) ? trim( (string) $row['day_of_week'] ) : '';
            if ( $day_raw === '' || ! ctype_digit( $day_raw ) || (int) $day_raw < 0 || (int) $day_raw > 6 ) {
                return 'شیفت ' . $row_fa . ': روز هفته را انتخاب کنید (شنبه تا جمعه).';
            }
            $time_pattern = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';
            if ( preg_match( $time_pattern, $start ) !== 1 || preg_match( $time_pattern, $end ) !== 1 ) {
                return 'شیفت ' . $row_fa . ': ساعت شروع و پایان را به شکل ۰۸:۰۰ بنویسید.';
            }
            if ( $end <= $start ) {
                return 'شیفت ' . $row_fa . ': ساعت پایان باید بعد از شروع باشد.';
            }
            $duration_raw = isset( $row['appointment_duration_min'] ) && is_scalar( $row['appointment_duration_min'] ) ? trim( (string) $row['appointment_duration_min'] ) : '';
            $duration     = $duration_raw === '' ? 20 : (int) $duration_raw;
            if ( $duration < 5 || $duration > 240 ) {
                return 'شیفت ' . $row_fa . ': مدت هر نوبت باید بین ۵ تا ۲۴۰ دقیقه باشد.';
            }
            $capacity_raw = isset( $row['slot_capacity'] ) && is_scalar( $row['slot_capacity'] ) ? trim( (string) $row['slot_capacity'] ) : '';
            $capacity     = $capacity_raw === '' ? 1 : (int) $capacity_raw;
            if ( $capacity < 1 || $capacity > 50 ) {
                return 'شیفت ' . $row_fa . ': ظرفیت هر اسلات باید بین ۱ تا ۵۰ باشد.';
            }
            $shifts[] = [
                'clinician_id'             => $clinician_id,
                'location_id'              => $location_id,
                'day_of_week'              => (int) $day_raw,
                'start_time'               => $start,
                'end_time'                 => $end,
                'appointment_duration_min' => $duration,
                'slot_capacity'            => $capacity,
            ];
        }
        if ( $shifts === [] ) {
            return 'دست‌کم یک شیفت هفتگی را پر کنید (روز، ساعت شروع و پایان).';
        }

        try {
            App::db()->transactional(
                static function () use ( $shifts, $clinic_id, $updated_by ): void {
                    foreach ( $shifts as $shift ) {
                        $result = App::management_portal_service()->create_schedule(
                            $updated_by,
                            $clinic_id,
                            (int) $shift['clinician_id'],
                            (int) $shift['location_id'],
                            (int) $shift['day_of_week'],
                            (string) $shift['start_time'],
                            (string) $shift['end_time'],
                            (int) $shift['appointment_duration_min'],
                            (int) $shift['slot_capacity']
                        );
                        if ( ! (bool) ( $result['ok'] ?? false ) ) {
                            throw new \RuntimeException( (string) ( $result['message'] ?? '' ) );
                        }
                    }
                }
            );
        } catch ( \RuntimeException $e ) {
            $message = trim( $e->getMessage() );
            if ( $message !== '' && $message !== 'برنامهٔ هفتگی ثبت نشد.' ) {
                return $message . ' هیچ شیفتی از این ذخیره ثبت نشد.';
            }

            return 'برنامه ثبت نشد؛ شیفت‌ها با برنامهٔ موجود همان ' . $label . ' هم‌پوشانی دارند یا اطلاعات معتبر نیست. هیچ شیفتی از این ذخیره ثبت نشد.';
        } catch ( \Throwable ) {
            return 'برنامه ثبت نشد؛ هیچ شیفتی از این ذخیره ثبت نشد.';
        }

        return '';
    }

    // ================= ساختمان پزشکان (ADR-0032 — medical building) =================

    /**
     * The Clinic whose wizard is open (the run's scope), or 0.
     */
    private static function building_run_clinic_id( Settings $settings ): int {
        try {

            return (int) $settings->clinicId();
        } catch ( \Throwable ) {
            return 0;
        }
    }

    /**
     * Read-only summary of the ADR-0032 building run for this Clinic, or null when
     * the run is unreadable. Read-only.
     *
     * @return array<string, mixed>|null
     */
    private static function building_run_summary( Settings $settings ): ?array {
        $clinic_id = self::building_run_clinic_id( $settings );
        if ( $clinic_id <= 0 ) {
            return null;
        }
        try {
            return App::building_setup_run_service()->summary( (int) get_current_user_id(), $clinic_id );
        } catch ( \Throwable ) {
            return null;
        }
    }

    /**
     * Persian list of WordPress accounts eligible to be designated as a building
     * manager or a practice manager. Patient accounts are excluded here and refused
     * again by the services; nothing is preselected.
     *
     * @return array<int, string> user id => label
     */
    private static function building_run_candidates(): array {
        $out   = [];
        $users = get_users( [ 'number' => 200, 'orderby' => 'display_name', 'order' => 'ASC', 'fields' => [ 'ID', 'user_login', 'display_name' ] ] );
        foreach ( $users as $user ) {
            $id = (int) ( $user->ID ?? 0 );
            if ( $id <= 0 || \ClinicCore\Application\Patients\PatientAccountPolicy::is_patient_account( $id ) ) {
                continue;
            }
            $out[ $id ] = (string) ( $user->display_name !== '' ? $user->display_name : $user->user_login ) . ' (' . (string) $user->user_login . ')';
        }

        return $out;
    }

    /**
     * گام «ساختمان پزشکان» — نام ساختمان پزشکان و مدیر آن.
     *
     * ADR-0032. This step exists only in the medical-building flow. The authority is
     * the WordPress administrator who runs this wizard (see BuildingSetupRunService),
     * the building manager is designated explicitly from the account list, and that
     * membership grants no بالینی، مالی یا دسترسی پروندهٔ بیمار.
     */
    private static function render_building( Settings $settings ): void {
        $summary = self::building_run_summary( $settings );
        ?>
        <div class="card" data-cpms-building-step="1">
            <h2>ساختمان پزشکان و مدیر آن</h2>
            <p>در این گام نام ساختمان پزشکان را می‌نویسید و مدیر آن را صریحاً انتخاب می‌کنید.</p>
            <p class="description">مدیر ساختمان پزشکان فقط اختیار مدیریت همین ساختمان پزشکان را می‌گیرد. این عضویت هیچ دسترسی بالینی، مالی یا پروندهٔ بیمار ایجاد نمی‌کند و نقش وردپرس هیچ کاربری تغییر نمی‌کند.</p>
            <?php if ( null !== $summary && ! $summary['can_run'] ) : ?>
                <div class="notice notice-warning inline" data-cpms-building-run-denied="1"><p>راه‌اندازی ساختمان پزشکان از این حساب مجاز نیست. برای اجرای آن، حساب شما باید مدیر وردپرس باشد و عضویت فعال همراه با مجوز پیکربندی همین مطب را داشته باشد. هیچ تغییری ثبت نمی‌شود.</p></div>
            <?php elseif ( null !== $summary && (int) $summary['organization_id'] <= 0 ) : ?>
                <div class="notice notice-warning inline" data-cpms-building-run-no-organization="1"><p>این مطب به هیچ ساختمان پزشکان فعالی تعلق ندارد، بنابراین ساختمان پزشکان از این‌جا راه‌اندازی نمی‌شود. ابتدا ساختمان پزشکان را بسازید یا آن را فعال کنید.</p></div>
            <?php endif; ?>
            <?php
            self::open_step_form( 'building' );
            $building_name = null !== $summary ? (string) $summary['building_name'] : '';
            $manager_id    = null !== $summary ? (int) $summary['building_manager_user_id'] : 0;
            ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="cpms-building-name">نام ساختمان پزشکان</label></th>
                    <td>
                        <input type="text" id="cpms-building-name" name="building_name" class="regular-text" maxlength="120" required value="<?php echo esc_attr( $building_name ); ?>">
                        <p class="description">همین نام در بازبینی و در فهرست ساختمان‌های پزشکان دیده می‌شود.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="cpms-building-manager">مدیر ساختمان پزشکان</label></th>
                    <td>
                        <select id="cpms-building-manager" name="building_manager_user_id" required>
                            <option value="">— انتخاب صریح کاربر —</option>
                            <?php foreach ( self::building_run_candidates() as $candidate_id => $candidate_label ) : ?>
                                <option value="<?php echo (int) $candidate_id; ?>" <?php selected( $manager_id, (int) $candidate_id ); ?>><?php echo esc_html( $candidate_label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">هیچ حسابی به‌صورت پیش‌فرض انتخاب نمی‌شود. حساب‌های بیمار در این فهرست نمی‌آیند.</p>
                    </td>
                </tr>
            </table>
            <p class="submit">
                <button type="submit" class="button button-primary button-large">ذخیرهٔ ساختمان پزشکان</button>
                <button type="submit" name="wizard_building_continue" value="1" class="button button-primary button-large">ذخیره و رفتن به گام بعد</button>
                <a class="button" href="<?php echo esc_url( self::step_url( 'review' ) ); ?>">پرش به بازبینی</a>
            </p>
            <?php
            self::close_step_form();
            if ( '' !== $building_name && $manager_id > 0 ) {
                echo '<p data-cpms-building-saved="1">✅ ساختمان پزشکان «' . esc_html( $building_name ) . '» ثبت شد و مدیر آن به‌صورت صریح تعیین شد.</p>';
            }
            ?>
        </div>
        <?php
    }

    /**
     * گام «مطب‌ها» — مطب‌های مستقل، هرکدام با نام، تخصص و مدیر خودش.
     *
     * ADR-0032. هر مطب یک درمانگاه مستقل است که در حالت «نگه‌داشته» ساخته می‌شود و تا
     * فعال‌سازی نهایی پذیرش نوبت ندارد. ثبت دوبارهٔ همان فرم (بارگذاری دوباره یا دکمهٔ
     * بازگشت) مطب تکراری نمی‌سازد، چون هر فرم یک کلید درخواست یک‌بارمصرف دارد.
     */
    private static function render_practices( Settings $settings ): void {
        $summary   = self::building_run_summary( $settings );
        $practices = null !== $summary ? (array) $summary['practices'] : [];
        ?>
        <div class="card" data-cpms-practices-step="1">
            <h2>مطب‌های ساختمان پزشکان</h2>
            <p>هر مطب را با نام و تخصص خودش اضافه کنید و مدیر همان مطب را صریحاً تعیین کنید. یک یا چند مطب لازم است.</p>
            <p class="description">هر مطب یک درمانگاه مستقل با مرز دادهٔ جداگانه است. مدیر ساختمان پزشکان به‌خودیِ خود مدیر هیچ مطبی نمی‌شود؛ اگر مطبی متعلق به خودِ اوست، همان یک مطب را با گزینهٔ «متعلق به مدیر ساختمان پزشکان» انتخاب کنید.</p>
            <?php if ( null === $summary || '' === (string) $summary['building_name'] ) : ?>
                <div class="notice notice-warning inline" data-cpms-practices-need-building="1"><p>پیش از افزودن مطب، نام ساختمان پزشکان و مدیر آن را در گام «ساختمان پزشکان» ثبت کنید.</p></div>
                <p><a class="button button-primary" href="<?php echo esc_url( self::step_url( 'building' ) ); ?>">رفتن به گام ساختمان پزشکان</a></p>
            <?php else : ?>
                <?php if ( [] !== $practices ) : ?>
                    <h3>مطب‌های ثبت‌شده</h3>
                    <table class="widefat striped" data-cpms-practice-list="1">
                        <thead><tr><th>نام مطب</th><th>تخصص</th><th>مدیر مطب</th><th>وضعیت</th></tr></thead>
                        <tbody>
                        <?php foreach ( $practices as $practice ) : ?>
                            <tr data-cpms-practice-row="<?php echo (int) $practice['clinic_id']; ?>">
                                <td><?php echo esc_html( (string) $practice['name'] ); ?></td>
                                <td><?php echo '' !== (string) $practice['specialty'] ? esc_html( (string) $practice['specialty'] ) : '—'; ?></td>
                                <td>
                                    <?php
                                    $manager_ids = (array) $practice['manager_user_ids'];
                                    if ( [] === $manager_ids ) {
                                        echo '<span style="color:#b26b00;">تعیین نشده</span>';
                                    } else {
                                        $names = [];
                                        foreach ( $manager_ids as $manager_user_id ) {
                                            $user    = get_userdata( (int) $manager_user_id );
                                            $names[] = false !== $user ? (string) $user->user_login : '#' . (int) $manager_user_id;
                                        }
                                        echo esc_html( implode( '، ', $names ) );
                                        if ( ! empty( $practice['own_practice'] ) ) {
                                            echo ' <span data-cpms-own-practice="1">(متعلق به مدیر ساختمان پزشکان)</span>';
                                        }
                                    }
                                    ?>
                                </td>
                                <td>نگه‌داشته‌شده تا فعال‌سازی نهایی</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <h3>افزودن مطب</h3>
                <?php self::open_step_form( 'practices' ); ?>
                <input type="hidden" name="practice_request_key" value="<?php echo esc_attr( \ClinicCore\Application\Onboarding\FacilitySetupService::new_request_key() ); ?>">
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="cpms-practice-name">نام مطب</label></th>
                        <td><input type="text" id="cpms-practice-name" name="practice_name" class="regular-text" maxlength="150" required></td>
                    </tr>
                    <tr>
                        <th><label for="cpms-practice-specialty">تخصص این مطب</label></th>
                        <td>
                            <input type="text" id="cpms-practice-specialty" name="practice_specialty" class="regular-text" maxlength="190">
                            <p class="description">اختیاری است؛ برای نمونه «عمومی»، «دندانپزشکی» یا «قلب».</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="cpms-practice-manager">مدیر این مطب</label></th>
                        <td>
                            <select id="cpms-practice-manager" name="practice_manager_user_id">
                                <option value="">— انتخاب صریح کاربر —</option>
                                <?php foreach ( self::building_run_candidates() as $candidate_id => $candidate_label ) : ?>
                                    <option value="<?php echo (int) $candidate_id; ?>"><?php echo esc_html( $candidate_label ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">مدیر مطب فقط اختیار همین مطب را می‌گیرد و به پروندهٔ بیمار دسترسی پایه نمی‌گیرد.</p>
                            <label style="display:block;margin-top:6px;">
                                <input type="checkbox" name="practice_manager_is_building_manager" value="1">
                                این مطب متعلق به مدیر ساختمان پزشکان است و خودِ او مدیر همین مطب هم باشد.
                            </label>
                            <p class="description">این گزینه فقط همین یک مطب را به مدیر ساختمان پزشکان می‌دهد و هیچ مطب دیگری را تغییر نمی‌دهد.</p>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <button type="submit" class="button button-primary button-large">افزودن این مطب</button>
                    <?php if ( [] !== $practices ) : ?>
                        <button type="submit" name="wizard_practices_continue" value="1" class="button button-primary button-large">ادامه به بازبینی</button>
                    <?php endif; ?>
                    <a class="button" href="<?php echo esc_url( self::step_url( 'review' ) ); ?>">پرش به بازبینی</a>
                </p>
                <?php self::close_step_form(); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * ذخیرهٔ گام «ساختمان پزشکان».
     *
     * @param array<string, mixed> $post
     */
    public static function save_building( Settings $settings, array $post, int $updated_by ): string {
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) {
            return 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $clinic_id = self::building_run_clinic_id( $settings );
        if ( $clinic_id <= 0 ) {
            return 'مطب جاری مشخص نیست؛ ساختمان پزشکان ثبت نشد.';
        }
        $building_name = isset( $post['building_name'] ) && is_string( $post['building_name'] ) ? sanitize_text_field( $post['building_name'] ) : '';
        $manager_id    = isset( $post['building_manager_user_id'] ) ? (int) $post['building_manager_user_id'] : 0;

        try {
            App::building_setup_run_service()->save_building( $updated_by, $clinic_id, $building_name, $manager_id );
        } catch ( \ClinicCore\Application\Onboarding\FacilitySetupException $e ) {
            return $e->getMessage();
        } catch ( \Throwable ) {
            return 'ثبت ساختمان پزشکان انجام نشد؛ لطفاً دوباره تلاش کنید و تغییری ثبت نشد.';
        }
        self::mark_step_completed( $settings, 'building', $updated_by );

        return '';
    }

    /**
     * ذخیرهٔ گام «مطب‌ها» — افزودن یک مطب با مدیر صریح.
     *
     * @param array<string, mixed> $post
     */
    public static function save_practices( Settings $settings, array $post, int $updated_by ): string {
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) {
            return 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }
        $clinic_id = self::building_run_clinic_id( $settings );
        if ( $clinic_id <= 0 ) {
            return 'مطب جاری مشخص نیست؛ مطبی ثبت نشد.';
        }
        $request_key = isset( $post['practice_request_key'] ) && is_string( $post['practice_request_key'] ) ? strtolower( trim( sanitize_text_field( $post['practice_request_key'] ) ) ) : '';
        $name        = isset( $post['practice_name'] ) && is_string( $post['practice_name'] ) ? sanitize_text_field( $post['practice_name'] ) : '';
        $specialty   = isset( $post['practice_specialty'] ) && is_string( $post['practice_specialty'] ) ? sanitize_text_field( $post['practice_specialty'] ) : '';
        $manager_id  = isset( $post['practice_manager_user_id'] ) ? (int) $post['practice_manager_user_id'] : 0;
        $is_own      = isset( $post['practice_manager_is_building_manager'] ) && '1' === (string) $post['practice_manager_is_building_manager'];

        // «ادامه به بازبینی» بدون افزودن مطب تازه: فقط وقتی پذیرفته است که دست‌کم یک
        // مطب واقعی با مدیر تعیین‌شده وجود داشته باشد.
        if ( '' === $name && isset( $post['wizard_practices_continue'] ) ) {
            $summary = self::building_run_summary( $settings );
            if ( null === $summary || [] === (array) $summary['practices'] ) {
                return 'هنوز هیچ مطبی ثبت نشده است؛ دست‌کم یک مطب با مدیر صریح لازم است.';
            }
            self::mark_step_completed( $settings, 'practices', $updated_by );

            return '';
        }

        try {
            App::building_setup_run_service()->add_practice( $updated_by, $clinic_id, $request_key, $name, $specialty, $manager_id, $is_own );
        } catch ( \ClinicCore\Application\Onboarding\FacilitySetupException $e ) {
            return $e->getMessage();
        } catch ( \Throwable ) {
            return 'ثبت مطب انجام نشد؛ لطفاً دوباره تلاش کنید و مطبی ایجاد نشد.';
        }
        if ( self::step_is_complete( 'practices', $settings ) ) {
            self::mark_step_completed( $settings, 'practices', $updated_by );
        }

        return '';
    }

    public static function save(): void {
        if ( ! current_user_can( RolesAndCapabilities::CONFIG )
            || ! isset( $_POST['_wpnonce'] )
            || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'cpms_wizard_save' )
        ) {
            wp_die( 'اعتبارسنجی ناموفق', 403 );
        }

        if ( ! self::bind_requested_clinic( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above
            wp_die( 'مطب انتخاب‌شده معتبر نیست یا عضویت فعال و مجوز پیکربندی آن را ندارید.', 403 );
        }

        if ( CpmsAdminMenu::is_first_practice_setup_pending() ) {
            // Stay inside the single visible wizard; its render embeds the
            // first-practice bootstrap panel for this state.
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
            return;
        }

        try {
            $settings = App::settings();
        } catch ( \Throwable ) {
            // Any failure to establish the Settings Clinic is a hard denial.
            // Never infer or write to another Clinic.
            set_transient( self::NOTICE_KEY, 'خطا: مطب را صریحاً انتخاب کنید؛ هیچ مطب پیش‌فرضی حدس زده نمی‌شود.', 60 );
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
            exit;
        }
        $step  = trim( (string) sanitize_key( wp_unslash( $_POST['step'] ?? 'welcome' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $valid = array_column( self::step_registry(), 'id' );
        if ( ! in_array( $step, $valid, true ) ) {
            wp_die( 'گام نامعتبر', 400 );
        }

        // Every wizard write (including mere progress) requires effective
        // Clinic-local CONFIG — a generic capability is never enough.
        if ( ! self::has_clinic_local_config( (int) get_current_user_id(), $settings->clinicId() ) ) {
            wp_die( 'برای ذخیره در راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.', 403 );
        }

        // The notice/redirect pair is computed inside the guarded block and
        // performed after it: wp_safe_redirect() itself must stay outside
        // the RuntimeException boundary so a redirect is never mistaken for
        // a settings failure.
        $notice     = '';
        $location   = '';
        $step_saved = false;
        $stay_here  = false;
        try {
            $error = '';

            switch ( $step ) {
                case 'facility':
                    $error = self::save_facility( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    break;
                case 'clinic':
                    $error = self::save_clinic( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    break;
                case 'locations':
                    $error = self::save_locations( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    break;
                case 'doctors':
                    if ( isset( $_POST['wizard_doctor_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above
                        $error     = self::save_doctor_account( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                        $stay_here = true;
                    } else {
                        $error = self::save_doctors( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- fields revalidated in save_doctors
                    }
                    break;
                case 'schedules':
                    if ( isset( $_POST['wizard_shift_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above
                        $error     = self::save_schedules( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                        $stay_here = true;
                    }
                    break;
                case 'booking':
                    $error = self::saveBooking( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    break;
                case 'sms':
                    $error = self::saveSms( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    break;
                case 'health':
                    $error = self::save_health( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checkbox revalidated in save_health
                    break;
                case 'building':
                    $error     = self::save_building( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    $stay_here = ! isset( $_POST['wizard_building_continue'] );
                    break;
                case 'practices':
                    $error     = self::save_practices( $settings, (array) wp_unslash( $_POST ), (int) get_current_user_id() );
                    $stay_here = ! isset( $_POST['wizard_practices_continue'] );
                    break;
                case 'finish':
                    $error = self::saveFinish( $settings, (int) get_current_user_id() );
                    break;
                default:
                    // گام‌های ارجاعی/اطلاعی: فقط پیشرفت ثبت می‌شود.
                    break;
            }

            // Past this point the step's own writes are committed (each
            // step handler persists atomically); only the progress writes
            // below can still fail, and the failure message must not claim
            // that nothing was saved when the step itself committed.
            $step_saved = $error === '';
            if ( $error !== '' ) {
                $notice   = 'خطا: ' . $error;
                $location = self::step_url( $step );
            } elseif ( $stay_here ) {
                // A sub-action of a step (account, week) keeps the user on that
                // step so the saved state and the one-time password stay visible.
                $notice   = 'ذخیره شد.';
                $location = self::step_url( $step );
            } elseif ( $step === 'finish' ) {
                $notice   = 'راه‌اندازی تکمیل شد.';
                $location = admin_url( 'admin.php?page=' . CpmsDashboard::PAGE_SLUG );
            } else {
                // Verified progression: entity steps advance only when actually
                // complete; informational steps are recorded as completed.
                $entity_steps = ['clinic', 'locations', 'doctors', 'schedules', 'review'];
                if ( ! in_array( $step, $entity_steps, true ) && $step !== 'facility' ) {
                    self::mark_step_completed( $settings, $step, (int) get_current_user_id() );
                }
                $active_required = array_column( array_filter( self::active_steps(), static fn ( $s ) => $s['required'] ), 'id' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
                if ( in_array( $step, $active_required, true ) && ! self::step_is_complete( $step, $settings ) ) {
                    $notice   = 'خطا: این گام هنوز کامل نیست؛ ابتدا اطلاعات واقعی آن را در صفحهٔ مربوط ثبت و ذخیره کنید، سپس ادامه دهید.';
                    $location = self::step_url( $step );
                } else {
                    self::mark_step_completed( $settings, $step, (int) get_current_user_id() );
                    self::set_current_step( $settings, self::nextStepId( $step ) );
                    $notice   = 'ذخیره شد.';
                    $location = self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-wizard' ) );
                }
            }
        } catch ( \RuntimeException ) {
            // A settings write failure (for example an unverifiable
            // settings snapshot or a failed mutation) must surface as a
            // controlled, sanitized error — never a raw database or
            // exception message, and never a silent partial save.
            $notice   = $step_saved
                ? 'خطا: اطلاعات این گام ذخیره شد، اما ثبت پیشرفت راه‌اندازی انجام نشد؛ لطفاً دوباره تلاش کنید.'
                : 'خطا: ذخیره انجام نشد؛ لطفاً دوباره تلاش کنید.';
            $location = self::step_url( $step );
        }
        set_transient( self::NOTICE_KEY, $notice, 60 );
        if ( $notice !== '' ) {
            set_transient( self::NOTICE_OWNER_KEY, (int) get_current_user_id(), 60 );
        }
        wp_safe_redirect( $location );
        exit;
    }

    /**
     * Progress-only reset (explicit restart): the wizard points to the start
     * again and flow-bound readiness state (completion flag and the
     * outpatient-only acknowledgment) is cleared so a stale acknowledgment
     * can never be reused after a restart. Clinical, financial and tenant
     * data and settings history are never touched — only wizard-scope keys
     * are written.
     */
    public static function reset_progress( Settings $settings, int $uid ): void {
        if ( ! self::has_clinic_local_config( $uid, $settings->clinicId() ) ) {
            return;
        }

        // One atomic transition: step, completion flag and acknowledgment
        // reset commit together or not at all.
        $settings->set_many(
            [
                'setup.current_step'        => 'welcome',
                self::COMPLETE_KEY          => false,
                'setup.outpatient_only_ack' => false,
            ],
            $uid
        );
    }

    public static function restart(): void {
        if ( ! current_user_can( RolesAndCapabilities::CONFIG )
            || ! isset( $_POST['_wpnonce'] )
            || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'cpms_wizard_restart' )
        ) {
            wp_die( 'اعتبارسنجی ناموفق', 403 );
        }

        if ( ! self::bind_requested_clinic( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above
            wp_die( 'مطب انتخاب‌شده معتبر نیست یا عضویت فعال و مجوز پیکربندی آن را ندارید.', 403 );
        }

        try {
            $settings = App::settings();
        } catch ( \Throwable ) {
            wp_die( 'مطب معتبر برای راه‌اندازی یافت نشد.', 403 );
        }
        if ( ! self::has_clinic_local_config( (int) get_current_user_id(), $settings->clinicId() ) ) {
            wp_die( 'برای این کار، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.', 403 );
        }

        try {
            self::reset_progress( $settings, (int) get_current_user_id() );
        } catch ( \RuntimeException ) {
            // Controlled, sanitized failure: the restart is atomic, so no
            // partial reset was committed; report a generic error.
            set_transient( self::NOTICE_KEY, 'خطا: شروع دوباره انجام نشد؛ لطفاً دوباره تلاش کنید.', 60 );
            wp_safe_redirect( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-wizard' ) ) );
            exit;
        }
        set_transient( self::NOTICE_KEY, 'راه‌اندازی از نو شروع شد.', 60 );
        wp_safe_redirect( self::with_explicit_clinic( admin_url( 'admin.php?page=cpms-wizard' ) ) );
        exit;
    }

    // ================= Per-step persistence =================

    /**
     * اعتبارسنجی و ذخیرهٔ گام «اطلاعات کلینیک» — اکنون canonical path.
     *
     * این متد دیگر به setup.clinic.* نمی‌نویسد (second writable canonical حذف شد).
     * منبع canonical: cpms_clinics via ClinicProfileService.
     * Trusted durable Clinic context + CONFIG auth via service.
     * Timezone اینجا مدیریت نمی‌شود (Location timezone حقیقت عملیاتی است).
     *
     * @param array<string, mixed> $post
     *
     * @return string '' = ok، یا متن پیام خطا
     */
    public static function save_clinic( Settings $settings, array $post, int $updated_by ): string {
        if ( ! self::has_clinic_local_config( $updated_by, $settings->clinicId() ) ) {
            // Keep profile-save denials generic: this guard also rejects actor,
            // Settings, and scope mismatches, not only missing membership or CONFIG.
            return 'دسترسی لازم را ندارید';
        }

        // Input normalization (same as service validation but early check for UX)
        $name                = trim( (string) ( $post['clinic_name'] ?? '' ) );
        $address             = trim( (string) ( $post['clinic_address'] ?? '' ) );
        $address_province    = trim( (string) ( $post['address_province'] ?? '' ) );
        $address_city        = trim( (string) ( $post['address_city'] ?? '' ) );
        $address_city_custom = trim( (string) ( $post['address_city_custom'] ?? '' ) );
        $phone               = trim( (string) ( $post['clinic_phone'] ?? '' ) );

        if ( $address_province !== '' || $address_city !== '' || $address_city_custom !== '' ) {
            try {
                $address = (string) ( IranProvinceCityCatalog::resolve_submitted_address( $address, $address_province, $address_city, $address_city_custom ) ?? '' );
            } catch ( \InvalidArgumentException $e ) {
                return $e->getMessage();
            }
        }

        // Basic pre-validation to keep error messages consistent with old wizard.
        // Facility-aware unit (e.g. "نام مرکز درمانی الزامی است." for a hospital);
        // an unknown/empty facility selection keeps the historical generic
        // "کلینیک" wording.
        $unit = self::current_facility_profile()['unit'];
        if ( $name === '' ) {
            return 'نام ' . $unit . ' الزامی است.';
        }
        if ( mb_strlen( $name ) > 190 ) {
            return 'نام ' . $unit . ' حداکثر ۱۹۰ کاراکتر است.';
        }
        if ( mb_strlen( $address ) > 255 ) {
            return 'آدرس حداکثر ۲۵۵ کاراکتر است.';
        }
        if ( mb_strlen( $phone ) > 32 ) {
            return 'تلفن حداکثر ۳۲ کاراکتر است.';
        }

        // Practice specialty: validated by the catalogue before the first write,
        // so a refused label leaves no half-saved clinic step behind. Only
        // callers that actually post the field write it.
        $specialty_submitted = array_key_exists( 'practice_specialty', $post );
        $specialty           = '';
        if ( $specialty_submitted ) {
            $raw_specialty = trim( (string) ( $post['practice_specialty'] ?? '' ) );
            try {
                $specialty = (string) ( MedicalSpecialtyCatalog::resolve_submitted( $raw_specialty !== '' ? $raw_specialty : null, null ) ?? '' );
            } catch ( \InvalidArgumentException $e ) {
                return $e->getMessage();
            }
        }

        // Resolve trusted clinicId — no raw payload clinic_id, no fixed IDs, no first-clinic fallback
        try {
            $scope             = ScopeContext::tryGet() ?? App::scope();
            $trusted_clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property
        } catch ( \Throwable $e ) {
            // Fail-closed: scope required
            return 'زمینه کلینیک معتبر یافت نشد: ' . $e->getMessage();
        }

        if ( $trusted_clinic_id <= 0 ) {
            return 'زمینه کلینیک نامعتبر است.';
        }

        // Delegate to canonical service (same path as other product paths).
        try {
            App::clinic_profile_service()->updateProfile(
                $updated_by,
                $trusted_clinic_id,
                [
                    'name'    => $name,
                    'address' => $address !== '' ? $address : null,
                    'phone'   => $phone !== '' ? $phone : null,
                ]
            );
        } catch ( ClinicProfileException $e ) {
            $code = $e->getErrorCode();
            $data = $e->getData();
            if ( $code === ClinicProfileException::VALIDATION ) {
                $fields = $data['fields'] ?? [];
                if ( is_array( $fields ) && $fields !== [] ) {
                    $first = reset( $fields );
                    return is_string( $first ) ? $first : 'اعتبارسنجی ناموفق';
                }
                return $e->getMessage();
            }
            if ( $code === ClinicProfileException::PERMISSION_DENIED ) {
                return 'دسترسی لازم را ندارید';
            }
            if ( $code === ClinicProfileException::NOT_FOUND ) {
                return 'کلینیک یافت نشد';
            }
            if ( $code === ClinicProfileException::QUERY_FAILED ) {
                return 'خطای پایگاه داده هنگام ذخیره';
            }
            return 'خطا: ' . $e->getMessage();
        } catch ( \Throwable $e ) {
            return 'خطای غیرمنتظره: ' . $e->getMessage();
        }

        // Practice specialty (presentation/config only; the canonical clinic
        // profile stays cpms_clinics). A failed write surfaces as a controlled
        // error instead of a silent partial save.
        if ( $specialty_submitted ) {
            $stored_specialty = (string) ( $settings->get( 'practice.specialty', '' ) ?? '' );
            if ( $stored_specialty !== $specialty ) {
                try {
                    $settings->set( 'practice.specialty', $specialty, $updated_by );
                } catch ( \Throwable ) {
                    return 'تخصص ذخیره نشد؛ دوباره تلاش کنید.';
                }
            }
        }

        // Intentionally NOT writing to setup.clinic.name/address/phone/timezone
        // to avoid second writable canonical. Historical rows remain but are not updated.

        return '';
    }

    /**
     * اعتبارسنجی (bounded) و ذخیرهٔ گام «تنظیم رزرو» — خالص و قابل تست.
     *
     * @param array<string, mixed> $post
     *
     * @return string '' = ok
     */
    /**
     * Verify and bind an explicit Clinic selector (multi-Clinic wizard).
     *
     * Returns true when no selector is present (existing single-membership
     * behavior is unchanged) or when the selector is verified for the actor
     * (active membership + CONFIG via TrustedClinicEstablisher and
     * AuthorizationService); false when a selector is present but rejected.
     * Never infers a sole/first/primary Clinic.
     *
     * @param array<string|int, mixed> $source Usually $_GET or $_POST.
     */
    private static function bind_requested_clinic( array $source ): bool {
        self::$explicit_clinic_id = 0;
        if ( ! array_key_exists( 'clinic_id', $source ) ) {
            return true;
        }
        if ( self::requested_clinic_selector_is_malformed( $source ) ) {
            return false;
        }

        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $source );
        if ( null === $requested_clinic_id ) {
            return false;
        }
        $scope = AdminClinicSelector::establish( (int) get_current_user_id(), $requested_clinic_id, RolesAndCapabilities::CONFIG );
        if ( null === $scope ) {
            return false;
        }
        App::replaceExplicitScope( $scope );
        self::$explicit_clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.

        return true;
    }

    /**
     * A selector is malformed when present but not a string/integer, or when
     * the shared parser cannot produce a positive Clinic id. Keep this policy
     * wizard-local so unrelated admin screens retain their selector contract.
     *
     * @param array<string|int, mixed> $source Usually $_GET or $_POST.
     */
    private static function requested_clinic_selector_is_malformed( array $source ): bool {
        if ( ! array_key_exists( 'clinic_id', $source ) ) {
            return false;
        }

        if ( ! is_string( $source['clinic_id'] ) && ! is_int( $source['clinic_id'] ) ) {
            return true;
        }

        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $source );

        return null === $requested_clinic_id || $requested_clinic_id <= 0;
    }

    /**
     * The explicitly bound Clinic, only while the live ScopeContext still holds it.
     */
    private static function explicit_clinic_bound(): int {
        $scope = ScopeContext::tryGet();
        if ( self::$explicit_clinic_id <= 0 || null === $scope ) {
            return 0;
        }

        return (int) $scope->clinicId === self::$explicit_clinic_id ? self::$explicit_clinic_id : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
    }

    private static function with_explicit_clinic( string $url ): string {
        $clinic_id = self::explicit_clinic_bound();

        return $clinic_id > 0 ? add_query_arg( 'clinic_id', $clinic_id, $url ) : $url;
    }

    private static function render_explicit_clinic_field(): void {
        $clinic_id = self::explicit_clinic_bound();
        if ( $clinic_id > 0 ) {
            echo '<input type="hidden" name="clinic_id" value="' . esc_attr( (string) $clinic_id ) . '">';
        }
    }

    private static function render_active_clinic_banner(): void {
        $clinic_id = self::explicit_clinic_bound();
        if ( $clinic_id <= 0 ) {
            return;
        }
        $label = 'مطب #' . $clinic_id;
        foreach ( AdminClinicSelector::choices( (int) get_current_user_id(), RolesAndCapabilities::CONFIG ) as $choice ) {
            if ( (int) $choice['clinic_id'] === $clinic_id ) {
                $label = (string) $choice['clinic_name'];
            }
        }
        echo '<p class="description" data-cpms-wizard-clinic="' . esc_attr( (string) $clinic_id ) . '">مطب در حال پیکربندی: <strong>' . esc_html( $label ) . '</strong> — همهٔ گام‌ها فقط برای همین مطب ذخیره می‌شوند. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) . '">تغییر مطب</a></p>';
    }

    /**
     * Explicit Clinic choice for multi-Clinic installs: only Clinics with an
     * active membership AND scoped CONFIG, without a pre-selected default.
     */
    private static function render_clinic_choice( bool $rejected ): void {
        $choices = AdminClinicSelector::choices( (int) get_current_user_id(), RolesAndCapabilities::CONFIG );
        if ( $rejected ) {
            // Keep the rejection page independent of Clinic-scoped settings:
            // the selector is not a reason to read or reveal another Clinic's
            // facility profile in a title or form.
            echo '<div class="wrap" dir="rtl"><h1>راه‌اندازی</h1>';
            echo '<div class="notice notice-error" data-cpms-clinic-scope="denied"><p>مطب درخواست‌شده معتبر نیست یا عضویت فعال و مجوز پیکربندی آن را ندارید؛ هیچ داده‌ای نمایش داده نشد.</p></div>';
        }
        if ( [] !== $choices ) {
            echo '<p class="description" data-cpms-clinic-scope="required">برای ادامهٔ راه‌اندازی، مطب موردنظر را صریحاً انتخاب کنید؛ پیکربندی هر مطب جدا ذخیره می‌شود.</p>';
            AdminClinicSelector::render_selector( self::PAGE_SLUG, 'cpms_wizard_clinic', $choices, 0, 'مطب' );
        } elseif ( ! current_user_can( 'manage_options' ) ) {
            AdminClinicSelector::render_no_practice_notice();
        }
        if ( $rejected ) {
            echo '</div>';
        }
    }

    /**
     * Effective Clinic-local CONFIG authorization for the exact Settings scope.
     *
     * The generic WordPress capability alone is NOT Clinic authority. The
     * passed actor must be the current WordPress user (no membership borrowing),
     * and the settings Clinic must match the live App scope and the Clinic
     * established by that actor's active membership. An explicit selector is
     * re-checked against that same Clinic; ambiguous or stale scope fails closed.
     */
    private const LICENSE_BLOCKED_MESSAGE = 'مجوز سامانه اجازهٔ تکمیل راه‌اندازی را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.';

    /** Three-stage license (design §7.3 staff/settings row, final 2026-11-17): Stage 3 is view-only. */
    private static function license_settings_write_blocked(): bool {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
        if ( $decision->allowed ) {
            return false;
        }
        \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );

        return true;
    }

    private static function has_clinic_local_config( int $actor_user_id, int $settings_clinic_id ): bool {
        if (
            $actor_user_id <= 0
            || $actor_user_id !== (int) get_current_user_id()
            || $settings_clinic_id <= 0
            || ! current_user_can( RolesAndCapabilities::CONFIG )
        ) {
            return false;
        }

        try {
            $scope = App::scope();
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope exposes the public domain property as clinicId.
            $scope_clinic_id = (int) $scope->clinicId;
            if ( $scope_clinic_id <= 0 || $scope_clinic_id !== $settings_clinic_id ) {
                return false;
            }

            // Preserve the selector decision made at the request boundary. If
            // the live ScopeContext no longer matches it, do not fall back to
            // implicit membership resolution for a different Clinic.
            $explicit_clinic_id = self::$explicit_clinic_id;
            if ( $explicit_clinic_id > 0 ) {
                if (
                    $explicit_clinic_id !== $settings_clinic_id
                    || self::explicit_clinic_bound() !== $explicit_clinic_id
                ) {
                    return false;
                }

                return null !== App::membership_service()->active_membership_for( $explicit_clinic_id, $actor_user_id )
                    && App::authorization_service()->can( $actor_user_id, $explicit_clinic_id, RolesAndCapabilities::CONFIG );
            }

            // No selector: preserve the existing unique-active-membership
            // requirement, but require it to be exactly the Clinic whose
            // Settings instance is being rendered or written.
            $trusted_scope = ( new TrustedClinicEstablisher( App::db(), new MembershipRepository( App::db() ) ) )
                ->establish( $actor_user_id, null );
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope exposes the public domain property as clinicId.
            $trusted_clinic_id = (int) $trusted_scope->clinicId;
            if ( $trusted_clinic_id !== $settings_clinic_id ) {
                return false;
            }

            App::authorization_service()->authorize( $actor_user_id, $trusted_clinic_id, RolesAndCapabilities::CONFIG );

            return true;
        } catch ( \Throwable ) {
            return false;
        }
    }

    /**
     * Whether the embedded first-practice panel (fresh bootstrap,
     * interrupted-setup recovery, or blocked interrupted setup) applies to
     * the current installation state. Read-only.
     *
     * Public: also the single source of truth CpmsActivationRedirect reuses
     * to decide whether a genuine first-run redirect is still warranted.
     */
    public static function onboarding_panel_applies(): bool {
        try {
            $setup_service = App::first_practice_setup_service();

            $actor_id = (int) get_current_user_id();

            return $setup_service->first_setup_candidate() !== null
                || $setup_service->recovery_candidate( $actor_id ) !== null
                || $setup_service->interrupted_setup_blocked( $actor_id ) !== null;
        } catch ( \Throwable ) {
            return false;
        }
    }

    public static function saveBooking(Settings $settings, array $post, int $updatedBy): string
    {
        if ( ! self::has_clinic_local_config( $updatedBy, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیرهٔ تنظیمات رزرو، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }

        foreach ( [ 'duration', 'capacity', 'lead', 'future', 'cancel' ] as $required_key ) {
            if ( ! array_key_exists( $required_key, $post )
                || ! is_scalar( $post[ $required_key ] )
                || trim( (string) $post[ $required_key ] ) === ''
            ) {
                return 'تمام گزینه‌های تنظیم رزرو الزامی هستند.';
            }
        }

        $duration = max(5, min(240, (int) ($post['duration'] ?? 20)));
        $capacity = max(1, min(20, (int) ($post['capacity'] ?? 1)));
        $lead = max(1, min(72, (int) ($post['lead'] ?? 2)));
        $future = max(1, min(365, (int) ($post['future'] ?? 60)));
        $cancel = max(0, min(168, (int) ($post['cancel'] ?? 24)));

        // One atomic transition: the whole booking policy commits or none.
        $updated_by = $updatedBy; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy signature parameter.
        $settings->set_many(
            [
                'booking.duration_default_min'  => $duration,
                'booking.slot_capacity_default' => $capacity,
                'booking.min_lead_hours'        => $lead,
                'booking.max_future_days'       => $future,
                'booking.cancel_deadline_hours' => $cancel,
            ],
            $updated_by
        );

        return '';
    }

    /**
     * ذخیرهٔ گام اختیاری پیامک — خالص و قابل تست.
     *
     * @param array<string, mixed> $post
     *
     * @return string '' = ok
     */
    public static function saveSms(Settings $settings, array $post, int $updatedBy): string
    {
        if ( ! self::has_clinic_local_config( $updatedBy, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای ذخیرهٔ تنظیمات پیامک، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }

        $provider = trim((string) ($post['sms_provider'] ?? ''));
        $sender = trim((string) ($post['sms_sender'] ?? ''));

        $sms_writes = [];
        if ($provider !== '') {
            $sms_writes['sms.provider'] = $provider;
        }
        if ( $sender !== '' ) {
            $sms_writes['sms.sender'] = $sender;
        }
        if ( $sms_writes !== [] ) {
            $settings->set_many( $sms_writes, $updatedBy ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy signature parameter.
        }

        return '';
    }

    /**
     * @return string '' = ok
     */
    private static function saveFinish(Settings $settings, int $updatedBy): string
    {
        if ( self::license_settings_write_blocked() ) {
            return self::LICENSE_BLOCKED_MESSAGE;
        }
        if ( ! self::has_clinic_local_config( $updatedBy, $settings->clinicId() ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- pre-existing public wizard API parameter name
            return 'برای تکمیل راه‌اندازی، عضویت فعال در همین مطب و مجوز پیکربندی لازم است.';
        }

        $facility_selected = self::facility_selected( $settings );
        if ( $facility_selected ) {
            if ( self::selected_facility_type() === '' ) {
                return 'تنظیم نوع مرکز ذخیره‌شده قابل تأیید نیست؛ پیش‌نیازهای راه‌اندازی بررسی نشد.';
            }
            if ( ! FacilityTypeCatalog::flow_supports_provisioning( self::current_flow() ) ) {
                return 'این مرحلهٔ ویزارد هنوز درمانگاه‌های مستقل را به‌صورت تطبیقی راه‌اندازی نمی‌کند. مدیر ساختمان پزشکانِ دارای عضویت صریح می‌تواند درمانگاه را از صفحهٔ «ساختمان‌های پزشکان و درمانگاه‌ها» ایجاد کند؛ برای ادامهٔ پیکربندی هر درمانگاه، انتخاب صریح محدوده لازم است.';
            }
            // ADR-0032 — an open gate is not evidence of anything: the medical
            // building completes only when a real building run exists, i.e. a
            // building identity with an explicitly designated manager AND at least
            // one real practice Clinic, each with its own active designated manager.
            if ( 'medical_building' === self::current_flow() && ! self::building_run_is_genuinely_complete( $settings ) ) {
                return 'راه‌اندازی ساختمان پزشکان هنوز کامل نیست: نام ساختمان پزشکان و مدیر صریح آن را در گام «ساختمان پزشکان»، و دست‌کم یک مطب با مدیر صریح خودش را در گام «مطب‌ها» ثبت کنید. تا آن زمان تکمیل راه‌اندازی ثبت نمی‌شود و هیچ مطبی فعال نمی‌شود.';
            }
            $missing = self::missing_required_steps( $settings );
            if ( $missing !== [] ) {
                return 'پیش‌نیازهای الزامی برآورده نشده است: ' . implode( '، ', $missing );
            }
        } elseif ( ! self::isReadyToOperate( $settings ) ) {
            return 'پیش‌نیازهای الزامی برآورده نشده است (اطلاعات کلینیک + یک پزشک فعال).';
        }

        $settings->set(self::COMPLETE_KEY, true, $updatedBy);

        return '';
    }

    /**
     * ADR-0032 — آیا راه‌اندازی ساختمان پزشکان واقعاً کامل است؟ هر بخش از دادهٔ واقعی
     * خوانده می‌شود، نه از یک عدد یا نشانگر ذخیره‌شده.
     */
    private static function building_run_is_genuinely_complete( Settings $settings ): bool {
        $summary = self::building_run_summary( $settings );
        if ( null === $summary || empty( $summary['can_run'] ) ) {
            return false;
        }

        return ! empty( $summary['complete'] );
    }

    /**
     * شرط «آمادهٔ شروع عملیات»: اطلاعات کلینیک + حداقل یک پزشک فعال؛
     * بدون نیاز به مجوز فعال یا بکاپ/پیامک (گام‌های اختیاری هستند).
     * اکنون نام کلینیک از canonical cpms_clinics خوانده می‌شود.
     */
    private static function isReadyToOperate(Settings $settings): bool
    {
        $clinic_name = self::canonical_clinic_name( $settings );
        $doctors = count(App::clinicianRepository()->listAll(App::scope()->clinicId, false));

        return $clinic_name !== '' && $doctors > 0;
    }
}
