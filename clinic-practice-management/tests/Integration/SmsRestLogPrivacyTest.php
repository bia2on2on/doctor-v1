<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_REST_Request;
use WP_UnitTestCase;

final class SmsRestLogPrivacyTest extends WP_UnitTestCase {
    use RealTableMigrations;
    use \ClinicCore\Tests\Support\SignedExpirationFixture;

    public function testRouteOtpRequestPrivacy(): void {
        $this->exercisePrivacyFlow( 'request' );
    }

    public function testRouteOtpVerifyFailurePrivacy(): void {
        $this->exercisePrivacyFlow( 'verify' );
    }

    public function testRouteRegistrationWithNidPrivacy(): void {
        $this->exercisePrivacyFlow( 'register' );
    }

    public function testRouteWrongNidLinkRecordPrivacy(): void {
        $this->exercisePrivacyFlow( 'link' );
    }

    public function testRouteSmsProviderFailurePrivacy(): void {
        $this->exercisePrivacyFlow( 'provider' );
    }

    public function testRouteTestSendFailurePrivacy(): void {
        $this->exercisePrivacyFlow( 'test' );
    }

    private function exercisePrivacyFlow( string $flow ): void {
        $this->withRealTables( static fn () => App::migrations()->migrate() );
        $this->installSignedExpiration( time() + 86400 );
        App::resetScope();
        Settings::flushCache();
        $recorder = new RecordingSmsProvider();
        App::providers()->register( $recorder );
        $settings = App::settingsFactory()->forClinic( 1 );
        $settings->set( 'sms.provider', RecordingSmsProvider::ID );
        $settings->set( 'sms.templates', [] );
        $settings->set( 'public.listing_opt_in', true );
        $credential = 'SYNTHETIC-REST-PANEL-SECRET';
        $sealed = App::vault()->encrypt( $credential );
        self::assertSame( $credential, App::vault()->decrypt( $sealed ) );
        $settings->set( 'sms.auth', [ 'method' => 'api_key', 'fields' => [ 'api_key' => [ 'sealed' => $sealed, 'last4' => 'CRET' ] ] ] );
        Settings::flushCache();
        $mobile = '0912' . substr( (string) random_int( 1000000, 9999999 ), 0, 7 );
        $nid = PatientTwoProofTestHelper::next_valid_national_id();
        $wrong = PatientTwoProofTestHelper::next_valid_national_id();
        $uid = self::factory()->user->create( [ 'role' => 'cpms_patient' ] );
        $repo = new PatientLoginRepository( App::db() );
        self::assertGreaterThan( 0, $repo->insert_pending_account( $uid, $mobile ) );
        self::assertTrue( App::db()->insert( 'cpms_patients', [ 'clinic_id' => 1, 'mrn' => 'SMS-' . substr( wp_generate_uuid4(), 0, 24 ), 'first_name' => 'Synthetic', 'last_name' => 'Privacy', 'national_id' => $nid, 'mobile' => $mobile, 'status' => 'active', 'created_at' => App::db()->nowUtcSql(), 'updated_at' => App::db()->nowUtcSql() ] ) );
        $patient = App::db()->wpdb_last_insert_id();
        self::assertSame( $nid, App::db()->fetchValue( 'SELECT national_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $patient ] ) );
        $auditStart = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table( 'cpms_audit_logs' ) );
        $opStart = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table( 'cpms_operational_logs' ) );
        $path = tempnam( sys_get_temp_dir(), 'sms-privacy-' );
        self::assertNotFalse( $path );
        $previous = ini_set( 'error_log', $path );
        self::assertNotFalse( $previous );
        $otp = '482915';
        try {
            $captureMarker = 'capture-probe-' . strtr( bin2hex( random_bytes( 16 ) ), '0123456789', 'ghijklmnop' );
            error_log( $captureMarker );
            $GLOBALS['wp_rest_server'] = null;
            PatientTwoProofTestHelper::reset();
            wp_set_current_user( 0 );
            if ( in_array( $flow, [ 'request', 'verify', 'provider', 'test' ], true ) ) {
                $suppressCookies = static fn (): bool => false;
                add_filter( 'send_auth_cookies', $suppressCookies );
                try {
                    $store = new PatientSessionProofStore();
                    $token = $store->issue_non_persistent_auth_cookie( $uid );
                } finally {
                    remove_filter( 'send_auth_cookies', $suppressCookies );
                }
                self::assertGreaterThan( 0, strlen( $token ), 'token length=' . strlen( $token ) );
                $liveSession = \WP_Session_Tokens::get_instance( $uid )->get( $token );
                self::assertTrue( is_array( $liveSession ), 'stored session present=' . (int) is_array( $liveSession ) );
                self::assertSame( 0, get_current_user_id(), 'current user=' . get_current_user_id() );
                self::assertTrue( empty( $_COOKIE[ LOGGED_IN_COOKIE ] ), 'logged-in cookie present=' . (int) ! empty( $_COOKIE[ LOGGED_IN_COOKIE ] ) );
            }
            $pepper = defined( 'CPMS_PEPPER' ) && '' !== (string) CPMS_PEPPER ? (string) CPMS_PEPPER : (string) get_option( 'cpms_otp_pepper', '' );
            if ( '' === $pepper ) {
                $pepper = bin2hex( random_bytes( 32 ) );
                update_option( 'cpms_otp_pepper', $pepper, 'no' );
            }
            if ( ! in_array( $flow, [ 'request', 'provider' ], true ) ) {
                self::assertTrue( App::db()->insert( 'cpms_otp_tokens', [ 'clinic_id' => 1, 'mobile' => $mobile, 'purpose' => 'login', 'code_hash' => \ClinicCore\Domain\Otp\OtpPolicy::hashCode( $otp, $pepper ), 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 120 ) . '.000', 'attempts' => 0, 'created_at' => App::db()->nowUtcSql() ] ) );
            }
            $expectedCount = 0;
            $action = 'OTP_VERIFY_FAIL';
            if ( 'request' === $flow || 'provider' === $flow ) {
                $recorder->failNextRetryable = 'provider' === $flow;
                $response = $this->privacyPost( '/otp/request', [ 'mobile' => $mobile, 'purpose' => 'login' ] );
                $expectedCount = 'request' === $flow ? 1 : 0;
                $action = 'request' === $flow ? 'OTP_SENT_OK' : 'OTP_SENT_FAIL';
                if ( 'request' === $flow ) {
                    self::assertSame( 200, $response->get_status(), sprintf( 'REST=%d code=%s', $response->get_status(), (string) ( $response->get_data()['code'] ?? '' ) ) );
                }
                if ( 'request' === $flow && count( $recorder->textSends ) === 1 ) {
                    self::assertSame( 1, preg_match( '/[0-9]{6}/', $recorder->textSends[0]['message'], $match ) );
                    $otp = $match[0];
                }
                self::assertFalse( $recorder->failNextRetryable );
            } elseif ( 'verify' === $flow ) {
                $response = $this->privacyPost( '/otp/verify', [ 'mobile' => $mobile, 'code' => '000000', 'purpose' => 'login', 'clinic_id' => 1 ] );
                self::assertSame( 'CLINIC_OTP_INVALID', $response->get_data()['code'] );
            } elseif ( 'register' === $flow || 'link' === $flow ) {
                $store = new PatientSessionProofStore();
                $token = $store->issue_non_persistent_auth_cookie( $uid );
                self::assertNotSame( '', $token );
                wp_set_current_user( $uid );
                $_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $uid, time() + 3600, 'logged_in', $token );
                App::patient_session_scope()->set_in_process_session_token( $uid, $token );
                self::assertTrue( $store->record_mobile_proof( $uid, $mobile, null, $token ) );
                self::assertTrue( $store->record_registration_mobile_proof( $uid, 1, $mobile, null, $token ) );
                $body = [ 'clinic_id' => 1, 'mobile' => $mobile, 'national_id' => 'link' === $flow ? $wrong : $nid, 'given_name' => 'Synthetic', 'family_name' => 'Privacy', 'birth_date' => '1991-03-15' ];
                $response = $this->privacyPost( 'link' === $flow ? '/patient/link-record' : '/patient/register', $body );
                self::assertSame( 'link' === $flow ? 403 : 200, $response->get_status() );
                if ( 'register' === $flow ) {
                    self::assertIsArray( $repo->find_binding( $uid, 1, $patient, true ) );
                    $action = 'PATIENT_REGISTRATION_LINKED';
                }
            } else {
                $manager = self::factory()->user->create( [ 'role' => 'administrator' ] );
                get_userdata( $manager )->add_cap( 'cpms_sms_config' );
                self::assertGreaterThan( 0, App::membership_service()->create_membership( 1, $manager, 'cpms_manager' ) );
                wp_set_current_user( $manager );
                $recorder->failNextRetryable = true;
                $response = $this->privacyPost( '/sms/test-send', [ 'mobile' => $mobile, 'message' => 'پیام آزمایشی سیستم مطب' ], true );
                self::assertSame( 200, $response->get_status(), sprintf( 'REST=%d code=%s', $response->get_status(), (string) ( $response->get_data()['code'] ?? '' ) ) );
                self::assertFalse( $recorder->failNextRetryable );
                self::assertSame( 'RETRYING', $response->get_data()['data']['status'] );
                $action = 'SMS_TEST_SENT';
            }
            $diagnostic = sprintf( 'actual=%d REST=%d code=%s', count( $recorder->textSends ), $response->get_status(), (string) ( $response->get_data()['code'] ?? '' ) );
            self::assertCount( $expectedCount, $recorder->textSends, $diagnostic );
            self::assertGreaterThan( 0, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_otp_tokens' ) . ' WHERE mobile = %s', [ $mobile ] ) );
            $audit = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE id > %d', [ $auditStart ] );
            $ops = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_operational_logs' ) . ' WHERE id > %d', [ $opStart ] );
            if ( 'request' === $flow ) {
                self::assertContains( 'OTP_REQUEST', array_column( $audit, 'action' ), 'audit=' . (string) wp_json_encode( $audit ) );
            }
            if ( 'test' === $flow ) {
                self::assertNotEmpty( $ops, 'operational rows=' . count( $ops ) );
                self::assertContains( 'SMS_RETRYING', array_column( $ops, 'message' ), 'operational=' . (string) wp_json_encode( $ops ) );
            }
            if ( 'link' === $flow ) {
                self::assertContains( 'patient.two_proof_rejected', array_column( $ops, 'message' ) );
            } else {
                self::assertContains( $action, array_column( $audit, 'action' ) );
            }
            $captured = file_get_contents( $path );
            self::assertNotFalse( $captured, 'capture read=' . gettype( $captured ) );
            self::assertStringContainsString( $captureMarker, $captured, 'capture length=' . strlen( $captured ) );
            $surfaces = [ $captured, (string) wp_json_encode( $audit, JSON_UNESCAPED_UNICODE ), (string) wp_json_encode( $ops, JSON_UNESCAPED_UNICODE ), (string) wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE ), (string) wp_json_encode( App::db()->fetchAll( 'SELECT window_key FROM ' . App::db()->table( 'cpms_rate_limits' ) ) ) ];
            foreach ( $surfaces as $surface ) {
                if ( isset( $token ) ) {
                    self::assertStringNotContainsString( $token, $surface, 'session token matches=' . substr_count( $surface, $token ) );
                }
                foreach ( [ $nid, $wrong, $otp, $credential ] as $secret ) {
                    self::assertStringNotContainsString( $secret, $surface );
                }
            }
        } finally {
            ini_set( 'error_log', $previous );
            unlink( $path );
            PatientTwoProofTestHelper::reset();
            App::resetScope();
            $GLOBALS['wp_rest_server'] = null;
            $settings->set( 'sms.provider', 'log' );
            $settings->set( 'sms.auth', [] );
            Settings::flushCache();
            remove_all_filters( 'cpms_license_public_key' );
        }
    }

    private function privacyPost( string $suffix, array $body, bool $staff = false ): \WP_REST_Response {
        $request = new WP_REST_Request( 'POST', '/clinic/v1' . $suffix );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        if ( $staff ) {
            $request->set_header( 'X-CPMS-Clinic-Id', '1' );
        }
        $request->set_body( (string) wp_json_encode( $body ) );
        return rest_do_request( $request );
    }
}
