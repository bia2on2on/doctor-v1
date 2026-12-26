<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Clinic\ClinicSettingsException;
use ClinicCore\Application\Clinic\ClinicSettingsService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;

/**
 * Editable Clinic settings sections inside «مدیریت مطب ← تنظیمات» (P1 spine).
 *
 * Two sections are owned here: «اطلاعات مطب» and «نوبتدهی». The other settings
 * sections keep the read-only rendering they had; a parallel package adds its
 * own section by calling ClinicSettingsService::register_group() (keys + labels)
 * and, only when it needs a custom body (uploads, previews), by calling
 * ClinicSettingsPage::register_renderer(). Nothing else in this file has to
 * change: the form, the nonce, the writer and the notices are shared.
 *
 * Writing is one POST to admin-post.php (action cpms_clinic_settings_save):
 *  1. capability cpms_config (a forbidden role gets 403);
 *  2. an explicit Clinic selector, re-verified as durable ACTIVE membership +
 *     CONFIG in that Clinic (no default, no first-Clinic fallback);
 *  3. nonce bound to that Clinic;
 *  4. ClinicSettingsService::update() — validation before the first write and
 *     one atomic set_many.
 * A refusal writes nothing and does not report success.
 */
final class ClinicSettingsPage {
    public const ACTION = 'cpms_clinic_settings_save';

    private const NOTICE_TRANSIENT = 'cpms_clinic_settings_notice_';

    /** @var array<string, callable> */
    private static array $renderers = array();

    public static function register(): void {
        add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_save' ) );
    }

    /**
     * Extension point: a package that needs a custom body (file pickers,
     * previews, tables) registers a renderer for its section; a section that
     * only declares keys through ClinicSettingsService::register_group() gets
     * the generic form below for free.
     *
     * @param callable(int $clinic_id): void $renderer
     */
    public static function register_renderer( string $section, callable $renderer ): void {
        self::$renderers[ sanitize_key( $section ) ] = $renderer;
    }

    /** Test seam: forget registered renderers. */
    public static function reset_renderers(): void {
        self::$renderers = array();
    }

    /** True when this page (or a registered package) renders an editable body for the section. */
    public static function owns( string $section ): bool {
        return ClinicSettingsService::owns( $section );
    }

    public static function service(): ClinicSettingsService {
        return new ClinicSettingsService(
            App::authorization_service(),
            App::clinic_profile_service(),
            App::settingsFactory()
        );
    }

    /**
     * Body of one settings section (the hub already printed the heading, the
     * description and the Clinic selector).
     */
    public static function render_section( string $section, int $clinic_id ): void {
        if ( ! ClinicSettingsService::owns( $section ) ) {
            return;
        }
        self::render_notice();

        if ( isset( self::$renderers[ $section ] ) ) {
            ( self::$renderers[ $section ] )( $clinic_id );

            return;
        }

        if ( ClinicSettingsService::SECTION_PRACTICE === $section ) {
            self::render_practice_form( $clinic_id );

            return;
        }

        self::render_fields_form( $section, $clinic_id );
    }

