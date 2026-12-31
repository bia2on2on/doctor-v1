<?php

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\BuildingMonth;
use ClinicCore\Admin\BuildingPracticeActions;
use ClinicCore\Application\Finance\BuildingFinanceConsentService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Application\Uninstall\DeleteTargets;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * CPMS-20261224-167 — building-manager finance reads ride on per-doctor
 * consent. Fixture: one medical-building organization with one practice
 * clinic, two doctors with payments, one clinic manager, plus building
 * managers for the home organization and a foreign organization.
 */
final class BuildingFinanceConsent167Test extends WP_UnitTestCase {

	private const REST_NS = 'clinic/v1';
	private const MONTH   = '1405/09';

	private BuildingFinanceConsentService $consent;

	protected function setUp(): void {
		parent::setUp();
		wp_set_current_user( 0 );
		ScopeContext::clear();
		App::resetScope();
		SystemClinicResolver::flush();
		App::migrations()->migrate();
		$this->consent = new BuildingFinanceConsentService();
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		ScopeContext::clear();
		App::resetScope();
		SystemClinicResolver::flush();
		parent::tearDown();
	}

	/**
	 * @return array{org:int,clinic:int,location:int,doctor_a:int,doctor_b:int,clinician_a:int,clinician_b:int,patient:int,invoice_a:int,invoice_b:int,manager:int,building_manager:int,foreign_manager:int}
	 */
	private function fixture(): array {
		global $wpdb;
		$now     = App::db()->nowUtcSql();
		$org     = $this->insertOrg( 'Consent building' );
		$clinic  = $this->insertClinic( $org );
		$loc     = $this->insertLocation( $clinic );
		$doctor_a = $this->makeUser( 'bfc_doctor_a', RolesAndCapabilities::ROLE_DOCTOR );
		$doctor_b = $this->makeUser( 'bfc_doctor_b', RolesAndCapabilities::ROLE_DOCTOR );
		cpms_test_seed_membership( $doctor_a, $clinic, RolesAndCapabilities::ROLE_DOCTOR );
		cpms_test_seed_membership( $doctor_b, $clinic, RolesAndCapabilities::ROLE_DOCTOR );
		$clinician_a = $this->insertClinician( $clinic, $doctor_a, 'Doctor A' );
		$clinician_b = $this->insertClinician( $clinic, $doctor_b, 'Doctor B' );
		$manager     = $this->makeUser( 'bfc_clinic_manager', RolesAndCapabilities::ROLE_MANAGER );
		cpms_test_seed_membership( $manager, $clinic, RolesAndCapabilities::ROLE_MANAGER );
		$building_manager = $this->makeUser( 'bfc_building_manager', 'subscriber' );
		self::assertNotFalse(
			$wpdb->insert(
				$wpdb->prefix . 'cpms_organization_memberships',
				array(
					'organization_id'       => $org,
					'wp_user_id'            => $building_manager,
					'role_key'              => 'organization_manager',
					'status'                => 'active',
					'created_by_wp_user_id' => $building_manager,
					'created_at'            => $now,
					'updated_at'            => $now,
				)
			),
			'building manager membership insert'
		);
		$foreign_org     = $this->insertOrg( 'Foreign building' );
		$foreign_manager = $this->makeUser( 'bfc_foreign_manager', 'subscriber' );
		self::assertNotFalse(
			$wpdb->insert(
				$wpdb->prefix . 'cpms_organization_memberships',
				array(
					'organization_id'       => $foreign_org,
					'wp_user_id'            => $foreign_manager,
					'role_key'              => 'organization_manager',
					'status'                => 'active',
					'created_by_wp_user_id' => $foreign_manager,
					'created_at'            => $now,
					'updated_at'            => $now,
				)
			),
			'foreign manager membership insert'
		);
		wp_set_current_user( $building_manager );
		App::facility_setup_service()->start( $building_manager, $org, 'other', 'medical_building', 'ساختمان' );
		self::assertTrue( App::facility_setup_service()->is_medical_building( $org ), 'fixture org resolves as medical building' );

		$patient = $this->insertPatient( $clinic );
		list( $start ) = BuildingMonth::period( self::MONTH );
		$visit_a    = $this->insertVisit( $clinic, $loc, $patient, $clinician_a, $start );
		$visit_b    = $this->insertVisit( $clinic, $loc, $patient, $clinician_b, $start );
		$invoice_a  = $this->insertInvoice( $clinic, $loc, $patient, $visit_a, $manager, '700.00', '500.00' );
		$invoice_b  = $this->insertInvoice( $clinic, $loc, $patient, $visit_b, $manager, '300.00', '200.00' );
		$this->insertPayment( $clinic, $patient, $invoice_a, $manager, '700.00', $start );
		$this->insertPayment( $clinic, $patient, $invoice_b, $manager, '300.00', $start );

		// Clinic-manager grant for the legacy totals gate (kept alongside consent).
		wp_set_current_user( $manager );
		BuildingPracticeActions::execute( $org, $clinic, 'grant', wp_create_nonce( "cpms_b1_grant_{$org}_{$clinic}" ), array() );

		return array(
			'org'              => $org,
			'clinic'           => $clinic,
			'location'         => $loc,
			'doctor_a'         => $doctor_a,
			'doctor_b'         => $doctor_b,
			'clinician_a'      => $clinician_a,
			'clinician_b'      => $clinician_b,
			'patient'          => $patient,
			'invoice_a'        => $invoice_a,
			'invoice_b'        => $invoice_b,
			'manager'          => $manager,
			'building_manager' => $building_manager,
			'foreign_manager'  => $foreign_manager,
		);
	}

