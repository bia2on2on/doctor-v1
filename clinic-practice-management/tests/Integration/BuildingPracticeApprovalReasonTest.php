<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\BuildingPracticeActions;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * Building doctor-request approval: submit, approve, and explain a refusal.
 */
final class BuildingPracticeApprovalReasonTest extends WP_UnitTestCase {
	use RealTableMigrations;
	use IranV1Fixture;

	private int $org = 0;
	private int $clinic = 0;
	private int $requester = 0;
	private int $manager = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->withRealTables(
			function (): void {
				$this->iv1_boot();
				$this->org       = $this->iv1_org( 'approval128' );
				$this->clinic    = $this->iv1_clinic( $this->org );
				$this->requester = $this->iv1_user( 'subscriber', 'requester128' );
				$this->manager   = $this->iv1_user( 'cpms_manager', 'manager128' );
				$this->iv1_membership( $this->manager, $this->clinic, 'cpms_manager' );

				$now = App::db()->nowUtcSql();
				self::assertTrue(
					App::db()->insert(
						'cpms_organization_memberships',
						array(
							'organization_id'           => $this->org,
							'wp_user_id'                => $this->requester,
							'role_key'                  => 'organization_manager',
							'status'                    => 'active',
							'created_by_wp_user_id'     => $this->requester,
							'created_at'                => $now,
							'updated_at'                => $now,
						)
					)
				);
				wp_set_current_user( $this->requester );
				App::facility_setup_service()->start( $this->requester, $this->org, 'other', 'medical_building', 'ساختمان' );
			}
		);
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		$this->iv1_reset();
		parent::tearDown();
	}

	public function test_doctor_request_submit_then_approve_and_admin_refusal_reason(): void {
		$email = 'approval128-doc-' . bin2hex( random_bytes( 4 ) ) . '@example.test';
		$this->execute( $this->requester, 'request', array( 'name' => 'پزشک نمونه', 'role' => 'doctor', 'contact' => $email ) );
		$request_id = $this->request_id( $email );
		self::assertGreaterThan( 0, $request_id );

		$this->execute( $this->manager, 'approve', array( 'request_id' => $request_id ) );
		$user = get_user_by( 'email', $email );
		self::assertInstanceOf( \WP_User::class, $user );
		$membership = App::membership_service()->active_membership_for( $this->clinic, (int) $user->ID );
		self::assertSame( 'cpms_doctor', (string) $membership['role_key'] );
		$clinician = App::db()->fetchRow(
			'SELECT id FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id=%d AND wp_user_id=%d',
			array( $this->clinic, (int) $user->ID )
		);
		self::assertIsArray( $clinician );
		self::assertSame( 'approved', (string) App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_building_staff_requests' ) . ' WHERE id=%d', array( $request_id ) ) );

		$admin_id = $this->iv1_user( 'administrator', 'admin128' );
		$admin    = get_userdata( $admin_id );
		self::assertInstanceOf( \WP_User::class, $admin );
		$admin_email = (string) $admin->user_email;
		$this->execute( $this->requester, 'request', array( 'name' => 'مدیر سایت', 'role' => 'doctor', 'contact' => $admin_email ) );
		$admin_request_id = $this->request_id( $admin_email );

		try {
			$this->execute( $this->manager, 'approve', array( 'request_id' => $admin_request_id ) );
			self::fail( 'An administrator must not be enrolled as a clinic doctor.' );
		} catch ( \RuntimeException $e ) {
			self::assertStringNotContainsString( 'مدیر سایت', $e->getMessage(), 'Refusal text must stay neutral about the target account class.' );
			self::assertStringContainsString( 'موبایل یا ایمیل دیگری', $e->getMessage() );
		}
		self::assertSame( 'pending', (string) App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_building_staff_requests' ) . ' WHERE id=%d', array( $admin_request_id ) ) );
		self::assertNull( App::membership_service()->membership_for( $this->clinic, $admin_id ) );
	}

	/**
	 * @param array<string, mixed> $data Request or decision fields.
	 * @return array<string, mixed>
	 */
	private function execute( int $user_id, string $operation, array $data = array() ): array {
		wp_set_current_user( $user_id );
		$nonce = wp_create_nonce( "cpms_b1_{$operation}_{$this->org}_{$this->clinic}" );

		return BuildingPracticeActions::execute( $this->org, $this->clinic, $operation, $nonce, $data );
	}

	private function request_id( string $email ): int {
		return (int) App::db()->fetchValue(
			'SELECT id FROM ' . App::db()->table( 'cpms_building_staff_requests' ) . ' WHERE clinic_id=%d AND contact=%s ORDER BY id DESC LIMIT 1',
			array( $this->clinic, $email )
		);
	}
}
