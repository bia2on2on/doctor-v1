<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * قاصدک (Ghasedak) — built from https://ghasedak.me/docs and
 * https://doc.ghasedak.me/otp-resend (read 2026-12-24).
 *
 * Quoted from https://ghasedak.me/docs:
 *   Simple send  `POST https://gateway.ghasedak.me/rest/api/v1/WebService/SendSingleSMS`
 *                params `ApiKey` (string, required), `message` (required),
 *                `lineNumber` (required), `receptor` (required), `sendDate`,
 *                `clientReferenceId`.
 *
 * Quoted from https://doc.ghasedak.me/otp-resend for the two OTP endpoints:
 *   `POST .../WebService/SendOtpSMS` takes a SINGLE `param`/`value` pair plus
 *   `mobile`, `clientReferenceId`, `templateName` in the JSON body.
 *   `POST .../WebService/SendOtpWithParams` takes a `receptors` array (each
 *   entry `{ mobile, clientReferenceId }`), `templateName`, and `param1`…`param10`
 *   in the JSON body. A template may hold as many as 10 parameters written
 *   `%param1%` … `%param10%`.
 *
 * This adapter uses SendOtpWithParams because the recall and reminder patterns
 * carry more than one variable, and SendOtpWithParams is the documented
 * endpoint that accepts multiple named parameters in one call. SendOtpSMS is
 * limited to a single param/value pair.
 *
 * Response envelope (both endpoints): `isSuccess`, `statusCode`, `message`,
 * `data` with `MessageId`.
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class GhasedakSmsProvider extends AbstractHttpSmsProvider {

    public const ID   = 'ghasedak';
    public const BASE = 'https://gateway.ghasedak.me/rest/api/v1/WebService';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'قاصدک (Ghasedak)';
    }

    public function documentationUrl(): string {
        return 'https://ghasedak.me/docs';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'api_key'     => [ 'label' => 'کلید API (ApiKey)', 'secret' => true, 'required' => true ],
            'line_number' => [ 'label' => 'شمارهٔ خط فرستنده', 'secret' => false, 'required' => false ],
        ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'message'  => $message,
            'receptor' => $this->localMobile( $mobile ),
        ];
        if ( trim( (string) ( $creds['line_number'] ?? '' ) ) !== '' ) {
            $payload['lineNumber'] = (string) $creds['line_number'];
        }

        return $this->dispatch( $creds, '/SendSingleSMS', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        $this->require_fields( $creds );

        // SendOtpWithParams takes `receptors` (array of {mobile, clientReferenceId}),
        // `templateName`, and `param1`…`param10` in the JSON body. This is the
        // documented endpoint for templates with multiple named parameters.
        // SendOtpSMS is limited to a single param/value pair, so it is not used
        // here when more than one variable is present.
        $client_ref = (string) ( $opts['client_reference_id'] ?? '' );
        if ( $client_ref === '' ) {
            $client_ref = 'cpms-' . substr( (string) $template_id, 0, 20 );
        }

        $payload = [
            'receptors'    => [
                [ 'mobile' => $this->localMobile( $mobile ), 'clientReferenceId' => $client_ref ],
            ],
            'templateName' => $template_id,
        ];

        $param_index = 1;
        foreach ( $variables as $value ) {
            if ( $param_index > 10 ) {
                break;
            }
            $payload[ 'param' . $param_index ] = (string) $value;
            ++$param_index;
        }

        return $this->dispatch( $creds, '/SendOtpWithParams', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /**
     * @param array<string, string> $creds
     * @param array<string, mixed> $payload
     * @return array{provider_ref: string|null}
     */
    private function dispatch( array $creds, string $path, array $payload, int $timeout ): array {
        $result = $this->postJson(
            self::BASE . $path,
            [ 'ApiKey' => (string) $creds['api_key'] ],
            $payload,
            $timeout
        );

        $json = $result['json'];
        $ok   = $json['isSuccess'] ?? ( $json['IsSuccess'] ?? false );
        if ( $ok !== true ) {
            $message = $this->provider_error( $json, 'پاسخ نامعتبر از پنل' );
            throw new SmsSendException( 'قاصدک نپذیرفت: ' . $message, $result['status'] >= 500, 'CLINIC_SMS_PROVIDER_REJECTED' );
        }

        $data = is_array( $json['data'] ?? null ) ? $json['data'] : [];
        $ref  = $data['messageId'] ?? ( $data['MessageId'] ?? null );

        return [ 'provider_ref' => $ref === null ? null : (string) $ref ];
    }
}