	private function totals_net( array $f, int $actor ): string {
		wp_set_current_user( $actor );
		$result = BuildingPracticeActions::execute(
			$f['org'],
			$f['clinic'],
			'totals',
			wp_create_nonce( "cpms_b1_totals_{$f['org']}_{$f['clinic']}" ),
			array( 'month' => self::MONTH )
		);
		return (string) $result['net'];
	}

	public function testTotalsExcludeDoctorsWithoutConsent(): void {
		$f = $this->fixture();
		$net = $this->totals_net( $f, $f['building_manager'] );
		self::assertSame( 0.0, (float) $net, 'no consent anywhere: total sums zero, doctors excluded');
		$hidden = $this->consent->hidden_doctor_names( $f['clinic'], $f['org'] );
		self::assertSame( array( 'Doctor A', 'Doctor B' ), $hidden );
		$note = BuildingFinanceConsentService::missing_data_note( $hidden );
		self::assertStringContainsString( 'Doctor A', $note );
		self::assertStringContainsString( 'Doctor B', $note );
	}

	public function testDoctorConsentIncludesOnlyThatDoctorAndAuditLands(): void {
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		$net = $this->totals_net( $f, $f['building_manager'] );
		self::assertSame( 700.0, (float) $net, 'consented doctor A payment included, doctor B excluded' );
		list( $start, $end ) = BuildingMonth::period( self::MONTH );
		$overview = $this->consent->overview( $f['building_manager'], $f['org'], $f['clinic'], $start, $end );
		self::assertCount( 1, $overview['doctors'] );
		self::assertSame( $f['clinician_a'], (int) $overview['doctors'][0]['clinician_id'] );
		self::assertSame( 500.0, (float) $overview['doctors'][0]['debt'], 'open balance of the consented doctor' );
		self::assertSame( array( 'Doctor B' ), $overview['hidden_doctors'] );
		$audit = (int) App::db()->fetchValue(
			'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE clinic_id=%d AND action=%s',
			array( $f['clinic'], 'BUILDING_FINANCE_CONSENT_GRANTED' )
		);
		self::assertSame( 1, $audit, 'grant writes one audit row' );
	}

	public function test_suspended_membership_is_not_an_eligible_consent(): void {
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		$member = App::membership_service()->active_membership_for( $f['clinic'], $f['doctor_a'] );
		App::membership_service()->suspend_membership( (int) $member['id'] );
		self::assertNotContains( $f['clinician_a'], $this->consent->consented_clinician_ids( $f['clinic'], $f['org'] ) );
	}

