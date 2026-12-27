<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Http;

/**
 * The real client, built on the WordPress HTTP API.
 *
 * `redirection` is 0 on purpose: redirects are NOT followed automatically. The
 * custom-connection adapter follows them by hand so that each hop can be put
 * through the SSRF guard again (box B7: "refuses private or local addresses,
 * including after redirects"). Letting WordPress follow a redirect would skip
 * that check.
 */
final class WpSmsHttpClient implements SmsHttpClient {

    public function post( string $url, array $headers, string $body, int $timeout_sec ): array {
        $response = wp_remote_post(
            $url,
            [
                'headers'     => $headers,
                'body'        => $body,
                'timeout'     => max( 1, $timeout_sec ),
                'redirection' => 0,
                'sslverify'   => true,
            ]
        );

        return $this->normalise( $response );
    }

    public function get( string $url, array $headers, int $timeout_sec ): array {
        $response = wp_remote_get(
            $url,
            [
                'headers'     => $headers,
                'timeout'     => max( 1, $timeout_sec ),
                'redirection' => 0,
                'sslverify'   => true,
            ]
        );

        return $this->normalise( $response );
    }

    /**
     * @param array<string, mixed>|\WP_Error $response
     * @return array{status:int, body:string, headers:array<string,string>, error:string|null}
     */
    private function normalise( $response ): array {
        if ( is_wp_error( $response ) ) {
            return [ 'status' => 0, 'body' => '', 'headers' => [], 'error' => $response->get_error_message() ];
        }

        $raw     = wp_remote_retrieve_headers( $response );
        $headers = [];
        if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
            foreach ( (array) $raw->getAll() as $name => $value ) {
                $headers[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
            }
        } elseif ( is_array( $raw ) ) {
            foreach ( $raw as $name => $value ) {
                $headers[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
            }
        }

        return [
            'status'  => (int) wp_remote_retrieve_response_code( $response ),
            'body'    => (string) wp_remote_retrieve_body( $response ),
            'headers' => $headers,
            'error'   => null,
        ];
    }
}
