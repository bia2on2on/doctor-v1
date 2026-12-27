<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * ملی‌پیامک (Melipayamak) — built from the official page read 2026-12-24:
 *   https://docs.melipayamak.com/webservice-rest/rest-shared-number/rest-base-service-number?lang=fa
 *
 * Quoted from that page:
 *   Endpoint `https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber`
 *   Body     `username` (string, required), `password` (string, required — "رمز API
 *            حساب؛ از بخش تنظیمات وب‌سرویس دریافت می‌شود"), `text` (string, required),
 *            `to` (string, required), `bodyId` (integer, required — "شناسه متن
 *            خدماتی تأییدشده در سامانه").
 *   Response `Value` (a record id longer than 15 digits on success), `RetStatus`
 *            ("مقدار ۱ به معنی موفقیت است"), `StrRetStatus`.
 *   Error codes are listed on the page: 0 wrong username/password, 2 insufficient
 *   credit, -4 the body id is wrong or not approved yet, 18 invalid mobile, and so on.
 *
 * This panel's approved-pattern method is the one the box calls "pattern
 * sending": the clinic registers the text in the panel once and sends its
 * `bodyId` plus the variable values.
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class MelipayamakSmsProvider extends AbstractHttpSmsProvider {

    public const ID  = 'melipayamak';
    public const URL = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';

    /** Persian explanations of the return codes the official page lists. */
    private const CODE_TEXT = [
        '0'   => 'نام کاربری یا رمز عبور صحیح نیست.',
        '2'   => 'اعتبار کافی نیست.',
        '6'   => 'سامانه در حال به‌روزرسانی است.',
        '7'   => 'متن حاوی واژهٔ فیلترشده است.',
        '10'  => 'کاربر فعال نیست.',
        '11'  => 'ارسال انجام نشد.',
        '12'  => 'مدارک کاربر کامل نیست.',
        '18'  => 'شمارهٔ موبایل معتبر نیست.',
        '19'  => 'سقف محدودیت روزانهٔ API تکمیل شده است.',
        '-1'  => 'دسترسی به وب‌سرویس خدماتی غیرفعال است.',
        '-2'  => 'در هر فراخوانی فقط یک شمارهٔ موبایل قابل ارسال است.',
        '-3'  => 'خط ارسال در سیستم تعریف نشده است.',
        '-4'  => 'شناسهٔ متن صحیح نیست یا هنوز تأیید نشده است.',
        '-5'  => 'متن ارسالی با متغیرهای متن پیش‌فرض همخوانی ندارد.',
        '-6'  => 'خطای داخلی رخ داده است.',
        '-10' => 'ارسال لینک در متغیرهای الگو مجاز نیست.',
    ];

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'ملی‌پیامک (Melipayamak)';
    }

    public function documentationUrl(): string {
        return 'https://docs.melipayamak.com/webservice-rest/rest-shared-number/rest-base-service-number?lang=fa';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'username' => [ 'label' => 'نام کاربری پنل', 'secret' => false, 'required' => true ],
            'password' => [ 'label' => 'رمز وب‌سرویس / کلید API', 'secret' => true, 'required' => true ],
        ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        throw new SmsSendException(
            'ملی‌پیامک در مطب‌بان فقط با الگوی تأییدشده ارسال می‌شود. شناسهٔ الگو را در تنظیمات وارد کنید.',
            false,
            'CLINIC_SMS_PATTERN_REQUIRED'
        );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        $this->require_fields( $creds );

        if ( preg_match( '/^\d+$/', $template_id ) !== 1 ) {
            throw new SmsSendException( 'شناسهٔ الگوی ملی‌پیامک باید عدد باشد.', false, 'CLINIC_SMS_PATTERN_REQUIRED' );
        }

        // The panel takes the variable values as one ordered string in `text`.
        $text = implode( ';', array_values( $variables ) );

        $result = $this->postJson(
            self::URL,
            [],
            [
                'username' => (string) $creds['username'],
                'password' => (string) $creds['password'],
                'text'     => $text,
                'to'       => $this->localMobile( $mobile ),
                'bodyId'   => (int) $template_id,
            ],
            (int) ( $opts['timeout_sec'] ?? 15 )
        );

        $json = $result['json'];
        $ret  = (int) ( $json['RetStatus'] ?? 0 );
        if ( $ret !== 1 ) {
            $value = (string) ( $json['Value'] ?? '' );
            $said  = self::CODE_TEXT[ $value ] ?? self::CODE_TEXT[ (string) $ret ] ?? $this->provider_error( $json, 'پاسخ نامعتبر از پنل' );
            throw new SmsSendException( 'ملی‌پیامک نپذیرفت: ' . $said, false, 'CLINIC_SMS_PROVIDER_REJECTED' );
        }

        $ref = (string) ( $json['Value'] ?? '' );

        return [ 'provider_ref' => $ref === '' ? null : $ref ];
    }
}
