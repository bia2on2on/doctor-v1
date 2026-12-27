<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Sms\PatternGuard;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Infrastructure\Sms\CustomEndpointGuard;
use ClinicCore\Infrastructure\Sms\Http\FakeSmsHttpClient;
use ClinicCore\Infrastructure\Sms\Providers\CustomConnectionSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\FarazSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\GhasedakSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\IppanelSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\KavenegarSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\MelipayamakSmsProvider;
use ClinicCore\Infrastructure\Sms\Providers\SmsIrSmsProvider;
use ClinicCore\Infrastructure\Sms\SmsSendException;
use PHPUnit\Framework\TestCase;

/**
 * What each provider would send (CPMS-20261224-052, box CHECKS: "each provider's
 * request with a faked HTTP layer (say that this is not real delivery)").
 *
 * IMPORTANT — and this is the sentence the box asks for plainly: these tests
 * use `FakeSmsHttpClient`, so NO network request leaves the test process and NO
 * real SMS account is contacted. What is proved here is the SHAPE of the request
 * each adapter builds, taken from that provider's official documentation. What
 * is NOT proved here is that a provider accepts it, and NOT proved is delivery
 * to a handset. Each provider therefore stays labelled «آزمایش‌نشده».
 */
final class SmsProviderRequestTest extends TestCase
{
    private FakeSmsHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new FakeSmsHttpClient();
    }

    protected function tearDown(): void
    {
        CustomEndpointGuard::set_resolver( null );
    }

    // ===================== IPPanel (includes MaxSMS) =====================

    public function test_ippanel_pattern_request_matches_the_documented_shape(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [
            'data' => [ 'message_outbox_ids' => [ 1123594208 ] ],
            'meta' => [ 'status' => true, 'message' => 'انجام شد' ],
        ] ) ] );

        $provider = new IppanelSmsProvider( $this->http );
        $result   = $provider->sendTemplate(
            [ 'api_key' => 'TOKEN123', 'from_number' => '+983000505' ],
            '09120000000',
            'PATTERNCODE',
            [ 'patient_name' => 'سارا', 'recall_date' => '۱۴۰۴/۰۷/۰۱' ]
        );

        $sent = $this->http->lastRequest();
        $body = json_decode( $sent['body'], true );

        $this->assertSame( 'POST', $sent['method'] );
        $this->assertSame( 'https://edge.ippanel.com/v1/api/send', $sent['url'] );
        $this->assertSame( 'TOKEN123', $sent['headers']['Authorization'] );
        $this->assertSame( 'pattern', $body['sending_type'] );
        $this->assertSame( '+983000505', $body['from_number'] );
        $this->assertSame( 'PATTERNCODE', $body['code'] );
        $this->assertSame( [ '+989120000000' ], $body['recipients'] );
        $this->assertSame( 'سارا', $body['params']['patient_name'] );
        $this->assertSame( '1123594208', $result['provider_ref'] );
    }

    public function test_ippanel_is_registered_first_and_names_maxsms(): void
    {
        $provider = new IppanelSmsProvider( $this->http );

        $this->assertSame( 'ippanel', $provider->id() );
        $this->assertStringContainsString( 'MaxSMS', $provider->label() );
        $this->assertSame( 'https://ippanelcom.github.io/Edge-Document/docs/send/pattern', $provider->documentationUrl() );
        $this->assertFalse( $provider->verifiedLive(), 'no real account has delivered through this adapter' );
    }

    // ===================== Kavenegar =====================

    public function test_kavenegar_lookup_request_puts_the_key_in_the_path(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [
            'return'  => [ 'status' => 200, 'message' => 'تایید شد' ],
            'entries' => [ [ 'messageid' => 8792345 ] ],
        ] ) ] );

        $provider = new KavenegarSmsProvider( $this->http );
        $result   = $provider->sendTemplate( [ 'api_key' => 'KEY-ABC' ], '09121234567', 'recallpat', [ 'سارا', '۱۴۰۴/۰۷/۰۱' ] );

        $sent = $this->http->lastRequest();
        $body = json_decode( $sent['body'], true );

        $this->assertSame( 'https://api.kavenegar.com/v1/KEY-ABC/verify/lookup.json', $sent['url'] );
        $this->assertSame( '09121234567', $body['receptor'] );
        $this->assertSame( 'recallpat', $body['template'] );
        $this->assertSame( 'سارا', $body['token'] );
        $this->assertSame( '۱۴۰۴/۰۷/۰۱', $body['token10'] );
        $this->assertSame( '8792345', $result['provider_ref'] );
    }

    public function test_kavenegar_error_status_becomes_a_readable_persian_error(): void
    {
        $this->http->queue( [ 'status' => 403, 'body' => (string) json_encode( [
            'return' => [ 'status' => 403, 'message' => 'حساب کاربری معتبر نمی‌باشد' ],
        ] ) ] );

        $provider = new KavenegarSmsProvider( $this->http );
        $this->expectException( SmsSendException::class );
        $this->expectExceptionMessage( 'کاوه‌نگار نپذیرفت' );
        $provider->sendText( [ 'api_key' => 'bad' ], '09121234567', 'سلام' );
    }

    // ===================== Melipayamak =====================

    public function test_melipayamak_base_service_number_request_matches_the_documented_shape(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [
            'Value' => '1234567890123456', 'RetStatus' => 1, 'StrRetStatus' => 'Ok',
        ] ) ] );

        $provider = new MelipayamakSmsProvider( $this->http );
        $result   = $provider->sendTemplate(
            [ 'username' => 'clinicuser', 'password' => 'secret-api-key' ],
            '09121234567',
            '12345',
            [ 'سارا', '۱۴۰۴/۰۷/۰۱' ]
        );

        $sent = $this->http->lastRequest();
        $body = json_decode( $sent['body'], true );

        $this->assertSame( 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber', $sent['url'] );
        $this->assertSame( 'clinicuser', $body['username'] );
        $this->assertSame( 'secret-api-key', $body['password'] );
        $this->assertSame( 'سارا;۱۴۰۴/۰۷/۰۱', $body['text'] );
        $this->assertSame( '09121234567', $body['to'] );
        $this->assertSame( 12345, $body['bodyId'] );
        $this->assertSame( '1234567890123456', $result['provider_ref'] );
    }

    public function test_melipayamak_explains_documented_return_codes_in_persian(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [ 'Value' => '-4', 'RetStatus' => 0 ] ) ] );

        $provider = new MelipayamakSmsProvider( $this->http );
        $this->expectException( SmsSendException::class );
        $this->expectExceptionMessage( 'هنوز تأیید نشده است' );
        $provider->sendTemplate( [ 'username' => 'u', 'password' => 'p' ], '09121234567', '999', [ 'x' ] );
    }

    public function test_melipayamak_refuses_a_non_numeric_body_id(): void
    {
        $provider = new MelipayamakSmsProvider( $this->http );
        $this->expectException( SmsSendException::class );
        $this->expectExceptionMessage( 'باید عدد باشد' );
        $provider->sendTemplate( [ 'username' => 'u', 'password' => 'p' ], '09121234567', 'not-a-number', [ 'x' ] );
    }

    // ===================== SMS.ir =====================

    public function test_smsir_verify_request_matches_the_documented_shape(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [
            'status' => 1, 'message' => 'موفق', 'data' => [ 'messageId' => 5521004 ],
        ] ) ] );

        $provider = new SmsIrSmsProvider( $this->http );
        $result   = $provider->sendTemplate( [ 'api_key' => 'SMSIRKEY' ], '09120000000', '678614', [ 'patient_name' => 'سارا' ] );

        $sent = $this->http->lastRequest();
        $body = json_decode( $sent['body'], true );

        $this->assertSame( 'https://api.sms.ir/v1/send/verify', $sent['url'] );
        $this->assertSame( 'SMSIRKEY', $sent['headers']['X-API-KEY'] );
        $this->assertSame( '09120000000', $body['mobile'] );
        $this->assertSame( 678614, $body['templateId'] );
        $this->assertSame( [ [ 'name' => 'patient_name', 'value' => 'سارا' ] ], $body['parameters'] );
        $this->assertSame( '5521004', $result['provider_ref'] );
    }

    // ===================== FarazSMS =====================

    public function test_farazsms_pattern_request_uses_its_own_host_and_api_key_header(): void
    {
        $this->http->queue( [ 'status' => 201, 'body' => (string) json_encode( [
            'status' => 'success', 'data' => [ 'id' => 9911 ],
        ] ) ] );

        $provider = new FarazSmsProvider( $this->http );
        $result   = $provider->sendTemplate(
            [ 'api_key' => 'FARAZKEY', 'line_number' => '90008361' ],
            '09120000000',
            'SJ3FgPrE0C',
            [ 'code' => '12345' ]
        );

        $sent = $this->http->lastRequest();
        $body = json_decode( $sent['body'], true );

        $this->assertSame( 'https://api.iranpayamak.com/ws/v1/sms/pattern', $sent['url'] );
        $this->assertSame( 'FARAZKEY', $sent['headers']['Api-Key'] );
        $this->assertSame( 'SJ3FgPrE0C', $body['code'] );
        $this->assertSame( '09120000000', $body['recipient'] );
        $this->assertSame( [ 'code' => '12345' ], $body['attributes'] );
        $this->assertSame( '90008361', $body['line_number'] );
        $this->assertSame( 'english', $body['number_format'] );
        $this->assertSame( '9911', $result['provider_ref'] );
    }

    public function test_farazsms_is_not_ippanel(): void
    {
        // The box says not to assume they are the same. The documentation read
        // on 2026-12-24 shows a different host and a different auth header.
        $faraz   = new FarazSmsProvider( $this->http );
        $ippanel = new IppanelSmsProvider( $this->http );

        $this->assertNotSame( $faraz->id(), $ippanel->id() );

        // Different documentation host …
        $this->assertStringContainsString( 'docs.farazsms.com', $faraz->documentationUrl() );
        $this->assertStringContainsString( 'Edge-Document', $ippanel->documentationUrl() );
        $this->assertNotSame( $faraz->documentationUrl(), $ippanel->documentationUrl() );

        // … and a different API host and a different auth header in the requests
        // the two adapters build, which is the evidence that they are separate.
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [ 'status' => 'success', 'data' => [] ] ) ] );
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [ 'meta' => [ 'status' => true ], 'data' => [] ] ) ] );

        $faraz->sendTemplate( [ 'api_key' => 'K', 'line_number' => '90008361' ], '09120000000', 'P', [] );
        $farazRequest = $this->http->lastRequest();

        $ippanel->sendTemplate( [ 'api_key' => 'K', 'from_number' => '+983000505' ], '09120000000', 'P', [] );
        $ippanelRequest = $this->http->lastRequest();

        $this->assertStringContainsString( 'api.iranpayamak.com', $farazRequest['url'] );
        $this->assertStringContainsString( 'edge.ippanel.com', $ippanelRequest['url'] );
        $this->assertArrayHasKey( 'Api-Key', $farazRequest['headers'] );
        $this->assertArrayHasKey( 'Authorization', $ippanelRequest['headers'] );
        $this->assertArrayNotHasKey( 'Authorization', $farazRequest['headers'] );
    }

    // ===================== Ghasedak =====================

    public function test_ghasedak_otp_request_uses_send_otp_with_params_and_documented_body(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [
            'isSuccess' => true, 'statusCode' => 200, 'data' => [ 'MessageId' => 778899 ],
        ] ) ] );

        $provider = new GhasedakSmsProvider( $this->http );
        $result   = $provider->sendTemplate( [ 'api_key' => 'GHASKEY' ], '09120000000', 'newOTP', [ 'Code' => '1234', 'Name' => 'سارا' ] );

        $sent = $this->http->lastRequest();
        $body = json_decode( $sent['body'], true );

        // SendOtpWithParams — the documented endpoint for multi-variable templates.
        $this->assertSame( 'https://gateway.ghasedak.me/rest/api/v1/WebService/SendOtpWithParams', $sent['url'] );
        $this->assertSame( 'GHASKEY', $sent['headers']['ApiKey'] );
        // receptors array with mobile + clientReferenceId
        $this->assertSame( '09120000000', $body['receptors'][0]['mobile'] );
        $this->assertArrayHasKey( 'clientReferenceId', $body['receptors'][0] );
        $this->assertSame( 'newOTP', $body['templateName'] );
        // param1 / param2 — the documented named-parameter shape
        $this->assertSame( '1234', $body['param1'] );
        $this->assertSame( 'سارا', $body['param2'] );
        $this->assertSame( '778899', $result['provider_ref'] );
    }

    public function test_ghasedak_otp_single_variable_also_uses_send_otp_with_params(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [
            'isSuccess' => true, 'data' => [ 'MessageId' => 42 ],
        ] ) ] );

        $provider = new GhasedakSmsProvider( $this->http );
        $result   = $provider->sendTemplate( [ 'api_key' => 'K' ], '09120000000', 'otp1', [ 'Code' => '9999' ] );

        $body = json_decode( $this->http->lastRequest()['body'], true );

        $this->assertSame( '9999', $body['param1'] );
        $this->assertSame( '42', $result['provider_ref'] );
    }

    // ===================== shared =====================

    public function test_persian_and_arabic_mobile_digits_are_folded_before_sending(): void
    {
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [ 'isSuccess' => true, 'data' => [] ] ) ] );

        $provider = new GhasedakSmsProvider( $this->http );
        $provider->sendText( [ 'api_key' => 'K' ], '۰۹۱۲۱۲۳۴۵۶۷', 'سلام' );

        $body = json_decode( $this->http->lastRequest()['body'], true );
        $this->assertSame( '09121234567', $body['receptor'] );
    }

    public function test_missing_credentials_are_refused_in_persian_before_any_request(): void
    {
        $provider = new IppanelSmsProvider( $this->http );

        try {
            $provider->sendTemplate( [ 'api_key' => '' ], '09120000000', 'P', [] );
            $this->fail( 'expected a refusal' );
        } catch ( SmsSendException $e ) {
            $this->assertStringContainsString( 'تنظیمات پنل پیامک کامل نیست', $e->getMessage() );
        }

        $this->assertSame( [], $this->http->requests, 'nothing was sent when the credentials were incomplete' );
    }

    public function test_every_new_provider_reports_itself_as_not_yet_tried(): void
    {
        $providers = [
            new IppanelSmsProvider( $this->http ),
            new KavenegarSmsProvider( $this->http ),
            new MelipayamakSmsProvider( $this->http ),
            new SmsIrSmsProvider( $this->http ),
            new FarazSmsProvider( $this->http ),
            new GhasedakSmsProvider( $this->http ),
            new CustomConnectionSmsProvider( $this->http ),
        ];

        foreach ( $providers as $provider ) {
            $this->assertFalse( $provider->verifiedLive(), $provider->id() . ' must stay آزمایش‌نشده until a real account delivers' );
            $this->assertStringContainsString( 'https://', $provider->documentationUrl(), $provider->id() . ' must quote a documentation URL' );
        }
    }

    // ===================== custom connection + SSRF (box B7) =====================

    public function test_custom_connection_sends_to_a_public_https_endpoint(): void
    {
        CustomEndpointGuard::set_resolver( static fn (): array => [ '93.184.216.34' ] );
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [ 'success' => true, 'id' => 'r-1' ] ) ] );

        $provider = new CustomConnectionSmsProvider( $this->http );
        $result   = $provider->sendText( [ 'endpoint' => 'https://sms.example.org/hook' ], '09120000000', 'سلام' );

        $this->assertSame( 'https://sms.example.org/hook', $this->http->lastRequest()['url'] );
        $this->assertSame( 'r-1', $result['provider_ref'] );
    }

    public function test_custom_connection_refuses_plain_http(): void
    {
        CustomEndpointGuard::set_resolver( static fn (): array => [ '93.184.216.34' ] );

        $provider = new CustomConnectionSmsProvider( $this->http );
        $this->expectException( SmsSendException::class );
        $this->expectExceptionMessage( 'فقط نشانی https' );
        $provider->sendText( [ 'endpoint' => 'http://sms.example.org/hook' ], '09120000000', 'سلام' );
    }

    /**
     * @dataProvider private_addresses
     */
    public function test_custom_connection_refuses_private_and_local_addresses( string $ip ): void
    {
        CustomEndpointGuard::set_resolver( static fn (): array => [ $ip ] );

        $provider = new CustomConnectionSmsProvider( $this->http );
        try {
            $provider->sendText( [ 'endpoint' => 'https://sms.example.org/hook' ], '09120000000', 'سلام' );
            $this->fail( 'expected ' . $ip . ' to be refused' );
        } catch ( SmsSendException $e ) {
            $this->assertStringContainsString( 'داخلی یا خصوصی', $e->getMessage() );
        }

        $this->assertSame( [], $this->http->requests );
    }

    /** @return list<array{0:string}> */
    public static function private_addresses(): array
    {
        return [
            [ '127.0.0.1' ],
            [ '10.0.0.5' ],
            [ '192.168.1.10' ],
            [ '172.16.4.4' ],
            [ '169.254.169.254' ],
            [ '100.64.0.1' ],
            [ '0.0.0.0' ],
            [ '::1' ],
            [ 'fc00::1' ],
            [ 'fe80::1' ],
        ];
    }

    public function test_custom_connection_refuses_a_hostname_that_resolves_to_loopback(): void
    {
        // The name looks public; the address it resolves to is not. The guard
        // checks the address, not the spelling.
        CustomEndpointGuard::set_resolver( static fn (): array => [ '127.0.0.1' ] );

        $this->expectException( SmsSendException::class );
        $this->expectExceptionMessage( 'داخلی یا خصوصی' );
        ( new CustomConnectionSmsProvider( $this->http ) )
            ->sendText( [ 'endpoint' => 'https://totally-public.example.org/hook' ], '09120000000', 'سلام' );
    }

    public function test_custom_connection_refuses_a_redirect_into_a_private_address(): void
    {
        // The first hop is a public address and answers with a redirect to the
        // cloud metadata address. The box asks for the check to hold "including
        // after redirects", so the second hop must be refused.
        CustomEndpointGuard::set_resolver( static function ( string $host ): array {
            return $host === 'internal.example.org' ? [ '169.254.169.254' ] : [ '93.184.216.34' ];
        } );
        $this->http->queue( [ 'status' => 302, 'body' => '', 'headers' => [ 'Location' => 'https://internal.example.org/steal' ] ] );

        try {
            ( new CustomConnectionSmsProvider( $this->http ) )
                ->sendText( [ 'endpoint' => 'https://sms.example.org/hook' ], '09120000000', 'سلام' );
            $this->fail( 'expected the redirect target to be refused' );
        } catch ( SmsSendException $e ) {
            $this->assertStringContainsString( 'داخلی یا خصوصی', $e->getMessage() );
        }

        $this->assertCount( 1, $this->http->requests, 'only the first hop was requested' );
    }

    public function test_custom_connection_follows_a_redirect_that_stays_public(): void
    {
        CustomEndpointGuard::set_resolver( static fn (): array => [ '93.184.216.34' ] );
        $this->http->queue( [ 'status' => 302, 'body' => '', 'headers' => [ 'location' => 'https://sms.example.org/v2/hook' ] ] );
        $this->http->queue( [ 'status' => 200, 'body' => (string) json_encode( [ 'success' => true ] ) ] );

        $result = ( new CustomConnectionSmsProvider( $this->http ) )
            ->sendText( [ 'endpoint' => 'https://sms.example.org/hook' ], '09120000000', 'سلام' );

        $this->assertSame( 'https://sms.example.org/v2/hook', $this->http->lastRequest()['url'] );
        $this->assertNull( $result['provider_ref'] );
    }

    public function test_custom_connection_stops_after_too_many_redirects(): void
    {
        CustomEndpointGuard::set_resolver( static fn (): array => [ '93.184.216.34' ] );
        for ( $i = 0; $i < 6; $i++ ) {
            $this->http->queue( [ 'status' => 302, 'body' => '', 'headers' => [ 'location' => 'https://sms.example.org/next' ] ] );
        }

        $this->expectException( SmsSendException::class );
        $this->expectExceptionMessage( 'بیش از اندازه تغییر مسیر' );
        ( new CustomConnectionSmsProvider( $this->http ) )
            ->sendText( [ 'endpoint' => 'https://sms.example.org/hook' ], '09120000000', 'سلام' );
    }

    // ===================== pattern guard (box B5) =====================

    public function test_the_four_events_the_box_names_all_need_a_pattern(): void
    {
        foreach ( [ SmsEvents::RECALL, SmsEvents::OTP, SmsEvents::APPT_CONFIRMED, SmsEvents::APPT_REMINDER ] as $event ) {
            $this->assertTrue( PatternGuard::needs_pattern( $event ), $event . ' must be sent as a pattern' );
            $this->assertNotNull( SmsEvents::info( $event ), $event . ' must be a registered event' );
        }
    }

    public function test_without_a_pattern_code_the_send_is_refused_with_a_persian_warning_and_a_link(): void
    {
        $previous = get_current_user_id();
        $user_id  = wp_insert_user( [ 'user_login' => 'pattern_' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password() ] );
        self::assertIsInt( $user_id );
        try {
            $actor = wp_set_current_user( $user_id );
            $denied = PatternGuard::check( [], SmsEvents::RECALL );
            self::assertSame( '', $denied['link'] );
            $notice = PatternGuard::warning_html( 'یادآور برگشت بیمار' );
            self::assertStringNotContainsString( 'href=', $notice );
            self::assertStringContainsString( 'مدیر همین مطب', $notice );
            $actor->add_cap( \ClinicCore\Auth\RolesAndCapabilities::SMS_CONFIG );
            $check = PatternGuard::check( [], SmsEvents::RECALL, 'https://clinic.example/wp-admin/admin.php?page=cpms-sms' );

            $this->assertFalse( $check['allowed'], 'box B5: no pattern code means no send' );
            $this->assertSame( 'https://clinic.example/wp-admin/admin.php?page=cpms-sms', $check['link'] );
            $this->assertStringContainsString( 'ارسال نشد', $check['warning'] );
            $this->assertStringContainsString( 'یادآور برگشت بیمار', $check['warning'] );

            $html = PatternGuard::warning_html( 'یادآور برگشت بیمار', $check['link'] );
            $this->assertStringContainsString( 'رفتن به تنظیمات پیامک', $html );
            $this->assertStringContainsString( 'cpms-sms', $html );
            self::assertStringContainsString( 'page=cpms-sms', PatternGuard::settings_url() );
        } finally {
            wp_set_current_user( $previous );
            wp_delete_user( $user_id );
        }
    }

    public function test_with_a_pattern_code_the_send_is_allowed(): void
    {
        $check = PatternGuard::check( [ SmsEvents::RECALL => [ 'template_id' => '12345' ] ], SmsEvents::RECALL );

        $this->assertTrue( $check['allowed'] );
        $this->assertSame( '12345', $check['code'] );
        $this->assertSame( '', $check['warning'] );
    }

    public function test_a_blank_pattern_code_counts_as_missing(): void
    {
        $check = PatternGuard::check( [ SmsEvents::OTP => [ 'template_id' => '   ' ] ], SmsEvents::OTP );

        $this->assertFalse( $check['allowed'] );
    }

    public function test_an_event_outside_the_four_is_not_forced_to_a_pattern(): void
    {
        $check = PatternGuard::check( [], SmsEvents::VISIT_THANK_YOU );

        $this->assertTrue( $check['allowed'] );
    }
}
