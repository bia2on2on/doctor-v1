<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Licensing\DemoLimits;
use ClinicCore\Application\Licensing\DemoNotice;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_UnitTestCase;

/** Demonstration business-flow regression fixtures. */
final class DemoModeCapsTest extends WP_UnitTestCase {
	private int $clinic;
	private int $destination;
	private int $organization;
	private int $location;
	private int $clinician;
	private int $staff;
	private int $sequence = 0;
	private const MESSAGE = 'نسخهٔ نمایشی؛ به سقف مجاز رسیده‌اید. برای ادامه، کلید مجوز وارد کنید.';

	protected function setUp(): void {
		parent::setUp();
		DemoNotice::reset();
		App::migrations()->migrate();
		PatientTwoProofTestHelper::reset();
		\ClinicCore\Settings\Settings::flushCache();
		$db = App::db();
		$db->query( 'DELETE FROM ' . $db->table( 'cpms_license_state' ) );
		$db->update( 'cpms_license_install', [ 'activation_window_started_at' => $db->nowUtcSql(), 'activation_window_type' => 'fresh' ], [ 'id' => 1 ] );
		$this->clinic = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE slug = %s', [ 'default' ] );
		$this->organization = (int) $db->fetchValue( 'SELECT organization_id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id = %d', [ $this->clinic ] );
		$this->location = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1', [ $this->clinic ] );
		self::assertGreaterThan( 0, $this->location, 'location fixture' );
		$now = $db->nowUtcSql();
		$db->insert( 'cpms_clinics', [ 'organization_id' => $this->organization, 'name' => 'Demo destination', 'slug' => 'demo-destination', 'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now ] );
		$this->destination = $db->wpdb_last_insert_id();
		self::assertGreaterThan( 0, $this->destination );
		$db->insert( 'cpms_locations', [ 'clinic_id' => $this->destination, 'name' => 'Demo destination', 'slug' => 'demo-destination', 'timezone' => 'UTC', 'is_primary' => 1, 'created_at' => $now, 'updated_at' => $now ] );
		$db->insert( 'cpms_clinicians', [ 'clinic_id' => $this->clinic, 'full_name' => 'Demo clinician', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] );
		$this->clinician = $db->wpdb_last_insert_id();
		$db->insert( 'cpms_clinician_locations', [ 'clinician_id' => $this->clinician, 'location_id' => $this->location, 'is_primary' => 1, 'created_at' => $now ] );
		$this->staff = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_SECRETARY ] );
		cpms_test_seed_membership( $this->staff, $this->clinic, RolesAndCapabilities::ROLE_SECRETARY );
		App::replaceExplicitScope( ClinicScope::forClinic( $this->clinic ) );
		wp_set_current_user( $this->staff );
		App::settings()->set( 'booking.max_future_days', 60 );
		App::settings()->set( 'booking.min_lead_hours', 0 );
		App::settingsFactory()->forClinic( $this->clinic )->set( 'public.listing_opt_in', true );
	}

	protected function tearDown(): void {
		PatientTwoProofTestHelper::reset();
		remove_all_filters( 'cpms_license_public_key' );
		App::resetScope();
		parent::tearDown();
	}

	public function testPendingWithoutDocumentIsDemo(): void {
		self::assertSame( 'activation_pending', App::licenseService()->currentState()['status'] );
		self::assertTrue( ( new DemoLimits( App::db() ) )->isDemo() );
	}

	public function testRestrictedWithoutDocumentIsDemo(): void {
		$this->restrictWindow();
		self::assertSame( 'restricted', App::licenseService()->currentState()['status'] );
		self::assertTrue( ( new DemoLimits( App::db() ) )->isDemo() );
	}

	public function testSignedDocumentIsNotDemo(): void {
		$this->activate();
		self::assertFalse( ( new DemoLimits( App::db() ) )->isDemo() );
	}

	public function testExpiredSignedDocumentIsNotDemo(): void {
		$this->activate( 946684800 );
		self::assertFalse( ( new DemoLimits( App::db() ) )->isDemo() );
	}

	public function testDomainMismatchedSignedDocumentIsNotDemo(): void {
		$this->activate( 4102444800, 'different-demo.example' );
		self::assertSame( 'binding_mismatch', App::licenseService()->currentState()['reason'] );
		self::assertFalse( ( new DemoLimits( App::db() ) )->isDemo() );
	}

