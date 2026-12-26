<?php

declare(strict_types=1);

namespace ClinicCore\Application\Sms;

use ClinicCore\Domain\Sms\SmsEvents;

/**
 * Pattern sending, and what happens when the pattern code is missing (box B5).
 *
 * The box names four events that must go out as an approved pattern rather than
 * as free text: the recall, the login code, the booking confirmation and the
 * appointment reminder. Each one needs a pattern code (the panel's approved
 * template id) stored in the existing 029 SMS settings, under
 * `sms.templates.<event>.template_id`.
 *
 * The rule when that code is empty is stated plainly in the box: do not send,
 * and show a Persian warning with a link to the setting. This class is the one
 * place that decides it, so no caller can accidentally fall back to free text.
 */
final class PatternGuard {

    /**
     * The four events the box names.
     *
     * @var list<string>
     */
    public const PATTERN_EVENTS = [
        SmsEvents::RECALL,
        SmsEvents::OTP,
        SmsEvents::APPT_CONFIRMED,
        SmsEvents::APPT_REMINDER,
    ];

    /** The admin screen the warning links to. */
    public const SETTINGS_SLUG = 'cpms-sms-settings';

    public static function needs_pattern( string $event ): bool {
        return in_array( $event, self::PATTERN_EVENTS, true );
    }

    /**
     * The stored pattern code for this event in this Clinic.
     *
     * @param array<string, mixed> $templates the `sms.templates` setting
     */
    public static function pattern_code( array $templates, string $event ): string {
        $code = $templates[ $event ]['template_id'] ?? '';

        return is_string( $code ) ? trim( $code ) : '';
    }

    /**
     * Whether this event may be sent through the panel.
     *
     * @param array<string, mixed> $templates the `sms.templates` setting
     * @return array{allowed: bool, code: string, warning: string, link: string}
     */
    public static function check( array $templates, string $event, ?string $settings_url = null ): array {
        if ( ! self::needs_pattern( $event ) ) {
            return [ 'allowed' => true, 'code' => '', 'warning' => '', 'link' => '' ];
        }

        $code = self::pattern_code( $templates, $event );
        if ( $code !== '' ) {
            return [ 'allowed' => true, 'code' => $code, 'warning' => '', 'link' => '' ];
        }

        $info  = SmsEvents::info( $event );
        $label = $info === null ? $event : $info['label'];

        return [
            'allowed' => false,
            'code'    => '',
            'warning' => self::warning_text( $label ),
            'link'    => $settings_url ?? self::settings_url(),
        ];
    }

    public static function warning_text( string $event_label ): string {
        return 'کد الگو (پترن) برای «' . $event_label . '» تنظیم نشده است؛ به همین دلیل پیامک ارسال نشد.'
            . ' ابتدا در تنظیمات پیامک، کد الگوی تأییدشدهٔ پنل را وارد کنید.';
    }

    /** The Persian «تنظیمات پیامک» link shown with the warning. */
    public static function settings_url(): string {
        if ( function_exists( 'admin_url' ) ) {
            return (string) admin_url( 'admin.php?page=' . self::SETTINGS_SLUG );
        }

        return 'admin.php?page=' . self::SETTINGS_SLUG;
    }

    /**
     * The whole warning as one HTML line, for the admin screens.
     *
     * The escaping helpers come from WordPress. When this is called where
     * WordPress is not loaded — a pure unit test, for instance — the fallback
     * below escapes with the same rules, so the class has no hard dependency on
     * the runtime.
     */
    public static function warning_html( string $event_label, ?string $settings_url = null ): string {
        $url  = $settings_url ?? self::settings_url();
        $text = self::warning_text( $event_label );

        $safe_text = function_exists( 'esc_html' ) ? esc_html( $text ) : htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
        $safe_url  = function_exists( 'esc_url' ) ? esc_url( $url ) : htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );

        return '<p class="notice notice-warning"><strong>ارسال نشد.</strong> '
            . $safe_text
            . ' <a href="' . $safe_url . '">رفتن به تنظیمات پیامک</a></p>';
    }
}
