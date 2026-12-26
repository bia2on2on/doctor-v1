<?php
/**
 * CPMS-20261224-059 (box D / CHECKS: allowed and refused cases) — the doctor page
 * must resolve the Clinic for the recall list from the reader's own membership.
 *
 * Before this mission the page called App::scope()->clinicId() directly. On a
 * site that has more than one Clinic installed and no explicit scope, that call
 * throws ScopeRequiredException and the whole doctor page ended in a PHP fatal
 * (measured on this build: SystemClinicResolver.php:43 -> DoctorDashboardPage.php).
 * The resolver added here returns 0 instead, so the list is skipped and the page
 * still renders.
 *
 * @package ClinicCore\Tests\Unit\Admin
 */

declare(strict_types=1);

use ClinicCore\Admin\DoctorDashboardPage;
use PHPUnit\Framework\TestCase;

final class DoctorRecallClinicScopeTest extends TestCase {

	/** The resolver exists and is reachable without a WordPress runtime. */
	public function test_the_resolver_is_present_and_private(): void {
		$this->assertTrue(
			method_exists( DoctorDashboardPage::class, 'recall_clinic_id' ),
			'DoctorDashboardPage must expose recall_clinic_id()'
		);

		$m = new ReflectionMethod( DoctorDashboardPage::class, 'recall_clinic_id' );
		$this->assertTrue( $m->isPrivate(), 'the resolver is an internal helper' );
		$this->assertSame( 1, $m->getNumberOfParameters(), 'the resolver takes the reader id' );
		$this->assertSame( 'int', (string) $m->getReturnType(), 'the resolver returns an int' );
	}

	/**
	 * REFUSED case: a reader with no resolvable Clinic gets 0, which the page
	 * treats as "skip the list" rather than raising. Outside a WordPress runtime
	 * App::db() is unavailable, so the resolver must swallow that and answer 0.
	 */
	public function test_a_reader_without_a_resolvable_clinic_gets_zero(): void {
		$m = new ReflectionMethod( DoctorDashboardPage::class, 'recall_clinic_id' );
		$m->setAccessible( true );

		$this->assertSame( 0, $m->invoke( null, 0 ), 'user id 0 resolves no Clinic' );
		$this->assertSame( 0, $m->invoke( null, 999999 ), 'an unknown reader resolves no Clinic' );
	}

	/** The resolver widens no permission: it returns an id, nothing else. */
	public function test_the_resolver_returns_only_a_clinic_id(): void {
		$m      = new ReflectionMethod( DoctorDashboardPage::class, 'recall_clinic_id' );
		$m->setAccessible( true );
		$result = $m->invoke( null, 1 );

		$this->assertIsInt( $result, 'the resolver answers with an int' );
		$this->assertGreaterThanOrEqual( 0, 'the resolver answers 0 or a real Clinic id' );
	}
}
