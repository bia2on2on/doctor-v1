<?php

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Finance\BuildingFinanceConsentService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * CPMS-20261224-168 — dual-role bypass probe: the same person holds the
 * building-manager organization membership AND a clinic manager membership
 * in one practice of that medical building. Owner rule: such a person reads
 * a doctor finance data only with that doctor consent, and stays read only
 * even then; own-doctor data stays reachable; a practice manager without
 * the building-manager seat keeps the 165 behavior.
 *
 * Fixture: medical-building org + practice clinic + two doctors with
 * today-dated awaiting-payment visits and captured payments, one dual-role
 * user, one plain practice manager.
 */
final class BuildingManagerDualRole168Test extends WP_UnitTestCase {

	private const BOARD   = '/clinic/v1/staff/portal/finance/awaiting-payment';
	private const RECON   = '/clinic/v1/staff/portal/finance/reconciliation';
	private const PAY_VOID = '/clinic/v1/payments/%d/void';
	private const PAY_CORRECT = '/clinic/v1/payments/%d/correct';
	private const INVOICE_READ = '/clinic/v1/invoices/%d';
	private const INVOICE_RECEIPT = '/clinic/v1/invoices/%d/receipt';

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
	 * @return array{org:int,clinic:int,location:int,doctor_a:int,doctor_b:int,clinician_a:int,clinician_b:int,dual:int,manager:int,visit_a:int,visit_b:int,invoice_a:int,invoice_b:int,payment_a:int,payment_b:int}
	 */
	private function fixture(): array {
		global $wpdb;
		$now      = App::db()->nowUtcSql();
		$org      = $this->insertOrg( 'Dual-role building' );
		$clinic   = $this->insertClinic( $org );
		$loc      = $this->insertLocation( $clinic );
		$today    = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Tehran' ) ) )->format( 'Y-m-d' );
		$doctor_a = $this->makeUser( 'bdr_doctor_a', RolesAndCapabilities::ROLE_DOCTOR );
		$doctor_b = $this->makeUser( 'bdr_doctor_b', RolesAndCapabilities::ROLE_DOCTOR );
		cpms_test_seed_membership( $doctor_a, $clinic, RolesAndCapabilities::ROLE_DOCTOR );
		cpms_test_seed_membership( $doctor_b, $clinic, RolesAndCapabilities::ROLE_DOCTOR );
		$clinician_a = $this->insertClinician( $clinic, $doctor_a, 'Doctor A' );
		$clinician_b = $this->insertClinician( $clinic, $doctor_b, 'Doctor B' );
		$manager     = $this->makeUser( 'bdr_plain_manager', RolesAndCapabilities::ROLE_MANAGER );
		cpms_test_seed_membership( $manager, $clinic, RolesAndCapabilities::ROLE_MANAGER );
		$dual = $this->makeUser( 'bdr_dual_manager', 'subscriber' );
		self::assertNotFalse(
			$wpdb->insert(
				$wpdb->prefix . 'cpms_organization_memberships',
				array(
					'organization_id'       => $org,
					'wp_user_id'            => $dual,
					'role_key'              => 'organization_manager',
					'status'                => 'active',
					'created_by_wp_user_id' => $dual,
					'created_at'            => $now,
					'updated_at'            => $now,
				)
			),
			'dual-role organization membership insert'
		);
		cpms_test_seed_membership( $dual, $clinic, RolesAndCapabilities::ROLE_MANAGER );
		wp_set_current_user( $dual );
		App::facility_setup_service()->start( $dual, $org, 'other', 'medical_building', 'ساختمان' );
		self::assertTrue( App::facility_setup_service()->is_medical_building( $org ), 'fixture org resolves as medical building' );

		$patient  = $this->insertPatient( $clinic );
		$visit_a  = $this->insertVisit( $clinic, $loc, $patient, $clinician_a, $today, $now, 'awaiting_payment' );
		$visit_b  = $this->insertVisit( $clinic, $loc, $patient, $clinician_b, $today, $now, 'awaiting_payment' );
		$invoice_a = $this->insertInvoice( $clinic, $loc, $patient, $visit_a, $manager, '700.00', '100.00', '600.00', 'partial' );
		$invoice_b = $this->insertInvoice( $clinic, $loc, $patient, $visit_b, $manager, '300.00', '50.00', '250.00', 'partial' );
		$payment_a = $this->insertPayment( $clinic, $patient, $invoice_a, $manager, '100.00', $now );
		$payment_b = $this->insertPayment( $clinic, $patient, $invoice_b, $manager, '50.00', $now );

		return array(
			'org'         => $org,
			'clinic'      => $clinic,
			'location'    => $loc,
			'doctor_a'    => $doctor_a,
			'doctor_b'    => $doctor_b,
			'clinician_a' => $clinician_a,
			'clinician_b' => $clinician_b,
			'dual'        => $dual,
			'manager'     => $manager,
			'visit_a'     => $visit_a,
			'visit_b'     => $visit_b,
			'invoice_a'   => $invoice_a,
			'invoice_b'   => $invoice_b,
			'payment_a'   => $payment_a,
			'payment_b'   => $payment_b,
		);
	}

