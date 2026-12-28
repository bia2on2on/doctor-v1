<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Clinicians\ClinicianLinkPolicy;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * CPMS-20261224-143 (B2) — refusal text must stay neutral about the target
 * account class: a clinic manager probing identifiers learns nothing about
 * site administrators versus patients, foreign users or unknown ids. Each
 * refusal still carries a plain next step.
 */
final class StaffTargetNeutralRefusalTest extends WP_UnitTestCase {
	use RealTableMigrations;
	use IranV1Fixture;

	private int $org = 0;
	private int $clinic = 0;
	private int $manager = 0;
	private int $admin = 0;
	private int $patient = 0;
	private int $foreign = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->withRealTables(
			function (): void {
				$this->iv1_boot();
				$this->org     = $this->iv1_org( 'neutral143' );
				$this->clinic  = $this->iv1_clinic( $this->org );
				$this->manager = $this->iv1_user( 'cpms_manager', 'manager143' );
				$this->iv1_membership( $this->manager, $this->clinic, 'cpms_manager' );
				$this->admin   = $this->iv1_user( 'administrator', 'admin143' );
				$this->patient = $this->iv1_user( 'cpms_patient', 'patient143' );
				$this->foreign = $this->iv1_user( 'subscriber', 'foreign143' );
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

	public function test_enroll_staff_refusal_text_is_neutral_for_admin_and_patient_targets(): void {
		$portal = App::management_portal_service();

		$admin_result   = $portal->enroll_staff( $this->manager, $this->clinic, $this->email_of( $this->admin ), RolesAndCapabilities::ROLE_SECRETARY, 'Str0ngPassword143' );
		$patient_result = $portal->enroll_staff( $this->manager, $this->clinic, $this->email_of( $this->patient ), RolesAndCapabilities::ROLE_SECRETARY, 'Str0ngPassword143' );

		self::assertFalse( (bool) $admin_result['ok'] );
		self::assertFalse( (bool) $patient_result['ok'] );
		self::assertSame( $admin_result['message'], $patient_result['message'] );
		self::assertStringNotContainsString( 'مدیر سایت', (string) $admin_result['message'] );
		self::assertStringContainsString( 'موبایل یا ایمیل دیگری', (string) $admin_result['message'] );
		self::assertNull( App::membership_service()->membership_for( $this->clinic, $this->admin ) );
		self::assertNull( App::membership_service()->membership_for( $this->clinic, $this->patient ) );
	}

	public function test_link_policy_refusal_text_hides_the_target_class(): void {
		$admin_text   = ClinicianLinkPolicy::refusal_for( $this->clinic, $this->admin, $this->manager );
		$foreign_text = ClinicianLinkPolicy::refusal_for( $this->clinic, $this->foreign, $this->manager );
		$unknown_text = ClinicianLinkPolicy::refusal_for( $this->clinic, 987654321, $this->manager );

		self::assertNotNull( $admin_text );
		self::assertSame( $admin_text, $foreign_text );
		self::assertSame( $admin_text, $unknown_text );
		self::assertStringNotContainsString( 'مدیر سایت', (string) $admin_text );
		self::assertStringContainsString( 'گام بعد', (string) $admin_text );

		$member = $this->iv1_user( 'subscriber', 'member143' );
		$this->iv1_membership( $member, $this->clinic );
		self::assertNull( ClinicianLinkPolicy::refusal_for( $this->clinic, $member, $this->manager ) );
		self::assertNull( ClinicianLinkPolicy::refusal_for( $this->clinic, $this->manager, $this->manager ) );
	}
}
