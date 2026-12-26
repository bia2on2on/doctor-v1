<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinic;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Authorization\AuthorizationService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Settings\Settings;
use ClinicCore\Settings\SettingsFactory;
use ClinicCore\Settings\SettingsUnavailableException;

/**
 * The one writer for per-Clinic settings that a manager edits on a screen (P1 spine).
 *
 * Why this class exists: before it, the only writer of booking policy was the
 * setup wizard, so after setup a practice could not change its own booking
 * window afterwards. This service is the shared, validated path for each Clinic
 * settings screen; the setup wizard and the new «تنظیمات» sections both reach
 * the same storage through it.
 *
 * Contract (each write):
 *  - actor signed in, an explicit trusted Clinic, and CONFIG in that Clinic
 *    (durable active membership + Clinic-scoped capability, DENY > GRANT);
 *  - licence stage OP_SETTINGS_WRITE must allow the write;
 *  - only keys from the section whitelist are accepted (runtime/telemetry keys
 *    are not writable from a screen);
 *  - each value is validated before the first write, so a rejected form
 *    leaves no partial state;
 *  - the whole form is one atomic `set_many`, and Settings audits each real
 *    change as SETTING_UPDATE (no-op writes are not audited).
 *
 * Extension point for parallel packages (P2 files/finance/appearance, P3 SMS/
 * login/retention): `register_group()` declares one more section with its own
 * keys, labels and ranges; the screen and the writer pick it up without
 * touching this file. See docs/clinic-settings-extension-point.md.
 */
final class ClinicSettingsService {
    public const SECTION_PRACTICE = 'practice';
    public const SECTION_BOOKING  = 'booking';

    /**
     * Telemetry keys written by the system. They are refused here even if a
     * future group tries to declare one, because a screen write would break
     * the audit/no-audit split and could fake a job's health.
     *
     * @var list<string>
     */
    public const RUNTIME_KEYS = array( 'jobs.last_tick_at', 'backup.last_run_at', 'sms.last_test' );

    /** Largest accepted value for a per-account active-appointment cap. */
    private const CAP_MAX = 20;

    /**
     * P1 booking keys. Each entry is one control on «نوبتدهی».
     *
     * booking.duration_default_min and booking.slot_capacity_default are NOT
     * here on purpose: the effective duration and capacity live in each
     * schedule's slot rows, and appointments copy the slot row they were
     * booked on. A clinic-wide default would silently rewrite nothing, so the
     * screen shows the stored defaults read-only with that explanation
     * (see ClinicSettingsPage::render_section()).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function booking_fields(): array {
        return array(
            'booking.min_lead_hours'                      => array(
                'label' => 'کمترین فاصله تا نوبت (ساعت)',
                'help'  => 'بیمار آنلاین تا این تعداد ساعت پیش از شروع نوبت نمی‌تواند رزرو کند. منشی و پزشک این محدودیت را ندارند.',
                'type'  => 'int',
                'min'   => 1,
                'max'   => 72,
                'unit'  => 'ساعت',
            ),
            'booking.max_future_days'                     => array(
                'label' => 'تا چند روز آینده می‌توان نوبت گرفت',
                'help'  => 'بازه‌ای که تقویم نوبت‌دهی برای بیمار باز است.',
                'type'  => 'int',
                'min'   => 1,
                'max'   => 365,
                'unit'  => 'روز',
            ),
            'booking.cancel_deadline_hours'               => array(
                'label' => 'مهلت لغو نوبت توسط بیمار (ساعت)',
                'help'  => 'پس از این مهلت، لغو نوبت از سمت بیمار بسته می‌شود؛ منشی همیشه می‌تواند لغو کند.',
                'type'  => 'int',
                'min'   => 0,
                'max'   => 168,
                'unit'  => 'ساعت',
            ),
            'booking.reschedule_deadline_hours'           => array(
                'label' => 'مهلت جابه‌جایی نوبت توسط بیمار (ساعت)',
                'help'  => 'پس از این مهلت، بیمار نمی‌تواند نوبت را جابه‌جا کند.',
                'type'  => 'int',
                'min'   => 0,
                'max'   => 168,
                'unit'  => 'ساعت',
            ),
            'booking.max_active_appointments_per_account' => array(
                'label' => 'سقف نوبت فعال هر حساب بیمار',
                'help'  => 'فقط برای رزرو آنلاین توسط خود بیمار است. نوبتی که منشی یا پزشک ثبت می‌کند شمرده نمی‌شود.',
                'type'  => 'int',
                'min'   => 1,
                'max'   => self::CAP_MAX,
                'unit'  => 'نوبت',
            ),
        );
    }

    /**
     * Sections added by other packages at runtime.
     *
     * @var array<string, array{label: string, description: string, fields: array<string, array<string, mixed>>}>
     */
    private static array $registered = array();

