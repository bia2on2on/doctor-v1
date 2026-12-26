<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\Http\SmsHttpClient;
use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * IPPanel — including MaxSMS (box B6: "IPPanel (includes MaxSMS; build first)").
 *
 * BUILT FROM, and the request shape below is taken from:
 *   https://ippanelcom.github.io/Edge-Document/docs/send/
 *   https://ippanelcom.github.io/Edge-Document/docs/send/pattern
 * read on 2026-12-24. Quoted from that page:
 *   Base URL  `https://edge.ippanel.com/v1`
 *   Header    `Authorization: YOUR_TOKEN_HERE`
 *   Endpoint  `POST {base_url}/api/send`
 *   Pattern body keys: `sending_type` = "pattern", `from_number` (E.164),
 *   `code` (the pattern code), `recipients` (array, one entry), `params`
 *   (object whose keys match the placeholders).
 *   Success: `data.message_outbox_ids[]`, `meta.status` = true.
 *
 * WHY MaxSMS IS THE SAME ADAPTER — and this is NOT an assumption: the box says
 * IPPanel "includes MaxSMS", and the MaxSMS site itself says so. On
 * https://www.max-sms.ir/ippanel-smsreseller/ (read 2026-12-24) the panel
 * operator answers a question about which panels work under IPPanel with
 * «کارگزار اصلی که MaxSMS میباشد» — "the main broker, which is MaxSMS". So
 * MaxSMS is an IPPanel reseller. The base URL is still configurable, because a
 * reseller panel may serve the same API under its own host.
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class IppanelSmsProvider extends AbstractHttpSmsProvider {

    public const ID = 'ippanel';

    public function __construct(
        SmsHttpClient $http,
        private readonly string $default_base_url = 'https://edge.ippanel.com/v1'
    ) {
        parent::__construct( $http );
    }

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'IPPanel (شامل MaxSMS)';
    }

    public function documentationUrl(): string {
        return 'https://ippanelcom.github.io/Edge-Document/docs/send/pattern';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'api_key'     => [ 'label' => 'کلید دسترسی (API Key)', 'secret' => true, 'required' => true ],
            'from_number' => [ 'label' => 'شمارهٔ فرستنده (قالب +98…)', 'secret' => false, 'required' => true ],
            'base_url'    => [ 'label' => 'نشانی سرویس (برای MaxSMS یا نماینده)', 'secret' => false, 'required' => false ],
        ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'sending_type' => 'webservice',
            'from_number'  => $this->e164Mobile( (string) $creds['from_number'] ),
            'recipients'   => [ $this->e164Mobile( $mobile ) ],
            'message'      => $message,
        ];

        return $this->dispatch( $creds, $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        $this->require_fields( $creds );

        $payload = [
            'sending_type' => 'pattern',
            'from_number'  => $this->e164Mobile( (string) $creds['from_number'] ),
            'code'         => $template_id,
            'recipients'   => [ $this->e164Mobile( $mobile ) ],
            'params'       => $variables,
        ];

        return $this->dispatch( $creds, $payload, (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /**
     * @param array<string, string> $creds
     * @param array<string, mixed> $payload
     * @return array{provider_ref: string|null}
     */
    private function dispatch( array $creds, array $payload, int $timeout ): array {
        $base = trim( (string) ( $creds['base_url'] ?? '' ) );
        $base = $base === '' ? $this->default_base_url : rtrim( $base, '/' );

        $result = $this->postJson(
            $base . '/api/send',
            [ 'Authorization' => (string) $creds['api_key'] ],
            $payload,
            $timeout
        );

        $json = $result['json'];
        $meta = is_array( $json['meta'] ?? null ) ? $json['meta'] : [];
        if ( ( $meta['status'] ?? false ) !== true ) {
            throw new SmsSendException(
                'IPPanel نپذیرفت: ' . $this->provider_error( $meta, 'پاسخ نامعتبر از پنل' ),
                $result['status'] >= 500,
                'CLINIC_SMS_PROVIDER_REJECTED'
            );
        }

        $ids = is_array( $json['data']['message_outbox_ids'] ?? null ) ? $json['data']['message_outbox_ids'] : [];

        return [ 'provider_ref' => $ids === [] ? null : (string) $ids[0] ];
    }
}