	public function testDualRoleBoardReadRespectsConsent(): void {
		$f = $this->fixture();

		// Premise: the plain practice manager sees both doctors on the board.
		wp_set_current_user( $f['manager'] );
		$plain = $this->dispatch( 'GET', self::BOARD, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $plain->get_status(), 'plain manager board must load — ' . $this->errorCode( $plain ) );
		$names = $this->boardClinicianNames( $plain );
		self::assertContains( 'Doctor A', $names, 'premise: plain manager sees Doctor A' );
		self::assertContains( 'Doctor B', $names, 'premise: plain manager sees Doctor B' );

		// Dual-role user without consent: no doctor finance rows ride along.
		wp_set_current_user( $f['dual'] );
		$closed = $this->dispatch( 'GET', self::BOARD, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $closed->get_status(), 'dual-role board must load — ' . $this->errorCode( $closed ) );
		self::assertSame( array(), $this->boardClinicianNames( $closed ), 'without consent the dual-role manager sees no doctor finance rows' );

		// Consent from Doctor A opens Doctor A rows only.
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		wp_set_current_user( $f['dual'] );
		$opened = $this->dispatch( 'GET', self::BOARD, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $opened->get_status(), 'dual-role board must load after consent — ' . $this->errorCode( $opened ) );
		$names = $this->boardClinicianNames( $opened );
		self::assertContains( 'Doctor A', $names, 'consenting doctor rows are readable' );
		self::assertNotContains( 'Doctor B', $names, 'non-consenting doctor rows stay hidden' );
	}

	public function testDualRoleVoidDeniedEvenWithConsent(): void {
		$f = $this->fixture();

		// Premise: the manager preset carries PAYMENT_CORRECT; PAYMENT_VOID
		// reaches the dual-role user through an explicit clinic delegation
		// grant on the membership (the delegation path of the authorization
		// policy). The plain manager holds the same grant for the control leg.
		$memberships = new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() );
		$dual_membership = App::membership_service()->membership_for( $f['clinic'], $f['dual'] );
		self::assertNotNull( $dual_membership );
		$memberships->set_capability( (int) $dual_membership['id'], RolesAndCapabilities::PAYMENT_VOID, 'grant' );
		$plain_membership = App::membership_service()->membership_for( $f['clinic'], $f['manager'] );
		self::assertNotNull( $plain_membership );
		$memberships->set_capability( (int) $plain_membership['id'], RolesAndCapabilities::PAYMENT_VOID, 'grant' );
		self::assertTrue(
			App::authorization_service()->can( $f['dual'], $f['clinic'], RolesAndCapabilities::PAYMENT_VOID ),
			'premise: dual-role user holds PAYMENT_VOID through the explicit delegation grant'
		);