    public function __construct(
        private readonly AuthorizationService $authz,
        private readonly ClinicProfileService $profile,
        private readonly SettingsFactory $settings_factory
    ) {
    }

    /**
     * Declare one more settings section (extension point for P2/P3).
     *
     * A registration may only add a section and its keys; it does not replace
     * the two sections this package owns, and a key registered twice or a
     * runtime key is refused so parallel packages do not silently shadow each
     * other or write telemetry.
     *
     * @param array{label: string, description?: string, fields: array<string, array<string, mixed>>} $definition
     */
    public static function register_group( string $section, array $definition ): void {
        $section = sanitize_key( $section );
        if ( '' === $section || in_array( $section, array( self::SECTION_PRACTICE, self::SECTION_BOOKING ), true ) ) {
            throw new \InvalidArgumentException( 'section is reserved: ' . $section );
        }
        if ( ! isset( $definition['label'] ) || ! isset( $definition['fields'] ) || ! is_array( $definition['fields'] ) ) {
            throw new \InvalidArgumentException( 'definition needs a label and a fields map' );
        }
        $fields = array();
        foreach ( $definition['fields'] as $key => $field ) {
            $key = (string) $key;
            if ( in_array( $key, self::RUNTIME_KEYS, true ) ) {
                throw new \InvalidArgumentException( 'runtime key is not writable: ' . $key );
            }
            if ( isset( self::all_fields()[ $key ] ) || isset( $fields[ $key ] ) ) {
                throw new \InvalidArgumentException( 'key already registered: ' . $key );
            }
            $fields[ $key ] = $field;
        }
        self::$registered[ $section ] = array(
            'label'       => (string) $definition['label'],
            'description' => (string) ( $definition['description'] ?? '' ),
            'fields'      => $fields,
        );
    }

    /** Test seam: forget registered sections. */
    public static function reset_registered_groups(): void {
        self::$registered = array();
    }

    /**
     * Sections the settings screen can render, in menu order.
     *
     * @return array<string, array{label: string, description: string, fields: array<string, array<string, mixed>>}>
     */
    public static function sections(): array {
        return array(
            self::SECTION_PRACTICE => array(
                'label'       => 'اطلاعات مطب',
                'description' => 'نام، نشانی و تلفن مطب را اینجا تغییر دهید؛ همین اطلاعات در نسخهٔ چاپی و پیام‌ها استفاده می‌شود.',
                'fields'      => array(),
            ),
            self::SECTION_BOOKING  => array(
                'label'       => 'نوبت‌دهی',
                'description' => 'قواعد نوبت‌دهی همین مطب را تعیین کنید. تغییر این عددها روی نوبت‌های ثبت‌شده اثر ندارد.',
                'fields'      => self::booking_fields(),
            ),
        ) + self::$registered;
    }

    /**
     * Keys of one section (empty for the practice section, whose values live in
     * the cpms_clinics row and are validated by ClinicProfileService).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields( string $section ): array {
        $sections = self::sections();

        return $sections[ $section ]['fields'] ?? array();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function all_fields(): array {
        $all = array();
        foreach ( self::sections() as $section ) {
            $all += $section['fields'];
        }

        return $all;
    }

    public static function owns( string $section ): bool {
        return isset( self::sections()[ $section ] );
    }

    /**
     * Validate and write one section for one trusted Clinic.
     *
     * @param array<string, mixed> $input raw request values (already unslashed)
     *
     * @return array{section: string, clinic_id: int, changed: list<string>, noop: bool}
     *
     * @throws ClinicSettingsException
     */
    public function update( int $actor_user_id, int $clinic_id, string $section, array $input ): array {
        if ( $actor_user_id <= 0 ) {
            throw new ClinicSettingsException( ClinicSettingsException::AUTH_REQUIRED, 'برای تغییر تنظیمات باید وارد شوید.', 401 );
        }
        if ( $clinic_id <= 0 ) {
            throw new ClinicSettingsException( ClinicSettingsException::SCOPE_REQUIRED, 'زمینهٔ مطب معتبر لازم است.', 400 );
        }
        if ( ! self::owns( $section ) ) {
            throw new ClinicSettingsException( ClinicSettingsException::UNKNOWN_SECTION, 'این بخش تنظیمات وجود ندارد.', 400 );
        }

        $license_decision = App::licenseGate()->assert( LicenseGate::OP_SETTINGS_WRITE );
        if ( ! $license_decision->allowed ) {
            App::op()->warning(
                'license.blocked',
                array( 'operation' => LicenseGate::OP_SETTINGS_WRITE, 'reason' => $license_decision->reason )
            );

            throw new ClinicSettingsException( ClinicSettingsException::LICENSE_BLOCKED, 'مجوز سامانه اجازهٔ تغییر تنظیمات را نمی‌دهد.', 503 );
        }

        try {
            $this->authz->authorize( $actor_user_id, $clinic_id, RolesAndCapabilities::CONFIG );
        } catch ( AuthorizationException $e ) {
            if ( 'AUTH_UNAUTHENTICATED' === $e->getErrorCode() ) {
                throw new ClinicSettingsException( ClinicSettingsException::AUTH_REQUIRED, 'برای تغییر تنظیمات باید وارد شوید.', 401 );
            }

            throw new ClinicSettingsException( ClinicSettingsException::PERMISSION_DENIED, 'دسترسی لازم برای تغییر تنظیمات این مطب را ندارید.', 403 );
        }

        if ( self::SECTION_PRACTICE === $section ) {
            return $this->update_practice( $actor_user_id, $clinic_id, $input );
        }

        return $this->update_keys( $actor_user_id, $clinic_id, $section, $input );
    }

