<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\OtpService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * T-L32 (docs/architecture/patient-identity-login-design.md:420, row T-L32) — the patient
 * login routes answered through the REST request layer: `rest_do_request()` with valid
 * parameters. One test method per route.
 *
 * LAYER CLAIMED HERE: the REST object layer. Each test dispatches one route with valid
 * parameters and asserts the response object, its HTTP status and the payload keys the
 * production code documents.
 *
 * wire-level: not covered by this PR. No wire-level HTTP precedent exists that runs inside
 * the Integration job: the 127.0.0.1 hits in .github/workflows/ci.yml (lines 250, 301, 320,
 * 343, 999) are the MySQL host, the mysqladmin health check and the install-wp-tests.sh
 * arguments, and tests/ carries no wp_remote_*, curl or `php -S` call. The JSONP serving
 * mode of the design row is likewise a wire-level mode and is not asserted here.
 *
 * Behaviour-level coverage of these routes exists already and is not repeated here:
 * tests/Integration/PatientLoginOtpRouteTest.php:94-212 and
 * tests/Integration/PatientLoginSlice1Test.php:307-314.
 *
 * Core behaviour read from https://github.com/WordPress/wordpress-develop/tree/7.1.3:
 * rest_do_request() (src/wp-includes/rest-api.php:613-616) returns
 * WP_REST_Server::dispatch(), and respond_to_request() turns a dispatch WP_Error into a
 * WP_REST_Response through error_to_response() (src/wp-includes/rest-api/class-wp-rest-
 * server.php). A missing route therefore answers a 404 response object, which is what the
 * status assertions below detect.
 */
final class PatientLoginRouteObjectTest extends WP_UnitTestCase
{
    private const ROUTE_REQUEST = '/clinic/v1/otp/request';
    private const ROUTE_VERIFY  = '/clinic/v1/otp/verify';

    private RecordingSmsProvider $recorder;
    private string $mobile = '';
    private mixed $originalSmsProvider = null;
    private mixed $originalSmsTemplates = null;
    private ?string $originalRemoteAddr = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        ScopeContext::clear();
        Settings::flushCache();

        $this->originalRemoteAddr   = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR']     = '198.18.' . random_int( 0, 1 ) . '.' . random_int( 1, 254 );
        $this->originalSmsProvider  = App::settings()->get( 'sms.provider' );
        $this->originalSmsTemplates = App::settings()->get( 'sms.templates' );

        $this->recorder = new RecordingSmsProvider();
        App::providers()->register( $this->recorder );
        App::settings()->set( 'sms.provider', RecordingSmsProvider::ID );
        App::settings()->set( 'sms.templates', [] );
        Settings::flushCache();
        $GLOBALS['wp_rest_server'] = null;

        $this->mobile = '09' . sprintf( '%09d', random_int( 0, 999999999 ) );
    }

    protected function tearDown(): void
    {
        App::settings()->set( 'sms.provider', $this->originalSmsProvider );
        App::settings()->set( 'sms.templates', $this->originalSmsTemplates );
        Settings::flushCache();
        $GLOBALS['wp_rest_server'] = null;
        if ( null === $this->originalRemoteAddr ) {
            unset( $_SERVER['REMOTE_ADDR'] );
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->originalRemoteAddr;
        }
        App::resetScope();
        ScopeContext::clear();
        parent::tearDown();
    }

    /**
     * Route cell 1 — POST /clinic/v1/otp/request (registered at
     * src/Rest/OtpController.php:34) with a valid mobile and a valid purpose.
     *
     * Removal that makes this test fail: delete the register_rest_route() call at
     * src/Rest/OtpController.php:34 and the dispatch answers 404 instead of 200.
     */
    public function testOtpRequestRouteAnswersAValidRequestWithARestResponseObject(): void
    {
        $response = $this->dispatch(
            self::ROUTE_REQUEST,
            [
                'mobile'  => $this->mobile,
                'purpose' => OtpService::PURPOSE_LOGIN,
            ]
        );

        self::assertSame( 200, $response->get_status(), 'the request route answered 200 for valid parameters' );

        $payload = $this->payloadOf( $response );
        self::assertArrayHasKey( 'sms_sent', $payload, 'the payload carries the documented sms_sent key' );
        self::assertArrayHasKey( 'expires_in', $payload, 'the payload carries the documented expires_in key' );
        self::assertSame(
            true,
            $payload['sms_sent'],
            'the recording provider received the challenge, so sms_sent is true'
        );
    }

    /**
     * Route cell 2 — POST /clinic/v1/otp/verify (registered at
     * src/Rest/OtpController.php:56) with the code the request route issued for the same
     * mobile.
     *
     * Removal that makes this test fail: delete the register_rest_route() call at
     * src/Rest/OtpController.php:56 and the dispatch answers 404 instead of 200.
     */
    public function testOtpVerifyRouteAnswersAValidRequestWithARestResponseObject(): void
    {
        $this->dispatch(
            self::ROUTE_REQUEST,
            [
                'mobile'  => $this->mobile,
                'purpose' => OtpService::PURPOSE_LOGIN,
            ]
        );
        $code = $this->recordedCode();

        $response = $this->dispatch(
            self::ROUTE_VERIFY,
            [
                'mobile'  => $this->mobile,
                'code'    => $code,
                'purpose' => OtpService::PURPOSE_LOGIN,
            ]
        );

        self::assertSame( 200, $response->get_status(), 'the verify route answered 200 for a valid code' );

        $payload = $this->payloadOf( $response );
        self::assertArrayHasKey( 'session_issued', $payload, 'the payload carries the documented session_issued key' );
        self::assertArrayHasKey( 'user_id', $payload, 'the payload carries the documented user_id key' );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function dispatch( string $route, array $params ): WP_REST_Response
    {
        $request = new WP_REST_Request( 'POST', $route );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( (string) wp_json_encode( $params ) );

        $response = rest_do_request( $request );
        self::assertInstanceOf(
            WP_REST_Response::class,
            $response,
            'the route answered with a REST response object, got ' . get_class( $response )
        );

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadOf( WP_REST_Response $response ): array
    {
        $body = $response->get_data();
        self::assertIsArray( $body, 'the response body is an array' );
        self::assertArrayHasKey( 'data', $body, 'the success envelope carries the data key' );
        self::assertIsArray( $body['data'], 'the data value is an array' );

        return (array) $body['data'];
    }

    private function recordedCode(): string
    {
        self::assertNotEmpty( $this->recorder->textSends, 'fixture: the recording SMS provider captured a message' );
        $message = (string) $this->recorder->textSends[0]['message'];
        self::assertSame(
            1,
            preg_match( '/(?<![0-9])([0-9]{6})(?![0-9])/', $message, $matches ),
            'the recorded text carries a six-digit code'
        );

        return $matches[1];
    }
}
