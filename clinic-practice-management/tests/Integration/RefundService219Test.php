<?php
/**
 * CPMS-20261224-219 test-first finance service proofs:
 *  - the refund snapshot amount comes from the locked row, not the unlocked read;
 *  - the claim duplicate uses the core wpdb mysqli errno path;
 *  - a failed visit reopen rolls the refund back instead of being swallowed.
 */
declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseDecision;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Licensing\LicenseState;
use ClinicCore\Domain\Visits\VisitException;
use ClinicCore\Infrastructure\Repository\RefundRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class RefundService219Test extends WP_UnitTestCase {

	private const NS = '/clinic/v1';

	private int $clinicianId;
	private int $secretaryUserId;
	private int $doctorUserId;
	private int $patientId;
	private ?ClinicScope $previousScope = null;
	private bool $gateBound = false;

	protected function setUp(): void {
		parent::setUp();
		App::migrations()->migrate();
		\ClinicCore\Settings\Settings::flushCache();
		App::settings()->set( 'queue.auto_enqueue', true );
		App::settings()->set( 'clinical.require_chief_complaint', true );

		global $wpdb;
		$now = App::db()->nowUtcSql();
		$this->secretaryUserId = $this->makeUser( 'r219_secretary', 'cpms_secretary' );
		$membership = cpms_test_seed_membership( $this->secretaryUserId, 1, 'cpms_secretary' );
		$memberships = new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() );
		$memberships->set_capability( $membership, RolesAndCapabilities::PAYMENT_VOID, 'grant' );
		$memberships->set_capability( $membership, RolesAndCapabilities::PAYMENT_REFUND, 'grant' );
		$this->doctorUserId = $this->makeUser( 'r219_doctor', 'cpms_doctor' );
		cpms_test_seed_membership( $this->doctorUserId, 1, 'cpms_doctor' );

		$wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
			     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
			 VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'Dr 219', $this->doctorUserId, $now, $now
		) );
		$this->clinicianId = (int) $wpdb->insert_id;
		$wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
			     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
			 VALUES (1, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'MR-R219-0001', 'Refund', 'Patient', '09125551099', $now, $now
		) );
		$this->patientId = (int) $wpdb->insert_id;
		$this->previousScope = ScopeContext::tryGet();
		App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
	}

	protected function tearDown(): void {
		$this->unbindVisitFinishGate();
		remove_all_filters( 'cpms_license_public_key' );
		App::replaceExplicitScope( $this->previousScope );
		$this->previousScope = null;
		parent::tearDown();
	}

	public function test219SnapshotAmountIsTheRefundFromTheLockedRow(): void {
		global $wpdb;
		$invoice = $this->makeInvoice( 500000 );
		$pay = App::financeService()->recordPayment( $this->secretaryUserId, (int) $invoice['id'], [ 'amount' => 500000, 'method' => 'cash' ], $this->uuid() );
		$paymentId = (int) $pay['payment_id'];
		wp_set_current_user( $this->secretaryUserId );
		$key = $this->uuid();
		$claimTable = App::db()->table( 'cpms_refunds' );
		$paymentsTable = App::db()->table( 'cpms_payments' );
		$fired = false;

		// Same-connection interleave: a concurrent explicit refund commits 150000
		// to the payment row just before the claim INSERT. The unlocked read in
		// refund_payment_with_key still sees 0; the locked read sees 150000.
		$interposer = null;
		$interposer = static function ( string $query ) use ( &$interposer, &$fired, $paymentId, $claimTable, $paymentsTable ): string {
			global $wpdb;
			if ( $fired || strpos( $query, 'INSERT INTO `' . $claimTable . '`' ) === false ) {
				return $query;
			}
			$fired = true;
			// Detach for the injected write so the interposer is not called
			// recursively from inside the query filter it is servicing.
			remove_filter( 'query', $interposer );
			try {
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . $paymentsTable . ' SET refunded_amount = %f WHERE id = %d', 150000.0, $paymentId ) );
			} finally {
				add_filter( 'query', $interposer );
			}
			return $query;
		};
		add_filter( 'query', $interposer );
		try {
			$response = $this->dispatch( 'POST', self::NS . '/payments/' . $paymentId . '/refund', [
				'reason' => 'بازگشت مانده',
			], [ 'Idempotency-Key' => $key ] );
		} finally {
			remove_filter( 'query', $interposer );
		}
		self::assertTrue( $fired, 'precondition: the claim INSERT interleave fired' );
		$dbh     = App::db()->wpdb()->__get( 'dbh' );
		$errno   = $dbh instanceof \mysqli ? (int) $dbh->errno : -1;
		$errtext = strtolower( (string) App::db()->wpdb()->last_error );
		$errkind = str_contains( $errtext, 'duplicate' ) ? 'duplicate'
			: ( str_contains( $errtext, 'foreign' ) ? 'foreign'
			: ( str_contains( $errtext, 'lock wait' ) ? 'lockwait' : ( '' !== $errtext ? 'other' : 'empty' ) ) );
		self::assertSame( 200, $response->get_status(), 'refund status=' . $response->get_status()
			. ' code=' . (string) ( $response->get_data()['code'] ?? '' )
			. ' errno=' . $errno . ' err=' . $errkind );

		$row = App::db()->fetchRow( 'SELECT amount, response_json FROM ' . $claimTable . ' WHERE idempotency_key = %s', [ $key ] );
		self::assertNotNull( $row, 'refund claim must exist' );
		$decoded = json_decode( (string) $row['response_json'], true );
		self::assertSame( 500000.0, (float) ( $decoded['payment']['refunded_amount'] ?? -1 ), 'cumulative refunded_amount must be 500000' );
		self::assertSame( 350000.0, (float) $row['amount'], 'snapshot must store the 350000 refund of this request' );
		self::assertSame( 350000.0, (float) App::db()->fetchValue(
			'SELECT balance FROM ' . App::db()->table( 'cpms_invoices' ) . ' WHERE id = %d', [ (int) $invoice['id'] ]
		) );
	}

	public function test219ClaimDuplicateUsesCoreMysqliErrno(): void {
		self::assertInstanceOf( \mysqli::class, App::db()->wpdb()->__get( 'dbh' ), 'precondition: mysqli handle' );
		$invoice = $this->makeInvoice( 500000 );
		$pay = App::financeService()->recordPayment( $this->secretaryUserId, (int) $invoice['id'], [ 'amount' => 500000, 'method' => 'cash' ], $this->uuid() );
		$paymentId = (int) $pay['payment_id'];
		$repo = new RefundRepository( App::db() );
		$claim = [
			'clinic_id' => 1, 'payment_id' => $paymentId, 'invoice_id' => (int) $invoice['id'],
			'idempotency_key' => $this->uuid(), 'request_fingerprint' => hash( 'sha256', $paymentId . '|remaining' ),
			'spec_version' => 1, 'amount_intent' => 'remaining', 'reason' => 'probe',
			'amount' => 0, 'response_json' => null, 'actor_wp_user_id' => $this->secretaryUserId,
			'refunded_at' => null, 'created_at' => App::db()->nowUtcSql(),
		];
		$first = $repo->insert_claim( $claim );
		self::assertIsInt( $first, 'first claim must be inserted' );
		self::assertGreaterThan( 0, $first );
		self::assertFalse( $repo->insert_claim( $claim ), 'duplicate key must be classified as a claim race, not an exception' );
	}

	public function test219FailedVisitReopenRollsBackTheRefund(): void {
		$visitId = $this->makeCompletedVisit();
		$invoice = $this->makeInvoice( 500000, $visitId );
		$pay = App::financeService()->recordPayment( $this->secretaryUserId, (int) $invoice['id'], [ 'amount' => 500000, 'method' => 'cash' ], $this->uuid() );
		self::assertSame( 'paid', (string) App::db()->fetchValue(
			'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d', [ $visitId ]
		), 'precondition: full payment settles the visit' );

		$this->bindVisitFinishGate();
		try {
			App::financeService()->refundPayment( $this->secretaryUserId, (int) $pay['payment_id'], 'بازگشت بخشی', [ 'amount' => 100000 ] );
			self::fail( 'a denied visit reopen must not be swallowed' );
		} catch ( VisitException $e ) {
			self::assertSame( 'CLINIC_LICENSE_BLOCKED', $e->errorCode );
			self::assertSame( 503, $e->httpStatus );
		}
		self::assertSame( 0.0, (float) App::db()->fetchValue(
			'SELECT refunded_amount FROM ' . App::db()->table( 'cpms_payments' ) . ' WHERE id = %d', [ (int) $pay['payment_id'] ]
		), 'refund money must roll back' );
		self::assertSame( 0.0, (float) App::db()->fetchValue(
			'SELECT balance FROM ' . App::db()->table( 'cpms_invoices' ) . ' WHERE id = %d', [ (int) $invoice['id'] ]
		), 'invoice balance must roll back' );
		self::assertSame( 'paid', (string) App::db()->fetchValue(
			'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d', [ $visitId ]
		) );
	}

	/** Deny only the visit-finish lane; the refund lane stays writable. */
	private function bindVisitFinishGate(): void {
		$gate = new class() implements LicenseGate {
			public function assert( string $operation, array $context = [] ): LicenseDecision {
				return $operation === LicenseGate::OP_VISIT_FINISH
					? LicenseDecision::deny( 'license:visit-finish-probe' )
					: LicenseDecision::allow();
			}
			public function state(): string { return LicenseState::ACTIVE; }
			public function isReadOnly(): bool { return false; }
		};
		$gateProperty = new \ReflectionProperty( App::class, 'license_gate' );
		$gateProperty->setAccessible( true );
		$gateProperty->setValue( null, $gate );
		$pidsProperty = new \ReflectionProperty( App::class, 'singleton_pids' );
		$pidsProperty->setAccessible( true );
		$pids = $pidsProperty->getValue( null );
		$pids['licenseGate'] = getmypid();
		$pidsProperty->setValue( null, $pids );
		$visitProperty = new \ReflectionProperty( App::class, 'visit_service' );
		$visitProperty->setAccessible( true );
		$visitProperty->setValue( null, null );
		$this->gateBound = true;
	}

	private function unbindVisitFinishGate(): void {
		if ( ! $this->gateBound ) {
			return;
		}
		$gateProperty = new \ReflectionProperty( App::class, 'license_gate' );
		$gateProperty->setAccessible( true );
		$gateProperty->setValue( null, null );
		$pidsProperty = new \ReflectionProperty( App::class, 'singleton_pids' );
		$pidsProperty->setAccessible( true );
		$pids = $pidsProperty->getValue( null );
		unset( $pids['licenseGate'] );
		$pidsProperty->setValue( null, $pids );
		$visitProperty = new \ReflectionProperty( App::class, 'visit_service' );
		$visitProperty->setAccessible( true );
		$visitProperty->setValue( null, null );
		$this->gateBound = false;
	}

	private function makeUser( string $login, string $role ): int {
		$userId = (int) wp_create_user( $login . bin2hex( random_bytes( 3 ) ), 'pass-12345', $login . '@test.local' );
		$user = get_userdata( $userId );
		if ( $user !== false ) {
			$user->set_role( $role );
		}
		return $userId;
	}

	private function makeCompletedVisit(): int {
		$visitId = App::visitService()->walkIn( $this->secretaryUserId, $this->patientId, $this->clinicianId );
		$id = (int) $visitId['id'];
		App::visitService()->transition( $this->doctorUserId, $id, 'call' );
		App::visitService()->transition( $this->doctorUserId, $id, 'start' );
		App::clinicalService()->addNote( $this->doctorUserId, $id, [
			'category' => 'chief_complaint', 'visibility' => 'patient_visible', 'content_text' => 'درد و تهوع',
		] );
		App::clinicalService()->completeConsultation( $this->doctorUserId, $id );
		return $id;
	}

	private function makeInvoice( int $total, ?int $visitId = null ): array {
		$visitId ??= $this->makeCompletedVisit();
		return App::financeService()->issueInvoice( $this->secretaryUserId, [
			'visit_id' => $visitId,
			'items' => [ [ 'description' => 'ویزیت', 'unit_price' => $total ] ],
		] );
	}

	private function uuid(): string {
		$d = static fn ( int $len ): string => bin2hex( random_bytes( (int) ceil( $len / 2 ) ) );
		return sprintf( '%s-%s-4%s-%s-%s', $d( 8 ), $d( 4 ), substr( $d( 3 ), 0, 3 ), substr( $d( 4 ), 0, 4 ), $d( 12 ) );
	}

	/** @param array<string, string> $headers */
	private function dispatch( string $method, string $route, array $body = [], array $headers = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		return rest_do_request( $request );
	}
}