    /**
     * بازنشانیِ یک بخشِ کلید-محور به پیش‌فرضِ ثبت‌شده در Settings::DEFAULTS
     * (067 — بستهٔ B، گزینهٔ «بازنشانی به پیش‌فرض» با تأیید کاربر).
     *
     * همان دروازه‌هایِ به‌روزرسانی (ورود، مطبِ مجوزدار، مجوزِ نوشتنِ تنظیمات
     * و لایسنس) اینجا هم بررسی می‌شوند؛ «اطلاعات مطب» پیش‌فرض ندارد و پاسخ
     * خطای صریح می‌گیرد. نوشتن با یک set_manyِ اتمیک انجام می‌شود.
     *
     * @return array{section: string, clinic_id: int, changed: list<string>, noop: bool}
     *
     * @throws ClinicSettingsException
     */
    public function reset( int $actor_user_id, int $clinic_id, string $section ): array {
        if ( $actor_user_id <= 0 ) {
            throw new ClinicSettingsException( ClinicSettingsException::AUTH_REQUIRED, 'برای بازنشانی تنظیمات باید وارد شوید.', 401 );
        }
        if ( $clinic_id <= 0 ) {
            throw new ClinicSettingsException( ClinicSettingsException::SCOPE_REQUIRED, 'زمینهٔ مطب معتبر لازم است.', 400 );
        }
        if ( ! self::owns( $section ) ) {
            throw new ClinicSettingsException( ClinicSettingsException::UNKNOWN_SECTION, 'این بخش تنظیمات وجود ندارد.', 400 );
        }
        if ( self::SECTION_PRACTICE === $section ) {
            throw new ClinicSettingsException(
                ClinicSettingsException::VALIDATION,
                'اطلاعات مطب دادهٔ پروندهٔ مطب است و پیش‌فرضی برای بازنشانی ندارد.',
                400
            );
        }

        $license_decision = App::licenseGate()->assert( LicenseGate::OP_SETTINGS_WRITE );
        if ( ! $license_decision->allowed ) {
            App::op()->warning(
                'license.blocked',
                array( 'operation' => LicenseGate::OP_SETTINGS_WRITE, 'reason' => $license_decision->reason )
            );

            throw new ClinicSettingsException( ClinicSettingsException::LICENSE_BLOCKED, 'مجوز سامانه اجازهٔ تغییر تنظیمات را نمی‌دهد.', 503 );
        }

        try {
            $this->authz->authorize( $actor_user_id, $clinic_id, RolesAndCapabilities::CONFIG );
        } catch ( AuthorizationException $e ) {
            if ( 'AUTH_UNAUTHENTICATED' === $e->getErrorCode() ) {
                throw new ClinicSettingsException( ClinicSettingsException::AUTH_REQUIRED, 'برای بازنشانی تنظیمات باید وارد شوید.', 401 );
            }

            throw new ClinicSettingsException( ClinicSettingsException::PERMISSION_DENIED, 'دسترسی لازم برای تغییر تنظیمات این مطب را ندارید.', 403 );
        }

        $fields = self::fields( $section );
        $writes = array();
        foreach ( $fields as $key => $unused_field ) {
            if ( ! array_key_exists( (string) $key, Settings::DEFAULTS ) ) {
                throw new ClinicSettingsException(
                    ClinicSettingsException::VALIDATION,
                    'این بخش برای بعضی کلیدها پیش‌فرض ثبت‌شده ندارد؛ بازنشانی انجام نشد.',
                    400,
                    array( 'keys' => array( (string) $key ) )
                );
            }
            $writes[ (string) $key ] = Settings::DEFAULTS[ (string) $key ];
        }

        try {
            $settings = $this->settings_factory->forClinic( $clinic_id );
            $changed  = array();
            foreach ( $writes as $key => $value ) {
                $before = $settings->get( $key );
                if ( $this->same_value( $before, $value ) ) {
                    continue;
                }
                $changed[ $key ] = $value;
            }
            if ( array() !== $changed ) {
                $settings->set_many( $changed, $actor_user_id );
            }
        } catch ( SettingsUnavailableException $e ) {
            throw new ClinicSettingsException( ClinicSettingsException::QUERY_FAILED, 'بازنشانی تنظیمات انجام نشد؛ دوباره تلاش کنید.', 500 );
        } catch ( \RuntimeException $e ) {
            throw new ClinicSettingsException( ClinicSettingsException::QUERY_FAILED, 'بازنشانی تنظیمات انجام نشد؛ دوباره تلاش کنید.', 500 );
        }

        return array(
            'section'   => $section,
            'clinic_id' => $clinic_id,
            'changed'   => array_keys( $changed ),
            'noop'      => array() === $changed,
        );
    }