    /**
     * POST handler: capability, Clinic scope, nonce, then the service.
     * A refusal is a real refusal: 403 for a forbidden role, and no write.
     */
    public static function handle_save(): void {
        $actor = (int) get_current_user_id();
        if ( ! current_user_can( RolesAndCapabilities::CONFIG ) ) {
            wp_die( esc_html__( 'دسترسی ندارید', 'cpms' ), '', array( 'response' => 403 ) );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- process() verifies the nonce for the selected Clinic and sanitizes each field it reads.
        $post   = is_array( $_POST ) ? wp_unslash( $_POST ) : array();
        $notice = self::process( $post, $actor );
        self::remember_notice( $notice );
        wp_safe_redirect( self::return_url( $notice ) );
        exit;
    }

    /**
     * The whole write path minus the redirect, so it can be tested directly.
     *
     * @param array<string, mixed> $post unslashed request values
     *
     * @return array{state: string, section: string, clinic_id: int, message: string, errors: array<string, string>}
     */
    public static function process( array $post, int $actor ): array {
        $section = isset( $post['section'] ) && is_scalar( $post['section'] ) ? sanitize_key( (string) $post['section'] ) : '';
        $notice  = array(
            'state'     => 'error',
            'section'   => $section,
            'clinic_id' => 0,
            'message'   => 'تغییرات ذخیره نشد.',
            'errors'    => array(),
        );

        if ( ! current_user_can( RolesAndCapabilities::CONFIG ) ) {
            $notice['state']   = 'denied';
            $notice['message'] = 'دسترسی لازم برای تغییر تنظیمات را ندارید.';

            return $notice;
        }
        if ( ! ClinicSettingsService::owns( $section ) ) {
            $notice['message'] = 'این بخش تنظیمات وجود ندارد.';

            return $notice;
        }

        $scope = AdminClinicSelector::establish(
            $actor,
            AdminClinicSelector::requested_clinic_id( $post ),
            RolesAndCapabilities::CONFIG
        );
        if ( null === $scope ) {
            $notice['state']   = 'denied';
            $notice['message'] = 'مطب درخواستشده معتبر نیست یا عضویت فعال و مجوز پیکربندی آن را ندارید.';

            return $notice;
        }
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.
        $clinic_id           = (int) $scope->clinicId;
        $notice['clinic_id'] = $clinic_id;

        $nonce = isset( $post['_wpnonce'] ) && is_scalar( $post['_wpnonce'] ) ? sanitize_text_field( (string) $post['_wpnonce'] ) : '';
        if ( ! wp_verify_nonce( $nonce, self::ACTION . '_' . $clinic_id ) ) {
            $notice['state']   = 'nonce';
            $notice['message'] = 'اعتبارسنجی ناموفق؛ صفحه را دوباره باز کنید.';

            return $notice;
        }

        // 067 — «بازنشانی به پیش‌فرض»: همان nonce و همان مسیرِ نوشتن؛ فقط
        // به‌جای مقادیرِ فرم، پیش‌فرضِ Settings::DEFAULTS برای همین بخش نوشته می‌شود.
        $is_reset = isset( $post['cpms_reset'] ) && '1' === (string) $post['cpms_reset'];

        try {
            $result = $is_reset
                ? self::service()->reset( $actor, $clinic_id, $section )
                : self::service()->update( $actor, $clinic_id, $section, self::collect_input( $section, $post ) );
        } catch ( ClinicSettingsException $e ) {
            $notice['state']   = ClinicSettingsException::PERMISSION_DENIED === $e->errorCode() ? 'denied' : 'error';
            $notice['message'] = $e->getMessage();
            $errors            = $e->data()['errors'] ?? array();
            $notice['errors']  = is_array( $errors ) ? array_map( 'strval', $errors ) : array();

            return $notice;
        }

        $notice['state'] = $result['noop'] ? 'noop' : 'saved';
        if ( $is_reset ) {
            $notice['message'] = $result['noop']
                ? 'مقادیر همین حالا پیش‌فرض بودند؛ چیزی عوض نشد.'
                : sprintf( 'بازنشانی انجام شد (%s مقدار به پیش‌فرض برگشت).', PersianDigits::format_int( count( $result['changed'] ) ) );

            return $notice;
        }
        $notice['message'] = $result['noop']
            ? 'تغییری لازم نبود؛ مقدارهای فعلی همان بودند.'
            : sprintf( 'ذخیره شد (%s مقدار تغییر کرد).', PersianDigits::format_int( count( $result['changed'] ) ) );

        return $notice;
    }

    /**
     * Only the fields of this section are read; everything else in the request
     * is ignored, and the service refuses a key outside the whitelist.
     *
     * @param array<string, mixed> $post
     *
     * @return array<string, mixed>
     */
    private static function collect_input( string $section, array $post ): array {
        if ( ClinicSettingsService::SECTION_PRACTICE === $section ) {
            $input = array();
            foreach ( array( 'name', 'address', 'phone' ) as $field ) {
                $input[ $field ] = isset( $post[ $field ] ) && is_scalar( $post[ $field ] )
                    ? sanitize_text_field( (string) $post[ $field ] )
                    : '';
            }

            return $input;
        }

        // PHP turns '.' and ' ' in a top-level POST name into '_', so a field
        // named `booking.min_lead_hours` would arrive as
        // `booking_min_lead_hours`. The form therefore posts one array
        // (`cpms_setting[key]`), whose keys keep their dots, and only the keys
        // of this section are read from it.
        $posted = isset( $post['cpms_setting'] ) && is_array( $post['cpms_setting'] ) ? $post['cpms_setting'] : array();
        $input  = array();
        foreach ( ClinicSettingsService::fields( $section ) as $key => $unused ) {
            if ( isset( $posted[ $key ] ) && is_scalar( $posted[ $key ] ) ) {
                $input[ $key ] = sanitize_text_field( (string) $posted[ $key ] );
            }
        }

        return $input;
    }

    private static function render_practice_form( int $clinic_id ): void {
        $row = App::clinicRepository()->find( $clinic_id );
        if ( ! is_array( $row ) ) {
            echo '<div class="notice notice-error inline"><p>' . esc_html( 'اطلاعات این مطب خوانده نشد.' ) . '</p></div>';

            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cpms-settings-form="<?php echo esc_attr( ClinicSettingsService::SECTION_PRACTICE ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
            <input type="hidden" name="section" value="<?php echo esc_attr( ClinicSettingsService::SECTION_PRACTICE ); ?>">
            <input type="hidden" name="clinic_id" value="<?php echo (int) $clinic_id; ?>">
            <?php wp_nonce_field( self::ACTION . '_' . $clinic_id ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="cpms-practice-name">نام مطب</label></th>
                    <td>
                        <input id="cpms-practice-name" class="regular-text" type="text" name="name" required maxlength="190" value="<?php echo esc_attr( (string) ( $row['name'] ?? '' ) ); ?>">
                        <p class="description">همین نام در نسخهٔ چاپی نسخه و در پیام‌ها به بیمار نشان داده می‌شود.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="cpms-practice-address">نشانی</label></th>
                    <td>
                        <textarea id="cpms-practice-address" class="large-text" rows="2" name="address" maxlength="255"><?php echo esc_textarea( (string) ( $row['address'] ?? '' ) ); ?></textarea>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="cpms-practice-phone">تلفن</label></th>
                    <td>
                        <input id="cpms-practice-phone" class="regular-text" type="text" name="phone" maxlength="32" value="<?php echo esc_attr( (string) ( $row['phone'] ?? '' ) ); ?>">
                    </td>
                </tr>
                <tr>
                    <th scope="row">نشانی اینترنتی مطب (ثابت)</th>
                    <td>
                        <code><?php echo esc_html( (string) ( $row['slug'] ?? '' ) ); ?></code>
                        <p class="description">پس از راه‌اندازی تغییر نمی‌کند؛ اگر لازم شد با پشتیبانی تماس بگیرید.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">منطقهٔ زمانی (ثابت)</th>
                    <td>
                        <code><?php echo esc_html( (string) ( $row['timezone'] ?? '' ) ); ?></code>
                        <p class="description">زمان کاری هر شعبه در صفحهٔ «شعبه‌ها» تعیین می‌شود.</p>
                    </td>
                </tr>
            </table>
            <p class="submit"><button type="submit" class="button button-primary">ذخیرهٔ اطلاعات مطب</button></p>
        </form>
        <?php
    }

    private static function render_fields_form( string $section, int $clinic_id ): void {
        $settings = App::settingsFactory()->forClinic( $clinic_id );
        $fields   = ClinicSettingsService::fields( $section );
        ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cpms-settings-form="<?php echo esc_attr( $section ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
            <input type="hidden" name="section" value="<?php echo esc_attr( $section ); ?>">
            <input type="hidden" name="clinic_id" value="<?php echo (int) $clinic_id; ?>">
            <?php wp_nonce_field( self::ACTION . '_' . $clinic_id ); ?>
            <table class="form-table" role="presentation">
                <?php foreach ( $fields as $key => $field ) : ?>
                    <?php
                    $input_id = 'cpms-setting-' . str_replace( '.', '-', (string) $key );
                    $value    = $settings->get( (string) $key );
                    ?>
                    <tr>
                        <th scope="row"><label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( (string) ( $field['label'] ?? $key ) ); ?></label></th>
                        <td>
                            <?php if ( 'enum' === (string) ( $field['type'] ?? 'int' ) ) : ?>
                                <select id="<?php echo esc_attr( $input_id ); ?>" name="cpms_setting[<?php echo esc_attr( (string) $key ); ?>]">
                                    <?php foreach ( (array) ( $field['enum'] ?? array() ) as $choice ) : ?>
                                        <option value="<?php echo esc_attr( (string) $choice ); ?>" <?php selected( (string) $value, (string) $choice ); ?>><?php echo esc_html( (string) $choice ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php elseif ( 'bool' === (string) ( $field['type'] ?? 'int' ) ) : ?>
                                <label><input id="<?php echo esc_attr( $input_id ); ?>" type="checkbox" name="cpms_setting[<?php echo esc_attr( (string) $key ); ?>]" value="1" <?php checked( (bool) $value ); ?>> فعال</label>
                            <?php elseif ( 'int' === (string) ( $field['type'] ?? 'int' ) ) : ?>
                                <input id="<?php echo esc_attr( $input_id ); ?>" class="small-text" type="number" inputmode="numeric" name="cpms_setting[<?php echo esc_attr( (string) $key ); ?>]"
                                    min="<?php echo (int) ( $field['min'] ?? 0 ); ?>" max="<?php echo (int) ( $field['max'] ?? 0 ); ?>"
                                    value="<?php echo esc_attr( (string) $value ); ?>" required>
                                <?php if ( isset( $field['unit'] ) ) : ?>
                                    <span class="description"><?php echo esc_html( (string) $field['unit'] ); ?></span>
                                <?php endif; ?>
                            <?php else : ?>
                                <input id="<?php echo esc_attr( $input_id ); ?>" class="regular-text" type="text" name="cpms_setting[<?php echo esc_attr( (string) $key ); ?>]" value="<?php echo esc_attr( (string) $value ); ?>">
                            <?php endif; ?>
                            <?php if ( ! empty( $field['help'] ) ) : ?>
                                <p class="description"><?php echo esc_html( (string) $field['help'] ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <?php if ( ClinicSettingsService::SECTION_BOOKING === $section ) : ?>
                <?php self::render_schedule_note( $settings ); ?>
            <?php endif; ?>
            <p class="submit">
                <button type="submit" class="button button-primary"><?php echo esc_html( sprintf( 'ذخیرهٔ تنظیمات %s', (string) ( ClinicSettingsService::sections()[ $section ]['label'] ?? $section ) ) ); ?></button>
                <?php // 067 — بازنشانیِ همین بخش؛ تأییدِ کاربر با confirm همان روی دکمه است. ?>
                <button type="submit" class="button" name="cpms_reset" value="1" onclick="return confirm('همهٔ مقادیر این بخش از نو به پیش‌فرض برگردد؟')"><?php echo esc_html( 'بازنشانی به پیش‌فرض' ); ?></button>
            </p>
        </form>
        <?php
    }

    /**
     * Duration and capacity come from the slot rows of each schedule, so the
     * screen says what a change there affects and that booked appointments do
     * not move. Nothing is offered for editing here because no code would
     * apply it to existing schedules.
     *
     * @param \ClinicCore\Settings\Settings $settings
     */
    private static function render_schedule_note( $settings ): void {
        $duration = PersianDigits::format_int( (int) $settings->get( 'booking.duration_default_min', 20 ) );
        $capacity = PersianDigits::format_int( (int) $settings->get( 'booking.slot_capacity_default', 1 ) );
        ?>
        <h2>مدت و ظرفیت نوبت</h2>
        <p class="description">
            مدت هر نوبت (<strong><?php echo esc_html( $duration ); ?> دقیقه</strong>) و ظرفیت هر نوبت (<strong><?php echo esc_html( $capacity ); ?> بیمار</strong>)
            در جدول برنامهٔ کاری هر پزشک و در ردیف‌های اسلات ذخیره می‌شود، نه در این صفحه.
            اگر در صفحهٔ «پزشکان و شیفت‌ها» برنامه را تغییر دهید، فقط اسلات‌های تازه با مقدار تازه ساخته می‌شوند؛
            نوبت‌های ثبت‌شده مدت و ظرفیت خودشان را نگه می‌دارند و جابه‌جا نمی‌شوند.
        </p>
        <?php
    }

    private static function render_notice(): void {
        $notice = self::take_notice();
        if ( null === $notice ) {
            return;
        }
        $class = match ( $notice['state'] ) {
            'saved', 'noop' => 'notice-success',
            'denied', 'nonce' => 'notice-error',
            default => 'notice-error',
        };
        echo '<div class="notice ' . esc_attr( $class ) . ' inline" data-cpms-settings-notice="' . esc_attr( (string) $notice['state'] ) . '"><p>' . esc_html( (string) $notice['message'] ) . '</p>';
        if ( array() !== (array) ( $notice['errors'] ?? array() ) ) {
            echo '<ul>';
            foreach ( (array) $notice['errors'] as $field => $message ) {
                echo '<li><code>' . esc_html( (string) $field ) . '</code>: ' . esc_html( (string) $message ) . '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }

    /**
     * @param array{state: string, section: string, clinic_id: int, message: string, errors: array<string, string>} $notice
     */
    private static function remember_notice( array $notice ): void {
        set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), $notice, 5 * MINUTE_IN_SECONDS );
    }

    /**
     * @return array{state: string, section: string, clinic_id: int, message: string, errors: array<string, string>}|null
     */
    private static function take_notice(): ?array {
        $key    = self::NOTICE_TRANSIENT . get_current_user_id();
        $notice = get_transient( $key );
        delete_transient( $key );

        return is_array( $notice ) && isset( $notice['state'], $notice['message'] )
            ? array(
                'state'     => (string) $notice['state'],
                'section'   => (string) ( $notice['section'] ?? '' ),
                'clinic_id' => (int) ( $notice['clinic_id'] ?? 0 ),
                'message'   => (string) $notice['message'],
                'errors'    => (array) ( $notice['errors'] ?? array() ),
            )
            : null;
    }

    /**
     * @param array{state: string, section: string, clinic_id: int, message: string, errors: array<string, string>} $notice
     */
    private static function return_url( array $notice ): string {
        $args = array( 'page' => 'cpms-settings' );
        if ( '' !== (string) $notice['section'] ) {
            $args['section'] = (string) $notice['section'];
        }
        if ( (int) $notice['clinic_id'] > 0 ) {
            $args['clinic_id'] = (int) $notice['clinic_id'];
        }

        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }
}
