<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * SMS.ir — built from https://sms.ir/rest-api/ (read 2026-12-24).
 *
 * Quoted from that page:
 *   Pattern send — "URL: https://api.sms.ir/v1/send/verify"
 *     `Mobile` (String, required), `TemplateId` (Integer, required), `Parameters`
 *     (Array of Parameter Model, required) where each parameter is
 *     `Name` ("کلید تعیین شده در قالب (بدون در نظر گرفتن # در ابتدا و انتهای آن)")
 *     and `Value`.
 *   Simple send — "URL: https://api.sms.ir/v1/send" (query params) and the
 *     bulk form at /v1/send/bulk.
 *   The API key is sent in the `X-API-KEY` header.
 *
 * The Arabic label "خط خدماتی" on that page is what this product calls a
 * service line, which is why the pattern route is the one used for the recall,
 * the login code, the booking confirmation and the appointment reminder.
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class SmsIrSmsProvider extends AbstractHttpSmsProvider {

    public const ID   = 'smsir';
    public const BASE = 'https://api.sms.ir';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'اس‌ام‌اس‌دات‌آی‌آر (SMS.ir)';
    }

    public function documentationUrl(): string {
        return 'https://sms.ir/rest-api/';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'api_key'     => [ 'label' => 'کلید وب‌سرویس (X-API-KEY)', 'secret' => true, 'required' => true ],
            'line_number' => [ 'label' => 'شمارهٔ خط', 'secret' => false, 'required' => false ],
        ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'lineNumber'  => (int) ( $creds['line_number'] ?? 0 ),
            'messageText' => $message,
            'mobiles'     => [ $this->localMobile( $mobile ) ],
        ];

        return $this->dispatch( $creds, '/v1/send/bulk', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        $this->require_fields( $creds );

        if ( preg_match( '/^\d+$/', $template_id ) !== 1 ) {
            throw new SmsSendException( 'شناسهٔ قالب SMS.ir باید عدد باشد.', false, 'CLINIC_SMS_PATTERN_REQUIRED' );
        }

        $parameters = [];
        foreach ( $variables as $name => $value ) {
            $parameters[] = [ 'name' => (string) $name, 'value' => (string) $value ];
        }

        $payload = [
            'mobile'     => $this->localMobile( $mobile ),
            'templateId' => (int) $template_id,
            'parameters' => $parameters,
        ];

        return $this->dispatch( $creds, '/v1/send/verify', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /**
     * @param array<string, string> $creds
     * @param array<string, mixed> $payload
     * @return array{provider_ref: string|null}
     */
    private function dispatch( array $creds, string $path, array $payload, int $timeout ): array {
        $result = $this->postJson(
            self::BASE . $path,
            [ 'X-API-KEY' => (string) $creds['api_key'] ],
            $payload,
            $timeout
        );

        $json = $result['json'];
        if ( (int) ( $json['status'] ?? 0 ) !== 1 ) {
            $message = is_string( $json['message'] ?? null ) ? (string) $json['message'] : 'پاسخ نامعتبر از پنل';
            throw new SmsSendException( 'SMS.ir نپذیرفت: ' . $message, $result['status'] >= 500, 'CLINIC_SMS_PROVIDER_REJECTED' );
        }

        $data = is_array( $json['data'] ?? null ) ? $json['data'] : [];
        $ref  = $data['messageId'] ?? ( $data['packId'] ?? null );

        return [ 'provider_ref' => $ref === null ? null : (string) $ref ];
    }
}
