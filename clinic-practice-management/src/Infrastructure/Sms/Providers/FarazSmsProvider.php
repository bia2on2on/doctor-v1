<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * فراز اس‌ام‌اس (FarazSMS / IranPayamak).
 *
 * THE BOX SAYS: "Do not assume FarazSMS equals IPPanel without evidence."
 * I did not assume it, and the evidence points the other way — FarazSMS is NOT
 * IPPanel. Built from the official documentation read on 2026-12-24:
 *   https://docs.farazsms.com/llms.txt  (read in full, quoted below)
 *   https://docs.farazsms.com/en/service/post-ws-v1-sms-pattern
 *
 * Quoted from https://docs.farazsms.com/llms.txt:
 *   "Base URL: https://api.iranpayamak.com"
 *   "Authentication: send your web-service key in the `Api-Key` request header
 *    (`Api-Key: <your-key>`)."
 *   "Endpoint: `POST /ws/v1/sms/simple`"
 *
 * Quoted from the pattern page:
 *   `POST https://api.iranpayamak.com/ws/v1/sms/pattern` with body
 *   `code`, `attributes`, `recipient`, `line_number`, `number_format`
 *   and `number_format` "english | persian".
 *
 * So: a different host, a different auth header, a different body shape and a
 * different response envelope from IPPanel (edge.ippanel.com/v1, Authorization
 * header, sending_type/from_number/recipients/params). Evidence for the split
 * is documented here rather than assumed; the two adapters are kept separate.
 *
 * The same llms.txt page also states that recipients use the local form
 * `09120000000` (no +98).
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class FarazSmsProvider extends AbstractHttpSmsProvider {

    public const ID   = 'farazsms';
    public const BASE = 'https://api.iranpayamak.com';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'فراز اس‌ام‌اس (FarazSMS)';
    }

    public function documentationUrl(): string {
        return 'https://docs.farazsms.com/en/service/post-ws-v1-sms-pattern';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'api_key'     => [ 'label' => 'کلید وب‌سرویس (Api-Key)', 'secret' => true, 'required' => true ],
            'line_number' => [ 'label' => 'شمارهٔ خط ارسال', 'secret' => false, 'required' => true ],
        ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'line_number'   => (string) $creds['line_number'],
            'text'          => $message,
            'recipients'    => [ $this->localMobile( $mobile ) ],
            'number_format' => 'english',
        ];

        return $this->dispatch( $creds, '/ws/v1/sms/simple', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'code'          => $template_id,
            'recipient'     => $this->localMobile( $mobile ),
            'attributes'    => $variables,
            'line_number'   => (string) $creds['line_number'],
            'number_format' => 'english',
        ];

        return $this->dispatch( $creds, '/ws/v1/sms/pattern', $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /**
     * @param array<string, string> $creds
     * @param array<string, mixed> $payload
     * @return array{provider_ref: string|null}
     */
    private function dispatch( array $creds, string $path, array $payload, int $timeout ): array {
        $result = $this->postJson(
            self::BASE . $path,
            [ 'Api-Key' => (string) $creds['api_key'] ],
            $payload,
            $timeout
        );

        $json = $result['json'];
        if ( ( $json['status'] ?? '' ) !== 'success' ) {
            $message = $this->provider_error( $json, 'پاسخ نامعتبر از پنل' );
            throw new SmsSendException( 'فراز اس‌ام‌اس نپذیرفت: ' . $message, $result['status'] >= 500, 'CLINIC_SMS_PROVIDER_REJECTED' );
        }

        $data = is_array( $json['data'] ?? null ) ? $json['data'] : [];
        $ref  = $data['id'] ?? null;

        return [ 'provider_ref' => $ref === null ? null : (string) $ref ];
    }
}
