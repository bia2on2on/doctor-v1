<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\Http\SmsHttpClient;
use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * Kavenegar — built from https://kavenegar.com/rest.html (read 2026-12-24).
 *
 * Quoted from that page:
 *   Call shape  `https://api.kavenegar.com/v1/{API-KEY}/Scope/MethodName.OutputFormat`
 *   Simple send `https://api.kavenegar.com/v1/{API-KEY}/sms/send.json`
 *               params `receptor` (required), `message` (required), `sender` (optional)
 *   Pattern     `https://api.kavenegar.com/v1/{API-KEY}/verify/lookup.json`
 *               params `receptor` (required), `template` (required, the approved
 *               pattern name), `token` (required), plus `token10`, `token20`.
 *   Response    `return.status` 200 means the call succeeded; `return.message`
 *               explains anything else.
 *   Mobile      the page documents 09121234567 / 00989121234567 / +989121234567
 *               as accepted recipient shapes, so the local 09… form is used.
 *
 * NOTE: the API key travels in the URL path on this provider, which is what its
 * documentation specifies. This adapter writes no credential into a log line.
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class KavenegarSmsProvider extends AbstractHttpSmsProvider {

    public const ID   = 'kavenegar';
    public const BASE = 'https://api.kavenegar.com/v1';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'کاوه‌نگار (Kavenegar)';
    }

    public function documentationUrl(): string {
        return 'https://kavenegar.com/rest.html';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'api_key' => [ 'label' => 'کلید API', 'secret' => true, 'required' => true ],
            'sender'  => [ 'label' => 'شمارهٔ فرستنده (اختیاری)', 'secret' => false, 'required' => false ],
        ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'receptor' => $this->localMobile( $mobile ),
            'message'  => $message,
        ];
        if ( trim( (string) ( $creds['sender'] ?? '' ) ) !== '' ) {
            $payload['sender'] = (string) $creds['sender'];
        }

        return $this->dispatch( $creds, 'sms/send.json', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        $this->require_fields( $creds );

        // Kavenegar's lookup method takes named token slots rather than a free
        // map, so the values are placed into token, token10, token20 in order.
        $values = array_values( $variables );

        $payload = [
            'receptor' => $this->localMobile( $mobile ),
            'template' => $template_id,
            'token'    => (string) ( $values[0] ?? '' ),
        ];
        if ( isset( $values[1] ) ) {
            $payload['token10'] = (string) $values[1];
        }
        if ( isset( $values[2] ) ) {
            $payload['token20'] = (string) $values[2];
        }

        return $this->dispatch( $creds, 'verify/lookup.json', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /**
     * @param array<string, string> $creds
     * @param array<string, string> $payload
     * @return array{provider_ref: string|null}
     */
    private function dispatch( array $creds, string $method, array $payload, int $timeout ): array {
        $url = self::BASE . '/' . rawurlencode( (string) $creds['api_key'] ) . '/' . $method;

        $result = $this->postJson( $url, [], $payload, $timeout );

        $ret    = is_array( $result['json']['return'] ?? null ) ? $result['json']['return'] : [];
        $status = (int) ( $ret['status'] ?? 0 );
        if ( $status !== 200 ) {
            $message = is_string( $ret['message'] ?? null ) ? (string) $ret['message'] : 'پاسخ نامعتبر از پنل';
            throw new SmsSendException( 'کاوه‌نگار نپذیرفت: ' . $message, $status >= 500 || $status === 409, 'CLINIC_SMS_PROVIDER_REJECTED' );
        }

        $entries = $result['json']['entries'] ?? null;
        $ref     = null;
        if ( is_array( $entries ) && $entries !== [] ) {
            $first = reset( $entries );
            if ( is_array( $first ) && isset( $first['messageid'] ) ) {
                $ref = (string) $first['messageid'];
            }
        }

        return [ 'provider_ref' => $ref ];
    }
}