	public function test_previous_role_meta_does_not_override_active_clinic_consent(): void {
		$f = $this->fixture();
		update_user_meta( $f['doctor_a'], 'cpms_previous_role', RolesAndCapabilities::ROLE_SECRETARY );
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		self::assertContains( $f['clinician_a'], $this->consent->consented_clinician_ids( $f['clinic'], $f['org'] ) );
	}

	public function test_consent_requires_membership_in_the_target_clinic_not_another_clinic(): void {
		global $wpdb;
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_b'], $f['clinician_b'], true );
		self::assertSame( 1, $wpdb->delete(
			$wpdb->prefix . 'cpms_clinic_memberships',
			array( 'clinic_id' => $f['clinic'], 'wp_user_id' => $f['doctor_b'] )
		) );
		$other_clinic = $this->insertClinic( $f['org'] );
		cpms_test_seed_membership( $f['doctor_b'], $other_clinic, RolesAndCapabilities::ROLE_DOCTOR );

		self::assertSame( array(), $this->consent->consented_clinician_ids( $f['clinic'], $f['org'] ) );
		self::assertSame( array( 'Doctor A' ), $this->consent->hidden_doctor_names( $f['clinic'], $f['org'] ) );
	}

	public function test_consent_write_requires_an_active_target_membership(): void {
		$f = $this->fixture();
		$member = App::membership_service()->active_membership_for( $f['clinic'], $f['doctor_a'] );
		App::membership_service()->suspend_membership( (int) $member['id'] );
		try {
			$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
			self::fail( 'A suspended target membership must not grant consent' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'CLINIC_SCOPE_UNAVAILABLE', $error->errorCode ?? '' );
		}
		self::assertNull( App::db()->fetchRow(
			'SELECT clinician_id FROM ' . App::db()->table( 'cpms_building_finance_consents' ) . ' WHERE clinician_id=%d',
			array( $f['clinician_a'] )
		) );
	}

	public function test_suspended_membership_is_not_listed_as_hidden_doctor(): void {
		$f = $this->fixture();
		$member = App::membership_service()->active_membership_for( $f['clinic'], $f['doctor_a'] );
		App::membership_service()->suspend_membership( (int) $member['id'] );
		self::assertSame( array( 'Doctor B' ), $this->consent->hidden_doctor_names( $f['clinic'], $f['org'] ) );
	}

	public function testDeactivationAfterConsentRefusesBuildingTotalsAndOverview(): void {
		global $wpdb;
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		self::assertSame( 700.0, (float) $this->totals_net( $f, $f['building_manager'] ) );
		self::assertContains( $f['clinician_a'], $this->consent->consented_clinician_ids( $f['clinic'], $f['org'] ) );

		self::assertSame( 1, $wpdb->update(
			$wpdb->prefix . 'cpms_clinicians',
			array( 'is_active' => 0 ),
			array( 'id' => $f['clinician_a'] )
		) );
		$consent_row = App::db()->fetchRow(
			'SELECT revoked_at FROM ' . App::db()->table( 'cpms_building_finance_consents' ) . ' WHERE clinician_id=%d',
			array( $f['clinician_a'] )
		);
		self::assertNotNull( $consent_row, 'deactivation retains the consent row' );
		self::assertNull( $consent_row['revoked_at'], 'deactivation does not revoke consent' );
		self::assertNotContains( $f['clinician_a'], $this->consent->consented_clinician_ids( $f['clinic'], $f['org'] ) );
		self::assertSame( 0.0, (float) $this->totals_net( $f, $f['building_manager'] ), 'inactive clinician payments leave building totals' );

		list( $start, $end ) = BuildingMonth::period( self::MONTH );
		$overview = $this->consent->overview( $f['building_manager'], $f['org'], $f['clinic'], $start, $end );
		self::assertSame( array(), $overview['doctors'], 'inactive clinician finance rows leave the overview' );
		self::assertSame( 0.0, (float) $overview['net'] );
		self::assertSame( array( 'Doctor B' ), $overview['hidden_doctors'] );
	}

