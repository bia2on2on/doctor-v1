<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\CustomEndpointGuard;
use ClinicCore\Infrastructure\Sms\Http\SmsHttpClient;
use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * «اتصال سفارشی» — the clinic's own SMS bridge (box B6, B7).
 *
 * The clinic supplies an https endpoint and the field names its bridge expects;
 * this adapter posts JSON and reads a success field back. The box asks for two
 * guarantees and both are enforced here rather than promised:
 *
 *   - https only, private and local addresses refused, INCLUDING AFTER
 *     REDIRECTS (box B7). The client is configured not to follow redirects;
 *     this adapter follows them by hand and puts each hop through
 *     `CustomEndpointGuard::assert_safe()` before it is requested. A redirect
 *     to 127.0.0.1 or to 169.254.169.254 is therefore refused at the hop, not
 *     discovered afterwards.
 *   - the credential field is a secret, so it is stored sealed and is not shown
 *     again after saving (box B7).
 *
 * NOT VERIFIED AGAINST A LIVE ACCOUNT — labelled «آزمایش‌نشده».
 */
final class CustomConnectionSmsProvider extends AbstractHttpSmsProvider {

    public const ID = 'custom_connection';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'اتصال سفارشی (وب‌سرویس خود مطب)';
    }

    public function documentationUrl(): string {
        return 'https://github.com/bia2on2on/clinic-practice-management/blob/main/docs/sms/adding-provider.md';
    }

    /** @return array<string, array{label: string, secret: bool, required: bool}> */
    public function authFields(): array {
        return [
            'endpoint'      => [ 'label' => 'نشانی سرویس (فقط https)', 'secret' => false, 'required' => true ],
            'api_key'       => [ 'label' => 'کلید دسترسی', 'secret' => true, 'required' => false ],
            'auth_header'   => [ 'label' => 'نام سرآیند احراز هویت', 'secret' => false, 'required' => false ],
            'success_field' => [ 'label' => 'نام فیلد موفقیت در پاسخ', 'secret' => false, 'required' => false ],
        ];
    }

    public function authMethods(): array {
        return [ 'api_key', 'bearer' ];
    }

    /** @param array<string, string> $creds @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendText( array $creds, string $mobile, string $message, array $opts = [] ): array {
        return $this->send( $creds, [ 'mobile' => $this->localMobile( $mobile ), 'message' => $message, 'mode' => 'text' ], (int) ( $opts['timeout_sec'] ?? 15 ) );
    }

    /** @param array<string, string> $creds @param array<string, string> $variables @param array<string, mixed> $opts @return array{provider_ref: string|null} */
    public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array {
        return $this->send(
            $creds,
            [
                'mobile'     => $this->localMobile( $mobile ),
                'mode'       => 'pattern',
                'pattern'    => $template_id,
                'parameters' => $variables,
            ],
            (int) ( $opts['timeout_sec'] ?? 15 )
        );
    }

    /**
     * @param array<string, string> $creds
     * @param array<string, mixed> $payload
     * @return array{provider_ref: string|null}
     */
    private function send( array $creds, array $payload, int $timeout ): array {
        $this->require_fields( $creds );

        $url = trim( (string) $creds['endpoint'] );
        CustomEndpointGuard::assert_safe( $url );

        $headers = [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ];
        $key     = trim( (string) ( $creds['api_key'] ?? '' ) );
        if ( $key !== '' ) {
            $header = trim( (string) ( $creds['auth_header'] ?? '' ) );
            $headers[ $header === '' ? 'Authorization' : $header ] = $header === '' ? 'Bearer ' . $key : $key;
        }

        $body      = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        $redirects = 0;

        while ( true ) {
            $response = $this->http->post( $url, $headers, $body, $timeout );

            if ( $response['error'] !== null ) {
                throw new SmsSendException( 'ارتباط با سرویس پیامک برقرار نشد: ' . $response['error'], true, 'CLINIC_SMS_HTTP_TRANSPORT' );
            }

            $status = $response['status'];
            if ( $status < 300 || $status >= 400 ) {
                break;
            }

            // A redirect. Refuse it unless the NEXT hop is also a public https
            // address, and refuse it outright beyond the hop limit.
            $location = $this->redirect_target( $response['headers'] ?? [] );
            if ( $location === null ) {
                throw new SmsSendException( 'سرویس پیامک با تغییر مسیر پاسخ داد و نشانی مقصد روشن نیست.', false, 'CLINIC_SMS_ENDPOINT_INVALID' );
            }

            ++$redirects;
            if ( $redirects > CustomEndpointGuard::MAX_REDIRECTS ) {
                throw new SmsSendException( 'سرویس پیامک بیش از اندازه تغییر مسیر داد.', false, CustomEndpointGuard::ERR_TOO_MANY_HOPS );
            }

            $url = $this->absolute_url( $url, $location );
            CustomEndpointGuard::assert_safe( $url );
        }

        $decoded = json_decode( $response['body'], true );
        $json    = is_array( $decoded ) ? $decoded : [];

        $field = trim( (string) ( $creds['success_field'] ?? '' ) );
        if ( $field === '' ) {
            $field = 'success';
        }

        $ok = $json[ $field ] ?? null;
        if ( $ok === null ) {
            $ok = $json['ok'] ?? ( $json['status'] ?? null );
        }
        $accepted = $ok === true || $ok === 1 || $ok === '1' || $ok === 'true' || $ok === 'success' || $ok === 'ok';
        if ( ! $accepted ) {
            throw new SmsSendException( 'سرویس پیامک خود مطب ارسال را نپذیرفت.', $status >= 500, 'CLINIC_SMS_PROVIDER_REJECTED' );
        }

        $ref = $json['id'] ?? ( $json['message_id'] ?? ( $json['ref'] ?? null ) );

        return [ 'provider_ref' => $ref === null ? null : (string) $ref ];
    }

    /**
     * The Location header of a redirect, read from the response headers the
     * client returned (header names arrive lower-cased).
     *
     * @param array<string, string> $headers
     */
    private function redirect_target( array $headers ): ?string {
        $location = $headers['location'] ?? null;

        return is_string( $location ) && trim( $location ) !== '' ? trim( $location ) : null;
    }

    private function absolute_url( string $base, string $location ): string {
        if ( preg_match( '#^https?://#i', $location ) === 1 ) {
            return $location;
        }
        $parts = wp_parse_url( $base );
        if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
            return $location;
        }
        $prefix = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

        return str_starts_with( $location, '/' ) ? $prefix . $location : $prefix . '/' . $location;
    }
}