	public function testStandalonePatientTenthSucceedsThenEleventhIsRefused(): void {
		$this->patientsTo( 9 );
		$row = App::patientService()->create( $this->fields(), $this->staff );
		$this->exists( 'cpms_patients', (int) $row['id'] );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ), 'status=200 code=success count=' . $this->countRows( 'cpms_patients' ) );
		$this->refused( fn () => App::patientService()->create( $this->fields(), $this->staff ), 'cpms_patients', (int) $row['id'] );
	}

	public function testPatientCapCombinesClinics(): void {
		$this->patientsTo( 8 );
		$id = $this->patient( $this->destination );
		$row = App::patientService()->create( $this->fields(), $this->staff );
		$this->exists( 'cpms_patients', $id );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ) );
		$this->refused( fn () => App::patientService()->create( $this->fields(), $this->staff ), 'cpms_patients', (int) $row['id'] );
	}

	public function testEnrollmentTenthSucceedsThenEleventhIsRefused(): void {
		// This cap flow explicitly uses the open unsigned activation window.
		$db = App::db();
		$db->update( 'cpms_license_install', [ 'activation_window_started_at' => $db->nowUtcSql(), 'activation_window_type' => 'fresh' ], [ 'id' => 1 ] );
		$state = App::licenseService()->currentState();
		self::assertSame( 'activation_pending', $state['status'], 'status=' . $state['status'] );
		$this->patientsTo( 9 );
		$ids = App::db()->fetchAll( 'SELECT id FROM ' . App::db()->table( 'cpms_patients' ) . ' ORDER BY id LIMIT 2' );
		$first = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $first, $this->clinic, (int) $ids[0]['id'], [ 'seed_session_scope' => true ] );
		$row = App::patientService()->enroll_current_patient( $this->destination, $this->fields() );
		$this->exists( 'cpms_patients', (int) $row['patient_id'] );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ), 'status=200 code=success count=' . $this->countRows( 'cpms_patients' ) );
		$second = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $second, $this->clinic, (int) $ids[1]['id'], [ 'seed_session_scope' => true ] );
		$this->refused( fn () => App::patientService()->enroll_current_patient( $this->destination, $this->fields() ), 'cpms_patients', (int) $row['patient_id'] );
	}

	public function testRestrictedEnrollmentCapKeepsLicenseRefusalFirst(): void {
		$this->patientsTo( 9 );
		$ids = App::db()->fetchAll( 'SELECT id FROM ' . App::db()->table( 'cpms_patients' ) . ' ORDER BY id LIMIT 2' );
		$first = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $first, $this->clinic, (int) $ids[0]['id'], [ 'seed_session_scope' => true ] );
		$row = App::patientService()->enroll_current_patient( $this->destination, $this->fields() );
		$this->exists( 'cpms_patients', (int) $row['patient_id'] );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ), 'status=200 code=success count=' . $this->countRows( 'cpms_patients' ) );
		$second = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $second, $this->clinic, (int) $ids[1]['id'], [ 'seed_session_scope' => true ] );
		$this->restrictWindow();
		$state = App::licenseService()->currentState();
		self::assertSame( 'restricted', $state['status'], 'status=' . $state['status'] );
		$this->refused( fn () => App::patientService()->enroll_current_patient( $this->destination, $this->fields() ), 'cpms_patients', (int) $row['patient_id'], 503, 'CLINIC_LICENSE_BLOCKED' );
	}

	public function testRegistrationTenthSucceedsThenEleventhIsRefused(): void {
		$this->patientsTo( 9 );
		$row = $this->registerPatient();
		$this->exists( 'cpms_patients', (int) $row['patient_id'] );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ), 'status=200 code=success count=' . $this->countRows( 'cpms_patients' ) );
		$this->refused( fn () => $this->registerPatient(), 'cpms_patients', (int) $row['patient_id'] );
	}

	public function testRestrictedRegistrationCapKeepsLicenseRefusalFirst(): void {
		$this->patientsTo( 9 );
		$row = $this->registerPatient();
		$this->exists( 'cpms_patients', (int) $row['patient_id'] );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ), 'status=200 code=success count=' . $this->countRows( 'cpms_patients' ) );
		$this->restrictWindow();
		$state = App::licenseService()->currentState();
		self::assertSame( 'restricted', $state['status'], 'status=' . $state['status'] );
		$this->refused( fn () => $this->registerPatient(), 'cpms_patients', (int) $row['patient_id'], 503, 'CLINIC_LICENSE_BLOCKED' );
	}

	public function testStaffAppointmentTwentiethSucceedsThenTwentyFirstIsRefused(): void {
		$patient = $this->patient();
		$this->appointmentsTo( 19, $patient );
		$row = $this->staffBook( $patient );
		$this->exists( 'cpms_appointments', (int) $row['appointment_id'] );
		self::assertSame( 20, $this->countRows( 'cpms_appointments' ), 'status=200 code=success count=' . $this->countRows( 'cpms_appointments' ) );
		$this->refused( fn () => $this->staffBook( $patient ), 'cpms_appointments', (int) $row['appointment_id'] );
	}

	public function testConfirmTwentiethSucceedsThenTwentyFirstIsRefused(): void {
		$patient = $this->patient();
		$this->appointmentsTo( 19, $patient );
		$user = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $user, $this->clinic, $patient, [ 'seed_session_scope' => true ] );
		$row = $this->confirmBooking( $user, $patient );
		$this->exists( 'cpms_appointments', (int) $row['appointment_id'] );
		self::assertSame( 20, $this->countRows( 'cpms_appointments' ), 'status=200 code=success count=' . $this->countRows( 'cpms_appointments' ) );
		$this->refused( fn () => $this->confirmBooking( $user, $patient ), 'cpms_appointments', (int) $row['appointment_id'] );
	}

	public function testRestrictedConfirmCapKeepsLicenseRefusalFirst(): void {
		$patient = $this->patient();
		$this->appointmentsTo( 19, $patient );
		$user = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $user, $this->clinic, $patient, [ 'seed_session_scope' => true ] );
		$row = $this->confirmBooking( $user, $patient );
		$this->exists( 'cpms_appointments', (int) $row['appointment_id'] );
		self::assertSame( 20, $this->countRows( 'cpms_appointments' ), 'status=200 code=success count=' . $this->countRows( 'cpms_appointments' ) );
		$this->restrictWindow();
		$state = App::licenseService()->currentState();
		self::assertSame( 'restricted', $state['status'], 'status=' . $state['status'] );
		$this->refused( fn () => $this->confirmBooking( $user, $patient ), 'cpms_appointments', (int) $row['appointment_id'], 503, 'CLINIC_LICENSE_BLOCKED' );
	}

	public function testRescheduleAtCapCreatesReplacement(): void {
		$patient = $this->patient();
		$this->appointmentsTo( 19, $patient );
		$row = $this->staffBook( $patient );
		$slot = $this->slot();
		$this->exists( 'cpms_appointments', (int) $row['appointment_id'] );
		self::assertSame( 20, $this->countRows( 'cpms_appointments' ), 'precondition count=' . $this->countRows( 'cpms_appointments' ) );
		$result = App::bookingService()->rescheduleByStaff( $this->staff, (int) $row['appointment_id'], $this->clinician, $slot['date'], $slot['time'], wp_generate_uuid4(), $slot['id'] );
		$this->exists( 'cpms_appointments', (int) $result['appointment_id'] );
		self::assertSame( 21, $this->countRows( 'cpms_appointments' ), 'status=200 code=success count=' . $this->countRows( 'cpms_appointments' ) );
		self::assertSame( (int) $row['appointment_id'], (int) App::db()->fetchValue( 'SELECT rescheduled_from FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE id = %d', [ $result['appointment_id'] ] ) );
	}

	public function testCancelledRowsRemainInAppointmentCount(): void {
		$patient = $this->patient();
		$db = App::db();
		$db->query( 'UPDATE ' . $db->table( 'cpms_appointments' ) . " SET status = 'cancelled_by_staff'" );
		$this->appointmentsTo( 19, $patient );
		$row = $this->staffBook( $patient );
		$this->exists( 'cpms_appointments', (int) $row['appointment_id'] );
		self::assertSame( 19, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE status = %s', [ 'cancelled_by_staff' ] ) );
		$this->refused( fn () => $this->staffBook( $patient ), 'cpms_appointments', (int) $row['appointment_id'] );
	}

	public function testSignedLicensePermitsEleventhPatient(): void {
		$this->patientsTo( 10 );
		$this->activate();
		$row = App::patientService()->create( $this->fields(), $this->staff );
		$this->exists( 'cpms_patients', (int) $row['id'] );
		self::assertSame( 11, $this->countRows( 'cpms_patients' ) );
	}

	public function testSignedLicensePermitsTwentyFirstAppointment(): void {
		$patient = $this->patient();
		$this->appointmentsTo( 20, $patient );
		$this->activate();
		$row = $this->staffBook( $patient );
		$this->exists( 'cpms_appointments', (int) $row['appointment_id'] );
		self::assertSame( 21, $this->countRows( 'cpms_appointments' ) );
	}

	public function testActivationRetainsRowsAndLiftsPatientCap(): void {
		$this->patientsTo( 9 );
		$row = App::patientService()->create( $this->fields(), $this->staff );
		$patient = (int) $row['id'];
		$this->appointmentsTo( 20, $patient );
		$this->refused( fn () => App::patientService()->create( $this->fields(), $this->staff ), 'cpms_patients', $patient );
		$before = $this->rowIds();
		$this->activate();
		$this->exists( 'cpms_patients', $patient );
		self::assertSame( $before, $this->rowIds(), 'status=200 code=activation counts=' . wp_json_encode( array_map( 'count', $before ) ) );
		$created = App::patientService()->create( $this->fields(), $this->staff );
		$this->exists( 'cpms_patients', (int) $created['id'] );
		self::assertSame( 11, $this->countRows( 'cpms_patients' ) );
		$appointment = $this->staffBook( $patient );
		$this->exists( 'cpms_appointments', (int) $appointment['appointment_id'] );
		self::assertSame( 21, $this->countRows( 'cpms_appointments' ) );
	}

	public function testDemoNoticeRenders(): void {
		ob_start();
		DemoNotice::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'نسخهٔ نمایشی — برای ادامه، کلید مجوز وارد کنید', $html );
	}

	public function testLicensedNoticeIsEmpty(): void {
		$this->activate();
		ob_start();
		DemoNotice::render();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function testRestrictedPatientCapKeepsLicenseRefusalFirst(): void {
		$this->patientsTo( 9 );
		$row = App::patientService()->create( $this->fields(), $this->staff );
		self::assertSame( 10, $this->countRows( 'cpms_patients' ), 'precondition count=' . $this->countRows( 'cpms_patients' ) );
		$this->restrictWindow();
		$state = App::licenseService()->currentState();
		self::assertSame( 'restricted', $state['status'], 'status=' . $state['status'] );
		$this->refused( fn () => App::patientService()->create( $this->fields(), $this->staff ), 'cpms_patients', (int) $row['id'], 503, 'CLINIC_LICENSE_BLOCKED' );
	}

	public function testRestrictedAppointmentCapKeepsLicenseRefusalFirst(): void {
		$patient = $this->patient();
		$this->appointmentsTo( 19, $patient );
		$row = $this->staffBook( $patient );
		self::assertSame( 20, $this->countRows( 'cpms_appointments' ), 'precondition count=' . $this->countRows( 'cpms_appointments' ) );
		$this->restrictWindow();
		$state = App::licenseService()->currentState();
		self::assertSame( 'restricted', $state['status'], 'status=' . $state['status'] );
		$this->refused( fn () => $this->staffBook( $patient ), 'cpms_appointments', (int) $row['appointment_id'], 503, 'CLINIC_LICENSE_BLOCKED' );
	}

	public function testPublicShortcodeShowsDemoNotice(): void {
		$html = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => 'invalid' ] );
		self::assertStringContainsString( 'cpms-demo-notice', $html );
	}

	public function testPublicShortcodeHidesLicensedNotice(): void {
		$this->activate();
		$html = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => 'invalid' ] );
		self::assertStringNotContainsString( 'cpms-demo-notice', $html );
	}

	public function testAdminHeaderShowsDemoNotice(): void {
		$previous = $_GET;
		$_GET['page'] = 'cpms-patients';
		ob_start();
		try {
			\ClinicCore\Admin\CpmsAdminMenu::render_demo_notice();
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $previous;
		}
		self::assertStringContainsString( 'cpms-demo-notice', $html );
	}

	public function testAdminHeaderHidesLicensedNotice(): void {
		$this->activate();
		$previous = $_GET;
		$_GET['page'] = 'cpms-patients';
		ob_start();
		try {
			\ClinicCore\Admin\CpmsAdminMenu::render_demo_notice();
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $previous;
		}
		self::assertStringNotContainsString( 'cpms-demo-notice', $html );
	}

	public function testPatientShellOneClinicHasOneNotice(): void {
		$user = $this->portalPatientWithClinics( false );
		$html = $this->renderPatientShell( $user );
		self::assertStringContainsString( 'data-role="booking-section"', $html, 'booking section html length=' . strlen( $html ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $html, 'primary=' . $this->clinic . ' html length=' . strlen( $html ) );
		self::assertSame( 1, preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ), 'booking roots=' . preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testPatientShellTwoClinicsHaveOneNotice(): void {
		$user = $this->portalPatientWithClinics( true );
		$html = $this->renderPatientShell( $user );
		self::assertStringContainsString( 'data-role="booking-section"', $html, 'booking section html length=' . strlen( $html ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $html, 'primary=' . $this->clinic . ' html length=' . strlen( $html ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->destination . '"', $html, 'destination=' . $this->destination . ' html length=' . strlen( $html ) );
		self::assertSame( 2, preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ), 'booking roots=' . preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testNormalShortcodeDemoHasOneNotice(): void {
		$this->exists( 'cpms_clinics', $this->clinic );
		$html = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $html, 'shortcode fixture' );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testNormalShortcodeLicensedHasNoNotice(): void {
		$this->activate();
		$this->exists( 'cpms_clinics', $this->clinic );
		$html = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $html, 'shortcode fixture' );
		self::assertSame( 0, substr_count( $html, 'cpms-demo-notice' ), 'notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testPortalFixtureRegistrationIsComplete(): void {
		$user = $this->portalPatientWithClinics( false );
		$state = App::patient_access()->registration_completion_state( $user );
		self::assertFalse( $state['incomplete'], 'registration=' . wp_json_encode( $state ) );
	}

	public function testPortalFixtureSelectsBookingSection(): void {
		$user = $this->portalPatientWithClinics( false );
		$html = $this->renderPatientShell( $user );
		self::assertStringContainsString( 'data-role="booking-section"', $html, 'html length=' . strlen( $html ) );
	}

	public function testPortalFixtureHasOneEligibleClinic(): void {
		$user = $this->portalPatientWithClinics( false );
		$ids = array_column( App::patientService()->booking_clinics( $user ), 'id' );
		self::assertSame( [ $this->clinic ], $ids, 'eligible=' . wp_json_encode( $ids ) );
	}

	public function testPortalFixtureHasTwoEligibleClinics(): void {
		$user = $this->portalPatientWithClinics( true );
		$ids = array_column( App::patientService()->booking_clinics( $user ), 'id' );
		$expected = [ $this->clinic, $this->destination ];
		sort( $ids );
		sort( $expected );
		self::assertSame( $expected, $ids, 'eligible=' . wp_json_encode( $ids ) );
	}

	public function testPortalFixtureRendersBothClinicMarkers(): void {
		$user = $this->portalPatientWithClinics( true );
		$html = $this->renderPatientShell( $user );
		self::assertStringContainsString( 'data-role="booking-section"', $html, 'html length=' . strlen( $html ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $html, 'primary=' . $this->clinic . ' html length=' . strlen( $html ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->destination . '"', $html, 'destination=' . $this->destination . ' html length=' . strlen( $html ) );
	}

	public function testDemoNoticeOmitsMarkupOnStrictLookupFailure(): void {
		$db = App::db();
		$previous = $db->is_strict();
		$suppressed = $db->wpdb()->suppress_errors( true );
		$hits = 0;
		$table = $db->table( 'cpms_license_state' );
		self::assertTrue( ( new DemoLimits( $db ) )->isDemo(), 'unsigned fixture' );
		$filter = static function ( string $sql ) use ( $table, &$hits ): string {
			if ( str_contains( $sql, 'SELECT * FROM ' . $table ) ) {
				++$hits;
				return 'SELECT cpms_demo_nonexistent_column FROM ' . $table;
			}
			return $sql;
		};
		$db->setStrict( true );
		add_filter( 'query', $filter );
		try {
			$threw = false;
			try {
				( new \ClinicCore\Infrastructure\Repository\LicenseRepository( $db ) )->state();
			} catch ( \RuntimeException $exception ) {
				$threw = true;
			}
			self::assertTrue( $threw, 'strict lookup threw=' . (int) $threw . ' hits=' . $hits );
			$markup = DemoNotice::markup();
			self::assertSame( 2, $hits, 'strict lookup hits=' . $hits );
			self::assertSame( '', $markup, 'strict markup length=' . strlen( $markup ) );
		} finally {
			remove_filter( 'query', $filter );
			$db->setStrict( $previous );
			$db->wpdb()->suppress_errors( $suppressed );
		}
		$recovered = DemoNotice::markup();
		self::assertStringContainsString( 'cpms-demo-notice', $recovered, 'strict recovery length=' . strlen( $recovered ) );
	}

	public function testShortcodeKeepsClosedOutputOnThrowingNoticeLookup(): void {
		$db = App::db();
		$previous = $db->is_strict();
		$db->setStrict( false );
		$control = DemoNotice::markup();
		self::assertSame( 1, substr_count( $control, 'cpms-demo-notice' ), 'control notices=' . substr_count( $control, 'cpms-demo-notice' ) );
		DemoNotice::reset();
		$hits = 0;
		$table = $db->table( 'cpms_license_state' );
		$filter = static function ( string $sql ) use ( $table, &$hits ): string {
			if ( str_contains( $sql, 'SELECT * FROM ' . $table ) ) {
				++$hits;
				throw new \RuntimeException( 'Injected notice lookup exception' );
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		try {
			$markup = DemoNotice::markup();
			self::assertSame( 1, $hits, 'direct soft-mode throwing filter hits=' . $hits );
			self::assertSame( '', $markup, 'soft-mode markup length=' . strlen( $markup ) );
			$html = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => 'invalid' ] );
			self::assertSame( 2, $hits, 'soft-mode throwing filter hits=' . $hits );
			self::assertStringContainsString( 'data-state="error"', $html, 'closed output length=' . strlen( $html ) );
			self::assertSame( 0, substr_count( $html, 'cpms-demo-notice' ), 'notices=' . substr_count( $html, 'cpms-demo-notice' ) );
		} finally {
			remove_filter( 'query', $filter );
			$db->setStrict( $previous );
		}
	}

	public function testSchemaBlockedShortcodeHasNoDemoNotice(): void {
		$db = App::db();
		$latest = App::migrations()->currentVersion();
		$row = $db->fetchRow( 'SELECT version, description, applied_at FROM ' . $db->table( 'cpms_schema_migrations' ) . ' WHERE version = %s', [ $latest ] );
		self::assertIsArray( $row, 'migration fixture=' . (string) $latest );
		$control = DemoNotice::markup();
		self::assertSame( 1, substr_count( $control, 'cpms-demo-notice' ), 'control notices=' . substr_count( $control, 'cpms-demo-notice' ) );
		DemoNotice::reset();
		$db->query( 'DELETE FROM ' . $db->table( 'cpms_schema_migrations' ) . ' WHERE version = %s', [ $latest ] );
		App::set_db_compatibility_probe_for_tests( static fn (): array => \ClinicCore\Infrastructure\Db\DatabaseCompatibilityGate::check( '11.9.0-MariaDB', 'mariadb.org binary distribution' ) );
		try {
			self::assertTrue( \ClinicCore\Bootstrap\RuntimeSchemaGate::is_blocked(), 'schema gate fixture' );
			$html = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => 'invalid' ] );
			self::assertStringContainsString( 'data-role="cpms-runtime-unavailable"', $html, 'neutral output length=' . strlen( $html ) );
			self::assertSame( 0, substr_count( $html, 'cpms-demo-notice' ), 'neutral notices=' . substr_count( $html, 'cpms-demo-notice' ) );
			$notice = DemoNotice::markup();
			self::assertStringContainsString( 'cpms-demo-notice', $notice, 'unconsumed notice length=' . strlen( $notice ) );
		} finally {
			$db->insert( 'cpms_schema_migrations', $row );
			App::reset_database_compatibility_state_for_tests();
		}
	}

	public function testTwoShortcodesShareOneDemoNotice(): void {
		App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_license_state' ) );
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$first = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		$second = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $first, 'first length=' . strlen( $first ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $second, 'second length=' . strlen( $second ) );
		$html = $first . $second;
		self::assertSame( 2, preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ), 'booking roots=' . preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testAdminHeaderThenShortcodeSharesOneDemoNotice(): void {
		App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_license_state' ) );
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$previous = $_GET;
		$_GET['page'] = 'cpms-patients';
		ob_start();
		try {
			\ClinicCore\Admin\CpmsAdminMenu::render_demo_notice();
			$header = (string) ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $previous;
		}
		$shortcode = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		self::assertSame( 1, substr_count( $header, 'cpms-demo-notice' ), 'header notices=' . substr_count( $header, 'cpms-demo-notice' ) );
		self::assertStringContainsString( 'data-clinic-id="' . $this->clinic . '"', $shortcode, 'shortcode length=' . strlen( $shortcode ) );
		$html = $header . $shortcode;
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'total notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testSignedShortcodesDoNotConsumeDemoNotice(): void {
		$this->activate();
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 1, $rows, 'signed rows=' . $rows );
		self::assertFalse( ( new DemoLimits( App::db() ) )->isDemo(), 'signed fixture' );
		$first = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		$second = \ClinicCore\Frontend\PublicBookingShortcode::render( [ 'clinic_id' => (string) $this->clinic ] );
		$html = $first . $second;
		self::assertSame( 0, substr_count( $html, 'cpms-demo-notice' ), 'licensed notices=' . substr_count( $html, 'cpms-demo-notice' ) );
		self::assertSame( 2, preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ), 'booking roots=' . preg_match_all( '/id="cpms-public-booking-[0-9]+"/', $html ) );
		App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_license_state' ) );
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned control rows=' . $rows );
		$notice = DemoNotice::markup();
		self::assertSame( 1, substr_count( $notice, 'cpms-demo-notice' ), 'unconsumed notices=' . substr_count( $notice, 'cpms-demo-notice' ) );
	}

	public function testResetAllowsDemoNoticeAgain(): void {
		App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_license_state' ) );
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$first = DemoNotice::markup();
		self::assertSame( 1, substr_count( $first, 'cpms-demo-notice' ), 'first notices=' . substr_count( $first, 'cpms-demo-notice' ) );
		$second = DemoNotice::markup();
		self::assertSame( '', $second, 'second length=' . strlen( $second ) );
		DemoNotice::reset();
		$again = DemoNotice::markup();
		self::assertSame( 1, substr_count( $again, 'cpms-demo-notice' ), 'reset notices=' . substr_count( $again, 'cpms-demo-notice' ) );
	}

	public function testStaffShellRendersOneDemoNotice(): void {
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$html = $this->renderAnonymousShell( 'staff' );
		self::assertStringContainsString( 'data-cpms-portal="staff"', $html, 'staff length=' . strlen( $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'staff notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testDoctorShellRendersOneDemoNotice(): void {
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$html = $this->renderAnonymousShell( 'doctor' );
		self::assertStringContainsString( 'data-cpms-portal="doctor"', $html, 'doctor length=' . strlen( $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'doctor notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testManagementShellRendersOneDemoNotice(): void {
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$html = $this->renderAnonymousShell( 'management' );
		self::assertStringContainsString( 'data-cpms-portal="management"', $html, 'management length=' . strlen( $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'management notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	public function testPatientShellRendersOneDemoNotice(): void {
		$rows = $this->countRows( 'cpms_license_state' );
		self::assertSame( 0, $rows, 'unsigned rows=' . $rows );
		$html = $this->renderAnonymousShell( 'patient' );
		self::assertStringContainsString( 'data-shell-contract="patient-v1"', $html, 'patient length=' . strlen( $html ) );
		self::assertSame( 1, substr_count( $html, 'cpms-demo-notice' ), 'patient notices=' . substr_count( $html, 'cpms-demo-notice' ) );
	}

	private function renderAnonymousShell( string $shell ): string {
		$previous_user = get_current_user_id();
		$previous_get = $_GET;
		$_GET = [];
		wp_set_current_user( 0 );
		$template = dirname( __DIR__, 2 ) . '/templates/' . $shell . '-portal-shell.php';
		self::assertFileExists( $template, 'template=' . $template );
		ob_start();
		try {
			include $template;
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
			wp_set_current_user( $previous_user );
			$_GET = $previous_get;
		}
	}

	private function portalPatientWithClinics( bool $two ): int {
		$user = $this->completePortalPatient();
		if ( $two ) {
			$row = App::patientService()->enroll_current_patient( $this->destination, $this->fields() );
			$this->exists( 'cpms_patients', (int) $row['patient_id'] );
			PatientTwoProofTestHelper::seed_patient_proof( $user, $this->destination, (int) $row['patient_id'], [ 'full_identity' => false, 'is_primary' => false ] );
		} else {
			App::db()->update( 'cpms_clinics', [ 'status' => 'suspended' ], [ 'id' => $this->destination ] );
		}
		return $user;
	}

	private function completePortalPatient(): int {
		$patient = $this->patient();
		$user = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		PatientTwoProofTestHelper::seed_patient_proof( $user, $this->clinic, $patient, [ 'seed_session_scope' => true ] );
		$this->exists( 'cpms_patients', $patient );
		self::assertFalse( App::patient_access()->registration_completion_state( $user )['incomplete'], 'registration incomplete' );
		return $user;
	}

	private function renderPatientShell( int $user ): string {
		PatientTwoProofTestHelper::acting_as( $user );
		$this->go_to( \ClinicCore\Frontend\PatientPortalShell::portal_url() );
		$template = (string) apply_filters( 'template_include', '/active-theme/page.php' );
		self::assertSame( \ClinicCore\Frontend\PatientPortalShell::template_path(), $template, 'template=' . $template );
		self::assertFileExists( $template, 'template=' . $template );
		ob_start();
		try {
			include $template;
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function restrictWindow(): void {
		App::db()->update( 'cpms_license_install', [ 'activation_window_started_at' => gmdate( 'Y-m-d H:i:s', time() - 35 * DAY_IN_SECONDS ) ], [ 'id' => 1 ] );
	}

	private function activate( int $expiry = 4102444800, ?string $domain = null ): void {
		$pair = sodium_crypto_sign_keypair();
		$public = base64_encode( sodium_crypto_sign_publickey( $pair ) );
		remove_all_filters( 'cpms_license_public_key' );
		add_filter( 'cpms_license_public_key', static fn (): string => $public );
		$payload = [ 'product' => 'cpms', 'license_id' => 'demo-regression', 'install_id' => App::licenseService()->installId(), 'issued_at' => 1, 'expires_at' => $expiry, 'revoked' => false, 'suspended' => false ];
		if ( null !== $domain ) {
			$payload['domain'] = $domain;
		}
		$json = LicenseSignature::canonicalJson( $payload );
		App::licenseService()->activateWithDocument( $json, base64_encode( sodium_crypto_sign_detached( $json, sodium_crypto_sign_secretkey( $pair ) ) ) );
		$this->exists( 'cpms_license_state', 1 );
	}

	/** @return array{first_name:string,last_name:string,mobile:string} */
	private function fields(): array {
		++$this->sequence;
		return [ 'first_name' => 'Demo', 'last_name' => 'Patient', 'mobile' => sprintf( '091299%05d', $this->sequence ) ];
	}

	private function patient( ?int $clinic = null ): int {
		$db = App::db();
		$fields = $this->fields();
		$inserted = $db->insert( 'cpms_patients', $fields + [ 'clinic_id' => $clinic ?? $this->clinic, 'mrn' => 'DEMO-' . $this->sequence, 'national_id' => PatientTwoProofTestHelper::next_valid_national_id(), 'birth_date' => '1990-01-01', 'status' => 'active', 'created_at' => $db->nowUtcSql(), 'updated_at' => $db->nowUtcSql() ] );
		self::assertTrue( (bool) $inserted, 'patient fixture SQL: ' . $db->wpdb()->last_error );
		$id = $db->wpdb_last_insert_id();
		$this->exists( 'cpms_patients', $id );
		return $id;
	}

	private function patientsTo( int $target ): void {
		while ( $this->countRows( 'cpms_patients' ) < $target ) {
			$this->patient();
		}
		self::assertSame( $target, $this->countRows( 'cpms_patients' ), 'seed patient count' );
	}

	/** @return array{id:int,date:string,time:string} */
	private function slot(): array {
		$db = App::db();
		++$this->sequence;
		$date = gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS );
		// D1: fixture slots are 20 minutes apart so consecutive demo bookings of a
		// single patient stay apart (the patient-overlap rule is not under test).
		$time = sprintf( '%02d:%02d:00', 8 + intdiv( $this->sequence, 3 ), ( $this->sequence % 3 ) * 20 );
		$db->insert( 'cpms_schedule_slots', [ 'clinic_id' => $this->clinic, 'location_id' => $this->location, 'clinician_id' => $this->clinician, 'slot_date' => $date, 'slot_time' => $time, 'duration_min' => 20, 'capacity' => 1, 'booked_count' => 0, 'held_count' => 0, 'is_open' => 1, 'generated_from' => 'manual', 'created_at' => $db->nowUtcSql(), 'updated_at' => $db->nowUtcSql() ] );
		$id = $db->wpdb_last_insert_id();
		$this->exists( 'cpms_schedule_slots', $id );
		return [ 'id' => $id, 'date' => $date, 'time' => $time ];
	}

	private function appointmentsTo( int $target, int $patient ): void {
		$db = App::db();
		while ( $this->countRows( 'cpms_appointments' ) < $target ) {
			$slot = $this->slot();
			$inserted = $db->insert( 'cpms_appointments', [ 'clinic_id' => $this->clinic, 'location_id' => $this->location, 'reference_code' => 'DEMO-' . $this->sequence, 'patient_id' => $patient, 'clinician_id' => $this->clinician, 'slot_id' => $slot['id'], 'slot_date' => $slot['date'], 'slot_time' => $slot['time'], 'duration_min' => 20, 'slot_end_time' => '23:00:00', 'status' => 'cancelled_by_staff', 'is_walkin_express' => 0, 'created_at' => $db->nowUtcSql(), 'updated_at' => $db->nowUtcSql() ] );
			self::assertTrue( (bool) $inserted, 'appointment fixture SQL: ' . $db->wpdb()->last_error );
			$this->exists( 'cpms_appointments', $db->wpdb_last_insert_id() );
		}
		self::assertSame( $target, $this->countRows( 'cpms_appointments' ), 'seed appointment count' );
	}

	/** @return array<string,mixed> */
	private function staffBook( int $patient ): array {
		wp_set_current_user( $this->staff );
		$slot = $this->slot();
		return App::bookingService()->createByStaff( $this->staff, $patient, $this->clinician, $slot['date'], $slot['time'], null, $slot['id'] );
	}

	/** @return array<string,mixed> */
	private function confirmBooking( int $user, int $patient ): array {
		$db = App::db();
		$slot = $this->slot();
		$db->update( 'cpms_schedule_slots', [ 'held_count' => 1 ], [ 'id' => $slot['id'] ] );
		$token = wp_generate_uuid4();
		$mobile = (string) $db->fetchValue( 'SELECT mobile FROM ' . $db->table( 'cpms_patients' ) . ' WHERE id = %d', [ $patient ] );
		$db->insert( 'cpms_slot_holds', [ 'clinic_id' => $this->clinic, 'slot_id' => $slot['id'], 'patient_id' => $patient, 'holder_wp_user_id' => $user, 'holder_mobile' => $mobile, 'token' => $token, 'status' => 'active', 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 600 ), 'created_at' => $db->nowUtcSql() ] );
		$this->exists( 'cpms_slot_holds', $db->wpdb_last_insert_id() );
		return App::bookingService()->confirm( $token, $user, null, wp_generate_uuid4() );
	}

	/** @return array<string,mixed> */
	private function registerPatient(): array {
		$fields = $this->fields();
		$user = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
		wp_set_current_user( $user );
		( new PatientLoginRepository( App::db() ) )->insert_pending_account( $user, $fields['mobile'] );
		$token = \WP_Session_Tokens::get_instance( $user )->create( time() + 3600 );
		App::patient_session_scope()->set_in_process_session_token( $user, $token );
		self::assertTrue( ( new PatientSessionProofStore() )->record_registration_mobile_proof( $user, $this->clinic, $fields['mobile'], null, $token ) );
		return App::patient_registration_service()->register( $user, $this->clinic, $fields['mobile'], 'Demo', 'Registration', PatientTwoProofTestHelper::next_valid_national_id(), '1990-01-01', '127.0.0.1', null, $token );
	}

	private function exists( string $table, int $id ): void {
		self::assertGreaterThan( 0, $id, 'fixture id for ' . $table );
		self::assertSame( $id, (int) App::db()->fetchValue( 'SELECT id FROM ' . App::db()->table( $table ) . ' WHERE id = %d', [ $id ] ), 'fixture existence ' . $table . ':' . $id );
	}

	private function countRows( string $table ): int {
		return (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( $table ) );
	}

	/** @return array<string,array<int,int>> */
	private function rowIds(): array {
		$result = [];
		foreach ( [ 'cpms_patients', 'cpms_appointments' ] as $table ) {
			$result[$table] = array_map( static fn ( array $row ): int => (int) $row['id'], App::db()->fetchAll( 'SELECT id FROM ' . App::db()->table( $table ) . ' ORDER BY id' ) );
		}
		return $result;
	}

	private function refused( callable $operation, string $table, int $fixture, int $status = 403, string $code = 'CLINIC_DEMO_CAP_REACHED' ): void {
		$this->exists( $table, $fixture );
		$before = $this->countRows( $table );
		try {
			$operation();
			self::fail( 'status=200 code=success count=' . $this->countRows( $table ) );
		} catch ( BookingException $exception ) {
			$detail = 'status=' . $exception->httpStatus . ' code=' . $exception->errorCode . ' count=' . $this->countRows( $table );
			self::assertSame( $status, $exception->httpStatus, $detail );
			self::assertSame( $code, $exception->errorCode, $detail );
			if ( 'CLINIC_DEMO_CAP_REACHED' === $code ) {
				self::assertSame( self::MESSAGE, $exception->getMessage(), $detail );
			}
			$this->exists( $table, $fixture );
			self::assertSame( $before, $this->countRows( $table ), $detail );
		}
	}
}