	public function testRevokeExcludesDoctorAgain(): void {
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		self::assertSame( 700.0, (float) $this->totals_net( $f, $f['building_manager'] ) );
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], false );
		self::assertSame( 0.0, (float) $this->totals_net( $f, $f['building_manager'] ), 'revoked consent drops the doctor from totals' );
		$audit = (int) App::db()->fetchValue(
			'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE clinic_id=%d AND action=%s',
			array( $f['clinic'], 'BUILDING_FINANCE_CONSENT_REVOKED' )
		);
		self::assertSame( 1, $audit );
	}

	public function testOnlyTheDoctorCanFlipTheSwitch(): void {
		$f = $this->fixture();
		foreach ( array( $f['building_manager'], $f['manager'], $f['doctor_b'] ) as $actor ) {
			try {
				$this->consent->set_for_clinician( $actor, $f['clinician_a'], true );
				self::fail( 'a non-owner actor flipped consent for doctor A' );
			} catch ( RuntimeException $e ) {
				self::assertStringContainsString( 'only the doctor', $e->getMessage() );
			}
		}
		// REST surface: doctor B asks to flip doctor A through the panel route.
		wp_set_current_user( $f['doctor_b'] );
		$denied = $this->dispatch(
			'POST',
			'/' . self::REST_NS . '/doctor/building-finance-consent',
			array( 'clinician_id' => $f['clinician_a'], 'enabled' => true )
		);
		self::assertSame( 403, $denied->get_status(), 'panel route refuses a foreign clinician id — ' . $this->errorCode( $denied ) );
		// Owner route: doctor A flips the own switch on, off, on through REST.
		wp_set_current_user( $f['doctor_a'] );
		$on = $this->dispatch(
			'POST',
			'/' . self::REST_NS . '/doctor/building-finance-consent',
			array( 'clinician_id' => $f['clinician_a'], 'enabled' => true )
		);
		self::assertSame( 200, $on->get_status(), 'doctor own switch on — ' . $this->errorCode( $on ) );
		self::assertSame( 700.0, (float) $this->totals_net( $f, $f['building_manager'] ) );
	}

	public function testForeignBuildingManagerReadsNothing(): void {
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		try {
			$this->totals_net( $f, $f['foreign_manager'] );
			self::fail( 'foreign building manager read the home building totals' );
		} catch ( RuntimeException $e ) {
			self::assertTrue( true );
		}
		list( $start, $end ) = BuildingMonth::period( self::MONTH );
		try {
			$this->consent->overview( $f['foreign_manager'], $f['org'], $f['clinic'], $start, $end );
			self::fail( 'foreign building manager read the overview' );
		} catch ( RuntimeException $e ) {
			self::assertTrue( true );
		}
	}

	public function testConsentUsesTrustedClinicAndReturnsSavedScope(): void {
		$f     = $this->fixture();
		$other = $this->insertClinic( $f['org'] );
		cpms_test_seed_membership( $f['doctor_a'], $other, RolesAndCapabilities::ROLE_DOCTOR );
		wp_set_current_user( $f['doctor_a'] );

		$on = $this->dispatch(
			'POST',
			'/' . self::REST_NS . '/doctor/building-finance-consent',
			array( 'clinician_id' => $f['clinician_a'], 'clinic_id' => $f['clinic'], 'enabled' => true )
		);
		self::assertSame( 200, $on->get_status(), 'explicit own Clinic consent succeeds — ' . $this->errorCode( $on ) );
		$data = $on->get_data()['data'] ?? array();
		self::assertSame( $f['clinician_a'], (int) ( $data['clinician_id'] ?? 0 ) );
		self::assertSame( $f['clinic'], (int) ( $data['clinic_id'] ?? 0 ) );
		self::assertSame( $f['org'], (int) ( $data['organization_id'] ?? 0 ) );
		self::assertTrue( (bool) ( $data['enabled'] ?? false ) );

		$denied = $this->dispatch(
			'POST',
			'/' . self::REST_NS . '/doctor/building-finance-consent',
			array( 'clinician_id' => $f['clinician_a'], 'clinic_id' => $other, 'enabled' => true )
		);
		self::assertSame( 403, $denied->get_status(), 'different Clinic is refused — ' . $this->errorCode( $denied ) );
		$row = App::db()->fetchRow(
			'SELECT clinic_id,organization_id,revoked_at FROM ' . App::db()->table( 'cpms_building_finance_consents' ) . ' WHERE clinician_id=%d',
			array( $f['clinician_a'] )
		);
		self::assertNotNull( $row );
		self::assertSame( $f['clinic'], (int) $row['clinic_id'] );
		self::assertSame( $f['org'], (int) $row['organization_id'] );
		self::assertNull( $row['revoked_at'] );
	}

	public function testBuildingManagerRequiresOrganizationManagerRole(): void {
		global $wpdb;
		$f = $this->fixture();
		self::assertTrue( $this->consent->is_building_manager( $f['building_manager'], $f['org'] ) );

		$now = App::db()->nowUtcSql();
		self::assertNotFalse(
			$wpdb->insert(
				$wpdb->prefix . 'cpms_organization_memberships',
				array(
					'organization_id'       => $f['org'],
					'wp_user_id'            => $f['manager'],
					'role_key'              => 'organization_staff',
					'status'                => 'active',
					'created_by_wp_user_id' => $f['manager'],
					'created_at'            => $now,
					'updated_at'            => $now,
				)
			),
			'organization staff membership insert'
		);
		self::assertFalse( $this->consent->is_building_manager( $f['manager'], $f['org'] ) );
		self::assertTrue( $this->consent->is_building_manager( $f['building_manager'], $f['org'] ) );
	}

	public function testClinicFinanceRestStaysClosedToBuildingManager(): void {
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		wp_set_current_user( $f['building_manager'] );
		$response = $this->dispatch(
			'GET',
			'/' . self::REST_NS . '/staff/portal/finance/awaiting-payment',
			array(),
			array(
				'X-CPMS-Clinic-Id'   => (string) $f['clinic'],
				'X-CPMS-Location-Id' => (string) $f['location'],
			)
		);
		self::assertNotSame( 200, $response->get_status(), 'clinic board stays closed to the building manager even with consent on — ' . $this->errorCode( $response ) );
		$auth = App::authorization_service();
		self::assertFalse( $auth->can( $f['building_manager'], $f['clinic'], RolesAndCapabilities::PAYMENT_CORRECT ), 'building manager holds no correct rights' );
		self::assertFalse( $auth->can( $f['building_manager'], $f['clinic'], RolesAndCapabilities::PAYMENT_VOID ), 'building manager holds no void rights' );
		self::assertFalse( $auth->can( $f['building_manager'], $f['clinic'], RolesAndCapabilities::INVOICE_CREATE ), 'building manager holds no issue rights' );
	}

	public function testManagerWhoPractisesKeepsOwnClinicAccess(): void {
		$f       = $this->fixture();
		$practising = $this->makeUser( 'bfc_practising_manager', RolesAndCapabilities::ROLE_MANAGER );
		cpms_test_seed_membership( $practising, $f['clinic'], RolesAndCapabilities::ROLE_MANAGER );
		$this->insertClinician( $f['clinic'], $practising, 'Practising Manager' );
		$auth = App::authorization_service();
		self::assertTrue( $auth->can( $practising, $f['clinic'], RolesAndCapabilities::FINANCE_READ ), 'practising manager preset keeps clinic finance read, consent switch untouched' );
		self::assertTrue( $auth->can( $practising, $f['clinic'], RolesAndCapabilities::INVOICE_READ ) );
	}

	public function testConsentStorageShipsInBackupAndUninstallLists(): void {
		$this->fixture();
		global $wpdb;
		$found = $wpdb->get_var( "SHOW TABLES LIKE '" . esc_sql( $wpdb->prefix . 'cpms_building_finance_consents' ) . "'" );
		self::assertSame( $wpdb->prefix . 'cpms_building_finance_consents', $found, 'migration 0040 creates the consent table inside the backup dump set (SHOW TABLES driven)' );
		self::assertContains( 'cpms_building_finance_consents', DeleteTargets::KNOWN_TABLE_SUFFIXES, 'uninstall purge list carries the consent table' );
	}

	// ------------------------------------------------------------------
	// Fixture inserts (shapes copied from Phase12 board fixtures).
	// ------------------------------------------------------------------

	private function makeUser( string $login, string $role ): int {
		$id = (int) wp_create_user( $login . '_' . bin2hex( random_bytes( 3 ) ), 'test-password-123', $login . '@test.local' );
		self::assertGreaterThan( 0, $id );
		get_userdata( $id )->set_role( $role );
		return $id;
	}

	private function insertOrg( string $name ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_organizations', array( 'name' => $name, 'slug' => 'org-' . bin2hex( random_bytes( 3 ) ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertClinic( int $org_id ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_clinics', array( 'organization_id' => $org_id, 'name' => 'Consent Practice', 'slug' => 'clinic-' . bin2hex( random_bytes( 3 ) ), 'timezone' => 'Asia/Tehran', 'created_at' => $now, 'updated_at' => $now ) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertLocation( int $clinic_id ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_locations', array( 'clinic_id' => $clinic_id, 'name' => 'Main', 'slug' => 'loc-' . bin2hex( random_bytes( 3 ) ), 'timezone' => 'Asia/Tehran', 'is_primary' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertPatient( int $clinic_id ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_patients', array( 'clinic_id' => $clinic_id, 'mrn' => 'M-' . bin2hex( random_bytes( 5 ) ), 'first_name' => 'Consent', 'last_name' => 'Patient', 'mobile' => '09' . random_int( 1000000000, 9999999999 ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertClinician( int $clinic_id, int $wp_user_id, string $name ): int {
		global $wpdb;
		// Transactional service writes COMMIT inside this file tests, so rows
		// from earlier tests can survive with wp_user ids the factory reuses;
		// clear a stale link for this user first (u_clinician_user is 1:1).
		if ( $wp_user_id > 0 ) {
			$stale = "SELECT id FROM {$wpdb->prefix}cpms_clinicians WHERE wp_user_id=" . (int) $wp_user_id;
			$wpdb->query( "DELETE FROM {$wpdb->prefix}cpms_building_finance_consents WHERE clinician_id IN ({$stale})" );
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );
			$wpdb->delete( $wpdb->prefix . 'cpms_clinicians', array( 'wp_user_id' => $wp_user_id ) );
			$wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );
			$wpdb->last_error = '';
			$wpdb->last_query = '';
		}
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_clinicians', array( 'clinic_id' => $clinic_id, 'wp_user_id' => $wp_user_id, 'full_name' => $name, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertVisit( int $clinic_id, int $location_id, int $patient_id, int $clinician_id, string $day ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_visits', array(
			'clinic_id' => $clinic_id, 'location_id' => $location_id, 'clinician_id' => $clinician_id,
			'patient_id' => $patient_id, 'appointment_id' => null, 'source' => 'walk_in', 'status' => 'paid',
			'visit_date' => substr( $day, 0, 10 ), 'check_in_at' => $day, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
		) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertInvoice( int $clinic_id, int $location_id, int $patient_id, int $visit_id, int $actor_id, string $paid, string $balance ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_invoices', array(
			'clinic_id' => $clinic_id, 'location_id' => $location_id, 'invoice_number' => 'INV-' . bin2hex( random_bytes( 4 ) ),
			'patient_id' => $patient_id, 'visit_id' => $visit_id, 'status' => 'partial', 'subtotal' => $paid, 'total' => $paid,
			'currency' => 'IRR', 'paid_amount' => $paid, 'balance' => $balance,
			'issued_by_wp_user_id' => $actor_id, 'created_at' => $now, 'updated_at' => $now,
		) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertPayment( int $clinic_id, int $patient_id, int $invoice_id, int $actor_id, string $amount, string $paid_at ): void {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_payments', array(
			'clinic_id' => $clinic_id, 'payment_number' => 'PAY-' . bin2hex( random_bytes( 4 ) ),
			'invoice_id' => $invoice_id, 'patient_id' => $patient_id, 'amount' => $amount, 'method' => 'cash',
			'idempotency_key' => 'idem-' . bin2hex( random_bytes( 6 ) ), 'status' => 'captured', 'refunded_amount' => '0.00',
			'paid_at' => $paid_at, 'received_by_wp_user_id' => $actor_id, 'created_at' => $now,
		) ) );
	}

	private function dispatch( string $method, string $route, array $params = array(), array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function errorCode( WP_REST_Response $response ): string {
		$data = $response->get_data();
		return is_array( $data ) ? (string) ( $data['code'] ?? $data['data']['code'] ?? '' ) : '';
	}
}
