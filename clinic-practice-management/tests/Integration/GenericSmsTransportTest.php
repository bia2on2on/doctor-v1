<?php
declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Infrastructure\Sms\Providers\GenericApiSmsProvider;
use ClinicCore\Infrastructure\Sms\SmsSendException;

final class GenericSmsTransportTest extends \WP_UnitTestCase {
    public function test_configured_request_and_persian_failure_without_a_network_call(): void {
        $url = 'https://93.184.216.34/messages';
        $provider = new GenericApiSmsProvider( [ 'endpoint' => $url, 'response' => [ 'success_field' => 'status' ], 'auth_header' => 'X-Key', 'auth_format' => '{key}', 'extra_headers' => [ 'X-Route' => 'fixture' ] ] );
        $calls = 0;
        $double = function ( $pre, $args, $target ) use ( &$calls, $url ) {
            self::assertSame( $url, $target );
            self::assertSame( 'POST', $args['method'] );
            self::assertSame( 0, $args['redirection'] );
            self::assertTrue( $args['reject_unsafe_urls'] );
            self::assertSame( 'sample', $args['headers']['X-Key'] );
            self::assertSame( 'fixture', $args['headers']['X-Route'] );
            self::assertSame( 'سلام', json_decode( $args['body'], true )['message'] );
            ++$calls;
            return match ( $calls ) {
                1 => [ 'response' => [ 'code' => 200 ], 'body' => '{"message_id":"ref","status":"ok"}' ],
                2 => new \WP_Error( 'network', 'private diagnostic' ),
                default => [ 'response' => [ 'code' => 200 ], 'body' => 'invalid response' ],
            };
        };
        add_filter( 'pre_http_request', $double, 10, 3 );
        try {
            self::assertSame( [ 'provider_ref' => 'ref' ], $provider->sendText( [ 'api_key' => 'sample' ], '09000000000', 'سلام' ) );
            try {
                $provider->sendText( [ 'api_key' => 'sample' ], '09000000000', 'سلام' );
                self::fail( 'Expected transport failure.' );
            } catch ( SmsSendException $e ) {
                self::assertSame( 'CLINIC_SMS_PROVIDER_UNREACHABLE', $e->errorCode );
                self::assertSame( 'پنل پیامک در دسترس نیست؛ اتصال برقرار نشد', $e->getMessage() );
            }
            try {
                $provider->sendText( [ 'api_key' => 'sample' ], '09000000000', 'سلام' );
                self::fail( 'A configured success field must be present.' );
            } catch ( SmsSendException $e ) {
                self::assertSame( 'CLINIC_SMS_PROVIDER_ERROR', $e->errorCode );
                self::assertSame( 'پنل پیامک ارسال را تأیید نکرد؛ تنظیمات اتصال را بررسی کنید.', $e->getMessage() );
            }
            self::assertSame( 3, $calls );
        } finally {
            remove_filter( 'pre_http_request', $double );
        }
    }
}