    /**
     * «اطلاعات مطب» writes the canonical cpms_clinics row through
     * ClinicProfileService, which owns the validation and the audit
     * (CLINIC_PROFILE_UPDATED on real change only).
     *
     * @param array<string, mixed> $input
     *
     * @return array{section: string, clinic_id: int, changed: list<string>, noop: bool}
     */
    private function update_practice( int $actor_user_id, int $clinic_id, array $input ): array {
        $payload = array(
            'name'    => $input['name'] ?? '',
            'address' => $input['address'] ?? '',
            'phone'   => $input['phone'] ?? '',
        );
        try {
            $result = $this->profile->updateProfile( $actor_user_id, $clinic_id, $payload );
        } catch ( ClinicProfileException $e ) {
            $code = ClinicProfileException::PERMISSION_DENIED === $e->getErrorCode()
                ? ClinicSettingsException::PERMISSION_DENIED
                : ( ClinicProfileException::AUTH_REQUIRED === $e->getErrorCode()
                    ? ClinicSettingsException::AUTH_REQUIRED
                    : ( ClinicProfileException::QUERY_FAILED === $e->getErrorCode()
                        ? ClinicSettingsException::QUERY_FAILED
                        : ClinicSettingsException::VALIDATION ) );

            throw new ClinicSettingsException( $code, $e->getMessage(), $e->getHttpStatus(), $e->getData() );
        }

        $noop = (bool) ( $result['noop'] ?? false );

        return array(
            'section'   => self::SECTION_PRACTICE,
            'clinic_id' => $clinic_id,
            'changed'   => $noop ? array() : array( 'name', 'address', 'phone' ),
            'noop'      => $noop,
        );
    }

