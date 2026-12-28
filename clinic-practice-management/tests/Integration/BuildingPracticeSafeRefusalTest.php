<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\BuildingPracticeActions;
use ClinicCore\Admin\BuildingPracticeForms;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * CPMS-20261224-143 (B1) — a refused building-practice action shows one fixed
 * safe Persian text with a next step. Raw exception text (internal detail
 * from lower layers) must not reach the screen.
 */
final class BuildingPracticeSafeRefusalTest extends WP_UnitTestCase {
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
				$this->org       = $this->iv1_org( 'safe143' );
				$this->clinic    = $this->iv1_clinic( $this->org );
				$this->requester = $this->iv1_user( 'subscriber', 'requester143' );
				$this->manager   = $this->iv1_user( 'cpms_manager', 'manager143s' );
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

	private function email_of( int $user_id ): string {
		$user = get_userdata( $user_id );
		self::assertInstanceOf( \WP_User::class, $user );

		return (string) $user->user_email;
	}

	public function test_forms_rejection_screen_text_is_fixed_and_safe(): void {
		wp_set_current_user( $this->manager );
		$seen      = null;
		$recorder  = static function ( $message, $title = '', $args = array() ) use ( &$seen ): void {
			$seen = is_string( $message ) ? $message : '';
			throw new \RuntimeException( 'wp_die called' );
		};
		// The test-suite die handler outranks a plain registration, so this
		// filter returns the recorder as the final callback.
		$filter = static function () use ( $recorder ) {
			return $recorder;
		};
		add_filter( 'wp_die_handler', $filter, 999 );
		try {
			BuildingPracticeForms::handle();
			self::fail( 'A refused action must end in wp_die.' );
		} catch ( \Throwable $e ) {
			if ( null === $seen && $e instanceof \WPDieException ) {
				$seen = $e->getMessage();
			}
		} finally {
			remove_filter( 'wp_die_handler', $filter, 999 );
		}

		self::assertSame( 'عملیات انجام نشد. لطفاً دوباره تلاش کنید؛ در صورت ادامهٔ مشکل با پشتیبانی سامانه تماس بگیرید.', $seen );
	}

	public function test_approve_refusal_carries_no_admin_class_revelation(): void {
		$admin_id    = $this->iv1_user( 'administrator', 'admin143s' );
		$admin_email = $this->email_of( $admin_id );

		$this->execute( $this->requester, 'request', array( 'name' => 'منشی نمونه', 'role' => 'secretary', 'contact' => $admin_email ) );
		$request_id = $this->request_id( $admin_email );
		self::assertGreaterThan( 0, $request_id );

		try {
			$this->execute( $this->manager, 'approve', array( 'request_id' => $request_id ) );
			self::fail( 'Approving a request naming a site administrator account must be refused.' );
		} catch ( \RuntimeException $e ) {
			self::assertStringNotContainsString( 'مدیر سایت', $e->getMessage() );
			self::assertStringContainsString( 'موبایل یا ایمیل دیگری', $e->getMessage() );
		}

		self::assertSame( 'pending', (string) App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_building_staff_requests' ) . ' WHERE id=%d', array( $request_id ) ) );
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
