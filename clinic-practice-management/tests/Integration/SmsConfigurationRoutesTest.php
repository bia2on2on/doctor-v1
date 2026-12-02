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
    private int $contact;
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
        $this->contact = self::factory()->user->create( [ 'role' => 'cpms_secretary' ] );
        self::assertGreaterThan( 0, App::membership_service()->create_membership( 1, $this->contact, 'cpms_secretary' ) );
        self::assertTrue( App::authorization_service()->can( $this->contact, 1, 'cpms_patient_update' ) );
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
     * manual/default and cross-clinic patient: factory secretary, secretary membership/header 1; target patient moved for isolation cell.
     */
    private function config_post( string $suffix, array $body, bool $nonce = true, ?int $actor = null, int $clinic = 1 ): \WP_REST_Response {
        App::resetScope();
        wp_set_current_user( $actor ?? ( 'send-to-patient' === $suffix ? $this->contact : $this->actor ) );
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
        $this->installSignedExpiration( time() - 45 * 86400 );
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
        self::assertSame( 'manual', json_decode( (string) $row['meta_json'], true )['event'] );
        self::assertArrayNotHasKey( 'message', json_decode( (string) $row['meta_json'], true ) );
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

    public function testRouteManualInvalidRecordMobileRejected(): void {
        $this->assert_patient_fixture();
        App::db()->execute( 'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET mobile = %s WHERE id = %d', [ 'missing-' . $this->patient, $this->patient ] );
        self::assertSame( 'missing-' . $this->patient, App::db()->fetchValue( 'SELECT mobile FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patient ] ) );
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
        for ( $i = 0; $i < 9; ++$i ) {
            $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        }
        $bucket = intdiv( time(), 3600 );
        $key = 'sms-patient-' . $this->contact;
        foreach ( [ $bucket, $bucket + 1 ] as $window ) {
            App::db()->execute( 'INSERT INTO ' . App::db()->table( 'cpms_rate_limits' ) . ' (window_key, window_id, window_sec, hits) VALUES (%s, %d, 3600, 10) ON DUPLICATE KEY UPDATE hits = 10', [ $key, $window ] );
            self::assertSame( 10, (int) App::db()->fetchValue( 'SELECT hits FROM ' . App::db()->table( 'cpms_rate_limits' ) . ' WHERE window_key = %s AND window_id = %d', [ $key, $window ] ) );
        }
        $response = $this->config_post( 'send-to-patient', $this->manual_body() );
        $this->assert_response( 429, $response );
        self::assertSame( 'CLINIC_RATE_LIMITED', $response->get_data()['code'] );
        self::assertCount( 10, $this->recorder->textSends );
    }

    public function testRouteManualAuditHasMetadataAndSecretaryRole(): void {
        $this->assert_patient_fixture();
        $membership = App::membership_service()->active_membership_for( 1, $this->contact );
        self::assertNotNull( $membership );
        self::assertSame( 'cpms_secretary', $membership['role_key'] );
        $start = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(id),0) FROM ' . App::db()->table( 'cpms_audit_logs' ) );
        $text = 'رمز 735291 secret-QX-mixed ' . $this->nid;
        $response = $this->config_post( 'send-to-patient', [ 'patient_id' => $this->patient, 'message' => $text ] );
        $this->assert_response( 200, $response );
        self::assertCount( 1, $this->recorder->textSends );
        self::assertSame( $text, $this->recorder->textSends[0]['message'] );
        $rows = App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE id > %d ORDER BY id', [ $start ] );
        self::assertCount( 2, $rows );
        self::assertSame( 'SMS_PATIENT_SEND_INTENT', $rows[0]['action'] );
        self::assertSame( 'SMS_PATIENT_SENT', $rows[1]['action'] );
        foreach ( $rows as $row ) {
            self::assertSame( $this->contact, (int) $row['actor_wp_user_id'] );
            self::assertSame( 'cpms_secretary', $row['actor_role'] );
            $meta = json_decode( (string) $row['meta_json'], true );
            $keys = array_keys( $meta );
            sort( $keys );
            self::assertSame( [ 'event', 'patient_id', 'status', 'text_length' ], $keys );
            self::assertSame( mb_strlen( $text ), $meta['text_length'] );
            self::assertSame( $this->patient, $meta['patient_id'] );
            self::assertSame( 'manual', $meta['event'] );
            foreach ( [ '735291', 'secret-QX-mixed', $this->nid ] as $secret ) {
                self::assertStringNotContainsString( $secret, (string) wp_json_encode( $row ) );
            }
        }
        self::assertSame( 'pending', json_decode( $rows[0]['meta_json'], true )['status'] );
        self::assertSame( 'SENT', json_decode( $rows[1]['meta_json'], true )['status'] );
    }

    public function testRouteManualAuditUsesClinicRoleWithTwoGlobalRoles(): void {
        $this->assert_patient_fixture();
        $user = get_userdata( $this->contact );
        self::assertNotFalse( $user );
        $user->set_role( 'subscriber' );
        $user->add_role( 'cpms_secretary' );
        self::assertSame( 'subscriber', $user->roles[0] );
        self::assertContains( 'cpms_secretary', $user->roles );
        self::assertContains( 'subscriber', $user->roles );
        $membership = App::membership_service()->active_membership_for( 1, $this->contact );
        self::assertNotNull( $membership );
        self::assertSame( 'cpms_secretary', $membership['role_key'] );
        $start = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(id),0) FROM ' . App::db()->table( 'cpms_audit_logs' ) );
        $response = $this->config_post( 'send-to-patient', $this->manual_body() );
        $this->assert_response( 200, $response );
        self::assertCount( 1, $this->recorder->textSends );
        $rows = App::db()->fetchAll( 'SELECT actor_role, meta_json FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE id > %d', [ $start ] );
        self::assertCount( 2, $rows );
        foreach ( $rows as $row ) {
            self::assertSame( 'cpms_secretary', $row['actor_role'] );
            self::assertArrayNotHasKey( 'message', json_decode( $row['meta_json'], true ) );
        }
    }

    public function testRouteManualAuditFailurePreventsDelivery(): void {
        global $wpdb;
        $this->assert_patient_fixture();
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'INSERT INTO' ) && str_contains( (string) $query, 'cpms_audit_logs' ) ) {
                $fired = true;
                return 'INSERT INTO ' . $GLOBALS['wpdb']->prefix . 'cpms_audit_logs (`cpms_sms_config_fault_missing`) VALUES (1)';
            }
            return $query;
        };
        $previous = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault, 5 );
        try {
            $response = $this->config_post( 'send-to-patient', $this->manual_body() );
            $this->assert_response( 400, $response );
            self::assertSame( 'CLINIC_SMS_DELIVERY_FAILED', $response->get_data()['code'] );
            self::assertTrue( $fired );
            self::assertCount( 0, $this->recorder->textSends );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous );
        }
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testRouteOutcomeAuditFailureKeepsSingleDelivery(): void {
        global $wpdb;
        $this->assert_patient_fixture();
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'INSERT INTO' ) && str_contains( (string) $query, 'cpms_audit_logs' ) && str_contains( (string) $query, 'SMS_PATIENT_SENT' ) ) {
                $fired = true;
                return 'INSERT INTO ' . $GLOBALS['wpdb']->prefix . 'cpms_audit_logs (`cpms_sms_config_fault_missing`) VALUES (1)';
            }
            return $query;
        };
        $previous = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault, 5 );
        try {
            $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
            self::assertTrue( $fired );
            self::assertCount( 1, $this->recorder->textSends );
            self::assertNotNull( App::db()->fetchRow( 'SELECT id FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s AND actor_wp_user_id = %d', [ 'SMS_PATIENT_SEND_INTENT', $this->contact ] ) );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous );
        }
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        self::assertCount( 2, $this->recorder->textSends );
    }

    public function testServiceSuppressedFollowUpRemainsEligible(): void {
        $this->assert_patient_fixture();
        App::replaceExplicitScope( \ClinicCore\Application\Scope\ClinicScope::forClinic( 1 ) );
        $db = App::db();
        $now = $db->nowUtcSql();
        $settings = App::settingsFactory()->forClinic( 1 );
        $settings->set( 'notif.quiet_hours_start', '08:00' );
        $settings->set( 'notif.quiet_hours_end', '21:00' );
        $location = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1', [ 1 ] );
        self::assertGreaterThan( 0, $location );
        $db->update( 'cpms_locations', [ 'timezone' => 'UTC' ], [ 'id' => $location ] );
        self::assertTrue( $db->insert( 'cpms_clinicians', [ 'clinic_id' => 1, 'full_name' => 'Synthetic follow up', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $clinician = $db->wpdb_last_insert_id();
        self::assertTrue( $db->insert( 'cpms_visits', [ 'clinic_id' => 1, 'location_id' => $location, 'clinician_id' => $clinician, 'patient_id' => $this->patient, 'source' => 'walk_in', 'status' => 'checked_in', 'visit_date' => '2026-11-10', 'check_in_at' => $now, 'created_at' => $now, 'updated_at' => $now ] ) );
        $visit = $db->wpdb_last_insert_id();
        self::assertTrue( $db->insert( 'cpms_follow_ups', [ 'clinic_id' => 1, 'visit_id' => $visit, 'patient_id' => $this->patient, 'clinician_id' => $clinician, 'is_needed' => 1, 'suggested_date' => '2026-11-11', 'interval_days' => 1, 'reason' => 'Synthetic', 'status' => 'pending', 'created_at' => $now ] ) );
        $follow_up = $db->wpdb_last_insert_id();
        self::assertNotNull( $db->fetchRow( 'SELECT id FROM ' . $db->table( 'cpms_follow_ups' ) . ' WHERE id = %d', [ $follow_up ] ) );
        App::smsService()->saveTemplate( 'follow_up_reminder', '', $this->actor, false );
        $handler = new \ClinicCore\Application\Jobs\FollowUpReminderHandler( $db, $settings, App::smsService(), App::notificationService(), App::op(), static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-10 12:00:00', new \DateTimeZone( 'UTC' ) ) );
        $handler( [] );
        self::assertNull( $db->fetchValue( 'SELECT reminder_sent_at FROM ' . $db->table( 'cpms_follow_ups' ) . ' WHERE id = %d', [ $follow_up ] ) );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'follow_up_reminder', '', $this->actor, true );
        $handler( [] );
        self::assertNotNull( $db->fetchValue( 'SELECT reminder_sent_at FROM ' . $db->table( 'cpms_follow_ups' ) . ' WHERE id = %d', [ $follow_up ] ) );
        $messages = $db->fetchAll( 'SELECT id FROM ' . $db->table( 'cpms_sms_messages' ) . ' WHERE clinic_id = %d AND event = %s AND context_id = %d', [ 1, 'follow_up_reminder', $follow_up ] );
        self::assertCount( 1, $messages );
        App::smsService()->dispatchMessage( (int) $messages[0]['id'] );
        self::assertCount( 1, $this->recorder->textSends );
        $handler( [] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testAdminTimingFormHasWindowWithoutLeadInput(): void {
        $this->assert_patient_fixture();
        wp_set_current_user( $this->actor );
        $previous = $_GET;
        $_GET['clinic_id'] = '1';
        ob_start();
        try {
            \ClinicCore\Admin\SmsSettingsPage::render();
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = $previous;
            App::resetScope();
        }
        self::assertStringContainsString( 'cpms-window-start', $html );
        self::assertStringContainsString( 'cpms-window-end', $html );
        self::assertStringContainsString( 'روز تقویمی محل', $html );
        self::assertStringNotContainsString( 'cpms-lead-hours', $html );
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

    public function testServiceManualFailedSettingsReadKeepsVisibleCode(): void {
        global $wpdb;
        $this->assert_patient_fixture();
        $this->assert_response( 200, $this->config_post( 'send-to-patient', $this->manual_body() ) );
        self::assertCount( 1, $this->recorder->textSends );
        App::replaceExplicitScope( \ClinicCore\Application\Scope\ClinicScope::forClinic( 1 ) );
        Settings::flushCache();
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'SELECT `key`, value_json FROM ' ) && str_contains( (string) $query, 'cpms_settings' ) ) {
                $fired = true;
                return str_replace( 'cpms_settings', 'cpms_sms_config_missing_settings', (string) $query );
            }
            return $query;
        };
        $previous = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault, 5 );
        try {
            try {
                App::smsService()->send_to_patient( $this->patient, 'Synthetic message', $this->contact );
                self::fail( 'manual used unverified settings' );
            } catch ( \ClinicCore\Domain\Sms\SmsTemplateException $error ) {
                self::assertSame( 'CLINIC_SMS_SETTINGS_UNAVAILABLE', $error->apiCode(), 'code=' . $error->apiCode() );
            }
            self::assertTrue( $fired );
            self::assertCount( 1, $this->recorder->textSends );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous );
            Settings::flushCache();
        }
    }

    public function testSharedConfirmationHelperKeepsInternalOnSettingsFailure(): void {
        global $wpdb;
        $this->assert_patient_fixture();
        Settings::flushCache();
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'SELECT `key`, value_json FROM ' ) && str_contains( (string) $query, 'cpms_settings' ) ) {
                $fired = true;
                return str_replace( 'cpms_settings', 'cpms_sms_config_missing_settings', (string) $query );
            }
            return $query;
        };
        $previous = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault, 5 );
        $appt = [ 'id' => 87654321, 'clinic_id' => 1, 'patient_id' => $this->patient, 'clinician_id' => 0, 'slot_date' => '2030-01-01', 'slot_time' => '12:00:00' ];
        $helper = new \ReflectionMethod( App::bookingService(), 'send_appointment_sms' );
        $key = 'apt:87654321:appointment_confirmed:p' . $this->patient;
        try {
            $helper->invoke( App::bookingService(), 'appointment_confirmed', $this->mobile, $appt, true );
            self::assertTrue( $fired );
            self::assertCount( 0, $this->recorder->textSends );
            self::assertSame( 0, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE context_type = %s AND context_id = %d', [ 'appointment', $appt['id'] ] ) );
            $notice = App::db()->fetchRow( 'SELECT * FROM ' . App::db()->table( 'cpms_notifications' ) . ' WHERE dedupe_key = %s', [ $key ] );
            self::assertNotNull( $notice );
            self::assertSame( $this->patient, (int) $notice['recipient_patient_id'] );
            self::assertSame( 'queued', $notice['status'], 'status=' . $notice['status'] );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous );
            Settings::flushCache();
        }
        $appt['id']++;
        $helper->invoke( App::bookingService(), 'appointment_confirmed', $this->mobile, $appt, true );
        self::assertNotNull( App::db()->fetchRow( 'SELECT id FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE context_type = %s AND context_id = %d', [ 'appointment', $appt['id'] ] ) );
        self::assertNotNull( App::db()->fetchRow( 'SELECT id FROM ' . App::db()->table( 'cpms_notifications' ) . ' WHERE dedupe_key = %s', [ 'apt:' . $appt['id'] . ':appointment_confirmed:p' . $this->patient ] ) );
    }

    /**
     * Handler-level public invocation with a settings fault, then queued-delivery control.
     * This exercises appointment reminders, not booking REST orchestration.
     */
    public function testHandlerAppointmentReminderSettingsFailureKeepsInternalNotice(): void {
        global $wpdb;
        $this->assert_patient_fixture();
        $db = App::db();
        $prior_scope = \ClinicCore\Application\Scope\ScopeContext::tryGet();
        $settings = App::settingsFactory()->forClinic( 1 );
        $saved = [];
        foreach ( [ 'sms.provider', 'sms.templates', 'notif.quiet_hours_start', 'notif.quiet_hours_end' ] as $key ) {
            $saved[ $key ] = $settings->get( $key );
        }
        $registry = App::providers();
        $prior_provider = $registry->get( RecordingSmsProvider::ID );
        self::assertNotNull( $prior_provider );
        $provider = new RecordingSmsProvider();
        $previous_errors = $wpdb->suppress_errors( true );
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'SELECT `key`, value_json FROM ' ) && str_contains( (string) $query, 'cpms_settings' ) ) {
                $fired = true;
                return str_replace( 'cpms_settings', 'cpms_sms_config_missing_settings', (string) $query );
            }
            return $query;
        };
        try {
            App::replaceExplicitScope( \ClinicCore\Application\Scope\ClinicScope::forClinic( 1 ) );
            $registry->register( $provider );
            $settings->set( 'sms.provider', RecordingSmsProvider::ID );
            $settings->set( 'sms.templates', [] );
            $settings->set( 'notif.quiet_hours_start', '08:00' );
            $settings->set( 'notif.quiet_hours_end', '21:00' );
            $now = $db->nowUtcSql();
            self::assertTrue( $db->insert( 'cpms_locations', [ 'clinic_id' => 1, 'name' => 'Synthetic reminder', 'slug' => 'sms4-' . wp_generate_uuid4(), 'timezone' => 'UTC', 'is_primary' => 0, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
            $location = $db->wpdb_last_insert_id();
            self::assertTrue( $db->insert( 'cpms_clinicians', [ 'clinic_id' => 1, 'full_name' => 'Synthetic reminder', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
            $clinician = $db->wpdb_last_insert_id();
            self::assertTrue( $db->insert( 'cpms_schedule_slots', [ 'clinic_id' => 1, 'location_id' => $location, 'clinician_id' => $clinician, 'slot_date' => '2037-02-02', 'slot_time' => '14:00:00', 'duration_min' => 20, 'capacity' => 1, 'booked_count' => 1, 'held_count' => 0, 'is_open' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
            $slot = $db->wpdb_last_insert_id();
            self::assertTrue( $db->insert( 'cpms_appointments', [ 'clinic_id' => 1, 'location_id' => $location, 'reference_code' => 'SMS4-' . substr( wp_generate_uuid4(), 0, 20 ), 'clinician_id' => $clinician, 'patient_id' => $this->patient, 'slot_id' => $slot, 'slot_date' => '2037-02-02', 'slot_time' => '14:00:00', 'duration_min' => 20, 'slot_end_time' => '14:20:00', 'status' => 'confirmed', 'created_at' => $now, 'updated_at' => $now ] ) );
            $appointment = $db->wpdb_last_insert_id();
            self::assertNotNull( $db->fetchRow( 'SELECT id FROM ' . $db->table( 'cpms_appointments' ) . ' WHERE id = %d', [ $appointment ] ) );
            $make_handler = static fn ( string $reference ): \ClinicCore\Application\Jobs\ApptReminderHandler => new \ClinicCore\Application\Jobs\ApptReminderHandler(
                $db,
                App::smsService(),
                static fn ( int $clinic_id ): \ClinicCore\Application\Notifications\NotificationService => new \ClinicCore\Application\Notifications\NotificationService(
                    $db,
                    new \ClinicCore\Infrastructure\Repository\NotificationRepository( $db ),
                    new \ClinicCore\Infrastructure\Repository\MembershipRepository( $db ),
                    App::settingsFactory(),
                    static fn (): int => $clinic_id,
                    App::op()
                ),
                App::jobs(),
                App::op(),
                static fn (): \DateTimeImmutable => new \DateTimeImmutable( $reference, new \DateTimeZone( 'UTC' ) )
            );
            $handler = $make_handler( '2037-02-01 12:00:00' );
            $op_start = (int) $db->fetchValue( 'SELECT COALESCE(MAX(id),0) FROM ' . $db->table( 'cpms_operational_logs' ) );
            Settings::flushCache();
            add_filter( 'query', $fault, 5 );
            try {
                $result = $handler( [] );
                self::assertTrue( $fired, 'settings fault fired=' . (int) $fired );
                self::assertSame( 1, $result, 'handler result=' . $result );
                self::assertNotNull( $db->fetchRow( 'SELECT id FROM ' . $db->table( 'cpms_appointments' ) . ' WHERE id = %d', [ $appointment ] ) );
                self::assertCount( 0, $provider->textSends, 'provider sends=' . count( $provider->textSends ) );
                self::assertCount( 0, $provider->templateSends, 'provider template sends=' . count( $provider->templateSends ) );
                $sms_count = (int) $db->fetchValue( 'SELECT COUNT(*) FROM ' . $db->table( 'cpms_sms_messages' ) . ' WHERE context_type = %s AND context_id = %d', [ 'appointment', $appointment ] );
                self::assertSame( 0, $sms_count, 'SMS rows=' . $sms_count );
                $notice = $db->fetchRow( 'SELECT * FROM ' . $db->table( 'cpms_notifications' ) . ' WHERE dedupe_key = %s', [ 'apt:' . $appointment . ':remind:eve' ] );
                self::assertNotNull( $notice, 'evening notice=' . wp_json_encode( $notice ) );
                self::assertSame( $this->patient, (int) $notice['recipient_patient_id'], 'notice=' . wp_json_encode( $notice ) );
                self::assertSame( 'queued', $notice['status'], 'notice status=' . $notice['status'] );
                self::assertNotNull( $db->fetchRow( 'SELECT id FROM ' . $db->table( 'cpms_operational_logs' ) . ' WHERE id > %d AND message = %s', [ $op_start, 'appt.sms_settings_unavailable' ] ), 'narrow catch warning absent' );
            } finally {
                remove_filter( 'query', $fault, 5 );
                Settings::flushCache();
            }
            $control = $make_handler( '2037-02-02 12:00:00' );
            $result = $control( [] );
            self::assertSame( 1, $result, 'control handler result=' . $result );
            $notice = $db->fetchRow( 'SELECT * FROM ' . $db->table( 'cpms_notifications' ) . ' WHERE dedupe_key = %s', [ 'apt:' . $appointment . ':remind:morn' ] );
            self::assertNotNull( $notice, 'morning notice=' . wp_json_encode( $notice ) );
            self::assertSame( $this->patient, (int) $notice['recipient_patient_id'], 'notice=' . wp_json_encode( $notice ) );
            self::assertSame( 'queued', $notice['status'], 'control notice status=' . $notice['status'] );
            $message = $db->fetchRow( 'SELECT * FROM ' . $db->table( 'cpms_sms_messages' ) . ' WHERE context_type = %s AND context_id = %d', [ 'appointment', $appointment ] );
            self::assertNotNull( $message, 'control SMS=' . wp_json_encode( $message ) );
            self::assertSame( 'QUEUED', $message['status'], 'control SMS status=' . $message['status'] );
            App::smsService()->dispatchMessage( (int) $message['id'] );
            self::assertCount( 1, $provider->textSends, 'control provider sends=' . count( $provider->textSends ) );
            $status = $db->fetchValue( 'SELECT status FROM ' . $db->table( 'cpms_sms_messages' ) . ' WHERE id = %d', [ $message['id'] ] );
            self::assertSame( 'SENT', $status, 'delivered status=' . $status );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous_errors );
            Settings::flushCache();
            foreach ( $saved as $key => $value ) {
                $settings->set( $key, $value );
            }
            $registry->register( $prior_provider );
            App::replaceExplicitScope( $prior_scope );
        }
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
            } else {
                $body['message'] .= ' 482915 short-QX-secret';
            }
            $response = $this->config_post( $setting ? 'templates' : 'send-to-patient', $body );
            $this->assert_response( 200, $response );
            if ( ! $setting ) {
                self::assertCount( 1, $this->recorder->textSends );
                self::assertStringContainsString( '482915', $this->recorder->textSends[0]['message'] );
                self::assertStringContainsString( 'short-QX-secret', $this->recorder->textSends[0]['message'] );
            }
            $error_text = '';
            if ( ! $setting ) {
                $this->assert_patient_fixture();
                $this->recorder->failNextRetryable = true;
                $failed = $this->config_post( 'send-to-patient', $body );
                $this->assert_response( 400, $failed );
                self::assertSame( 'CLINIC_SMS_DELIVERY_FAILED', $failed->get_data()['code'], (string) wp_json_encode( $failed->get_data() ) );
                $error_text = (string) wp_json_encode( $failed->get_data() );
            }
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
            global $wpdb;
            $options = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options}", ARRAY_A );
            self::assertIsArray( $options );
            foreach ( [ $error_text, wp_json_encode( $options ), $capture, wp_json_encode( $audit, JSON_UNESCAPED_UNICODE ), wp_json_encode( $ops, JSON_UNESCAPED_UNICODE ), wp_json_encode( $response->get_data(), JSON_UNESCAPED_UNICODE ), wp_json_encode( $keys ) ] as $surface ) {
                foreach ( [ $this->nid, '482915', 'short-QX-secret', $this->credential, $this->token, $this->mobile ] as $secret ) {
                    self::assertStringNotContainsString( $secret, (string) $surface );
                }
            }
        } finally {
            ini_set( 'error_log', $previous );
            unlink( $path );
        }
    }
}