		wp_set_current_user( $f['dual'] );
		$denied = $this->dispatch(
			'POST',
			sprintf( self::PAY_VOID, $f['payment_a'] ),
			array(),
			$this->scopeHeaders( $f ),
			array( 'reason' => 'dual-role probe' )
		);
		// Without consent the read gate inside the ownership check answers
		// first with the 404 parity shape; either way the void is denied.
		self::assertSame( 404, $denied->get_status(), 'dual-role void without consent must be denied — got ' . $denied->get_status() . ' ' . $this->errorCode( $denied ) );
		self::assertSame( 'captured', $this->paymentStatus( $f['payment_a'] ), 'denied void must not mutate the payment' );

		// Consent lifts the read gate only; the write gate stays shut.
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		wp_set_current_user( $f['dual'] );
		$still_denied = $this->dispatch(
			'POST',
			sprintf( self::PAY_VOID, $f['payment_a'] ),
			array(),
			$this->scopeHeaders( $f ),
			array( 'reason' => 'dual-role probe with consent' )
		);
		self::assertSame( 403, $still_denied->get_status(), 'dual-role void stays denied with consent (read only) — got ' . $still_denied->get_status() . ' ' . $this->errorCode( $still_denied ) );
		self::assertSame( 'captured', $this->paymentStatus( $f['payment_a'] ), 'denied void must not mutate the payment even with consent' );