    /**
     * Whitelisted key/value section: validate everything, then one atomic write.
     *
     * @param array<string, mixed> $input
     *
     * @return array{section: string, clinic_id: int, changed: list<string>, noop: bool}
     */
    private function update_keys( int $actor_user_id, int $clinic_id, string $section, array $input ): array {
        $fields  = self::fields( $section );
        $unknown = array_values( array_diff( array_keys( $input ), array_keys( $fields ) ) );
        if ( array() !== $unknown ) {
            throw new ClinicSettingsException(
                ClinicSettingsException::UNKNOWN_KEY,
                'این مقدار در این بخش قابل تغییر نیست.',
                400,
                array( 'keys' => $unknown )
            );
        }

        $errors  = array();
        $writes  = array();
        $missing = array();
        foreach ( $fields as $key => $field ) {
            if ( ! array_key_exists( $key, $input ) ) {
                $missing[] = $key;
                continue;
            }
            $parsed = $this->parse_value( $field, $input[ $key ] );
            if ( is_wp_error( $parsed ) ) {
                $errors[ $key ] = $parsed->get_error_message();
                continue;
            }
            $writes[ $key ] = $parsed;
        }
        if ( array() !== $errors ) {
            throw new ClinicSettingsException(
                ClinicSettingsException::VALIDATION,
                'بعضی مقدارها درست نیست؛ هیچ تغییری ذخیره نشد.',
                400,
                array( 'errors' => $errors )
            );
        }
        if ( array() !== $missing ) {
            throw new ClinicSettingsException(
                ClinicSettingsException::VALIDATION,
                'همهٔ مقدارهای این بخش باید با هم فرستاده شوند؛ هیچ تغییری ذخیره نشد.',
                400,
                array( 'missing' => $missing )
            );
        }

        try {
            $settings = $this->settings_factory->forClinic( $clinic_id );
            $changed  = array();
            foreach ( $writes as $key => $value ) {
                $before = $settings->get( $key );
                if ( $this->same_value( $before, $value ) ) {
                    continue;
                }
                $changed[ $key ] = $value;
            }
            if ( array() !== $changed ) {
                $settings->set_many( $changed, $actor_user_id );
            }
        } catch ( SettingsUnavailableException $e ) {
            throw new ClinicSettingsException( ClinicSettingsException::QUERY_FAILED, 'ذخیرهٔ تنظیمات انجام نشد؛ دوباره تلاش کنید.', 500 );
        } catch ( \RuntimeException $e ) {
            throw new ClinicSettingsException( ClinicSettingsException::QUERY_FAILED, 'ذخیرهٔ تنظیمات انجام نشد؛ دوباره تلاش کنید.', 500 );
        }

        return array(
            'section'   => $section,
            'clinic_id' => $clinic_id,
            'changed'   => array_keys( $changed ),
            'noop'      => array() === $changed,
        );
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return int|string|bool|\WP_Error
     */
    private function parse_value( array $field, mixed $raw ) {
        $type = (string) ( $field['type'] ?? 'int' );
        if ( is_array( $raw ) ) {
            return new \WP_Error( 'invalid', 'مقدار باید یک عدد یا متن باشد.' );
        }
        $value = is_scalar( $raw ) ? trim( (string) $raw ) : '';

        if ( 'int' === $type ) {
            $value = self::latin_digits( $value );
            if ( 1 !== preg_match( '/^\d{1,9}$/', $value ) ) {
                return new \WP_Error( 'invalid', 'یک عدد کامل وارد کنید.' );
            }
            $int = (int) $value;
            $min = (int) ( $field['min'] ?? 0 );
            $max = (int) ( $field['max'] ?? PHP_INT_MAX );
            if ( $int < $min || $int > $max ) {
                return new \WP_Error(
                    'range',
                    sprintf( 'مقدار باید بین %s و %s باشد.', PersianDigits::format_int( $min ), PersianDigits::format_int( $max ) )
                );
            }

            return $int;
        }

        if ( 'bool' === $type ) {
            $truthy = array( '1', 'on', 'true', 'yes', 'بله' );
            $falsy  = array( '0', '', 'off', 'false', 'no', 'خیر' );
            if ( in_array( $value, $truthy, true ) ) {
                return true;
            }
            if ( in_array( $value, $falsy, true ) ) {
                return false;
            }

            return new \WP_Error( 'invalid', 'مقدار باید بله یا خیر باشد.' );
        }

        if ( 'enum' === $type ) {
            $choices = array_map( 'strval', (array) ( $field['enum'] ?? array() ) );
            if ( ! in_array( $value, $choices, true ) ) {
                return new \WP_Error( 'invalid', 'یکی از گزینه‌های فهرست را انتخاب کنید.' );
            }

            return $value;
        }

        $max_length = (int) ( $field['max_length'] ?? 255 );
        if ( mb_strlen( $value ) > $max_length ) {
            return new \WP_Error( 'too_long', sprintf( 'حداکثر %s نویسه مجاز است.', PersianDigits::format_int( $max_length ) ) );
        }
        if ( isset( $field['required'] ) && true === $field['required'] && '' === $value ) {
            return new \WP_Error( 'required', 'این مقدار را وارد کنید.' );
        }

        return $value;
    }

    private function same_value( mixed $before, int|string|bool $after ): bool {
        if ( is_bool( $after ) ) {
            return (bool) $before === $after;
        }
        if ( is_int( $after ) ) {
            return is_numeric( $before ) && (int) $before === $after;
        }

        return (string) $before === $after;
    }

    /** Persian and Arabic digits typed on a Persian keyboard become ASCII. */
    private static function latin_digits( string $value ): string {
        return strtr(
            $value,
            array(
                '۰' => '0',
                '۱' => '1',
                '۲' => '2',
                '۳' => '3',
                '۴' => '4',
                '۵' => '5',
                '۶' => '6',
                '۷' => '7',
                '۸' => '8',
                '۹' => '9',
                '٠' => '0',
                '١' => '1',
                '٢' => '2',
                '٣' => '3',
                '٤' => '4',
                '٥' => '5',
                '٦' => '6',
                '٧' => '7',
                '٨' => '8',
                '٩' => '9',
            )
        );
    }
}
