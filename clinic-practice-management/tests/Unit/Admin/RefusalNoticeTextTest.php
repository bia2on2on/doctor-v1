<?php
declare( strict_types=1 );

namespace ClinicCore\Tests\Unit\Admin;

use ClinicCore\Admin\RefusalNotice;
use PHPUnit\Framework\TestCase;

/**
 * CPMS-20261224-059 (box D) — each refusal carries a Persian reason and the name
 * of who can put it right.
 *
 * The box asks for three things per refusal: why, who can fix it, and a link the
 * viewer may open. These assertions cover the first two without WordPress loaded;
 * the link rule is covered in the integration test, where current_user_can() exists.
 */
final class RefusalNoticeTextTest extends TestCase {

	/** The reason keys the screens use. */
	private const KEYS = [
		'generic',
		'no_capability',
		'no_clinic_membership',
		'clinic_not_allowed',
		'no_doctor_profile',
		'doctor_page_refused',
		'patient_page_refused',
		'finance_refused',
		'sms_refused',
		'no_clinic_selected',
		'no_page_for_you',
		'sms_patterns_missing',
		'no_patient_found',
	];

	/**
	 * Run the explanation without WordPress.
	 *
	 * current_user_can() and admin_url() are absent in a pure unit run, so the
	 * helper is called through a shim that defines the two functions it needs.
	 */
	private static function load_shim(): void {
		if ( ! function_exists( 'current_user_can' ) ) {
			eval( 'namespace ClinicCore\AdminTestShim; function current_user_can( $cap ): bool { return false; }' );
		}
	}

	public function test_each_reason_has_a_persian_title_reason_and_who(): void {
		$reflection = new \ReflectionClass( RefusalNotice::class );
		$method     = $reflection->getMethod( 'reasons' );
		$method->setAccessible( true );
		$reasons = $method->invoke( null );

		foreach ( self::KEYS as $key ) {
			self::assertArrayHasKey( $key, $reasons, $key . ' is defined' );
			$row = $reasons[ $key ];
			self::assertNotSame( '', trim( (string) $row['title'] ), $key . ' has a title' );
			self::assertNotSame( '', trim( (string) $row['why'] ), $key . ' says why' );
			self::assertNotSame( '', trim( (string) $row['who'] ), $key . ' names who can fix it' );
			self::assertArrayHasKey( 'place', $row, $key . ' names a place' );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', (string) $row['title'], $key . ' title is Persian' );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', (string) $row['why'], $key . ' reason is Persian' );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', (string) $row['who'], $key . ' who-line is Persian' );
		}
	}

	public function test_the_two_cases_the_box_names_say_what_is_missing(): void {
		$reflection = new \ReflectionClass( RefusalNotice::class );
		$method     = $reflection->getMethod( 'reasons' );
		$method->setAccessible( true );
		$reasons = $method->invoke( null );

		// The box names the 403 on the doctor page and on the patient page for a
		// user without a doctor profile.
		self::assertStringContainsString( 'پروفایل پزشک', (string) $reasons['no_doctor_profile']['why'] );
		self::assertStringContainsString( 'پزشکان و برنامه کاری', (string) $reasons['no_doctor_profile']['who'] );
		self::assertStringContainsString( 'امروز پزشک', (string) $reasons['doctor_page_refused']['title'] );
		self::assertStringContainsString( 'بیمار', (string) $reasons['patient_page_refused']['why'] );
	}

	public function test_no_reason_is_a_bare_access_denied(): void {
		$reflection = new \ReflectionClass( RefusalNotice::class );
		$method     = $reflection->getMethod( 'reasons' );
		$method->setAccessible( true );
		$reasons = $method->invoke( null );

		foreach ( $reasons as $key => $row ) {
			self::assertNotSame( 'دسترسی ندارید', trim( (string) $row['why'] ), $key . ' carries more than the bare sentence' );
			self::assertGreaterThan(
				15,
				mb_strlen( (string) $row['why'] ),
				$key . ' explains the refusal in a sentence, not in three words'
			);
		}
	}

	public function test_every_place_a_reason_names_is_a_known_place(): void {
		$reflection = new \ReflectionClass( RefusalNotice::class );
		$places     = $reflection->getConstant( 'PLACES' );
		$method     = $reflection->getMethod( 'reasons' );
		$method->setAccessible( true );
		$reasons = $method->invoke( null );

		foreach ( $reasons as $key => $row ) {
			self::assertArrayHasKey( (string) $row['place'], $places, $key . ' points at a declared place' );
		}
		foreach ( $places as $place_key => $place ) {
			self::assertCount( 3, $place, $place_key . ' declares slug, capability and label' );
			self::assertNotSame( '', (string) $place[0], $place_key . ' has a menu slug' );
			self::assertNotSame( '', (string) $place[1], $place_key . ' names the capability that screen needs' );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', (string) $place[2], $place_key . ' has a Persian label' );
		}
	}
}