		// Premise counterpart: the plain practice manager voids Doctor B payment.
		wp_set_current_user( $f['manager'] );
		$allowed = $this->dispatch(
			'POST',
			sprintf( self::PAY_VOID, $f['payment_b'] ),
			array(),
			$this->scopeHeaders( $f ),
			array( 'reason' => 'plain manager probe' )
		);
		self::assertSame( 200, $allowed->get_status(), 'plain practice manager void stays allowed — ' . $this->errorCode( $allowed ) );
		self::assertSame( 'voided', $this->paymentStatus( $f['payment_b'] ), 'plain manager void lands' );
	}

	public function testDualRoleCorrectDeniedEvenWithConsent(): void {
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );

		self::assertTrue(
			App::authorization_service()->can( $f['dual'], $f['clinic'], RolesAndCapabilities::PAYMENT_CORRECT ),
			'premise: dual-role user holds PAYMENT_CORRECT through the clinic manager seat'
		);

		wp_set_current_user( $f['dual'] );
		$denied = $this->dispatch(
			'POST',
			sprintf( self::PAY_CORRECT, $f['payment_a'] ),
			array(),
			$this->scopeHeaders( $f ),
			array(
				'amount' => 90,
				'reason' => 'dual-role correct probe',
			),
			array( 'Idempotency-Key' => $this->uuid() )
		);
		self::assertSame( 403, $denied->get_status(), 'dual-role correct must be denied read-only — got ' . $denied->get_status() . ' ' . $this->errorCode( $denied ) );
		self::assertSame( 'captured', $this->paymentStatus( $f['payment_a'] ), 'denied correct must not mutate the payment' );
	}

	public function testDualRoleInvoiceReadFollowsConsent(): void {
		$f = $this->fixture();

		wp_set_current_user( $f['dual'] );
		$hidden = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_b'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 404, $hidden->get_status(), 'dual-role invoice read without consent reads as not found — got ' . $hidden->get_status() );

		$this->consent->set_for_clinician( $f['doctor_b'], $f['clinician_b'], true );
		wp_set_current_user( $f['dual'] );
		$opened = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_b'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $opened->get_status(), 'dual-role invoice read opens with consent — ' . $this->errorCode( $opened ) );
	}

	public function testDeactivationAfterConsentRefusesDualRoleFinanceReads(): void {
		global $wpdb;
		$f = $this->fixture();
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );

		wp_set_current_user( $f['dual'] );
		$opened = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_a'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $opened->get_status(), 'consent opens the invoice before deactivation — ' . $this->errorCode( $opened ) );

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
		self::assertNotContains( $f['clinician_a'], $this->consent->restricted_clinician_ids( $f['dual'], $f['clinic'] ) );
		self::assertFalse( $this->consent->actor_may_read_doctor( $f['dual'], $f['clinic'], $f['clinician_a'] ) );

		wp_set_current_user( $f['dual'] );
		$board = $this->dispatch( 'GET', self::BOARD, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $board->get_status(), 'board remains available — ' . $this->errorCode( $board ) );
		self::assertNotContains( 'Doctor A', $this->boardClinicianNames( $board ), 'inactive clinician leaves the board' );

		$invoice = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_a'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 404, $invoice->get_status(), 'inactive clinician invoice is refused' );
		$receipt = $this->dispatch( 'GET', sprintf( self::INVOICE_RECEIPT, $f['invoice_a'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 404, $receipt->get_status(), 'inactive clinician receipt is refused' );

		$reconciliation = $this->dispatch( 'GET', self::RECON, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $reconciliation->get_status(), 'reconciliation remains available — ' . $this->errorCode( $reconciliation ) );
		self::assertEqualsWithDelta( 0.0, (float) $this->payload( $reconciliation )['totals']['captured_total'], 0.01, 'inactive clinician payments leave reconciliation' );

		ScopeContext::set( ClinicScope::forClinic( $f['clinic'] ) );
		$from = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$to   = gmdate( 'Y-m-d', strtotime( '+1 day' ) );
		$summary = App::financeService()->summary( $f['dual'], $from, $to );
		self::assertSame( array(), $summary['payments'], 'inactive clinician payments leave the summary' );
		self::assertSame( 0, $summary['open_balances']['invoice_count'], 'inactive clinician debts leave the summary' );
		self::assertEqualsWithDelta( 0.0, (float) $summary['revenue']['total'], 0.01 );

		wp_set_current_user( $f['manager'] );
		$manager_invoice = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_a'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $manager_invoice->get_status(), 'ordinary clinic manager access is preserved — ' . $this->errorCode( $manager_invoice ) );
	}

	public function testDualRoleReconciliationExcludesNonConsenting(): void {
		$f = $this->fixture();

		// Premise: plain manager reconciliation counts both captured payments (150.00).
		wp_set_current_user( $f['manager'] );
		$plain = $this->dispatch( 'GET', self::RECON, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $plain->get_status(), 'plain manager reconciliation must load — ' . $this->errorCode( $plain ) );
		self::assertEqualsWithDelta( 150.0, (float) $this->payload( $plain )['totals']['captured_total'], 0.01, 'premise: plain manager sees both payments' );

		// Dual-role without consent: zero captured total.
		wp_set_current_user( $f['dual'] );
		$closed = $this->dispatch( 'GET', self::RECON, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $closed->get_status(), 'dual-role reconciliation must load — ' . $this->errorCode( $closed ) );
		self::assertEqualsWithDelta( 0.0, (float) $this->payload( $closed )['totals']['captured_total'], 0.01, 'without consent the dual-role manager sees no captured money' );

		// Consent from Doctor A: only the 100.00 payment counts.
		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		wp_set_current_user( $f['dual'] );
		$opened = $this->dispatch( 'GET', self::RECON, array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $opened->get_status(), 'dual-role reconciliation must load after consent — ' . $this->errorCode( $opened ) );
		self::assertEqualsWithDelta( 100.0, (float) $this->payload( $opened )['totals']['captured_total'], 0.01, 'consenting doctor money counts, the rest stays out' );
	}

	public function testSummaryUsesConsentForPaymentsAndSharedPatientDebt(): void {
		$f       = $this->fixture();
		$from    = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$to      = gmdate( 'Y-m-d', strtotime( '+1 day' ) );

		ScopeContext::set( ClinicScope::forClinic( $f['clinic'] ) );
		wp_set_current_user( $f['manager'] );
		$plain = App::financeService()->summary( $f['manager'], $from, $to );
		self::assertCount( 2, $plain['payments'], 'plain manager sees both payments' );
		self::assertCount( 2, $plain['open_balances']['invoices'] );
		self::assertSame( 2, $plain['open_balances']['invoice_count'] );
		self::assertSame( 850, $plain['open_balances']['total'] );
		self::assertSame( 850, $plain['open_balances']['invoices'][0]['patient_total'] );
		self::assertEqualsWithDelta( 150.0, (float) $plain['revenue']['total'], 0.01 );

		wp_set_current_user( $f['dual'] );
		$closed = App::financeService()->summary( $f['dual'], $from, $to );
		self::assertSame( array(), $closed['payments'], 'without consent payment list is empty' );
		self::assertSame( 0, $closed['open_balances']['invoice_count'] );
		self::assertSame( 0, $closed['open_balances']['total'] );
		self::assertEqualsWithDelta( 0.0, (float) $closed['revenue']['total'], 0.01 );

		$this->consent->set_for_clinician( $f['doctor_a'], $f['clinician_a'], true );
		$opened_response = $this->dispatch(
			'GET',
			'/clinic/v1/finance/summary',
			array( 'from' => $from, 'to' => $to ),
			$this->scopeHeaders( $f )
		);
		self::assertSame( 200, $opened_response->get_status(), 'consented summary route succeeds — ' . $this->errorCode( $opened_response ) );
		$opened = $this->payload( $opened_response );
		self::assertSame( array( $f['payment_a'] ), array_column( $opened['payments'], 'id' ), 'Doctor A consent limits payments' );
		self::assertCount( 1, $opened['open_balances']['invoices'] );
		self::assertSame( 1, $opened['open_balances']['invoice_count'] );
		self::assertSame( $f['invoice_a'], (int) $opened['open_balances']['invoices'][0]['id'] );
		self::assertSame( 600, $opened['open_balances']['invoices'][0]['patient_total'], 'shared patient debt follows the main predicate' );
		self::assertSame( 600, $opened['open_balances']['total'] );
		self::assertEqualsWithDelta( 100.0, (float) $opened['revenue']['total'], 0.01 );
	}

	public function testDoctorManagerKeepsOwnDataAccess(): void {
		global $wpdb;
		$f = $this->fixture();

		// Doctor A also holds the building-manager seat for the same building.
		self::assertNotFalse(
			$wpdb->insert(
				$wpdb->prefix . 'cpms_organization_memberships',
				array(
					'organization_id'       => $f['org'],
					'wp_user_id'            => $f['doctor_a'],
					'role_key'              => 'organization_manager',
					'status'                => 'active',
					'created_by_wp_user_id' => $f['doctor_a'],
					'created_at'            => App::db()->nowUtcSql(),
					'updated_at'            => App::db()->nowUtcSql(),
				)
			),
			'doctor-manager organization membership insert'
		);

		// Own invoice readable without consent.
		wp_set_current_user( $f['doctor_a'] );
		$own = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_a'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $own->get_status(), 'doctor-manager keeps own invoice access — ' . $this->errorCode( $own ) );

		// Own payment void stays allowed (own data exception).
		wp_set_current_user( $f['doctor_a'] );
		$void = $this->dispatch(
			'POST',
			sprintf( self::PAY_VOID, $f['payment_a'] ),
			array(),
			$this->scopeHeaders( $f ),
			array( 'reason' => 'own payment void' )
		);
		self::assertSame( 200, $void->get_status(), 'doctor-manager voids own payment — ' . $this->errorCode( $void ) );
		self::assertSame( 'voided', $this->paymentStatus( $f['payment_a'] ), 'own void lands' );

		// Doctor B money stays closed to the doctor-manager without consent.
		wp_set_current_user( $f['doctor_a'] );
		$foreign = $this->dispatch( 'GET', sprintf( self::INVOICE_READ, $f['invoice_b'] ), array(), $this->scopeHeaders( $f ) );
		self::assertSame( 404, $foreign->get_status(), 'doctor-manager sees no Doctor B invoice without consent — got ' . $foreign->get_status() );
	}

	public function testTotalsScreenExplainsMissingGrantInPersian(): void {
		global $wpdb;
		$f = $this->fixture();

		$method = new \ReflectionMethod( \ClinicCore\Admin\BuildingPracticeForms::class, 'totals_grant_missing_text' );
		$method->setAccessible( true );

		// No grant row: the Persian text names the missing clinic-manager grant.
		$text = $method->invoke( null, $f['org'], $f['clinic'] );
		self::assertIsString( $text, 'missing grant must produce an explanation text' );
		self::assertStringContainsString( 'مدیر درمانگاه', (string) $text );
		self::assertStringContainsString( 'اجازه', (string) $text );

		// Active grant row: no missing-grant explanation (other causes keep fixed text).
		$now = App::db()->nowUtcSql();
		self::assertNotFalse(
			$wpdb->insert(
				$wpdb->prefix . 'cpms_building_totals_grants',
				array(
					'clinic_id'       => $f['clinic'],
					'organization_id' => $f['org'],
					'granted_by'      => $f['manager'],
					'granted_at'      => $now,
					'revoked_by'      => null,
					'revoked_at'      => null,
				)
			),
			'grant row insert'
		);
		self::assertNull( $method->invoke( null, $f['org'], $f['clinic'] ), 'active grant needs no missing-grant text' );

		// Revoked grant: the explanation returns.
		$wpdb->update(
			$wpdb->prefix . 'cpms_building_totals_grants',
			array(
				'revoked_by' => $f['manager'],
				'revoked_at' => $now,
			),
			array(
				'clinic_id'       => $f['clinic'],
				'organization_id' => $f['org'],
			)
		);
		self::assertIsString( $method->invoke( null, $f['org'], $f['clinic'] ), 'revoked grant must produce the explanation again' );
	}

	public function testDualRoleFinanceReportsStayClosed(): void {
		$f = $this->fixture();

		// Premise: the plain practice manager runs the revenue report.
		wp_set_current_user( $f['manager'] );
		$plain = $this->dispatch( 'GET', '/clinic/v1/reports/revenue', array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $plain->get_status(), 'plain manager revenue report must load — ' . $this->errorCode( $plain ) );

		// Dual-role user: finance report types stay closed.
		wp_set_current_user( $f['dual'] );
		$closed = $this->dispatch( 'GET', '/clinic/v1/reports/revenue', array(), $this->scopeHeaders( $f ) );
		self::assertSame( 403, $closed->get_status(), 'dual-role revenue report must be denied — got ' . $closed->get_status() . ' ' . $this->errorCode( $closed ) );

		// Non-finance report types keep working for the dual-role user.
		wp_set_current_user( $f['dual'] );
		$visits = $this->dispatch( 'GET', '/clinic/v1/reports/visits', array(), $this->scopeHeaders( $f ) );
		self::assertSame( 200, $visits->get_status(), 'dual-role visits report stays available — ' . $this->errorCode( $visits ) );
	}

	/** @return array<int, string> */
	private function boardClinicianNames( WP_REST_Response $response ): array {
		$visits = $this->payload( $response )['visits'] ?? array();
		$names  = array();
		foreach ( is_array( $visits ) ? $visits : array() as $visit ) {
			$names[] = (string) ( $visit['clinician_name'] ?? '' );
		}
		return array_values( array_unique( $names ) );
	}

	private function paymentStatus( int $payment_id ): string {
		return (string) App::db()->fetchValue(
			'SELECT status FROM ' . App::db()->table( 'cpms_payments' ) . ' WHERE id = %d',
			array( $payment_id )
		);
	}

	/** @return array<string, mixed> */
	private function payload( WP_REST_Response $response ): array {
		$data = $response->get_data();
		return is_array( $data ) && is_array( $data['data'] ?? null ) ? $data['data'] : ( is_array( $data ) ? $data : array() );
	}

	private function errorCode( WP_REST_Response $response ): string {
		$data = $response->get_data();
		if ( is_array( $data ) ) {
			return (string) ( $data['code'] ?? $data['data']['code'] ?? '' );
		}
		return '';
	}

	/** @param array{clinic:int,location:int} $f */
	private function scopeHeaders( array $f ): array {
		return array(
			'X-CPMS-Clinic-Id'   => (string) $f['clinic'],
			'X-CPMS-Location-Id' => (string) $f['location'],
		);
	}

	/**
	 * @param array<string, mixed>      $params
	 * @param array<string, string>     $headers
	 * @param array<string, mixed>|null $body
	 * @param array<string, string>     $extra_headers
	 */
	private function dispatch( string $method, string $route, array $params = array(), array $headers = array(), ?array $body = null, array $extra_headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}
		foreach ( $extra_headers as $key => $value ) {
			$request->set_header( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function uuid(): string {
		$bytes = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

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
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_clinics', array( 'organization_id' => $org_id, 'name' => 'Dual Practice', 'slug' => 'clinic-' . bin2hex( random_bytes( 3 ) ), 'timezone' => 'Asia/Tehran', 'created_at' => $now, 'updated_at' => $now ) ) );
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
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_patients', array( 'clinic_id' => $clinic_id, 'mrn' => 'M-' . bin2hex( random_bytes( 5 ) ), 'first_name' => 'Dual', 'last_name' => 'Patient', 'mobile' => '09' . random_int( 1000000000, 9999999999 ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertClinician( int $clinic_id, int $wp_user_id, string $name ): int {
		global $wpdb;
		// Committed rows from earlier tests can survive with wp_user ids the
		// factory reuses; clear a stale link first (u_clinician_user is 1:1).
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

	private function insertVisit( int $clinic_id, int $location_id, int $patient_id, int $clinician_id, string $date, string $check_in, string $status ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_visits', array(
			'clinic_id' => $clinic_id, 'location_id' => $location_id, 'clinician_id' => $clinician_id,
			'patient_id' => $patient_id, 'appointment_id' => null, 'source' => 'walk_in', 'status' => $status,
			'visit_date' => $date, 'check_in_at' => $check_in, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
		) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertInvoice( int $clinic_id, int $location_id, int $patient_id, int $visit_id, int $actor_id, string $total, string $paid, string $balance, string $status ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_invoices', array(
			'clinic_id' => $clinic_id, 'location_id' => $location_id, 'invoice_number' => 'INV-' . bin2hex( random_bytes( 4 ) ),
			'patient_id' => $patient_id, 'visit_id' => $visit_id, 'status' => $status, 'subtotal' => $total, 'total' => $total,
			'currency' => 'IRR', 'paid_amount' => $paid, 'balance' => $balance,
			'issued_by_wp_user_id' => $actor_id, 'created_at' => $now, 'updated_at' => $now,
		) ) );
		return (int) $wpdb->insert_id;
	}

	private function insertPayment( int $clinic_id, int $patient_id, int $invoice_id, int $actor_id, string $amount, string $paid_at ): int {
		global $wpdb;
		$now = App::db()->nowUtcSql();
		self::assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_payments', array(
			'clinic_id' => $clinic_id, 'payment_number' => 'PAY-' . bin2hex( random_bytes( 4 ) ),
			'invoice_id' => $invoice_id, 'patient_id' => $patient_id, 'amount' => $amount, 'method' => 'cash',
			'idempotency_key' => 'idem-' . bin2hex( random_bytes( 6 ) ), 'status' => 'captured', 'refunded_amount' => '0.00',
			'paid_at' => $paid_at, 'received_by_wp_user_id' => $actor_id, 'created_at' => $now,
		) ) );
		return (int) $wpdb->insert_id;
	}
}
