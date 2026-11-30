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

    public function testRoutesKeepFixtureSecretsOutOfCapturedSinks(): void {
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
        $mobile = '09129876543';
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
        $responses = [];
        try {
            wp_set_current_user( 0 );
            unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
            $responses[] = $this->privacyPost( '/otp/request', [ 'mobile' => $mobile ] );
            self::assertSame( 200, end( $responses )->get_status() );
            self::assertCount( 1, $recorder->textSends );
            self::assertSame( 1, preg_match( '/[0-9]{6}/', $recorder->textSends[0]['message'], $match ) );
            $otp = $match[0];
            self::assertGreaterThan( 0, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_otp_tokens' ) . ' WHERE mobile = %s', [ $mobile ] ) );
            $bad = '000000' === $otp ? '111111' : '000000';
            $responses[] = $this->privacyPost( '/otp/verify', [ 'mobile' => $mobile, 'code' => $bad ] );
            self::assertSame( 'CLINIC_OTP_INVALID', end( $responses )->get_data()['code'] );

            $store = new PatientSessionProofStore();
            $token = $store->issue_non_persistent_auth_cookie( $uid );
            self::assertNotSame( '', $token );
            wp_set_current_user( $uid );
            $_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $uid, time() + 3600, 'logged_in', $token );
            App::patient_session_scope()->set_in_process_session_token( $uid, $token );
            self::assertTrue( $store->record_mobile_proof( $uid, $mobile, null, $token ) );
            self::assertTrue( $store->record_registration_mobile_proof( $uid, 1, $mobile, null, $token ) );
            $body = [ 'clinic_id' => 1, 'mobile' => $mobile, 'national_id' => $wrong, 'given_name' => 'Synthetic', 'family_name' => 'Privacy', 'birth_date' => '1991-03-15' ];
            $responses[] = $this->privacyPost( '/patient/link-record', $body );
            self::assertSame( 403, end( $responses )->get_status() );
            $body['national_id'] = $nid;
            $responses[] = $this->privacyPost( '/patient/register', $body );
            self::assertSame( 200, end( $responses )->get_status() );
            self::assertIsArray( $repo->find_binding( $uid, 1, $patient, true ) );

            wp_set_current_user( 0 );
            unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
            $recorder->failNextRetryable = true;
            $responses[] = $this->privacyPost( '/otp/request', [ 'mobile' => '09129876544' ] );
            self::assertFalse( $recorder->failNextRetryable );
            $manager = self::factory()->user->create( [ 'role' => 'administrator' ] );
            get_userdata( $manager )->add_cap( 'cpms_sms_config' );
            self::assertGreaterThan( 0, App::membership_service()->create_membership( 1, $manager, 'cpms_manager' ) );
            wp_set_current_user( $manager );
            $recorder->failNextRetryable = true;
            $responses[] = $this->privacyPost( '/sms/test-send', [ 'mobile' => '09129876545', 'message' => 'پیام آزمایشی سیستم مطب' ], true );
            self::assertSame( 200, end( $responses )->get_status() );
            self::assertFalse( $recorder->failNextRetryable );
            self::assertSame( 'RETRYING', end( $responses )->get_data()['data']['status'] );

            $audit = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE id > %d', [ $auditStart ] );
            $ops = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_operational_logs' ) . ' WHERE id > %d', [ $opStart ] );
            $actions = array_column( $audit, 'action' );
            foreach ( [ 'OTP_REQUEST', 'OTP_VERIFY_FAIL', 'OTP_SENT_FAIL', 'PATIENT_REGISTRATION_LINKED', 'SMS_TEST_SENT' ] as $action ) {
                self::assertContains( $action, $actions );
            }
            self::assertNotEmpty( $ops );
            self::assertContains( 'SMS_RETRYING', array_column( $ops, 'message' ) );
            $surfaces = [ (string) file_get_contents( $path ), (string) wp_json_encode( $audit, JSON_UNESCAPED_UNICODE ), (string) wp_json_encode( $ops, JSON_UNESCAPED_UNICODE ) ];
            foreach ( $responses as $response ) {
                $surfaces[] = (string) wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE );
            }
            $surfaces[] = (string) wp_json_encode( App::db()->fetchAll( 'SELECT window_key FROM ' . App::db()->table( 'cpms_rate_limits' ) ) );
            foreach ( $surfaces as $surface ) {
                foreach ( [ $nid, $wrong, $otp, $credential, $token ] as $secret ) {
                    self::assertStringNotContainsString( $secret, $surface );
                }
            }
        } finally {
            ini_set( 'error_log', $previous );
            unlink( $path );
            PatientTwoProofTestHelper::reset();
            App::resetScope();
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
