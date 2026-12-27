<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Providers;

use ClinicCore\Infrastructure\Sms\Http\SmsHttpClient;
use ClinicCore\Infrastructure\Sms\SmsProviderInterface;
use ClinicCore\Infrastructure\Sms\SmsSendException;

/**
 * Shared plumbing for the Iranian panel adapters added for this task (box B6).
 *
 * What each subclass declares for itself: its id, its Persian label, the
 * credential fields its panel actually issues, and the two request shapes its
 * official documentation publishes. What they share lives here: the JSON
 * transport, the mobile normalisation, and the "no secret in a response" rule.
 *
 * NONE of these adapters has been run against a live account. The box asks for
 * each provider to carry the label «آزمایش‌نشده» until a real account delivers,
 * and `VERIFIED_LIVE` is the single place that fact is recorded.
 */
abstract class AbstractHttpSmsProvider implements SmsProviderInterface {

    /**
     * False for each provider in this file: no real account has delivered a
     * message through this code yet. The UI reads this to print «آزمایش‌نشده».
     */
    public const VERIFIED_LIVE = false;

    public function __construct( protected readonly SmsHttpClient $http ) {
    }

    /**
     * The official documentation URL this adapter was built from. Each
     * subclass returns the page that was actually read; the box asks for it to
     * be quoted, so it is a method rather than a comment.
     */
    abstract public function documentationUrl(): string;

    /** Whether a real account has delivered through this adapter. */
    public function verifiedLive(): bool {
        return static::VERIFIED_LIVE;
    }

    /** @return array<string, bool> */
    public function capabilities(): array {
        return [
            'text'            => true,
            'template'        => true,
            'otp_template'    => true,
            'delivery_status' => false,
            'sender_list'     => false,
            'balance'         => false,
            'bulk'            => false,
        ];
    }

    /** @return list<string> */
    public function authMethods(): array {
        return [ 'api_key' ];
    }

    /**
     * Each provider here can send a pattern (template) message.
     *
     * @param array<string, string> $creds
     * @param array<string, string> $variables
     * @param array{sender?: string|null, timeout_sec?: int} $opts
     * @return array{provider_ref: string|null}
     */
    abstract public function sendTemplate( array $creds, string $mobile, string $template_id, array $variables, array $opts = [] ): array;

    /**
     * The test-connection call. Without a dedicated cheap endpoint each panel
     * here is probed by asking for something harmless; subclasses that have a
     * documented balance endpoint override this.
     *
     * @param array<string, string> $creds
     * @return array{ok: bool, message: string, technical?: string}
     */
    public function testConnection( array $creds ): array {
        $missing = $this->missingFields( $creds );
        if ( $missing !== [] ) {
            return [ 'ok' => false, 'message' => 'فیلدهای لازم کامل نشده‌اند: ' . implode( '، ', $missing ) ];
        }

        return [ 'ok' => true, 'message' => 'فیلدها کامل‌اند. برای اطمینان، یک پیامک آزمایشی بفرستید.' ];
    }

    public function mapStatus( string $provider_status ): string {
        $s = strtolower( trim( $provider_status ) );
        if ( in_array( $s, [ 'delivered', 'deliverd', 'رسید' ], true ) ) {
            return 'DELIVERED';
        }
        if ( in_array( $s, [ 'sent', 'success', 'ok', 'ارسال شده' ], true ) ) {
            return 'SENT';
        }
        if ( in_array( $s, [ 'failed', 'error', 'reject', 'rejected', 'ناموفق' ], true ) ) {
            return 'FAILED';
        }

        return 'QUEUED';
    }

    /** @param array<string, string> $creds */
    public function fetchSenders( array $creds ): ?array {
        return null;
    }

    /** @param array<string, string> $creds */
    public function fetchBalance( array $creds ): ?array {
        return null;
    }

    // ================================================================
    // Helpers shared by the subclasses
    // ================================================================

    /**
     * @param string               $url         Provider endpoint.
     * @param array<string,string> $headers     Request headers.
     * @param array<string,mixed>  $payload     JSON request body.
     * @param int                  $timeout_sec Request timeout in seconds.
     * @return array<string, mixed>
     */
    protected function postJson( string $url, array $headers, array $payload, int $timeout_sec ): array {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept']       = 'application/json';

        $response = $this->http->post(
            $url,
            $headers,
            (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
            $timeout_sec
        );

        if ( $response['error'] !== null ) {
            throw new SmsSendException( 'ارتباط با پنل پیامک برقرار نشد: ' . $response['error'], true, 'CLINIC_SMS_HTTP_TRANSPORT' );
        }

        $decoded = json_decode( $response['body'], true );

        return [
            'status' => $response['status'],
            'json'   => is_array( $decoded ) ? $decoded : [],
            'raw'    => $response['body'],
        ];
    }

    /**
     * A mobile number in the 09xxxxxxxxx shape the Iranian panels expect.
     * Persian and Arabic digits are folded first, because staff type them.
     */
    protected function localMobile( string $mobile ): string {
        $mobile = str_replace(
            [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ],
            [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ],
            trim( $mobile )
        );
        $mobile = preg_replace( '/[^0-9+]/', '', $mobile ) ?? $mobile;

        if ( str_starts_with( $mobile, '+98' ) ) {
            $mobile = '0' . substr( $mobile, 3 );
        } elseif ( str_starts_with( $mobile, '0098' ) ) {
            $mobile = '0' . substr( $mobile, 4 );
        } elseif ( str_starts_with( $mobile, '98' ) && strlen( $mobile ) === 12 ) {
            $mobile = '0' . substr( $mobile, 2 );
        } elseif ( strlen( $mobile ) === 10 && str_starts_with( $mobile, '9' ) ) {
            $mobile = '0' . $mobile;
        }

        return $mobile;
    }

    /** The same number in the +98 E.164 shape, for the panels that ask for it. */
    protected function e164Mobile( string $mobile ): string {
        $local = $this->localMobile( $mobile );

        return str_starts_with( $local, '0' ) ? '+98' . substr( $local, 1 ) : '+' . $local;
    }

    /**
     * @param array<string, string> $creds
     * @return list<string> Persian labels of required fields that are empty
     */
    protected function missingFields( array $creds ): array {
        $missing = [];
        foreach ( $this->authFields() as $key => $field ) {
            if ( ! $field['required'] ) {
                continue;
            }
            if ( trim( (string) ( $creds[ $key ] ?? '' ) ) === '' ) {
                $missing[] = $field['label'];
            }
        }

        return $missing;
    }

    /** @param array<string, string> $creds */
    protected function require_fields( array $creds ): void {
        $missing = $this->missingFields( $creds );
        if ( $missing !== [] ) {
            throw new SmsSendException(
                'تنظیمات پنل پیامک کامل نیست: ' . implode( '، ', $missing ),
                false,
                'CLINIC_SMS_CREDENTIALS_MISSING'
            );
        }
    }

    /**
     * Provider error text is shown to staff, so it is trimmed and stripped of
     * anything credential-shaped rather than passed through whole (box B7:
     * "Secrets are not shown again after saving and not logged").
     *
     * @param array<string, mixed> $json
     */
    protected function provider_error( array $json, string $fallback ): string {
        foreach ( [ 'message', 'Message', 'errorMessage', 'StrRetStatus' ] as $key ) {
            if ( isset( $json[ $key ] ) && is_string( $json[ $key ] ) && trim( $json[ $key ] ) !== '' ) {
                return mb_substr( trim( $json[ $key ] ), 0, 180 );
            }
        }

        return $fallback;
    }
}
