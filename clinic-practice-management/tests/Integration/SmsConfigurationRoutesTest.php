<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_REST_Request;
use WP_UnitTestCase;

final class SmsConfigurationRoutesTest extends WP_UnitTestCase {
    use RealTableMigrations;
    use \ClinicCore\Tests\Support\SignedExpirationFixture;
    private RecordingSmsProvider $recorder;
    private int $actor;
    private int $patient;
    private int $other_clinic;
    private string $nid;
    private string $credential = 'SYNTHETIC-CONFIG-CREDENTIAL';
    private string $token;
    private string $mobile = '09129876543';

    protected function setUp(): void {
        parent::setUp();
        $this->withRealTables( static fn () => App::migrations()->migrate() );
        App::resetScope();
        Settings::flushCache();
        $this->installSignedExpiration( time() + 86400 );
        $this->recorder = new RecordingSmsProvider();
        App::providers()->register( $this->recorder );
        App::settings()->set( 'sms.provider', RecordingSmsProvider::ID );
        App::settings()->set( 'sms.templates', [] );
        App::settings()->set( 'sms.auth', [ 'method' => 'api_key', 'fields' => [ 'api_key' => [ 'sealed' => App::vault()->encrypt( $this->credential ), 'last4' => 'TIAL' ] ] ] );
        $this->actor = self::factory()->user->create( [ 'role' => 'administrator' ] );
        get_userdata( $this->actor )->add_cap( 'cpms_sms_config' );
        self::assertGreaterThan( 0, App::membership_service()->create_membership( 1, $this->actor, 'cpms_manager' ) );
        $this->token = \WP_Session_Tokens::get_instance( $this->actor )->create( time() + 3600 );
        self::assertNotEmpty( \WP_Session_Tokens::get_instance( $this->actor )->get( $this->token ) );
        $this->nid = PatientTwoProofTestHelper::next_valid_national_id();
        $db = App::db();
        self::assertTrue( $db->insert( 'cpms_patients', [ 'clinic_id' => 1, 'mrn' => 'CFG-' . substr( wp_generate_uuid4(), 0, 24 ), 'first_name' => 'Synthetic', 'last_name' => 'Config', 'national_id' => $this->nid, 'mobile' => $this->mobile, 'status' => 'active', 'created_at' => $db->nowUtcSql(), 'updated_at' => $db->nowUtcSql() ] ) );
        $this->patient = $db->wpdb_last_insert_id();
        $org = (int) $db->fetchValue( 'SELECT organization_id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id = %d', [ 1 ] );
        self::assertTrue( $db->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Other', 'slug' => 'cfg-' . wp_generate_uuid4(), 'timezone' => 'UTC', 'created_at' => $db->nowUtcSql(), 'updated_at' => $db->nowUtcSql() ] ) );
        $this->other_clinic = $db->wpdb_last_insert_id();
        $GLOBALS['wp_rest_server'] = null;
    }

    protected function tearDown(): void {
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        App::settingsFactory()->forClinic( 1 )->set( 'sms.provider', 'log' );
        App::settingsFactory()->forClinic( 1 )->set( 'sms.templates', [] );
        App::settingsFactory()->forClinic( 1 )->set( 'sms.auth', [] );
        App::settingsFactory()->forClinic( 1 )->set( 'appt.reminder_before_hours', 24 );
        Settings::flushCache();
        remove_all_filters( 'cpms_license_public_key' );
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    /**
     * Actor table for permission/isolation cells:
     * settings/default: factory administrator, manager membership clinic 1, header target clinic.
     * settings/capability: factory subscriber, secretary membership clinic 1, header 1.
     * manual/permission: factory subscriber, accountant membership clinic 1, header 1.
     * settings/cross-clinic: default actor, no membership in other_clinic, header other_clinic.
     * manual/cross-clinic patient: default actor/header 1, patient moved to other_clinic.
     */
    private function config_post( string $suffix, array $body, bool $nonce = true, ?int $actor = null, int $clinic = 1 ): \WP_REST_Response {
        App::resetScope();
        wp_set_current_user( $actor ?? $this->actor );
        $request = new WP_REST_Request( 'POST', '/clinic/v1/sms/' . $suffix );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_header( 'X-CPMS-Clinic-Id', (string) $clinic );
        if ( $nonce ) {
            $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        }
        $request->set_body( (string) wp_json_encode( $body ) );
        return rest_do_request( $request );
    }

    private function assert_response( int $status, \WP_REST_Response $response ): void {
        self::assertSame( $status, $response->get_status(), 'status=' . $response->get_status() . ' code=' . (string) ( $response->get_data()['code'] ?? '' ) );
    }

    private function assert_patient_fixture(): void {
        $row = App::db()->fetchRow( 'SELECT national_id, mobile FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patient ] );
        self::assertNotNull( $row );
        self::assertSame( $this->nid, $row['national_id'] );
        self::assertSame( $this->mobile, $row['mobile'] );
    }

    private function setting_body(): array {
        return [ 'event' => 'patient_binding_verified', 'template_id' => '', 'enabled' => false, 'local_text' => '{{clinic_name}}' ];
    }

    private function manual_body(): array {
        return [ 'patient_id' => $this->patient, 'message' => 'پیام درمانگاه ' . $this->nid, 'mobile' => '09121111111' ];
    }

    public function testRouteSettingsNonceRequired(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 403, $this->config_post( 'templates', $this->setting_body(), false ) );
        self::assertTrue( App::settingsFactory()->forClinic( 1 )->get( 'sms.templates', [] ) === [] );
        $this->assert_response( 200, $this->config_post( 'templates', $this->setting_body() ) );
    }

    public function testRouteSettingsCapabilityRequired(): void {
        $this->assert_patient_fixture();
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        self::assertGreaterThan( 0, App::membership_service()->create_membership( 1, $user, 'cpms_secretary' ) );
        $this->assert_response( 403, $this->config_post( 'templates', $this->setting_body(), true, $user ) );
        $this->assert_response( 200, $this->config_post( 'templates', $this->setting_body() ) );
    }

    public function testRouteSettingsCrossClinicDenied(): void {
        $this->assert_patient_fixture();
        self::assertNotNull( App::db()->fetchRow( 'SELECT id FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [ $this->other_clinic ] ) );
        $this->assert_response( 403, $this->config_post( 'templates', $this->setting_body(), true, null, $this->other_clinic ) );
        $this->assert_response( 200, $this->config_post( 'templates', $this->setting_body() ) );
    }

    public function testRouteSettingsLicenseRequired(): void {
        $this->assert_patient_fixture();
        $this->installSignedExpiration( time() - 1 );
        $response = $this->config_post( 'templates', $this->setting_body() );
        $this->assert_response( 400, $response );
        self::assertSame( 'CLINIC_LICENSE_BLOCKED', $response->get_data()['code'] );
        $this->installSignedExpiration( time() + 86400 );
        $this->assert_response( 200, $this->config_post( 'templates', $this->setting_body() ) );
    }

    public function testRouteManualUsesPatientMobile(): void {
        $this->assert_patient_fixture();
        $response = $this->config_post( 'send-to-patient', $this->manual_body() );
        $this->assert_response( 200, $response );
        self::assertCount( 1, $this->recorder->textSends );
        self::assertSame( $this->mobile, $this->recorder->textSends[0]['mobile'] );
        self::assertStringContainsString( $this->nid, $this->recorder->textSends[0]['message'] );
        self::assertStringNotContainsString( $this->mobile, (string) wp_json_encode( $response->get_data() ) );
        $row = App::db()->fetchRow( 'SELECT * FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s ORDER BY id DESC LIMIT 1', [ 'SMS_PATIENT_SENT' ] );
        self::assertNotNull( $row );
        self::assertStringNotContainsString( $this->nid, (string) wp_json_encode( $row ) );
        self::assertStringContainsString( 'پیام درمانگاه', (string) wp_json_encode( $row, JSON_UNESCAPED_UNICODE ) );
    }

    public function testRouteManualCrossClinicPatientDenied(): void {
        $this->assert_patient_fixture();
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET clinic_id = %d WHERE id = %d', [ $this->other_clinic, $this->patient ] );
        self::assertSame( $this->other_clinic, (int) App::db()->fetchValue( 'SELECT clinic_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patient ] ) );
        $this->assert_response( 404, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        self::assertCount( 0, $this->recorder->textSends );
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET clinic_id = %d WHERE id = %d', [ 1, $this->patient ] );
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
    }

    public function testRouteManualPermissionRequired(): void {
        $this->assert_patient_fixture();
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        self::assertGreaterThan( 0, App::membership_service()->create_membership( 1, $user, 'cpms_accountant' ) );
        $this->assert_response( 403, $this->config_post( 'send-to-patient', $this->manual_body(), true, $user ) );
        self::assertCount( 0, $this->recorder->textSends );
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
    }

    public function testRouteManualMissingMobileRejected(): void {
        $this->assert_patient_fixture();
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET mobile = %s WHERE id = %d', [ '', $this->patient ] );
        self::assertSame( '', App::db()->fetchValue( 'SELECT mobile FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patient ] ) );
        $this->assert_response( 400, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        self::assertCount( 0, $this->recorder->textSends );
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET mobile = %s WHERE id = %d', [ $this->mobile, $this->patient ] );
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
    }

    public function testRouteManualEmptyMessageRejected(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 400, $this->config_post( 'send-to-patient', [ 'patient_id' => $this->patient, 'message' => '  ' ] ) );
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
    }

    public function testRouteManualLongMessageRejected(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 400, $this->config_post( 'send-to-patient', [ 'patient_id' => $this->patient, 'message' => str_repeat( 'x', 351 ) ] ) );
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
    }

    public function testRouteManualProviderFailureGeneric(): void {
        $this->assert_patient_fixture();
        $this->recorder->failNextRetryable = true;
        $response = $this->config_post( 'send-to-patient', $this->manual_body() );
        $this->assert_response( 400, $response );
        self::assertSame( 'CLINIC_SMS_DELIVERY_FAILED', $response->get_data()['code'] );
        self::assertStringNotContainsString( 'recording provider temporary failure', (string) wp_json_encode( $response->get_data() ) );
        self::assertCount( 0, $this->recorder->textSends );
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
    }

    public function testRouteManualRateLimited(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        for ( $i = 0; $i < 10; ++$i ) {
            $response = $this->config_post( 'send-to-patient', $this->manual_body() );
        }
        $this->assert_response( 429, $response );
        self::assertCount( 10, $this->recorder->textSends );
    }

    private function staff_booking_fixture( string $clock ): array {
        $this->assert_patient_fixture();
        $db = App::db();
        $now = $db->nowUtcSql();
        self::assertTrue( $db->insert( 'cpms_clinicians', [ 'clinic_id' => 1, 'full_name' => 'Synthetic doctor', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $clinician = $db->wpdb_last_insert_id();
        $location = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1', [ 1 ] );
        self::assertGreaterThan( 0, $location );
        $date = gmdate( 'Y-m-d', time() + 3 * 86400 );
        self::assertTrue( $db->insert( 'cpms_schedule_slots', [ 'clinic_id' => 1, 'location_id' => $location, 'clinician_id' => $clinician, 'slot_date' => $date, 'slot_time' => $clock, 'duration_min' => 20, 'capacity' => 1, 'booked_count' => 0, 'held_count' => 0, 'is_open' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $slot = $db->wpdb_last_insert_id();
        self::assertNotNull( $db->fetchRow( 'SELECT id FROM ' . $db->table( 'cpms_schedule_slots' ) . ' WHERE id = %d', [ $slot ] ) );
        App::resetScope();
        \ClinicCore\Application\Scope\ScopeContext::set( \ClinicCore\Application\Scope\ClinicScope::forClinic( 1 ) );
        return [ $clinician, $date, $clock, $slot ];
    }

    private function book_staff_fixture( array $fixture ): array {
        return App::bookingService()->createByStaff( $this->actor, $this->patient, $fixture[0], $fixture[1], $fixture[2], null, $fixture[3] );
    }

    public function testServiceStaffBookingQueuesOneConfirmation(): void {
        $fixture = $this->staff_booking_fixture( '10:00:00' );
        $view = $this->book_staff_fixture( $fixture );
        self::assertSame( 'confirmed', $view['status'] );
        $rows = App::db()->fetchAll( 'SELECT id, status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE clinic_id = %d AND event = %s AND context_id = %d', [ 1, 'appointment_confirmed', $view['id'] ] );
        self::assertCount( 1, $rows );
        App::smsService()->dispatchMessage( (int) $rows[0]['id'] );
        self::assertCount( 1, $this->recorder->textSends );
        App::smsService()->dispatchMessage( (int) $rows[0]['id'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceStaffBookingSurvivesSmsFailure(): void {
        $fixture = $this->staff_booking_fixture( '11:00:00' );
        $this->recorder->failNextRetryable = true;
        $view = $this->book_staff_fixture( $fixture );
        self::assertSame( 'confirmed', $view['status'] );
        $id = (int) App::db()->fetchValue( 'SELECT id FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s AND context_id = %d ORDER BY id DESC LIMIT 1', [ 'appointment_confirmed', $view['id'] ] );
        self::assertGreaterThan( 0, $id );
        App::smsService()->dispatchMessage( $id );
        self::assertSame( 'confirmed', App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE id = %d', [ $view['id'] ] ) );
        self::assertCount( 0, $this->recorder->textSends );
        $this->recorder->failNextRetryable = false;
        App::smsService()->dispatchMessage( $id );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceStaffBookingSurvivesSmsEnqueueValidationFailure(): void {
        $fixture = $this->staff_booking_fixture( '14:00:00' );
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET mobile = %s WHERE id = %d', [ 'bad', $this->patient ] );
        self::assertSame( 'bad', App::db()->fetchValue( 'SELECT mobile FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patient ] ) );
        $view = $this->book_staff_fixture( $fixture );
        self::assertSame( 'confirmed', $view['status'] );
        self::assertSame( 0, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s AND context_id = %d', [ 'appointment_confirmed', $view['id'] ] ) );
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET mobile = %s WHERE id = %d', [ $this->mobile, $this->patient ] );
        $second = $this->book_staff_fixture( $this->staff_booking_fixture( '15:00:00' ) );
        self::assertSame( 'confirmed', $second['status'] );
        self::assertSame( 1, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s AND context_id = %d', [ 'appointment_confirmed', $second['id'] ] ) );
    }

    public function testServiceStaffBookingDisabledConfirmation(): void {
        $fixture = $this->staff_booking_fixture( '12:00:00' );
        App::smsService()->saveTemplate( 'appointment_confirmed', '', $this->actor, false );
        $view = $this->book_staff_fixture( $fixture );
        self::assertSame( 'confirmed', $view['status'] );
        self::assertSame( 0, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s AND context_id = %d', [ 'appointment_confirmed', $view['id'] ] ) );
        App::smsService()->saveTemplate( 'appointment_confirmed', '', $this->actor, true );
        $this->book_staff_fixture( $this->staff_booking_fixture( '13:00:00' ) );
        self::assertSame( 1, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s AND clinic_id = %d', [ 'appointment_confirmed', 1 ] ) );
    }

    public function testRouteNonIntegerLeadRejected(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 400, $this->config_post( 'sending-window', [ 'start' => '08:00', 'end' => '21:00', 'lead_hours' => '24' ] ) );
        $this->assert_response( 200, $this->config_post( 'sending-window', [ 'start' => '08:00', 'end' => '21:00', 'lead_hours' => 24 ] ) );
    }

    public function testRouteZeroLeadRejected(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 400, $this->config_post( 'sending-window', [ 'start' => '08:00', 'end' => '21:00', 'lead_hours' => 0 ] ) );
        $this->assert_response( 200, $this->config_post( 'sending-window', [ 'start' => '08:00', 'end' => '21:00', 'lead_hours' => 1 ] ) );
    }

    public function testRouteHugeLeadRejected(): void {
        $this->assert_patient_fixture();
        $this->assert_response( 400, $this->config_post( 'sending-window', [ 'start' => '08:00', 'end' => '21:00', 'lead_hours' => 1000000 ] ) );
        $this->assert_response( 200, $this->config_post( 'sending-window', [ 'start' => '08:00', 'end' => '21:00', 'lead_hours' => 168 ] ) );
    }

    public function testRouteManualPrivacySinks(): void {
        $this->capture_privacy( false );
    }

    public function testRouteSettingsPrivacySinks(): void {
        $this->capture_privacy( true );
    }

    private function capture_privacy( bool $setting ): void {
        $this->assert_patient_fixture();
        $audit_start = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(id),0) FROM ' . App::db()->table( 'cpms_audit_logs' ) );
        $op_start = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(id),0) FROM ' . App::db()->table( 'cpms_operational_logs' ) );
        $path = tempnam( sys_get_temp_dir(), 'config-privacy-' );
        self::assertNotFalse( $path );
        $previous = ini_set( 'error_log', $path );
        self::assertNotFalse( $previous );
        try {
            error_log( 'config-capture-probe' );
            $body = $setting ? $this->setting_body() : $this->manual_body();
            if ( $setting ) {
                $body['local_text'] = '{{clinic_name}} ' . $this->nid . ' 482915 ' . $this->credential . ' ' . $this->token . ' ' . $this->mobile;
            }
            $response = $this->config_post( $setting ? 'templates' : 'send-to-patient', $body );
            $this->assert_response( 200, $response );
            App::op()->info( 'config-privacy-probe' );
            App::rate()->hit( 'config-privacy-probe-' . $this->actor, 10, 3600 );
            $audit = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE id > %d', [ $audit_start ] );
            $ops = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_operational_logs' ) . ' WHERE id > %d', [ $op_start ] );
            self::assertNotEmpty( $audit );
            self::assertNotEmpty( $ops );
            $capture = file_get_contents( $path );
            self::assertNotFalse( $capture );
            self::assertStringContainsString( 'config-capture-probe', $capture );
            $keys = App::db()->fetchAll( 'SELECT window_key FROM ' . App::db()->table( 'cpms_rate_limits' ) );
            self::assertNotEmpty( $keys );
            foreach ( [ $capture, wp_json_encode( $audit, JSON_UNESCAPED_UNICODE ), wp_json_encode( $ops, JSON_UNESCAPED_UNICODE ), wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE ), wp_json_encode( $keys ) ] as $surface ) {
                foreach ( [ $this->nid, '482915', $this->credential, $this->token, $this->mobile ] as $secret ) {
                    self::assertStringNotContainsString( $secret, (string) $surface );
                }
            }
        } finally {
            ini_set( 'error_log', $previous );
            unlink( $path );
        }
    }
}
